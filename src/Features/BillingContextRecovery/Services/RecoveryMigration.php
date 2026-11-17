<?php

/**
 * Recovery Migration
 *
 * Version-gated kickoff and the bounded, resumable sweep that walks every
 * damaged subscription.
 *
 * The sweep never does per-subscription work inline. It pages through
 * candidates and queues one action per subscription, so a PHP timeout, a fatal
 * error, or a deploy mid-run costs at most the record being processed — the
 * rest stay queued and resume on their own.
 *
 * @package ArraySubs\Features\BillingContextRecovery\Services
 */

namespace ArraySubs\Features\BillingContextRecovery\Services;

defined('ABSPATH') || exit;

use ArraySubs\Supports\ActionScheduler;

class RecoveryMigration
{
    /**
     * Not auto-loadable: driven by Hooks, not by the loader.
     *
     * @var bool
     */
    public static $loadable = false;

    /**
     * Seconds between queued per-subscription repairs.
     *
     * Recovery talks to Stripe several times per subscription. Spacing the
     * queue keeps a large site from spiking its own rate limit and from
     * competing with live checkout traffic for the same API budget.
     */
    private const REPAIR_SPACING_SECONDS = 4;

    /**
     * Seconds between sweep pages.
     */
    private const PAGE_SPACING_SECONDS = 60;

    /**
     * Start the sweep once per generation, and only when work exists.
     *
     * @return void
     */
    public static function maybeStart(): void
    {
        if (RecoveryState::sweepComplete()) {
            return;
        }

        if (! ActionScheduler::isAvailable()) {
            return;
        }

        // Already running: the queued chain owns continuation from here.
        if (ActionScheduler::isScheduled(
            ActionScheduler::HOOK_SWEEP_BILLING_CONTEXT_RECOVERY,
            [RecoveryState::GENERATION, 0],
            ActionScheduler::GROUP_GATEWAY
        )) {
            return;
        }

        $cursor = (int) get_option(RecoveryState::OPTION_CURSOR, -1);

        if ($cursor >= 0) {
            // A previous run was interrupted between pages. Resume there
            // rather than restarting from the top.
            self::queuePage($cursor);
            return;
        }

        if (! RecoveryScanner::siteHasCandidates()) {
            RecoveryState::markSweepComplete();
            return;
        }

        self::queuePage(0);
    }

    /**
     * Process one page of candidates.
     *
     * @param int $generation Recovery generation the page belongs to.
     * @param int $page       Zero-based page index.
     * @return void
     */
    public static function sweep($generation = 0, $page = 0): void
    {
        $generation = (int) $generation;
        $page       = max(0, (int) $page);

        // A page queued by an older generation is stale; the newer generation
        // restarts from its own page zero.
        if ($generation !== RecoveryState::GENERATION) {
            return;
        }

        update_option(RecoveryState::OPTION_CURSOR, $page, false);

        $subscription_ids = RecoveryScanner::page($page);

        if ([] === $subscription_ids) {
            RecoveryState::markSweepComplete();
            return;
        }

        $delay = time();

        foreach ($subscription_ids as $subscription_id) {
            $delay += self::REPAIR_SPACING_SECONDS;

            ActionScheduler::scheduleIfNotExists(
                ActionScheduler::HOOK_RECOVER_BILLING_CONTEXT,
                $delay,
                [$subscription_id, RecoveryState::GENERATION],
                ActionScheduler::GROUP_GATEWAY
            );
        }

        // The page cursor does not advance: repaired records drop out of the
        // candidate query, so page zero always holds the next unrepaired
        // batch. Records that settle into an action-required state are
        // excluded by their terminal state, which is what stops the loop.
        ActionScheduler::scheduleSingle(
            ActionScheduler::HOOK_SWEEP_BILLING_CONTEXT_RECOVERY,
            max($delay, time() + self::PAGE_SPACING_SECONDS),
            [RecoveryState::GENERATION, 0],
            ActionScheduler::GROUP_GATEWAY
        );
    }

    /**
     * Repair one subscription.
     *
     * @param int $subscription_id Subscription ID.
     * @param int $generation      Generation the action was queued for.
     * @return void
     */
    public static function repair($subscription_id = 0, $generation = 0): void
    {
        $subscription_id = absint($subscription_id);

        if ($subscription_id <= 0 || (int) $generation !== RecoveryState::GENERATION) {
            return;
        }

        RecoveryWorker::run($subscription_id);
    }

    /**
     * Queue one sweep page.
     *
     * @param int $page Page index.
     * @return void
     */
    private static function queuePage(int $page): void
    {
        ActionScheduler::scheduleSingle(
            ActionScheduler::HOOK_SWEEP_BILLING_CONTEXT_RECOVERY,
            time() + MINUTE_IN_SECONDS,
            [RecoveryState::GENERATION, $page],
            ActionScheduler::GROUP_GATEWAY
        );
    }
}
