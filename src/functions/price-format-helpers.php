<?php

/**
 * Store price format helpers
 *
 * The one list of WooCommerce settings that wc_price() formats amounts with.
 * The admin env (window.arraySubs.env, read by @libs/money) publishes it, and
 * every server cache that holds amounts already formatted keys on its
 * fingerprint, so a price format change never serves amounts in the old one.
 *
 * @package ArraySubs
 */

defined('ABSPATH') || exit;

/**
 * The store's price settings, keyed by their admin env names.
 *
 * The currency symbol and the price format are entity-decoded, ready for
 * script data. Position is WooCommerce's left, right, left_space or right_space.
 *
 * @return array{currencyCode: string, currencySymbol: string, currencyPosition: string, currencyFormat: string, currencyDecimals: int, currencyDecimalSeparator: string, currencyThousandSeparator: string, trimCurrencyZeros: bool}
 */
function arraysubs_get_price_settings(): array
{
    $has_wc = function_exists('get_woocommerce_currency');

    return [
        'currencyCode' => $has_wc ? (string) get_woocommerce_currency() : '',
        'currencySymbol' => $has_wc
            ? html_entity_decode((string) get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8')
            : '',
        'currencyPosition' => (string) get_option('woocommerce_currency_pos', 'left'),
        'currencyFormat' => $has_wc
            ? html_entity_decode((string) get_woocommerce_price_format(), ENT_QUOTES, 'UTF-8')
            : '%1$s%2$s',
        'currencyDecimals' => $has_wc ? (int) wc_get_price_decimals() : 2,
        'currencyDecimalSeparator' => $has_wc ? (string) wc_get_price_decimal_separator() : '.',
        'currencyThousandSeparator' => $has_wc ? (string) wc_get_price_thousand_separator() : ',',
        'trimCurrencyZeros' => (bool) apply_filters('woocommerce_price_trim_zeros', false),
    ];
}

/**
 * Fingerprint of the store's price settings.
 *
 * Add it to the key of any cache that stores wc_price() output, so a currency
 * or price format change rebuilds the cache instead of serving old amounts.
 *
 * @return string
 */
function arraysubs_get_price_settings_scope(): string
{
    return md5((string) wp_json_encode(arraysubs_get_price_settings()));
}
