<?php

/**
 * Mollie Trial Availability
 *
 * Decides which Mollie payment methods can actually start a free trial, and hides
 * the ones that cannot while a trial is in the cart.
 *
 * The distinction is Mollie's, not ours. Mollie's own documentation: *"For credit
 * card and PayPal payments, you can create a payment with a zero amount. No money
 * will then be debited from the card or account when doing the first payment."*
 * SEPA Direct Debit is the opposite case — it **requires** a first payment of
 * `0.00` to create a mandate but settles over days rather than confirming
 * immediately, and iDEAL and Bancontact mint their SEPA mandate through a real
 * charge the customer authorises in their bank.
 *
 * One site-wide `trials => false` flattened all of that into "Mollie cannot do
 * trials", which is wrong for the two methods most customers use. Filtering the
 * method list gives the shopper a correct set of choices instead of a late error,
 * which is why this is done here rather than through a richer capability shape.
 *
 * @package ArraySubs\Features\AutomaticPayments\Services
 * @since 1.0.0
 */

namespace ArraySubs\Features\AutomaticPayments\Services;

defined('ABSPATH') || exit;

use ArraySubs\Features\SubscriptionProducts\Services\CartSummary;

/**
 * Filters Mollie methods to those that can start a trial.
 */
class MollieTrialAvailability
{
    /**
     * Enable auto-loading.
     *
     * @var bool
     */
    public static $loadable = true;

    /**
     * Mollie methods that accept a zero-amount first payment.
     *
     * Card and PayPal only, per Mollie's documentation. The list is filterable
     * because Mollie may extend it, but it must never be widened on a guess: a
     * method that rejects a zero-amount payment fails the customer's checkout.
     *
     * @var array<int, string>
     */
    private const ZERO_AMOUNT_METHODS = [
        'mollie_wc_gateway_creditcard',
        'mollie_wc_gateway_paypal',
    ];

    /**
     * Constructor — register hooks.
     */
    public function __construct()
    {
        add_filter('woocommerce_available_payment_gateways', [$this, 'filterTrialMethods'], 25);
    }

    /**
     * Which Mollie gateway IDs can start a trial.
     *
     * @return array<int, string>
     */
    public static function getTrialCapableGatewayIds(): array
    {
        /**
         * Filter the Mollie methods that accept a zero-amount first payment.
         *
         * Only add a method Mollie documents as accepting one. A method that
         * rejects it cannot complete the customer's checkout at all.
         *
         * @param array<int, string> $methods Mollie WooCommerce gateway IDs.
         */
        $methods = (array) apply_filters(
            'arraysubs_mollie_zero_amount_trial_methods',
            self::ZERO_AMOUNT_METHODS
        );

        $capable = [];

        foreach ($methods as $gateway_id) {
            $gateway_id = sanitize_key((string) $gateway_id);

            if ('' === $gateway_id) {
                continue;
            }

            // The live object is authoritative: several Mollie methods are only
            // mandate-capable when SEPA is enabled on the merchant's profile, and
            // a method that cannot hold a mandate cannot carry a subscription
            // whether or not it accepts a zero-amount payment.
            $gateway = MollieAvailability::getHostGateway($gateway_id);

            if (! $gateway || 'yes' !== $gateway->enabled) {
                continue;
            }

            try {
                if (! method_exists($gateway, 'supports') || ! $gateway->supports('subscriptions')) {
                    continue;
                }
            } catch (\Throwable $throwable) {
                continue;
            }

            $capable[] = $gateway_id;
        }

        return $capable;
    }

    /**
     * Whether a Mollie method can start a trial.
     *
     * @param string $wc_gateway_id WooCommerce gateway ID.
     * @return bool
     */
    public static function methodSupportsTrial(string $wc_gateway_id): bool
    {
        return in_array(sanitize_key($wc_gateway_id), self::getTrialCapableGatewayIds(), true);
    }

    /**
     * Remove Mollie methods that cannot start a trial while one is in the cart.
     *
     * Only Mollie methods are touched. Every other gateway's own capability
     * declaration decides its fate, in CartRestrictions.
     *
     * @param array<string, \WC_Payment_Gateway> $available Available gateways.
     * @return array<string, \WC_Payment_Gateway>
     */
    public function filterTrialMethods(array $available): array
    {
        if (! MollieAvailability::isAvailable() || (\is_admin() && ! \wp_doing_ajax())) {
            return $available;
        }

        if (! self::cartHasTrial()) {
            return $available;
        }

        $trial_capable = self::getTrialCapableGatewayIds();
        $filtered      = [];
        $removed       = false;

        foreach ($available as $gateway_id => $gateway) {
            if (0 !== strpos((string) $gateway_id, MollieAvailability::GATEWAY_ID_PREFIX)) {
                $filtered[$gateway_id] = $gateway;
                continue;
            }

            if (in_array((string) $gateway_id, $trial_capable, true)) {
                $filtered[$gateway_id] = $gateway;
                continue;
            }

            $removed = true;
        }

        // Never leave the shopper with nothing to pay with. If removing the
        // trial-incapable Mollie methods empties the list, the whole list stays
        // and the paid-first-period rule applies as before.
        if ($removed && [] === $filtered) {
            return $available;
        }

        return $filtered;
    }

    /**
     * Whether the current cart starts a free trial.
     *
     * Uses the rule the cart shows: a line that replaces the customer's current
     * subscription (checkout migration) charges the plan change today and starts
     * no trial, so it keeps every Mollie method.
     *
     * @return bool
     */
    public static function cartHasTrial(): bool
    {
        if (! \function_exists('WC') || ! WC()->cart || ! \function_exists('arraysubs_is_subscription_product')) {
            return false;
        }

        foreach (WC()->cart->get_cart() as $cart_item) {
            $variation_id = (int) ($cart_item['variation_id'] ?? 0);
            $product_id   = $variation_id > 0 ? $variation_id : (int) ($cart_item['product_id'] ?? 0);

            if ($product_id <= 0 || ! arraysubs_is_subscription_product($product_id) || CartSummary::isMigration($cart_item)) {
                continue;
            }

            if (\function_exists('arraysubs_get_cart_item_subscription_data')) {
                $data = arraysubs_get_cart_item_subscription_data($cart_item);

                if (is_array($data) && CartSummary::hasTrial($data, $cart_item)) {
                    return true;
                }

                continue;
            }

            if (\absint(\get_post_meta($product_id, '_trial_length', true)) > 0) {
                return true;
            }
        }

        return false;
    }
}
