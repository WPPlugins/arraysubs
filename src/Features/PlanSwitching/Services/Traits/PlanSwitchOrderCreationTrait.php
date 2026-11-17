<?php

/**
 * Plan Switch Order Creation Trait
 *
 * Split from PlanManager.php — verbatim method moves only, no logic changes.
 *
 * @package ArraySubs\Features\PlanSwitching\Services\Traits
 */

namespace ArraySubs\Features\PlanSwitching\Services\Traits;

defined('ABSPATH') || exit;

use ArraySubs\Supports\ActionScheduler;

trait PlanSwitchOrderCreationTrait
{
    /**
     * Resolve the latest paid-cycle order that may need refund serialization.
     *
     * @param int $subscription_id Subscription ID.
     * @return int|\WP_Error Order ID, zero, or a fail-closed ledger error.
     */
    private static function resolveCandidateCreditSourceOrderId(int $subscription_id)
    {
        $carried_source = self::resolveCurrentProrationValueSource($subscription_id);
        if (is_wp_error($carried_source)) {
            return $carried_source;
        }

        if (!empty($carried_source)) {
            return absint($carried_source['order_id'] ?? 0);
        }

        if (!function_exists('arraysubs_get_latest_settled_subscription_order')) {
            return 0;
        }

        $order = arraysubs_get_latest_settled_subscription_order($subscription_id);

        return $order instanceof \WC_Order ? $order->get_id() : 0;
    }

    /**
     * Resolve authenticated target-plan value from the latest same-cycle switch.
     *
     * The finalized order contract is the ledger. Its target charge represents
     * the value purchased for the remaining target cycle; the prior paid-order
     * reservation and any switch cash stay locked behind that value. A later
     * switch therefore consumes the target value instead of reusing the original
     * plan's larger charge.
     *
     * @param int $subscription_id Subscription ID.
     * @return array|\WP_Error Carry-forward source, empty array, or validation error.
     */
    public static function resolveCurrentProrationValueSource(int $subscription_id)
    {
        $subscription_id = absint($subscription_id);
        $subscription = arraysubs_get_subscription($subscription_id);
        if (!$subscription instanceof \WP_Post || 'arraysubs-active' !== $subscription->post_status) {
            return [];
        }

        $latest_cycle_order_timestamp = 0;
        if (function_exists('arraysubs_get_subscription_orders')) {
            foreach (arraysubs_get_subscription_orders($subscription_id, 'desc') as $candidate) {
                if (
                    !$candidate instanceof \WC_Order
                    || 'plan_switch' === (string) $candidate->get_meta('_arraysubs_order_type', true)
                    || (!$candidate->is_paid() && !($candidate->get_date_paid('edit') instanceof \WC_DateTime))
                ) {
                    continue;
                }

                $paid_date = $candidate->get_date_paid('edit');
                $latest_cycle_order_timestamp = $paid_date instanceof \WC_DateTime
                    ? $paid_date->getTimestamp()
                    : 0;
                break;
            }
        }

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
            if (
                !$order instanceof \WC_Order
                || $order instanceof \WC_Order_Refund
                || 'plan_switch' !== (string) $order->get_meta('_arraysubs_order_type', true)
            ) {
                continue;
            }

            $appears_finalized = 'yes' === (string) $order->get_meta(
                '_arraysubs_switch_processed',
                true
            );
            $contract = self::getProrationOrderContract($order, false, false, true);
            if (is_wp_error($contract)) {
                if ($appears_finalized) {
                    return new \WP_Error(
                        'plan_switch_cycle_value_invalid',
                        __('The latest plan-switch value ledger could not be authenticated.', 'arraysubs')
                    );
                }
                continue;
            }

            $fingerprint = self::hashContractValue($contract);
            if (!self::hasAuthenticatedProcessedMarker($order, $contract, $fingerprint)) {
                continue;
            }

            $processed_at = (string) $order->get_meta('_arraysubs_switch_processed_at', true);
            $processed_timestamp = strtotime($processed_at . ' UTC');
            if (false === $processed_timestamp) {
                return new \WP_Error(
                    'plan_switch_cycle_value_invalid',
                    __('The latest plan-switch ledger timestamp is invalid.', 'arraysubs')
                );
            }

            // A later paid renewal starts a new authoritative cycle and retires
            // every carry-forward value from the prior one.
            if ($latest_cycle_order_timestamp >= $processed_timestamp) {
                return [];
            }

            $new_plan = $contract['new_plan'];
            $current_references = self::getSubscriptionProductReferences($subscription_id);
            $current_next_payment = sanitize_text_field((string) get_post_meta(
                $subscription_id,
                '_next_payment_date',
                true
            ));
            if (
                $current_references['product_id'] !== absint($new_plan['product_id'] ?? 0)
                || $current_references['variation_id'] !== absint($new_plan['variation_id'] ?? 0)
                || max(1, absint(get_post_meta($subscription_id, '_quantity', true)))
                    !== absint($contract['quantity'] ?? 0)
                || sanitize_key((string) get_post_meta($subscription_id, '_billing_period', true))
                    !== sanitize_key((string) ($new_plan['billing_period'] ?? ''))
                || max(1, absint(get_post_meta($subscription_id, '_billing_interval', true)))
                    !== absint($new_plan['billing_interval'] ?? 0)
                || !hash_equals(
                    strtoupper(sanitize_text_field((string) get_post_meta($subscription_id, '_currency', true))),
                    strtoupper(sanitize_text_field((string) ($contract['currency'] ?? '')))
                )
                || !hash_equals(
                    sanitize_text_field((string) ($new_plan['next_payment_date'] ?? '')),
                    $current_next_payment
                )
            ) {
                return new \WP_Error(
                    'plan_switch_cycle_value_state_changed',
                    __('The subscription no longer matches its latest signed plan-switch value.', 'arraysubs')
                );
            }

            $refund_reservations = arraysubs_get_order_refund_reservation_state($order);
            $switch_reservations = arraysubs_get_order_plan_switch_credit_reservation_state($order);
            if (empty($refund_reservations['valid']) || empty($switch_reservations['valid'])) {
                return new \WP_Error(
                    'plan_switch_cycle_value_reservations_invalid',
                    __('The latest plan-switch value reservation ledger is invalid.', 'arraysubs')
                );
            }

            $charge_amount = (float) ($contract['cycle_value']['amount'] ?? 0);
            $attributed_refund = function_exists('arraysubs_get_subscription_order_refunded_amount')
                ? arraysubs_get_subscription_order_refunded_amount(
                    $subscription_id,
                    $order->get_id()
                )
                : 0.0;
            $refunded_amount = max(
                (float) $order->get_total_refunded(),
                $attributed_refund
            );
            $pending_refund = (float) (
                $refund_reservations['allocations'][$subscription_id] ?? 0
            );
            $reserved_switch_value = (float) (
                $switch_reservations['allocations'][$subscription_id] ?? 0
            );
            $available_amount = round(max(
                0.0,
                $charge_amount - $refunded_amount - $pending_refund - $reserved_switch_value
            ), max(0, min(8, (int) wc_get_price_decimals())));

            return [
                'source_type' => 'plan_switch',
                'source_contract' => $fingerprint,
                'order_id' => $order->get_id(),
                'charge_amount' => $charge_amount,
                'available_amount' => $available_amount,
                'paid_at' => $processed_at,
                'cycle_start' => (string) $contract['cycle_value']['starts_at'],
                'cycle_end' => (string) $contract['cycle_value']['ends_at'],
            ];
        }

        return [];
    }

    /**
     * Acquire source-refund then subscription locks for order creation.
     *
     * @param int $subscription_id Subscription ID.
     * @param int $source_order_id Paid-cycle source order ID.
     * @return bool Whether the complete scope is owned.
     */
    private static function acquireProrationCreationLocks(
        int $subscription_id,
        int $source_order_id
    ): bool {
        if ($subscription_id <= 0) {
            return false;
        }

        $subscription_args = [$subscription_id];
        $owns_subscription = ActionScheduler::ownsLock(
            ActionScheduler::HOOK_SUBSCRIPTION_MUTATION,
            $subscription_args,
            HOUR_IN_SECONDS
        );
        $owns_source_refund = $source_order_id > 0 && ActionScheduler::ownsLock(
            ActionScheduler::HOOK_ORDER_REFUND_CREATION,
            [$source_order_id],
            HOUR_IN_SECONDS
        );

        if ($owns_subscription && $source_order_id > 0 && !$owns_source_refund) {
            return false;
        }

        if (
            $source_order_id > 0
            && !ActionScheduler::acquireLock(
                ActionScheduler::HOOK_ORDER_REFUND_CREATION,
                [$source_order_id],
                HOUR_IN_SECONDS
            )
        ) {
            return false;
        }

        if (!ActionScheduler::acquireLock(
            ActionScheduler::HOOK_SUBSCRIPTION_MUTATION,
            $subscription_args,
            HOUR_IN_SECONDS
        )) {
            if ($source_order_id > 0) {
                ActionScheduler::releaseLock(
                    ActionScheduler::HOOK_ORDER_REFUND_CREATION,
                    [$source_order_id]
                );
            }

            return false;
        }

        return true;
    }

    /**
     * Release creation locks in reverse order.
     *
     * @param int $subscription_id Subscription ID.
     * @param int $source_order_id Paid-cycle source order ID.
     * @return void
     */
    private static function releaseProrationCreationLocks(
        int $subscription_id,
        int $source_order_id
    ): void {
        ActionScheduler::releaseLock(
            ActionScheduler::HOOK_SUBSCRIPTION_MUTATION,
            [$subscription_id]
        );

        if ($source_order_id > 0) {
            ActionScheduler::releaseLock(
                ActionScheduler::HOOK_ORDER_REFUND_CREATION,
                [$source_order_id]
            );
        }
    }
}
