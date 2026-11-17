<?php

/**
 * Trial Charge Notice
 *
 * Keeps a trial that was told it would change to another plan from being
 * charged without warning when that change can no longer happen.
 *
 * A trial whose plan auto-downgrades when the trial expires is never charged
 * for the plan it is trying, and the customer is told so (checkout, the Trial
 * Started email, the portal). That promise rests on live configuration: the
 * target plan can be unpublished, the timing setting switched off, or the
 * downgrade's retries can run out before the trial ends. When the trial-end
 * charge would then run after all, the customer is sent the trial reminder
 * first and the first charge moves out by the reminder lead time.
 *
 * - The promise is recorded once, when the trial starts (or when a trial
 *   reminder is skipped because of it), and is bound to the product it was
 *   made for, so a plan switch the customer makes voids it.
 * - The notice covers one due date. A regular trial reminder sent after the
 *   promise broke counts as the notice, so nothing moves.
 * - Admin and customer retries charge at once; they are deliberate.
 *
 * @package ArraySubs\Features\RecurringBilling\Services
 */

namespace ArraySubs\Features\RecurringBilling\Services;

defined('ABSPATH') || exit;

use ArraySubs\Features\AutomaticPayments\Services\BillingClockOwnership;
use ArraySubs\Features\AutomaticPayments\Services\RemoteBillingDateCoordinator;
use ArraySubs\Features\PlanSwitching\Services\AutoDowngradeHandler;
use ArraySubs\Supports\ActionScheduler;

/**
 * Promise record and one-time notice before a promised-downgrade trial is charged.
 */
final class TrialChargeNotice
{
    /**
     * Static helper, not a hooked service.
     *
     * @var bool
     */
    public static $loadable = false;

    /**
     * What the customer was told the trial changes to, written once.
     *
     * Value: ['target_product_id', 'product_id', 'trial_end', 'source', 'at'].
     */
    public const PROMISE_META = '_arraysubs_trial_downgrade_promised';

    /**
     * The `_next_payment_date` a trial reminder was delivered for after the
     * promise broke. Written only when the email actually sent.
     */
    public const NOTICE_META = '_arraysubs_trial_charge_notice';

    /**
     * The `_next_payment_date` the notice was handled for: the reminder was
     * queued (and the charge moved if it was due too soon), or the reminder
     * email is switched off. Keeps the charge from moving twice when a queued
     * reminder fails to deliver.
     */
    public const QUEUED_META = '_arraysubs_trial_charge_notice_queued';

    /**
     * Notice lead time when the reminder setting gives none, in days.
     */
    private const FALLBACK_NOTICE_DAYS = 3;

    /**
     * Longest notice lead time, in days. Each day the charge moves is a day
     * of the trial plan the customer gets for free.
     */
    private const MAX_NOTICE_DAYS = 7;

    /**
     * Record that the customer was told this trial changes to its downgrade
     * plan, while that is still true.
     *
     * @param int    $subscription_id Subscription ID.
     * @param string $source          Where it was told ('trial_start', 'reminder_suppressed').
     * @return bool True when this call recorded it.
     */
    public static function rememberPromise(int $subscription_id, string $source): bool
    {
        if ($subscription_id <= 0 || !arraysubs_trial_ends_with_downgrade($subscription_id)) {
            return false;
        }

        $record = [
            'target_product_id' => AutoDowngradeHandler::getTargetProductId($subscription_id),
            'product_id'        => self::effectiveProductId($subscription_id),
            'trial_end'         => (string) get_post_meta($subscription_id, '_next_payment_date', true),
            'source'            => sanitize_key($source),
            'at'                => current_time('mysql', true),
        ];

        // A promise made for a plan the customer has since switched away from
        // no longer stands: the current plan's promise replaces it.
        $existing = get_post_meta($subscription_id, self::PROMISE_META, true);
        if (is_array($existing) && absint($existing['product_id'] ?? 0) !== $record['product_id']) {
            delete_post_meta($subscription_id, self::NOTICE_META);
            delete_post_meta($subscription_id, self::QUEUED_META);

            return (bool) update_post_meta($subscription_id, self::PROMISE_META, $record, $existing);
        }

        return (bool) add_post_meta($subscription_id, self::PROMISE_META, $record, true);
    }

    /**
     * The promise still standing for this subscription's current plan.
     *
     * @param int $subscription_id Subscription ID.
     * @return array|null Promise record, or null when there is none.
     */
    public static function promise(int $subscription_id): ?array
    {
        $promise = get_post_meta($subscription_id, self::PROMISE_META, true);

        if (!is_array($promise) || absint($promise['product_id'] ?? 0) !== self::effectiveProductId($subscription_id)) {
            return null;
        }

        return $promise;
    }

    /**
     * Whether this trial must be told about its first charge before it runs.
     *
     * @param int $subscription_id Subscription ID.
     * @return bool
     */
    public static function isOwed(int $subscription_id): bool
    {
        if (
            $subscription_id <= 0
            || 'arraysubs-trial' !== get_post_status($subscription_id)
            || '' !== TrialConverter::trialEndOutcome($subscription_id)
            || null === self::promise($subscription_id)
        ) {
            return false;
        }

        $due = (string) get_post_meta($subscription_id, '_next_payment_date', true);

        if (
            '' === $due
            || (string) get_post_meta($subscription_id, self::NOTICE_META, true) === $due
            || (string) get_post_meta($subscription_id, self::QUEUED_META, true) === $due
        ) {
            return false;
        }

        // Cases where the charge is expected or not ArraySubs' to give: a
        // plan switch the customer chose, a scheduled cancellation, a provider
        // that bills on its own clock, an item billed by its parent, and a
        // payment already under way.
        if (
            arraysubs_is_waiting_cancellation($subscription_id)
            || null !== arraysubs_get_pending_switch($subscription_id)
            || arraysubs_is_subscription_externally_billed($subscription_id)
            || (int) get_post_meta($subscription_id, '_arraysubs_box_parent_subscription', true) > 0
            || (int) get_post_meta($subscription_id, '_arraysubs_bundle_parent_subscription', true) > 0
            || BillingClockOwnership::forSubscription($subscription_id)
            || AutoDowngradeHandler::hasTrialEndPaymentInFlight($subscription_id)
        ) {
            return false;
        }

        // Still downgrading: nothing is charged, so there is nothing to warn about.
        return !arraysubs_trial_ends_with_downgrade($subscription_id);
    }

    /**
     * How many days ahead of the first charge the customer is told.
     *
     * @return int
     */
    public static function noticeDays(): int
    {
        $days = (int) arraysubs_get_setting('emails.renewal_upcoming.days_before', self::FALLBACK_NOTICE_DAYS);
        $days = $days >= 1 ? $days : self::FALLBACK_NOTICE_DAYS;

        /**
         * Filter how many days before a promised-downgrade trial's first
         * charge the customer is told about it.
         *
         * @param int $days Notice lead time in days.
         */
        $days = (int) apply_filters('arraysubs_trial_charge_notice_days', $days);

        return max(1, min(self::MAX_NOTICE_DAYS, $days));
    }

    /**
     * Tell the customer about the first charge, moving it out when it is due
     * sooner than the notice lead time.
     *
     * Runs under the subscription mutation lock (re-entrant for callers that
     * hold it). With the trial reminder email disabled, the merchant has
     * chosen not to notify, so the charge stays where it is and a note says
     * why.
     *
     * @param int            $subscription_id Subscription ID.
     * @param \WC_Order|null $open_invoice    Unpaid trial-end invoice, if any.
     * @return string 'deferred' (the charge moved), 'notified' (told in time,
     *                nothing moved), 'not_owed', or 'failed' (try again later).
     */
    public static function giveNotice(int $subscription_id, ?\WC_Order $open_invoice = null): string
    {
        if (!arraysubs_acquire_subscription_mutation_lock($subscription_id)) {
            return 'failed';
        }

        try {
            clean_post_cache($subscription_id);
            wp_cache_delete($subscription_id, 'post_meta');

            if (!self::isOwed($subscription_id)) {
                return 'not_owed';
            }

            $promise   = (array) self::promise($subscription_id);
            $due       = (string) get_post_meta($subscription_id, '_next_payment_date', true);
            $due_ts    = GracePolicy::timestamp($due);
            $days      = self::noticeDays();
            $earliest  = time() + $days * DAY_IN_SECONDS;
            $reason    = AutoDowngradeHandler::trialDowngradeUnavailableReason($subscription_id);
            $target    = wc_get_product(absint($promise['target_product_id'] ?? 0));
            $target    = $target instanceof \WC_Product ? arraysubs_get_subscription_product_name($target) : __('the promised plan', 'arraysubs');
            $plan_name = arraysubs_get_subscription_product_name_by_subscription($subscription_id);

            if (!self::reminderEmailEnabled()) {
                update_post_meta($subscription_id, self::QUEUED_META, $due);
                self::addNote(
                    $subscription_id,
                    sprintf(
                        /* translators: 1: plan the customer was told about, 2: reason, 3: trialled plan */
                        __('The customer was told this trial would change to %1$s, but that change can no longer happen (%2$s). The trial reminder email is disabled, so no notice was sent and the first charge for %3$s stays on its scheduled date.', 'arraysubs'),
                        $target,
                        self::reasonLabel($reason),
                        $plan_name
                    ),
                    'private'
                );

                return 'notified';
            }

            $moved = null === $due_ts || $due_ts < $earliest;
            $new_due = $moved ? gmdate('Y-m-d H:i:s', $earliest) : $due;

            if ($moved) {
                if (!RemoteBillingDateCoordinator::commitLocal($subscription_id, $new_due)) {
                    return 'failed';
                }

                // A trial-end invoice raised earlier now covers the new date,
                // so the first paid cycle runs from it like a fresh one would.
                if (
                    $open_invoice instanceof \WC_Order
                    && 'yes' === (string) $open_invoice->get_meta('_is_renewal_order', true)
                    && (int) $open_invoice->get_meta('_subscription_id', true) === $subscription_id
                ) {
                    $open_invoice->update_meta_data('_renewal_scheduled_date', $new_due);
                    $open_invoice->add_order_note(sprintf(
                        /* translators: 1: old due date, 2: new due date */
                        __('Due date moved from %1$s to %2$s so the customer could be told about this trial\'s first charge first.', 'arraysubs'),
                        arraysubs_format_date_local($due),
                        arraysubs_format_date_local($new_due)
                    ));
                    $open_invoice->save();
                }
            }

            // The delivered notice is recorded by markNoticeGiven() when the
            // reminder actually sends; this only stops a second move.
            update_post_meta($subscription_id, self::QUEUED_META, $new_due);

            $email_days = max(1, (int) ceil(((int) GracePolicy::timestamp($new_due) - time()) / DAY_IN_SECONDS));
            ActionScheduler::scheduleSingle(
                ActionScheduler::HOOK_SEND_RENEWAL_REMINDER,
                time(),
                [$subscription_id, $email_days],
                ActionScheduler::GROUP_EMAILS
            );

            self::addNote(
                $subscription_id,
                $moved
                    ? sprintf(
                        /* translators: 1: plan the customer was told about, 2: reason, 3: trialled plan, 4: old date, 5: new date */
                        __('The customer was told this trial would change to %1$s, but that change can no longer happen (%2$s). The first charge for %3$s was moved from %4$s to %5$s and the trial reminder email was queued to tell the customer first. Restore the downgrade before %5$s to keep the original promise.', 'arraysubs'),
                        $target,
                        self::reasonLabel($reason),
                        $plan_name,
                        arraysubs_format_date_local($due),
                        arraysubs_format_date_local($new_due)
                    )
                    : sprintf(
                        /* translators: 1: plan the customer was told about, 2: reason, 3: trialled plan, 4: due date */
                        __('The customer was told this trial would change to %1$s, but that change can no longer happen (%2$s). The trial reminder email was queued to tell the customer about the first charge for %3$s on %4$s.', 'arraysubs'),
                        $target,
                        self::reasonLabel($reason),
                        $plan_name,
                        arraysubs_format_date_local($new_due)
                    ),
                'private'
            );

            if ($moved) {
                self::addNote(
                    $subscription_id,
                    sprintf(
                        /* translators: 1: new trial end date, 2: plan name */
                        __('Your trial now ends on %1$s, when the first payment for %2$s is due.', 'arraysubs'),
                        arraysubs_format_date_local($new_due),
                        $plan_name
                    ),
                    'customer'
                );
            }

            /**
             * Fires after a promised-downgrade trial was told about its first charge.
             *
             * @param \WP_Post $subscription Subscription.
             * @param string   $due          Due date before (UTC).
             * @param string   $new_due      Due date the customer was told (UTC).
             * @param bool     $moved        Whether the charge moved.
             */
            do_action('arraysubs_trial_charge_notice_given', arraysubs_get_subscription($subscription_id), $due, $new_due, $moved);

            return $moved ? 'deferred' : 'notified';
        } finally {
            arraysubs_release_subscription_mutation_lock($subscription_id);
        }
    }

    /**
     * Record that a trial reminder told the customer about the first charge
     * on this due date.
     *
     * @param int    $subscription_id Subscription ID.
     * @param string $due             The `_next_payment_date` the reminder covered.
     * @return void
     */
    public static function markNoticeGiven(int $subscription_id, string $due): void
    {
        if ('' !== $due && null !== self::promise($subscription_id)) {
            update_post_meta($subscription_id, self::NOTICE_META, $due);
        }
    }

    /**
     * Whether the trial reminder can go out: the ArraySubs setting and the
     * WooCommerce email's own Enable switch must both be on.
     *
     * @return bool
     */
    private static function reminderEmailEnabled(): bool
    {
        if (!function_exists('arraysubs_is_email_enabled') || !arraysubs_is_email_enabled('renewal_reminder')) {
            return false;
        }

        if (!function_exists('WC') || !WC() || !method_exists(WC(), 'mailer')) {
            return true;
        }

        $email = WC()->mailer()->get_emails()['arraysubs_renewal_reminder'] ?? null;

        return !is_object($email) || !method_exists($email, 'is_enabled') || $email->is_enabled();
    }

    /**
     * The subscription's effective product: the variation when there is one.
     *
     * @param int $subscription_id Subscription ID.
     * @return int
     */
    private static function effectiveProductId(int $subscription_id): int
    {
        return absint(get_post_meta($subscription_id, '_variation_id', true))
            ?: absint(get_post_meta($subscription_id, '_product_id', true));
    }

    /**
     * Readable reason for the admin note.
     *
     * @param string $reason Reason code.
     * @return string
     */
    private static function reasonLabel(string $reason): string
    {
        switch ($reason) {
            case 'timing_changed':
                return __('auto-downgrade no longer runs when a trial expires', 'arraysubs');
            case 'target_removed':
                return __('the plan no longer has a downgrade target', 'arraysubs');
            case 'target_unavailable':
                return __('the downgrade plan is not available', 'arraysubs');
            case 'retries_exhausted':
                return __('the downgrade failed after all retries', 'arraysubs');
            default:
                return __('the downgrade was stopped', 'arraysubs');
        }
    }

    /**
     * Add a subscription note.
     *
     * @param int    $subscription_id Subscription ID.
     * @param string $content         Note text.
     * @param string $visibility      'private' or 'customer'.
     * @return void
     */
    private static function addNote(int $subscription_id, string $content, string $visibility): void
    {
        if (function_exists('arraysubs_add_subscription_note')) {
            arraysubs_add_subscription_note($subscription_id, $content, $visibility, 0, [], 'subscription');
        }
    }
}
