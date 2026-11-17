<?php

/**
 * Plan Switch Order Helpers Trait
 *
 * Split from PlanManager.php — verbatim method moves only, no logic changes.
 *
 * @package ArraySubs\Features\PlanSwitching\Services\Traits
 */

namespace ArraySubs\Features\PlanSwitching\Services\Traits;

defined('ABSPATH') || exit;


trait PlanSwitchOrderHelpersTrait
{
    /**
     * Get raw product references from a subscription.
     *
     * @param int $subscription_id Subscription ID.
     * @return array{product_id: int, variation_id: int}
     */
    private static function getSubscriptionProductReferences(int $subscription_id): array
    {
        return [
            'product_id' => absint(get_post_meta($subscription_id, '_product_id', true)),
            'variation_id' => absint(get_post_meta($subscription_id, '_variation_id', true)),
        ];
    }

    /**
     * Resolve the exact raw references for a target product or variation.
     *
     * @param int $target_product_id Product or variation ID.
     * @return array{product_id: int, variation_id: int}
     */
    private static function getTargetProductReferences(int $target_product_id): array
    {
        $product = wc_get_product($target_product_id);
        if (!$product instanceof \WC_Product) {
            return ['product_id' => 0, 'variation_id' => 0];
        }

        return $product->is_type('variation')
            ? [
                'product_id' => absint($product->get_parent_id()),
                'variation_id' => $target_product_id,
            ]
            : [
                'product_id' => $target_product_id,
                'variation_id' => 0,
            ];
    }

    /**
     * Resolve the one current payable switch order under the subscription lock.
     *
     * Stale authenticated artifacts are cleaned before this locked read. Any
     * remaining invalid artifact stays fail-closed for administrator review.
     *
     * @param int $subscription_id Subscription ID.
     * @return \WC_Order|false|\WP_Error
     */
    private static function getOpenProrationOrder(int $subscription_id)
    {
        $candidate_ids = [];
        $claimed_order_id = absint(get_post_meta($subscription_id, self::PENDING_ORDER_META, true));
        if ($claimed_order_id > 0) {
            $candidate_ids[] = $claimed_order_id;
        }

        $orders = wc_get_orders([
            'limit' => 20,
            'status' => array_keys(wc_get_order_statuses()),
            'meta_key' => '_arraysubs_subscription_id',
            'meta_value' => $subscription_id,
            'orderby' => 'date',
            'order' => 'DESC',
            'return' => 'objects',
        ]);

        foreach ($orders as $order) {
            if ($order instanceof \WC_Order) {
                $candidate_ids[] = $order->get_id();
            }
        }

        $candidate_ids = array_values(array_unique(array_filter(array_map('absint', $candidate_ids))));
        foreach ($candidate_ids as $candidate_id) {
            $order = self::reloadOrder($candidate_id);
            if (!$order instanceof \WC_Order || $order->get_meta('_arraysubs_order_type') !== 'plan_switch') {
                continue;
            }

            if ($order->has_status(['cancelled', 'refunded', 'trash'])) {
                continue;
            }

            $contract = self::getProrationOrderContract($order);
            if (is_wp_error($contract)) {
                if (
                    $order->is_paid()
                    || $order->has_status([
                        'processing',
                        'completed',
                        self::CREDIT_ONLY_ORDER_STATUS,
                    ])
                ) {
                    return new \WP_Error(
                        'invalid_paid_plan_switch_order',
                        __('A paid plan-switch order requires administrator review before another switch can start.', 'arraysubs')
                    );
                }

                return new \WP_Error(
                    'invalid_unpaid_plan_switch_order',
                    __('An invalid plan-switch order requires safe cleanup before another switch can start.', 'arraysubs')
                );
            }

            if (self::isProrationOrderFinalized($order)) {
                continue;
            }

            update_post_meta($subscription_id, self::PENDING_ORDER_META, $order->get_id());
            if (absint(get_post_meta($subscription_id, self::PENDING_ORDER_META, true)) !== $order->get_id()) {
                return new \WP_Error(
                    'plan_switch_order_claim_failed',
                    __('The pending plan-switch payment could not be claimed safely.', 'arraysubs')
                );
            }

            return $order;
        }

        if ($claimed_order_id > 0) {
            delete_post_meta($subscription_id, self::PENDING_ORDER_META, $claimed_order_id);
        }

        return false;
    }

    /**
     * Cancel and release authenticated stale unpaid orders before new locks begin.
     *
     * Cleanup delegates to the canonical source+switch refund, subscription,
     * payment lock scope. An unauthenticated artifact is never silently
     * cancelled because its possible reservation cannot be identified safely.
     *
     * @param int $subscription_id Subscription ID.
     * @return true|\WP_Error
     */
    private static function cleanupStaleProrationOrders(int $subscription_id)
    {
        $subscription_id = absint($subscription_id);
        if ($subscription_id <= 0) {
            return new \WP_Error(
                'invalid_subscription',
                __('Subscription not found', 'arraysubs')
            );
        }

        $claimed_order_id = absint(get_post_meta(
            $subscription_id,
            self::PENDING_ORDER_META,
            true
        ));
        $candidate_ids = $claimed_order_id > 0 ? [$claimed_order_id] : [];
        $orders = wc_get_orders([
            'limit' => 50,
            'status' => array_keys(wc_get_order_statuses()),
            'meta_key' => '_arraysubs_subscription_id',
            'meta_value' => $subscription_id,
            'orderby' => 'date',
            'order' => 'DESC',
            'return' => 'objects',
        ]);
        foreach ($orders as $order) {
            if ($order instanceof \WC_Order) {
                $candidate_ids[] = $order->get_id();
            }
        }

        $candidate_ids = array_values(array_unique(array_filter(array_map(
            'absint',
            $candidate_ids
        ))));
        foreach ($candidate_ids as $candidate_id) {
            $order = self::reloadOrder($candidate_id);
            if (
                !$order instanceof \WC_Order
                || 'plan_switch' !== (string) $order->get_meta('_arraysubs_order_type', true)
                || self::isProrationOrderFinalized($order)
            ) {
                continue;
            }

            if (
                $order->is_paid()
                || $order->has_status([
                    'processing',
                    'completed',
                    self::CREDIT_ONLY_ORDER_STATUS,
                    'refunded',
                ])
            ) {
                continue;
            }

            $relaxed_contract = self::getProrationOrderContract(
                $order,
                true,
                false,
                true
            );
            if (is_wp_error($relaxed_contract)) {
                return new \WP_Error(
                    'plan_switch_stale_order_unauthenticated',
                    __('A stale plan-switch order could not be authenticated for safe cleanup.', 'arraysubs')
                );
            }

            if (absint($relaxed_contract['subscription_id'] ?? 0) !== $subscription_id) {
                return new \WP_Error(
                    'plan_switch_subscription_mismatch',
                    __('A stale plan-switch order belongs to a different subscription.', 'arraysubs')
                );
            }

            $current_contract = self::getProrationOrderContract($order);
            $is_stale = $order->has_status(['cancelled', 'trash'])
                || is_wp_error($current_contract)
                || ($claimed_order_id > 0 && $claimed_order_id !== $candidate_id);
            if (!$is_stale) {
                continue;
            }

            $cleanup = self::abandonPendingProrationOrder(
                $subscription_id,
                $candidate_id,
                __('Stale plan-switch payment cancelled before replacement.', 'arraysubs')
            );
            if (is_wp_error($cleanup)) {
                return $cleanup;
            }
        }

        return true;
    }

    /**
     * Clear the canonical order claim only when it still belongs to this order.
     *
     * @param int $subscription_id Subscription ID.
     * @param int $order_id        Processed order ID.
     * @return void
     */
    private static function clearPendingOrderClaim(int $subscription_id, int $order_id): void
    {
        if (absint(get_post_meta($subscription_id, self::PENDING_ORDER_META, true)) === $order_id) {
            delete_post_meta($subscription_id, self::PENDING_ORDER_META, $order_id);
        }
    }

    /**
     * Reload an order through its data store, bypassing request-local caches.
     *
     * @param int $order_id Order ID.
     * @return \WC_Order|null
     */
    private static function reloadOrder(int $order_id): ?\WC_Order
    {
        $order = wc_get_order($order_id);
        if (!$order instanceof \WC_Order) {
            return null;
        }

        $order->get_data_store()->read($order);
        $order->read_meta_data(true);

        return $order;
    }

    /**
     * Force authoritative post and post-meta reads for a subscription.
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
     * Log an internal throwable without exposing its message to REST clients.
     *
     * @param string     $message         Safe log summary.
     * @param int        $subscription_id Subscription ID.
     * @param \Throwable $throwable       Internal failure.
     * @return void
     */
    private static function logInternalFailure(
        string $message,
        int $subscription_id,
        \Throwable $throwable
    ): void {
        if (!function_exists('wc_get_logger')) {
            return;
        }

        try {
            wc_get_logger()->error(
                sprintf(
                    '%1$s Subscription #%2$d; exception %3$s.',
                    $message,
                    $subscription_id,
                    get_class($throwable)
                ),
                ['source' => 'arraysubs-plan-switch']
            );
        } catch (\Throwable) {
            // Logging must never interrupt the recovery path.
        }
    }
}
