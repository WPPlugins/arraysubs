<?php

/**
 * Charge Attempt Guard
 *
 * Records a renewal charge attempt on the order and commits it to the
 * database *before* any outbound request leaves the server.
 *
 * The failure this exists for: a gateway request that times out, or a worker
 * killed mid-request, can leave the money taken while the transaction ID was
 * never written back. Action Scheduler then re-runs the renewal and charges
 * the customer a second time.
 *
 * With a committed attempt marker, any retry can tell "we never reached the
 * gateway" apart from "we reached it and lost the answer", and the delegate
 * reconciles instead of charging again.
 *
 * @package ArraySubs\Features\AutomaticPayments\Services
 */

namespace ArraySubs\Features\AutomaticPayments\Services;

defined('ABSPATH') || exit;

/**
 * Charge attempt guard.
 */
class ChargeAttemptGuard
{
    /**
     * Conservative recovery window for locks written by pre-token releases.
     *
     * Legacy values contain only a timestamp, so their owner-specific safe
     * duration is unknowable. Prefer delayed recovery to concurrent charging.
     */
    private const LEGACY_CHARGE_LOCK_TTL = 9000;

    /**
     * Exact option values owned by this PHP request, keyed by option name.
     *
     * @var array<string, string>
     */
    private static array $owned_charge_locks = [];

    /**
     * Not auto-loaded: this is a stateless helper, not a hooked service.
     *
     * @var bool
     */
    public static $loadable = false;

    /**
     * Attempt ID meta key.
     *
     * @var string
     */
    const META_ATTEMPT_ID = '_arraysubs_charge_attempt_id';

    /**
     * Attempt timestamp meta key.
     *
     * @var string
     */
    const META_ATTEMPT_AT = '_arraysubs_charge_attempt_at';

    /**
     * Attempt gateway meta key.
     *
     * @var string
     */
    const META_ATTEMPT_GATEWAY = '_arraysubs_charge_attempt_gateway';

    /**
     * Transaction ID recorded when an attempt is closed.
     *
     * @var string
     */
    const META_ATTEMPT_RESULT = '_arraysubs_charge_attempt_transaction_id';

    /**
     * Open a charge attempt and persist it before the gateway call.
     *
     * @param \WC_Order $order        Renewal order about to be charged.
     * @param string    $gateway_slug Gateway slug.
     * @return string Attempt ID.
     */
    public static function beginAttempt(\WC_Order $order, string $gateway_slug): string
    {
        $attempt_id = self::generateAttemptId();

        $order->update_meta_data(self::META_ATTEMPT_ID, $attempt_id);
        $order->update_meta_data(self::META_ATTEMPT_AT, current_time('mysql', true));
        $order->update_meta_data(self::META_ATTEMPT_GATEWAY, sanitize_key($gateway_slug));
        $order->delete_meta_data(self::META_ATTEMPT_RESULT);

        // Load-bearing: the marker must be in the database before the request
        // goes out, otherwise the crash it guards against also loses the marker.
        $order->save();

        return $attempt_id;
    }

    /**
     * Get the open attempt ID for an order.
     *
     * @param \WC_Order $order Order.
     * @return string
     */
    public static function attemptId(\WC_Order $order): string
    {
        return (string) $order->get_meta(self::META_ATTEMPT_ID, true);
    }

    /**
     * Whether the order carries a charge attempt marker.
     *
     * @param \WC_Order $order Order.
     * @return bool
     */
    public static function hasOpenAttempt(\WC_Order $order): bool
    {
        return '' !== self::attemptId($order);
    }

    /**
     * Get the transaction ID recorded when the attempt was closed.
     *
     * This is the last surviving trace of a charge whose gateway response was
     * received but whose bookkeeping did not finish, so reconciliation should
     * consult it before asking the gateway.
     *
     * @param \WC_Order $order Order.
     * @return string
     */
    public static function attemptResult(\WC_Order $order): string
    {
        $result = (string) $order->get_meta(self::META_ATTEMPT_RESULT, true);

        return 'no_charge' === $result ? '' : $result;
    }

    /**
     * Whether the delegate must reconcile with the gateway before charging.
     *
     * True when a previous attempt was started but never closed with a
     * transaction ID — the outcome of that attempt is unknown, so charging
     * again risks taking the money twice.
     *
     * @param \WC_Order $order Order.
     * @return bool
     */
    public static function requireReconcileBeforeRetry(\WC_Order $order): bool
    {
        if (! self::hasOpenAttempt($order)) {
            return false;
        }

        return '' === (string) $order->get_meta(self::META_ATTEMPT_RESULT, true);
    }

    /**
     * Close an attempt once the gateway outcome is known.
     *
     * @param \WC_Order $order          Order.
     * @param string    $transaction_id Gateway transaction ID, or a marker for a definitive non-charge.
     * @return void
     */
    public static function closeAttempt(\WC_Order $order, string $transaction_id): void
    {
        if (! self::hasOpenAttempt($order)) {
            return;
        }

        $order->update_meta_data(
            self::META_ATTEMPT_RESULT,
            sanitize_text_field('' !== $transaction_id ? $transaction_id : 'no_charge')
        );
        $order->save();
    }

    /**
     * Discard the attempt marker entirely.
     *
     * Only when the delegate has conclusive proof that no money can remain:
     * either no request reached the gateway, or the exact provider attempt was
     * canceled and read back with zero received and capturable amounts.
     *
     * @param \WC_Order $order Order.
     * @return void
     */
    public static function abandonAttempt(\WC_Order $order): void
    {
        if (! self::hasOpenAttempt($order)) {
            return;
        }

        $order->delete_meta_data(self::META_ATTEMPT_ID);
        $order->delete_meta_data(self::META_ATTEMPT_AT);
        $order->delete_meta_data(self::META_ATTEMPT_GATEWAY);
        $order->delete_meta_data(self::META_ATTEMPT_RESULT);
        $order->save();
    }

    /**
     * Acquire the per-order charge mutex.
     *
     * Makes the wire section of a renewal charge single-entrant: a concurrent
     * queue runner, webhook-triggered flow, or manual retry cannot start a
     * second gateway request for the same order while one is in flight.
     * Atomic via add_option() on the UNIQUE option_name index.
     *
     * The owner-selected TTL is stored with the lock. Callers must cover their
     * complete serialized provider section, including reconciliation. A
     * contender cannot shorten that lease by passing a smaller TTL.
     *
     * @param \WC_Order $order       Order being charged.
     * @param int       $ttl_seconds Stale-lock steal threshold.
     * @return bool True when this process holds the lock.
     */
    public static function acquireChargeLock(\WC_Order $order, int $ttl_seconds = 180): bool
    {
        $option = 'arraysubs_charge_lock_' . $order->get_id();
        $ttl_seconds = max(1, $ttl_seconds);
        $lock_value = self::buildChargeLockValue($ttl_seconds);
        if (isset(self::$owned_charge_locks[$option])) {
            return false;
        }

        // add_option is atomic against the UNIQUE option_name key: exactly
        // one concurrent caller wins. autoload=false keeps it off alloptions.
        if (add_option($option, $lock_value, '', false)) {
            self::$owned_charge_locks[$option] = $lock_value;
            return true;
        }

        $current_value = get_option($option, false);
        $current_lock  = self::parseChargeLockValue($current_value, $ttl_seconds);
        if (
            null !== $current_lock
            && (time() - $current_lock['held_at']) > $current_lock['ttl']
            && self::deleteChargeLockValue($option, (string) $current_value)
            && add_option($option, $lock_value, '', false)
        ) {
            self::$owned_charge_locks[$option] = $lock_value;
            return true;
        }

        return false;
    }

    /**
     * Release the per-order charge mutex.
     *
     * @param \WC_Order $order Order.
     * @return void
     */
    public static function releaseChargeLock(\WC_Order $order): void
    {
        $option = 'arraysubs_charge_lock_' . $order->get_id();
        $owned_value = self::$owned_charge_locks[$option] ?? '';
        unset(self::$owned_charge_locks[$option]);

        if ('' !== $owned_value) {
            self::deleteChargeLockValue($option, $owned_value);
        }
    }

    /**
     * Build a versioned owner-token lock value opaque to legacy stealers.
     */
    private static function buildChargeLockValue(int $ttl_seconds): string
    {
        $token = function_exists('wp_generate_uuid4')
            ? (string) wp_generate_uuid4()
            : md5(uniqid('arraysubs-charge-lock-', true));

        return sprintf('v2|%d|%d|%s', time(), $ttl_seconds, $token);
    }

    /**
     * Parse a current token lock or a legacy timestamp-only lock.
     *
     * @param mixed $value Stored option value.
     * @return array{held_at:int,ttl:int}|null
     */
    private static function parseChargeLockValue($value, int $requested_ttl): ?array
    {
        $value = is_scalar($value) ? (string) $value : '';
        if (1 === preg_match('/^v2\|(\d+)\|(\d+)\|[A-Za-z0-9-]+$/D', $value, $matches)) {
            $held_at = (int) $matches[1];
            $ttl     = (int) $matches[2];

            return $held_at > 0 && $ttl > 0
                ? ['held_at' => $held_at, 'ttl' => $ttl]
                : null;
        }

        if (1 === preg_match('/^\d+$/D', $value)) {
            $held_at = (int) $value;

            return $held_at > 0
                ? [
                    'held_at' => $held_at,
                    'ttl'     => max($requested_ttl, self::LEGACY_CHARGE_LOCK_TTL),
                ]
                : null;
        }

        return null;
    }

    /**
     * Atomically delete only the option value observed or owned by this caller.
     */
    private static function deleteChargeLockValue(string $option, string $expected_value): bool
    {
        global $wpdb;

        if (! is_object($wpdb) || ! isset($wpdb->options) || ! is_callable([$wpdb, 'delete'])) {
            return false;
        }

        $deleted = $wpdb->delete(
            $wpdb->options,
            [
                'option_name'  => $option,
                'option_value' => $expected_value,
            ],
            ['%s', '%s']
        );

        if (1 !== $deleted) {
            return false;
        }

        wp_cache_delete($option, 'options');
        wp_cache_delete('alloptions', 'options');

        return true;
    }

    /**
     * Generate an attempt ID.
     *
     * Doubles as the gateway idempotency key where the gateway supports one.
     *
     * @return string
     */
    private static function generateAttemptId(): string
    {
        if (function_exists('wp_generate_uuid4')) {
            return (string) call_user_func('wp_generate_uuid4');
        }

        return md5(uniqid('arraysubs', true));
    }
}
