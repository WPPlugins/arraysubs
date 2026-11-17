<?php

/**
 * Subscription Context Probe
 *
 * Answers "is this checkout about to create an ArraySubs subscription?" for
 * the gateway bridges that must force a reusable payment method to be vaulted.
 *
 * Deliberately narrow: forcing tokenization on a one-off order would vault a
 * payment credential the customer never agreed to store.
 *
 * @package ArraySubs\Features\AutomaticPayments\Services
 */

namespace ArraySubs\Features\AutomaticPayments\Services;

defined('ABSPATH') || exit;

/**
 * Subscription context probe.
 */
class SubscriptionContextProbe
{
    /**
     * Not auto-loaded: stateless helper.
     *
     * @var bool
     */
    public static $loadable = false;

    /**
     * Whether the current cart holds a subscription product.
     *
     * @return bool
     */
    public static function cartHasSubscription(): bool
    {
        if (! function_exists('WC') || ! function_exists('arraysubs_cart_contains_subscription')) {
            return false;
        }

        // WC()->cart is null on admin, REST and pay-for-order requests.
        if (! WC()->cart) {
            return false;
        }

        try {
            return (bool) arraysubs_cart_contains_subscription();
        } catch (\Throwable $throwable) {
            return false;
        }
    }

    /**
     * Whether an order holds, or is about to hold, a subscription.
     *
     * Checks linked subscriptions first (post-checkout, renewals) and falls
     * back to inspecting the line items, which is the only signal available
     * while the order is still being paid for the first time.
     *
     * @param mixed $order Order ID or WC_Order.
     * @return bool
     */
    public static function orderHasSubscription($order): bool
    {
        if (is_numeric($order)) {
            $order = wc_get_order((int) $order);
        }

        if (! $order instanceof \WC_Order) {
            return false;
        }

        if (function_exists('arraysubs_order_contains_subscription')) {
            try {
                if (arraysubs_order_contains_subscription($order)) {
                    return true;
                }
            } catch (\Throwable $throwable) {
                // Fall through to the line-item scan.
            }
        }

        if (! function_exists('arraysubs_is_subscription_product')) {
            return false;
        }

        foreach ($order->get_items() as $item) {
            if (! $item instanceof \WC_Order_Item_Product) {
                continue;
            }

            $variation_id = (int) $item->get_variation_id();
            $check_id     = $variation_id > 0 ? $variation_id : (int) $item->get_product_id();

            if ($check_id <= 0) {
                continue;
            }

            try {
                if (arraysubs_is_subscription_product($check_id)) {
                    return true;
                }
            } catch (\Throwable $throwable) {
                continue;
            }
        }

        return false;
    }

    /**
     * Whether either the cart or the given order holds a subscription.
     *
     * @param mixed $order Optional order ID or WC_Order.
     * @return bool
     */
    public static function hasSubscription($order = null): bool
    {
        if (null !== $order && self::orderHasSubscription($order)) {
            return true;
        }

        return self::cartHasSubscription();
    }
}
