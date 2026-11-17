<?php

/**
 * Mollie Force Tokenization
 *
 * Makes the host Mollie plugin send `sequenceType=first` on the checkout
 * payment when the customer is buying an ArraySubs subscription, which is
 * what causes Mollie to mint the mandate every later renewal charges against.
 *
 * Deliberately narrow. Forcing this on a one-off order would vault a mandate
 * the customer never agreed to, and forcing it on a renewal order would mint a
 * second mandate against the same card.
 *
 * @package ArraySubs\Features\AutomaticPayments\Services
 */

namespace ArraySubs\Features\AutomaticPayments\Services;

defined('ABSPATH') || exit;

/**
 * Mollie force tokenization.
 */
class MollieForceTokenization
{
    /**
     * Enable auto-loading.
     *
     * @var bool
     */
    public static $loadable = true;

    /**
     * Constructor.
     */
    public function __construct()
    {
        add_filter('mollie-payments-for-woocommerce_is_subscription_payment', [$this, 'flagSubscriptionPayment'], 20, 2);

        // Deliberately NOT registered: `mollie-payments-for-woocommerce_is_automatic_payment_disabled`.
        // It defaults to false, so overriding it would only ever fight a
        // deliberate decision made by the merchant or another plugin. If it is
        // switched on, no mandate is minted and MollieOrderContextBridge marks
        // the subscription errored with a readable reason at checkout.
        //
        // Deliberately NOT registered: `mollie_wc_subscription_plugin_active`.
        // Filtering that to true sends the host plugin's paid-webhook handler
        // into an unguarded wcs_get_subscriptions_for_order() call, which is a
        // PHP fatal on any site without WooCommerce Subscriptions installed.
    }

    /**
     * Tell Mollie this checkout should mint a mandate.
     *
     * @param bool  $is_subscription Current value.
     * @param mixed $order_id        Order ID.
     * @return bool
     */
    public function flagSubscriptionPayment($is_subscription, $order_id = 0): bool
    {
        if ($is_subscription) {
            return true;
        }

        if (! MollieAvailability::isAvailable()) {
            return false;
        }

        $order = wc_get_order(absint($order_id));

        if ($order instanceof \WC_Order) {
            // A renewal is charged by us through the API with
            // sequenceType=recurring. If the customer pays one manually at
            // checkout it must not create a second mandate.
            if ('yes' === (string) $order->get_meta('_is_renewal_order', true)) {
                return false;
            }

            if (! $this->gatewaySupportsSubscriptions((string) $order->get_payment_method())) {
                return false;
            }

            // Mollie can only hold a mandate against a stored customer, and it
            // stores one only for a WordPress user. Asking for sequenceType=first
            // on a guest order makes Mollie reject the payment outright, so the
            // customer cannot buy at all. Letting it through as a one-off sale
            // instead means the order completes and the subscription falls back
            // to manual renewal invoices — which is what MollieOrderContextBridge
            // already reports.
            if ((int) $order->get_customer_id() <= 0) {
                return false;
            }

            // When a real order is in hand, IT decides. Falling through to the
            // session cart here would vault a mandate for a customer paying an
            // unrelated order on the pay page while a subscription happens to
            // sit in their cart.
            return SubscriptionContextProbe::orderHasSubscription($order);
        }

        if (! is_user_logged_in()) {
            return false;
        }

        return SubscriptionContextProbe::cartHasSubscription();
    }

    /**
     * Whether a Mollie gateway can hold a mandate.
     *
     * Asked of the live gateway object rather than hardcoded, because several
     * Mollie methods are only mandate-capable when SEPA Direct Debit is
     * enabled on the merchant's Mollie profile.
     *
     * @param string $wc_gateway_id WooCommerce gateway ID.
     * @return bool
     */
    private function gatewaySupportsSubscriptions(string $wc_gateway_id): bool
    {
        if (0 !== strpos($wc_gateway_id, MollieAvailability::GATEWAY_ID_PREFIX)) {
            return false;
        }

        $gateway = MollieAvailability::getHostGateway($wc_gateway_id);

        if (! $gateway || ! method_exists($gateway, 'supports')) {
            return false;
        }

        try {
            return (bool) $gateway->supports('subscriptions');
        } catch (\Throwable $throwable) {
            return false;
        }
    }
}
