<?php

/**
 * Member Discount Engine
 *
 * Evaluates discount rules for qualifying members and applies pricing
 * modifications via WooCommerce hooks. Uses the shared ConditionEvaluator
 * for membership condition checks and provides request-level caching.
 *
 * Flow:
 * 1. On each page request, the engine loads discount rules from settings.
 * 2. For the current user, it pre-evaluates which rules they qualify for (once per request).
 * 3. When WooCommerce asks for a product price, the engine checks qualifying rules
 *    against the product and returns the best discount.
 *
 * Third-party hooks:
 * - arraysubs_discount_rules             — filter the raw rules before evaluation
 * - arraysubs_member_discount_qualifying — filter the qualifying rules for a user
 * - arraysubs_member_discount_rule_matches_product — filter product/rule matching
 * - arraysubs_member_discount_amount     — filter the computed discount for a product
 * - arraysubs_member_cart_discount_amount — filter the computed per-cart discount amount
 * - arraysubs_member_cart_discount_label  — filter the cart fee label
 * - arraysubs_member_discount_cart_item_context — filter resolved cart item context for discount evaluation
 * - arraysubs_member_discount_skip_cart_item — filter whether a cart item should be skipped during per-cart evaluation
 * - arraysubs_member_discount_price      — filter the final discounted price
 * - arraysubs_member_discount_applied    — action fired after a discount is applied to a price
 * - arraysubs_member_discount_stack_with_sale — filter whether member discounts stack on top of sale prices
 * - arraysubs_member_discount_stack_with_coupons — filter whether member discounts coexist with coupons
 * - arraysubs_member_free_shipping_rule   — filter the free shipping rule resolved for a user and shipping package
 * - arraysubs_member_discount_priced_from_contents — filter whether a product is priced from the products inside it
 * - arraysubs_member_discount_contents_unit_price  — filter the unit price of a product priced from its contents
 *
 * @package ArraySubs\Features\MembersAccess\Services
 * @since 1.9.0
 */

namespace ArraySubs\Features\MembersAccess\Services;

defined('ABSPATH') || exit;

use ArraySubs\Features\SubscriptionProducts\Services\CartSummary;

/**
 * DiscountEngine class
 */
class DiscountEngine
{
    /**
     * Qualifying rules cache per user (request-level).
     *
     * @var array<int, array>
     */
    private static array $qualifying_cache = [];

    /**
     * Discounted price cache per user+product+mode (request-level).
     *
     * @var array<string, float|false>
     */
    private static array $price_cache = [];

    /**
     * Member price details per user+product+mode, filled with $price_cache.
     *
     * @var array<string, array<string, mixed>|null>
     */
    private static array $details_cache = [];

    /**
     * Unit price cache per user+product+subscription for products priced from
     * their contents (request-level).
     *
     * @var array<string, float|null>
     */
    private static array $contents_price_cache = [];

    /**
     * Re-entrancy guard to prevent infinite loops.
     *
     * @var bool
     */
    private static bool $calculating = false;

    /**
     * Products whose priced-from-contents check is running (request-level).
     *
     * @var array<int, true>
     */
    private static array $contents_checks = [];

    /**
     * Products whose contents member price is being compared (request-level).
     *
     * @var array<int, true>
     */
    private static array $contents_sale_checks = [];

    /**
     * Loaded discount rules (request-level).
     *
     * @var array|null
     */
    private static ?array $rules = null;

    // ──────────────────────────────────────────────
    // Public API.
    // ──────────────────────────────────────────────

    /**
     * Get the discounted price for a product.
     *
     * Returns the adjusted price if the current user qualifies, or false
     * when no discount applies. Callers should compare with the original
     * price before using the result.
     *
     * @param \WC_Product $product  WooCommerce product.
     * @param int         $user_id  User ID (0 = guest).
     * @return float|false Discounted price, or false when no discount applies.
     */
    public static function getDiscountedPrice(\WC_Product $product, int $user_id)
    {
        return self::getDiscountedPriceForMode($product, $user_id, 'per_item');
    }

    /**
     * Get the discounted price for a product and apply mode.
     *
     * A product priced from its contents (see isPricedFromContents()) never
     * gets one: its price already includes the member prices of its contents.
     *
     * @param \WC_Product $product  WooCommerce product.
     * @param int         $user_id  User ID (0 = guest).
     * @param string      $apply_to Apply mode to evaluate.
     * @return float|false Discounted price, or false when no discount applies.
     */
    public static function getDiscountedPriceForMode(\WC_Product $product, int $user_id, string $apply_to = 'per_item', ?int $subscription_id = null)
    {
        if (!arraysubs_is_members_access_enabled()) {
            return false;
        }

        // Guests never qualify
        if ($user_id <= 0) {
            return false;
        }

        // Re-entrancy guard — prevents infinite loops when WC internally
        // calls get_price() inside our hooks
        if (self::$calculating) {
            return false;
        }

        $product_id = $product->get_id();
        $cache_key  = $user_id . '_' . $product_id . '_' . $apply_to . '_' . ($subscription_id ?? 'all');

        if (array_key_exists($cache_key, self::$price_cache)) {
            return self::$price_cache[$cache_key];
        }

        // A callback deciding whether this product is priced from its
        // contents asked for its price: it has no member price until that
        // is known, and nothing is cached.
        if (isset(self::$contents_checks[$product_id])) {
            return false;
        }

        // Checked before any price of the product is read, and outside the
        // re-entrancy guard below, so the product never computes its own
        // price inside that guard, where its contents would count at their
        // non-member prices.
        if (self::isPricedFromContents($product)) {
            self::$price_cache[$cache_key] = false;

            return false;
        }

        self::$calculating = true;

        try {
            $details = self::computeDiscountDetails($product, $user_id, $apply_to, $subscription_id);
        } finally {
            self::$calculating = false;
        }

        $result = null === $details ? false : $details['price'];

        self::$price_cache[$cache_key]   = $result;
        self::$details_cache[$cache_key] = $details;

        return $result;
    }

    /**
     * Member price details for a product: the matched rule, the price the
     * rule was applied to and the resulting member price.
     *
     * Null whenever getDiscountedPriceForMode() would return false.
     *
     * @param \WC_Product $product         WooCommerce product.
     * @param int         $user_id         User ID (0 = guest).
     * @param string      $apply_to        Apply mode to evaluate.
     * @param int|null    $subscription_id Subscription context, or null.
     * @return array{price: float, base_price: float, rule: array, discount_type: string, discount_value: float, apply_to: string}|null
     */
    public static function getDiscountDetails(\WC_Product $product, int $user_id, string $apply_to = 'per_item', ?int $subscription_id = null): ?array
    {
        if (false === self::getDiscountedPriceForMode($product, $user_id, $apply_to, $subscription_id)) {
            return null;
        }

        $cache_key = $user_id . '_' . $product->get_id() . '_' . $apply_to . '_' . ($subscription_id ?? 'all');

        return self::$details_cache[$cache_key] ?? null;
    }

    /**
     * Whether a product's price is built from the prices of the products
     * inside it (its contents), such as an ArraySubs Pro subscription bundle.
     *
     * Each product inside it is priced on its own, member price included, so
     * the price of such a product already holds their member prices. No
     * per-item rule applies to the product as a whole; getContentsUnitPrice()
     * prices it for a member context, and hasContentsMemberPrice() tells
     * whether a member pays less for it.
     *
     * @param \WC_Product $product Product object.
     * @return bool
     */
    public static function isPricedFromContents(\WC_Product $product): bool
    {
        $product_id = $product->get_id();

        // A callback that asks again for the same product while it is being
        // checked gets the default, so the check never recurses.
        if (isset(self::$contents_checks[$product_id])) {
            return false;
        }

        self::$contents_checks[$product_id] = true;

        try {
            /**
             * Filter whether a product is priced from the products inside it.
             *
             * A product type whose price is built from other products' prices
             * returns true here and prices itself on
             * `arraysubs_member_discount_contents_unit_price`.
             *
             * @param bool        $priced_from_contents Whether the product is priced from its contents. Default false.
             * @param \WC_Product $product              The product.
             */
            return (bool) apply_filters('arraysubs_member_discount_priced_from_contents', false, $product);
        } finally {
            unset(self::$contents_checks[$product_id]);
        }
    }

    /**
     * The unit price of a product priced from its contents, with each product
     * inside it at the price this member pays for that product: its per-item
     * member price when one applies, otherwise its stored catalogue price.
     *
     * With user 0 each of them counts at its catalogue price, which gives the
     * product's price without member pricing.
     *
     * @param \WC_Product $product         Product priced from its contents.
     * @param int         $user_id         Member to price for (0 = no member pricing).
     * @param int|null    $subscription_id Subscription context, or null for all of the member's subscriptions.
     * @return float|null The unit price, or null when the product is not priced
     *                    from its contents or its product type did not price it.
     */
    public static function getContentsUnitPrice(\WC_Product $product, int $user_id, ?int $subscription_id = null): ?float
    {
        $cache_key = $user_id . '_' . $product->get_id() . '_' . ($subscription_id ?? 'all');

        if (array_key_exists($cache_key, self::$contents_price_cache)) {
            return self::$contents_price_cache[$cache_key];
        }

        if (!self::isPricedFromContents($product)) {
            return null;
        }

        $content_unit_price = static function ($content) use ($user_id, $subscription_id): float {
            if (!$content instanceof \WC_Product) {
                return 0.0;
            }

            $member_price = self::getDiscountedPriceForMode($content, $user_id, 'per_item', $subscription_id);

            return $member_price !== false
                ? (float) $member_price
                : (float) $content->get_price('edit');
        };

        /**
         * Filter the unit price of a product priced from its contents.
         *
         * The product type that returns true on
         * `arraysubs_member_discount_priced_from_contents` returns the price
         * here, computed the way its cart line is priced, with each product
         * inside it at the unit price `$content_unit_price` returns for it.
         *
         * @param float|null  $price              Null until the product type prices the product.
         * @param \WC_Product $product            The product priced from its contents.
         * @param callable    $content_unit_price Takes a product inside it, returns that product's unit price (float) for this context.
         * @param int         $user_id            Member priced for (0 = no member pricing).
         * @param int|null    $subscription_id    Subscription context, or null.
         */
        $price = apply_filters('arraysubs_member_discount_contents_unit_price', null, $product, $content_unit_price, $user_id, $subscription_id);

        $price = is_numeric($price) && is_finite((float) $price)
            ? max(0.0, round((float) $price, wc_get_price_decimals()))
            : null;

        // Inside the engine's own calculation, or while a callback decides
        // whether a product is priced from its contents, a content can miss
        // its member price, so a price worked out there is not kept.
        if (!self::$calculating && empty(self::$contents_checks)) {
            self::$contents_price_cache[$cache_key] = $price;
        }

        return $price;
    }

    /**
     * Whether a member pays less than other customers for a product priced
     * from its contents: its unit price with the member prices of its
     * contents is below its unit price without member pricing (see
     * getContentsUnitPrice()).
     *
     * Such a product gets no member sale price of its own, so this is what
     * marks it as on sale for the member, as a member price marks any other
     * product (see DiscountHooks::filterIsOnSale()).
     *
     * @param \WC_Product $product         Product object.
     * @param int         $user_id         User ID (0 = guest).
     * @param int|null    $subscription_id Subscription context, or null for all of the member's subscriptions.
     * @return bool
     */
    public static function hasContentsMemberPrice(\WC_Product $product, int $user_id, ?int $subscription_id = null): bool
    {
        if (!arraysubs_is_members_access_enabled()) {
            return false;
        }

        $product_id = $product->get_id();

        // No content has a member price inside the engine's own calculation,
        // and a callback that asks again during this check, the qualifying
        // rule evaluation included, gets false.
        if (
            $user_id <= 0
            || self::$calculating
            || isset(self::$contents_sale_checks[$product_id])
            || !self::isPricedFromContents($product)
        ) {
            return false;
        }

        self::$contents_sale_checks[$product_id] = true;

        try {
            if (empty(self::getQualifyingRules($user_id, $subscription_id))) {
                return false;
            }

            $member_price    = self::getContentsUnitPrice($product, $user_id, $subscription_id);
            $catalogue_price = $member_price === null ? null : self::getContentsUnitPrice($product, 0);
        } finally {
            unset(self::$contents_sale_checks[$product_id]);
        }

        return $member_price !== null && $catalogue_price !== null && $member_price < $catalogue_price;
    }

    /**
     * Check whether a user qualifies for any discount rule.
     *
     * Lightweight check — does not resolve per-product targeting.
     *
     * @param int $user_id User ID.
     * @return bool
     */
    public static function userHasDiscounts(int $user_id): bool
    {
        if ($user_id <= 0) {
            return false;
        }

        return !empty(self::getQualifyingRules($user_id));
    }

    /**
     * Check whether a user qualifies for free shipping through any rule.
     *
     * Lightweight check — does not resolve per-package targeting. Use
     * getFreeShippingRule() when the shipping package is known.
     *
     * @param int $user_id User ID.
     * @return bool
     */
    public static function userHasFreeShipping(int $user_id): bool
    {
        if ($user_id <= 0) {
            return false;
        }

        foreach (self::getQualifyingRules($user_id) as $rule) {
            if (!empty($rule['free_shipping'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Resolve the free shipping rule that applies to a shipping package.
     *
     * Returns the first qualifying rule that both grants free shipping and
     * matches the package contents. Every rule — whatever its target scope —
     * requires at least one product in the package that passes the rule's
     * targeting and exclusions (falling back to the cart when no package is
     * supplied).
     *
     * @param int        $user_id User ID (0 = guest).
     * @param array|null $package WooCommerce shipping package, or null to use the cart.
     * @return array|null The matched rule, or null when free shipping does not apply.
     */
    public static function getFreeShippingRule(int $user_id, ?array $package = null): ?array
    {
        if (!arraysubs_is_members_access_enabled()) {
            return null;
        }

        $matched = null;

        if ($user_id > 0) {
            foreach (self::getQualifyingRules($user_id) as $rule) {
                if (empty($rule['free_shipping'])) {
                    continue;
                }

                if (!self::packageMatchesRule($rule, $package)) {
                    continue;
                }

                $matched = $rule;
                break;
            }
        }

        /**
         * Filter the free shipping rule resolved for a user and shipping package.
         *
         * Return null to withhold free shipping, or a rule array to grant it.
         *
         * @since 1.13.0
         *
         * @param array|null $matched The matched free shipping rule, or null.
         * @param int        $user_id The user being evaluated.
         * @param array|null $package The shipping package being evaluated, if any.
         */
        $matched = apply_filters('arraysubs_member_free_shipping_rule', $matched, $user_id, $package);

        return is_array($matched) ? $matched : null;
    }

    /**
     * Get the cart-level member discount to apply as a negative fee.
     *
     * Per-cart rules are evaluated against the eligible cart subtotal, then any
     * already-applied per-item member savings for those same items are deducted
     * so discounts never stack on the same scope. The fee is capped at what the
     * matching lines still charge after those savings and after coupons, so it
     * never comes off products the rule does not target.
     *
     * @param \WC_Cart $cart    WooCommerce cart.
     * @param int      $user_id Current user ID.
     * @return array{amount: float, rule: array|null, charge_source_weights: array<string, float>}
     */
    public static function getCartDiscountData(\WC_Cart $cart, int $user_id): array
    {
        if ($user_id <= 0) {
            return [
                'amount'         => 0.0,
                'rule'           => null,
                'charge_source_weights' => [],
            ];
        }

        $qualifying = self::getQualifyingRules($user_id);
        if (empty($qualifying)) {
            return [
                'amount'         => 0.0,
                'rule'           => null,
                'charge_source_weights' => [],
            ];
        }

        $best_amount  = 0.0;
        $best_rule    = null;
        $best_sources = [];
        $cart_items   = $cart->get_cart();

        foreach ($qualifying as $rule) {
            if (($rule['apply_to'] ?? 'per_item') !== 'per_cart') {
                continue;
            }

            $eligible_subtotal   = 0.0;
            $existing_item_saves = 0.0;
            $eligible_sources    = [];

            foreach ($cart_items as $cart_item_key => $cart_item) {
                $context = self::getCartItemContext($cart_item, $cart_item_key, $cart_items, $user_id);
                if ($context === null) {
                    continue;
                }

                $product = $context['product'];
                $qty     = $context['quantity'];

                if (!self::productMatchesRule($context['product_id'], $context['parent_id'], $product, $rule)) {
                    continue;
                }

                $base_price = $context['unit_subtotal'];
                if (!is_finite($base_price) || $base_price <= 0) {
                    continue;
                }

                $eligible_line_total = $base_price * $qty;
                if (!is_finite($eligible_line_total) || $eligible_line_total <= 0) {
                    continue;
                }

                $eligible_subtotal += $eligible_line_total;
                $line_item_saves = 0.0;

                $per_item_price = self::getDiscountedPriceForMode($product, $user_id, 'per_item');
                if ($per_item_price !== false && $per_item_price < $base_price) {
                    $line_item_saves = min(
                        $eligible_line_total,
                        max(0.0, ($base_price - $per_item_price) * $qty)
                    );
                }

                $existing_item_saves += $line_item_saves;

                // A cart-level fee is applied after per-item member pricing and
                // after coupons. Weight and cap it by the value that is still
                // present on each source, otherwise a fully discounted line can
                // receive a negative fee allocation and produce a negative
                // subscription charge, and the fee would come off other products.
                $remaining_line_total = max(
                    0.0,
                    $eligible_line_total - $line_item_saves - self::getLineCouponDiscount($cart_item)
                );
                if ($remaining_line_total > 0) {
                    $eligible_sources[$cart_item_key] = (
                        $eligible_sources[$cart_item_key] ?? 0.0
                    ) + $remaining_line_total;
                }
            }

            $remaining_eligible_subtotal = array_sum($eligible_sources);

            if (
                !is_finite($eligible_subtotal)
                || !is_finite($existing_item_saves)
                || !is_finite($remaining_eligible_subtotal)
                || $eligible_subtotal <= 0
                || $remaining_eligible_subtotal <= 0
            ) {
                continue;
            }

            $discount_amount = self::calculateCartRuleDiscount($eligible_subtotal, $rule, $user_id);
            if (!is_finite($discount_amount)) {
                continue;
            }

            $discount_amount = max(0, min(
                $remaining_eligible_subtotal,
                $discount_amount - $existing_item_saves
            ));

            if ($discount_amount > $best_amount) {
                $best_amount  = $discount_amount;
                $best_rule    = $rule;
                $best_sources = $eligible_sources;
            }
        }

        return [
            'amount'         => round($best_amount, wc_get_price_decimals()),
            'rule'           => $best_rule,
            'charge_source_weights' => array_filter(
                $best_sources,
                static fn($amount) => (float) $amount > 0
            ),
        ];
    }

    /**
     * Build the effective cart item context used for per-cart discount evaluation.
     *
     * This gives third-party product/container plugins a stable extension point to
     * remap child items to parent products or skip hidden/zero-priced child lines.
     *
     * @param array  $cart_item     Cart item data.
     * @param string $cart_item_key Cart item key.
     * @param array  $cart_items    Full cart contents.
     * @param int    $user_id       Current user ID.
     * @return array<string, mixed>|null
     */
    private static function getCartItemContext(array $cart_item, string $cart_item_key, array $cart_items, int $user_id): ?array
    {
        if (empty($cart_item['data']) || !($cart_item['data'] instanceof \WC_Product)) {
            return null;
        }

        $product         = $cart_item['data'];
        $quantity        = max(1, absint($cart_item['quantity'] ?? 1));
        $line_subtotal   = isset($cart_item['line_subtotal']) ? (float) $cart_item['line_subtotal'] : null;
        $container_key   = self::getContainerParentCartItemKey($cart_item);
        $is_child_line   = !empty($container_key);
        $eligible_total  = self::getEligibleLineTotal($cart_item, $product, $user_id, $quantity, $line_subtotal);
        $unit_subtotal   = $quantity > 0 ? ($eligible_total / $quantity) : 0.0;

        $context = [
            'cart_item_key'       => $cart_item_key,
            'cart_item'           => $cart_item,
            'product'             => $product,
            'product_id'          => $product->get_id(),
            'parent_id'           => $product->get_parent_id(),
            'quantity'            => $quantity,
            'line_subtotal'       => $line_subtotal,
            'eligible_subtotal'   => $eligible_total,
            'unit_subtotal'       => $unit_subtotal,
            'container_parent_key' => $container_key,
            'is_container_child'  => $is_child_line,
            'container_parent'    => ($container_key && isset($cart_items[$container_key])) ? $cart_items[$container_key] : null,
        ];

        /**
         * Filter the resolved cart item context used during per-cart discount evaluation.
         *
         * Third-party bundle/composite/container plugins can remap the effective
         * product IDs here or provide custom subtotal logic for child items.
         *
         * @since 1.9.0
         *
         * @param array  $context       Resolved cart item context.
         * @param array  $cart_item     Original cart item.
         * @param string $cart_item_key Cart item key.
         * @param int    $user_id       Current user ID.
         */
        $context = apply_filters(
            'arraysubs_member_discount_cart_item_context',
            $context,
            $cart_item,
            $cart_item_key,
            $user_id
        );

        if (empty($context['product']) || !($context['product'] instanceof \WC_Product)) {
            return null;
        }

        $context_line_subtotal = isset($context['line_subtotal']) ? (float) $context['line_subtotal'] : $line_subtotal;
        $context_unit_subtotal = isset($context['unit_subtotal']) ? (float) $context['unit_subtotal'] : $unit_subtotal;
        $context_is_child_line = !empty($context['is_container_child']);

        $should_skip = $context_is_child_line
            && (($context_line_subtotal !== null && $context_line_subtotal <= 0) || $context_unit_subtotal <= 0);

        /**
         * Filter whether a cart item should be skipped during per-cart discount evaluation.
         *
         * Defaults to skipping linked container child lines that have no standalone
         * subtotal, which avoids double-discounting bundled/composite children.
         *
         * @since 1.9.0
         *
         * @param bool  $should_skip Whether the cart item should be skipped.
         * @param array $context     Resolved cart item context.
         * @param array $cart_item   Original cart item.
         * @param int   $user_id     Current user ID.
         */
        $should_skip = (bool) apply_filters(
            'arraysubs_member_discount_skip_cart_item',
            $should_skip,
            $context,
            $cart_item,
            $user_id
        );

        return $should_skip ? null : $context;
    }

    /**
     * The amount a per-cart rule counts for a cart line, before coupons.
     *
     * Once the cart has priced a line, that is what the line costs today: a
     * prorated or plan-change first charge counts that amount. A line that
     * starts a free trial counts 0, whatever the member price, because it
     * charges nothing today.
     *
     * The catalogue price counts instead only while the cart has not priced
     * the line yet, or when the member per-item price itself took the line to
     * 0. The per-item saving on that line is then deducted from the per-cart
     * discount, so the two rules never stack on the same product.
     *
     * getCartDiscountData() then caps the discount at what the matching lines
     * still charge after per-item savings and coupons.
     *
     * @param array       $cart_item     Cart item data.
     * @param \WC_Product $product       Cart line product.
     * @param int         $user_id       Current user ID.
     * @param int         $quantity      Line quantity.
     * @param float|null  $line_subtotal Line subtotal the cart calculated, or null before it did.
     * @return float
     */
    private static function getEligibleLineTotal(array $cart_item, \WC_Product $product, int $user_id, int $quantity, ?float $line_subtotal): float
    {
        if ($line_subtotal !== null && $line_subtotal > 0) {
            return $line_subtotal;
        }

        if (self::startsFreeTrial($cart_item)) {
            return 0.0;
        }

        if ($line_subtotal !== null) {
            $member_price = self::getDiscountedPriceForMode($product, $user_id, 'per_item');

            if ($member_price === false || (float) $member_price > 0) {
                return 0.0;
            }
        }

        return self::getCatalogueUnitPrice($product) * $quantity;
    }

    /**
     * Whether a cart line starts a subscription with a free trial, by the rule
     * the subscription cart applies: such a line charges nothing today.
     *
     * @param array $cart_item Cart item data.
     * @return bool
     */
    private static function startsFreeTrial(array $cart_item): bool
    {
        $data = arraysubs_get_cart_item_subscription_data($cart_item);

        return is_array($data) && CartSummary::hasTrial($data, $cart_item);
    }

    /**
     * What coupons took off a cart line the cart has priced.
     *
     * WooCommerce applies coupons before cart fees, so when the per-cart fee is
     * calculated a priced line charges its line total, not its subtotal. Read
     * from the cart line itself, not the filterable context.
     *
     * @param array $cart_item Cart item data.
     * @return float
     */
    private static function getLineCouponDiscount(array $cart_item): float
    {
        $line_subtotal = isset($cart_item['line_subtotal']) ? (float) $cart_item['line_subtotal'] : 0.0;

        if ($line_subtotal <= 0 || !isset($cart_item['line_total'])) {
            return 0.0;
        }

        return max(0.0, $line_subtotal - (float) $cart_item['line_total']);
    }

    /**
     * The unit price the catalogue charges before member pricing: the sale
     * price while it applies (see hasActiveSale()), the regular price otherwise.
     *
     * @param \WC_Product $product Product object.
     * @return float
     */
    private static function getCatalogueUnitPrice(\WC_Product $product): float
    {
        $regular_price = (float) $product->get_regular_price('edit');
        if ($regular_price <= 0) {
            return 0.0;
        }

        if (self::hasActiveSale($product)) {
            return max(0.0, (float) $product->get_sale_price('edit'));
        }

        return $regular_price;
    }

    /**
     * Whether the product's sale price applies now.
     *
     * WooCommerce's own rule: a sale price below the regular price, 0
     * included, within the sale dates. A sale whose end date has passed still
     * counts while WooCommerce keeps charging it (its stored active price is
     * still the sale price until it processes the sale's end), so a member is
     * never charged more than other customers in that window.
     *
     * @param \WC_Product $product Product object.
     * @return bool
     */
    private static function hasActiveSale(\WC_Product $product): bool
    {
        if ($product->is_on_sale('edit')) {
            return true;
        }

        $sale_price = $product->get_sale_price('edit');
        if ('' === (string) $sale_price || (float) $sale_price >= (float) $product->get_regular_price('edit')) {
            return false;
        }

        // The stored price, not the object's: a cart line's price can be set in memory.
        $active_price = get_post_meta($product->get_id(), '_price', true);
        $decimals     = wc_get_price_decimals();

        return '' !== (string) $active_price
            && round((float) $active_price, $decimals) === round((float) $sale_price, $decimals);
    }

    /**
     * Get all qualifying rules for a user.
     *
     * The result is cached per request so condition evaluation only runs once,
     * regardless of how many products are displayed.
     *
     * @param int $user_id User ID.
     * @return array Array of qualifying discount rule arrays.
     */
    public static function getQualifyingRules(int $user_id, ?int $subscription_id = null): array
    {
        if (!arraysubs_is_members_access_enabled()) {
            return [];
        }

        $cache_key = $user_id . '_' . ($subscription_id ?? 'all');
        if (isset(self::$qualifying_cache[$cache_key])) {
            return self::$qualifying_cache[$cache_key];
        }

        $rules = self::getRules();
        if (empty($rules)) {
            self::$qualifying_cache[$cache_key] = [];
            return [];
        }

        $evaluator          = new ConditionEvaluator('purchase', $subscription_id);
        $schedule_evaluator = new ScheduleEvaluator('purchase', $subscription_id);
        $qualifying         = [];

        foreach ($rules as $rule) {
            if (empty($rule['enabled'])) {
                continue;
            }

            $conditions = $rule['conditions'] ?? [];
            if (empty($conditions['rules'])) {
                // No conditions ⇒ rule applies to everyone logged-in
                // Still check dripping schedule
                if ($schedule_evaluator->isScheduleSatisfied($user_id, $rule)) {
                    $qualifying[] = $rule;
                }
                continue;
            }

            if ($evaluator->evaluate($user_id, $conditions)) {
                // Conditions pass — check dripping schedule
                if ($schedule_evaluator->isScheduleSatisfied($user_id, $rule)) {
                    $qualifying[] = $rule;
                }
            }
        }

        /**
         * Filter the qualifying discount rules for a user.
         *
         * Allows third-party plugins to add, remove, or modify which discount
         * rules a specific user qualifies for.
         *
         * @since 1.9.0
         *
         * @param array $qualifying Array of qualifying rule arrays.
         * @param int   $user_id    The user being evaluated.
         * @param array $rules      The full set of enabled discount rules.
         */
        $qualifying = apply_filters('arraysubs_member_discount_qualifying', $qualifying, $user_id, $rules);

        self::$qualifying_cache[$cache_key] = $qualifying;

        return $qualifying;
    }

    /**
     * Clear all request-level caches.
     *
     * Called on user switch or when rules change.
     *
     * @return void
     */
    public static function clearCache(): void
    {
        self::$qualifying_cache     = [];
        self::$price_cache          = [];
        self::$details_cache        = [];
        self::$contents_price_cache = [];
        self::$rules                = null;
    }

    // ──────────────────────────────────────────────
    // Internal helpers.
    // ──────────────────────────────────────────────

    /**
     * Get discount rules from settings.
     *
     * @return array
     */
    public static function getRules(): array
    {
        if (self::$rules !== null) {
            return self::$rules;
        }

        $rules = arraysubs_get_setting('members_access.discount_rules', []);

        if (!is_array($rules)) {
            $rules = [];
        }

        /**
         * Filter discount rules before evaluation.
         *
         * Allows third-party plugins to inject or modify discount rules
         * programmatically (e.g. time-limited promotions, external CRM tiers).
         *
         * @since 1.9.0
         *
         * @param array $rules The raw discount rules from settings.
         */
        self::$rules = apply_filters('arraysubs_discount_rules', $rules);

        return self::$rules;
    }

    /**
     * Compute the member price details for a specific product and user.
     *
     * When multiple rules match the same product the best (highest) discount
     * wins — no stacking across rules.
     *
     * @param \WC_Product $product  WooCommerce product.
     * @param int         $user_id  User ID.
     * @param string      $apply_to Apply mode to evaluate.
     * @return array{price: float, base_price: float, rule: array, discount_type: string, discount_value: float, apply_to: string}|null
     */
    private static function computeDiscountDetails(\WC_Product $product, int $user_id, string $apply_to = 'per_item', ?int $subscription_id = null): ?array
    {
        $qualifying = self::getQualifyingRules($user_id, $subscription_id);
        if (empty($qualifying)) {
            return null;
        }

        $base_price = self::getBasePrice($product, $user_id);
        if ($base_price <= 0) {
            return null;
        }
        $sale_price      = $product->get_sale_price('edit');
        $stack_with_sale = self::shouldStackWithSale($product, $user_id);
        $has_sale        = self::hasActiveSale($product);

        $product_id = $product->get_id();
        $parent_id  = $product->get_parent_id();

        // Collect the best discount across all qualifying rules
        $best_price = null;
        $best_rule  = null;
        $best_type  = '';
        $best_value = 0.0;

        foreach ($qualifying as $rule) {
            if (($rule['apply_to'] ?? 'per_item') !== $apply_to) {
                continue;
            }

            if (!self::productMatchesRule($product_id, $parent_id, $product, $rule)) {
                continue;
            }

            $discount_type  = $rule['discount_type'] ?? 'percentage';
            $discount_value = (float) ($rule['discount_value'] ?? 0);

            if ($discount_value <= 0) {
                continue;
            }

            /**
             * Filter the discount amount before applying.
             *
             * @since 1.9.0
             *
             * @param float       $discount_value The raw discount value.
             * @param string      $discount_type  'percentage' or 'fixed'.
             * @param array       $rule           The discount rule array.
             * @param \WC_Product $product        The product.
             * @param int         $user_id        The user ID.
             */
            $discount_value = (float) apply_filters(
                'arraysubs_member_discount_amount',
                $discount_value,
                $discount_type,
                $rule,
                $product,
                $user_id
            );

            if ($discount_value <= 0) {
                continue;
            }

            $price = self::calculateDiscountedPriceFromRule(
                $base_price,
                $discount_type,
                $discount_value
            );

            // Ensure price never goes below zero
            $price = max(0, $price);

            if ($best_price === null || $price < $best_price) {
                $best_price = $price;
                $best_rule  = $rule;
                $best_type  = $discount_type;
                $best_value = $discount_value;
            }
        }

        if ($best_price === null) {
            return null;
        }

        // If member discount is worse than existing sale price, prefer sale price
        if ($has_sale && !$stack_with_sale && (float) $sale_price <= $best_price) {
            return null;
        }

        /**
         * Filter the final discounted price.
         *
         * @since 1.9.0
         *
         * @param float       $best_price The computed discounted price.
         * @param float       $base_price The base price used for the calculation.
         * @param \WC_Product $product    The product.
         * @param int         $user_id    The user ID.
         */
        $best_price = (float) apply_filters(
            'arraysubs_member_discount_price',
            $best_price,
            $base_price,
            $product,
            $user_id
        );

        return [
            'price'          => max(0, round($best_price, wc_get_price_decimals())),
            'base_price'     => round($base_price, wc_get_price_decimals()),
            'rule'           => $best_rule,
            'discount_type'  => $best_type,
            'discount_value' => $best_value,
            'apply_to'       => $apply_to,
        ];
    }

    /**
     * Check whether a product matches a rule's target scope and exclusions.
     *
     * @param int         $product_id Product (or variation) ID.
     * @param int         $parent_id  Parent product ID (0 for simple products).
     * @param \WC_Product $product    Product object.
     * @param array       $rule       Discount rule.
     * @return bool
     */
    public static function productMatchesRule(int $product_id, int $parent_id, \WC_Product $product, array $rule): bool
    {
        // ── Exclusions first (fast reject) ──────────────
        $effective_id = $parent_id > 0 ? $parent_id : $product_id;

        $exclusion_product_ids  = array_map('absint', $rule['exclusion_product_ids'] ?? []);
        $exclusion_category_ids = array_map('absint', $rule['exclusion_category_ids'] ?? []);

        if (!empty($exclusion_product_ids)) {
            if (in_array($product_id, $exclusion_product_ids, true) || in_array($effective_id, $exclusion_product_ids, true)) {
                return false;
            }
        }

        if (!empty($exclusion_category_ids)) {
            $product_cats = self::getProductCategoryIds($effective_id);
            if (array_intersect($product_cats, $exclusion_category_ids)) {
                return false;
            }
        }

        // ── Target scope ────────────────────────────────
        $scope = $rule['target_scope'] ?? 'all';

        if ($scope === 'all') {
            $matches = true;

            return (bool) apply_filters(
                'arraysubs_member_discount_rule_matches_product',
                $matches,
                $rule,
                $product,
                $product_id,
                $parent_id
            );
        }

        if ($scope === 'specific_products') {
            $target_ids = array_map('absint', $rule['target_product_ids'] ?? []);
            $matches = in_array($product_id, $target_ids, true) || in_array($effective_id, $target_ids, true);

            return (bool) apply_filters(
                'arraysubs_member_discount_rule_matches_product',
                $matches,
                $rule,
                $product,
                $product_id,
                $parent_id
            );
        }

        if ($scope === 'specific_categories') {
            $target_cat_ids = array_map('absint', $rule['target_category_ids'] ?? []);
            if (empty($target_cat_ids)) {
                return false;
            }
            $product_cats = self::getProductCategoryIds($effective_id);
            $matches = !empty(array_intersect($product_cats, $target_cat_ids));

            return (bool) apply_filters(
                'arraysubs_member_discount_rule_matches_product',
                $matches,
                $rule,
                $product,
                $product_id,
                $parent_id
            );
        }

        if ($scope === 'specific_tags') {
            $target_tag_ids = array_map('absint', $rule['target_tag_ids'] ?? []);
            if (empty($target_tag_ids)) {
                return false;
            }
            $product_tags = self::getProductTagIds($effective_id);
            $matches = !empty(array_intersect($product_tags, $target_tag_ids));

            return (bool) apply_filters(
                'arraysubs_member_discount_rule_matches_product',
                $matches,
                $rule,
                $product,
                $product_id,
                $parent_id
            );
        }

        return (bool) apply_filters(
            'arraysubs_member_discount_rule_matches_product',
            false,
            $rule,
            $product,
            $product_id,
            $parent_id
        );
    }

    /**
     * Check whether a shipping package satisfies a rule's product targeting.
     *
     * Every scope — including "all products" — is resolved through
     * productMatchesRule(), so a package matches only when at least one of its
     * products passes both the rule's targeting and its exclusions. Contents
     * come from the supplied package, falling back to the cart when no package
     * is given. Without any cart context at all a rule scoped to "all products"
     * still matches, while a targeted rule cannot be verified and does not.
     *
     * @param array      $rule    Discount rule.
     * @param array|null $package WooCommerce shipping package, or null to use the cart.
     * @return bool
     */
    private static function packageMatchesRule(array $rule, ?array $package): bool
    {
        $contents = null;

        if (is_array($package)) {
            $contents = (isset($package['contents']) && is_array($package['contents'])) ? $package['contents'] : [];
        } elseif (function_exists('WC') && WC()->cart instanceof \WC_Cart) {
            $contents = WC()->cart->get_cart();
        }

        if (!is_array($contents)) {
            return (($rule['target_scope'] ?? 'all') === 'all');
        }

        foreach ($contents as $item) {
            if (!is_array($item) || empty($item['data']) || !($item['data'] instanceof \WC_Product)) {
                continue;
            }

            $product = $item['data'];

            if (self::productMatchesRule($product->get_id(), $product->get_parent_id(), $product, $rule)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Resolve the base price used for member discount calculations.
     *
     * The regular price, or the sale price while it applies (see
     * hasActiveSale()) when member discounts stack on sales.
     *
     * @param \WC_Product $product Product object.
     * @param int         $user_id Current user ID.
     * @return float
     */
    private static function getBasePrice(\WC_Product $product, int $user_id): float
    {
        $regular_price = (float) $product->get_regular_price('edit');
        if ($regular_price <= 0) {
            return 0.0;
        }

        if (self::hasActiveSale($product) && self::shouldStackWithSale($product, $user_id)) {
            return max(0.0, (float) $product->get_sale_price('edit'));
        }

        return $regular_price;
    }

    /**
     * Determine whether member discounts stack on WooCommerce sale prices.
     *
     * @param \WC_Product $product Product object.
     * @param int         $user_id Current user ID.
     * @return bool
     */
    private static function shouldStackWithSale(\WC_Product $product, int $user_id): bool
    {
        return (bool) apply_filters('arraysubs_member_discount_stack_with_sale', false, $product, $user_id);
    }

    /**
     * Calculate the discounted product price from a rule definition.
     *
     * @param float  $base_price      Base price.
     * @param string $discount_type   Discount type.
     * @param float  $discount_value  Discount value.
     * @return float
     */
    private static function calculateDiscountedPriceFromRule(float $base_price, string $discount_type, float $discount_value): float
    {
        if ($discount_type === 'percentage') {
            $discount_value = min($discount_value, 100);

            return max(0, $base_price - ($base_price * ($discount_value / 100)));
        }

        return max(0, $base_price - min($discount_value, $base_price));
    }

    /**
     * Calculate the discount amount for a per-cart rule.
     *
     * @param float $eligible_subtotal Eligible cart subtotal.
     * @param array $rule              Discount rule.
     * @param int   $user_id           Current user ID.
     * @return float
     */
    private static function calculateCartRuleDiscount(float $eligible_subtotal, array $rule, int $user_id): float
    {
        $discount_type  = $rule['discount_type'] ?? 'fixed';
        $discount_value = (float) ($rule['discount_value'] ?? 0);

        if ($discount_value <= 0 || $eligible_subtotal <= 0) {
            return 0.0;
        }

        if ($discount_type === 'percentage') {
            $discount_value = min($discount_value, 100);
            $discount_value = $eligible_subtotal * ($discount_value / 100);
        }

        $discount_value = min($discount_value, $eligible_subtotal);

        /**
         * Filter the computed per-cart member discount amount.
         *
         * @since 1.9.0
         *
         * @param float $discount_value    The computed discount amount.
         * @param float $eligible_subtotal The eligible subtotal for the matched cart items.
         * @param array $rule              The discount rule array.
         * @param int   $user_id           The current user ID.
         */
        return (float) apply_filters(
            'arraysubs_member_cart_discount_amount',
            $discount_value,
            $eligible_subtotal,
            $rule,
            $user_id
        );
    }

    /**
     * Get the linked container/parent cart item key for common product plugin patterns.
     *
     * @param array $cart_item Cart item data.
     * @return string
     */
    private static function getContainerParentCartItemKey(array $cart_item): string
    {
        $candidate_keys = [
            'bundled_by',
            'composite_parent',
            'mnm_container',
            'container_cart_item_key',
            'woosb_parent_key',
            'woosb_parent',
            'force_sell_parent',
        ];

        /**
         * Filter supported cart item keys used to detect linked container/parent lines.
         *
         * @since 1.9.0
         *
         * @param array $candidate_keys List of cart item meta keys that store a parent cart item key.
         * @param array $cart_item       Cart item data.
         */
        $candidate_keys = apply_filters('arraysubs_member_discount_container_cart_item_keys', $candidate_keys, $cart_item);

        if (!is_array($candidate_keys)) {
            return '';
        }

        foreach ($candidate_keys as $key) {
            if (!empty($cart_item[$key]) && is_string($cart_item[$key])) {
                return $cart_item[$key];
            }
        }

        return '';
    }

    /**
     * Get product category IDs.
     *
     * @param int $product_id Product ID (simple or parent).
     * @return int[]
     */
    private static function getProductCategoryIds(int $product_id): array
    {
        $terms = get_the_terms($product_id, 'product_cat');
        if (is_wp_error($terms) || empty($terms)) {
            return [];
        }

        return wp_list_pluck($terms, 'term_id');
    }

    /**
     * Get product tag IDs.
     *
     * @param int $product_id Product ID (simple or parent).
     * @return int[]
     */
    private static function getProductTagIds(int $product_id): array
    {
        $terms = get_the_terms($product_id, 'product_tag');
        if (is_wp_error($terms) || empty($terms)) {
            return [];
        }

        return wp_list_pluck($terms, 'term_id');
    }
}
