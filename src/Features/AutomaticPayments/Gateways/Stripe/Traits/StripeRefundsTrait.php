<?php

/**
 * Stripe Refunds Trait
 *
 * Refunds of Stripe orders: WooCommerce refunds of legacy renewal orders, and
 * Stripe refund webhooks mirrored into WooCommerce.
 *
 * @package ArraySubs\Features\AutomaticPayments\Gateways\Stripe\Traits
 */

namespace ArraySubs\Features\AutomaticPayments\Gateways\Stripe\Traits;

defined('ABSPATH') || exit;

use ArraySubs\Features\AutomaticPayments\Services\PaymentLoggingService;
use ArraySubs\Features\AutomaticPayments\Services\TwoWaySyncGuard;

trait StripeRefundsTrait
{
    /**
     * Normalize legacy ArraySubs Stripe renewal orders before Woo Stripe refunds them.
     *
     * WooCommerce Stripe refunds use the Woo transaction ID as the charge ID.
     * Older ArraySubs renewal orders stored the PaymentIntent there, so resolve
     * and persist the backing charge before WooCommerce calls process_refund().
     *
     * A payment Stripe took for an unpaid renewal without completing it is
     * not the order's payment (detachTakenRenewalPayment()): refunding it
     * through the order would record a refund of money the order never
     * received, so the refund is refused with what to do instead.
     *
     * @param mixed $refund Refund object being created.
     * @param array $args   wc_create_refund() arguments.
     * @return void
     * @throws \Exception When the order holds no payment Stripe can refund for it.
     */
    public function prepareOrderForStripeRefund($refund, array $args): void
    {
        if (empty($args['refund_payment']) || empty($args['order_id'])) {
            return;
        }

        $order  = wc_get_order(absint($args['order_id']));
        $method = $order instanceof \WC_Order ? (string) $order->get_payment_method() : '';
        if (self::GATEWAY_SLUG !== $method && ! str_starts_with($method, self::GATEWAY_SLUG . '_')) {
            return;
        }

        // Marking the order paid with the taken payment re-attaches it and
        // removes this marker, so while it stands the payment is not the
        // order's, paid or not (an order marked paid another way keeps it).
        $taken = (string) $order->get_meta(self::PAID_AFTER_ORDER_META, true);
        if (1 === preg_match('/^pi_[A-Za-z0-9_\-]+$/D', $taken)) {
            $paid = $order->is_paid() || null !== $order->get_date_paid('edit');

            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- WooCommerce returns it as the refund error; the ID is validated above.
            throw new \Exception(sprintf(
                $paid
                    /* translators: %s: Stripe PaymentIntent ID */
                    ? __('Stripe payment %s is not recorded as this order\'s payment because the order was marked paid another way. Refund it in your Stripe dashboard.', 'arraysubs')
                    /* translators: %s: Stripe PaymentIntent ID */
                    : __('Stripe payment %s is not recorded as this order\'s payment because the order was not marked paid with it. Refund it in your Stripe dashboard, or mark the order paid (Processing or Completed) first to refund it here.', 'arraysubs'),
                $taken
            ));
        }

        if (self::GATEWAY_SLUG === $method) {
            $this->ensureStripeChargeTransactionForOrder($order);
        }
    }

    public function handleRefundCreated(array $context): array
    {
        $payload         = $context['payload'] ?? [];
        $subscription_id = (int) ($context['subscription_id'] ?? 0);
        $order           = $context['order'] ?? null;

        if ($subscription_id > 0 && TwoWaySyncGuard::wasInitiatedLocally('refund', $subscription_id)) {
            TwoWaySyncGuard::clear('refund', $subscription_id);
            $this->releaseRefundedTakenRenewalPayment($order, is_array($payload) ? $payload : []);
            return ['success' => true, 'message' => 'Refund was initiated locally'];
        }

        $currency       = strtoupper((string) ($payload['currency'] ?? 'USD'));
        $refund_details = $this->extractStripeRefundDetails($payload, $currency);
        $amount         = $refund_details['amount'];

        if (! $order instanceof \WC_Order && ! empty($payload['payment_intent'])) {
            $order = $this->findOrderByGatewayTransactionId((string) $payload['payment_intent']);
        }

        if (! $order instanceof \WC_Order && ! empty($payload['id'])) {
            $order = $this->findOrderByGatewayTransactionId((string) $payload['id']);
        }

        if ($subscription_id <= 0 && $order instanceof \WC_Order && function_exists('arraysubs_get_subscription_ids_for_order')) {
            $subscription_ids = arraysubs_get_subscription_ids_for_order($order);
            $subscription_id  = ! empty($subscription_ids) ? (int) $subscription_ids[0] : 0;
        }

        if ($amount <= 0 && $order instanceof \WC_Order) {
            $amount = $this->inferRefundAmountFromOrder($order, $refund_details['refund_id']);
            $refund_details['amount'] = $amount;

            if ((float) ($refund_details['cumulative_amount'] ?? 0) <= 0) {
                $refund_details['cumulative_amount'] = $amount;
            }
        }

        if ($order instanceof \WC_Order) {
            // Only an order that was paid has anything to refund; one set to
            // Processing by hand can carry no paid date. A payment Stripe
            // took for the renewal without completing it is refunded at
            // Stripe alone, also once the order was marked paid with another
            // payment (it stays recorded as taken) or after Stripe reported it
            // refunded in full: recording it on the order would refund money
            // the order never received. The order does not hold that payment
            // (detachTakenRenewalPayment()), so WooCommerce Stripe records no
            // refund on it either.
            $refunded_intent = $this->extractStripeObjectId($payload['payment_intent'] ?? '');
            $taken_payment   = '' !== $refunded_intent && (
                hash_equals((string) $order->get_meta(self::PAID_AFTER_ORDER_META, true), $refunded_intent)
                || hash_equals((string) $order->get_meta(self::REFUNDED_TAKEN_META, true), $refunded_intent)
            );
            $order_was_paid  = ! $taken_payment && (
                null !== $order->get_date_paid('edit')
                || $order->is_paid()
                || 'yes' === (string) $order->get_meta('_subscription_payment_processed', true)
            );

            if ($order_was_paid) {
                $this->syncExternalStripeRefundToWooCommerce(
                    $order,
                    $subscription_id,
                    $refund_details
                );

                $note = sprintf(
                    /* translators: 1: refund amount, 2: currency */
                    __('Stripe refund received via webhook: %1$s %2$s', 'arraysubs'),
                    wc_price($amount, ['currency' => $currency]),
                    $currency
                );
            } else {
                // Says only what ArraySubs did: WooCommerce Stripe's own
                // handler may still record a refund of a payment the order
                // holds (a renewal's in-flight payment, not one recorded as
                // taken).
                $note = sprintf(
                    /* translators: 1: refund amount, 2: currency */
                    __('Stripe refund received via webhook: %1$s %2$s. This renewal order was not paid with that payment, so ArraySubs did not record the refund on it.', 'arraysubs'),
                    wc_price($amount, ['currency' => $currency]),
                    $currency
                );
            }

            $order->add_order_note($note);

            // Refunded in full, a payment Stripe took for this unpaid renewal
            // without completing it no longer keeps the renewal from being paid.
            $this->releaseRefundedTakenRenewalPayment($order, is_array($payload) ? $payload : []);
        }

        if ($subscription_id > 0) {
            PaymentLoggingService::logPayment(
                self::GATEWAY_SLUG,
                $subscription_id,
                sprintf(
                    /* translators: 1: amount, 2: currency */
                    __('External refund detected from Stripe dashboard: %1$s %2$s', 'arraysubs'),
                    number_format($amount, 2),
                    $currency
                )
            );
        }

        $this->doAction('arraysubs_gateway_refund_created', $subscription_id, (int) ($context['order_id'] ?? 0), $amount, self::GATEWAY_SLUG);

        return ['success' => true, 'message' => 'Refund webhook processed'];
    }

    /**
     * Extract latest and cumulative refund data from a Stripe charge payload.
     *
     * @param array<string, mixed> $payload  Stripe charge payload.
     * @param string               $currency Currency code.
     * @return array{amount: float, cumulative_amount: float, refund_id: string}
     */
    private function extractStripeRefundDetails(array $payload, string $currency): array
    {
        if (is_array($payload['data']['object'] ?? null)) {
            $payload = $payload['data']['object'];
        }

        if (is_array($payload['charges']['data'][0] ?? null)) {
            $payload = $payload['charges']['data'][0];
        }

        $currency = strtoupper((string) ($payload['currency'] ?? $currency));
        $refunds           = is_array($payload['refunds']['data'] ?? null) ? $payload['refunds']['data'] : [];
        $amount            = 0.0;
        $cumulative_amount = 0.0;
        $refund_id         = '';

        if ($this->isStripeRefundObject($payload)) {
            $refund_id = (string) ($payload['id'] ?? '');

            if (isset($payload['amount']) && is_numeric($payload['amount'])) {
                $amount = self::fromSmallestUnit((int) $payload['amount'], $currency);
            }

            return [
                'amount'            => $amount,
                'cumulative_amount' => $amount,
                'refund_id'         => $refund_id,
            ];
        }

        if (! empty($refunds)) {
            $latest = $this->findLatestStripeRefund($refunds);
            if (is_array($latest)) {
                $amount    = self::fromSmallestUnit((int) ($latest['amount'] ?? 0), $currency);
                $refund_id = (string) ($latest['id'] ?? '');
            }
        }

        if (isset($payload['amount_refunded']) && is_numeric($payload['amount_refunded'])) {
            $cumulative_amount = self::fromSmallestUnit((int) $payload['amount_refunded'], $currency);
        }

        if ($amount <= 0 && $cumulative_amount > 0) {
            $amount = $cumulative_amount;
        }

        return [
            'amount'            => $amount,
            'cumulative_amount' => $cumulative_amount,
            'refund_id'         => $refund_id,
        ];
    }

    /**
     * Determine whether a Stripe payload is a refund object.
     *
     * @param array<string, mixed> $payload Stripe payload.
     * @return bool
     */
    private function isStripeRefundObject(array $payload): bool
    {
        $object = (string) ($payload['object'] ?? '');
        $id     = (string) ($payload['id'] ?? '');

        return 'refund' === $object || str_starts_with($id, 're_');
    }

    /**
     * Find the newest expanded refund object in a Stripe refunds list.
     *
     * @param array<int, mixed> $refunds Stripe refunds list.
     * @return array<string, mixed>|null
     */
    private function findLatestStripeRefund(array $refunds): ?array
    {
        $latest = null;

        foreach ($refunds as $refund) {
            if (! is_array($refund)) {
                continue;
            }

            if (! isset($refund['amount']) || ! is_numeric($refund['amount'])) {
                continue;
            }

            if (null === $latest) {
                $latest = $refund;
                continue;
            }

            $refund_created = (int) ($refund['created'] ?? 0);
            $latest_created = (int) ($latest['created'] ?? 0);

            if ($refund_created >= $latest_created) {
                $latest = $refund;
            }
        }

        return $latest;
    }

    /**
     * Infer a webhook refund amount from existing Woo refunds when Stripe omits amount fields.
     *
     * @param \WC_Order $order             WooCommerce order.
     * @param string    $gateway_refund_id Stripe refund ID.
     * @return float
     */
    private function inferRefundAmountFromOrder(\WC_Order $order, string $gateway_refund_id): float
    {
        $refunds = $order->get_refunds();
        if (empty($refunds)) {
            return 0.0;
        }

        foreach ($refunds as $refund) {
            if ('' === $gateway_refund_id) {
                continue;
            }

            if ((string) $refund->get_meta('_stripe_refund_id', true) === $gateway_refund_id) {
                return abs((float) $refund->get_amount());
            }

            if ((string) $refund->get_meta('_arraysubs_gateway_refund_id', true) === $gateway_refund_id) {
                return abs((float) $refund->get_amount());
            }
        }

        usort($refunds, static function ($a, $b) {
            $a_time = $a->get_date_created() ? $a->get_date_created()->getTimestamp() : 0;
            $b_time = $b->get_date_created() ? $b->get_date_created()->getTimestamp() : 0;

            return $b_time <=> $a_time;
        });

        return abs((float) $refunds[0]->get_amount());
    }

    /**
     * Mirror a Stripe-dashboard refund into WooCommerce if no local refund exists.
     *
     * WooCommerce only changes order status to Refunded after a local WC refund
     * exists. Stripe dashboard refunds arrive as webhooks, so create a
     * non-payment local refund and let core ArraySubs refund hooks cancel linked
     * subscriptions when the order is fully refunded.
     *
     * @param \WC_Order            $order           WooCommerce order.
     * @param int                  $subscription_id Subscription ID.
     * @param array<string, mixed> $refund_details  Refund details.
     * @return void
     */
    private function syncExternalStripeRefundToWooCommerce(\WC_Order $order, int $subscription_id, array $refund_details): void
    {
        $gateway_refund_id = (string) ($refund_details['refund_id'] ?? '');
        if ('' !== $gateway_refund_id && $this->orderHasGatewayRefund($order, $gateway_refund_id)) {
            return;
        }

        $order_total      = (float) $order->get_total();
        $current_refunded = (float) $order->get_total_refunded();
        $remaining        = max(0.0, $order_total - $current_refunded);

        if ($order_total <= 0 || $remaining <= 0) {
            return;
        }

        $cumulative_amount = (float) ($refund_details['cumulative_amount'] ?? 0);
        $latest_amount     = (float) ($refund_details['amount'] ?? 0);
        $refund_delta      = $latest_amount;

        if ($cumulative_amount > 0) {
            $refund_delta = min($order_total, $cumulative_amount) - $current_refunded;
        }

        $refund_amount = min($remaining, max(0.0, $refund_delta));
        if ($refund_amount <= 0) {
            return;
        }

        $refund = wc_create_refund([
            'amount'         => $refund_amount,
            'reason'         => sprintf(
                /* translators: %s: Stripe refund ID */
                __('External Stripe refund synced to WooCommerce. Stripe refund: %s', 'arraysubs'),
                $gateway_refund_id ?: __('unknown', 'arraysubs')
            ),
            'order_id'       => $order->get_id(),
            'refund_payment' => false,
            'restock_items'  => false,
        ]);

        if (is_wp_error($refund)) {
            $order->add_order_note(sprintf(
                /* translators: %s: error message */
                __('ArraySubs could not sync external Stripe refund into WooCommerce: %s', 'arraysubs'),
                $refund->get_error_message()
            ));
            return;
        }

        if ('' !== $gateway_refund_id) {
            $refund->update_meta_data('_stripe_refund_id', $gateway_refund_id);
            $refund->update_meta_data('_arraysubs_gateway_refund_id', $gateway_refund_id);
        }

        // Core stamps subscription scope before WooCommerce refund hooks run.
        // Do not replace an ambiguous multi-subscription result with the
        // normalizer's potentially non-specific fallback subscription.
        $refund->update_meta_data('_arraysubs_external_gateway_refund', self::GATEWAY_SLUG);
        $refund->save();
    }

    /**
     * Check whether a Stripe refund ID already has a local Woo refund record.
     *
     * @param \WC_Order $order             WooCommerce order.
     * @param string    $gateway_refund_id Stripe refund ID.
     * @return bool
     */
    private function orderHasGatewayRefund(\WC_Order $order, string $gateway_refund_id): bool
    {
        foreach ($order->get_refunds() as $refund) {
            if ((string) $refund->get_meta('_stripe_refund_id', true) === $gateway_refund_id) {
                return true;
            }

            if ((string) $refund->get_meta('_arraysubs_gateway_refund_id', true) === $gateway_refund_id) {
                return true;
            }
        }

        return false;
    }
}
