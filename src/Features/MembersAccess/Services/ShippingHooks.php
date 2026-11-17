<?php

/**
 * Member Free Shipping Hooks
 *
 * Grants zero-cost shipping to members who qualify for a discount rule that
 * has the "Free shipping" toggle enabled.
 *
 * Shipping flow overview (order matters):
 * ┌─────────────────────────────────────────────────────┐
 * │  1. Cart builds shipping packages                   │
 * │     • woocommerce_cart_shipping_packages            │
 * │       → inject a member-aware cache key so a member  │
 * │         and a guest never share cached rates         │
 * │                                                     │
 * │  2. WooCommerce calculates rates per package        │
 * │     • Rates are cached in the session under a hash   │
 * │       built from the package array (step 1 key)      │
 * │                                                     │
 * │  3. Rate adjustment                                 │
 * │     • woocommerce_package_rates                      │
 * │       → every rate that costs something is cloned    │
 * │         and zeroed so the customer still picks a     │
 * │         method; already-free rates are left alone    │
 * │                                                     │
 * │  4. Labelling                                       │
 * │     • woocommerce_shipping_rate_label                │
 * │       → the member suffix is appended at display     │
 * │         time only, never written back into the rate  │
 * │                                                     │
 * │  5. Cache invalidation                              │
 * │     • wp_login / wp_logout clear the engine caches   │
 * └─────────────────────────────────────────────────────┘
 *
 * Rates are filtered at a late priority (100) so other shipping plugins have
 * already produced their rates before the member override runs.
 *
 * Third-party hooks:
 * - arraysubs_member_free_shipping_label   — filter the label shown on a freed shipping method
 * - arraysubs_member_free_shipping_applied — action fired after rates are zeroed for a member
 *
 * @package ArraySubs\Features\MembersAccess\Services
 * @since 1.13.0
 */

namespace ArraySubs\Features\MembersAccess\Services;

defined('ABSPATH') || exit;

/**
 * ShippingHooks class
 */
class ShippingHooks
{
    /**
     * Enable auto-loading
     *
     * @var bool
     */
    public static $loadable = true;

    /**
     * Constructor — registers the WooCommerce shipping hooks.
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

        // ── Package cache key — keeps member and guest rates separate ──
        add_filter('woocommerce_cart_shipping_packages', [$this, 'addPackageCacheKey'], 100, 1);

        // ── Rate override — zero the cost of every paid method ──
        add_filter('woocommerce_package_rates', [$this, 'applyFreeShipping'], 100, 2);

        // ── Display label — suffix freed methods without touching stored state ──
        add_filter('woocommerce_shipping_rate_label', [$this, 'filterRateLabel'], 100, 2);

        // ── Cache invalidation on login / logout ──
        add_action('wp_login', [DiscountEngine::class, 'clearCache']);
        add_action('wp_logout', [DiscountEngine::class, 'clearCache']);
    }

    // ──────────────────────────────────────────────
    // Shipping packages.
    // ──────────────────────────────────────────────

    /**
     * Add a member-aware component to each shipping package.
     *
     * WooCommerce caches calculated rates in the session under a hash built
     * from the package array. Without a member-specific component a member and
     * a guest sharing the same cart contents would also share the cached rate
     * set, so customers could see stale shipping costs.
     *
     * @param array $packages Cart shipping packages.
     * @return array
     */
    public function addPackageCacheKey($packages)
    {
        if (!is_array($packages)) {
            return $packages;
        }

        $user_id = get_current_user_id();

        foreach ($packages as $package_key => $package) {
            if (!is_array($package)) {
                continue;
            }

            $qualifies = (null !== DiscountEngine::getFreeShippingRule($user_id, $package));

            $packages[$package_key]['arraysubs_member_free_shipping'] = $user_id . ':' . (int) $qualifies;
        }

        return $packages;
    }

    // ──────────────────────────────────────────────
    // Shipping rates.
    // ──────────────────────────────────────────────

    /**
     * Zero the cost of every paid shipping rate for qualifying members.
     *
     * Method ids and labels are preserved so the customer still chooses how
     * their order ships — only the cost and taxes are removed. Rates are cloned
     * before being modified because WooCommerce reuses rate objects across
     * packages and stores them in the session. Rates that already cost nothing
     * (WooCommerce free shipping, zero-cost local pickup) are passed through
     * untouched so they are never presented as a member benefit.
     *
     * Guests are not short-circuited here: getFreeShippingRule() returns null
     * for them unless a third party grants a rule through the
     * arraysubs_member_free_shipping_rule filter.
     *
     * @param array $rates   Available shipping rates keyed by rate id.
     * @param array $package The shipping package being rated.
     * @return array
     */
    public function applyFreeShipping($rates, $package = [])
    {
        if (!is_array($rates) || empty($rates)) {
            return $rates;
        }

        $user_id = get_current_user_id();

        $rule = DiscountEngine::getFreeShippingRule($user_id, is_array($package) ? $package : null);
        if (null === $rule) {
            return $rates;
        }

        $free_rates = [];

        foreach ($rates as $rate_id => $rate) {
            if (!($rate instanceof \WC_Shipping_Rate)) {
                $free_rates[$rate_id] = $rate;
                continue;
            }

            // Already free — nothing to grant, so leave the rate and its label alone
            if ((float) $rate->get_cost() <= 0) {
                $free_rates[$rate_id] = $rate;
                continue;
            }

            $free_rate = clone $rate;
            $free_rate->set_cost(0);
            $free_rate->set_taxes([]);

            $free_rates[$rate_id] = $free_rate;
        }

        /**
         * Action fired after member free shipping has been applied to a package.
         *
         * Useful for analytics, logging, or notices in cart and checkout.
         *
         * @since 1.13.0
         *
         * @param array $free_rates The rates after the free shipping override.
         * @param array $rule       The matched free shipping rule.
         * @param int   $user_id    The current user ID.
         */
        do_action('arraysubs_member_free_shipping_applied', $free_rates, $rule, $user_id);

        return $free_rates;
    }

    /**
     * Append the member suffix to the labels of rates freed this request.
     *
     * The suffix is added at display time only. Writing it back with
     * set_label() would bake the output of every other
     * woocommerce_shipping_rate_label filter into the rate stored in the
     * session, so the suffix — and any third-party decoration — would be
     * duplicated on each render and persisted onto the order.
     *
     * @param string $label The raw stored label.
     * @param mixed  $rate  The shipping rate being labelled.
     * @return string
     */
    public function filterRateLabel($label, $rate)
    {
        if (!($rate instanceof \WC_Shipping_Rate)) {
            return $label;
        }

        // A rate that still costs something was never freed by this class.
        if ((float) $rate->get_cost() > 0) {
            return $label;
        }

        // Methods that are free by their own definition are not a member perk.
        $native_free_methods = apply_filters(
            'arraysubs_member_free_shipping_native_methods',
            ['free_shipping', 'local_pickup'],
            $rate
        );

        if (in_array((string) $rate->get_method_id(), (array) $native_free_methods, true)) {
            return $label;
        }

        // Eligibility is resolved live rather than remembered from the request
        // that zeroed the rate: WooCommerce serves rates from the session cache
        // on every later render, so a per-request map would make the suffix
        // appear once and then vanish, and rate ids repeat across packages.
        $user_id = get_current_user_id();
        $rule    = DiscountEngine::getFreeShippingRule($user_id);

        if (null === $rule) {
            return $label;
        }

        $member_label = sprintf(
            /* translators: %s: original shipping method label */
            __('%s (Free for members)', 'arraysubs'),
            $label
        );

        /**
         * Filter the label shown on a shipping method freed for a member.
         *
         * Return the original label to drop the suffix entirely.
         *
         * @since 1.13.0
         *
         * @param string            $member_label The label with the member suffix applied.
         * @param \WC_Shipping_Rate $rate         The shipping rate being labelled.
         * @param array             $rule         The matched free shipping rule.
         * @param int               $user_id      The user the rate was freed for.
         */
        return (string) apply_filters('arraysubs_member_free_shipping_label', $member_label, $rate, $rule, $user_id);
    }

    // ──────────────────────────────────────────────
    // Utilities.
    // ──────────────────────────────────────────────

    /**
     * Check if we're in an admin context that should skip shipping hooks.
     *
     * Free shipping should apply on:
     * - Frontend pages
     * - AJAX requests (cart, checkout, shipping calculator)
     * - REST API requests from storefront (Store API, block cart/checkout)
     *
     * Free shipping should NOT apply in:
     * - wp-admin pages (order editing, manual order creation)
     * - WP-CLI commands
     *
     * @return bool True if hooks should be skipped.
     */
    private function isAdminContext(): bool
    {
        // AJAX requests should get member shipping rates (cart, shipping calculator)
        if (wp_doing_ajax()) {
            return false;
        }

        // REST API requests should get member shipping rates (Store API, block checkout)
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
