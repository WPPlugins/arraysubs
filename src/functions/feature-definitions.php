<?php

/**
 * Shared product feature schema.
 *
 * @package ArraySubs
 */

defined('ABSPATH') || exit;

/**
 * Allowed usage reset periods, shared by the product editor and metering API.
 *
 * @return array<string, string>
 */
function arraysubs_get_feature_reset_periods(): array
{
    return [
        'none'          => __('Never (manual reset)', 'arraysubs'),
        'billing_cycle' => __('Billing cycle', 'arraysubs'),
        'day'           => __('Daily', 'arraysubs'),
        'week'          => __('Weekly', 'arraysubs'),
        'month'         => __('Monthly', 'arraysubs'),
        'year'          => __('Yearly', 'arraysubs'),
    ];
}

/**
 * Validate feature rows once for products, variations, templates and imports.
 *
 * @param mixed $features Raw rows.
 * @return array
 */
function arraysubs_sanitize_product_features($features): array
{
    if (!is_array($features)) {
        return [];
    }

    $sanitized = [];
    $names = [];
    $periods = arraysubs_get_feature_reset_periods();

    foreach ($features as $index => $feature) {
        if (!is_array($feature) || !is_scalar($feature['name'] ?? null)) {
            continue;
        }

        $name = trim(sanitize_text_field((string) $feature['name']));
        if ('' === $name || isset($names[$name])) {
            continue;
        }

        $type = in_array($feature['type'] ?? '', ['toggle', 'number', 'text'], true)
            ? $feature['type'] : 'text';
        $value = is_scalar($feature['value'] ?? null)
            ? trim(sanitize_text_field((string) $feature['value'])) : '';

        if ('number' === $type) {
            if (0 === strcasecmp($value, 'unlimited')) {
                $value = 'Unlimited';
            } elseif (!is_numeric($value) || !is_finite((float) $value) || (float) $value < 0) {
                continue;
            }
        } elseif ('toggle' === $type) {
            $value = in_array(strtolower($value), ['yes', 'true', '1', 'on'], true) ? 'Yes' : 'No';
        } elseif ('' === $value) {
            continue;
        }

        $raw_id = $feature['id'] ?? uniqid('feature_');
        $period = is_string($feature['reset_period'] ?? null) ? $feature['reset_period'] : 'none';
        $sanitized[] = [
            'id'           => is_scalar($raw_id) ? sanitize_key((string) $raw_id) : sanitize_key(uniqid('feature_')),
            'name'         => $name,
            'type'         => $type,
            'value'        => $value,
            'enabled'      => !empty($feature['enabled']),
            'order'        => absint($feature['order'] ?? $index),
            'reset_period' => 'number' === $type && isset($periods[$period]) ? $period : 'none',
        ];
        $names[$name] = true;
    }

    return $sanitized;
}
