<?php

/**
 * Subscription product helper functions
 *
 * @package ArraySubs\Functions
 */

defined('ABSPATH') || exit;

/**
 * Resolve a mixed product input to a WooCommerce product object.
 *
 * @param int|string|\WC_Product $product Product ID or object.
 * @return \WC_Product|null
 */
function arraysubs_get_wc_product($product): ?\WC_Product
{
    if ($product instanceof \WC_Product) {
        return $product;
    }

    if (is_numeric($product) && function_exists('wc_get_product')) {
        $product = wc_get_product($product);
    }

    return $product instanceof \WC_Product ? $product : null;
}

/**
 * Resolve the current single-product page product without trusting globals blindly.
 *
 * @return \WC_Product|null
 */
function arraysubs_get_current_product(): ?\WC_Product
{
    global $product;

    $current_product = arraysubs_get_wc_product($product);

    if ($current_product instanceof \WC_Product) {
        return $current_product;
    }

    if (!function_exists('is_product') || !is_product()) {
        return null;
    }

    $product_id = (int) get_queried_object_id();

    if ($product_id <= 0) {
        return null;
    }

    return arraysubs_get_wc_product($product_id);
}

/**
 * Check if a product is a subscription
 *
 * @param int|\WC_Product $product Product ID or object
 * @return bool True if subscription product
 */
function arraysubs_is_subscription_product($product): bool
{
    $product = arraysubs_get_wc_product($product);

    if (!$product instanceof \WC_Product) {
        return false;
    }

    $product_id = $product->get_id();
    $is_subscription = get_post_meta($product_id, '_is_subscription', true);

    return $is_subscription === 'yes';
}

/**
 * Whether a product should show its configured duration separately on the storefront.
 *
 * Extensions may provide customer-selected terms in their own controls instead.
 * This display decision never changes the product's actual billing data.
 *
 * @param int|\WC_Product $product Product ID or object.
 * @return bool
 */
function arraysubs_should_show_configured_subscription_length($product): bool
{
    $product = arraysubs_get_wc_product($product);

    if (!$product instanceof \WC_Product) {
        return false;
    }

    return (bool) apply_filters('arraysubs_show_configured_subscription_length', true, $product);
}

/**
 * Get subscription product data
 *
 * @param int|\WC_Product $product Product ID or object
 * @return array|null Subscription data or null
 */
function arraysubs_get_product_subscription_data($product): ?array
{
    $product = arraysubs_get_wc_product($product);

    if (!$product instanceof \WC_Product || !arraysubs_is_subscription_product($product)) {
        return null;
    }

    $product_id = $product->get_id();

    // Use WooCommerce's get_price() which automatically returns:
    // - Sale price if currently on sale (respects sale schedule dates)
    // - Regular price otherwise
    $price = $product->get_price();

    $period = get_post_meta($product_id, '_subscription_period', true) ?: 'month';
    $interval = (int) get_post_meta($product_id, '_subscription_interval', true) ?: 1;
    $length = (int) get_post_meta($product_id, '_subscription_length', true) ?: 0;
    $has_different_renewal_price = \ArraySubs\Features\MainAdmin\REST\LicenseController::status()
        && get_post_meta($product_id, '_enable_renewal_price', true) === 'yes';

    if ($period === 'lifetime') {
        $interval = 1;
        $length = 0;
        $has_different_renewal_price = false;
    }

    $data = [
        'product_id'           => $product_id,
        'price'                => $price,
        'period'               => $period,
        'interval'             => $interval,
        'length'               => $length,
        'trial_length'         => (int) get_post_meta($product_id, '_trial_length', true) ?: 0,
        'trial_period'                  => get_post_meta($product_id, '_trial_period', true) ?: 'day',
        'signup_fee'                    => (float) get_post_meta($product_id, '_signup_fee', true) ?: 0,
        'enable_different_renewal_price' => $has_different_renewal_price,
        'different_renewal_price'       => get_post_meta($product_id, '_renewal_price', true),
        'different_renewal_price_after' => (int) get_post_meta($product_id, '_renewal_price_after', true) ?: 1,
    ];

    /**
     * Filter the resolved subscription data for a product or variation.
     *
     * Allows pro features to append configuration (e.g. flexible subscription
     * modes) that downstream display and checkout code can consume.
     *
     * @param array       $data    Subscription data.
     * @param \WC_Product $product Product object.
     */
    return apply_filters('arraysubs_product_subscription_data', $data, $product);
}

/**
 * Get subscription data for a cart item, allowing per-item overrides.
 *
 * Starts from the product/variation subscription data and lets features
 * override values (e.g. a customer-chosen billing period or length stored
 * on the cart item by the pro flexible subscription feature).
 *
 * @param array $cart_item Cart item array.
 * @return array|null Subscription data or null.
 */
function arraysubs_get_cart_item_subscription_data(array $cart_item): ?array
{
    $product_id = (int) ($cart_item['product_id'] ?? 0);
    $variation_id = (int) ($cart_item['variation_id'] ?? 0);
    $check_id = $variation_id > 0 ? $variation_id : $product_id;

    if ($check_id <= 0) {
        return null;
    }

    $data = arraysubs_get_product_subscription_data($check_id);

    if (!is_array($data)) {
        return null;
    }

    /**
     * Filter subscription data for a specific cart item.
     *
     * @param array $data      Subscription data derived from the product.
     * @param array $cart_item Cart item array.
     */
    $data = apply_filters('arraysubs_cart_item_subscription_data', $data, $cart_item);

    return is_array($data) ? $data : null;
}

/**
 * Get subscription data for an order item, allowing per-item overrides.
 *
 * Mirrors arraysubs_get_cart_item_subscription_data() for order items so the
 * customer's chosen terms survive after checkout (order display + subscription
 * creation).
 *
 * @param \WC_Order_Item_Product $item  Order item.
 * @param \WC_Order|null         $order Order object when available.
 * @return array|null Subscription data or null.
 */
function arraysubs_get_order_item_subscription_data($item, $order = null): ?array
{
    if (!is_a($item, 'WC_Order_Item_Product')) {
        return null;
    }

    $variation_id = (int) $item->get_variation_id();
    $check_id = $variation_id > 0 ? $variation_id : (int) $item->get_product_id();

    if ($check_id <= 0) {
        return null;
    }

    $data = arraysubs_get_product_subscription_data($check_id);

    if (!is_array($data)) {
        return null;
    }

    /**
     * Filter subscription data for a specific order item.
     *
     * @param array                  $data  Subscription data derived from the product.
     * @param \WC_Order_Item_Product $item  Order item.
     * @param \WC_Order|null         $order Order object when available.
     */
    $data = apply_filters('arraysubs_order_item_subscription_data', $data, $item, $order);

    return is_array($data) ? $data : null;
}

/**
 * Check whether a subscription product includes a free trial.
 *
 * @param int|\WC_Product $product Product ID or object.
 * @return bool
 */
function arraysubs_product_has_free_trial($product): bool
{
    $data = arraysubs_get_product_subscription_data($product);

    return is_array($data)
        && !empty($data['trial_length'])
        && (int) $data['trial_length'] > 0;
}

/**
 * Get subscription price for display
 *
 * @param int|\WC_Product $product Product ID or object
 * @param bool            $include_schedule Include billing schedule
 * @return string Formatted price string
 */
function arraysubs_get_product_price_html($product, bool $include_schedule = true): string
{
    $product = arraysubs_get_wc_product($product);

    if (!$product instanceof \WC_Product || !arraysubs_is_subscription_product($product)) {
        return '';
    }

    $data = arraysubs_get_product_subscription_data($product);

    if (!$data) {
        return '';
    }

    $price_html = wc_price($data['price']);

    if ($include_schedule && ($data['period'] ?? '') !== 'lifetime') {
        $schedule = arraysubs_get_billing_price_suffix((int) $data['interval'], (string) $data['period']);
        $price_html .= ' / ' . esc_html($schedule);
    }

    return $price_html;
}

/**
 * Get the compact billing suffix used beside storefront prices.
 *
 * @param int    $interval Billing interval.
 * @param string $period   Billing period.
 * @return string
 */
function arraysubs_get_billing_price_suffix(int $interval, string $period): string
{
    $interval = max(1, $interval);

    $period_labels = [
        'day'   => _n('day', 'days', $interval, 'arraysubs'),
        'week'  => _n('week', 'weeks', $interval, 'arraysubs'),
        'month' => _n('month', 'months', $interval, 'arraysubs'),
        'year'  => _n('year', 'years', $interval, 'arraysubs'),
    ];

    $period_label = $period_labels[$period] ?? $period;

    if (1 === $interval) {
        return $period_label;
    }

    return sprintf(
        /* translators: 1: billing interval number, 2: billing period label. */
        __('%1$d %2$s', 'arraysubs'),
        $interval,
        $period_label
    );
}

/**
 * Get all subscription products
 *
 * @param array $args Query arguments
 * @return array Array of WC_Product objects
 */
function arraysubs_get_subscription_products(array $args = []): array
{
    $defaults = [
        'is_subscription' => true,
        'limit'           => -1,
        'status'          => 'publish',
        'return'          => 'objects',
    ];

    $args = wp_parse_args($args, $defaults);

    return wc_get_products($args);
}

/**
 * Whether a subscription product exists, including drafts and variations.
 *
 * Trash and auto-drafts do not count as a created subscription product.
 *
 * @return bool
 */
function arraysubs_has_subscription_products(): bool
{
    return !empty(arraysubs_get_subscription_products([
        'limit'  => 1,
        'return' => 'ids',
        'status' => ['publish', 'draft', 'pending', 'private', 'future'],
        'type'   => array_merge(array_keys(wc_get_product_types()), ['variation']),
    ]));
}

/**
 * Whether the store has more than one published subscription product.
 *
 * Count parent products only, so variations do not count as separate products.
 *
 * @return bool
 */
function arraysubs_has_multiple_published_subscription_products(): bool
{
    return count(arraysubs_get_subscription_products([
        'limit'  => 2,
        'return' => 'ids',
        'status' => 'publish',
        'type'   => array_keys(wc_get_product_types()),
    ])) > 1;
}

/**
 * Get subscription term description for display
 *
 * @param int|\WC_Product $product Product ID or object
 * @return string Term description
 */
function arraysubs_get_product_term_description($product): string
{
    $product = arraysubs_get_wc_product($product);

    if (!$product instanceof \WC_Product || !arraysubs_is_subscription_product($product)) {
        return '';
    }

    $data = arraysubs_get_product_subscription_data($product);

    if (!$data) {
        return '';
    }

    if (($data['period'] ?? '') === 'lifetime') {
        return wc_price($data['price']);
    }

    $schedule = arraysubs_get_billing_schedule_string($data['interval'], $data['period']);
    $schedule_phrase = arraysubs_get_billing_schedule_phrase($data['interval'], $data['period']);

    // A trial that changes to another plan when it ends is never charged for
    // the plan being tried; the subscription takes the target plan's length.
    $downgrade_target = \ArraySubs\Features\SubscriptionProducts\Services\CartSummary::trialDowngradeTarget($data);
    $length_data = $downgrade_target ? (arraysubs_get_product_subscription_data($downgrade_target) ?: $data) : $data;

    // Build description based on pricing configuration
    if (null !== $downgrade_target) {
        $description = \ArraySubs\Features\SubscriptionProducts\Services\CartSummary::trialThenChanges($data, $downgrade_target);
    } elseif ($data['enable_different_renewal_price'] && !empty($data['different_renewal_price'])) {
        // Different renewal price after X payments
        if ($data['different_renewal_price_after'] > 1) {
            $description = sprintf(
                /* translators: %1$s: price, %2$s: billing schedule, %3$d: number of payments, %4$s: renewal price */
                __('%1$s %2$s for the first %3$d payments, then %4$s %2$s', 'arraysubs'),
                wc_price($data['price']),
                $schedule_phrase,
                $data['different_renewal_price_after'],
                wc_price($data['different_renewal_price'])
            );
        } else {
            /* translators: 1: initial payment amount, 2: renewal price amount, 3: billing cycle frequency */
            $description = sprintf(
                /* translators: 1: initial payment amount, 2: renewal price amount, 3: billing cycle frequency */
                __('First payment: %1$s, then %2$s %3$s', 'arraysubs'),
                wc_price($data['price']),
                wc_price($data['different_renewal_price']),
                $schedule_phrase
            );
        }
    } else {
        /* translators: 1: subscription price amount, 2: billing cycle frequency */
        $description = sprintf(
            /* translators: 1: subscription price amount, 2: billing cycle frequency */
            __('%1$s %2$s', 'arraysubs'),
            wc_price($data['price']),
            $schedule
        );
    }

    // Add signup fee if exists
    if ($data['signup_fee'] > 0) {
        /* translators: %s: one-time signup fee amount charged at purchase */
        $description .= ' ' . sprintf(
            /* translators: %s: one-time signup fee amount charged at purchase */
            __('+ %s signup fee', 'arraysubs'),
            wc_price($data['signup_fee'])
        );
    }

    // Add trial if exists
    if (null === $downgrade_target && $data['trial_length'] > 0) {
        $trial_schedule = arraysubs_get_duration_string($data['trial_length'], $data['trial_period']);
        /* translators: %s: trial period duration (e.g., "7 days", "1 month") */
        $description .= ' ' . sprintf(
            /* translators: %s: trial period duration (e.g., "7 days", "1 month") */
            __('(%s free trial)', 'arraysubs'),
            $trial_schedule
        );
    }

    // Add length if finite
    if ($length_data['length'] > 0) {
        /* translators: %d: total number of billing cycles for subscription duration */
        $length_text = sprintf(
            /* translators: %d: total number of billing cycles for subscription duration */
            _n('%d billing cycle', '%d billing cycles', (int) $length_data['length'], 'arraysubs'),
            (int) $length_data['length']
        );
        $description .= ' - ' . $length_text;
    }

    return $description;
}

/**
 * Calculate subscription end date
 *
 * @param string $start_date Start date (Y-m-d H:i:s)
 * @param int    $length     Subscription length (billing cycles)
 * @param int    $interval   Billing interval
 * @param string $period     Billing period (day|week|month|year)
 * @return string|null End date (Y-m-d H:i:s) or null if unlimited
 */
function arraysubs_calculate_subscription_end_date(string $start_date, int $length, int $interval, string $period): ?string
{
    if ($length <= 0) {
        return null; // Unlimited
    }

    $date = new \DateTime($start_date);
    $total_periods = $length * $interval;

    switch ($period) {
        case 'day':
            $date->modify("+{$total_periods} days");
            break;
        case 'week':
            $date->modify("+{$total_periods} weeks");
            break;
        case 'month':
            $date->modify("+{$total_periods} months");
            break;
        case 'year':
            $date->modify("+{$total_periods} years");
            break;
    }

    return $date->format('Y-m-d H:i:s');
}

/**
 * Check if product has variations with subscriptions
 *
 * @param int|\WC_Product $product Product ID or object
 * @return bool True if has subscription variations
 */
function arraysubs_has_subscription_variations($product): bool
{
    $product = arraysubs_get_wc_product($product);

    if (!$product instanceof \WC_Product || $product->get_type() !== 'variable') {
        return false;
    }

    $variations = $product->get_available_variations();

    foreach ($variations as $variation) {
        if (arraysubs_is_subscription_product($variation['variation_id'])) {
            return true;
        }
    }

    return false;
}

/**
 * Product types that own the subscription engine meta.
 *
 * Types registered here price and schedule themselves at runtime (Subscription
 * Box, Subscription Bundle), so the generic simple/variable subscription rules
 * do not apply to them. Features that register such a type must add its slug.
 *
 * @return string[] Registered product type slugs.
 */
function arraysubs_get_subscription_engine_owner_product_types(): array
{
    /**
     * Filter the product types that own the subscription engine meta.
     *
     * @param string[] $types Product type slugs.
     */
    $types = apply_filters('arraysubs_subscription_engine_owner_product_types', []);

    return array_values(array_unique(array_filter(array_map('sanitize_key', (array) $types))));
}

/**
 * Whether the current request refused to save this product or variation.
 *
 * Savers that run after the core subscription saver (pro product modules, the
 * Paddle catalogue sync) must stand down when validation blocked the save,
 * otherwise the object ends up half written.
 *
 * @param int $object_id Product or variation ID.
 * @return bool
 */
function arraysubs_is_blocked_product_save(int $object_id): bool
{
    if (!class_exists('\ArraySubs\Features\SubscriptionProducts\Services\BlockedSaveState')) {
        return false;
    }

    return \ArraySubs\Features\SubscriptionProducts\Services\BlockedSaveState::isBlocked($object_id);
}
