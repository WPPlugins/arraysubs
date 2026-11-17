<?php

/**
 * Mollie API Client
 *
 * Thin wp_remote_request wrapper over the Mollie v2 REST API.
 *
 * Deliberately does not use the SDK bundled with the host plugin: that copy is
 * shared process-wide and its version moves with the host plugin, whereas the
 * handful of endpoints we need are stable and trivially expressed over HTTP.
 *
 * @package ArraySubs\Features\AutomaticPayments\Services
 */

namespace ArraySubs\Features\AutomaticPayments\Services;

defined('ABSPATH') || exit;

/**
 * Mollie API client.
 */
class MollieApiClient
{
    /**
     * Not auto-loaded: instantiated per call with an explicit mode.
     *
     * @var bool
     */
    public static $loadable = false;

    /**
     * API base URL. Mollie has a single host; the key prefix selects the mode.
     *
     * @var string
     */
    const BASE_URL = 'https://api.mollie.com/v2';

    /**
     * Currencies Mollie expects with no decimal places.
     *
     * @var array<string>
     */
    const ZERO_DECIMAL_CURRENCIES = ['JPY', 'ISK'];

    /**
     * API key.
     *
     * @var string
     */
    private string $api_key;

    /**
     * Constructor.
     *
     * @param string $api_key Mollie API key.
     */
    public function __construct(string $api_key)
    {
        $this->api_key = $api_key;
    }

    /**
     * Build a client for a given mode.
     *
     * @param string $mode test|live.
     * @return self|null
     */
    public static function forMode(string $mode): ?self
    {
        $api_key = MollieAvailability::getApiKey($mode);
        $client  = '' !== $api_key ? new self($api_key) : null;

        /**
         * Filter the Mollie API client instance for a mode.
         *
         * The seam exists so the delegate's decision-making can be exercised
         * without reaching Mollie — the branches that decide whether a payment
         * happened matter most and are otherwise unreachable in a test.
         *
         * @param self|null $client API client, or null when no key is configured.
         * @param string    $mode   test|live.
         */
        $filtered = apply_filters('arraysubs_mollie_api_client', $client, $mode);

        return $filtered instanceof self ? $filtered : $client;
    }

    /**
     * Whether the client holds a usable key.
     *
     * @return bool
     */
    public function hasKey(): bool
    {
        return '' !== $this->api_key;
    }

    /**
     * Perform a GET request.
     *
     * @param string $path  Path relative to the API base.
     * @param array  $query Query parameters.
     * @return array|\WP_Error
     */
    public function get(string $path, array $query = [])
    {
        return $this->request('GET', $path, [], $query);
    }

    /**
     * Perform a POST request.
     *
     * @param string $path            Path relative to the API base.
     * @param array  $body            Request body.
     * @param string $idempotency_key Optional idempotency key.
     * @return array|\WP_Error
     */
    public function post(string $path, array $body, string $idempotency_key = '')
    {
        $headers = [];

        if ('' !== $idempotency_key) {
            $headers['Idempotency-Key'] = $idempotency_key;
        }

        return $this->request('POST', $path, $body, [], $headers);
    }

    /**
     * Perform a DELETE request.
     *
     * Mollie uses DELETE to revoke a mandate. Deliberately not used anywhere in
     * the cancellation path: a mandate is the customer's standing authorisation
     * and may back several subscriptions, so revoking it is only ever an explicit,
     * confirmed action.
     *
     * @param string $path Path relative to the API base.
     * @return array|\WP_Error
     */
    public function delete(string $path)
    {
        return $this->request('DELETE', $path);
    }

    /**
     * Format an amount for the Mollie API.
     *
     * Mollie requires a JSON string with the currency's exact minor-unit count,
     * a dot decimal separator and no thousands separator. PHP's number_format
     * defaults to a comma thousands separator, which Mollie rejects outright,
     * so the empty separator argument is load-bearing.
     *
     * @param float  $amount   Amount.
     * @param string $currency Currency code.
     * @return string
     */
    public static function formatAmount(float $amount, string $currency): string
    {
        $decimals = in_array(strtoupper($currency), self::ZERO_DECIMAL_CURRENCIES, true) ? 0 : 2;

        return number_format($amount, $decimals, '.', '');
    }

    /**
     * Whether a formatted amount is acceptable to Mollie.
     *
     * @param string $amount Formatted amount.
     * @return bool
     */
    public static function isValidAmount(string $amount): bool
    {
        return 1 === preg_match('/^\d+(\.\d{1,2})?$/', $amount);
    }

    /**
     * Perform an API request.
     *
     * @param string $method  HTTP method.
     * @param string $path    Path relative to the API base.
     * @param array  $body    Request body.
     * @param array  $query   Query parameters.
     * @param array  $headers Extra headers.
     * @return array|\WP_Error
     */
    private function request(string $method, string $path, array $body = [], array $query = [], array $headers = [])
    {
        if ('' === $this->api_key) {
            return new \WP_Error('mollie_missing_key', __('No Mollie API key is configured.', 'arraysubs'));
        }

        $url = self::BASE_URL . '/' . ltrim($path, '/');

        if (! empty($query)) {
            $url = add_query_arg($query, $url);
        }

        $args = [
            'method'      => $method,
            'timeout'     => 25,
            'redirection' => 3,
            'httpversion' => '1.1',
            'sslverify'   => true,
            'headers'     => array_merge(
                [
                    'Authorization' => 'Bearer ' . $this->api_key,
                    'Content-Type'  => 'application/json',
                    'Accept'        => 'application/json',
                    'User-Agent'    => 'ArraySubs/' . (defined('ARRAYSUBS_VERSION') ? ARRAYSUBS_VERSION : '1.0'),
                ],
                $headers
            ),
        ];

        if (! empty($body)) {
            $args['body'] = wp_json_encode($body);
        }

        $response = wp_remote_request($url, $args);

        if (is_wp_error($response)) {
            return $response;
        }

        $status = (int) wp_remote_retrieve_response_code($response);
        $raw    = (string) wp_remote_retrieve_body($response);
        $data   = json_decode($raw, true);

        if (! is_array($data)) {
            $data = [];
        }

        if ($status >= 400) {
            $detail = (string) ($data['detail'] ?? $data['title'] ?? __('Mollie API error.', 'arraysubs'));

            return new \WP_Error(
                'mollie_api_error',
                $detail,
                [
                    'status' => $status,
                    'title'  => (string) ($data['title'] ?? ''),
                    'detail' => $detail,
                    'field'  => (string) ($data['field'] ?? ''),
                ]
            );
        }

        return $data;
    }
}
