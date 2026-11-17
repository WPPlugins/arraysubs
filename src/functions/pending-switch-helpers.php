<?php

/**
 * Pending Switch Helper Functions
 *
 * Stores and retrieves a deferred plan switch ("Apply at Next Renewal").
 * The switch is captured immediately when the customer requests it but
 * is NOT applied to the subscription until the next renewal order is
 * paid. The renewal order itself is built using the target plan, and on
 * payment success the subscription product/entitlement transitions.
 *
 * Storage: a single subscription post meta `_pending_switch` holding a
 * JSON-encoded array. Single key keeps reads cheap and removes the
 * possibility of orphaned partial state.
 *
 * @package ArraySubs
 * @since 1.0.0
 */

defined('ABSPATH') || exit;

/**
 * Recursively sort associative pending-switch arrays for signatures.
 *
 * @param mixed $value Value to canonicalize.
 * @return mixed Canonicalized value.
 */
function arraysubs_canonicalize_pending_switch_value($value)
{
    if (!is_array($value)) {
        return $value;
    }

    $is_list = $value === [] || array_keys($value) === range(0, count($value) - 1);

    if (!$is_list) {
        ksort($value, SORT_STRING);
    }

    foreach ($value as $key => $child) {
        $value[$key] = arraysubs_canonicalize_pending_switch_value($child);
    }

    return $value;
}

/**
 * Canonically encode a pending-switch value for signatures.
 *
 * @param mixed $value Value to encode.
 * @return string Canonical JSON, or an empty string on failure.
 */
function arraysubs_encode_pending_switch_value($value): string
{
    $encoded = wp_json_encode(arraysubs_canonicalize_pending_switch_value($value));

    return is_string($encoded) ? $encoded : '';
}

/**
 * Create the HMAC for an immutable pending-switch snapshot.
 *
 * @param array $payload Pending-switch snapshot without its signature.
 * @return string HMAC signature.
 */
function arraysubs_sign_pending_switch(array $payload): string
{
    unset($payload['signature']);

    return hash_hmac(
        'sha256',
        arraysubs_encode_pending_switch_value($payload),
        wp_salt('auth')
    );
}

/**
 * Normalize a monetary value for a pending-switch snapshot.
 *
 * @param mixed $amount   Amount candidate.
 * @param int   $decimals Decimal precision.
 * @return string|null Normalized amount, or null when invalid.
 */
function arraysubs_normalize_pending_switch_amount($amount, int $decimals): ?string
{
    if (!is_numeric($amount) || !is_finite((float) $amount) || (float) $amount < 0) {
        return null;
    }

    return number_format((float) $amount, max(0, min(8, $decimals)), '.', '');
}

/**
 * Authenticate the structure and HMAC of a pending-switch snapshot.
 *
 * This validates immutable request data only. Use
 * arraysubs_pending_switch_source_matches_subscription() immediately before
 * invoice creation or mutation to authenticate the current source state too.
 *
 * @param int   $subscription_id Subscription post ID.
 * @param array $payload         Pending-switch snapshot.
 * @return true|\WP_Error
 */
function arraysubs_validate_pending_switch_snapshot(int $subscription_id, array $payload)
{
    $required = [
        'version',
        'pending_switch_id',
        'subscription_id',
        'customer_id',
        'customer_email',
        'source_product_id',
        'source_variation_id',
        'source_quantity',
        'source_recurring_amount',
        'source_billing_period',
        'source_billing_interval',
        'target_product_id',
        'target_variation_id',
        'quantity',
        'switch_type',
        'switch_fee',
        'new_price',
        'new_billing_period',
        'new_billing_interval',
        'currency',
        'price_decimals',
        'requested_by',
        'requested_at',
        'effective_renewal_date',
        'signature',
    ];

    if (array_diff($required, array_keys($payload))) {
        return new \WP_Error(
            'pending_switch_snapshot_incomplete',
            __('The pending plan-switch snapshot is incomplete.', 'arraysubs')
        );
    }

    $signature = strtolower(trim((string) $payload['signature']));
    $pending_switch_id = strtolower(trim((string) $payload['pending_switch_id']));
    $currency = strtoupper(trim((string) $payload['currency']));
    $customer_email = strtolower(sanitize_email((string) $payload['customer_email']));
    $price_decimals = absint($payload['price_decimals']);
    $new_price = arraysubs_normalize_pending_switch_amount($payload['new_price'], $price_decimals);
    $switch_fee = arraysubs_normalize_pending_switch_amount($payload['switch_fee'], $price_decimals);
    $source_price = arraysubs_normalize_pending_switch_amount(
        $payload['source_recurring_amount'],
        $price_decimals
    );

    if (
        absint($payload['version']) !== 1
        || absint($payload['subscription_id']) !== $subscription_id
        || (absint($payload['customer_id']) <= 0 && $customer_email === '')
        || absint($payload['source_product_id']) <= 0
        || absint($payload['source_quantity']) <= 0
        || absint($payload['source_billing_interval']) <= 0
        || absint($payload['target_product_id']) <= 0
        || absint($payload['quantity']) <= 0
        || absint($payload['new_billing_interval']) <= 0
        || $price_decimals > 8
        || !in_array(sanitize_key((string) $payload['switch_type']), ['upgrade', 'downgrade', 'crossgrade'], true)
        || sanitize_key((string) $payload['source_billing_period']) === ''
        || sanitize_key((string) $payload['new_billing_period']) === ''
        || preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/D', $pending_switch_id) !== 1
        || preg_match('/^[a-f0-9]{64}$/D', $signature) !== 1
        || preg_match('/^[A-Z]{3}$/D', $currency) !== 1
        || $new_price === null
        || $switch_fee === null
        || $source_price === null
        || !hash_equals($new_price, (string) $payload['new_price'])
        || !hash_equals($switch_fee, (string) $payload['switch_fee'])
        || !hash_equals($source_price, (string) $payload['source_recurring_amount'])
        || !hash_equals($pending_switch_id, (string) $payload['pending_switch_id'])
        || !hash_equals($signature, (string) $payload['signature'])
        || !hash_equals($currency, (string) $payload['currency'])
        || !hash_equals($customer_email, (string) $payload['customer_email'])
        || !hash_equals(sanitize_key((string) $payload['switch_type']), (string) $payload['switch_type'])
        || !hash_equals(sanitize_key((string) $payload['source_billing_period']), (string) $payload['source_billing_period'])
        || !hash_equals(sanitize_key((string) $payload['new_billing_period']), (string) $payload['new_billing_period'])
        || !hash_equals(sanitize_text_field((string) $payload['requested_by']), (string) $payload['requested_by'])
        || strtotime((string) $payload['requested_at'] . ' UTC') === false
        || strtotime((string) $payload['effective_renewal_date'] . ' UTC') === false
    ) {
        return new \WP_Error(
            'pending_switch_snapshot_invalid',
            __('The pending plan-switch snapshot is invalid.', 'arraysubs')
        );
    }

    $expected_signature = arraysubs_sign_pending_switch($payload);
    if (!hash_equals($expected_signature, $signature)) {
        return new \WP_Error(
            'pending_switch_signature_invalid',
            __('The pending plan-switch snapshot could not be authenticated.', 'arraysubs')
        );
    }

    return true;
}

/**
 * Verify the frozen source state against the current subscription.
 *
 * @param int   $subscription_id Subscription post ID.
 * @param array $payload         Authenticated pending-switch snapshot.
 * @return true|\WP_Error
 */
function arraysubs_pending_switch_source_matches_subscription(int $subscription_id, array $payload)
{
    $validation = arraysubs_validate_pending_switch_snapshot($subscription_id, $payload);
    if (is_wp_error($validation)) {
        return $validation;
    }

    $subscription = arraysubs_get_subscription($subscription_id);
    if (!$subscription instanceof \WP_Post) {
        return new \WP_Error(
            'pending_switch_subscription_missing',
            __('The pending plan-switch subscription no longer exists.', 'arraysubs')
        );
    }

    $price_decimals = absint($payload['price_decimals']);
    $current_currency = strtoupper((string) (
        get_post_meta($subscription_id, '_currency', true) ?: get_woocommerce_currency()
    ));
    $current_recurring = arraysubs_normalize_pending_switch_amount(
        get_post_meta($subscription_id, '_recurring_amount', true),
        $price_decimals
    );
    $current_customer_email = strtolower(sanitize_email((string) get_post_meta(
        $subscription_id,
        '_customer_email',
        true
    )));

    if (
        absint(get_post_meta($subscription_id, '_customer_id', true)) !== absint($payload['customer_id'])
        || !hash_equals($current_customer_email, (string) $payload['customer_email'])
        || absint(get_post_meta($subscription_id, '_product_id', true)) !== absint($payload['source_product_id'])
        || absint(get_post_meta($subscription_id, '_variation_id', true)) !== absint($payload['source_variation_id'])
        || max(1, absint(get_post_meta($subscription_id, '_quantity', true))) !== absint($payload['source_quantity'])
        || !hash_equals($current_currency, (string) $payload['currency'])
        || $current_recurring === null
        || !hash_equals($current_recurring, (string) $payload['source_recurring_amount'])
        || !hash_equals(
            sanitize_key((string) get_post_meta($subscription_id, '_billing_period', true)),
            (string) $payload['source_billing_period']
        )
        || max(1, absint(get_post_meta($subscription_id, '_billing_interval', true))) !== absint($payload['source_billing_interval'])
        || !hash_equals(
            (string) get_post_meta($subscription_id, '_next_payment_date', true),
            (string) $payload['effective_renewal_date']
        )
        || !in_array($subscription->post_status, ['arraysubs-active', 'arraysubs-trial', 'arraysubs-on-hold'], true)
    ) {
        return new \WP_Error(
            'pending_switch_source_changed',
            __('The subscription changed after this pending plan switch was requested.', 'arraysubs')
        );
    }

    return true;
}

/**
 * Check whether two authenticated snapshots identify the same request.
 *
 * @param array $first  First snapshot.
 * @param array $second Second snapshot.
 * @return bool
 */
function arraysubs_pending_switch_snapshots_match(array $first, array $second): bool
{
    $first_id = strtolower(trim((string) ($first['pending_switch_id'] ?? '')));
    $second_id = strtolower(trim((string) ($second['pending_switch_id'] ?? '')));
    $first_signature = strtolower(trim((string) ($first['signature'] ?? '')));
    $second_signature = strtolower(trim((string) ($second['signature'] ?? '')));

    return $first_id !== ''
        && $first_signature !== ''
        && hash_equals($first_id, $second_id)
        && hash_equals($first_signature, $second_signature);
}

/**
 * Set (or replace) the pending plan switch for a subscription.
 *
 * The helper can replace an existing payload for administrative/canonical
 * callers, but user-facing controllers must require explicit replacement
 * intent before calling it when a pending switch already exists.
 *
 * @param int   $subscription_id Subscription post ID.
 * @param array $data            Pending-switch data. Required keys:
 *                               - target_product_id (int)
 *                               - target_variation_id (int|0)
 *                               - quantity (int, default 1)
 *                               - switch_type ('upgrade'|'downgrade'|'crossgrade')
 *                               - switch_fee (float, default 0)
 *                               - new_price (float, per-unit recurring price after switch)
 *                               - new_billing_period (string, optional)
 *                               - new_billing_interval (int, optional)
 *                               - requested_by (string, e.g. 'customer' or 'admin:42')
 * @return bool True on success.
 */
function arraysubs_set_pending_switch(int $subscription_id, array $data): bool
{
    if (
        $subscription_id <= 0
        || !function_exists('arraysubs_acquire_subscription_mutation_lock')
        || !class_exists(\ArraySubs\Supports\ActionScheduler::class)
        || !arraysubs_acquire_subscription_mutation_lock($subscription_id)
    ) {
        return false;
    }

    try {
        if (!\ArraySubs\Supports\ActionScheduler::acquireLock(
            \ArraySubs\Supports\ActionScheduler::HOOK_RENEWAL_INVOICE_CREATION,
            [$subscription_id]
        )) {
            return false;
        }

        try {
            $unresolved_order = arraysubs_get_unresolved_pending_switch_renewal_order($subscription_id);
            if ($unresolved_order !== null) {
                return false;
            }

            return arraysubs_store_pending_switch_snapshot($subscription_id, $data);
        } finally {
            \ArraySubs\Supports\ActionScheduler::releaseLock(
                \ArraySubs\Supports\ActionScheduler::HOOK_RENEWAL_INVOICE_CREATION,
                [$subscription_id]
            );
        }
    } finally {
        arraysubs_release_subscription_mutation_lock($subscription_id);
    }
}

/**
 * Build and persist a signed pending-switch snapshot while lifecycle locks are held.
 *
 * @param int   $subscription_id Subscription post ID.
 * @param array $data            Validated caller input.
 * @return bool True on success.
 */
function arraysubs_store_pending_switch_snapshot(int $subscription_id, array $data): bool
{
    if ($subscription_id <= 0) {
        return false;
    }

    $subscription = arraysubs_get_subscription($subscription_id);
    if (!$subscription instanceof \WP_Post) {
        return false;
    }

    $source_product_id = absint(get_post_meta($subscription_id, '_product_id', true));
    $source_variation_id = absint(get_post_meta($subscription_id, '_variation_id', true));
    $source_quantity = max(1, absint(get_post_meta($subscription_id, '_quantity', true)));
    $source_billing_period = sanitize_key((string) get_post_meta($subscription_id, '_billing_period', true));
    $source_billing_interval = max(1, absint(get_post_meta($subscription_id, '_billing_interval', true)));
    $price_decimals = function_exists('wc_get_price_decimals') ? wc_get_price_decimals() : 2;
    $price_decimals = max(0, min(8, absint($price_decimals)));
    $source_recurring_amount = arraysubs_normalize_pending_switch_amount(
        get_post_meta($subscription_id, '_recurring_amount', true),
        $price_decimals
    );
    $new_price = arraysubs_normalize_pending_switch_amount($data['new_price'] ?? null, $price_decimals);
    $switch_fee = arraysubs_normalize_pending_switch_amount($data['switch_fee'] ?? 0, $price_decimals);
    $target_product_id = isset($data['target_product_id']) ? absint($data['target_product_id']) : 0;
    $target_variation_id = isset($data['target_variation_id']) ? absint($data['target_variation_id']) : 0;
    $target_item_id = $target_variation_id ?: $target_product_id;
    $target_product = $target_item_id > 0 ? wc_get_product($target_item_id) : null;

    if (
        $source_product_id <= 0
        || $source_billing_period === ''
        || $source_recurring_amount === null
        || $new_price === null
        || $switch_fee === null
        || !$target_product instanceof \WC_Product
        || ($target_variation_id > 0 && (
            !$target_product->is_type('variation')
            || absint($target_product->get_parent_id()) !== $target_product_id
        ))
    ) {
        return false;
    }

    $payload = [
        'version'              => 1,
        'pending_switch_id'    => wp_generate_uuid4(),
        'subscription_id'      => $subscription_id,
        'customer_id'          => absint(get_post_meta($subscription_id, '_customer_id', true)),
        'customer_email'       => strtolower(sanitize_email((string) get_post_meta(
            $subscription_id,
            '_customer_email',
            true
        ))),
        'source_product_id'    => $source_product_id,
        'source_variation_id'  => $source_variation_id,
        'source_quantity'      => $source_quantity,
        'source_recurring_amount' => $source_recurring_amount,
        'source_billing_period' => $source_billing_period,
        'source_billing_interval' => $source_billing_interval,
        'target_product_id'    => $target_product_id,
        'target_variation_id'  => $target_variation_id,
        'quantity'             => isset($data['quantity']) ? max(1, absint($data['quantity'])) : 1,
        'switch_type'          => isset($data['switch_type']) ? sanitize_key($data['switch_type']) : '',
        'switch_fee'           => $switch_fee,
        'new_price'            => $new_price,
        'new_billing_period'   => isset($data['new_billing_period']) ? sanitize_key($data['new_billing_period']) : '',
        'new_billing_interval' => isset($data['new_billing_interval']) ? max(1, absint($data['new_billing_interval'])) : 0,
        'currency'             => strtoupper((string) (
            get_post_meta($subscription_id, '_currency', true) ?: get_woocommerce_currency()
        )),
        'price_decimals'       => $price_decimals,
        'requested_by'         => isset($data['requested_by']) ? sanitize_text_field($data['requested_by']) : 'system',
        'requested_at'         => current_time('mysql', true),
        'effective_renewal_date' => (string) get_post_meta($subscription_id, '_next_payment_date', true),
    ];

    $payload['signature'] = arraysubs_sign_pending_switch($payload);

    $validation = arraysubs_validate_pending_switch_snapshot($subscription_id, $payload);
    if (is_wp_error($validation)) {
        return false;
    }

    $encoded = wp_json_encode($payload);
    if (!is_string($encoded) || $encoded === '') {
        return false;
    }

    $previous = arraysubs_get_pending_switch($subscription_id);
    update_post_meta($subscription_id, '_pending_switch', $encoded);

    $stored = arraysubs_get_pending_switch($subscription_id);
    if (!is_array($stored) || !arraysubs_pending_switch_snapshots_match($payload, $stored)) {
        return false;
    }

    $stored_validation = arraysubs_validate_pending_switch_snapshot($subscription_id, $stored);
    if (is_wp_error($stored_validation)) {
        return false;
    }

    /**
     * Fires after a pending switch is stored.
     *
     * @param int   $subscription_id Subscription post ID.
     * @param array $payload         The stored pending-switch payload.
     */
    do_action('arraysubs_pending_switch_set', $subscription_id, $payload, $previous);

    return true;
}

/**
 * Retrieve the pending switch payload, or null if none exists.
 *
 * @param int $subscription_id Subscription post ID.
 * @return array|null
 */
function arraysubs_get_pending_switch(int $subscription_id): ?array
{
    if ($subscription_id <= 0) {
        return null;
    }

    $raw = get_post_meta($subscription_id, '_pending_switch', true);
    if (empty($raw)) {
        return null;
    }

    $decoded = is_string($raw) ? json_decode($raw, true) : $raw;
    return is_array($decoded) ? $decoded : null;
}

/**
 * Clear any pending switch on a subscription.
 *
 * Called when the customer undoes the switch, when the subscription is
 * cancelled (the renewal that would have applied it is gone), or when
 * the switch has been successfully applied at renewal payment.
 *
 * @param int $subscription_id Subscription post ID.
 * @return void
 */
function arraysubs_clear_pending_switch(int $subscription_id, string $reason = 'cleared'): void
{
    if ($subscription_id <= 0) {
        return;
    }

    if (!metadata_exists('post', $subscription_id, '_pending_switch')) {
        return;
    }

    $previous = arraysubs_get_pending_switch($subscription_id);
    if (delete_post_meta($subscription_id, '_pending_switch')) {
        do_action('arraysubs_pending_switch_cleared', $subscription_id, $previous, $reason);
    }
}

/**
 * Clear a pending switch only when it is still the exact signed request.
 *
 * The raw stored value is supplied as the metadata compare value, so a newer
 * request written between the read and delete cannot be removed accidentally.
 *
 * @param int   $subscription_id Subscription post ID.
 * @param array $expected        Expected signed snapshot.
 * @return bool True only when the exact snapshot was deleted.
 */
function arraysubs_clear_pending_switch_if_matches(int $subscription_id, array $expected, string $reason = 'cleared'): bool
{
    if ($subscription_id <= 0) {
        return false;
    }

    $raw = get_post_meta($subscription_id, '_pending_switch', true);
    if (!is_string($raw) || $raw === '') {
        return false;
    }

    $current = json_decode($raw, true);
    if (!is_array($current) || !arraysubs_pending_switch_snapshots_match($expected, $current)) {
        return false;
    }

    $deleted = delete_post_meta($subscription_id, '_pending_switch', $raw);
    if ($deleted) {
        do_action('arraysubs_pending_switch_cleared', $subscription_id, $current, $reason);
    }

    return $deleted;
}

/**
 * Find an unresolved renewal order that freezes the pending-switch decision.
 *
 * Pending/on-hold/failed invoices may still be paid, so changing their plan
 * snapshot would make the order and subscription disagree. A paid order whose
 * fan-out has not completed is included for the same reason. The data-store
 * query is authoritative even when `_pending_renewal_order_id` is missing.
 *
 * @param int $subscription_id Subscription post ID.
 * @return \WC_Order|\WP_Error|null
 */
function arraysubs_get_unresolved_pending_switch_renewal_order(int $subscription_id)
{
    if ($subscription_id <= 0 || !function_exists('wc_get_orders')) {
        return null;
    }

    $orders = wc_get_orders([
        'limit'      => -1,
        'status'     => ['pending', 'on-hold', 'failed', 'processing', 'completed'],
        'orderby'    => 'date',
        'order'      => 'DESC',
        'return'     => 'objects',
        'meta_query' => [
            'relation' => 'AND',
            [
                'key'   => '_is_renewal_order',
                'value' => 'yes',
            ],
            [
                'key'   => '_subscription_id',
                'value' => $subscription_id,
            ],
        ],
    ]);

    $pointer_id = absint(get_post_meta($subscription_id, '_pending_renewal_order_id', true));
    if ($pointer_id > 0) {
        $pointer_order = wc_get_order($pointer_id);
        if ($pointer_order instanceof \WC_Order) {
            $orders[] = $pointer_order;
        }
    }

    $unresolved = [];
    foreach ($orders as $order) {
        if (
            !$order instanceof \WC_Order
            || 'yes' !== $order->get_meta('_is_renewal_order', true)
            || absint($order->get_meta('_subscription_id', true)) !== $subscription_id
            || !$order->has_status(['pending', 'on-hold', 'failed', 'processing', 'completed'])
        ) {
            continue;
        }

        $is_unpaid = $order->has_status(['pending', 'on-hold', 'failed']);
        $is_paid_unprocessed = $order->has_status(['processing', 'completed'])
            && 'yes' !== $order->get_meta('_subscription_payment_processed', true)
            && is_array($order->get_meta('_pending_switch_payload', true));

        if (!$is_unpaid && !$is_paid_unprocessed) {
            continue;
        }

        if (
            function_exists('arraysubs_subscription_matches_order_customer')
            && !arraysubs_subscription_matches_order_customer($order, $subscription_id)
        ) {
            return new \WP_Error(
                'pending_switch_renewal_invoice_invalid',
                __('An unresolved renewal invoice has inconsistent ownership.', 'arraysubs')
            );
        }

        $unresolved[$order->get_id()] = $order;
    }

    if (count($unresolved) > 1) {
        return new \WP_Error(
            'pending_switch_renewal_invoice_ambiguous',
            __('Multiple unresolved renewal invoices prevent changing this pending plan switch.', 'arraysubs')
        );
    }

    return !empty($unresolved) ? reset($unresolved) : null;
}

/**
 * Check whether a subscription has a pending plan switch.
 *
 * @param int $subscription_id Subscription post ID.
 * @return bool
 */
function arraysubs_has_pending_switch(int $subscription_id): bool
{
    return arraysubs_get_pending_switch($subscription_id) !== null;
}

/**
 * Retrieve an enriched pending switch payload for UI and REST responses.
 *
 * @param int $subscription_id Subscription post ID.
 * @return array|null
 */
function arraysubs_get_pending_switch_details(int $subscription_id): ?array
{
    $payload = arraysubs_get_pending_switch($subscription_id);
    if ($payload === null) {
        return null;
    }

    $target_product_id = absint($payload['target_product_id'] ?? 0);
    $target_variation_id = absint($payload['target_variation_id'] ?? 0);
    $target_item_id = $target_variation_id ?: $target_product_id;
    $target_product = $target_item_id > 0 ? wc_get_product($target_item_id) : null;
    $quantity = max(1, absint($payload['quantity'] ?? 1));
    $target_unit_price = isset($payload['new_price']) ? max(0.0, (float) $payload['new_price']) : 0.0;
    $target_line_total = $target_unit_price * $quantity;
    $switch_fee = isset($payload['switch_fee']) ? max(0.0, (float) $payload['switch_fee']) : 0.0;
    $currency = strtoupper((string) ($payload['currency'] ?? (
        get_post_meta($subscription_id, '_currency', true) ?: get_woocommerce_currency()
    )));
    $effective_date = (string) ($payload['effective_renewal_date'] ?? '');

    $can_manage = current_user_can('manage_woocommerce') || current_user_can('manage_options');
    $customer_id = absint(get_post_meta($subscription_id, '_customer_id', true));
    $can_customer_manage = is_user_logged_in() && $customer_id > 0 && $customer_id === get_current_user_id();

    return [
        'raw' => $payload,
        'target_product_id' => $target_product_id,
        'target_variation_id' => $target_variation_id,
        'target_product_name' => $target_product ? arraysubs_get_subscription_product_name($target_product) : __('Unknown plan', 'arraysubs'),
        'quantity' => $quantity,
        'switch_type' => sanitize_key($payload['switch_type'] ?? ''),
        'effective_renewal_date' => $effective_date,
        'effective_renewal_date_display' => $effective_date !== ''
            ? arraysubs_format_date_local($effective_date, get_option('date_format'))
            : __('next renewal', 'arraysubs'),
        'requested_at' => (string) ($payload['requested_at'] ?? ''),
        'requested_at_display' => !empty($payload['requested_at'])
            ? arraysubs_format_date_local((string) $payload['requested_at'], get_option('date_format') . ' ' . get_option('time_format'))
            : '',
        'requested_by' => sanitize_text_field($payload['requested_by'] ?? 'system'),
        'target_unit_price' => $target_unit_price,
        'target_line_total' => $target_line_total,
        'switch_fee_total' => $switch_fee,
        'formatted_unit_price' => wc_price($target_unit_price, ['currency' => $currency]),
        'formatted_line_total' => wc_price($target_line_total, ['currency' => $currency]),
        'formatted_switch_fee' => wc_price($switch_fee, ['currency' => $currency]),
        'can_cancel' => $can_manage || $can_customer_manage,
        'can_replace' => $can_manage || $can_customer_manage,
    ];
}
