<?php

/**
 * Renewal Sync Gateway Metadata
 *
 * Provides gateway-specific metadata for ArraySubs renewal sync calculations,
 * and opts the gateways ArraySubs schedules itself into synced signup pricing.
 *
 * Renewal Sync prorates (or fully charges) the first payment so the recurring
 * date lands on a shared billing day. That only works when ArraySubs owns the
 * renewal schedule and can charge an arbitrary amount on a date it picks —
 * true for Stripe and Mollie, false for PayPal and Paddle, which bill from
 * their own schedules.
 *
 * @package ArraySubs\Features\AutomaticPayments\Services
 */

namespace ArraySubs\Features\AutomaticPayments\Services;

defined('ABSPATH') || exit;

/**
 * Renewal sync support for ArraySubs-scheduled gateways.
 */
class SubscriptionMethodFilter
{
    /**
     * Enable auto-loading.
     *
     * @var bool
     */
    public static $loadable = true;

    /**
     * Transient prefix for cached Mollie method minimums.
     *
     * @var string
     */
    const MOLLIE_MINIMUM_TRANSIENT_PREFIX = 'arraysubspro_mollie_min_';

    /**
     * Option prefix holding the last minimum Mollie actually reported.
     *
     * Survives transient eviction so a lookup failure can fall back to a real
     * figure instead of "no minimum".
     *
     * @var string
     */
    const MOLLIE_MINIMUM_OPTION_PREFIX = 'arraysubspro_mollie_min_known_';

    /**
     * How long a resolved Mollie minimum stays cached.
     *
     * @var int
     */
    const MOLLIE_MINIMUM_TTL = 12 * HOUR_IN_SECONDS;

    /**
     * How long a failed lookup stays cached, so checkout never hammers the API.
     *
     * @var int
     */
    const MOLLIE_MINIMUM_FAILURE_TTL = 5 * MINUTE_IN_SECONDS;

    /**
     * Constructor.
     */
    public function __construct()
    {
        add_filter('arraysubs_renewal_sync_gateway_minimum_amount', [$this, 'getRenewalSyncStripeMinimumAmount'], 10, 4);
        add_filter('arraysubs_renewal_sync_gateway_minimum_amount', [$this, 'getRenewalSyncMollieMinimumAmount'], 10, 4);
        add_filter('arraysubs_renewal_sync_supported_gateway', [$this, 'allowMollieRenewalSync'], 10, 3);
    }

    /**
     * Opt Mollie into synced renewal signup pricing.
     *
     * Mollie is an ArraySubs-scheduled gateway: the host plugin only takes the
     * checkout payment, and every renewal is a `sequenceType=recurring` charge
     * this plugin sends on its own date for whatever the order total is. A
     * prorated first charge and a shifted first renewal are therefore both
     * honoured, exactly as they are for Stripe.
     *
     * Mollie methods that never produce a reusable mandate simply fall back to
     * manual renewal invoices, which are already sync-supported — so every
     * `mollie_wc_gateway_*` method is safe to allow here.
     *
     * @param bool   $supported  Current support decision.
     * @param string $gateway_id Payment gateway ID.
     * @param mixed  $gateway    Optional gateway object.
     * @return bool
     */
    public function allowMollieRenewalSync(bool $supported, string $gateway_id, $gateway = null): bool
    {
        if ($supported) {
            return true;
        }

        if (! $this->isMollieGatewayId($gateway_id)) {
            return $supported;
        }

        if (! MollieAvailability::isAvailable()) {
            return $supported;
        }

        return true;
    }

    /**
     * Provide Stripe's real minimum charge amount to Renewal Sync.
     *
     * @param float  $minimum_amount Current minimum amount.
     * @param string $gateway_id      Gateway ID.
     * @param string $currency        Currency code.
     * @param mixed  $gateway         Gateway object.
     * @return float
     */
    public function getRenewalSyncStripeMinimumAmount(float $minimum_amount, string $gateway_id, string $currency, $gateway): float
    {
        if (! in_array(sanitize_key($gateway_id), ['stripe', 'arraysubs_stripe'], true)) {
            return $minimum_amount;
        }

        return $this->convertFromStripeAmount(
            $this->getStripeMinimumAmount($currency),
            $currency
        );
    }

    /**
     * Provide Mollie's real minimum charge amount to Renewal Sync.
     *
     * Mollie enforces a per-method minimum that differs by method and by
     * currency, so a heavily prorated first charge can be rejected outright.
     * Renewal Sync lifts the signup charge to this figure instead of letting
     * checkout fail. The value is read from Mollie's own Methods API rather
     * than hard-coded, and cached so checkout does not make a live call.
     *
     * Returning 0.0 means "no minimum known" — Renewal Sync then leaves the
     * prorated amount alone, which is the pre-existing behaviour.
     *
     * @param float  $minimum_amount Current minimum amount.
     * @param string $gateway_id      Gateway ID.
     * @param string $currency        Currency code.
     * @param mixed  $gateway         Gateway object.
     * @return float
     */
    public function getRenewalSyncMollieMinimumAmount(float $minimum_amount, string $gateway_id, string $currency, $gateway): float
    {
        if ($minimum_amount > 0) {
            return $minimum_amount;
        }

        if (! $this->isMollieGatewayId($gateway_id)) {
            return $minimum_amount;
        }

        if (! MollieAvailability::isAvailable()) {
            return $minimum_amount;
        }

        $method   = substr(sanitize_key($gateway_id), strlen(MollieAvailability::GATEWAY_ID_PREFIX));
        $currency = strtoupper('' !== $currency ? $currency : (string) get_woocommerce_currency());

        if ('' === $method || '' === $currency) {
            return $minimum_amount;
        }

        $resolved = $this->getMollieMethodMinimum($method, $currency);

        // Mollie hides a payment method from checkout when the cart total is
        // below that method's floor. A synced signup deliberately prorates the
        // first charge, so a high-floor method can disappear from checkout with
        // nothing said to anyone. Say it in the log at least once per window.
        if ($resolved > 0) {
            $this->warnOnceIfFloorExceedsCart($method, $currency, $resolved);
        }

        return $resolved;
    }

    /**
     * Note in the log when Mollie's floor for a method is above the cart total.
     *
     * Rate-limited to one entry per method/currency per lookup window so a
     * busy checkout cannot flood the payment log.
     *
     * @param string $method   Mollie method ID.
     * @param string $currency Currency code.
     * @param float  $minimum  Resolved minimum.
     * @return void
     */
    private function warnOnceIfFloorExceedsCart(string $method, string $currency, float $minimum): void
    {
        if (! function_exists('WC') || ! WC()->cart || WC()->cart->is_empty()) {
            return;
        }

        $total = (float) WC()->cart->get_total('edit');

        if ($total <= 0 || $total >= $minimum) {
            return;
        }

        $notice_key = self::MOLLIE_MINIMUM_TRANSIENT_PREFIX . 'warned_' . md5($method . '|' . $currency);

        if (false !== get_transient($notice_key)) {
            return;
        }

        set_transient($notice_key, 1, self::MOLLIE_MINIMUM_TTL);

        PaymentLoggingService::log(
            'mollie',
            'warning',
            sprintf(
                'Mollie\'s minimum charge for "%s" (%s %s) is above a Renewal Sync prorated cart total (%s). Mollie hides methods it cannot accept, so this method may not appear at checkout for short first periods.',
                $method,
                number_format($minimum, 2, '.', ''),
                $currency,
                number_format($total, 2, '.', '')
            )
        );
    }

    /**
     * Whether a gateway ID belongs to the Mollie host plugin.
     *
     * @param string $gateway_id Gateway ID.
     * @return bool
     */
    private function isMollieGatewayId(string $gateway_id): bool
    {
        $gateway_id = sanitize_key($gateway_id);

        return '' !== $gateway_id
            && 0 === strpos($gateway_id, MollieAvailability::GATEWAY_ID_PREFIX)
            && strlen($gateway_id) > strlen(MollieAvailability::GATEWAY_ID_PREFIX);
    }

    /**
     * Look up (and cache) a Mollie payment method's minimum amount.
     *
     * @param string $method   Mollie method ID (e.g. `creditcard`).
     * @param string $currency Currency code.
     * @return float Minimum in store currency, or 0.0 when unknown.
     */
    private function getMollieMethodMinimum(string $method, string $currency): float
    {
        $mode        = MollieAvailability::getGlobalMode();
        $signature   = md5($mode . '|' . $method . '|' . $currency);
        $cache_key   = self::MOLLIE_MINIMUM_TRANSIENT_PREFIX . $signature;
        $memory_key  = self::MOLLIE_MINIMUM_OPTION_PREFIX . $signature;
        $cached      = get_transient($cache_key);

        if (false !== $cached) {
            return (float) $cached;
        }

        $api_key = MollieAvailability::getApiKey($mode);
        if ('' === $api_key) {
            return $this->rememberMinimumLookupFailure(
                $cache_key,
                $memory_key,
                $method,
                sprintf('No Mollie API key is stored for %s mode.', $mode)
            );
        }

        $client   = new MollieApiClient($api_key);
        $response = $client->get('methods/' . rawurlencode($method), ['currency' => $currency]);

        if (is_wp_error($response) || ! is_array($response)) {
            $reason = is_wp_error($response)
                ? $response->get_error_message()
                : 'Unreadable response.';

            return $this->rememberMinimumLookupFailure($cache_key, $memory_key, $method, $reason);
        }

        $minimum = $response['minimumAmount'] ?? null;

        // Mollie answered and reported no minimum for this method (or one in
        // another currency, which cannot be applied to this charge). That is a
        // real answer, not a failure — cache it for the full window and forget
        // any stale remembered value.
        if (
            ! is_array($minimum)
            || ! isset($minimum['value'], $minimum['currency'])
            || strtoupper((string) $minimum['currency']) !== $currency
        ) {
            set_transient($cache_key, 0.0, self::MOLLIE_MINIMUM_TTL);
            delete_option($memory_key);

            return 0.0;
        }

        $value = max(0.0, (float) $minimum['value']);

        set_transient($cache_key, $value, self::MOLLIE_MINIMUM_TTL);
        update_option($memory_key, $value, false);

        return $value;
    }

    /**
     * Handle a minimum lookup that could not be answered.
     *
     * A failed lookup and a genuine "this method has no minimum" both used to
     * come back as 0.0, which made an API outage indistinguishable from a
     * correct answer and silently removed the signup-charge floor. Prefer the
     * last value Mollie actually gave for this method, and say so in the log
     * when there is nothing to fall back on.
     *
     * @param string $cache_key  Transient key.
     * @param string $memory_key Option key holding the last known good value.
     * @param string $method     Mollie method ID.
     * @param string $reason     Why the lookup failed.
     * @return float
     */
    private function rememberMinimumLookupFailure(string $cache_key, string $memory_key, string $method, string $reason): float
    {
        $remembered = get_option($memory_key, null);

        if (null !== $remembered && '' !== $remembered) {
            $value = max(0.0, (float) $remembered);

            set_transient($cache_key, $value, self::MOLLIE_MINIMUM_FAILURE_TTL);

            return $value;
        }

        set_transient($cache_key, 0.0, self::MOLLIE_MINIMUM_FAILURE_TTL);

        PaymentLoggingService::log(
            'mollie',
            'warning',
            sprintf(
                'Could not read Mollie\'s minimum charge for "%s": %s A prorated Renewal Sync signup charge will not be raised to Mollie\'s floor and may be rejected at checkout.',
                $method,
                $reason
            )
        );

        return 0.0;
    }

    /**
     * Get Stripe's minimum charge amount in the smallest currency unit.
     *
     * @param string $currency Currency code.
     * @return int
     */
    private function getStripeMinimumAmount(string $currency): int
    {
        $currency = strtoupper($currency);
        $minimums = [
            'BDT' => 6500,
        ];

        $minimum_amount = $minimums[$currency]
            ?? (class_exists('\WC_Stripe_Helper') ? (int) \WC_Stripe_Helper::get_minimum_amount() : 50);

        /**
         * Filter Stripe's minimum amount for a currency.
         *
         * The amount is expressed in Stripe's smallest currency unit.
         *
         * @param int    $minimum_amount Minimum amount.
         * @param string $currency       Currency code.
         */
        $minimum_amount = (int) apply_filters('arraysubs_stripe_minimum_amount', $minimum_amount, $currency);

        return (int) apply_filters('arraysubspro_stripe_minimum_amount', $minimum_amount, $currency);
    }

    /**
     * Convert a Stripe smallest-unit amount to a WooCommerce decimal amount.
     *
     * @param int    $amount   Stripe amount.
     * @param string $currency Currency code.
     * @return float
     */
    private function convertFromStripeAmount(int $amount, string $currency): float
    {
        if (
            class_exists('\WC_Stripe_Helper')
            && method_exists('\WC_Stripe_Helper', 'convert_from_stripe_amount')
        ) {
            return (float) \WC_Stripe_Helper::convert_from_stripe_amount($amount, $currency);
        }

        return round($amount / 100, 2);
    }
}
