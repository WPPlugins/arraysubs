<?php

/**
 * Cancellation Helper Functions
 *
 * Global helper functions for subscription cancellation operations.
 *
 * @package ArraySubs
 * @since 1.0.0
 */

defined('ABSPATH') || exit;

use ArraySubs\Supports\ActionScheduler;
use ArraySubs\Features\AutomaticPayments\Services\PendingRenewalActionCancellation;
use ArraySubs\Features\Subscriptions\Services\PendingRenewalOrderCancellation;

// =====================================================
// Cancellation Status Functions
// =====================================================

/**
 * Check if subscription is waiting for cancellation (scheduled for end-of-period)
 *
 * @param int $subscription_id Subscription ID
 * @return bool True if waiting for cancellation
 */
function arraysubs_is_waiting_cancellation(int $subscription_id): bool
{
    return (bool) get_post_meta($subscription_id, '_waiting_cancellation', true);
}

/**
 * Get scheduled cancellation date for a subscription
 *
 * @param int $subscription_id Subscription ID
 * @return string|null Scheduled cancellation date or null if not scheduled
 */
function arraysubs_get_scheduled_cancel_date(int $subscription_id): ?string
{
    $date = get_post_meta($subscription_id, '_cancellation_scheduled_date', true);
    return !empty($date) ? $date : null;
}

/**
 * Get cancellation reason for a subscription
 *
 * @param int $subscription_id Subscription ID
 * @return string|null Cancellation reason or null
 */
function arraysubs_get_cancellation_reason(int $subscription_id): ?string
{
    $reason = get_post_meta($subscription_id, '_cancellation_reason', true);
    return !empty($reason) ? $reason : null;
}

/**
 * Get detailed cancellation reason data (all form responses)
 *
 * @param int $subscription_id Subscription ID
 * @return array Cancellation reason details
 */
function arraysubs_get_cancellation_reason_details(int $subscription_id): array
{
    $details = get_post_meta($subscription_id, '_cancellation_reason_details', true);
    if (is_string($details)) {
        $details = json_decode($details, true);
    }
    return is_array($details) ? $details : [];
}

/**
 * Get who cancelled the subscription
 *
 * @param int $subscription_id Subscription ID
 * @return string|null 'customer', 'admin:{user_id}', 'gateway', 'system', or null
 */
function arraysubs_get_cancelled_by(int $subscription_id): ?string
{
    $cancelled_by = get_post_meta($subscription_id, '_cancelled_by', true);
    return !empty($cancelled_by) ? $cancelled_by : null;
}

/**
 * Get normalized cancellation actor details for UI, notes, and emails.
 *
 * @param int $subscription_id Subscription ID.
 * @return array{role:string,label:string,display:string} Cancellation actor details.
 */
function arraysubs_get_cancellation_actor_details(int $subscription_id): array
{
    $subscription_id = absint($subscription_id);
    $cancelled_by = sanitize_text_field((string) get_post_meta($subscription_id, '_cancelled_by', true));
    $cancellation_source = sanitize_key((string) get_post_meta($subscription_id, '_cancellation_source', true));

    if ('gateway' === $cancelled_by || 'gateway' === $cancellation_source) {
        $gateway = sanitize_text_field((string) get_post_meta($subscription_id, '_payment_method_title', true));

        if ($gateway === '') {
            $gateway = sanitize_key((string) get_post_meta($subscription_id, '_payment_gateway', true));
            $gateway = preg_replace('/^arraysubs_/', '', $gateway) ?: $gateway;
            $gateway = ucwords(str_replace(['_', '-'], ' ', $gateway));
        }

        $gateway = $gateway ?: __('Gateway', 'arraysubs');

        return [
            'role'    => 'gateway',
            'label'   => __('Gateway', 'arraysubs'),
            'display' => sprintf(
                /* translators: %s: payment gateway name. */
                __('Gateway (%s)', 'arraysubs'),
                $gateway
            ),
        ];
    }

    if (0 === strpos($cancelled_by, 'admin:')) {
        $user = get_userdata(absint(substr($cancelled_by, 6)));
        $name = $user instanceof \WP_User
            ? sanitize_text_field($user->display_name)
            : __('Admin', 'arraysubs');

        return [
            'role'    => 'admin',
            'label'   => __('Admin', 'arraysubs'),
            'display' => sprintf(
                /* translators: %s: administrator display name. */
                __('Admin (%s)', 'arraysubs'),
                $name
            ),
        ];
    }

    if ('customer' === $cancelled_by) {
        $customer_id = absint(get_post_meta($subscription_id, '_customer_id', true));
        $user = $customer_id > 0 ? get_userdata($customer_id) : false;
        $name = $user instanceof \WP_User
            ? sanitize_text_field($user->display_name)
            : __('Customer', 'arraysubs');

        return [
            'role'    => 'customer',
            'label'   => __('Customer', 'arraysubs'),
            'display' => sprintf(
                /* translators: %s: customer display name. */
                __('Customer (%s)', 'arraysubs'),
                $name
            ),
        ];
    }

    if ($cancelled_by !== '' && 'system' !== $cancelled_by) {
        return [
            'role'    => 'unknown',
            'label'   => __('Unknown', 'arraysubs'),
            'display' => __('Unknown', 'arraysubs'),
        ];
    }

    return [
        'role'    => 'system',
        'label'   => __('System', 'arraysubs'),
        'display' => __('System', 'arraysubs'),
    ];
}

/**
 * Get cancellation type
 *
 * @param int $subscription_id Subscription ID
 * @return string|null 'customer', 'admin', 'system', or null
 */
function arraysubs_get_cancellation_type(int $subscription_id): ?string
{
    $type = get_post_meta($subscription_id, '_cancellation_type', true);
    return !empty($type) ? $type : null;
}

// =====================================================
// Cancellation Action Functions
// =====================================================

/**
 * Schedule a subscription for cancellation at end of billing period
 *
 * @param int    $subscription_id Subscription ID
 * @param string $reason          Optional cancellation reason
 * @param string $cancelled_by    Who initiated: 'customer', 'admin:{user_id}', 'gateway', 'system'
 * @param array  $reason_details  Optional additional form responses
 * @return bool True on success
 */
function arraysubs_schedule_cancellation(
    int $subscription_id,
    string $reason = '',
    string $cancelled_by = 'system',
    array $reason_details = []
): bool {
    if (!ActionScheduler::acquireLock(
        ActionScheduler::HOOK_SUBSCRIPTION_MUTATION,
        [$subscription_id]
    )) {
        return false;
    }

    try {
        return arraysubs_schedule_cancellation_under_lock(
            $subscription_id,
            $reason,
            $cancelled_by,
            $reason_details
        );
    } finally {
        ActionScheduler::releaseLock(
            ActionScheduler::HOOK_SUBSCRIPTION_MUTATION,
            [$subscription_id]
        );
    }
}

/**
 * Schedule cancellation while the canonical lifecycle mutex is held.
 *
 * @param int    $subscription_id Subscription ID.
 * @param string $reason          Optional cancellation reason.
 * @param string $cancelled_by    Initiator.
 * @param array  $reason_details  Optional form responses.
 * @return bool
 */
function arraysubs_schedule_cancellation_under_lock(
    int $subscription_id,
    string $reason = '',
    string $cancelled_by = 'system',
    array $reason_details = []
): bool {
    arraysubs_refresh_cancellation_state($subscription_id);
    $subscription = arraysubs_get_subscription($subscription_id);
    if (!$subscription instanceof \WP_Post) {
        return false;
    }

    // Terminal status guard: scheduling a cancellation on an already-
    // cancelled or expired subscription is a no-op. Otherwise the lifecycle
    // listeners (notes, emails, AS jobs) re-fire on a dead record.
    if (in_array($subscription->post_status, ['arraysubs-cancelled', 'arraysubs-expired'], true)) {
        return false;
    }

    // Get the scheduled cancel date (next payment date or end date)
    $next_payment = get_post_meta($subscription_id, '_next_payment_date', true);
    $end_date = get_post_meta($subscription_id, '_end_date', true);

    // Use end_date if it exists and is before next_payment, otherwise use next_payment
    $scheduled_date = $next_payment;
    if (!empty($end_date)) {
        if (empty($next_payment) || strtotime($end_date) < strtotime($next_payment)) {
            $scheduled_date = $end_date;
        }
    }

    if (empty($scheduled_date)) {
        return false;
    }

    $scheduled_ts = strtotime($scheduled_date);
    if ($scheduled_ts === false) {
        return false;
    }

    // There is no remaining paid period to preserve once the canonical
    // entitlement boundary has elapsed. This commonly happens after a failed
    // renewal leaves an otherwise-active subscription overdue. Treating that
    // state as an invalid scheduled cancellation strands the customer on a
    // 500 response and leaves payment retries armed. Complete an immediate
    // cancellation while the same lifecycle lock is held so the exact pending
    // payment action/order is retired before retries and renewal jobs are
    // cleared. Missing or malformed boundaries still fail closed above.
    if ($scheduled_ts <= time()) {
        return arraysubs_cancel_subscription_immediately_under_lock(
            $subscription_id,
            $reason,
            $cancelled_by,
            $reason_details
        );
    }

    $already_waiting = (bool) get_post_meta($subscription_id, '_waiting_cancellation', true);
    $existing_date = (string) get_post_meta($subscription_id, '_cancellation_scheduled_date', true);
    $is_resave = $already_waiting && $existing_date === $scheduled_date;

    if ($is_resave) {
        update_post_meta($subscription_id, '_cancelled_by', sanitize_text_field($cancelled_by));

        if (!empty($reason)) {
            update_post_meta($subscription_id, '_cancellation_reason', sanitize_text_field($reason));
        }

        if (!empty($reason_details)) {
            update_post_meta($subscription_id, '_cancellation_reason_details', wp_json_encode($reason_details));
        }

        return true;
    }

    ActionScheduler::unscheduleAll(
        ActionScheduler::HOOK_CANCEL_SUBSCRIPTION,
        [$subscription_id],
        ActionScheduler::GROUP_STATUS
    );

    // Set waiting cancellation meta
    delete_post_meta($subscription_id, '_cancelled_date');
    update_post_meta($subscription_id, '_waiting_cancellation', true);
    update_post_meta($subscription_id, '_cancellation_scheduled_date', $scheduled_date);
    // Identifies this scheduling, so undoing and scheduling again in the same
    // period is a new lifecycle operation rather than a replay of the first.
    update_post_meta($subscription_id, '_cancellation_scheduling_id', wp_generate_uuid4());
    update_post_meta($subscription_id, '_cancelled_by', sanitize_text_field($cancelled_by));
    update_post_meta($subscription_id, '_cancellation_type', 'end_of_period');
    update_post_meta(
        $subscription_id,
        '_refund_cancellation_behavior',
        function_exists('arraysubs_get_refund_cancellation_behavior')
            ? arraysubs_get_refund_cancellation_behavior()
            : ''
    );

    if (!empty($reason)) {
        update_post_meta($subscription_id, '_cancellation_reason', sanitize_text_field($reason));
    }

    if (!empty($reason_details)) {
        update_post_meta($subscription_id, '_cancellation_reason_details', wp_json_encode($reason_details));
    }

    if (function_exists('arraysubs_clear_pending_switch')) {
        arraysubs_clear_pending_switch($subscription_id, 'cancellation');
    }

    // Schedule the cancellation action
    ActionScheduler::scheduleSingle(
        ActionScheduler::HOOK_CANCEL_SUBSCRIPTION,
        $scheduled_ts,
        [$subscription_id],
        ActionScheduler::GROUP_STATUS
    );

    do_action('arraysubs_data_waiting_cancellation', $subscription_id, $reason);

    return true;
}

/**
 * Cancel a subscription immediately
 *
 * @param int    $subscription_id Subscription ID
 * @param string $reason          Optional cancellation reason
 * @param string $cancelled_by    Who initiated: 'customer', 'admin:{user_id}', 'gateway', 'system'
 * @param array  $reason_details  Optional additional form responses
 * @return bool True on success
 */
function arraysubs_cancel_subscription_immediately(
    int $subscription_id,
    string $reason = '',
    string $cancelled_by = 'system',
    array $reason_details = []
): bool {
    if (!ActionScheduler::acquireLock(
        ActionScheduler::HOOK_SUBSCRIPTION_MUTATION,
        [$subscription_id]
    )) {
        return false;
    }

    try {
        return arraysubs_cancel_subscription_immediately_under_lock(
            $subscription_id,
            $reason,
            $cancelled_by,
            $reason_details
        );
    } finally {
        ActionScheduler::releaseLock(
            ActionScheduler::HOOK_SUBSCRIPTION_MUTATION,
            [$subscription_id]
        );
    }
}

/**
 * Cancel immediately while the canonical lifecycle mutex is held.
 *
 * @param int    $subscription_id Subscription ID.
 * @param string $reason          Optional cancellation reason.
 * @param string $cancelled_by    Initiator.
 * @param array  $reason_details  Optional form responses.
 * @return bool
 */
function arraysubs_cancel_subscription_immediately_under_lock(
    int $subscription_id,
    string $reason = '',
    string $cancelled_by = 'system',
    array $reason_details = []
): bool {
    arraysubs_refresh_cancellation_state($subscription_id);
    $subscription = arraysubs_get_subscription($subscription_id);
    if (!$subscription instanceof \WP_Post) {
        return false;
    }

    // Expiry is a distinct terminal lifecycle and immediate cancellation must
    // not rewrite it. Cancelled subscriptions continue through the two narrow
    // payment-retirement boundaries below: that idempotent recovery path fixes
    // an interrupted earlier cancellation without re-firing lifecycle hooks.
    if ('arraysubs-expired' === $subscription->post_status) {
        return true;
    }
    $already_cancelled = 'arraysubs-cancelled' === $subscription->post_status;

    // A Stripe authentication link is an independently usable remote payment
    // operation. Retire it conclusively before writing any cancellation meta
    // or changing lifecycle status. Unknown, charged, or ambiguous state is a
    // hard stop: the coordinator records an operator-visible explanation and
    // leaves the subscription unchanged for safe retry/reconciliation.
    $payment_action_result = PendingRenewalActionCancellation::prepare(
        $subscription_id,
        PendingRenewalActionCancellation::PURPOSE_IMMEDIATE_CANCELLATION
    );
    if (is_wp_error($payment_action_result)) {
        return false;
    }

    // Once any gateway-owned customer action is conclusively retired, make
    // the exact unpaid renewal invoice itself unpayable. This boundary proves
    // sole ownership and no-settlement state, holds the canonical order-payment
    // lock, confirms the cancelled order read-back, and compare-deletes only
    // the matching subscription pointer.
    $pending_order_result = PendingRenewalOrderCancellation::prepare(
        $subscription_id,
        PendingRenewalOrderCancellation::PURPOSE_IMMEDIATE_CANCELLATION
    );
    if (is_wp_error($pending_order_result)) {
        return false;
    }

    if ($already_cancelled) {
        // Recovery only: status and lifecycle effects were already committed.
        delete_post_meta($subscription_id, '_waiting_cancellation');
        delete_post_meta($subscription_id, '_cancellation_scheduled_date');
        delete_post_meta($subscription_id, '_cancellation_scheduling_id');
        delete_post_meta($subscription_id, '_arraysubs_immediate_cancellation_commit_error');
        ActionScheduler::unscheduleAllForSubscription($subscription_id);
        return true;
    }

    // Detect whether this immediate cancellation is overriding a
    // previously scheduled end-of-period cancellation. Captured before
    // we clear the meta so downstream listeners (notes, emails, audit
    // logs) can present the correct narrative — "cancellation took
    // effect immediately, overriding the previously scheduled
    // cancellation" rather than the misleading default.
    $override_scheduled = (bool) get_post_meta($subscription_id, '_waiting_cancellation', true)
        && !get_post_meta(
            $subscription_id,
            '_arraysubs_immediate_cancellation_commit_error',
            true
        );

    // IMPORTANT: order matters. All meta must be in its final state
    // before wp_update_post() flips the post status, because the
    // transition_post_status hook fires synchronously inside that call
    // and the AutoNotes status-change listener reads these metas to
    // build its message. Updating meta after wp_update_post() leaves
    // the listener seeing stale data.
    $cancelled_at = current_time('mysql', true);

    update_post_meta($subscription_id, '_cancelled_date', $cancelled_at);
    update_post_meta($subscription_id, '_end_date', $cancelled_at);
    update_post_meta($subscription_id, '_cancelled_by', sanitize_text_field($cancelled_by));
    update_post_meta($subscription_id, '_cancellation_type', 'immediate');

    if ($override_scheduled) {
        update_post_meta($subscription_id, '_cancellation_override_scheduled', '1');
    } else {
        delete_post_meta($subscription_id, '_cancellation_override_scheduled');
    }

    if (!empty($reason)) {
        update_post_meta($subscription_id, '_cancellation_reason', sanitize_text_field($reason));
    }

    if (!empty($reason_details)) {
        update_post_meta($subscription_id, '_cancellation_reason_details', wp_json_encode($reason_details));
    }

    // Clear any waiting cancellation meta. Both UI badges (admin React
    // detail card and customer portal banner) gate on
    // _waiting_cancellation, so this single delete eliminates the
    // "Cancelled + Cancels at end of period" double-badge state.
    delete_post_meta($subscription_id, '_waiting_cancellation');
    delete_post_meta($subscription_id, '_cancellation_scheduled_date');
    delete_post_meta($subscription_id, '_cancellation_scheduling_id');

    // Clear any payment-retry pipeline state so the retry scheduler does
    // not chase a cancelled subscription.
    if (function_exists('arraysubs_reset_payment_retry_attempts')) {
        arraysubs_reset_payment_retry_attempts($subscription_id);
    } else {
        delete_post_meta($subscription_id, '_last_payment_failure');
        delete_post_meta($subscription_id, '_last_payment_failure_reason');
        delete_post_meta($subscription_id, '_last_payment_failure_category');
        delete_post_meta($subscription_id, '_payment_retry_attempts');
        delete_post_meta($subscription_id, '_payment_retry_last_attempt_at');
        delete_post_meta($subscription_id, '_payment_retry_next_attempt_at');
        delete_post_meta($subscription_id, '_renewal_failure_resolved');
        delete_post_meta($subscription_id, '_renewal_failure_resolved_at');
        delete_post_meta($subscription_id, '_renewal_failure_resolved_by');
    }

    if (function_exists('arraysubs_clear_pending_switch')) {
        arraysubs_clear_pending_switch($subscription_id, 'cancellation');
    }

    // Update status to cancelled
    $result = wp_update_post([
        'ID' => $subscription_id,
        'post_status' => 'arraysubs-cancelled',
    ], true);

    if (is_wp_error($result) || 0 === (int) $result) {
        // The remote action may already be conclusively retired. If the local
        // status write then fails, restore the universal pending-cancel gate
        // and remove every renewal job so no fresh charge can be created in
        // the recovery window.
        update_post_meta($subscription_id, '_waiting_cancellation', '1');
        update_post_meta($subscription_id, '_cancellation_scheduled_date', $cancelled_at);
        update_post_meta(
            $subscription_id,
            '_arraysubs_immediate_cancellation_commit_error',
            [
                'error_code'      => is_wp_error($result)
                    ? sanitize_key($result->get_error_code())
                    : 'subscription_status_update_failed',
                'recorded_at_utc' => current_time('mysql', true),
            ]
        );
        ActionScheduler::unscheduleAllForSubscription($subscription_id);

        if (function_exists('arraysubs_add_subscription_note')) {
            arraysubs_add_subscription_note(
                $subscription_id,
                __(
                    'Immediate cancellation retired the pending payment action, but the local status update failed. Renewals remain blocked pending operator retry.',
                    'arraysubs'
                ),
                'private',
                0,
                [],
                'subscription'
            );
        }

        return false;
    }

    delete_post_meta($subscription_id, '_arraysubs_immediate_cancellation_commit_error');

    // A terminal subscription cannot retain a live pause window. Preserve
    // pause history/count for audit, but remove every field that could make
    // REST or My Account report a ghost pause after cancellation.
    foreach ([
        '_pause_start_date',
        '_pause_end_date',
        '_pause_duration_days',
        '_pause_reason',
        '_pause_requested_by',
        '_pre_pause_status',
        '_pause_original_next_payment_date',
        '_pause_original_end_date',
        '_pause_resume_retry_count',
        '_pause_lifecycle_recovery_error',
    ] as $pause_meta_key) {
        delete_post_meta($subscription_id, $pause_meta_key);
    }

    // Cancel any scheduled actions for this subscription
    ActionScheduler::unscheduleAllForSubscription($subscription_id);

    // Fire actions
    do_action('arraysubs_data_cancelled', $subscription_id, $subscription, 'immediate');

    return true;
}

/**
 * Cancel a subscription using the default behavior from settings
 *
 * @param int    $subscription_id Subscription ID
 * @param string $reason          Optional cancellation reason
 * @param string $cancelled_by    Who initiated
 * @param array  $reason_details  Optional additional form responses
 * @return bool True on success
 */
function arraysubs_cancel_subscription(
    int $subscription_id,
    string $reason = '',
    string $cancelled_by = 'system',
    array $reason_details = []
): bool {
    $cancel_immediately = arraysubs_cancel_immediately();

    if ($cancel_immediately) {
        return arraysubs_cancel_subscription_immediately($subscription_id, $reason, $cancelled_by, $reason_details);
    }

    return arraysubs_schedule_cancellation($subscription_id, $reason, $cancelled_by, $reason_details);
}

/**
 * Undo a scheduled cancellation
 *
 * @param int    $subscription_id Subscription ID
 * @param string $undone_by       Who undid: 'customer', 'admin:{user_id}'
 * @return bool True on success
 */
function arraysubs_undo_scheduled_cancellation(int $subscription_id, string $undone_by = 'system'): bool
{
    // Serialize the full lifecycle transition first, then nest the provider-
    // cancellation operation lock. This matches renewal and finalizer lock
    // ordering and prevents undo from reporting success after cancellation.
    if (!ActionScheduler::acquireLock(
        ActionScheduler::HOOK_SUBSCRIPTION_MUTATION,
        [$subscription_id]
    )) {
        return false;
    }

    try {
        arraysubs_refresh_cancellation_state($subscription_id);
        $subscription = arraysubs_get_subscription($subscription_id);

        if (
            !$subscription instanceof \WP_Post
            || !in_array($subscription->post_status, ['arraysubs-active', 'arraysubs-trial'], true)
            || !get_post_meta($subscription_id, '_waiting_cancellation', true)
        ) {
            return false;
        }

        if (!ActionScheduler::acquireLock(
            ActionScheduler::HOOK_RETRY_GATEWAY_REMOTE_CANCELLATION,
            [$subscription_id]
        )) {
            return false;
        }

        try {
            arraysubs_refresh_cancellation_state($subscription_id);
            if (
                !in_array(get_post_status($subscription_id), ['arraysubs-active', 'arraysubs-trial'], true)
                || !get_post_meta($subscription_id, '_waiting_cancellation', true)
            ) {
                return false;
            }

            // Remove the waiting cancellation flags
            delete_post_meta($subscription_id, '_waiting_cancellation');
            delete_post_meta($subscription_id, '_cancellation_scheduled_date');
            delete_post_meta($subscription_id, '_cancellation_scheduling_id');
            delete_post_meta($subscription_id, '_cancellation_reason');
            delete_post_meta($subscription_id, '_cancellation_reason_details');
            delete_post_meta($subscription_id, '_cancelled_by');
            delete_post_meta($subscription_id, '_cancelled_date');
            delete_post_meta($subscription_id, '_cancellation_type');

            // Unschedule the cancellation action
            ActionScheduler::unscheduleAll(
                ActionScheduler::HOOK_CANCEL_SUBSCRIPTION,
                [$subscription_id],
                ActionScheduler::GROUP_STATUS
            );

            // Add subscription note
            if (function_exists('arraysubs_add_subscription_note')) {
                $note = __('Scheduled cancellation removed. Subscription will continue renewing normally.', 'arraysubs');
                $is_customer = strpos($undone_by, 'customer') !== false;
                arraysubs_add_subscription_note(
                    $subscription_id,
                    $note,
                    $is_customer ? 'customer' : 'private',
                    get_current_user_id(),
                    [],
                    'subscription'
                );
            }

            // Fire action
            do_action('arraysubs_data_cancellation_undone', $subscription_id);

            return true;
        } finally {
            ActionScheduler::releaseLock(
                ActionScheduler::HOOK_RETRY_GATEWAY_REMOTE_CANCELLATION,
                [$subscription_id]
            );
        }
    } finally {
        ActionScheduler::releaseLock(
            ActionScheduler::HOOK_SUBSCRIPTION_MUTATION,
            [$subscription_id]
        );
    }
}

/**
 * Clear WordPress post/meta caches before lifecycle guards are evaluated.
 *
 * @param int $subscription_id Subscription ID.
 * @return void
 */
function arraysubs_refresh_cancellation_state(int $subscription_id): void
{
    clean_post_cache($subscription_id);
    wp_cache_delete($subscription_id, 'post_meta');
}

// =====================================================
// Cancellation Validation Functions
// =====================================================

/**
 * Check if a subscription can be cancelled by customer
 *
 * @param int $subscription_id Subscription ID
 * @return bool True if subscription can be cancelled
 */
function arraysubs_can_customer_cancel_by_subs_id(int $subscription_id): bool
{
    if (!(bool) arraysubs_get_setting('customer_actions.allow_cancellation', true)) {
        return false;
    }

    $subscription = arraysubs_get_subscription($subscription_id);
    if (!$subscription instanceof \WP_Post) {
        return false;
    }

    // A customer may cancel a vacation-paused subscription, while On Hold
    // remains reserved for merchant/payment recovery.
    $cancellable_statuses = apply_filters(
        'arraysubs_customer_cancellable_statuses',
        ['arraysubs-active', 'arraysubs-trial', 'arraysubs-paused', 'arraysubs-pending'],
        $subscription_id,
        $subscription
    );
    $cancellable_statuses = is_array($cancellable_statuses) ? $cancellable_statuses : [];

    if (!in_array($subscription->post_status, $cancellable_statuses, true)) {
        return false;
    }

    // Already waiting for cancellation - can only undo, not re-cancel
    if (arraysubs_is_waiting_cancellation($subscription_id)) {
        return false;
    }

    // Allow filtering
    return apply_filters('arraysubs_can_customer_cancel', true, $subscription_id, $subscription);
}

/**
 * Check if a subscription can be reactivated by customer.
 *
 * @param int $subscription_id Subscription ID.
 * @return bool
 */
function arraysubs_can_customer_reactivate_by_subs_id(int $subscription_id): bool
{
    $subscription = arraysubs_get_subscription($subscription_id);
    if (!$subscription instanceof \WP_Post) {
        return false;
    }

    // Customer portal matrix keeps terminal subscriptions read-only by
    // default; extensions may opt specific statuses back in with this filter.
    $reactivatable_statuses = apply_filters(
        'arraysubs_customer_reactivatable_statuses',
        [],
        $subscription_id,
        $subscription
    );
    $reactivatable_statuses = is_array($reactivatable_statuses) ? $reactivatable_statuses : [];

    if (!in_array($subscription->post_status, $reactivatable_statuses, true)) {
        return false;
    }

    return (bool) apply_filters('arraysubs_can_customer_reactivate', true, $subscription_id, $subscription);
}

/**
 * Check if a subscription can be cancelled by admin
 *
 * @param int $subscription_id Subscription ID
 * @return bool True if subscription can be cancelled
 */
function arraysubs_can_admin_cancel(int $subscription_id): bool
{
    $subscription = arraysubs_get_subscription($subscription_id);
    if (!$subscription instanceof \WP_Post) {
        return false;
    }

    // Admin can cancel any subscription that's not already cancelled
    $non_cancellable_statuses = ['arraysubs-cancelled', 'arraysubs-expired'];
    if (in_array($subscription->post_status, $non_cancellable_statuses, true)) {
        return false;
    }

    // Allow filtering
    return apply_filters('arraysubs_can_admin_cancel', true, $subscription_id, $subscription);
}

/**
 * Check if a scheduled cancellation can be undone
 *
 * @param int $subscription_id Subscription ID
 * @return bool True if cancellation can be undone
 */
function arraysubs_can_undo_cancellation(int $subscription_id): bool
{
    // Must be waiting for cancellation
    if (!arraysubs_is_waiting_cancellation($subscription_id)) {
        return false;
    }

    // Check scheduled date hasn't passed
    $scheduled_date = arraysubs_get_scheduled_cancel_date($subscription_id);
    if ($scheduled_date && strtotime($scheduled_date) <= time()) {
        return false;
    }

    return true;
}

// =====================================================
// Retention Offer Functions
// =====================================================

/**
 * Get retention offers for a subscription based on reason
 *
 * @param int         $subscription_id Subscription ID
 * @param string|null $reason          Selected cancellation reason (optional)
 * @return array Array of applicable retention offers
 */
function arraysubs_get_retention_offers_for_subscription(int $subscription_id, ?string $reason = null): array
{
    if (!arraysubs_is_retention_offers_enabled()) {
        return [];
    }

    // Get all default offers (filtered by settings)
    $all_offers = apply_filters('arraysubs_default_retention_offers', []);

    // Filter to only enabled offers
    $enabled_offers = [];
    foreach ($all_offers as $offer_id => $offer) {
        if (empty($offer['enabled'])) {
            continue;
        }

        // Check if offer should be shown for this reason
        $trigger_reasons = $offer['trigger_reasons'] ?? [];
        if (!empty($trigger_reasons) && !empty($reason)) {
            if (!in_array($reason, $trigger_reasons, true)) {
                continue;
            }
        }

        // For downgrade offer, check if there are downgrade options
        if ($offer['type'] === 'downgrade') {
            $downgrade_options = arraysubs_get_subscription_switch_options($subscription_id, 'downgrade');
            if (empty($downgrade_options)) {
                continue;
            }
        }

        $enabled_offers[$offer_id] = $offer;
    }

    // A discount offer has to say when it starts. On a provider that can only
    // revise forward (PayPal) the reduction lands at the next renewal, not now,
    // and a customer told otherwise has been misled.
    $enabled_offers = arraysubs_annotate_retention_discount_timing($enabled_offers, $subscription_id);

    return apply_filters('arraysubs_retention_offers_for_subscription', $enabled_offers, $subscription_id, $reason);
}

/**
 * Add "when does this start" information to discount retention offers.
 *
 * `discount_effective` is `immediately` or `next_cycle`; `discount_timing_note`
 * is the sentence to show the customer. Both are absent when the subscription's
 * gateway is irrelevant to the question.
 *
 * @param array $offers          Enabled retention offers.
 * @param int   $subscription_id Subscription ID.
 * @return array
 */
function arraysubs_annotate_retention_discount_timing(array $offers, int $subscription_id): array
{
    $ownership = '\\ArraySubs\\Features\\AutomaticPayments\\Services\\BillingClockOwnership';
    $resolver  = '\\ArraySubs\\Features\\AutomaticPayments\\Services\\GatewayResolver';

    if (!class_exists($ownership) || !class_exists($resolver)) {
        return $offers;
    }

    $gateway = $resolver::resolveForSubscription($subscription_id);

    // ArraySubs builds the renewal order itself, so a discount is already in
    // effect for the next invoice it creates.
    $immediate = !$ownership::forGateway($gateway, $subscription_id)
        || (
            $gateway
            && method_exists($gateway, 'supportsSubscriptionCapability')
            && $gateway->supportsSubscriptionCapability('midcycle_amount_update')
        );

    foreach ($offers as $offer_id => $offer) {
        if (($offer['type'] ?? '') !== 'discount') {
            continue;
        }

        $offers[$offer_id]['discount_effective'] = $immediate ? 'immediately' : 'next_cycle';
        $offers[$offer_id]['discount_timing_note'] = $immediate
            ? __('The discount applies from your next payment.', 'arraysubs')
            : __('Your payment provider applies price changes from the start of the next billing cycle, so the discount begins with your next renewal.', 'arraysubs');
    }

    return $offers;
}

/**
 * Track that retention offers were shown to customer
 *
 * @param int   $subscription_id Subscription ID
 * @param array $offers_shown    Array of offer IDs that were shown
 */
function arraysubs_track_retention_offers_shown(int $subscription_id, array $offers_shown): void
{
    update_post_meta($subscription_id, '_retention_offers_shown', $offers_shown);
    update_post_meta($subscription_id, '_retention_offers_shown_date', current_time('mysql', true));
}

/**
 * Get which retention offers were shown to customer
 *
 * @param int $subscription_id Subscription ID
 * @return array Array of offer IDs that were shown
 */
function arraysubs_get_retention_offers_shown(int $subscription_id): array
{
    $shown = get_post_meta($subscription_id, '_retention_offers_shown', true);
    return is_array($shown) ? $shown : [];
}

/**
 * Get which retention offer was accepted (if any)
 *
 * @param int $subscription_id Subscription ID
 * @return string|null Accepted offer type or null
 */
function arraysubs_get_accepted_retention_offer(int $subscription_id): ?string
{
    $accepted = get_post_meta($subscription_id, '_accepted_retention_offer', true);

    if (empty($accepted)) {
        $accepted = get_post_meta($subscription_id, '_retention_offer_type', true);
    }

    return !empty($accepted) ? $accepted : null;
}

/**
 * Get the effective recurring amount for a subscription.
 *
 * This reflects the currently active retention discount when present.
 * Intentionally not module-gated: an accepted discount keeps applying while
 * Cancellation Flow is switched off, so the promised pricing still displays.
 *
 * @param int $subscription_id Subscription ID.
 * @return float
 */
function arraysubs_get_subscription_effective_recurring_amount(int $subscription_id): float
{
    $processor_class = '\\ArraySubsPro\\Features\\CancellationFlow\\Services\\RetentionOfferProcessor';

    if (class_exists($processor_class) && method_exists($processor_class, 'getEffectiveRecurringAmount')) {
        return (float) $processor_class::getEffectiveRecurringAmount($subscription_id);
    }

    return (float) get_post_meta($subscription_id, '_recurring_amount', true);
}

/**
 * Get the active retention discount summary for a subscription.
 *
 * Intentionally not module-gated: an accepted discount keeps applying while
 * Cancellation Flow is switched off, so the promised pricing still displays.
 *
 * @param int $subscription_id Subscription ID.
 * @return array|null
 */
function arraysubs_get_subscription_active_retention_discount(int $subscription_id): ?array
{
    $processor_class = '\\ArraySubsPro\\Features\\CancellationFlow\\Services\\RetentionOfferProcessor';

    if (class_exists($processor_class) && method_exists($processor_class, 'getActiveDiscount')) {
        $discount = $processor_class::getActiveDiscount($subscription_id);
        return is_array($discount) ? $discount : null;
    }

    return null;
}

/**
 * Translate an accepted retention offer title for email and page output.
 *
 * Cancellation Flow stores the discount headline with {percent} and {cycles}
 * already interpolated, so the stored title never matches the saved-text key
 * (the template). While the title still equals the saved discount template
 * interpolated with the saved values, translate the template and interpolate
 * the same values; other titles (custom offers, the gettext default, a
 * headline edited since) translate as stored.
 *
 * @param string $title    Stored offer title.
 * @param string $offer_id Accepted offer ID.
 * @return string Raw translated title; callers escape.
 */
function arraysubs_translate_retention_offer_title(string $title, string $offer_id = ''): string
{
    if ($title === '') {
        return '';
    }

    if ($offer_id === 'discount') {
        $settings_offers = arraysubs_get_setting('cancellation.retention_offers', []);
        $offer = is_array($settings_offers) && is_array($settings_offers['discount'] ?? null) ? $settings_offers['discount'] : [];
        $template = $offer['headline'] ?? '';
        if (is_string($template) && trim($template) !== '') {
            // Same values Cancellation Flow interpolates into the headline.
            $replacements = [
                '{percent}' => (string) (int) ($offer['discount_percent'] ?? 20),
                '{cycles}' => (string) (int) ($offer['discount_cycles'] ?? 2),
            ];
            if (sanitize_text_field(strtr($template, $replacements)) === $title) {
                return strtr(arraysubs_translate_saved_text($template), $replacements);
            }
        }
    }

    return arraysubs_translate_saved_text($title);
}

// =====================================================
// Cancellation Reporting Functions
// =====================================================

/**
 * Get cancellation summary for a subscription
 *
 * @param int $subscription_id Subscription ID
 * @return array|null Cancellation summary or null if not cancelled
 */
function arraysubs_get_cancellation_summary(int $subscription_id): ?array
{
    $subscription = arraysubs_get_subscription($subscription_id);
    if (!$subscription instanceof \WP_Post) {
        return null;
    }

    // Check if subscription is cancelled or waiting cancellation
    $is_cancelled = $subscription->post_status === 'arraysubs-cancelled';
    $is_waiting = arraysubs_is_waiting_cancellation($subscription_id);

    if (!$is_cancelled && !$is_waiting) {
        return null;
    }

    $summary = [
        'subscription_id' => $subscription_id,
        'is_cancelled' => $is_cancelled,
        'is_waiting' => $is_waiting,
        'cancelled_date' => get_post_meta($subscription_id, '_cancelled_date', true) ?: null,
        'scheduled_date' => arraysubs_get_scheduled_cancel_date($subscription_id),
        'cancellation_type' => arraysubs_get_cancellation_type($subscription_id),
        'cancelled_by' => arraysubs_get_cancelled_by($subscription_id),
        'reason' => arraysubs_get_cancellation_reason($subscription_id),
        'reason_details' => arraysubs_get_cancellation_reason_details($subscription_id),
        'retention_offers_shown' => arraysubs_get_retention_offers_shown($subscription_id),
        'retention_offer_accepted' => arraysubs_get_accepted_retention_offer($subscription_id),
        'subscription_age_at_cancel' => get_post_meta($subscription_id, '_subscription_age_at_cancel', true) ?: null,
        'payments_at_cancel' => get_post_meta($subscription_id, '_payments_at_cancel', true) ?: null,
    ];

    return $summary;
}

/**
 * Built-in cancellation reasons: key => [source label, label in the current locale].
 *
 * The source label is what an unedited reason stores, and therefore also the
 * saved-text dictionary key the translate icon writes for it.
 *
 * @return array<string, array{0: string, 1: string}>
 */
function arraysubs_get_builtin_cancellation_reasons(): array
{
    return [
        'too_expensive' => ['Too expensive', __('Too expensive', 'arraysubs')],
        'not_using' => ['Not using it enough', __('Not using it enough', 'arraysubs')],
        'found_alternative' => ['Found a better alternative', __('Found a better alternative', 'arraysubs')],
        'missing_features' => ['Missing features I need', __('Missing features I need', 'arraysubs')],
        'technical_issues' => ['Technical issues', __('Technical issues', 'arraysubs')],
        'temporary_pause' => ['Just need a temporary break', __('Just need a temporary break', 'arraysubs')],
        'other' => ['Other', __('Other', 'arraysubs')],
    ];
}

/**
 * Saved cancellation reasons (key => label) exactly as stored, or the built-in
 * source labels when none are saved. Never translated and never filtered.
 *
 * @return array<string, string>
 */
function arraysubs_get_saved_cancellation_reasons(): array
{
    $saved = [];
    $settings_reasons = arraysubs_get_setting('cancellation.reasons', []);

    if (is_array($settings_reasons)) {
        foreach ($settings_reasons as $reason) {
            if (is_array($reason) && ! empty($reason['key']) && ! empty($reason['label'])) {
                $saved[$reason['key']] = $reason['label'];
            }
        }
    }

    return $saved ?: array_map(static fn(array $labels): string => $labels[0], arraysubs_get_builtin_cancellation_reasons());
}

/**
 * Get all cancellation reasons (key => label).
 *
 * Reads custom reasons from settings first, falls back to hard-coded
 * defaults, then applies the `arraysubs_default_cancellation_reasons`
 * filter so third-party code can still customise the list.
 *
 * This function is the single source of truth for cancellation reasons
 * and must be used everywhere instead of calling the filter directly
 * with an empty default. Customer-facing display sites use
 * arraysubs_get_customer_cancellation_reasons() instead.
 *
 * Intentionally not module-gated: ledger reason normalization and reason
 * labels depend on the saved list while Cancellation Flow is switched off.
 *
 * @return array<string, string> Key => Label map of cancellation reasons.
 */
function arraysubs_get_cancellation_reasons(): array
{
    // Stored merchant labels stay untouched. Unchanged built-in labels follow
    // the current locale, so saving settings does not freeze their language.
    $builtin = arraysubs_get_builtin_cancellation_reasons();
    $reasons = [];
    foreach (arraysubs_get_saved_cancellation_reasons() as $key => $label) {
        $reasons[$key] = isset($builtin[$key]) && $label === $builtin[$key][0] ? $builtin[$key][1] : $label;
    }

    return apply_filters('arraysubs_default_cancellation_reasons', $reasons);
}

/**
 * Cancellation reasons (key => label) for customer-facing display: the cancel
 * modal, customer emails and the public reasons REST route.
 *
 * The display site still translates each label (arraysubs_translate_saved_text()
 * for page output and email, the REST field walk for responses). A merchant's
 * saved translation of an unchanged built-in label wins over the bundled
 * catalog, so that label keeps its source form while the saved-text provider
 * holds a translation for the current language, and falls back to the gettext
 * label otherwise. Under TranslatePress the buffer then translates the source
 * label as a regular string; the gettext label keeps its gettext handling.
 *
 * @return array<string, string> Key => Label map of cancellation reasons.
 */
function arraysubs_get_customer_cancellation_reasons(): array
{
    $builtin = arraysubs_get_builtin_cancellation_reasons();
    $saved = arraysubs_get_saved_cancellation_reasons();
    $unchanged = array_filter(
        $saved,
        static fn($label, $key): bool => isset($builtin[$key]) && $label === $builtin[$key][0],
        ARRAY_FILTER_USE_BOTH
    );
    $translated = arraysubs_cancellation_reasons_with_saved_translation($unchanged);

    $reasons = [];
    foreach ($saved as $key => $label) {
        $reasons[$key] = isset($unchanged[$key]) && ! isset($translated[$key]) ? $builtin[$key][1] : $label;
    }

    return apply_filters('arraysubs_default_cancellation_reasons', $reasons);
}

/**
 * Keys whose source label has a saved translation in the current language.
 *
 * Reads the saved-text provider's dictionary only: no rendering, machine
 * translation or new dictionary rows.
 *
 * @param array<string, string> $labels Key => source label.
 * @return array<string, true>
 */
function arraysubs_cancellation_reasons_with_saved_translation(array $labels): array
{
    $provider = $labels !== [] ? arraysubs_translation_provider() : null;
    $language = $provider ? $provider->currentLanguage() : null;
    if (! $provider || $language === null || $provider->validateLanguage($language)) {
        return [];
    }

    $segments = [];
    foreach ($labels as $key => $label) {
        $extracted = $provider->extract((string) $label, 'text');
        if (count($extracted) === 1) {
            $segments[$key] = $extracted[0];
        }
    }
    $saved = $segments !== [] ? $provider->read(array_values(array_unique($segments)), $language) : [];

    $translated = [];
    foreach ($segments as $key => $segment) {
        if (($saved[$segment] ?? '') !== '') {
            $translated[$key] = true;
        }
    }

    return $translated;
}

/**
 * Get human-readable cancellation reason label
 *
 * @param string $reason_key Reason key, or free text stored by the Developer API or a refund.
 * @return string Human-readable label
 */
function arraysubs_get_cancellation_reason_label(string $reason_key): string
{
    $reasons = arraysubs_get_cancellation_reasons();

    if (isset($reasons[$reason_key])) {
        return $reasons[$reason_key];
    }

    return arraysubs_cancellation_reason_fallback_label($reason_key);
}

/**
 * Readable label for a stored reason that is not a configured reason key.
 * Key-shaped values ('overdue_payment') become 'Overdue payment'; free text
 * ('Full refund processed', Developer API reasons) is returned unchanged.
 *
 * @param string $reason Stored reason.
 * @return string
 */
function arraysubs_cancellation_reason_fallback_label(string $reason): string
{
    return sanitize_key($reason) === $reason
        ? ucfirst(str_replace(['_', '-'], ' ', $reason))
        : $reason;
}

/**
 * Customer-facing label for one reason key; see arraysubs_get_customer_cancellation_reasons().
 * Display sites translate the result with arraysubs_translate_saved_text().
 *
 * @param string $reason_key Reason key, or free text stored by the Developer API or a refund.
 * @return string Label to translate and display.
 */
function arraysubs_get_customer_cancellation_reason_label(string $reason_key): string
{
    $reasons = arraysubs_get_customer_cancellation_reasons();

    if (isset($reasons[$reason_key])) {
        return (string) $reasons[$reason_key];
    }

    return arraysubs_cancellation_reason_fallback_label($reason_key);
}

/**
 * Check if subscription switch options exist
 *
 * Helper function used by retention offers.
 *
 * @param int    $subscription_id Subscription ID
 * @param string $type            'upgrade', 'downgrade', or 'crossgrade'
 * @return array Array of switch options
 */
function arraysubs_get_subscription_switch_options(int $subscription_id, string $type = 'downgrade'): array
{
    // Use PlanSwitching feature if available
    if (class_exists('\ArraySubs\Features\PlanSwitching\Services\SwitchManager')) {
        try {
            return \ArraySubs\Features\PlanSwitching\Services\SwitchManager::getSwitchOptions($subscription_id, $type);
        } catch (\Exception $e) {
            return [];
        }
    }

    return [];
}
