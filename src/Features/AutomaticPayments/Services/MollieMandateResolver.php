<?php

/**
 * Mollie Mandate Resolver
 *
 * A Mollie recurring payment is only possible against a customer that holds a
 * valid mandate. Mollie also rotates mandates — an iDEAL or Bancontact first
 * payment produces a SEPA Direct Debit mandate with a different ID — so the
 * stored mandate is treated as a hint, never as the truth.
 *
 * @package ArraySubs\Features\AutomaticPayments\Services
 */

namespace ArraySubs\Features\AutomaticPayments\Services;

defined('ABSPATH') || exit;

/**
 * Mollie mandate resolver.
 */
class MollieMandateResolver
{
    /**
     * Not auto-loaded: stateless helper.
     *
     * @var bool
     */
    public static $loadable = false;

    /**
     * Resolve a chargeable mandate for a customer.
     *
     * @param MollieApiClient $client            API client.
     * @param string          $customer_id       Mollie customer ID.
     * @param string          $stored_mandate_id Mandate ID we believe is current.
     * @param string          $prefer_method     Mollie method to prefer when several mandates are valid.
     * @return array{status: string, mandate_id: string, method: string, details: array, message: string}
     */
    public static function resolve(MollieApiClient $client, string $customer_id, string $stored_mandate_id, string $prefer_method = ''): array
    {
        $empty = [
            'status'     => 'none',
            'mandate_id' => '',
            'method'     => '',
            'details'    => [],
            'message'    => '',
        ];

        if ('' === $customer_id) {
            $empty['message'] = __('No Mollie customer is linked to this subscription.', 'arraysubs');

            return $empty;
        }

        if ('' !== $stored_mandate_id) {
            $mandate = $client->get('customers/' . rawurlencode($customer_id) . '/mandates/' . rawurlencode($stored_mandate_id));

            if (! is_wp_error($mandate) && 'valid' === (string) ($mandate['status'] ?? '')) {
                return [
                    'status'     => 'valid',
                    'mandate_id' => (string) ($mandate['id'] ?? $stored_mandate_id),
                    'method'     => (string) ($mandate['method'] ?? ''),
                    'details'    => is_array($mandate['details'] ?? null) ? $mandate['details'] : [],
                    'message'    => '',
                ];
            }

            if (is_wp_error($mandate)) {
                $error_data = (array) $mandate->get_error_data();

                // Anything other than "this mandate is gone" is a transport or
                // credential problem, and must not be reported as "customer has
                // no mandate" — that would stop renewals permanently.
                if (404 !== (int) ($error_data['status'] ?? 0)) {
                    return [
                        'status'     => 'error',
                        'mandate_id' => '',
                        'method'     => '',
                        'details'    => [],
                        'message'    => $mandate->get_error_message(),
                    ];
                }
            }
        }

        $mandates = $client->get('customers/' . rawurlencode($customer_id) . '/mandates', ['limit' => 50]);

        if (is_wp_error($mandates)) {
            return [
                'status'     => 'error',
                'mandate_id' => '',
                'method'     => '',
                'details'    => [],
                'message'    => $mandates->get_error_message(),
            ];
        }

        $list     = $mandates['_embedded']['mandates'] ?? [];
        $fallback = null;

        if (is_array($list)) {
            foreach ($list as $mandate) {
                if (! is_array($mandate) || 'valid' !== (string) ($mandate['status'] ?? '')) {
                    continue;
                }

                $method = (string) ($mandate['method'] ?? '');

                if ('' !== $prefer_method && $method === $prefer_method) {
                    return [
                        'status'     => 'valid',
                        'mandate_id' => (string) ($mandate['id'] ?? ''),
                        'method'     => $method,
                        'details'    => is_array($mandate['details'] ?? null) ? $mandate['details'] : [],
                        'message'    => '',
                    ];
                }

                if (null === $fallback) {
                    $fallback = $mandate;
                }
            }
        }

        if (is_array($fallback)) {
            return [
                'status'     => 'valid',
                'mandate_id' => (string) ($fallback['id'] ?? ''),
                'method'     => (string) ($fallback['method'] ?? ''),
                'details'    => is_array($fallback['details'] ?? null) ? $fallback['details'] : [],
                'message'    => '',
            ];
        }

        $empty['message'] = __('The customer has no valid Mollie mandate, so renewals cannot be charged.', 'arraysubs');

        return $empty;
    }

    /**
     * Extract display fields from a mandate details object.
     *
     * @param array  $details Mandate details.
     * @param string $method  Mandate method.
     * @return array{brand: string, last4: string, expiry_month: string, expiry_year: string}
     */
    public static function describe(array $details, string $method): array
    {
        $described = [
            'brand'        => '',
            'last4'        => '',
            'expiry_month' => '',
            'expiry_year'  => '',
        ];

        if ('creditcard' === $method) {
            $described['brand'] = strtolower((string) ($details['cardLabel'] ?? ''));
            // Mollie already returns only the last four digits here.
            $described['last4'] = (string) ($details['cardNumber'] ?? '');

            $expiry = (string) ($details['cardExpiryDate'] ?? '');
            if (preg_match('/^(\d{4})-(\d{2})/', $expiry, $matches)) {
                $described['expiry_year']  = $matches[1];
                $described['expiry_month'] = $matches[2];
            }

            return $described;
        }

        if ('directdebit' === $method) {
            $described['brand'] = 'sepa';
            $account            = (string) ($details['consumerAccount'] ?? '');
            $described['last4'] = '' !== $account ? substr($account, -4) : '';

            return $described;
        }

        $described['brand'] = strtolower($method);

        return $described;
    }
}
