<?php

/**
 * Mollie Reconciliation Trait
 *
 * Asks Mollie what happened to a renewal payment that no notification
 * settled: the pre-retry and reconcile-sweep verification, the admin sync,
 * and the sweep's answer for a payment Mollie failed, or took while the
 * order was not marked paid with it.
 *
 * @package ArraySubs\Features\AutomaticPayments\Gateways\Mollie\Traits
 */

namespace ArraySubs\Features\AutomaticPayments\Gateways\Mollie\Traits;

defined('ABSPATH') || exit;

use ArraySubs\Features\AutomaticPayments\Services\ChargeAttemptGuard;
use ArraySubs\Features\AutomaticPayments\Services\MandateRegistry;
use ArraySubs\Features\AutomaticPayments\Services\MollieApiClient;
use ArraySubs\Features\AutomaticPayments\Services\MollieMandateResolver;
use ArraySubs\Features\AutomaticPayments\Services\PaymentLoggingService;
use ArraySubs\Features\RecurringBilling\Services\RenewalProcessor;

/**
 * Mollie renewal reconciliation.
 */
trait MollieReconciliationTrait
{
    public function verifyRecentChargeForOrder(int $subscription_id, \WC_Order $order, array $context = []): array
    {
        // `conclusive` separates "Mollie says nothing was charged" from
        // "I could not ask Mollie". Only the first is safe to charge on.
        // `returned` marks a paid payment whose money Mollie gave back in
        // full (refunded or charged back): found, but not charged.
        $unknown = ['found' => false, 'charged' => false, 'returned' => false, 'conclusive' => false, 'transaction_id' => '', 'message' => '', 'raw' => []];
        $mode    = $this->resolveMode($subscription_id, $order);
        $client  = MollieApiClient::forMode($mode);

        if (! $client) {
            $unknown['message'] = 'No Mollie API key available';

            return $unknown;
        }

        $stored_payment_id = (string) ($order->get_meta('_mollie_payment_id', true) ?: $order->get_meta('_arraysubs_pending_transaction_id', true));

        // A closed attempt whose bookkeeping was interrupted still knows the
        // payment ID.
        if ('' === $stored_payment_id) {
            $stored_payment_id = ChargeAttemptGuard::attemptResult($order);
        }

        if ('' !== $stored_payment_id && 0 === strpos($stored_payment_id, 'tr_')) {
            $payment = $client->get('payments/' . rawurlencode($stored_payment_id));

            if (! is_wp_error($payment) && $this->webhookPaymentBelongsToOrder($order, $payment)) {
                $status   = (string) ($payment['status'] ?? '');
                $returned = $this->paymentMoneyReturned($payment);

                return [
                    'found'          => true,
                    'charged'        => in_array($status, $this->paid_statuses, true) && ! $returned,
                    'returned'       => $returned,
                    'conclusive'     => true,
                    'transaction_id' => (string) ($payment['id'] ?? $stored_payment_id),
                    'message'        => sprintf('Mollie payment %s status: %s%s', $stored_payment_id, $status, $returned ? ' (refunded or charged back in full)' : ''),
                    'raw'            => $this->summarizePayment($payment),
                ];
            }
        }

        // No stored ID: walk this customer's payments back past the attempt
        // timestamp. Customer-scoped, so store volume cannot push the payment
        // out of the window the way an account-wide scan could.
        $customer_id = (string) get_post_meta($subscription_id, '_gateway_customer_id', true);

        if ('' === $customer_id) {
            $unknown['message'] = 'No Mollie customer stored for this subscription';

            return $unknown;
        }

        $attempt_at = strtotime((string) $order->get_meta('_arraysubs_charge_attempt_at', true) . ' UTC') ?: (time() - 7 * DAY_IN_SECONDS);
        $from       = '';
        $expected   = MollieApiClient::formatAmount((float) $order->get_total(), $order->get_currency());

        for ($page = 0; $page < 5; $page++) {
            $query = ['limit' => 50];
            if ('' !== $from) {
                $query['from'] = $from;
            }

            $list = $client->get('customers/' . rawurlencode($customer_id) . '/payments', $query);

            if (is_wp_error($list)) {
                $unknown['message'] = $list->get_error_message();

                return $unknown;
            }

            $payments = $list['_embedded']['payments'] ?? [];
            if (! is_array($payments) || empty($payments)) {
                break;
            }

            $oldest_seen = time();

            foreach ($payments as $payment) {
                if (! is_array($payment)) {
                    continue;
                }

                $created = strtotime((string) ($payment['createdAt'] ?? '')) ?: 0;
                if ($created > 0) {
                    $oldest_seen = min($oldest_seen, $created);
                }

                $metadata = is_array($payment['metadata'] ?? null) ? $payment['metadata'] : [];

                if (
                    (string) ($metadata['order_id'] ?? '') !== (string) $order->get_id()
                    || (string) ($metadata['subscription_id'] ?? '') !== (string) $subscription_id
                    || !arraysubs_is_this_site_url((string) ($metadata['site_url'] ?? ''))
                ) {
                    continue;
                }

                // A metadata match with the wrong amount is another site or an
                // older attempt — never proof this renewal was paid.
                if (
                    (string) ($payment['amount']['value'] ?? '') !== $expected
                    || strtoupper((string) ($payment['amount']['currency'] ?? '')) !== strtoupper((string) $order->get_currency())
                    || !$this->webhookPaymentBelongsToOrder($order, $payment)
                ) {
                    continue;
                }

                $status   = (string) ($payment['status'] ?? '');
                $returned = $this->paymentMoneyReturned($payment);

                return [
                    'found'          => true,
                    'charged'        => in_array($status, $this->paid_statuses, true) && ! $returned,
                    'returned'       => $returned,
                    'conclusive'     => true,
                    'transaction_id' => (string) ($payment['id'] ?? ''),
                    'message'        => sprintf('Found Mollie payment for order #%d in status %s%s', $order->get_id(), $status, $returned ? ' (refunded or charged back in full)' : ''),
                    'raw'            => $this->summarizePayment($payment),
                ];
            }

            // Once the page reaches back past the attempt, the payment cannot
            // be further down the list.
            if ($oldest_seen < $attempt_at) {
                break;
            }

            $links = $list['_links']['next']['href'] ?? '';
            if (! is_string($links) || '' === $links || 1 !== preg_match('/[?&]from=([^&]+)/', $links, $matches)) {
                break;
            }

            $from = rawurldecode($matches[1]);
        }

        return [
            'found'          => false,
            'charged'        => false,
            'returned'       => false,
            'conclusive'     => true,
            'transaction_id' => '',
            'message'        => sprintf('No Mollie payment found for order #%d', $order->get_id()),
            'raw'            => [],
        ];
    }

    public function syncFromGateway(int $subscription_id): array
    {
        $mode   = $this->resolveMode($subscription_id, null);
        $client = MollieApiClient::forMode($mode);

        if (! $client) {
            return $this->buildSyncFailure(__('No Mollie API key is configured for this subscription\'s mode.', 'arraysubs'));
        }

        $customer_id = (string) get_post_meta($subscription_id, '_gateway_customer_id', true);
        if ('' === $customer_id) {
            return $this->buildSyncFailure(__('No Mollie customer is linked to this subscription.', 'arraysubs'));
        }

        $stored_mandate_id = (string) (MandateRegistry::getMandateForSubscription($subscription_id) ?? '');
        $prefer_method     = (string) get_post_meta($subscription_id, '_payment_method_type', true);
        $mandate           = MollieMandateResolver::resolve($client, $customer_id, $stored_mandate_id, $prefer_method);

        if ('error' === $mandate['status']) {
            return $this->buildSyncFailure($mandate['message']);
        }

        $payment_method = [];
        $gateway_status = 'errored';

        if ('valid' === $mandate['status']) {
            $gateway_status = 'active';
            $payment_method = MollieMandateResolver::describe($mandate['details'], $mandate['method']);

            if ($mandate['mandate_id'] !== $stored_mandate_id) {
                if (! $this->persistGatewayMetadata(
                    $subscription_id,
                    [
                        '_gateway_mandate_id'        => $mandate['mandate_id'],
                        '_gateway_payment_method_id' => $mandate['mandate_id'],
                    ]
                )) {
                    return $this->buildSyncFailure(__('Could not save the Mollie mandate locally.', 'arraysubs'));
                }
            }
        }

        return [
            'success'           => true,
            'message'           => __('Mollie state retrieved.', 'arraysubs'),
            // This one is earned, not invented: it reflects whether Mollie still
            // holds a valid mandate, which is exactly the question of whether a
            // renewal can be charged.
            'gateway_status'    => $gateway_status,
            // Mollie holds a mandate, not a schedule, so it has no billing date
            // to report and must not be read as clearing the local one.
            'next_payment_date' => '',
            'next_payment_date_authoritative' => false,
            'payment_method'    => $payment_method,
            'recent_charges'    => $this->collectRecentCharges($client, $subscription_id),
            'raw'               => [],
        ];
    }

    /**
     * Answer the reconcile sweep for a renewal order whose payment Mollie has
     * not confirmed, when Mollie can say more than "not paid".
     *
     * - Mollie took the renewal's own payment, but the order was not marked
     *   paid with it because its payment details changed while the payment
     *   settled. When the settlement window ends, the order is left for the
     *   merchant instead of being failed: a failure would tell the customer
     *   that a payment Mollie took had failed, and invite a second payment.
     * - The payment the order tracks failed, and Mollie's notification never
     *   arrived. It is recorded the way the webhook records it: failure note
     *   and emails, the retry schedule, and a fresh payment on the next try.
     * - Mollie cannot be asked when a failed renewal order's deadline has
     *   expired: the next passes ask again (recordUnreportedRenewalFailure()).
     *
     * Pending and paid payments, and other unreadable ones, are left to the
     * sweep.
     *
     * @param int                  $subscription_id Subscription ID.
     * @param \WC_Order            $order           Unpaid renewal order waiting for settlement.
     * @param array<string, mixed> $verification    Result of verifyRecentChargeForOrder().
     * @param bool                 $expired         Whether the order's deadline has passed.
     * @return bool True when handled here, false to let the sweep go on.
     */
    public function reconcileUnsettledRenewal(int $subscription_id, \WC_Order $order, array $verification, bool $expired): bool
    {
        $taken = self::takenRenewalPayment($order);

        if ('' !== $taken) {
            if (! $expired) {
                return false;
            }

            $this->leaveTakenRenewalForMerchant($subscription_id, $order, $taken);

            return true;
        }

        // A payment the renewal attempt created although no response said so
        // (the create response and the first check were both lost) is adopted
        // like a created one: an unsettled one keeps its own new deadline from
        // the next pass, and a failed one is recorded below.
        if ($this->adoptLostCreatePayment($subscription_id, $order, $verification)) {
            return true;
        }

        return $this->recordUnreportedRenewalFailure($subscription_id, $order, $verification, $expired);
    }

    /**
     * Record on the order a Mollie payment the open renewal attempt created
     * while its response was lost, so its webhooks, the Pay page guard and
     * later runs see it.
     *
     * @param int                  $subscription_id Subscription ID.
     * @param \WC_Order            $order           Unpaid renewal order.
     * @param array<string, mixed> $verification    Result of verifyRecentChargeForOrder().
     * @return bool Whether an unsettled payment was adopted (a failed one is
     *              recorded by the caller).
     */
    private function adoptLostCreatePayment(int $subscription_id, \WC_Order $order, array $verification): bool
    {
        $payment_id = (string) ($verification['transaction_id'] ?? '');
        $raw        = is_array($verification['raw'] ?? null) ? $verification['raw'] : [];

        if (
            empty($verification['found'])
            || empty($verification['conclusive'])
            || ! empty($verification['charged'])
            || ! empty($verification['returned'])
            || 0 !== strpos($payment_id, 'tr_')
            || '' !== (string) $order->get_meta('_mollie_payment_id', true)
            || hash_equals((string) $order->get_meta(RenewalProcessor::RECORDED_FAILURE_META, true), $payment_id)
            || ! ChargeAttemptGuard::requireReconcileBeforeRetry($order)
        ) {
            return false;
        }

        $this->storePaymentMeta($order, [
            'id'        => $payment_id,
            'mode'      => (string) ($raw['mode'] ?? ''),
            'mandateId' => (string) ($raw['mandate_id'] ?? ''),
        ]);
        ChargeAttemptGuard::closeAttempt($order, $payment_id);

        $this->noteAdoptedLostCreatePayment($subscription_id, $order, $payment_id);

        if (in_array((string) ($raw['status'] ?? ''), $this->failed_statuses, true)) {
            return false;
        }

        $this->markOrderPendingDeadline(
            $order,
            'directdebit' === (string) ($raw['method'] ?? '') ? self::SEPA_PENDING_DAYS : self::CARD_PENDING_DAYS
        );

        return true;
    }

    /**
     * The renewal's own Mollie payment that Mollie took while the order was
     * not marked paid with it, if any.
     *
     * handlePaymentSucceeded() records such a payment when it settles after
     * the order's payment details changed, such as another payment method
     * chosen for the order. Until the merchant marks the order paid or cancels
     * it, or the payment's money goes back in full (refunded or charged back),
     * the renewal is neither failed nor dunned, nor paid again by the customer.
     *
     * @param \WC_Order $order Renewal order.
     * @return string Mollie payment ID, or '' when there is none.
     */
    public static function takenRenewalPayment(\WC_Order $order): string
    {
        $taken = (string) $order->get_meta(self::PAID_AFTER_ORDER_META, true);

        if (
            '' === $taken
            || $order->is_paid()
            || null !== $order->get_date_paid('edit')
            || $order->has_status(['cancelled', 'refunded'])
            || ! hash_equals(ChargeAttemptGuard::attemptResult($order), $taken)
        ) {
            return '';
        }

        return $taken;
    }

    /**
     * Keep a renewal whose own payment Mollie took from being paid again.
     *
     * Hooked on `arraysubs_renewal_payment_is_settling`: while Mollie holds
     * the money ({@see self::takenRenewalPayment()}), the Pay page, the My
     * Account Pay and Cancel actions and the subscription's Pay button stay
     * closed, as while a payment settles, also after the settlement window
     * has ended.
     *
     * @param mixed           $settling Whether the order's payment is settling.
     * @param \WC_Order|mixed $order    Unpaid renewal order.
     * @return bool
     */
    public function keepTakenRenewalFromPayment($settling, $order): bool
    {
        return (bool) $settling || ($order instanceof \WC_Order && '' !== self::takenRenewalPayment($order));
    }

    /**
     * End the settlement window of a renewal whose own payment Mollie took,
     * without failing the order.
     *
     * As at any expired deadline, the unconfirmed payment no longer stands as
     * the order's transaction. Its own reference stays, so a later attempt
     * resolves that payment instead of charging again.
     *
     * @param int       $subscription_id Subscription ID.
     * @param \WC_Order $order           Unpaid renewal order.
     * @param string    $payment_id      The payment Mollie took.
     * @return void
     */
    private function leaveTakenRenewalForMerchant(int $subscription_id, \WC_Order $order, string $payment_id): void
    {
        $order->delete_meta_data('_arraysubs_pending_deadline');

        $pending_payment = (string) $order->get_meta('_arraysubs_pending_transaction_id', true);
        if ('' !== $pending_payment && hash_equals($pending_payment, (string) $order->get_transaction_id())) {
            $order->set_transaction_id('');
        }

        $order->save();

        $order->add_order_note(sprintf(
            /* translators: %s: Mollie payment ID */
            __('The settlement window for this renewal has ended. The order was not marked failed because Mollie took payment %s for it. Mark the order paid if you keep that payment, or refund the payment in your Mollie dashboard. Until then, the subscription is not put on hold for non-payment.', 'arraysubs'),
            $payment_id
        ));

        PaymentLoggingService::logPayment(
            self::GATEWAY_SLUG,
            $subscription_id,
            sprintf('Renewal order #%1$d was left for a manual check at the end of its settlement window: Mollie took payment %2$s for it.', $order->get_id(), $payment_id),
            'warning'
        );
    }

    /**
     * Record a failure Mollie reported for the order's payment when its
     * notification never reached the store.
     *
     * Only the payment the order still tracks counts: an older payment the
     * customer-payments search finds was settled by its own attempt.
     *
     * A failed renewal order's expiry records nothing, because its earlier
     * failure was recorded already. So when Mollie cannot be asked on the pass
     * that finds such an order's deadline expired, the deadline stays and the
     * next pass asks again, for a few days at most: otherwise a failure of the
     * payment the order still tracks that no notification reported is lost.
     *
     * @param int                  $subscription_id Subscription ID.
     * @param \WC_Order            $order           Unpaid renewal order.
     * @param array<string, mixed> $verification    Result of verifyRecentChargeForOrder().
     * @param bool                 $expired         Whether the order's deadline has passed.
     * @return bool True when recorded, or when the next pass must try again.
     */
    private function recordUnreportedRenewalFailure(int $subscription_id, \WC_Order $order, array $verification, bool $expired): bool
    {
        $raw        = is_array($verification['raw'] ?? null) ? $verification['raw'] : [];
        $payment_id = (string) ($verification['transaction_id'] ?? '');

        if (empty($verification['conclusive'])) {
            $tracked = (string) $order->get_meta('_mollie_payment_id', true);

            return $expired
                && $order->has_status('failed')
                && str_starts_with($tracked, 'tr_')
                && ! hash_equals((string) $order->get_meta(RenewalProcessor::RECORDED_FAILURE_META, true), $tracked)
                && $this->keepExpiredDeadlineForNextPass($order, $tracked, (string) ($verification['message'] ?? ''));
        }

        if (
            empty($verification['found'])
            || empty($verification['conclusive'])
            || ! empty($verification['charged'])
            || '' === $payment_id
            || ! in_array((string) ($raw['status'] ?? ''), $this->failed_statuses, true)
            || ! hash_equals((string) $order->get_meta('_mollie_payment_id', true), $payment_id)
        ) {
            return false;
        }

        // The verification keeps no failure details, and the retry schedule
        // needs them to tell a decline that may pass from one that never will.
        $client  = MollieApiClient::forMode($this->resolveMode($subscription_id, $order));
        $payment = $client ? $client->get('payments/' . rawurlencode($payment_id)) : null;

        if (
            ! is_array($payment)
            || ! hash_equals($payment_id, (string) ($payment['id'] ?? ''))
            || ! in_array((string) ($payment['status'] ?? ''), $this->failed_statuses, true)
        ) {
            // Mollie answered a moment ago. Past the deadline, keep it so the
            // next pass records the failure instead of the deadline losing it.
            return $expired && $this->keepExpiredDeadlineForNextPass($order, $payment_id, 'the payment could not be read again');
        }

        $result = $this->handlePaymentFailed([
            'payload'         => $payment,
            'order'           => $order,
            'subscription_id' => $subscription_id,
            'order_id'        => $order->get_id(),
        ]);

        PaymentLoggingService::log(
            self::GATEWAY_SLUG,
            'warning',
            empty($result['success'])
                ? sprintf('Mollie payment %1$s for renewal order #%2$d failed without a notification; the subscription was busy, so the next reconcile pass records it.', $payment_id, $order->get_id())
                : sprintf('Mollie payment %1$s for renewal order #%2$d failed without a notification; the reconcile sweep recorded the failure.', $payment_id, $order->get_id())
        );

        // When the subscription was busy nothing changed, and the deadline
        // brings the order back on the next pass.
        return true;
    }

    /**
     * Whether an expired settlement deadline stays so the next reconcile pass
     * asks Mollie again about the payment it could not report on: for
     * UNREADABLE_PAYMENT_GRACE_DAYS after the deadline. Logs either way.
     *
     * @param \WC_Order $order      Unpaid renewal order.
     * @param string    $payment_id The payment the order tracks.
     * @param string    $reason     Why the payment could not be read.
     * @return bool
     */
    private function keepExpiredDeadlineForNextPass(\WC_Order $order, string $payment_id, string $reason): bool
    {
        $deadline    = (string) $order->get_meta('_arraysubs_pending_deadline', true);
        $deadline_ts = '' !== $deadline ? strtotime($deadline . ' UTC') : false;
        $keep        = false !== $deadline_ts && time() < $deadline_ts + self::UNREADABLE_PAYMENT_GRACE_DAYS * DAY_IN_SECONDS;

        PaymentLoggingService::log(
            self::GATEWAY_SLUG,
            'warning',
            $keep
                ? sprintf('Could not read Mollie payment %1$s for renewal order #%2$d after its settlement window ended (%3$s); the next reconcile pass asks again.', $payment_id, $order->get_id(), $reason)
                : sprintf('Could not read Mollie payment %1$s for renewal order #%2$d for %3$d days after its settlement window ended (%4$s); its outcome is no longer awaited.', $payment_id, $order->get_id(), self::UNREADABLE_PAYMENT_GRACE_DAYS, $reason)
        );

        return $keep;
    }

    /**
     * Collect recent Mollie payments for a subscription.
     *
     * @param MollieApiClient $client          API client.
     * @param int             $subscription_id Subscription ID.
     * @return array<int, array<string, mixed>>
     */
    private function collectRecentCharges(MollieApiClient $client, int $subscription_id): array
    {
        // Customer-scoped and site-checked: the consumer of these rows marks
        // unpaid local orders paid, so a row must never come from another
        // store sharing this Mollie account or from an account-wide scan a
        // busy store could push the real payment out of.
        $customer_id = (string) get_post_meta($subscription_id, '_gateway_customer_id', true);

        if ('' === $customer_id) {
            return [];
        }

        $list = $client->get('customers/' . rawurlencode($customer_id) . '/payments', ['limit' => 100]);

        if (is_wp_error($list)) {
            return [];
        }

        $payments = $list['_embedded']['payments'] ?? [];

        if (! is_array($payments)) {
            return [];
        }

        $charges = [];

        foreach ($payments as $payment) {
            if (! is_array($payment)) {
                continue;
            }

            $metadata = is_array($payment['metadata'] ?? null) ? $payment['metadata'] : [];

            if ((string) ($metadata['subscription_id'] ?? '') !== (string) $subscription_id) {
                continue;
            }

            $site = (string) ($metadata['site_url'] ?? '');
            if ('' !== $site && !arraysubs_is_this_site_url($site)) {
                continue;
            }

            $status = (string) ($payment['status'] ?? '');

            if (in_array($status, $this->paid_statuses, true)) {
                // A payment whose money went back in full pays no order.
                $status = $this->paymentMoneyReturned($payment) ? 'refunded' : 'succeeded';
            }

            $charges[] = [
                'transaction_id' => (string) ($payment['id'] ?? ''),
                'order_id'       => (int) ($metadata['order_id'] ?? 0),
                // The reconciliation path only acts on "succeeded".
                'status'         => $status,
                'amount'         => (string) ($payment['amount']['value'] ?? ''),
                'currency'       => strtoupper((string) ($payment['amount']['currency'] ?? '')),
                'site_url'       => (string) ($metadata['site_url'] ?? ''),
                'subscription_id'=> (int) ($metadata['subscription_id'] ?? 0),
                'remote_customer_id' => (string) ($payment['customerId'] ?? ''),
            ];
        }

        return $charges;
    }
}
