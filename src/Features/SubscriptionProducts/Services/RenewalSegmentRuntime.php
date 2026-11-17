<?php

/**
 * Renewal Segment Runtime
 *
 * Applies a stored renewal segment plan to the core renewal-sync pipeline.
 * Core owns this runtime because free product types such as Subscription Box
 * can provide a segment plan, while Pro may expose additional configuration
 * interfaces for ordinary subscription products.
 *
 * @package ArraySubs\Features\SubscriptionProducts\Services
 */

namespace ArraySubs\Features\SubscriptionProducts\Services;

defined('ABSPATH') || exit;

use ArraySubs\Supports\RenewalSegmentPlan as SegmentPlan;

/**
 * Shared first-charge and renewal-boundary behavior for segment plans.
 */
class RenewalSegmentRuntime
{
    /**
     * Enable auto-loading through the SubscriptionProducts provider.
     *
     * @var bool
     */
    public static $loadable = true;

    /**
     * Register the shared runtime hooks.
     */
    public function __construct()
    {
        add_filter('arraysubs_subscription_data_supports_renewal_sync', [$this, 'filterSupportsRenewalSync'], 10, 2);
        add_filter('arraysubs_renewal_sync_context', [$this, 'filterRenewalSyncContext'], 10, 4);
        add_filter('arraysubs_subscription_cart_item_data', [$this, 'appendCartItemSegmentNote'], 10, 4);
    }

    /**
     * Make renewal sync eligible for products that enable a segment plan,
     * regardless of the global renewal-sync setting.
     *
     * @param bool  $supports          Current support decision.
     * @param array $subscription_data Subscription product data.
     * @return bool
     */
    public function filterSupportsRenewalSync(bool $supports, array $subscription_data): bool
    {
        if ($supports) {
            return true;
        }

        $product_id = (int) ($subscription_data['product_id'] ?? 0);

        if ($product_id <= 0) {
            return false;
        }

        $period       = (string) ($subscription_data['period'] ?? 'month');
        $trial_length = (int) ($subscription_data['trial_length'] ?? 0);

        if ('lifetime' === $period || $trial_length > 0) {
            return false;
        }

        $config = SegmentPlan::getConfig($product_id);

        if (null === $config) {
            return false;
        }

        $effective_cycle_days = SegmentPlan::getNominalCycleDays(
            $period,
            max(1, (int) ($subscription_data['interval'] ?? 1))
        );

        return (int) $config['cycle_days'] === $effective_cycle_days;
    }

    /**
     * Apply the product's segment plan to the renewal-sync context.
     *
     * @param array  $context           Renewal sync context.
     * @param array  $subscription_data Subscription product data.
     * @param int    $quantity          Cart/order item quantity.
     * @param string $start_date        UTC MySQL datetime.
     * @return array
     */
    public function filterRenewalSyncContext(array $context, array $subscription_data, int $quantity, string $start_date): array
    {
        $product_id = (int) ($subscription_data['product_id'] ?? 0);

        if ($product_id <= 0) {
            return $context;
        }

        $config = SegmentPlan::getConfig($product_id);

        if (null === $config) {
            return $context;
        }

        $effective_cycle_days = SegmentPlan::getNominalCycleDays(
            (string) ($subscription_data['period'] ?? 'month'),
            max(1, (int) ($subscription_data['interval'] ?? 1))
        );

        if ((int) $config['cycle_days'] !== $effective_cycle_days) {
            return $context;
        }

        if (empty($context['applies']) || empty($context['cycle_start_date']) || empty($context['next_payment_date'])) {
            return $context;
        }

        $effective_start = '' !== $start_date ? $start_date : (string) ($context['start_date'] ?? '');
        $day_in_cycle     = SegmentPlan::getDayInCycle($effective_start, (string) $context['cycle_start_date']);

        if ($day_in_cycle < 1) {
            if (!function_exists('arraysubs_is_renewal_sync_enabled') || !arraysubs_is_renewal_sync_enabled()) {
                $context['applies']             = false;
                $context['reason']              = 'flex_day_unresolved';
                $context['initial_unit_amount'] = $context['full_unit_amount'];
                $context['initial_line_amount'] = $context['full_line_amount'];
                $context['proration_ratio']     = 1.0;
            }

            return $context;
        }

        $segment = SegmentPlan::resolveSegment($day_in_cycle, $config);

        if ($segment < 1) {
            return $context;
        }

        $context['flex_sync_enabled'] = true;
        $context['flex_segment']      = $segment;
        $context['flex_day_in_cycle'] = $day_in_cycle;

        $mode            = SegmentPlan::getSegmentMode($segment);
        $context['mode'] = $mode;

        if ('prorate' === $mode) {
            return $this->applyProratedFirstCharge($context, $subscription_data, $quantity, $effective_start);
        }

        $context['initial_unit_amount']    = $context['full_unit_amount'];
        $context['initial_line_amount']    = $context['full_line_amount'];
        $context['proration_ratio']        = 1.0;
        $context['gateway_minimum_amount'] = 0.0;

        if (SegmentPlan::MODE_NEXT_CYCLE === $mode) {
            $interval = max(1, (int) ($subscription_data['interval'] ?? 1));
            $period   = (string) ($subscription_data['period'] ?? 'month');

            $covered_cycle_start = (string) $context['next_payment_date'];
            $pushed_boundary     = SegmentPlan::pushBoundaryForward($covered_cycle_start, $interval, $period);

            if ('' === $pushed_boundary) {
                $context['mode'] = 'full';

                return $context;
            }

            $context['flex_covered_cycle_start'] = $covered_cycle_start;
            $context['cycle_start_date']         = $covered_cycle_start;
            $context['next_payment_date']        = $pushed_boundary;
        }

        return $context;
    }

    /**
     * Recompute the prorated first charge for segment two.
     *
     * @param array  $context           Renewal sync context.
     * @param array  $subscription_data Subscription product data.
     * @param int    $quantity          Cart/order item quantity.
     * @param string $start_date        UTC MySQL datetime.
     * @return array
     */
    private function applyProratedFirstCharge(array $context, array $subscription_data, int $quantity, string $start_date): array
    {
        if (!function_exists('arraysubs_calculate_renewal_sync_prorated_amount')) {
            return $context;
        }

        $quantity         = max(1, absint($quantity));
        $full_unit_amount = (float) $context['full_unit_amount'];

        $proration = arraysubs_calculate_renewal_sync_prorated_amount(
            $full_unit_amount,
            (string) $context['cycle_start_date'],
            (string) $context['next_payment_date'],
            $start_date
        );

        $context['initial_unit_amount']    = $proration['amount'];
        $context['initial_line_amount']    = $proration['amount'] * $quantity;
        $context['proration_ratio']        = $proration['ratio'];
        $context['gateway_minimum_amount'] = 0.0;

        if (function_exists('arraysubs_get_renewal_sync_gateway_minimum_amount')) {
            $currency       = function_exists('get_woocommerce_currency') ? get_woocommerce_currency() : 'USD';
            $minimum_amount = arraysubs_get_renewal_sync_gateway_minimum_amount((string) ($context['gateway_id'] ?? ''), null, $currency);
            $signup_fee     = max(0, (float) ($subscription_data['signup_fee'] ?? 0));
            $full_line      = (float) $context['full_line_amount'];

            if (
                $minimum_amount > 0
                && $context['initial_line_amount'] > 0
                && ($context['initial_line_amount'] + $signup_fee) < $minimum_amount
                && ($full_line + $signup_fee) >= $minimum_amount
            ) {
                $context['gateway_minimum_amount'] = $minimum_amount;
                $context['initial_line_amount']    = $minimum_amount - $signup_fee;
                $context['initial_unit_amount']    = $context['initial_line_amount'] / $quantity;
            }
        }

        return $context;
    }

    /**
     * Add the start date of the paid billing cycle as a cart/checkout row
     * when today's payment covers the next cycle.
     *
     * @param array $details   Structured subscription metadata rows.
     * @param array $cart_item Cart item data.
     * @param array $data      Subscription product data.
     * @param int   $quantity  Cart item quantity.
     * @return array
     */
    public function appendCartItemSegmentNote(array $details, array $cart_item, array $data, int $quantity): array
    {
        // A plan switch at checkout keeps the subscription's renewal date:
        // today's payment starts no new billing cycle.
        if (CartSummary::isMigration($cart_item)) {
            return $details;
        }

        $product_id = (int) ($data['product_id'] ?? 0);

        if ($product_id <= 0 || !SegmentPlan::isEnabled($product_id)) {
            return $details;
        }

        if (!function_exists('arraysubs_get_renewal_sync_context')) {
            return $details;
        }

        $gateway_context = function_exists('arraysubs_get_current_renewal_sync_gateway_context')
            ? arraysubs_get_current_renewal_sync_gateway_context()
            : ['id' => '', 'gateway' => null];

        $sync_context = arraysubs_get_renewal_sync_context(
            $data,
            max(1, absint($quantity)),
            '',
            (string) $gateway_context['id'],
            $gateway_context['gateway']
        );

        if (
            empty($sync_context['applies'])
            || SegmentPlan::MODE_NEXT_CYCLE !== ($sync_context['mode'] ?? '')
            || empty($sync_context['flex_covered_cycle_start'])
        ) {
            return $details;
        }

        $date_format         = get_option('date_format');
        $covered_cycle_start = function_exists('arraysubs_format_date_local')
            ? arraysubs_format_date_local((string) $sync_context['flex_covered_cycle_start'], $date_format)
            : (string) $sync_context['flex_covered_cycle_start'];

        $details[] = [
            'key'       => __('First billing cycle', 'arraysubs'),
            'value'     => sprintf(
                /* translators: %s: date the paid billing cycle starts */
                __('Starts %s', 'arraysubs'),
                esc_html($covered_cycle_start)
            ),
            'className' => 'arraysubs-subscription-meta arraysubs-subscription-meta--flex-sync-next-cycle',
        ];

        return $details;
    }
}
