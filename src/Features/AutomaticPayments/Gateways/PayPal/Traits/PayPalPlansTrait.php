<?php

/**
 * Pay Pal Plans Trait
 *
 * Split from PayPalGateway.php — verbatim method moves only, no logic changes.
 *
 * @package ArraySubs\Features\AutomaticPayments\Gateways\PayPal\Traits
 */

namespace ArraySubs\Features\AutomaticPayments\Gateways\PayPal\Traits;

defined('ABSPATH') || exit;


trait PayPalPlansTrait
{
    /**
     * Get or create a PayPal Product + Billing Plan for the subscription.
     *
     * Plans are cached per pricing signature on the WC product so repeated
     * checkouts of the same product/price reuse one plan instead of creating a
     * new plan on every order. Returns the PayPal plan id.
     *
     * @param \WC_Order $order        The order.
     * @param \WP_Post  $subscription The subscription.
     * @return string|\WP_Error Plan id or error.
     */
    private function getOrCreatePayPalPlan(\WC_Order $order, \WP_Post $subscription)
    {
        $subscription_id = $subscription->ID;
        $product_id      = (int) get_post_meta($subscription_id, '_product_id', true);
        $product         = wc_get_product($product_id);

        if (! $product) {
            return new \WP_Error('invalid_product', __('Subscription product not found.', 'arraysubs'));
        }

        $recurring_amount = (float) get_post_meta($subscription_id, '_recurring_amount', true);
        $trial_length     = (int) get_post_meta($subscription_id, '_trial_length', true);

        return $this->resolvePayPalPlanForTerms($product, [
            'billing_period'   => (string) get_post_meta($subscription_id, '_billing_period', true),
            'billing_interval' => (int) get_post_meta($subscription_id, '_billing_interval', true),
            'recurring_amount' => $recurring_amount,
            'signup_fee'       => (float) get_post_meta($subscription_id, '_signup_fee', true),
            'trial_length'     => $trial_length,
            'trial_period'     => (string) get_post_meta($subscription_id, '_trial_period', true),
            'currency'         => (string) $order->get_currency(),
            'tax_order'        => $order,
            // A coupon that only discounts the first payment becomes a
            // single-cycle discounted tenure on the plan. PayPal Subscriptions
            // has no coupon object, so this is the only way the discount reaches
            // it — and it is why a coupon that recurs for N cycles is refused
            // for PayPal at checkout instead.
            'first_cycle_amount' => $trial_length > 0
                ? 0.0
                : $this->resolveDiscountedFirstCycleAmount($order, $subscription_id, $recurring_amount),
        ]);
    }

    /**
     * The discounted per-unit amount for a subscription's first payment.
     *
     * Returns 0 when the first payment is not discounted, which leaves the plan
     * with its ordinary single REGULAR cycle.
     *
     * @param \WC_Order $order            Checkout order, with coupons applied.
     * @param int       $subscription_id  Subscription post ID.
     * @param float     $recurring_amount Undiscounted per-unit amount.
     * @return float
     */
    private function resolveDiscountedFirstCycleAmount(
        \WC_Order $order,
        int $subscription_id,
        float $recurring_amount
    ): float {
        if ($recurring_amount <= 0 || [] === $order->get_coupon_codes()) {
            return 0.0;
        }

        $product_id = (int) get_post_meta($subscription_id, '_variation_id', true)
            ?: (int) get_post_meta($subscription_id, '_product_id', true);

        foreach ($order->get_items('line_item') as $item) {
            if (! $item instanceof \WC_Order_Item_Product) {
                continue;
            }

            $line_product_id = (int) ($item->get_variation_id() ?: $item->get_product_id());

            if ($line_product_id !== $product_id) {
                continue;
            }

            $quantity  = max(1, (int) $item->get_quantity());
            $per_unit  = round((float) $item->get_total() / $quantity, wc_get_price_decimals());
            $threshold = round($recurring_amount, wc_get_price_decimals());

            // Only a genuine reduction earns its own cycle. An equal or larger
            // line total means no discount reached this subscription.
            return $per_unit > 0 && $per_unit < $threshold ? $per_unit : 0.0;
        }

        return 0.0;
    }

    /**
     * Get or create a PayPal Billing Plan for an explicit set of billing terms.
     *
     * Split out from the checkout path so a plan switch can ask for the *target*
     * plan, which has no order of its own. Plans are cached per pricing
     * signature on the WooCommerce product, so repeated use of the same terms
     * reuses one plan instead of creating a new one every time.
     *
     * @param \WC_Product $product Product the plan belongs to.
     * @param array       $terms   billing_period, billing_interval, recurring_amount,
     *                             signup_fee, trial_length, trial_period, currency,
     *                             and an optional tax_order for the tax location.
     * @return string|\WP_Error Plan id or error.
     */
    private function resolvePayPalPlanForTerms(\WC_Product $product, array $terms)
    {
        $product_id       = (int) $product->get_id();
        $billing_period   = (string) ($terms['billing_period'] ?? '');
        $billing_interval = (int) ($terms['billing_interval'] ?? 0);
        $recurring_amount = (float) ($terms['recurring_amount'] ?? 0);
        $signup_fee       = (float) ($terms['signup_fee'] ?? 0);
        $trial_length     = (int) ($terms['trial_length'] ?? 0);
        $trial_period     = (string) ($terms['trial_period'] ?? '');
        $currency         = strtoupper((string) ($terms['currency'] ?? ''));
        $tax_order        = $terms['tax_order'] ?? null;
        $first_cycle      = (float) ($terms['first_cycle_amount'] ?? 0);

        if ($recurring_amount <= 0 || 1 !== preg_match('/^[A-Z]{3}$/D', $currency)) {
            return new \WP_Error('invalid_billing', __('Invalid subscription billing configuration.', 'arraysubs'));
        }

        if (empty($billing_period) || $billing_interval <= 0) {
            return new \WP_Error('invalid_billing', __('Invalid subscription billing configuration.', 'arraysubs'));
        }

        $interval_unit = $this->mapBillingPeriodToPayPal($billing_period);

        if (empty($interval_unit)) {
            return new \WP_Error('unsupported_period', sprintf(
                /* translators: %s: billing period */
                __('Unsupported billing period for PayPal: %s', 'arraysubs'),
                $billing_period
            ));
        }

        // Resolve the WooCommerce tax to apply so PayPal collects the same
        // amount WooCommerce would on a renewal order. Tax varies by customer
        // location, so it is part of the plan signature (different rate → its
        // own plan).
        $tax     = $tax_order instanceof \WC_Order
            ? $this->computePlanTax($tax_order, $product, $recurring_amount)
            : ['has_tax' => false, 'percentage' => '0', 'inclusive' => false];
        $tax_sig = ! empty($tax['has_tax']) ? $tax['percentage'] . '|' . ($tax['inclusive'] ? 'i' : 'e') : '';

        // Reuse a cached plan with the same pricing signature when available.
        $signature = $this->buildPlanSignature(
            $currency,
            $recurring_amount,
            $signup_fee,
            $interval_unit,
            $billing_interval,
            $trial_length,
            $trial_period,
            // A different discounted first cycle is a different plan, so a
            // coupon cannot leak into another customer's cached plan.
            $tax_sig . '|first:' . ($first_cycle > 0 ? $this->formatAmount($first_cycle, $currency) : '0')
        );
        $cache     = $this->getPlanCache($product_id);

        if (! empty($cache[$signature])) {
            return (string) $cache[$signature];
        }

        // Get or create the PayPal product.
        $paypal_product_id = $this->getOrCreatePayPalProduct($product);

        if (is_wp_error($paypal_product_id)) {
            return $paypal_product_id;
        }

        // Build billing cycles. PayPal requires TRIAL cycles (lower sequence)
        // to precede the REGULAR cycle.
        $billing_cycles = [];
        $sequence       = 1;

        if ($trial_length > 0) {
            $trial_unit = $this->mapBillingPeriodToPayPal($trial_period ?: 'day');
            if (! empty($trial_unit)) {
                $billing_cycles[] = [
                    'tenure_type'    => 'TRIAL',
                    'sequence'       => $sequence++,
                    'total_cycles'   => 1,
                    'frequency'      => [
                        'interval_unit'  => $trial_unit,
                        'interval_count' => $trial_length,
                    ],
                    'pricing_scheme' => [
                        'fixed_price' => [
                            'value'         => $this->formatAmount(0, $currency),
                            'currency_code' => $currency,
                        ],
                    ],
                ];
            }
        }

        // A discounted first payment: one TRIAL tenure at the discounted price,
        // then the REGULAR tenure at full price. PayPal charges the tenures in
        // sequence, which is exactly "cheaper once, then normal".
        if ($first_cycle > 0 && $first_cycle < $recurring_amount) {
            $billing_cycles[] = [
                'tenure_type'    => 'TRIAL',
                'sequence'       => $sequence++,
                'total_cycles'   => 1,
                'frequency'      => [
                    'interval_unit'  => $interval_unit,
                    'interval_count' => $billing_interval,
                ],
                'pricing_scheme' => [
                    'fixed_price' => [
                        'value'         => $this->formatAmount($first_cycle, $currency),
                        'currency_code' => $currency,
                    ],
                ],
            ];
        }

        $billing_cycles[] = [
            'tenure_type'    => 'REGULAR',
            'sequence'       => $sequence,
            'total_cycles'   => 0,
            'frequency'      => [
                'interval_unit'  => $interval_unit,
                'interval_count' => $billing_interval,
            ],
            'pricing_scheme' => [
                'fixed_price' => [
                    'value'         => $this->formatAmount($recurring_amount, $currency),
                    'currency_code' => $currency,
                ],
            ],
        ];

        $payment_preferences = [
            'auto_bill_outstanding'     => true,
            'payment_failure_threshold' => 3,
        ];

        // Add setup fee if present.
        if ($signup_fee > 0) {
            $payment_preferences['setup_fee'] = [
                'value'         => $this->formatAmount($signup_fee, $currency),
                'currency_code' => $currency,
            ];
        }

        // Apply tax so PayPal charges the same gross amount as WooCommerce.
        // PayPal applies plan taxes to both the recurring price and the setup
        // fee, matching how WooCommerce taxes the renewal line + signup fee.
        $taxes = null;
        if (! empty($tax['has_tax'])) {
            $taxes = [
                'percentage' => $tax['percentage'],
                'inclusive'  => (bool) $tax['inclusive'],
            ];
        }

        $description = wp_strip_all_tags((string) $product->get_short_description());
        $description = '' !== trim($description) ? $description : $product->get_name();

        $plan_data = [
            'product_id'          => $paypal_product_id,
            // Without this PayPal rejects a subscription that carries a
            // quantity, so it is part of the plan's identity below.
            'quantity_supported'  => true,
            'name'                => substr(wp_strip_all_tags(sprintf(
                /* translators: 1: product name, 2: billing interval, 3: billing period */
                __('%1$s — every %2$d %3$s', 'arraysubs'),
                $product->get_name(),
                $billing_interval,
                $billing_period
            )), 0, 127),
            'description'         => substr($description, 0, 127),
            'billing_cycles'      => $billing_cycles,
            'payment_preferences' => $payment_preferences,
        ];

        // `taxes` is a top-level plan field (sibling of payment_preferences).
        if (null !== $taxes) {
            $plan_data['taxes'] = $taxes;
        }

        $result = $this->getApi()->createPlan($plan_data);

        if (is_wp_error($result)) {
            return $result;
        }

        $plan_id = $result['id'] ?? '';

        if ('' === $plan_id) {
            return new \WP_Error('plan_creation_failed', __('PayPal plan creation returned no ID.', 'arraysubs'));
        }

        // Cache the plan id against its pricing signature.
        $cache[$signature] = $plan_id;
        $this->setPlanCache($product_id, $cache);

        $this->log('info', sprintf('PayPal plan %s created for WC product %d', $plan_id, $product_id));

        return $plan_id;
    }

    /**
     * Build a stable signature for a plan's pricing configuration.
     *
     * @return string
     */
    private function buildPlanSignature(string $currency, float $recurring_amount, float $signup_fee, string $interval_unit, int $interval_count, int $trial_length, string $trial_period, string $tax_sig = ''): string
    {
        return md5(implode('|', [
            strtoupper($currency),
            $this->formatAmount($recurring_amount, $currency),
            $this->formatAmount($signup_fee, $currency),
            $interval_unit,
            $interval_count,
            $trial_length,
            $trial_period,
            $tax_sig,
            // quantity_supported is part of the plan object, so a cached plan
            // created before it was set must not be reused — a subscription
            // carrying a quantity would be rejected by PayPal.
            'qty:1',
        ]));
    }

    /**
     * Compute the WooCommerce tax to apply to a PayPal plan so PayPal charges
     * the same gross amount WooCommerce would on a renewal order.
     *
     * Returns an effective combined percentage (handles multiple/compound
     * rates) and whether the stored price is tax-inclusive, mapped to PayPal's
     * taxes.inclusive flag.
     *
     * @param \WC_Order   $order            The checkout order (for tax location).
     * @param \WC_Product $product          The subscription product (tax class).
     * @param float       $recurring_amount The stored recurring amount.
     * @return array{has_tax: bool, percentage: string, inclusive: bool}
     */
    private function computePlanTax(\WC_Order $order, \WC_Product $product, float $recurring_amount): array
    {
        $none = ['has_tax' => false, 'percentage' => '0', 'inclusive' => false];

        if (! function_exists('wc_tax_enabled') || ! wc_tax_enabled() || $recurring_amount <= 0) {
            return $none;
        }

        // 'none' tax status products are never taxed.
        if (method_exists($product, 'get_tax_status') && 'taxable' !== $product->get_tax_status()) {
            return $none;
        }

        $location = $this->getTaxLocationFromOrder($order);

        $rates = \WC_Tax::find_rates([
            'country'   => $location['country'],
            'state'     => $location['state'],
            'postcode'  => $location['postcode'],
            'city'      => $location['city'],
            'tax_class' => $product->get_tax_class(),
        ]);

        if (empty($rates)) {
            return $none;
        }

        $prices_include_tax = function_exists('wc_prices_include_tax') ? wc_prices_include_tax() : false;

        // Effective combined tax on the stored amount.
        $taxes     = \WC_Tax::calc_tax($recurring_amount, $rates, $prices_include_tax);
        $tax_total = array_sum($taxes);

        if ($tax_total <= 0) {
            return $none;
        }

        // Net (pre-tax) amount the percentage is expressed against.
        $net = $prices_include_tax ? ($recurring_amount - $tax_total) : $recurring_amount;

        if ($net <= 0) {
            return $none;
        }

        $percentage = round(($tax_total / $net) * 100, 4);

        if ($percentage <= 0) {
            return $none;
        }

        return [
            'has_tax'    => true,
            // Trim trailing zeros (e.g. "8.5000" → "8.5") for a clean value.
            'percentage' => rtrim(rtrim(number_format($percentage, 4, '.', ''), '0'), '.'),
            'inclusive'  => $prices_include_tax,
        ];
    }

    /**
     * Resolve the tax location from the order per the store's "tax based on"
     * setting (shipping, billing, or store base).
     *
     * @param \WC_Order $order The order.
     * @return array{country: string, state: string, postcode: string, city: string}
     */
    private function getTaxLocationFromOrder(\WC_Order $order): array
    {
        $based_on = get_option('woocommerce_tax_based_on', 'shipping');

        if ('base' === $based_on) {
            $base = function_exists('wc_get_base_location') ? wc_get_base_location() : ['country' => '', 'state' => ''];
            return [
                'country'  => $base['country'] ?? '',
                'state'    => $base['state'] ?? '',
                'postcode' => '',
                'city'     => '',
            ];
        }

        $type = ('billing' === $based_on) ? 'billing' : 'shipping';

        // Fall back to billing when the chosen address has no country.
        if ('shipping' === $type && '' === (string) $order->get_shipping_country()) {
            $type = 'billing';
        }

        $get = static function (string $field) use ($order, $type) {
            $method = "get_{$type}_{$field}";
            return method_exists($order, $method) ? (string) $order->{$method}() : '';
        };

        return [
            'country'  => $get('country'),
            'state'    => $get('state'),
            'postcode' => $get('postcode'),
            'city'     => $get('city'),
        ];
    }

    /**
     * Read the cached plan map (signature => plan id) from product meta.
     *
     * @param int $product_id WC product ID.
     * @return array<string, string>
     */
    private function getPlanCache(int $product_id): array
    {
        $cache = get_post_meta($product_id, self::META_PAYPAL_PLAN_CACHE, true);

        return is_array($cache) ? $cache : [];
    }

    /**
     * Persist the cached plan map on product meta.
     *
     * @param int                   $product_id WC product ID.
     * @param array<string, string> $cache      Signature => plan id map.
     * @return void
     */
    private function setPlanCache(int $product_id, array $cache): void
    {
        update_post_meta($product_id, self::META_PAYPAL_PLAN_CACHE, $cache);
    }

    /**
     * Format a monetary amount for PayPal, honouring zero-decimal currencies.
     *
     * PayPal rejects fractional values for HUF, JPY and TWD.
     *
     * @param float|int|string $amount   The amount.
     * @param string           $currency ISO currency code.
     * @return string
     */
    private function formatAmount($amount, string $currency): string
    {
        $zero_decimal = ['HUF', 'JPY', 'TWD'];

        if (in_array(strtoupper($currency), $zero_decimal, true)) {
            return (string) (int) round((float) $amount);
        }

        return number_format((float) $amount, 2, '.', '');
    }

    /**
     * Get or create a PayPal Catalog Product for a WC product.
     *
     * @param \WC_Product $product WC product.
     * @return string|\WP_Error PayPal product ID or error.
     */
    private function getOrCreatePayPalProduct(\WC_Product $product)
    {
        $product_id        = $product->get_id();
        $paypal_product_id = get_post_meta($product_id, self::META_PAYPAL_PRODUCT_ID, true);

        if (! empty($paypal_product_id)) {
            return $paypal_product_id;
        }

        $description = wp_strip_all_tags((string) $product->get_short_description());
        $description = '' !== trim($description) ? $description : $product->get_name();

        $result = $this->getApi()->createProduct([
            'name'        => substr(wp_strip_all_tags((string) $product->get_name()), 0, 127),
            'description' => substr($description, 0, 255),
            'type'        => 'SERVICE',
            'category'    => 'SOFTWARE',
        ]);

        if (is_wp_error($result)) {
            return $result;
        }

        $paypal_product_id = $result['id'] ?? '';

        if (empty($paypal_product_id)) {
            return new \WP_Error('product_creation_failed', __('PayPal product creation returned no ID.', 'arraysubs'));
        }

        update_post_meta($product_id, self::META_PAYPAL_PRODUCT_ID, sanitize_text_field($paypal_product_id));

        $this->log('info', sprintf('PayPal product %s created for WC product %d', $paypal_product_id, $product_id));

        return $paypal_product_id;
    }

    /**
     * Map WC billing period to PayPal interval unit.
     *
     * @param string $period WC billing period.
     * @return string PayPal interval unit or empty if unsupported.
     */
    private function mapBillingPeriodToPayPal(string $period): string
    {
        $map = [
            'day'   => 'DAY',
            'week'  => 'WEEK',
            'month' => 'MONTH',
            'year'  => 'YEAR',
        ];

        return $map[$period] ?? '';
    }
}
