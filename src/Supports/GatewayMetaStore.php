<?php

/**
 * Gateway Meta Store
 *
 * Serializes subscription gateway-context mutations and guarantees that every
 * managed key has at most one postmeta row.
 *
 * @package ArraySubs\Supports
 */

namespace ArraySubs\Supports;

defined('ABSPATH') || exit;

/**
 * Race-safe persistence for canonical subscription gateway metadata.
 */
final class GatewayMetaStore
{
    /**
     * Default advisory-lock wait.
     *
     * @var int
     */
    private const DEFAULT_LOCK_WAIT_SECONDS = 10;

    /**
     * Hard upper bound for advisory-lock waits.
     *
     * @var int
     */
    private const MAX_LOCK_WAIT_SECONDS = 30;

    /**
     * Canonical gateway context and provider-binding keys.
     *
     * This must remain an exact allowlist. Gateway persistence must never be
     * usable as a general-purpose postmeta writer.
     *
     * @var string[]
     */
    private const ALLOWED_KEYS = [
        '_payment_method',
        '_payment_method_title',
        '_payment_token_id',
        '_payment_method_token',
        '_payment_gateway',
        '_gateway_customer_id',
        '_gateway_payment_method_id',
        '_gateway_session_id',
        '_gateway_status',
        '_gateway_mandate_id',
        '_gateway_paypal_subscription_id',
        '_gateway_paypal_plan_id',
        '_gateway_paddle_subscription_id',
        '_gateway_paddle_price_id',
        '_gateway_paddle_payment_method_event_timestamp',
        '_gateway_paddle_last_transaction_event_timestamp',
        '_gateway_remote_subscription_id',
        '_gateway_environment',
        '_gateway_host_plugin',
        '_payment_method_brand',
        '_payment_method_last4',
        '_payment_method_expiry_month',
        '_payment_method_expiry_year',
        '_payment_method_type',
        '_payment_method_wallet',
        '_payment_method_updated_at',
        '_payment_method_source',
        '_last_gateway_transaction_id',
        '_cancellation_source',
        '_refund_source',
    ];

    /**
     * Gateway and provider values removed when automatic billing is detached.
     *
     * `_payment_method` and `_payment_method_title` are gateway routing state,
     * not display-only history. They must be removed so resolver fallback and
     * renewal-order creation cannot silently restore or reuse a detached
     * automatic gateway. `_gateway_status` is excluded because callers set it
     * to `detached` in the same serialized mutation.
     *
     * @var string[]
     */
    private const DETACH_KEYS = [
        '_payment_method',
        '_payment_method_title',
        '_payment_token_id',
        '_payment_method_token',
        '_payment_gateway',
        '_gateway_customer_id',
        '_gateway_payment_method_id',
        '_gateway_session_id',
        '_gateway_mandate_id',
        '_gateway_paypal_subscription_id',
        '_gateway_paypal_plan_id',
        '_gateway_paddle_subscription_id',
        '_gateway_paddle_price_id',
        '_gateway_paddle_payment_method_event_timestamp',
        '_gateway_paddle_last_transaction_event_timestamp',
        '_gateway_remote_subscription_id',
        '_gateway_environment',
        '_gateway_host_plugin',
        '_payment_method_brand',
        '_payment_method_last4',
        '_payment_method_expiry_month',
        '_payment_method_expiry_year',
        '_payment_method_type',
        '_payment_method_wallet',
        '_payment_method_updated_at',
        '_payment_method_source',
        '_last_gateway_transaction_id',
        '_cancellation_source',
        '_refund_source',
    ];

    /**
     * Values that unsolicited provider callbacks may never restore after a
     * verified detach. Accounting-only evidence may still be recorded.
     *
     * @var string[]
     */
    private const DETACHED_PROTECTED_SET_KEYS = [
        '_payment_method',
        '_payment_method_title',
        '_payment_token_id',
        '_payment_method_token',
        '_payment_gateway',
        '_gateway_customer_id',
        '_gateway_payment_method_id',
        '_gateway_session_id',
        '_gateway_status',
        '_gateway_mandate_id',
        '_gateway_paypal_subscription_id',
        '_gateway_paypal_plan_id',
        '_gateway_paddle_subscription_id',
        '_gateway_paddle_price_id',
        '_gateway_paddle_payment_method_event_timestamp',
        '_gateway_remote_subscription_id',
        '_gateway_environment',
        '_gateway_host_plugin',
        '_payment_method_brand',
        '_payment_method_last4',
        '_payment_method_expiry_month',
        '_payment_method_expiry_year',
        '_payment_method_type',
        '_payment_method_wallet',
        '_payment_method_updated_at',
        '_payment_method_source',
        '_cancellation_source',
    ];

    /**
     * Request-local advisory-lock depth keyed by the generated lock name.
     *
     * MySQL named locks are connection scoped. Tracking depth here lets a meta
     * hook safely call this service again without releasing the outer call's
     * lock or waiting on itself.
     *
     * @var array<string, int>
     */
    private static array $lockDepth = [];

    /**
     * Locks whose normal release did not report success.
     *
     * @var array<string, bool>
     */
    private static array $lockReleasePending = [];

    /**
     * Whether the shutdown lock-release fallback has been registered.
     *
     * @var bool
     */
    private static bool $shutdownRegistered = false;

    /**
     * Check whether a subscription has an explicit gateway-detach tombstone.
     *
     * Automatic capture, webhook, and retry paths must treat this as final.
     * Only a separate user-authorized reattachment flow may clear it before
     * writing new gateway credentials.
     *
     * @param int $subscription_id Subscription post ID.
     * @return bool
     */
    public static function isDetached(int $subscription_id): bool
    {
        return $subscription_id > 0
            && 'detached' === (string) get_post_meta($subscription_id, '_gateway_status', true);
    }

    /**
     * Verify that the tombstone and every detached routing/provider key agree.
     *
     * @param int $subscription_id Subscription post ID.
     * @return bool
     */
    public static function isFullyDetached(int $subscription_id): bool
    {
        if (!self::isDetached($subscription_id)) {
            return false;
        }

        foreach (self::DETACH_KEYS as $key) {
            if (metadata_exists('post', $subscription_id, $key)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Check whether a failed mutation was rejected by the detach tombstone.
     *
     * @param mixed $result Mutation result.
     * @return bool
     */
    public static function isDetachedError($result): bool
    {
        return is_wp_error($result)
            && in_array('arraysubs_gateway_meta_detached', $result->get_error_codes(), true);
    }

    /**
     * Determine whether a key belongs to this store.
     *
     * @param string $key Meta key.
     * @return bool
     */
    public static function isManagedKey(string $key): bool
    {
        return in_array($key, self::ALLOWED_KEYS, true);
    }

    /**
     * Get the exact set of metadata keys owned by this store.
     *
     * @return string[]
     */
    public static function managedKeys(): array
    {
        return self::ALLOWED_KEYS;
    }

    /**
     * Capture one coherent generation of every managed gateway-meta key.
     *
     * Presence and row count are part of the snapshot so an absent key cannot
     * be confused with a present empty value, and a concurrent duplicate-row
     * insertion cannot pass a later compare-and-swap check.
     *
     * @param int $subscription_id Subscription post ID.
     * @return array<string, array{exists: bool, rows: int, value: string}>|\WP_Error
     */
    public static function captureContext(int $subscription_id)
    {
        $valid = self::validateMutation($subscription_id, [], []);

        if (is_wp_error($valid)) {
            return $valid;
        }

        $context = null;
        $result  = self::withLock(
            $subscription_id,
            static function () use ($subscription_id, &$context) {
                $context = self::captureContextUnderLock($subscription_id);

                return is_wp_error($context) ? $context : true;
            }
        );

        return is_wp_error($result) ? $result : $context;
    }

    /**
     * Apply a mutation only when all managed keys still match one exact
     * generation, and return the committed generation captured before the
     * metadata lock is released.
     *
     * This is intentionally a strict compare-and-swap primitive for lifecycle
     * coordinators. It uses the same validation, tombstone protection, hooks,
     * sanitization, duplicate repair, and post-write verification as mutate().
     *
     * @param int                                                       $subscription_id Subscription post ID.
     * @param array<string, array{exists: bool, rows: int, value: string}> $expected_context Exact context returned by captureContext().
     * @param array<string, mixed>                                      $set             Values to persist by meta key.
     * @param string[]                                                  $delete          Meta keys to delete.
     * @return array<string, array{exists: bool, rows: int, value: string}>|\WP_Error
     */
    public static function compareAndMutate(
        int $subscription_id,
        array $expected_context,
        array $set = [],
        array $delete = []
    ) {
        $valid = self::validateMutation($subscription_id, $set, $delete);

        if (is_wp_error($valid)) {
            return $valid;
        }

        $expected_context = self::normalizeContext($expected_context);

        if (is_wp_error($expected_context)) {
            return $expected_context;
        }

        $delete            = array_values(array_unique($delete));
        $committed_context = null;
        $result             = self::withLock(
            $subscription_id,
            static function () use (
                $subscription_id,
                $expected_context,
                $set,
                $delete,
                &$committed_context
            ) {
                $current_context = self::captureContextUnderLock($subscription_id);

                if (is_wp_error($current_context)) {
                    return $current_context;
                }

                if ($expected_context !== $current_context) {
                    return self::error(
                        'arraysubs_gateway_meta_context_changed',
                        __('Automatic payment context changed before the requested update.', 'arraysubs'),
                        409
                    );
                }

                $mutated = self::applyMutationUnderLock($subscription_id, $set, $delete);

                if (is_wp_error($mutated)) {
                    return $mutated;
                }

                $committed_context = self::captureContextUnderLock($subscription_id);

                return is_wp_error($committed_context) ? $committed_context : true;
            }
        );

        return is_wp_error($result) ? $result : $committed_context;
    }

    /**
     * Get the exact managed keys cleared by a gateway detach operation.
     *
     * @return string[]
     */
    public static function detachKeys(): array
    {
        return self::DETACH_KEYS;
    }

    /**
     * Get every value whose exact generation authorizes a detach.
     *
     * `_gateway_status` is included even though it becomes the tombstone and
     * is therefore not among the cleared keys. This prevents a same-gateway
     * reauthorization from replacing credentials while an older provider
     * cancellation is in flight and then having those fresh credentials
     * deleted by the stale operation.
     *
     * @return string[]
     */
    public static function detachContextKeys(): array
    {
        return array_values(array_unique(array_merge(self::DETACH_KEYS, ['_gateway_status'])));
    }

    /**
     * Capture the complete non-secret context used to authorize a later detach.
     *
     * @param int $subscription_id Subscription post ID.
     * @return array<string, string>
     */
    public static function captureDetachContext(int $subscription_id): array
    {
        clean_post_cache($subscription_id);
        wp_cache_delete($subscription_id, 'post_meta');
        $context = [];

        foreach (self::detachContextKeys() as $key) {
            $context[$key] = (string) get_post_meta($subscription_id, $key, true);
        }

        return $context;
    }

    /**
     * Verify that a failed detach contains only original-or-cleared values.
     *
     * Callers must still coordinate lifecycle mutations; detach() repeats this
     * comparison under the authoritative metadata lock.
     *
     * @param int   $subscription_id Subscription post ID.
     * @param array $expected_context Original complete detach context.
     * @return bool
     */
    public static function matchesDetachProgress(int $subscription_id, array $expected_context): bool
    {
        if ('detached' !== (string) get_post_meta($subscription_id, '_gateway_status', true)) {
            return false;
        }

        $context_keys = self::detachContextKeys();
        if (
            count($expected_context) !== count($context_keys)
            || !empty(array_diff(array_keys($expected_context), $context_keys))
            || !empty(array_diff($context_keys, array_keys($expected_context)))
        ) {
            return false;
        }

        foreach ($expected_context as $key => $expected_value) {
            $current_value = (string) get_post_meta($subscription_id, $key, true);

            if ('_gateway_status' === $key && 'detached' === $current_value) {
                continue;
            }

            if ('' !== $current_value && !hash_equals((string) $expected_value, $current_value)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Apply set and delete operations under one subscription lock.
     *
     * Operations are serialized but deliberately not wrapped in an SQL
     * transaction: WordPress meta hooks and object caches are not
     * transaction-aware. Each key is independently verified, processing stops
     * at the first failure, and the returned WP_Error makes a partial batch
     * explicit so a lifecycle caller cannot claim success.
     *
     * @param int                  $subscription_id Subscription post ID.
     * @param array<string, mixed> $set             Values to persist by meta key.
     * @param string[]             $delete          Meta keys to delete.
     * @return true|\WP_Error True on success, otherwise a safe error.
     */
    public static function mutate(int $subscription_id, array $set = [], array $delete = [])
    {
        $valid = self::validateMutation($subscription_id, $set, $delete);

        if (is_wp_error($valid)) {
            return $valid;
        }

        $delete = array_values(array_unique($delete));

        if (empty($set) && empty($delete)) {
            return true;
        }

        return self::withLock(
            $subscription_id,
            static function () use ($subscription_id, $set, $delete) {
                try {
                    return self::applyMutationUnderLock($subscription_id, $set, $delete);
                } finally {
                    wp_cache_delete($subscription_id, 'post_meta');
                }
            }
        );
    }

    /**
     * Atomically establish the immutable detach tombstone and clear all local
     * provider/routing context under the subscription lock.
     *
     * Remote cancellation/terminal verification must be completed by the
     * caller before invoking this method. Setting the tombstone first ensures
     * a partial local deletion remains fail-closed and safely retryable.
     *
     * @param int   $subscription_id Subscription post ID.
     * @param array $expected_context Exact gateway context captured before remote cancellation.
     * @return true|\WP_Error True on success, otherwise a safe error.
     */
    public static function detach(int $subscription_id, array $expected_context = [])
    {
        if (
            !empty($expected_context)
            && (
                count($expected_context) !== count(self::detachContextKeys())
                || !empty(array_diff(array_keys($expected_context), self::detachContextKeys()))
                || !empty(array_diff(self::detachContextKeys(), array_keys($expected_context)))
            )
        ) {
            return self::error(
                'arraysubs_gateway_meta_invalid_detach_context',
                __('The automatic payment context snapshot is incomplete.', 'arraysubs'),
                400
            );
        }

        $valid = self::validateMutation(
            $subscription_id,
            ['_gateway_status' => 'detached'],
            self::DETACH_KEYS
        );

        if (is_wp_error($valid)) {
            return $valid;
        }

        return self::withLock(
            $subscription_id,
            static function () use ($subscription_id, $expected_context) {
                try {
                    wp_cache_delete($subscription_id, 'post_meta');

                    if (self::isFullyDetached($subscription_id)) {
                        return true;
                    }

                    if (empty($expected_context)) {
                        return self::error(
                            'arraysubs_gateway_meta_invalid_detach_context',
                            __('The automatic payment context snapshot is required before detaching.', 'arraysubs'),
                            400
                        );
                    }

                    foreach ($expected_context as $key => $expected_value) {
                        $current_value = (string) get_post_meta($subscription_id, $key, true);
                        $partial_detach = 'detached' === (string) get_post_meta($subscription_id, '_gateway_status', true);

                        if (
                            !hash_equals((string) $expected_value, $current_value)
                            && !(
                                $partial_detach
                                && (
                                    '' === $current_value
                                    || ('_gateway_status' === $key && 'detached' === $current_value)
                                )
                            )
                        ) {
                            return self::error(
                                'arraysubs_gateway_meta_context_changed',
                                __('Automatic payment context changed while cancellation was being verified. Nothing was detached.', 'arraysubs'),
                                409
                            );
                        }
                    }

                    // Write the tombstone first. If a later key deletion
                    // fails, all ordinary provider writers remain blocked;
                    // calling detach() again is explicitly idempotent and
                    // completes the remaining deletions.
                    $status_result = self::setValue($subscription_id, '_gateway_status', 'detached');

                    if (is_wp_error($status_result)) {
                        return $status_result;
                    }

                    foreach (self::DETACH_KEYS as $key) {
                        $result = self::deleteKey($subscription_id, $key);

                        if (is_wp_error($result)) {
                            return $result;
                        }
                    }

                    return true;
                } finally {
                    wp_cache_delete($subscription_id, 'post_meta');
                }
            }
        );
    }

    /**
     * Persist canonical gateway metadata.
     *
     * @param int                  $subscription_id Subscription post ID.
     * @param array<string, mixed> $meta            Values keyed by meta key.
     * @return true|\WP_Error True on success, otherwise a safe error.
     */
    public static function persist(int $subscription_id, array $meta)
    {
        return self::mutate($subscription_id, $meta, []);
    }

    /**
     * Delete canonical gateway metadata.
     *
     * @param int      $subscription_id Subscription post ID.
     * @param string[] $keys            Meta keys to delete.
     * @return true|\WP_Error True on success, otherwise a safe error.
     */
    public static function delete(int $subscription_id, array $keys)
    {
        return self::mutate($subscription_id, [], $keys);
    }

    /**
     * Repair duplicate managed rows while preserving WordPress's effective
     * value: the value in the oldest (lowest meta_id) row.
     *
     * @param int          $subscription_id Subscription post ID.
     * @param string[]|null $keys            Keys to repair, or all managed keys.
     * @return true|\WP_Error True on success, otherwise a safe error.
     */
    public static function repairDuplicates(int $subscription_id, ?array $keys = null)
    {
        $keys  = null === $keys ? self::ALLOWED_KEYS : $keys;
        $valid = self::validateMutation($subscription_id, [], $keys);

        if (is_wp_error($valid)) {
            return $valid;
        }

        $keys = array_values(array_unique($keys));

        return self::withLock(
            $subscription_id,
            static function () use ($subscription_id, $keys) {
                try {
                    foreach ($keys as $key) {
                        $result = self::repairKey($subscription_id, $key);

                        if (is_wp_error($result)) {
                            return $result;
                        }
                    }

                    return true;
                } finally {
                    wp_cache_delete($subscription_id, 'post_meta');
                }
            }
        );
    }

    /**
     * Validate a mutation before attempting a database lock.
     *
     * @param int                  $subscription_id Subscription post ID.
     * @param array<string, mixed> $set             Values to persist.
     * @param string[]             $delete          Keys to delete.
     * @return true|\WP_Error
     */
    private static function validateMutation(int $subscription_id, array $set, array $delete)
    {
        $subscription = get_post($subscription_id);

        if (!$subscription instanceof \WP_Post || 'arraysubs_data' !== $subscription->post_type) {
            return self::error(
                'arraysubs_gateway_meta_invalid_subscription',
                __('Gateway metadata can only be changed on a subscription.', 'arraysubs'),
                400
            );
        }

        foreach ($set as $key => $value) {
            if (!is_string($key) || !self::isManagedKey($key)) {
                return self::invalidKeyError();
            }

            if (!is_scalar($value) && null !== $value) {
                return self::error(
                    'arraysubs_gateway_meta_invalid_value',
                    __('Gateway metadata values must be scalar or null.', 'arraysubs'),
                    400
                );
            }

            if (is_float($value) && !is_finite($value)) {
                return self::error(
                    'arraysubs_gateway_meta_invalid_value',
                    __('Gateway metadata values must be finite.', 'arraysubs'),
                    400
                );
            }
        }

        foreach ($delete as $key) {
            if (!is_string($key) || !self::isManagedKey($key)) {
                return self::invalidKeyError();
            }

            if (array_key_exists($key, $set)) {
                return self::error(
                    'arraysubs_gateway_meta_conflicting_mutation',
                    __('A gateway metadata key cannot be set and deleted in the same operation.', 'arraysubs'),
                    400
                );
            }
        }

        return true;
    }

    /**
     * Normalize and strictly validate a full managed-key context.
     *
     * @param array $context Candidate context.
     * @return array<string, array{exists: bool, rows: int, value: string}>|\WP_Error
     */
    private static function normalizeContext(array $context)
    {
        $context_keys = array_keys($context);

        foreach ($context_keys as $key) {
            if (!is_string($key)) {
                return self::error(
                    'arraysubs_gateway_meta_invalid_context',
                    __('The automatic payment context snapshot is incomplete.', 'arraysubs'),
                    400
                );
            }
        }

        if (
            count($context) !== count(self::ALLOWED_KEYS)
            || !empty(array_diff($context_keys, self::ALLOWED_KEYS))
            || !empty(array_diff(self::ALLOWED_KEYS, $context_keys))
        ) {
            return self::error(
                'arraysubs_gateway_meta_invalid_context',
                __('The automatic payment context snapshot is incomplete.', 'arraysubs'),
                400
            );
        }

        $normalized = [];

        foreach (self::ALLOWED_KEYS as $key) {
            $entry = $context[$key] ?? null;

            if (
                !is_array($entry)
                || array_keys($entry) !== ['exists', 'rows', 'value']
                || !is_bool($entry['exists'])
                || !is_int($entry['rows'])
                || $entry['rows'] < 0
                || !is_string($entry['value'])
                || $entry['exists'] !== ($entry['rows'] > 0)
                || (0 === $entry['rows'] && '' !== $entry['value'])
            ) {
                return self::error(
                    'arraysubs_gateway_meta_invalid_context',
                    __('The automatic payment context snapshot is invalid.', 'arraysubs'),
                    400
                );
            }

            $normalized[$key] = $entry;
        }

        return $normalized;
    }

    /**
     * Capture every managed key while the caller owns the metadata lock.
     *
     * @param int $subscription_id Subscription post ID.
     * @return array<string, array{exists: bool, rows: int, value: string}>|\WP_Error
     */
    private static function captureContextUnderLock(int $subscription_id)
    {
        $context = [];

        foreach (self::ALLOWED_KEYS as $key) {
            $rows = self::readRows($subscription_id, $key);

            if (is_wp_error($rows)) {
                return $rows;
            }

            $row_count     = count($rows);
            $context[$key] = [
                'exists' => $row_count > 0,
                'rows'   => $row_count,
                'value'  => $row_count > 0 ? (string) $rows[0]['meta_value'] : '',
            ];
        }

        return $context;
    }

    /**
     * Apply a validated mutation while the caller owns the metadata lock.
     *
     * The tombstone rules deliberately mirror mutate(); compare-and-swap must
     * never become a privileged path around immutable detach protection.
     *
     * @param int                  $subscription_id Subscription post ID.
     * @param array<string, mixed> $set             Values to persist.
     * @param string[]             $delete          Keys to delete.
     * @return true|\WP_Error
     */
    private static function applyMutationUnderLock(int $subscription_id, array $set, array $delete)
    {
        wp_cache_delete($subscription_id, 'post_meta');
        $stored_status = (string) get_post_meta($subscription_id, '_gateway_status', true);

        if ('detached' === $stored_status) {
            if (in_array('_gateway_status', $delete, true)) {
                return self::detachedError();
            }

            foreach (array_keys($set) as $key) {
                if (in_array($key, self::DETACHED_PROTECTED_SET_KEYS, true)) {
                    return self::detachedError();
                }
            }
        }

        // Reserve the tombstone for detach(), which proves remote
        // cancellation and clears every routing/provider key under this lock.
        if (array_key_exists('_gateway_status', $set) && 'detached' === (string) $set['_gateway_status']) {
            return self::detachedError();
        }

        foreach ($set as $key => $value) {
            $result = self::setValue($subscription_id, $key, $value);

            if (is_wp_error($result)) {
                return $result;
            }
        }

        foreach ($delete as $key) {
            $result = self::deleteKey($subscription_id, $key);

            if (is_wp_error($result)) {
                return $result;
            }
        }

        return true;
    }

    /**
     * Execute a callback while holding the subscription's gateway advisory lock.
     *
     * This public entry point lets other gateway services make a small,
     * subscription-scoped side effect idempotent without inventing a second
     * lock domain. The callback must return true or a WP_Error.
     *
     * @param int      $subscription_id Subscription post ID.
     * @param callable $callback        Locked operation.
     * @return true|\WP_Error
     */
    public static function withSubscriptionLock(int $subscription_id, callable $callback)
    {
        return self::withLock($subscription_id, $callback);
    }

    /**
     * Execute a callback while holding the subscription's advisory lock.
     *
     * @param int      $subscription_id Subscription post ID.
     * @param callable $callback        Locked operation.
     * @return true|\WP_Error
     */
    private static function withLock(int $subscription_id, callable $callback)
    {
        global $wpdb;

        if (!$wpdb instanceof \wpdb) {
            return self::storageError();
        }

        $lock_name = self::getLockName($subscription_id, $wpdb->prefix);

        if (isset(self::$lockDepth[$lock_name])) {
            if (isset(self::$lockReleasePending[$lock_name])) {
                $wpdb->last_error = '';

                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Retry a prior advisory-lock release before acquiring it again.
                $retry_release = $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock_name));

                if (null === $retry_release || '' !== $wpdb->last_error) {
                    return self::storageError();
                }

                unset(self::$lockDepth[$lock_name], self::$lockReleasePending[$lock_name]);
            } else {
                ++self::$lockDepth[$lock_name];

                try {
                    return self::invokeCallback($callback);
                } finally {
                    --self::$lockDepth[$lock_name];
                }
            }
        }

        /**
         * Filters how long a gateway-meta mutation may wait for its
         * subscription lock. The final value is always clamped to 0-30 seconds.
         *
         * @param int $seconds         Default wait in seconds.
         * @param int $subscription_id Subscription post ID.
         */
        $wait_seconds = (int) apply_filters(
            'arraysubs_gateway_meta_lock_timeout',
            self::DEFAULT_LOCK_WAIT_SECONDS,
            $subscription_id
        );
        $wait_seconds = max(0, min(self::MAX_LOCK_WAIT_SECONDS, $wait_seconds));

        $wpdb->last_error = '';

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- MySQL advisory locks have no WordPress API.
        $acquired = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $lock_name, $wait_seconds));

        if (null === $acquired || '' !== $wpdb->last_error) {
            return self::storageError();
        }

        if (1 !== (int) $acquired) {
            return self::error(
                'arraysubs_gateway_meta_lock_timeout',
                __('Gateway metadata is being updated by another request. Please retry.', 'arraysubs'),
                503
            );
        }

        self::$lockDepth[$lock_name] = 1;
        $result                      = null;
        $released                    = false;

        if (!self::$shutdownRegistered) {
            register_shutdown_function(
                static function (): void {
                    self::releaseOutstandingLocks();
                }
            );
            self::$shutdownRegistered = true;
        }

        try {
            $result = self::invokeCallback($callback);
        } finally {
            $wpdb->last_error = '';

            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The outermost owner must release its MySQL advisory lock.
            $release_result = $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock_name));
            $released       = 1 === (int) $release_result;

            if ($released) {
                unset(self::$lockDepth[$lock_name], self::$lockReleasePending[$lock_name]);
            } else {
                // Retain an owner marker so shutdown cleanup retries release.
                self::$lockDepth[$lock_name]          = 1;
                self::$lockReleasePending[$lock_name] = true;
            }
        }

        if (!$released) {
            self::logLockReleaseFailure($subscription_id);
        }

        return $result;
    }

    /**
     * Invoke a locked callback without allowing an unexpected exception to
     * interrupt checkout, a webhook, or a lifecycle transition.
     *
     * @param callable $callback Locked operation.
     * @return true|\WP_Error
     */
    private static function invokeCallback(callable $callback)
    {
        try {
            $result = $callback();
        } catch (\Throwable $throwable) {
            return self::storageError();
        }

        if (true !== $result && !is_wp_error($result)) {
            return self::storageError();
        }

        return $result;
    }

    /**
     * Build a server-wide unique, non-sensitive advisory-lock name.
     *
     * MySQL limits named locks to 64 characters. Hashing the database and table
     * prefix prevents collisions between WordPress installations sharing the
     * same MySQL server without exposing either identifier in process lists.
     *
     * @param int    $subscription_id Subscription post ID.
     * @param string $table_prefix    WordPress table prefix.
     * @return string
     */
    private static function getLockName(int $subscription_id, string $table_prefix): string
    {
        $database = defined('DB_NAME') ? (string) DB_NAME : '';
        $scope    = hash('sha256', $database . '|' . $table_prefix . '|' . $subscription_id);

        return 'arraysubs:gateway-meta:' . substr($scope, 0, 40);
    }

    /**
     * Release locks still held if request execution stops before normal unwind.
     *
     * MySQL also releases named locks when its connection closes, but an
     * explicit shutdown fallback shortens the lock lifetime after a PHP fatal.
     *
     * @return void
     */
    private static function releaseOutstandingLocks(): void
    {
        global $wpdb;

        if (!$wpdb instanceof \wpdb) {
            self::$lockDepth          = [];
            self::$lockReleasePending = [];
            return;
        }

        foreach (array_keys(self::$lockDepth) as $lock_name) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Shutdown cleanup must release each outstanding MySQL advisory lock.
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock_name));
            unset(self::$lockDepth[$lock_name], self::$lockReleasePending[$lock_name]);
        }
    }

    /**
     * Set one key, collapse duplicates onto its oldest row, and verify storage.
     *
     * @param int    $subscription_id Subscription post ID.
     * @param string $key             Meta key.
     * @param mixed  $value           Scalar or null value.
     * @return true|\WP_Error
     */
    private static function setValue(int $subscription_id, string $key, $value)
    {
        $value = self::sanitizeValue($value);
        $rows  = self::readRows($subscription_id, $key);

        if (is_wp_error($rows)) {
            return $rows;
        }

        self::logDivergentRows($subscription_id, $key, $rows);

        if (!empty($rows)) {
            $duplicates_deleted = self::deleteDuplicateRows($rows);

            if (is_wp_error($duplicates_deleted)) {
                return $duplicates_deleted;
            }
        }

        // Use the canonical API after duplicate repair. This preserves
        // update_post_metadata short-circuit filters, actions, and WordPress's
        // expected slashing semantics while the advisory lock prevents a new
        // same-key row from racing the update.
        $wordpress_value = is_string($value) ? wp_slash($value) : $value;

        update_post_meta($subscription_id, $key, $wordpress_value);

        $rows = self::readRows($subscription_id, $key);

        if (is_wp_error($rows)) {
            return $rows;
        }

        if (1 !== count($rows)) {
            return self::verificationError();
        }

        $effective_value = get_post_meta($subscription_id, $key, true);

        if (!self::valuesMatch($key, $value, $effective_value)) {
            return self::verificationError();
        }

        return true;
    }

    /**
     * Delete every row for one key and verify each deletion.
     *
     * @param int    $subscription_id Subscription post ID.
     * @param string $key             Meta key.
     * @return true|\WP_Error
     */
    private static function deleteKey(int $subscription_id, string $key)
    {
        $rows = self::readRows($subscription_id, $key);

        if (is_wp_error($rows)) {
            return $rows;
        }

        foreach ($rows as $row) {
            $result = self::deleteRow((int) $row['meta_id']);

            if (is_wp_error($result)) {
                return $result;
            }
        }

        $rows = self::readRows($subscription_id, $key);

        if (is_wp_error($rows)) {
            return $rows;
        }

        return empty($rows) ? true : self::verificationError();
    }

    /**
     * Remove newer duplicate rows while preserving the oldest row and value.
     *
     * @param int    $subscription_id Subscription post ID.
     * @param string $key             Meta key.
     * @return true|\WP_Error
     */
    private static function repairKey(int $subscription_id, string $key)
    {
        $rows = self::readRows($subscription_id, $key);

        if (is_wp_error($rows)) {
            return $rows;
        }

        if (count($rows) < 2) {
            return true;
        }

        $canonical_value = (string) $rows[0]['meta_value'];
        self::logDivergentRows($subscription_id, $key, $rows);
        $result          = self::deleteDuplicateRows($rows);

        if (is_wp_error($result)) {
            return $result;
        }

        $rows = self::readRows($subscription_id, $key);

        if (is_wp_error($rows)) {
            return $rows;
        }

        if (1 !== count($rows) || (string) $rows[0]['meta_value'] !== $canonical_value) {
            return self::verificationError();
        }

        return true;
    }

    /**
     * Delete every row after the oldest row and verify each deletion.
     *
     * @param array<int, array{meta_id: string, meta_value: string}> $rows Ordered rows.
     * @return true|\WP_Error
     */
    private static function deleteDuplicateRows(array $rows)
    {
        foreach (array_slice($rows, 1) as $row) {
            $result = self::deleteRow((int) $row['meta_id']);

            if (is_wp_error($result)) {
                return $result;
            }
        }

        return true;
    }

    /**
     * Delete and verify one postmeta row.
     *
     * @param int $meta_id Postmeta row ID.
     * @return true|\WP_Error
     */
    private static function deleteRow(int $meta_id)
    {
        delete_metadata_by_mid('post', $meta_id);

        $exists = self::rowExists($meta_id);

        if (is_wp_error($exists)) {
            return $exists;
        }

        return $exists ? self::verificationError() : true;
    }

    /**
     * Read all rows for one subscription key in WordPress effective-value order.
     *
     * @param int    $subscription_id Subscription post ID.
     * @param string $key             Meta key.
     * @return array<int, array{meta_id: string, meta_value: string}>|\WP_Error
     */
    private static function readRows(int $subscription_id, string $key)
    {
        global $wpdb;

        if (!$wpdb instanceof \wpdb) {
            return self::storageError();
        }

        $wpdb->last_error = '';

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Ordered row IDs are required to preserve WordPress's oldest effective value and repair duplicates.
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT meta_id, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s ORDER BY meta_id ASC",
                $subscription_id,
                $key
            ),
            ARRAY_A
        );

        if (!is_array($rows) || '' !== $wpdb->last_error) {
            return self::storageError();
        }

        return $rows;
    }

    /**
     * Check whether one postmeta row still exists.
     *
     * @param int $meta_id Postmeta row ID.
     * @return bool|\WP_Error
     */
    private static function rowExists(int $meta_id)
    {
        global $wpdb;

        if (!$wpdb instanceof \wpdb) {
            return self::storageError();
        }

        $wpdb->last_error = '';

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The deletion must be verified against the exact row ID.
        $value = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT meta_id FROM {$wpdb->postmeta} WHERE meta_id = %d",
                $meta_id
            )
        );

        if ('' !== $wpdb->last_error) {
            return self::storageError();
        }

        return null !== $value;
    }

    /**
     * Calculate the exact value WordPress stores for verification.
     *
     * @param string $key   Meta key.
     * @param mixed  $value Scalar or null value.
     * @return string
     */
    private static function valuesMatch(string $key, $expected, $actual): bool
    {
        $expected = sanitize_meta($key, $expected, 'post', 'arraysubs_data');

        return self::toStorageString($expected) === self::toStorageString($actual);
    }

    /**
     * Normalize a scalar to the exact string representation used by postmeta.
     *
     * This intentionally keeps numeric strings distinct (`1` versus `1.0`)
     * while accounting for WordPress's documented bool/null behavior.
     *
     * @param mixed $value Scalar or null value.
     * @return string
     */
    private static function toStorageString($value): string
    {
        if (null === $value || false === $value) {
            return '';
        }

        if (true === $value) {
            return '1';
        }

        return (string) maybe_serialize($value);
    }

    /**
     * Sanitize a caller-provided scalar while retaining null and boolean
     * semantics expected by WordPress metadata storage.
     *
     * @param mixed $value Validated scalar or null value.
     * @return bool|string|null
     */
    private static function sanitizeValue($value)
    {
        if (null === $value || is_bool($value)) {
            return $value;
        }

        return sanitize_text_field((string) $value);
    }

    /**
     * Log a divergent duplicate repair using identifiers only.
     *
     * Gateway values can contain provider credentials, so neither the values
     * nor a value-derived digest may be written to logs.
     *
     * @param int                                                    $subscription_id Subscription post ID.
     * @param string                                                 $key             Managed meta key.
     * @param array<int, array{meta_id: string, meta_value: string}> $rows            Ordered rows.
     * @return void
     */
    private static function logDivergentRows(int $subscription_id, string $key, array $rows): void
    {
        if (count($rows) < 2 || !function_exists('wc_get_logger')) {
            return;
        }

        $values = array_unique(array_column($rows, 'meta_value'), SORT_STRING);

        if (count($values) < 2) {
            return;
        }

        $meta_ids        = array_map('absint', array_column($rows, 'meta_id'));
        $logged_meta_ids = array_slice($meta_ids, 0, 20);

        try {
            wc_get_logger()->warning(
                sprintf(
                    'Repairing %1$d divergent gateway metadata rows for subscription #%2$d, key %3$s; row IDs: %4$s%5$s.',
                    count($rows),
                    $subscription_id,
                    $key,
                    implode(',', $logged_meta_ids),
                    count($meta_ids) > count($logged_meta_ids) ? ',…' : ''
                ),
                ['source' => 'arraysubs-gateway-meta']
            );
        } catch (\Throwable) {
            // Logging must never interrupt gateway metadata repair.
        }
    }

    /**
     * Log advisory-lock release failure after an already verified mutation.
     *
     * Returning a failure here could make payment and webhook callers retry a
     * committed mutation. Shutdown cleanup and MySQL connection close remain
     * safe release fallbacks.
     *
     * @param int $subscription_id Subscription post ID.
     * @return void
     */
    private static function logLockReleaseFailure(int $subscription_id): void
    {
        if (!function_exists('wc_get_logger')) {
            return;
        }

        try {
            wc_get_logger()->warning(
                sprintf(
                    'Gateway metadata was verified for subscription #%d, but its advisory lock did not report a clean release.',
                    $subscription_id
                ),
                ['source' => 'arraysubs-gateway-meta']
            );
        } catch (\Throwable) {
            // Logging must never turn a verified write into a caller failure.
        }
    }

    /**
     * Build an invalid-key error without echoing an untrusted key.
     *
     * @return \WP_Error
     */
    private static function invalidKeyError(): \WP_Error
    {
        return self::error(
            'arraysubs_gateway_meta_invalid_key',
            __('The requested gateway metadata key is not allowed.', 'arraysubs'),
            400
        );
    }

    /**
     * Build the immutable-detach rejection used by delayed provider writers.
     *
     * @return \WP_Error
     */
    private static function detachedError(): \WP_Error
    {
        return self::error(
            'arraysubs_gateway_meta_detached',
            __('Automatic payment context has been detached from this subscription.', 'arraysubs'),
            409
        );
    }

    /**
     * Build a generic storage error without exposing database details or values.
     *
     * @return \WP_Error
     */
    private static function storageError(): \WP_Error
    {
        return self::error(
            'arraysubs_gateway_meta_storage_failed',
            __('Gateway metadata could not be saved.', 'arraysubs'),
            500
        );
    }

    /**
     * Build a generic verification error without exposing stored values.
     *
     * @return \WP_Error
     */
    private static function verificationError(): \WP_Error
    {
        return self::error(
            'arraysubs_gateway_meta_verification_failed',
            __('Gateway metadata could not be verified after saving.', 'arraysubs'),
            500
        );
    }

    /**
     * Build a safe service error.
     *
     * @param string $code    Error code.
     * @param string $message Safe translated message.
     * @param int    $status  HTTP status for REST callers.
     * @return \WP_Error
     */
    private static function error(string $code, string $message, int $status): \WP_Error
    {
        return new \WP_Error($code, $message, ['status' => $status]);
    }
}
