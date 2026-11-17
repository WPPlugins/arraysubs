<?php

/**
 * Renewal Pay Settlement Guard
 *
 * Stops a second payment for a renewal order whose own automatic payment is
 * still settling: a bank debit the gateway accepted but has not confirmed yet,
 * an authorization waiting for capture, or the charge a provider that bills on
 * its own schedule (PayPal, Paddle) is about to take. WooCommerce keeps
 * offering such an unpaid order on the Pay page, so a card payment there would
 * go through while the debit settles as well, and the renewal would be paid
 * twice.
 *
 * Only evidence the gateway left on the order counts as settling.
 * `_arraysubs_pending_deadline` alone does not: it is also set while ArraySubs
 * cannot tell whether an attempt reached the gateway at all (a lost response,
 * an unreadable lookup). A renewal waiting for 3-D Secure, one whose payment
 * failed or was abandoned, and a manual invoice carry no such evidence and stay
 * payable, as does every order once its settlement window has ended (a Stripe
 * payment still found settling then counts until the next reconcile pass
 * answers, for at most a day). The gateway delegates remove the evidence once
 * the gateway reports the payment failed (its failure webhook, or the
 * reconcile sweep when that webhook was lost), whether or not the failure is
 * recorded as a renewal failure.
 *
 * A renewal whose own payment the gateway already took, but that could not be
 * marked paid with it, stays closed with no time limit and says so: the
 * merchant decides what happens to that payment. A full refund of that
 * payment at the gateway reopens it.
 *
 * While the payment settles, the customer cannot cancel the order from My
 * Account either: a debit that settles on a cancelled order has to be
 * refunded by hand.
 *
 * @package ArraySubs\Features\AutomaticPayments\Services
 */

namespace ArraySubs\Features\AutomaticPayments\Services;

defined('ABSPATH') || exit;

use ArraySubs\Features\AutomaticPayments\Gateways\Mollie\MollieDelegate;
use ArraySubs\Features\AutomaticPayments\Gateways\Stripe\StripeDelegate;

/**
 * Pay-page guard for renewals whose payment is settling.
 */
class RenewalPaySettlementGuard
{
    /**
     * Enable auto-loading via AbstractLoader.
     *
     * @var bool
     */
    public static $loadable = true;

    /**
     * How long after its deadline a Stripe payment still found settling
     * keeps counting as settling. The deadline itself does not end it: the
     * next reconcile pass (every six hours) gives a debit still processing
     * more time, and ends the window of every other payment.
     */
    private const STRIPE_RECONCILE_GRACE = DAY_IN_SECONDS;

    /**
     * The settling order shown on this order-pay page (null when it is not
     * settling), by order ID.
     *
     * @var array<int, \WC_Order|null>
     */
    private array $payPageOrders = [];

    /**
     * Register hooks.
     */
    public function __construct()
    {
        // Ahead of every other Pay-page callback (the Stripe charge lock runs
        // at 4), so a refused payment records no Pay-page visit and takes no
        // charge lock.
        add_action('woocommerce_before_pay_action', [$this, 'refuseClassicPayment'], 0, 1);
        add_filter('rest_dispatch_request', [$this, 'refuseStoreApiPayment'], 9, 4);

        // The Pay page explains the wait instead of offering payment methods.
        add_filter('woocommerce_available_payment_gateways', [$this, 'hidePayPageGateways'], PHP_INT_MAX);
        add_filter('woocommerce_no_available_payment_methods_message', [$this, 'filterNoPaymentMethodsMessage'], PHP_INT_MAX);
        add_filter('woocommerce_pay_order_button_html', [$this, 'hidePayPageButton'], PHP_INT_MAX);

        add_filter('woocommerce_my_account_my_orders_actions', [$this, 'removePayAction'], 20, 2);

        // Hides My Account's Cancel action and refuses a cancel link opened
        // earlier.
        add_filter('woocommerce_valid_order_statuses_for_cancel', [$this, 'keepSettlingOrderFromCancel'], PHP_INT_MAX, 2);
    }

    /**
     * Whether a renewal order's own payment is still settling at its gateway,
     * or was taken by it without being applied to the order.
     *
     * @param \WC_Order|mixed $order Order.
     * @return bool
     */
    public static function isSettling($order): bool
    {
        if (
            ! $order instanceof \WC_Order
            || 'yes' !== (string) $order->get_meta('_is_renewal_order', true)
            || $order->is_paid()
            || null !== $order->get_date_paid('edit')
            || ! $order->has_status(['pending', 'failed', 'on-hold'])
        ) {
            return false;
        }

        $settling = self::isInSettlementWindow($order)
            || self::ownPaymentIsSettling($order)
            || '' !== self::receivedPayment($order);

        /**
         * Filter whether a renewal order's payment is still settling.
         *
         * While true, the order cannot be paid again on the Pay page (classic
         * form or Store API), My Account offers no Pay or Cancel action for
         * it, and the subscription view shows no Pay button. Return false once
         * the payment has ended, or the renewal could not be paid at all.
         *
         * @param bool      $settling Whether the payment is settling.
         * @param \WC_Order $order    Unpaid renewal order.
         */
        return (bool) apply_filters('arraysubs_renewal_payment_is_settling', $settling, $order);
    }

    /**
     * The renewal's own payment that its gateway already took while the order
     * was not marked paid with it, if any: Mollie took it after the order's
     * payment details changed, or Stripe's payment succeeded but no longer
     * matched the order (an edited total, the subscription moved to another
     * gateway). Until the merchant marks the order paid or cancels it, or the
     * gateway reports that payment refunded in full, the renewal is not paid
     * again.
     *
     * @param \WC_Order|mixed $order Renewal order.
     * @return string The gateway's payment ID, or '' when there is none.
     */
    public static function receivedPayment($order): string
    {
        if (! $order instanceof \WC_Order) {
            return '';
        }

        $taken = StripeDelegate::takenRenewalPayment($order);

        if ('' === $taken && is_callable([MollieDelegate::class, 'takenRenewalPayment'])) {
            $taken = (string) MollieDelegate::takenRenewalPayment($order);
        }

        return $taken;
    }

    /**
     * What the customer sees while a payment for the renewal is already being
     * processed: the renewal's own payment settling, or another request holding
     * the renewal's Stripe charge lock.
     *
     * @return string
     */
    public static function message(): string
    {
        return __('A payment for this renewal is already being processed or confirmed. Please check back later; if the order is still unpaid then, you can pay it here.', 'arraysubs');
    }

    /**
     * What the customer sees when the gateway already took the renewal's
     * payment but it is not applied to the order yet.
     *
     * @return string
     */
    public static function receivedMessage(): string
    {
        return __('A payment for this renewal has already been received, but it has not been applied to this order yet. Please contact us instead of paying again.', 'arraysubs');
    }

    /**
     * The message for one settling renewal order.
     *
     * @param \WC_Order|mixed $order Settling renewal order.
     * @return string
     */
    public static function messageFor($order): string
    {
        return '' !== self::receivedPayment($order) ? self::receivedMessage() : self::message();
    }

    /**
     * Refuse a classic Pay-page payment while the renewal's payment settles.
     *
     * WooCommerce verified the Pay-page nonce, the order key and that the order
     * needs payment before this action. Right after it, WooCommerce saves the
     * chosen payment method on the order, which would also keep the settling
     * payment from completing the order, so the request goes back to the Pay
     * page instead of continuing. That page says why it offers no payment
     * methods (filterNoPaymentMethodsMessage()), so no notice repeats it.
     *
     * @param \WC_Order|mixed $order Order being paid.
     * @return void
     */
    public function refuseClassicPayment($order): void
    {
        if (! self::isSettling($order)) {
            return;
        }

        wp_safe_redirect($order->get_checkout_payment_url(), 303, 'ArraySubs');
        exit;
    }

    /**
     * Refuse a Store API payment for the order (express checkout buttons on the
     * Pay page, custom front ends) while the renewal's payment settles.
     *
     * Runs after the route's own permission check.
     *
     * @param mixed            $result  Response to short-circuit with, or null.
     * @param \WP_REST_Request $request Request.
     * @param string           $route   Route.
     * @param array            $handler Route handler.
     * @return mixed
     */
    public function refuseStoreApiPayment($result, $request, $route = '', $handler = [])
    {
        unset($route, $handler);

        if (
            null !== $result
            || ! $request instanceof \WP_REST_Request
            || 'POST' !== strtoupper((string) $request->get_method())
            || 1 !== preg_match('#^/wc/store(?:/v1)?/checkout/(\d+)(?:/|$)#i', (string) $request->get_route(), $matches)
        ) {
            return $result;
        }

        $order = wc_get_order(absint($matches[1]));
        if (! self::isSettling($order)) {
            return $result;
        }

        if ('' !== self::receivedPayment($order)) {
            return new \WP_Error('arraysubs_renewal_payment_received', self::receivedMessage(), ['status' => 409]);
        }

        return new \WP_Error('arraysubs_renewal_payment_settling', self::message(), ['status' => 409]);
    }

    /**
     * Offer no payment methods on the Pay page of a settling renewal.
     *
     * Also covers the classic form submission, which reads the same list.
     *
     * @param mixed $gateways Available gateways.
     * @return mixed
     */
    public function hidePayPageGateways($gateways)
    {
        return null !== $this->payPageSettlingOrder() ? [] : $gateways;
    }

    /**
     * Say why the Pay page of a settling renewal offers no payment methods.
     *
     * @param mixed $message Message shown when no payment method is available.
     * @return mixed
     */
    public function filterNoPaymentMethodsMessage($message)
    {
        $order = $this->payPageSettlingOrder();

        return null !== $order ? self::messageFor($order) : $message;
    }

    /**
     * Drop the Pay button from the Pay page of a settling renewal.
     *
     * @param mixed $html Button markup.
     * @return mixed
     */
    public function hidePayPageButton($html)
    {
        return null !== $this->payPageSettlingOrder() ? '' : $html;
    }

    /**
     * Drop the Pay action from My Account order lists and order pages.
     *
     * @param mixed           $actions Order actions.
     * @param \WC_Order|mixed $order   Order.
     * @return mixed
     */
    public function removePayAction($actions, $order)
    {
        if (is_array($actions) && isset($actions['pay']) && self::isSettling($order)) {
            unset($actions['pay']);
        }

        return $actions;
    }

    /**
     * Keep the customer from cancelling a renewal order while its payment
     * settles. The payment would still go through, on a cancelled order that
     * then has to be refunded by hand.
     *
     * @param mixed           $statuses Order statuses the customer may cancel from.
     * @param \WC_Order|mixed $order    Order.
     * @return mixed
     */
    public function keepSettlingOrderFromCancel($statuses, $order = null)
    {
        return self::isSettling($order) ? [] : $statuses;
    }

    /**
     * A payment WooCommerce recorded for the unpaid order and that is waiting
     * to settle: a bank debit WooCommerce Stripe put on hold, a payment held
     * for review or an authorization waiting for capture. The Stripe delegate
     * stores its charge and the end of its window when the order goes on hold
     * (StripeAsyncFailureTrait::rememberSettlingPayment()).
     *
     * Only while the order is still on hold: an administrator who moves it
     * back to Pending payment, for example to let the customer pay another
     * way, reopens payment for it.
     *
     * @param \WC_Order $order Unpaid renewal order.
     * @return bool
     */
    private static function isInSettlementWindow(\WC_Order $order): bool
    {
        $txn = (string) $order->get_meta('_arraysubs_settlement_txn', true);

        return '' !== $txn
            && $order->has_status('on-hold')
            && (int) $order->get_meta('_arraysubs_settlement_until', true) > time()
            && hash_equals($txn, (string) $order->get_transaction_id());
    }

    /**
     * The renewal's own automatic payment, accepted by the gateway and still
     * inside the settlement deadline the gateway delegate gave it.
     *
     * - Stripe: the delegate records the PaymentIntent it found processing or
     *   awaiting capture, and it must still be the order's PaymentIntent. An
     *   intent waiting for authentication is never recorded, and a payment the
     *   customer starts on the Pay page replaces the order's PaymentIntent.
     *   The record goes once Stripe proves the intent failed without moving
     *   money: on its failure webhook, recorded as a renewal failure or not,
     *   or when the reconcile sweep or a retry reads it, also after the
     *   subscription moved to another gateway. Past the deadline it counts
     *   until the next reconcile pass answers, for at most
     *   STRIPE_RECONCILE_GRACE: that pass extends a debit still processing
     *   and removes the deadline of every other payment.
     * - Mollie: a recurring payment never waits for the customer. The delegate
     *   keeps the payment it created as the attempt's result, the order's
     *   transaction and `_mollie_payment_id` while Mollie has not failed it
     *   (pending, open or authorized, or a status it could not read as a
     *   failure), and clears the transaction and payment once Mollie fails it.
     * - PayPal, Paddle: the provider charges the cycle itself
     *   (providerBillsRenewal()).
     *
     * @param \WC_Order $order Unpaid renewal order.
     * @return bool
     */
    private static function ownPaymentIsSettling(\WC_Order $order): bool
    {
        $deadline    = (string) $order->get_meta('_arraysubs_pending_deadline', true);
        $deadline_ts = '' !== $deadline ? strtotime($deadline . ' UTC') : false;

        if (false === $deadline_ts) {
            return false;
        }

        $settling_intent = (string) $order->get_meta(StripeDelegate::SETTLING_INTENT_META, true);
        if (
            $deadline_ts + self::STRIPE_RECONCILE_GRACE > time()
            && '' !== $settling_intent
            && hash_equals($settling_intent, (string) $order->get_meta('_stripe_intent_id', true))
        ) {
            return true;
        }

        if ($deadline_ts <= time()) {
            return false;
        }

        $payment_id = ChargeAttemptGuard::attemptResult($order);

        if (
            str_starts_with($payment_id, 'tr_')
            && hash_equals($payment_id, (string) $order->get_meta('_mollie_payment_id', true))
            && hash_equals($payment_id, (string) $order->get_transaction_id())
        ) {
            return true;
        }

        return self::providerBillsRenewal($order);
    }

    /**
     * A renewal that its subscription's provider charges on its own schedule
     * (PayPal, Paddle: BillingClockOwnership). ArraySubs charges nothing: when
     * the renewal falls due, the gateway gives the pending order a window in
     * which it waits for the provider's payment (the caller checks that it
     * still runs; filters `arraysubs_paypal_pending_renewal_days` and
     * `arraysubs_paddle_pending_renewal_days`).
     *
     * Only a pending order counts: the provider's failure report fails the
     * order. Nor does a provider subscription that bills no more: one whose
     * payment failed (PayPal), or one suspended, paused, cancelled or
     * detached. An early renewal, which ArraySubs charges itself, and an order
     * another gateway's attempt charged are not the provider's cycle either.
     *
     * @param \WC_Order $order Unpaid renewal order inside its deadline.
     * @return bool
     */
    private static function providerBillsRenewal(\WC_Order $order): bool
    {
        $subscription_id = absint($order->get_meta('_subscription_id', true));

        if (
            $subscription_id <= 0
            || ! $order->has_status('pending')
            || 'yes' === (string) $order->get_meta('_arraysubs_early_renewal', true)
            || ! in_array((string) get_post_meta($subscription_id, '_gateway_status', true), ['', 'active'], true)
        ) {
            return false;
        }

        $gateway = GatewayResolver::resolveForSubscription($subscription_id);

        return null !== $gateway
            && BillingClockOwnership::forGateway($gateway, $subscription_id)
            && in_array(
                (string) $order->get_meta(ChargeAttemptGuard::META_ATTEMPT_GATEWAY, true),
                ['', $gateway->getGatewaySlug()],
                true
            );
    }

    /**
     * The settling renewal shown on this request's order-pay page, if any.
     *
     * @return \WC_Order|null
     */
    private function payPageSettlingOrder(): ?\WC_Order
    {
        global $wp;

        if (
            ! $wp instanceof \WP
            || ! function_exists('is_wc_endpoint_url')
            || ! is_wc_endpoint_url('order-pay')
        ) {
            return null;
        }

        $order_id = absint($wp->query_vars['order-pay'] ?? 0);
        if ($order_id <= 0) {
            return null;
        }

        if (! array_key_exists($order_id, $this->payPageOrders)) {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only: the order key only scopes this page's display.
            $key   = isset($_GET['key']) && is_scalar($_GET['key']) ? wc_clean(wp_unslash((string) $_GET['key'])) : '';
            $order = wc_get_order($order_id);

            $this->payPageOrders[$order_id] = $order instanceof \WC_Order
                && '' !== $key
                && hash_equals((string) $order->get_order_key(), $key)
                && self::isSettling($order)
                ? $order
                : null;
        }

        return $this->payPageOrders[$order_id];
    }
}
