<?php

/**
 * Stripe Api Trait
 *
 * Split from StripeDelegate.php.
 *
 * @package ArraySubs\Features\AutomaticPayments\Gateways\Stripe\Traits
 */

namespace ArraySubs\Features\AutomaticPayments\Gateways\Stripe\Traits;

defined('ABSPATH') || exit;

use ArraySubs\Features\AutomaticPayments\Services\StripeAvailability;

trait StripeApiTrait
{
    private function stripeRequest(array $params, string $endpoint, string $method = 'POST', string $idempotency_key = '')
    {
        if (! StripeAvailability::isAvailable() || ! class_exists('\WC_Stripe_API')) {
            return new \WP_Error('stripe_unavailable', __('WooCommerce Stripe Gateway is not available.', 'arraysubs'));
        }

        // The official gateway generates a RANDOM uuid idempotency key per
        // call, so a blind retry after a lost response is NOT idempotent.
        // For renewal charges we override it with our deterministic
        // order+sequence key via the gateway's own filter, scoped to exactly
        // this request through the renewal metadata.
        $key_filter = null;
        if ('' !== $idempotency_key && 'POST' === strtoupper($method)) {
            $expected_order_id = (string) ($params['metadata']['order_id'] ?? '');
            $key_filter = static function ($key, $request) use ($idempotency_key, $expected_order_id) {
                $request = (array) $request;
                $metadata = is_array($request['metadata'] ?? null) ? $request['metadata'] : (array) ($request['metadata'] ?? []);
                if (
                    '' !== $expected_order_id
                    && (string) ($metadata['order_id'] ?? '') === $expected_order_id
                    && 'true' === (string) ($metadata['renewal'] ?? '')
                ) {
                    return $idempotency_key;
                }

                return $key;
            };
            add_filter('wc_stripe_idempotency_key', $key_filter, 10, 2);
        }

        try {
            $response = \WC_Stripe_API::request($params, $endpoint, $method);
        } catch (\Throwable $throwable) {
            return new \WP_Error('stripe_exception', $throwable->getMessage());
        } finally {
            if (null !== $key_filter) {
                remove_filter('wc_stripe_idempotency_key', $key_filter, 10);
            }
        }

        return $this->normalizeStripeResponse($response);
    }

    private function stripeRetrieve(string $endpoint)
    {
        if (! StripeAvailability::isAvailable() || ! class_exists('\WC_Stripe_API')) {
            return new \WP_Error('stripe_unavailable', __('WooCommerce Stripe Gateway is not available.', 'arraysubs'));
        }

        try {
            $response = \WC_Stripe_API::retrieve($endpoint);
        } catch (\Throwable $throwable) {
            return new \WP_Error('stripe_exception', $throwable->getMessage());
        }

        return $this->normalizeStripeResponse($response);
    }

    private function normalizeStripeResponse($response)
    {
        if (is_wp_error($response)) {
            return $response;
        }

        // Woo Stripe answers a rejected API key with null instead of an error.
        // Read as an empty object, it would make a stored card look missing.
        if (! is_array($response) && ! is_object($response)) {
            return new \WP_Error(
                'stripe_empty_response',
                __('Stripe returned no data. Check the Stripe API keys.', 'arraysubs')
            );
        }

        $data = $this->objectToArray($response);
        if (! empty($data['error'])) {
            $error = is_array($data['error']) ? $data['error'] : [];
            return new \WP_Error(
                'stripe_api_error',
                (string) ($error['message'] ?? __('Stripe API error.', 'arraysubs')),
                $error
            );
        }

        return $data;
    }

    /**
     * Dispatch a WordPress action.
     *
     * @param string $hook_name Hook name.
     * @param mixed  ...$args   Hook arguments.
     * @return void
     */
    private function doAction(string $hook_name, ...$args): void
    {
        if (! function_exists('do_action')) {
            return;
        }

        call_user_func('do_action', $hook_name, ...$args);
    }

    private function objectToArray($value): array
    {
        if (is_array($value)) {
            $result = [];
            foreach ($value as $key => $child) {
                $result[$key] = (is_array($child) || is_object($child)) ? $this->objectToArray($child) : $child;
            }
            return $result;
        }

        if (is_object($value)) {
            return $this->objectToArray(get_object_vars($value));
        }

        return [];
    }

    private function buildFailure(string $code, string $message, string $transaction_id = '', array $raw = []): array
    {
        return [
            'success'        => false,
            'status'         => 'failed',
            'error_code'     => $code,
            'transaction_id' => $transaction_id,
            'message'        => $message,
            'raw'            => $raw,
        ];
    }

    /**
     * Pick the code that best describes one Stripe payment error.
     *
     * Stripe reports every issuer refusal with the top-level code
     * `card_declined`; the reason is in `decline_code` and the issuer's retry
     * advice in `advice_code`. Classifying the top-level code alone made every
     * decline look permanent, so not one was ever retried.
     *
     * @param array  $error    Stripe error object (or a PaymentIntent's last_payment_error).
     * @param string $fallback Code to use when Stripe sent none.
     * @return string
     */
    private function stripeFailureCode(array $error, string $fallback = 'stripe_api_error'): string
    {
        $code         = sanitize_key((string) ($error['code'] ?? ''));
        $decline_code = sanitize_key((string) ($error['decline_code'] ?? ''));
        $advice_code  = sanitize_key((string) ($error['advice_code'] ?? ''));
        $specific     = '' !== $decline_code ? $decline_code : $code;

        // A failed bank debit carries its reason in the top-level code
        // (insufficient_funds, account_closed) and only a generic decline
        // code beside it.
        if (
            'generic_decline' === $decline_code
            && '' !== $code
            && 'card_declined' !== $code
            && function_exists('arraysubs_classify_payment_failure_reason')
            && 'unknown' !== arraysubs_classify_payment_failure_reason($code)
        ) {
            $specific = $code;
        }

        if ('' === $specific) {
            return '' !== $advice_code ? $advice_code : $fallback;
        }

        if (
            ! function_exists('arraysubs_classify_payment_failure_reason')
            || ! function_exists('arraysubs_is_hard_payment_decline')
        ) {
            return $specific;
        }

        // A decline reason ArraySubs does not know is still an issuer decline.
        // Left as is, Stripe's "Your card was declined." message would make
        // the classifier call it permanent.
        if ('' !== $decline_code && 'unknown' === arraysubs_classify_payment_failure_reason($decline_code)) {
            $specific = 'generic_decline';
        }

        $is_hard = arraysubs_is_hard_payment_decline(arraysubs_classify_payment_failure_reason($specific));

        // The issuer's advice outranks the generic meaning of the decline code.
        if ('do_not_try_again' === $advice_code) {
            return $is_hard ? $specific : 'do_not_try_again';
        }
        if ('confirm_card_data' === $advice_code) {
            return $is_hard ? $specific : 'confirm_card_data';
        }
        if ('try_again_later' === $advice_code && $is_hard) {
            return 'generic_decline';
        }

        return $specific;
    }

    private function buildSyncFailure(string $message): array
    {
        return [
            'success'           => false,
            'message'           => $message,
            'gateway_status'    => '',
            'next_payment_date' => '',
            'payment_method'    => [],
            'recent_charges'    => [],
            'raw'               => [],
        ];
    }

    public static function toSmallestUnit(float $amount, string $currency): int
    {
        if (class_exists('\WC_Stripe_Helper') && method_exists('\WC_Stripe_Helper', 'get_stripe_amount')) {
            return (int) \WC_Stripe_Helper::get_stripe_amount($amount, $currency);
        }

        $currency = strtoupper($currency);
        return in_array($currency, self::zeroDecimalCurrencies(), true)
            ? (int) round($amount)
            : (int) round($amount * 100);
    }

    public static function fromSmallestUnit(int $amount, string $currency): float
    {
        if (class_exists('\WC_Stripe_Helper') && method_exists('\WC_Stripe_Helper', 'convert_from_stripe_amount')) {
            return (float) \WC_Stripe_Helper::convert_from_stripe_amount($amount, $currency);
        }

        $currency = strtoupper($currency);
        return in_array($currency, self::zeroDecimalCurrencies(), true)
            ? (float) $amount
            : round($amount / 100, 2);
    }

    private static function zeroDecimalCurrencies(): array
    {
        return [
            'BIF',
            'CLP',
            'DJF',
            'GNF',
            'JPY',
            'KMF',
            'KRW',
            'MGA',
            'PYG',
            'RWF',
            'UGX',
            'VND',
            'VUV',
            'XAF',
            'XOF',
            'XPF',
        ];
    }
}
