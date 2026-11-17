<?php

/**
 * Refund Processor
 *
 * Handles refund processing logic for subscriptions.
 *
 * @package ArraySubs\Features\Refunds\Services
 * @since 1.0.0
 */

namespace ArraySubs\Features\Refunds\Services;

defined('ABSPATH') || exit;

use ArraySubs\Features\PlanSwitching\Services\ProrationCalculator;

/**
 * Refund processing service
 */
class RefundProcessor
{
    /**
     * Process a prorated refund for a subscription
     *
     * @param int    $subscription_id Subscription ID
     * @param string $reason          Refund reason
     * @param bool   $cancel_after    Whether to cancel after refund
     * @return array Result with 'success', 'refund_id', 'amount', etc.
     */
    public static function processProratedRefund(int $subscription_id, string $reason = '', bool $cancel_after = true): array
    {
        $subscription_id = absint($subscription_id);
        $subscription = arraysubs_get_subscription($subscription_id);

        if (!$subscription instanceof \WP_Post) {
            return [
                'success' => false,
                'error' => __('Subscription not found', 'arraysubs'),
            ];
        }

        // Calculate prorated refund amount
        $proration = ProrationCalculator::calculateProrationRefund($subscription_id);

        if (!$proration['success']) {
            return [
                'success' => false,
                'error' => $proration['error'] ?? __('Failed to calculate refund', 'arraysubs'),
            ];
        }

        if ($proration['refund_amount'] <= 0) {
            return [
                'success' => false,
                'error' => __('No refund amount available (no unused days)', 'arraysubs'),
            ];
        }

        // Find the latest settled order. A fully refunded latest cycle remains
        // authoritative; never fall back to an older charge.
        $order = arraysubs_get_latest_settled_subscription_order($subscription_id);

        if (!$order instanceof \WC_Order) {
            return [
                'success' => false,
                'error' => __('No refundable order found', 'arraysubs'),
            ];
        }

        $order_id = $order->get_id();

        // Cap the proration to both the subscription's attributable charge
        // and WooCommerce's order-level remainder.
        $remaining_refundable = self::getSubscriptionRefundableAmount($order, $subscription_id);
        $refund_units = min(
            self::toCurrencyUnits((float) $proration['refund_amount']),
            self::toCurrencyUnits($remaining_refundable)
        );
        $refund_amount = self::fromCurrencyUnits($refund_units);

        if ($refund_amount <= 0) {
            return [
                'success' => false,
                'error' => __('No refundable amount remains on the latest settled order', 'arraysubs'),
            ];
        }

        // Build refund reason
        $formatted_days_unused = ProrationCalculator::formatDayCount((float) $proration['days_unused']);
        $full_reason = sprintf(
            /* translators: 1: subscription ID, 2: days unused, 3: custom reason */
            __('Prorated refund for subscription #%1$d (%2$s unused days). %3$s', 'arraysubs'),
            $subscription_id,
            $formatted_days_unused,
            $reason
        );

        // Create the refund via WooCommerce
        $refund_result = self::createWooCommerceRefund(
            $order,
            $refund_amount,
            $full_reason,
            $subscription_id
        );

        if (!$refund_result['success']) {
            return $refund_result;
        }

        // Update subscription meta
        update_post_meta($subscription_id, '_last_prorated_refund_date', current_time('mysql', true));
        update_post_meta($subscription_id, '_last_prorated_refund_amount', $refund_amount);
        update_post_meta($subscription_id, '_last_prorated_refund_id', $refund_result['refund_id']);

        // Add subscription note
        if (function_exists('arraysubs_add_subscription_note')) {
            arraysubs_add_subscription_note(
                $subscription_id,
                sprintf(
                    /* translators: 1: refund amount, 2: days unused, 3: reason */
                    __('Prorated refund issued: %1$s for %2$s unused days. %3$s', 'arraysubs'),
                    wc_price($refund_amount),
                    $formatted_days_unused,
                    $reason ?: __('No reason provided', 'arraysubs')
                ),
                'system',
                0,
                [],
                'subscription'
            );
        }

        // Cancel subscription if requested
        if ($cancel_after) {
            self::cancelSubscription($subscription_id, __('Prorated refund issued', 'arraysubs'));
        }

        return [
            'success' => true,
            'refund_id' => $refund_result['refund_id'],
            'order_id' => $order_id,
            'amount' => $refund_amount,
            'days_unused' => $proration['days_unused'],
            'formatted_amount' => wc_price($refund_amount),
            'cancelled' => $cancel_after,
        ];
    }

    /**
     * Process a full refund for a subscription order
     *
     * @param int    $order_id Order ID
     * @param string $reason   Refund reason
     * @return array Result
     */
    public static function processFullRefund(int $order_id, string $reason = ''): array
    {
        $order = wc_get_order($order_id);
        if (!$order) {
            return [
                'success' => false,
                'error' => __('Order not found', 'arraysubs'),
            ];
        }

        $refundable_amount = floatval($order->get_total()) - floatval($order->get_total_refunded());

        if ($refundable_amount <= 0) {
            return [
                'success' => false,
                'error' => __('Order already fully refunded', 'arraysubs'),
            ];
        }

        return self::createWooCommerceRefund($order, $refundable_amount, $reason, null, true);
    }

    /**
     * Process a partial refund for a subscription order
     *
     * @param int    $order_id Order ID
     * @param float  $amount   Refund amount
     * @param string $reason   Refund reason
     * @return array Result
     */
    public static function processPartialRefund(int $order_id, float $amount, string $reason = ''): array
    {
        $order = wc_get_order($order_id);
        if (!$order) {
            return [
                'success' => false,
                'error' => __('Order not found', 'arraysubs'),
            ];
        }

        $refundable_amount = floatval($order->get_total()) - floatval($order->get_total_refunded());

        if ($amount > $refundable_amount) {
            return [
                'success' => false,
                'error' => sprintf(
                    /* translators: %s: max refundable amount */
                    __('Amount exceeds maximum refundable: %s', 'arraysubs'),
                    wc_price($refundable_amount)
                ),
            ];
        }

        if ($amount <= 0) {
            return [
                'success' => false,
                'error' => __('Invalid refund amount', 'arraysubs'),
            ];
        }

        return self::createWooCommerceRefund($order, $amount, $reason);
    }

    /**
     * Create a WooCommerce refund
     *
     * @param \WC_Order $order           Order object.
     * @param float     $amount          Refund amount.
     * @param string    $reason          Refund reason.
     * @param int|null  $subscription_id Explicit subscription context for a prorated refund.
     * @param bool      $allow_multiple  Whether every linked subscription may receive attribution.
     * @return array Result with 'success', 'refund_id', 'amount'
     */
    private static function createWooCommerceRefund(
        \WC_Order $order,
        float $amount,
        string $reason,
        ?int $subscription_id = null,
        bool $allow_multiple = false
    ): array
    {
        $current_order = wc_get_order($order->get_id());

        if (!$current_order instanceof \WC_Order) {
            return [
                'success' => false,
                'error' => __('Order not found', 'arraysubs'),
            ];
        }

        $order = $current_order;

        $subscription_ids = function_exists('arraysubs_get_order_charge_owner_ids')
            ? arraysubs_get_order_charge_owner_ids($order)
            : [];

        $subscription_ids = array_values(array_unique(array_filter(array_map('absint', $subscription_ids))));
        $subscription_id = $subscription_id !== null ? absint($subscription_id) : null;
        $amount_units = self::toCurrencyUnits($amount);

        if ($amount_units <= 0) {
            return [
                'success' => false,
                'error' => __('Invalid refund amount', 'arraysubs'),
            ];
        }

        if (
            $subscription_id !== null
            && !in_array($subscription_id, $subscription_ids, true)
        ) {
            return [
                'success' => false,
                'error' => __('Order does not belong to this subscription', 'arraysubs'),
            ];
        }

        if ($subscription_id === null && count($subscription_ids) > 1 && !$allow_multiple) {
            return [
                'success' => false,
                'error' => __(
                    'Partial refunds for orders with multiple subscriptions require an explicit subscription',
                    'arraysubs'
                ),
            ];
        }

        if ($subscription_id === null && !$allow_multiple) {
            $subscription_capacity_units = 0;

            foreach ($subscription_ids as $linked_subscription_id) {
                $subscription_capacity_units += self::toCurrencyUnits(
                    arraysubs_get_subscription_order_refundable_amount(
                        $order,
                        $linked_subscription_id
                    )
                );
            }

            if (
                $amount_units < self::toCurrencyUnits(self::getRefundableAmount($order))
                && $subscription_capacity_units
                    < self::toCurrencyUnits(self::getRefundableAmount($order))
            ) {
                return [
                    'success' => false,
                    'error' => __(
                        'Partial refunds for mixed orders require explicit subscription or line-item context',
                        'arraysubs'
                    ),
                ];
            }
        }

        $attributed_subscription_ids = $subscription_id !== null
            ? [$subscription_id]
            : array_map('absint', $subscription_ids);

        if ($subscription_id !== null) {
            $max_refundable = self::getSubscriptionRefundableAmount($order, $subscription_id);
            $max_refundable_units = self::toCurrencyUnits($max_refundable);

            if ($amount_units > $max_refundable_units) {
                return [
                    'success' => false,
                    'error' => sprintf(
                        /* translators: %s: max refundable amount */
                        __('Amount exceeds maximum refundable: %s', 'arraysubs'),
                        wc_price(self::fromCurrencyUnits($max_refundable_units))
                    ),
                ];
            }
        }

        $amount = self::fromCurrencyUnits($amount_units);

        try {
            // Determine if we should try to refund via payment gateway
            $restock_items = false;
            $refund_payment = self::shouldRefundViaGateway($order);

            $refund_args = [
                'amount' => $amount,
                'reason' => $reason,
                'order_id' => $order->get_id(),
                'refund_payment' => $refund_payment,
                'restock_items' => $restock_items,
            ];

            if ($subscription_id !== null) {
                $refund_args['arraysubs_subscription_id'] = $attributed_subscription_ids[0];
            }

            $refund = wc_create_refund($refund_args);

            if (is_wp_error($refund)) {
                return [
                    'success' => false,
                    'error' => $refund->get_error_message(),
                ];
            }

            if (!empty($attributed_subscription_ids)) {
                $gateway_context_ids = 1 === count($attributed_subscription_ids)
                    ? $attributed_subscription_ids
                    : [];

                foreach ($gateway_context_ids as $gateway_subscription_id) {
                    /**
                     * Fires after a refund is created for a subscription order.
                     * Pro uses this to reconcile external refunds from gateway webhooks.
                     *
                     * @param int    $subscription_id Subscription ID.
                     * @param int    $order_id        Order ID.
                     * @param float  $amount          Refund amount.
                     * @param string $gateway_slug    Payment gateway slug.
                     */
                    $gateway_slug = get_post_meta($gateway_subscription_id, '_payment_gateway', true);
                    if (!empty($gateway_slug)) {
                        do_action(
                            'arraysubs_gateway_refund_created',
                            $gateway_subscription_id,
                            $order->get_id(),
                            $amount,
                            $gateway_slug
                        );
                    }
                }
            }

            return [
                'success' => true,
                'refund_id' => $refund->get_id(),
                'order_id' => $order->get_id(),
                'amount' => $amount,
                'formatted_amount' => wc_price($amount),
                'refunded_via_gateway' => $refund_payment,
            ];
        } catch (\Exception $e) {
            return [
                'success' => false,
                'error' => $e->getMessage(),
            ];
        }
    }

    /**
     * Check if refund should be processed via payment gateway
     *
     * @param \WC_Order $order Order object
     * @return bool
     */
    private static function shouldRefundViaGateway(\WC_Order $order): bool
    {
        // Check if setting allows automatic gateway refunds
        $auto_refund = arraysubs_get_setting('refunds.auto_gateway_refund', true);
        if (!$auto_refund) {
            return false;
        }

        // Check if payment method supports refunds
        $payment_method = $order->get_payment_method();
        $gateways = WC()->payment_gateways->payment_gateways();

        if (!isset($gateways[$payment_method])) {
            return false;
        }

        $gateway = $gateways[$payment_method];

        // Check if gateway supports refunds
        if (!$gateway->supports('refunds')) {
            return false;
        }

        return true;
    }

    /**
     * Get refundable amount for an order
     *
     * @param \WC_Order $order Order object
     * @return float
     */
    private static function getRefundableAmount(\WC_Order $order): float
    {
        $remaining_units = max(
            0,
            self::toCurrencyUnits((float) $order->get_total())
                - self::toCurrencyUnits((float) $order->get_total_refunded())
        );

        return self::fromCurrencyUnits($remaining_units);
    }

    /**
     * Get the safely refundable amount for one subscription on an order.
     *
     * @param \WC_Order $order           Order object.
     * @param int       $subscription_id Subscription ID.
     * @return float Refundable amount capped by subscription and order ledgers.
     */
    private static function getSubscriptionRefundableAmount(
        \WC_Order $order,
        int $subscription_id
    ): float
    {
        $subscription_amount = function_exists('arraysubs_get_subscription_order_refundable_amount')
            ? arraysubs_get_subscription_order_refundable_amount($order, $subscription_id)
            : 0.0;

        $remaining_units = min(
            self::toCurrencyUnits($subscription_amount),
            self::toCurrencyUnits(self::getRefundableAmount($order))
        );

        return self::fromCurrencyUnits($remaining_units);
    }

    /**
     * Convert a store-currency amount to integer minor units.
     *
     * @param float $amount Currency amount.
     * @return int Minor units.
     */
    private static function toCurrencyUnits(float $amount): int
    {
        $factor = 10 ** max(0, wc_get_price_decimals());

        return (int) round(max(0.0, $amount) * $factor);
    }

    /**
     * Convert integer minor units to a store-currency amount.
     *
     * @param int $amount_units Minor units.
     * @return float Currency amount.
     */
    private static function fromCurrencyUnits(int $amount_units): float
    {
        $factor = 10 ** max(0, wc_get_price_decimals());

        return max(0, $amount_units) / $factor;
    }

    /**
     * Cancel subscription after refund
     *
     * @param int    $subscription_id Subscription ID
     * @param string $reason          Cancellation reason
     */
    private static function cancelSubscription(int $subscription_id, string $reason): void
    {
        $cancelled = arraysubs_cancel_subscription_immediately($subscription_id, $reason, 'system');
        if (!$cancelled) {
            return;
        }

        update_post_meta($subscription_id, '_end_date', current_time('mysql', true));
    }

    /**
     * Get refund history for a subscription
     *
     * @param int $subscription_id Subscription ID
     * @return array Refund history with order details
     */
    public static function getRefundHistory(int $subscription_id): array
    {
        $subscription_id = absint($subscription_id);
        $stored_history = get_post_meta($subscription_id, '_refund_history', true);

        if (!is_array($stored_history)) {
            return [];
        }

        $history = [];

        // Enrich with additional order/refund details
        foreach ($stored_history as $entry) {
            if (
                !is_array($entry)
                || empty($entry['order_id'])
                || empty($entry['refund_id'])
                || !isset($entry['amount'])
                || !is_numeric($entry['amount'])
                || !is_finite((float) $entry['amount'])
            ) {
                continue;
            }

            $entry['order_id'] = absint($entry['order_id']);
            $entry['refund_id'] = absint($entry['refund_id']);
            $entry['amount'] = abs((float) $entry['amount']);
            $entry['date'] = is_scalar($entry['date'] ?? null)
                ? sanitize_text_field((string) $entry['date'])
                : '';

            if ($entry['order_id'] <= 0 || $entry['refund_id'] <= 0) {
                continue;
            }

            $order = wc_get_order($entry['order_id']);
            $refund = wc_get_order($entry['refund_id']);

            if (
                !$order instanceof \WC_Order
                || $order instanceof \WC_Order_Refund
                || !$refund instanceof \WC_Order_Refund
                || $refund->get_parent_id() !== $order->get_id()
                || !function_exists('arraysubs_order_belongs_to_subscription')
                || !arraysubs_order_belongs_to_subscription($order, $subscription_id)
            ) {
                continue;
            }

            $entry['order_status'] = $order->get_status();
            $entry['order_total'] = floatval($order->get_total());
            $entry['refund_method'] = $refund->get_refund_reason();
            $entry['formatted_amount'] = wc_price($entry['amount']);
            $entry['formatted_date'] = arraysubs_format_date_local(
                $entry['date'],
                \get_option('date_format') . ' ' . \get_option('time_format')
            );

            $history[] = $entry;
        }

        return $history;
    }

    /**
     * Get total refunded amount for a subscription
     *
     * @param int $subscription_id Subscription ID
     * @return float Total refunded
     */
    public static function getTotalRefunded(int $subscription_id): float
    {
        return floatval(get_post_meta(absint($subscription_id), '_total_refunded', true));
    }

    /**
     * Check if a subscription can be refunded
     *
     * @param int $subscription_id Subscription ID
     * @return array ['can_refund' => bool, 'reason' => string, 'max_amount' => float]
     */
    public static function canRefund(int $subscription_id): array
    {
        $subscription_id = absint($subscription_id);
        $subscription = arraysubs_get_subscription($subscription_id);

        if (!$subscription instanceof \WP_Post) {
            return [
                'can_refund' => false,
                'reason' => __('Subscription not found', 'arraysubs'),
                'max_amount' => 0,
            ];
        }

        $order = arraysubs_get_latest_settled_subscription_order($subscription_id);
        if (!$order instanceof \WC_Order) {
            return [
                'can_refund' => false,
                'reason' => __('No refundable order found', 'arraysubs'),
                'max_amount' => 0,
            ];
        }

        $order_id = $order->get_id();
        $max_amount = self::getSubscriptionRefundableAmount($order, $subscription_id);

        if ($max_amount <= 0) {
            return [
                'can_refund' => false,
                'reason' => __('No refundable amount remains on the latest settled order', 'arraysubs'),
                'max_amount' => 0,
            ];
        }

        return [
            'can_refund' => true,
            'reason' => '',
            'max_amount' => $max_amount,
            'order_id' => $order_id,
        ];
    }
}
