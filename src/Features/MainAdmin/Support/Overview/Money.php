<?php

/**
 * Overview money helpers.
 *
 * Everything the dashboard reports in currency passes through here so a single
 * definition of "what one subscription is worth per month" is shared by MRR,
 * the renewal outlook, and the movement series.
 *
 * @package ArraySubs\Features\MainAdmin\Support\Overview
 */

namespace ArraySubs\Features\MainAdmin\Support\Overview;

defined('ABSPATH') || exit;

class Money
{
    /**
     * Average charges per month for each billing period.
     *
     * Days and weeks use the astronomical year (365.25 / 12 = 30.4375 days per
     * month) rather than 30, so a daily subscription is not quietly under-
     * reported by 1.5% and a weekly one by 0.4%.
     *
     * `lifetime` is deliberately absent: a lifetime deal never renews and
     * therefore contributes nothing to recurring revenue.
     *
     * @var array<string, float>
     */
    public const CHARGES_PER_MONTH = [
        'day'   => 30.4375,
        'week'  => 4.348214285714286,
        'month' => 1.0,
        'year'  => 0.08333333333333333,
    ];

    /**
     * Resolve the amount a single renewal of this subscription will charge.
     *
     * `_recurring_amount` is stored per unit — RecurringBilling multiplies it by
     * `_quantity` when it builds the renewal order — so the quantity has to be
     * applied here too or every multi-seat subscription is under-counted.
     *
     * @param array<string, mixed> $meta Flat subscription meta map.
     * @return float
     */
    public static function renewalAmount(array $meta): float
    {
        $amount = (float) ($meta['_recurring_amount'] ?? 0);

        // A stepped price takes over once the subscription has billed the
        // configured number of cycles, which is what the next charge will use.
        $stepped_enabled = ($meta['_enable_different_renewal_price'] ?? '') === 'yes';

        if ($stepped_enabled && self::steppedPricesApply()) {
            $after     = (int) ($meta['_different_renewal_price_after'] ?? 1);
            $completed = (int) ($meta['_completed_payments'] ?? 0);

            if ($completed >= $after) {
                $amount = (float) ($meta['_different_renewal_price'] ?? 0);
            }
        }

        if ($amount <= 0) {
            $amount = (float) ($meta['_subscription_price'] ?? 0);
        }

        if ($amount <= 0) {
            return 0.0;
        }

        $quantity = (int) ($meta['_quantity'] ?? 1);

        return $amount * ($quantity > 0 ? $quantity : 1);
    }

    /**
     * Whether stepped renewal prices count, which is a licensed Pro feature.
     *
     * Every MRR and renewal figure depends on it, so a cache of those figures
     * must rebuild when it changes.
     *
     * @return bool
     */
    public static function steppedPricesApply(): bool
    {
        return \ArraySubs\Features\MainAdmin\REST\LicenseController::status();
    }

    /**
     * Normalise one subscription to its monthly recurring value.
     *
     * @param array<string, mixed> $meta Flat subscription meta map.
     * @return float Monthly value, or 0.0 when the subscription never renews.
     */
    public static function monthlyValue(array $meta): float
    {
        $period = (string) ($meta['_billing_period'] ?? 'month');

        if (!isset(self::CHARGES_PER_MONTH[$period])) {
            // Lifetime and any unknown period have no recurring value.
            return 0.0;
        }

        return self::toMonthly(
            self::renewalAmount($meta),
            $period,
            (int) ($meta['_billing_interval'] ?? 1)
        );
    }

    /**
     * Normalise one recurring charge to its monthly equivalent.
     *
     * The single conversion every MRR figure uses (Home, member insights and
     * the Pro reports), so a weekly or daily plan is worth the same per month
     * on every screen.
     *
     * @param float  $amount   Amount of one charge.
     * @param string $period   day|week|month|year; lifetime and unknown periods
     *                         are not recurring and return 0.
     * @param int    $interval Billing interval; values below 1 count as 1.
     * @return float
     */
    public static function toMonthly(float $amount, string $period, int $interval): float
    {
        if ($amount <= 0 || !isset(self::CHARGES_PER_MONTH[$period])) {
            return 0.0;
        }

        return $amount * (self::CHARGES_PER_MONTH[$period] / max(1, $interval));
    }

    /**
     * Round a currency figure to the store's decimal precision.
     *
     * @param float $value Raw value.
     * @return float
     */
    public static function round(float $value): float
    {
        $decimals = function_exists('wc_get_price_decimals') ? (int) \wc_get_price_decimals() : 2;

        return round($value, $decimals);
    }

    /**
     * Format a figure as plain currency text (no markup).
     *
     * The dashboard renders these strings directly, so the HTML `wc_price()`
     * produces would show up as escaped tags.
     *
     * @param float $value Amount in the store's base currency.
     * @param bool  $whole Drop the decimal part — used for the large headline
     *                     numbers, which read better without cents.
     * @return string
     */
    public static function format(float $value, bool $whole = false): string
    {
        if (!function_exists('wc_price')) {
            return number_format($value, $whole ? 0 : 2);
        }

        $args = ['decimals' => $whole ? 0 : \wc_get_price_decimals()];

        return html_entity_decode(wp_strip_all_tags(\wc_price($value, $args)));
    }

    /**
     * The store's base currency code.
     *
     * @return string
     */
    public static function currency(): string
    {
        return function_exists('get_woocommerce_currency') ? (string) \get_woocommerce_currency() : 'USD';
    }
}
