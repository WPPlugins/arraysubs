<?php

/**
 * Pause Manager Service
 *
 * Handles all pause/resume subscription operations including validation,
 * execution, status changes, and auto-resume scheduling.
 *
 * @package ArraySubs\Features\SkipRenewal\Services
 * @since 1.0.0
 */

namespace ArraySubs\Features\SkipRenewal\Services;

defined('ABSPATH') || exit;

use ArraySubs\Supports\ActionScheduler;
use ArraySubs\Supports\Config;
use ArraySubs\Features\RecurringBilling\Services\RenewalScheduler;
use ArraySubs\Features\AutomaticPayments\Services\BillingClockOwnership;
use ArraySubs\Features\AutomaticPayments\Services\GatewayResolver;

/**
 * Pause Manager class
 */
class PauseManager
{
    /**
     * Canonical subscription status used only by the vacation-pause flow.
     */
    public const STATUS_PAUSED = 'arraysubs-paused';

    /**
     * Check if a subscription can be paused
     *
     * Validates against settings, pause limits, and cooldown periods.
     *
     * @param int $subscription_id Subscription post ID
     * @return array {
     *     @type bool   $can_pause         Whether pause is allowed
     *     @type string $reason            Reason if not allowed (translated)
     *     @type int    $max_duration_days Maximum pause duration allowed
     *     @type int    $remaining_pauses  Number of pauses remaining
     * }
     */
    public function canPause(int $subscription_id): array
    {
        $subscription = get_post($subscription_id);

        if (!$subscription instanceof \WP_Post || $subscription->post_type !== 'arraysubs_data') {
            return [
                'can_pause'          => false,
                'reason'             => __('Invalid subscription.', 'arraysubs'),
                'max_duration_days'  => 0,
                'remaining_pauses'   => 0,
            ];
        }

        // Check if pause feature is enabled
        $settings = $this->getPauseSettings();
        if (!$settings['enabled']) {
            return [
                'can_pause'          => false,
                'reason'             => __('Pause subscription feature is disabled.', 'arraysubs'),
                'max_duration_days'  => 0,
                'remaining_pauses'   => 0,
            ];
        }

        // Check subscription status - active and trial subscriptions can be paused.
        $allowed_statuses = ['arraysubs-active', 'arraysubs-trial'];
        if (!in_array($subscription->post_status, $allowed_statuses, true)) {
            return [
                'can_pause'          => false,
                'reason'             => __('Only active or trial subscriptions can be paused.', 'arraysubs'),
                'max_duration_days'  => 0,
                'remaining_pauses'   => 0,
            ];
        }

        if (!empty(get_post_meta($subscription_id, '_waiting_cancellation', true))) {
            return [
                'can_pause'          => false,
                'reason'             => __('A subscription pending cancellation cannot be paused.', 'arraysubs'),
                'max_duration_days'  => 0,
                'remaining_pauses'   => 0,
            ];
        }

        // When the payment provider owns the billing clock, a local-only pause
        // does not stop it charging. Refuse with a reason the customer and the
        // admin can both read rather than flipping the status while money keeps
        // moving.
        $remote_pause_refusal = $this->getRemotePauseRefusal($subscription_id);
        if (null !== $remote_pause_refusal) {
            return [
                'can_pause'          => false,
                'reason'             => $remote_pause_refusal,
                'max_duration_days'  => 0,
                'remaining_pauses'   => 0,
            ];
        }

        // A pause cannot be used to sidestep an unresolved renewal invoice or
        // an in-flight recovery payment. The shared resolver is authoritative
        // even when the pointer meta is stale or missing.
        if (function_exists('arraysubs_get_unresolved_pending_switch_renewal_order')) {
            $unresolved_order = arraysubs_get_unresolved_pending_switch_renewal_order($subscription_id);
            if (is_wp_error($unresolved_order) || $unresolved_order instanceof \WC_Order) {
                return [
                    'can_pause'          => false,
                    'reason'             => __('Resolve the outstanding renewal payment before pausing this subscription.', 'arraysubs'),
                    'max_duration_days'  => 0,
                    'remaining_pauses'   => 0,
                ];
            }
        }

        // Check pause count limit
        $pause_count = (int) get_post_meta($subscription_id, '_pause_count', true);
        $max_pauses = $settings['max_pauses_per_subscription'];
        $remaining_pauses = max(0, $max_pauses - $pause_count);

        if ($remaining_pauses <= 0) {
            return [
                'can_pause'          => false,
                'reason'             => sprintf(
                    /* translators: %d: maximum number of pauses allowed */
                    __('Maximum pause limit of %d reached for this subscription.', 'arraysubs'),
                    $max_pauses
                ),
                'max_duration_days'  => 0,
                'remaining_pauses'   => 0,
            ];
        }

        // Check cooldown between pauses
        $last_pause_date = get_post_meta($subscription_id, '_last_pause_date', true);
        if (!empty($last_pause_date)) {
            $days_since_last_pause = $this->getDaysSinceDate($last_pause_date);
            if ($days_since_last_pause !== false && $days_since_last_pause < $settings['min_days_between_pauses']) {
                $days_remaining = $settings['min_days_between_pauses'] - $days_since_last_pause;
                return [
                    'can_pause'          => false,
                    'reason'             => sprintf(
                        /* translators: %d: days remaining until pause is allowed */
                        _n(
                            'Cannot pause again for %d more day.',
                            'Cannot pause again for %d more days.',
                            (int) $days_remaining,
                            'arraysubs'
                        ),
                        $days_remaining
                    ),
                    'max_duration_days'  => 0,
                    'remaining_pauses'   => $remaining_pauses,
                ];
            }
        }

        return [
            'can_pause'          => true,
            'reason'             => '',
            'max_duration_days'  => $settings['max_duration_days'],
            'remaining_pauses'   => $remaining_pauses,
        ];
    }

    /**
     * Pause a subscription
     *
     * @param int    $subscription_id Subscription post ID
     * @param int    $duration_days   Pause duration in days
     * @param int    $user_id        User ID who requested the pause (0 = system)
     * @param string $reason         Optional reason for pausing
     * @return bool Whether pause was successful
     */
    public function pause(int $subscription_id, int $duration_days, int $user_id = 0, string $reason = ''): bool
    {
        if (
            !function_exists('arraysubs_acquire_subscription_mutation_lock')
            || !function_exists('arraysubs_release_subscription_mutation_lock')
            || !arraysubs_acquire_subscription_mutation_lock($subscription_id)
        ) {
            return false;
        }

        try {
            return $this->pauseUnderLock($subscription_id, $duration_days, $user_id, $reason);
        } finally {
            arraysubs_release_subscription_mutation_lock($subscription_id);
        }
    }

    /**
     * Execute a pause while holding the canonical subscription mutation lock.
     */
    private function pauseUnderLock(int $subscription_id, int $duration_days, int $user_id, string $reason): bool
    {
        // Validate can pause
        $can_pause = $this->canPause($subscription_id);
        if (!$can_pause['can_pause']) {
            return false;
        }

        // Validate duration
        $settings = $this->getPauseSettings();
        $duration_days = min(max(1, $duration_days), $settings['max_duration_days']);

        if (!empty($settings['require_reason']) && '' === trim($reason)) {
            return false;
        }

        $subscription = get_post($subscription_id);
        if (!$subscription instanceof \WP_Post) {
            return false;
        }

        // Store current status for restoration later
        $current_status = $subscription->post_status;

        $snapshot = $this->snapshotPauseMutation($subscription_id);

        // Calculate dates
        $pause_start = current_time('mysql', true);
        $pause_end_timestamp = time() + ($duration_days * DAY_IN_SECONDS);
        $pause_end = gmdate('Y-m-d H:i:s', $pause_end_timestamp);

        // Get current next payment date and end date to extend them
        $next_payment_date = get_post_meta($subscription_id, '_next_payment_date', true);
        $end_date = get_post_meta($subscription_id, '_end_date', true);

        // Update pause meta fields
        update_post_meta($subscription_id, '_pause_start_date', $pause_start);
        update_post_meta($subscription_id, '_pause_end_date', $pause_end);
        update_post_meta($subscription_id, '_pause_duration_days', $duration_days);
        update_post_meta($subscription_id, '_pause_reason', sanitize_text_field($reason));
        update_post_meta($subscription_id, '_pause_requested_by', $user_id);
        update_post_meta($subscription_id, '_pre_pause_status', $current_status);
        delete_post_meta($subscription_id, '_pause_resume_retry_count');

        if (!empty($next_payment_date)) {
            update_post_meta($subscription_id, '_pause_original_next_payment_date', $next_payment_date);
            update_post_meta($subscription_id, '_next_payment_date', $this->addDaysToDate($next_payment_date, $duration_days));
        }

        if (!empty($end_date)) {
            update_post_meta($subscription_id, '_pause_original_end_date', $end_date);
            update_post_meta($subscription_id, '_end_date', $this->addDaysToDate($end_date, $duration_days));
        }

        // Increment pause count
        $pause_count = (int) get_post_meta($subscription_id, '_pause_count', true);
        update_post_meta($subscription_id, '_pause_count', $pause_count + 1);
        update_post_meta($subscription_id, '_last_pause_date', $pause_start);

        // Establish the durable recovery action before touching the provider
        // or lifecycle status. If Action Scheduler cannot persist it, nothing
        // external or customer-visible has changed and the mutation is safely
        // rolled back.
        if (!$this->scheduleAutoResume($subscription_id, $pause_end_timestamp)) {
            $this->restorePauseMutation($subscription_id, $snapshot);
            return false;
        }

        if (!$this->scheduleFixedExpiration($subscription_id)) {
            $this->unscheduleAutoResume($subscription_id);
            $this->restorePauseMutation($subscription_id, $snapshot);
            $this->scheduleFixedExpiration($subscription_id);
            return false;
        }

        $remote_result = apply_filters(
            'arraysubs_pause_remote_billing',
            ['success' => true, 'handled' => false],
            $subscription_id,
            $duration_days
        );
        if (!$this->isRemoteOperationSuccessful($remote_result, $subscription_id)) {
            $this->unscheduleAutoResume($subscription_id);
            $this->restorePauseMutation($subscription_id, $snapshot);
            $this->scheduleFixedExpiration($subscription_id);
            $compensation = apply_filters(
                'arraysubs_resume_remote_billing',
                ['success' => true, 'handled' => false],
                $subscription_id
            );
            if (!$this->isRemoteOperationSuccessful($compensation, $subscription_id)) {
                $this->recordLifecycleRecoveryFailure(
                    $subscription_id,
                    __('The payment provider paused billing but rejected the compensating resume after the local pause failed. The subscription remains locally active and requires immediate administrator review of its remote billing agreement.', 'arraysubs')
                );
            }
            return false;
        }

        // Paused is a distinct lifecycle state. On Hold remains reserved for
        // payment failure, dunning, and deliberate administrative holds.
        $updated = wp_update_post([
            'ID'          => $subscription_id,
            'post_status' => self::STATUS_PAUSED,
        ], true);

        if (is_wp_error($updated) || !$updated) {
            $this->unscheduleAutoResume($subscription_id);
            $this->restorePauseMutation($subscription_id, $snapshot);
            $this->scheduleFixedExpiration($subscription_id);
            $compensation = apply_filters(
                'arraysubs_resume_remote_billing',
                ['success' => true, 'handled' => false],
                $subscription_id
            );
            if (!$this->isRemoteOperationSuccessful($compensation, $subscription_id)) {
                $this->recordLifecycleRecoveryFailure(
                    $subscription_id,
                    __('The payment provider paused billing but rejected the compensating resume after the local Paused status could not be saved. The subscription requires immediate administrator review of its remote billing agreement.', 'arraysubs')
                );
            }
            return false;
        }

        // Add to pause history
        $this->addToPauseHistory($subscription_id, [
            'action'           => 'pause',
            'duration_days'    => $duration_days,
            'start_date'       => $pause_start,
            'end_date'         => $pause_end,
            'reason'           => $reason,
            'previous_status'  => $current_status,
            'requested_by'     => $user_id,
            'requested_at'     => $pause_start,
        ]);

        // Unschedule any pending renewal/invoice actions during pause.
        RenewalScheduler::unschedule($subscription_id);

        // Fire action for integrations (notes, emails, etc.)
        do_action('arraysubs_subscription_paused', $subscription_id, $duration_days, $user_id, $reason);
        return true;
    }

    /**
     * Resume a paused subscription
     *
     * @param int  $subscription_id Subscription post ID
     * @param int  $user_id        User ID who is resuming (0 = system)
     * @param bool $is_auto        Whether this is an auto-resume (scheduled)
     * @return bool Whether resume was successful
     */
    public function resume(int $subscription_id, int $user_id = 0, bool $is_auto = false): bool
    {
        if (
            !function_exists('arraysubs_acquire_subscription_mutation_lock')
            || !function_exists('arraysubs_release_subscription_mutation_lock')
            || !arraysubs_acquire_subscription_mutation_lock($subscription_id)
        ) {
            return false;
        }

        try {
            return $this->resumeUnderLock($subscription_id, $user_id, $is_auto);
        } finally {
            arraysubs_release_subscription_mutation_lock($subscription_id);
        }
    }

    /**
     * Execute a resume while holding the canonical subscription mutation lock.
     */
    private function resumeUnderLock(int $subscription_id, int $user_id, bool $is_auto): bool
    {
        $subscription = get_post($subscription_id);
        if (!$subscription instanceof \WP_Post) {
            return false;
        }

        if ($subscription->post_status !== self::STATUS_PAUSED) {
            return false;
        }

        // Get pause details
        $pause_start = get_post_meta($subscription_id, '_pause_start_date', true);
        $pre_pause_status = get_post_meta($subscription_id, '_pre_pause_status', true);

        // Only records created by PauseManager may use timeline restoration.
        if (empty($pause_start)) {
            return false;
        }

        // Extend the billing timeline by the exact elapsed pause. A manual
        // resume after 23 hours must preserve those 23 hours of paid time.
        $actual_pause_seconds = $this->calculateActualPauseSeconds($pause_start);
        $actual_pause_days = (int) floor($actual_pause_seconds / DAY_IN_SECONDS);

        $restore_status = in_array($pre_pause_status, ['arraysubs-active', 'arraysubs-trial'], true)
            ? $pre_pause_status
            : 'arraysubs-active';

        $snapshot = $this->snapshotPauseMutation($subscription_id);

        $this->restorePausedTimelineDate(
            $subscription_id,
            '_next_payment_date',
            '_pause_original_next_payment_date',
            $actual_pause_seconds
        );

        $this->restorePausedTimelineDate(
            $subscription_id,
            '_end_date',
            '_pause_original_end_date',
            $actual_pause_seconds
        );

        $updated = wp_update_post([
            'ID'          => $subscription_id,
            'post_status' => $restore_status,
        ], true);

        if (is_wp_error($updated) || !$updated) {
            $this->restorePauseMutation($subscription_id, $snapshot);
            return false;
        }

        // The local renewal chain must be durable before the provider is
        // resumed. Otherwise a provider-owned agreement could start charging
        // while the local invoice/renewal pipeline remains absent.
        if (!$this->scheduleNextRenewal($subscription_id) || !$this->scheduleFixedExpiration($subscription_id)) {
            $rolled_back = wp_update_post([
                'ID'          => $subscription_id,
                'post_status' => self::STATUS_PAUSED,
            ], true);
            $this->restorePauseMutation($subscription_id, $snapshot);
            RenewalScheduler::unschedule($subscription_id);
            $this->scheduleFixedExpiration($subscription_id);

            if (is_wp_error($rolled_back) || !$rolled_back) {
                $this->recordLifecycleRecoveryFailure(
                    $subscription_id,
                    __('Resume could not restore the Paused status after renewal scheduling failed. Billing remains unscheduled and requires administrator review.', 'arraysubs')
                );
            }
            return false;
        }

        $remote_result = apply_filters(
            'arraysubs_resume_remote_billing',
            ['success' => true, 'handled' => false],
            $subscription_id
        );
        if (!$this->isRemoteOperationSuccessful($remote_result, $subscription_id)) {
            $rolled_back = wp_update_post([
                'ID'          => $subscription_id,
                'post_status' => self::STATUS_PAUSED,
            ], true);
            $this->restorePauseMutation($subscription_id, $snapshot);
            RenewalScheduler::unschedule($subscription_id);
            $this->scheduleFixedExpiration($subscription_id);

            if (is_wp_error($rolled_back) || !$rolled_back) {
                $this->recordLifecycleRecoveryFailure(
                    $subscription_id,
                    __('The payment provider rejected resume and the local Paused status could not be restored. Billing remains unscheduled and requires administrator review.', 'arraysubs')
                );
            }
            return false;
        }

        // Clear pause meta (keep history)
        $this->clearPauseMeta($subscription_id);

        // Unschedule any auto-resume actions
        ActionScheduler::unscheduleAll(
            ActionScheduler::HOOK_RESUME_SUBSCRIPTION,
            [$subscription_id],
            ActionScheduler::GROUP_STATUS
        );

        // Add to pause history
        $this->addToPauseHistory($subscription_id, [
            'action'         => 'resume',
            'is_auto'        => $is_auto,
            'paused_days'    => $actual_pause_days,
            'paused_seconds' => $actual_pause_seconds,
            'resumed_to'     => $restore_status,
            'requested_by'   => $user_id,
            'requested_at'   => current_time('mysql', true),
        ]);

        // Fire action for integrations
        do_action('arraysubs_subscription_resumed', $subscription_id, $user_id, $is_auto, [
            'paused_days'  => $actual_pause_days,
            'paused_seconds' => $actual_pause_seconds,
            'restored_to'  => $restore_status,
        ]);

        return true;
    }

    /**
     * Get the current pause status for a subscription
     *
     * @param int $subscription_id Subscription post ID
     * @return array Pause status information
     */
    public function getPauseStatus(int $subscription_id): array
    {
        $subscription = get_post($subscription_id);
        $pause_start = get_post_meta($subscription_id, '_pause_start_date', true);
        $is_paused = $subscription instanceof \WP_Post
            && $subscription->post_status === self::STATUS_PAUSED
            && !empty($pause_start);

        $pause_end = get_post_meta($subscription_id, '_pause_end_date', true);
        $pause_duration = (int) get_post_meta($subscription_id, '_pause_duration_days', true);
        $pause_count = (int) get_post_meta($subscription_id, '_pause_count', true);

        $days_paused = 0;
        $days_remaining = 0;

        if ($is_paused && !empty($pause_start)) {
            $days_paused = $this->calculateActualPauseDays($pause_start);
            if (!empty($pause_end)) {
                $days_remaining = max(0, $this->getDaysUntilDate($pause_end));
            }
        }

        return [
            'subscription_status' => $subscription instanceof \WP_Post ? $subscription->post_status : '',
            'is_paused'        => $is_paused,
            'start_date'       => $pause_start,
            'end_date'         => $pause_end,
            'duration_days'    => $pause_duration,
            'days_paused'      => $days_paused,
            'days_remaining'   => $days_remaining,
            'pause_count'      => $pause_count,
            'reason'           => get_post_meta($subscription_id, '_pause_reason', true),
            'pre_pause_status' => get_post_meta($subscription_id, '_pre_pause_status', true),
            'requested_by'     => (int) get_post_meta($subscription_id, '_pause_requested_by', true),
        ];
    }

    /**
     * Get time since last pause
     *
     * @param int $subscription_id Subscription post ID
     * @return int|null Days since last pause or null if never paused
     */
    public function getTimeSinceLastPause(int $subscription_id): ?int
    {
        $last_pause = get_post_meta($subscription_id, '_last_pause_date', true);
        if (empty($last_pause)) {
            return null;
        }

        return $this->getDaysSinceDate($last_pause);
    }

    /**
     * Get pause count for a subscription
     *
     * @param int $subscription_id Subscription post ID
     * @return int Number of times subscription has been paused
     */
    public function getPauseCount(int $subscription_id): int
    {
        return (int) get_post_meta($subscription_id, '_pause_count', true);
    }

    /**
     * Get pause settings
     *
     * @return array Settings with defaults
     */
    private function getPauseSettings(): array
    {
        $settings = Config::get('settings.pause_subscription', []);

        return wp_parse_args($settings, [
            'enabled'                     => true,
            'max_duration_days'           => 30,
            'max_pauses_per_subscription' => 2,
            'min_days_between_pauses'     => 30,
            'customer_can_pause'          => false,
            'customer_can_resume'         => true,
            'require_reason'              => false,
            'access_during_pause'         => 'none',
        ]);
    }

    /**
     * Why a pause must be refused for this subscription, or null when it may
     * proceed.
     *
     * A provider that owns the billing clock keeps charging through a
     * local-only pause. Unless it exposes a remote pause call that ArraySubs
     * actually invokes, pausing is not something ArraySubs can deliver.
     *
     * @param int $subscription_id Subscription post ID.
     * @return string|null Translated refusal reason, or null when allowed.
     */
    private function getRemotePauseRefusal(int $subscription_id): ?string
    {
        if (!class_exists(BillingClockOwnership::class)) {
            return null;
        }

        if (!BillingClockOwnership::forSubscription($subscription_id)) {
            return null;
        }

        $gateway = class_exists(GatewayResolver::class)
            ? GatewayResolver::resolveForSubscription($subscription_id)
            : null;

        if (
            $gateway
            && method_exists($gateway, 'supportsSubscriptionCapability')
            && $gateway->supportsSubscriptionCapability('pause')
        ) {
            return null;
        }

        $title = $gateway && method_exists($gateway, 'getGatewayTitle')
            ? (string) $gateway->getGatewayTitle()
            : __('the payment provider', 'arraysubs');

        return sprintf(
            /* translators: %s: payment gateway title */
            __('%s controls the billing schedule for this subscription and cannot pause it. Cancel the subscription instead, or contact support.', 'arraysubs'),
            $title
        );
    }

    /**
     * Normalize the optional automatic-gateway pause/resume contract.
     *
     * `handled => false` is the unclaimed default the filter starts with. For a
     * gateway whose provider owns the billing clock that default must never
     * read as success — it means nothing reached the provider, so the provider
     * is still billing while ArraySubs would flip the subscription to paused.
     *
     * @param mixed $result          Filter result.
     * @param int   $subscription_id Subscription post ID.
     * @return bool
     */
    private function isRemoteOperationSuccessful($result, int $subscription_id = 0): bool
    {
        if (is_wp_error($result) || false === $result) {
            return false;
        }

        $succeeded = !is_array($result)
            || !array_key_exists('success', $result)
            || !empty($result['success']);

        if (!$succeeded) {
            return false;
        }

        $unhandled = is_array($result)
            && array_key_exists('handled', $result)
            && empty($result['handled']);

        if (
            $unhandled
            && $subscription_id > 0
            && class_exists(BillingClockOwnership::class)
            && BillingClockOwnership::forSubscription($subscription_id)
        ) {
            return false;
        }

        return true;
    }

    /**
     * Snapshot every field mutated by pause/resume so failed transitions can
     * restore an internally consistent subscription.
     *
     * @return array<string,array{exists:bool,value:mixed}>
     */
    private function snapshotPauseMutation(int $subscription_id): array
    {
        $keys = [
            '_pause_start_date',
            '_pause_end_date',
            '_pause_duration_days',
            '_pause_reason',
            '_pause_requested_by',
            '_pre_pause_status',
            '_pause_original_next_payment_date',
            '_pause_original_end_date',
            '_pause_count',
            '_last_pause_date',
            '_next_payment_date',
            '_end_date',
            '_pause_resume_retry_count',
        ];
        $snapshot = [];

        foreach ($keys as $key) {
            $snapshot[$key] = [
                'exists' => metadata_exists('post', $subscription_id, $key),
                'value'  => get_post_meta($subscription_id, $key, true),
            ];
        }

        return $snapshot;
    }

    /**
     * Restore a pause/resume mutation snapshot.
     *
     * @param array<string,array{exists:bool,value:mixed}> $snapshot Snapshot.
     */
    private function restorePauseMutation(int $subscription_id, array $snapshot): void
    {
        foreach ($snapshot as $key => $state) {
            if (!empty($state['exists'])) {
                update_post_meta($subscription_id, $key, $state['value']);
            } else {
                delete_post_meta($subscription_id, $key);
            }
        }
    }

    /**
     * Schedule auto-resume action
     *
     * @param int $subscription_id Subscription post ID
     * @param int $timestamp       Unix timestamp when to resume
     * @return bool Whether the action was persisted.
     */
    private function scheduleAutoResume(int $subscription_id, int $timestamp): bool
    {
        return false !== ActionScheduler::scheduleSingle(
            ActionScheduler::HOOK_RESUME_SUBSCRIPTION,
            $timestamp,
            [$subscription_id],
            ActionScheduler::GROUP_STATUS
        );
    }

    /**
     * Remove the canonical automatic-resume action.
     */
    private function unscheduleAutoResume(int $subscription_id): void
    {
        ActionScheduler::unscheduleAll(
            ActionScheduler::HOOK_RESUME_SUBSCRIPTION,
            [$subscription_id],
            ActionScheduler::GROUP_STATUS
        );
    }

    /**
     * Calculate actual pause days from start date
     *
     * @param string $start_date Pause start date
     * @return int Actual days paused
     */
    private function calculateActualPauseDays(string $start_date): int
    {
        return (int) floor($this->calculateActualPauseSeconds($start_date) / DAY_IN_SECONDS);
    }

    /**
     * Calculate the exact elapsed pause duration.
     *
     * @param string $start_date Stored UTC pause start.
     * @return int Elapsed seconds.
     */
    private function calculateActualPauseSeconds(string $start_date): int
    {
        $start_timestamp = $this->parseUtcDate($start_date);

        return false === $start_timestamp ? 0 : max(0, time() - $start_timestamp);
    }

    /**
     * Get days since a given date
     *
     * @param string $date Date in MySQL format
     * @return int|false Days since date or false if invalid
     */
    private function getDaysSinceDate(string $date)
    {
        $timestamp = $this->parseUtcDate($date);
        if (false === $timestamp) {
            return false;
        }

        $now = time();
        $diff = $now - $timestamp;

        return max(0, (int) floor($diff / DAY_IN_SECONDS));
    }

    /**
     * Get days until a given date
     *
     * @param string $date Date in MySQL format
     * @return int|false Days until date or false if invalid
     */
    private function getDaysUntilDate(string $date)
    {
        $timestamp = $this->parseUtcDate($date);
        if (false === $timestamp) {
            return false;
        }

        $now = time();
        $diff = $timestamp - $now;

        return max(0, (int) ceil($diff / DAY_IN_SECONDS));
    }

    /**
     * Restore a billing timeline date from its pre-pause value plus elapsed time.
     *
     * @param int    $subscription_id Subscription ID.
     * @param string $target_meta     Target date meta key.
     * @param string $original_meta   Original date meta key captured before pause.
     * @param int    $seconds         Exact paused seconds.
     * @return void
     */
    private function restorePausedTimelineDate(int $subscription_id, string $target_meta, string $original_meta, int $seconds): void
    {
        $original_date = get_post_meta($subscription_id, $original_meta, true);
        if (empty($original_date)) {
            return;
        }

        update_post_meta($subscription_id, $target_meta, $this->addSecondsToDate($original_date, $seconds));
    }

    /**
     * Add whole days to a stored UTC MySQL date.
     *
     * @param string $date Stored date.
     * @param int    $days Days to add.
     * @return string Shifted date, or original date if parsing fails.
     */
    private function addDaysToDate(string $date, int $days): string
    {
        $timestamp = $this->parseUtcDate($date);
        if (false === $timestamp) {
            return $date;
        }

        return gmdate('Y-m-d H:i:s', strtotime("+{$days} days", $timestamp));
    }

    /**
     * Add seconds to a stored UTC MySQL date.
     */
    private function addSecondsToDate(string $date, int $seconds): string
    {
        $timestamp = $this->parseUtcDate($date);

        return false === $timestamp ? $date : gmdate('Y-m-d H:i:s', $timestamp + max(0, $seconds));
    }

    /**
     * Parse a stored UTC MySQL date independently of the server timezone.
     *
     * @return int|false
     */
    private function parseUtcDate(string $date)
    {
        if ('' === $date) {
            return false;
        }

        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $date, new \DateTimeZone('UTC'));

        return $parsed instanceof \DateTimeImmutable ? $parsed->getTimestamp() : false;
    }

    /**
     * Schedule renewal processing after resume.
     *
     * @param int $subscription_id Subscription post ID
     * @return bool Whether the complete renewal chain was persisted.
     */
    private function scheduleNextRenewal(int $subscription_id): bool
    {
        $next_payment = get_post_meta($subscription_id, '_next_payment_date', true);
        if (empty($next_payment)) {
            return (
                function_exists('arraysubs_is_lifetime_subscription')
                && arraysubs_is_lifetime_subscription($subscription_id)
            ) || 'yes' === get_post_meta($subscription_id, '_arraysubs_fixed_end_date_enabled', true);
        }

        $timestamp = $this->parseUtcDate($next_payment);
        if (false === $timestamp) {
            return false;
        }

        if ($timestamp <= time()) {
            $timestamp = time() + MINUTE_IN_SECONDS;
        }

        RenewalScheduler::unschedule($subscription_id);
        $renewal_action = RenewalScheduler::schedule($subscription_id, $timestamp);

        return false !== $renewal_action
            && ActionScheduler::isScheduled(
                ActionScheduler::HOOK_PROCESS_RENEWAL,
                [$subscription_id],
                ActionScheduler::GROUP_RENEWALS
            )
            && ActionScheduler::isScheduled(
                ActionScheduler::HOOK_GENERATE_RENEWAL_INVOICE,
                [$subscription_id],
                ActionScheduler::GROUP_BILLING
            );
    }

    /**
     * Keep a fixed membership's exact expiration action aligned with the date
     * extended or restored by the pause timeline.
     */
    private function scheduleFixedExpiration(int $subscription_id): bool
    {
        if ('yes' !== get_post_meta($subscription_id, '_arraysubs_fixed_end_date_enabled', true)) {
            return true;
        }

        $end_date = (string) get_post_meta($subscription_id, '_end_date', true);
        $timestamp = $this->parseUtcDate($end_date);
        if (false === $timestamp) {
            return false;
        }

        return false !== ActionScheduler::scheduleSingle(
            ActionScheduler::HOOK_EXPIRE_SUBSCRIPTION,
            max(time() + MINUTE_IN_SECONDS, $timestamp),
            [$subscription_id],
            ActionScheduler::GROUP_STATUS
        );
    }

    /**
     * Leave an operator-visible record for an otherwise impossible lifecycle
     * compensation failure. Renewal jobs have already been removed fail-closed.
     */
    private function recordLifecycleRecoveryFailure(int $subscription_id, string $message): void
    {
        update_post_meta($subscription_id, '_pause_lifecycle_recovery_error', [
            'message'         => sanitize_text_field($message),
            'recorded_at_utc' => current_time('mysql', true),
        ]);

        if (function_exists('arraysubs_add_subscription_note')) {
            arraysubs_add_subscription_note(
                $subscription_id,
                $message,
                'private',
                0,
                [],
                'subscription'
            );
        }
    }

    /**
     * Add entry to pause history
     *
     * @param int   $subscription_id Subscription post ID
     * @param array $entry           History entry data
     * @return void
     */
    private function addToPauseHistory(int $subscription_id, array $entry): void
    {
        $history = get_post_meta($subscription_id, '_pause_history', true);
        $history = !empty($history) ? json_decode($history, true) : [];

        if (!is_array($history)) {
            $history = [];
        }

        $history[] = $entry;

        // Keep only last 50 entries
        if (count($history) > 50) {
            $history = array_slice($history, -50);
        }

        update_post_meta($subscription_id, '_pause_history', wp_json_encode($history));
    }

    /**
     * Clear pause meta fields (but keep history and count)
     *
     * @param int $subscription_id Subscription post ID
     * @return void
     */
    private function clearPauseMeta(int $subscription_id): void
    {
        delete_post_meta($subscription_id, '_pause_start_date');
        delete_post_meta($subscription_id, '_pause_end_date');
        delete_post_meta($subscription_id, '_pause_duration_days');
        delete_post_meta($subscription_id, '_pause_reason');
        delete_post_meta($subscription_id, '_pause_requested_by');
        delete_post_meta($subscription_id, '_pre_pause_status');
        delete_post_meta($subscription_id, '_pause_original_next_payment_date');
        delete_post_meta($subscription_id, '_pause_original_end_date');
        delete_post_meta($subscription_id, '_pause_resume_retry_count');
        delete_post_meta($subscription_id, '_pause_lifecycle_recovery_error');
    }
}
