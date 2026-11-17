<?php

/**
 * Renewal Scheduler
 *
 * Handles scheduling of subscription renewal actions using the centralized ActionScheduler.
 * This is a convenience wrapper for renewal-specific scheduling operations.
 *
 * @package ArraySubs\Features\RecurringBilling\Services
 * @since 1.0.0
 */

namespace ArraySubs\Features\RecurringBilling\Services;

defined('ABSPATH') || exit;

use ArraySubs\Supports\ActionScheduler;

/**
 * Renewal scheduler service
 *
 * IMPORTANT: This class now uses the centralized ActionScheduler system.
 * All scheduling operations go through ActionScheduler to ensure:
 * - Consistent argument format (indexed arrays)
 * - Consistent group naming
 * - Duplicate prevention
 * - Proper logging
 */
class RenewalScheduler
{
    /**
     * Enable auto-loading
     *
     * @var bool
     */
    public static $loadable = true;

    /**
     * Schedule a subscription renewal
     *
     * @param int $subscription_id Subscription ID
     * @param int $timestamp Unix timestamp for when to process renewal (UTC)
     * @return int|bool Action ID or false on failure
     */
    public static function schedule(int $subscription_id, int $timestamp)
    {
        self::scheduleInvoice($subscription_id, $timestamp);

        // Deterministic renewal spread: the action executes at
        // due + offset (offset >= 0, stable per subscription) so same-moment
        // renewals don't stampede the queue. `_next_payment_date` — the
        // billing contract every display and the next-cycle math read — is
        // NEVER shifted; late execution cannot drift the schedule because
        // the next due date derives from `_renewal_scheduled_date` / the
        // sync anchor, not from charge time. scheduleInvoice() applies the
        // SAME offset, keeping the invoice->charge gap exactly the
        // configured lead. See renewal-spread-helpers.php.
        $spread_timestamp = $timestamp + arraysubs_get_renewal_spread_offset($subscription_id);

        return ActionScheduler::scheduleSingle(
            ActionScheduler::HOOK_PROCESS_RENEWAL,
            $spread_timestamp,
            [$subscription_id],
            ActionScheduler::GROUP_RENEWALS
        );
    }

    /**
     * Check if renewal is already scheduled
     *
     * @param int $subscription_id Subscription ID
     * @return bool True if scheduled
     */
    public static function isScheduled(int $subscription_id): bool
    {
        return ActionScheduler::isScheduled(
            ActionScheduler::HOOK_PROCESS_RENEWAL,
            [$subscription_id],
            ActionScheduler::GROUP_RENEWALS
        );
    }

    /**
     * Unschedule a subscription renewal
     *
     * @param int $subscription_id Subscription ID
     * @return void
     */
    public static function unschedule(int $subscription_id): void
    {
        ActionScheduler::unscheduleAll(
            ActionScheduler::HOOK_PROCESS_RENEWAL,
            [$subscription_id],
            ActionScheduler::GROUP_RENEWALS
        );

        ActionScheduler::unscheduleAll(
            ActionScheduler::HOOK_GENERATE_RENEWAL_INVOICE,
            [$subscription_id],
            ActionScheduler::GROUP_BILLING
        );

        ActionScheduler::unscheduleAllForSubscriptionArg(
            ActionScheduler::HOOK_SEND_RENEWAL_REMINDER,
            $subscription_id,
            ActionScheduler::GROUP_EMAILS
        );
    }

    /**
     * Get next scheduled renewal time
     *
     * @param int $subscription_id Subscription ID
     * @return int|false Timestamp or false if not scheduled
     */
    public static function getNextScheduledTime(int $subscription_id)
    {
        return ActionScheduler::getNextScheduledTime(
            ActionScheduler::HOOK_PROCESS_RENEWAL,
            [$subscription_id],
            ActionScheduler::GROUP_RENEWALS
        );
    }

    /**
     * Schedule exact renewal invoice generation for a subscription.
     *
     * The hourly batch remains as a recovery net, but this keeps merchant
     * configured invoice lead times precise for normal operation.
     *
     * @param int $subscription_id Subscription ID.
     * @param int $renewal_timestamp Renewal due timestamp in UTC.
     * @return int|bool Action ID or false on failure.
     */
    public static function scheduleInvoice(int $subscription_id, int $renewal_timestamp)
    {
        // Same deterministic offset as the charge leg (see schedule()):
        // invoice fires at (due + offset - lead), charge at (due + offset) —
        // the gap between them stays exactly the configured lead time, and
        // shouldGenerateInvoiceNow()'s cutoff passes in every branch since
        // offset >= 0.
        $renewal_timestamp += arraysubs_get_renewal_spread_offset($subscription_id);

        $invoice_timestamp = self::getInvoiceTimestamp($subscription_id, $renewal_timestamp);

        if ($invoice_timestamp <= 0) {
            return false;
        }

        return ActionScheduler::scheduleSingle(
            ActionScheduler::HOOK_GENERATE_RENEWAL_INVOICE,
            $invoice_timestamp,
            [$subscription_id],
            ActionScheduler::GROUP_BILLING
        );
    }

    /**
     * Get the invoice generation timestamp for a renewal timestamp.
     *
     * @param int $subscription_id Subscription ID.
     * @param int $renewal_timestamp Renewal due timestamp in UTC.
     * @return int Invoice generation timestamp.
     */
    private static function getInvoiceTimestamp(int $subscription_id, int $renewal_timestamp): int
    {
        if ($renewal_timestamp <= 0) {
            return 0;
        }

        $lead_hours = function_exists('arraysubs_get_invoice_hours_before_due')
            ? arraysubs_get_invoice_hours_before_due()
            : 6;

        $cycle_hours = self::getBillingCycleInHours($subscription_id);

        if ($cycle_hours > 0 && $lead_hours >= $cycle_hours) {
            $lead_hours = 6;
        }

        $invoice_timestamp = $renewal_timestamp - ($lead_hours * HOUR_IN_SECONDS);

        if ($invoice_timestamp <= time() && $renewal_timestamp > time()) {
            return time() + MINUTE_IN_SECONDS;
        }

        return $invoice_timestamp;
    }

    /**
     * Reschedule pending invoice-generation jobs after a lead-time change.
     *
     * @deprecated Superseded by RenewalRespreader: this synchronous pass was
     *             capped at 500 subscriptions (silently covering 1% of a
     *             large store and risking a REST timeout). The respreader
     *             walks ALL live subscriptions in chained Action Scheduler
     *             batches and re-derives every leg. It is also triggered
     *             automatically from the arraysubs_settings_updated action,
     *             so explicit calls are no longer needed.
     *
     * @param int $limit Ignored.
     * @return int Always 0 (work is queued asynchronously).
     */
    public static function rescheduleAllInvoicesForSettingsChange(int $limit = 500): int
    {
        if (class_exists(RenewalRespreader::class)) {
            RenewalRespreader::kickoff();
        }

        return 0;
    }

    /**
     * Get subscription billing cycle length in hours.
     *
     * Public because arraysubs_get_renewal_spread_window_seconds() caps the
     * spread window to a fraction of the cycle.
     *
     * @param int $subscription_id Subscription ID.
     * @return int Billing cycle hours.
     */
    public static function getBillingCycleInHours(int $subscription_id): int
    {
        $interval = (int) get_post_meta($subscription_id, '_billing_interval', true) ?: 1;
        $period   = get_post_meta($subscription_id, '_billing_period', true) ?: 'month';

        $hours = [
            'day'   => 24,
            'week'  => 24 * 7,
            'month' => 24 * 30,
            'year'  => 24 * 365,
        ];

        return $interval * ($hours[$period] ?? (24 * 30));
    }
}
