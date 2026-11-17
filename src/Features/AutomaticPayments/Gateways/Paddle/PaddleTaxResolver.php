<?php

/**
 * Paddle Tax Resolver
 *
 * Decides the two tax facts every ArraySubs-created Paddle price needs: the
 * `tax_mode` Paddle should apply, and the amount that mode implies.
 *
 * Why this exists at all: ArraySubs reconciles Paddle's `grand_total` against
 * `$order->get_total()` with an exact comparison before it will complete an
 * order. `$order->get_total()` is the gross WooCommerce charges. So the only
 * construction that reconciles deterministically is to hand Paddle that same
 * gross and tell it the amount already contains tax (`tax_mode: internal`).
 *
 * The alternative — `external`, where Paddle adds tax on top — cannot be made to
 * reconcile: as Merchant of Record Paddle applies its own jurisdiction rates,
 * which are the legally correct ones but need not equal whatever rates the
 * merchant configured in WooCommerce. Any difference deadlocks every order on
 * the amount check. Leaving `tax_mode` unset is worse still: the account default
 * decides, so the same code behaves differently on two merchants' accounts and
 * gives no warning when it is the wrong one.
 *
 * @package ArraySubs\Features\AutomaticPayments\Gateways\Paddle
 * @since 1.0.0
 */

namespace ArraySubs\Features\AutomaticPayments\Gateways\Paddle;

defined('ABSPATH') || exit;

/**
 * Resolves Paddle tax mode, tax category, and tax-inclusive amounts.
 */
class PaddleTaxResolver
{
    /**
     * Static resolver, not a hooked service.
     *
     * @var bool
     */
    public static $loadable = false;

    /**
     * The tax mode ArraySubs pins on every price it creates.
     *
     * @var string
     */
    public const TAX_MODE = 'internal';

    /**
     * Tax categories Paddle accepts.
     *
     * A wrong value is a compliance problem, not a cosmetic one: as Merchant of
     * Record Paddle remits on the seller's behalf using exactly this field.
     *
     * @var array<int, string>
     */
    public const TAX_CATEGORIES = [
        'standard',
        'digital-goods',
        'ebooks',
        'implementation-services',
        'professional-services',
        'saas',
        'software-programming-services',
        'training-services',
        'website-hosting',
    ];

    /**
     * Per-product tax category meta key.
     *
     * @var string
     */
    public const PRODUCT_TAX_CATEGORY_META = '_arraysubs_paddle_tax_category';

    /**
     * The tax mode to send with every created price.
     *
     * @return string
     */
    public static function getTaxMode(): string
    {
        /**
         * Filter the Paddle `tax_mode` ArraySubs pins on prices it creates.
         *
         * Changing this away from `internal` means amounts sent to Paddle no
         * longer equal the WooCommerce order total, and the completion gate's
         * exact amount check will refuse the order. Only change it alongside
         * that gate.
         *
         * @param string $mode Pinned tax mode.
         */
        $mode = (string) apply_filters('arraysubs_paddle_tax_mode', self::TAX_MODE);

        return in_array($mode, ['internal', 'external', 'account_setting'], true)
            ? $mode
            : self::TAX_MODE;
    }

    /**
     * Transient key holding an observed tax-mode disagreement.
     *
     * @var string
     */
    public const TAX_MODE_DRIFT_TRANSIENT = 'arraysubs_paddle_tax_mode_drift';

    /**
     * Record that Paddle stored a different tax mode than the one requested.
     *
     * The price itself is rejected by the contract check, so nothing is charged
     * under the wrong mode. But the cause is nearly always an account-level
     * setting overriding the request, which no amount of retrying fixes and
     * which an operator has to see.
     *
     * @param string $served Tax mode Paddle stored.
     * @return void
     */
    public static function recordTaxModeDrift(string $served): void
    {
        $served = sanitize_key($served);
        $pinned = self::getTaxMode();

        if ('' === $served || $served === $pinned) {
            if ([] !== self::getTaxModeDrift()) {
                delete_transient(self::TAX_MODE_DRIFT_TRANSIENT);
            }
            return;
        }

        set_transient(
            self::TAX_MODE_DRIFT_TRANSIENT,
            ['served' => $served, 'pinned' => $pinned, 'observed_at' => current_time('mysql', true)],
            WEEK_IN_SECONDS
        );

        if (function_exists('wc_get_logger')) {
            wc_get_logger()->warning(
                sprintf(
                    'Paddle stored tax_mode "%1$s" on a price ArraySubs created with "%2$s". Amounts cannot be reconciled against WooCommerce order totals until the Paddle account allows the requested mode.',
                    $served,
                    $pinned
                ),
                ['source' => 'arraysubs_paddle']
            );
        }
    }

    /**
     * The observed tax-mode disagreement, when there is one.
     *
     * @return array{served: string, pinned: string, observed_at: string}|array{}
     */
    public static function getTaxModeDrift(): array
    {
        $drift = get_transient(self::TAX_MODE_DRIFT_TRANSIENT);

        return is_array($drift) ? $drift : [];
    }

    /**
     * The tax categories, labelled the way Paddle documents them.
     *
     * Single source of truth for both the per-product field and the store-wide
     * default on the gateway settings screen, so the two can never drift.
     *
     * @return array<string, string>
     */
    public static function getTaxCategoryLabels(): array
    {
        return [
            'standard'                      => __('Standard', 'arraysubs'),
            'digital-goods'                 => __('Digital goods', 'arraysubs'),
            'ebooks'                        => __('Ebooks', 'arraysubs'),
            'saas'                          => __('SaaS', 'arraysubs'),
            'website-hosting'               => __('Website hosting', 'arraysubs'),
            'implementation-services'       => __('Implementation services', 'arraysubs'),
            'professional-services'         => __('Professional services', 'arraysubs'),
            'software-programming-services' => __('Software programming services', 'arraysubs'),
            'training-services'             => __('Training services', 'arraysubs'),
        ];
    }

    /**
     * The store-wide default tax category.
     *
     * Read from the Paddle gateway's own settings, which is the only Paddle
     * screen with a save control. Falls back to the standalone option this
     * setting used to live in, so a store that saved a value before the move
     * keeps it without a migration step.
     *
     * The option is read directly rather than through the gateway object
     * because this resolves during product saves and catalogue syncs, where the
     * gateway may not be instantiated.
     *
     * @return string
     */
    public static function getDefaultTaxCategory(): string
    {
        $settings = get_option('woocommerce_arraysubs_paddle_settings', []);
        $stored   = is_array($settings) ? (string) ($settings['default_tax_category'] ?? '') : '';

        if ('' === $stored) {
            $stored = (string) get_option('arraysubs_paddle_default_tax_category', '');
        }

        return in_array($stored, self::TAX_CATEGORIES, true) ? $stored : 'standard';
    }

    /**
     * The Paddle tax category for a product.
     *
     * @param \WC_Product $product WooCommerce product.
     * @return string
     */
    public static function getTaxCategory(\WC_Product $product): string
    {
        $stored = (string) $product->get_meta(self::PRODUCT_TAX_CATEGORY_META, true);

        if ('' === $stored && $product->get_parent_id() > 0) {
            $parent = wc_get_product($product->get_parent_id());

            if ($parent instanceof \WC_Product) {
                $stored = (string) $parent->get_meta(self::PRODUCT_TAX_CATEGORY_META, true);
            }
        }

        if ('' === $stored) {
            $stored = self::getDefaultTaxCategory();
        }

        if (! in_array($stored, self::TAX_CATEGORIES, true)) {
            $stored = 'standard';
        }

        /**
         * Filter the Paddle tax category for a product.
         *
         * Paddle remits tax on the seller's behalf using this value, so it must
         * describe what is actually being sold.
         *
         * @param string      $category Resolved tax category.
         * @param \WC_Product $product  WooCommerce product.
         */
        $category = (string) apply_filters('arraysubs_paddle_tax_category', $stored, $product);

        return in_array($category, self::TAX_CATEGORIES, true) ? $category : 'standard';
    }

    /**
     * Resolve the tax-inclusive amount for a subscription price.
     *
     * When WooCommerce prices already include tax, the stored amount *is* the
     * gross and nothing is added. When they exclude it, the WooCommerce tax for
     * the given location is added so the Paddle price equals what WooCommerce
     * will put on the renewal order.
     *
     * The returned `signature` describes the rate that was applied. Callers put
     * it in the price contract, so a customer in a different tax jurisdiction
     * resolves to a different Paddle price instead of silently reusing one built
     * for someone else's rate.
     *
     * @param \WC_Product $product  Subscription product (for its tax class/status).
     * @param float       $amount   Stored recurring amount.
     * @param array       $location Tax location: country, state, postcode, city.
     * @return array{gross: float, tax: float, signature: string, has_tax: bool}
     */
    public static function resolveInclusiveAmount(\WC_Product $product, float $amount, array $location = []): array
    {
        $none = [
            'gross'     => round($amount, wc_get_price_decimals()),
            'tax'       => 0.0,
            'signature' => 'none',
            'has_tax'   => false,
        ];

        if (! function_exists('wc_tax_enabled') || ! wc_tax_enabled() || $amount <= 0) {
            return $none;
        }

        // A price that already contains tax needs nothing added — Paddle is told
        // it is inclusive and the numbers already agree.
        if (function_exists('wc_prices_include_tax') && wc_prices_include_tax()) {
            return [
                'gross'     => round($amount, wc_get_price_decimals()),
                'tax'       => 0.0,
                'signature' => 'inclusive',
                'has_tax'   => true,
            ];
        }

        if (method_exists($product, 'get_tax_status') && 'taxable' !== $product->get_tax_status()) {
            return $none;
        }

        $location = wp_parse_args($location, self::getBaseLocation());

        $rates = \WC_Tax::find_rates([
            'country'   => (string) $location['country'],
            'state'     => (string) $location['state'],
            'postcode'  => (string) $location['postcode'],
            'city'      => (string) $location['city'],
            'tax_class' => $product->get_tax_class(),
        ]);

        if (empty($rates)) {
            return $none;
        }

        $taxes     = \WC_Tax::calc_tax($amount, $rates, false);
        $tax_total = round((float) array_sum($taxes), wc_get_price_decimals());

        if ($tax_total <= 0) {
            return $none;
        }

        return [
            'gross'     => round($amount + $tax_total, wc_get_price_decimals()),
            'tax'       => $tax_total,
            // The rate ids and their percentages, not the money — two customers
            // on the same rate share a price; different rates do not.
            'signature' => self::buildRateSignature($rates),
            'has_tax'   => true,
        ];
    }

    /**
     * The tax location a WooCommerce order resolves to.
     *
     * Mirrors `woocommerce_tax_based_on`, falling back to the store base when
     * the chosen basis has no usable address.
     *
     * @param \WC_Order|null $order Order, when one exists.
     * @return array{country: string, state: string, postcode: string, city: string}
     */
    public static function getOrderLocation(?\WC_Order $order): array
    {
        $base = self::getBaseLocation();

        if (! $order instanceof \WC_Order) {
            return $base;
        }

        $based_on = (string) get_option('woocommerce_tax_based_on', 'shipping');

        if ('base' === $based_on) {
            return $base;
        }

        $use_billing = 'billing' === $based_on
            || '' === (string) $order->get_shipping_country();

        $country = $use_billing ? $order->get_billing_country() : $order->get_shipping_country();

        if ('' === (string) $country) {
            return $base;
        }

        return [
            'country'  => (string) $country,
            'state'    => (string) ($use_billing ? $order->get_billing_state() : $order->get_shipping_state()),
            'postcode' => (string) ($use_billing ? $order->get_billing_postcode() : $order->get_shipping_postcode()),
            'city'     => (string) ($use_billing ? $order->get_billing_city() : $order->get_shipping_city()),
        ];
    }

    /**
     * The store's base tax location.
     *
     * @return array{country: string, state: string, postcode: string, city: string}
     */
    public static function getBaseLocation(): array
    {
        $base = function_exists('wc_get_base_location') ? wc_get_base_location() : [];

        return [
            'country'  => (string) ($base['country'] ?? ''),
            'state'    => (string) ($base['state'] ?? ''),
            'postcode' => '',
            'city'     => '',
        ];
    }

    /**
     * Build a stable signature for a set of WooCommerce tax rates.
     *
     * @param array $rates Rates from WC_Tax::find_rates().
     * @return string
     */
    private static function buildRateSignature(array $rates): string
    {
        $parts = [];

        foreach ($rates as $rate_id => $rate) {
            $parts[] = (string) $rate_id . ':' . (string) ($rate['rate'] ?? '')
                . ':' . (string) ($rate['compound'] ?? '');
        }

        sort($parts);

        return md5(implode('|', $parts));
    }
}
