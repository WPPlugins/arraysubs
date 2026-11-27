<?php

/**
 * Provider Payment Completion
 *
 * @package ArraySubs\Features\AutomaticPayments\Services
 */

namespace ArraySubs\Features\AutomaticPayments\Services;

defined('ABSPATH') || exit;

use ArraySubs\Supports\ActionScheduler;
use ArraySubs\Supports\GatewayMetaStore;

/**
 * Authorizes provider payment evidence before completing a renewal order.
 */
final class ProviderPaymentCompletion
{
    /**
     * This is a stateless helper, not a hooked service.
     *
     * @var bool
     */
    public static $loadable = false;

    /**
     * Complete the exact initial or renewal order named by authenticated
     * provider data.
     *
     * Evidence must already be normalized to major currency units.
     *
     * @param int       $subscription_id Subscription post ID.
     * @param \WC_Order $order           Candidate renewal order.
     * @param array     $evidence        Normalized provider evidence.
     * @return array{success: bool, completed: bool, transaction_id: string, error_code: string}
     */
    public static function complete(int $subscription_id, \WC_Order $order, array $evidence): array
    {
        $transaction_id = sanitize_text_field((string) ($evidence['transaction_id'] ?? ''));

        if (
            $subscription_id <= 0
            || $order->get_id() <= 0
            || '' === $transaction_id
            || GatewayMetaStore::isDetached($subscription_id)
            || !self::matches($subscription_id, $order, $evidence)
        ) {
            return self::failure('provider_payment_binding_invalid');
        }

        // The lifecycle mutex is always outermost. Canonical cancellation,
        // renewal processing, and provider webhooks therefore cannot race a
        // status/pending-cancel transition against payment completion.
        if (!ActionScheduler::acquireLock(ActionScheduler::HOOK_SUBSCRIPTION_MUTATION, [$subscription_id])) {
            return self::failure('provider_payment_subscription_lock_busy');
        }

        try {
            self::refreshSubscriptionState($subscription_id);
            if (
                GatewayMetaStore::isDetached($subscription_id)
                || !self::lifecycleAllowsPayment($subscription_id, $evidence)
            ) {
                return self::failure('provider_payment_lifecycle_blocked');
            }

            if (!ActionScheduler::acquireLock(ActionScheduler::HOOK_GATEWAY_ORDER_PAYMENT, [$order->get_id()])) {
                return self::failure('provider_payment_lock_busy');
            }

            try {
                self::refreshSubscriptionState($subscription_id);
                $fresh_order = self::reloadOrder($order->get_id());

                if (
                    GatewayMetaStore::isDetached($subscription_id)
                    || !self::lifecycleAllowsPayment($subscription_id, $evidence)
                    || ! $fresh_order instanceof \WC_Order
                    || !self::matches($subscription_id, $fresh_order, $evidence)
                    || !self::transactionIsUniqueToOrder($fresh_order, $transaction_id)
                ) {
                    return self::failure('provider_payment_binding_changed');
                }

                if ($fresh_order->is_paid()) {
                    return hash_equals((string) $fresh_order->get_transaction_id(), $transaction_id)
                        ? self::success($transaction_id)
                        : self::failure('provider_payment_transaction_conflict');
                }

                $zero_total = 0.0 === (float) wc_format_decimal(
                    $fresh_order->get_total(),
                    wc_get_price_decimals()
                );
                if (
                    (
                        !$fresh_order->needs_payment()
                        && !$zero_total
                        && !self::isOrderOwnSettlingPayment($fresh_order, $evidence)
                    )
                    || $fresh_order->has_status(['cancelled', 'refunded'])
                ) {
                    return self::failure('provider_payment_order_not_payable');
                }

                // Repeat immediately before the monetary state mutation. A
                // partial detach writes its tombstone first, so this also
                // blocks delayed callbacks while stale routing keys remain.
                self::refreshSubscriptionState($subscription_id);
                if (
                    GatewayMetaStore::isDetached($subscription_id)
                    || !self::lifecycleAllowsPayment($subscription_id, $evidence)
                ) {
                    return self::failure('provider_payment_lifecycle_blocked');
                }

                $fresh_order->payment_complete($transaction_id);
                $verified_order = self::reloadOrder($fresh_order->get_id());

                if (
                    ! $verified_order instanceof \WC_Order
                    || ! $verified_order->is_paid()
                    || !hash_equals((string) $verified_order->get_transaction_id(), $transaction_id)
                ) {
                    return self::failure('provider_payment_completion_failed');
                }

                return self::success($transaction_id);
            } finally {
                ActionScheduler::releaseLock(ActionScheduler::HOOK_GATEWAY_ORDER_PAYMENT, [$order->get_id()]);
            }
        } finally {
            ActionScheduler::releaseLock(ActionScheduler::HOOK_SUBSCRIPTION_MUTATION, [$subscription_id]);
        }
    }

    /**
     * Verify every local/provider identity and monetary field.
     *
     * @param int       $subscription_id Subscription post ID.
     * @param \WC_Order $order           Candidate order.
     * @param array     $evidence        Normalized provider evidence.
     * @return bool
     */
    private static function matches(int $subscription_id, \WC_Order $order, array $evidence): bool
    {
        $subscription = arraysubs_get_subscription($subscription_id);

        if (! $subscription instanceof \WP_Post || 'arraysubs_data' !== $subscription->post_type) {
            return false;
        }

        if (
            (int) ($evidence['order_id'] ?? 0) !== $order->get_id()
            || (int) ($evidence['subscription_id'] ?? 0) !== $subscription_id
        ) {
            return false;
        }

        $order_type = sanitize_key((string) ($evidence['order_type'] ?? 'renewal'));
        $linked_ids = PaymentMetaNormalizer::findSubscriptionIdsForOrder($order->get_id());
        $allowed_linked_ids = self::normalizeSubscriptionIds(
            (array) ($evidence['allowed_linked_subscription_ids'] ?? [$subscription_id])
        );
        $charge_owner_ids = PaymentMetaNormalizer::findChargeOwnerSubscriptionIdsForOrder(
            $order->get_id()
        );
        $billing_owner_ids = self::normalizeSubscriptionIds(
            (array) ($evidence['billing_owner_subscription_ids'] ?? [$subscription_id])
        );
        $billing_owner_mode = sanitize_key((string) (
            $evidence['billing_owner_mode'] ?? 'positive'
        ));
        sort($linked_ids, SORT_NUMERIC);
        sort($allowed_linked_ids, SORT_NUMERIC);
        sort($charge_owner_ids, SORT_NUMERIC);
        sort($billing_owner_ids, SORT_NUMERIC);

        if (
            [$subscription_id] !== $billing_owner_ids
            || ! in_array($subscription_id, $allowed_linked_ids, true)
            || $linked_ids !== $allowed_linked_ids
        ) {
            return false;
        }

        if ('positive' === $billing_owner_mode) {
            if ([$subscription_id] !== $charge_owner_ids) {
                return false;
            }
        } elseif ('zero_trial' === $billing_owner_mode) {
            if (
                ! empty($charge_owner_ids)
                || 'initial' !== $order_type
                || 0.0 !== (float) wc_format_decimal(
                    $order->get_total(),
                    wc_get_price_decimals()
                )
                || (int) get_post_meta($subscription_id, '_trial_length', true) <= 0
                || ! in_array(
                    sanitize_key((string) get_post_meta(
                        $subscription_id,
                        '_trial_period',
                        true
                    )),
                    ['day', 'week', 'month', 'year'],
                    true
                )
                || 0.0 !== (float) get_post_meta($subscription_id, '_signup_fee', true)
                || 'arraysubs-trial' !== (string) get_post_status($subscription_id)
            ) {
                return false;
            }
        } else {
            return false;
        }

        if ('renewal' === $order_type) {
            if (
                'yes' !== (string) $order->get_meta('_is_renewal_order', true)
                || (int) $order->get_meta('_subscription_id', true) !== $subscription_id
            ) {
                return false;
            }
        } elseif (
            'initial' !== $order_type
            || 'yes' === (string) $order->get_meta('_is_renewal_order', true)
            || PaymentMetaNormalizer::findOrderForSubscription($subscription_id, 'initial') !== $order->get_id()
        ) {
            return false;
        }

        $allowed_order_gateways = array_values(array_unique(array_filter(array_map(
            'sanitize_key',
            (array) ($evidence['allowed_order_gateways'] ?? [])
        ))));
        $allowed_subscription_gateways = array_values(array_unique(array_filter(array_map(
            'sanitize_key',
            (array) ($evidence['allowed_subscription_gateways'] ?? $allowed_order_gateways)
        ))));

        if (
            empty($allowed_order_gateways)
            || !in_array(sanitize_key((string) $order->get_payment_method()), $allowed_order_gateways, true)
            || !in_array(
                sanitize_key((string) get_post_meta($subscription_id, '_payment_gateway', true)),
                $allowed_subscription_gateways,
                true
            )
        ) {
            return false;
        }

        if (!arraysubs_is_this_site_url((string) ($evidence['site_url'] ?? ''))) {
            return false;
        }

        $currency = strtoupper((string) ($evidence['currency'] ?? ''));
        if ('' === $currency || !hash_equals(strtoupper((string) $order->get_currency()), $currency)) {
            return false;
        }

        $decimals        = wc_get_price_decimals();
        $expected_amount = wc_format_decimal($order->get_total(), $decimals);
        $provider_amount = wc_format_decimal((string) ($evidence['amount'] ?? ''), $decimals);
        if ('' === $provider_amount || !hash_equals($expected_amount, $provider_amount)) {
            return false;
        }

        $local_customer_id = (int) get_post_meta($subscription_id, '_customer_id', true);
        $order_customer_id = (int) $order->get_customer_id();
        if ($local_customer_id > 0 && $order_customer_id > 0 && $local_customer_id !== $order_customer_id) {
            return false;
        }

        $remote_customer = (string) ($evidence['remote_customer_id'] ?? '');
        $stored_customer = (string) get_post_meta($subscription_id, '_gateway_customer_id', true);
        $remote_key      = sanitize_key((string) ($evidence['remote_binding_key'] ?? ''));
        $remote_value    = (string) ($evidence['remote_binding_value'] ?? '');
        $remote_proven   = '' !== $remote_customer
            && '' !== $stored_customer
            && hash_equals($stored_customer, $remote_customer);

        if ('' !== $remote_key || '' !== $remote_value) {
            if (
                !in_array(
                    $remote_key,
                    [
                        '_gateway_paypal_subscription_id',
                        '_gateway_paddle_subscription_id',
                        '_gateway_remote_subscription_id',
                    ],
                    true
                )
                || '' === $remote_value
                || !hash_equals((string) get_post_meta($subscription_id, $remote_key, true), $remote_value)
            ) {
                return false;
            }

            $remote_proven = true;
        }

        return $remote_proven;
    }

    /**
     * Normalize an exact, duplicate-free subscription ID list.
     *
     * Invalid or duplicate evidence returns an empty set so authorization
     * fails closed instead of silently broadening the trusted relationship.
     *
     * @param array $values Candidate subscription IDs.
     * @return int[]
     */
    private static function normalizeSubscriptionIds(array $values): array
    {
        $ids = [];

        foreach ($values as $value) {
            $valid = is_int($value)
                || (is_string($value) && 1 === preg_match('/^[1-9][0-9]*$/D', $value));
            $id = $valid ? (int) $value : 0;

            if ($id <= 0 || isset($ids[$id])) {
                return [];
            }

            $ids[$id] = $id;
        }

        return array_values($ids);
    }

    /**
     * Reload an order through its data store, bypassing process-local caches.
     *
     * @param int $order_id Order ID.
     * @return \WC_Order|null Fresh order or null.
     */
    private static function reloadOrder(int $order_id): ?\WC_Order
    {
        $order = wc_get_order($order_id);
        if (! $order instanceof \WC_Order) {
            return null;
        }

        $order->get_data_store()->read($order);
        $order->read_meta_data(true);

        return $order;
    }

    /**
     * Clear post and postmeta caches before an authoritative lifecycle read.
     *
     * @param int $subscription_id Subscription ID.
     * @return void
     */
    private static function refreshSubscriptionState(int $subscription_id): void
    {
        clean_post_cache($subscription_id);
        wp_cache_delete($subscription_id, 'post_meta');
    }

    /**
     * Verify that the subscription lifecycle may accept this payment.
     *
     * @param int   $subscription_id Subscription ID.
     * @param array $evidence        Provider evidence.
     * @return bool
     */
    private static function lifecycleAllowsPayment(int $subscription_id, array $evidence): bool
    {
        if ('1' === (string) get_post_meta($subscription_id, '_waiting_cancellation', true)) {
            return false;
        }

        $order_type = sanitize_key((string) ($evidence['order_type'] ?? 'renewal'));
        $statuses   = 'initial' === $order_type
            ? ['arraysubs-pending', 'arraysubs-active', 'arraysubs-trial']
            : ['arraysubs-active', 'arraysubs-trial', 'arraysubs-on-hold'];

        return in_array((string) get_post_status($subscription_id), $statuses, true);
    }

    /**
     * Whether an order the host gateway put on hold while this very payment
     * settled (a bank debit such as SEPA Direct Debit) may be completed with it.
     *
     * WooCommerce's needs_payment() is false for on-hold, yet payment_complete()
     * accepts it. The payment must be the order's own in-flight attempt: the
     * PaymentIntent or charge ArraySubs or the host plugin recorded on the
     * order, never a payment known only from the provider.
     *
     * @param \WC_Order $order    Candidate order, freshly reloaded.
     * @param array     $evidence Normalized provider evidence.
     * @return bool
     */
    private static function isOrderOwnSettlingPayment(\WC_Order $order, array $evidence): bool
    {
        if (! $order->has_status('on-hold') || null !== $order->get_date_paid('edit')) {
            return false;
        }

        // WooCommerce Stripe records the pre-hold status only for the holds
        // it places for a Radar review or a dispute. Those are the merchant's
        // decision, never a bank debit settling.
        if ('' !== (string) $order->get_meta('_stripe_status_before_hold', true)) {
            return false;
        }

        $candidates = array_values(array_filter([
            sanitize_text_field((string) ($evidence['transaction_id'] ?? '')),
            sanitize_text_field((string) ($evidence['intent_id'] ?? '')),
        ]));
        // Only the attempt ArraySubs itself recorded as settling, or the
        // charge the host gateway put on hold for, qualifies.
        $recorded = array_values(array_filter([
            (string) $order->get_transaction_id(),
            (string) $order->get_meta('_arraysubs_settlement_txn', true),
            (string) $order->get_meta('_arraysubs_pending_transaction_id', true),
            (string) $order->get_meta('_arraysubs_stripe_settling_intent_id', true),
        ]));

        foreach ($candidates as $candidate) {
            foreach ($recorded as $recorded_id) {
                if (hash_equals($recorded_id, $candidate)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Reject a transaction already assigned to another WooCommerce order.
     *
     * @param \WC_Order $order          Candidate order.
     * @param string    $transaction_id Provider transaction ID.
     * @return bool
     */
    private static function transactionIsUniqueToOrder(\WC_Order $order, string $transaction_id): bool
    {
        $orders = wc_get_orders([
            'limit'          => 2,
            'return'         => 'objects',
            'transaction_id' => $transaction_id,
        ]);

        foreach ((array) $orders as $matched_order) {
            if ($matched_order instanceof \WC_Order && $matched_order->get_id() !== $order->get_id()) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param string $transaction_id Provider transaction ID.
     * @return array{success: bool, completed: bool, transaction_id: string, error_code: string}
     */
    private static function success(string $transaction_id): array
    {
        return [
            'success'        => true,
            'completed'      => true,
            'transaction_id' => $transaction_id,
            'error_code'     => '',
        ];
    }

    /**
     * @param string $error_code Safe internal error code.
     * @return array{success: bool, completed: bool, transaction_id: string, error_code: string}
     */
    private static function failure(string $error_code): array
    {
        return [
            'success'        => false,
            'completed'      => false,
            'transaction_id' => '',
            'error_code'     => sanitize_key($error_code),
        ];
    }
}
