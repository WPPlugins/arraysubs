<?php

/**
 * Renewal Respreader
 *
 * Chained Action Scheduler batches that re-derive the three scheduled
 * renewal legs (charge, invoice, reminder) from `_next_payment_date` for
 * every live subscription. Used when the spread window or invoice lead-time
 * settings change (already-queued actions sit at the OLD offsets), and once
 * on upgrade to spread a pre-existing identical-timestamp backlog.
 *
 * `_next_payment_date` itself is never touched — this only moves the
 * Action Scheduler execution timestamps.
 *
 * @package ArraySubs\Features\RecurringBilling\Services
 * @since 1.0.0
 */

namespace ArraySubs\Features\RecurringBilling\Services;

defined('ABSPATH') || exit;

use ArraySubs\Features\Emails\Services\EmailManager;
use ArraySubs\Supports\ActionScheduler;

/**
 * Re-spreads scheduled renewal legs in cursor-chained batches.
 */
class RenewalRespreader
{
    /**
     * Enable auto-loading
     *
     * @var bool
     */
    public static $loadable = true;

    /**
     * Subscriptions per batch.
     */
    const BATCH_SIZE = 100;

    /**
     * Constructor
     */
    public function __construct()
    {
        add_action(ActionScheduler::HOOK_RESPREAD_RENEWALS, [$this, 'handleBatch'], 10, 1);

        // Fires from arraysubs_save_settings() on BOTH save paths — the
        // admin settings screen AND an EasySetup import — so a spread/lead
        // change is re-anchored no matter how it was made.
        add_action('arraysubs_settings_updated', [$this, 'onSettingsUpdated'], 10, 3);
    }

    /**
     * Kick off a respread chain from cursor 0.
     *
     * @return void
     */
    public static function kickoff(): void
    {
        if (!ActionScheduler::isAvailable()) {
            return;
        }

        ActionScheduler::scheduleSingle(
            ActionScheduler::HOOK_RESPREAD_RENEWALS,
            time() + 10,
            [0],
            ActionScheduler::GROUP_MAINTENANCE
        );
    }

    /**
     * Re-anchor queued renewal legs when spread/lead settings change.
     *
     * @param array $settings     New settings.
     * @param array $old_settings Previous settings.
     * @param array $changed_keys Dot-notation keys that changed.
     * @return void
     */
    public function onSettingsUpdated($settings, $old_settings, $changed_keys): void
    {
        if (!is_array($changed_keys) || empty($changed_keys)) {
            return;
        }

        $triggers = [
            'renewals.spread_window_hours',
            'renewals.invoice_before_due_value',
            'renewals.invoice_before_due_unit',
        ];

        if (array_intersect($triggers, $changed_keys)) {
            self::kickoff();
        }
    }

    /**
     * Process one cursor batch.
     *
     * @param int $cursor Last processed subscription post ID (0 = start).
     * @return void
     */
    public function handleBatch(int $cursor = 0): void
    {
        if (!ActionScheduler::acquireLock(ActionScheduler::HOOK_RESPREAD_RENEWALS, [$cursor])) {
            return;
        }

        try {
            // Chain-overlap guard (same pattern as the sweeps): repeated
            // settings saves must not start a second chain while one is
            // walking — concurrent chains would race schedule/unschedule
            // pairs on the same subscriptions.
            $flag = 'arraysubs_chain_' . ActionScheduler::HOOK_RESPREAD_RENEWALS;

            if (0 === $cursor && (int) get_transient($flag) > time() - 10 * MINUTE_IN_SECONDS) {
                return;
            }

            set_transient($flag, time(), 15 * MINUTE_IN_SECONDS);

            $last_id = $this->respreadBatch($cursor);

            if ($last_id > 0) {
                ActionScheduler::scheduleSingle(
                    ActionScheduler::HOOK_RESPREAD_RENEWALS,
                    time() + 15,
                    [$last_id],
                    ActionScheduler::GROUP_MAINTENANCE
                );
            } else {
                delete_transient($flag);
            }
        } finally {
            ActionScheduler::releaseLock(ActionScheduler::HOOK_RESPREAD_RENEWALS, [$cursor]);
        }
    }

    /**
     * Re-schedule the renewal legs for one batch of live subscriptions.
     *
     * Per-row skip rules — each one protects an invariant:
     * - past-due date: re-spreading would only delay an already-late
     *   renewal further; leave it to drain at its queued position.
     * - pending dunning retry: RenewalProcessor promised the customer a
     *   specific retry time (note + meta); schedule() would clobber that
     *   queued action.
     * - waiting cancellation: renewal legs were deliberately removed on the
     *   way into pending-cancellation; never resurrect them.
     * - externally billed / box+bundle children: children carry a real
     *   mirrored `_next_payment_date` but must never own charge or reminder
     *   legs. Checked via BOTH the filter (pro registers it) AND the
     *   durable parent meta, so children stay safe even if pro is
     *   deactivated when this runs.
     *
     * @param int $cursor Last processed post ID.
     * @return int Last processed ID for a full batch, 0 when exhausted.
     */
    private function respreadBatch(int $cursor): int
    {
        global $wpdb;

        $now_mysql = current_time('mysql', true);

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Cursor-paged maintenance batch.
        $ids = array_map('intval', (array) $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT p.ID
             FROM {$wpdb->posts} p
             INNER JOIN {$wpdb->postmeta} npd ON npd.post_id = p.ID AND npd.meta_key = '_next_payment_date'
             WHERE p.post_type = 'arraysubs_data'
               AND p.post_status IN ('arraysubs-active', 'arraysubs-trial')
               AND npd.meta_value != ''
               AND npd.meta_value > %s
               AND p.ID > %d
             ORDER BY p.ID ASC
             LIMIT %d",
            $now_mysql,
            $cursor,
            self::BATCH_SIZE
        )));

        if (empty($ids)) {
            return 0;
        }

        foreach ($ids as $subscription_id) {
            $next_payment = (string) get_post_meta($subscription_id, '_next_payment_date', true);
            $next_ts      = '' !== $next_payment ? strtotime($next_payment . ' UTC') : false;

            if (false === $next_ts || $next_ts <= time()) {
                continue;
            }

            // Only a FUTURE-dated retry promise blocks the respread — a
            // stale past value (left by an admin manual payment or skip
            // that bypassed the retry pipeline) must not exclude a healthy
            // subscription forever.
            // A retry time left behind after the retry was removed (exhausted,
            // stopped, or unscheduled by on-hold) is not a promise either, so a
            // future value counts only while the retry is really queued.
            $retry_at_raw = (string) get_post_meta($subscription_id, '_payment_retry_next_attempt_at', true);
            if ('' !== $retry_at_raw) {
                $retry_at = strtotime($retry_at_raw . ' UTC');
                if (
                    false !== $retry_at
                    && $retry_at > time()
                    && null !== arraysubs_get_payment_retry_next_attempt_at((int) $subscription_id)
                ) {
                    continue;
                }
            }

            if (arraysubs_is_waiting_cancellation($subscription_id)) {
                continue;
            }

            if (function_exists('arraysubs_is_subscription_externally_billed')
                && arraysubs_is_subscription_externally_billed($subscription_id)
            ) {
                continue;
            }

            // Durable child markers — hold even when pro (which registers
            // the externally-billed filter) is not loaded.
            if (
                (int) get_post_meta($subscription_id, '_arraysubs_box_parent_subscription', true) > 0
                || (int) get_post_meta($subscription_id, '_arraysubs_bundle_parent_subscription', true) > 0
            ) {
                continue;
            }

            // scheduleSingle()'s unschedule-first dedupe replaces the old
            // legs; the deterministic offset makes repeat runs idempotent.
            RenewalScheduler::schedule($subscription_id, $next_ts);

            if (class_exists(EmailManager::class)) {
                EmailManager::scheduleRenewalReminder($subscription_id);
            }
        }

        return count($ids) >= self::BATCH_SIZE ? (int) end($ids) : 0;
    }
}
