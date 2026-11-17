<?php

/**
 * Subscription address helper functions
 *
 * Billing and shipping addresses live in a single JSON blob per subscription,
 * in the `_billing_address` and `_shipping_address` post meta keys.
 *
 * Storing that blob has two hazards, and both silently destroy the address:
 *
 * 1. `update_post_meta()` runs `wp_unslash()` on every value before it reaches
 *    the database. `wp_json_encode()` emits `\"` for an embedded double quote,
 *    so the unslash strips the backslash and the stored string is no longer
 *    valid JSON. Any name, company or street containing `"` or `\` loses the
 *    entire address. Slashing the encoded blob first cancels the unslash out.
 *
 * 2. Sanitizing the encoded blob as one text field mangles it: `strip_tags()`
 *    truncates everything after a `<` that is followed by a letter, and the
 *    percent-octet filter deletes `%` sequences out of the middle of a street.
 *    Text sanitizing belongs on the individual fields, before encoding.
 *
 * Every write therefore goes through arraysubs_save_subscription_address().
 *
 * @package ArraySubs\Functions
 */

defined('ABSPATH') || exit;

/**
 * Meta keys that hold a JSON-encoded address blob.
 *
 * @return array<int, string>
 */
function arraysubs_subscription_address_meta_keys(): array
{
    return ['_billing_address', '_shipping_address'];
}

/**
 * Sanitize an address field by field.
 *
 * Unknown keys are kept so integrations can store extra address fields; only
 * the values are filtered, and only as the scalar strings they are.
 *
 * @param array $address Raw address fields.
 * @return array<string, string> Sanitized address.
 */
function arraysubs_sanitize_subscription_address(array $address): array
{
    $sanitized = [];

    foreach ($address as $field => $value) {
        if (is_array($value) || is_object($value)) {
            continue;
        }

        if (is_bool($value) || null === $value) {
            $value = '';
        }

        $sanitized[(string) $field] = sanitize_text_field((string) $value);
    }

    return $sanitized;
}

/**
 * Sanitize callback for the address meta keys.
 *
 * Registered on the meta key itself, so it also guards writes that arrive over
 * the REST meta endpoint. Runs after core has already unslashed the value.
 *
 * @param mixed $value Incoming meta value.
 * @return string JSON-encoded address.
 */
function arraysubs_sanitize_subscription_address_meta($value)
{
    if (is_array($value)) {
        return (string) wp_json_encode(arraysubs_sanitize_subscription_address($value));
    }

    if (!is_string($value) || '' === trim($value)) {
        return '';
    }

    $decoded = json_decode($value, true);

    if (!is_array($decoded)) {
        // Not an address blob. Fall back to the plain text treatment rather
        // than discarding a value this callback does not understand.
        return sanitize_text_field($value);
    }

    return (string) wp_json_encode(arraysubs_sanitize_subscription_address($decoded));
}

/**
 * Decode a stored address blob.
 *
 * @param mixed $raw Stored meta value.
 * @return array<string, string> Address fields, empty when unreadable.
 */
function arraysubs_decode_subscription_address($raw): array
{
    if (is_array($raw)) {
        return $raw;
    }

    if (!is_string($raw) || '' === trim($raw)) {
        return [];
    }

    $decoded = json_decode($raw, true);

    return is_array($decoded) ? $decoded : [];
}

/**
 * Read a subscription address.
 *
 * @param int    $subscription_id Subscription post ID.
 * @param string $meta_key        `_billing_address` or `_shipping_address`.
 * @return array<string, string> Address fields, empty when unset or unreadable.
 */
function arraysubs_get_subscription_address(int $subscription_id, string $meta_key): array
{
    if ($subscription_id <= 0 || !in_array($meta_key, arraysubs_subscription_address_meta_keys(), true)) {
        return [];
    }

    return arraysubs_decode_subscription_address(get_post_meta($subscription_id, $meta_key, true));
}

/**
 * Persist a subscription address.
 *
 * The only supported way to write these two meta keys.
 *
 * @param int    $subscription_id Subscription post ID.
 * @param string $meta_key        `_billing_address` or `_shipping_address`.
 * @param array  $address         Address fields keyed by WooCommerce address key.
 * @return bool True when the stored blob now holds this address.
 */
function arraysubs_save_subscription_address(int $subscription_id, string $meta_key, array $address): bool
{
    if ($subscription_id <= 0 || !in_array($meta_key, arraysubs_subscription_address_meta_keys(), true)) {
        return false;
    }

    $encoded = wp_json_encode(arraysubs_sanitize_subscription_address($address));

    if (!is_string($encoded)) {
        return false;
    }

    // update_post_meta() reports false both for a failed write and for a value
    // that was already stored, so settle the second case before writing.
    if (get_post_meta($subscription_id, $meta_key, true) === $encoded) {
        return true;
    }

    // update_post_meta() unslashes before storing, which would strip the
    // backslash out of every `\"` the encoder just emitted. Slash first so
    // what lands in the database is still valid JSON.
    return (bool) update_post_meta($subscription_id, $meta_key, wp_slash($encoded));
}

/**
 * Whether a stored address blob is present but unreadable.
 *
 * @param mixed $raw Stored meta value.
 * @return bool
 */
function arraysubs_subscription_address_is_corrupt($raw): bool
{
    if (!is_string($raw) || '' === trim($raw)) {
        return false;
    }

    return !is_array(json_decode($raw, true));
}

/**
 * Rebuild an address from the subscription's parent order.
 *
 * WooCommerce stores each address field in its own column, so the parent order
 * is unaffected by the JSON corruption and can restore a blob that was lost.
 *
 * @param int    $subscription_id Subscription post ID.
 * @param string $meta_key        `_billing_address` or `_shipping_address`.
 * @return array<string, string> Address fields, empty when unavailable.
 */
function arraysubs_subscription_address_from_parent_order(int $subscription_id, string $meta_key): array
{
    $order_id = (int) get_post_meta($subscription_id, '_parent_order_id', true);

    if ($order_id <= 0 || !function_exists('wc_get_order')) {
        return [];
    }

    $order = wc_get_order($order_id);

    if (!$order instanceof \WC_Order) {
        return [];
    }

    $type = '_shipping_address' === $meta_key ? 'shipping' : 'billing';

    if ('shipping' === $type && !$order->has_shipping_address()) {
        return [];
    }

    $address = [];

    $fields = [
        'first_name',
        'last_name',
        'company',
        'address_1',
        'address_2',
        'city',
        'state',
        'postcode',
        'country',
        'email',
        'phone',
    ];

    foreach ($fields as $field) {
        $getter = "get_{$type}_{$field}";

        // Orders carry no shipping email, and shipping phone only since WC 5.6.
        if (!is_callable([$order, $getter])) {
            continue;
        }

        $address[$field] = (string) $order->{$getter}();
    }

    return $address;
}

/**
 * Repair one corrupted address blob from its parent order.
 *
 * A readable blob is left alone, and so is a corrupted one the parent order
 * cannot rebuild — an empty address is no better than an unreadable one.
 *
 * @param int    $subscription_id Subscription post ID.
 * @param string $meta_key        `_billing_address` or `_shipping_address`.
 * @return bool True when the blob was rewritten.
 */
function arraysubs_repair_subscription_address(int $subscription_id, string $meta_key): bool
{
    if (!arraysubs_subscription_address_is_corrupt(get_post_meta($subscription_id, $meta_key, true))) {
        return false;
    }

    $rebuilt = array_filter(
        arraysubs_subscription_address_from_parent_order($subscription_id, $meta_key),
        static fn($value) => '' !== $value
    );

    if (empty($rebuilt)) {
        return false;
    }

    return arraysubs_save_subscription_address($subscription_id, $meta_key, $rebuilt);
}
