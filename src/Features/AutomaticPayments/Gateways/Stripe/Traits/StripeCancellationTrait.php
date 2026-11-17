<?php

/**
 * Stripe Cancellation Trait
 *
 * Split from StripeDelegate.php — verbatim method moves only, no logic changes.
 *
 * @package ArraySubs\Features\AutomaticPayments\Gateways\Stripe\Traits
 */

namespace ArraySubs\Features\AutomaticPayments\Gateways\Stripe\Traits;

defined('ABSPATH') || exit;

use ArraySubs\Supports\ActionScheduler;
use ArraySubs\Supports\GatewayMetaStore;
use ArraySubs\Supports\GatewayRemoteCancellation;
use ArraySubs\Features\AutomaticPayments\Services\ChargeAttemptGuard;
use ArraySubs\Features\AutomaticPayments\Services\PaymentLoggingService;
use ArraySubs\Features\AutomaticPayments\Services\PaymentMetaNormalizer;
use ArraySubs\Features\AutomaticPayments\Services\PendingRenewalActionCancellation;
use ArraySubs\Features\AutomaticPayments\Services\StripeOrderContextBridge;

trait StripeCancellationTrait
{
    /**
     * Conclusively retire one pending renewal PaymentIntent before an
     * immediate subscription cancellation commits locally, or before an
     * administrator's manual or skipped payment retires its invoice.
     *
     * The caller must hold the canonical subscription mutation lock. Unknown
     * provider state, a changed local binding, or any paid/in-flight provider
     * state returns an error and leaves lifecycle status unchanged.
     *
     * @param int    $subscription_id Subscription post ID.
     * @param string $purpose         A PendingRenewalActionCancellation::PURPOSE_* value; words the log entry.
     * @return true|\WP_Error
     */
    public function cancelPendingRenewalActionForImmediateCancellation(
        int $subscription_id,
        string $purpose = PendingRenewalActionCancellation::PURPOSE_IMMEDIATE_CANCELLATION
    ) {
        $subscription_id = absint($subscription_id);
        if (
            $subscription_id <= 0
            || ! ActionScheduler::ownsLock(
                ActionScheduler::HOOK_SUBSCRIPTION_MUTATION,
                [$subscription_id]
            )
        ) {
            return $this->immediateCancellationError(
                'arraysubs_stripe_action_lifecycle_lock_missing',
                __('The subscription payment state is not safely locked for cancellation.', 'arraysubs')
            );
        }

        $resolved = $this->resolveImmediateCancellationAction($subscription_id);
        if (true === $resolved || is_wp_error($resolved)) {
            return $resolved;
        }

        $order     = $resolved['order'];
        $intent_id = $resolved['intent_id'];
        // This path can perform retrieve + cancel + authoritative retrieve
        // (three official-Stripe calls, each with a 70-second ceiling).
        if (! ChargeAttemptGuard::acquireChargeLock($order, 300)) {
            return $this->immediateCancellationError(
                'arraysubs_stripe_action_charge_busy',
                __('The Stripe renewal payment is already being resolved. Please retry cancellation shortly.', 'arraysubs'),
                $order->get_id(),
                $intent_id
            );
        }
        $charge_lock_order = $order;

        try {
            // Re-resolve after taking the charge lock. The inexpensive first
            // read selected the lock target; this one authorizes the mutation.
            $resolved = $this->resolveImmediateCancellationAction($subscription_id);
            if (is_wp_error($resolved)) {
                return $resolved;
            }
            if (
                true === $resolved
                || $resolved['order']->get_id() !== $order->get_id()
                || ! hash_equals($intent_id, (string) $resolved['intent_id'])
            ) {
                return $this->immediateCancellationError(
                    'arraysubs_stripe_action_context_changed',
                    __('The Stripe renewal verification context changed during cancellation.', 'arraysubs'),
                    $order->get_id(),
                    $intent_id
                );
            }
            $order = $resolved['order'];

            // Persist a local retirement claim before the remote read. It is
            // not authority to cancel by itself; it lets a retry recover when
            // an earlier action cleanup removed one side of the action pair.
            $retiring_intent = (string) $order->get_meta(
                self::RETIRING_AUTHENTICATION_INTENT_META,
                true
            );
            if ('' !== $retiring_intent && ! hash_equals($intent_id, $retiring_intent)) {
                return $this->immediateCancellationError(
                    'arraysubs_stripe_action_retirement_changed',
                    __('The Stripe renewal retirement context is ambiguous.', 'arraysubs'),
                    $order->get_id(),
                    $intent_id
                );
            }

            $order->update_meta_data(self::RETIRING_AUTHENTICATION_INTENT_META, $intent_id);
            $order->save();
            $order = $this->reloadRequiresActionOrder($order->get_id());
            if (
                is_wp_error($order)
                || ! hash_equals(
                    $intent_id,
                    (string) $order->get_meta(self::RETIRING_AUTHENTICATION_INTENT_META, true)
                )
            ) {
                return $this->immediateCancellationError(
                    'arraysubs_stripe_action_retirement_not_saved',
                    __('The Stripe renewal retirement context could not be saved.', 'arraysubs'),
                    (int) ($resolved['order']->get_id()),
                    $intent_id
                );
            }

            $remote_intent = $this->stripeRetrieve(
                'payment_intents/' . rawurlencode($intent_id)
            );
            if (is_wp_error($remote_intent)) {
                return $this->immediateCancellationError(
                    'arraysubs_stripe_action_retrieve_failed',
                    __('Stripe could not verify the pending renewal payment. Please retry cancellation.', 'arraysubs'),
                    $order->get_id(),
                    $intent_id
                );
            }

            $status = (string) ($remote_intent['status'] ?? '');
            $binding_authorized = 'canceled' === $status
                ? $this->isImmediateCancellationCanceledIntentAuthorized(
                    $subscription_id,
                    $order,
                    $intent_id,
                    $remote_intent
                )
                : $this->isImmediateCancellationIntentAuthorized(
                    $subscription_id,
                    $order,
                    $intent_id,
                    $remote_intent
                );
            if (! $binding_authorized) {
                return $this->immediateCancellationError(
                    'arraysubs_stripe_action_binding_invalid',
                    __('The pending renewal payment does not have one exact Stripe binding.', 'arraysubs'),
                    $order->get_id(),
                    $intent_id
                );
            }

            if (
                (int) ($remote_intent['amount_received'] ?? 0) > 0
                || (
                    'canceled' !== $status
                    && ! $this->isAuthenticationActionIntent($remote_intent)
                    && ! $this->isProviderProvenTerminalZeroMoneyIntent($remote_intent)
                )
            ) {
                return $this->immediateCancellationError(
                    'arraysubs_stripe_action_not_cancellable',
                    __('Stripe reports that the renewal payment is charged, processing, or no longer safely cancellable. Operator reconciliation is required.', 'arraysubs'),
                    $order->get_id(),
                    $intent_id,
                    false
                );
            }

            $cancel_result = true;
            if ('canceled' !== $status) {
                $cancel_result = $this->stripeRequest(
                    ['cancellation_reason' => 'abandoned'],
                    'payment_intents/' . rawurlencode($intent_id) . '/cancel',
                    'POST'
                );
            }

            // Stripe may commit the cancellation even when the HTTP response
            // is lost. Conversely, a nominal response is not proof. Always
            // read back the same PI and re-authorize every immutable binding.
            $cancelled_intent = $this->stripeRetrieve(
                'payment_intents/' . rawurlencode($intent_id)
            );
            $order = $this->reloadRequiresActionOrder($order->get_id());
            if (
                is_wp_error($cancelled_intent)
                || is_wp_error($order)
                || 'canceled' !== (string) ($cancelled_intent['status'] ?? '')
                || ! $this->isImmediateCancellationCanceledIntentAuthorized(
                    $subscription_id,
                    $order,
                    $intent_id,
                    $cancelled_intent
                )
            ) {
                return $this->immediateCancellationError(
                    is_wp_error($cancel_result)
                        ? 'arraysubs_stripe_action_cancel_failed'
                        : 'arraysubs_stripe_action_cancel_not_confirmed',
                    __('Stripe did not conclusively cancel the pending renewal payment. No subscription status was changed.', 'arraysubs'),
                    (int) ($resolved['order']->get_id()),
                    $intent_id
                );
            }

            $cleared = $this->clearSupersededAuthenticationIntentContext(
                $subscription_id,
                $order,
                $resolved['order'],
                $intent_id
            );
            if (is_wp_error($cleared)) {
                return $this->immediateCancellationError(
                    'arraysubs_stripe_action_cleanup_failed',
                    __('Stripe cancelled the renewal payment, but its exact local action context still requires cleanup.', 'arraysubs'),
                    $order->get_id(),
                    $intent_id
                );
            }

            ActionScheduler::unscheduleAllForSubscriptionArg(
                ActionScheduler::HOOK_SEND_STRIPE_RENEWAL_VERIFICATION,
                $subscription_id,
                ActionScheduler::GROUP_EMAILS
            );

            $cancellation = PendingRenewalActionCancellation::PURPOSE_IMMEDIATE_CANCELLATION === $purpose;
            PaymentLoggingService::logPaymentOnce(
                self::GATEWAY_SLUG,
                $subscription_id,
                $cancellation
                    ? sprintf(
                        /* translators: 1: Stripe PaymentIntent ID, 2: renewal order ID. */
                        __('Cancelled Stripe renewal PaymentIntent %1$s for order #%2$d before immediate subscription cancellation.', 'arraysubs'),
                        $intent_id,
                        $order->get_id()
                    )
                    : sprintf(
                        /* translators: 1: Stripe PaymentIntent ID, 2: renewal order ID. */
                        __('Cancelled Stripe renewal PaymentIntent %1$s for order #%2$d because an administrator retired that renewal invoice.', 'arraysubs'),
                        $intent_id,
                        $order->get_id()
                    ),
                sprintf(
                    '%1$s|order:%2$d|intent:%3$s',
                    $cancellation ? 'immediate_cancellation' : sanitize_key($purpose),
                    $order->get_id(),
                    $intent_id
                )
            );

            return true;
        } finally {
            ChargeAttemptGuard::releaseChargeLock($charge_lock_order);
        }
    }

    /**
     * Trial payment-method setup is delegated to the official Stripe checkout
     * flow, so success is unconditional by design (mirrors the PayPal
     * implementation). The context capture below is best-effort: when it finds
     * nothing, the returned remote IDs are simply empty strings and the
     * official-plugin webhook/meta sync fills them in later.
     *
     * @param \WC_Order $order           Trial (parent) order.
     * @param int       $subscription_id Subscription ID.
     * @param array     $trial_data      Trial descriptor from checkout.
     * @return array{success: bool, remote_customer_id: string, remote_payment_method_id: string, message: string, raw: array}
     */
    public function setupTrialPaymentMethod(\WC_Order $order, int $subscription_id, array $trial_data): array
    {
        $this->captureContextFromOrder($order, $subscription_id);

        return [
            'success'                  => true,
            'remote_customer_id'       => (string) get_post_meta($subscription_id, '_gateway_customer_id', true),
            'remote_payment_method_id' => (string) get_post_meta($subscription_id, '_gateway_payment_method_id', true),
            'message'                  => __('Stripe payment method setup is handled by the official Stripe checkout flow.', 'arraysubs'),
            'raw'                      => [],
        ];
    }

    public function capturePaymentContext(\WC_Order $order, int $subscription_id): array
    {
        if (GatewayMetaStore::isDetached($subscription_id)) {
            return $this->buildDetachedCaptureResult();
        }

        return (new StripeOrderContextBridge(false))->capture($order, $subscription_id);
    }

    public function captureContextFromOrder(\WC_Order $order, int $subscription_id): void
    {
        $this->capturePaymentContext($order, $subscription_id);
    }

    public function cancelRemoteBillingContext(int $subscription_id, array $context = []): array
    {
        // ArraySubs owns Stripe's renewal schedule. Auto-downgrade therefore
        // needs no provider mutation, and core will perform the local detach
        // only after receiving this explicit outcome.
        if (true === ($context['preserve_local_context'] ?? false)) {
            return [
                'success' => true,
                'outcome' => GatewayRemoteCancellation::OUTCOME_NOT_REQUIRED,
                'message' => __('Stripe has no provider-owned subscription to cancel.', 'arraysubs'),
                'raw'     => [],
            ];
        }

        $persisted = GatewayMetaStore::persist($subscription_id, ['_gateway_status' => 'inactive']);
        if (is_wp_error($persisted)) {
            $this->logGatewayMetaFailure($subscription_id, $persisted);

            return [
                'success'    => false,
                'outcome'    => 'failed',
                'error_code' => 'local_persistence_failed',
                'message'    => __('Stripe billing context could not be marked inactive locally.', 'arraysubs'),
                'raw'        => [],
            ];
        }

        PaymentLoggingService::logPayment(
            self::GATEWAY_SLUG,
            $subscription_id,
            __('Stripe billing context marked inactive locally. Saved payment methods remain attached in Stripe.', 'arraysubs')
        );

        return [
            'success' => true,
            'outcome' => GatewayRemoteCancellation::OUTCOME_NOT_REQUIRED,
            'message' => __('Stripe billing context marked inactive locally.', 'arraysubs'),
            'raw'     => [],
        ];
    }

    public function isRemoteBillingCancellationSatisfied(int $subscription_id): bool
    {
        return true;
    }

    /**
     * Build a successful no-op for an intentionally detached subscription.
     *
     * @return array
     */
    private function buildDetachedCaptureResult(): array
    {
        return [
            'success'                  => true,
            'skipped'                  => true,
            'gateway_slug'             => self::GATEWAY_SLUG,
            'remote_customer_id'       => '',
            'remote_payment_method_id' => '',
            'remote_transaction_id'    => '',
            'brand'                    => '',
            'last4'                    => '',
            'payment_method_type'      => '',
            'message'                  => __('Stripe context capture was skipped because the subscription is detached.', 'arraysubs'),
            'raw'                      => [],
        ];
    }

    public function pauseRemoteBillingContext(int $subscription_id, array $context = []): array
    {
        return ['success' => false, 'message' => __('Stripe does not support remote pause for ArraySubs-managed subscriptions.', 'arraysubs'), 'raw' => []];
    }

    public function resumeRemoteBillingContext(int $subscription_id, array $context = []): array
    {
        return ['success' => false, 'message' => __('Stripe does not support remote resume for ArraySubs-managed subscriptions.', 'arraysubs'), 'raw' => []];
    }

    public function restoreScheduledCancel(int $subscription_id, array $context = []): array
    {
        return ['success' => false, 'message' => __('Stripe does not manage scheduled cancellations for ArraySubs subscriptions.', 'arraysubs'), 'raw' => []];
    }

    /**
     * Resolve at most one exact unpaid Stripe renewal-action order and PI.
     *
     * Current action pointers must agree on both the subscription and order.
     * A retiring marker permits recovery after Stripe cancellation when an
     * interrupted local cleanup already removed one side of that pair.
     *
     * @param int $subscription_id Subscription post ID.
     * @return true|array{order:\WC_Order,intent_id:string}|\WP_Error
     */
    private function resolveImmediateCancellationAction(int $subscription_id)
    {
        clean_post_cache($subscription_id);
        wp_cache_delete($subscription_id, 'post_meta');

        $subscription = function_exists('arraysubs_get_subscription')
            ? arraysubs_get_subscription($subscription_id)
            : null;
        $pending_order_id = absint(get_post_meta(
            $subscription_id,
            '_pending_renewal_order_id',
            true
        ));
        $subscription_intent = (string) get_post_meta(
            $subscription_id,
            '_arraysubs_payment_action_intent_id',
            true
        );
        $subscription_url = (string) get_post_meta(
            $subscription_id,
            '_arraysubs_payment_action_url',
            true
        );

        if (! $subscription instanceof \WP_Post) {
            return $this->immediateCancellationError(
                'arraysubs_stripe_action_subscription_missing',
                __('The subscription could not be refreshed before cancelling its Stripe renewal payment.', 'arraysubs')
            );
        }

        // Search independently of the subscription's current pending-order
        // pointer. A prior interrupted handoff may have moved or cleared that
        // pointer while an older unpaid order still publishes a usable link.
        $action_orders = $this->findImmediateCancellationActionOrders($subscription_id);
        if (is_wp_error($action_orders)) {
            return $action_orders;
        }
        if (count($action_orders) > 1) {
            return $this->immediateCancellationError(
                'arraysubs_stripe_action_order_ambiguous',
                __('More than one unpaid Stripe renewal action may exist for this subscription.', 'arraysubs'),
                $pending_order_id,
                $subscription_intent,
                false
            );
        }
        $published_action_order_id = ! empty($action_orders)
            ? (int) reset($action_orders)
            : 0;

        if ($pending_order_id <= 0) {
            return '' === $subscription_intent
                && '' === $subscription_url
                && 0 === $published_action_order_id
                ? true
                : $this->immediateCancellationError(
                    'arraysubs_stripe_action_order_unresolved',
                    __('The pending Stripe renewal order could not be resolved safely.', 'arraysubs'),
                    0,
                    $subscription_intent
                );
        }

        $order = $this->reloadRequiresActionOrder($pending_order_id);
        if (is_wp_error($order)) {
            return $this->immediateCancellationError(
                'arraysubs_stripe_action_order_missing',
                __('The pending Stripe renewal order could not be refreshed.', 'arraysubs'),
                $pending_order_id,
                $subscription_intent
            );
        }

        $order_intent = (string) $order->get_meta(
            '_arraysubs_payment_action_intent_id',
            true
        );
        $order_url = (string) $order->get_meta('_arraysubs_payment_action_url', true);
        $retiring_intent = (string) $order->get_meta(
            self::RETIRING_AUTHENTICATION_INTENT_META,
            true
        );
        $stored_intent = (string) $order->get_meta('_stripe_intent_id', true);
        $outbox_recovery = false;
        if (1 === preg_match('/^pi_[A-Za-z0-9_\-]+$/D', $stored_intent)) {
            $claim_key = $this->requiresActionClaimKey(
                $subscription_id,
                $pending_order_id,
                $stored_intent
            );
            $outbox = $this->normalizeRequiresActionOutbox(
                $order->get_meta(self::REQUIRES_ACTION_NOTICE_META, true),
                $claim_key
            );
            $outbox_recovery = is_array($outbox[$claim_key] ?? null);
        }
        // A Stripe PI can be processing (or have succeeded before the local
        // paid hook runs) without publishing a customer-action URL. Treat the
        // exact open-attempt result as a candidate too; the authoritative
        // provider read below must then block cancellation for those states.
        $attempt_recovery = ! $order->is_paid()
            && 1 === preg_match('/^pi_[A-Za-z0-9_\-]+$/D', $stored_intent)
            && ChargeAttemptGuard::hasOpenAttempt($order)
            && self::GATEWAY_SLUG === (string) $order->get_meta(
                ChargeAttemptGuard::META_ATTEMPT_GATEWAY,
                true
            )
            && hash_equals($stored_intent, ChargeAttemptGuard::attemptResult($order));
        $markers = array_values(array_filter(
            [
                $subscription_intent,
                $order_intent,
                $retiring_intent,
                ($outbox_recovery || $attempt_recovery) ? $stored_intent : '',
            ],
            static fn($value): bool => '' !== (string) $value
        ));

        if (empty($markers)) {
            return '' === $subscription_url
                && '' === $order_url
                && 0 === $published_action_order_id
                ? true
                : $this->immediateCancellationError(
                    'arraysubs_stripe_action_intent_missing',
                    __('The stored Stripe renewal action is incomplete.', 'arraysubs'),
                    $pending_order_id
                );
        }

        $intent_ids = [];
        foreach ($markers as $marker) {
            if (1 !== preg_match('/^pi_[A-Za-z0-9_\-]+$/D', (string) $marker)) {
                return $this->immediateCancellationError(
                    'arraysubs_stripe_action_intent_invalid',
                    __('The stored Stripe renewal payment reference is invalid.', 'arraysubs'),
                    $pending_order_id
                );
            }
            $intent_ids[(string) $marker] = (string) $marker;
        }

        if (1 !== count($intent_ids)) {
            return $this->immediateCancellationError(
                'arraysubs_stripe_action_intent_ambiguous',
                __('Multiple Stripe renewal payment references are linked to this subscription.', 'arraysubs'),
                $pending_order_id
            );
        }
        $intent_id = (string) reset($intent_ids);

        if (
            '' === $retiring_intent
            && ! $outbox_recovery
            && ! $attempt_recovery
            && (
                ! hash_equals($intent_id, $subscription_intent)
                || ! hash_equals($intent_id, $order_intent)
            )
        ) {
            return $this->immediateCancellationError(
                'arraysubs_stripe_action_local_binding_incomplete',
                __('The Stripe renewal action is not linked consistently to its subscription and order.', 'arraysubs'),
                $pending_order_id,
                $intent_id
            );
        }

        if (
            (
                '' !== $order_intent
                && (
                    0 === $published_action_order_id
                    || $pending_order_id !== $published_action_order_id
                )
            )
            || (
                '' === $order_intent
                && 0 !== $published_action_order_id
            )
        ) {
            return $this->immediateCancellationError(
                'arraysubs_stripe_action_order_ambiguous',
                __('More than one unpaid Stripe renewal action may exist for this subscription.', 'arraysubs'),
                $pending_order_id,
                $intent_id
            );
        }

        return [
            'order'     => $order,
            'intent_id' => $intent_id,
        ];
    }

    /**
     * Find all unpaid Stripe renewal orders that still publish an action PI.
     * A bounded result of three is sufficient: two is already ambiguous.
     *
     * @return int[]|\WP_Error
     */
    private function findImmediateCancellationActionOrders(int $subscription_id)
    {
        try {
            $orders = wc_get_orders([
                'limit'      => 3,
                'return'     => 'objects',
                'status'     => array_keys(wc_get_order_statuses()),
                'meta_query' => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
                    'relation' => 'AND',
                    [
                        'key'     => '_subscription_id',
                        'value'   => $subscription_id,
                        'compare' => '=',
                        'type'    => 'NUMERIC',
                    ],
                    [
                        'key'   => '_is_renewal_order',
                        'value' => 'yes',
                    ],
                    [
                        'key'     => '_arraysubs_payment_action_intent_id',
                        'compare' => 'EXISTS',
                    ],
                ],
            ]);
        } catch (\Throwable $throwable) {
            return $this->immediateCancellationError(
                'arraysubs_stripe_action_order_lookup_failed',
                __('Stripe renewal action orders could not be checked safely.', 'arraysubs')
            );
        }

        $order_ids = [];
        foreach ((array) $orders as $order) {
            if (
                ! $order instanceof \WC_Order
                || $order->is_paid()
                || self::GATEWAY_SLUG !== (string) $order->get_payment_method()
            ) {
                continue;
            }

            $intent_id = (string) $order->get_meta(
                '_arraysubs_payment_action_intent_id',
                true
            );
            if ('' !== $intent_id) {
                $order_ids[$order->get_id()] = $order->get_id();
            }
        }

        return array_values($order_ids);
    }

    /**
     * Prove local/provider scope, charge ownership, and attempt credentials.
     *
     * @param array<string, mixed> $intent Stripe PaymentIntent.
     */
    private function isImmediateCancellationIntentAuthorized(
        int $subscription_id,
        \WC_Order $order,
        string $intent_id,
        array $intent
    ): bool {
        $attempt_method = (string) (
            $order->get_meta('_gateway_payment_method_id', true)
            ?: $order->get_meta('_stripe_source_id', true)
        );
        $remote_method = $this->extractPaymentIntentMethodId($intent);

        return $this->isImmediateCancellationIntentScopeAuthorized(
            $subscription_id,
            $order,
            $intent_id,
            $intent
        )
            && '' !== $attempt_method
            && '' !== $remote_method
            && hash_equals($attempt_method, $remote_method);
    }

    /**
     * Prove the terminal canceled PI from fields Stripe preserves.
     *
     * Stripe clears payment_method and last_payment_error when a PaymentIntent
     * reaches canceled. The pre-cancel read proves the payment method; terminal
     * authorization must therefore use only immutable scope plus customer,
     * canceled status, and a conclusive zero received amount.
     *
     * @param array<string, mixed> $intent Stripe PaymentIntent.
     */
    private function isImmediateCancellationCanceledIntentAuthorized(
        int $subscription_id,
        \WC_Order $order,
        string $intent_id,
        array $intent
    ): bool {
        return 'canceled' === (string) ($intent['status'] ?? '')
            && array_key_exists('amount_received', $intent)
            && 0 === (int) ($intent['amount_received'] ?? 0)
            && $this->isImmediateCancellationIntentScopeAuthorized(
                $subscription_id,
                $order,
                $intent_id,
                $intent
            );
    }

    /**
     * Prove immutable local/provider scope shared by live and canceled reads.
     *
     * @param array<string, mixed> $intent Stripe PaymentIntent.
     */
    private function isImmediateCancellationIntentScopeAuthorized(
        int $subscription_id,
        \WC_Order $order,
        string $intent_id,
        array $intent
    ): bool {
        $charge_owners = PaymentMetaNormalizer::findChargeOwnerSubscriptionIdsForOrder(
            $order->get_id()
        );
        sort($charge_owners, SORT_NUMERIC);

        $attempt_customer = (string) (
            $order->get_meta('_gateway_customer_id', true)
            ?: $order->get_meta('_stripe_customer_id', true)
        );
        $remote_customer = $this->extractStripeObjectId($intent['customer'] ?? '');
        $subscription_intent = (string) get_post_meta(
            $subscription_id,
            '_arraysubs_payment_action_intent_id',
            true
        );
        $retiring_intent = (string) $order->get_meta(
            self::RETIRING_AUTHENTICATION_INTENT_META,
            true
        );

        return $this->isExactRenewalAuthenticationIntent(
            $subscription_id,
            $order,
            $intent_id,
            $intent
        )
            && [$subscription_id] === $charge_owners
            && absint(get_post_meta($subscription_id, '_pending_renewal_order_id', true)) === $order->get_id()
            && ('' === $subscription_intent || hash_equals($intent_id, $subscription_intent))
            && hash_equals($intent_id, $retiring_intent)
            && '' !== $attempt_customer
            && '' !== $remote_customer
            && hash_equals($attempt_customer, $remote_customer);
    }

    /**
     * Build a safe error with only operator-useful local references.
     */
    private function immediateCancellationError(
        string $code,
        string $message,
        int $order_id = 0,
        string $intent_id = '',
        bool $retryable = true
    ): \WP_Error {
        return new \WP_Error(
            sanitize_key($code),
            $message,
            [
                'retryable'               => $retryable,
                'reconciliation_required' => ! $retryable,
                'order_id'                => absint($order_id),
                'intent_id'               => sanitize_text_field($intent_id),
            ]
        );
    }
}
