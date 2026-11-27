<?php

/**
 * Stripe Async Failure Trait
 *
 * Records a renewal payment that Stripe reports as failed after the charge
 * request returned, such as a bank debit that was still processing, the same
 * way as a decline returned while charging.
 *
 * @package ArraySubs\Features\AutomaticPayments\Gateways\Stripe\Traits
 */

namespace ArraySubs\Features\AutomaticPayments\Gateways\Stripe\Traits;

defined('ABSPATH') || exit;

use ArraySubs\Supports\ActionScheduler;
use ArraySubs\Supports\GatewayMetaStore;
use ArraySubs\Features\AutomaticPayments\Services\ChargeAttemptGuard;
use ArraySubs\Features\AutomaticPayments\Services\GatewayResolver;
use ArraySubs\Features\AutomaticPayments\Services\PaymentLoggingService;
use ArraySubs\Features\AutomaticPayments\Services\PaymentMetaNormalizer;
use ArraySubs\Features\RecurringBilling\Services\RenewalProcessor;

trait StripeAsyncFailureTrait
{
    /**
     * Record a failed renewal PaymentIntent that Stripe reported after the
     * charge request returned.
     *
     * Only the renewal attempt's own intent counts, and only once: a decline
     * returned while charging is reported again by webhook, and Stripe can
     * deliver the same event twice or out of order.
     *
     * @param int                  $subscription_id  Subscription ID.
     * @param \WC_Order|null       $order            Renewal order from the event.
     * @param array<string, mixed> $payload          PaymentIntent from the event.
     * @param string               $release_deadline The order's deadline, when the caller (the
     *                                               reconcile sweep) has just ruled out every
     *                                               other payment for the order; empty otherwise.
     * @return string 'not_renewal_attempt' when the intent is not an automatic
     *                renewal attempt, 'retry_later' when the failure must be
     *                processed again later, otherwise how it was handled:
     *                'recorded', 'duplicate', 'superseded', 'stale' or
     *                'not_applicable'.
     */
    private function recordAsynchronousRenewalFailure(int $subscription_id, $order, array $payload, string $release_deadline = ''): string
    {
        $intent_id = $this->extractStripeObjectId($payload['id'] ?? '');
        $metadata  = is_array($payload['metadata'] ?? null) ? $payload['metadata'] : [];

        if (
            ! $order instanceof \WC_Order
            || 'payment_intent' !== (string) ($payload['object'] ?? '')
            || 1 !== preg_match('/^pi_[A-Za-z0-9_\-]+$/D', $intent_id)
            || 'yes' !== (string) $order->get_meta('_is_renewal_order', true)
            || ! self::ownsGatewayId((string) $order->get_payment_method())
            || self::GATEWAY_SLUG !== (string) $order->get_meta(ChargeAttemptGuard::META_ATTEMPT_GATEWAY, true)
            || ! in_array(strtolower((string) ($metadata['renewal'] ?? '')), ['1', 'true', 'yes'], true)
            || $order->get_id() !== absint($metadata['order_id'] ?? 0)
            || $subscription_id !== absint($metadata['subscription_id'] ?? 0)
            || ! arraysubs_is_this_site_url((string) ($metadata['site_url'] ?? ''))
            || ! self::ownsGatewayId((string) get_post_meta($subscription_id, '_payment_gateway', true))
            || GatewayMetaStore::isDetached($subscription_id)
        ) {
            return 'not_renewal_attempt';
        }

        $linked_ids = PaymentMetaNormalizer::findSubscriptionIdsForOrder($order->get_id());
        sort($linked_ids, SORT_NUMERIC);
        if ([$subscription_id] !== $linked_ids) {
            return 'not_renewal_attempt';
        }

        // Events can arrive late or out of order: only Stripe's current view
        // of the intent counts. It is read before the lifecycle lock is taken,
        // so the lock is held briefly.
        $intent = $this->stripeRetrieve('payment_intents/' . rawurlencode($intent_id));
        if (is_wp_error($intent)) {
            return 'retry_later';
        }

        if (
            ! hash_equals($intent_id, $this->extractStripeObjectId($intent['id'] ?? ''))
            || ! $this->isProviderProvenTerminalZeroMoneyIntent($intent)
            || $this->isAuthenticationRequiredPaymentIntent($intent)
            || ! hash_equals(
                (string) $order->get_meta('_gateway_customer_id', true),
                $this->extractStripeObjectId($intent['customer'] ?? '')
            )
            || self::toSmallestUnit((float) $order->get_total(), $order->get_currency()) !== (int) ($intent['amount'] ?? -1)
            || ! hash_equals(strtolower($order->get_currency()), strtolower((string) ($intent['currency'] ?? '')))
        ) {
            return 'stale';
        }

        $error   = is_array($intent['last_payment_error'] ?? null) ? $intent['last_payment_error'] : [];
        $code    = $this->stripeFailureCode($error, 'payment_failed');
        $message = (string) ($error['message'] ?? __('Payment was declined.', 'arraysubs'));

        if (! ActionScheduler::acquireLock(ActionScheduler::HOOK_SUBSCRIPTION_MUTATION, [$subscription_id])) {
            return 'retry_later';
        }

        try {
            if (! $this->refreshLockedRenewalOrder($order) || $order->is_paid()) {
                return 'not_applicable';
            }

            // A newer attempt has started and its outcome is not known yet.
            if (ChargeAttemptGuard::requireReconcileBeforeRetry($order)) {
                return 'retry_later';
            }

            if (! hash_equals($intent_id, ChargeAttemptGuard::attemptResult($order))) {
                return 'superseded';
            }

            if (hash_equals($intent_id, (string) $order->get_meta(RenewalProcessor::RECORDED_FAILURE_META, true))) {
                // Already recorded. A later attempt that could not rule out
                // another payment left this deadline; the sweep has now.
                if (
                    '' !== $release_deadline
                    && hash_equals($release_deadline, (string) $order->get_meta('_arraysubs_pending_deadline', true))
                    && in_array((string) $order->get_meta('_stripe_intent_id', true), ['', $intent_id], true)
                    && '' === (string) $order->get_transaction_id()
                ) {
                    $order->delete_meta_data('_arraysubs_pending_deadline');
                    $order->save();
                    $this->requeueRetryUsedByUncheckedAttempt($subscription_id, $order);
                }

                return 'duplicate';
            }

            // While the bank debit was processing, WooCommerce Stripe stored
            // its charge as the order's transaction. That charge failed: left
            // in place, the renewal would count as paid, and its retry would
            // start a second order for the cycle.
            $charge_id = $this->extractStripeObjectId($intent['latest_charge'] ?? '');
            if ('' !== $charge_id && hash_equals($charge_id, (string) $order->get_transaction_id())) {
                $order->set_transaction_id('');
            }
            if ('' !== $charge_id && hash_equals($charge_id, (string) $order->get_meta('_stripe_charge_id', true))) {
                $order->delete_meta_data('_stripe_charge_id');
            }
            $order->delete_meta_data('_arraysubs_pending_deadline');
            $order->delete_meta_data(self::SETTLING_INTENT_META);
            $order->save();

            PaymentLoggingService::logPaymentFailure(self::GATEWAY_SLUG, $subscription_id, $order, $code, $message);

            // The renewal attempt's own intent failed on the method the order
            // records, so that method failed and a stop withdraws what is still
            // queued for it. A customer who confirmed this intent with another
            // method on the Pay page says nothing about the method on file.
            $attempted_method = $this->extractPaymentIntentMethodId($intent);
            $is_own_attempt   = '' === $attempted_method
                || hash_equals((string) $order->get_meta('_gateway_payment_method_id', true), $attempted_method);

            $recorded = (new RenewalProcessor())->recordProviderPaymentFailure(
                $subscription_id,
                $order,
                $message,
                $code,
                $intent_id,
                $is_own_attempt
            );

            if ('busy' === $recorded) {
                return 'retry_later';
            }

            if ('not_applicable' === $recorded) {
                // The subscription no longer takes renewal failures (ended,
                // waiting for cancellation), but the order must still say
                // that its payment failed.
                $order = wc_get_order($order->get_id());
                if ($order instanceof \WC_Order && ! $order->is_paid() && ! $order->has_status(['failed', 'cancelled', 'refunded'])) {
                    $order->update_status('failed', $message);
                }

                $this->doAction(
                    'arraysubs_gateway_payment_failed',
                    $subscription_id,
                    $order instanceof \WC_Order ? $order->get_id() : 0,
                    $message,
                    self::GATEWAY_SLUG,
                    $intent_id
                );
            }

            return $recorded;
        } finally {
            ActionScheduler::releaseLock(ActionScheduler::HOOK_SUBSCRIPTION_MUTATION, [$subscription_id]);
        }
    }

    /**
     * Answer the reconcile sweep for a renewal charge that is still waiting
     * for settlement, when Stripe can say more than "not paid".
     *
     * A failure whose webhook was lost is recorded here like any other. A
     * bank debit still processing when its window ends is given another day,
     * up to SETTLEMENT_MAX_DAYS after the charge attempt. A payment that
     * succeeded but could not complete the order is not a failure: it is
     * recorded as taken, and when the window ends the order is left for the
     * merchant instead of being failed.
     *
     * @param int                  $subscription_id Subscription ID.
     * @param \WC_Order            $order           Renewal order waiting for settlement.
     * @param array<string, mixed> $verification    Result of verifyRecentChargeForOrder().
     * @param bool                 $expired         Whether the order's deadline has passed.
     * @return bool True when handled here, false to let the sweep go on.
     */
    public function reconcileUnsettledRenewal(int $subscription_id, \WC_Order $order, array $verification, bool $expired): bool
    {
        $intent    = is_array($verification['raw'] ?? null) ? $verification['raw'] : [];
        $intent_id = $this->extractStripeObjectId($intent['id'] ?? '');

        // The sweep reaches here with a succeeded intent only when it could
        // not complete the order with it.
        if ('payment_intent' === (string) ($intent['object'] ?? '') && 'succeeded' === (string) ($intent['status'] ?? '')) {
            $this->rememberTakenRenewalPayment($order, $intent);

            if (! $expired || '' === $intent_id || ! hash_equals($intent_id, self::takenRenewalPayment($order))) {
                return false;
            }

            $this->leaveTakenRenewalForMerchant($order, $intent_id);

            return true;
        }

        if (
            'payment_intent' !== (string) ($intent['object'] ?? '')
            || '' === $intent_id
            || ! hash_equals($intent_id, ChargeAttemptGuard::attemptResult($order))
        ) {
            return false;
        }

        if ('processing' === (string) ($intent['status'] ?? '')) {
            if (! $expired) {
                return false;
            }

            $started = strtotime((string) $order->get_meta(ChargeAttemptGuard::META_ATTEMPT_AT, true) . ' UTC');
            if (false === $started || time() - $started >= self::SETTLEMENT_MAX_DAYS * DAY_IN_SECONDS) {
                return false;
            }

            $this->markOrderPendingDeadline($order, 1);
            PaymentLoggingService::logPayment(
                self::GATEWAY_SLUG,
                $subscription_id,
                sprintf('Stripe is still processing the payment for renewal order #%d; waiting one more day.', $order->get_id())
            );

            return true;
        }

        // Only an exhaustive search rules out another payment for the order.
        $deadline = ! empty($verification['conclusive'])
            ? (string) $order->get_meta('_arraysubs_pending_deadline', true)
            : '';
        $outcome  = $this->recordAsynchronousRenewalFailure($subscription_id, $order, $intent, $deadline);

        // A failure recorded earlier counts as handled once its deadline is released.
        return 'recorded' === $outcome
            || ('duplicate' === $outcome && '' !== $deadline && '' === (string) $order->get_meta('_arraysubs_pending_deadline', true));
    }

    /**
     * Queue again the retry that an attempt used up without charging, because
     * it could not rule out another payment for the order.
     *
     * The retry count does not change: this is the same retry. Only while the
     * schedule still owes one, which the stored next-retry time shows: it is
     * written when a retry is queued and cleared when retries are off, used
     * up, or stopped by a hard decline.
     *
     * @param int       $subscription_id Subscription ID.
     * @param \WC_Order $order           Renewal order.
     * @return void
     */
    private function requeueRetryUsedByUncheckedAttempt(int $subscription_id, \WC_Order $order): void
    {
        $planned_raw = (string) get_post_meta($subscription_id, '_payment_retry_next_attempt_at', true);
        $planned     = '' !== $planned_raw ? strtotime($planned_raw . ' UTC') : false;

        if (false === $planned || ! $this->queueRenewalAttempt($subscription_id, max(0, $planned - time()))) {
            return;
        }

        PaymentLoggingService::logPayment(
            self::GATEWAY_SLUG,
            $subscription_id,
            sprintf('Stripe confirmed that renewal order #%d holds no other payment, so the retry that could not check is queued again.', $order->get_id())
        );
    }

    /**
     * Remember that a renewal payment is settling when WooCommerce Stripe
     * puts the unpaid order on hold with its charge: a bank debit still
     * processing, a payment held for review, or an authorization waiting for
     * capture. The grace period waits for it for the method's settlement
     * window, at least a week.
     *
     * Only an invoice that was never paid counts. A paid order put on hold
     * (a dispute, a review opened after payment, an admin's change) is not
     * settling.
     *
     * @param int|string     $order_id          Order ID.
     * @param \WC_Order|null $order             Order, when WooCommerce passes it.
     * @param array          $status_transition WooCommerce status transition (from, to, note, manual).
     * @return void
     */
    public function rememberSettlingPayment($order_id, $order = null, $status_transition = []): void
    {
        $order = $order instanceof \WC_Order ? $order : wc_get_order(absint($order_id));

        // A late report that a payment recorded as taken is still processing
        // puts the order on hold with that payment's charge: it stays off the
        // order, and nothing about it is settling.
        $taken = $order instanceof \WC_Order ? (string) $order->get_meta(self::PAID_AFTER_ORDER_META, true) : '';
        if ('' !== $taken && ! $order->is_paid() && null === $order->get_date_paid('edit')) {
            if ($this->detachTakenRenewalPayment($order, $taken)) {
                $order->save();
            }

            return;
        }

        $txn    = $order instanceof \WC_Order ? (string) $order->get_transaction_id() : '';
        $method = $order instanceof \WC_Order ? (string) $order->get_payment_method() : '';
        $from   = is_array($status_transition) ? (string) ($status_transition['from'] ?? '') : '';

        if (
            ! $order instanceof \WC_Order
            || '' === $txn
            || ! in_array($from, ['pending', 'failed'], true)
            || ! empty($status_transition['manual'])
            || null !== $order->get_date_paid('edit')
            || 'yes' !== (string) $order->get_meta('_is_renewal_order', true)
            || (self::GATEWAY_SLUG !== $method && ! str_starts_with($method, self::GATEWAY_SLUG . '_'))
            || hash_equals($txn, (string) $order->get_meta('_arraysubs_settlement_txn', true))
        ) {
            return;
        }

        $type = sanitize_key((string) $order->get_meta('_stripe_upe_payment_type', true));
        if ('' === $type && self::GATEWAY_SLUG !== $method) {
            $type = substr($method, strlen(self::GATEWAY_SLUG) + 1);
        }

        $order->update_meta_data('_arraysubs_settlement_txn', $txn);
        $order->update_meta_data(
            '_arraysubs_settlement_until',
            (string) (time() + max(7, $this->settlementWindowDays($type)) * DAY_IN_SECONDS)
        );
        $order->save();
    }

    /**
     * Stop counting a renewal PaymentIntent as settling once Stripe has proven
     * that it ended without moving money.
     *
     * While the order's PaymentIntent is recorded as settling, the Pay page
     * takes no second payment for the renewal (RenewalPaySettlementGuard).
     * Callers pass only an intent that Stripe's current view proved terminal;
     * a newer intent recorded in the meantime is left alone.
     *
     * @param \WC_Order $order     Renewal order.
     * @param string    $intent_id PaymentIntent proven terminal with zero money.
     * @return void
     */
    private function forgetSettlingIntent(\WC_Order $order, string $intent_id): void
    {
        $settling = (string) $order->get_meta(self::SETTLING_INTENT_META, true);
        if ('' === $intent_id || '' === $settling || ! hash_equals($settling, $intent_id)) {
            return;
        }

        $order->delete_meta_data(self::SETTLING_INTENT_META);
        $order->save_meta_data();
    }

    /**
     * Make a renewal payable again when Stripe reports its settling
     * PaymentIntent failed, also when the failure is not recorded as the
     * renewal attempt's (the subscription moved to another gateway or was
     * detached, the order total changed, the order belongs to more than one
     * subscription). Otherwise the failed renewal could not be paid until its
     * settlement deadline.
     *
     * Events arrive late and out of order, so only Stripe's current view of
     * the intent counts.
     *
     * @param \WC_Order|mixed $order     Renewal order from the event.
     * @param string          $intent_id PaymentIntent the event reports failed.
     * @return void
     */
    private function releaseFailedSettlingIntent($order, string $intent_id): void
    {
        if (
            ! $order instanceof \WC_Order
            || 1 !== preg_match('/^pi_[A-Za-z0-9_\-]+$/D', $intent_id)
            || ! hash_equals((string) $order->get_meta(self::SETTLING_INTENT_META, true), $intent_id)
        ) {
            return;
        }

        $intent = $this->stripeRetrieve('payment_intents/' . rawurlencode($intent_id));
        if (
            is_wp_error($intent)
            || ! hash_equals($intent_id, $this->extractStripeObjectId($intent['id'] ?? ''))
            || ! $this->isProviderProvenTerminalZeroMoneyIntent($intent)
        ) {
            return;
        }

        // Read the order again: a charge attempt may have recorded a newer
        // intent while Stripe answered.
        $fresh = wc_get_order($order->get_id());
        if ($fresh instanceof \WC_Order && $this->refreshLockedRenewalOrder($fresh)) {
            $this->forgetSettlingIntent($fresh, $intent_id);
        }
    }

    /**
     * Ask Stripe about the settling renewal payments that the reconcile sweep
     * does not ask it about.
     *
     * The sweep asks the gateway each subscription pays with now. A renewal
     * whose Stripe debit was settling when its subscription moved to another
     * gateway, or lost its gateway, would keep its Pay page closed until the
     * deadline, also after the debit failed without its webhook reaching the
     * store. Before each sweep, Stripe is asked about each such renewal's
     * PaymentIntent: once it failed without moving money, the renewal can be
     * paid again. One still processing, or one that succeeded without
     * completing the order, is answered as the sweep answers it for a
     * subscription that still pays with Stripe (reconcileUnsettledRenewal()).
     *
     * @return void
     */
    public function reconcileSettlingIntentsElsewhere(): void
    {
        if (! ActionScheduler::acquireLock(ActionScheduler::HOOK_GATEWAY_RECONCILE, [])) {
            return;
        }

        try {
            $order_ids = wc_get_orders([
                'limit'      => 500,
                'return'     => 'ids',
                'status'     => ['pending', 'failed', 'on-hold'],
                'orderby'    => 'date',
                'order'      => 'ASC',
                'meta_query' => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
                    'relation' => 'AND',
                    [
                        'key'     => self::SETTLING_INTENT_META,
                        'compare' => 'EXISTS',
                    ],
                    [
                        'key'     => '_arraysubs_pending_deadline',
                        'compare' => 'EXISTS',
                    ],
                ],
            ]);

            foreach ((array) $order_ids as $order_id) {
                try {
                    $this->reconcileSettlingIntentElsewhere((int) $order_id);
                } catch (\Throwable $throwable) {
                    // One order must not stop the others, nor the sweep that follows.
                    PaymentLoggingService::log(
                        self::GATEWAY_SLUG,
                        'warning',
                        sprintf('Could not check the settling Stripe payment of renewal order #%1$d: %2$s', (int) $order_id, $throwable->getMessage())
                    );
                }
            }
        } catch (\Throwable $throwable) {
            PaymentLoggingService::log(self::GATEWAY_SLUG, 'warning', sprintf('Could not list settling Stripe renewal payments: %s', $throwable->getMessage()));
        } finally {
            ActionScheduler::releaseLock(ActionScheduler::HOOK_GATEWAY_RECONCILE, []);
        }
    }

    /**
     * Check one settling renewal payment for reconcileSettlingIntentsElsewhere().
     *
     * @param int $order_id Renewal order ID.
     * @return void
     */
    private function reconcileSettlingIntentElsewhere(int $order_id): void
    {
        $order = wc_get_order($order_id);
        if (! $order instanceof \WC_Order || $order->is_paid()) {
            return;
        }

        // Resolved as the sweep resolves it: the sweep itself asks Stripe
        // about a renewal whose subscription pays with Stripe.
        $subscription_ids = PaymentMetaNormalizer::findSubscriptionIdsForOrder($order->get_id());
        $subscription_id  = ! empty($subscription_ids) ? (int) $subscription_ids[0] : 0;
        $gateway          = $subscription_id > 0 ? GatewayResolver::resolveForSubscription($subscription_id) : null;

        if (null !== $gateway && self::GATEWAY_SLUG === $gateway->getGatewaySlug()) {
            return;
        }

        $intent_id = (string) $order->get_meta(self::SETTLING_INTENT_META, true);
        if (1 !== preg_match('/^pi_[A-Za-z0-9_\-]+$/D', $intent_id)) {
            return;
        }

        $intent = $this->stripeRetrieve('payment_intents/' . rawurlencode($intent_id));
        if (is_wp_error($intent) || ! hash_equals($intent_id, $this->extractStripeObjectId($intent['id'] ?? ''))) {
            return;
        }

        if ($this->isProviderProvenTerminalZeroMoneyIntent($intent)) {
            if ($this->refreshLockedRenewalOrder($order)) {
                $this->forgetSettlingIntent($order, $intent_id);
            }

            return;
        }

        $deadline = (string) $order->get_meta('_arraysubs_pending_deadline', true);

        $this->reconcileUnsettledRenewal(
            $subscription_id,
            $order,
            [
                'found'          => true,
                'charged'        => false,
                'conclusive'     => false,
                'transaction_id' => $intent_id,
                'message'        => '',
                'raw'            => $intent,
            ],
            '' !== $deadline && strtotime($deadline . ' UTC') < time()
        );
    }

    /**
     * The renewal's own Stripe payment that succeeded while the order could
     * not be marked paid with it, if any.
     *
     * rememberTakenRenewalPayment() records it when the payment no longer
     * matched the order exactly (an edited total, the subscription moved to
     * another gateway or ended). Until the merchant marks the order paid
     * (reattachTakenPaymentWhenPaid()) or cancels it, or Stripe reports the
     * payment refunded in full (releaseRefundedTakenRenewalPayment()), the
     * renewal is not paid again (RenewalPaySettlementGuard), and the order
     * does not hold the payment (detachTakenRenewalPayment()).
     *
     * @param \WC_Order $order Renewal order.
     * @return string PaymentIntent ID, or '' when there is none.
     */
    public static function takenRenewalPayment(\WC_Order $order): string
    {
        $taken = (string) $order->get_meta(self::PAID_AFTER_ORDER_META, true);

        if (
            '' === $taken
            || $order->is_paid()
            || null !== $order->get_date_paid('edit')
            || $order->has_status(['cancelled', 'refunded'])
        ) {
            return '';
        }

        return $taken;
    }

    /**
     * Record that Stripe took a renewal's own payment that could not complete
     * the order, and tell the merchant once.
     *
     * Only a succeeded ArraySubs renewal PaymentIntent for this order of this
     * site counts. Its amount may differ from the order's: an edited total is
     * one reason why the payment no longer matches. A payment Stripe already
     * reported refunded in full no longer counts. The payment is kept off
     * the order (detachTakenRenewalPayment()), also when it is reported
     * again.
     *
     * @param \WC_Order            $order  Unpaid renewal order.
     * @param array<string, mixed> $intent PaymentIntent as Stripe reported it.
     * @return void
     */
    private function rememberTakenRenewalPayment(\WC_Order $order, array $intent): void
    {
        $intent_id = $this->extractStripeObjectId($intent['id'] ?? '');
        $metadata  = is_array($intent['metadata'] ?? null) ? $intent['metadata'] : [];

        if (
            'payment_intent' !== (string) ($intent['object'] ?? '')
            || 'succeeded' !== (string) ($intent['status'] ?? '')
            || 1 !== preg_match('/^pi_[A-Za-z0-9_\-]+$/D', $intent_id)
            || $order->get_id() !== absint($metadata['order_id'] ?? 0)
            || ! in_array(strtolower((string) ($metadata['renewal'] ?? '')), ['1', 'true', 'yes'], true)
            || ! arraysubs_is_this_site_url((string) ($metadata['site_url'] ?? ''))
            || 'yes' !== (string) $order->get_meta('_is_renewal_order', true)
            || $order->is_paid()
            || null !== $order->get_date_paid('edit')
            || $order->has_status(['cancelled', 'refunded'])
            || hash_equals((string) $order->get_meta(self::REFUNDED_TAKEN_META, true), $intent_id)
        ) {
            return;
        }

        $charge_id = $this->takenChargeIdFromIntent($intent);

        if (hash_equals((string) $order->get_meta(self::PAID_AFTER_ORDER_META, true), $intent_id)) {
            if ($this->detachTakenRenewalPayment($order, $intent_id, $charge_id)) {
                $order->save();
            }

            return;
        }

        // Note first: a repeated note beats a lost one.
        $order->add_order_note(sprintf(
            /* translators: %s: Stripe PaymentIntent ID */
            __('Stripe took payment %s for this renewal, but the order could not be marked paid with it because the order or its subscription no longer matches that payment (for example, the order total or the subscription\'s payment method changed). To keep the payment, mark the order paid (Processing or Completed); the payment is then recorded on the order and can be refunded from it. Otherwise, refund the payment in full in your Stripe dashboard; no refund is recorded on this order, and the customer can then pay this renewal again. Until then, the customer cannot pay this renewal again.', 'arraysubs'),
            $intent_id
        ));

        $order->update_meta_data(self::PAID_AFTER_ORDER_META, $intent_id);
        $this->detachTakenRenewalPayment($order, $intent_id, $charge_id);
        $order->save();

        PaymentLoggingService::log(
            self::GATEWAY_SLUG,
            'warning',
            sprintf('Stripe payment %1$s for renewal order #%2$d succeeded but could not complete the order. Manual check required.', $intent_id, $order->get_id())
        );
    }

    /**
     * Record a renewal's own Stripe payment that a retry's pre-charge check
     * found succeeded but could not complete the order with. The retry then
     * charges nothing, and only this record keeps the renewal from being paid
     * again on the Pay page.
     *
     * @param mixed           $verification    Pre-retry verification result.
     * @param int             $subscription_id Subscription ID.
     * @param \WC_Order|mixed $order           Renewal order.
     * @return mixed
     */
    public function rememberTakenPaymentFromRetryCheck($verification, $subscription_id = 0, $order = null)
    {
        unset($subscription_id);

        if (
            is_array($verification)
            && ! empty($verification['charged'])
            && empty($verification['completed'])
            && $order instanceof \WC_Order
            && is_array($verification['raw'] ?? null)
        ) {
            $this->rememberTakenRenewalPayment($order, $verification['raw']);
        }

        return $verification;
    }

    /**
     * End the settlement window of a renewal whose own payment Stripe took,
     * without failing the order: a failure would tell the customer that a
     * payment Stripe took had failed, and invite a second payment.
     *
     * @param \WC_Order $order     Unpaid renewal order.
     * @param string    $intent_id The PaymentIntent Stripe took.
     * @return void
     */
    private function leaveTakenRenewalForMerchant(\WC_Order $order, string $intent_id): void
    {
        $order->delete_meta_data('_arraysubs_pending_deadline');
        $order->delete_meta_data(self::SETTLING_INTENT_META);
        $order->save();

        $order->add_order_note(sprintf(
            /* translators: %s: Stripe PaymentIntent ID */
            __('The settlement window for this renewal has ended. The order was not marked failed because Stripe took payment %s for it. To keep that payment, mark the order paid (Processing or Completed); the payment is then recorded on the order and can be refunded from it. Otherwise, refund the payment in full in your Stripe dashboard; no refund is recorded on this order, and the customer can then pay this renewal again. Until then, the customer cannot pay this renewal again.', 'arraysubs'),
            $intent_id
        ));

        PaymentLoggingService::log(
            self::GATEWAY_SLUG,
            'warning',
            sprintf('Renewal order #%1$d was left for a manual check at the end of its settlement window: Stripe took payment %2$s for it.', $order->get_id(), $intent_id)
        );
    }

    /**
     * Let go of a renewal whose own payment Stripe took without completing
     * the order (takenRenewalPayment()) once Stripe reports that payment
     * refunded in full. The renewal then awaits payment again: a held order
     * goes back to Pending payment, its Pay page opens, the payment's
     * settlement window ends, and the refunded payment is never recorded as
     * taken for it again. For an order that no longer awaits payment
     * (cancelled, or marked paid with another payment), the payment only
     * stops counting as taken.
     *
     * A partial refund changes nothing: Stripe still holds the rest of the
     * payment, and the merchant decides about the order.
     *
     * @param \WC_Order|mixed      $order  Order the refund event resolved to.
     * @param array<string, mixed> $charge Refunded Charge from the event.
     * @return bool True when the renewal was let go and awaits payment again.
     */
    private function releaseRefundedTakenRenewalPayment($order, array $charge): bool
    {
        if (is_array($charge['data']['object'] ?? null)) {
            $charge = $charge['data']['object'];
        }

        $intent_id = $this->extractStripeObjectId($charge['payment_intent'] ?? '');
        $captured  = (int) ($charge['amount_captured'] ?? $charge['amount'] ?? 0);
        $refunded  = (int) ($charge['amount_refunded'] ?? 0);

        if (
            ! $order instanceof \WC_Order
            || 'charge' !== (string) ($charge['object'] ?? '')
            || 1 !== preg_match('/^pi_[A-Za-z0-9_\-]+$/D', $intent_id)
            || (empty($charge['refunded']) && ($captured <= 0 || $refunded < $captured))
        ) {
            return false;
        }

        // Read the order again: the refund may have been recorded on it, and
        // may have refunded it, meanwhile. Besides a payment recorded as taken,
        // the unpaid renewal's own attempt payment counts too: refunded before
        // the renewal was completed with it, it must not complete it later.
        // A payment still recorded as taken for an order that no longer
        // awaits payment (cancelled, or marked paid with another payment) is
        // only forgotten: it is never put on the order as its payment later
        // (reattachTakenPaymentWhenPaid()), and an order reopened for payment
        // can be paid again.
        $fresh = wc_get_order($order->get_id());
        if (! $fresh instanceof \WC_Order) {
            return false;
        }

        $was_taken = hash_equals((string) $fresh->get_meta(self::PAID_AFTER_ORDER_META, true), $intent_id);
        $awaiting  = ! $fresh->is_paid()
            && null === $fresh->get_date_paid('edit')
            && ! $fresh->has_status(['cancelled', 'refunded']);

        if (
            ! $was_taken
            && (
                ! $awaiting
                || (
                    ! hash_equals((string) $fresh->get_meta('_stripe_intent_id', true), $intent_id)
                    && ! hash_equals(ChargeAttemptGuard::attemptResult($fresh), $intent_id)
                )
            )
        ) {
            return false;
        }

        $stored_intent = (string) $fresh->get_meta('_stripe_intent_id', true);

        $fresh->delete_meta_data(self::PAID_AFTER_ORDER_META);
        $fresh->delete_meta_data(self::TAKEN_CHARGE_META);
        $fresh->update_meta_data(self::REFUNDED_TAKEN_META, $intent_id);

        // Nothing of this payment settles or pays any more, so detach it: on
        // the Pay page WooCommerce Stripe completes an order with a stored
        // succeeded PaymentIntent without charging, and ArraySubs' checks
        // would report it as charged. A newer PaymentIntent keeps its window;
        // a payment recorded as taken was kept off the order already
        // (detachTakenRenewalPayment()), and its window ends with it.
        if (hash_equals($stored_intent, $intent_id) || ($was_taken && '' === $stored_intent)) {
            $fresh->delete_meta_data('_arraysubs_pending_deadline');
            $fresh->delete_meta_data('_stripe_intent_id');
        }
        if (hash_equals((string) $fresh->get_meta('_arraysubs_pending_transaction_id', true), $intent_id)) {
            $fresh->delete_meta_data('_arraysubs_pending_transaction_id');
        }
        if (hash_equals((string) $fresh->get_meta(self::SETTLING_INTENT_META, true), $intent_id)) {
            $fresh->delete_meta_data(self::SETTLING_INTENT_META);
        }

        $charge_id = $this->extractStripeObjectId($charge['id'] ?? '');
        $txn       = (string) $fresh->get_transaction_id();
        if ('' !== $txn && (hash_equals($txn, $intent_id) || ('' !== $charge_id && hash_equals($txn, $charge_id)))) {
            $fresh->set_transaction_id('');
        }
        if ('' !== $charge_id && hash_equals((string) $fresh->get_meta('_stripe_charge_id', true), $charge_id)) {
            $fresh->delete_meta_data('_stripe_charge_id');
        }

        // WooCommerce Stripe holds an unpaid order while its debit settles.
        // The renewal awaits payment again, which WooCommerce takes only for
        // a pending or failed order: held, neither the customer nor the next
        // automatic charge could pay it.
        if ($awaiting && $fresh->has_status('on-hold')) {
            $fresh->set_status('pending');
        }
        $fresh->save();

        // The next charge gets a fresh idempotency key.
        $this->bumpAttemptSequence($fresh);

        if (! $awaiting) {
            $fresh->add_order_note(sprintf(
                /* translators: %s: Stripe PaymentIntent ID */
                __('Stripe refunded payment %s in full, so it can no longer be recorded as this renewal\'s payment.', 'arraysubs'),
                $intent_id
            ));

            return false;
        }

        $fresh->add_order_note(sprintf(
            /* translators: %s: Stripe PaymentIntent ID */
            __('Stripe refunded payment %s in full, so it no longer pays this renewal, which awaits payment again.', 'arraysubs'),
            $intent_id
        ));

        PaymentLoggingService::log(
            self::GATEWAY_SLUG,
            'warning',
            sprintf('Stripe refunded payment %1$s for unpaid renewal order #%2$d in full; the renewal awaits payment again.', $intent_id, $fresh->get_id())
        );

        return true;
    }

    /**
     * Keep a payment recorded as taken off the unpaid order it could not pay.
     *
     * WooCommerce Stripe finds an order by its transaction ID and by its
     * stored PaymentIntent. While the unpaid order holds the payment there, a
     * dashboard refund of it is recorded as a refund of the order (which
     * marks the order Refunded, or limits its later refunds), a late success
     * report completes the order with it, and a review puts the order on
     * hold. Only ArraySubs' own markers keep the PaymentIntent and its charge
     * until the order is marked paid (reattachTakenPaymentWhenPaid()) or the
     * payment is refunded in full (releaseRefundedTakenRenewalPayment()).
     * The caller saves the order.
     *
     * @param \WC_Order $order     Unpaid renewal order.
     * @param string    $intent_id The PaymentIntent recorded as taken.
     * @param string    $charge_id Its charge, when known.
     * @return bool Whether the order changed.
     */
    private function detachTakenRenewalPayment(\WC_Order $order, string $intent_id, string $charge_id = ''): bool
    {
        $changed = false;

        if ('' !== $charge_id && ! hash_equals((string) $order->get_meta(self::TAKEN_CHARGE_META, true), $charge_id)) {
            $order->update_meta_data(self::TAKEN_CHARGE_META, $charge_id);
            $changed = true;
        }

        $references = array_values(array_filter([$intent_id, (string) $order->get_meta(self::TAKEN_CHARGE_META, true)]));

        if ('' !== $intent_id && hash_equals((string) $order->get_meta('_stripe_intent_id', true), $intent_id)) {
            $order->delete_meta_data('_stripe_intent_id');
            $changed = true;
        }
        if (in_array((string) $order->get_transaction_id(), $references, true)) {
            $order->set_transaction_id('');
            $changed = true;
        }
        if (in_array((string) $order->get_meta('_stripe_charge_id', true), $references, true)) {
            $order->delete_meta_data('_stripe_charge_id');
            $changed = true;
        }

        return $changed;
    }

    /**
     * Put a payment recorded as taken back on its renewal order once the
     * order is marked paid (Processing or Completed): the merchant keeps the
     * payment. The order then holds it as its transaction, PaymentIntent and
     * charge, so it is refunded from the order, and its refunds reach the
     * order, as for any paid renewal.
     *
     * An order that now holds another payment, or that is no longer paid with
     * Stripe, keeps what it holds.
     *
     * @param int|string     $order_id Order ID.
     * @param string         $from     Previous status.
     * @param string         $to       New status.
     * @param \WC_Order|null $order    Order.
     * @return void
     */
    public function reattachTakenPaymentWhenPaid($order_id, $from = '', $to = '', $order = null): void
    {
        unset($from);

        if (! in_array((string) $to, wc_get_is_paid_statuses(), true)) {
            return;
        }

        $order     = $order instanceof \WC_Order ? $order : wc_get_order(absint($order_id));
        $intent_id = $order instanceof \WC_Order ? (string) $order->get_meta(self::PAID_AFTER_ORDER_META, true) : '';

        if (1 !== preg_match('/^pi_[A-Za-z0-9_\-]+$/D', $intent_id)) {
            return;
        }

        $method    = (string) $order->get_payment_method();
        $charge_id = (string) $order->get_meta(self::TAKEN_CHARGE_META, true);
        $txn       = (string) $order->get_transaction_id();

        if (
            (self::GATEWAY_SLUG !== $method && ! str_starts_with($method, self::GATEWAY_SLUG . '_'))
            || ! in_array($txn, ['', $intent_id, $charge_id], true)
            || ! in_array((string) $order->get_meta('_stripe_intent_id', true), ['', $intent_id], true)
        ) {
            return;
        }

        if ('' === $txn && '' !== $charge_id) {
            $order->set_transaction_id($charge_id);
        }
        $order->update_meta_data('_stripe_intent_id', $intent_id);
        if ('' !== $charge_id && '' === (string) $order->get_meta('_stripe_charge_id', true)) {
            $order->update_meta_data('_stripe_charge_id', $charge_id);
        }
        // The PaymentIntent succeeded, so its charge was captured: WooCommerce
        // Stripe refunds it instead of voiding it as an authorization.
        $order->update_meta_data('_stripe_charge_captured', 'yes');
        $order->delete_meta_data(self::PAID_AFTER_ORDER_META);
        $order->delete_meta_data(self::TAKEN_CHARGE_META);
        $order->save();

        $order->add_order_note(sprintf(
            /* translators: %s: Stripe PaymentIntent ID */
            __('This renewal order is now marked paid, so Stripe payment %s is recorded as its payment.', 'arraysubs'),
            $intent_id
        ));
    }

    /**
     * Keep WooCommerce Stripe's PaymentIntent webhooks from changing a renewal
     * whose own payment is recorded as taken (takenRenewalPayment()).
     *
     * WooCommerce Stripe finds the order of a PaymentIntent webhook through
     * the PaymentIntent's metadata as well, so detaching the payment does not
     * stop them: a late payment_intent.processing would put the unpaid order
     * on hold and send the New order email, a late
     * payment_intent.payment_failed of an earlier attempt would mark it
     * failed and send the Failed order email, and a late
     * payment_intent.succeeded would queue a job for a PaymentIntent the
     * order no longer holds. The merchant decides about that payment, so none
     * of them processes the order meanwhile.
     *
     * @param mixed $statuses Order statuses WooCommerce Stripe may process.
     * @param mixed $order    The webhook's order.
     * @return mixed
     */
    public function skipOfficialProcessingOfTakenRenewal($statuses, $order = null)
    {
        if ($order instanceof \WC_Order && '' !== self::takenRenewalPayment($order)) {
            return [];
        }

        return $statuses;
    }

    /**
     * The charge of a PaymentIntent as Stripe reports it: a card charge
     * (ch_) or a bank debit (py_).
     *
     * @param array<string, mixed> $intent PaymentIntent.
     * @return string Charge ID, or '' when unknown.
     */
    private function takenChargeIdFromIntent(array $intent): string
    {
        $charge_id = $this->extractStripeObjectId($intent['latest_charge'] ?? '');

        if ('' === $charge_id && is_array($intent['charges']['data'][0] ?? null)) {
            $charge_id = $this->extractStripeObjectId($intent['charges']['data'][0]);
        }

        return 1 === preg_match('/^(?:ch|py)_[A-Za-z0-9_\-]+$/D', $charge_id) ? $charge_id : '';
    }

    /**
     * Days a processing renewal charge is given before the reconcile sweep
     * looks again, by payment method.
     *
     * Stripe confirms card payments at once. Bank debits can take several
     * business days, a SEPA debit up to 14.
     *
     * @param string $payment_method_type Stripe payment method type.
     * @return int
     */
    private function settlementWindowDays(string $payment_method_type): int
    {
        $windows = [
            'sepa_debit'      => 21,
            'bacs_debit'      => 10,
            'acss_debit'      => 10,
            'au_becs_debit'   => 7,
            'us_bank_account' => 7,
        ];

        return $windows[$payment_method_type] ?? 2;
    }
}
