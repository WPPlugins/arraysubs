<?php

/**
 * Retention Discount Cycles Service
 *
 * @package ArraySubs\Features\RecurringBilling\Services
 */

namespace ArraySubs\Features\RecurringBilling\Services;

defined('ABSPATH') || exit;

/**
 * Counts accepted retention discounts down once per paid renewal.
 *
 * Retention discounts are accepted through ArraySubs Pro's Cancellation Flow
 * and applied to renewal orders by core OrderCreation whenever the static
 * RetentionOfferProcessor class exists. This listener shares that same
 * class_exists gate, so apply and count-down stay paired in every state:
 * module switched off, Pro unlicensed or expired, and licensed. With Pro
 * deactivated neither runs and the remaining count is kept.
 */
class RetentionDiscountCycles
{
    /**
     * Enable auto-loading via AbstractLoader
     *
     * @var bool
     */
    public static $loadable = true;

    /**
     * Static Pro helper that owns the retention discount meta.
     *
     * Same class string OrderCreation uses to apply the discount fee.
     *
     * @var string
     */
    private const PROCESSOR = '\\ArraySubsPro\\Features\\CancellationFlow\\Services\\RetentionOfferProcessor';

    /**
     * Order meta listing the subscription IDs this renewal order has already
     * counted a retention cycle down for.
     *
     * @var string
     */
    private const COUNTED_META = '_arraysubs_retention_cycle_counted';

    /**
     * Register hooks.
     */
    public function __construct()
    {
        add_action('arraysubs_renewal_payment_complete', [$this, 'decrementRetentionDiscount'], 10, 2);
    }

    /**
     * Decrement retention discount cycles when a renewal is paid.
     *
     * Only orders that actually carried the retention fee count down. The
     * hook can fire again for the same order: OrderIntegration replays the
     * paid-order fan-out when a later listener throws, and
     * `_subscription_payment_processed` is written only after the whole
     * fan-out succeeds. The order therefore records each subscription it
     * counted in `_arraysubs_retention_cycle_counted`, so a replay never
     * costs the customer a second discounted renewal.
     *
     * @param int $subscription_id Subscription ID.
     * @param int $order_id        Renewal order ID.
     * @return void
     */
    public function decrementRetentionDiscount(int $subscription_id, int $order_id): void
    {
        $processor = self::PROCESSOR;

        if (!class_exists($processor)) {
            return;
        }

        $order = wc_get_order($order_id);

        if (!$order instanceof \WC_Order || !$processor::orderHasRetentionDiscount($order, $subscription_id)) {
            return;
        }

        // Read-then-write, but single-writer in practice: this hook fires
        // inside the per-order HOOK_ORDER_PAID_PROCESSING lock and the
        // subscription mutation lock.
        $counted = array_values(array_filter(array_map(
            'absint',
            (array) $order->get_meta(self::COUNTED_META, true)
        )));

        if (in_array($subscription_id, $counted, true)) {
            return;
        }

        $processor::decrementDiscountCycles($subscription_id);

        $counted[] = $subscription_id;
        $order->update_meta_data(self::COUNTED_META, $counted);
        $order->save();
    }
}
