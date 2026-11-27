<?php

/**
 * Stripe Recurring Payment Policy
 *
 * Resolves whether an ArraySubs checkout needs a reusable Stripe payment
 * method and exposes WooCommerce Stripe's own reusable-method contract.
 *
 * @package ArraySubs\Features\AutomaticPayments\Services
 */

namespace ArraySubs\Features\AutomaticPayments\Services;

defined('ABSPATH') || exit;

/**
 * Stripe recurring payment policy.
 */
class StripeRecurringPaymentPolicy
{
    /**
     * Stateless helper; do not auto-load.
     *
     * @var bool
     */
    public static $loadable = false;

    /**
     * Check whether the current cart must establish a reusable credential.
     *
     * Lifetime products and free trials whose settings explicitly permit
     * signup without a payment method are one-time/no-payment contexts.
     *
     * @return bool
     */
    public static function cartRequiresReusableMethod(): bool
    {
        if (! function_exists('WC') || ! WC()->cart) {
            return false;
        }

        $has_recurring      = false;
        $requires_at_signup = false;
        $checkout_is_paid   = (float) WC()->cart->get_total('edit') > 0;

        foreach (WC()->cart->get_cart() as $cart_item) {
            $migration = $cart_item['arraysubs_checkout_migration'] ?? null;
            if (is_array($migration) && ! empty($migration['eligible'])) {
                continue;
            }

            $data = self::getCartItemSubscriptionData($cart_item);

            if (null === $data && self::isCartItemSubscriptionProduct($cart_item)) {
                return true;
            }

            if (
                ! is_array($data)
                || ! self::subscriptionDataHasFutureCharge($data, $checkout_is_paid)
            ) {
                continue;
            }

            $has_recurring = true;
            $has_trial     = (int) ($data['trial_length'] ?? 0) > 0;
            $signup_fee    = (float) ($data['signup_fee'] ?? 0);

            if (! $has_trial || $signup_fee > 0) {
                $requires_at_signup = true;
                break;
            }
        }

        if (! $has_recurring) {
            return false;
        }

        if ($requires_at_signup) {
            return true;
        }

        return ! function_exists('arraysubs_trial_requires_payment_method')
            || arraysubs_trial_requires_payment_method();
    }

    /**
     * Check whether an order must establish a reusable credential.
     *
     * A customer paying an automatic Stripe renewal (after a declined charge,
     * or early) supplies the card the next renewals are charged to, so it must
     * be one Stripe can charge off-session, and it is saved. Manual renewal
     * invoices stay one-time payments. Failed initial orders remain protected
     * while any linked recurring subscription still has automatic renewal
     * enabled.
     *
     * @param mixed $order Order ID or order object.
     * @return bool
     */
    public static function orderRequiresReusableMethod($order): bool
    {
        if (is_numeric($order)) {
            $order = wc_get_order(absint($order));
        }

        if (! $order instanceof \WC_Order) {
            return false;
        }

        if ('yes' === (string) $order->get_meta('_is_renewal_order', true)) {
            return self::isAutomaticRenewalOrder($order) && self::renewalLeavesFutureCharge($order);
        }

        if (
            in_array(
                (string) $order->get_meta('_arraysubs_order_type', true),
                ['plan_switch', 'plan_switch_checkout'],
                true
            )
        ) {
            return false;
        }

        $subscription_ids = self::getOrderSubscriptionIds($order);
        if ([] !== $subscription_ids) {
            $checkout_is_paid = (float) $order->get_total() > 0;

            foreach ($subscription_ids as $subscription_id) {
                if (
                    ! in_array(
                        get_post_status($subscription_id),
                        ['arraysubs-pending', 'arraysubs-on-hold', 'arraysubs-trial', 'draft', 'auto-draft'],
                        true
                    )
                ) {
                    continue;
                }

                if (
                    function_exists('arraysubs_is_lifetime_subscription')
                    && arraysubs_is_lifetime_subscription($subscription_id)
                ) {
                    continue;
                }

                if (
                    function_exists('arraysubs_is_subscription_externally_billed')
                    && arraysubs_is_subscription_externally_billed($subscription_id)
                ) {
                    continue;
                }

                $length             = (int) get_post_meta($subscription_id, '_subscription_length', true);
                $completed_payments = (int) get_post_meta($subscription_id, '_completed_payments', true);
                $has_trial          = (int) get_post_meta($subscription_id, '_trial_length', true) > 0;

                if (
                    $length > 0
                    && ($completed_payments + ($checkout_is_paid && ! $has_trial ? 1 : 0)) >= $length
                ) {
                    continue;
                }

                if (
                    ! function_exists('arraysubs_is_auto_renew_enabled')
                    || arraysubs_is_auto_renew_enabled($subscription_id)
                ) {
                    return true;
                }
            }

            return false;
        }

        $has_recurring      = false;
        $requires_at_signup = false;
        $checkout_is_paid   = (float) $order->get_total() > 0;

        foreach ($order->get_items() as $item) {
            if (! $item instanceof \WC_Order_Item_Product) {
                continue;
            }
            if (apply_filters('arraysubs_skip_subscription_for_order_item', false, $item, $order)) {
                continue;
            }

            $data = self::getOrderItemSubscriptionData($item, $order);

            if (null === $data && self::isOrderItemSubscriptionProduct($item)) {
                return true;
            }

            if (
                ! is_array($data)
                || ! self::subscriptionDataHasFutureCharge($data, $checkout_is_paid)
            ) {
                continue;
            }

            $has_recurring = true;
            $has_trial     = (int) ($data['trial_length'] ?? 0) > 0;
            $signup_fee    = (float) ($data['signup_fee'] ?? 0);

            if (! $has_trial || $signup_fee > 0) {
                $requires_at_signup = true;
                break;
            }
        }

        if (! $has_recurring) {
            return false;
        }

        if ($requires_at_signup) {
            return true;
        }

        return ! function_exists('arraysubs_trial_requires_payment_method')
            || arraysubs_trial_requires_payment_method();
    }

    /**
     * Whether a renewal order belongs to a subscription Stripe bills automatically.
     *
     * Such a renewal is paid with the card the subscription keeps using, so a
     * payment made on its order-pay page may become the subscription's new
     * payment method. A manual subscription, one with auto-renew switched off,
     * a detached or externally billed one, or a renewal shared by several
     * subscriptions is a one-time invoice instead.
     *
     * @param \WC_Order $order Order object.
     * @return bool
     */
    public static function isAutomaticRenewalOrder(\WC_Order $order): bool
    {
        if ('yes' !== (string) $order->get_meta('_is_renewal_order', true)) {
            return false;
        }

        $subscription_ids = self::getOrderSubscriptionIds($order);
        if (1 !== count($subscription_ids)) {
            return false;
        }

        $subscription_id = (int) reset($subscription_ids);

        if (
            ! function_exists('arraysubs_get_subscription_gateway')
            || ! \ArraySubs\Features\AutomaticPayments\Gateways\Stripe\StripeDelegate::ownsGatewayId(
                arraysubs_get_subscription_gateway($subscription_id)
            )
            || ! in_array(
                get_post_status($subscription_id),
                ['arraysubs-active', 'arraysubs-trial', 'arraysubs-on-hold'],
                true
            )
            || \ArraySubs\Supports\GatewayMetaStore::isDetached($subscription_id)
        ) {
            return false;
        }

        if (
            function_exists('arraysubs_is_subscription_externally_billed')
            && arraysubs_is_subscription_externally_billed($subscription_id)
        ) {
            return false;
        }

        return ! function_exists('arraysubs_is_auto_renew_enabled')
            || arraysubs_is_auto_renew_enabled($subscription_id);
    }

    /**
     * Whether another renewal follows the one this order pays.
     *
     * The last installment of a fixed-length plan has no later charge, so it
     * does not need a card saved for future payments.
     *
     * @param \WC_Order $order Renewal order.
     * @return bool
     */
    private static function renewalLeavesFutureCharge(\WC_Order $order): bool
    {
        $subscription_ids = self::getOrderSubscriptionIds($order);
        $subscription_id  = (int) reset($subscription_ids);
        $length           = (int) get_post_meta($subscription_id, '_subscription_length', true);

        return $length <= 0
            || (int) get_post_meta($subscription_id, '_completed_payments', true) + 1 < $length;
    }

    /**
     * Check the cart or exact order represented by Stripe runtime params.
     *
     * @param array $params Stripe JavaScript parameters.
     * @return bool
     */
    public static function contextRequiresReusableMethod(array $params = []): bool
    {
        $order = self::getContextOrder($params);

        if ($order instanceof \WC_Order) {
            return self::orderRequiresReusableMethod($order);
        }

        return self::cartRequiresReusableMethod();
    }

    /**
     * Resolve the order represented by an order-pay request or runtime params.
     *
     * @param array $params Stripe JavaScript parameters.
     * @return \WC_Order|null
     */
    public static function getContextOrder(array $params = []): ?\WC_Order
    {
        $order_id = absint($params['orderId'] ?? 0);

        if ($order_id <= 0 && function_exists('is_wc_endpoint_url') && is_wc_endpoint_url('order-pay')) {
            $order_id = absint(get_query_var('order-pay'));
        }

        if ($order_id <= 0) {
            return null;
        }

        $order = wc_get_order($order_id);

        return $order instanceof \WC_Order ? $order : null;
    }

    /**
     * Resolve the exact order represented by a Stripe API request body.
     *
     * Stripe metadata carries both the order key and display order number.
     * Prefer the unambiguous order key so custom order-number plugins cannot
     * make a request inherit policy from an unrelated cart.
     *
     * @param array $request Stripe API request body.
     * @return \WC_Order|null
     */
    public static function getRequestOrder(array $request): ?\WC_Order
    {
        $metadata = isset($request['metadata']) && is_array($request['metadata'])
            ? $request['metadata']
            : [];

        $order_key = isset($metadata['order_key']) && is_scalar($metadata['order_key'])
            ? sanitize_text_field((string) $metadata['order_key'])
            : '';

        if ('' !== $order_key && function_exists('wc_get_order_id_by_order_key')) {
            $order = wc_get_order(wc_get_order_id_by_order_key($order_key));
            if ($order instanceof \WC_Order) {
                return $order;
            }
        }

        $order_id = 0;

        if (isset($metadata['order_id']) && is_scalar($metadata['order_id'])) {
            $order_id = absint($metadata['order_id']);
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The owning Stripe AJAX handler verifies its nonce.
        if ($order_id <= 0 && isset($_POST['stripe_order_id']) && is_scalar($_POST['stripe_order_id'])) {
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- The owning Stripe AJAX handler verifies its nonce.
            $order_id = absint(wp_unslash((string) $_POST['stripe_order_id']));
        }

        if ($order_id <= 0) {
            return self::getContextOrder();
        }

        $order = wc_get_order($order_id);

        return $order instanceof \WC_Order ? $order : null;
    }

    /**
     * Get the official main Stripe UPE gateway.
     *
     * @return \WC_Stripe_UPE_Payment_Gateway|null
     */
    public static function getMainGateway(): ?\WC_Stripe_UPE_Payment_Gateway
    {
        if (! class_exists('\WC_Stripe') || ! class_exists('\WC_Stripe_UPE_Payment_Gateway')) {
            return null;
        }

        try {
            $gateway = \WC_Stripe::get_instance()->get_main_stripe_gateway();
        } catch (\Throwable $throwable) {
            return null;
        }

        return $gateway instanceof \WC_Stripe_UPE_Payment_Gateway ? $gateway : null;
    }

    /**
     * Resolve one official Stripe UPE payment-method object.
     *
     * @param string $payment_type Stripe payment-method type.
     * @return object|null
     */
    public static function getPaymentMethod(string $payment_type): ?object
    {
        $gateway      = self::getMainGateway();
        $payment_type = sanitize_key($payment_type);

        if (! $gateway || '' === $payment_type) {
            return null;
        }

        $method = $gateway->payment_methods[$payment_type] ?? null;

        return is_object($method) && is_callable([$method, 'is_reusable']) ? $method : null;
    }

    /**
     * Check a Stripe type against the official gateway's reusable contract.
     *
     * Unknown explicit types fail closed.
     *
     * @param string $payment_type Stripe payment-method type.
     * @return bool
     */
    public static function isReusablePaymentType(string $payment_type): bool
    {
        $method = self::getPaymentMethod($payment_type);

        return null !== $method && (bool) $method->is_reusable();
    }

    /**
     * Get registered reusable Stripe UPE method IDs.
     *
     * @return string[]
     */
    public static function getReusablePaymentTypes(): array
    {
        return self::getPaymentTypesByReusability(true);
    }

    /**
     * Get reusable Stripe methods that are enabled for the exact checkout.
     *
     * @param \WC_Order|null $order Optional order-pay context.
     * @return string[]
     */
    public static function getAvailableReusablePaymentTypes(?\WC_Order $order = null): array
    {
        $gateway = self::getMainGateway();
        if (! $gateway) {
            return [];
        }

        try {
            $enabled_types = $gateway->get_upe_enabled_at_checkout_payment_method_ids(
                $order instanceof \WC_Order ? $order->get_id() : null
            );
        } catch (\Throwable $throwable) {
            return [];
        }

        return array_values(array_intersect(
            array_values(array_unique(array_filter(array_map('sanitize_key', (array) $enabled_types)))),
            self::getReusablePaymentTypes()
        ));
    }

    /**
     * Build non-OC Stripe method configs for recurring checkout.
     *
     * Woo Stripe's Optimized Checkout uses Checkout Sessions and does not
     * guarantee that the selected method is vaulted. ArraySubs therefore
     * exposes the official reusable methods through the deferred-intent flow.
     *
     * @param \WC_Order|null $order Optional order-pay context.
     * @return array<string, array>
     */
    public static function getStandardReusablePaymentMethodConfig(?\WC_Order $order = null): array
    {
        $available_types = self::getAvailableReusablePaymentTypes($order);
        $config          = [];

        foreach ($available_types as $payment_type) {
            $method = self::getPaymentMethod($payment_type);
            if (! $method) {
                continue;
            }

            try {
                $config[$payment_type] = [
                    'isReusable'             => true,
                    'title'                  => (string) $method->get_title(),
                    'description'            => (string) $method->get_description(),
                    'testingInstructions'    => (string) $method->get_testing_instructions(false, false),
                    'showSaveOption'         => false,
                    'supportsDeferredIntent' => (bool) $method->supports_deferred_intent(),
                    'countries'              => array_values((array) $method->get_available_billing_countries()),
                    'enabledPaymentMethods'  => $available_types,
                ];
            } catch (\Throwable $throwable) {
                continue;
            }
        }

        return $config;
    }

    /**
     * Get registered non-reusable Stripe UPE method IDs.
     *
     * @return string[]
     */
    public static function getNonReusablePaymentTypes(): array
    {
        return self::getPaymentTypesByReusability(false);
    }

    /**
     * Get non-reusable types accepted by Stripe's exclusion parameter.
     *
     * @return string[]
     */
    public static function getExcludableNonReusablePaymentTypes(): array
    {
        $types = self::getNonReusablePaymentTypes();

        if (
            class_exists('\WC_Stripe_Payment_Methods')
            && defined('WC_Stripe_Payment_Methods::NON_EXCLUDABLE_PAYMENT_METHOD_TYPES')
        ) {
            $types = array_diff(
                $types,
                \WC_Stripe_Payment_Methods::NON_EXCLUDABLE_PAYMENT_METHOD_TYPES
            );
        }

        return array_values(array_unique(array_map('sanitize_key', $types)));
    }

    /**
     * Check whether the main gateway has a reusable method for this checkout.
     *
     * @param \WC_Order|null $order Optional order-pay context.
     * @return bool
     */
    public static function mainGatewayHasReusableMethod(?\WC_Order $order = null): bool
    {
        return [] !== self::getAvailableReusablePaymentTypes($order);
    }

    /**
     * Check whether the current customer/order already has a saved Stripe token.
     *
     * @param \WC_Order|null $order Optional order context.
     * @return bool
     */
    public static function customerHasReusableToken(?\WC_Order $order = null): bool
    {
        if (! class_exists('\WC_Payment_Tokens')) {
            return false;
        }

        $customer_id = $order instanceof \WC_Order
            ? (int) $order->get_customer_id()
            : get_current_user_id();

        if ($customer_id <= 0) {
            return false;
        }

        foreach (\WC_Payment_Tokens::get_customer_tokens($customer_id) as $token) {
            if (! $token instanceof \WC_Payment_Token) {
                continue;
            }

            $gateway_id = sanitize_key((string) $token->get_gateway_id());
            if ('stripe' === $gateway_id) {
                return true;
            }

            if (0 === strpos($gateway_id, 'stripe_')) {
                $payment_type = substr($gateway_id, 7);
                // Woo Stripe's legacy SEPA token gateway ID is `stripe_sepa`,
                // while the provider/UPE payment-method type is
                // `sepa_debit`. Preserve those reusable customer tokens when
                // evaluating an existing recurring-payment credential.
                if ('sepa' === $payment_type) {
                    $payment_type = 'sepa_debit';
                }
                if (self::isReusablePaymentType($payment_type)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Resolve method IDs by official reusability.
     *
     * @param bool $reusable Desired reusable value.
     * @return string[]
     */
    private static function getPaymentTypesByReusability(bool $reusable): array
    {
        $gateway = self::getMainGateway();
        if (! $gateway) {
            return [];
        }

        $types = [];

        foreach ($gateway->payment_methods as $payment_type => $method) {
            if (
                ! is_object($method)
                || ! is_callable([$method, 'is_reusable'])
                || $reusable !== (bool) $method->is_reusable()
            ) {
                continue;
            }

            $payment_type = sanitize_key((string) $payment_type);
            if ('' !== $payment_type) {
                $types[] = $payment_type;
            }
        }

        return array_values(array_unique($types));
    }

    /**
     * Check whether one product schedule still has a future billing cycle.
     *
     * The initial paid order increments ArraySubs' completed-payment counter.
     * A length-one schedule therefore has no renewal after a paid checkout,
     * while a zero-total trial still has its first payment in the future.
     *
     * @param array $data             Subscription schedule data.
     * @param bool  $checkout_is_paid Whether the initial checkout is paid.
     * @return bool
     */
    private static function subscriptionDataHasFutureCharge(array $data, bool $checkout_is_paid): bool
    {
        if ('lifetime' === ($data['period'] ?? '')) {
            return false;
        }

        $length    = max(0, (int) ($data['length'] ?? 0));
        $has_trial = (int) ($data['trial_length'] ?? 0) > 0;

        return 0 === $length || $has_trial || ! $checkout_is_paid || $length > 1;
    }

    /**
     * Check whether a cart item is recognizably an ArraySubs product.
     *
     * @param array $cart_item Cart item.
     * @return bool
     */
    private static function isCartItemSubscriptionProduct(array $cart_item): bool
    {
        if (! function_exists('arraysubs_is_subscription_product')) {
            return false;
        }

        $product_id = absint($cart_item['variation_id'] ?? 0);
        if ($product_id <= 0) {
            $product_id = absint($cart_item['product_id'] ?? 0);
        }

        return $product_id > 0 && arraysubs_is_subscription_product($product_id);
    }

    /**
     * Check whether an order item is recognizably an ArraySubs product.
     *
     * @param \WC_Order_Item_Product $item Order item.
     * @return bool
     */
    private static function isOrderItemSubscriptionProduct(\WC_Order_Item_Product $item): bool
    {
        if (! function_exists('arraysubs_is_subscription_product')) {
            return false;
        }

        $product_id = $item->get_variation_id() ?: $item->get_product_id();

        return $product_id > 0 && arraysubs_is_subscription_product($product_id);
    }

    /**
     * Resolve subscription data for a cart item.
     *
     * @param array $cart_item Cart item.
     * @return array|null
     */
    private static function getCartItemSubscriptionData(array $cart_item): ?array
    {
        if (! function_exists('arraysubs_get_cart_item_subscription_data')) {
            return null;
        }

        try {
            $data = arraysubs_get_cart_item_subscription_data($cart_item);
        } catch (\Throwable $throwable) {
            return null;
        }

        return is_array($data) ? $data : null;
    }

    /**
     * Resolve subscription data for an order item.
     *
     * @param \WC_Order_Item_Product $item  Order item.
     * @param \WC_Order              $order Order object.
     * @return array|null
     */
    private static function getOrderItemSubscriptionData(\WC_Order_Item_Product $item, \WC_Order $order): ?array
    {
        if (! function_exists('arraysubs_get_order_item_subscription_data')) {
            return null;
        }

        try {
            $data = arraysubs_get_order_item_subscription_data($item, $order);
        } catch (\Throwable $throwable) {
            return null;
        }

        return is_array($data) ? $data : null;
    }

    /**
     * Get canonical subscriptions linked to an order.
     *
     * @param \WC_Order $order Order object.
     * @return int[]
     */
    private static function getOrderSubscriptionIds(\WC_Order $order): array
    {
        if (! function_exists('arraysubs_get_subscription_ids_for_order')) {
            return [];
        }

        try {
            $subscription_ids = arraysubs_get_subscription_ids_for_order($order);
        } catch (\Throwable $throwable) {
            return [];
        }

        return array_values(array_unique(array_filter(array_map('absint', (array) $subscription_ids))));
    }
}
