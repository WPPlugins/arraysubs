<?php

/**
 * Payment Hooks Reconciliation Trait
 *
 * Split from Hooks.php — verbatim method moves only, no logic changes.
 *
 * @package ArraySubs\Features\AutomaticPayments\Services\Traits
 */

namespace ArraySubs\Features\AutomaticPayments\Services\Traits;

defined('ABSPATH') || exit;

use ArraySubs\Supports\ActionScheduler;
use ArraySubs\Supports\GatewayMetaStore;
use ArraySubs\Features\AutomaticPayments\Services\GatewayResolver;
use ArraySubs\Features\AutomaticPayments\Services\PaymentLoggingService;
use ArraySubs\Features\AutomaticPayments\Services\PaymentMetaNormalizer;

trait PaymentHooksReconciliationTrait
{
    /**
     * Resolve renewal charges that are still waiting on the gateway.
     *
     * A bank-debit renewal (Mollie SEPA today) is submitted and then settles
     * over days. The gateway sends nothing until the terminal event, and that
     * one notification can be lost to a firewall, an outage, or an exhausted
     * retry window. Without this job the renewal order would sit pending
     * forever: never completed, never failed, never retried.
     *
     * Each pending order carries `_arraysubs_pending_deadline`. Before that
     * moment we only ask the gateway whether the money arrived; after it, an
     * unresolved charge is failed so normal dunning takes over.
     *
     * @return void
     */
    public function reconcileGateways(): void
    {
        // Batch lock, same pattern as the free plugin's recurring sweeps.
        // The 6-hourly schedule and a manually triggered run (wp-cli /
        // as_run) must never reconcile the same pending orders concurrently
        // — reconcilePendingRenewalOrder() can call payment_complete().
        if (! ActionScheduler::acquireLock(ActionScheduler::HOOK_GATEWAY_RECONCILE, [])) {
            return;
        }

        try {
            $this->doReconcileGateways();
        } finally {
            ActionScheduler::releaseLock(ActionScheduler::HOOK_GATEWAY_RECONCILE, []);
        }
    }

    /**
     * Internal implementation of reconcileGateways().
     *
     * @return void
     */
    private function doReconcileGateways(): void
    {
        $page_size = (int) apply_filters('arraysubs_gateway_reconcile_page_size', 50);
        $page_size = (int) apply_filters('arraysubspro_gateway_reconcile_page_size', $page_size);
        $page_size = max(1, min(200, $page_size));

        /**
         * Filter the most orders one reconciliation pass may examine.
         *
         * Renewal Sync deliberately concentrates renewals onto shared billing
         * days, so a store can put hundreds of delayed-settlement orders into
         * this queue at the same moment. A single page would leave the tail
         * unexamined until its deadline expired, which is precisely the case
         * this job exists to prevent.
         *
         * @param int $max_orders Maximum orders per run.
         */
        $max_orders = (int) apply_filters('arraysubs_gateway_reconcile_max_orders', 500);
        $max_orders = (int) apply_filters('arraysubspro_gateway_reconcile_max_orders', $max_orders);
        $max_orders = max($page_size, $max_orders);

        $processed = 0;
        $offset    = 0;

        while ($processed < $max_orders) {
            $orders = wc_get_orders([
                'limit'      => $page_size,
                'offset'     => $offset,
                'orderby'    => 'date',
                'order'      => 'ASC',
                'meta_query' => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
                    [
                        'key'     => '_arraysubs_pending_deadline',
                        'compare' => 'EXISTS',
                    ],
                ],
            ]);

            if (empty($orders) || ! is_array($orders)) {
                return;
            }

            $advanced = 0;

            foreach ($orders as $order) {
                if (! $order instanceof \WC_Order) {
                    continue;
                }

                $before = (string) $order->get_meta('_arraysubs_pending_deadline', true);

                $this->reconcilePendingRenewalOrder($order);

                ++$processed;

                // An order that kept its deadline stays in the result set, so
                // the next page must step past it. One that was resolved drops
                // out and shifts everything behind it forward by one.
                if ('' !== (string) $order->get_meta('_arraysubs_pending_deadline', true)) {
                    ++$advanced;
                }

                if ($processed >= $max_orders) {
                    break;
                }
            }

            if (count($orders) < $page_size) {
                return;
            }

            // Nothing in this page survived, so the queue shifted underneath us
            // by exactly one page — re-query from the same offset.
            $offset += $advanced;
        }

        PaymentLoggingService::log(
            'system',
            'warning',
            sprintf(
                'Gateway reconciliation stopped at its %d-order cap with more orders still awaiting settlement. Raise arraysubspro_gateway_reconcile_max_orders or shorten the reconcile interval.',
                $max_orders
            )
        );
    }

    /**
     * Let go of a cancelled or refunded order, but not before asking the
     * gateway whether the in-flight charge actually took the money.
     *
     * The order itself is finished — nothing here completes it or revives the
     * subscription; the customer was told the subscription ended. The point is
     * that a debit which settles after cancellation is real money the merchant
     * now owes back, and it must appear as a note and a warning rather than
     * disappearing when the deadline meta is deleted.
     *
     * @param \WC_Order $order    Cancelled or refunded renewal order.
     * @param string    $deadline Stored settlement deadline.
     * @return void
     */
    private function releaseDeadOrderAfterVerification(\WC_Order $order, string $deadline): void
    {
        $expired = '' !== $deadline && strtotime($deadline . ' UTC') < time();

        $subscription_ids = PaymentMetaNormalizer::findSubscriptionIdsForOrder($order->get_id());
        $subscription_id  = ! empty($subscription_ids) ? (int) $subscription_ids[0] : 0;
        $gateway          = $subscription_id > 0 ? GatewayResolver::resolveForSubscription($subscription_id) : null;

        if (! $gateway) {
            // Nothing left that can answer. Hold the flag until the window
            // closes so a later pass (re-activated gateway, restored
            // subscription) still gets a chance to check.
            if ($expired) {
                $order->delete_meta_data('_arraysubs_pending_deadline');
                $order->save();
            }

            return;
        }

        $verification = $gateway->verifyRecentChargeForOrder($subscription_id, $order);

        if (! empty($verification['charged'])) {
            $transaction_id = (string) ($verification['transaction_id'] ?? '');

            $order->add_order_note(sprintf(
                /* translators: %s: gateway transaction ID */
                __('The gateway charge %s settled after this renewal was cancelled. Refund it in your gateway dashboard — the subscription was not reactivated.', 'arraysubs'),
                '' !== $transaction_id ? $transaction_id : __('(no reference reported)', 'arraysubs')
            ));

            PaymentLoggingService::logPayment(
                $gateway->getGatewaySlug(),
                $subscription_id,
                sprintf(
                    'Late settlement %s arrived for cancelled renewal order #%d. Manual refund required.',
                    '' !== $transaction_id ? $transaction_id : 'unknown',
                    $order->get_id()
                ),
                'warning'
            );

            $order->delete_meta_data('_arraysubs_pending_deadline');
            $order->save();

            return;
        }

        // The gateway is sure nothing was taken: safe to stop watching.
        if (! empty($verification['conclusive'])) {
            $order->delete_meta_data('_arraysubs_pending_deadline');
            $order->save();

            return;
        }

        // Inconclusive (network error, gateway unreachable). Keep watching
        // until the settlement window closes, then give up loudly rather than
        // silently — an unanswered charge is exactly what a merchant needs to
        // know about.
        if ($expired) {
            $order->delete_meta_data('_arraysubs_pending_deadline');
            $order->save();

            PaymentLoggingService::logPayment(
                $gateway->getGatewaySlug(),
                $subscription_id,
                sprintf(
                    'Gave up reconciling cancelled renewal order #%d: the gateway never confirmed whether the charge settled. Check the gateway dashboard for a stray payment.',
                    $order->get_id()
                ),
                'warning'
            );
        }
    }

    /**
     * Reconcile one pending renewal order against its gateway.
     *
     * @param \WC_Order $order Renewal order awaiting settlement.
     * @return void
     */
    private function reconcilePendingRenewalOrder(\WC_Order $order): void
    {
        $deadline = (string) $order->get_meta('_arraysubs_pending_deadline', true);

        // Already paid (webhook landed first): just clear the flag.
        // A `failed` order deliberately stays in the sweep — dunning can mark
        // an order failed while the gateway charge is still settling, and
        // abandoning it here would orphan money that later arrives.
        if ($order->is_paid()) {
            $order->delete_meta_data('_arraysubs_pending_deadline');
            $order->save();

            return;
        }

        // Cancelled or refunded while a charge was still in flight. The order
        // is dead either way — it must never be completed here — but the money
        // may still have moved, so ask the gateway before letting go. Dropping
        // the deadline blind is how a settled debit against a cancelled
        // subscription becomes invisible.
        if ($order->has_status(['cancelled', 'refunded'])) {
            $this->releaseDeadOrderAfterVerification($order, $deadline);

            return;
        }

        $expired = '' !== $deadline && strtotime($deadline . ' UTC') < time();

        $subscription_ids = PaymentMetaNormalizer::findSubscriptionIdsForOrder($order->get_id());
        $subscription_id  = ! empty($subscription_ids) ? (int) $subscription_ids[0] : 0;
        $gateway          = $subscription_id > 0 ? GatewayResolver::resolveForSubscription($subscription_id) : null;

        if ($subscription_id <= 0 || ! $gateway) {
            // Unresolvable (deleted subscription, deactivated gateway). Once
            // the deadline passes, evict it — otherwise it holds one of the
            // sweep's 50 oldest slots forever and starves newer orders.
            if ($expired) {
                $order->delete_meta_data('_arraysubs_pending_deadline');

                // Only a renewal that still has its subscription is retried or
                // invoiced again; an orphan order keeps its charge reference.
                // The order's own link counts, as the renewal processor reads
                // it, even when the customer lookup no longer pairs them.
                $owner = (int) $order->get_meta('_subscription_id', true);
                if ($subscription_id > 0 || ($owner > 0 && arraysubs_get_subscription($owner) instanceof \WP_Post)) {
                    $this->clearUnconfirmedRenewalTransaction($order);
                }

                $order->save();

                PaymentLoggingService::log(
                    'system',
                    'warning',
                    sprintf('Dropped pending renewal order #%d from reconciliation: its subscription or gateway can no longer be resolved.', $order->get_id())
                );
            }

            return;
        }

        $verification = $gateway->verifyRecentChargeForOrder($subscription_id, $order);

        if (! empty($verification['charged'])) {
            $completion = $this->completeVerifiedRenewalCharge(
                $gateway->getGatewaySlug(),
                $subscription_id,
                $order,
                $verification
            );

            if (empty($completion['completed'])) {
                // A provider search result is not payment authority by itself.
                // Keep the order pending unless the centralized verifier proves
                // the exact site/order/subscription/customer/amount binding.
                $verification['charged'] = false;
                $verification['message'] = sprintf(
                    'Provider payment evidence was rejected (%s).',
                    sanitize_key((string) ($completion['error_code'] ?? 'provider_payment_binding_invalid'))
                );
            } else {
                $verification['transaction_id'] = (string) ($completion['transaction_id'] ?? '');
            }
        }

        if (! empty($verification['charged'])) {
            $transaction_id = (string) ($verification['transaction_id'] ?? '');
            $fresh_order    = wc_get_order($order->get_id());

            if (! $fresh_order instanceof \WC_Order || ! $fresh_order->is_paid()) {
                $verification['charged'] = false;
                $verification['message'] = 'Verified provider payment did not persist on the renewal order.';
            } else {
                $order = $fresh_order;
            }
        }

        if (! empty($verification['charged'])) {
            $transaction_id = (string) ($verification['transaction_id'] ?? '');

            $order->delete_meta_data('_arraysubs_pending_deadline');

            // Persist the payment reference so the host gateway plugin can
            // refund this order later — reconciled orders may never have gone
            // through the delegate's own bookkeeping.
            if ('mollie' === $gateway->getGatewaySlug() && 0 === strpos($transaction_id, 'tr_') && '' === (string) $order->get_meta('_mollie_payment_id', true)) {
                $order->update_meta_data('_mollie_payment_id', sanitize_text_field($transaction_id));
            }

            $order->save();
            $order->add_order_note(__('Reconciled from the gateway: this renewal settled but no notification arrived.', 'arraysubs'));

            $persisted = GatewayMetaStore::persist(
                $subscription_id,
                ['_last_gateway_transaction_id' => $transaction_id]
            );
            if (is_wp_error($persisted)) {
                PaymentLoggingService::logPayment(
                    $gateway->getGatewaySlug(),
                    $subscription_id,
                    sprintf(
                        'Could not persist reconciled gateway transaction metadata (%s).',
                        sanitize_key($persisted->get_error_code())
                    ),
                    'error'
                );

                $this->queueGatewayMetaRetry(
                    $subscription_id,
                    $order->get_id(),
                    '',
                    1,
                    time() + 60,
                    $gateway->getGatewaySlug()
                );
            }

            PaymentLoggingService::logPayment(
                $gateway->getGatewaySlug(),
                $subscription_id,
                sprintf('Pending renewal order #%d reconciled as paid.', $order->get_id())
            );

            return;
        }

        // The gateway may know more than "not paid": a failure whose
        // notification was lost, or a bank debit still being collected.
        if (
            method_exists($gateway, 'reconcileUnsettledRenewal')
            && $gateway->reconcileUnsettledRenewal($subscription_id, $order, $verification, $expired)
        ) {
            return;
        }

        if (! $expired) {
            // Refresh the modified date so third-party unpaid-order reapers
            // keyed on order age (the Mollie plugin ships one) do not cancel
            // an order whose payment is still settling.
            $order->set_date_modified(current_time('mysql'));
            $order->save();

            return;
        }

        $order->delete_meta_data('_arraysubs_pending_deadline');
        $this->clearUnconfirmedRenewalTransaction($order);
        $order->save();

        // Dunning already recorded this failure if the order is failed; a
        // second failure email days later would only confuse the customer.
        if ($order->has_status('failed')) {
            return;
        }

        // The verification message can carry raw API/exception text; that
        // belongs in the log, while the failure event (which reaches customer
        // emails) gets a fixed, readable message.
        $diagnostic = (string) ($verification['message'] ?? '');
        $message    = __('The gateway never confirmed this renewal payment.', 'arraysubs');

        if ('' !== $diagnostic) {
            PaymentLoggingService::log($gateway->getGatewaySlug(), 'warning', sprintf('Pending renewal order #%d expired unconfirmed: %s', $order->get_id(), $diagnostic));
        }

        PaymentLoggingService::logPaymentFailure(
            $gateway->getGatewaySlug(),
            $subscription_id,
            $order,
            'processing_error',
            $message
        );

        if (! $order->has_status(['failed', 'cancelled'])) {
            $order->update_status(
                'failed',
                __('Renewal payment was never confirmed by the gateway within the settlement window.', 'arraysubs')
            );
        }

        do_action('arraysubs_gateway_payment_failed', $subscription_id, $order->get_id(), $message, $gateway->getGatewaySlug());
    }

    /**
     * Clear an unconfirmed payment that still stands as the transaction of a
     * renewal order that was never paid, once its settlement deadline passed.
     *
     * Left in place, the unpaid renewal would count as paid: Retry Payment
     * would not find it and the cycle would get a second invoice. Matches the
     * payment the delegate recorded as pending (Mollie records a pending
     * payment as the transaction) and the charge WooCommerce Stripe stored when
     * the order went on hold while the payment settled. The payment's own
     * reference (`_mollie_payment_id`, `_stripe_intent_id`) stays, so the next
     * attempt resolves that payment before it charges again. The caller saves
     * the order.
     *
     * @param \WC_Order $order Renewal order whose deadline expired.
     * @return void
     */
    private function clearUnconfirmedRenewalTransaction(\WC_Order $order): void
    {
        $transaction_id = (string) $order->get_transaction_id();

        if ('' === $transaction_id || null !== $order->get_date_paid('edit')) {
            return;
        }

        foreach (['_arraysubs_pending_transaction_id', '_arraysubs_settlement_txn'] as $meta_key) {
            $reference = (string) $order->get_meta($meta_key, true);

            if ('' !== $reference && hash_equals($reference, $transaction_id)) {
                $order->set_transaction_id('');

                return;
            }
        }
    }
}
