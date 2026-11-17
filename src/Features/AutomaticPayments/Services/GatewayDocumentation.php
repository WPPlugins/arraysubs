<?php

/**
 * Gateway Documentation
 *
 * Centralized documentation URLs for ArraySubs automatic payment gateways.
 *
 * @package ArraySubs\Features\AutomaticPayments\Services
 */

namespace ArraySubs\Features\AutomaticPayments\Services;

use ArraySubs\Supports\Documentation;

defined('ABSPATH') || exit;

/**
 * Gateway documentation URL helper.
 */
class GatewayDocumentation
{
    /**
     * Gateway documentation URL map.
     *
     * @var array<string, string>
     */
    private const URLS = [
        'arraysubs_paddle'       => Documentation::BASE_URL . 'payments/set-up-paddle-subscriptions/',
        'arraysubs_paypal'       => Documentation::BASE_URL . 'payments/set-up-paypal-subscriptions/',
        'arraysubs_stripe_setup' => Documentation::BASE_URL . 'payments/set-up-stripe-automatic-renewals/',
        'stripe'                 => Documentation::BASE_URL . 'payments/set-up-stripe-automatic-renewals/',
        'mollie'                 => Documentation::BASE_URL . 'payments/set-up-mollie-automatic-renewals/',
    ];

    /**
     * Get a gateway documentation URL.
     *
     * @param string $gateway_id Gateway ID.
     * @return string
     */
    public static function getUrl(string $gateway_id): string
    {
        $urls = (array) apply_filters('arraysubs_gateway_documentation_urls', self::URLS);
        $urls = (array) apply_filters('arraysubspro_gateway_documentation_urls', $urls);

        return isset($urls[$gateway_id]) && is_string($urls[$gateway_id])
            ? $urls[$gateway_id]
            : '';
    }

    /**
     * Get WooCommerce payment provider links for a gateway.
     *
     * @param string $gateway_id Gateway ID.
     * @return array<int, array{_type: string, url: string}>
     */
    public static function getProviderLinks(string $gateway_id): array
    {
        $url = self::getUrl($gateway_id);

        if ('' === $url) {
            return [];
        }

        return [
            [
                '_type' => 'documentation',
                'url'   => $url,
            ],
        ];
    }
}
