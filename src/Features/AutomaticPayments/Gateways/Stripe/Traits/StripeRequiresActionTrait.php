<?php

/**
 * Stripe Requires Action Trait
 *
 * Split from StripeDelegate.php.
 *
 * @package ArraySubs\Features\AutomaticPayments\Gateways\Stripe\Traits
 */

namespace ArraySubs\Features\AutomaticPayments\Gateways\Stripe\Traits;

defined('ABSPATH') || exit;

use ArraySubs\Supports\ActionScheduler;
use ArraySubs\Features\AutomaticPayments\Services\ChargeAttemptGuard;
use ArraySubs\Features\AutomaticPayments\Services\PaymentLoggingService;
use ArraySubs\Features\AutomaticPayments\Services\PaymentMetaNormalizer;
use ArraySubs\Features\AutomaticPayments\Services\ProviderPaymentCompletion;
use ArraySubs\Features\AutomaticPayments\Services\RenewalPaySettlementGuard;

trait StripeRequiresActionTrait
{
    /**
     * Build requires-action result and fire customer email action.
     *
     * @param int       $subscription_id Subscription ID.
     * @param \WC_Order $order           Renewal order.
     * @param array     $intent          PaymentIntent data.
     * @return array
     */
    private function handleRequiresActionResult(int $subscription_id, \WC_Order $order, array $intent): array
    {
        $this->storeRequiresActionContext($subscription_id, $order, $intent);

        return [
            'success'         => false,
            'status'          => 'requires_action',
            'requires_action' => true,
            'error_code'      => 'requires_action',
            'transaction_id'  => (string) ($intent['id'] ?? ''),
            'message'         => __('Payment requires customer authentication.', 'arraysubs'),
            'raw'             => $intent,
        ];
    }

    /**
     * Persist requires-action context.
     *
     * @param int       $subscription_id Subscription ID.
     * @param \WC_Order $order           Renewal order.
     * @param array     $intent          PaymentIntent payload.
     * @return true|\WP_Error
     */
    private function storeRequiresActionContext(int $subscription_id, \WC_Order $order, array $intent)
    {
        $intent_id = (string) ($intent['id'] ?? '');

        // Initial checkout and customer-paid renewal authentication are
        // completed in the customer's open Stripe Payment Element. Only a
        // delegate-created automatic renewal carries both the renewal flag
        // and the durable pre-charge gateway marker, so only that exact case
        // should create a pay link and send the off-session verification
        // email. Keep the intent binding for reconciliation in every case.
        $is_off_session_renewal = 'yes' === (string) $order->get_meta('_is_renewal_order', true)
            && self::GATEWAY_SLUG === (string) $order->get_meta(ChargeAttemptGuard::META_ATTEMPT_GATEWAY, true);

        if (! $is_off_session_renewal) {
            if ('' !== $intent_id) {
                $this->storeIntentMeta($order, $intent_id);
            }

            PaymentLoggingService::logPaymentOnce(
                self::GATEWAY_SLUG,
                $subscription_id,
                __('Stripe payment requires customer authentication during checkout.', 'arraysubs'),
                sprintf('requires_action_checkout|order:%d|intent:%s', $order->get_id(), $intent_id),
                'warning'
            );

            return true;
        }

        // The synchronous off-session response and its later webhook both
        // reach this method. Persist one current-intent outbox record and let
        // Action Scheduler deliver it outside the payment/webhook request.
        return $this->queueRenewalRequiresActionNotice(
            $subscription_id,
            $order,
            $intent
        );
    }

    /**
     * Persist and schedule one renewal-verification outbox record.
     *
     * @param int       $subscription_id Subscription ID.
     * @param \WC_Order $order           Exact payment order.
     * @param array     $intent          Stripe PaymentIntent payload.
     * @return true|\WP_Error
     */
    private function queueRenewalRequiresActionNotice(
        int $subscription_id,
        \WC_Order $order,
        array $intent
    ) {
        $intent_id = sanitize_text_field((string) ($intent['id'] ?? ''));
        $order_id  = $order->get_id();
        $claim_key = $this->requiresActionClaimKey($subscription_id, $order_id, $intent_id);
        $metadata  = is_array($intent['metadata'] ?? null) ? $intent['metadata'] : [];

        if (
            ! preg_match('/^pi_[A-Za-z0-9_\-]+$/', $intent_id)
            || ! in_array(strtolower((string) ($metadata['renewal'] ?? '')), ['1', 'true', 'yes'], true)
            || (int) ($metadata['order_id'] ?? 0) !== $order_id
            || (int) ($metadata['subscription_id'] ?? 0) !== $subscription_id
        ) {
            PaymentLoggingService::log(
                self::GATEWAY_SLUG,
                'error',
                sprintf(
                    'Rejected an invalid Stripe renewal requires-action binding for order #%d.',
                    $order_id
                )
            );

            // Provider metadata is immutable, so retrying this exact payload
            // cannot make it valid. A legitimate local attempt is still
            // discoverable by the recovery sweep from its committed markers.
            return true;
        }

        // The renewal's own off-session attempt authenticates the card it
        // charged. Another card on the same PaymentIntent means the customer
        // is confirming a new card on the open Pay page: that payment finishes
        // or fails there, and must not become a verification link for a card
        // the page would not offer. Only PaymentMethod ids are compared: a
        // legacy Source or card id may come back from Stripe in another form.
        $intent_pm  = $this->extractPaymentIntentMethodId($intent);
        $attempt_pm = (string) $order->get_meta('_gateway_payment_method_id', true);
        if ('' !== $intent_pm && str_starts_with($attempt_pm, 'pm_') && ! hash_equals($attempt_pm, $intent_pm)) {
            $this->rememberCustomerAttempt($order, $intent_id, $intent_pm);

            return $this->markRequiresActionOutboxTerminal(
                $subscription_id,
                $order_id,
                $claim_key,
                $intent_id,
                'superseded'
            );
        }

        $result = PaymentLoggingService::withSubscriptionLock(
            $subscription_id,
            function () use ($subscription_id, $order_id, $intent_id, $claim_key) {
                $locked_order = $this->reloadRequiresActionOrder($order_id);
                if (is_wp_error($locked_order)) {
                    return $locked_order;
                }

                $binding = $this->validateRequiresActionLocalBinding(
                    $subscription_id,
                    $locked_order,
                    $intent_id
                );
                $outbox = $this->normalizeRequiresActionOutbox(
                    $locked_order->get_meta(self::REQUIRES_ACTION_NOTICE_META, true),
                    $claim_key
                );

                if ('superseded' === $binding) {
                    $outbox[$claim_key] = [
                        'status'     => 'superseded',
                        'intent_id'  => $intent_id,
                        'updated_at' => current_time('mysql', true),
                    ];
                    $locked_order->update_meta_data(
                        self::REQUIRES_ACTION_NOTICE_META,
                        $this->limitRequiresActionOutbox($outbox)
                    );
                    $locked_order->save();

                    return true;
                }

                if (is_wp_error($binding)) {
                    return $binding;
                }

                $status = (string) ($outbox[$claim_key]['status'] ?? '');
                // A matching immutable authentication_required event may
                // legitimately reactivate an entry a prior read-only worker
                // marked superseded while Stripe was transitioning states.
                // Only completed/suppressed communication is terminal here.
                if (in_array($status, ['sent', 'suppressed'], true)) {
                    return true;
                }

                $action_url = add_query_arg(
                    'wc-stripe-confirmation',
                    1,
                    $locked_order->get_checkout_payment_url(false)
                );

                $outbox[$claim_key] = [
                    'status'     => 'pending',
                    'intent_id'  => $intent_id,
                    'attempts'   => (int) ($outbox[$claim_key]['attempts'] ?? 0),
                    'updated_at' => current_time('mysql', true),
                ];

                $locked_order->update_meta_data('_stripe_intent_id', $intent_id);
                $locked_order->update_meta_data('_arraysubs_pending_transaction_id', $intent_id);
                $locked_order->update_meta_data('_last_gateway_transaction_id', $intent_id);
                $locked_order->update_meta_data('_arraysubs_payment_action_intent_id', $intent_id);
                $locked_order->update_meta_data('_arraysubs_payment_action_required_at', current_time('mysql', true));
                $locked_order->update_meta_data('_arraysubs_payment_action_url', esc_url_raw($action_url));
                $locked_order->update_meta_data(
                    self::REQUIRES_ACTION_NOTICE_META,
                    $this->limitRequiresActionOutbox($outbox)
                );
                $locked_order->save();

                update_post_meta($subscription_id, '_arraysubs_payment_action_url', esc_url_raw($action_url));
                update_post_meta($subscription_id, '_arraysubs_payment_action_intent_id', $intent_id);

                if (
                    esc_url_raw($action_url) !== (string) get_post_meta($subscription_id, '_arraysubs_payment_action_url', true)
                    || $intent_id !== (string) get_post_meta($subscription_id, '_arraysubs_payment_action_intent_id', true)
                ) {
                    return new \WP_Error(
                        'arraysubs_stripe_requires_action_context_not_saved',
                        __('The Stripe payment verification context could not be saved.', 'arraysubs')
                    );
                }

                return $this->scheduleRequiresActionDelivery(
                    $subscription_id,
                    $order_id,
                    $intent_id,
                    max(1, (int) $outbox[$claim_key]['attempts'] + 1)
                );
            }
        );

        if (is_wp_error($result)) {
            PaymentLoggingService::log(
                self::GATEWAY_SLUG,
                'error',
                sprintf(
                    'Could not queue the Stripe requires-action notification for order #%d: %s',
                    $order_id,
                    $result->get_error_message()
                )
            );

            return $result;
        }

        return true;
    }

    /**
     * Execute one queued renewal-verification notification attempt.
     *
     * @param int    $subscription_id Subscription ID.
     * @param int    $order_id        Renewal order ID.
     * @param string $intent_id       Stripe PaymentIntent ID.
     * @param int    $attempt         One-based delivery attempt.
     * @return true|\WP_Error
     */
    public function deliverQueuedRequiresActionNotice(
        int $subscription_id,
        int $order_id,
        string $intent_id,
        int $attempt
    ) {
        $intent_id = sanitize_text_field($intent_id);
        $attempt   = max(1, $attempt);
        $claim_key = $this->requiresActionClaimKey($subscription_id, $order_id, $intent_id);

        if (! preg_match('/^pi_[A-Za-z0-9_\-]+$/', $intent_id)) {
            return new \WP_Error(
                'arraysubs_stripe_requires_action_intent_invalid',
                __('The Stripe payment verification intent is invalid.', 'arraysubs')
            );
        }

        $remote_intent = $this->stripeRetrieve('payment_intents/' . rawurlencode($intent_id));
        if (is_wp_error($remote_intent)) {
            return $this->retryRequiresActionDelivery(
                $subscription_id,
                $order_id,
                $intent_id,
                $attempt,
                $remote_intent
            );
        }

        $metadata = is_array($remote_intent['metadata'] ?? null) ? $remote_intent['metadata'] : [];
        if (
            ! (
                'requires_action' === (string) ($remote_intent['status'] ?? '')
                || $this->isAuthenticationRequiredPaymentIntent($remote_intent)
            )
            || ! in_array(strtolower((string) ($metadata['renewal'] ?? '')), ['1', 'true', 'yes'], true)
            || (int) ($metadata['order_id'] ?? 0) !== $order_id
            || (int) ($metadata['subscription_id'] ?? 0) !== $subscription_id
        ) {
            $marked = $this->markRequiresActionOutboxTerminal(
                $subscription_id,
                $order_id,
                $claim_key,
                $intent_id,
                'superseded'
            );

            // Nothing is sent for this intent, so its verification markers
            // must not keep the order's Pay page locked either.
            $order = wc_get_order($order_id);
            if (
                $order instanceof \WC_Order
                && hash_equals($intent_id, (string) $order->get_meta('_arraysubs_payment_action_intent_id', true))
            ) {
                $this->clearNonAuthenticationActionContext($subscription_id, $order, $intent_id, $remote_intent);
            }

            return $marked;
        }

        $claimed = false;
        $claim_result = PaymentLoggingService::withSubscriptionLock(
            $subscription_id,
            function () use ($subscription_id, $order_id, $intent_id, $claim_key, $attempt, &$claimed) {
                $locked_order = $this->reloadRequiresActionOrder($order_id);
                if (is_wp_error($locked_order)) {
                    return $locked_order;
                }

                $binding = $this->validateRequiresActionLocalBinding(
                    $subscription_id,
                    $locked_order,
                    $intent_id
                );
                if ('superseded' === $binding) {
                    $outbox = $this->normalizeRequiresActionOutbox(
                        $locked_order->get_meta(self::REQUIRES_ACTION_NOTICE_META, true),
                        $claim_key
                    );
                    $outbox[$claim_key] = [
                        'status'     => 'superseded',
                        'intent_id'  => $intent_id,
                        'updated_at' => current_time('mysql', true),
                    ];
                    $locked_order->update_meta_data(
                        self::REQUIRES_ACTION_NOTICE_META,
                        $this->limitRequiresActionOutbox($outbox)
                    );
                    $locked_order->save();

                    return true;
                }
                if (is_wp_error($binding)) {
                    return $binding;
                }

                $outbox = $this->normalizeRequiresActionOutbox(
                    $locked_order->get_meta(self::REQUIRES_ACTION_NOTICE_META, true),
                    $claim_key
                );
                $status = (string) ($outbox[$claim_key]['status'] ?? 'pending');

                if (in_array($status, ['sent', 'suppressed', 'superseded'], true)) {
                    return true;
                }

                $updated_at = strtotime((string) ($outbox[$claim_key]['updated_at'] ?? '') . ' UTC');
                if (
                    'sending' === $status
                    && false !== $updated_at
                    && (time() - $updated_at) < self::REQUIRES_ACTION_SENDING_LEASE
                ) {
                    return true;
                }

                $outbox[$claim_key] = [
                    'status'     => 'sending',
                    'intent_id'  => $intent_id,
                    'attempts'   => max($attempt, (int) ($outbox[$claim_key]['attempts'] ?? 0) + 1),
                    'updated_at' => current_time('mysql', true),
                ];
                $locked_order->update_meta_data(
                    self::REQUIRES_ACTION_NOTICE_META,
                    $this->limitRequiresActionOutbox($outbox)
                );
                $locked_order->save();
                $claimed = true;

                return true;
            }
        );

        if (is_wp_error($claim_result) || ! $claimed) {
            return $claim_result;
        }

        $latest_intent = $this->stripeRetrieve('payment_intents/' . rawurlencode($intent_id));
        if (is_wp_error($latest_intent)) {
            return $this->retryRequiresActionDelivery(
                $subscription_id,
                $order_id,
                $intent_id,
                $attempt,
                $latest_intent
            );
        }

        $delivery = $this->sendRequiresActionAfterRevalidation(
            $subscription_id,
            $order_id,
            $intent_id,
            $claim_key,
            $latest_intent
        );
        if (is_wp_error($delivery)) {
            return $this->retryRequiresActionDelivery(
                $subscription_id,
                $order_id,
                $intent_id,
                $attempt,
                $delivery
            );
        }

        if ('sent' === $delivery) {
            PaymentLoggingService::logPaymentOnce(
                self::GATEWAY_SLUG,
                $subscription_id,
                __('Renewal payment requires customer authentication. Verification email queued.', 'arraysubs'),
                sprintf('requires_action_renewal|order:%d|intent:%s', $order_id, $intent_id),
                'warning'
            );
        }

        return true;
    }

    /**
     * Revalidate the exact provider and local action binding immediately
     * before sending, then persist the terminal delivery state under the same
     * subscription lock.
     *
     * @param array<string, mixed> $remote_intent Fresh PaymentIntent payload.
     * @return string|\WP_Error sent, suppressed, superseded, or a retryable error.
     */
    private function sendRequiresActionAfterRevalidation(
        int $subscription_id,
        int $order_id,
        string $intent_id,
        string $claim_key,
        array $remote_intent
    ) {
        return PaymentLoggingService::withSubscriptionLock(
            $subscription_id,
            function () use ($subscription_id, $order_id, $intent_id, $claim_key, $remote_intent) {
                $locked_order = $this->reloadRequiresActionOrder($order_id);
                if (is_wp_error($locked_order)) {
                    return $locked_order;
                }

                $outbox = $this->normalizeRequiresActionOutbox(
                    $locked_order->get_meta(self::REQUIRES_ACTION_NOTICE_META, true),
                    $claim_key
                );
                $status = (string) ($outbox[$claim_key]['status'] ?? '');
                if (in_array($status, ['sent', 'suppressed', 'superseded'], true)) {
                    return $status;
                }
                if ('sending' !== $status) {
                    return new \WP_Error(
                        'arraysubs_stripe_requires_action_claim_lost',
                        __('The renewal verification delivery claim is no longer current.', 'arraysubs')
                    );
                }

                $local_binding = $this->validateRequiresActionLocalBinding(
                    $subscription_id,
                    $locked_order,
                    $intent_id
                );
                $credential_binding = $this->isAuthenticationActionIntent($remote_intent)
                    ? $this->classifyAuthenticationIntentCredentials(
                        $subscription_id,
                        $locked_order,
                        $intent_id,
                        $remote_intent
                    )
                    : 'superseded';

                if ('superseded' === $local_binding || 'superseded' === $credential_binding) {
                    $outbox[$claim_key] = array_merge(
                        is_array($outbox[$claim_key] ?? null) ? $outbox[$claim_key] : [],
                        [
                            'status'     => 'superseded',
                            'intent_id'  => $intent_id,
                            'updated_at' => current_time('mysql', true),
                        ]
                    );
                    $locked_order->update_meta_data(
                        self::REQUIRES_ACTION_NOTICE_META,
                        $this->limitRequiresActionOutbox($outbox)
                    );
                    $locked_order->save();

                    return 'superseded';
                }

                if (is_wp_error($local_binding) || 'current' !== $credential_binding) {
                    return is_wp_error($local_binding)
                        ? $local_binding
                        : new \WP_Error(
                            'arraysubs_stripe_requires_action_remote_binding_invalid',
                            __('The Stripe renewal verification request could not be matched safely.', 'arraysubs')
                        );
                }

                $delivery = $this->sendRequiresActionEmail(
                    $subscription_id,
                    $order_id,
                    $intent_id,
                    $claim_key
                );
                if (is_wp_error($delivery)) {
                    return $delivery;
                }

                $final_order = $this->reloadRequiresActionOrder($order_id);
                if (is_wp_error($final_order)) {
                    return $final_order;
                }
                $final_outbox = $this->normalizeRequiresActionOutbox(
                    $final_order->get_meta(self::REQUIRES_ACTION_NOTICE_META, true),
                    $claim_key
                );
                $final_status = (string) ($final_outbox[$claim_key]['status'] ?? '');
                if (in_array($final_status, ['sent', 'suppressed', 'superseded'], true)) {
                    return $final_status;
                }
                if ('sending' !== $final_status) {
                    return new \WP_Error(
                        'arraysubs_stripe_requires_action_terminal_claim_lost',
                        __('The renewal verification delivery state changed before completion.', 'arraysubs')
                    );
                }

                $terminal_status = 'suppressed' === $delivery ? 'suppressed' : 'sent';
                $final_outbox[$claim_key] = array_merge(
                    is_array($final_outbox[$claim_key] ?? null) ? $final_outbox[$claim_key] : [],
                    [
                        'status'     => $terminal_status,
                        'intent_id'  => $intent_id,
                        'updated_at' => current_time('mysql', true),
                    ]
                );
                unset($final_outbox[$claim_key]['last_error']);
                $final_order->update_meta_data(
                    self::REQUIRES_ACTION_NOTICE_META,
                    $this->limitRequiresActionOutbox($final_outbox)
                );
                $final_order->save();

                return $terminal_status;
            }
        );
    }

    /**
     * Recover one unpaid renewal order into the notification outbox.
     *
     * @param \WC_Order $order Renewal order found by the bounded sweep.
     * @return void
     */
    public function recoverRequiresActionNotice(\WC_Order $order): void
    {
        $subscription_ids = PaymentMetaNormalizer::findSubscriptionIdsForOrder($order->get_id());
        if (1 !== count($subscription_ids)) {
            return;
        }

        $subscription_id = (int) reset($subscription_ids);
        $intent_id = (string) (
            $order->get_meta('_stripe_intent_id', true)
            ?: $order->get_meta('_arraysubs_payment_action_intent_id', true)
            ?: ChargeAttemptGuard::attemptResult($order)
        );

        if (! preg_match('/^pi_[A-Za-z0-9_\-]+$/', $intent_id)) {
            return;
        }

        $claim_key = $this->requiresActionClaimKey(
            $subscription_id,
            $order->get_id(),
            $intent_id
        );
        $outbox = $this->normalizeRequiresActionOutbox(
            $order->get_meta(self::REQUIRES_ACTION_NOTICE_META, true),
            $claim_key
        );
        $status = (string) ($outbox[$claim_key]['status'] ?? '');
        $has_local_context = hash_equals(
            $intent_id,
            (string) $order->get_meta('_arraysubs_payment_action_intent_id', true)
        );

        if (in_array($status, ['sent', 'suppressed', 'superseded', 'failed'], true)) {
            // Markers still on the order after the notice was handled are a
            // leftover once the PaymentIntent stops needing authentication
            // (an earlier sweep marked an ordinary decline, or a decline after
            // authentication whose webhook was lost). Ask Stripe at most hourly.
            if ($has_local_context && $this->claimActionContextRecheck($order->get_id())) {
                $this->clearNonAuthenticationActionContext($subscription_id, $order, $intent_id);
            }

            return;
        }

        $updated_at = strtotime((string) ($outbox[$claim_key]['updated_at'] ?? '') . ' UTC');
        if (
            'sending' === $status
            && false !== $updated_at
            && (time() - $updated_at) < self::REQUIRES_ACTION_SENDING_LEASE
        ) {
            return;
        }

        $intent = [
            'id'       => $intent_id,
            'metadata' => [
                'renewal'         => 'true',
                'order_id'        => (string) $order->get_id(),
                'subscription_id' => (string) $subscription_id,
            ],
        ];

        // A lost delivery for a stored verification context is recovered from
        // the local markers; the delivery worker revalidates the PaymentIntent
        // before anything is sent. Without that context only Stripe can say
        // whether this unpaid renewal needs authentication. An ordinary decline
        // must never become a verification link: it would lock both Pay links
        // to the declining card.
        if ('' === $status && ! $has_local_context) {
            $remote_intent = $this->stripeRetrieve('payment_intents/' . rawurlencode($intent_id));
            if (is_wp_error($remote_intent)) {
                return;
            }

            $remote_metadata = is_array($remote_intent['metadata'] ?? null) ? $remote_intent['metadata'] : [];
            if (
                ! $this->isAuthenticationActionIntent($remote_intent)
                || ! in_array(strtolower((string) ($remote_metadata['renewal'] ?? '')), ['1', 'true', 'yes'], true)
                || (int) ($remote_metadata['order_id'] ?? 0) !== $order->get_id()
                || (int) ($remote_metadata['subscription_id'] ?? 0) !== $subscription_id
            ) {
                // Not this renewal's off-session authentication request: an
                // ordinary decline, or Woo Stripe's own on-session intent.
                $this->markRequiresActionOutboxTerminal(
                    $subscription_id,
                    $order->get_id(),
                    $claim_key,
                    $intent_id,
                    'superseded'
                );

                return;
            }

            $intent = $remote_intent;
        }

        $result = $this->queueRenewalRequiresActionNotice(
            $subscription_id,
            $order,
            $intent
        );

        if (is_wp_error($result)) {
            PaymentLoggingService::log(
                self::GATEWAY_SLUG,
                'error',
                sprintf(
                    'Stripe requires-action recovery could not queue order #%1$d: %2$s',
                    $order->get_id(),
                    $result->get_error_message()
                )
            );
        }
    }

    /**
     * Remove verification markers that name a PaymentIntent Stripe has proven
     * is not an authentication case.
     *
     * Only a zero-money terminal intent (an ordinary decline or a cancelled
     * intent) is retired here. A live authentication request keeps its markers,
     * and a paid or processing intent is left to the payment-success cleanup.
     *
     * @param int        $subscription_id Subscription ID.
     * @param \WC_Order  $order           Unpaid renewal order.
     * @param string     $intent_id       PaymentIntent the markers name.
     * @param array|null $remote_intent   Freshly retrieved PaymentIntent, when the caller has one.
     * @return void
     */
    private function clearNonAuthenticationActionContext(
        int $subscription_id,
        \WC_Order $order,
        string $intent_id,
        ?array $remote_intent = null
    ): void {
        if (null === $remote_intent) {
            $remote_intent = $this->stripeRetrieve('payment_intents/' . rawurlencode($intent_id));
            if (is_wp_error($remote_intent)) {
                return;
            }
        }

        if (
            $intent_id !== (string) ($remote_intent['id'] ?? '')
            || $this->isAuthenticationActionIntent($remote_intent)
            || ! $this->isProviderProvenTerminalZeroMoneyIntent($remote_intent)
        ) {
            return;
        }

        $cleared = $this->clearTerminalFailureActionContext($subscription_id, $order, $intent_id);
        if (is_wp_error($cleared)) {
            PaymentLoggingService::log(
                self::GATEWAY_SLUG,
                'warning',
                sprintf(
                    'Could not clear the stale Stripe verification context for order #%1$d: %2$s',
                    $order->get_id(),
                    $cleared->get_error_message()
                )
            );

            return;
        }

        PaymentLoggingService::log(
            self::GATEWAY_SLUG,
            'info',
            sprintf(
                'Cleared a stale Stripe verification context from order #%d: its payment was declined, not held for authentication.',
                $order->get_id()
            )
        );
    }

    /**
     * Allow one stale-marker check per order per hour.
     *
     * @param int $order_id Renewal order ID.
     * @return bool
     */
    private function claimActionContextRecheck(int $order_id): bool
    {
        $key = 'arraysubs_stripe_action_recheck_' . $order_id;
        if (false !== get_transient($key)) {
            return false;
        }

        set_transient($key, 1, HOUR_IN_SECONDS);

        return true;
    }

    /**
     * Send through the existing public email hook and capture WC's real result.
     *
     * @return string|\WP_Error sent or suppressed, or a retryable error.
     */
    private function sendRequiresActionEmail(
        int $subscription_id,
        int $order_id,
        string $intent_id,
        string $claim_key
    ) {
        if (
            function_exists('arraysubs_is_email_enabled')
            && ! arraysubs_is_email_enabled('renewal_requires_verification')
        ) {
            return 'suppressed';
        }

        if (! function_exists('WC') || ! WC()) {
            return new \WP_Error(
                'arraysubs_stripe_requires_action_mailer_unavailable',
                __('The WooCommerce mailer is unavailable.', 'arraysubs')
            );
        }

        $email = WC()->mailer()->emails['arraysubs_renewal_requires_verification'] ?? null;
        if (! $email instanceof \WC_Email) {
            return new \WP_Error(
                'arraysubs_stripe_requires_action_email_unavailable',
                __('The renewal verification email is unavailable.', 'arraysubs')
            );
        }
        if (! $email->is_enabled()) {
            return 'suppressed';
        }

        $delivery_result = null;
        $email_observer = static function ($sent, $email_id) use (&$delivery_result): void {
            if ('arraysubs_renewal_requires_verification' === (string) $email_id) {
                $delivery_result = (bool) $sent;
            }
        };
        $message_id = sprintf(
            '<arraysubs-%s@%s>',
            substr($claim_key, 0, 40),
            sanitize_title((string) wp_parse_url(home_url(), PHP_URL_HOST)) ?: 'localhost'
        );
        $message_id_setter = static function ($phpmailer) use ($message_id): void {
            if (is_object($phpmailer) && property_exists($phpmailer, 'MessageID')) {
                $phpmailer->MessageID = $message_id;
            }
        };

        add_action('woocommerce_email_sent', $email_observer, 10, 2);
        add_action('phpmailer_init', $message_id_setter, 100, 1);

        try {
            $this->doAction(
                'arraysubs_renewal_requires_verification',
                $subscription_id,
                $order_id,
                $intent_id,
                self::GATEWAY_SLUG
            );
        } catch (\Throwable $throwable) {
            return new \WP_Error(
                'arraysubs_stripe_requires_action_email_exception',
                __('The renewal verification email could not be sent.', 'arraysubs')
            );
        } finally {
            remove_action('woocommerce_email_sent', $email_observer, 10);
            remove_action('phpmailer_init', $message_id_setter, 100);
        }

        if (true !== $delivery_result) {
            return new \WP_Error(
                'arraysubs_stripe_requires_action_email_failed',
                __('The renewal verification email could not be sent.', 'arraysubs')
            );
        }

        return 'sent';
    }

    /**
     * Return a failed delivery to pending and queue its next bounded attempt.
     *
     * @return true|\WP_Error
     */
    private function retryRequiresActionDelivery(
        int $subscription_id,
        int $order_id,
        string $intent_id,
        int $attempt,
        \WP_Error $error
    ) {
        $claim_key = $this->requiresActionClaimKey($subscription_id, $order_id, $intent_id);
        $status    = $attempt >= self::REQUIRES_ACTION_MAX_ATTEMPTS ? 'failed' : 'pending';
        $stored    = $this->markRequiresActionOutboxTerminal(
            $subscription_id,
            $order_id,
            $claim_key,
            $intent_id,
            $status,
            $error->get_error_code()
        );

        if (is_wp_error($stored)) {
            return $stored;
        }

        PaymentLoggingService::log(
            self::GATEWAY_SLUG,
            'error',
            sprintf(
                'Stripe renewal-verification delivery failed for order #%1$d on attempt %2$d: %3$s',
                $order_id,
                $attempt,
                $error->get_error_message()
            )
        );

        if ('failed' === $status) {
            return true;
        }

        $scheduled = $this->scheduleRequiresActionDelivery(
            $subscription_id,
            $order_id,
            $intent_id,
            $attempt + 1,
            time() + min(15 * MINUTE_IN_SECONDS, 60 * (2 ** $attempt))
        );

        return is_wp_error($scheduled) ? $scheduled : $error;
    }

    /**
     * Persist a terminal/pending outbox transition under the shared lock.
     *
     * @return true|\WP_Error
     */
    private function markRequiresActionOutboxTerminal(
        int $subscription_id,
        int $order_id,
        string $claim_key,
        string $intent_id,
        string $status,
        string $error_code = ''
    ) {
        return PaymentLoggingService::withSubscriptionLock(
            $subscription_id,
            function () use ($order_id, $claim_key, $intent_id, $status, $error_code) {
                $locked_order = $this->reloadRequiresActionOrder($order_id);
                if (is_wp_error($locked_order)) {
                    return $locked_order;
                }

                $outbox = $this->normalizeRequiresActionOutbox(
                    $locked_order->get_meta(self::REQUIRES_ACTION_NOTICE_META, true),
                    $claim_key
                );
                $existing_status = (string) ($outbox[$claim_key]['status'] ?? '');
                if (in_array($existing_status, ['sent', 'suppressed', 'superseded'], true)) {
                    return true;
                }
                $outbox[$claim_key] = array_merge(
                    is_array($outbox[$claim_key] ?? null) ? $outbox[$claim_key] : [],
                    [
                        'status'     => sanitize_key($status),
                        'intent_id'  => $intent_id,
                        'updated_at' => current_time('mysql', true),
                    ]
                );
                if ('' !== $error_code) {
                    $outbox[$claim_key]['last_error'] = sanitize_key($error_code);
                } else {
                    unset($outbox[$claim_key]['last_error']);
                }

                $locked_order->update_meta_data(
                    self::REQUIRES_ACTION_NOTICE_META,
                    $this->limitRequiresActionOutbox($outbox)
                );
                $locked_order->save();

                return true;
            }
        );
    }

    /**
     * Schedule one exact delivery attempt, preserving in-progress attempts.
     *
     * @return true|\WP_Error
     */
    private function scheduleRequiresActionDelivery(
        int $subscription_id,
        int $order_id,
        string $intent_id,
        int $attempt,
        int $timestamp = 0
    ) {
        $args      = [$subscription_id, $order_id, $intent_id, max(1, $attempt)];
        $timestamp = $timestamp > 0 ? $timestamp : time() + 5;

        if (
            ActionScheduler::isScheduled(
                ActionScheduler::HOOK_SEND_STRIPE_RENEWAL_VERIFICATION,
                $args,
                ActionScheduler::GROUP_EMAILS
            )
        ) {
            return true;
        }

        $scheduled = ActionScheduler::scheduleIfNotExists(
            ActionScheduler::HOOK_SEND_STRIPE_RENEWAL_VERIFICATION,
            $timestamp,
            $args,
            ActionScheduler::GROUP_EMAILS
        );

        if (
            false === $scheduled
            && ! ActionScheduler::isScheduled(
                ActionScheduler::HOOK_SEND_STRIPE_RENEWAL_VERIFICATION,
                $args,
                ActionScheduler::GROUP_EMAILS
            )
        ) {
            return new \WP_Error(
                'arraysubs_stripe_requires_action_schedule_failed',
                __('The renewal verification email could not be queued.', 'arraysubs')
            );
        }

        return true;
    }

    /**
     * Validate the current local renewal/intent binding.
     *
     * @return true|string|\WP_Error True, superseded, or a storage error.
     */
    private function validateRequiresActionLocalBinding(
        int $subscription_id,
        \WC_Order $order,
        string $intent_id
    ) {
        $subscription = function_exists('arraysubs_get_subscription')
            ? arraysubs_get_subscription($subscription_id)
            : null;

        if (
            ! $subscription instanceof \WP_Post
            || in_array($subscription->post_status, ['arraysubs-cancelled', 'arraysubs-expired', 'trash'], true)
        ) {
            return 'superseded';
        }

        if (
            'yes' !== (string) $order->get_meta('_is_renewal_order', true)
            || self::GATEWAY_SLUG !== (string) $order->get_meta(ChargeAttemptGuard::META_ATTEMPT_GATEWAY, true)
            || ! self::ownsGatewayId((string) $order->get_payment_method())
            || ! in_array(
                $subscription_id,
                PaymentMetaNormalizer::findSubscriptionIdsForOrder($order->get_id()),
                true
            )
        ) {
            return new \WP_Error(
                'arraysubs_stripe_requires_action_binding_invalid',
                __('The Stripe renewal verification binding is invalid.', 'arraysubs')
            );
        }

        $current_intent = (string) (
            $order->get_meta('_stripe_intent_id', true)
            ?: ChargeAttemptGuard::attemptResult($order)
            ?: $order->get_meta('_arraysubs_payment_action_intent_id', true)
        );

        if ($order->is_paid() || ! hash_equals($intent_id, $current_intent)) {
            return 'superseded';
        }

        return true;
    }

    /**
     * Reload a Woo order from both its primary store and meta store.
     *
     * @return \WC_Order|\WP_Error
     */
    private function reloadRequiresActionOrder(int $order_id)
    {
        $order = wc_get_order($order_id);
        if (! $order instanceof \WC_Order) {
            return new \WP_Error(
                'arraysubs_stripe_requires_action_order_missing',
                __('The Stripe payment order could not be loaded.', 'arraysubs')
            );
        }

        try {
            $order->get_data_store()->read($order);
            $order->read_meta_data(true);
        } catch (\Throwable $throwable) {
            return new \WP_Error(
                'arraysubs_stripe_requires_action_order_reload_failed',
                __('The Stripe payment order could not be refreshed.', 'arraysubs')
            );
        }

        return $order;
    }

    /**
     * Normalize the current map and narrowly migrate the scalar claim format.
     *
     * @param mixed  $stored    Raw order meta.
     * @param string $claim_key Exact current renewal claim.
     * @return array<string, array<string, mixed>>
     */
    private function normalizeRequiresActionOutbox($stored, string $claim_key): array
    {
        if (is_array($stored)) {
            return $stored;
        }

        if (is_string($stored) && '' !== $stored && hash_equals($claim_key, $stored)) {
            return [
                $claim_key => [
                    'status'     => 'sent',
                    'updated_at' => current_time('mysql', true),
                ],
            ];
        }

        return [];
    }

    /**
     * Keep bounded per-order delivery history without dropping newest entries.
     *
     * @param array<string, array<string, mixed>> $outbox Outbox map.
     * @return array<string, array<string, mixed>>
     */
    private function limitRequiresActionOutbox(array $outbox): array
    {
        return array_slice($outbox, -self::REQUIRES_ACTION_NOTICE_LIMIT, null, true);
    }

    private function requiresActionClaimKey(int $subscription_id, int $order_id, string $intent_id): string
    {
        return hash(
            'sha256',
            'renewal|' . $subscription_id . '|' . $order_id . '|' . sanitize_text_field($intent_id)
        );
    }

    /**
     * Authorize a succeeded PaymentIntent against an exact renewal order.
     *
     * @param int       $subscription_id Subscription ID.
     * @param \WC_Order $order           Renewal order.
     * @param array     $intent          Authenticated Stripe PaymentIntent.
     * @param string    $transaction_id  Exact charge/intent transaction ID.
     * @return bool
     */
    private function completeVerifiedPaymentIntent(
        int $subscription_id,
        \WC_Order $order,
        array $intent,
        string $transaction_id
    ): bool {
        $metadata = is_array($intent['metadata'] ?? null) ? $intent['metadata'] : [];
        $currency = (string) ($intent['currency'] ?? '');
        $amount   = self::fromSmallestUnit(
            (int) ($intent['amount_received'] ?? $intent['amount'] ?? 0),
            $currency
        );

        $completion = ProviderPaymentCompletion::complete(
            $subscription_id,
            $order,
            [
                'transaction_id'               => $transaction_id,
                'intent_id'                    => $this->extractStripeObjectId($intent['id'] ?? ''),
                'order_id'                     => (int) ($metadata['order_id'] ?? 0),
                'subscription_id'              => (int) ($metadata['subscription_id'] ?? 0),
                'allowed_order_gateways'       => $this->completionGatewayIds(),
                'allowed_subscription_gateways'=> $this->completionGatewayIds(),
                'site_url'                     => (string) ($metadata['site_url'] ?? ''),
                'amount'                       => $amount,
                'currency'                     => $currency,
                'remote_customer_id'           => (string) ($intent['customer'] ?? ''),
            ]
        );

        if (empty($completion['success'])) {
            // Stripe has the money, so the renewal must not be paid again.
            $this->rememberTakenRenewalPayment($order, $intent);
        }

        if (! empty($completion['success'])) {
            $intent_id = sanitize_text_field((string) ($intent['id'] ?? ''));
            if (str_starts_with($intent_id, 'pi_')) {
                $cleared = $this->clearRequiresActionContext(
                    $subscription_id,
                    $order,
                    $intent_id
                );
                if (is_wp_error($cleared)) {
                    PaymentLoggingService::log(
                        self::GATEWAY_SLUG,
                        'warning',
                        sprintf(
                            'Could not clear the paid Stripe verification context for order #%d: %s',
                            $order->get_id(),
                            $cleared->get_error_message()
                        )
                    );
                }
            }
        }

        return !empty($completion['success']);
    }

    /**
     * Clear one exact customer-action context after its PaymentIntent succeeds.
     *
     * The intent comparison is load-bearing: a delayed success event for an
     * older attempt must never remove a newer renewal verification link.
     *
     * @return true|\WP_Error
     */
    private function clearRequiresActionContext(
        int $subscription_id,
        \WC_Order $order,
        string $intent_id
    ) {
        if (! str_starts_with($intent_id, 'pi_')) {
            return true;
        }

        return PaymentLoggingService::withSubscriptionLock(
            $subscription_id,
            function () use ($subscription_id, $order, $intent_id) {
                $locked_order = wc_get_order($order->get_id());
                if (! $locked_order instanceof \WC_Order) {
                    return new \WP_Error(
                        'arraysubs_stripe_payment_action_order_missing',
                        __('The paid Stripe order could not be loaded.', 'arraysubs')
                    );
                }

                try {
                    $locked_order->get_data_store()->read($locked_order);
                    $locked_order->read_meta_data(true);
                } catch (\Throwable $throwable) {
                    return new \WP_Error(
                        'arraysubs_stripe_payment_action_order_reload_failed',
                        __('The paid Stripe order could not be refreshed.', 'arraysubs')
                    );
                }

                if (
                    ! self::ownsGatewayId((string) $locked_order->get_payment_method())
                    || ! in_array(
                        $subscription_id,
                        PaymentMetaNormalizer::findSubscriptionIdsForOrder($locked_order->get_id()),
                        true
                    )
                ) {
                    return true;
                }

                $paid_intent_id       = $intent_id;
                $action_intent_id     = (string) $locked_order->get_meta(
                    '_arraysubs_payment_action_intent_id',
                    true
                );
                $retired_paid_sibling = false;

                if (! hash_equals($paid_intent_id, $action_intent_id)) {
                    $retired = $this->retirePaidSiblingAuthenticationIntent(
                        $subscription_id,
                        $locked_order,
                        $paid_intent_id,
                        $action_intent_id
                    );
                    if (is_wp_error($retired)) {
                        return $retired;
                    }
                    if (! $retired) {
                        return true;
                    }

                    // Only the provider-proven canceled sibling is retired.
                    // The canonical paid PI remains untouched on the order.
                    $intent_id               = $action_intent_id;
                    $retired_paid_sibling    = true;
                }

                $claim_key = $this->requiresActionClaimKey(
                    $subscription_id,
                    $locked_order->get_id(),
                    $intent_id
                );
                $outbox = $this->normalizeRequiresActionOutbox(
                    $locked_order->get_meta(self::REQUIRES_ACTION_NOTICE_META, true),
                    $claim_key
                );
                $status = (string) ($outbox[$claim_key]['status'] ?? '');
                if ('' !== $status && ! in_array($status, ['sent', 'suppressed'], true)) {
                    $outbox[$claim_key] = array_merge(
                        is_array($outbox[$claim_key] ?? null) ? $outbox[$claim_key] : [],
                        [
                            'status'     => 'suppressed',
                            'intent_id'  => $intent_id,
                            'updated_at' => current_time('mysql', true),
                        ]
                    );
                    $locked_order->update_meta_data(
                        self::REQUIRES_ACTION_NOTICE_META,
                        $this->limitRequiresActionOutbox($outbox)
                    );
                }

                foreach (
                    [
                        '_arraysubs_payment_action_url',
                        '_arraysubs_payment_action_intent_id',
                        '_arraysubs_payment_action_required_at',
                    ] as $meta_key
                ) {
                    $locked_order->delete_meta_data($meta_key);
                }
                if (
                    hash_equals(
                        $intent_id,
                        (string) $locked_order->get_meta('_arraysubs_pending_transaction_id', true)
                    )
                ) {
                    $locked_order->delete_meta_data('_arraysubs_pending_transaction_id');
                }
                if (
                    hash_equals(
                        $intent_id,
                        (string) $locked_order->get_meta(self::RETIRING_AUTHENTICATION_INTENT_META, true)
                    )
                ) {
                    $locked_order->delete_meta_data(self::RETIRING_AUTHENTICATION_INTENT_META);
                }
                if ($retired_paid_sibling) {
                    ChargeAttemptGuard::abandonAttempt($locked_order);
                }
                $locked_order->save();

                if (
                    hash_equals(
                        $intent_id,
                        (string) get_post_meta(
                            $subscription_id,
                            '_arraysubs_payment_action_intent_id',
                            true
                        )
                    )
                ) {
                    delete_post_meta($subscription_id, '_arraysubs_payment_action_url');
                    delete_post_meta($subscription_id, '_arraysubs_payment_action_intent_id');
                    delete_post_meta($subscription_id, '_arraysubs_payment_action_required_at');
                }

                $verified_order = wc_get_order($locked_order->get_id());
                if ($verified_order instanceof \WC_Order) {
                    $verified_order->read_meta_data(true);
                }
                if (
                    ! $verified_order instanceof \WC_Order
                    || '' !== (string) $verified_order->get_meta('_arraysubs_payment_action_intent_id', true)
                    || $intent_id === (string) $verified_order->get_meta('_arraysubs_pending_transaction_id', true)
                    || (
                        $retired_paid_sibling
                        && (
                            ! $verified_order->is_paid()
                            || ! hash_equals(
                                $paid_intent_id,
                                (string) $verified_order->get_meta('_stripe_intent_id', true)
                            )
                            || $intent_id === (string) $verified_order->get_meta(
                                self::RETIRING_AUTHENTICATION_INTENT_META,
                                true
                            )
                            || ChargeAttemptGuard::hasOpenAttempt($verified_order)
                            || $intent_id === ChargeAttemptGuard::attemptResult($verified_order)
                        )
                    )
                    || $intent_id === (string) get_post_meta(
                        $subscription_id,
                        '_arraysubs_payment_action_intent_id',
                        true
                    )
                ) {
                    return new \WP_Error(
                        'arraysubs_stripe_payment_action_cleanup_failed',
                        __('The paid Stripe verification context could not be cleared.', 'arraysubs')
                    );
                }

                return true;
            }
        );
    }

    /**
     * Cancel an exact zero-money PI (an authentication request or an ordinary
     * decline) left behind after Woo Stripe paid the same renewal with a
     * different canonical PaymentIntent.
     *
     * This recovery is intentionally narrower than ordinary action cleanup.
     * It requires the paid PI, both local action pointers, the charge-attempt
     * tuple, the order credential snapshot, and immutable provider metadata to
     * agree before Stripe is mutated. Ambiguous state remains untouched for
     * operator reconciliation.
     *
     * @return bool|\WP_Error True after conclusive provider cancellation,
     *                        false when this is not the paid-sibling shape.
     */
    private function retirePaidSiblingAuthenticationIntent(
        int $subscription_id,
        \WC_Order $order,
        string $paid_intent_id,
        string $action_intent_id
    ) {
        if (
            ! $order->is_paid()
            || 1 !== preg_match('/^pi_[A-Za-z0-9_\-]+$/D', $paid_intent_id)
            || 1 !== preg_match('/^pi_[A-Za-z0-9_\-]+$/D', $action_intent_id)
            || hash_equals($paid_intent_id, $action_intent_id)
            || ! hash_equals(
                $paid_intent_id,
                (string) $order->get_meta('_stripe_intent_id', true)
            )
        ) {
            return false;
        }

        $remote_intent = $this->stripeRetrieve(
            'payment_intents/' . rawurlencode($action_intent_id)
        );
        if (is_wp_error($remote_intent)) {
            return new \WP_Error(
                'arraysubs_stripe_paid_sibling_retrieve_failed',
                __('Stripe could not verify the stale renewal authentication request.', 'arraysubs')
            );
        }

        if (! $this->isPaidSiblingAuthenticationIntentScopeAuthorized(
            $subscription_id,
            $order,
            $paid_intent_id,
            $action_intent_id,
            $remote_intent
        )) {
            return new \WP_Error(
                'arraysubs_stripe_paid_sibling_binding_invalid',
                __('The stale Stripe authentication request does not have an exact paid-renewal binding.', 'arraysubs')
            );
        }

        $status = (string) ($remote_intent['status'] ?? '');
        // An authentication request, or a provider-proven zero-money intent
        // (an ordinary decline or an already-cancelled intent), can be retired.
        // Anything that moved or may still move money is left untouched.
        if (
            ! $this->isAuthenticationActionIntent($remote_intent)
            && ! $this->isProviderProvenTerminalZeroMoneyIntent($remote_intent)
        ) {
            return new \WP_Error(
                'arraysubs_stripe_paid_sibling_state_unsafe',
                __('The stale Stripe request is not a zero-money authentication state and was not changed.', 'arraysubs')
            );
        }

        $retiring_intent = (string) $order->get_meta(
            self::RETIRING_AUTHENTICATION_INTENT_META,
            true
        );
        if ('' === $retiring_intent) {
            $order->update_meta_data(
                self::RETIRING_AUTHENTICATION_INTENT_META,
                $action_intent_id
            );
            $order->save();
            $retiring_intent = (string) $order->get_meta(
                self::RETIRING_AUTHENTICATION_INTENT_META,
                true
            );
        }
        if (! hash_equals($action_intent_id, $retiring_intent)) {
            return new \WP_Error(
                'arraysubs_stripe_paid_sibling_retirement_not_saved',
                __('The stale Stripe authentication retirement marker could not be saved.', 'arraysubs')
            );
        }

        if ('canceled' !== $status) {
            // A transport error can occur after Stripe commits cancellation.
            // The authoritative read below, not this response, decides whether
            // local pointers may be retired.
            $this->stripeRequest(
                ['cancellation_reason' => 'abandoned'],
                'payment_intents/' . rawurlencode($action_intent_id) . '/cancel',
                'POST'
            );
        }

        $cancelled_intent = $this->stripeRetrieve(
            'payment_intents/' . rawurlencode($action_intent_id)
        );
        try {
            $order->get_data_store()->read($order);
            $order->read_meta_data(true);
        } catch (\Throwable $throwable) {
            return new \WP_Error(
                'arraysubs_stripe_paid_sibling_order_reload_failed',
                __('The paid renewal order could not be refreshed after Stripe cancellation.', 'arraysubs')
            );
        }

        if (
            is_wp_error($cancelled_intent)
            || 'canceled' !== (string) ($cancelled_intent['status'] ?? '')
            || ! $this->isProviderProvenTerminalZeroMoneyIntent($cancelled_intent)
            || ! $this->isPaidSiblingAuthenticationIntentScopeAuthorized(
                $subscription_id,
                $order,
                $paid_intent_id,
                $action_intent_id,
                $cancelled_intent
            )
        ) {
            return new \WP_Error(
                'arraysubs_stripe_paid_sibling_cancellation_unproven',
                __('Stripe did not conclusively prove zero-money cancellation of the stale authentication request.', 'arraysubs')
            );
        }

        PaymentLoggingService::logPaymentOnce(
            self::GATEWAY_SLUG,
            $subscription_id,
            sprintf(
                /* translators: %d: renewal order ID. */
                __('Cancelled a stale zero-money Stripe payment request after renewal order #%d was paid.', 'arraysubs'),
                $order->get_id()
            ),
            sprintf(
                'paid_sibling_authentication_retired|order:%d|intent:%s',
                $order->get_id(),
                $action_intent_id
            )
        );

        return true;
    }

    /**
     * Remember when the customer's own Pay-page attempt was first seen.
     *
     * A renewal attempt cancels an unfinished customer attempt only once it is
     * old enough to be abandoned (see resolveExistingIntent()). The first
     * sighting counts; later events for the same attempt do not move it.
     *
     * @param \WC_Order $order             Renewal order.
     * @param string    $intent_id         PaymentIntent the customer is confirming.
     * @param string    $payment_method_id Payment method on that PaymentIntent.
     * @return void
     */
    private function rememberCustomerAttempt(\WC_Order $order, string $intent_id, string $payment_method_id): void
    {
        $seen = explode('|', (string) $order->get_meta('_arraysubs_customer_attempt_seen', true));
        if (($seen[0] ?? '') === $intent_id && ($seen[1] ?? '') === $payment_method_id) {
            return;
        }

        $order->update_meta_data('_arraysubs_customer_attempt_seen', $intent_id . '|' . $payment_method_id . '|' . time());
        $order->save();
    }

    /**
     * Remember when the customer submits payment for a renewal on the Pay
     * page, from the classic form or the Store API.
     *
     * WooCommerce Stripe may start a new PaymentIntent for that payment, or
     * confirm one it created on an earlier visit, so the intent alone cannot
     * say when the customer was last there.
     *
     * @param \WC_Order|mixed $order Order being paid.
     * @return void
     */
    public function rememberPayPageSubmission($order): void
    {
        if (
            ! $order instanceof \WC_Order
            || 'yes' !== (string) $order->get_meta('_is_renewal_order', true)
            || $order->is_paid()
        ) {
            return;
        }

        $order->update_meta_data(self::CUSTOMER_PAY_STARTED_META, (string) time());
        $order->save();
    }

    /**
     * Hold the renewal's charge lock while the customer pays it with Stripe on
     * the classic Pay page, so an automatic attempt cannot charge the renewal
     * at the same moment. WooCommerce runs no payment after an error notice.
     *
     * @param \WC_Order|mixed $order Order being paid.
     * @return void
     */
    public function holdChargeLockForPayPage($order): void
    {
        // WooCommerce verified the Pay page nonce before this action.
        $gateway_id = isset($_POST['payment_method']) ? sanitize_key(wp_unslash($_POST['payment_method'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing

        if ($order instanceof \WC_Order && ! $this->holdPayPageChargeLock($order, $gateway_id)) {
            wc_add_notice($this->renewalChargeInProgressMessage(), 'error');
        }
    }

    /**
     * Hold the renewal's charge lock while the customer pays it with Stripe
     * through the Store API.
     *
     * @param mixed            $result  Response to short-circuit with, or null.
     * @param \WP_REST_Request $request Request.
     * @param string           $route   Route.
     * @param array            $handler Route handler.
     * @return mixed
     */
    public function holdChargeLockForStoreApiPayment($result, $request, $route = '', $handler = [])
    {
        unset($route, $handler);

        if (
            null !== $result
            || ! $request instanceof \WP_REST_Request
            || 'POST' !== strtoupper((string) $request->get_method())
            || 1 !== preg_match('#^/wc/store(?:/v1)?/checkout/(\d+)(?:/|$)#i', (string) $request->get_route(), $matches)
        ) {
            return $result;
        }

        $order = wc_get_order(absint($matches[1]));
        if ($order instanceof \WC_Order && ! $this->holdPayPageChargeLock($order, sanitize_key((string) $request->get_param('payment_method')))) {
            return new \WP_Error('arraysubs_renewal_charge_in_progress', $this->renewalChargeInProgressMessage(), ['status' => 409]);
        }

        return $result;
    }

    /**
     * Take the renewal's charge lock for the rest of a Stripe Pay-page request.
     *
     * The Pay-page stamp is written first, so an automatic attempt that finds
     * the lock taken knows the customer is paying and looks again later.
     *
     * @param \WC_Order $order      Order being paid.
     * @param string    $gateway_id Gateway the customer chose.
     * @return bool False when an automatic attempt holds the lock.
     */
    private function holdPayPageChargeLock(\WC_Order $order, string $gateway_id): bool
    {
        if (
            'yes' !== (string) $order->get_meta('_is_renewal_order', true)
            || $order->is_paid()
            || ! str_starts_with($gateway_id, self::GATEWAY_SLUG)
        ) {
            return true;
        }

        $this->rememberPayPageSubmission($order);

        if (! ChargeAttemptGuard::acquireChargeLock($order, self::PAY_PAGE_CHARGE_LOCK_TTL)) {
            return false;
        }

        add_action('shutdown', static function () use ($order): void {
            ChargeAttemptGuard::releaseChargeLock($order);
        }, 0);

        return true;
    }

    /**
     * What the customer sees when something else holds the renewal's charge
     * lock: an automatic attempt, the customer's own payment in another tab,
     * or a cancellation. It may be charging right now, or it stopped before
     * its outcome was known and is confirmed once the lock expires, so the
     * message neither names the holder nor promises a minute.
     *
     * @return string
     */
    private function renewalChargeInProgressMessage(): string
    {
        // Same wording as a refused payment for a renewal that is settling.
        return RenewalPaySettlementGuard::message();
    }

    /**
     * When the customer's attempt with this PaymentIntent and card was first
     * seen, or 0 when ArraySubs has not seen it.
     *
     * @param \WC_Order $order             Renewal order.
     * @param string    $intent_id         PaymentIntent ID.
     * @param string    $payment_method_id Payment method on that PaymentIntent.
     * @return int Unix timestamp.
     */
    private function customerAttemptSeenAt(\WC_Order $order, string $intent_id, string $payment_method_id): int
    {
        $seen = explode('|', (string) $order->get_meta('_arraysubs_customer_attempt_seen', true));

        return ($seen[0] ?? '') === $intent_id && ($seen[1] ?? '') === $payment_method_id
            ? (int) ($seen[2] ?? 0)
            : 0;
    }

    /**
     * Run the abandoned-attempt cleanup once WooCommerce records a payment.
     *
     * A success webhook can reach ArraySubs before WooCommerce marks the order
     * paid (bank debits settle later), and its redelivery is then a duplicate.
     *
     * @param int $order_id Paid order ID.
     * @return void
     */
    public function retireAbandonedAttemptAfterPayment($order_id): void
    {
        $order = wc_get_order(absint($order_id));
        if (! $order instanceof \WC_Order || ! self::ownsGatewayId((string) $order->get_payment_method())) {
            return;
        }

        $subscription_id = absint($order->get_meta('_subscription_id', true));
        $paid_intent_id  = (string) $order->get_meta('_stripe_intent_id', true);
        if ($subscription_id <= 0 || 1 !== preg_match('/^pi_[A-Za-z0-9_\-]+$/D', $paid_intent_id)) {
            return;
        }

        $this->retireAbandonedRenewalAttemptIntent($subscription_id, $order, $paid_intent_id);
    }

    /**
     * Cancel the renewal's own earlier PaymentIntent once the order was paid
     * with a different one.
     *
     * A customer can start authenticating a new card on the renewal's
     * PaymentIntent from the Pay page, abandon it, and pay another way. That
     * intent publishes no verification link, so the paid-sibling retirement
     * above never sees it; left open, a late authentication could still
     * collect a second payment. Only the exact zero-money intent the renewal
     * attempt created, for this order and subscription, is cancelled.
     *
     * @param int       $subscription_id Subscription ID.
     * @param \WC_Order $order           Paid renewal order.
     * @param string    $paid_intent_id  PaymentIntent that paid the order.
     * @return void
     */
    private function retireAbandonedRenewalAttemptIntent(int $subscription_id, \WC_Order $order, string $paid_intent_id): void
    {
        $attempt_intent_id = ChargeAttemptGuard::attemptResult($order);

        if (
            ! $order->is_paid()
            || 'yes' !== (string) $order->get_meta('_is_renewal_order', true)
            || 1 !== preg_match('/^pi_[A-Za-z0-9_\-]+$/D', $attempt_intent_id)
            || hash_equals($paid_intent_id, $attempt_intent_id)
            || '' !== (string) $order->get_meta('_arraysubs_payment_action_intent_id', true)
        ) {
            return;
        }

        $intent = $this->stripeRetrieve('payment_intents/' . rawurlencode($attempt_intent_id));
        if (is_wp_error($intent)) {
            return;
        }

        $metadata = is_array($intent['metadata'] ?? null) ? $intent['metadata'] : [];
        if (
            ! in_array((string) ($intent['status'] ?? ''), ['requires_action', 'requires_confirmation', 'requires_payment_method'], true)
            || 0 !== (int) ($intent['amount_received'] ?? -1)
            || 0 !== (int) ($intent['amount_capturable'] ?? -1)
            || ! in_array(strtolower((string) ($metadata['renewal'] ?? '')), ['1', 'true', 'yes'], true)
            || (int) ($metadata['order_id'] ?? 0) !== $order->get_id()
            || (int) ($metadata['subscription_id'] ?? 0) !== $subscription_id
        ) {
            return;
        }

        $cancelled = $this->stripeRequest(
            ['cancellation_reason' => 'abandoned'],
            'payment_intents/' . rawurlencode($attempt_intent_id) . '/cancel',
            'POST'
        );
        if (is_wp_error($cancelled) || 'canceled' !== (string) ($cancelled['status'] ?? '')) {
            return;
        }

        PaymentLoggingService::logPaymentOnce(
            self::GATEWAY_SLUG,
            $subscription_id,
            sprintf(
                /* translators: 1: Stripe PaymentIntent ID, 2: renewal order ID. */
                __('Cancelled the unfinished Stripe payment %1$s after renewal order #%2$d was paid another way.', 'arraysubs'),
                $attempt_intent_id,
                $order->get_id()
            ),
            sprintf('abandoned_attempt_retired|order:%d|intent:%s', $order->get_id(), $attempt_intent_id)
        );
    }

    /**
     * Prove the exact local/provider scope of a paid sibling authentication PI.
     *
     * @param array<string, mixed> $intent Retrieved Stripe PaymentIntent.
     */
    private function isPaidSiblingAuthenticationIntentScopeAuthorized(
        int $subscription_id,
        \WC_Order $order,
        string $paid_intent_id,
        string $action_intent_id,
        array $intent
    ): bool {
        $metadata   = is_array($intent['metadata'] ?? null) ? $intent['metadata'] : [];
        $linked_ids = array_values(array_unique(array_filter(array_map(
            'absint',
            PaymentMetaNormalizer::findSubscriptionIdsForOrder($order->get_id())
        ))));
        $owner_ids  = array_values(array_unique(array_filter(array_map(
            'absint',
            PaymentMetaNormalizer::findChargeOwnerSubscriptionIdsForOrder($order->get_id())
        ))));
        sort($linked_ids, SORT_NUMERIC);
        sort($owner_ids, SORT_NUMERIC);

        $order_action_url = (string) $order->get_meta('_arraysubs_payment_action_url', true);
        $subscription_action_url = (string) get_post_meta(
            $subscription_id,
            '_arraysubs_payment_action_url',
            true
        );
        $expected_action_url = esc_url_raw(
            add_query_arg(
                'wc-stripe-confirmation',
                1,
                $order->get_checkout_payment_url(false)
            )
        );
        $pending_order_id = absint(get_post_meta(
            $subscription_id,
            '_pending_renewal_order_id',
            true
        ));
        $retiring_intent = (string) $order->get_meta(
            self::RETIRING_AUTHENTICATION_INTENT_META,
            true
        );
        $attempt_customer = (string) $order->get_meta('_gateway_customer_id', true);
        $attempt_method   = (string) $order->get_meta('_gateway_payment_method_id', true);
        $remote_customer  = $this->extractStripeObjectId($intent['customer'] ?? '');
        $remote_method    = $this->extractPaymentIntentMethodId($intent);
        $remote_method_matches = '' !== $remote_method
            ? hash_equals($attempt_method, $remote_method)
            : (
                'canceled' === (string) ($intent['status'] ?? '')
                && $this->isProviderProvenTerminalZeroMoneyIntent($intent)
            );
        $transaction_id   = (string) $order->get_transaction_id();
        $charge_id        = (string) $order->get_meta('_stripe_charge_id', true);
        // A card charge is `ch_`; a bank debit is `py_`.
        $has_paid_reference = 1 === preg_match('/^(?:ch|py)_/', $charge_id)
            || 1 === preg_match('/^(?:ch|py)_/', $transaction_id)
            || hash_equals($paid_intent_id, $transaction_id);
        $customer_matches = function_exists('arraysubs_subscription_matches_order_customer')
            ? arraysubs_subscription_matches_order_customer($order, $subscription_id)
            : absint(get_post_meta($subscription_id, '_customer_id', true)) === (int) $order->get_customer_id();

        if (
            'payment_intent' !== (string) ($intent['object'] ?? '')
            || $action_intent_id !== (string) ($intent['id'] ?? '')
            || ! array_key_exists('amount_received', $intent)
            || ! array_key_exists('amount_capturable', $intent)
            || 0 !== (int) $intent['amount_received']
            || 0 !== (int) $intent['amount_capturable']
        ) {
            return false;
        }

        $charges = is_array($intent['charges']['data'] ?? null)
            ? $intent['charges']['data']
            : [];
        foreach ($charges as $charge) {
            if (
                is_array($charge)
                && (
                    ! empty($charge['paid'])
                    || 'succeeded' === (string) ($charge['status'] ?? '')
                    || (int) ($charge['amount_captured'] ?? 0) > 0
                )
            ) {
                return false;
            }
        }

        return $order->is_paid()
            && $has_paid_reference
            && 'yes' === (string) $order->get_meta('_is_renewal_order', true)
            && $subscription_id === absint($order->get_meta('_subscription_id', true))
            && in_array($subscription_id, $linked_ids, true)
            && [$subscription_id] === $owner_ids
            && $customer_matches
            && self::ownsGatewayId((string) $order->get_payment_method())
            && self::GATEWAY_SLUG === (string) $order->get_meta(ChargeAttemptGuard::META_ATTEMPT_GATEWAY, true)
            && ChargeAttemptGuard::hasOpenAttempt($order)
            && hash_equals($paid_intent_id, (string) $order->get_meta('_stripe_intent_id', true))
            && hash_equals($action_intent_id, ChargeAttemptGuard::attemptResult($order))
            && hash_equals(
                $action_intent_id,
                (string) $order->get_meta('_arraysubs_pending_transaction_id', true)
            )
            && hash_equals(
                $action_intent_id,
                (string) $order->get_meta('_arraysubs_payment_action_intent_id', true)
            )
            && hash_equals(
                $action_intent_id,
                (string) get_post_meta($subscription_id, '_arraysubs_payment_action_intent_id', true)
            )
            && '' !== (string) $order->get_meta('_arraysubs_payment_action_required_at', true)
            && arraysubs_site_urls_match($expected_action_url, $order_action_url)
            && hash_equals($order_action_url, $subscription_action_url)
            && (0 === $pending_order_id || $order->get_id() === $pending_order_id)
            && ('' === $retiring_intent || hash_equals($action_intent_id, $retiring_intent))
            && '' !== $attempt_customer
            && '' !== $attempt_method
            && hash_equals($attempt_customer, $remote_customer)
            && $remote_method_matches
            && in_array(strtolower((string) ($metadata['renewal'] ?? '')), ['1', 'true', 'yes'], true)
            && $order->get_id() === absint($metadata['order_id'] ?? 0)
            && $subscription_id === absint($metadata['subscription_id'] ?? 0)
            && arraysubs_is_this_site_url((string) ($metadata['site_url'] ?? ''))
            && self::toSmallestUnit((float) $order->get_total(), $order->get_currency()) === (int) ($intent['amount'] ?? -1)
            && hash_equals(strtolower($order->get_currency()), strtolower((string) ($intent['currency'] ?? '')));
    }
}
