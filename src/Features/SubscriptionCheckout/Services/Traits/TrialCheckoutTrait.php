<?php

/**
 * Trial Checkout Trait
 *
 * Handles free-trial payment logic, zero-total order completion,
 * and trial-related cart checks.
 *
 * @package ArraySubs\Features\SubscriptionCheckout\Services\Traits
 */

namespace ArraySubs\Features\SubscriptionCheckout\Services\Traits;

defined('ABSPATH') || exit;

/**
 * Trial checkout methods
 */
trait TrialCheckoutTrait
{
    /**
     * Control whether the cart requires payment during a free-trial checkout.
     *
     * Two scenarios:
     *  1. require_payment_method OFF  → force needs_payment to FALSE so
     *     the order completes without a gateway (no charge, no card-on-file).
     *  2. require_payment_method ON   → force needs_payment to TRUE so
     *     the gateway UI is shown and a SetupIntent / card-on-file is captured
     *     even though the monetary total is $0.
     *
     * @param bool $needs_payment Whether the cart needs payment.
     * @return bool
     */
    public function maybeSkipPaymentForTrial(bool $needs_payment): bool
    {
        if (!$this->isTrialOnlyCart()) {
            return $needs_payment;
        }

        if (!function_exists('arraysubs_trial_requires_payment_method')) {
            return $needs_payment;
        }

        // Has signup fee — always require payment regardless of setting.
        if ($this->cartHasSignupFee()) {
            return true;
        }

        // Setting ON  → require payment (gateway collects card-on-file).
        // Setting OFF → skip payment entirely.
        return arraysubs_trial_requires_payment_method();
    }

    /**
     * Control whether the order requires payment during a free-trial checkout.
     *
     * Mirrors the cart-level filter for the WC_Order object so that WooCommerce
     * Store API / Block Checkout also handles trial payment correctly.
     *
     * @param bool      $needs_payment Whether the order needs payment.
     * @param \WC_Order $order         Order object.
     * @return bool
     */
    public function maybeSkipOrderPaymentForTrial(bool $needs_payment, $order): bool
    {
        // Only a new subscription checkout starts a trial. A renewal invoice,
        // a plan-switch charge or a checkout migration charges what it says,
        // whatever the shopper's cart holds.
        if ($order instanceof \WC_Order && $this->isRenewalOrPlanChangeOrder($order)) {
            return $needs_payment;
        }

        if (!$this->isTrialOnlyCart()) {
            return $needs_payment;
        }

        if (!function_exists('arraysubs_trial_requires_payment_method')) {
            return $needs_payment;
        }

        if ($this->cartHasSignupFee()) {
            return true;
        }

        return arraysubs_trial_requires_payment_method();
    }

    /**
     * Force safe initial subscription checkout orders to complete after payment.
     *
     * WooCommerce sends paid orders to `processing` unless every item is both
     * virtual and downloadable. ArraySubs should only override that when the
     * subscription order has no physical shipping work left: zero-total signups
     * or subscription-only orders whose products do not need shipping.
     *
     * WooCommerce also asks this filter which status records the paid date
     * (WC_Order::maybe_set_date_paid() on every status change). A subscription
     * order that already sits in `processing` was paid there, so that status
     * answers for it and the paid date is recorded when it is reached.
     *
     * @param string    $status   Proposed next order status.
     * @param int       $order_id WooCommerce order ID.
     * @param \\WC_Order $order    Order object.
     * @return string
     */
    public function filterSubscriptionPaymentCompleteOrderStatus(string $status, int $order_id, $order): string
    {
        // A store that marks a bank transfer or cheque paid, or a gateway that
        // sets the status itself, moves the order straight to Processing, and
        // ArraySubs activates or renews the subscription there. Answering
        // Completed here would leave that paid order without a paid date until
        // it is completed, so the plan-change credit, the revenue reports and
        // the refund and double-charge checks would not count its cycle as
        // paid. payment_complete() never reaches this branch: it only moves
        // unpaid orders, which still go to Completed below.
        if ($this->isProcessingSubscriptionOrder($order)) {
            return 'processing';
        }

        if (
            $this->isZeroTotalInitialSubscriptionOrder($order)
            || $this->isCompletableInitialSubscriptionOrder($order)
            || $this->isCompletableRenewalSubscriptionOrder($order)
        ) {
            return 'completed';
        }

        return $status;
    }

    /**
     * Auto-complete zero-total subscription orders on the order-received page.
     *
     * Some payment gateways capture a card-on-file (SetupIntent / trial mandate) for
     * $0 trial checkouts but do not call payment_complete() themselves because no money
     * changed hands.  When the customer lands on the order-received page the order is
     * still in pending status.
     *
     * This method fires on woocommerce_thankyou (the order-received page) and calls
     * payment_complete() for any pending, zero-total subscription checkout order so that
     * downstream hooks (arraysubs_order_paid → activateSubscriptionsFromOrder) fire and
     * put the subscription into its correct active / trial status.
     *
     * @param int $order_id WooCommerce order ID.
     * @return void
     */
    public function maybeAutoCompleteZeroTrialOrder(int $order_id): void
    {
        $order = wc_get_order($order_id);

        if (!$this->isZeroTotalInitialSubscriptionOrder($order)) {
            return;
        }

        if (!$order instanceof \WC_Order || $order->get_status() === 'completed') {
            return;
        }

        // Pending orders need the payment-complete lifecycle so paid hooks fire.
        if ($order->get_status() === 'pending') {
            $order->payment_complete();
            $order = wc_get_order($order_id);
        }

        if (!$order instanceof \WC_Order || $order->get_status() === 'completed') {
            return;
        }

        $order->update_status(
            'completed',
            __('Zero-total subscription checkout auto-completed by ArraySubs.', 'arraysubs')
        );
    }

    /**
     * Check whether the current cart contains ONLY trial subscription products.
     *
     * Returns true when every subscription line in the cart starts a free
     * trial, by the rule the cart shows: a line that replaces the customer's
     * current subscription (checkout migration) charges the plan change and
     * starts no trial. Non-subscription products (mixed cart) are ignored.
     *
     * @return bool
     */
    private function isTrialOnlyCart(): bool
    {
        if (!function_exists('WC') || !WC()->cart) {
            return false;
        }

        $cart = WC()->cart;
        $has_subscription = false;

        foreach ($cart->get_cart() as $cart_item) {
            $product_id   = $cart_item['product_id'];
            $variation_id = $cart_item['variation_id'] ?? 0;
            $check_id     = $variation_id > 0 ? $variation_id : $product_id;

            if (!arraysubs_is_subscription_product($check_id)) {
                continue;
            }

            $has_subscription = true;

            if (!$this->cartItemStartsTrial($cart_item)) {
                return false;
            }
        }

        return $has_subscription;
    }

    /**
     * Whether an order renews or changes an existing subscription.
     *
     * @param \WC_Order $order Order object.
     * @return bool
     */
    private function isRenewalOrPlanChangeOrder(\WC_Order $order): bool
    {
        if (
            'yes' === (string) $order->get_meta('_is_renewal_order', true)
            || in_array((string) $order->get_meta('_arraysubs_order_type', true), ['plan_switch', 'plan_switch_checkout'], true)
        ) {
            return true;
        }

        foreach ($order->get_items() as $item) {
            if ('yes' === (string) $item->get_meta('_arraysubs_checkout_migration', true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a subscription order is in Processing, where it counts as paid.
     *
     * Covers initial, renewal, plan-switch and checkout-migration orders.
     * Cash on delivery keeps WooCommerce's own rule: its money arrives on
     * delivery, so the paid date waits for Completed.
     *
     * @param \WC_Order|mixed $order Order object.
     * @return bool
     */
    private function isProcessingSubscriptionOrder($order): bool
    {
        if (
            !$order instanceof \WC_Order
            || !$order->has_status('processing')
            || 'cod' === $order->get_payment_method()
            || !function_exists('arraysubs_get_subscription_ids_for_order')
        ) {
            return false;
        }

        return !empty(arraysubs_get_subscription_ids_for_order($order));
    }

    /**
     * Check whether an order is a zero-total initial subscription checkout order.
     *
     * These are safe to auto-complete because they are not renewal orders and they
     * already have linked subscriptions created during checkout.
     *
     * @param \\WC_Order|mixed $order Order object.
     * @return bool
     */
    private function isZeroTotalInitialSubscriptionOrder($order): bool
    {
        if (!$order instanceof \WC_Order) {
            return false;
        }

        if ((float) $order->get_total() > 0) {
            return false;
        }

        if ($order->get_meta('_is_renewal_order') === 'yes') {
            return false;
        }

        $subscription_ids = get_post_meta($order->get_id(), '_subscription_ids', true);

        return !empty($subscription_ids) && is_array($subscription_ids);
    }

    /**
     * Check whether a paid initial subscription order can skip processing.
     *
     * @param \\WC_Order|mixed $order Order object.
     * @return bool
     */
    private function isCompletableInitialSubscriptionOrder($order): bool
    {
        if (!$order instanceof \WC_Order || $order->get_meta('_is_renewal_order') === 'yes') {
            return false;
        }

        if ((float) $order->get_total() <= 0) {
            return false;
        }

        $subscription_ids = function_exists('arraysubs_get_subscription_ids_for_order')
            ? arraysubs_get_subscription_ids_for_order($order)
            : get_post_meta($order->get_id(), '_subscription_ids', true);

        if (empty($subscription_ids) || !is_array($subscription_ids)) {
            return false;
        }

        return $this->orderContainsOnlyNonShippingSubscriptionProducts($order);
    }

    /**
     * Check whether a paid renewal order can skip processing.
     *
     * @param \\WC_Order|mixed $order Order object.
     * @return bool
     */
    private function isCompletableRenewalSubscriptionOrder($order): bool
    {
        if (!$order instanceof \WC_Order || $order->get_meta('_is_renewal_order') !== 'yes') {
            return false;
        }

        if ((float) $order->get_shipping_total() > 0 || !empty($order->get_items('shipping'))) {
            return false;
        }

        $subscription_id = absint($order->get_meta('_subscription_id', true));
        if ($subscription_id <= 0) {
            return false;
        }

        return $this->orderContainsOnlyNonShippingSubscriptionProducts($order);
    }

    /**
     * Check whether all order line items are subscription products that do not need shipping.
     *
     * @param \\WC_Order $order Order object.
     * @return bool
     */
    private function orderContainsOnlyNonShippingSubscriptionProducts(\WC_Order $order): bool
    {
        $has_subscription_item = false;

        foreach ($order->get_items() as $item) {
            $product = $item->get_product();

            if (!$product instanceof \WC_Product) {
                continue;
            }

            if ($product->needs_shipping()) {
                return false;
            }

            $product_id = $product->get_id();
            $parent_id  = $product->get_parent_id();

            if (!arraysubs_is_subscription_product($product_id) && ($parent_id <= 0 || !arraysubs_is_subscription_product($parent_id))) {
                return false;
            }

            $has_subscription_item = true;
        }

        return $has_subscription_item;
    }

    /**
     * Check whether the current cart has any signup fee on subscription products.
     *
     * @return bool
     */
    private function cartHasSignupFee(): bool
    {
        if (!function_exists('WC') || !WC()->cart) {
            return false;
        }

        foreach (WC()->cart->get_cart() as $cart_item) {
            $product_id   = $cart_item['product_id'];
            $variation_id = $cart_item['variation_id'] ?? 0;
            $check_id     = $variation_id > 0 ? $variation_id : $product_id;

            if (!arraysubs_is_subscription_product($check_id)) {
                continue;
            }

            $data = arraysubs_get_product_subscription_data($check_id);

            if ($data && !empty($data['signup_fee']) && (float) $data['signup_fee'] > 0) {
                return true;
            }
        }

        return false;
    }
}
