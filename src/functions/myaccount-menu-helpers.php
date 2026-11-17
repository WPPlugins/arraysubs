<?php

/** Shared required WooCommerce account navigation. */
defined('ABSPATH') || exit;

/** Public URL namespace for ArraySubs-owned and custom account endpoints. */
function arraysubs_prefix_myaccount_endpoint(string $endpoint): string
{
    if ($endpoint === '' || str_starts_with($endpoint, 'as-')) {
        return $endpoint;
    }

    return 'as-' . $endpoint;
}

/**
 * Default labels for account items that cannot be hidden or removed.
 *
 * @return array<string, string>
 */
function arraysubs_get_required_myaccount_menu_items(): array
{
    return [
        'orders' => __('Orders', 'woocommerce'),
        'subscriptions' => __('Subscriptions', 'arraysubs'),
    ];
}

/**
 * Restore required items after menu filters, preserving configured positions.
 *
 * The editor can supply its saved order so a restored item returns to the
 * position chosen by the merchant rather than resetting their arrangement.
 *
 * @param array $items Filtered account menu, keyed by endpoint.
 * @return array
 */
function arraysubs_ensure_required_myaccount_menu_items(array $items): array
{
    $required = arraysubs_get_required_myaccount_menu_items();
    $labels = apply_filters('arraysubs_required_myaccount_menu_labels', array_intersect_key($items, $required) + $required);
    $labels = is_array($labels) ? $labels : $required;
    $default_order = ['dashboard', 'subscriptions', 'orders', 'downloads', 'edit-address', 'payment-methods', 'edit-account', 'customer-logout'];
    $order = apply_filters('arraysubs_required_myaccount_menu_order', $default_order);
    $order = is_array($order) ? array_values($order) : $default_order;
    $order = array_values(array_unique(array_merge($order, array_keys($required))));
    $use_default_order = $order === $default_order;

    // Reapply default placement even if a later filter moves or removes Dashboard.
    // A saved custom order takes precedence over this default.
    if ($use_default_order) {
        unset($items['subscriptions']);
    }

    foreach ($required as $endpoint => $default_label) {
        $label = isset($labels[$endpoint]) && is_string($labels[$endpoint]) && trim($labels[$endpoint]) !== ''
            ? $labels[$endpoint]
            : $default_label;
        if (array_key_exists($endpoint, $items)) {
            $items[$endpoint] = $label;
            continue;
        }

        $target = array_search($endpoint, $order, true);
        $keys = array_keys($items);
        $position = false;

        if ($endpoint === 'subscriptions' && $use_default_order) {
            $dashboard_position = array_search('dashboard', $keys, true);
            $position = false === $dashboard_position ? 0 : $dashboard_position + 1;
        }

        // Prefer the closest preceding item in the configured order.
        for ($index = $target - 1; false === $position && $index >= 0; --$index) {
            $anchor = array_search($order[$index], $keys, true);
            if (false !== $anchor) {
                $position = $anchor + 1;
                break;
            }
        }

        if (false === $position) {
            for ($index = $target + 1, $count = count($order); $index < $count; ++$index) {
                $anchor = array_search($order[$index], $keys, true);
                if (false !== $anchor) {
                    $position = $anchor;
                    break;
                }
            }
        }

        if (false === $position) {
            $position = array_search('customer-logout', $keys, true);
            $position = false === $position ? count($items) : $position;
        }

        $items = array_slice($items, 0, $position, true)
            + [$endpoint => $label]
            + array_slice($items, $position, null, true);
    }

    return $items;
}
