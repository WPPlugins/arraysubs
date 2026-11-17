<?php

/**
 * Action Scheduler Runner Tuning
 *
 * Tunes the WooCommerce Action Scheduler queue runner for subscription-scale
 * workloads. Renewal Sync deliberately concentrates renewals onto shared
 * billing boundaries (e.g. 50,000 renewals due the 1st of the month at
 * midnight), which the stock runner defaults (30s time limit, batch 25,
 * one concurrent runner) drain far too slowly.
 *
 * Site profile this is designed for: DISABLE_WP_CRON=true with a real server
 * cron hitting wp-cron.php every minute. The async loopback runner stays
 * disabled (Boot::allowActionSchedulerAsyncRequestRunner), so the ONLY
 * runner lane source is the per-minute cron invocation. Concurrency above 1
 * is therefore real only when those invocations OVERLAP — which is why the
 * time limit scales with the concurrency setting: at N lanes the runner runs
 * for (N*60 - 5) seconds, so N minute-cron processes are alive at once.
 * At N=1 the limit is 55s and nothing overlaps (stock-like behavior).
 *
 * All filters use only-raise semantics (max with the incoming value) at
 * priority 100 so a host or another plugin that already raised a value is
 * never lowered by us.
 *
 * @package ArraySubs\Supports
 * @since 1.0.0
 */

namespace ArraySubs\Supports;

defined('ABSPATH') || exit;

/**
 * Registers Action Scheduler tuning filters.
 */
class ActionSchedulerTuning
{
    /**
     * Constructor — registers all tuning filters.
     */
    public function __construct()
    {
        add_filter('action_scheduler_queue_runner_time_limit', [$this, 'filterTimeLimit'], 100);
        add_filter('action_scheduler_queue_runner_batch_size', [$this, 'filterBatchSize'], 100);
        add_filter('action_scheduler_queue_runner_concurrent_batches', [$this, 'filterConcurrentBatches'], 100);
        add_filter('action_scheduler_failure_period', [$this, 'filterFailurePeriod'], 100);
        add_filter('action_scheduler_timeout_period', [$this, 'filterTimeoutPeriod'], 100);
        add_filter('action_scheduler_cleanup_batch_size', [$this, 'filterCleanupBatchSize'], 100);
    }

    /**
     * Configured concurrent runner lanes (1-4).
     *
     * @return int
     */
    private function concurrencySetting(): int
    {
        $setting = function_exists('arraysubs_get_setting')
            ? (int) arraysubs_get_setting('renewals.queue_concurrent_batches', 2)
            : 2;

        return max(1, min(4, $setting));
    }

    /**
     * Runner time limit: (lanes * 60) - 5 seconds.
     *
     * 5s headroom keeps lane N finishing just before lane N+concurrency
     * starts, so the overlap count stays at the configured concurrency.
     *
     * @param mixed $seconds Incoming value (AS default 30).
     * @return int
     */
    public function filterTimeLimit($seconds): int
    {
        $target = ($this->concurrencySetting() * MINUTE_IN_SECONDS) - 5;

        /**
         * Filter ArraySubs' Action Scheduler time-limit target.
         *
         * @param int $target Seconds the queue runner may work per invocation.
         */
        $target = (int) apply_filters('arraysubs_as_time_limit', $target);

        return max((int) $seconds, $target);
    }

    /**
     * Claim batch size (AS default 25).
     *
     * The runner re-checks time/memory after every action inside a batch, so
     * a larger batch cannot overrun the time budget — it only reduces
     * per-batch claim overhead.
     *
     * @param mixed $size Incoming value.
     * @return int
     */
    public function filterBatchSize($size): int
    {
        return max((int) $size, (int) apply_filters('arraysubs_as_batch_size', 50));
    }

    /**
     * Concurrent runner claims allowed site-wide (AS default 1).
     *
     * Safe above 1 for ArraySubs actions because every renewal-path handler
     * takes an atomic per-args options-table lock, invoice creation holds a
     * per-subscription mutex, and the order-paid fan-out holds a per-order
     * claim (see Supports\ActionScheduler + RecurringBilling services).
     *
     * @param mixed $batches Incoming value.
     * @return int
     */
    public function filterConcurrentBatches($batches): int
    {
        return max((int) $batches, $this->concurrencySetting());
    }

    /**
     * Seconds after which AS marks a claimed-but-unfinished action failed
     * (AS default 300).
     *
     * Must exceed ActionScheduler::LOCK_EXPIRATION (600) so AS never marks a
     * live renewal action — legally still inside its lock — as failed and
     * re-runnable. Worst-case gateway chains measured ~200s.
     *
     * @param mixed $seconds Incoming value.
     * @return int
     */
    public function filterFailurePeriod($seconds): int
    {
        return max((int) $seconds, (int) apply_filters('arraysubs_as_failure_period', 900));
    }

    /**
     * Seconds after which a stale claim is reset (AS default 300).
     * Same reasoning as the failure period.
     *
     * @param mixed $seconds Incoming value.
     * @return int
     */
    public function filterTimeoutPeriod($seconds): int
    {
        return max((int) $seconds, (int) apply_filters('arraysubs_as_timeout_period', 900));
    }

    /**
     * Completed/cancelled actions deleted per status per cleanup pass
     * (AS default 20).
     *
     * A 50k renewal day completes ~150k actions; the stock 20/pass
     * (~28.8k/day at one pass per minute-cron run) loses ground and the
     * actions table grows without bound. 250/pass keeps cleanup ahead.
     * The retention PERIOD is deliberately untouched — it is global to
     * every plugin's actions.
     *
     * @param mixed $size Incoming value.
     * @return int
     */
    public function filterCleanupBatchSize($size): int
    {
        return max((int) $size, (int) apply_filters('arraysubs_as_cleanup_batch_size', 250));
    }
}
