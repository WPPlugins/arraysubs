<?php

namespace ArraySubs\Features\QuickProductCreation\Services;

defined('ABSPATH') || exit;

/** Validate the wizard's bounded input before creating a WooCommerce product. */
class ProductSettings
{
    public static function defaults(): array
    {
        return [
            '_subscription_period' => 'month',
            '_subscription_interval' => 1,
            '_subscription_length' => 0,
            '_trial_length' => 0,
            '_trial_period' => 'day',
            '_signup_fee' => '',
            '_enable_renewal_price' => false,
            '_renewal_price' => '',
            '_renewal_price_after' => 1,
        ];
    }

    public static function simple(array $input)
    {
        $values = array_merge(self::defaults(), $input);
        // Ignore values from controls that are inactive in this product configuration.
        $lifetime = 'lifetime' === $values['_subscription_period'];
        $renewal_price = \ArraySubs\Features\MainAdmin\REST\LicenseController::status()
            && self::checked($values['_enable_renewal_price']) && !$lifetime;
        if (!$renewal_price) {
            $values['_renewal_price_after'] = 1;
        }
        if ($lifetime) {
            $values['_subscription_interval'] = 1;
            $values['_subscription_length'] = 0;
            $values['_trial_length'] = 0;
            $values['_trial_period'] = 'day';
        } else {
            if (arraysubs_has_module('FlexibleSubscription') === 1
                && 'full_flexible' === ($values['_arraysubs_subscription_mode'] ?? 'fixed')) {
                $values['_subscription_interval'] = 1;
            }
            if (arraysubs_has_module('FixedPeriodMembership') === 1
                && (arraysubs_has_module('FlexibleSubscription') !== 1
                    || 'fixed' === ($values['_arraysubs_subscription_mode'] ?? 'fixed'))
                && self::checked($values['_arraysubs_fixed_end_date_enabled'] ?? false)) {
                $values['_subscription_length'] = 0;
            }
        }
        $periods = array_keys(arraysubs_get_billing_periods());
        if (!in_array($values['_subscription_period'], $periods, true)
            || !in_array($values['_trial_period'], ['day', 'week', 'month', 'year'], true)) {
            return self::error(__('Choose a valid billing and trial period.', 'arraysubs'));
        }

        $meta = ['_is_subscription' => 'yes'];
        foreach (['_subscription_period', '_trial_period'] as $key) {
            $meta[$key] = $values[$key];
        }
        foreach (['_subscription_interval' => [1, 12], '_subscription_length' => [0, 365], '_trial_length' => [0, 100000], '_renewal_price_after' => [1, 100000]] as $key => $range) {
            $number = filter_var($values[$key], FILTER_VALIDATE_INT, ['options' => ['min_range' => $range[0], 'max_range' => $range[1]]]);
            if (false === $number) {
                return self::error(__('Billing intervals, lengths and trial lengths must be valid whole numbers.', 'arraysubs'));
            }
            $meta[$key] = $number;
        }
        $signup = self::decimal($values['_signup_fee'], true);
        if (is_wp_error($signup)) {
            return $signup;
        }
        $meta['_signup_fee'] = '' === $signup ? '0' : $signup;
        if ($renewal_price) {
            $price = self::decimal($values['_renewal_price']);
            if (is_wp_error($price) || (float) $price <= 0) {
                return self::error(__('A different renewal price must be greater than zero.', 'arraysubs'));
            }
            $meta['_enable_renewal_price'] = 'yes';
            $meta['_renewal_price'] = $price;
        } else {
            unset($meta['_renewal_price_after']);
        }

        // Match the subscription product editor's lifetime normalization.
        if ('lifetime' === $meta['_subscription_period']) {
            $meta['_subscription_interval'] = 1;
            $meta['_subscription_length'] = 0;
            $meta['_trial_length'] = 0;
        }
        return $meta;
    }

    public static function decimal($value, bool $optional = false)
    {
        if ($optional && ('' === $value || null === $value)) {
            return '';
        }
        if (!is_scalar($value) || is_bool($value) || !is_numeric($value) || !is_finite((float) $value) || (float) $value < 0) {
            return self::error(__('Enter a valid non-negative amount.', 'arraysubs'));
        }
        return wc_format_decimal($value, wc_get_price_decimals());
    }

    public static function checked($value): bool
    {
        return in_array($value, [true, 1, '1', 'yes', 'on'], true);
    }

    public static function error(string $message): \WP_Error
    {
        return new \WP_Error('arraysubs_quick_product_invalid', $message, ['status' => 400]);
    }
}
