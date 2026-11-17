<?php

/**
 * Checkout Display Trait
 *
 * Renders the checkout recurring-payment authorization and the subscriptions
 * within order details.
 *
 * @package ArraySubs\Features\SubscriptionCheckout\Services\Traits
 */

namespace ArraySubs\Features\SubscriptionCheckout\Services\Traits;

use ArraySubs\Supports\StorefrontTemplate;

defined('ABSPATH') || exit;

/**
 * Checkout display methods
 */
trait CheckoutDisplayTrait
{
    /**
     * Ask for consent to recurring charges in the checkout order review table.
     *
     * The subscription details are the line items' own rows, so this adds
     * only the authorization a recurring charge needs, once for the cart.
     * Every non-lifetime line needs it, a trial that changes to another plan
     * included: checkout saves the payment method and that plan renews.
     *
     * @return void
     */
    public function displayRecurringAuthorizationNotice(): void
    {
        $cart = WC()->cart;

        if (!$cart) {
            return;
        }

        foreach ($cart->get_cart() as $cart_item) {
            $product_id = (int) ($cart_item['product_id'] ?? 0);
            $variation_id = (int) ($cart_item['variation_id'] ?? 0);
            $check_id = $variation_id > 0 ? $variation_id : $product_id;

            if (!arraysubs_is_subscription_product($check_id)) {
                continue;
            }

            $data = arraysubs_get_cart_item_subscription_data($cart_item);

            if (!is_array($data) || ($data['period'] ?? '') === 'lifetime') {
                continue;
            }

            echo '<tr class="subscription-authorization-notice">';
            echo '<td colspan="2"><p class="subscription-notice">';
            esc_html_e('By completing this purchase, you authorize us to charge your payment method for the recurring subscription amounts on the scheduled dates.', 'arraysubs');
            echo '</p></td>';
            echo '</tr>';

            return;
        }
    }

    /**
     * Display subscriptions in order details
     *
     * @param \WC_Order $order Order object
     */
    public function displayOrderSubscriptions($order): void
    {
        if (!$order) {
            return;
        }

        $arraysubs_subscription_ids = arraysubs_get_subscription_ids_for_order($order);

        if (empty($arraysubs_subscription_ids) || !is_array($arraysubs_subscription_ids)) {
            return;
        }

        include StorefrontTemplate::locate('subscription-checkout/order-subscriptions.php', dirname(dirname(__DIR__)) . '/views/order-subscriptions.php');
    }
}
