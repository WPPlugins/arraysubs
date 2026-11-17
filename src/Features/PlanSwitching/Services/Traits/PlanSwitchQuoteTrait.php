<?php

/**
 * Plan Switch Quote Trait
 *
 * Split from PlanManager.php — verbatim method moves only, no logic changes.
 *
 * @package ArraySubs\Features\PlanSwitching\Services\Traits
 */

namespace ArraySubs\Features\PlanSwitching\Services\Traits;

defined('ABSPATH') || exit;


trait PlanSwitchQuoteTrait
{
    /**
     * Build an opaque, user-bound quote for one server-side proration result.
     *
     * The browser only echoes this token. It never supplies an amount used for
     * settlement, and any change to the signed payload invalidates the token.
     *
     * @param array $proration Server-side proration result.
     * @return string Signed quote token, or an empty string on encoding failure.
     */
    public static function createProrationQuote(array $proration): string
    {
        $issued_at = current_time('timestamp', true);
        $payload = [
            'version' => self::SWITCH_QUOTE_VERSION,
            'user_id' => get_current_user_id(),
            'issued_at' => $issued_at,
            'expires_at' => $issued_at + self::SWITCH_QUOTE_TTL,
            'terms' => self::buildProrationQuoteTerms($proration),
        ];
        $encoded_payload = self::encodeProrationQuotePayload($payload);

        if ('' === $encoded_payload) {
            return '';
        }

        return $encoded_payload . '.' . self::signProrationQuotePayload($encoded_payload);
    }

    /**
     * Verify a browser-echoed quote against the current server-side proration.
     *
     * @param mixed $quote             Browser-echoed signed quote token.
     * @param array $current_proration Fresh server-side proration result.
     * @return true|\WP_Error True when the quote is authentic, current, and exact.
     */
    public static function validateProrationQuote($quote, array $current_proration)
    {
        if (!is_string($quote) || strlen($quote) > 8192) {
            return new \WP_Error(
                'plan_switch_quote_invalid',
                __('The plan-switch quote is invalid.', 'arraysubs')
            );
        }

        $parts = explode('.', $quote, 2);
        if (
            count($parts) !== 2
            || 1 !== preg_match('/^[A-Za-z0-9_-]+$/D', $parts[0])
            || 1 !== preg_match('/^[a-f0-9]{64}$/D', $parts[1])
            || !hash_equals(self::signProrationQuotePayload($parts[0]), $parts[1])
        ) {
            return new \WP_Error(
                'plan_switch_quote_invalid',
                __('The plan-switch quote is invalid.', 'arraysubs')
            );
        }

        $payload = self::decodeProrationQuotePayload($parts[0]);
        if (
            !is_array($payload)
            || !is_int($payload['version'] ?? null)
            || self::SWITCH_QUOTE_VERSION !== $payload['version']
            || !is_int($payload['user_id'] ?? null)
            || get_current_user_id() !== $payload['user_id']
            || !is_int($payload['issued_at'] ?? null)
            || !is_int($payload['expires_at'] ?? null)
            || $payload['issued_at'] <= 0
            || $payload['expires_at'] !== $payload['issued_at'] + self::SWITCH_QUOTE_TTL
            || !is_array($payload['terms'] ?? null)
        ) {
            return new \WP_Error(
                'plan_switch_quote_invalid',
                __('The plan-switch quote is invalid.', 'arraysubs')
            );
        }

        $now = current_time('timestamp', true);
        if ($payload['issued_at'] > $now + MINUTE_IN_SECONDS || $payload['expires_at'] < $now) {
            return new \WP_Error(
                'plan_switch_quote_expired',
                __('The plan-switch quote has expired.', 'arraysubs')
            );
        }

        if (!self::prorationQuoteTermsMatch($payload['terms'], $current_proration)) {
            return new \WP_Error(
                'plan_switch_quote_changed',
                __('The plan-switch price or terms changed.', 'arraysubs')
            );
        }

        return true;
    }

    /**
     * Build the customer-visible and settlement-relevant terms of a quote.
     *
     * Exact observation timestamps and calculated cycle dates are deliberately
     * excluded. They are not displayed in the portal and would make a quote
     * expire every second. The current cycle boundary, identities, quantities,
     * billing terms, prices, and every immediate amount remain authenticated.
     *
     * @param array $proration Server-side proration result.
     * @return array Canonical quote terms.
     */
    private static function buildProrationQuoteTerms(array $proration): array
    {
        $price_decimals = max(0, min(8, (int) wc_get_price_decimals()));
        $current_plan = is_array($proration['current_plan'] ?? null)
            ? $proration['current_plan']
            : [];
        $new_plan = is_array($proration['new_plan'] ?? null)
            ? $proration['new_plan']
            : [];

        return [
            'subscription_id' => absint($proration['subscription_id'] ?? 0),
            'current_product_id' => absint($proration['current_product_id'] ?? 0),
            'new_product_id' => absint($proration['new_product_id'] ?? 0),
            'switch_type' => sanitize_key((string) ($proration['switch_type'] ?? '')),
            'proration_type' => sanitize_key((string) ($proration['proration_type'] ?? '')),
            'credit_supported' => !empty($proration['credit_supported']),
            'credit_policy' => sanitize_key((string) ($proration['credit_policy'] ?? '')),
            'currency' => strtoupper(sanitize_text_field((string) ($proration['currency'] ?? ''))),
            'value_basis' => sanitize_key((string) ($proration['value_basis'] ?? '')),
            'quantity' => absint($proration['quantity'] ?? 0),
            'price_decimals' => $price_decimals,
            'current_cycle_end' => sanitize_text_field((string) ($proration['next_payment_date'] ?? '')),
            'current_plan' => [
                'price' => self::normalizeContractAmount($current_plan['price'] ?? 0, $price_decimals),
                'quantity' => absint($current_plan['quantity'] ?? 0),
                'billing_period' => sanitize_key((string) ($current_plan['billing_period'] ?? '')),
                'billing_interval' => absint($current_plan['billing_interval'] ?? 0),
            ],
            'new_plan' => [
                'price' => self::normalizeContractAmount($new_plan['price'] ?? 0, $price_decimals),
                'gross_price' => self::normalizeContractAmount($new_plan['gross_price'] ?? 0, $price_decimals),
                'quantity' => absint($new_plan['quantity'] ?? 0),
                'billing_period' => sanitize_key((string) ($new_plan['billing_period'] ?? '')),
                'billing_interval' => absint($new_plan['billing_interval'] ?? 0),
            ],
            'amounts' => [
                'credit' => self::normalizeContractAmount($proration['credit_amount'] ?? 0, $price_decimals),
                'charge' => self::normalizeContractAmount($proration['charge_amount'] ?? 0, $price_decimals),
                'net' => self::normalizeContractAmount($proration['net_amount'] ?? 0, $price_decimals),
                'refund' => self::normalizeContractAmount($proration['refund_amount'] ?? 0, $price_decimals),
                'switch_fee' => self::normalizeContractAmount($proration['switch_fee'] ?? 0, $price_decimals),
                'new_renewal_price' => self::normalizeContractAmount(
                    $proration['new_renewal_price'] ?? $new_plan['price'] ?? 0,
                    $price_decimals
                ),
            ],
        ];
    }

    /**
     * Compare canonical quote terms to one fresh server-side calculation.
     *
     * @param array $expected_terms    Authenticated or server-owned quote terms.
     * @param array $current_proration Fresh server-side proration result.
     * @return bool Whether every quoted term still matches exactly.
     */
    private static function prorationQuoteTermsMatch(array $expected_terms, array $current_proration): bool
    {
        $expected = self::encodeContractValue($expected_terms);
        $current = self::encodeContractValue(self::buildProrationQuoteTerms($current_proration));

        return '' !== $expected
            && '' !== $current
            && hash_equals($expected, $current);
    }

    /**
     * Encode a quote payload as unpadded base64url.
     *
     * @param array $payload Quote payload.
     * @return string Encoded payload, or an empty string on failure.
     */
    private static function encodeProrationQuotePayload(array $payload): string
    {
        $json = self::encodeContractValue($payload);

        return '' === $json
            ? ''
            : rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
    }

    /**
     * Decode one bounded base64url quote payload.
     *
     * @param string $encoded_payload Encoded quote payload.
     * @return array|null Decoded payload or null when malformed.
     */
    private static function decodeProrationQuotePayload(string $encoded_payload): ?array
    {
        if ('' === $encoded_payload || strlen($encoded_payload) > 8127) {
            return null;
        }

        $padding = strlen($encoded_payload) % 4;
        if ($padding > 0) {
            $encoded_payload .= str_repeat('=', 4 - $padding);
        }

        $json = base64_decode(strtr($encoded_payload, '-_', '+/'), true);
        if (!is_string($json) || '' === $json || strlen($json) > 6144) {
            return null;
        }

        $payload = json_decode($json, true, 16);

        return JSON_ERROR_NONE === json_last_error() && is_array($payload)
            ? $payload
            : null;
    }

    /**
     * Sign an encoded quote payload with an explicit domain separator.
     *
     * @param string $encoded_payload Encoded quote payload.
     * @return string HMAC signature.
     */
    private static function signProrationQuotePayload(string $encoded_payload): string
    {
        return hash_hmac(
            'sha256',
            'arraysubs-plan-switch-quote-v1|' . $encoded_payload,
            wp_salt('auth')
        );
    }
}
