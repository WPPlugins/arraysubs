<?php

/**
 * Payment Hooks Renewals Trait
 *
 * Split from Hooks.php — verbatim method moves only, no logic changes.
 *
 * @package ArraySubs\Features\AutomaticPayments\Services\Traits
 */

namespace ArraySubs\Features\AutomaticPayments\Services\Traits;

defined('ABSPATH') || exit;

use ArraySubs\Features\AutomaticPayments\Gateways\Mollie\MollieDelegate;
use ArraySubs\Features\AutomaticPayments\Gateways\Stripe\StripeDelegate;
use ArraySubs\Features\AutomaticPayments\Services\GatewayResolver;
use ArraySubs\Features\AutomaticPayments\Services\PaymentLoggingService;
use ArraySubs\Features\AutomaticPayments\Services\ProviderPaymentCompletion;

trait PaymentHooksRenewalsTrait
{
    /**
     * Authorize an admin-sync charge against its exact renewal order.
     *
     * @param string    $gateway_slug    Canonical gateway slug.
     * @param int       $subscription_id Subscription ID.
     * @param \WC_Order $order           Candidate renewal order.
     * @param array     $charge          Provider-authenticated charge row.
     * @return array
     */
    private function completeSyncedRenewalCharge(
        string $gateway_slug,
        int $subscription_id,
        \WC_Order $order,
        array $charge
    ): array {
        $amount  = (string) ($charge['amount'] ?? '');
        $aliases = [$gateway_slug];

        if ('stripe' === $gateway_slug) {
            $amount = (string) StripeDelegate::fromSmallestUnit(
                (int) ($charge['amount'] ?? 0),
                (string) ($charge['currency'] ?? '')
            );
            $stripe  = GatewayResolver::resolveBySlug('stripe');
            $aliases = $stripe instanceof StripeDelegate ? $stripe->completionGatewayIds() : ['stripe'];
        } elseif ('mollie' === $gateway_slug) {
            $mollie  = GatewayResolver::resolveBySlug('mollie');
            $aliases = $mollie instanceof MollieDelegate
                ? array_merge(['mollie'], $mollie->getGatewayAliases())
                : ['mollie'];
        } else {
            return ['success' => false, 'completed' => false, 'error_code' => 'unsupported_sync_gateway'];
        }

        return ProviderPaymentCompletion::complete(
            $subscription_id,
            $order,
            [
                'transaction_id'               => (string) ($charge['transaction_id'] ?? ''),
                'order_id'                     => (int) ($charge['order_id'] ?? 0),
                'subscription_id'              => (int) ($charge['subscription_id'] ?? 0),
                'allowed_order_gateways'       => $aliases,
                'allowed_subscription_gateways'=> $aliases,
                'site_url'                     => (string) ($charge['site_url'] ?? ''),
                'amount'                       => $amount,
                'currency'                     => (string) ($charge['currency'] ?? ''),
                'remote_customer_id'           => (string) ($charge['remote_customer_id'] ?? ''),
            ]
        );
    }

    /**
     * Delegate the pre-retry charge verification to the resolved gateway. If
     * any earlier filter already determined the customer was charged (e.g.
     * test fixtures), short-circuit.
     *
     * @param array     $verification    Current verification result.
     * @param int       $subscription_id Subscription ID.
     * @param \WC_Order $order           Renewal order.
     * @return array
     */
    public function filterPreRetryChargeVerification(array $verification, int $subscription_id, $order): array
    {
        if (! empty($verification['charged'])) {
            return $verification;
        }

        if (! $order instanceof \WC_Order) {
            return $verification;
        }

        $gateway = GatewayResolver::resolveForSubscription($subscription_id);
        if (! $gateway) {
            return $verification;
        }

        $result = $gateway->verifyRecentChargeForOrder($subscription_id, $order);

        if (!empty($result['charged']) && empty($result['completed'])) {
            $result = array_merge(
                $result,
                $this->completeVerifiedRenewalCharge(
                    $gateway->getGatewaySlug(),
                    $subscription_id,
                    $order,
                    $result
                )
            );
        }

        // Always merge so callers see the gateway's diagnostic message even
        // when no charge was found.
        return array_merge($verification, $result);
    }

    /**
     * Complete a renewal from gateway-authenticated verification evidence.
     *
     * @param string    $gateway_slug    Canonical gateway slug.
     * @param int       $subscription_id Subscription ID.
     * @param \WC_Order $order           Exact renewal order.
     * @param array     $verification    Gateway verification result.
     * @return array{success: bool, completed: bool, transaction_id: string, error_code: string}
     */
    private function completeVerifiedRenewalCharge(
        string $gateway_slug,
        int $subscription_id,
        \WC_Order $order,
        array $verification
    ): array {
        $raw = is_array($verification['raw'] ?? null) ? $verification['raw'] : [];

        if ('stripe' === $gateway_slug) {
            $metadata = is_array($raw['metadata'] ?? null) ? $raw['metadata'] : [];
            $amount   = StripeDelegate::fromSmallestUnit(
                (int) ($raw['amount_received'] ?? $raw['amount'] ?? 0),
                (string) ($raw['currency'] ?? '')
            );
            $stripe   = GatewayResolver::resolveBySlug('stripe');
            $aliases  = $stripe instanceof StripeDelegate ? $stripe->completionGatewayIds() : ['stripe'];

            return ProviderPaymentCompletion::complete(
                $subscription_id,
                $order,
                [
                    'transaction_id'               => (string) ($verification['transaction_id'] ?? ''),
                    // The renewal's own PaymentIntent: lets a debit the official
                    // plugin put on hold while it settled be completed too.
                    'intent_id'                    => (string) ($raw['id'] ?? ''),
                    'order_id'                     => (int) ($metadata['order_id'] ?? 0),
                    'subscription_id'              => (int) ($metadata['subscription_id'] ?? 0),
                    'allowed_order_gateways'       => $aliases,
                    'allowed_subscription_gateways'=> $aliases,
                    'site_url'                     => (string) ($metadata['site_url'] ?? ''),
                    'amount'                       => $amount,
                    'currency'                     => (string) ($raw['currency'] ?? ''),
                    'remote_customer_id'           => (string) ($raw['customer'] ?? ''),
                ]
            );
        }

        if ('mollie' === $gateway_slug) {
            $mollie = GatewayResolver::resolveBySlug('mollie');
            $aliases = $mollie instanceof MollieDelegate
                ? array_merge(['mollie'], $mollie->getGatewayAliases())
                : ['mollie'];

            return ProviderPaymentCompletion::complete(
                $subscription_id,
                $order,
                [
                    'transaction_id'               => (string) ($verification['transaction_id'] ?? ''),
                    'order_id'                     => (int) ($raw['order_id'] ?? 0),
                    'subscription_id'              => (int) ($raw['subscription_id'] ?? 0),
                    'allowed_order_gateways'       => $aliases,
                    'allowed_subscription_gateways'=> $aliases,
                    'site_url'                     => (string) ($raw['site_url'] ?? ''),
                    'amount'                       => (string) ($raw['amount'] ?? ''),
                    'currency'                     => (string) ($raw['currency'] ?? ''),
                    'remote_customer_id'           => (string) ($raw['customer_id'] ?? ''),
                ]
            );
        }

        return [
            'success'        => false,
            'completed'      => false,
            'transaction_id' => '',
            'error_code'     => 'unsupported_gateway_verification',
        ];
    }

    /**
     * Tell core when a renewal charge is still legitimately settling.
     *
     * A SEPA Direct Debit renewal is accepted by Mollie immediately but can
     * take days to clear. During that window the renewal order is unpaid, and
     * to the free plugin's grace-period sweeps it is indistinguishable from a
     * declined card: it would put the subscription on hold after three days
     * and cancel it after ten, while the customer's bank was still moving the
     * money. The debit then lands against a cancelled subscription.
     *
     * The delegate marks every in-flight charge with `_arraysubs_pending_deadline`
     * — the same meta the reconciliation sweeper keys on. While that deadline
     * is in the future the charge has not yet failed, so dunning waits. Once
     * it passes, this returns false and the normal grace clock resumes, so a
     * settlement that never arrives is still dunned rather than stuck forever.
     *
     * A payment the customer made on the Pay page carries no such deadline:
     * the gateway delegate records its charge and settlement window in
     * `_arraysubs_settlement_txn` / `_arraysubs_settlement_until` instead,
     * and dunning waits for that window the same way.
     *
     * A renewal whose own Mollie payment was taken while the order was not
     * marked paid with it waits too, with no time limit: Mollie has the money
     * until the merchant marks the order paid or cancels it, or the payment's
     * money goes back in full, refunded or charged back
     * ({@see MollieDelegate::takenRenewalPayment()}).
     *
     * @param bool           $awaiting        Current decision.
     * @param int            $subscription_id Subscription ID.
     * @param \WC_Order|null $order           Renewal order, when the caller knows it.
     * @return bool
     */
    public function filterAwaitingGatewaySettlement(bool $awaiting, int $subscription_id, $order = null): bool
    {
        if ($awaiting) {
            return true;
        }

        if ($order instanceof \WC_Order) {
            return $this->orderIsAwaitingSettlement($order);
        }

        if ($subscription_id <= 0) {
            return false;
        }

        // No specific order given (the grace sweeps work subscription-first):
        // look for any unpaid renewal order of this subscription that is still
        // inside its settlement window.
        $orders = wc_get_orders([
            'limit'      => 5,
            'status'     => ['pending', 'on-hold', 'failed'],
            'orderby'    => 'date',
            'order'      => 'DESC',
            'meta_query' => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
                'relation' => 'AND',
                [
                    'key'   => '_is_renewal_order',
                    'value' => 'yes',
                ],
                [
                    'key'   => '_subscription_id',
                    'value' => $subscription_id,
                ],
                [
                    'relation' => 'OR',
                    [
                        'key'     => '_arraysubs_pending_deadline',
                        'compare' => 'EXISTS',
                    ],
                    [
                        'key'     => '_arraysubs_settlement_until',
                        'compare' => 'EXISTS',
                    ],
                    [
                        'key'     => MollieDelegate::PAID_AFTER_ORDER_META,
                        'compare' => 'EXISTS',
                    ],
                    [
                        'key'     => StripeDelegate::PAID_AFTER_ORDER_META,
                        'compare' => 'EXISTS',
                    ],
                ],
            ],
        ]);

        if (empty($orders) || ! is_array($orders)) {
            return false;
        }

        foreach ($orders as $candidate) {
            if ($candidate instanceof \WC_Order && $this->orderIsAwaitingSettlement($candidate)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether one order still sits inside its gateway settlement window.
     *
     * @param \WC_Order $order Order to test.
     * @return bool
     */
    private function orderIsAwaitingSettlement(\WC_Order $order): bool
    {
        if ($order->is_paid() || $order->has_status(['cancelled', 'refunded'])) {
            return false;
        }

        // Mollie took the renewal's own payment, but the order was not marked
        // paid with it because its payment details changed meanwhile. The
        // renewal is not unpaid until the merchant decides: dunning waits
        // until the order is marked paid or cancelled, or the payment's money
        // goes back in full (refunded or charged back).
        if ('' !== MollieDelegate::takenRenewalPayment($order)) {
            return true;
        }

        // The same for a Stripe payment taken for the renewal.
        if ('' !== StripeDelegate::takenRenewalPayment($order)) {
            return true;
        }

        // A payment the gateway took but has not settled yet, such as a bank
        // debit the customer made on the Pay page or a card payment held for
        // review: the order is on hold (or pending) with that payment's charge
        // until the gateway confirms or fails it. Once it was paid, a later
        // hold is no longer settlement.
        $settling_txn = (string) $order->get_meta('_arraysubs_settlement_txn', true);
        if (
            '' !== $settling_txn
            && null === $order->get_date_paid('edit')
            && (int) $order->get_meta('_arraysubs_settlement_until', true) > time()
            && $order->has_status(['on-hold', 'pending'])
            && hash_equals($settling_txn, (string) $order->get_transaction_id())
        ) {
            return true;
        }

        $deadline = (string) $order->get_meta('_arraysubs_pending_deadline', true);

        if ('' === $deadline) {
            return false;
        }

        $deadline_ts = strtotime($deadline . ' UTC');

        if (false === $deadline_ts) {
            return false;
        }

        // A Stripe renewal still processing at its deadline (a SEPA debit
        // past the usual window) is given one more day by the 6-hourly
        // reconcile sweep. Dunning tolerates that sweep's lag, as the Pay
        // page guard already does, so the debit is not read as unpaid in
        // the hours between the deadline and the extension.
        $settling_intent = (string) $order->get_meta(StripeDelegate::SETTLING_INTENT_META, true);
        $reconcile_grace = '' !== $settling_intent
            && hash_equals($settling_intent, (string) $order->get_meta('_stripe_intent_id', true))
            ? DAY_IN_SECONDS
            : 0;

        return $deadline_ts + $reconcile_grace > time();
    }

    /**
     * Handle automatic renewal payment.
     *
     * Core calls this filter when auto payment is detected. Returning a
     * structured result lets core decide whether the order is paid, pending
     * customer action, or failed.
     *
     * @param array     $result          Existing filter result.
     * @param int       $subscription_id The subscription post ID.
     * @param \WC_Order $order           The renewal order.
     * @return array Payment result.
     */
    public function processAutomaticRenewalPayment(array $result, int $subscription_id, $order): array
    {
        if (! $order instanceof \WC_Order) {
            PaymentLoggingService::logPayment(
                'unknown',
                $subscription_id,
                'Automatic renewal failed: invalid order object',
                'error'
            );

            return $this->failedAutomaticRenewalResult(__('Invalid renewal order.', 'arraysubs'), $order, 'invalid_order');
        }

        $gateway = GatewayResolver::resolveForSubscription($subscription_id);

        if (! $gateway) {
            PaymentLoggingService::logPayment(
                'unknown',
                $subscription_id,
                'Automatic renewal failed: no gateway found for subscription',
                'error'
            );

            return $this->failedAutomaticRenewalResult(__('Payment gateway is not available or configured.', 'arraysubs'), $order, 'gateway_unavailable');
        }

        try {
            $payment_result = $gateway->processRenewalPayment($subscription_id, $order);
        } catch (\Throwable $e) {
            PaymentLoggingService::logPaymentFailure(
                $gateway->getGatewaySlug(),
                $subscription_id,
                $order,
                'renewal_exception',
                $e->getMessage()
            );

            return $this->failedAutomaticRenewalResult($e->getMessage(), $order, 'exception');
        }

        if (! empty($payment_result['success'])) {
            return $this->successfulAutomaticRenewalResult($payment_result, $order);
        }

        $error_message = $payment_result['message'] ?? __('Unknown payment error', 'arraysubs');

        PaymentLoggingService::logPaymentFailure(
            $gateway->getGatewaySlug(),
            $subscription_id,
            $order,
            $payment_result['error_code'] ?? 'renewal_failed',
            $error_message
        );

        return $this->failedAutomaticRenewalResult(
            $error_message,
            $order,
            $payment_result['error_code'] ?? 'payment_failed',
            $payment_result
        );
    }

    /**
     * Handle automatic renewal action calls from manual invocations.
     *
     * @param int       $subscription_id Subscription ID.
     * @param \WC_Order $order           Renewal order.
     * @return void
     */
    public function handleAutomaticRenewal(int $subscription_id, $order): void
    {
        $this->processAutomaticRenewalPayment([], $subscription_id, $order);
    }

    /**
     * Normalize a successful automatic renewal result.
     *
     * @param array     $payment_result Gateway result.
     * @param \WC_Order $order          Renewal order.
     * @return array Normalized result.
     */
    private function successfulAutomaticRenewalResult(array $payment_result, $order): array
    {
        $order_id = $order instanceof \WC_Order ? $order->get_id() : 0;
        $fresh_order = $this->reloadRenewalOrder($order);
        $status = $fresh_order instanceof \WC_Order && $fresh_order->is_paid()
            ? 'paid'
            : 'pending';

        // The gateway accepted the request, but until the order is actually
        // paid we cannot claim the money was captured. Distinguish the two
        // states so any UI surfacing this message does not flash "Success"
        // before a webhook / off-session confirmation has landed.
        $message = 'paid' === $status
            ? __('Renewal payment captured.', 'arraysubs')
            : __('Renewal charge submitted to gateway; awaiting confirmation.', 'arraysubs');

        return array_merge([
            'success'                 => true,
            'status'                  => $status,
            'message'                 => $message,
            'order_id'                => $order_id,
            'requires_manual_payment' => false,
            'payment_mode'            => 'automatic',
        ], $payment_result, [
            'success'                 => true,
            'status'                  => $status,
            'message'                 => $message,
            'order_id'                => $order_id,
            'requires_manual_payment' => false,
            'payment_mode'            => 'automatic',
        ]);
    }

    /**
     * Reload the renewal order completed by a gateway callback.
     *
     * Provider completion intentionally verifies and pays a separately loaded
     * order object. Reusing the caller's older object here can therefore turn a
     * persisted payment back into a pending result.
     *
     * @param mixed $order Renewal order supplied to the gateway.
     * @return \WC_Order|null Fresh order or null when it cannot be loaded.
     */
    private function reloadRenewalOrder($order): ?\WC_Order
    {
        if (!$order instanceof \WC_Order || $order->get_id() <= 0) {
            return null;
        }

        $fresh_order = wc_get_order($order->get_id());
        if (!$fresh_order instanceof \WC_Order) {
            return null;
        }

        try {
            $fresh_order->get_data_store()->read($fresh_order);
            $fresh_order->read_meta_data(true);
        } catch (\Throwable) {
            return null;
        }

        return $fresh_order;
    }

    /**
     * Normalize a failed automatic renewal result.
     *
     * @param string    $message        Failure message.
     * @param \WC_Order $order          Renewal order.
     * @param string    $error_code     Error code.
     * @param array     $payment_result Raw gateway result.
     * @return array Normalized result.
     */
    private function failedAutomaticRenewalResult(string $message, $order, string $error_code = 'payment_failed', array $payment_result = []): array
    {
        $status = ! empty($payment_result['requires_action']) ? 'requires_action' : 'failed';

        return array_merge([
            'success'                 => false,
            'status'                  => $status,
            'error_code'              => $error_code,
            'message'                 => $message,
            'order_id'                => $order instanceof \WC_Order ? $order->get_id() : 0,
            'requires_action'         => ! empty($payment_result['requires_action']),
            'requires_manual_payment' => false,
            'payment_mode'            => 'automatic',
        ], $payment_result, ['status' => $status, 'message' => $message]);
    }
}
