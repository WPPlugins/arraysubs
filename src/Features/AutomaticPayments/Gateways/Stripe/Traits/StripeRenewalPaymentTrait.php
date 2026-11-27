<?php

/**
 * Stripe Renewal Payment Trait
 *
 * Split from StripeDelegate.php.
 *
 * @package ArraySubs\Features\AutomaticPayments\Gateways\Stripe\Traits
 */

namespace ArraySubs\Features\AutomaticPayments\Gateways\Stripe\Traits;

defined('ABSPATH') || exit;

use ArraySubs\Supports\Config;
use ArraySubs\Supports\GatewayMetaStore;
use ArraySubs\Features\AutomaticPayments\Services\ChargeAttemptGuard;
use ArraySubs\Features\AutomaticPayments\Services\MandateRegistry;
use ArraySubs\Features\AutomaticPayments\Services\PaymentLoggingService;
use ArraySubs\Features\AutomaticPayments\Services\PaymentMetaNormalizer;
use ArraySubs\Features\AutomaticPayments\Services\StripeAvailability;

trait StripeRenewalPaymentTrait
{
    /**
     * Payment method the current renewal attempt read under the gateway-meta
     * lock, the one it verified and charged.
     *
     * @var string
     */
    private string $attemptPaymentMethodId = '';

    public function processRenewalPayment(int $subscription_id, \WC_Order $order): array
    {
        if (! StripeAvailability::isAvailable() || ! class_exists('\WC_Stripe_API')) {
            return $this->buildFailure('stripe_unavailable', __('WooCommerce Stripe Gateway is not available.', 'arraysubs'));
        }

        // Stored-intent resolution, exhaustive reconciliation, terminal
        // cleanup, and any replacement create are one indivisible per-order
        // operation. Taking this lock only around the final wire request lets a
        // slower worker erase the newer worker's replacement PI with stale
        // order metadata before creating a second charge.
        $charge_lock_order = $order;
        if (! ChargeAttemptGuard::acquireChargeLock($charge_lock_order, self::RENEWAL_CHARGE_LOCK_TTL)) {
            // The customer may be paying this renewal on the Pay page right
            // now. Look again once that payment had time to finish, so a
            // payment that then fails does not leave the renewal unattended.
            $fresh = wc_get_order($order->get_id());
            if ($fresh instanceof \WC_Order) {
                $fresh->read_meta_data(true);
                $paying_since = (int) $fresh->get_meta(self::CUSTOMER_PAY_STARTED_META, true);
                if ($paying_since > time() - self::PAY_PAGE_CHARGE_LOCK_TTL) {
                    $this->queueRenewalAttempt($subscription_id, $paying_since + self::CUSTOMER_ATTEMPT_GRACE - time());
                }
            }

            return [
                'success'        => true,
                'status'         => 'pending',
                'transaction_id' => '',
                'message'        => __('Another process is already resolving this renewal payment. Awaiting its outcome.', 'arraysubs'),
                'raw'            => [],
            ];
        }

        try {
            if (! $this->refreshLockedRenewalOrder($order)) {
                return $this->buildFailure(
                    'renewal_order_reload_failed',
                    __('The renewal order could not be refreshed safely. No charge was attempted.', 'arraysubs')
                );
            }

            $this->attemptPaymentMethodId = '';
            $result = $this->processRenewalPaymentWhileLocked($subscription_id, $order);

            // Which method this attempt verified or charged, so the renewal
            // processor knows what failed: a card saved while the attempt ran
            // is the failed one only when the attempt read it.
            if ('' !== $this->attemptPaymentMethodId && ! isset($result['attempt_payment_method_id'])) {
                $result['attempt_payment_method_id'] = $this->attemptPaymentMethodId;
            }

            return $result;
        } finally {
            ChargeAttemptGuard::releaseChargeLock($charge_lock_order);
        }
    }

    /**
     * Resolve and, only when safe, charge a renewal while its order mutex is held.
     */
    private function processRenewalPaymentWhileLocked(int $subscription_id, \WC_Order $order): array
    {
        $binding_error = $this->validateLockedRenewalOrder($subscription_id, $order);
        if (is_wp_error($binding_error)) {
            return $this->buildFailure(
                sanitize_key($binding_error->get_error_code()),
                $binding_error->get_error_message()
            );
        }

        if ($order->is_paid()) {
            $transaction_id = (string) (
                $order->get_transaction_id()
                ?: $order->get_meta('_stripe_intent_id', true)
            );

            return [
                'success'        => true,
                'status'         => 'paid',
                'transaction_id' => $transaction_id,
                'message'        => __('Renewal order is already paid; no Stripe charge was attempted.', 'arraysubs'),
                'raw'            => [],
            ];
        }

        // Stripe already took this renewal's own payment, which the order does
        // not hold (detachTakenRenewalPayment()): the merchant decides about
        // it, and nothing charges the renewal again meanwhile.
        $taken = self::takenRenewalPayment($order);
        if ('' !== $taken) {
            return [
                'success'        => true,
                'status'         => 'pending',
                'transaction_id' => $taken,
                'message'        => __('Stripe already took a payment for this renewal that is not applied to the order yet. No new charge was attempted.', 'arraysubs'),
                'raw'            => [],
            ];
        }

        $meta = $this->getGatewayMeta($subscription_id);
        if ('' === $meta['customer_id'] || '' === $meta['payment_method_id']) {
            return $this->buildFailure('missing_credentials', __('Missing Stripe customer or payment method for renewal.', 'arraysubs'));
        }

        // Stored-intent short-circuit: a previous attempt already created a
        // PaymentIntent for this order (response was stored, or the request
        // died after the intent came back). Resolve THAT intent instead of
        // creating a new one — never mint a second charge for the cycle.
        $existing_intent_id = (string) $order->get_meta('_stripe_intent_id', true);
        if ('' !== $existing_intent_id) {
            $resolved = $this->resolveExistingIntent($subscription_id, $order, $existing_intent_id);
            if (null !== $resolved) {
                return $resolved;
            }
            // null = intent is conclusively dead; fall through to a fresh charge.

            // A payment-method update may have retired the old authentication
            // intent while this request was resolving it. Re-read the canonical
            // binding before constructing the replacement PaymentIntent so the
            // replacement never reuses the superseded customer or method.
            $meta = $this->getGatewayMeta($subscription_id);
            if ('' === $meta['customer_id'] || '' === $meta['payment_method_id']) {
                return $this->buildFailure('missing_credentials', __('Missing Stripe customer or payment method for renewal.', 'arraysubs'));
            }
        }

        // Reconcile-before-retry: an open charge attempt (marker written,
        // no transaction recorded) means a prior wire call may have charged
        // without us seeing the response. Ask Stripe before charging again.
        if (ChargeAttemptGuard::requireReconcileBeforeRetry($order)) {
            $verification = $this->verifyRecentChargeForOrder($subscription_id, $order);
            $this->clearUnresolvedSearchStamp($order, $verification);

            if (! empty($verification['charged'])) {
                $transaction_id = (string) ($verification['transaction_id'] ?? '');
                ChargeAttemptGuard::closeAttempt($order, $transaction_id);

                if (! $order->is_paid()) {
                    $order->add_order_note(sprintf(
                        /* translators: %s: transaction id */
                        __('Stripe reconciliation found this renewal was already charged (%s). Completing without a new charge.', 'arraysubs'),
                        $transaction_id
                    ));

                    if (!$this->completeVerifiedPaymentIntent($subscription_id, $order, (array) ($verification['raw'] ?? []), $transaction_id)) {
                        $this->markOrderPendingDeadline($order);

                        return [
                            'success'        => true,
                            'status'         => 'pending',
                            'transaction_id' => $transaction_id,
                            'message'        => __('Stripe reported a charge, but it did not match this renewal exactly.', 'arraysubs'),
                            'raw'            => (array) ($verification['raw'] ?? []),
                        ];
                    }
                }

                return [
                    'success'        => true,
                    'status'         => 'paid',
                    'transaction_id' => $transaction_id,
                    'message'        => __('Renewal was already charged by Stripe; reconciled without re-charging.', 'arraysubs'),
                    'raw'            => (array) ($verification['raw'] ?? []),
                ];
            }

            if (empty($verification['conclusive'])) {
                // Unknown is not permission to charge. Leave the attempt open,
                // give the reconcile sweep a deadline, search again in an hour,
                // and report pending.
                $this->markOrderPendingDeadline($order);
                $this->queueUnresolvedSearchRecheck($subscription_id, $order);

                return [
                    'success'        => true,
                    'status'         => 'pending',
                    'transaction_id' => '',
                    'message'        => __('Could not verify the outcome of a previous Stripe charge attempt. Awaiting reconciliation before any new charge.', 'arraysubs'),
                    'raw'            => (array) ($verification['raw'] ?? []),
                ];
            }

            $closed = $this->closeCustomerPayPageAttempts(
                $subscription_id,
                $order,
                (array) ($verification['customer_attempts'] ?? [])
            );
            if (null !== $closed) {
                return $closed;
            }

            // Conclusively not charged: close the stale attempt and advance
            // the idempotency sequence so the fresh charge mints a new key.
            ChargeAttemptGuard::closeAttempt($order, '');
            $this->bumpAttemptSequence($order);
        }

        $amount   = self::toSmallestUnit((float) $order->get_total(), $order->get_currency());
        $currency = strtolower($order->get_currency());

        if ($amount <= 0) {
            $this->prepareRenewalOrderMeta($order, $subscription_id, $meta);
            $order->payment_complete('renewal_zero_amount');
            return [
                'success'        => true,
                'status'         => 'paid',
                'transaction_id' => 'renewal_zero_amount',
                'message'        => __('Zero-amount renewal completed.', 'arraysubs'),
                'raw'            => [],
            ];
        }

        $return_url = $this->getAutomaticRenewalReturnUrl($order);
        if ('' === $return_url) {
            return $this->buildFailure(
                'renewal_return_url_invalid',
                __('Stripe renewal confirmation requires a valid return URL. No charge was attempted.', 'arraysubs')
            );
        }

        // The caller keeps the same per-order lock through credential refresh,
        // attempt persistence, provider create+confirm, and result handling.
            PaymentLoggingService::logPayment(
                self::GATEWAY_SLUG,
                $subscription_id,
                sprintf('Creating Stripe off-session renewal PaymentIntent for order #%d.', $order->get_id())
            );

            $intent     = null;
            $wire_result = GatewayMetaStore::withSubscriptionLock(
                $subscription_id,
                function () use (
                    $subscription_id,
                    $order,
                    $amount,
                    $currency,
                    $return_url,
                    &$meta,
                    &$intent
                ) {
                    // The gateway-meta lock is the same lock used by payment-
                    // method webhooks. Refresh after acquiring it, then keep
                    // verification, the immutable order snapshot, attempt
                    // persistence, and create+confirm in one serialized span.
                    clean_post_cache($subscription_id);
                    wp_cache_delete($subscription_id, 'post_meta');
                    $meta = $this->getGatewayMeta($subscription_id);
                    if ('' === $meta['customer_id'] || '' === $meta['payment_method_id']) {
                        return new \WP_Error(
                            'missing_credentials',
                            __('Missing Stripe customer or payment method for renewal.', 'arraysubs')
                        );
                    }

                    // The method this attempt verifies and charges.
                    $this->attemptPaymentMethodId = (string) $meta['payment_method_id'];

                    $verified_meta = $this->verifyAutomaticRenewalPaymentMethod(
                        $subscription_id,
                        $meta
                    );
                    if (is_wp_error($verified_meta)) {
                        return $verified_meta;
                    }
                    $meta = $verified_meta;
                    $this->prepareRenewalOrderMeta($order, $subscription_id, $meta);

                    $params = [
                        'amount'               => $amount,
                        'currency'             => $currency,
                        'customer'             => $meta['customer_id'],
                        'payment_method_types' => [$meta['payment_method_type']],
                        'off_session'          => 'true',
                        'confirm'              => 'true',
                        'return_url'           => $return_url,
                        'metadata'             => [
                            'order_id'        => $order->get_id(),
                            'subscription_id' => $subscription_id,
                            'renewal'         => 'true',
                            'site_url'        => arraysubs_get_site_identity_url(),
                        ],
                    ];
                    if (str_starts_with($meta['payment_method_id'], 'src_')) {
                        // Match Woo Stripe's official legacy Source request
                        // mapping; PI APIs receive src_* through `source`.
                        $params['source'] = $meta['payment_method_id'];
                    } else {
                        $params['payment_method'] = $meta['payment_method_id'];
                    }

                    $mandate_id = MandateRegistry::getMandateForSubscription($subscription_id);
                    // Stripe takes the mandate only at the top level of a
                    // confirmed PaymentIntent; under payment_method_options it
                    // rejects the whole request as an unknown parameter.
                    if ($mandate_id && in_array($meta['payment_method_type'], $this->mandate_methods, true)) {
                        $params['mandate'] = $mandate_id;
                    }

                    // Every earlier payment for this order has been ruled out by
                    // now, so a deadline left by an unreadable check must not keep
                    // pausing dunning. A charge that goes to processing sets a new one.
                    $order->delete_meta_data('_arraysubs_pending_deadline');
                    $order->delete_meta_data(self::SETTLING_INTENT_META);

                    // The marker and exact customer/method snapshot are durable
                    // before the wire call, while webhook credential mutation is
                    // still excluded by the gateway-meta advisory lock.
                    ChargeAttemptGuard::beginAttempt($order, self::GATEWAY_SLUG);

                    $intent = $this->stripeRequest(
                        $params,
                        'payment_intents',
                        'POST',
                        $this->idempotencyKey($order)
                    );

                    return true;
                }
            );

            if (is_wp_error($wire_result)) {
                return $this->buildFailure(
                    sanitize_key($wire_result->get_error_code()),
                    $wire_result->get_error_message(),
                    '',
                    (array) $wire_result->get_error_data()
                );
            }

            if (is_wp_error($intent)) {
                $error_data = (array) $intent->get_error_data();
                $pi         = $this->objectToArray($error_data['payment_intent'] ?? []);
                $pi_id      = (string) ($pi['id'] ?? '');

                if ('' !== $pi_id) {
                    $this->storeIntentMeta($order, $pi_id);
                    // A PaymentIntent exists at Stripe — record it as the
                    // attempt outcome so retries resolve it, never re-charge.
                    ChargeAttemptGuard::closeAttempt($order, $pi_id);
                }

                if (
                    'authentication_required' === ($error_data['code'] ?? '')
                    || 'authentication_required' === ($error_data['decline_code'] ?? '')
                    || 'requires_action' === ($pi['status'] ?? '')
                ) {
                    return $this->handleRequiresActionResult($subscription_id, $order, $pi ?: ['id' => $pi_id]);
                }

                if ('' === $pi_id && 'stripe_api_error' === $intent->get_error_code()) {
                    // Parsed Stripe API rejection with no intent created —
                    // conclusively no charge. Close the attempt and advance
                    // the sequence so the dunning retry mints a fresh key.
                    ChargeAttemptGuard::closeAttempt($order, '');
                    $this->bumpAttemptSequence($order);
                }
                // Transport-level errors ('stripe_exception', HTTP failures)
                // leave the attempt OPEN: the request may have reached
                // Stripe, so the retry must reconcile first — and if it
                // still charges, the unchanged idempotency key replays the
                // same intent within Stripe's 24h idempotency window.

                return $this->buildFailure(
                    $this->stripeFailureCode($error_data, 'stripe_api_error'),
                    $intent->get_error_message(),
                    $pi_id,
                    $error_data
                );
            }

            $intent    = $this->objectToArray($intent);
            $intent_id = (string) ($intent['id'] ?? '');
            if ('' !== $intent_id) {
                $this->storeIntentMeta($order, $intent_id);
                ChargeAttemptGuard::closeAttempt($order, $intent_id);
            }

            $status = (string) ($intent['status'] ?? '');
            if ('succeeded' === $status) {
                $charge_id      = $this->extractChargeIdFromIntent($intent);
                $transaction_id = $charge_id ?: $intent_id;

                if ('' !== $intent_id) {
                    $this->storeIntentMeta($order, $intent_id, $charge_id);
                }

                if (!$this->completeVerifiedPaymentIntent($subscription_id, $order, $intent, $transaction_id)) {
                    $this->markOrderPendingDeadline($order);

                    return [
                        'success'        => true,
                        'status'         => 'pending',
                        'transaction_id' => $transaction_id,
                        'message'        => __('Stripe created a payment, but its exact renewal binding could not be authorized.', 'arraysubs'),
                        'raw'            => $intent,
                    ];
                }
                $persisted = GatewayMetaStore::persist($subscription_id, ['_last_gateway_transaction_id' => $transaction_id]);
                if (is_wp_error($persisted)) {
                    $this->logGatewayMetaFailure($subscription_id, $persisted);
                    $this->scheduleGatewayMetaRepair($subscription_id, $order);
                }

                return [
                    'success'        => true,
                    'status'         => 'paid',
                    'transaction_id' => $transaction_id,
                    'message'        => __('Renewal charge completed by Stripe.', 'arraysubs'),
                    'raw'            => $intent,
                ];
            }

            if ('processing' === $status) {
                $persisted = GatewayMetaStore::persist($subscription_id, ['_last_gateway_transaction_id' => $intent_id]);
                if (is_wp_error($persisted)) {
                    $this->logGatewayMetaFailure($subscription_id, $persisted);
                    $this->scheduleGatewayMetaRepair($subscription_id, $order);
                }
                if ('' !== $intent_id) {
                    $order->update_meta_data(self::SETTLING_INTENT_META, $intent_id);
                }
                $this->markOrderPendingDeadline($order, $this->settlementWindowDays((string) $meta['payment_method_type']));
                return [
                    'success'        => true,
                    'status'         => 'pending',
                    'transaction_id' => $intent_id,
                    'message'        => __('Renewal charge submitted to Stripe; awaiting webhook confirmation.', 'arraysubs'),
                    'raw'            => $intent,
                ];
            }

            if (in_array($status, ['requires_action', 'requires_confirmation'], true)) {
                return $this->handleRequiresActionResult($subscription_id, $order, $intent);
            }

            if ('' !== $intent_id && ! $this->isProviderProvenTerminalZeroMoneyIntent($intent)) {
                return $this->buildExistingIntentPendingResult(
                    $order,
                    $intent_id,
                    sprintf(
                        /* translators: %s: Stripe PaymentIntent status. */
                        __('Stripe returned PaymentIntent status "%s"; its outcome is not provider-proven terminal and no replacement charge will be created.', 'arraysubs'),
                        $status ?: 'unknown'
                    ),
                    $intent
                );
            }

            $last_error = is_array($intent['last_payment_error'] ?? null)
                ? $intent['last_payment_error']
                : [];

            return $this->buildFailure(
                [] !== $last_error
                    ? $this->stripeFailureCode($last_error, 'unexpected_status')
                    : 'unexpected_status',
                '' !== (string) ($last_error['message'] ?? '')
                    ? (string) $last_error['message']
                    /* translators: %s: Stripe PaymentIntent status. */
                    : sprintf(__('Unexpected Stripe PaymentIntent status: %s', 'arraysubs'), $status ?: 'unknown'),
                $intent_id,
                $intent
            );
    }

    /**
     * Refresh one locked order from WooCommerce's authoritative data store.
     */
    private function refreshLockedRenewalOrder(\WC_Order $order): bool
    {
        try {
            $order->get_data_store()->read($order);
            $order->read_meta_data(true);
        } catch (\Throwable $throwable) {
            return false;
        }

        return $order->get_id() > 0;
    }

    /**
     * Authorize the fresh order snapshot before reading or replacing any PI.
     *
     * @return true|\WP_Error
     */
    private function validateLockedRenewalOrder(int $subscription_id, \WC_Order $order)
    {
        try {
            $linked_ids = PaymentMetaNormalizer::findSubscriptionIdsForOrder($order->get_id());
            $owner_ids  = PaymentMetaNormalizer::findChargeOwnerSubscriptionIdsForOrder($order->get_id());
        } catch (\Throwable $throwable) {
            return new \WP_Error(
                'renewal_order_binding_unreadable',
                __('The renewal order ownership could not be verified. No charge was attempted.', 'arraysubs')
            );
        }

        sort($linked_ids, SORT_NUMERIC);
        sort($owner_ids, SORT_NUMERIC);

        $amount = self::toSmallestUnit((float) $order->get_total(), $order->get_currency());
        $customer_matches = function_exists('arraysubs_subscription_matches_order_customer')
            ? arraysubs_subscription_matches_order_customer($order, $subscription_id)
            : absint(get_post_meta($subscription_id, '_customer_id', true)) === (int) $order->get_customer_id();

        if (
            $subscription_id <= 0
            || 'yes' !== (string) $order->get_meta('_is_renewal_order', true)
            || $subscription_id !== absint($order->get_meta('_subscription_id', true))
            || ! in_array($subscription_id, $linked_ids, true)
            || ($amount > 0 && [$subscription_id] !== $owner_ids)
            || ! $customer_matches
            // A renewal created before the subscription was canonicalised, or
            // one the customer re-stamped on the Pay page with a `stripe_<type>`
            // sub-gateway, is still this delegate's renewal; prepareRenewalOrderMeta()
            // re-stamps it to `stripe` before the charge.
            || ! self::ownsGatewayId((string) $order->get_payment_method())
            || $amount < 0
            || $order->has_status(['cancelled', 'refunded'])
        ) {
            return new \WP_Error(
                'renewal_order_binding_invalid',
                __('The fresh order is not one exact payable Stripe renewal for this subscription. No charge was attempted.', 'arraysubs')
            );
        }

        return true;
    }

    /**
     * Retry rules for this gateway's renewals.
     *
     * ArraySubs owns the billing clock here, so it owns dunning too: the ladder
     * comes from the store's own retry settings rather than being hardcoded. The
     * engine has to stay local — there is no provider Invoice object for a
     * provider-side retry service to act on — but the *shape* of the ladder is
     * the merchant's decision.
     *
     * @return array{enabled: bool, max_attempts: int, interval_seconds: int, intervals: array<int, int>}
     */
    public function getRetryConfig(): array
    {
        $settings = Config::get('settings.payment_retry', []);
        $settings = is_array($settings) ? $settings : [];

        $intervals = function_exists('arraysubs_normalize_retry_intervals')
            ? arraysubs_normalize_retry_intervals($settings['interval_hours'] ?? [24, 24, 24])
            : [DAY_IN_SECONDS, DAY_IN_SECONDS, DAY_IN_SECONDS];

        return [
            'enabled'              => true,
            'max_attempts'         => count($intervals),
            'interval_seconds'     => $intervals[0],
            'intervals'            => $intervals,
        ];
    }

    public function publishRetryConfigForSubscription(array $config, int $subscription_id): array
    {
        $slug = (string) get_post_meta($subscription_id, '_payment_gateway', true);
        return self::ownsGatewayId($slug) ? array_merge($config, $this->getRetryConfig()) : $config;
    }

    public function verifyRecentChargeForOrder(int $subscription_id, \WC_Order $order, array $context = []): array
    {
        // `conclusive` semantics: true only when Stripe positively answered
        // (the stored intent was retrieved, or the metadata-scoped list
        // search completed). false = we could not ask, and "couldn't ask" is
        // never permission to charge again.
        // A payment recorded as taken is not on the order (detachTakenRenewalPayment()).
        $stored_transaction_id = (string) (
            $order->get_meta('_stripe_intent_id', true)
            ?: self::takenRenewalPayment($order)
            ?: $order->get_meta('_arraysubs_pending_transaction_id', true)
        );
        $terminal_intent       = [];

        // A payment refunded in full after it was taken for this unpaid
        // renewal no longer pays it (releaseRefundedTakenRenewalPayment()).
        $refunded_taken = (string) $order->get_meta(self::REFUNDED_TAKEN_META, true);
        if ('' !== $refunded_taken && hash_equals($refunded_taken, $stored_transaction_id)) {
            $stored_transaction_id = '';
        }

        // The attempt marker may carry an intent id the response path never
        // persisted (worker death between wire and storeIntentMeta).
        if ('' === $stored_transaction_id) {
            $attempt_result = ChargeAttemptGuard::attemptResult($order);
            if ('' !== $attempt_result && ('' === $refunded_taken || ! hash_equals($refunded_taken, $attempt_result))) {
                $stored_transaction_id = $attempt_result;
            }
        }

        if ('' !== $stored_transaction_id) {
            $pi = $this->stripeRetrieve('payment_intents/' . rawurlencode($stored_transaction_id));
            if (! is_wp_error($pi)) {
                $remote_id = $this->extractStripeObjectId($pi['id'] ?? '');
                if (
                    'payment_intent' !== (string) ($pi['object'] ?? '')
                    || ! str_starts_with($remote_id, 'pi_')
                    || ! hash_equals($stored_transaction_id, $remote_id)
                ) {
                    return ['found' => true, 'charged' => false, 'conclusive' => false, 'transaction_id' => $stored_transaction_id, 'message' => 'Stripe returned an invalid stored PaymentIntent identity', 'raw' => $pi];
                }

                $status    = (string) ($pi['status'] ?? '');
                $charge_id = $this->extractChargeIdFromIntent($pi);
                if ('succeeded' === $status && '' !== $charge_id) {
                    $this->storeIntentMeta($order, (string) ($pi['id'] ?? $stored_transaction_id), $charge_id);
                }

                if ('succeeded' !== $status && ! $this->isProviderProvenTerminalZeroMoneyIntent($pi)) {
                    if (in_array($status, ['processing', 'requires_capture'], true)) {
                        $order->update_meta_data(self::SETTLING_INTENT_META, $remote_id);
                    }
                    $this->storeIntentMeta($order, $remote_id);

                    return [
                        'found'          => true,
                        'charged'        => false,
                        'conclusive'     => false,
                        'transaction_id' => $remote_id,
                        'message'        => sprintf('PaymentIntent %s remains nonterminal or its zero-money outcome is not proven (status: %s)', $remote_id, $status ?: 'unknown'),
                        'raw'            => $pi,
                    ];
                }

                if ('succeeded' === $status) {
                    return [
                        'found'          => true,
                        'charged'        => true,
                        'conclusive'     => true,
                        'transaction_id' => '' !== $charge_id
                            ? $charge_id
                            : (string) ($pi['id'] ?? $stored_transaction_id),
                        'message'        => sprintf('PaymentIntent %s status: %s', $stored_transaction_id, $status),
                        'raw'            => $pi,
                    ];
                }

                // This PI proves only its own zero-money terminal outcome.
                // Exhaust the exact order/customer metadata search before a
                // replacement may be authorized. It is no longer settling, so
                // the reconcile sweep frees a Pay page whose failure webhook
                // was lost.
                $this->forgetSettlingIntent($order, $remote_id);
                $terminal_intent = $pi;
            }
            // Retrieve failed — fall through to the metadata list search
            // rather than giving up.
        }

        return $this->searchPaymentIntentsForOrder($subscription_id, $order, $context, $terminal_intent);
    }

    /**
     * Search every PaymentIntent in the exact persisted attempt scope.
     *
     * @param array<string, mixed> $context         Verification controls.
     * @param array<string, mixed> $terminal_intent Referenced terminal PI, if already proven.
     * @return array<string, mixed>
     */
    private function searchPaymentIntentsForOrder(
        int $subscription_id,
        \WC_Order $order,
        array $context = [],
        array $terminal_intent = []
    ): array {
        $order_customer  = sanitize_text_field((string) $order->get_meta('_gateway_customer_id', true));
        $stripe_customer = sanitize_text_field((string) $order->get_meta('_stripe_customer_id', true));
        $refunded_taken  = (string) $order->get_meta(self::REFUNDED_TAKEN_META, true);

        if (
            '' !== $order_customer
            && '' !== $stripe_customer
            && ! hash_equals($order_customer, $stripe_customer)
        ) {
            return ['found' => ! empty($terminal_intent), 'charged' => false, 'conclusive' => false, 'transaction_id' => (string) ($terminal_intent['id'] ?? ''), 'message' => 'The persisted Stripe attempt customer snapshots disagree', 'raw' => $terminal_intent];
        }

        $customer_id = '' !== $order_customer ? $order_customer : $stripe_customer;
        if (1 !== preg_match('/^cus_[A-Za-z0-9_]+$/D', $customer_id)) {
            return ['found' => ! empty($terminal_intent), 'charged' => false, 'conclusive' => false, 'transaction_id' => (string) ($terminal_intent['id'] ?? ''), 'message' => 'No exact order-attempt Stripe customer is available for conclusive verification', 'raw' => $terminal_intent];
        }

        $attempt_gateway = sanitize_key((string) $order->get_meta(ChargeAttemptGuard::META_ATTEMPT_GATEWAY, true));
        if ('' !== $attempt_gateway && self::GATEWAY_SLUG !== $attempt_gateway) {
            return ['found' => ! empty($terminal_intent), 'charged' => false, 'conclusive' => false, 'transaction_id' => (string) ($terminal_intent['id'] ?? ''), 'message' => 'The persisted charge attempt belongs to another gateway', 'raw' => $terminal_intent];
        }

        $cutoff_candidates = [];
        $attempt_at        = trim((string) $order->get_meta(ChargeAttemptGuard::META_ATTEMPT_AT, true));
        if ('' !== $attempt_at) {
            $attempt_date   = \DateTimeImmutable::createFromFormat(
                '!Y-m-d H:i:s',
                $attempt_at,
                new \DateTimeZone('UTC')
            );
            $attempt_errors = \DateTimeImmutable::getLastErrors();
            if (
                $attempt_date instanceof \DateTimeImmutable
                && (
                    false === $attempt_errors
                    || (0 === $attempt_errors['warning_count'] && 0 === $attempt_errors['error_count'])
                )
            ) {
                $attempt_timestamp = $attempt_date->getTimestamp();
                if ($attempt_timestamp > 0 && $attempt_timestamp <= time() + 300) {
                    $cutoff_candidates[] = $attempt_timestamp;
                }
            }
        }

        try {
            $order_created = $order->get_date_created();
            if ($order_created instanceof \DateTimeInterface) {
                $order_timestamp = $order_created->getTimestamp();
                if ($order_timestamp > 0 && $order_timestamp <= time() + 300) {
                    $cutoff_candidates[] = $order_timestamp;
                }
            }
        } catch (\Throwable $throwable) {
            // A valid persisted attempt timestamp above remains sufficient.
        }

        if ([] === $cutoff_candidates) {
            return ['found' => ! empty($terminal_intent), 'charged' => false, 'conclusive' => false, 'transaction_id' => (string) ($terminal_intent['id'] ?? ''), 'message' => 'No trustworthy persisted attempt or order creation timestamp is available', 'raw' => $terminal_intent];
        }

        // Widen to the earliest persisted boundary plus clock-skew allowance.
        // Explicit context may widen farther, but can never hide an old attempt.
        $created_after = max(1, min($cutoff_candidates) - 300);
        if (isset($context['window_seconds'])) {
            $created_after = max(
                1,
                min(
                    $created_after,
                    time() - max(1, absint($context['window_seconds']))
                )
            );
        }

        $expected_amount   = self::toSmallestUnit((float) $order->get_total(), $order->get_currency());
        $expected_currency = strtolower((string) $order->get_currency());
        $max_pages      = max(
            1,
            min(self::RECONCILIATION_MAX_PAGES, absint($context['max_pages'] ?? self::RECONCILIATION_MAX_PAGES))
        );
        $starting_after    = '';
        $seen_cursors      = [];
        $pending_match     = null;
        $customer_attempts = [];

        for ($page = 1; $page <= $max_pages; $page++) {
            $params = [
                'customer' => $customer_id,
                'created'  => ['gte' => $created_after],
                'limit'    => self::RECONCILIATION_PAGE_SIZE,
            ];
            if ('' !== $starting_after) {
                $params['starting_after'] = $starting_after;
            }

            $list = $this->stripeRequest($params, 'payment_intents', 'GET');
            if (is_wp_error($list)) {
                return ['found' => null !== $pending_match || ! empty($terminal_intent), 'charged' => false, 'conclusive' => false, 'transaction_id' => (string) ($pending_match['id'] ?? $terminal_intent['id'] ?? ''), 'message' => 'Stripe verification page failed: ' . $list->get_error_message(), 'raw' => (array) ($pending_match ?? $terminal_intent)];
            }

            if (! isset($list['data']) || ! is_array($list['data'])) {
                return ['found' => null !== $pending_match, 'charged' => false, 'conclusive' => false, 'transaction_id' => (string) ($pending_match['id'] ?? ''), 'message' => 'Stripe verification returned a malformed page', 'raw' => $list];
            }
            if (! array_key_exists('has_more', $list) || ! is_bool($list['has_more'])) {
                return ['found' => null !== $pending_match, 'charged' => false, 'conclusive' => false, 'transaction_id' => (string) ($pending_match['id'] ?? ''), 'message' => 'Stripe verification returned a missing or malformed has_more value', 'raw' => $list];
            }

            $page_data = $list['data'];
            $has_more  = $list['has_more'];
            if ([] === $page_data && $has_more) {
                return ['found' => null !== $pending_match, 'charged' => false, 'conclusive' => false, 'transaction_id' => (string) ($pending_match['id'] ?? ''), 'message' => 'Stripe verification pagination ended on an empty page with has_more=true', 'raw' => $list];
            }

            foreach ($page_data as $pi) {
                if (! is_array($pi)) {
                    return ['found' => null !== $pending_match, 'charged' => false, 'conclusive' => false, 'transaction_id' => (string) ($pending_match['id'] ?? ''), 'message' => 'Stripe verification returned a malformed PaymentIntent row', 'raw' => $list];
                }

                $pi_id = $this->extractStripeObjectId($pi['id'] ?? '');
                if (
                    'payment_intent' !== (string) ($pi['object'] ?? '')
                    || ! str_starts_with($pi_id, 'pi_')
                ) {
                    return ['found' => null !== $pending_match, 'charged' => false, 'conclusive' => false, 'transaction_id' => (string) ($pending_match['id'] ?? ''), 'message' => 'Stripe verification returned an invalid PaymentIntent identity', 'raw' => $pi];
                }

                // Refunded in full after it was taken for this unpaid renewal:
                // it no longer pays the renewal.
                if ('' !== $refunded_taken && hash_equals($refunded_taken, $pi_id)) {
                    continue;
                }

                $pi_customer = $this->extractStripeObjectId($pi['customer'] ?? '');
                if ('' === $pi_customer || ! hash_equals($customer_id, $pi_customer)) {
                    return ['found' => null !== $pending_match || ! empty($terminal_intent), 'charged' => false, 'conclusive' => false, 'transaction_id' => (string) ($pending_match['id'] ?? $terminal_intent['id'] ?? ''), 'message' => 'Stripe verification returned a PaymentIntent outside the exact attempt customer scope', 'raw' => $pi];
                }

                // The customer's own Pay-page payments for this renewal. One
                // that took or holds money rules out a replacement; an open
                // one must be closed before a replacement is created.
                if ($this->isCustomerPayPageIntent($subscription_id, $order, $pi)) {
                    if ($this->isOpenZeroMoneyIntent($pi)) {
                        $customer_attempts[] = $pi;
                    } elseif (! $this->isProviderProvenTerminalZeroMoneyIntent($pi) && null === $pending_match) {
                        $pending_match = $pi;
                    }
                    continue;
                }

                $metadata = is_array($pi['metadata'] ?? null) ? $pi['metadata'] : [];
                if (
                    (string) ($metadata['order_id'] ?? '') !== (string) $order->get_id()
                    || (string) ($metadata['subscription_id'] ?? '') !== (string) $subscription_id
                ) {
                    continue;
                }

                if (
                    ! in_array(strtolower((string) ($metadata['renewal'] ?? '')), ['1', 'true', 'yes'], true)
                    || ! arraysubs_is_this_site_url((string) ($metadata['site_url'] ?? ''))
                    || $expected_amount !== (int) ($pi['amount'] ?? -1)
                    || ! hash_equals($expected_currency, strtolower((string) ($pi['currency'] ?? '')))
                ) {
                    return ['found' => true, 'charged' => false, 'conclusive' => false, 'transaction_id' => $pi_id, 'message' => 'A Stripe PaymentIntent claiming this renewal has incomplete or contradictory scope', 'raw' => $pi];
                }

                $pi_status = (string) ($pi['status'] ?? '');

                if ('succeeded' === $pi_status) {
                    $charge_id = $this->extractChargeIdFromIntent($pi);
                    $this->storeIntentMeta($order, $pi_id, $charge_id);

                    return [
                        'found'          => true,
                        'charged'        => true,
                        'conclusive'     => true,
                        'transaction_id' => $charge_id ?: $pi_id,
                        'message'        => sprintf('Found succeeded Stripe PaymentIntent %s for order #%d', $pi_id, $order->get_id()),
                        'raw'            => $pi,
                    ];
                }

                if ($this->isProviderProvenTerminalZeroMoneyIntent($pi)) {
                    // A later page may contain another attempt that succeeded.
                    continue;
                }

                if (null === $pending_match) {
                    $pending_match = $pi;
                    if (in_array($pi_status, ['processing', 'requires_capture'], true)) {
                        $order->update_meta_data(self::SETTLING_INTENT_META, $pi_id);
                    }
                    $this->storeIntentMeta($order, $pi_id);
                }
            }

            if (! $has_more) {
                if (null !== $pending_match) {
                    return [
                        'found'          => true,
                        'charged'        => false,
                        'conclusive'     => false,
                        'transaction_id' => (string) ($pending_match['id'] ?? ''),
                        'message'        => sprintf('A matching Stripe PaymentIntent remains nonterminal or has an unproven outcome (status: %s)', (string) ($pending_match['status'] ?? 'unknown')),
                        'raw'            => $pending_match,
                    ];
                }

                return ['found' => ! empty($terminal_intent), 'charged' => false, 'conclusive' => true, 'transaction_id' => (string) ($terminal_intent['id'] ?? ''), 'message' => 'No matching successful PaymentIntent found after exhaustive pagination', 'raw' => $terminal_intent, 'customer_attempts' => $customer_attempts];
            }

            if ($page >= $max_pages) {
                return ['found' => null !== $pending_match, 'charged' => false, 'conclusive' => false, 'transaction_id' => (string) ($pending_match['id'] ?? ''), 'message' => 'Stripe verification reached its safe pagination bound before exhaustion', 'raw' => (array) ($pending_match ?? $list)];
            }

            $last_row = end($page_data);
            $cursor   = is_array($last_row)
                ? $this->extractStripeObjectId($last_row['id'] ?? '')
                : '';
            if ('' === $cursor || isset($seen_cursors[$cursor])) {
                return ['found' => null !== $pending_match, 'charged' => false, 'conclusive' => false, 'transaction_id' => (string) ($pending_match['id'] ?? ''), 'message' => 'Stripe verification returned an invalid or repeated pagination cursor', 'raw' => $list];
            }

            $seen_cursors[$cursor] = true;
            $starting_after        = $cursor;
        }

        return ['found' => null !== $pending_match, 'charged' => false, 'conclusive' => false, 'transaction_id' => (string) ($pending_match['id'] ?? ''), 'message' => 'Stripe verification did not exhaust the bounded result set', 'raw' => (array) ($pending_match ?? [])];
    }

    /**
     * Prepare renewal order meta before creating the PaymentIntent.
     *
     * @param \WC_Order $order           Renewal order.
     * @param int       $subscription_id Subscription ID.
     * @param array     $meta            Gateway meta.
     * @return void
     */
    private function prepareRenewalOrderMeta(\WC_Order $order, int $subscription_id, array $meta): void
    {
        $order->set_payment_method(self::GATEWAY_SLUG);
        $order->set_payment_method_title($this->getGatewayTitle());
        $order->update_meta_data('_payment_gateway', self::GATEWAY_SLUG);
        $order->update_meta_data('_gateway_customer_id', $meta['customer_id']);
        $order->update_meta_data('_gateway_payment_method_id', $meta['payment_method_id']);
        $order->update_meta_data('_stripe_customer_id', $meta['customer_id']);
        $order->update_meta_data('_stripe_source_id', $meta['payment_method_id']);
        $order->update_meta_data('_stripe_upe_payment_type', $meta['payment_method_type']);

        $mandate_id = MandateRegistry::getMandateForSubscription($subscription_id);
        if ($mandate_id && in_array($meta['payment_method_type'], $this->mandate_methods, true)) {
            $order->update_meta_data('_stripe_mandate_id', $mandate_id);
        }

        $order->save();
    }

    /**
     * Store Stripe PaymentIntent and charge IDs on the renewal order.
     *
     * @param \WC_Order $order     Order.
     * @param string    $intent_id Intent ID.
     * @param string    $charge_id Charge ID.
     * @return void
     */
    private function storeIntentMeta(\WC_Order $order, string $intent_id, string $charge_id = ''): void
    {
        // A payment recorded as taken stays off the unpaid order it could
        // not pay, until the order is marked paid (detachTakenRenewalPayment()).
        if (
            '' !== $intent_id
            && hash_equals((string) $order->get_meta(self::PAID_AFTER_ORDER_META, true), $intent_id)
            && ! $order->is_paid()
            && null === $order->get_date_paid('edit')
        ) {
            if ($this->detachTakenRenewalPayment($order, $intent_id, $charge_id)) {
                $order->save();
            }

            return;
        }

        $order->update_meta_data('_stripe_intent_id', sanitize_text_field($intent_id));
        $order->update_meta_data('_arraysubs_pending_transaction_id', sanitize_text_field($intent_id));

        if ('' !== $charge_id) {
            $order->set_transaction_id(sanitize_text_field($charge_id));
            $order->update_meta_data('_stripe_charge_id', sanitize_text_field($charge_id));
            $order->update_meta_data('_stripe_charge_captured', 'yes');
            $order->update_meta_data('_last_gateway_transaction_id', sanitize_text_field($charge_id));
        } else {
            $order->update_meta_data('_last_gateway_transaction_id', sanitize_text_field($intent_id));
        }

        $order->save();
    }

    /**
     * Resolve and persist a Stripe charge ID on an order if it only has a PaymentIntent ID.
     *
     * @param \WC_Order $order Order to normalize.
     * @return string Resolved charge ID, or empty string.
     */
    private function ensureStripeChargeTransactionForOrder(\WC_Order $order): string
    {
        $transaction_id = (string) $order->get_transaction_id();
        if (self::isStripeChargeId($transaction_id)) {
            if ('' === (string) $order->get_meta('_stripe_charge_id', true)) {
                $order->update_meta_data('_stripe_charge_id', sanitize_text_field($transaction_id));
            }

            $order->update_meta_data('_stripe_charge_captured', 'yes');
            $order->save();

            return $transaction_id;
        }

        $stored_charge_id = (string) $order->get_meta('_stripe_charge_id', true);
        if (self::isStripeChargeId($stored_charge_id)) {
            $order->set_transaction_id(sanitize_text_field($stored_charge_id));
            $order->update_meta_data('_stripe_charge_captured', 'yes');
            $order->update_meta_data('_last_gateway_transaction_id', sanitize_text_field($stored_charge_id));
            $order->save();

            return $stored_charge_id;
        }

        $intent_id = (string) (
            $order->get_meta('_stripe_intent_id', true)
            ?: $order->get_meta('_arraysubs_pending_transaction_id', true)
            ?: $order->get_meta('_last_gateway_transaction_id', true)
            ?: $transaction_id
        );

        if (!str_starts_with($intent_id, 'pi_')) {
            return '';
        }

        $intent = $this->stripeRetrieve('payment_intents/' . rawurlencode($intent_id));
        if (is_wp_error($intent)) {
            return '';
        }

        $charge_id = $this->extractChargeIdFromIntent($intent);
        if ('' === $charge_id) {
            return '';
        }

        $this->storeIntentMeta($order, (string) ($intent['id'] ?? $intent_id), $charge_id);

        return $charge_id;
    }

    /**
     * Extract a Stripe Charge ID from a PaymentIntent payload.
     *
     * @param array<string, mixed> $intent PaymentIntent payload.
     * @return string Charge ID, or empty string.
     */
    private function extractChargeIdFromIntent(array $intent): string
    {
        $latest_charge = $intent['latest_charge'] ?? '';

        if (is_string($latest_charge) && self::isStripeChargeId($latest_charge)) {
            return sanitize_text_field($latest_charge);
        }

        if (is_array($latest_charge) && isset($latest_charge['id']) && self::isStripeChargeId((string) $latest_charge['id'])) {
            return sanitize_text_field((string) $latest_charge['id']);
        }

        $charge = $intent['charges']['data'][0] ?? null;
        if (is_array($charge) && isset($charge['id']) && self::isStripeChargeId((string) $charge['id'])) {
            return sanitize_text_field((string) $charge['id']);
        }

        return '';
    }

    /**
     * Whether a value is a Stripe charge ID: a card charge (`ch_`) or a bank
     * debit (`py_`, as SEPA Direct Debit and ACH charges are reported).
     *
     * @param string $value Candidate ID.
     * @return bool
     */
    private static function isStripeChargeId(string $value): bool
    {
        return 1 === preg_match('/^(?:ch|py)_[A-Za-z0-9_\-]+$/D', $value);
    }
}
