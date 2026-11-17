<?php

/**
 * Paddle Discount Resolver
 *
 * Maps an ArraySubs discount onto a Paddle discount object and reuses it.
 *
 * Paddle discounts model ArraySubs recurring coupons almost exactly:
 * percentage/flat, `recur` for renewals, and `maximum_recurring_intervals` for
 * "for the next N renewals". So a coupon is expressed as a Paddle discount rather
 * than baked into a price, which is what lets the discount actually apply to
 * renewals instead of only the first charge.
 *
 * Two details matter:
 *
 * - `mode: custom` keeps the discount API-only. Without it the code lands in the
 *   merchant's Paddle catalogue and becomes redeemable at a Paddle-hosted
 *   checkout by anyone who guesses it.
 * - Renewals, mid-cycle changes and one-time charges do not count as
 *   redemptions, so `usage_limit` semantics never leak into renewal behaviour.
 *
 * Discounts are cached by their own definition, so the same coupon on the same
 * terms reuses one Paddle object instead of creating one per checkout.
 *
 * @package ArraySubs\Features\AutomaticPayments\Gateways\Paddle
 * @since 1.0.0
 */

namespace ArraySubs\Features\AutomaticPayments\Gateways\Paddle;

defined('ABSPATH') || exit;

use ArraySubs\Features\AutomaticPayments\Services\PaymentLoggingService;

/**
 * Resolves and caches Paddle discount objects.
 */
class PaddleDiscountResolver
{
    /**
     * Static resolver, not a hooked service.
     *
     * @var bool
     */
    public static $loadable = false;

    /**
     * Option holding the fingerprint → Paddle discount id map.
     *
     * @var string
     */
    private const CACHE_OPTION = 'arraysubs_paddle_discount_cache';

    /**
     * Paddle API client.
     *
     * @var PaddleApiClient
     */
    private PaddleApiClient $api;

    /**
     * Current Paddle environment.
     *
     * @var string
     */
    private string $environment;

    /**
     * Constructor.
     *
     * @param PaddleApiClient $api         Paddle API client.
     * @param string          $environment Sandbox or production.
     */
    public function __construct(PaddleApiClient $api, string $environment)
    {
        $this->api         = $api;
        $this->environment = 'production' === $environment ? 'production' : 'sandbox';
    }

    /**
     * Describe an ArraySubs coupon as a Paddle discount definition.
     *
     * @param \WC_Coupon $coupon   The applied coupon.
     * @param string     $currency Order currency, for a flat discount.
     * @return array<string, mixed>|\WP_Error
     */
    public static function describeCoupon(\WC_Coupon $coupon, string $currency)
    {
        $coupon_id = (int) $coupon->get_id();

        if ($coupon_id <= 0) {
            return new \WP_Error(
                'paddle_discount_coupon_invalid',
                __('The coupon could not be read.', 'arraysubs')
            );
        }

        $discount_type = (string) $coupon->get_discount_type();
        $amount        = (float) $coupon->get_amount();

        if ($amount <= 0) {
            return new \WP_Error(
                'paddle_discount_amount_invalid',
                __('The coupon has no discount amount.', 'arraysubs')
            );
        }

        // Paddle discounts are either a percentage or a flat amount. A
        // WooCommerce fixed_product coupon discounts per item, which a
        // subscription-level Paddle discount cannot express faithfully.
        if (in_array($discount_type, ['percent', 'recurring_percent'], true)) {
            $type  = 'percentage';
            $value = (string) min(100, round($amount, 2));
        } elseif (in_array($discount_type, ['fixed_cart', 'recurring_fee'], true)) {
            $type  = 'flat';
            $value = (string) round($amount, 2);
        } else {
            return new \WP_Error(
                'paddle_discount_type_unsupported',
                sprintf(
                    /* translators: %s: WooCommerce coupon discount type */
                    __('Paddle cannot apply a "%s" coupon to a subscription.', 'arraysubs'),
                    $discount_type
                )
            );
        }

        $applies_to_renewals = 'yes' === get_post_meta($coupon_id, '_arraysubs_apply_to_subscriptions', true)
            && 'recurring' === get_post_meta($coupon_id, '_arraysubs_discount_duration', true);

        // 0 cycles means "forever" in ArraySubs, which Paddle expresses as a
        // null maximum_recurring_intervals.
        $cycles = absint(get_post_meta($coupon_id, '_arraysubs_discount_cycles', true));

        return [
            'code'                        => strtoupper((string) $coupon->get_code()),
            'type'                        => $type,
            'amount'                      => $value,
            'currency_code'               => 'flat' === $type ? strtoupper($currency) : '',
            'recur'                       => $applies_to_renewals,
            'maximum_recurring_intervals' => $applies_to_renewals && $cycles > 0 ? $cycles : null,
            'description'                 => sprintf(
                /* translators: 1: coupon code, 2: WooCommerce coupon ID */
                __('ArraySubs coupon %1$s (#%2$d)', 'arraysubs'),
                (string) $coupon->get_code(),
                $coupon_id
            ),
        ];
    }

    /**
     * Describe a retention discount as a Paddle discount definition.
     *
     * @param string $discount_type `percent` or `fixed`.
     * @param float  $amount        Discount amount.
     * @param int    $cycles        How many renewals it applies to; 0 means forever.
     * @param string $currency      Subscription currency, for a flat discount.
     * @return array<string, mixed>|\WP_Error
     */
    public static function describeRetentionDiscount(
        string $discount_type,
        float $amount,
        int $cycles,
        string $currency
    ) {
        if ($amount <= 0) {
            return new \WP_Error(
                'paddle_discount_amount_invalid',
                __('The retention discount has no amount.', 'arraysubs')
            );
        }

        $type = 'percent' === $discount_type ? 'percentage' : 'flat';

        return [
            'code'                        => '',
            'type'                        => $type,
            'amount'                      => 'percentage' === $type
                ? (string) min(100, round($amount, 2))
                : (string) round($amount, 2),
            'currency_code'               => 'flat' === $type ? strtoupper($currency) : '',
            // A retention discount always continues onto renewals; that is the
            // whole offer.
            'recur'                       => true,
            'maximum_recurring_intervals' => $cycles > 0 ? $cycles : null,
            'description'                 => __('ArraySubs retention discount', 'arraysubs'),
        ];
    }

    /**
     * Get or create the Paddle discount for a definition.
     *
     * @param array $definition Discount definition from one of the describe* methods.
     * @return string|\WP_Error Paddle discount id (`dsc_…`).
     */
    public function resolve(array $definition)
    {
        $fingerprint = $this->fingerprint($definition);
        $cache       = $this->getCache();

        if (! empty($cache[$fingerprint]) && $this->isDiscountId((string) $cache[$fingerprint])) {
            return (string) $cache[$fingerprint];
        }

        $params = [
            // API-only: never listed in the merchant's catalogue, never
            // redeemable at a Paddle-hosted checkout.
            'mode'        => 'custom',
            'type'        => (string) $definition['type'],
            'amount'      => (string) $definition['amount'],
            'description' => substr((string) $definition['description'], 0, 255),
            'recur'       => (bool) $definition['recur'],
            'enabled_for_checkout' => false,
            'custom_data' => [
                'arraysubs_discount_fingerprint' => $fingerprint,
            ],
        ];

        if ('flat' === $params['type'] && '' !== (string) $definition['currency_code']) {
            $params['currency_code'] = (string) $definition['currency_code'];
        }

        // Paddle treats a null maximum as "applies to every renewal", which is
        // exactly what ArraySubs means by an unlimited coupon.
        if ($params['recur']) {
            $params['maximum_recurring_intervals'] = null === $definition['maximum_recurring_intervals']
                ? null
                : max(1, (int) $definition['maximum_recurring_intervals']);
        }

        if (! empty($definition['code'])) {
            $params['code'] = (string) $definition['code'];
        }

        $created = $this->api->createDiscount($params);

        if (is_wp_error($created)) {
            // A duplicate code means the discount already exists at Paddle;
            // reuse it rather than failing the checkout.
            $existing = $this->findByFingerprint($fingerprint, (string) ($definition['code'] ?? ''));

            if ('' !== $existing) {
                $this->rememberDiscount($fingerprint, $existing);

                return $existing;
            }

            return $created;
        }

        $discount_id = (string) ($created['id'] ?? '');

        if (! $this->isDiscountId($discount_id) || ! $this->discountMatches($created, $params)) {
            return new \WP_Error(
                'paddle_discount_response_invalid',
                __('Paddle returned a discount that does not match what was requested.', 'arraysubs')
            );
        }

        $this->rememberDiscount($fingerprint, $discount_id);

        return $discount_id;
    }

    /**
     * Look up a discount Paddle already holds for this definition.
     *
     * @param string $fingerprint Definition fingerprint.
     * @param string $code        Discount code, when the definition has one.
     * @return string Discount id, or an empty string.
     */
    private function findByFingerprint(string $fingerprint, string $code): string
    {
        $filters = ['status' => 'active', 'per_page' => 200];

        if ('' !== $code) {
            $filters['code'] = $code;
        }

        $discounts = $this->api->listDiscounts($filters);

        if (is_wp_error($discounts) || ! is_array($discounts)) {
            return '';
        }

        foreach ($discounts as $discount) {
            if (! is_array($discount)) {
                continue;
            }

            $custom = is_array($discount['custom_data'] ?? null) ? $discount['custom_data'] : [];

            if (
                hash_equals($fingerprint, (string) ($custom['arraysubs_discount_fingerprint'] ?? ''))
                && $this->isDiscountId((string) ($discount['id'] ?? ''))
            ) {
                return (string) $discount['id'];
            }
        }

        return '';
    }

    /**
     * Whether Paddle stored the discount ArraySubs asked for.
     *
     * @param array $discount Paddle discount response.
     * @param array $params   Requested parameters.
     * @return bool
     */
    private function discountMatches(array $discount, array $params): bool
    {
        if (! hash_equals((string) $params['type'], (string) ($discount['type'] ?? ''))) {
            return false;
        }

        // Paddle normalises amounts, so compare numerically rather than as text.
        if (abs((float) $params['amount'] - (float) ($discount['amount'] ?? 0)) > 0.0001) {
            return false;
        }

        if ((bool) $params['recur'] !== (bool) ($discount['recur'] ?? false)) {
            return false;
        }

        if (! array_key_exists('maximum_recurring_intervals', $params)) {
            return true;
        }

        $expected = $params['maximum_recurring_intervals'];
        $actual   = $discount['maximum_recurring_intervals'] ?? null;

        if (null === $expected) {
            return null === $actual;
        }

        return (int) $expected === (int) $actual;
    }

    /**
     * Build a stable fingerprint for a discount definition.
     *
     * @param array $definition Discount definition.
     * @return string
     */
    private function fingerprint(array $definition): string
    {
        return hash('sha256', (string) wp_json_encode([
            'environment' => $this->environment,
            'site'        => arraysubs_get_site_identity_key(),
            'code'        => (string) ($definition['code'] ?? ''),
            'type'        => (string) $definition['type'],
            'amount'      => (string) $definition['amount'],
            'currency'    => (string) ($definition['currency_code'] ?? ''),
            'recur'       => (bool) $definition['recur'],
            'max'         => $definition['maximum_recurring_intervals'],
        ]));
    }

    /**
     * Read the fingerprint → discount id map.
     *
     * @return array<string, string>
     */
    private function getCache(): array
    {
        $cache = get_option(self::CACHE_OPTION, []);

        if (! is_array($cache)) {
            return [];
        }

        return is_array($cache[$this->environment] ?? null) ? $cache[$this->environment] : [];
    }

    /**
     * Remember a resolved discount id.
     *
     * @param string $fingerprint Definition fingerprint.
     * @param string $discount_id Paddle discount id.
     * @return void
     */
    private function rememberDiscount(string $fingerprint, string $discount_id): void
    {
        $cache = get_option(self::CACHE_OPTION, []);
        $cache = is_array($cache) ? $cache : [];
        $scope = is_array($cache[$this->environment] ?? null) ? $cache[$this->environment] : [];

        $scope[$fingerprint] = $discount_id;

        // Bounded so a store with many one-off discounts cannot grow the option
        // without limit.
        if (count($scope) > 500) {
            $scope = array_slice($scope, -500, null, true);
        }

        $cache[$this->environment] = $scope;

        update_option(self::CACHE_OPTION, $cache, false);

        PaymentLoggingService::logPayment(
            'arraysubs_paddle',
            0,
            sprintf('Paddle discount %s resolved for the current definition.', $discount_id)
        );
    }

    /**
     * Whether a string is a Paddle discount id.
     *
     * @param string $value Candidate id.
     * @return bool
     */
    private function isDiscountId(string $value): bool
    {
        return 1 === preg_match('/^dsc_[A-Za-z0-9_-]+$/D', $value);
    }
}
