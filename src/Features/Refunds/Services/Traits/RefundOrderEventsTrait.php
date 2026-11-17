<?php

/**
 * Refund Order Events Trait
 *
 * Split from Hooks.php — verbatim method moves only, no logic changes.
 *
 * @package ArraySubs\Features\Refunds\Services\Traits
 */

namespace ArraySubs\Features\Refunds\Services\Traits;

defined('ABSPATH') || exit;

use ArraySubs\Supports\ActionScheduler;

trait RefundOrderEventsTrait
{
    /**
     * Handle WooCommerce order refunded event
     *
     * @param int $order_id   Order ID
     * @param int $refund_id  Refund ID
     */
    public function onOrderRefunded(int $order_id, int $refund_id): void
    {
        try {
            $this->processOrderRefunded($order_id, $refund_id);
        } catch (\Throwable $exception) {
            // WooCommerce catches callback exceptions by deleting the refund,
            // even when the gateway has already moved money. Keep the native
            // refund intact and resume the uncommitted phase asynchronously.
            $this->scheduleRefundReplay($order_id, $refund_id);
            $this->logRefundReplayFailure($order_id, $refund_id, $exception);
        }
    }

    /**
     * Process one persisted refund as an idempotent sequence of phases.
     *
     * @param int $order_id  Order ID.
     * @param int $refund_id Refund ID.
     * @return void
     */
    private function processOrderRefunded(int $order_id, int $refund_id): void
    {
        $order = wc_get_order($order_id);
        if (!$order instanceof \WC_Order) {
            return;
        }

        if ($this->isAuthenticatedPlanSwitchOrder($order) || $this->isUnpaidTakenRenewalOrder($order)) {
            return;
        }

        // Get refund details
        $refund = wc_get_order($refund_id);
        if (
            !$refund instanceof \WC_Order_Refund
            || $refund->get_parent_id() !== $order_id
        ) {
            return;
        }

        if ('yes' === $refund->get_meta('_arraysubs_switch_compensation', true)) {
            return;
        }

        $subscription_ids = $this->getSubscriptionIdsForRefund($refund, $order);
        $has_rejected_context = 'yes' === $refund->get_meta(
            '_arraysubs_refund_context_invalid',
            true
        )
            || 'yes' === $refund->get_meta('_arraysubs_refund_context_ambiguous', true)
            || 'yes' === $refund->get_meta('_arraysubs_refund_context_unrelated', true);
        $full_order_subscription_ids = (
            !$has_rejected_context
            && 'yes' === $refund->get_meta('_arraysubs_refund_full_order', true)
            && 'no' === $refund->get_meta('_arraysubs_refund_has_line_items', true)
        )
            ? $this->getRefundEligibleIdsForOrder($order)
            : [];

        if (empty($subscription_ids) && empty($full_order_subscription_ids)) {
            return;
        }

        $refund_amounts = empty($subscription_ids)
            ? []
            : $this->getRefundAmountsBySubscription(
                $refund,
                $order,
                $subscription_ids
            );
        if ($refund_amounts === null) {
            return;
        }

        $refund_reason = $refund->get_reason();
        $processed_subscription_ids = [];

        foreach ($subscription_ids as $subscription_id) {
            $subscription = arraysubs_get_subscription(absint($subscription_id));
            $refund_amount = (float) ($refund_amounts[$subscription_id] ?? 0);

            if (!$subscription instanceof \WP_Post || $refund_amount <= 0) {
                continue;
            }

            if (!$this->acquireSubscriptionRefundLock($subscription_id)) {
                $this->scheduleRefundReplay($order_id, $refund_id);
                return;
            }

            try {
                // Persisted refund allocations plus a per-subscription lock let
                // a replay resume after a mid-loop failure without recomputing
                // B from history already written for A.
                if (!$this->ensureRefundLogged(
                    $subscription_id,
                    $order_id,
                    $refund_id,
                    $refund_amount,
                    $refund_reason
                )) {
                    $this->scheduleRefundReplay($order_id, $refund_id);
                    return;
                }

                $processed_subscription_ids[] = absint($subscription_id);

                if (!$this->isRefundPhaseComplete($refund, $subscription_id, 'note')) {
                    if (function_exists('arraysubs_add_subscription_note')) {
                        $note_result = arraysubs_add_subscription_note(
                            absint($subscription_id),
                            sprintf(
                                /* translators: 1: refund amount, 2: order ID, 3: reason */
                                __('Refund processed: %1$s for order #%2$d. Reason: %3$s', 'arraysubs'),
                                wc_price($refund_amount),
                                $order_id,
                                $refund_reason ?: __('No reason provided', 'arraysubs')
                            ),
                            'system',
                            0,
                            [],
                            'subscription'
                        );

                        if (is_wp_error($note_result)) {
                            $this->scheduleRefundReplay($order_id, $refund_id);
                            return;
                        }
                    }

                    // A phase is complete only after its side effect returns.
                    // A crash between these calls leaves the phase replayable.
                    $this->markRefundPhaseComplete($refund, $subscription_id, 'note');
                }

                if (!$this->isRefundPhaseComplete($refund, $subscription_id, 'action')) {
                    do_action(
                        'arraysubs_subscription_order_refunded',
                        $subscription_id,
                        $order_id,
                        $refund_id,
                        $refund_amount
                    );
                    $this->markRefundPhaseComplete($refund, $subscription_id, 'action');
                }
            } finally {
                $this->releaseSubscriptionRefundLock($subscription_id);
            }
        }

        // A plan change paid at checkout bought no billing cycle: refunding
        // it returns that charge and leaves the subscription as it is.
        if ($this->isCheckoutMigrationOrder($order)) {
            return;
        }

        $quantity_subscription_ids = $this->getRefundQuantitySubscriptionIds(
            $refund,
            array_values(array_unique(array_merge(
                $subscription_ids,
                $full_order_subscription_ids
            )))
        );
        $lifecycle_subscription_ids = array_values(array_unique(array_merge(
            $processed_subscription_ids,
            $quantity_subscription_ids,
            $full_order_subscription_ids
        )));

        foreach ($lifecycle_subscription_ids as $subscription_id) {
            $subscription = arraysubs_get_subscription(absint($subscription_id));
            if (!$subscription instanceof \WP_Post) {
                continue;
            }

            if (!$this->acquireSubscriptionRefundLock($subscription_id)) {
                $this->scheduleRefundReplay($order_id, $refund_id);
                return;
            }

            try {
                if ($this->isRefundPhaseComplete($refund, $subscription_id, 'lifecycle')) {
                    continue;
                }

                $check_quantities = in_array($subscription_id, $quantity_subscription_ids, true);
                $is_amount_only_full_order = in_array(
                    $subscription_id,
                    $full_order_subscription_ids,
                    true
                );
                if (
                    !$is_amount_only_full_order
                    && !$this->isSubscriptionOrderFullyRefunded(
                        $subscription_id,
                        $order,
                        $check_quantities
                    )
                ) {
                    continue;
                }

                do_action(
                    'arraysubs_subscription_fully_refunded',
                    $subscription_id,
                    $order_id
                );

                // The core lifecycle listener is deliberately idempotent. A
                // replay after cancellation sees the terminal guard and can
                // safely finish this phase without cancelling twice.
                $subscription = arraysubs_get_subscription(absint($subscription_id));
                if (
                    !$subscription instanceof \WP_Post
                    || !in_array(
                        $subscription->post_status,
                        ['arraysubs-cancelled', 'arraysubs-expired'],
                        true
                    )
                ) {
                    $this->scheduleRefundReplay($order_id, $refund_id);
                    return;
                }

                $this->markRefundPhaseComplete($refund, $subscription_id, 'lifecycle');
            } finally {
                $this->releaseSubscriptionRefundLock($subscription_id);
            }
        }
    }

    /**
     * Handle WooCommerce's definitive full-refund event.
     *
     * @param int $order_id  Order ID.
     * @param int $refund_id Refund ID.
     */
    public function onOrderFullyRefunded(int $order_id, int $refund_id): void
    {
        $order = wc_get_order($order_id);
        if (!$order instanceof \WC_Order) {
            return;
        }

        if ($this->isAuthenticatedPlanSwitchOrder($order) || $this->isUnpaidTakenRenewalOrder($order)) {
            $this->definitive_full_refund_orders[$order_id] = true;
            return;
        }

        $refund = wc_get_order($refund_id);
        if (
            $refund instanceof \WC_Order_Refund
            && 'yes' === $refund->get_meta('_arraysubs_switch_compensation', true)
        ) {
            $this->definitive_full_refund_orders[$order_id] = true;
            return;
        }

        $this->definitive_full_refund_orders[$order_id] = true;
    }

    /**
     * Handle orders manually/gateway-set to Refunded status.
     *
     * @param int       $order_id Order ID.
     * @param \WC_Order $order    Order object.
     */
    public function onOrderStatusRefunded(int $order_id, $order): void
    {
        $order_id = absint($order_id);

        if (!$order instanceof \WC_Order) {
            $order = wc_get_order($order_id);
        }

        if (
            !$order instanceof \WC_Order
            || $order_id <= 0
            || $order->get_id() !== $order_id
        ) {
            return;
        }

        if (
            $this->isAuthenticatedPlanSwitchOrder($order)
            || $this->isCheckoutMigrationOrder($order)
            || $this->isUnpaidTakenRenewalOrder($order)
        ) {
            return;
        }

        // WooCommerce fires its definitive full-refund hook immediately
        // before changing the order status in the same request. Skip only
        // that duplicate path; persisted refund objects alone are not proof
        // that ArraySubs processed the lifecycle event.
        if (!empty($this->definitive_full_refund_orders[$order_id])) {
            return;
        }

        // A direct status transition bypasses wc_create_refund(), including its
        // pre-gateway source-order lock and reservation barrier. Re-enter the
        // canonical source-refund -> subscription order before cancellation.
        if (!ActionScheduler::acquireLock(
            ActionScheduler::HOOK_ORDER_REFUND_CREATION,
            [$order_id]
        )) {
            return;
        }

        try {
            $order = wc_get_order($order_id);
            if (
                !$order instanceof \WC_Order
                || !$order->has_status('refunded')
                || $this->isAuthenticatedPlanSwitchOrder($order)
                || $this->isCheckoutMigrationOrder($order)
                || $this->isUnpaidTakenRenewalOrder($order)
            ) {
                return;
            }

            $reservation_state = $this->getPlanSwitchCreditReservationState($order);
            if (
                !$reservation_state['valid']
                || $this->toCurrencyUnits($reservation_state['total']) > 0
            ) {
                // Invalid evidence and value still consumed by an authenticated
                // switch both fail closed: a status-only transition is not proof
                // that the customer entitlement should also be cancelled.
                return;
            }

            if (
                !function_exists('arraysubs_acquire_subscription_mutation_lock')
                || !function_exists('arraysubs_release_subscription_mutation_lock')
            ) {
                return;
            }

            $subscription_ids = array_values(array_unique(array_filter(array_map(
                'absint',
                $this->getRefundEligibleIdsForOrder($order)
            ))));
            sort($subscription_ids, SORT_NUMERIC);

            if (empty($subscription_ids)) {
                return;
            }

            $locked_subscription_ids = [];
            try {
                foreach ($subscription_ids as $subscription_id) {
                    if (!$this->acquireSubscriptionRefundLock($subscription_id)) {
                        return;
                    }

                    $locked_subscription_ids[] = $subscription_id;
                }

                foreach ($subscription_ids as $subscription_id) {
                    do_action(
                        'arraysubs_subscription_fully_refunded',
                        $subscription_id,
                        $order_id
                    );
                }
            } finally {
                foreach (array_reverse($locked_subscription_ids) as $subscription_id) {
                    $this->releaseSubscriptionRefundLock($subscription_id);
                }
            }
        } finally {
            ActionScheduler::releaseLock(
                ActionScheduler::HOOK_ORDER_REFUND_CREATION,
                [$order_id]
            );
        }
    }

    /**
     * Handle full refund of subscription
     *
     * @param int $subscription_id Subscription ID
     * @param int $order_id        Order ID
     * @return void
     */
    public function handleFullRefund(int $subscription_id, int $order_id): void
    {
        $subscription = arraysubs_get_subscription($subscription_id);
        if (!$subscription instanceof \WP_Post) {
            return;
        }

        if (in_array($subscription->post_status, ['arraysubs-cancelled', 'arraysubs-expired'], true)) {
            return;
        }

        // A completed full refund means the paid entitlement has been
        // reversed. Keep this independent from "refund on cancellation"
        // settings, which control the opposite direction: cancellation -> refund.
        if (!$this->cancelSubscriptionAfterRefund($subscription_id, $order_id)) {
            return;
        }

        // Fire action for extensions
        do_action('arraysubs_subscription_fully_refunded_processed', $subscription_id, $order_id, 'immediate');
    }

    /**
     * Check whether one subscription's attributable order amount is exhausted.
     *
     * @param int       $subscription_id Subscription ID.
     * @param \WC_Order $order           Source order.
     * @param bool      $check_quantities Whether linked item quantities must also be exhausted.
     * @return bool
     */
    private function isSubscriptionOrderFullyRefunded(
        int $subscription_id,
        \WC_Order $order,
        bool $check_quantities = false
    ): bool
    {
        $capacities = $this->getRemainingRefundCapacities($order, [$subscription_id]);

        if ($this->toCurrencyUnits((float) ($capacities[$subscription_id] ?? 0)) > 0) {
            return false;
        }

        if (!$check_quantities) {
            return true;
        }

        $has_quantity_item = false;

        foreach ($order->get_items('line_item') as $item_id => $item) {
            if (absint($item->get_meta('_subscription_id', true)) !== $subscription_id) {
                continue;
            }

            $quantity = abs((float) $item->get_quantity());
            if ($quantity <= 0) {
                continue;
            }

            $has_quantity_item = true;
            $refunded_quantity = abs((float) $order->get_qty_refunded_for_item($item_id));

            if (($quantity - $refunded_quantity) > 0.000001) {
                return false;
            }
        }

        return $has_quantity_item;
    }

    /**
     * Cancel all subscriptions linked to a fully refunded order.
     *
     * @param \WC_Order             $order  Order object.
     * @param \WC_Order_Refund|null $refund Refund object when WooCommerce created one.
     */
    private function processFullyRefundedOrder(
        \WC_Order $order,
        ?\WC_Order_Refund $refund = null
    ): void
    {
        if (
            $this->isAuthenticatedPlanSwitchOrder($order)
            || $this->isCheckoutMigrationOrder($order)
            || $this->isUnpaidTakenRenewalOrder($order)
        ) {
            return;
        }

        $subscription_ids = $refund instanceof \WC_Order_Refund
            ? $this->getSubscriptionIdsForRefund($refund, $order)
            : $this->getRefundEligibleIdsForOrder($order);

        if (empty($subscription_ids)) {
            return;
        }

        foreach ($subscription_ids as $subscription_id) {
            do_action('arraysubs_subscription_fully_refunded', absint($subscription_id), $order->get_id());
        }
    }
}
