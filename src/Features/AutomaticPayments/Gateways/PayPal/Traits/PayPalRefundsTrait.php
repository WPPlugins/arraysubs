<?php

/**
 * Pay Pal Refunds Trait
 *
 * Split from PayPalGateway.php — verbatim method moves only, no logic changes.
 *
 * @package ArraySubs\Features\AutomaticPayments\Gateways\PayPal\Traits
 */

namespace ArraySubs\Features\AutomaticPayments\Gateways\PayPal\Traits;

defined('ABSPATH') || exit;

use ArraySubs\Features\AutomaticPayments\Services\TwoWaySyncGuard;

trait PayPalRefundsTrait
{
    /**
     * Process a refund via PayPal.
     *
     * @param int        $order_id The WC order ID.
     * @param float|null $amount   Refund amount (null for full).
     * @param string     $reason   Refund reason.
     * @return bool|\WP_Error
     */
    protected function processGatewayRefund(int $order_id, ?float $amount, string $reason)
    {
        $order = wc_get_order($order_id);

        if (! $order) {
            return new \WP_Error('invalid_order', __('Order not found.', 'arraysubs'));
        }

        $sale_id = $order->get_transaction_id();

        if (empty($sale_id)) {
            return new \WP_Error('no_transaction', __('No PayPal transaction ID found for this order.', 'arraysubs'));
        }

        // A subscription ID (I-xxx) is not a refundable transaction. This can
        // only appear on legacy orders completed before the sale-id fix; refuse
        // rather than calling the API with an id PayPal cannot resolve.
        if (0 === strpos($sale_id, 'I-')) {
            return new \WP_Error(
                'unrefundable_transaction',
                __('This order is linked to a PayPal subscription ID rather than a payment transaction and cannot be refunded automatically. Refund it from the PayPal dashboard.', 'arraysubs')
            );
        }

        // Mark local refund initiation for echo-loop prevention
        $subscription_ids = $this->getSubscriptionsForOrder($order);
        foreach ($subscription_ids as $sub_id) {
            TwoWaySyncGuard::markInitiated('refund', $sub_id);
        }

        // PayPal Subscriptions charges are v1 "sale" transactions. Refund via
        // the v1 sale endpoint whose body uses amount.total / amount.currency.
        $params = [];

        if (null !== $amount) {
            $params['amount'] = [
                'total'    => $this->formatAmount($amount, $order->get_currency()),
                'currency' => $order->get_currency(),
            ];
        }

        if (! empty($reason)) {
            $params['description'] = substr($reason, 0, 255);
        }

        // The idempotency key must identify this refund *attempt*, not the shape
        // of the request. Two identical partial refunds against one sale are a
        // legitimate thing to do; a key derived from the body would make PayPal
        // dedupe the second into the first and hand back the first one's success
        // response, leaving two refunds recorded where one happened.
        $request_id = $this->buildRefundRequestId($order);

        if ('' === $request_id) {
            foreach ($subscription_ids as $sub_id) {
                TwoWaySyncGuard::clear('refund', $sub_id);
            }

            return new \WP_Error(
                'refund_attempt_unidentified',
                __('This refund could not be given a unique reference, so it was not sent to PayPal. Please retry from the order screen.', 'arraysubs')
            );
        }

        $result = $this->getApi()->refundSale($sale_id, $params, $request_id);

        if (is_wp_error($result)) {
            foreach ($subscription_ids as $sub_id) {
                TwoWaySyncGuard::clear('refund', $sub_id);
            }
            return $result;
        }

        $this->log('info', sprintf(
            'PayPal refund %s created for order %d (sale: %s, amount: %s)',
            $result['id'] ?? 'unknown',
            $order_id,
            $sale_id,
            null !== $amount ? (string) $amount : 'full'
        ));

        return true;
    }

    /**
     * Remember which WooCommerce refund is being processed.
     *
     * WooCommerce creates the refund object and then calls `process_refund()`
     * without passing it, so the id is captured here on the way past. It becomes
     * the PayPal idempotency key: unique per refund, stable across a retry of
     * that same refund.
     *
     * @param mixed $refund Refund being created.
     * @param array $args   wc_create_refund() arguments.
     * @return void
     */
    public function captureRefundContext($refund, array $args): void
    {
        if (empty($args['refund_payment']) || empty($args['order_id'])) {
            return;
        }

        $order = wc_get_order(absint($args['order_id']));

        if (! $order instanceof \WC_Order || $this->id !== (string) $order->get_payment_method()) {
            return;
        }

        $refund_id = 0;

        if (is_object($refund) && method_exists($refund, 'get_id')) {
            $refund_id = (int) $refund->get_id();
        }

        if ($refund_id <= 0) {
            return;
        }

        $this->pending_refund_id = $refund_id;
    }

    /**
     * Build the per-attempt PayPal idempotency key for a refund.
     *
     * Prefers the WooCommerce refund id captured on the way in. Falls back to
     * the newest refund recorded on the order, which is the one WooCommerce is
     * processing when this runs.
     *
     * @param \WC_Order $order Order being refunded.
     * @return string Empty when no refund can be identified.
     */
    private function buildRefundRequestId(\WC_Order $order): string
    {
        $refund_id = $this->pending_refund_id;
        $this->pending_refund_id = 0;

        if ($refund_id <= 0) {
            foreach ($order->get_refunds() as $refund) {
                $candidate = (int) $refund->get_id();

                if ($candidate > $refund_id) {
                    $refund_id = $candidate;
                }
            }
        }

        if ($refund_id <= 0) {
            return '';
        }

        return sprintf('arraysubs-refund-%1$d-%2$d', $order->get_id(), $refund_id);
    }
}
