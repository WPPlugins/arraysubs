<?php

/**
 * Recurring Billing Hooks
 *
 * Registers WordPress hooks for the recurring billing system.
 * Uses the centralized ActionScheduler for all scheduled jobs.
 * 
 * Key scheduled jobs:
 * 1. HOOK_GENERATE_RENEWAL_INVOICE - Creates one renewal invoice at the configured lead time
 * 2. HOOK_GENERATE_UPCOMING_RENEWALS - Hourly recovery batch for missing renewal invoices
 * 3. HOOK_CHECK_OVERDUE_RENEWALS - Moves unpaid subscriptions through grace-period statuses
 * 4. HOOK_PROCESS_TRIAL_CONVERSIONS - Runs trial-expiry downgrades for ended trials (paid trial-end renewals activate trials themselves)
 *
 * @package ArraySubs\Features\RecurringBilling\Services
 * @since 1.0.0
 */

namespace ArraySubs\Features\RecurringBilling\Services;

defined('ABSPATH') || exit;

use ArraySubs\Features\PlanSwitching\Services\ProrationCalculator;
use ArraySubs\Features\Refunds\Services\RefundProcessor;
use ArraySubs\Supports\ActionScheduler;

/**
 * Recurring billing hooks integration
 */
class Hooks
{
    /**
     * Enable auto-loading via AbstractLoader
     *
     * @var bool
     */
    public static $loadable = true;

    /**
     * Hours before due date to generate renewal invoice
     */
    const INVOICE_HOURS_BEFORE_DUE = 6;

    /**
     * Days after due date that subscription remains ACTIVE with unpaid invoice.
     * After this grace period, subscription moves to ON-HOLD.
     * Set to 0 to immediately put on-hold when invoice is created.
     */
    const GRACE_DAYS_BEFORE_ON_HOLD = 3;

    /**
     * Days subscription stays ON-HOLD before being CANCELLED.
     * This grace period starts after the subscription enters on-hold status.
     */
    const GRACE_DAYS_BEFORE_CANCEL = 7;

    /**
     * Initialize hooks
     */
    public function __construct()
    {
        // Register the renewal processing action (scheduled by Action Scheduler)
        add_action(ActionScheduler::HOOK_PROCESS_RENEWAL, [$this, 'processRenewal'], 10, 1);

        // Register individual subscription expiration action
        add_action(ActionScheduler::HOOK_EXPIRE_SUBSCRIPTION, [$this, 'expireSubscription'], 10, 1);

        // Register trial conversion action (cursor-chained batches).
        add_action(ActionScheduler::HOOK_PROCESS_TRIAL_CONVERSIONS, [$this, 'processTrialConversions'], 10, 1);

        // Register upcoming renewals invoice generation recovery batch
        // (cursor-chained: the hourly recurring parent runs cursor 0, each
        // full page re-enqueues itself with the last processed ID).
        add_action(ActionScheduler::HOOK_GENERATE_UPCOMING_RENEWALS, [$this, 'generateUpcomingRenewals'], 10, 1);

        // Register precise per-subscription invoice generation action
        add_action(ActionScheduler::HOOK_GENERATE_RENEWAL_INVOICE, [$this, 'generateRenewalInvoice'], 10, 1);

        // Register overdue renewals check action (three phases, each
        // cursor-chained independently: [$phase, $cursor]).
        add_action(ActionScheduler::HOOK_CHECK_OVERDUE_RENEWALS, [$this, 'checkOverdueRenewals'], 10, 2);

        // Exact-time end-of-period cancellation. Historically these actions
        // were scheduled (cancellation-helpers) but had NO handler — cancels
        // only happened via the hourly sweep, up to 59 minutes late. The
        // handler re-verifies the cancellation meta, so stale actions whose
        // cancellation was undone no-op safely; the sweep remains as the
        // recovery net.
        add_action(ActionScheduler::HOOK_CANCEL_SUBSCRIPTION, [$this, 'handleScheduledCancellation'], 10, 1);

        // Daily maintenance: expired-lock cleanup + extensibility action.
        add_action(ActionScheduler::HOOK_DAILY_MAINTENANCE, [$this, 'dailyMaintenance']);

        // Schedule recurring jobs after init
        add_action('init', [$this, 'scheduleRecurringJobs'], 20);

        // Pending-cancellation lifecycle: stop renewal scheduling on the
        // way in, restore it on undo. Listening on the canonical actions
        // covers every entry point that schedules a cancel — the helper,
        // admin REST controller, customer portal, CancellationFlow REST,
        // and Refunds — without each having to know about the renewal
        // queue.
        add_action('arraysubs_data_waiting_cancellation', [$this, 'unscheduleRenewalsOnPendingCancellation'], 10, 1);
        add_action('arraysubs_data_cancellation_undone', [$this, 'rescheduleRenewalsOnUndo'], 10, 1);

        // Block renewal-invoice generation while a subscription is in the
        // pending-cancellation window. This is the canonical gate the
        // bulk renewal cron (doGenerateUpcomingRenewals) and the
        // per-subscription scheduled invoice job both consult.
        add_filter('arraysubs_should_generate_renewal_invoice', [$this, 'blockRenewalDuringPendingCancellation'], 10, 2);

        // Note: Renewal order payment handling is now centralized in
        // Subscriptions\Services\OrderIntegration via arraysubs_order_paid hook
    }

    /**
     * Prevent renewal-invoice generation while a subscription is in the
     * pending-cancellation window.
     *
     * Without this gate, the hourly renewal cron generates invoices up to
     * `invoice_hours_before_due` hours before the next payment date.
     * Because the cancellation is scheduled for that same date, the
     * renewal would be created (and auto-charged) hours before the
     * cancellation cron fires — billing the customer for a period they
     * have already chosen to cancel. The gate is gateway-agnostic: every
     * gateway's renewal flow ultimately funnels through the local
     * RenewalProcessor pipeline, so blocking here covers Stripe, PayPal,
     * Paddle, and any future gateway uniformly.
     *
     * The complementary protections live in cancellation-helpers.php
     * (which unschedules in-flight per-subscription jobs at the moment
     * the cancel is scheduled) and RenewalProcessor (which short-circuits
     * if a charge attempt slips through anyway).
     *
     * Hook signature: arraysubs_should_generate_renewal_invoice ($should_generate, $subscription)
     *
     * @param bool     $should_generate Current decision from upstream filters.
     * @param \WP_Post $subscription    Subscription post.
     * @return bool
     */
    public function blockRenewalDuringPendingCancellation(bool $should_generate, \WP_Post $subscription): bool
    {
        if (!$should_generate) {
            return false;
        }

        return !\arraysubs_is_waiting_cancellation($subscription->ID);
    }

    /**
     * Schedule all recurring jobs using the centralized ActionScheduler
     * Called on init to ensure Action Scheduler is initialized
     */
    public function scheduleRecurringJobs(): void
    {
        if (!ActionScheduler::isAvailable()) {
            return;
        }

        // Schedule trial conversions daily at 2am
        ActionScheduler::scheduleRecurring(
            ActionScheduler::HOOK_PROCESS_TRIAL_CONVERSIONS,
            strtotime('tomorrow 2am'),
            DAY_IN_SECONDS,
            [],
            ActionScheduler::GROUP_BILLING
        );

        // Schedule upcoming renewals check every hour
        ActionScheduler::scheduleRecurring(
            ActionScheduler::HOOK_GENERATE_UPCOMING_RENEWALS,
            time() + MINUTE_IN_SECONDS,
            HOUR_IN_SECONDS,
            [],
            ActionScheduler::GROUP_BILLING
        );

        // Schedule overdue renewals check every hour
        ActionScheduler::scheduleRecurring(
            ActionScheduler::HOOK_CHECK_OVERDUE_RENEWALS,
            time() + (2 * MINUTE_IN_SECONDS),
            HOUR_IN_SECONDS,
            [],
            ActionScheduler::GROUP_BILLING
        );

        // Daily maintenance at 3am (lock cleanup, pro log pruning, etc.)
        ActionScheduler::scheduleRecurring(
            ActionScheduler::HOOK_DAILY_MAINTENANCE,
            strtotime('tomorrow 3am'),
            DAY_IN_SECONDS,
            [],
            ActionScheduler::GROUP_MAINTENANCE
        );

        // One-time upgrade migration: sites updating with a queue full of
        // identical-timestamp renewal legs get them re-spread once. The
        // respreader is idempotent and skips past-due rows, so this is safe
        // on any queue state.
        if (
            !get_option('arraysubs_renewal_spread_migrated')
            && (int) arraysubs_get_setting('renewals.spread_window_hours', 6) > 0
            && class_exists(RenewalRespreader::class)
        ) {
            RenewalRespreader::kickoff();
            update_option('arraysubs_renewal_spread_migrated', defined('ARRAYSUBS_VERSION') ? ARRAYSUBS_VERSION : '1', true);
        }
    }

    /**
     * Daily maintenance run.
     *
     * Reclaims expired execution-lock rows stranded by crashed workers, then
     * fires the extensibility action other features hook their own daily
     * housekeeping onto (pro: scheduled-job log pruning).
     *
     * @return void
     */
    public function dailyMaintenance(): void
    {
        if (!ActionScheduler::acquireLock(ActionScheduler::HOOK_DAILY_MAINTENANCE, [])) {
            return;
        }

        try {
            ActionScheduler::cleanupExpiredLocks();

            /**
             * Fires once per day from the maintenance action.
             *
             * NOTE: keep listeners cheap or have them queue their own
             * Action Scheduler batches (see pro JobLogPruner) — this runs
             * inside a single queue-runner slot.
             *
             * @since 1.0.0
             */
            do_action('arraysubs_daily_maintenance');
        } finally {
            ActionScheduler::releaseLock(ActionScheduler::HOOK_DAILY_MAINTENANCE, []);
        }
    }

    /**
     * Handle a scheduled end-of-period cancellation at its exact time.
     *
     * Re-verifies every guard the hourly sweep's query enforces, because the
     * action may be stale: the cancellation could have been undone (which
     * unschedules, but third-party code may re-queue), or already finalized
     * by the sweep.
     *
     * @param int $subscription_id Subscription ID.
     * @return void
     */
    public function handleScheduledCancellation(int $subscription_id): void
    {
        $subscription_id = absint($subscription_id);

        if ($subscription_id <= 0) {
            return;
        }

        if (!ActionScheduler::acquireLock(ActionScheduler::HOOK_SUBSCRIPTION_MUTATION, [$subscription_id])) {
            return;
        }

        try {
            if (!ActionScheduler::acquireLock(ActionScheduler::HOOK_CANCEL_SUBSCRIPTION, [$subscription_id])) {
                return;
            }

            try {
                $this->refreshCancellationState($subscription_id);
                if ('1' !== (string) get_post_meta($subscription_id, '_waiting_cancellation', true)) {
                    return;
                }

                $scheduled = (string) get_post_meta($subscription_id, '_cancellation_scheduled_date', true);
                if ('' === $scheduled || strtotime($scheduled . ' UTC') > time()) {
                    return;
                }

                $status = get_post_status($subscription_id);
                if (!in_array($status, ['arraysubs-active', 'arraysubs-trial'], true)) {
                    return;
                }

                $this->finalizeEndOfPeriodCancellation($subscription_id);
            } finally {
                ActionScheduler::releaseLock(ActionScheduler::HOOK_CANCEL_SUBSCRIPTION, [$subscription_id]);
            }
        } finally {
            ActionScheduler::releaseLock(ActionScheduler::HOOK_SUBSCRIPTION_MUTATION, [$subscription_id]);
        }
    }

    /**
     * Stop renewal scheduling when a subscription enters the
     * pending-cancellation window.
     *
     * The arraysubs_should_generate_renewal_invoice filter blocks the
     * hourly bulk batch from creating new invoices, but per-subscription
     * jobs queued by RenewalScheduler before the cancel was scheduled
     * (HOOK_GENERATE_RENEWAL_INVOICE + HOOK_PROCESS_RENEWAL) are still
     * sitting in Action Scheduler. This listener removes them so an
     * already-queued job cannot fire and charge the customer in the gap
     * between now and the scheduled cancel date.
     *
     * Listening on the canonical action means every cancel-scheduling
     * path benefits — the cancellation-helpers function, admin REST,
     * customer portal, CancellationFlow REST, and the Refunds-driven
     * cancel.
     *
     * Hook signature: arraysubs_data_waiting_cancellation ($subscription_id, ...)
     *
     * @param int $subscription_id Subscription ID.
     * @return void
     */
    public function unscheduleRenewalsOnPendingCancellation(int $subscription_id): void
    {
        if ($subscription_id <= 0) {
            return;
        }

        RenewalScheduler::unschedule($subscription_id);
    }

    /**
     * Restore renewal scheduling when a scheduled cancellation is undone.
     *
     * Without this, the subscription would silently stop renewing because
     * the per-subscription invoice/charge jobs were removed when the
     * cancel was scheduled. The hourly bulk cron is a safety net but can
     * miss a renewal due in the next ~hour.
     *
     * If the next payment date is in the past or unset, do nothing — the
     * processWaitingCancellation cron will not pick it up (the
     * cancellation meta is gone), and the bulk renewal cron will create
     * the invoice on its next tick if the subscription is due.
     *
     * Hook signature: arraysubs_data_cancellation_undone ($subscription_id)
     *
     * @param int $subscription_id Subscription ID.
     * @return void
     */
    public function rescheduleRenewalsOnUndo(int $subscription_id): void
    {
        if ($subscription_id <= 0) {
            return;
        }

        $next_payment = (string) get_post_meta($subscription_id, '_next_payment_date', true);
        if ($next_payment === '') {
            return;
        }

        $next_payment_ts = strtotime($next_payment);
        if ($next_payment_ts === false || $next_payment_ts <= time()) {
            return;
        }

        // RenewalScheduler::schedule() queues both the invoice
        // generation and the renewal processing jobs. Action Scheduler
        // dedupes by hook+args+timestamp, so calling this when nothing
        // is queued is safe.
        RenewalScheduler::schedule($subscription_id, $next_payment_ts);
    }

    /**
     * Generate renewal invoices for subscriptions that are due or will be due within 6 hours
     * This creates pending WooCommerce orders that customers can pay
     *
     * Logic:
     * - Finds subscriptions where next_payment_date <= 6 hours from now (includes past due)
     * - Excludes subscriptions that already have a pending renewal order
     * - Creates a new pending order for each qualifying subscription
     *
     * Cursor-chained: the hourly recurring parent fires with no args
     * (cursor 0); each full batch re-enqueues the same hook with the last
     * processed post ID, so the whole due set is covered every hour instead
     * of only the 50 newest rows (the old fixed LIMIT with date-DESC
     * ordering starved everything behind the head of the result set).
     *
     * @param int $cursor Last processed subscription post ID (0 = start).
     * @return void
     */
    public function generateUpcomingRenewals(int $cursor = 0): void
    {
        // Lock keyed on the cursor (RetentionAnalytics backfill precedent):
        // distinct batches of one chain never contend, while a duplicate
        // firing of the SAME batch is excluded.
        if (!ActionScheduler::acquireLock(ActionScheduler::HOOK_GENERATE_UPCOMING_RENEWALS, [$cursor])) {
            return;
        }

        try {
            // Chain-overlap guard: an hourly kickoff (cursor 0) must not
            // start while a previous chain is still walking. The transient
            // is refreshed by every batch and self-heals via its TTL if a
            // chain dies mid-walk.
            $flag = 'arraysubs_chain_' . ActionScheduler::HOOK_GENERATE_UPCOMING_RENEWALS;

            if (0 === $cursor && (int) get_transient($flag) > time() - 10 * MINUTE_IN_SECONDS) {
                return;
            }

            set_transient($flag, time(), 15 * MINUTE_IN_SECONDS);

            $last_id = $this->doGenerateUpcomingRenewalsBatch($cursor);

            if ($last_id > 0) {
                ActionScheduler::scheduleSingle(
                    ActionScheduler::HOOK_GENERATE_UPCOMING_RENEWALS,
                    time() + 10,
                    [$last_id],
                    ActionScheduler::GROUP_BILLING
                );
            } else {
                delete_transient($flag);
            }
        } finally {
            ActionScheduler::releaseLock(ActionScheduler::HOOK_GENERATE_UPCOMING_RENEWALS, [$cursor]);
        }
    }

    /**
     * Process one cursor batch of upcoming-renewal invoice generation.
     *
     * The selection replicates the historical meta_query exactly
     * (status active/trial, _next_payment_date <= now + lead, _billing_period
     * != lifetime) as direct SQL so it can be cursor-paged by ID — get_posts
     * cannot express WHERE ID > N. Every per-row guard and filter fires
     * unchanged.
     *
     * @param int $cursor Last processed subscription post ID.
     * @return int Last processed ID when a full batch was read (chain
     *             continues), 0 when the set is exhausted.
     */
    private function doGenerateUpcomingRenewalsBatch(int $cursor): int
    {
        global $wpdb;

        // Get the configured invoice before due hours from settings
        $invoice_hours_before_due = arraysubs_get_invoice_hours_before_due();

        // Calculate the cutoff: any subscription due within the configured hours (or already past due)
        $future_cutoff = gmdate('Y-m-d H:i:s', strtotime('+' . $invoice_hours_before_due . ' hours'));

        $batch_size = (int) arraysubs_get_setting('renewals.sweep_batch_size', 50);
        $batch_size = max(10, min(500, $batch_size));

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Cursor-paged sweep; get_posts cannot express ID > cursor.
        $ids = $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT p.ID
             FROM {$wpdb->posts} p
             INNER JOIN {$wpdb->postmeta} npd ON npd.post_id = p.ID AND npd.meta_key = '_next_payment_date'
             INNER JOIN {$wpdb->postmeta} bp  ON bp.post_id  = p.ID AND bp.meta_key  = '_billing_period'
             WHERE p.post_type = 'arraysubs_data'
               AND p.post_status IN ('arraysubs-active', 'arraysubs-trial')
               AND npd.meta_value != ''
               AND npd.meta_value <= %s
               AND bp.meta_value != 'lifetime'
               AND p.ID > %d
             ORDER BY p.ID ASC
             LIMIT %d",
            $future_cutoff,
            $cursor,
            $batch_size
        ));

        if (empty($ids)) {
            return 0;
        }

        $now = time();

        foreach ($ids as $id) {
            $subscription_id   = (int) $id;
            $subscription_post = get_post($subscription_id);

            if (!$subscription_post instanceof \WP_Post) {
                continue;
            }

            $next_payment = get_post_meta($subscription_id, '_next_payment_date', true);

            // Renewal-spread awareness: the per-subscription invoice action
            // is scheduled at (due + offset - lead); this recovery sweep
            // must not front-run it and re-concentrate the herd at
            // (due - lead). Skip rows whose spread invoice moment has not
            // arrived — they stay in the set for a later hourly pass.
            // Uses the same EFFECTIVE lead as getInvoiceTimestamp /
            // shouldGenerateInvoiceNow: when the configured lead >= the
            // billing cycle both clamp to 6h, and this skip must match or
            // it would front-run the scheduled leg in exactly that config.
            if (function_exists('arraysubs_get_renewal_spread_offset')) {
                $due_ts = strtotime((string) $next_payment . ' UTC');
                if (false !== $due_ts) {
                    $offset          = arraysubs_get_renewal_spread_offset($subscription_id);
                    $effective_hours = $invoice_hours_before_due;
                    $cycle_hours     = RenewalScheduler::getBillingCycleInHours($subscription_id);
                    if ($cycle_hours > 0 && $effective_hours >= $cycle_hours) {
                        $effective_hours = 6;
                    }
                    if ($now < ($due_ts + $offset - ($effective_hours * HOUR_IN_SECONDS))) {
                        continue;
                    }
                }
            }

            // Check if a pending renewal order already exists
            if ($this->hasPendingRenewalOrder($subscription_id)) {
                continue;
            }

            // SAFEGUARD: Check if next_payment_date is too far in the future
            // If invoice_hours_before_due >= subscription cycle, only generate invoice
            // when we're at least within 6 hours of the due date
            if (!$this->shouldGenerateInvoiceNow($subscription_id, $next_payment)) {
                continue;
            }

            /**
             * Filter whether to generate renewal invoice for a subscription.
             *
             * Used by SkipRenewal feature to skip invoice generation for subscriptions
             * that are in skip mode or paused.
             *
             * @since 1.0.0
             * @param bool    $should_generate True to generate invoice, false to skip.
             * @param WP_Post $subscription    Subscription post object.
             */
            $should_generate = apply_filters('arraysubs_should_generate_renewal_invoice', true, $subscription_post);

            if (!$should_generate) {
                continue;
            }

            // Create renewal order (invoice)
            $processor = new RenewalProcessor();
            $result = $processor->createRenewalInvoice($subscription_id);
        }

        return count($ids) >= $batch_size ? (int) end($ids) : 0;
    }

    /**
     * Check for overdue subscriptions and move them through the grace
     * lifecycle. Three phases, each an independent cursor chain:
     *
     * 1. ACTIVE subscriptions past GRACE_DAYS_BEFORE_ON_HOLD -> ON-HOLD
     * 2. ON-HOLD subscriptions past the total grace period -> CANCELLED
     * 3. Subscriptions with _waiting_cancellation past their scheduled
     *    cancellation date -> CANCELLED (recovery for the exact-time
     *    HOOK_CANCEL_SUBSCRIPTION handler)
     *
     * The hourly recurring parent fires with no args (phase 1, cursor 0)
     * and kicks off phases 2 and 3 at cursor 0; each phase then re-enqueues
     * itself with [$phase, $last_id] while full batches keep coming back —
     * so the WHOLE overdue set is covered every hour. The historical fixed
     * LIMIT 50 with default date-DESC ordering deterministically starved
     * everything behind the 50 newest rows.
     *
     * @param int $phase  Phase number (1-3).
     * @param int $cursor Last processed subscription post ID (0 = start).
     * @return void
     */
    public function checkOverdueRenewals(int $phase = 1, int $cursor = 0): void
    {
        $phase = max(1, min(3, (int) $phase));

        // Lock keyed on [phase, cursor]: batches of one chain never contend,
        // duplicate firings of the same batch are excluded.
        if (!ActionScheduler::acquireLock(ActionScheduler::HOOK_CHECK_OVERDUE_RENEWALS, [$phase, $cursor])) {
            return;
        }

        try {
            // The hourly parent starts the other two phase chains. This runs
            // BEFORE the phase-1 overlap check on purpose: a long-running
            // phase-1 chain must not suppress phases 2 and 3 for the hour —
            // each phase has its own overlap guard below.
            if (1 === $phase && 0 === $cursor) {
                ActionScheduler::scheduleSingle(
                    ActionScheduler::HOOK_CHECK_OVERDUE_RENEWALS,
                    time() + 5,
                    [2, 0],
                    ActionScheduler::GROUP_BILLING
                );
                ActionScheduler::scheduleSingle(
                    ActionScheduler::HOOK_CHECK_OVERDUE_RENEWALS,
                    time() + 10,
                    [3, 0],
                    ActionScheduler::GROUP_BILLING
                );
            }

            // Chain-overlap guard per phase (see generateUpcomingRenewals).
            $flag = 'arraysubs_chain_overdue_phase_' . $phase;

            if (0 === $cursor && (int) get_transient($flag) > time() - 10 * MINUTE_IN_SECONDS) {
                return;
            }

            set_transient($flag, time(), 15 * MINUTE_IN_SECONDS);

            switch ($phase) {
                case 1:
                    $last_id = $this->processActiveToOnHoldBatch($cursor);
                    break;
                case 2:
                    $last_id = $this->processOnHoldToCancelBatch($cursor);
                    break;
                default:
                    $last_id = $this->processWaitingCancellationBatch($cursor);
                    break;
            }

            if ($last_id > 0) {
                ActionScheduler::scheduleSingle(
                    ActionScheduler::HOOK_CHECK_OVERDUE_RENEWALS,
                    time() + 10,
                    [$phase, $last_id],
                    ActionScheduler::GROUP_BILLING
                );
            } else {
                delete_transient($flag);
            }
        } finally {
            ActionScheduler::releaseLock(ActionScheduler::HOOK_CHECK_OVERDUE_RENEWALS, [$phase, $cursor]);
        }
    }

    /**
     * Cursor-paged selection shared by overdue phases 1 and 2:
     * subscriptions of the given statuses whose _next_payment_date is past
     * the cutoff, excluding lifetime billing. Direct SQL because get_posts
     * cannot express WHERE ID > cursor.
     *
     * @param array  $statuses Post statuses to match.
     * @param string $cutoff   UTC MySQL datetime upper bound.
     * @param int    $cursor   Last processed post ID.
     * @param int    $batch    Batch size.
     * @return array<int> Post IDs in ascending order.
     */
    private function queryOverdueBatch(array $statuses, string $cutoff, int $cursor, int $batch): array
    {
        global $wpdb;

        $status_placeholders = implode(',', array_fill(0, count($statuses), '%s'));

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Cursor-paged sweep.
        return array_map('intval', (array) $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT p.ID
             FROM {$wpdb->posts} p
             INNER JOIN {$wpdb->postmeta} npd ON npd.post_id = p.ID AND npd.meta_key = '_next_payment_date'
             INNER JOIN {$wpdb->postmeta} bp  ON bp.post_id  = p.ID AND bp.meta_key  = '_billing_period'
             WHERE p.post_type = 'arraysubs_data'
               AND p.post_status IN ({$status_placeholders})
               AND npd.meta_value != ''
               AND npd.meta_value < %s
               AND bp.meta_value != 'lifetime'
               AND p.ID > %d
             ORDER BY p.ID ASC
             LIMIT %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders built above.
            array_merge($statuses, [$cutoff, $cursor, $batch])
        )));
    }

    /**
     * Configured sweep batch size.
     *
     * @return int
     */
    private function sweepBatchSize(): int
    {
        $batch = (int) arraysubs_get_setting('renewals.sweep_batch_size', 50);

        return max(10, min(500, $batch));
    }

    /**
     * Phase 1 batch: active/trial subscriptions past the first grace period
     * move to on-hold. Per-row behavior identical to the historical sweep.
     *
     * @param int $cursor Last processed post ID.
     * @return int Last processed ID for a full batch, 0 when exhausted.
     */
    private function processActiveToOnHoldBatch(int $cursor): int
    {
        $on_hold_cutoff = current_time('mysql', true);

        $batch = $this->sweepBatchSize();
        $ids   = $this->queryOverdueBatch(['arraysubs-active', 'arraysubs-trial'], $on_hold_cutoff, $cursor, $batch);

        if (empty($ids)) {
            return 0;
        }

        foreach ($ids as $subscription_id) {
            $thresholds = GracePolicy::thresholds($subscription_id);
            if ($thresholds['hold_eligible_at'] === null || time() < $thresholds['hold_eligible_at']) {
                continue;
            }
            // Renewal-spread awareness: the charge leg executes at
            // (due + offset). With an aggressive grace setting (0-1 days)
            // the raw cutoff can reach a subscription whose spread charge
            // has not fired yet — never dunning-hold a customer whose
            // charge is simply still queued. One extra hour of margin
            // covers queue latency behind the spread moment.
            if (function_exists('arraysubs_get_renewal_spread_offset')) {
                $due_raw = (string) get_post_meta($subscription_id, '_next_payment_date', true);
                $due_ts  = '' !== $due_raw ? strtotime($due_raw . ' UTC') : false;
                if (false !== $due_ts) {
                    $offset = arraysubs_get_renewal_spread_offset($subscription_id);
                    if (time() < ($due_ts + $offset + HOUR_IN_SECONDS)) {
                        continue;
                    }
                }
            }

            // A trial that ends with its auto-downgrade owes nothing: it is
            // never invoiced, and an older invoice must not put it on hold
            // before the downgrade runs (the trial sweep skips on-hold rows).
            if (arraysubs_trial_ends_with_downgrade($subscription_id)) {
                continue;
            }

            // A trial whose promised plan change fell through is told about
            // its first charge before it can be invoiced or held; this sweep
            // is the backup for a charge leg that never ran.
            if (TrialChargeNotice::isOwed($subscription_id)) {
                TrialChargeNotice::giveNotice($subscription_id, GracePolicy::unpaidOrder($subscription_id));
                continue;
            }

            // Check if there's an unpaid renewal order
            if (!$this->hasUnpaidRenewalOrder($subscription_id)) {
                // No unpaid order - create one
                $processor = new RenewalProcessor();
                $processor->createRenewalInvoice($subscription_id);
                continue; // Give them time to pay this new invoice
            }

            // A charge that is still settling at the gateway (SEPA Direct
            // Debit, for example) is money in flight, not a failed payment.
            // Running the grace clock against it would put the subscriber on
            // hold while their own bank is still moving the money.
            if (
                function_exists('arraysubs_is_awaiting_gateway_settlement')
                && arraysubs_is_awaiting_gateway_settlement($subscription_id)
            ) {
                continue;
            }

            // Move subscription to on-hold
            wp_update_post([
                'ID'          => $subscription_id,
                'post_status' => 'arraysubs-on-hold',
            ]);

            // Record when it was put on hold for accurate cancellation timing
            update_post_meta($subscription_id, '_on_hold_date', current_time('mysql', true));

            // Trigger action for email notification
            do_action('arraysubs_data_put_on_hold', $subscription_id);
        }

        return count($ids) >= $batch ? (int) end($ids) : 0;
    }

    /**
     * Phase 2 batch: on-hold subscriptions past the total grace period are
     * cancelled for non-payment. Per-row behavior identical to the
     * historical sweep.
     *
     * @param int $cursor Last processed post ID.
     * @return int Last processed ID for a full batch, 0 when exhausted.
     */
    private function processOnHoldToCancelBatch(int $cursor): int
    {
        $cancel_cutoff = current_time('mysql', true);

        $batch = $this->sweepBatchSize();
        $ids   = $this->queryOverdueBatch(['arraysubs-on-hold'], $cancel_cutoff, $cursor, $batch);

        if (empty($ids)) {
            return 0;
        }

        foreach ($ids as $subscription_id) {
            $thresholds = GracePolicy::thresholds($subscription_id);
            if (\ArraySubs\Features\Subscriptions\Services\DeferredActivation::isWaiting($subscription_id)) {
                continue;
            }
            if ($thresholds['cancel_eligible_at'] === null || time() < $thresholds['cancel_eligible_at']) {
                continue;
            }

            // Same settlement guard as the on-hold sweep: never cancel a
            // subscription whose renewal debit is still legitimately clearing.
            if (
                function_exists('arraysubs_is_awaiting_gateway_settlement')
                && arraysubs_is_awaiting_gateway_settlement($subscription_id)
            ) {
                continue;
            }

            // Cancel the subscription due to non-payment
            $processor = new RenewalProcessor();
            $processor->cancelOverdueSubscription($subscription_id);
        }

        return count($ids) >= $batch ? (int) end($ids) : 0;
    }

    /**
     * Phase 3 batch: subscriptions waiting for an end-of-period cancellation
     * whose scheduled date has passed. Recovery net for the exact-time
     * HOOK_CANCEL_SUBSCRIPTION handler.
     *
     * @param int $cursor Last processed post ID.
     * @return int Last processed ID for a full batch, 0 when exhausted.
     */
    private function processWaitingCancellationBatch(int $cursor): int
    {
        global $wpdb;

        // Find subscriptions with _waiting_cancellation=true where scheduled date has passed
        $cutoff = current_time('mysql', true);
        $batch  = $this->sweepBatchSize();

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Cursor-paged sweep.
        $ids = array_map('intval', (array) $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT p.ID
             FROM {$wpdb->posts} p
             INNER JOIN {$wpdb->postmeta} wc  ON wc.post_id  = p.ID AND wc.meta_key  = '_waiting_cancellation' AND wc.meta_value = '1'
             INNER JOIN {$wpdb->postmeta} csd ON csd.post_id = p.ID AND csd.meta_key = '_cancellation_scheduled_date'
             WHERE p.post_type = 'arraysubs_data'
               AND p.post_status IN ('arraysubs-active', 'arraysubs-trial')
               AND csd.meta_value <= %s
               AND p.ID > %d
             ORDER BY p.ID ASC
             LIMIT %d",
            $cutoff,
            $cursor,
            $batch
        )));

        if (empty($ids)) {
            return 0;
        }

        foreach ($ids as $subscription_id) {
            // Serialize against the exact-time HOOK_CANCEL_SUBSCRIPTION
            // handler: both callers finalize under this per-subscription
            // lock, so a delayed cancel action draining in one runner lane
            // can never double-finalize (and double-refund) with this sweep
            // in the other. Lock busy = the handler owns it; the next hourly
            // sweep is the retry.
            if (!ActionScheduler::acquireLock(ActionScheduler::HOOK_SUBSCRIPTION_MUTATION, [$subscription_id])) {
                continue;
            }

            try {
                if (!ActionScheduler::acquireLock(ActionScheduler::HOOK_CANCEL_SUBSCRIPTION, [$subscription_id])) {
                    continue;
                }

                try {
                    $this->refreshCancellationState($subscription_id);
                    $this->finalizeEndOfPeriodCancellation($subscription_id);
                } finally {
                    ActionScheduler::releaseLock(ActionScheduler::HOOK_CANCEL_SUBSCRIPTION, [$subscription_id]);
                }
            } finally {
                ActionScheduler::releaseLock(ActionScheduler::HOOK_SUBSCRIPTION_MUTATION, [$subscription_id]);
            }
        }

        return count($ids) >= $batch ? (int) end($ids) : 0;
    }

    /**
     * Finalize one end-of-period cancellation: flip status, clear the
     * waiting meta, unschedule future actions, run the refund policy, and
     * fire the cancelled action.
     *
     * Called from the hourly sweep (recovery) and from the exact-time
     * HOOK_CANCEL_SUBSCRIPTION handler. Idempotent: a subscription that is
     * no longer active/trial exits at the status-verify step.
     *
     * @param int $subscription_id Subscription ID.
     * @return bool True when the cancellation was finalized by this call.
     */
    public function finalizeEndOfPeriodCancellation(int $subscription_id): bool
    {
        if (!ActionScheduler::acquireLock(ActionScheduler::HOOK_SUBSCRIPTION_MUTATION, [$subscription_id])) {
            return false;
        }

        try {
            if (!ActionScheduler::acquireLock(ActionScheduler::HOOK_CANCEL_SUBSCRIPTION, [$subscription_id])) {
                return false;
            }

            try {
                return $this->finalizeEndOfPeriodCancellationUnderLock($subscription_id);
            } finally {
                ActionScheduler::releaseLock(ActionScheduler::HOOK_CANCEL_SUBSCRIPTION, [$subscription_id]);
            }
        } finally {
            ActionScheduler::releaseLock(ActionScheduler::HOOK_SUBSCRIPTION_MUTATION, [$subscription_id]);
        }
    }

    /**
     * Finalize while both lifecycle and cancellation mutexes are held.
     *
     * @param int $subscription_id Subscription ID.
     * @return bool
     */
    private function finalizeEndOfPeriodCancellationUnderLock(int $subscription_id): bool
    {
        $this->refreshCancellationState($subscription_id);

        // Self-defending duplicate guard: only a subscription still WAITING
        // for its end-of-period cancellation may be finalized. A concurrent
        // finalizer (exact-time handler vs sweep) that already ran cleared
        // _waiting_cancellation and flipped the status, so the loser exits
        // here instead of re-running the refund policy.
        if ('1' !== (string) get_post_meta($subscription_id, '_waiting_cancellation', true)) {
            return false;
        }

        if (!in_array(get_post_status($subscription_id), ['arraysubs-active', 'arraysubs-trial'], true)) {
            return false;
        }

        update_post_meta($subscription_id, '_cancelled_date', current_time('mysql', true));
        update_post_meta($subscription_id, '_cancellation_type', 'end_of_period');

        wp_update_post([
            'ID'          => $subscription_id,
            'post_status' => 'arraysubs-cancelled',
        ]);

        $subscription = arraysubs_get_subscription($subscription_id);
        if (!$subscription instanceof \WP_Post || $subscription->post_status !== 'arraysubs-cancelled') {
            return false;
        }

        // Clear the waiting cancellation meta
        delete_post_meta($subscription_id, '_waiting_cancellation');
        delete_post_meta($subscription_id, '_cancellation_scheduled_date');

        // Unschedule all future actions
        \ArraySubs\Supports\ActionScheduler::unscheduleAllForSubscription($subscription_id);

        $this->handleEndOfPeriodRefund($subscription_id);

        // Trigger action for email notification and other integrations
        do_action('arraysubs_data_cancelled', $subscription_id, $subscription, 'end_of_period');

        return true;
    }

    /**
     * Clear lifecycle caches before authoritative cancellation guards.
     *
     * @param int $subscription_id Subscription ID.
     * @return void
     */
    private function refreshCancellationState(int $subscription_id): void
    {
        clean_post_cache($subscription_id);
        wp_cache_delete($subscription_id, 'post_meta');
    }

    /**
     * Handle refund audit/processing when scheduled end-of-period cancellation fires.
     *
     * @param int $subscription_id Subscription ID.
     * @return void
     */
    private function handleEndOfPeriodRefund(int $subscription_id): void
    {
        $behavior = (string) get_post_meta($subscription_id, '_refund_cancellation_behavior', true);
        if ('' === $behavior && function_exists('arraysubs_get_refund_cancellation_behavior')) {
            $behavior = arraysubs_get_refund_cancellation_behavior();
        }

        if ('none' === $behavior) {
            $this->addRefundAuditNote(
                $subscription_id,
                __('No automatic refund was issued for this end-of-period cancellation because the refund policy was set to No Automatic Refund.', 'arraysubs')
            );
            return;
        }

        if ('end_of_period' !== $behavior) {
            return;
        }

        if (function_exists('arraysubs_is_prorated_refund_allowed') && !arraysubs_is_prorated_refund_allowed()) {
            $this->addRefundAuditNote(
                $subscription_id,
                __('No prorated refund was issued for this end-of-period cancellation because prorated refunds are disabled.', 'arraysubs')
            );
            return;
        }

        $proration = ProrationCalculator::calculateProrationRefund($subscription_id);
        if (empty($proration['success'])) {
            $this->addRefundAuditNote(
                $subscription_id,
                sprintf(
                    /* translators: %s: error message */
                    __('No prorated refund was issued for this end-of-period cancellation because the refund preview could not be calculated: %s', 'arraysubs'),
                    esc_html($proration['error'] ?? __('unknown error', 'arraysubs'))
                )
            );
            return;
        }

        if ((float) ($proration['refund_amount'] ?? 0) <= 0) {
            $this->addRefundAuditNote(
                $subscription_id,
                __('No prorated refund was issued for this end-of-period cancellation because no unused billing time remained.', 'arraysubs')
            );
            return;
        }

        // Atomic one-shot: add_post_meta with $unique=true succeeds exactly
        // once per subscription, so even if two finalizers ever reach this
        // point concurrently, only one can issue the gateway refund.
        if (!add_post_meta($subscription_id, '_end_of_period_refund_processed', current_time('mysql', true), true)) {
            $this->addRefundAuditNote(
                $subscription_id,
                __('End-of-period cancellation refund skipped: a refund for this cancellation was already processed.', 'arraysubs')
            );
            return;
        }

        $result = RefundProcessor::processProratedRefund(
            $subscription_id,
            __('End-of-period cancellation refund', 'arraysubs'),
            false
        );

        if (empty($result['success'])) {
            $this->addRefundAuditNote(
                $subscription_id,
                sprintf(
                    /* translators: %s: error message */
                    __('End-of-period cancellation refund was not processed: %s', 'arraysubs'),
                    esc_html($result['error'] ?? __('unknown error', 'arraysubs'))
                )
            );
        }
    }

    /**
     * Add a private system refund audit note.
     *
     * @param int    $subscription_id Subscription ID.
     * @param string $message         Note text.
     * @return void
     */
    private function addRefundAuditNote(int $subscription_id, string $message): void
    {
        if (! function_exists('arraysubs_add_subscription_note')) {
            return;
        }

        arraysubs_add_subscription_note(
            $subscription_id,
            $message,
            'system',
            0,
            [],
            'subscription',
            'refund'
        );
    }

    /**
     * Check if subscription has a pending renewal order
     *
     * @param int $subscription_id Subscription ID
     * @return bool True if pending renewal order exists
     */
    private function hasPendingRenewalOrder(int $subscription_id): bool
    {
        $args = [
            'post_type'      => 'shop_order',
            'post_status'    => ['wc-pending'],
            'posts_per_page' => 1,
            'meta_query'     => [
                'relation' => 'AND',
                [
                    'key'   => '_is_renewal_order',
                    'value' => 'yes',
                ],
                [
                    'key'   => '_subscription_id',
                    'value' => $subscription_id,
                ],
            ],
        ];

        // For HPOS compatibility
        if (
            class_exists('Automattic\WooCommerce\Utilities\OrderUtil') &&
            \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled()
        ) {
            $orders = wc_get_orders([
                'limit'      => 1,
                'status'     => ['pending'],
                'meta_query' => [
                    'relation' => 'AND',
                    [
                        'key'   => '_is_renewal_order',
                        'value' => 'yes',
                    ],
                    [
                        'key'   => '_subscription_id',
                        'value' => $subscription_id,
                    ],
                ],
            ]);
            return !empty($orders);
        }

        $orders = get_posts($args);
        return !empty($orders);
    }

    /**
     * Check if subscription has an unpaid renewal order
     *
     * @param int $subscription_id Subscription ID
     * @return bool True if unpaid renewal order exists
     */
    private function hasUnpaidRenewalOrder(int $subscription_id): bool
    {
        return GracePolicy::unpaidOrder($subscription_id) !== null;
    }

    /**
     * Check if invoice should be generated now for a subscription
     * 
     * SAFEGUARD: If the configured invoice_before_due duration is >= the subscription cycle,
     * only generate the invoice when we're within 6 hours of the due date.
     * This prevents creating invoices immediately after the previous one was paid.
     *
     * @param int    $subscription_id Subscription ID
     * @param string $next_payment    Next payment date (Y-m-d H:i:s format)
     * @return bool True if invoice should be generated now
     */
    private function shouldGenerateInvoiceNow(int $subscription_id, string $next_payment): bool
    {
        // Minimum hours before due date to generate invoice (safeguard)
        $minimum_hours_before_due = 6;

        // Get subscription billing cycle in hours
        $billing_interval = (int) get_post_meta($subscription_id, '_billing_interval', true) ?: 1;
        $billing_period = get_post_meta($subscription_id, '_billing_period', true) ?: 'month';

        $cycle_hours = $this->getBillingCycleInHours($billing_interval, $billing_period);

        // Get configured invoice before due hours
        $configured_hours = arraysubs_get_invoice_hours_before_due();

        // If configured duration is >= billing cycle, use the minimum safeguard
        if ($configured_hours >= $cycle_hours) {
            $effective_hours = $minimum_hours_before_due;
        } else {
            $effective_hours = $configured_hours;
        }

        // Check if we're within the effective hours of the due date
        $next_payment_timestamp = strtotime($next_payment);
        $cutoff_timestamp = time() + ($effective_hours * HOUR_IN_SECONDS);

        // Invoice should be generated if next_payment is <= cutoff (includes past due)
        return $next_payment_timestamp <= $cutoff_timestamp;
    }

    /**
     * Convert billing cycle to hours
     *
     * @param int    $interval Billing interval (1, 2, 3, etc.)
     * @param string $period   Billing period (day, week, month, year)
     * @return int Hours in the billing cycle
     */
    private function getBillingCycleInHours(int $interval, string $period): int
    {
        $hours_per_period = [
            'day'   => 24,
            'week'  => 24 * 7,
            'month' => 24 * 30,  // Approximate
            'year'  => 24 * 365, // Approximate
        ];

        $period_hours = $hours_per_period[$period] ?? (24 * 30); // Default to month

        return $interval * $period_hours;
    }

    /**
     * Process subscription renewal (called by Action Scheduler)
     *
     * Uses the lock system to prevent concurrent execution of the same renewal.
     *
     * @param int $subscription_id Subscription ID to process
     * @return void
     */
    public function processRenewal(int $subscription_id): void
    {
        // Acquire lock to prevent concurrent execution
        if (!ActionScheduler::acquireLock(ActionScheduler::HOOK_PROCESS_RENEWAL, [$subscription_id])) {
            // A manual retry holds this renewal. This attempt would be used up
            // without running, so it comes back: at its due moment when it ran
            // early, otherwise a couple of minutes later.
            $requeued_at = $this->requeueEarlyRenewalCharge(
                $subscription_id,
                (string) get_post_meta($subscription_id, '_next_payment_date', true)
            );

            if (null !== $requeued_at) {
                $this->announceEarlyRenewalRun(ActionScheduler::HOOK_PROCESS_RENEWAL, $subscription_id, $requeued_at);
            } else {
                (new RenewalProcessor())->requeueAttemptThatFoundBusy($subscription_id);
            }

            return;
        }

        try {
            // Captured before processing so a date the run itself advanced
            // (a successful charge) is never mistaken for an early run.
            $next_payment = (string) get_post_meta($subscription_id, '_next_payment_date', true);

            $processor = new RenewalProcessor();

            if (!$processor->process($subscription_id)) {
                // A false result covers every no-charge outcome; the helper
                // only acts on an early run (Tools > Scheduled Actions "Run",
                // a direct do_action, or a due date moved later without a
                // reschedule). That run consumed the cycle's only charge
                // leg, so put it back instead of leaving the cycle without
                // an automatic charge attempt.
                $requeued_at = $this->requeueEarlyRenewalCharge($subscription_id, $next_payment);

                if (null !== $requeued_at) {
                    $this->announceEarlyRenewalRun(ActionScheduler::HOOK_PROCESS_RENEWAL, $subscription_id, $requeued_at);
                } elseif ('busy' === $processor->lastNoAttemptReason()) {
                    // A due attempt gave way to another request changing the
                    // subscription (a payment completing, a failure being
                    // recorded, an admin edit); it must not be lost.
                    $processor->requeueAttemptThatFoundBusy($subscription_id);
                }
            }
        } finally {
            // Always release lock, even on error
            ActionScheduler::releaseLock(ActionScheduler::HOOK_PROCESS_RENEWAL, [$subscription_id]);
        }
    }

    /**
     * Re-queue a charge leg that fired before its due moment.
     *
     * Only the charge leg is re-created, at the same deterministic moment
     * RenewalScheduler::schedule() uses (due + spread offset).
     * RenewalScheduler::schedule() itself is not called because it would
     * also replace the invoice leg. The invoice leg, reminder leg and
     * `_next_payment_date` stay exactly as they are.
     *
     * Only an unchanged, still-future due date counts as an early run. A
     * past date means the run was a real charge or dunning attempt, which
     * owns its own follow-up scheduling. A date that changed during the run
     * belongs to whichever path wrote it, and that path reschedules.
     *
     * Skips mirror RenewalRespreader: waiting-cancellation legs were removed
     * on purpose, and externally billed / box+bundle children never own
     * renewal legs. A PENDING charge leg (including a dunning retry) left in
     * place means another path already owns the next attempt. The check is
     * pending-only on purpose: isScheduled() also matches the in-progress
     * action running this handler and would always block the re-queue.
     *
     * The return value tells the caller what the run was: null when it was
     * not an early run, otherwise the early run did nothing and the value is
     * the re-queued leg's timestamp (0 when no leg was re-queued).
     *
     * @param int    $subscription_id Subscription ID.
     * @param string $next_payment    `_next_payment_date` (UTC) read before the run.
     * @return int|null
     */
    private function requeueEarlyRenewalCharge(int $subscription_id, string $next_payment): ?int
    {
        if ('' === $next_payment
            || (string) get_post_meta($subscription_id, '_next_payment_date', true) !== $next_payment
        ) {
            return null;
        }

        $due_ts = strtotime($next_payment . ' UTC');

        if (false === $due_ts || $due_ts <= time()) {
            return null;
        }

        if (!in_array(get_post_status($subscription_id), ['arraysubs-active', 'arraysubs-trial'], true)) {
            return 0;
        }

        if (arraysubs_is_waiting_cancellation($subscription_id)
            || arraysubs_is_subscription_externally_billed($subscription_id)
            || (int) get_post_meta($subscription_id, '_arraysubs_box_parent_subscription', true) > 0
            || (int) get_post_meta($subscription_id, '_arraysubs_bundle_parent_subscription', true) > 0
        ) {
            return 0;
        }

        if (!function_exists('as_get_scheduled_actions') || !class_exists('\ActionScheduler_Store')) {
            return 0;
        }

        $pending = as_get_scheduled_actions(
            [
                'hook'     => ActionScheduler::HOOK_PROCESS_RENEWAL,
                'args'     => [$subscription_id],
                'group'    => ActionScheduler::GROUP_RENEWALS,
                'status'   => \ActionScheduler_Store::STATUS_PENDING,
                'per_page' => 1,
            ],
            'ids'
        );

        if (!empty($pending)) {
            return 0;
        }

        $charge_ts = $due_ts + arraysubs_get_renewal_spread_offset($subscription_id);

        $action_id = ActionScheduler::scheduleSingle(
            ActionScheduler::HOOK_PROCESS_RENEWAL,
            $charge_ts,
            [$subscription_id],
            ActionScheduler::GROUP_RENEWALS
        );

        return $action_id ? $charge_ts : 0;
    }

    /**
     * Announce that a per-subscription renewal leg ran before its moment.
     *
     * The run created no invoice or order and charged nothing; it only
     * re-queued its own leg when it could. The signal is request-scoped:
     * listeners (the Pro scheduled-job log) read it while the action that
     * fired it is still finishing, so they do not report the run as real
     * renewal work.
     *
     * @param string $hook            ActionScheduler::HOOK_GENERATE_RENEWAL_INVOICE or HOOK_PROCESS_RENEWAL.
     * @param int    $subscription_id Subscription ID.
     * @param int    $requeued_at     Re-queued leg's Unix timestamp, 0 when nothing was re-queued.
     * @return void
     */
    private function announceEarlyRenewalRun(string $hook, int $subscription_id, int $requeued_at): void
    {
        $subscription = arraysubs_get_subscription($subscription_id);

        if (!$subscription instanceof \WP_Post) {
            return;
        }

        /**
         * Fires when a renewal invoice or charge leg ran early and did nothing.
         *
         * @param string   $hook         Action Scheduler hook of the leg that ran.
         * @param \WP_Post $subscription Subscription post.
         * @param int      $requeued_at  Re-queued leg's Unix timestamp, 0 when nothing was re-queued.
         */
        do_action('arraysubs_renewal_leg_ran_early', $hook, $subscription, $requeued_at);
    }

    /**
     * Generate a renewal invoice for one subscription.
     *
     * @param int $subscription_id Subscription ID.
     * @return void
     */
    public function generateRenewalInvoice(int $subscription_id): void
    {
        if (!ActionScheduler::acquireLock(ActionScheduler::HOOK_GENERATE_RENEWAL_INVOICE, [$subscription_id])) {
            return;
        }

        try {
            $subscription = arraysubs_get_subscription($subscription_id);

            if (!$subscription instanceof \WP_Post) {
                return;
            }

            if (!in_array($subscription->post_status, ['arraysubs-active', 'arraysubs-trial'], true)) {
                return;
            }

            if ($this->hasPendingRenewalOrder($subscription_id)) {
                return;
            }

            $next_payment = get_post_meta($subscription_id, '_next_payment_date', true);

            if (empty($next_payment)) {
                return;
            }

            if (!$this->shouldGenerateInvoiceNow($subscription_id, $next_payment)) {
                // Fired before its invoice moment (Tools > Scheduled Actions
                // "Run", a direct do_action, or a due date moved later
                // without a reschedule). This run consumes the cycle's only
                // per-subscription invoice leg, so put it back at its
                // canonical moment instead of leaving the cycle to the
                // hourly recovery sweep.
                $this->announceEarlyRenewalRun(
                    ActionScheduler::HOOK_GENERATE_RENEWAL_INVOICE,
                    $subscription_id,
                    $this->requeueEarlyRenewalInvoice($subscription_id, (string) $next_payment)
                );
                return;
            }

            $should_generate = apply_filters('arraysubs_should_generate_renewal_invoice', true, $subscription);

            if (!$should_generate) {
                return;
            }

            $processor = new RenewalProcessor();
            $processor->createRenewalInvoice($subscription_id);
        } finally {
            ActionScheduler::releaseLock(ActionScheduler::HOOK_GENERATE_RENEWAL_INVOICE, [$subscription_id]);
        }
    }

    /**
     * Re-queue a per-subscription invoice leg that fired before its moment.
     *
     * Goes through RenewalScheduler::scheduleInvoice(), so the leg lands at
     * the same deterministic spread moment RenewalScheduler::schedule()
     * computes (due + offset - effective lead). Only the invoice leg is
     * touched: the charge leg and any dunning retry stay exactly as queued.
     *
     * Skips mirror RenewalRespreader: waiting-cancellation legs were removed
     * on purpose, and externally billed / box+bundle children never own
     * renewal legs. A PENDING leg left in place means another path already
     * owns this cycle's invoice moment. The check is pending-only on
     * purpose: isScheduled() also matches the in-progress action running
     * this handler and would always block the re-queue.
     *
     * @param int    $subscription_id Subscription ID.
     * @param string $next_payment    `_next_payment_date` value (UTC).
     * @return int Re-queued leg's Unix timestamp, 0 when nothing was re-queued.
     */
    private function requeueEarlyRenewalInvoice(int $subscription_id, string $next_payment): int
    {
        $due_ts = strtotime($next_payment . ' UTC');

        if (false === $due_ts || $due_ts <= time()) {
            return 0;
        }

        if (arraysubs_is_waiting_cancellation($subscription_id)
            || arraysubs_is_subscription_externally_billed($subscription_id)
            || (int) get_post_meta($subscription_id, '_arraysubs_box_parent_subscription', true) > 0
            || (int) get_post_meta($subscription_id, '_arraysubs_bundle_parent_subscription', true) > 0
        ) {
            return 0;
        }

        if (!function_exists('as_get_scheduled_actions') || !class_exists('\ActionScheduler_Store')) {
            return 0;
        }

        $pending = as_get_scheduled_actions(
            [
                'hook'     => ActionScheduler::HOOK_GENERATE_RENEWAL_INVOICE,
                'args'     => [$subscription_id],
                'group'    => ActionScheduler::GROUP_BILLING,
                'status'   => \ActionScheduler_Store::STATUS_PENDING,
                'per_page' => 1,
            ],
            'ids'
        );

        if (!empty($pending)) {
            return 0;
        }

        $action_id = RenewalScheduler::scheduleInvoice($subscription_id, $due_ts);

        if (!$action_id || !class_exists('\ActionScheduler')) {
            return 0;
        }

        try {
            $date = \ActionScheduler::store()->get_date((int) $action_id);
        } catch (\Throwable $e) {
            return 0;
        }

        return $date instanceof \DateTimeInterface ? $date->getTimestamp() : 0;
    }

    /**
     * Handle individual subscription expiration (called by Action Scheduler).
     *
     * Uses the lock system to prevent concurrent execution.
     *
     * @param int $subscription_id Subscription ID to expire.
     * @return void
     */
    public function expireSubscription(int $subscription_id): void
    {
        if (!ActionScheduler::acquireLock(ActionScheduler::HOOK_EXPIRE_SUBSCRIPTION, [$subscription_id])) {
            return;
        }

        try {
            $subscription = arraysubs_get_subscription($subscription_id);

            if (!$subscription instanceof \WP_Post) {
                return;
            }

            // Fixed-period end dates remain authoritative after both dunning
            // holds and a pause whose extended end boundary has elapsed.
            if (!in_array($subscription->post_status, ['arraysubs-active', 'arraysubs-trial', 'arraysubs-paused', 'arraysubs-on-hold'], true)) {
                return;
            }

            $checker = new ExpirationChecker();

            if ($checker->shouldExpire($subscription_id)) {
                $checker->expire($subscription_id);
            }
        } finally {
            ActionScheduler::releaseLock(ActionScheduler::HOOK_EXPIRE_SUBSCRIPTION, [$subscription_id]);
        }
    }

    /**
     * Process trials whose end date has passed
     *
     * Runs the trial-expiry downgrade only; see TrialConverter::processEndedTrial().
     * Uses lock to prevent concurrent batch execution.
     *
     * @return void
     */
    public function processTrialConversions(int $cursor = 0): void
    {
        // Lock keyed on the cursor — same chain pattern as the sweeps.
        if (!ActionScheduler::acquireLock(ActionScheduler::HOOK_PROCESS_TRIAL_CONVERSIONS, [$cursor])) {
            return;
        }

        try {
            $flag = 'arraysubs_chain_' . ActionScheduler::HOOK_PROCESS_TRIAL_CONVERSIONS;

            if (0 === $cursor && (int) get_transient($flag) > time() - 10 * MINUTE_IN_SECONDS) {
                return;
            }

            set_transient($flag, time(), 15 * MINUTE_IN_SECONDS);

            $converter = new TrialConverter();
            $last_id   = $converter->processTrialConversionsBatch($cursor, $this->sweepBatchSize());

            if ($last_id > 0) {
                ActionScheduler::scheduleSingle(
                    ActionScheduler::HOOK_PROCESS_TRIAL_CONVERSIONS,
                    time() + 10,
                    [$last_id],
                    ActionScheduler::GROUP_BILLING
                );
            } else {
                delete_transient($flag);
            }
        } finally {
            ActionScheduler::releaseLock(ActionScheduler::HOOK_PROCESS_TRIAL_CONVERSIONS, [$cursor]);
        }
    }

    // NOTE: the historical cleanupCompletedRenewal() placeholder and its
    // action_scheduler_completed_action registration were removed — the
    // empty listener fired for EVERY completed action site-wide (including
    // WooCommerce's own) for no effect.
}
