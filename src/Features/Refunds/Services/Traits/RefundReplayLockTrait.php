<?php

/**
 * Refund Replay Lock Trait
 *
 * Split from Hooks.php — verbatim method moves only, no logic changes.
 *
 * @package ArraySubs\Features\Refunds\Services\Traits
 */

namespace ArraySubs\Features\Refunds\Services\Traits;

defined('ABSPATH') || exit;

use ArraySubs\Supports\ActionScheduler;

trait RefundReplayLockTrait
{
    /**
     * Acquire the shared mutation lock before changing a subscription ledger.
     *
     * @param int $subscription_id Subscription ID.
     * @return bool
     */
    private function acquireSubscriptionRefundLock(int $subscription_id): bool
    {
        if (!function_exists('arraysubs_acquire_subscription_mutation_lock')) {
            return true;
        }

        for ($attempt = 0; $attempt < 4; $attempt++) {
            if (arraysubs_acquire_subscription_mutation_lock($subscription_id)) {
                return true;
            }

            if ($attempt < 3) {
                usleep(250000);
            }
        }

        return false;
    }

    /**
     * Release the shared subscription mutation lock.
     *
     * @param int $subscription_id Subscription ID.
     * @return void
     */
    private function releaseSubscriptionRefundLock(int $subscription_id): void
    {
        if (function_exists('arraysubs_release_subscription_mutation_lock')) {
            arraysubs_release_subscription_mutation_lock($subscription_id);
        }
    }

    /**
     * Queue an idempotent refund replay after transient processing contention.
     *
     * scheduleSingle() replaces an already-pending replay for the exact same
     * order/refund pair. This also guarantees that a replay action which hits
     * the lock again leaves a fresh future action instead of mistaking its
     * currently-running action for a pending retry.
     *
     * @param int $order_id  Order ID.
     * @param int $refund_id Refund ID.
     * @return void
     */
    private function scheduleRefundReplay(int $order_id, int $refund_id): void
    {
        $order_id = absint($order_id);
        $refund_id = absint($refund_id);
        $schedule_error = '';

        if ($order_id <= 0 || $refund_id <= 0) {
            return;
        }

        try {
            $scheduled = ActionScheduler::scheduleSingle(
                ActionScheduler::HOOK_REPLAY_ORDER_REFUND,
                time() + 15,
                [$order_id, $refund_id],
                ActionScheduler::GROUP_REFUNDS
            );
        } catch (\Throwable $exception) {
            $scheduled = false;
            $schedule_error = $exception->getMessage();
        }

        if (!$scheduled && function_exists('wc_get_logger')) {
            try {
                wc_get_logger()->error(
                    sprintf(
                        'Could not schedule refund replay for order #%1$d and refund #%2$d.%3$s',
                        $order_id,
                        $refund_id,
                        '' !== $schedule_error ? ' ' . $schedule_error : ''
                    ),
                    ['source' => 'arraysubs-refunds']
                );
            } catch (\Throwable) {
                // Logging must never make WooCommerce delete a saved refund.
            }
        }
    }

    /**
     * Record a deferred refund-processing exception for operators.
     *
     * @param int        $order_id  Order ID.
     * @param int        $refund_id Refund ID.
     * @param \Throwable $exception Processing exception.
     * @return void
     */
    private function logRefundReplayFailure(
        int $order_id,
        int $refund_id,
        \Throwable $exception
    ): void
    {
        if (!function_exists('wc_get_logger')) {
            return;
        }

        try {
            wc_get_logger()->error(
                sprintf(
                    'Deferred refund processing for order #%1$d and refund #%2$d: %3$s',
                    $order_id,
                    $refund_id,
                    $exception->getMessage()
                ),
                ['source' => 'arraysubs-refunds']
            );
        } catch (\Throwable) {
            // Logging must never make WooCommerce delete a saved refund.
        }
    }

    /**
     * Check a persisted per-subscription refund processing phase.
     *
     * @param \WC_Order_Refund $refund          Refund object.
     * @param int              $subscription_id Subscription ID.
     * @param string           $phase           Processing phase.
     * @return bool
     */
    private function isRefundPhaseComplete(
        \WC_Order_Refund $refund,
        int $subscription_id,
        string $phase
    ): bool
    {
        $refund->read_meta_data(true);
        $state = $refund->get_meta(
            '_arraysubs_refund_state_' . absint($subscription_id),
            true
        );

        return is_array($state) && 'yes' === ($state[$phase] ?? '');
    }

    /**
     * Persist a completed per-subscription processing phase.
     *
     * @param \WC_Order_Refund $refund          Refund object.
     * @param int              $subscription_id Subscription ID.
     * @param string           $phase           Processing phase.
     * @return void
     */
    private function markRefundPhaseComplete(
        \WC_Order_Refund $refund,
        int $subscription_id,
        string $phase
    ): void
    {
        $refund->read_meta_data(true);
        $meta_key = '_arraysubs_refund_state_' . absint($subscription_id);
        $state = $refund->get_meta($meta_key, true);
        $state = is_array($state) ? $state : [];
        $state[sanitize_key($phase)] = 'yes';
        $refund->update_meta_data($meta_key, $state);
        $refund->save_meta_data();
    }
}
