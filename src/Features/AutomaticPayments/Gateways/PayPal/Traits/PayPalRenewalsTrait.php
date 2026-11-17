<?php

/**
 * Pay Pal Renewals Trait
 *
 * Split from PayPalGateway.php — verbatim method moves only, no logic changes.
 *
 * @package ArraySubs\Features\AutomaticPayments\Gateways\PayPal\Traits
 */

namespace ArraySubs\Features\AutomaticPayments\Gateways\PayPal\Traits;

defined('ABSPATH') || exit;

use ArraySubs\Supports\GatewayMetaStore;

trait PayPalRenewalsTrait
{
    /**
     * Process an automatic renewal payment.
     *
     * PayPal manages billing via its Subscriptions API. We do not initiate
     * charges — PayPal fires PAYMENT.SALE.COMPLETED webhooks. This method
     * acknowledges the pending state and waits for the webhook.
     *
     * @param int       $subscription_id The subscription post ID.
     * @param \WC_Order $order           The renewal order.
     * @return array{success: bool, transaction_id: string, message: string, raw: array}
     */
    public function processRenewalPayment(int $subscription_id, \WC_Order $order): array
    {
        $paypal_sub_id = get_post_meta($subscription_id, self::META_PAYPAL_SUBSCRIPTION_ID, true);

        if (empty($paypal_sub_id)) {
            return [
                'success'        => false,
                'transaction_id' => '',
                'message'        => 'No PayPal subscription ID found — cannot process renewal.',
                'raw'            => [],
            ];
        }

        $this->addSubscriptionPrivateNote($subscription_id, sprintf(
            /* translators: %s: PayPal subscription ID */
            __('Awaiting PayPal automatic renewal payment for subscription %s.', 'arraysubs'),
            $paypal_sub_id
        ));

        // PayPal is the one gateway that cannot be retried, polled, or asked to
        // charge: the webhook is the only channel by which this renewal is ever
        // recognised. So the order is enrolled in the reconciliation sweep,
        // which selects solely on this meta key. Without it a single dropped
        // webhook loses a paid renewal permanently.
        $this->markPayPalRenewalPendingReconciliation($order);

        return [
            'success'        => true,
            'transaction_id' => '',
            'message'        => 'PayPal manages billing. Awaiting PAYMENT.SALE.COMPLETED webhook.',
            'raw'            => ['paypal_subscription_id' => $paypal_sub_id],
        ];
    }

    /**
     * Enrol a PayPal renewal order in the reconciliation sweep.
     *
     * The order deliberately keeps its unpaid status: core's duplicate-invoice
     * guard only recognises pending renewal orders, so any other status here
     * would let a second invoice be generated for the same cycle. While this
     * window runs and PayPal still bills the subscription, the Pay page takes
     * no second payment for the order (RenewalPaySettlementGuard).
     *
     * @param \WC_Order $order Renewal order.
     * @return void
     */
    private function markPayPalRenewalPendingReconciliation(\WC_Order $order): void
    {
        if ('' !== (string) $order->get_meta('_arraysubs_pending_deadline', true)) {
            return;
        }

        /**
         * Filter how long a PayPal renewal may stay unconfirmed.
         *
         * PayPal retries a failed cycle on its own dunning schedule before
         * suspending the subscription, so the window has to outlast that rather
         * than expire mid-recovery.
         *
         * @param int $days Days before the pending renewal is treated as dead.
         */
        $days = (int) apply_filters('arraysubs_paypal_pending_renewal_days', 5);
        $days = max(1, min(30, $days));

        $order->update_meta_data(
            '_arraysubs_pending_deadline',
            gmdate('Y-m-d H:i:s', time() + ($days * DAY_IN_SECONDS))
        );
        $order->save();
    }

    /**
     * Check whether PayPal already took the charge behind a renewal order.
     *
     * Read-only. `conclusive` is false whenever the question could not be
     * answered, because an empty transaction list from a failed call must never
     * be read as "the customer was not charged".
     *
     * @param int       $subscription_id Subscription post ID.
     * @param \WC_Order $order           Renewal order.
     * @param array     $context         Lookup context (`window` in seconds).
     * @return array{found: bool, charged: bool, conclusive: bool, completed: bool, transaction_id: string, message: string, raw: array}
     */
    public function verifyRecentChargeForOrder(int $subscription_id, \WC_Order $order, array $context = []): array
    {
        $inconclusive = [
            'found'          => false,
            'charged'        => false,
            'conclusive'     => false,
            'completed'      => false,
            'transaction_id' => '',
            'message'        => '',
            'raw'            => [],
        ];

        $paypal_sub_id = (string) get_post_meta($subscription_id, self::META_PAYPAL_SUBSCRIPTION_ID, true);

        if (1 !== preg_match('/^I-[A-Za-z0-9_-]+$/', $paypal_sub_id)) {
            $inconclusive['message'] = __('No PayPal subscription is recorded, so its charges cannot be checked.', 'arraysubs');

            return $inconclusive;
        }

        $window = max(HOUR_IN_SECONDS, (int) ($context['window'] ?? 7 * DAY_IN_SECONDS));

        $history = $this->getRemoteChargeHistory($subscription_id, [
            'start' => gmdate('Y-m-d\TH:i:s\Z', time() - $window),
            'end'   => gmdate('Y-m-d\TH:i:s\Z', time() + HOUR_IN_SECONDS),
        ]);

        if (empty($history['conclusive'])) {
            $inconclusive['message'] = (string) ($history['message'] ?? '');

            return $inconclusive;
        }

        $expected = wc_format_decimal((string) $order->get_total(), wc_get_price_decimals());
        $currency = strtoupper((string) $order->get_currency());

        foreach ((array) $history['charges'] as $charge) {
            if (! is_array($charge) || 'completed' !== (string) ($charge['status'] ?? '')) {
                continue;
            }

            // The amount has to match exactly, and in the same currency: a
            // different amount is a different cycle, not this order's charge.
            if (
                ! hash_equals($currency, strtoupper((string) ($charge['currency'] ?? '')))
                || ! hash_equals(
                    $expected,
                    wc_format_decimal((string) ($charge['amount'] ?? ''), wc_get_price_decimals())
                )
            ) {
                continue;
            }

            // A charge already recorded against another order is not this one.
            if ($this->payPalTransactionIsClaimedElsewhere((string) $charge['transaction_id'], $order)) {
                continue;
            }

            return [
                'found'          => true,
                'charged'        => true,
                'conclusive'     => true,
                'completed'      => false,
                'transaction_id' => (string) $charge['transaction_id'],
                'message'        => __('PayPal has already taken this renewal payment.', 'arraysubs'),
                'raw'            => $charge,
            ];
        }

        return [
            'found'          => false,
            'charged'        => false,
            // The window was read successfully and holds no matching charge, so
            // this *is* an answer: nothing was taken.
            'conclusive'     => true,
            'completed'      => false,
            'transaction_id' => '',
            'message'        => __('PayPal has not taken this renewal payment.', 'arraysubs'),
            'raw'            => [],
        ];
    }

    /**
     * List PayPal's settled charges for a subscription within a window.
     *
     * @param int   $subscription_id Subscription post ID.
     * @param array $window          `start` and `end` as ISO-8601 strings.
     * @return array{success: bool, conclusive: bool, charges: array, message: string, raw: array}
     */
    public function getRemoteChargeHistory(int $subscription_id, array $window = []): array
    {
        $paypal_sub_id = (string) get_post_meta($subscription_id, self::META_PAYPAL_SUBSCRIPTION_ID, true);

        if (1 !== preg_match('/^I-[A-Za-z0-9_-]+$/', $paypal_sub_id)) {
            return [
                'success'    => false,
                'conclusive' => false,
                'charges'    => [],
                'message'    => __('No PayPal subscription is recorded for this subscription.', 'arraysubs'),
                'raw'        => [],
            ];
        }

        $start = (string) ($window['start'] ?? gmdate('Y-m-d\TH:i:s\Z', time() - (30 * DAY_IN_SECONDS)));
        $end   = (string) ($window['end'] ?? gmdate('Y-m-d\TH:i:s\Z', time() + HOUR_IN_SECONDS));

        $response = $this->getApi()->getSubscriptionTransactions($paypal_sub_id, $start, $end);

        if (is_wp_error($response)) {
            return [
                'success'    => false,
                'conclusive' => false,
                'charges'    => [],
                'message'    => $response->get_error_message(),
                'raw'        => [],
            ];
        }

        $transactions = is_array($response['transactions'] ?? null) ? $response['transactions'] : null;

        // A response without a transactions array is not an empty history; it is
        // a response we do not understand.
        if (null === $transactions) {
            return [
                'success'    => false,
                'conclusive' => false,
                'charges'    => [],
                'message'    => __('PayPal returned an unrecognised transaction list.', 'arraysubs'),
                'raw'        => [],
            ];
        }

        $charges = [];

        foreach ($transactions as $transaction) {
            if (! is_array($transaction)) {
                continue;
            }

            $transaction_id = (string) ($transaction['id'] ?? '');

            if ('' === $transaction_id) {
                continue;
            }

            $charges[] = [
                'transaction_id' => $transaction_id,
                'status'         => 'COMPLETED' === strtoupper((string) ($transaction['status'] ?? ''))
                    ? 'completed'
                    : strtolower((string) ($transaction['status'] ?? '')),
                'amount'         => (string) ($transaction['amount_with_breakdown']['gross_amount']['value'] ?? ''),
                'currency'       => strtoupper(
                    (string) ($transaction['amount_with_breakdown']['gross_amount']['currency_code'] ?? '')
                ),
                'created_at'     => (string) ($transaction['time'] ?? ''),
                'raw'            => $transaction,
            ];
        }

        return [
            'success'    => true,
            'conclusive' => true,
            'charges'    => $charges,
            'message'    => '',
            'raw'        => $response,
        ];
    }

    /**
     * Whether a PayPal transaction is already recorded against another order.
     *
     * @param string    $transaction_id PayPal sale/transaction ID.
     * @param \WC_Order $order          Order being reconciled.
     * @return bool
     */
    private function payPalTransactionIsClaimedElsewhere(string $transaction_id, \WC_Order $order): bool
    {
        if ('' === $transaction_id) {
            return true;
        }

        $existing = $this->findOrderByGatewayTransactionId($transaction_id);

        return $existing instanceof \WC_Order && $existing->get_id() !== $order->get_id();
    }

    /**
     * Set up payment method for free trial.
     *
     * Not used for PayPal: trials are encoded as a TRIAL billing cycle on the
     * PayPal Billing Plan at checkout (see getOrCreatePayPalPlan), so there is
     * no separate off-session $0 authorization step. The subscription becomes
     * active without an upfront charge and PayPal begins billing when the trial
     * ends. Returns a no-op success so callers do not treat the absence of a
     * dedicated setup step as a failure.
     *
     * @param \WC_Order $order           The order.
     * @param int       $subscription_id The subscription ID.
     * @param array     $trial_data      Trial configuration.
     * @return array{success: bool, remote_customer_id: string, remote_payment_method_id: string, message: string, raw: array}
     */
    public function setupTrialPaymentMethod(\WC_Order $order, int $subscription_id, array $trial_data): array
    {
        return [
            'success'                   => true,
            'remote_customer_id'        => '',
            'remote_payment_method_id'  => '',
            'message'                   => 'PayPal trials are handled by the Billing Plan trial cycle; no separate setup required.',
            'raw'                       => [],
        ];
    }

    /**
     * Capture payment context after successful PayPal approval.
     *
     * @param \WC_Order $order           The paid order.
     * @param int       $subscription_id The subscription ID.
     * @return array{success: bool, gateway_slug: string, remote_customer_id: string, remote_payment_method_id: string, remote_transaction_id: string, brand: string, last4: string, payment_method_type: string, message: string, raw: array}
     */
    public function capturePaymentContext(\WC_Order $order, int $subscription_id): array
    {
        if (GatewayMetaStore::isDetached($subscription_id)) {
            return $this->buildDetachedCaptureResult();
        }

        $paypal_sub_id = get_post_meta($subscription_id, self::META_PAYPAL_SUBSCRIPTION_ID, true);

        if (empty($paypal_sub_id)) {
            return $this->buildCaptureFailure('No PayPal subscription ID found on subscription.');
        }

        // Retrieve the PayPal subscription to get subscriber details
        $paypal_sub = $this->getApi()->getSubscription($paypal_sub_id);

        if (is_wp_error($paypal_sub)) {
            return $this->buildCaptureFailure('Failed to retrieve PayPal subscription: ' . $paypal_sub->get_error_message());
        }

        $subscriber   = $paypal_sub['subscriber'] ?? [];
        $email        = $subscriber['email_address'] ?? '';
        $payer_id     = $subscriber['payer_id'] ?? '';
        $customer_id  = ! empty($payer_id) ? $payer_id : $email;
        $status       = $paypal_sub['status'] ?? '';

        // Extract payment source info
        $payment_source = $subscriber['payment_source'] ?? [];
        $card_info      = $payment_source['card'] ?? [];
        $brand          = $card_info['brand'] ?? '';
        $last4          = $card_info['last_digits'] ?? '';
        $pm_type        = ! empty($card_info) ? 'card' : 'paypal';

        if (empty($brand) && 'paypal' === $pm_type) {
            $brand = 'PayPal';
        }

        // PayPal reports a card-funded subscription's expiry as `YYYY-MM`. It is
        // absent for a wallet-funded subscription, where the funding source
        // belongs to the customer's PayPal account and PayPal chases them itself
        // — so absence here means "no warning to give", not "warning failed".
        $expiry = $this->parsePayPalCardExpiry((string) ($card_info['expiry'] ?? ''));

        $transaction_id = (string) (
            $order->get_meta('_last_gateway_transaction_id', true)
            ?: $order->get_transaction_id()
        );
        $gateway_meta = [
            '_payment_gateway'           => $this->id,
            '_gateway_customer_id'       => $customer_id,
            '_gateway_payment_method_id' => $paypal_sub_id,
            '_gateway_status'            => 'ACTIVE' === $status ? 'active' : 'inactive',
            '_payment_method_brand'      => $brand,
            '_payment_method_last4'      => $last4,
            '_payment_method_type'       => $pm_type,
        ];

        if ('' !== $expiry['month'] && '' !== $expiry['year']) {
            $gateway_meta['_payment_method_expiry_month'] = $expiry['month'];
            $gateway_meta['_payment_method_expiry_year']  = $expiry['year'];
        }

        if ('' !== $transaction_id) {
            $gateway_meta['_last_gateway_transaction_id'] = $transaction_id;
        }

        // Store gateway meta.
        if (! $this->persistCanonicalGatewayMeta($subscription_id, $gateway_meta)) {
            return $this->buildCaptureFailure('PayPal payment context could not be persisted.');
        }

        return [
            'success'                   => true,
            'gateway_slug'              => $this->id,
            'remote_customer_id'        => $customer_id,
            'remote_payment_method_id'  => $paypal_sub_id,
            'remote_transaction_id'     => $transaction_id,
            'brand'                     => $brand,
            'last4'                     => $last4,
            'payment_method_type'       => $pm_type,
            'message'                   => 'PayPal payment context captured.',
            'raw'                       => $paypal_sub,
        ];
    }

    public function retryOfficialMetadataEvent(string $event_id, int $subscription_id, \WC_Order $order): array
    {
        return ['success' => false, 'message' => __('PayPal has no official event retry path.', 'arraysubs')];
    }
}
