<?php

/**
 * Proration Calculator
 *
 * Calculates proration amounts for subscription plan switches.
 *
 * @package ArraySubs\Features\PlanSwitching\Services
 * @since 1.0.0
 */

namespace ArraySubs\Features\PlanSwitching\Services;

defined('ABSPATH') || exit;

/**
 * Proration calculation service
 */
class ProrationCalculator
{
    /**
     * Proration type: Prorate immediately
     */
    const PRORATE_IMMEDIATELY = 'prorate_immediately';

    /**
     * Proration type: Apply at next renewal
     */
    const APPLY_AT_RENEWAL = 'apply_at_renewal';

    /**
     * Proration type: No proration
     */
    const NO_PRORATION = 'no_proration';

    /**
     * Daily-rate tolerance used to classify lateral plan changes.
     */
    const SWITCH_TYPE_TOLERANCE = 0.05;

    /** Credit belongs to an active ledger that can spend it at renewal. */
    public static function isPlanSwitchCreditSupported(): bool
    {
        return true === apply_filters('arraysubs_plan_switch_credit_supported', false);
    }

    /**
     * Validate a customer-facing switch target against the configured source
     * product relationship and current server settings.
     *
     * This is intentionally separate from proration math. A product can have a
     * calculable price without being an administrator-approved switch target.
     *
     * @param int $subscription_id Subscription ID.
     * @param int $new_product_id  Target product or variation ID.
     * @return array|\WP_Error Validated switch context or error.
     */
    public static function validateSwitchTarget(int $subscription_id, int $new_product_id)
    {
        if ($subscription_id <= 0 || $new_product_id <= 0) {
            return new \WP_Error(
                'invalid_switch_target',
                __('Select a valid configured subscription plan.', 'arraysubs')
            );
        }

        $subscription_id = absint($subscription_id);
        $new_product_id = absint($new_product_id);
        $subscription = arraysubs_get_subscription($subscription_id);

        if (!$subscription instanceof \WP_Post) {
            return new \WP_Error('invalid_subscription', __('Subscription not found', 'arraysubs'));
        }

        if (!in_array($subscription->post_status, ['arraysubs-active', 'arraysubs-trial'], true)) {
            return new \WP_Error(
                'subscription_not_switchable',
                __('Plan switching is only available for active subscriptions.', 'arraysubs')
            );
        }

        $current_product_id = function_exists('arraysubs_get_subscription_effective_product_id')
            ? arraysubs_get_subscription_effective_product_id($subscription_id)
            : absint(
                get_post_meta($subscription_id, '_variation_id', true)
                ?: get_post_meta($subscription_id, '_product_id', true)
            );

        if ($current_product_id <= 0 || $new_product_id <= 0 || $current_product_id === $new_product_id) {
            return new \WP_Error(
                'invalid_switch_target',
                __('Select a different configured subscription plan.', 'arraysubs')
            );
        }

        $new_product = wc_get_product($new_product_id);
        if (
            !$new_product instanceof \WC_Product
            || $new_product->get_status() !== 'publish'
            || !function_exists('arraysubs_is_subscription_product')
            || !arraysubs_is_subscription_product($new_product)
            || !$new_product->is_in_stock()
        ) {
            return new \WP_Error(
                'invalid_switch_target',
                __('The selected target is not an available subscription plan.', 'arraysubs')
            );
        }

        if ($new_product->is_type('variation')) {
            $parent_product = wc_get_product($new_product->get_parent_id());
            if (!$parent_product instanceof \WC_Product || $parent_product->get_status() !== 'publish') {
                return new \WP_Error(
                    'invalid_switch_target',
                    __('The selected target is not an available subscription plan.', 'arraysubs')
                );
            }
        }

        $switch_type = self::determineSwitchType($current_product_id, $new_product_id, $subscription_id);
        $switch_configuration = [
            'upgrade' => [
                'meta_key' => '_arraysubs_upgrade_products',
                'setting_key' => 'plan_switching.allow_upgrades',
            ],
            'downgrade' => [
                'meta_key' => '_arraysubs_downgrade_products',
                'setting_key' => 'plan_switching.allow_downgrades',
            ],
            'crossgrade' => [
                'meta_key' => '_arraysubs_crossgrade_products',
                'setting_key' => 'plan_switching.allow_crossgrades',
            ],
        ];

        if (!isset($switch_configuration[$switch_type])) {
            return new \WP_Error(
                'invalid_switch_type',
                __('The requested plan switch type is invalid.', 'arraysubs')
            );
        }

        $configuration = $switch_configuration[$switch_type];
        if (!(bool) arraysubs_get_setting($configuration['setting_key'], true)) {
            return new \WP_Error(
                'switch_type_disabled',
                __('This switch type is currently disabled.', 'arraysubs')
            );
        }

        $configured_targets = get_post_meta($current_product_id, $configuration['meta_key'], true);
        $configured_targets = array_values(array_unique(array_filter(array_map(
            'absint',
            is_array($configured_targets) ? $configured_targets : []
        ))));

        if (!in_array($new_product_id, $configured_targets, true)) {
            return new \WP_Error(
                'switch_target_not_configured',
                __('The selected plan is not configured as a valid switch target.', 'arraysubs')
            );
        }

        $context = [
            'subscription_id' => $subscription_id,
            'current_product_id' => $current_product_id,
            'new_product_id' => $new_product_id,
            'switch_type' => $switch_type,
        ];

        /**
         * Allow an owning billing provider to reject an otherwise valid target.
         *
         * The validated context is read-only: providers may approve with strict
         * true or return WP_Error, but cannot rewrite source, target, or switch
         * type values that core already authenticated.
         *
         * @param true|\WP_Error $eligible     Current eligibility result.
         * @param \WP_Post       $subscription Source subscription.
         * @param \WC_Product    $new_product  Validated target product.
         * @param array          $context      Validated core switch context.
         */
        $provider_eligibility = apply_filters(
            'arraysubs_plan_switch_target_eligibility',
            true,
            $subscription,
            $new_product,
            $context
        );

        if (is_wp_error($provider_eligibility)) {
            return $provider_eligibility;
        }

        if ($provider_eligibility !== true) {
            return new \WP_Error(
                'plan_switch_provider_ineligible',
                __('The subscription billing provider did not approve this plan change.', 'arraysubs')
            );
        }

        return $context;
    }

    /**
     * Calculate proration for a plan switch
     *
     * @param int    $subscription_id Subscription ID.
     * @param int    $new_product_id  Target product/variation ID.
     * @param string $proration_type  Proration type (see constants).
     * @param int    $target_quantity Requested target quantity.
     * @return array Proration details
     */
    public static function calculate(
        int $subscription_id,
        int $new_product_id,
        string $proration_type,
        int $target_quantity
    ): array {
        $subscription_id = absint($subscription_id);
        $new_product_id = absint($new_product_id);

        if ($target_quantity <= 0) {
            return [
                'success' => false,
                'error' => __('The switch quantity is invalid.', 'arraysubs'),
            ];
        }

        $target_quantity = absint($target_quantity);

        $subscription = arraysubs_get_subscription($subscription_id);
        if (!$subscription instanceof \WP_Post) {
            return [
                'success' => false,
                'error' => __('Subscription not found', 'arraysubs'),
            ];
        }

        // Get current subscription details
        $current_product_id = get_post_meta($subscription_id, '_variation_id', true)
            ?: get_post_meta($subscription_id, '_product_id', true);
        $current_price = floatval(get_post_meta($subscription_id, '_recurring_amount', true));
        $current_quantity = max(1, absint(get_post_meta($subscription_id, '_quantity', true)));
        $billing_period = get_post_meta($subscription_id, '_billing_period', true);
        $billing_interval = absint(get_post_meta($subscription_id, '_billing_interval', true)) ?: 1;
        $next_payment_date = get_post_meta($subscription_id, '_next_payment_date', true);
        $currency = get_post_meta($subscription_id, '_currency', true) ?: get_woocommerce_currency();

        // Get new product details
        $new_product = wc_get_product($new_product_id);
        if (!$new_product) {
            return [
                'success' => false,
                'error' => __('Target product not found', 'arraysubs'),
            ];
        }

        $new_price = self::resolveProductPrice($new_product);
        $new_gross_price = self::resolveProductGrossPrice(
            $new_product,
            $new_price,
            $subscription_id
        );

        // Get new billing period from product meta
        $new_billing_period = get_post_meta($new_product_id, '_subscription_period', true) ?: $billing_period;
        $new_billing_interval = absint(get_post_meta($new_product_id, '_subscription_interval', true)) ?: $billing_interval;

        // Determine switch type
        $switch_type = self::determineSwitchType(absint($current_product_id), $new_product_id, $subscription_id);

        // Freeze one exact observation time for every dependent value. Calendar
        // cycles are measured from their stored UTC boundaries, never from a
        // nominal 30/365-day approximation or mutable `_last_payment_date`.
        $calculation_timestamp = current_time('timestamp', true);
        $calculated_at = gmdate('Y-m-d H:i:s', $calculation_timestamp);
        $default_cycle_days = self::getCycleDays($billing_period, $billing_interval);
        $credit_source = self::resolvePaidCycleCreditSource(
            $subscription,
            $currency,
            $calculation_timestamp
        );
        if (is_wp_error($credit_source)) {
            return [
                'success' => false,
                'error' => $credit_source->get_error_message(),
            ];
        }

        $cycle_seconds = absint($credit_source['cycle_seconds'] ?? 0);
        $cycle_days = $cycle_seconds > 0
            ? $cycle_seconds / DAY_IN_SECONDS
            : $default_cycle_days;
        if (
            'arraysubs-active' === $subscription->post_status
            && ProrationCalculator::PRORATE_IMMEDIATELY === $proration_type
            && absint($credit_source['order_id'] ?? 0) <= 0
        ) {
            return [
                'success' => false,
                'error' => __('The current paid cycle could not be verified for immediate proration.', 'arraysubs'),
            ];
        }
        $days_used = (float) $credit_source['days_used'];
        $days_remaining = (float) $credit_source['days_remaining'];

        if (
            'arraysubs-trial' === $subscription->post_status
            || ProrationCalculator::PRORATE_IMMEDIATELY !== $proration_type
        ) {
            $days_used = 0.0;
            $days_remaining = max(0, $cycle_days);
        }

        // Calculate daily rate for current plan
        $current_daily_rate = $cycle_days > 0 ? $current_price / $cycle_days : 0;

        // Never derive spendable credit from catalogue price alone. The latest
        // settled cycle's exactly-attributed product charge is the upper bound,
        // with prior refunds and pending plan-switch reservations deducted.
        // Trials and active subscriptions without a proven paid cycle therefore
        // receive no credit instead of minting value from a zero-dollar order.
        $credit_amount = (float) $credit_source['credit_amount'];

        // Handle different billing cycles (e.g., monthly to annual)
        $is_cycle_change = ($billing_period !== $new_billing_period || $billing_interval !== $new_billing_interval);

        // Calculate new cycle days
        $new_cycle_days = $is_cycle_change
            ? self::getCycleDays($new_billing_period, $new_billing_interval)
            : $cycle_days;
        $new_daily_rate = $new_cycle_days > 0 ? $new_gross_price / $new_cycle_days : 0;

        // Calculate what to charge
        $current_product = wc_get_product(absint($current_product_id));
        $proration_result = [
            'success' => true,
            'subscription_id' => $subscription_id,
            'current_product_id' => absint($current_product_id),
            'new_product_id' => $new_product_id,
            'switch_type' => $switch_type,
            'proration_type' => $proration_type,
            'currency' => $currency,
            'quantity' => $target_quantity,
            'current_plan' => [
                'product_name' => $current_product ? arraysubs_get_subscription_product_name($current_product) : '',
                'product_url' => $current_product ? $current_product->get_permalink() : '',
                'price' => $current_price,
                'quantity' => $current_quantity,
                'billing_period' => $billing_period,
                'billing_interval' => $billing_interval,
                'daily_rate' => round($current_daily_rate, 4),
                'cycle_days' => $cycle_days,
            ],
            'new_plan' => [
                'product_name' => arraysubs_get_subscription_product_name($new_product),
                'product_url' => $new_product->get_permalink(),
                'price' => $new_price,
                'gross_price' => $new_gross_price,
                'quantity' => $target_quantity,
                'billing_period' => $new_billing_period,
                'billing_interval' => $new_billing_interval,
                'daily_rate' => round($new_daily_rate, 4),
                'cycle_days' => $new_cycle_days,
            ],
            'days_used' => $days_used,
            'days_remaining' => $days_remaining,
            'is_cycle_change' => $is_cycle_change,
            'next_payment_date' => $next_payment_date,
            'calculated_at' => $calculated_at,
            'credit_source' => $credit_source,
        ];

        if ($proration_type === self::NO_PRORATION) {
            // No proration - charge full new price
            $proration_result['credit_amount'] = 0;
            $proration_result['charge_amount'] = round(
                round($new_gross_price, wc_get_price_decimals()) * $target_quantity,
                wc_get_price_decimals()
            );
            $proration_result['new_next_payment_date'] = self::calculateNextPaymentDate(
                $new_billing_period,
                $new_billing_interval,
                $calculation_timestamp
            );
        } elseif ($proration_type === self::APPLY_AT_RENEWAL) {
            // Apply at next renewal - no immediate charge
            $proration_result['credit_amount'] = 0;
            $proration_result['charge_amount'] = 0;
            $proration_result['net_amount'] = 0;
            $proration_result['new_next_payment_date'] = $next_payment_date; // Keep same date
            $proration_result['new_renewal_price'] = $new_price;
        } else {
            // Prorate immediately
            $proration_result['credit_amount'] = $credit_amount;

            if ('arraysubs-trial' === $subscription->post_status) {
                // A plan change during a free trial must not start billing the
                // remainder of that trial or manufacture old-plan credit.
                $proration_result['charge_amount'] = 0;
                $proration_result['new_next_payment_date'] = $next_payment_date;
            } elseif ($is_cycle_change) {
                // Cycle change - charge full new price minus credit
                $proration_result['charge_amount'] = round(
                    round($new_gross_price, wc_get_price_decimals()) * $target_quantity,
                    wc_get_price_decimals()
                );
                $proration_result['new_next_payment_date'] = self::calculateNextPaymentDate(
                    $new_billing_period,
                    $new_billing_interval,
                    $calculation_timestamp
                );
            } else {
                // Same cycle - charge for remaining days at new rate
                $unit_charge_amount = round($new_daily_rate * $days_remaining, 2);
                $charge_amount = round($unit_charge_amount * $target_quantity, 2);
                $proration_result['charge_amount'] = $charge_amount;
                $proration_result['new_next_payment_date'] = $next_payment_date; // Keep same renewal date
            }
        }

        // Switch fee is a one-time charge tied to the act of switching plans.
        // Always include it in `switch_fee` so the UI/order can surface it,
        // and add it on top of the immediate net for charge-on-switch modes.
        // For "Apply at Renewal" we surface it but do not add it to the
        // immediate net (the fee will be charged with the next invoice).
        $unit_switch_fee = round(self::getSwitchFee($switch_type), 2);
        $switch_fee = round($unit_switch_fee * $target_quantity, 2);
        if ($switch_fee > 0) {
            $proration_result['switch_fee'] = $switch_fee;
        }

        // Immediate settlement is computed from the two independently frozen
        // aggregates. A switch fee is always an additional target-side charge;
        // it cannot consume or reduce an old-plan refund.
        if ($proration_type !== self::APPLY_AT_RENEWAL) {
            $credit_amount = (float) ($proration_result['credit_amount'] ?? 0);
            $charge_amount = (float) ($proration_result['charge_amount'] ?? 0);
            $proration_result['refund_amount'] = round(max($credit_amount - $charge_amount, 0), 2);
            $proration_result['net_amount'] = round(max($charge_amount - $credit_amount, 0) + $switch_fee, 2);
        } else {
            $proration_result['refund_amount'] = 0;
        }

        $credit_supported = self::isPlanSwitchCreditSupported();
        if (
            self::PRORATE_IMMEDIATELY === $proration_type
            && (float) $proration_result['refund_amount'] > 0
            && !$credit_supported
        ) {
            // Use the existing deferred path; never promise an unusable balance.
            $deferred = self::calculate($subscription_id, $new_product_id, self::APPLY_AT_RENEWAL, $target_quantity);
            $deferred['credit_policy'] = 'deferred_without_store_credit';
            return $deferred;
        }
        $proration_result['credit_supported'] = $credit_supported;
        $proration_result['credit_policy'] = 'standard';

        $proration_result['value_basis'] = 'customer_gross';

        if ((float) ($proration_result['credit_amount'] ?? 0) <= 0) {
            $proration_result['credit_source'] = [
                'order_id' => 0,
                'charge_amount' => 0.0,
                'available_amount' => 0.0,
                'credit_amount' => 0.0,
                'value_basis' => 'customer_gross',
                'source_type' => '',
                'source_contract' => '',
                'paid_at' => '',
                'cycle_start' => '',
                'cycle_end' => '',
                'calculated_at' => '',
                'cycle_seconds' => 0,
                'elapsed_seconds' => 0,
                'remaining_seconds' => 0,
                'cycle_days' => 0,
                'days_used' => 0.0,
                'days_remaining' => 0.0,
            ];
        } else {
            $proration_result['credit_source']['credit_amount'] = (float) $proration_result['credit_amount'];
        }

        // Add formatted amounts for display
        $proration_result['formatted'] = [
            'credit' => wc_price($proration_result['credit_amount'], ['currency' => $currency]),
            'charge' => wc_price($proration_result['charge_amount'] ?? 0, ['currency' => $currency]),
            'net' => wc_price($proration_result['net_amount'], ['currency' => $currency]),
            'refund' => isset($proration_result['refund_amount'])
                ? wc_price($proration_result['refund_amount'], ['currency' => $currency])
                : null,
            'switch_fee' => isset($proration_result['switch_fee'])
                ? wc_price($proration_result['switch_fee'], ['currency' => $currency])
                : null,
        ];

        $filtered_result = apply_filters(
            'arraysubs_proration_calculation',
            $proration_result,
            $subscription_id,
            $new_product_id,
            $target_quantity
        );

        if (!is_array($filtered_result)) {
            return $proration_result;
        }

        // The filter is a presentation/extension boundary, not a settlement
        // authority. Preserve every server-derived identity, time, product and
        // monetary field so third-party callbacks cannot mint credit or alter
        // what a later signed order charges. Extensions may still add their own
        // keys or replace display-only formatting.
        foreach (
            [
                'success',
                'subscription_id',
                'current_product_id',
                'new_product_id',
                'switch_type',
                'proration_type',
                'credit_supported',
                'credit_policy',
                'currency',
                'quantity',
                'current_plan',
                'new_plan',
                'days_used',
                'days_remaining',
                'is_cycle_change',
                'next_payment_date',
                'calculated_at',
                'new_next_payment_date',
                'new_renewal_price',
                'credit_source',
                'credit_amount',
                'charge_amount',
                'refund_amount',
                'net_amount',
                'switch_fee',
                'value_basis',
            ] as $protected_key
        ) {
            if (array_key_exists($protected_key, $proration_result)) {
                $filtered_result[$protected_key] = $proration_result[$protected_key];
            } else {
                unset($filtered_result[$protected_key]);
            }
        }

        return $filtered_result;
    }

    /**
     * Resolve the paid-cycle evidence that may fund immediate proration credit.
     *
     * Only product-line value belongs to the recurring plan. Signup fees,
     * shipping and unrelated fees are excluded. The exact discounted line net
     * is time-prorated and then capped by the source order's remaining
     * subscription-attributable refund capacity.
     *
     * @param \WP_Post $subscription         Source subscription.
     * @param string   $currency             Subscription currency.
     * @param int      $calculation_timestamp Exact UTC observation timestamp.
     * @return array|\WP_Error Paid-cycle evidence or a fail-closed ledger error.
     */
    private static function resolvePaidCycleCreditSource(
        \WP_Post $subscription,
        string $currency,
        int $calculation_timestamp
    ) {
        $empty = [
            'order_id' => 0,
            'charge_amount' => 0.0,
            'available_amount' => 0.0,
            'credit_amount' => 0.0,
            'value_basis' => 'customer_gross',
            'source_type' => '',
            'source_contract' => '',
            'paid_at' => '',
            'cycle_start' => '',
            'cycle_end' => '',
            'calculated_at' => '',
            'cycle_seconds' => 0,
            'elapsed_seconds' => 0,
            'remaining_seconds' => 0,
            'cycle_days' => 0,
            'days_used' => 0.0,
            'days_remaining' => 0.0,
        ];

        if (
            'arraysubs-active' !== $subscription->post_status
            || !function_exists('arraysubs_get_latest_settled_subscription_order')
            || !function_exists('arraysubs_get_order_item_subscription_charge_allocations')
            || !function_exists('arraysubs_get_subscription_order_refundable_amount')
        ) {
            return $empty;
        }

        $carried_source = PlanManager::resolveCurrentProrationValueSource(
            $subscription->ID
        );
        if (is_wp_error($carried_source)) {
            return $carried_source;
        }

        if (!empty($carried_source)) {
            return self::buildTimedCreditSource(
                $carried_source,
                $calculation_timestamp,
                $empty
            );
        }

        $order = arraysubs_get_latest_settled_subscription_order($subscription->ID);
        $customer_id = absint(get_post_meta($subscription->ID, '_customer_id', true));
        $paid_date = $order instanceof \WC_Order ? $order->get_date_paid('edit') : null;
        if (
            !$order instanceof \WC_Order
            || $order instanceof \WC_Order_Refund
            || !$order->is_paid()
            || !$paid_date instanceof \WC_DateTime
            || $customer_id <= 0
            || absint($order->get_customer_id()) !== $customer_id
            || !hash_equals(
                strtoupper(sanitize_text_field($currency)),
                strtoupper(sanitize_text_field((string) $order->get_currency()))
            )
        ) {
            return $empty;
        }

        $paid_timestamp = $paid_date->getTimestamp();
        if ($paid_timestamp <= 0 || $calculation_timestamp < $paid_timestamp) {
            return $empty;
        }

        $paid_at = gmdate('Y-m-d H:i:s', $paid_timestamp);
        $is_renewal = 'yes' === (string) $order->get_meta('_is_renewal_order', true);
        $cycle_start = $is_renewal
            ? sanitize_text_field((string) $order->get_meta('_renewal_scheduled_date', true))
            : $paid_at;
        $cycle_end = sanitize_text_field((string) get_post_meta(
            $subscription->ID,
            '_next_payment_date',
            true
        ));

        if (
            !self::isCanonicalUtcDate($cycle_start)
            || !self::isCanonicalUtcDate($cycle_end)
        ) {
            return $empty;
        }

        $charge_amount = 0.0;
        foreach ($order->get_items('line_item') as $item) {
            $allocations = arraysubs_get_order_item_subscription_charge_allocations($item, $order);
            $allocation = $allocations[$subscription->ID] ?? null;

            if (!is_array($allocation) || !is_numeric($allocation['total'] ?? null)) {
                continue;
            }

            // The target proration charge is a fixed, already-taxed customer
            // gross adjustment. Attribute the source on that same basis so
            // neither tax-exclusive nor tax-inclusive prices under-credit the
            // value the customer actually settled.
            $line_amount = (float) $allocation['total']
                + array_sum(array_map('floatval', (array) ($allocation['taxes'] ?? [])));
            if (!is_finite($line_amount)) {
                return $empty;
            }

            $charge_amount += $line_amount;
        }

        $charge_amount = round(max(0.0, $charge_amount), wc_get_price_decimals());
        if ($charge_amount <= 0) {
            return $empty;
        }

        $refundable_amount = arraysubs_get_subscription_order_refundable_amount(
            $order,
            $subscription->ID
        );
        $available_amount = round(
            max(0.0, min($charge_amount, (float) $refundable_amount)),
            wc_get_price_decimals()
        );
        return self::buildTimedCreditSource([
            'source_type' => 'order',
            'source_contract' => '',
            'order_id' => $order->get_id(),
            'charge_amount' => $charge_amount,
            'available_amount' => $available_amount,
            'paid_at' => $paid_at,
            'cycle_start' => $cycle_start,
            'cycle_end' => $cycle_end,
        ], $calculation_timestamp, $empty);
    }

    /**
     * Convert one authenticated value basis into exact time-prorated evidence.
     *
     * @param array $basis                 Authenticated source basis.
     * @param int   $calculation_timestamp Exact UTC observation timestamp.
     * @param array $empty                 Canonical empty evidence.
     * @return array
     */
    private static function buildTimedCreditSource(
        array $basis,
        int $calculation_timestamp,
        array $empty
    ): array {
        $cycle_start = sanitize_text_field((string) ($basis['cycle_start'] ?? ''));
        $cycle_end = sanitize_text_field((string) ($basis['cycle_end'] ?? ''));
        $start_timestamp = self::parseCanonicalUtcDate($cycle_start);
        $end_timestamp = self::parseCanonicalUtcDate($cycle_end);

        if (
            $start_timestamp <= 0
            || $end_timestamp <= $start_timestamp
            || $calculation_timestamp < $start_timestamp
            || $calculation_timestamp >= $end_timestamp
        ) {
            return $empty;
        }

        $charge_amount = (float) ($basis['charge_amount'] ?? 0);
        $available_amount = (float) ($basis['available_amount'] ?? 0);
        if (
            !is_finite($charge_amount)
            || !is_finite($available_amount)
            || $charge_amount <= 0
            || $available_amount <= 0
        ) {
            return $empty;
        }

        $cycle_seconds = $end_timestamp - $start_timestamp;
        $elapsed_seconds = $calculation_timestamp - $start_timestamp;
        $remaining_seconds = $end_timestamp - $calculation_timestamp;
        $prorated_amount = round(
            ($charge_amount / $cycle_seconds) * $remaining_seconds,
            wc_get_price_decimals()
        );

        return [
            'order_id' => absint($basis['order_id'] ?? 0),
            'charge_amount' => round($charge_amount, wc_get_price_decimals()),
            'available_amount' => round($available_amount, wc_get_price_decimals()),
            'credit_amount' => round(
                max(0.0, min($prorated_amount, $available_amount)),
                wc_get_price_decimals()
            ),
            'value_basis' => 'customer_gross',
            'source_type' => sanitize_key((string) ($basis['source_type'] ?? '')),
            'source_contract' => strtolower(sanitize_text_field((string) ($basis['source_contract'] ?? ''))),
            'paid_at' => sanitize_text_field((string) ($basis['paid_at'] ?? '')),
            'cycle_start' => $cycle_start,
            'cycle_end' => $cycle_end,
            'calculated_at' => gmdate('Y-m-d H:i:s', $calculation_timestamp),
            'cycle_seconds' => $cycle_seconds,
            'elapsed_seconds' => $elapsed_seconds,
            'remaining_seconds' => $remaining_seconds,
            'cycle_days' => $cycle_seconds / DAY_IN_SECONDS,
            'days_used' => $elapsed_seconds / DAY_IN_SECONDS,
            'days_remaining' => $remaining_seconds / DAY_IN_SECONDS,
        ];
    }

    /**
     * Calculate a target cycle boundary from one frozen UTC timestamp.
     *
     * @param string $period   Billing period.
     * @param int    $interval Billing interval.
     * @param int    $base     Frozen UTC timestamp.
     * @return string UTC MySQL datetime.
     */
    private static function calculateNextPaymentDate(
        string $period,
        int $interval,
        int $base
    ): string {
        $period = sanitize_key($period);
        $interval = max(1, absint($interval));
        $date = new \DateTimeImmutable('@' . $base);
        $date = $date->setTimezone(new \DateTimeZone('UTC'));

        $allowed_periods = ['day', 'week', 'month', 'year'];
        if (!in_array($period, $allowed_periods, true)) {
            return '';
        }

        if (in_array($period, ['month', 'year'], true)) {
            $months_to_add = 'year' === $period ? 12 * $interval : $interval;
            $current_year = (int) $date->format('Y');
            $current_month = (int) $date->format('n');
            $current_day = (int) $date->format('j');
            $target_month_index = ($current_year * 12) + $current_month - 1 + $months_to_add;
            $target_year = intdiv($target_month_index, 12);
            $target_month = ($target_month_index % 12) + 1;
            $target_month_start = $date->setDate($target_year, $target_month, 1);
            $target_day = min(
                $current_day,
                (int) $target_month_start->format('t')
            );
            $next = $target_month_start->setDate($target_year, $target_month, $target_day);
        } else {
            $next = $date->modify(sprintf('+%d %s', $interval, $period));
        }

        return $next instanceof \DateTimeImmutable
            ? $next->format('Y-m-d H:i:s')
            : '';
    }

    /**
     * Parse one canonical UTC MySQL datetime.
     *
     * @param string $value Candidate datetime.
     * @return int UTC timestamp, or zero when invalid.
     */
    private static function parseCanonicalUtcDate(string $value): int
    {
        if (!self::isCanonicalUtcDate($value)) {
            return 0;
        }

        $timestamp = strtotime($value . ' UTC');

        return false === $timestamp ? 0 : $timestamp;
    }

    /**
     * Whether a value is one canonical UTC MySQL datetime.
     *
     * @param string $value Candidate datetime.
     * @return bool
     */
    private static function isCanonicalUtcDate(string $value): bool
    {
        if (1 !== preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $value)) {
            return false;
        }

        $timestamp = strtotime($value . ' UTC');

        return false !== $timestamp && gmdate('Y-m-d H:i:s', $timestamp) === $value;
    }

    /**
     * Resolve the recurring unit price for a product using the canonical fallback order.
     *
     * @param \WC_Product $product Product object.
     * @return float
     */
    public static function resolveProductPrice(\WC_Product $product): float
    {
        $price = (float) $product->get_price();
        if ($price <= 0) {
            $price = (float) $product->get_regular_price();
        }

        return max(0.0, $price);
    }

    /**
     * Resolve the customer-gross unit value used by the fixed adjustment.
     *
     * Product prices may be entered inclusive or exclusive of tax, while paid
     * source evidence is the settled line total plus its allocated line tax.
     * The proration fee remains non-taxable because this helper has already
     * included the target product's customer tax exactly once.
     *
     * @param \WC_Product $product         Target product.
     * @param float       $recurring_price Raw recurring unit price.
     * @param int         $subscription_id Subscription ID.
     * @return float Customer-gross unit value.
     */
    private static function resolveProductGrossPrice(
        \WC_Product $product,
        float $recurring_price,
        int $subscription_id
    ): float {
        $args = [
            'price' => max(0.0, $recurring_price),
            'qty' => 1,
        ];
        $source_order_id = absint(
            get_post_meta($subscription_id, '_original_order_id', true)
            ?: get_post_meta($subscription_id, '_parent_order_id', true)
        );
        $source_order = $source_order_id > 0 ? wc_get_order($source_order_id) : null;
        if ($source_order instanceof \WC_Order) {
            $args['order'] = $source_order;
        }

        $gross_price = wc_get_price_including_tax($product, $args);
        if (!is_numeric($gross_price) || !is_finite((float) $gross_price)) {
            return 0.0;
        }

        return round(max(0.0, (float) $gross_price), wc_get_price_decimals());
    }

    /**
     * Calculate prorated refund amount for cancellation
     *
     * @param int         $subscription_id Subscription ID
     * @param string|null $cancel_date     Optional cancel date (defaults to now)
     * @return array Refund calculation details
     */
    public static function calculateProrationRefund(int $subscription_id, ?string $cancel_date = null): array
    {
        $subscription_id = absint($subscription_id);
        $subscription = arraysubs_get_subscription($subscription_id);

        if (!$subscription instanceof \WP_Post) {
            return [
                'success' => false,
                'error' => __('Subscription not found', 'arraysubs'),
            ];
        }

        $last_payment_date = get_post_meta($subscription_id, '_last_payment_date', true);
        $next_payment_date = get_post_meta($subscription_id, '_next_payment_date', true);
        $recurring_amount = floatval(get_post_meta($subscription_id, '_recurring_amount', true));
        $billing_period = get_post_meta($subscription_id, '_billing_period', true);
        $billing_interval = absint(get_post_meta($subscription_id, '_billing_interval', true)) ?: 1;
        $currency = get_post_meta($subscription_id, '_currency', true) ?: get_woocommerce_currency();

        $cancel_date = $cancel_date ?? current_time('mysql', true);

        // Calculate days
        $cycle_days = self::getCycleDays($billing_period, $billing_interval);
        $days_used = self::getDaysUsed($last_payment_date, $cancel_date);
        $days_unused = max(0, $cycle_days - $days_used);

        // Calculate prorated refund
        $daily_rate = $cycle_days > 0 ? $recurring_amount / $cycle_days : 0;
        $refund_amount = round($daily_rate * $days_unused, 2);

        // Apply rounding method from settings
        $rounding_method = arraysubs_get_setting('proration.rounding_method', 'round');
        switch ($rounding_method) {
            case 'round_down':
                $refund_amount = floor($refund_amount * 100) / 100;
                break;
            case 'round_up':
                $refund_amount = ceil($refund_amount * 100) / 100;
                break;
            default:
                $refund_amount = round($refund_amount, 2);
        }

        return [
            'success' => true,
            'subscription_id' => $subscription_id,
            'cancel_date' => $cancel_date,
            'cycle_days' => $cycle_days,
            'days_used' => $days_used,
            'days_unused' => $days_unused,
            'recurring_amount' => $recurring_amount,
            'daily_rate' => round($daily_rate, 4),
            'refund_amount' => $refund_amount,
            'currency' => $currency,
            'formatted' => [
                'refund' => wc_price($refund_amount, ['currency' => $currency]),
            ],
        ];
    }

    /**
     * Get one product's normalized recurring daily rate.
     *
     * @param int $product_id Product or variation ID.
     * @return float
     */
    public static function getProductDailyRate(int $product_id): float
    {
        $product_id = absint($product_id);
        $product = wc_get_product($product_id);

        if (!$product instanceof \WC_Product) {
            return 0.0;
        }

        $price = self::resolveProductPrice($product);
        $period = (string) (get_post_meta($product_id, '_subscription_period', true) ?: 'month');
        $interval = absint(get_post_meta($product_id, '_subscription_interval', true)) ?: 1;
        $cycle_days = self::getCycleDays($period, $interval);

        return $cycle_days > 0 ? $price / $cycle_days : 0.0;
    }

    /**
     * Get the daily-rate boundaries used to classify targets for a product.
     *
     * @param int $product_id Source product or variation ID.
     * @return array{daily_rate: float, downgrade_max: float, crossgrade_min: float, crossgrade_max: float, upgrade_min: float, tolerance_percent: int}
     */
    public static function getSwitchTypeThresholds(int $product_id): array
    {
        $daily_rate = self::getProductDailyRate($product_id);
        $tolerance = $daily_rate * self::SWITCH_TYPE_TOLERANCE;
        $lower_bound = max(0.0, $daily_rate - $tolerance);
        $upper_bound = $daily_rate + $tolerance;

        return [
            'daily_rate' => $daily_rate,
            'downgrade_max' => $lower_bound,
            'crossgrade_min' => $lower_bound,
            'crossgrade_max' => $upper_bound,
            'upgrade_min' => $upper_bound,
            'tolerance_percent' => (int) round(self::SWITCH_TYPE_TOLERANCE * 100),
        ];
    }

    /**
     * Determine switch type based on prices
     *
     * @param int      $current_product_id Current product ID
     * @param int      $new_product_id     New product ID
     * @param int|null $subscription_id    Current subscription ID. When given, the
     *                                     current plan's price/period/interval are
     *                                     read from the subscription record (which
     *                                     may differ from product meta, e.g. for
     *                                     flexible subscriptions).
     * @return string 'upgrade', 'downgrade', or 'crossgrade'
     */
    public static function determineSwitchType(int $current_product_id, int $new_product_id, ?int $subscription_id = null): string
    {
        $current_price = self::getProductRecurringPrice($current_product_id);
        $current_period = (string) (get_post_meta($current_product_id, '_subscription_period', true) ?: 'month');
        $current_interval = absint(get_post_meta($current_product_id, '_subscription_interval', true)) ?: 1;
        $new_daily = self::getProductDailyRate($new_product_id);

        // Prefer the subscription's actual billing terms over product defaults.
        if ($subscription_id !== null && $subscription_id > 0) {
            $subscription_price = (float) get_post_meta($subscription_id, '_recurring_amount', true);
            $subscription_period = (string) get_post_meta($subscription_id, '_billing_period', true);
            $subscription_interval = absint(get_post_meta($subscription_id, '_billing_interval', true));

            if ($subscription_price > 0) {
                $current_price = $subscription_price;
            }
            if ('' !== $subscription_period) {
                $current_period = $subscription_period;
            }
            if ($subscription_interval > 0) {
                $current_interval = $subscription_interval;
            }
        }

        $cycle_days = self::getCycleDays($current_period, $current_interval);
        $current_daily = $cycle_days > 0 ? $current_price / $cycle_days : 0.0;

        // Allow 5% tolerance for "same price" (crossgrade)
        $tolerance = $current_daily * self::SWITCH_TYPE_TOLERANCE;

        if ($new_daily > $current_daily + $tolerance) {
            return 'upgrade';
        } elseif ($new_daily < $current_daily - $tolerance) {
            return 'downgrade';
        }

        return 'crossgrade';
    }

    /**
     * Get product recurring price
     *
     * @param int $product_id Product ID
     * @return float
     */
    private static function getProductRecurringPrice(int $product_id): float
    {
        $product = wc_get_product($product_id);
        if (!$product) {
            return 0;
        }

        return self::resolveProductPrice($product);
    }

    /**
     * Get number of days in a billing cycle
     *
     * @param string $period   Billing period (day, week, month, year)
     * @param int    $interval Billing interval
     * @return int
     */
    public static function getCycleDays(string $period, int $interval = 1): int
    {
        $days_map = [
            'day' => 1,
            'week' => 7,
            'month' => 30, // Approximation
            'year' => 365,
        ];

        $base_days = $days_map[$period] ?? 30;
        return $base_days * $interval;
    }

    /**
     * Get days used since last payment
     *
     * @param string      $last_payment_date Last payment date
     * @param string|null $current_date      Current date (defaults to now)
     * @return float
     */
    public static function getDaysUsed(string $last_payment_date, ?string $current_date = null): float
    {
        if (empty($last_payment_date)) {
            return 0;
        }

        $current_date = $current_date ?? current_time('mysql', true);
        $diff = strtotime($current_date) - strtotime($last_payment_date);

        return round(max(0, $diff / DAY_IN_SECONDS), 2);
    }

    /**
     * Format a day count without dropping useful fractional precision.
     *
     * @param float $days      Day count.
     * @param int   $precision Maximum decimal places.
     * @return string
     */
    public static function formatDayCount(float $days, int $precision = 4): string
    {
        $rounded = round($days, $precision);

        if (abs($rounded - round($rounded)) < 0.000001) {
            return (string) (int) round($rounded);
        }

        return rtrim(rtrim(number_format($rounded, $precision, '.', ''), '0'), '.');
    }

    /**
     * Get switch fee based on switch type
     *
     * @param string $switch_type Switch type (upgrade, downgrade, crossgrade)
     * @return float
     */
    private static function getSwitchFee(string $switch_type): float
    {
        $fees = arraysubs_get_setting('proration.switch_fees', []);

        return floatval($fees[$switch_type] ?? 0);
    }

    /**
     * Whether a subscription has at least one plan it can actually switch to.
     *
     * Same eligibility rules as getAvailableSwitchOptions(), without the
     * proration previews, so a portal page can decide whether to offer the
     * "Change Plan" button at all instead of opening a modal that can only say
     * "No plan changes available for this subscription." — the permanent state
     * for a Subscription Box or Bundle, which configures no switch targets.
     *
     * @param int $subscription_id Subscription ID.
     * @return bool
     */
    public static function hasAvailableSwitchOptions(int $subscription_id): bool
    {
        $subscription_id = absint($subscription_id);
        $subscription = arraysubs_get_subscription($subscription_id);

        if (!$subscription instanceof \WP_Post) {
            return false;
        }

        $current_product_id = absint(
            get_post_meta($subscription_id, '_variation_id', true)
                ?: get_post_meta($subscription_id, '_product_id', true)
        );

        if ($current_product_id <= 0) {
            return false;
        }

        $buckets = [
            'upgrade'    => ['_arraysubs_upgrade_products', 'plan_switching.allow_upgrades'],
            'downgrade'  => ['_arraysubs_downgrade_products', 'plan_switching.allow_downgrades'],
            'crossgrade' => ['_arraysubs_crossgrade_products', 'plan_switching.allow_crossgrades'],
        ];

        foreach ($buckets as $type => [$meta_key, $setting_key]) {
            if (!(bool) arraysubs_get_setting($setting_key, true)) {
                continue;
            }

            $targets = get_post_meta($current_product_id, $meta_key, true);

            foreach ((array) ($targets ?: []) as $target_id) {
                $target_id = absint($target_id);

                if ($target_id <= 0) {
                    continue;
                }

                $eligibility = self::validateSwitchTarget($subscription_id, $target_id);

                if (!is_wp_error($eligibility) && ($eligibility['switch_type'] ?? '') === $type) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Get available switch options for a subscription
     *
     * @param int $subscription_id Subscription ID
     * @return array
     */
    public static function getAvailableSwitchOptions(int $subscription_id): array
    {
        $subscription_id = absint($subscription_id);
        $subscription = arraysubs_get_subscription($subscription_id);

        if (!$subscription instanceof \WP_Post) {
            return [];
        }

        // Get current product
        $current_product_id = get_post_meta($subscription_id, '_variation_id', true)
            ?: get_post_meta($subscription_id, '_product_id', true);

        if (!$current_product_id) {
            return [];
        }

        $current_quantity = max(1, absint(get_post_meta($subscription_id, '_quantity', true)));

        // Honor the global Allowed Switch Types toggles. When a switch type is
        // disabled, return an empty list for that bucket so the UI cannot offer
        // it even if the product is configured with target plans.
        $allow_upgrades = (bool) arraysubs_get_setting('plan_switching.allow_upgrades', true);
        $allow_downgrades = (bool) arraysubs_get_setting('plan_switching.allow_downgrades', true);
        $allow_crossgrades = (bool) arraysubs_get_setting('plan_switching.allow_crossgrades', true);

        // Get configured switch options
        $upgrade_products = $allow_upgrades
            ? (get_post_meta($current_product_id, '_arraysubs_upgrade_products', true) ?: [])
            : [];
        $downgrade_products = $allow_downgrades
            ? (get_post_meta($current_product_id, '_arraysubs_downgrade_products', true) ?: [])
            : [];
        $crossgrade_products = $allow_crossgrades
            ? (get_post_meta($current_product_id, '_arraysubs_crossgrade_products', true) ?: [])
            : [];

        $options = [
            'upgrades' => [],
            'downgrades' => [],
            'crossgrades' => [],
        ];

        // Always preview options against the admin-configured proration type
        // so what the customer sees in the modal matches what the server will
        // actually charge during executeSwitch.
        $configured_proration_type = (string) arraysubs_get_setting(
            'plan_switching.proration_type',
            self::PRORATE_IMMEDIATELY
        );
        if (!in_array($configured_proration_type, [self::PRORATE_IMMEDIATELY, self::APPLY_AT_RENEWAL, self::NO_PRORATION], true)) {
            $configured_proration_type = self::PRORATE_IMMEDIATELY;
        }

        // Process function
        $process_products = function ($products, $type) use ($current_product_id, $subscription_id, $current_quantity, $configured_proration_type, &$options) {
            foreach ((array) $products as $product_id) {
                $product_id = absint($product_id);
                $product = wc_get_product($product_id);
                $eligibility = self::validateSwitchTarget($subscription_id, $product_id);

                if (
                    !$product instanceof \WC_Product
                    || is_wp_error($eligibility)
                    || ($eligibility['switch_type'] ?? '') !== $type
                ) {
                    continue;
                }

                $price = self::resolveProductPrice($product);
                $billing_period = get_post_meta(absint($product_id), '_subscription_period', true) ?: 'month';
                $billing_interval = absint(get_post_meta(absint($product_id), '_subscription_interval', true)) ?: 1;

                // Force switch type label based on category (settings)
                $label_type = $type;

                // Get product name with variation suffix and product URL
                $product_name = arraysubs_get_subscription_product_name($product);
                $product_url = $product->get_permalink();

                $option = [
                    'product_id' => absint($product_id),
                    'name' => $product_name,
                    'product_name' => $product_name,
                    'product_url' => $product_url,
                    'price' => $price,
                    'formatted_price' => self::formatPriceWithPeriod($price, $billing_period, $billing_interval),
                    'billing_period' => $billing_period,
                    'billing_interval' => $billing_interval,
                    'switch_type' => $label_type,
                ];

                // Calculate proration preview using the admin-configured type
                $proration = self::calculate(
                    $subscription_id,
                    absint($product_id),
                    $configured_proration_type,
                    $current_quantity
                );
                if ($proration['success']) {
                    $option['proration'] = [
                        'credit' => $proration['credit_amount'],
                        'charge' => $proration['charge_amount'] ?? 0,
                        'net' => $proration['net_amount'],
                        'refund' => $proration['refund_amount'] ?? 0,
                        'switch_fee' => $proration['switch_fee'] ?? 0,
                        'formatted' => $proration['formatted'],
                    ];
                }

                $options[$type . 's'][] = $option;
            }
        };

        $process_products($upgrade_products, 'upgrade');
        $process_products($downgrade_products, 'downgrade');
        $process_products($crossgrade_products, 'crossgrade');

        return $options;
    }

    /**
     * Format price with billing period for display
     *
     * @param float  $price           Price amount
     * @param string $billing_period  Billing period (day, week, month, year)
     * @param int    $billing_interval Billing interval
     * @return string Formatted price string
     */
    private static function formatPriceWithPeriod(float $price, string $billing_period, int $billing_interval): string
    {
        $formatted_price = wc_price($price);

        $period_labels = [
            'day' => sprintf(
                /* translators: %d: number of days subscription is paused */
                _n('%d day', '%d days', $billing_interval, 'arraysubs'),
                $billing_interval
            ),
            'week' => sprintf(
                /* translators: %d: number of weeks */
                _n('%d week', '%d weeks', $billing_interval, 'arraysubs'),
                $billing_interval
            ),
            'month' => sprintf(
                /* translators: %d: number of months */
                _n('%d month', '%d months', $billing_interval, 'arraysubs'),
                $billing_interval
            ),
            'year' => sprintf(
                /* translators: %d: number of years */
                _n('%d year', '%d years', $billing_interval, 'arraysubs'),
                $billing_interval
            ),
        ];

        $period_label = $period_labels[$billing_period] ?? $billing_period;

        if ($billing_interval > 1) {
            $period_label = sprintf($period_label, $billing_interval);
        }

        return sprintf(
            /* translators: 1: price, 2: billing period */
            __('%1$s / %2$s', 'arraysubs'),
            $formatted_price,
            $period_label
        );
    }
}
