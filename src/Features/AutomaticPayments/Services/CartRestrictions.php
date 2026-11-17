<?php

/**
 * Cart Restrictions Service
 *
 * Enforces checkout composition restrictions against gateway capabilities in
 * two phases, because the shopper has not chosen a gateway yet when the cart is
 * validated.
 *
 * 1. **Cart phase** — restrict only when the cart is unbuyable no matter which
 *    gateway is chosen, i.e. when *every* enabled gateway lacks the capability.
 *    Enabling one restrictive gateway must not take mixed carts away from
 *    shoppers who will pay with a different one.
 * 2. **Checkout phase** — validate the gateway the shopper actually selected and
 *    fail with a message naming the gateway and what it cannot do. Incapable
 *    gateways are also hidden for the current cart, so the shopper sees a
 *    correct list instead of a late error.
 *
 * @package ArraySubs\Features\AutomaticPayments\Services
 * @since 1.0.0
 */

namespace ArraySubs\Features\AutomaticPayments\Services;

defined('ABSPATH') || exit;

/**
 * Cart Restrictions
 */
class CartRestrictions
{
    /**
     * Enable auto-loading.
     *
     * @var bool
     */
    public static $loadable = true;

    /**
     * Cart-composition capabilities, in the order they are reported.
     *
     * Each entry names the capability, the cart condition that needs it, and
     * the message shown when the selected gateway cannot do it.
     *
     * @var array<int, string>
     */
    private const COMPOSITION_CAPABILITIES = [
        'mixed_cart',
        'multiple_subscriptions',
        'different_billing_cycles',
        'customer_defined_billing_cycles',
        'customer_defined_pricing',
        'quantity',
        'signup_fee',
        'shipping',
        'coupons',
        'recurring_coupons',
    ];

    /**
     * Cached cart composition for the current request.
     *
     * @var array<string, mixed>|null
     */
    private ?array $composition = null;

    /**
     * Constructor — register filter hooks.
     */
    public function __construct()
    {
        add_filter('arraysubs_allow_mixed_cart', [$this, 'enforceMixedCart'], 20);
        add_filter('arraysubs_allow_multiple_subscriptions', [$this, 'enforceMultipleSubscriptions'], 20);
        add_filter('arraysubs_allow_different_billing_cycles', [$this, 'enforceDifferentBillingCycles'], 20);

        // Checkout-time: validate the selected gateway's specific capabilities
        add_action('woocommerce_after_checkout_validation', [$this, 'validateCheckoutGateway'], 10, 2);
        add_action('woocommerce_checkout_validate_order_before_payment', [$this, 'validateCheckoutGatewayStoreApi'], 10, 2);

        // Hide gateways that cannot accept the current cart instead of letting
        // the shopper pick one and fail validation.
        add_filter('woocommerce_available_payment_gateways', [$this, 'hideIncapableGateways'], 20);

        // The cart changes what a gateway can accept, so a cached list of
        // available gateways would go stale.
        add_action('woocommerce_cart_emptied', [$this, 'flushCompositionCache']);
        add_action('woocommerce_after_calculate_totals', [$this, 'flushCompositionCache']);
    }

    /**
     * Enforce mixed-cart restriction from gateways.
     *
     * @param bool $allowed Current filter value.
     * @return bool
     */
    public function enforceMixedCart(bool $allowed): bool
    {
        return $this->enforceCapability($allowed, 'mixed_cart');
    }

    /**
     * Enforce multiple-subscriptions restriction from gateways.
     *
     * @param bool $allowed Current filter value.
     * @return bool
     */
    public function enforceMultipleSubscriptions(bool $allowed): bool
    {
        return $this->enforceCapability($allowed, 'multiple_subscriptions');
    }

    /**
     * Enforce different-billing-cycles restriction from gateways.
     *
     * @param bool $allowed Current filter value.
     * @return bool
     */
    public function enforceDifferentBillingCycles(bool $allowed): bool
    {
        return $this->enforceCapability($allowed, 'different_billing_cycles');
    }

    /**
     * Drop the cached cart composition.
     *
     * @return void
     */
    public function flushCompositionCache(): void
    {
        $this->composition = null;
    }

    /**
     * Cart-phase enforcement: block only what no enabled gateway can accept.
     *
     * The shopper has not chosen a payment method yet, so a capability that any
     * one enabled gateway supports leaves the cart buyable. The checkout phase
     * then holds the chosen gateway to its own limits.
     *
     * @param bool   $allowed    Current filter value.
     * @param string $capability The capability key to check.
     * @return bool
     */
    private function enforceCapability(bool $allowed, string $capability): bool
    {
        if (!$allowed) {
            return false;
        }

        $enabled_found = false;

        foreach (GatewayRegistry::getAll() as $gateway) {
            if (! $gateway->isGatewayEnabled()) {
                continue;
            }

            $enabled_found = true;

            if ($this->gatewayAllows($gateway, $capability)) {
                // At least one enabled gateway can take this cart.
                return true;
            }
        }

        // No automatic gateways enabled at all: manual billing decides, and it
        // has no gateway-side composition limits.
        if (! $enabled_found) {
            return $allowed;
        }

        return false;
    }

    /**
     * Whether a gateway supports a capability, after its per-gateway filter.
     *
     * @param object $gateway    Gateway instance.
     * @param string $capability Capability key.
     * @return bool
     */
    private function gatewayAllows($gateway, string $capability): bool
    {
        $supports = (bool) $gateway->supportsSubscriptionCapability($capability);

        return (bool) $this->applyDynamicFilter(
            'arraysubs_' . $gateway->getGatewaySlug() . '_allow_' . $capability,
            $supports
        );
    }

    /**
     * Remove gateways that cannot accept the current cart from checkout.
     *
     * Better UX than blocking the cart: the shopper keeps their cart and simply
     * does not see a payment method that would reject it. Checkout validation
     * stays in place as the backstop for anything that reaches it anyway.
     *
     * @param array<string, \WC_Payment_Gateway> $available_gateways Available gateways.
     * @return array<string, \WC_Payment_Gateway>
     */
    public function hideIncapableGateways(array $available_gateways): array
    {
        /**
         * Filter whether incapable gateways are hidden for the current cart.
         *
         * Set false to keep them listed and rely on checkout validation to
         * explain the refusal instead.
         *
         * @param bool $hide Whether to hide them.
         */
        if (! (bool) $this->applyDynamicFilter('arraysubs_hide_incapable_gateways', true)) {
            return $available_gateways;
        }

        if (\is_admin() && ! \wp_doing_ajax()) {
            return $available_gateways;
        }

        $composition = $this->getCartComposition();

        if (empty($composition['has_subscription'])) {
            return $available_gateways;
        }

        $capable = [];

        foreach ($available_gateways as $gateway_id => $wc_gateway) {
            $gateway = GatewayRegistry::get((string) $gateway_id);

            if (! $gateway || [] === $this->getUnsupportedCapabilities($gateway, $composition)) {
                $capable[$gateway_id] = $wc_gateway;
            }
        }

        // Never leave the shopper with nothing. If no gateway can take the cart,
        // keep the full list so checkout validation can say why.
        return [] === $capable ? $available_gateways : $capable;
    }

    /**
     * Validate the selected gateway's capabilities at classic checkout.
     *
     * @param array     $data   Posted checkout data.
     * @param \WP_Error $errors Checkout validation errors.
     */
    public function validateCheckoutGateway(array $data, \WP_Error $errors): void
    {
        $payment_method = $data['payment_method'] ?? '';

        if (empty($payment_method)) {
            return;
        }

        $this->checkSelectedGatewayCapabilities($payment_method, $errors);
    }

    /**
     * Validate the selected gateway's capabilities at Store API checkout.
     *
     * @param \WC_Order $order  The order being placed.
     * @param \WP_Error $errors Validation errors.
     */
    public function validateCheckoutGatewayStoreApi(\WC_Order $order, \WP_Error $errors): void
    {
        $payment_method = $order->get_payment_method();

        if (empty($payment_method)) {
            return;
        }

        $this->checkSelectedGatewayCapabilities($payment_method, $errors);
    }

    /**
     * Check the selected gateway's subscription capabilities against the current cart.
     *
     * @param string    $gateway_id Selected payment gateway ID.
     * @param \WP_Error $errors     Error collector.
     */
    private function checkSelectedGatewayCapabilities(string $gateway_id, \WP_Error $errors): void
    {
        $gateway = GatewayRegistry::get($gateway_id);

        if (!$gateway) {
            return;
        }

        $composition = $this->getCartComposition();

        if (empty($composition['has_subscription'])) {
            return;
        }

        $title = \esc_html($gateway->getGatewayTitle());

        foreach ($this->getUnsupportedCapabilities($gateway, $composition) as $capability) {
            $errors->add(
                'arraysubs_gateway_' . $capability,
                $this->getRefusalMessage($capability, $title)
            );
        }
    }

    /**
     * Which capabilities this cart needs that the gateway does not have.
     *
     * @param object               $gateway     Gateway instance.
     * @param array<string, mixed> $composition Cart composition.
     * @return array<int, string>
     */
    private function getUnsupportedCapabilities($gateway, array $composition): array
    {
        $unsupported = [];

        foreach (self::COMPOSITION_CAPABILITIES as $capability) {
            if (empty($composition['needs'][$capability])) {
                continue;
            }

            if ($this->gatewayAllows($gateway, $capability)) {
                continue;
            }

            $unsupported[] = $capability;
        }

        return $unsupported;
    }

    /**
     * The message shown when a gateway cannot accept part of the cart.
     *
     * @param string $capability Capability key.
     * @param string $title      Escaped gateway title.
     * @return string
     */
    private function getRefusalMessage(string $capability, string $title): string
    {
        $messages = [
            /* translators: %s: payment gateway name. */
            'mixed_cart' => \__('%s cannot process subscription and regular products together in the same checkout. Remove the incompatible items or choose a different payment method.', 'arraysubs'),
            /* translators: %s: payment gateway name. */
            'multiple_subscriptions' => \__('%s can only process one subscription plan per checkout. Keep a single subscription in the cart or choose a different payment method.', 'arraysubs'),
            /* translators: %s: payment gateway name. */
            'different_billing_cycles' => \__('%s cannot process subscription plans with different billing cycles in one checkout. Match the billing schedules or choose a different payment method.', 'arraysubs'),
            /* translators: %s: payment gateway name. */
            'customer_defined_billing_cycles' => \__('%s cannot process subscriptions with a customer-selected billing schedule. Please choose a different payment method.', 'arraysubs'),
            /* translators: %s: payment gateway name. */
            'customer_defined_pricing' => \__('%s cannot charge a member or discounted subscription price that differs from the product\'s standard price. Please choose a different payment method.', 'arraysubs'),
            /* translators: %s: payment gateway name. */
            'quantity' => \__('%s can only process a quantity of one for a subscription. Reduce the quantity or choose a different payment method.', 'arraysubs'),
            /* translators: %s: payment gateway name. */
            'signup_fee' => \__('%s cannot charge a signup fee alongside a subscription. Please choose a different payment method.', 'arraysubs'),
            /* translators: %s: payment gateway name. */
            'shipping' => \__('%s cannot charge shipping on a subscription. Choose a different payment method or a shipping-free option.', 'arraysubs'),
            /* translators: %s: payment gateway name. */
            'coupons' => \__('%s cannot apply a discount code to a subscription. Remove the coupon or choose a different payment method.', 'arraysubs'),
            /* translators: %s: payment gateway name. */
            'recurring_coupons' => \__('%s cannot apply a discount that continues on renewals. Remove the coupon or choose a different payment method.', 'arraysubs'),
        ];

        /* translators: %s: payment gateway name. */
        $template = $messages[$capability] ?? \__('%s cannot accept this cart. Please choose a different payment method.', 'arraysubs');

        return sprintf($template, $title);
    }

    /**
     * Describe the current cart in capability terms.
     *
     * @return array{has_subscription: bool, needs: array<string, bool>}
     */
    private function getCartComposition(): array
    {
        if (null !== $this->composition) {
            return $this->composition;
        }

        $empty = ['has_subscription' => false, 'needs' => []];

        if (!\function_exists('WC') || !WC()->cart || !\function_exists('arraysubs_is_subscription_product')) {
            return $empty;
        }

        $subscription_count = 0;
        $regular_count      = 0;
        $cycles             = [];
        $needs              = [];

        foreach (WC()->cart->get_cart() as $cart_item) {
            $variation_id = $cart_item['variation_id'] ?? 0;
            $check_id     = $variation_id > 0 ? $variation_id : $cart_item['product_id'];

            if (! arraysubs_is_subscription_product($check_id)) {
                ++$regular_count;
                continue;
            }

            ++$subscription_count;

            if ((int) ($cart_item['quantity'] ?? 1) > 1) {
                $needs['quantity'] = true;
            }

            if ((float) \get_post_meta($check_id, '_signup_fee', true) > 0) {
                $needs['signup_fee'] = true;
            }

            if (! \function_exists('arraysubs_get_cart_item_subscription_data')) {
                continue;
            }

            $sub_data = arraysubs_get_cart_item_subscription_data($cart_item);

            if (! $sub_data) {
                continue;
            }

            $cycles[$sub_data['period'] . ':' . $sub_data['interval']] = true;

            // A per-item schedule that differs from the product's stored meta
            // (flexible subscriptions). A gateway that bills renewals from a
            // per-product synced price cannot honour it.
            $stored_period   = \get_post_meta($check_id, '_subscription_period', true) ?: 'month';
            $stored_interval = \absint(\get_post_meta($check_id, '_subscription_interval', true)) ?: 1;

            if (
                (string) $sub_data['period'] !== (string) $stored_period
                || (int) $sub_data['interval'] !== $stored_interval
            ) {
                $needs['customer_defined_billing_cycles'] = true;
            }

            // A cart-time recurring price that differs from the product's
            // stored price (member discounts, dynamic pricing filters — these
            // adjust the runtime price without touching the stored meta). A
            // gateway that bills renewals from a per-product synced price
            // would charge the stored price, not the one shown at checkout.
            $stored_price    = \get_post_meta($check_id, '_price', true);
            $effective_price = $sub_data['price'] ?? '';

            if (
                '' !== (string) $stored_price
                && \is_numeric($stored_price)
                && \is_numeric($effective_price)
                && \wc_format_decimal((string) $effective_price, \wc_get_price_decimals())
                    !== \wc_format_decimal((string) $stored_price, \wc_get_price_decimals())
            ) {
                $needs['customer_defined_pricing'] = true;
            }
        }

        if (0 === $subscription_count) {
            return $empty;
        }

        if ($subscription_count > 0 && $regular_count > 0) {
            $needs['mixed_cart'] = true;
        }

        if ($subscription_count > 1) {
            $needs['multiple_subscriptions'] = true;
        }

        if (count($cycles) > 1) {
            $needs['different_billing_cycles'] = true;
        }

        if (WC()->cart->needs_shipping()) {
            $needs['shipping'] = true;
        }

        $coupon_needs = $this->getCouponNeeds();

        $this->composition = [
            'has_subscription' => true,
            'needs'            => array_merge($needs, $coupon_needs),
        ];

        return $this->composition;
    }

    /**
     * Which coupon capabilities the applied coupons require.
     *
     * A coupon that only discounts the first payment needs `coupons`. One that
     * keeps applying to renewals also needs `recurring_coupons`, which is a
     * strictly harder thing for a gateway to model.
     *
     * @return array<string, bool>
     */
    private function getCouponNeeds(): array
    {
        $applied = (array) WC()->cart->get_applied_coupons();

        if ([] === $applied) {
            return [];
        }

        $needs = ['coupons' => true];

        foreach ($applied as $code) {
            $coupon = new \WC_Coupon($code);
            $coupon_id = $coupon->get_id();

            if ($coupon_id <= 0) {
                continue;
            }

            if ('yes' !== \get_post_meta($coupon_id, '_arraysubs_apply_to_subscriptions', true)) {
                continue;
            }

            if ('recurring' === \get_post_meta($coupon_id, '_arraysubs_discount_duration', true)) {
                $needs['recurring_coupons'] = true;
                break;
            }
        }

        return $needs;
    }

    /**
     * Apply a dynamically assembled gateway capability filter.
     *
     * @param string $filter_name Filter name.
     * @param mixed  $value       Default value.
     * @return mixed
     */
    private function applyDynamicFilter(string $filter_name, $value)
    {
        if (! function_exists('apply_filters')) {
            return $value;
        }

        return call_user_func('apply_filters', $filter_name, $value);
    }
}
