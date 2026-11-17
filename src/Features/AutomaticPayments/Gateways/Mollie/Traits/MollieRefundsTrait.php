<?php

/**
 * Mollie Refunds Trait
 *
 * Refunds and chargebacks Mollie reports on the payment webhook: a refund
 * made in the Mollie dashboard is mirrored onto the order the payment paid,
 * a chargeback is recorded as information, and a refund requested from
 * WooCommerce is checked for what Mollie would silently discard.
 *
 * @package ArraySubs\Features\AutomaticPayments\Gateways\Mollie\Traits
 */

namespace ArraySubs\Features\AutomaticPayments\Gateways\Mollie\Traits;

defined('ABSPATH') || exit;

use ArraySubs\Features\AutomaticPayments\Services\ChargeAttemptGuard;
use ArraySubs\Features\AutomaticPayments\Services\DisputeRecorder;
use ArraySubs\Features\AutomaticPayments\Services\MollieApiClient;
use ArraySubs\Features\AutomaticPayments\Services\MollieAvailability;
use ArraySubs\Features\AutomaticPayments\Services\PaymentLoggingService;
use ArraySubs\Features\AutomaticPayments\Services\TwoWaySyncGuard;

/**
 * Mollie refund and chargeback handling.
 */
trait MollieRefundsTrait
{
    public function handleRefundCreated(array $context): array
    {
        $payload         = $context['payload'] ?? [];
        $order           = $context['order'] ?? null;
        $subscription_id = (int) ($context['subscription_id'] ?? 0);

        if ($subscription_id > 0 && TwoWaySyncGuard::wasInitiatedLocally('refund', $subscription_id)) {
            TwoWaySyncGuard::clear('refund', $subscription_id);

            return ['success' => true, 'message' => 'Refund was initiated locally'];
        }

        $refunded = (float) ($payload['amountRefunded']['value'] ?? 0);
        $currency = strtoupper((string) ($payload['amountRefunded']['currency'] ?? ($payload['amount']['currency'] ?? '')));

        if ($refunded <= 0 || ! $order instanceof \WC_Order) {
            return ['success' => true, 'message' => 'No refund amount to sync'];
        }

        // A refund only ever reduces the order this payment paid, which holds
        // it as its transaction. Entity resolution can guess an order, and an
        // order paid another way (on the Pay page, by hand, or with its
        // transaction ID cleared) stays paid when this renewal's own,
        // duplicate payment is refunded. An order that was never paid, such
        // as a cancelled renewal whose payment settled late, has nothing to
        // refund: refunding it would cancel the subscription.
        $payment_id = (string) ($payload['id'] ?? '');

        if (
            '' === $payment_id
            || (null === $order->get_date_paid('edit') && ! $order->is_paid())
            || ! hash_equals((string) $order->get_transaction_id(), $payment_id)
            || ! $this->webhookPaymentBelongsToOrder($order, $payload)
        ) {
            $this->recordRefundOfOtherPayment($order, $payload, $refunded, $currency);

            return ['success' => true, 'ignored' => true, 'message' => 'Refund ignored: the order was not paid with this payment'];
        }

        $this->syncExternalRefundToWooCommerce($order, $subscription_id, $refunded, $currency, $payment_id);

        do_action('arraysubs_gateway_refund_created', $subscription_id, (int) ($context['order_id'] ?? 0), $refunded, self::GATEWAY_SLUG);

        return ['success' => true, 'message' => 'Refund webhook processed'];
    }

    /**
     * Record a Mollie refund of a payment the order was not paid with.
     *
     * Nothing is refunded in WooCommerce. When the payment is this order's
     * own (see paymentIsThisOrders()), the order's notes say what happened:
     * a paid order stays paid, and an order that was never paid with the
     * payment has nothing to refund. When the refunded payment is this still
     * unpaid renewal's own, such as the one Mollie took for it
     * ({@see self::takenRenewalPayment()}), and its money went back in full,
     * the renewal awaits payment again (releaseReturnedRenewalPayment()).
     *
     * @param \WC_Order $order    Resolved order.
     * @param array     $payload  Mollie payment.
     * @param float     $refunded Amount Mollie has refunded of the payment so far.
     * @param string    $currency Currency.
     * @return void
     */
    private function recordRefundOfOtherPayment(\WC_Order $order, array $payload, float $refunded, string $currency): void
    {
        $payment_id = (string) ($payload['id'] ?? '');

        // The order's own payment, ignored only because the order's payment
        // details changed since it was paid (webhookPaymentBelongsToOrder()).
        $own = $this->orderPaidWithPayment($order, $payment_id);

        PaymentLoggingService::logWebhook(
            self::GATEWAY_SLUG,
            'warning',
            $own
                ? sprintf('Ignored Mollie refund on payment %s: order #%d was paid with it, but its payment details have changed since.', $payment_id, $order->get_id())
                : sprintf('Ignored Mollie refund on payment %s: order #%d was not paid with it.', $payment_id, $order->get_id())
        );

        // A payment that only shares the subscription's Mollie customer says
        // nothing about this order, which entity resolution may have guessed.
        if ($own || ! $this->paymentIsThisOrders($order, $payload)) {
            return;
        }

        if ($this->releaseReturnedRenewalPayment($order, $payload, sprintf(
            /* translators: %s: Mollie payment ID */
            __('Mollie refunded payment %s in full, so it no longer pays this renewal, which awaits payment again.', 'arraysubs'),
            $payment_id
        ))) {
            return;
        }

        // The payment this unpaid renewal is still waiting for (its paid
        // notification has not been processed yet): it can still complete the
        // renewal for its full amount.
        if (
            ! $order->is_paid()
            && ! $order->has_status(['cancelled', 'refunded'])
            && ! $this->paymentMoneyReturned($payload)
            && hash_equals((string) $order->get_transaction_id(), $payment_id)
            && hash_equals(ChargeAttemptGuard::attemptResult($order), $payment_id)
        ) {
            $order->add_order_note(sprintf(
                /* translators: 1: Mollie payment ID, 2: amount refunded so far, 3: currency code */
                __('Mollie has refunded %2$s %3$s of payment %1$s before this renewal was marked paid with it. If that payment completes the renewal, refund the same amount in WooCommerce.', 'arraysubs'),
                $payment_id,
                number_format($refunded, 2),
                $currency
            ));

            return;
        }

        $order->add_order_note(
            $order->is_paid()
                ? sprintf(
                    /* translators: 1: Mollie payment ID, 2: amount refunded so far, 3: currency code */
                    __('Mollie has refunded %2$s %3$s of payment %1$s. This order was not paid with that payment through Mollie, so the refund was not copied to it and the order stays paid. If the order should be refunded too, refund it in WooCommerce.', 'arraysubs'),
                    $payment_id,
                    number_format($refunded, 2),
                    $currency
                )
                : sprintf(
                    /* translators: 1: Mollie payment ID, 2: amount refunded so far, 3: currency code */
                    __('Mollie has refunded %2$s %3$s of payment %1$s. This order was not paid with that payment, so nothing was refunded in WooCommerce.', 'arraysubs'),
                    $payment_id,
                    number_format($refunded, 2),
                    $currency
                )
        );
    }

    /**
     * Whether a Mollie payment is provably this order's own: the renewal
     * attempt's payment, the payment recorded as taken for it, or a payment
     * whose metadata names this order of this store. A payment that only
     * shares the subscription's Mollie customer is not.
     *
     * @param \WC_Order $order   Order.
     * @param array     $payload Mollie payment.
     * @return bool
     */
    private function paymentIsThisOrders(\WC_Order $order, array $payload): bool
    {
        $payment_id = (string) ($payload['id'] ?? '');

        if ('' === $payment_id) {
            return false;
        }

        if (
            hash_equals(ChargeAttemptGuard::attemptResult($order), $payment_id)
            || hash_equals((string) $order->get_meta(self::PAID_AFTER_ORDER_META, true), $payment_id)
        ) {
            return true;
        }

        $metadata = is_array($payload['metadata'] ?? null) ? $payload['metadata'] : [];
        $site     = (string) ($metadata['site_url'] ?? '');

        return (string) ($metadata['order_id'] ?? '') === (string) $order->get_id()
            && ('' === $site || arraysubs_is_this_site_url($site));
    }

    /**
     * Let go of an unpaid renewal's own Mollie payment once its money went
     * back in full, refunded or charged back, such as the payment Mollie took
     * for a renewal that was not marked paid with it
     * ({@see self::takenRenewalPayment()}).
     *
     * The renewal then awaits payment again: the payment no longer stands as
     * the order's payment or as settling, so nothing can complete the renewal
     * with it, and the next attempt creates a fresh payment. Dunning resumes,
     * and the order can be paid again on the Pay page.
     *
     * @param \WC_Order $order   Resolved order.
     * @param array     $payload Mollie payment.
     * @param string    $note    Order note saying why.
     * @return bool True when the renewal was let go.
     */
    private function releaseReturnedRenewalPayment(\WC_Order $order, array $payload, string $note): bool
    {
        $payment_id = (string) ($payload['id'] ?? '');

        if (
            '' === $payment_id
            || $order->is_paid()
            || null !== $order->get_date_paid('edit')
            || $order->has_status(['cancelled', 'refunded'])
            || ! $this->paymentMoneyReturned($payload)
            || ! hash_equals(ChargeAttemptGuard::attemptResult($order), $payment_id)
        ) {
            return false;
        }

        $order->delete_meta_data(self::PAID_AFTER_ORDER_META);

        // No money of this attempt remains.
        ChargeAttemptGuard::closeAttempt($order, '');

        // A Pay-page payment started meanwhile keeps its own reference.
        $tracked = (string) $order->get_meta('_mollie_payment_id', true);

        if ('' === $tracked || hash_equals($tracked, $payment_id)) {
            $this->clearTerminalPayment($order, $payment_id);
        } else {
            $order->save();
        }

        $order->add_order_note($note);

        PaymentLoggingService::logWebhook(
            self::GATEWAY_SLUG,
            'warning',
            sprintf('Mollie gave back the money of payment %1$s for unpaid renewal order #%2$d; the renewal awaits payment again.', $payment_id, $order->get_id())
        );

        return true;
    }

    /**
     * Mirror a Mollie-side refund into WooCommerce.
     *
     * @param \WC_Order $order             Order.
     * @param int       $subscription_id   Subscription ID.
     * @param float     $cumulative_amount Total refunded at Mollie.
     * @param string    $currency          Currency.
     * @param string    $payment_id        Mollie payment ID.
     * @return void
     */
    private function syncExternalRefundToWooCommerce(\WC_Order $order, int $subscription_id, float $cumulative_amount, string $currency, string $payment_id): void
    {
        $order_total      = (float) $order->get_total();
        $current_refunded = (float) $order->get_total_refunded();
        $remaining        = max(0.0, $order_total - $current_refunded);

        if ($order_total <= 0 || $remaining <= 0) {
            return;
        }

        $delta = min($order_total, $cumulative_amount) - $current_refunded;
        $delta = min($remaining, max(0.0, $delta));

        if ($delta <= 0) {
            return;
        }

        $refund = wc_create_refund([
            'amount'         => $delta,
            'reason'         => sprintf(
                /* translators: %s: Mollie payment ID */
                __('External Mollie refund synced to WooCommerce. Mollie payment: %s', 'arraysubs'),
                $payment_id ?: __('unknown', 'arraysubs')
            ),
            'order_id'       => $order->get_id(),
            'refund_payment' => false,
            'restock_items'  => false,
        ]);

        if (is_wp_error($refund)) {
            $order->add_order_note(sprintf(
                /* translators: %s: error message */
                __('ArraySubs could not sync an external Mollie refund into WooCommerce: %s', 'arraysubs'),
                $refund->get_error_message()
            ));

            return;
        }

        if ('' !== $payment_id) {
            $refund->update_meta_data('_arraysubs_gateway_refund_id', $payment_id);
        }

        // Core stamps subscription scope before WooCommerce refund hooks run.
        // Do not replace an ambiguous multi-subscription result with the
        // normalizer's potentially non-specific fallback subscription.
        $refund->update_meta_data('_arraysubs_external_gateway_refund', self::GATEWAY_SLUG);
        $refund->save();

        $order->add_order_note(sprintf(
            /* translators: 1: amount, 2: currency */
            __('Mollie refund received: %1$s %2$s', 'arraysubs'),
            number_format($delta, 2),
            $currency
        ));
    }

    /**
     * Warn about refunds Mollie would silently discard or reject.
     *
     * Refunding an authorised-but-uncaptured Mollie payment returns success
     * without moving any money, and WooCommerce would still reduce the order
     * total and notify the customer. This hook cannot veto the refund — it
     * runs on an action — so it surfaces the problem on the order instead.
     *
     * @param mixed $refund Refund being created.
     * @param array $args   wc_create_refund() arguments.
     * @return void
     */
    public function guardRefund($refund, array $args): void
    {
        if (empty($args['refund_payment']) || empty($args['order_id'])) {
            return;
        }

        $order = wc_get_order(absint($args['order_id']));
        if (! $order instanceof \WC_Order || 0 !== strpos((string) $order->get_payment_method(), MollieAvailability::GATEWAY_ID_PREFIX)) {
            return;
        }

        // Only warn about orders ArraySubs charged. A plain Mollie order that
        // has nothing to do with a subscription stays the host plugin's
        // business.
        if (self::GATEWAY_SLUG !== (string) $order->get_meta('_payment_gateway', true)) {
            return;
        }

        $payment_id = (string) $order->get_meta('_mollie_payment_id', true);
        if ('' === $payment_id) {
            return;
        }

        $order_mode  = (string) $order->get_meta('_mollie_payment_mode', true);
        $global_mode = MollieAvailability::getGlobalMode();

        if ('' !== $order_mode && $order_mode !== $global_mode) {
            // WooCommerce rolls the refund record back when the gateway
            // returns an error, so nothing is lost — this note just tells the
            // admin why the attempt is about to fail.
            $order->add_order_note(sprintf(
                /* translators: 1: order mode, 2: store mode */
                __('Heads up: this Mollie payment was taken in %1$s mode but the store is now in %2$s mode, so Mollie will reject the refund request.', 'arraysubs'),
                $order_mode,
                $global_mode
            ));

            return;
        }

        $client = MollieApiClient::forMode($order_mode ?: $global_mode);
        if (! $client) {
            return;
        }

        $payment = $client->get('payments/' . rawurlencode($payment_id));
        if (is_wp_error($payment)) {
            return;
        }

        if ('authorized' === (string) ($payment['status'] ?? '')) {
            $order->add_order_note(__('ArraySubs warning: this Mollie payment is authorised but not captured. Mollie accepts the refund request without moving any money — capture or cancel the payment in your Mollie dashboard instead.', 'arraysubs'));
        }
    }

    public function handleDisputeCreated(array $context): array
    {
        $payload         = $context['payload'] ?? [];
        $order           = $context['order'] ?? null;
        $subscription_id = (int) ($context['subscription_id'] ?? 0);
        $amount          = (string) ($payload['amountChargedBack']['value'] ?? '');
        $currency        = strtoupper((string) ($payload['amountChargedBack']['currency'] ?? ''));

        // The customer's bank took back the money of this unpaid renewal's own
        // payment, such as one Mollie took while the order was not marked paid
        // with it: the renewal awaits payment again.
        if ($order instanceof \WC_Order) {
            $this->releaseReturnedRenewalPayment($order, $payload, sprintf(
                /* translators: %s: Mollie payment ID */
                __('Mollie payment %s was charged back, so it no longer pays this renewal, which awaits payment again.', 'arraysubs'),
                (string) ($payload['id'] ?? '')
            ));
        }

        // Never put a guessed order on hold: the chargeback must belong to it.
        if ($order instanceof \WC_Order && ! $this->webhookPaymentBelongsToOrder($order, $payload)) {
            PaymentLoggingService::logWebhook(
                self::GATEWAY_SLUG,
                'warning',
                sprintf('Ignored Mollie chargeback on payment %s: resolved order #%d does not reference it.', (string) ($payload['id'] ?? ''), $order->get_id())
            );

            $order = null;
        }

        // Recorded as information, never as a status change. See DisputeRecorder
        // for why moving a paid order out of its paid status stops billing.
        DisputeRecorder::recordOpened(
            self::GATEWAY_SLUG,
            $order instanceof \WC_Order ? $order : null,
            $subscription_id,
            [
                'reference' => (string) ($payload['id'] ?? ''),
                'reason'    => '',
                'amount'    => $amount,
                'currency'  => $currency,
                'note'      => __('Review it in your Mollie dashboard.', 'arraysubs'),
            ]
        );

        do_action('arraysubs_gateway_dispute_created', $subscription_id, (int) ($context['order_id'] ?? 0), self::GATEWAY_SLUG, $payload);

        return ['success' => true, 'message' => 'Chargeback recorded'];
    }

    public function handleDisputeResolved(array $context): array
    {
        // Mollie's classic webhook cannot distinguish a reversed chargeback,
        // and there is no "dispute lost" event at all.
        return ['success' => true, 'message' => 'Mollie does not report chargeback outcomes on the payment webhook'];
    }
}
