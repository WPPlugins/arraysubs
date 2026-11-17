<?php

/**
 * Blocked Product Save State
 *
 * When a subscription product (or variation) fails validation the core saver
 * refuses to write any engine meta. Two things have to follow from that:
 *
 *  1. every other saver — including the pro ones — must stand down as well, or
 *     the product ends up with pro subscription meta and no `_is_subscription`;
 *  2. the merchant's entered values must survive the redirect, otherwise the
 *     whole configuration silently disappears from the reloaded form.
 *
 * This class carries both: a per-request "blocked" registry the savers can ask,
 * and a short-lived per-user snapshot of the posted values that the product
 * editor replays through `get_post_metadata` on the next render.
 *
 * @package ArraySubs\Features\SubscriptionProducts\Services
 */

namespace ArraySubs\Features\SubscriptionProducts\Services;

defined('ABSPATH') || exit;

/**
 * Shared state for a subscription product save that validation rejected.
 *
 * Intentionally not `$loadable`: this is a static utility, not a hook holder.
 */
class BlockedSaveState
{
    /** Transient prefix for the replayed field snapshot. */
    private const TRANSIENT_PREFIX = 'arraysubs_blocked_save_';

    /** Per-user flag: at least one variation snapshot may still be live. */
    private const VARIATION_FLAG_PREFIX = 'arraysubs_blocked_save_vars_';

    /** Snapshot lifetime — one redirect, plus slack for a slow round trip. */
    private const TTL = 5 * MINUTE_IN_SECONDS;

    /**
     * Object IDs whose save was blocked during this request.
     *
     * @var array<int, bool>
     */
    private static array $blocked = [];

    /**
     * Validation messages recorded for an object during this request.
     *
     * @var array<int, string[]>
     */
    private static array $errors = [];

    /**
     * Consumed snapshots, memoized so several views can read the same one.
     *
     * @var array<int, array<string, mixed>>
     */
    private static array $consumed = [];

    /**
     * Values currently replayed through the `get_post_metadata` filter.
     *
     * @var array<int, array<string, mixed>>
     */
    private static array $replaying = [];

    /**
     * Whether the replay filter is currently registered.
     *
     * @var bool
     */
    private static bool $replay_hooked = false;

    /**
     * Guards the filter while it reads the real meta cache to overlay it.
     *
     * @var bool
     */
    private static bool $suspended = false;

    /**
     * Core subscription fields carried across a blocked save.
     *
     * Prices are included on purpose: showing the previously saved price next
     * to "must have a valid regular price" reads as a contradiction.
     *
     * @return string[]
     */
    public static function fieldKeys(): array
    {
        $keys = [
            '_is_subscription',
            '_subscription_period',
            '_subscription_interval',
            '_subscription_length',
            '_trial_length',
            '_trial_period',
            '_signup_fee',
            '_enable_renewal_price',
            '_renewal_price',
            '_renewal_price_after',
            '_arraysubs_shipping_type',
            '_arraysubs_initial_shipping_override',
            '_arraysubs_renewal_shipping_override',
            '_regular_price',
            '_sale_price',
        ];

        /**
         * Filter the product meta keys replayed into the editor after a
         * blocked subscription save.
         *
         * Pro features that render fields inside the subscription panel should
         * append their own meta keys so their controls survive the redirect
         * exactly like the core ones.
         *
         * @param string[] $keys Meta keys.
         */
        $keys = apply_filters('arraysubs_blocked_product_save_fields', $keys);

        return array_values(array_unique(array_filter(array_map('strval', (array) $keys))));
    }

    /**
     * Mark an object's save as blocked for the rest of this request.
     *
     * @param int      $object_id Product or variation ID.
     * @param string[] $errors    Validation messages.
     * @return void
     */
    public static function block(int $object_id, array $errors = []): void
    {
        if ($object_id <= 0) {
            return;
        }

        self::$blocked[$object_id] = true;

        if (!empty($errors)) {
            self::$errors[$object_id] = array_values(array_unique(array_merge(
                self::$errors[$object_id] ?? [],
                array_map('strval', $errors)
            )));
        }
    }

    /**
     * Whether the current request refused to save this object.
     *
     * @param int $object_id Product or variation ID.
     * @return bool
     */
    public static function isBlocked(int $object_id): bool
    {
        return $object_id > 0 && !empty(self::$blocked[$object_id]);
    }

    /**
     * Validation messages recorded for an object this request.
     *
     * @param int $object_id Product or variation ID.
     * @return string[]
     */
    public static function errors(int $object_id): array
    {
        return self::$errors[$object_id] ?? [];
    }

    /**
     * Snapshot the posted values of a simple product so the editor can replay
     * them after the redirect.
     *
     * @param int $post_id Product ID.
     * @return void
     */
    public static function captureProduct(int $post_id): void
    {
        if ($post_id <= 0) {
            return;
        }

        $values = [];

        foreach (self::fieldKeys() as $key) {
            if (!isset($_POST[$key])) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- callers verify the WooCommerce save nonce.
                // A missing checkbox is a meaningful value: "unchecked".
                $values[$key] = '';
                continue;
            }

            // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized by sanitizeValue().
            $values[$key] = self::sanitizeValue(wp_unslash($_POST[$key]));
        }

        self::store($post_id, $values, self::errors($post_id));
    }

    /**
     * Snapshot the posted values of one variation loop index.
     *
     * @param int $variation_id Variation ID.
     * @param int $loop         Variation loop index.
     * @return void
     */
    public static function captureVariation(int $variation_id, int $loop): void
    {
        if ($variation_id <= 0) {
            return;
        }

        $values = [];

        foreach (self::fieldKeys() as $key) {
            // WooCommerce posts variation prices under their own field names.
            $posted_key = self::variationPostedKey($key);

            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- callers verify the WooCommerce save nonce.
            if (!isset($_POST[$posted_key]) || !is_array($_POST[$posted_key]) || !isset($_POST[$posted_key][$loop])) {
                $values[$key] = '';
                continue;
            }

            // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized by sanitizeValue().
            $values[$key] = self::sanitizeValue(wp_unslash($_POST[$posted_key][$loop]));
        }

        self::store($variation_id, $values, self::errors($variation_id));

        // One lookup lets the Variations tab skip the per-variation scan when
        // nothing was blocked, which is the overwhelmingly common case.
        $flag_key = self::variationFlagKey();

        if ($flag_key !== '') {
            set_transient($flag_key, 1, self::TTL);
        }
    }

    /**
     * Whether this user may have a live variation snapshot to replay.
     *
     * @return bool
     */
    public static function hasVariationSnapshots(): bool
    {
        $flag_key = self::variationFlagKey();

        return $flag_key !== '' && (bool) get_transient($flag_key);
    }

    /**
     * Per-user key for the "a variation save was blocked" flag.
     *
     * @return string
     */
    private static function variationFlagKey(): string
    {
        $user_id = get_current_user_id();

        return $user_id > 0 ? self::VARIATION_FLAG_PREFIX . $user_id : '';
    }

    /**
     * Map a product meta key to the name WooCommerce posts it under for
     * variations.
     *
     * @param string $key Product meta key.
     * @return string
     */
    private static function variationPostedKey(string $key): string
    {
        $map = [
            '_regular_price' => 'variable_regular_price',
            '_sale_price'    => 'variable_sale_price',
        ];

        return $map[$key] ?? $key;
    }

    /**
     * Recursively sanitize a posted value.
     *
     * @param mixed $value Raw posted value.
     * @return mixed
     */
    private static function sanitizeValue($value)
    {
        if (is_array($value)) {
            return array_map([self::class, 'sanitizeValue'], $value);
        }

        $value = sanitize_text_field((string) $value);

        // A checkbox with no value attribute posts "on"; every reader in this
        // codebase compares against "yes", so store the value they expect.
        return $value === 'on' ? 'yes' : $value;
    }

    /**
     * Persist a snapshot for the current user.
     *
     * @param int                  $object_id Product or variation ID.
     * @param array<string, mixed> $values    Field values.
     * @param string[]             $errors    Validation messages.
     * @return void
     */
    private static function store(int $object_id, array $values, array $errors): void
    {
        $key = self::transientKey($object_id);

        if ($key === '') {
            return;
        }

        set_transient($key, ['values' => $values, 'errors' => $errors], self::TTL);
    }

    /**
     * Read and delete the snapshot for an object.
     *
     * @param int $object_id Product or variation ID.
     * @return array{values: array<string, mixed>, errors: string[]}
     */
    public static function consume(int $object_id): array
    {
        if (isset(self::$consumed[$object_id])) {
            return self::$consumed[$object_id];
        }

        $empty = ['values' => [], 'errors' => []];
        $key = self::transientKey($object_id);

        if ($key === '') {
            return $empty;
        }

        $stored = get_transient($key);
        delete_transient($key);

        if (!is_array($stored) || !is_array($stored['values'] ?? null) || empty($stored['values'])) {
            self::$consumed[$object_id] = $empty;
            return $empty;
        }

        $snapshot = [
            'values' => $stored['values'],
            'errors' => array_map('strval', (array) ($stored['errors'] ?? [])),
        ];

        self::$consumed[$object_id] = $snapshot;

        return $snapshot;
    }

    /**
     * Drop any snapshot for an object without reading it.
     *
     * Called at the start of every product save so a save that succeeds does
     * not leave a stale snapshot behind for the next editor render.
     *
     * @param int $object_id Product or variation ID.
     * @return void
     */
    public static function forget(int $object_id): void
    {
        $key = self::transientKey($object_id);

        if ($key !== '') {
            delete_transient($key);
        }

        unset(self::$consumed[$object_id]);
    }

    /**
     * Replay a snapshot through `get_post_metadata` while the editor renders.
     *
     * @param int                  $object_id Product or variation ID.
     * @param array<string, mixed> $values    Field values.
     * @return void
     */
    public static function startReplay(int $object_id, array $values): void
    {
        if ($object_id <= 0 || empty($values)) {
            return;
        }

        self::$replaying[$object_id] = $values;

        if (!self::$replay_hooked) {
            add_filter('get_post_metadata', [self::class, 'filterReplayedMeta'], 10, 4);
            self::$replay_hooked = true;
        }
    }

    /**
     * Stop replaying one object's snapshot.
     *
     * @param int $object_id Product or variation ID.
     * @return void
     */
    public static function stopReplay(int $object_id): void
    {
        unset(self::$replaying[$object_id]);

        if (empty(self::$replaying) && self::$replay_hooked) {
            remove_filter('get_post_metadata', [self::class, 'filterReplayedMeta'], 10);
            self::$replay_hooked = false;
        }
    }

    /**
     * Short-circuit meta reads for objects whose blocked values are replayed.
     *
     * @param mixed  $value     Short-circuit value.
     * @param int    $object_id Object ID.
     * @param string $meta_key  Meta key.
     * @param bool   $single    Whether a single value was requested.
     * @return mixed
     */
    public static function filterReplayedMeta($value, $object_id, $meta_key, $single)
    {
        $object_id = (int) $object_id;

        if (self::$suspended || !isset(self::$replaying[$object_id])) {
            return $value;
        }

        // WooCommerce's product data store reads every meta row at once
        // (`get_post_meta( $id )`), which is how the editor's price fields are
        // populated. Answer that shape too, or half the form would replay and
        // the price would not.
        if ($meta_key === '') {
            return self::replayedMetaCache($object_id);
        }

        if (!array_key_exists($meta_key, self::$replaying[$object_id])) {
            return $value;
        }

        // `get_metadata_raw()` unwraps the first element for $single requests
        // and returns the array as-is otherwise, so one shape serves both.
        return [self::$replaying[$object_id][$meta_key]];
    }

    /**
     * The object's raw meta cache with the replayed values overlaid.
     *
     * Values are returned in the same still-serialized shape WordPress hands
     * back for a keyless read, because that is what callers unserialize.
     *
     * @param int $object_id Product or variation ID.
     * @return array<string, array<int, string>>
     */
    private static function replayedMetaCache(int $object_id): array
    {
        self::$suspended = true;
        $cache = get_post_meta($object_id);
        self::$suspended = false;

        if (!is_array($cache)) {
            $cache = [];
        }

        foreach (self::$replaying[$object_id] as $key => $replayed) {
            $cache[$key] = [maybe_serialize($replayed)];
        }

        return $cache;
    }

    /**
     * Per-user transient key for an object.
     *
     * @param int $object_id Product or variation ID.
     * @return string Empty when there is no user to scope the snapshot to.
     */
    private static function transientKey(int $object_id): string
    {
        $user_id = get_current_user_id();

        if ($user_id <= 0 || $object_id <= 0) {
            return '';
        }

        return self::TRANSIENT_PREFIX . $user_id . '_' . $object_id;
    }
}
