<?php

/**
 * Read-only feature quotas and serialized, idempotent usage mutations.
 *
 * @package ArraySubs
 */

use ArraySubs\Supports\ActionScheduler;

defined('ABSPATH') || exit;

/** Exact names have separate counters, including case and punctuation. */
function arraysubs_get_feature_usage_meta_key(string $feature_key): string
{
    return '_feature_usage_' . hash('sha256', $feature_key);
}

/**
 * Resolve a feature's current period without saving a rollover.
 *
 * @return array
 */
function arraysubs_get_feature_usage_period(int $subscription_id, string $period): array
{
    if (in_array($period, ['day', 'week', 'month', 'year'], true)) {
        return arraysubs_get_calendar_period_bounds($period);
    }

    if ('billing_cycle' === $period) {
        $order_id = absint(get_post_meta($subscription_id, '_current_cycle_order_id', true));
        $order = $order_id ? wc_get_order($order_id) : false;
        $paid_at = $order ? ($order->get_date_paid() ?: $order->get_date_created()) : null;
        $start = $paid_at ? $paid_at->getTimestamp() : arraysubs_get_datetime_timestamp_from_string(
            (string) get_post_meta($subscription_id, '_start_date', true),
            new \DateTimeZone('UTC')
        );

        return [
            'period_key'   => 'cycle:' . $order_id,
            'period_start' => $start,
            'resets_at'    => arraysubs_get_datetime_timestamp_from_string(
                (string) get_post_meta($subscription_id, '_next_payment_date', true),
                new \DateTimeZone('UTC')
            ),
        ];
    }

    return ['period_key' => 'none', 'period_start' => null, 'resets_at' => null];
}

/**
 * Read a numeric feature's current allowance. This function never writes.
 * Unlimited limits and remaining amounts are null.
 *
 * @return array
 */
function arraysubs_get_feature_usage(int $subscription_id, string $feature_key): array
{
    $subscription = arraysubs_get_subscription($subscription_id);
    $product_id = (int) get_post_meta($subscription_id, '_variation_id', true)
        ?: (int) get_post_meta($subscription_id, '_product_id', true);
    $feature = $subscription instanceof \WP_Post ? arraysubs_get_product_feature($product_id, $feature_key) : null;
    $defined = is_array($feature) && 'number' === ($feature['type'] ?? 'text');
    $period = $defined && isset(arraysubs_get_feature_reset_periods()[$feature['reset_period'] ?? 'none'])
        ? ($feature['reset_period'] ?? 'none') : 'none';
    $bounds = arraysubs_get_feature_usage_period($subscription_id, $period);
    $record = get_post_meta($subscription_id, arraysubs_get_feature_usage_meta_key($feature_key), true);
    $record = is_array($record) ? $record : [];
    $same_period = ($record['period_key'] ?? '') === $bounds['period_key'];
    $used = $defined && $same_period ? max(0.0, (float) ($record['used'] ?? 0)) : 0.0;
    $is_unlimited = $defined && 0 === strcasecmp((string) ($feature['value'] ?? ''), 'unlimited');
    $limit = $is_unlimited ? null : ($defined ? max(0.0, (float) ($feature['value'] ?? 0)) : 0.0);

    return array_merge($bounds, [
        'defined'      => $defined,
        'reset_period' => $period,
        'used'         => $used,
        'limit'        => $limit,
        'remaining'    => $is_unlimited ? null : max(0.0, $limit - $used),
        'percentage'   => $is_unlimited || $limit <= 0 ? 0 : round(min(100, $used / $limit * 100), 1),
        'is_unlimited' => $is_unlimited,
        'is_exhausted' => $defined && !$is_unlimited && $used >= $limit,
        'last_reset'   => $same_period ? (int) ($record['last_reset'] ?? 0) : (int) ($bounds['period_start'] ?? 0),
        'updated_at'   => (int) ($record['updated_at'] ?? 0),
    ]);
}

/**
 * Read usage using the same mode as the feature allowance.
 * In per_subscription mode an optional ID selects one owned subscription;
 * without an ID only per_subscription contains spendable balances.
 *
 * @return array
 */
function arraysubs_get_customer_feature_usage(
    int $customer_id,
    string $feature_key,
    string $aggregation_mode = 'combine',
    int $subscription_id = 0
): array {
    $mode = arraysubs_sanitize_feature_manager_aggregation_mode($aggregation_mode);
    $subscriptions = arraysubs_get_customer_subscriptions($customer_id, arraysubs_get_member_access_subscription_statuses('view'));
    $per_subscription = [];
    foreach ($subscriptions as $subscription) {
        $id = arraysubs_get_normalized_subscription_id($subscription);
        if ($id <= 0 || ('per_subscription' === $mode && $subscription_id && $id !== $subscription_id)) {
            continue;
        }
        $usage = arraysubs_get_feature_usage($id, $feature_key);
        if ($usage['defined']) {
            $per_subscription[$id] = $usage;
        }
    }
    ksort($per_subscription, SORT_NUMERIC);

    $result = [
        'defined'                => !empty($per_subscription),
        'mode'                   => $mode,
        'used'                   => 0.0,
        'limit'                  => 0.0,
        'remaining'              => 0.0,
        'percentage'             => 0,
        'is_unlimited'           => false,
        'is_exhausted'           => false,
        'resets_at'              => null,
        'source_subscription_id' => null,
        'per_subscription'       => $per_subscription,
    ];

    if ('per_subscription' === $mode) {
        if ($subscription_id && isset($per_subscription[$subscription_id])) {
            return array_merge($result, $per_subscription[$subscription_id], ['source_subscription_id' => $subscription_id]);
        }
        return $result;
    }

    foreach ($per_subscription as $id => $usage) {
        if ('max' === $mode) {
            if (null === $result['source_subscription_id'] || (!$result['is_unlimited'] && ($usage['is_unlimited'] || $usage['limit'] > $result['limit']))) {
                $result = array_merge($result, $usage, ['source_subscription_id' => $id]);
            }
            continue;
        }
        $result['used'] += $usage['used'];
        $result['limit'] += $usage['limit'] ?? 0;
        $result['is_unlimited'] = $result['is_unlimited'] || $usage['is_unlimited'];
        if (null !== $usage['resets_at'] && (null === $result['resets_at'] || $usage['resets_at'] < $result['resets_at'])) {
            $result['resets_at'] = $usage['resets_at'];
        }
    }

    $result['limit'] = $result['is_unlimited'] ? null : $result['limit'];
    $result['remaining'] = $result['is_unlimited'] ? null : max(0.0, $result['limit'] - $result['used']);
    $result['percentage'] = $result['is_unlimited'] || $result['limit'] <= 0 ? 0 : round(min(100, $result['used'] / $result['limit'] * 100), 1);
    $result['is_exhausted'] = $result['defined'] && !$result['is_unlimited'] && $result['used'] >= $result['limit'];
    return $result;
}

/** Acquire multiple quota locks in ID order, releasing all on contention. */
function arraysubs_acquire_feature_usage_locks(array $subscription_ids, string $feature_key)
{
    $ids = array_values(array_unique(array_map('absint', $subscription_ids)));
    sort($ids, SORT_NUMERIC);
    $key = arraysubs_get_feature_usage_meta_key($feature_key);
    for ($attempt = 0; $attempt < 4; ++$attempt) {
        $locked = [];
        foreach ($ids as $id) {
            if (!ActionScheduler::acquireLock(ActionScheduler::HOOK_FEATURE_USAGE_MUTATION, [$id, $key], 30)) {
                break;
            }
            $locked[] = $id;
        }
        if (count($locked) === count($ids)) {
            return true;
        }
        arraysubs_release_feature_usage_locks($locked, $feature_key);
        if ($attempt < 3) {
            usleep(random_int(150000, 250000) * ($attempt + 1));
        }
    }
    return new \WP_Error('feature_usage_busy', __('Feature usage is being updated. Please try again.', 'arraysubs'));
}

/** Release quota locks; no subscription mutation lock is ever acquired here. */
function arraysubs_release_feature_usage_locks(array $subscription_ids, string $feature_key): void
{
    $key = arraysubs_get_feature_usage_meta_key($feature_key);
    foreach (array_reverse($subscription_ids) as $id) {
        ActionScheduler::releaseLock(ActionScheduler::HOOK_FEATURE_USAGE_MUTATION, [(int) $id, $key]);
    }
}

/** Validate and hash the bounded idempotency key. */
function arraysubs_feature_usage_operation_key(array $args)
{
    $id = $args['operation_id'] ?? '';
    if (!is_scalar($id) || strlen((string) $id) > 128) {
        return new \WP_Error('invalid_feature_usage_operation', __('The operation ID must be a string of at most 128 bytes.', 'arraysubs'));
    }
    return '' === (string) $id ? '' : hash('sha256', (string) $id);
}

/** Compare floats within machine precision, without allowing a fixed overage. */
function arraysubs_feature_usage_fits(float $used, float $limit): bool
{
    return $used <= $limit || ($used - $limit) <= PHP_FLOAT_EPSILON * max(abs($used), abs($limit)) * 4;
}

/** Build a current-period record while retaining recent operation IDs. */
function arraysubs_prepare_feature_usage_record(array $usage, array $record, float $used, string $operation_key, bool $reset = false): array
{
    $ops = isset($record['ops']) && is_array($record['ops']) ? $record['ops'] : [];
    if ('' !== $operation_key) {
        $ops[] = $operation_key;
    }
    return [
        'used'       => max(0.0, $used),
        'period_key' => $usage['period_key'],
        'last_reset' => $reset ? time() : ($usage['last_reset'] ?: ($usage['period_start'] ?? time())),
        'updated_at' => time(),
        'ops'        => array_slice(array_values(array_unique($ops)), -100),
    ];
}

/** Persist under the caller's lock and distinguish an unchanged row from failure. */
function arraysubs_save_feature_usage_record(int $subscription_id, string $feature_key, array $record)
{
    $meta_key = arraysubs_get_feature_usage_meta_key($feature_key);
    if (!ActionScheduler::ownsLock(ActionScheduler::HOOK_FEATURE_USAGE_MUTATION, [$subscription_id, $meta_key], 30)) {
        return new \WP_Error('feature_usage_busy', __('Feature usage is being updated. Please try again.', 'arraysubs'));
    }
    $saved = update_post_meta($subscription_id, $meta_key, $record);
    if (false === $saved && get_post_meta($subscription_id, $meta_key, true) !== $record) {
        return new \WP_Error('feature_usage_save_failed', __('Feature usage could not be saved.', 'arraysubs'));
    }
    return true;
}

/** Project the exact committed record using the allowance resolved under lock. */
function arraysubs_feature_usage_committed_snapshot(array $usage, array $record): array
{
    $used = max(0.0, (float) $record['used']);
    return array_merge($usage, [
        'period_key' => $record['period_key'],
        'used' => $used,
        'remaining' => $usage['is_unlimited'] ? null : max(0.0, $usage['limit'] - $used),
        'percentage' => $usage['is_unlimited'] || $usage['limit'] <= 0 ? 0 : round(min(100, $used / $usage['limit'] * 100), 1),
        'is_exhausted' => $usage['defined'] && !$usage['is_unlimited'] && $used >= $usage['limit'],
        'last_reset' => (int) $record['last_reset'],
        'updated_at' => (int) $record['updated_at'],
    ]);
}

/** A lazy rollover is observed only by a successful, non-no-op usage mutation. */
function arraysubs_feature_usage_previous_period(array $record, array $previous, array $current, string $operation): array
{
    $key = $record['period_key'] ?? '';
    if ('reset' === $operation || !is_string($key) || '' === $key || 'none' === $current['period_key']
        || $key === $current['period_key'] || $previous['used'] === $current['used']) {
        return [];
    }
    return [
        'period_key' => $key,
        'used' => max(0.0, (float) ($record['used'] ?? 0)),
        'last_reset' => (int) ($record['last_reset'] ?? 0),
        'updated_at' => (int) ($record['updated_at'] ?? 0),
    ];
}

/** Do not turn a committed quota mutation into a failure because a listener failed. */
function arraysubs_log_feature_usage_notification_failure(string $hook, \Throwable $error): void
{
    try {
        if (function_exists('wc_get_logger')) {
            wc_get_logger()->error('Feature usage notification failed.', [
                'source' => 'arraysubs-feature-usage', 'hook' => $hook, 'exception' => get_class($error),
            ]);
        }
    } catch (\Throwable $logging_error) {
        // Logging is optional and cannot change the committed mutation result.
    }
}

/**
 * Notify after releasing every quota lock; current is the immutable saved state.
 *
 * The period-reset hook is lazy: reads and elapsed time alone never emit it.
 * Its arguments are (WP_Post, feature key, committed current usage, previous
 * period {period_key, used, last_reset, updated_at}, context). Context includes
 * operation, reset_reason=period_rollover, previous_period_key/current_period_key,
 * reason, operation_id and actor_id. Manual resets use the existing changed hook.
 */
function arraysubs_notify_feature_usage_changed(
    int $subscription_id,
    string $feature_key,
    array $previous,
    string $operation,
    array $args = [],
    ?array $current = null,
    array $previous_period = []
): void {
    try {
        $subscription = arraysubs_get_subscription($subscription_id);
        if (!$subscription instanceof \WP_Post) {
            return;
        }
        $usage = $current ?? arraysubs_get_feature_usage($subscription_id, $feature_key);
        $context = [
            'reason' => is_scalar($args['reason'] ?? null) ? sanitize_text_field((string) $args['reason']) : '',
            'operation_id' => is_scalar($args['operation_id'] ?? null) ? (string) $args['operation_id'] : '',
            'actor_id' => get_current_user_id(),
        ];
        if ($previous_period) {
            $context += [
                'operation' => $operation, 'reset_reason' => 'period_rollover',
                'previous_period_key' => $previous_period['period_key'], 'current_period_key' => $usage['period_key'],
            ];
        }
        $notifications = [
            ['arraysubs_feature_usage_changed', [$subscription, $feature_key, $usage, $previous, $operation, $context]],
        ];
        if ($previous_period) {
            $notifications[] = ['arraysubs_feature_usage_period_reset', [$subscription, $feature_key, $usage, $previous_period, $context]];
        }
        foreach ($notifications as [$hook, $parameters]) {
            try {
                do_action($hook, ...$parameters);
            } catch (\Throwable $error) {
                arraysubs_log_feature_usage_notification_failure($hook, $error);
            }
        }
        if (in_array($operation, ['set', 'reset'], true) && current_user_can('manage_woocommerce')) {
            arraysubs_add_subscription_note($subscription_id, sprintf(
                /* translators: 1: feature name, 2: new usage amount. */
                __('Feature usage updated: %1$s — %2$s used.', 'arraysubs'),
                $feature_key,
                (string) $usage['used']
            ) . ('' !== $context['reason'] ? ' ' . $context['reason'] : ''), 'private', get_current_user_id());
        }
    } catch (\Throwable $error) {
        arraysubs_log_feature_usage_notification_failure('arraysubs_feature_usage_changed', $error);
    }
}

/**
 * One mutation path for set, increment, reset and consume.
 * allow_overage is honored only for an authenticated shop administrator.
 *
 * @return array|\WP_Error
 */
function arraysubs_mutate_feature_usage(int $subscription_id, string $feature_key, string $operation, float $amount, array $args = [])
{
    if (!is_finite($amount) || !in_array($operation, ['set', 'increment', 'reset', 'consume'], true) || ('consume' === $operation && $amount <= 0)) {
        return new \WP_Error('invalid_feature_usage_amount', __('Enter a valid usage amount.', 'arraysubs'));
    }
    $operation_key = arraysubs_feature_usage_operation_key($args);
    if (is_wp_error($operation_key)) {
        return $operation_key;
    }
    $locked = arraysubs_acquire_feature_usage_locks([$subscription_id], $feature_key);
    if (is_wp_error($locked)) {
        return $locked;
    }
    $changed = false;
    try {
        wp_cache_delete($subscription_id, 'post_meta');
        $previous = arraysubs_get_feature_usage($subscription_id, $feature_key);
        if (!$previous['defined']) {
            return new \WP_Error('feature_not_defined', __('This subscription does not have that numeric feature.', 'arraysubs'));
        }
        $record = get_post_meta($subscription_id, arraysubs_get_feature_usage_meta_key($feature_key), true);
        $record = is_array($record) ? $record : [];
        if ('' !== $operation_key && in_array($operation_key, (array) ($record['ops'] ?? []), true)) {
            return $previous;
        }
        $used = 'reset' === $operation ? 0 : ('set' === $operation ? $amount : $previous['used'] + $amount);
        $used = max(0.0, $used);
        if (!is_finite($used)) {
            return new \WP_Error('invalid_feature_usage_amount', __('Enter a valid usage amount.', 'arraysubs'));
        }
        $allow_overage = !empty($args['allow_overage']) && current_user_can('manage_woocommerce');
        if ($used > $previous['used'] && !$previous['is_unlimited'] && !arraysubs_feature_usage_fits($used, $previous['limit']) && !$allow_overage) {
            return new \WP_Error('feature_usage_limit_exceeded', __('This feature allowance has been exhausted.', 'arraysubs'));
        }
        if (!$allow_overage && !$previous['is_unlimited'] && $used > $previous['limit'] && $used > $previous['used']) {
            $used = $previous['limit'];
        }
        if ($amount > 0 && in_array($operation, ['increment', 'consume'], true) && $used <= $previous['used']) {
            return new \WP_Error('invalid_feature_usage_amount', __('The usage amount is too small to record.', 'arraysubs'));
        }
        $next = arraysubs_prepare_feature_usage_record($previous, $record, $used, $operation_key, 'reset' === $operation);
        $saved = arraysubs_save_feature_usage_record($subscription_id, $feature_key, $next);
        if (is_wp_error($saved)) {
            return $saved;
        }
        $current = arraysubs_feature_usage_committed_snapshot($previous, $next);
        $previous_period = arraysubs_feature_usage_previous_period($record, $previous, $current, $operation);
        $changed = true;
    } finally {
        arraysubs_release_feature_usage_locks([$subscription_id], $feature_key);
    }
    if ($changed) {
        arraysubs_notify_feature_usage_changed($subscription_id, $feature_key, $previous, $operation, $args, $current, $previous_period);
    }
    return $current;
}

/** @return array|\WP_Error Updated usage, or a validation, limit or busy error. */
function arraysubs_update_feature_usage(int $subscription_id, string $feature_key, float $used, array $args = [])
{
    return arraysubs_mutate_feature_usage($subscription_id, $feature_key, 'set', $used, $args);
}

/** @return array|\WP_Error Updated usage, or a validation, limit or busy error. */
function arraysubs_increment_feature_usage(int $subscription_id, string $feature_key, float $increment = 1, array $args = [])
{
    return arraysubs_mutate_feature_usage($subscription_id, $feature_key, 'increment', $increment, $args);
}

/** @return array|\WP_Error Updated usage, or a validation, limit or busy error. */
function arraysubs_reset_feature_usage(int $subscription_id, string $feature_key, array $args = [])
{
    return arraysubs_mutate_feature_usage($subscription_id, $feature_key, 'reset', 0, $args);
}

/** Atomically reserve quota; checking and then incrementing is not safe. */
function arraysubs_consume_feature_usage(int $subscription_id, string $feature_key, float $amount = 1, array $args = [])
{
    return arraysubs_mutate_feature_usage($subscription_id, $feature_key, 'consume', $amount, $args);
}

/** A read-only advisory check. Use consume to reserve quota. */
function arraysubs_is_feature_usage_allowed(int $subscription_id, string $feature_key, float $additional = 0): bool
{
    $usage = arraysubs_get_feature_usage($subscription_id, $feature_key);
    return is_finite($additional) && $additional >= 0 && $usage['defined']
        && ($usage['is_unlimited'] || arraysubs_feature_usage_fits($usage['used'] + $additional, $usage['limit']));
}

/** A read-only advisory check using the requested aggregation mode. */
function arraysubs_is_customer_feature_usage_allowed(int $customer_id, string $feature_key, float $additional = 0, string $aggregation_mode = 'combine', int $subscription_id = 0): bool
{
    $usage = arraysubs_get_customer_feature_usage($customer_id, $feature_key, $aggregation_mode, $subscription_id);
    if ('per_subscription' === $usage['mode'] && !$subscription_id) {
        return false;
    }
    return is_finite($additional) && $additional >= 0 && $usage['defined']
        && ($usage['is_unlimited'] || arraysubs_feature_usage_fits($usage['used'] + $additional, $usage['limit']));
}

/** Get all numeric feature usages for the subscription's effective product. */
function arraysubs_get_all_feature_usages(int $subscription_id): array
{
    $product_id = (int) get_post_meta($subscription_id, '_variation_id', true)
        ?: (int) get_post_meta($subscription_id, '_product_id', true);
    $usages = [];
    foreach (arraysubs_get_product_features($product_id) as $feature) {
        if ('' !== ($feature['name'] ?? '') && 'number' === ($feature['type'] ?? 'text')) {
            $usages[$feature['name']] = arraysubs_get_feature_usage($subscription_id, $feature['name']);
        }
    }
    return $usages;
}

/**
 * Spend customer quota fully or leave every subscription unchanged.
 *
 * Args: aggregation_mode (defaults to the setting), subscription_id (required
 * for per_subscription), operation_id (optional idempotency key).
 * Locks follow ID order; spending follows the earliest reset, then lowest ID.
 *
 * @return array|\WP_Error Updated customer usage.
 */
function arraysubs_consume_customer_feature_usage(int $customer_id, string $feature_key, float $amount = 1, array $args = [])
{
    global $wpdb;

    if (!is_finite($amount) || $amount <= 0) {
        return new \WP_Error('invalid_feature_usage_amount', __('Enter a positive usage amount.', 'arraysubs'));
    }
    $mode = arraysubs_sanitize_feature_manager_aggregation_mode($args['aggregation_mode'] ?? arraysubs_get_feature_manager_aggregation_mode());
    $subscription_id = absint($args['subscription_id'] ?? 0);
    if ('per_subscription' === $mode && !$subscription_id) {
        return new \WP_Error('feature_usage_subscription_required', __('Choose a subscription to use this feature.', 'arraysubs'));
    }
    $operation_key = arraysubs_feature_usage_operation_key($args);
    if (is_wp_error($operation_key)) {
        return $operation_key;
    }
    $current = arraysubs_get_customer_feature_usage($customer_id, $feature_key, $mode, $subscription_id);
    $ids = array_keys($current['per_subscription']);
    if (!$ids) {
        return new \WP_Error('feature_not_defined', __('The customer does not have that numeric feature.', 'arraysubs'));
    }
    $locked = arraysubs_acquire_feature_usage_locks($ids, $feature_key);
    if (is_wp_error($locked)) {
        return $locked;
    }
    $changes = [];
    $transaction = false;
    try {
        foreach ($ids as $id) {
            wp_cache_delete($id, 'post_meta');
        }
        $current = arraysubs_get_customer_feature_usage($customer_id, $feature_key, $mode, $subscription_id);
        $usages = array_intersect_key($current['per_subscription'], array_flip($ids));
        $records = [];
        // Check every locked holding before choosing a winner. An idempotent
        // replay remains harmless even when a different plan is now highest.
        foreach ($usages as $id => $usage) {
            $record = get_post_meta($id, arraysubs_get_feature_usage_meta_key($feature_key), true);
            $records[$id] = is_array($record) ? $record : [];
            if ('' !== $operation_key && in_array($operation_key, (array) ($records[$id]['ops'] ?? []), true)) {
                return $current;
            }
        }
        if (!$current['is_unlimited'] && !arraysubs_feature_usage_fits($amount, $current['remaining'])) {
            return new \WP_Error('feature_usage_limit_exceeded', __('This feature allowance has been exhausted.', 'arraysubs'));
        }
        if ('max' === $mode) {
            $winner = $current['source_subscription_id'];
            $usages = isset($usages[$winner]) ? [$winner => $usages[$winner]] : [];
        }
        uksort($usages, static function ($left, $right) use ($usages) {
            $left_reset = $usages[$left]['resets_at'] ?? PHP_INT_MAX;
            $right_reset = $usages[$right]['resets_at'] ?? PHP_INT_MAX;
            return ($left_reset <=> $right_reset) ?: ($left <=> $right);
        });
        $remaining = $current['is_unlimited'] ? $amount : min($amount, $current['remaining']);
        foreach ($usages as $id => $usage) {
            $spend = $usage['is_unlimited'] ? $remaining : min($remaining, $usage['remaining']);
            if ($spend > 0) {
                if ($usage['used'] + $spend <= $usage['used']) {
                    return new \WP_Error('invalid_feature_usage_amount', __('The usage amount is too small to record.', 'arraysubs'));
                }
                $changes[$id] = [
                    'previous' => $usage,
                    'record'   => arraysubs_prepare_feature_usage_record($usage, $records[$id], $usage['used'] + $spend, $operation_key),
                ];
                $changes[$id]['current'] = arraysubs_feature_usage_committed_snapshot($usage, $changes[$id]['record']);
                $changes[$id]['previous_period'] = arraysubs_feature_usage_previous_period($records[$id], $usage, $changes[$id]['current'], 'consume');
                $remaining = max(0.0, $remaining - $spend);
            }
            if ($remaining <= 0) {
                break;
            }
        }
        if ($remaining > 0 || !$changes) {
            return new \WP_Error('feature_usage_limit_exceeded', __('This feature allowance has been exhausted.', 'arraysubs'));
        }
        if (false === $wpdb->query('START TRANSACTION')) {
            return new \WP_Error('feature_usage_save_failed', __('Feature usage could not be saved.', 'arraysubs'));
        }
        $transaction = true;
        foreach ($changes as $id => $change) {
            $saved = arraysubs_save_feature_usage_record($id, $feature_key, $change['record']);
            if (is_wp_error($saved)) {
                return $saved;
            }
        }
        if (false === $wpdb->query('COMMIT')) {
            return new \WP_Error('feature_usage_save_failed', __('Feature usage could not be saved.', 'arraysubs'));
        }
        $transaction = false;
        $committed_usage = arraysubs_get_customer_feature_usage($customer_id, $feature_key, $mode, $subscription_id);
    } finally {
        if ($transaction) {
            $wpdb->query('ROLLBACK');
        }
        foreach ($ids as $id) {
            wp_cache_delete($id, 'post_meta');
        }
        arraysubs_release_feature_usage_locks($ids, $feature_key);
    }
    foreach ($changes as $id => $change) {
        arraysubs_notify_feature_usage_changed($id, $feature_key, $change['previous'], 'consume', $args, $change['current'], $change['previous_period']);
    }
    return $committed_usage;
}
