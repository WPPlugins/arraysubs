<?php

/**
 * Refund Lifecycle Admin Trait
 *
 * Split from Hooks.php — verbatim method moves only, no logic changes.
 *
 * @package ArraySubs\Features\Refunds\Services\Traits
 */

namespace ArraySubs\Features\Refunds\Services\Traits;

defined('ABSPATH') || exit;


trait RefundLifecycleAdminTrait
{
    /**
     * Cancel subscription after full refund
     *
     * Delegates to the canonical helper so the lifecycle meta, scheduled-
     * cancel override detection, retry-state cleanup, and AS unscheduling
     * all happen in one place.
     *
     * @param int $subscription_id Subscription ID
     * @param int $order_id        Order ID
     * @return bool True when cancellation completed.
     */
    private function cancelSubscriptionAfterRefund(int $subscription_id, int $order_id): bool
    {
        // Refund-specific context (set BEFORE the helper so AutoNotes can
        // observe it during the synchronous status transition).
        update_post_meta($subscription_id, '_refund_cancellation_order_id', $order_id);
        update_post_meta($subscription_id, '_end_date', current_time('mysql', true));

        $cancelled = arraysubs_cancel_subscription_immediately(
            $subscription_id,
            __('Full refund processed', 'arraysubs'),
            'system'
        );

        if (!$cancelled) {
            return false;
        }

        // Add a refund-specific note alongside AutoNotes so the order
        // linkage stays visible in the subscription timeline.
        if (function_exists('arraysubs_add_subscription_note')) {
            arraysubs_add_subscription_note(
                $subscription_id,
                sprintf(
                    /* translators: %d: order ID */
                    __('Cancellation triggered by full refund of order #%d.', 'arraysubs'),
                    $order_id
                ),
                'system',
                0,
                [],
                'subscription'
            );
        }

        return true;
    }

    /**
     * Log refund to subscription meta
     *
     * @param int    $subscription_id Subscription ID
     * @param int    $order_id        Order ID
     * @param int    $refund_id       Refund ID
     * @param float  $amount          Refund amount
     * @param string $reason          Refund reason
     * @return bool True when the refund is present in the ledger.
     */
    private function ensureRefundLogged(
        int $subscription_id,
        int $order_id,
        int $refund_id,
        float $amount,
        string $reason
    ): bool
    {
        $refund_log = get_post_meta($subscription_id, '_refund_history', true);
        $refund_log = is_array($refund_log) ? $refund_log : [];
        $refund_exists = false;

        foreach ($refund_log as $entry) {
            if (
                !is_array($entry)
                || absint($entry['refund_id'] ?? 0) !== $refund_id
            ) {
                continue;
            }

            if (
                absint($entry['order_id'] ?? 0) !== $order_id
                || $this->toCurrencyUnits(abs((float) ($entry['amount'] ?? 0)))
                    !== $this->toCurrencyUnits($amount)
            ) {
                return false;
            }

            $refund_exists = true;
            break;
        }

        if (!$refund_exists) {
            $refund_log[] = [
                'date' => current_time('mysql', true),
                'order_id' => $order_id,
                'refund_id' => $refund_id,
                'amount' => $amount,
                'reason' => $reason,
            ];

            if (false === update_post_meta(
                $subscription_id,
                '_refund_history',
                $refund_log
            )) {
                return false;
            }
        }

        $persisted_log = get_post_meta($subscription_id, '_refund_history', true);

        if (!is_array($persisted_log)) {
            return false;
        }

        $persisted_entry_found = false;

        foreach ($persisted_log as $entry) {
            if (
                !is_array($entry)
                || absint($entry['refund_id'] ?? 0) !== $refund_id
            ) {
                continue;
            }

            if (
                absint($entry['order_id'] ?? 0) !== $order_id
                || $this->toCurrencyUnits(abs((float) ($entry['amount'] ?? 0)))
                    !== $this->toCurrencyUnits($amount)
            ) {
                return false;
            }

            $persisted_entry_found = true;
            break;
        }

        if (!$persisted_entry_found) {
            return false;
        }

        // The ledger is authoritative. Recompute even for an existing replay
        // entry so a crash between the history and aggregate writes heals the
        // stale _total_refunded value instead of preserving it forever.
        $total_refunded = array_sum(array_map(
            static function ($entry) {
                return is_array($entry) ? abs((float) ($entry['amount'] ?? 0)) : 0.0;
            },
            $persisted_log
        ));
        $total_updated = update_post_meta(
            $subscription_id,
            '_total_refunded',
            $total_refunded
        );
        $persisted_total = get_post_meta($subscription_id, '_total_refunded', true);

        if (
            false === $total_updated
            && $this->toCurrencyUnits((float) $persisted_total)
                !== $this->toCurrencyUnits($total_refunded)
        ) {
            return false;
        }

        return $this->toCurrencyUnits((float) $persisted_total)
            === $this->toCurrencyUnits($total_refunded);
    }

    /**
     * Display subscription refund info on order edit screen
     *
     * @param \WC_Order $order Order object
     */
    public function displaySubscriptionRefundInfo(\WC_Order $order): void
    {
        $linked = arraysubs_get_subscription_ids_for_order($order);
        $subscription_id = !empty($linked) ? $linked[0] : 0;
        if (!$subscription_id) {
            return;
        }

        $subscription = arraysubs_get_subscription(absint($subscription_id));
        if (!$subscription instanceof \WP_Post) {
            return;
        }

?>
        <div class="arraysubs-order-subscription-info">
            <p>
                <strong><?php esc_html_e('ArraySubs Subscription:', 'arraysubs'); ?></strong>
                <a href="<?php echo esc_url(admin_url('admin.php?page=arraysubs-mainadmin#/subscriptions/detail/' . $subscription_id)); ?>">
                    #<?php echo esc_html($subscription_id); ?>
                </a>
                (<?php echo esc_html(arraysubs_get_subscription_status_name((string) $subscription->post_status)); ?>)
            </p>
            <?php
            $total_refunded = get_post_meta($subscription_id, '_total_refunded', true);
            if ($total_refunded > 0) {
            ?>
                <p>
                    <strong><?php esc_html_e('Total Refunded:', 'arraysubs'); ?></strong>
                    <?php echo wp_kses_post(wc_price($total_refunded)); ?>
                </p>
            <?php
            }
            ?>
        </div>
    <?php
    }

    /**
     * Add prorated refund action to subscription admin
     *
     * @param int      $subscription_id Subscription ID
     * @param \WP_Post $subscription    Subscription post object
     */
    public function addProratedRefundAction(int $subscription_id, \WP_Post $subscription): void
    {
        // Only show for active subscriptions with renewals
        $last_payment_date = get_post_meta($subscription_id, '_last_payment_date', true);
        if (empty($last_payment_date)) {
            return;
        }

        // Calculate prorated refund preview
        $proration = \ArraySubs\Features\PlanSwitching\Services\ProrationCalculator::calculateProrationRefund($subscription_id);

        if (!$proration['success'] || $proration['refund_amount'] <= 0) {
            return;
        }

    ?>
        <div class="arraysubs-admin-action arraysubs-prorated-refund-action">
            <button
                type="button"
                class="button button-secondary"
                data-subscription-id="<?php echo esc_attr($subscription_id); ?>"
                data-refund-amount="<?php echo esc_attr($proration['refund_amount']); ?>"
                data-days-unused="<?php echo esc_attr($proration['days_unused']); ?>">
                <?php
                printf(
                    /* translators: %s: prorated refund amount */
                    esc_html__('Issue Prorated Refund (%s)', 'arraysubs'),
                    wp_kses_post($proration['formatted']['refund'])
                );
                ?>
            </button>
            <span class="description">
                <?php
                printf(
                    /* translators: %s: days unused */
                    esc_html__('%s days unused in current cycle', 'arraysubs'),
                    esc_html(\ArraySubs\Features\PlanSwitching\Services\ProrationCalculator::formatDayCount((float) $proration['days_unused']))
                );
                ?>
            </span>
        </div>
<?php
    }
}
