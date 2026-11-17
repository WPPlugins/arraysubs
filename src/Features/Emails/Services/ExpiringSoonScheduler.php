<?php

/**
 * Schedule notices for subscriptions that have a natural end.
 *
 * @package ArraySubs\Features\Emails\Services
 */

namespace ArraySubs\Features\Emails\Services;

defined('ABSPATH') || exit;

use ArraySubs\Supports\ActionScheduler;

class ExpiringSoonScheduler
{
    public static $loadable = true;

    private const BATCH_SIZE = 100;

    /** @var array<int, bool> Subscriptions changed during this request. */
    private array $changed = [];

    public function __construct()
    {
        foreach (['added_post_meta', 'updated_post_meta', 'deleted_post_meta'] as $hook) {
            add_action($hook, [$this, 'onMetaChanged'], 10, 3);
        }

        add_action('arraysubs_data_created', [$this, 'queueSubscription'], 100, 1);
        add_action('arraysubs_data_status_changed', [$this, 'queueSubscription'], 100, 1);
        add_action('before_delete_post', [$this, 'queueSubscription'], 10, 1);
        // Checkout, payments and plan switches write several dependent fields.
        // Reconcile their final state rather than an intermediate combination.
        add_action('shutdown', [$this, 'reconcileChanged'], PHP_INT_MAX);
        add_action('arraysubs_settings_updated', [$this, 'onSettingsUpdated'], 10, 3);
        add_action('update_option_woocommerce_arraysubs_expiring_soon_settings', [$this, 'queueSweep']);
        add_action('add_option_woocommerce_arraysubs_expiring_soon_settings', [$this, 'queueSweep']);
        add_action('arraysubs_daily_maintenance', [$this, 'queueSweep']);
        add_action(ActionScheduler::HOOK_RECONCILE_EXPIRING_SOON, [$this, 'reconcileBatch'], 10, 1);
        add_action('wp_loaded', [$this, 'initializeExistingSubscriptions']);
    }

    /** Queue existing subscriptions once when this scheduling feature first loads. */
    public function initializeExistingSubscriptions(): void
    {
        if (get_option('arraysubs_expiring_soon_initialized') || !ActionScheduler::isAvailable()) {
            return;
        }

        $this->queueSweep();
        if (ActionScheduler::isScheduled(
            ActionScheduler::HOOK_RECONCILE_EXPIRING_SOON,
            [0],
            ActionScheduler::GROUP_MAINTENANCE
        )) {
            add_option('arraysubs_expiring_soon_initialized', 1, '', false);
        }
    }

    /** Collect changes from every date writer, including premium features. */
    public function onMetaChanged($meta_id, int $post_id, string $meta_key): void
    {
        if (in_array($meta_key, [
            '_next_payment_date', '_end_date', '_subscription_length', '_completed_payments',
            '_billing_interval', '_billing_period', '_renewal_sync_enabled',
            '_arraysubs_fixed_end_date_enabled', '_arraysubs_fixed_end_renewal',
            '_arraysubs_fixed_end_date_type', '_waiting_cancellation',
            '_arraysubs_box_parent_subscription', '_arraysubs_bundle_parent_subscription',
        ], true)) {
            $this->queueSubscription($post_id);
        }
    }

    public function queueSubscription(int $subscription_id): void
    {
        if ('arraysubs_data' === get_post_type($subscription_id)) {
            $this->changed[$subscription_id] = true;
        }
    }

    public function reconcileChanged(): void
    {
        $ids = array_keys($this->changed);
        $this->changed = [];

        foreach ($ids as $subscription_id) {
            self::reconcile($subscription_id);
        }
    }

    public function onSettingsUpdated($settings, $old_settings, $changed_keys): void
    {
        if (is_array($changed_keys) && array_intersect([
            'emails.expiring_soon.days_before', 'emails.expiring_soon.enabled',
        ], $changed_keys)) {
            $this->queueSweep();
        }
    }

    /** Reuse maintenance for existing subscriptions without an unbounded request. */
    public function queueSweep(): void
    {
        ActionScheduler::scheduleSingle(
            ActionScheduler::HOOK_RECONCILE_EXPIRING_SOON,
            time() + 1,
            [0],
            ActionScheduler::GROUP_MAINTENANCE
        );
    }

    public function reconcileBatch(int $cursor = 0): void
    {
        if (!ActionScheduler::acquireLock(ActionScheduler::HOOK_RECONCILE_EXPIRING_SOON, [$cursor])) {
            // A settings save can restart cursor zero while an earlier pass runs.
            ActionScheduler::scheduleSingle(
                ActionScheduler::HOOK_RECONCILE_EXPIRING_SOON,
                time() + 10,
                [$cursor],
                ActionScheduler::GROUP_MAINTENANCE
            );
            return;
        }

        try {
            global $wpdb;

            // Cursor paging keeps both settings saves and daily recovery bounded.
            $ids = array_map('intval', (array) $wpdb->get_col($wpdb->prepare(
                "SELECT ID FROM {$wpdb->posts}
                 WHERE post_type = 'arraysubs_data'
                   AND post_status IN ('arraysubs-active', 'arraysubs-trial')
                   AND ID > %d ORDER BY ID ASC LIMIT %d",
                $cursor,
                self::BATCH_SIZE
            )));

            foreach ($ids as $subscription_id) {
                self::reconcile($subscription_id);
            }

            if (count($ids) === self::BATCH_SIZE) {
                ActionScheduler::scheduleIfNotExists(
                    ActionScheduler::HOOK_RECONCILE_EXPIRING_SOON,
                    time() + 1,
                    [(int) end($ids)],
                    ActionScheduler::GROUP_MAINTENANCE
                );
            }
        } finally {
            ActionScheduler::releaseLock(ActionScheduler::HOOK_RECONCILE_EXPIRING_SOON, [$cursor]);
        }
    }

    /** Keep one pending notice aligned with the latest natural end and settings. */
    public static function reconcile(int $subscription_id): void
    {
        if (!ActionScheduler::isAvailable()
            || !ActionScheduler::acquireLock(ActionScheduler::HOOK_SEND_EXPIRING_SOON, [$subscription_id])
        ) {
            return;
        }

        try {
            $days_before = (int) arraysubs_get_setting('emails.expiring_soon.days_before', 7);
            $target_date = self::getTargetDate($subscription_id);
            $target_time = '' !== $target_date ? strtotime($target_date . ' UTC') : false;
            $sent_key = $target_date . '|' . $days_before;

            if ($days_before <= 0 || !arraysubs_is_email_enabled('expiring_soon')
                || false === $target_time || $target_time <= time()
                || (string) get_post_meta($subscription_id, '_arraysubs_expiring_soon_sent_for', true) === $sent_key
            ) {
                ActionScheduler::unscheduleAll(
                    ActionScheduler::HOOK_SEND_EXPIRING_SOON,
                    [$subscription_id],
                    ActionScheduler::GROUP_EMAILS
                );
                return;
            }

            $reminder_time = $target_time - $days_before * DAY_IN_SECONDS;
            $existing_time = ActionScheduler::getNextScheduledTime(
                ActionScheduler::HOOK_SEND_EXPIRING_SOON,
                [$subscription_id],
                ActionScheduler::GROUP_EMAILS
            );

            if (false !== $existing_time && (
                $existing_time === $reminder_time
                || ($reminder_time <= time() && $existing_time <= time() + 1)
            )) {
                return;
            }

            ActionScheduler::scheduleSingle(
                ActionScheduler::HOOK_SEND_EXPIRING_SOON,
                max(time() + 1, $reminder_time),
                [$subscription_id],
                ActionScheduler::GROUP_EMAILS
            );
        } finally {
            ActionScheduler::releaseLock(ActionScheduler::HOOK_SEND_EXPIRING_SOON, [$subscription_id]);
        }
    }

    /**
     * Derive the natural end without changing billing or expiration metadata.
     *
     * Finite subscriptions expire when their last configured payment completes.
     * Their next payment is the first remaining boundary, not their final one.
     */
    public static function getTargetDate(int $subscription_id): string
    {
        $subscription = arraysubs_get_subscription($subscription_id);

        if (!$subscription instanceof \WP_Post
            || !in_array($subscription->post_status, ['arraysubs-active', 'arraysubs-trial'], true)
            || arraysubs_is_lifetime_subscription($subscription_id)
            || arraysubs_is_waiting_cancellation($subscription_id)
            || arraysubs_is_subscription_externally_billed($subscription_id)
            || (int) get_post_meta($subscription_id, '_arraysubs_box_parent_subscription', true) > 0
            || (int) get_post_meta($subscription_id, '_arraysubs_bundle_parent_subscription', true) > 0
        ) {
            return '';
        }

        if ('yes' === get_post_meta($subscription_id, '_arraysubs_fixed_end_date_enabled', true)) {
            // Recurring annual memberships can extend the period instead of expiring.
            if ('renew' === get_post_meta($subscription_id, '_arraysubs_fixed_end_renewal', true)
                && 'recurring_annual' === get_post_meta($subscription_id, '_arraysubs_fixed_end_date_type', true)
            ) {
                return '';
            }

            $end_date = (string) get_post_meta($subscription_id, '_end_date', true);
            return self::validDate($end_date) ? $end_date : '';
        }

        $length = (int) get_post_meta($subscription_id, '_subscription_length', true);
        $completed = max(0, (int) get_post_meta($subscription_id, '_completed_payments', true));
        $next_payment = (string) get_post_meta($subscription_id, '_next_payment_date', true);
        $period = (string) get_post_meta($subscription_id, '_billing_period', true);
        $interval = max(1, (int) get_post_meta($subscription_id, '_billing_interval', true));

        if ($length <= $completed || !self::validDate($next_payment)
            || !in_array($period, ['day', 'week', 'month', 'year'], true)
        ) {
            return '';
        }

        if ('yes' === get_post_meta($subscription_id, '_renewal_sync_enabled', true)) {
            // Sync advances local cohort boundaries, preserving their wall time across DST.
            $boundary = (new \DateTimeImmutable($next_payment, new \DateTimeZone('UTC')))->setTimezone(wp_timezone());
            for ($remaining = $length - $completed - 1; $remaining > 0; --$remaining) {
                $boundary = arraysubs_increment_renewal_sync_boundary($boundary, $interval, $period);
            }
            return arraysubs_renewal_sync_to_utc_mysql($boundary);
        }

        // Advance sequentially exactly as paid renewals do, including month ends.
        for ($remaining = $length - $completed - 1; $remaining > 0; --$remaining) {
            $next_payment = arraysubs_calculate_next_payment_date($next_payment, $interval, $period);
        }

        return $next_payment;
    }

    private static function validDate(string $date): bool
    {
        return '' !== $date && '0000-00-00 00:00:00' !== $date && false !== strtotime($date . ' UTC');
    }
}
