<?php

namespace ArraySubs\Features\SubscriptionAdmin\Services;

use ArraySubs\Features\AutomaticPayments\Services\RemoteBillingDateCoordinator;
use ArraySubs\Features\RecurringBilling\Services\GracePolicy;
use ArraySubs\Features\RecurringBilling\Services\TrialConverter;

defined('ABSPATH') || exit;

/** Explicit date and policy operations; no arbitrary lifecycle metadata writes. */
final class SubscriptionLifecycle
{
    public static $loadable = false;

    private static function ensureSchedule(int $id, int $timestamp)
    {
        $scheduler = \ArraySubs\Supports\ActionScheduler::class;
        $expected = $timestamp + arraysubs_get_renewal_spread_offset($id);
        $charge = $scheduler::getNextScheduledTime($scheduler::HOOK_PROCESS_RENEWAL, [$id], $scheduler::GROUP_RENEWALS);
        $invoice = $scheduler::isScheduled($scheduler::HOOK_GENERATE_RENEWAL_INVOICE, [$id], $scheduler::GROUP_BILLING);
        if ($charge !== $expected || !$invoice) {
            \ArraySubs\Features\RecurringBilling\Services\RenewalScheduler::schedule($id, $timestamp);
        }
        return $scheduler::getNextScheduledTime($scheduler::HOOK_PROCESS_RENEWAL, [$id], $scheduler::GROUP_RENEWALS) === $expected
            && $scheduler::isScheduled($scheduler::HOOK_GENERATE_RENEWAL_INVOICE, [$id], $scheduler::GROUP_BILLING)
            ? true : new \WP_Error('scheduling_failed', __('The date is saved, but its billing jobs could not be scheduled. Retry this operation.', 'arraysubs'), ['effective_renewal_at' => $timestamp]);
    }

    private static function mutate(int $id, callable $callback)
    {
        if (!arraysubs_acquire_subscription_mutation_lock($id)) {
            return new \WP_Error('subscription_conflict', __('This subscription is being updated.', 'arraysubs'));
        }
        try {
            clean_post_cache($id);
            wp_cache_delete($id, 'post_meta');
            $subscription = arraysubs_get_subscription($id);
            if (!$subscription) {
                return new \WP_Error('not_found', __('Subscription not found.', 'arraysubs'));
            }
            if (arraysubs_is_subscription_externally_billed($id)) {
                return new \WP_Error('parent_billed_subscription', __('Update the billing owner of this entitlement.', 'arraysubs'));
            }
            foreach (['_arraysubs_box_parent_subscription', '_arraysubs_bundle_parent_subscription'] as $key) {
                if ((int) get_post_meta($id, $key, true) > 0) {
                    return new \WP_Error('parent_billed_subscription', __('Update the billing owner of this entitlement.', 'arraysubs'));
                }
            }
            return $callback($subscription);
        } finally {
            arraysubs_release_subscription_mutation_lock($id);
        }
    }

    private static function dateGuard(\WP_Post $subscription, ?int $expected)
    {
        $id = $subscription->ID;
        if (!in_array($subscription->post_status, ['arraysubs-active', 'arraysubs-trial', 'arraysubs-on-hold'], true)
            || arraysubs_is_lifetime_subscription($subscription) || arraysubs_is_waiting_cancellation($id)) {
            return new \WP_Error('unsupported_operation', __('This subscription cannot change its renewal date in its current state.', 'arraysubs'));
        }
        if (get_post_meta($id, '_pending_switch', true)) {
            return new \WP_Error('pending_switch_conflict', __('Resolve the pending plan switch before changing dates.', 'arraysubs'));
        }
        if (GracePolicy::unpaidOrder($id) || arraysubs_is_awaiting_gateway_settlement($id)) {
            return new \WP_Error('payment_pending', __('Resolve the current renewal payment before changing dates.', 'arraysubs'));
        }
        $current = GracePolicy::timestamp(get_post_meta($id, '_next_payment_date', true));
        return $expected !== null && $current !== $expected
            ? new \WP_Error('subscription_conflict', __('The renewal date changed. Read it again before updating.', 'arraysubs')) : true;
    }

    public static function renewalDate(int $id, int $timestamp, ?int $expected = null)
    {
        if ($timestamp <= time()) {
            return new \WP_Error('validation_failure', __('Choose a future UTC renewal timestamp.', 'arraysubs'));
        }
        return self::mutate($id, static function ($subscription) use ($id, $timestamp, $expected) {
            $guard = self::dateGuard($subscription, $expected);
            if (is_wp_error($guard)) {
                return $guard;
            }
            $old = (string) get_post_meta($id, '_next_payment_date', true);
            $date = gmdate('Y-m-d H:i:s', $timestamp);
            if ($old === $date) {
                return self::ensureSchedule($id, $timestamp);
            }
            $result = RemoteBillingDateCoordinator::propagate($id, $date, ['source' => 'developer_api', 'reason' => 'renewal_date_update']);
            if (is_wp_error($result)) {
                return $result;
            }
            RemoteBillingDateCoordinator::commitLocal($id, $date);
            if (get_post_meta($id, '_next_payment_date', true) !== $date) {
                return new \WP_Error('persistence_failed', __('The renewal date could not be saved.', 'arraysubs'));
            }
            $scheduled = self::ensureSchedule($id, $timestamp);
            if (is_wp_error($scheduled)) {
                return $scheduled;
            }
            arraysubs_add_subscription_note($id, __('Renewal date changed through the developer API.', 'arraysubs'));
            do_action('arraysubs_next_payment_date_updated', $subscription, $old, $date);
            if ($subscription->post_status === 'arraysubs-trial') {
                do_action('arraysubs_trial_terms_updated', $subscription, ['ends_at' => GracePolicy::timestamp($old)], ['ends_at' => $timestamp]);
            }
            return true;
        });
    }

    /** Edit a running trial's end; completed trials must use activation/conversion. */
    public static function trialEnd(int $id, int $timestamp, ?int $expected = null)
    {
        return self::mutate($id, static function ($subscription) use ($id, $timestamp, $expected) {
            if ($subscription->post_status !== 'arraysubs-trial') {
                return new \WP_Error('unsupported_operation', __('Only a running trial can change its end date.', 'arraysubs'));
            }
            return self::renewalDate($id, $timestamp, $expected);
        });
    }

    public static function endTrial(int $id)
    {
        return self::mutate($id, static function ($subscription) use ($id) {
            $guard = self::trialConversionAllowed($subscription);
            if (is_wp_error($guard)) {
                return $guard;
            }
            return (new TrialConverter())->convertTrialToActive($id) ? true
                : new \WP_Error('operation_failed', __('The trial could not be converted.', 'arraysubs'));
        });
    }

    public static function trialConversionAllowed(\WP_Post $subscription)
    {
        if ($subscription->post_status !== 'arraysubs-trial') {
            return new \WP_Error('unsupported_operation', __('This subscription is not in a trial.', 'arraysubs'));
        }
        $guard = self::dateGuard($subscription, null);
        if (is_wp_error($guard)) {
            return $guard;
        }
        return \ArraySubs\Features\AutomaticPayments\Services\BillingClockOwnership::forSubscription($subscription->ID)
            ? new \WP_Error('provider_rejection', __('The payment provider owns this trial. Use its supported conversion workflow.', 'arraysubs')) : true;
    }

    /** Individual policy override; null restores the site setting. Days: 0..3650. */
    public static function grace(int $id, array $changes, array $expected = [])
    {
        if (!$changes || array_diff(array_keys($changes), ['before_on_hold', 'before_cancel'])) {
            return new \WP_Error('invalid_field', __('Use before_on_hold and before_cancel grace fields.', 'arraysubs'));
        }
        foreach ($changes as $value) {
            if ($value !== null && (filter_var($value, FILTER_VALIDATE_INT) === false || (int) $value < 0 || (int) $value > 3650)) {
                return new \WP_Error('validation_failure', __('Grace days must be between 0 and 3650, or null for the site policy.', 'arraysubs'));
            }
        }
        return self::mutate($id, static function ($subscription) use ($id, $changes, $expected) {
            if (!in_array($subscription->post_status, ['arraysubs-active', 'arraysubs-trial', 'arraysubs-on-hold'], true)) {
                return new \WP_Error('unsupported_operation', __('Grace policy changes require an active, trial or on-hold subscription.', 'arraysubs'));
            }
            $old = GracePolicy::settings($id);
            $stored_before = [];
            foreach ($changes as $key => $_) {
                $stored_before[$key] = metadata_exists('post', $id, '_grace_days_' . $key)
                    ? get_post_meta($id, '_grace_days_' . $key, true) : null;
            }
            foreach ($expected as $key => $value) {
                if (!array_key_exists($key, $old) || $old[$key] !== $value) {
                    return new \WP_Error('subscription_conflict', __('The grace policy changed. Read it again before updating.', 'arraysubs'));
                }
            }
            foreach ($changes as $key => $value) {
                if ($value === null) {
                    delete_post_meta($id, '_grace_days_' . $key);
                } else {
                    update_post_meta($id, '_grace_days_' . $key, (int) $value);
                }
                $stored = get_post_meta($id, '_grace_days_' . $key, true);
                if (($value === null && metadata_exists('post', $id, '_grace_days_' . $key)) || ($value !== null && (string) $stored !== (string) (int) $value)) {
                    foreach ($stored_before as $restore_key => $restore_value) {
                        if ($restore_value === null) {
                            delete_post_meta($id, '_grace_days_' . $restore_key);
                        } else {
                            update_post_meta($id, '_grace_days_' . $restore_key, $restore_value);
                        }
                    }
                    return new \WP_Error('persistence_failed', __('The grace policy could not be saved.', 'arraysubs'));
                }
            }
            $new = GracePolicy::settings($id);
            if ($old !== $new) {
                arraysubs_add_subscription_note($id, __('Subscription grace policy changed through the developer API.', 'arraysubs'));
                do_action('arraysubs_grace_terms_updated', $subscription, $old, $new);
            }
            return true;
        });
    }
}
