<?php

/**
 * Member Discount Hooks
 *
 * Integrates member-only discounts with all WooCommerce pricing surfaces.
 *
 * Pricing flow overview (order matters):
 * ┌─────────────────────────────────────────────────────┐
 * │  1. Catalog / Product page  (price display)         │
 * │     • woocommerce_product_get_price                 │
 * │     • woocommerce_product_get_sale_price             │
 * │     • woocommerce_product_is_on_sale                │
 * │     • woocommerce_get_price_html                    │
 * │     • woocommerce_variation_prices_price             │
 * │     • woocommerce_variation_prices_sale_price        │
 * │                                                     │
 * │  2. Cart  (line-item pricing / cart fees)           │
 * │     • Same product price hooks fire during totals    │
 * │     • woocommerce_cart_calculate_fees                │
 * │                                                     │
 * │  3. Checkout (order total)                          │
 * │     • Same product price hooks fire during totals    │
 * │                                                     │
 * │  4. Coupon coexistence                              │
 * │     • arraysubs_member_discount_stack_with_coupons   │
 * └─────────────────────────────────────────────────────┘
 *
 * All hooks are added at a late priority (100) so other plugins
 * (including subscription display helpers) have already set their values.
 * The one exception is the member price in the price HTML: it goes in at
 * priority 19, before the subscription billing suffix ("/ month", priority
 * 20) is appended, and its "Member Price" badge is appended at 100.
 *
 * A subscription cart line keeps the price the subscription engine set on
 * it (free trial, renewal-sync / segment prorate, checkout plan change, or
 * the recurring price); that price already includes the member price, and
 * the line's sale price never exceeds it.
 *
 * @package ArraySubs\Features\MembersAccess\Services
 * @since 1.9.0
 */

namespace ArraySubs\Features\MembersAccess\Services;

defined('ABSPATH') || exit;

use ArraySubs\Supports\Config;

/**
 * DiscountHooks class
 */
class DiscountHooks
{
    /**
     * Enable auto-loading
     *
     * @var bool
     */
    public static $loadable = true;

    /**
     * Constructor — registers all WooCommerce price hooks.
     */
    public function __construct()
    {
        // Only run on the frontend — not in admin (except AJAX), REST, or WP-CLI
        if ($this->isAdminContext()) {
            return;
        }

        // Only run when Members Access is enabled
        if (!arraysubs_is_members_access_enabled()) {
            return;
        }

        // ── Simple & grouped product prices ──
        add_filter('woocommerce_product_get_price', [$this, 'filterPrice'], 100, 2);
        add_filter('woocommerce_product_get_sale_price', [$this, 'filterSalePrice'], 100, 2);

        // ── Sale state of products priced from their contents (Pro bundles) ──
        add_filter('woocommerce_product_is_on_sale', [$this, 'filterIsOnSale'], 100, 2);

        // ── Variable product variation prices ──
        add_filter('woocommerce_product_variation_get_price', [$this, 'filterPrice'], 100, 2);
        add_filter('woocommerce_product_variation_get_sale_price', [$this, 'filterSalePrice'], 100, 2);

        // ── Variation price range (from–to display) ──
        add_filter('woocommerce_variation_prices_price', [$this, 'filterVariationPricesPrice'], 100, 3);
        add_filter('woocommerce_variation_prices_sale_price', [$this, 'filterVariationPricesSalePrice'], 100, 3);

        // ── Variation price hash — ensures cached ranges include member state ──
        add_filter('woocommerce_get_variation_prices_hash', [$this, 'addVariationPriceHash'], 100, 3);

        // ── Price HTML (strikethrough / "Member Price" badge) ──
        // The member price goes in before the subscription billing suffix
        // (priority 20) is appended; the badge follows the finished price.
        add_filter('woocommerce_get_price_html', [$this, 'filterPriceHtml'], 19, 2);
        add_filter('woocommerce_get_price_html', [$this, 'appendPriceBadge'], 100, 2);

        // ── Coupon coexistence ──
        add_filter('woocommerce_coupon_is_valid', [$this, 'maybeLimitCoupons'], 100, 3);

        // ── Per-cart fixed discounts ──
        add_action('woocommerce_cart_calculate_fees', [$this, 'applyCartDiscount'], 30, 1);

        // ── Record member savings on the order, for the member report ──
        add_action('woocommerce_checkout_create_order_line_item', [$this, 'recordLineItemMemberDiscount'], 20, 4);
        add_action('woocommerce_checkout_create_order_fee_item', [$this, 'recordFeeMemberDiscount'], 20, 4);

        // ── Cache invalidation on login / logout ──
        add_action('wp_login', [DiscountEngine::class, 'clearCache']);
        add_action('wp_logout', [DiscountEngine::class, 'clearCache']);
        add_action('woocommerce_checkout_order_processed', [DiscountEngine::class, 'clearCache']);

        // ── Frontend badge styles ──
        add_action('wp_enqueue_scripts', [$this, 'enqueueFrontendStyles']);
    }

    // ──────────────────────────────────────────────
    // Price filters.
    // ──────────────────────────────────────────────

    /**
     * Filter the product price for simple, grouped, and variation products.
     *
     * A subscription line the cart has already priced keeps that price: it
     * includes the member price (see isSubscriptionCartPrice()).
     *
     * @param string      $price Current price.
     * @param \WC_Product $product Product object.
     * @return string
     */
    public function filterPrice($price, $product)
    {
        if ($this->isSubscriptionCartPrice($product)) {
            return $price;
        }

        $discounted = DiscountEngine::getDiscountedPrice($product, get_current_user_id());
        if ($discounted !== false) {
            return (string) $discounted;
        }

        return $price;
    }

    /**
     * Filter the sale price — set it to the member discount so WooCommerce
     * automatically shows the strikethrough regular price.
     *
     * A subscription line the cart priced below the member price (a free
     * trial, or a prorated or plan-change first charge) reports that price as
     * its sale price, so the sale price never exceeds the price charged. The
     * line stays on sale either way.
     *
     * A product priced from its contents, such as a Pro subscription bundle,
     * keeps its own sale price: its price already holds the member prices of
     * its contents (see DiscountEngine::isPricedFromContents()).
     * filterIsOnSale() keeps it on sale for a member who pays less for it.
     *
     * @param string      $sale_price Current sale price.
     * @param \WC_Product $product    Product object.
     * @return string
     */
    public function filterSalePrice($sale_price, $product)
    {
        $discounted = DiscountEngine::getDiscountedPrice($product, get_current_user_id());
        if ($discounted === false) {
            return $sale_price;
        }

        if ($this->isSubscriptionCartPrice($product)) {
            $cart_price = $product->get_price('edit');

            if ('' !== (string) $cart_price && (float) $cart_price < (float) $discounted) {
                return (string) $cart_price;
            }
        }

        return (string) $discounted;
    }

    /**
     * Mark a product priced from its contents, such as a Pro subscription
     * bundle, as on sale while the current member pays less for it than
     * other customers (see DiscountEngine::hasContentsMemberPrice()).
     *
     * Such a product keeps its own sale price (see filterSalePrice()), so
     * this keeps it on sale for the member, as a member price keeps any other
     * product on sale: WooCommerce's sale flash, the Store API `on_sale` flag
     * and coupons set to exclude sale items treat both the same way.
     *
     * @param bool        $on_sale Whether the product is on sale.
     * @param \WC_Product $product Product object.
     * @return bool
     */
    public function filterIsOnSale($on_sale, $product)
    {
        if ($on_sale || !$product instanceof \WC_Product) {
            return $on_sale;
        }

        return DiscountEngine::hasContentsMemberPrice($product, get_current_user_id()) ? true : $on_sale;
    }

    /**
     * Filter variation prices used for the "from–to" range display.
     *
     * @param string                $price     The price.
     * @param \WC_Product_Variation $variation Variation product.
     * @param \WC_Product_Variable  $parent    Parent variable product.
     * @return string
     */
    public function filterVariationPricesPrice($price, $variation, $parent)
    {
        $discounted = DiscountEngine::getDiscountedPrice($variation, get_current_user_id());
        if ($discounted !== false) {
            return (string) $discounted;
        }

        return $price;
    }

    /**
     * Filter variation sale prices used for the "from–to" range display.
     *
     * @param string                $price     The sale price.
     * @param \WC_Product_Variation $variation Variation product.
     * @param \WC_Product_Variable  $parent    Parent variable product.
     * @return string
     */
    public function filterVariationPricesSalePrice($price, $variation, $parent)
    {
        $discounted = DiscountEngine::getDiscountedPrice($variation, get_current_user_id());
        if ($discounted !== false) {
            return (string) $discounted;
        }

        return $price;
    }

    /**
     * Add user-specific key to the variation price hash.
     *
     * WooCommerce caches variation price ranges per hash. Without a
     * user-specific component, logged-in members see stale (non-discounted)
     * prices from the transient cache.
     *
     * @param array                $hash        Hash components.
     * @param \WC_Product_Variable $product     Variable product.
     * @param bool                 $for_display Whether this is for display.
     * @return array
     */
    public function addVariationPriceHash($hash, $product, $for_display)
    {
        $user_id = get_current_user_id();
        if ($user_id > 0 && DiscountEngine::userHasDiscounts($user_id)) {
            $hash[] = 'arraysubs_member_' . $user_id;
        }

        return $hash;
    }

    // ──────────────────────────────────────────────
    // Price HTML.
    // ──────────────────────────────────────────────

    /**
     * Show the member price struck against the regular price.
     *
     * Runs before the subscription billing suffix ("/ month", priority 20) is
     * appended, so the suffix stays next to the price. WooCommerce's own sale
     * format and display prices are used (tax display and price suffix
     * included), so the price shown is the price charged. A product priced
     * from its contents, such as a Pro subscription bundle, has no member
     * price of its own (its price is built from its contents' member prices),
     * so its price HTML is left as it is, and a product type that prints its
     * own price HTML later keeps it.
     *
     * @param string      $html    Current price HTML.
     * @param \WC_Product $product Product object.
     * @return string
     */
    public function filterPriceHtml($html, $product)
    {
        if ($this->getDisplayedMemberPrice($product) === null) {
            return $html;
        }

        return '<span class="arraysubs-member-discount-amount">'
            . wc_format_sale_price(
                wc_get_price_to_display($product, ['price' => $product->get_regular_price()]),
                wc_get_price_to_display($product)
            )
            . '</span>'
            . $product->get_price_suffix();
    }

    /**
     * Append the "Member Price" badge and the saving to a price that
     * filterPriceHtml() discounted, once every other price filter has run.
     *
     * Nothing is added when a later filter replaced that price HTML.
     *
     * @param string      $html    Current price HTML.
     * @param \WC_Product $product Product object.
     * @return string
     */
    public function appendPriceBadge($html, $product)
    {
        if (false === strpos((string) $html, 'arraysubs-member-discount-amount')) {
            return $html;
        }

        $member = $this->getDisplayedMemberPrice($product);
        if ($member === null) {
            return $html;
        }

        $user_id       = get_current_user_id();
        $discounted    = $member['price'];
        $regular_price = $member['regular'];

        /**
         * Action fired after a discount is visually applied to a product price.
         *
         * Useful for analytics, logging, or cache-busting side effects.
         *
         * @since 1.9.0
         *
         * @param float       $discounted    The discounted price.
         * @param float       $regular_price The regular price before discount.
         * @param \WC_Product $product       The product.
         * @param int         $user_id       The current user.
         */
        do_action('arraysubs_member_discount_applied', $discounted, $regular_price, $product, $user_id);

        $badge_label = esc_html__('Member Price', 'arraysubs');

        /**
         * Filter the "Member Price" badge label shown next to discounted prices.
         *
         * @since 1.9.0
         *
         * @param string      $badge_label The badge label text.
         * @param \WC_Product $product     The product.
         * @param float       $discounted  The discounted price.
         */
        $badge_label = apply_filters('arraysubs_member_discount_badge_label', $badge_label, $product, $discounted);

        $savings_pct = round((($regular_price - $discounted) / $regular_price) * 100);

        $badge_html = '<span class="arraysubs-member-discount-badge">'
            . wp_kses_post((string) $badge_label)
            . '</span>';

        $savings_html = '';
        if ($savings_pct > 0) {
            $savings_html = '<span class="arraysubs-member-discount-savings">'
                . sprintf(
                    /* translators: %d: discount percentage */
                    esc_html__('Save %d%%', 'arraysubs'),
                    $savings_pct
                )
                . '</span>';
        }

        return '<span class="arraysubs-member-discount-price">'
            . $html . ' ' . $badge_html . ' ' . $savings_html
            . '</span>';
    }

    /**
     * The member price a product's price HTML shows and the regular price it
     * is struck against, or null when the current user has no per-item member
     * price on the product.
     *
     * Grouped and variable products show a range that the variation price
     * filters above already discount. A subscription line the cart has priced
     * shows what it charges today (see isSubscriptionCartPrice()).
     *
     * @param mixed $product Product object.
     * @return array{price: float, regular: float}|null
     */
    private function getDisplayedMemberPrice($product): ?array
    {
        if (
            !$product instanceof \WC_Product
            || $product->is_type(['variable', 'grouped'])
            || $this->isSubscriptionCartPrice($product)
        ) {
            return null;
        }

        $discounted = DiscountEngine::getDiscountedPrice($product, get_current_user_id());
        if ($discounted === false) {
            return null;
        }

        $regular_price = (float) $product->get_regular_price('edit');
        if ($regular_price <= 0 || $discounted >= $regular_price) {
            return null;
        }

        return ['price' => (float) $discounted, 'regular' => $regular_price];
    }

    // ──────────────────────────────────────────────
    // Coupon coexistence.
    // ──────────────────────────────────────────────

    /**
     * Apply the best per-cart member discount as a negative fee.
     *
     * @param \WC_Cart $cart Cart object.
     * @return void
     */
    public function applyCartDiscount($cart): void
    {
        if (!($cart instanceof \WC_Cart) || $cart->is_empty()) {
            return;
        }

        $user_id = get_current_user_id();
        if ($user_id <= 0) {
            return;
        }

        $discount = DiscountEngine::getCartDiscountData($cart, $user_id);
        if (empty($discount['amount']) || $discount['amount'] <= 0) {
            return;
        }

        $label = __('Member discount', 'arraysubs');

        /**
         * Filter the cart fee label for per-cart member discounts.
         *
         * @since 1.9.0
         *
         * @param string $label The fee label.
         * @param array  $rule  The matched discount rule.
         * @param int    $user_id Current user ID.
         */
        $label = apply_filters(
            'arraysubs_member_cart_discount_label',
            $label,
            $discount['rule'],
            $user_id
        );

        $charge_source_weights = isset($discount['charge_source_weights']) && is_array($discount['charge_source_weights'])
            ? array_filter(
                $discount['charge_source_weights'],
                static fn($amount) => (float) $amount > 0
            )
            : [];

        if (empty($charge_source_weights)) {
            return;
        }

        $cart->fees_api()->add_fee([
            'name'                      => $label,
            'amount'                    => -1 * (float) $discount['amount'],
            'taxable'                   => false,
            'tax_class'                 => '',
            'arraysubs_charge_source_weights' => $charge_source_weights,
            'arraysubs_member_discount' => $this->describeRule($discount['rule'], 'per_cart'),
        ]);
    }

    // ──────────────────────────────────────────────
    // Order records.
    // ──────────────────────────────────────────────

    /**
     * Keep the member price a product line was sold at, with the rule and
     * the price it replaced, so the member report can show the saving after
     * the rule has changed or the product has been repriced.
     *
     * @param \WC_Order_Item_Product $item          Order line.
     * @param string                 $cart_item_key Cart item key.
     * @param array                  $values        Cart item.
     * @param \WC_Order              $order         Order being created.
     * @return void
     */
    public function recordLineItemMemberDiscount($item, string $cart_item_key, array $values, $order): void
    {
        unset($cart_item_key);

        if (
            !$item instanceof \WC_Order_Item_Product
            || empty($values['data'])
            || !$values['data'] instanceof \WC_Product
        ) {
            return;
        }

        // The cart was priced for the current user; the order customer is the
        // same account on checkout, and the fallback covers stores that set it.
        $user_id = get_current_user_id();
        if ($user_id <= 0 && $order instanceof \WC_Order) {
            $user_id = (int) $order->get_customer_id();
        }

        $details = $user_id > 0 ? DiscountEngine::getDiscountDetails($values['data'], $user_id) : null;
        if (null === $details || $details['base_price'] <= $details['price']) {
            return;
        }

        $quantity = max(1, (int) $item->get_quantity());
        $decimals = wc_get_price_decimals();

        $item->update_meta_data('_arraysubs_member_discount', array_merge(
            $this->describeRule($details['rule'], 'per_item'),
            [
                'base_price' => round($details['base_price'], $decimals),
                'price'      => round($details['price'], $decimals),
                'quantity'   => $quantity,
                'amount'     => round(($details['base_price'] - $details['price']) * $quantity, $decimals),
            ]
        ));
    }

    /**
     * Keep the matched rule on the per-cart member discount fee line.
     *
     * @param \WC_Order_Item_Fee $item    Fee line.
     * @param string             $fee_key Cart fee key.
     * @param object             $fee     Cart fee.
     * @param \WC_Order          $order   Order being created.
     * @return void
     */
    public function recordFeeMemberDiscount($item, string $fee_key, $fee, $order): void
    {
        unset($fee_key, $order);

        if (
            !$item instanceof \WC_Order_Item_Fee
            || !is_object($fee)
            || empty($fee->arraysubs_member_discount)
            || !is_array($fee->arraysubs_member_discount)
        ) {
            return;
        }

        $item->update_meta_data('_arraysubs_member_discount', array_merge(
            $fee->arraysubs_member_discount,
            ['amount' => round(abs((float) $item->get_total()), wc_get_price_decimals())]
        ));
    }

    /**
     * Rule facts worth keeping on an order once the rule itself may change.
     *
     * @param array|null $rule     Matched discount rule.
     * @param string     $apply_to Apply mode the rule was used in.
     * @return array<string, mixed>
     */
    private function describeRule(?array $rule, string $apply_to): array
    {
        return [
            'rule_id'        => (string) ($rule['id'] ?? ''),
            'rule_name'      => (string) ($rule['name'] ?? ''),
            'discount_type'  => (string) ($rule['discount_type'] ?? 'percentage'),
            'discount_value' => (float) ($rule['discount_value'] ?? 0),
            'apply_to'       => $apply_to,
        ];
    }

    /**
     * Optionally prevent coupons when a member discount is active.
     *
     * By default member discounts and coupons coexist. Merchants can change
     * this behaviour via the `arraysubs_member_discount_stack_with_coupons` filter.
     *
     * @param bool          $valid     Whether the coupon is valid.
     * @param \WC_Coupon    $coupon    Coupon object.
     * @param \WC_Discounts $discounts Discounts context.
     *
     * @throws \Exception When coupon stacking is disabled via filter.
     * @return bool
     */
    public function maybeLimitCoupons($valid, $coupon, $discounts)
    {
        if (!$valid) {
            return $valid;
        }

        $user_id = get_current_user_id();
        if ($user_id <= 0 || !DiscountEngine::userHasDiscounts($user_id)) {
            return $valid;
        }

        /**
         * Filter whether member discounts coexist with coupons.
         *
         * Return false to prevent coupon usage when a member discount is active.
         *
         * @since 1.9.0
         *
         * @param bool       $allow   Whether to allow coupons alongside member discounts.
         * @param \WC_Coupon $coupon  The coupon being validated.
         * @param int        $user_id The current user.
         */
        $allow_stack = apply_filters('arraysubs_member_discount_stack_with_coupons', true, $coupon, $user_id);

        if (!$allow_stack) {
            throw new \Exception(
                esc_html__('Coupons cannot be used alongside your member discount.', 'arraysubs')
            );
        }

        return $valid;
    }

    // ──────────────────────────────────────────────
    // Frontend assets.
    // ──────────────────────────────────────────────

    /**
     * Enqueue the member discount badge stylesheet on the frontend.
     *
     * Only loads when the current user has qualifying discount rules.
     *
     * @return void
     */
    public function enqueueFrontendStyles(): void
    {
        $user_id = get_current_user_id();

        if ($user_id <= 0 || !DiscountEngine::userHasDiscounts($user_id)) {
            return;
        }

        $asset_file = Config::get('plugin.public_path') . 'build/member-discount.asset.php';
        $asset      = file_exists($asset_file)
            ? require $asset_file
            : ['dependencies' => [], 'version' => Config::get('plugin.version')];

        wp_enqueue_style(
            'arraysubs-member-discount',
            Config::get('plugin.public_url') . 'build/member-discount.css',
            [],
            $asset['version']
        );
    }

    // ──────────────────────────────────────────────
    // Utilities.
    // ──────────────────────────────────────────────

    /**
     * Whether the subscription cart engine has already priced this product object.
     *
     * The engine prices every subscription cart line with set_price() on the
     * line's product object: 0 for a free trial, the first amount of a
     * renewal-sync or segment-plan prorate, the net of a checkout plan change,
     * or the recurring price. Each amount is derived from
     * arraysubs_get_product_subscription_data(), which reads a fresh product
     * through filterPrice(), so it already includes the member price. Applying
     * the member price again would replace it, and the member would be charged
     * the full member price instead of the trial, prorated or plan-change amount.
     *
     * A product read from the database has no price change in memory, so
     * catalogue and product pages are not affected. Only subscription products
     * (bundles and boxes included) qualify: the engine prices nothing else, and
     * a price other code sets on another product keeps the member price.
     * filterPrice() keeps such a price and filterSalePrice() caps the sale
     * price at it.
     *
     * @param mixed $product Product object.
     * @return bool
     */
    private function isSubscriptionCartPrice($product): bool
    {
        return $product instanceof \WC_Product
            && array_key_exists('price', $product->get_changes())
            && arraysubs_is_subscription_product($product);
    }

    /**
     * Check if we're in an admin context that should skip discount hooks.
     *
     * Discounts should apply on:
     * - Frontend pages
     * - AJAX requests (cart, checkout fragments)
     * - REST API requests from storefront (block-based store)
     *
     * Discounts should NOT apply in:
     * - wp-admin pages (order editing, product editing)
     * - WP-CLI commands
     *
     * @return bool True if hooks should be skipped.
     */
    private function isAdminContext(): bool
    {
        // AJAX requests should get discounted prices (cart, mini-cart)
        if (wp_doing_ajax()) {
            return false;
        }

        // REST API requests should get discounted prices (Store API, block cart)
        if (defined('REST_REQUEST') && REST_REQUEST) {
            return false;
        }

        // WP-CLI — skip
        if (defined('WP_CLI') && WP_CLI) {
            return true;
        }

        // Admin (but not AJAX/REST) — skip
        return is_admin();
    }
}
