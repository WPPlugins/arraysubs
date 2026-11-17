<?php

/**
 * Renewal Spread Helpers
 *
 * Deterministic per-subscription spreading of the scheduled renewal legs.
 *
 * WHY: Renewal Sync anchors every synced subscription to the same period
 * boundary (e.g. 1st of the month 00:00:00 site time), so a large store
 * queues tens of thousands of Action Scheduler actions at the SAME second —
 * identical-timestamp claim contention, lock storms, and a mail burst.
 * Spreading each subscription's execution by a stable 0..window offset
 * dissolves the herd while changing nothing the customer or merchant sees:
 * `_next_payment_date` (the billing contract and the value every display,
 * export, and report reads) is never touched, and the next cycle always
 * derives from the logical due date, never from execution time.
 *
 * INVARIANTS:
 * - Offsets are POSITIVE-ONLY: RenewalProcessor::isRenewalDue() requires
 *   `_next_payment_date <= now` at charge time, so an early-running action
 *   would silently no-op.
 * - Offsets are DETERMINISTIC per subscription: every skip/pause/plan-switch
 *   /settings-save unschedules and reschedules, and a re-rolled offset would
 *   move the customer's charge moment around. crc32 of the ID reproduces
 *   the identical offset forever.
 * - Only the three renewal legs are spread (charge, invoice, reminder — see
 *   RenewalScheduler and EmailManager). Control-flow hops (resume, skipped
 *   cycle, backfill continuations) and the dunning retry (which promises the
 *   customer a specific time) are NEVER spread.
 *
 * @package ArraySubs\Functions
 * @since 1.0.0
 */

defined('ABSPATH') || exit;

if (!function_exists('arraysubs_get_renewal_spread_window_seconds')) {
    /**
     * Effective spread window in seconds.
     *
     * The configured window (renewals.spread_window_hours) capped to 25% of
     * the subscription's billing cycle so short cycles (daily/weekly) never
     * smear into their next period. 0 = spreading disabled.
     *
     * @param int $subscription_id Subscription ID for the cycle cap
     *                             (0 skips the cap).
     * @return int Window in seconds.
     */
    function arraysubs_get_renewal_spread_window_seconds(int $subscription_id = 0): int
    {
        $hours = (int) arraysubs_get_setting('renewals.spread_window_hours', 6);

        if ($hours <= 0) {
            return 0;
        }

        $window = $hours * HOUR_IN_SECONDS;

        if (
            $subscription_id > 0
            && class_exists(\ArraySubs\Features\RecurringBilling\Services\RenewalScheduler::class)
        ) {
            $cycle_hours = \ArraySubs\Features\RecurringBilling\Services\RenewalScheduler::getBillingCycleInHours($subscription_id);
            if ($cycle_hours > 0) {
                $window = min($window, (int) floor($cycle_hours * HOUR_IN_SECONDS / 4));
            }
        }

        return max(0, $window);
    }
}

if (!function_exists('arraysubs_get_renewal_spread_offset')) {
    /**
     * Deterministic spread offset for a subscription, in seconds.
     *
     * @param int $subscription_id Subscription ID.
     * @return int Offset in [0, window). 0 when spreading is off.
     */
    function arraysubs_get_renewal_spread_offset(int $subscription_id): int
    {
        if ($subscription_id <= 0) {
            return 0;
        }

        $window = arraysubs_get_renewal_spread_window_seconds($subscription_id);

        if ($window <= 0) {
            return 0;
        }

        // sprintf('%u') guards 32-bit signed crc32 overflow; the string seed
        // keeps the hash stable across PHP versions and platforms.
        $hash   = (int) sprintf('%u', crc32('arraysubs-spread-' . $subscription_id));
        $offset = $hash % $window;

        /**
         * Filter the renewal spread offset for a subscription.
         *
         * MUST return a non-negative integer — negative values are clamped
         * to 0 because the charge gate requires due <= now at execution.
         *
         * @param int $offset          Seconds added to the scheduled legs.
         * @param int $subscription_id Subscription ID.
         * @param int $window          Effective window in seconds.
         */
        $offset = apply_filters('arraysubs_renewal_spread_offset', $offset, $subscription_id, $window);

        return max(0, (int) $offset);
    }
}
