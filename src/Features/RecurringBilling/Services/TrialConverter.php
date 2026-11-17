<?php

/**
 * Trial Conversion Service
 *
 * @package ArraySubs\Features\RecurringBilling\Services
 */

namespace ArraySubs\Features\RecurringBilling\Services;

defined('ABSPATH') || exit;

use ArraySubs\Features\PlanSwitching\Services\AutoDowngradeHandler;
use ArraySubs\Features\AutomaticPayments\Services\RemoteBillingDateCoordinator;

/**
 * Handles trial-to-active subscription conversion
 */
class TrialConverter
{
    /**
     * How the subscription's trial ended, written once.
     *
     * Value: "{outcome}:{source}:{order_id}", e.g. "converted:renewal_payment:123",
     * "converted:admin_end_trial:0" or "downgraded:auto_downgrade:0". Taking it
     * is what makes the conversion hooks fire exactly once per trial.
     */
    public const TRIAL_END_META = '_arraysubs_trial_ended';

    /**
     * Process ended trials (scheduled daily).
     *
     * @deprecated Use processTrialConversionsBatch() — the unbounded query
     *             loads every due trial at once and cannot survive large
     *             stores. Kept for external callers; delegates to the
     *             batched implementation and drains the whole set inline.
     */
    public function processTrialConversions(): void
    {
        $cursor = 0;

        do {
            $cursor = $this->processTrialConversionsBatch($cursor, 100);
        } while ($cursor > 0);
    }

    /**
     * Process one cursor batch of trial subscriptions past their end date.
     *
     * @param int $cursor     Last processed subscription post ID (0 = start).
     * @param int $batch_size Rows per batch.
     * @return int Last processed ID when a full batch was read (caller
     *             should continue the chain), 0 when the set is exhausted.
     */
    public function processTrialConversionsBatch(int $cursor, int $batch_size = 50): int
    {
        global $wpdb;

        $batch_size = max(10, min(500, $batch_size));
        $cutoff     = current_time('mysql', true);

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Cursor-paged batch; get_posts cannot express ID > cursor.
        $ids = array_map('intval', (array) $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT p.ID
             FROM {$wpdb->posts} p
             INNER JOIN {$wpdb->postmeta} npd ON npd.post_id = p.ID AND npd.meta_key = '_next_payment_date'
             WHERE p.post_type = 'arraysubs_data'
               AND p.post_status = 'arraysubs-trial'
               AND npd.meta_value != ''
               AND npd.meta_value <= %s
               AND p.ID > %d
             ORDER BY p.ID ASC
             LIMIT %d",
            $cutoff,
            $cursor,
            $batch_size
        )));

        if (empty($ids)) {
            return 0;
        }

        foreach ($ids as $subscription_id) {
            $this->processEndedTrial($subscription_id);
        }

        return count($ids) >= $batch_size ? (int) end($ids) : 0;
    }

    /**
     * Handle one trial the daily sweep found past its end date.
     *
     * The sweep only runs the trial-expiry downgrade, which replaces the paid
     * plan and so needs no payment. It never activates a trial: the renewal
     * charged at the trial's end does that once it is paid
     * (OrderIntegration::processRenewalPayment() moves the trial to Active and
     * advances the billing date), and an unpaid one goes through the overdue
     * sweep's grace period like any other renewal. Activating it here would
     * grant the paid plan before payment, move the billing date a full period
     * out, and drop the queued charge or retry. Box and bundle items follow the
     * subscription that bills them.
     *
     * The renewal charge leg already runs the downgrade at the trial's end
     * (RenewalProcessor), so this pass is the backup for a leg that was lost
     * or a downgrade that is waiting on a payment from an older invoice.
     *
     * @param int $subscription_id Subscription ID.
     * @return void
     */
    private function processEndedTrial(int $subscription_id): void
    {
        $subscription = arraysubs_get_subscription($subscription_id);

        if (!$subscription instanceof \WP_Post || $subscription->post_status !== 'arraysubs-trial') {
            return;
        }

        if (!class_exists(AutoDowngradeHandler::class)) {
            return;
        }

        if (AutoDowngradeHandler::resumeTrialExpiry($subscription_id)) {
            return;
        }

        if (arraysubs_trial_ends_with_downgrade($subscription_id)) {
            AutoDowngradeHandler::processTrialExpiry($subscription_id);
        } elseif (TrialChargeNotice::isOwed($subscription_id)) {
            TrialChargeNotice::giveNotice($subscription_id, GracePolicy::unpaidOrder($subscription_id));
        }
    }

    /**
     * How the subscription's trial ended, or an empty string while undecided.
     *
     * @param int $subscription_id Subscription ID.
     * @return string Stored "{outcome}:{source}:{order_id}" value.
     */
    public static function trialEndOutcome(int $subscription_id): string
    {
        return (string) get_post_meta($subscription_id, self::TRIAL_END_META, true);
    }

    /**
     * Record how the trial ended, once.
     *
     * A compare-and-set: only the first caller wins. Callers hold the
     * subscription mutation lock, which is what makes it exclusive across
     * requests. It is taken before the conversion hooks fire, so a listener
     * that fails cannot cause a second announcement on a replay.
     *
     * @param int    $subscription_id Subscription ID.
     * @param string $outcome         'converted' or 'downgraded'.
     * @param string $source          What ended it, e.g. 'renewal_payment'.
     * @param int    $order_id        Paying renewal order ID, or 0.
     * @return bool True when this call recorded the end.
     */
    public static function claimTrialEnd(int $subscription_id, string $outcome, string $source, int $order_id = 0): bool
    {
        if ($subscription_id <= 0) {
            return false;
        }

        return (bool) add_post_meta(
            $subscription_id,
            self::TRIAL_END_META,
            sanitize_key($outcome) . ':' . sanitize_key($source) . ':' . max(0, $order_id),
            true
        );
    }

    /**
     * Whether paying this renewal is what converts the subscription's trial.
     *
     * Decided from durable state rather than the status before payment, so it
     * also holds for a trial whose unpaid trial-end renewal put it on hold,
     * and for a replay that finds the subscription already Active. The trial
     * must still be undecided and this order must be its first paid cycle:
     * read `_current_cycle_order_id` before the payment advances it.
     *
     * @param int $subscription_id Subscription ID.
     * @param int $order_id        Paid renewal order ID.
     * @return bool
     */
    public static function paidRenewalConvertsTrial(int $subscription_id, int $order_id): bool
    {
        if ($subscription_id <= 0 || $order_id <= 0 || '' !== self::trialEndOutcome($subscription_id)) {
            return false;
        }

        if ((int) get_post_meta($subscription_id, '_trial_length', true) <= 0) {
            return false;
        }

        $cycle_order_id = (int) get_post_meta($subscription_id, '_current_cycle_order_id', true);

        return 0 === $cycle_order_id || $order_id === $cycle_order_id;
    }

    /**
     * Announce the conversion of a trial whose trial-end renewal was paid.
     *
     * Called under the subscription lock, after the paid cycle, billing date
     * and Active status are committed, for a payment paidRenewalConvertsTrial()
     * approved: by OrderIntegration::processRenewalPayment() for a paid
     * renewal order, and by ManualController::recordPayment() for a payment
     * recorded by hand. A payment that also ended the subscription (its final
     * cycle) records the outcome without announcing an active plan.
     *
     * @param int    $subscription_id Subscription ID.
     * @param int    $order_id        Paid order ID.
     * @param string $source          'renewal_payment' or 'manual_payment'.
     * @return bool True when this call announced the conversion.
     */
    public static function announcePaidConversion(int $subscription_id, int $order_id, string $source = 'renewal_payment'): bool
    {
        if (!self::claimTrialEnd($subscription_id, 'converted', $source, $order_id)) {
            return false;
        }

        if ('arraysubs-active' !== get_post_status($subscription_id)) {
            return false;
        }

        /**
         * Fires once when a subscription's trial converts to its paid plan.
         *
         * @param int   $subscription_id Subscription ID.
         * @param array $context {
         *     @type string $source   'renewal_payment', 'manual_payment' or 'admin_end_trial'.
         *     @type int    $order_id Paying order ID, 0 for End Trial.
         *     @type bool   $paid     Whether a payment converted the trial.
         * }
         */
        do_action('arraysubs_trial_converted', $subscription_id, [
            'source'   => sanitize_key($source),
            'order_id' => $order_id,
            'paid'     => true,
        ]);

        return true;
    }

    /**
     * Convert a single trial subscription to active
     *
     * An administrator's End Trial action. It starts the paid plan without a
     * trial-end charge, so the daily sweep never calls it. With a trial-expiry
     * downgrade configured it downgrades instead, and while that downgrade is
     * waiting for a retry it refuses rather than move to the paid plan.
     *
     * @param int $subscription_id Subscription ID
     * @return bool True on success
     */
    public function convertTrialToActive(int $subscription_id): bool
    {
        $subscription = arraysubs_get_subscription($subscription_id);

        if (!$subscription instanceof \WP_Post || $subscription->post_status !== 'arraysubs-trial') {
            return false;
        }

        if (class_exists(AutoDowngradeHandler::class)) {
            // A downgrade that already recorded the trial's end but stopped
            // before activating finishes here instead of converting.
            if (AutoDowngradeHandler::resumeTrialExpiry($subscription_id)) {
                return true;
            }

            // A queued retry finishes the downgrade; converting now would put
            // the customer on the plan that downgrade is replacing. Checked
            // whatever the current product says, since a half-finished run
            // may already have switched it.
            if (AutoDowngradeHandler::isTrialExpiryRetryPending($subscription_id)) {
                return false;
            }
        }

        if ('' !== self::trialEndOutcome($subscription_id)) {
            return false;
        }

        if (
            class_exists(AutoDowngradeHandler::class)
            && AutoDowngradeHandler::shouldHandleTrialConversion($subscription_id)
        ) {
            if (AutoDowngradeHandler::processTrialExpiry($subscription_id)) {
                return true;
            }

            if (AutoDowngradeHandler::isTrialExpiryRetryPending($subscription_id)) {
                return false;
            }
        }

        // Update status to active
        wp_update_post([
            'ID'          => $subscription_id,
            'post_status' => 'arraysubs-active',
        ]);

        // Calculate next payment date based on billing period (not trial period)
        $billing_interval = (int) get_post_meta($subscription_id, '_billing_interval', true);
        $billing_period = get_post_meta($subscription_id, '_billing_period', true);

        // A provider that owns the billing clock already decided when the first
        // paid cycle falls when it built the trial cycle. Take its date rather
        // than computing a second, different one locally.
        $next_payment_date = RemoteBillingDateCoordinator::providerBillingDate($subscription_id);

        if ('' === $next_payment_date) {
            $next_payment_date = arraysubs_calculate_next_payment_date(
                current_time('mysql', true),
                $billing_interval,
                $billing_period
            );
        }

        // Rebuilds the renewal and invoice actions alongside the date; a bare
        // write leaves them pointing at the trial end that has already passed.
        RemoteBillingDateCoordinator::commitLocal($subscription_id, $next_payment_date);

        // Clear trial info. The trial-started one-shots go with it, so a
        // subscription that is later given a new trial can announce it again.
        update_post_meta($subscription_id, '_trial_length', 0);
        delete_post_meta($subscription_id, '_arraysubs_trial_started_fired');
        delete_post_meta($subscription_id, '_arraysubs_trial_started_email_sent');

        /** This action is documented in TrialConverter::announcePaidConversion(). */
        if (self::claimTrialEnd($subscription_id, 'converted', 'admin_end_trial')) {
            do_action('arraysubs_trial_converted', $subscription_id, [
                'source'   => 'admin_end_trial',
                'order_id' => 0,
                'paid'     => false,
            ]);
        }

        // Log the conversion
        $this->logConversion($subscription_id);

        return true;
    }

    /**
     * Log trial conversion
     *
     * @param int $subscription_id Subscription ID
     */
    private function logConversion(int $subscription_id): void
    {
        $customer_id = get_post_meta($subscription_id, '_customer_id', true);
        $product_id = get_post_meta($subscription_id, '_product_id', true);
    }

    /**
     * Check if subscription is in trial
     *
     * @param int $subscription_id Subscription ID
     * @return bool True if in trial
     */
    public function isInTrial(int $subscription_id): bool
    {
        $subscription = arraysubs_get_subscription($subscription_id);

        if (!$subscription instanceof \WP_Post) {
            return false;
        }

        return $subscription->post_status === 'arraysubs-trial';
    }

    /**
     * Get trial end date
     *
     * @param int $subscription_id Subscription ID
     * @return string|null Trial end date or null
     */
    public function getTrialEndDate(int $subscription_id): ?string
    {
        if (!$this->isInTrial($subscription_id)) {
            return null;
        }

        return get_post_meta($subscription_id, '_next_payment_date', true) ?: null;
    }
}
