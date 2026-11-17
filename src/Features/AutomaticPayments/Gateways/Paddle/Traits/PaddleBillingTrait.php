<?php

/**
 * Paddle Billing Trait
 *
 * Split from PaddleGateway.php — verbatim method moves only, no logic changes.
 *
 * @package ArraySubs\Features\AutomaticPayments\Gateways\Paddle\Traits
 */

namespace ArraySubs\Features\AutomaticPayments\Gateways\Paddle\Traits;

defined('ABSPATH') || exit;

use ArraySubs\Features\AutomaticPayments\Services\PaymentLoggingService;
use ArraySubs\Features\AutomaticPayments\Services\TwoWaySyncGuard;
use ArraySubs\Features\Emails\Services\EmailManager;
use ArraySubs\Features\RecurringBilling\Services\OrderCreation;
use ArraySubs\Features\RecurringBilling\Services\RenewalScheduler;
use ArraySubs\Supports\ActionScheduler;
use ArraySubs\Supports\GatewayMetaStore;
use ArraySubs\Supports\GatewayRemoteCancellation;

trait PaddleBillingTrait
{
    /**
     * Whether this order is an early renewal ArraySubs should charge now.
     *
     * @param \WC_Order $order Renewal order.
     * @return bool
     */
    private function isPaddleEarlyRenewalOrder(\WC_Order $order): bool
    {
        return 'yes' === (string) $order->get_meta('_arraysubs_early_renewal', true)
            && $this->supportsSubscriptionCapability('early_renewal');
    }

    /**
     * Charge an early renewal at Paddle and move its next billing date.
     *
     * This is two provider operations that must both land, and the failure mode
     * between them is a genuine double charge: `POST /subscriptions/{id}/charge`
     * bills immediately but explicitly does **not** move `next_billed_at`, so
     * without the second call Paddle bills again on the original date for a
     * period the customer has already paid for.
     *
     * The sequence is therefore: record the intent, charge, verify the charge,
     * move the date, confirm it moved, commit. If the move fails, the charge is
     * still real and the order is completed — but early renewals are blocked for
     * this subscription and an administrator is told, because no automatic
     * recovery can undo a charge Paddle has already taken.
     *
     * @param int       $subscription_id Subscription post ID.
     * @param \WC_Order $order           Early renewal order.
     * @param string    $paddle_sub_id   Paddle subscription ID.
     * @return array{success: bool, transaction_id: string, message: string, raw: array}
     */
    private function processPaddleEarlyRenewal(
        int $subscription_id,
        \WC_Order $order,
        string $paddle_sub_id
    ): array {
        if ($this->paddleEarlyRenewalIsBlocked($subscription_id)) {
            return [
                'success'        => false,
                'transaction_id' => '',
                'message'        => __('Early renewal is paused for this subscription because a previous one needs an administrator to resolve it.', 'arraysubs'),
                'raw'            => [],
            ];
        }

        $intent = $order->get_meta(self::META_PADDLE_EARLY_RENEWAL_INTENT, true);

        // An intent already recorded means a previous attempt reached Paddle. Its
        // outcome is unknown from here, so this attempt must not charge again.
        if (is_array($intent) && 'charging' === (string) ($intent['state'] ?? '')) {
            return [
                'success'        => false,
                'transaction_id' => '',
                'message'        => __('A previous early renewal attempt for this order is still unresolved, so it was not charged again.', 'arraysubs'),
                'raw'            => [],
            ];
        }

        $subscription = $this->getApi()->getSubscription($paddle_sub_id);

        if (is_wp_error($subscription)) {
            return [
                'success'        => false,
                'transaction_id' => '',
                'message'        => __('Paddle could not be reached, so the early renewal was not charged.', 'arraysubs'),
                'raw'            => [],
            ];
        }

        $original_next = (string) ($subscription['next_billed_at'] ?? '');
        $items         = $this->buildPaddleEarlyRenewalChargeItems($subscription);

        if ('' === $original_next || [] === $items) {
            return [
                'success'        => false,
                'transaction_id' => '',
                'message'        => __('Paddle did not report a billing date and items for this subscription, so the early renewal was not charged.', 'arraysubs'),
                'raw'            => [],
            ];
        }

        // The date the subscription must end up on: one billing period past the
        // one Paddle currently holds. Derived from the provider's own date, not
        // from local state, so a drifted local date cannot skip a period.
        $target_next = $this->advancePaddleBillingDate($subscription_id, $original_next);

        if ('' === $target_next) {
            return [
                'success'        => false,
                'transaction_id' => '',
                'message'        => __('The next billing date after this early renewal could not be calculated, so nothing was charged.', 'arraysubs'),
                'raw'            => [],
            ];
        }

        // Recorded before the charge: if the response is lost, this is what stops
        // a retry from charging a second time.
        if (! $this->persistPaddleEarlyRenewalIntent($order, [
            'state'          => 'charging',
            'original_next'  => $original_next,
            'target_next'    => $target_next,
            'amount'         => wc_format_decimal((string) $order->get_total(), wc_get_price_decimals()),
            'currency'       => strtoupper((string) $order->get_currency()),
            'claimed_at'     => current_time('mysql', true),
        ])) {
            return [
                'success'        => false,
                'transaction_id' => '',
                'message'        => __('The early renewal could not be recorded safely, so it was not charged.', 'arraysubs'),
                'raw'            => [],
            ];
        }

        $charge = $this->getApi()->createOneTimeCharge($paddle_sub_id, [
            'items'              => $items,
            'effective_from'     => 'immediately',
            // A failed payment must not alter the subscription.
            'on_payment_failure' => 'prevent_change',
        ]);

        if (is_wp_error($charge)) {
            // Paddle has no idempotency key for this call, so a transport failure
            // leaves the outcome genuinely unknown. Park it: never report failure
            // (which would let another attempt charge) and never report success.
            $this->persistPaddleEarlyRenewalIntent($order, [
                'state'         => 'charge_unknown',
                'original_next' => $original_next,
                'target_next'   => $target_next,
                'error'         => $charge->get_error_message(),
                'observed_at'   => current_time('mysql', true),
            ]);

            $this->blockPaddleEarlyRenewal(
                $subscription_id,
                __('An early renewal charge was sent to Paddle but its outcome is unknown. Check the subscription in your Paddle dashboard: if the charge went through, its next billing date still needs moving forward by one period.', 'arraysubs')
            );

            $this->markPaddleRenewalPendingReconciliation($order);

            return [
                'success'        => false,
                'transaction_id' => '',
                'message'        => __('Paddle did not confirm the early renewal charge. It will be reconciled before anything is charged again.', 'arraysubs'),
                'raw'            => [],
            ];
        }

        $transaction_id = (string) ($charge['id'] ?? '');

        if (1 !== preg_match('/^txn_[A-Za-z0-9_-]+$/D', $transaction_id)) {
            $this->persistPaddleEarlyRenewalIntent($order, [
                'state'         => 'charge_unknown',
                'original_next' => $original_next,
                'target_next'   => $target_next,
                'error'         => 'missing_transaction_id',
                'observed_at'   => current_time('mysql', true),
            ]);

            $this->blockPaddleEarlyRenewal(
                $subscription_id,
                __('Paddle accepted an early renewal charge without returning a transaction, so ArraySubs cannot verify it. Check the subscription in your Paddle dashboard.', 'arraysubs')
            );

            $this->markPaddleRenewalPendingReconciliation($order);

            return [
                'success'        => false,
                'transaction_id' => '',
                'message'        => __('Paddle did not return a transaction for the early renewal charge.', 'arraysubs'),
                'raw'            => [],
            ];
        }

        // Now move the date. The charge has already happened, so from here the
        // question is no longer "did it work" but "is the schedule correct".
        $moved = $this->scheduleRemoteBillingDate($subscription_id, $this->toUtcMysql($target_next), [
            'reason' => 'early_renewal',
        ]);

        if (empty($moved['success'])) {
            $this->persistPaddleEarlyRenewalIntent($order, [
                'state'          => 'schedule_unmoved',
                'original_next'  => $original_next,
                'target_next'    => $target_next,
                'transaction_id' => $transaction_id,
                'error'          => (string) ($moved['message'] ?? ''),
                'observed_at'    => current_time('mysql', true),
            ]);

            // Loud, and blocking: the customer has paid and Paddle will bill
            // again on the original date unless someone moves it.
            $this->blockPaddleEarlyRenewal(
                $subscription_id,
                sprintf(
                    /* translators: 1: Paddle transaction ID, 2: original billing date */
                    __('URGENT: an early renewal was charged at Paddle (transaction %1$s) but its next billing date could not be moved, so Paddle will charge again on %2$s for a period the customer has already paid for. Move the next billing date forward by one period in your Paddle dashboard, then clear this block. Further early renewals are stopped for this subscription until you do.', 'arraysubs'),
                    $transaction_id,
                    $original_next
                )
            );

            PaymentLoggingService::logPayment(
                $this->id,
                $subscription_id,
                sprintf(
                    'Early renewal charged (%1$s) but next_billed_at could not be moved: %2$s',
                    $transaction_id,
                    (string) ($moved['message'] ?? 'unknown')
                ),
                'critical'
            );
        } else {
            $this->persistPaddleEarlyRenewalIntent($order, [
                'state'          => 'completed',
                'original_next'  => $original_next,
                'target_next'    => (string) $moved['next_billing_date'],
                'transaction_id' => $transaction_id,
                'observed_at'    => current_time('mysql', true),
            ]);
        }

        // The money moved either way, so the order is settled either way. The
        // schedule problem is recorded against the subscription, not hidden by
        // failing an order the customer has paid.
        return [
            'success'        => true,
            'transaction_id' => $transaction_id,
            'message'        => empty($moved['success'])
                ? __('The early renewal was charged, but the next billing date needs an administrator to correct it.', 'arraysubs')
                : __('The early renewal was charged and the next billing date moved forward.', 'arraysubs'),
            'raw'            => is_array($charge) ? $charge : [],
        ];
    }

    /**
     * Build the charge items for an early renewal from Paddle's own subscription.
     *
     * @param array $subscription Paddle subscription object.
     * @return array<int, array<string, mixed>>
     */
    private function buildPaddleEarlyRenewalChargeItems(array $subscription): array
    {
        $items = [];

        foreach ((array) ($subscription['items'] ?? []) as $item) {
            if (! is_array($item)) {
                continue;
            }

            $price_id = (string) ($item['price']['id'] ?? '');

            if (1 !== preg_match('/^pri_[A-Za-z0-9_-]+$/D', $price_id)) {
                return [];
            }

            $items[] = [
                'price_id' => $price_id,
                'quantity' => max(1, (int) ($item['quantity'] ?? 1)),
            ];
        }

        return $items;
    }

    /**
     * The billing date one period after the one Paddle currently holds.
     *
     * @param int    $subscription_id Subscription post ID.
     * @param string $current         Paddle's current next_billed_at.
     * @return string ISO-8601 date, or an empty string.
     */
    private function advancePaddleBillingDate(int $subscription_id, string $current): string
    {
        try {
            $base = new \DateTimeImmutable($current, new \DateTimeZone('UTC'));
        } catch (\Exception $exception) {
            return '';
        }

        $period   = sanitize_key((string) get_post_meta($subscription_id, '_billing_period', true));
        $interval = max(1, (int) get_post_meta($subscription_id, '_billing_interval', true));

        $units = [
            'day'   => 'days',
            'week'  => 'weeks',
            'month' => 'months',
            'year'  => 'years',
        ];

        if (! isset($units[$period])) {
            return '';
        }

        $advanced = $base->modify(sprintf('+%1$d %2$s', $interval, $units[$period]));

        return $advanced instanceof \DateTimeImmutable ? $advanced->format('Y-m-d\TH:i:s\Z') : '';
    }

    /**
     * Convert an ISO-8601 provider date to the stored UTC MySQL format.
     *
     * @param string $value Provider date.
     * @return string
     */
    private function toUtcMysql(string $value): string
    {
        try {
            return (new \DateTimeImmutable($value, new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');
        } catch (\Exception $exception) {
            return '';
        }
    }

    /**
     * Persist the early-renewal intent marker and verify the readback.
     *
     * @param \WC_Order $order  Early renewal order.
     * @param array     $intent Intent state.
     * @return bool
     */
    private function persistPaddleEarlyRenewalIntent(\WC_Order $order, array $intent): bool
    {
        $order->update_meta_data(self::META_PADDLE_EARLY_RENEWAL_INTENT, $intent);
        $order->save();

        $stored = wc_get_order($order->get_id());

        if (! $stored instanceof \WC_Order) {
            return false;
        }

        $readback = $stored->get_meta(self::META_PADDLE_EARLY_RENEWAL_INTENT, true);

        return is_array($readback)
            && (string) ($readback['state'] ?? '') === (string) ($intent['state'] ?? '');
    }

    /**
     * Whether early renewal is blocked for a subscription pending admin action.
     *
     * @param int $subscription_id Subscription post ID.
     * @return bool
     */
    private function paddleEarlyRenewalIsBlocked(int $subscription_id): bool
    {
        return '' !== (string) get_post_meta($subscription_id, self::META_PADDLE_EARLY_RENEWAL_BLOCKED, true);
    }

    /**
     * Block further early renewals and tell an administrator why.
     *
     * @param int    $subscription_id Subscription post ID.
     * @param string $reason          Operator-facing explanation.
     * @return void
     */
    private function blockPaddleEarlyRenewal(int $subscription_id, string $reason): void
    {
        update_post_meta($subscription_id, self::META_PADDLE_EARLY_RENEWAL_BLOCKED, [
            'reason'      => sanitize_text_field($reason),
            'blocked_at'  => current_time('mysql', true),
        ]);

        $this->addSubscriptionPrivateNote($subscription_id, $reason);
    }

    /**
     * Enrol a Paddle renewal order in the reconciliation sweep.
     *
     * The order deliberately keeps its unpaid status: core's duplicate-invoice
     * guard only recognises pending renewal orders, so any other status here
     * would let a second invoice be generated for the same cycle. While this
     * window runs and Paddle still bills the subscription, the Pay page takes
     * no second payment for a cycle Paddle charges (RenewalPaySettlementGuard).
     *
     * @param \WC_Order $order Renewal order.
     * @return void
     */
    private function markPaddleRenewalPendingReconciliation(\WC_Order $order): void
    {
        if ('' !== (string) $order->get_meta('_arraysubs_pending_deadline', true)) {
            return;
        }

        /**
         * Filter how long a Paddle renewal may stay unconfirmed.
         *
         * Paddle runs its own dunning on a failed transaction before it gives up,
         * so the window has to outlast that rather than expire mid-recovery.
         *
         * @param int $days Days before the pending renewal is treated as dead.
         */
        $days = (int) apply_filters('arraysubs_paddle_pending_renewal_days', 5);
        $days = max(1, min(30, $days));

        $order->update_meta_data(
            '_arraysubs_pending_deadline',
            gmdate('Y-m-d H:i:s', time() + ($days * DAY_IN_SECONDS))
        );
        $order->save();
    }

    /**
     * Check whether Paddle already billed the transaction behind a renewal order.
     *
     * Read-only. `conclusive` is false whenever the question could not be
     * answered, because an empty list from a failed call must never be read as
     * "the customer was not charged".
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

            // Exact amount, same currency: a different amount is a different
            // cycle, not this order's charge.
            if (
                ! hash_equals($currency, strtoupper((string) ($charge['currency'] ?? '')))
                || ! hash_equals(
                    $expected,
                    wc_format_decimal((string) ($charge['amount'] ?? ''), wc_get_price_decimals())
                )
            ) {
                continue;
            }

            $transaction_id = (string) ($charge['transaction_id'] ?? '');
            $claimed        = '' !== $transaction_id
                ? $this->findOrderByGatewayTransactionId($transaction_id)
                : null;

            if ('' === $transaction_id || ($claimed instanceof \WC_Order && $claimed->get_id() !== $order->get_id())) {
                continue;
            }

            return [
                'found'          => true,
                'charged'        => true,
                'conclusive'     => true,
                'completed'      => false,
                'transaction_id' => $transaction_id,
                'message'        => __('Paddle has already taken this renewal payment.', 'arraysubs'),
                'raw'            => $charge,
            ];
        }

        return [
            'found'          => false,
            'charged'        => false,
            // The window was read successfully and holds no matching charge, so
            // this is an answer: nothing was taken.
            'conclusive'     => true,
            'completed'      => false,
            'transaction_id' => '',
            'message'        => __('Paddle has not taken this renewal payment.', 'arraysubs'),
            'raw'            => [],
        ];
    }

    /**
     * List Paddle's settled transactions for a subscription within a window.
     *
     * @param int   $subscription_id Subscription post ID.
     * @param array $window          `start` and `end` as ISO-8601 strings.
     * @return array{success: bool, conclusive: bool, charges: array, message: string, raw: array}
     */
    public function getRemoteChargeHistory(int $subscription_id, array $window = []): array
    {
        $paddle_sub_id = trim((string) get_post_meta($subscription_id, self::META_PADDLE_SUBSCRIPTION_ID, true));

        if (1 !== preg_match('/^sub_[A-Za-z0-9_-]+$/D', $paddle_sub_id)) {
            return [
                'success'    => false,
                'conclusive' => false,
                'charges'    => [],
                'message'    => __('No Paddle subscription is recorded for this subscription.', 'arraysubs'),
                'raw'        => [],
            ];
        }

        $filters = ['subscription_id' => $paddle_sub_id];

        if (! empty($window['start'])) {
            $filters['billed_at'] = '[' . (string) $window['start'] . ',' . (string) ($window['end'] ?? '') . ']';
        }

        // listAllTransactions() fails closed on malformed or cyclic pagination, so
        // a partial read cannot be mistaken for a complete history.
        $transactions = $this->getApi()->listAllTransactions($filters);

        if (is_wp_error($transactions) || ! is_array($transactions)) {
            return [
                'success'    => false,
                'conclusive' => false,
                'charges'    => [],
                'message'    => is_wp_error($transactions)
                    ? $transactions->get_error_message()
                    : __('Paddle returned an unrecognised transaction list.', 'arraysubs'),
                'raw'        => [],
            ];
        }

        $charges = [];

        foreach ($transactions as $transaction) {
            if (! is_array($transaction)) {
                continue;
            }

            $transaction_id = (string) ($transaction['id'] ?? '');

            if (1 !== preg_match('/^txn_[A-Za-z0-9_-]+$/D', $transaction_id)) {
                continue;
            }

            $totals = is_array($transaction['details']['totals'] ?? null)
                ? $transaction['details']['totals']
                : [];

            $charges[] = [
                'transaction_id' => $transaction_id,
                'status'         => sanitize_key((string) ($transaction['status'] ?? '')),
                // Paddle reports minor units; the caller compares against a
                // WooCommerce order total in major units.
                'amount'         => (string) $this->normalizePaddleAdjustmentAmount(
                    (string) ($totals['grand_total'] ?? ''),
                    (string) ($transaction['currency_code'] ?? '')
                ),
                'currency'       => strtoupper((string) ($transaction['currency_code'] ?? '')),
                'created_at'     => (string) ($transaction['billed_at'] ?? ($transaction['created_at'] ?? '')),
                'raw'            => $transaction,
            ];
        }

        return [
            'success'    => true,
            'conclusive' => true,
            'charges'    => $charges,
            'message'    => '',
            'raw'        => [],
        ];
    }

    /**
     * Move Paddle's own next billing date.
     *
     * Required by skip, a manual date change, and pause duration arithmetic:
     * Paddle owns the clock, so a local date change that does not reach here
     * leaves Paddle billing on its original date.
     *
     * @param int    $subscription_id Subscription post ID.
     * @param string $date_gmt        Target date, `Y-m-d H:i:s` in UTC.
     * @param array  $context         Change context.
     * @return array{success: bool, message: string, next_billing_date: string, raw: array}
     */
    public function scheduleRemoteBillingDate(int $subscription_id, string $date_gmt, array $context = []): array
    {
        $failure = [
            'success'           => false,
            'message'           => '',
            'next_billing_date' => '',
            'raw'               => [],
        ];

        $paddle_sub_id = $this->resolvePaddleSubscriptionIdForDiscount($subscription_id);

        if (is_wp_error($paddle_sub_id)) {
            $failure['message'] = $paddle_sub_id->get_error_message();

            return $failure;
        }

        $timestamp = \DateTimeImmutable::createFromFormat(
            '!Y-m-d H:i:s',
            trim($date_gmt),
            new \DateTimeZone('UTC')
        );

        if (! $timestamp instanceof \DateTimeImmutable) {
            $failure['message'] = __('The target billing date could not be read.', 'arraysubs');

            return $failure;
        }

        // Paddle refuses a next_billed_at in the past, and moving a date
        // backwards past a charge it has already taken would double-bill.
        if ($timestamp->getTimestamp() <= time()) {
            $failure['message'] = __('Paddle will not accept a billing date in the past.', 'arraysubs');

            return $failure;
        }

        $result = $this->getApi()->updateSubscription((string) $paddle_sub_id, [
            'next_billed_at'         => $timestamp->format('Y-m-d\TH:i:s\Z'),
            // Moving a date must never take a payment.
            'proration_billing_mode' => 'do_not_bill',
            'on_payment_failure'     => 'prevent_change',
        ]);

        if (is_wp_error($result)) {
            $failure['message'] = sprintf(
                /* translators: %s: reason reported by Paddle */
                __('Paddle did not accept the new billing date: %s', 'arraysubs'),
                $result->get_error_message()
            );

            return $failure;
        }

        // Verify against Paddle's own state: the caller commits local state on
        // the strength of this answer.
        $confirmed = $this->getApi()->getSubscription((string) $paddle_sub_id);

        if (is_wp_error($confirmed)) {
            $failure['message'] = __('Paddle accepted the new billing date but it could not be confirmed, so nothing was changed locally.', 'arraysubs');

            return $failure;
        }

        $next = (string) ($confirmed['next_billed_at'] ?? '');

        if ('' === $next) {
            $failure['message'] = __('Paddle did not report a next billing date, so the change is unverified.', 'arraysubs');

            return $failure;
        }

        return [
            'success'           => true,
            'message'           => __('Paddle moved its next billing date.', 'arraysubs'),
            'next_billing_date' => $next,
            'raw'               => is_array($result) ? $result : [],
        ];
    }

    /**
     * Process a renewal payment.
     *
     * Paddle manages billing internally. This method is a no-op — the webhook
     * handler confirms actual charges when Paddle fires transaction.completed.
     *
     * @param int       $subscription_id The subscription post ID.
     * @param \WC_Order $order           The renewal order.
     * @return array{success: bool, transaction_id: string, message: string, raw: array}
     */
    public function processRenewalPayment(int $subscription_id, \WC_Order $order): array
    {
        // Paddle manages billing — we don't initiate charges
        // The order stays pending until Paddle's webhook confirms payment
        $paddle_sub_id = get_post_meta($subscription_id, self::META_PADDLE_SUBSCRIPTION_ID, true);

        if (empty($paddle_sub_id)) {
            return [
                'success'        => false,
                'transaction_id' => '',
                'message'        => __('No Paddle subscription ID found.', 'arraysubs'),
                'raw'            => [],
            ];
        }

        $this->addSubscriptionPrivateNote(
            $subscription_id,
            sprintf(
                /* translators: 1: Paddle subscription ID, 2: order ID */
                __('Renewal order #%2$d pending — awaiting automatic charge from Paddle (subscription: %1$s).', 'arraysubs'),
                $paddle_sub_id,
                $order->get_id()
            )
        );

        // An early renewal is the one case where ArraySubs, not Paddle, decides
        // when this charge happens — so it is the one case where this method
        // actually charges.
        if ($this->isPaddleEarlyRenewalOrder($order)) {
            return $this->processPaddleEarlyRenewal($subscription_id, $order, (string) $paddle_sub_id);
        }

        // Otherwise this method is a deliberate no-op — Paddle charges on its own
        // schedule and the notification is the only channel by which the money is
        // ever recognised. So the order is enrolled in the reconciliation sweep,
        // which selects solely on this meta key. Without it, a dropped
        // notification loses a paid renewal permanently.
        $this->markPaddleRenewalPendingReconciliation($order);

        return [
            'success'        => true,
            'transaction_id' => '',
            'message'        => __('Paddle manages billing automatically. Awaiting webhook confirmation.', 'arraysubs'),
            'raw'            => ['paddle_subscription_id' => $paddle_sub_id],
        ];
    }

    /**
     * Set up payment method for a free trial.
     *
     * Paddle handles trials natively via the Price object's trial_period.
     * The checkout session collects the payment method during the initial
     * transaction. No separate setup intent needed.
     *
     * @param \WC_Order $order           The trial order.
     * @param int       $subscription_id The subscription ID.
     * @param array     $trial_data      Trial configuration.
     * @return array{success: bool, remote_customer_id: string, remote_payment_method_id: string, message: string, raw: array}
     */
    public function setupTrialPaymentMethod(\WC_Order $order, int $subscription_id, array $trial_data): array
    {
        // Paddle handles trials within the normal checkout flow
        // The Price object includes a trial_period, so the first charge is deferred
        // The subscription is created with the trial attached
        return [
            'success'                  => true,
            'remote_customer_id'       => get_post_meta($subscription_id, '_gateway_customer_id', true),
            'remote_payment_method_id' => get_post_meta($subscription_id, self::META_PADDLE_SUBSCRIPTION_ID, true),
            'message'                  => __('Paddle handles trial periods natively.', 'arraysubs'),
            'raw'                      => [],
        ];
    }

    /**
     * Capture payment context after successful checkout.
     *
     * Called after the initial checkout webhook confirms payment.
     * Extracts Paddle customer, subscription, and transaction details.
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

        // A paid plan-switch order contains a one-time Paddle transaction. It
        // must never replace the existing recurring subscription/customer
        // binding if a generic paid-order listener reaches this method.
        if ($this->isPaddlePlanSwitchOrder($order)) {
            return $this->buildCaptureFailure(
                __('Plan-switch payments do not carry reusable Paddle billing context.', 'arraysubs')
            );
        }

        $transaction_id = $order->get_meta('_paddle_transaction_id')
            ?: $order->get_transaction_id()
            ?: $order->get_meta('_last_gateway_transaction_id');

        if (empty($transaction_id)) {
            return $this->buildCaptureFailure(__('No Paddle transaction ID on order.', 'arraysubs'));
        }

        $transaction = $this->getApi()->getTransaction($transaction_id);

        if (is_wp_error($transaction)) {
            return $this->buildCaptureFailure($transaction->get_error_message());
        }

        $customer_id     = $transaction['customer_id'] ?? '';
        $paddle_sub_id   = $transaction['subscription_id'] ?? '';
        $payment_details = $transaction['payments'][0] ?? [];
        $method_details  = $payment_details['method_details'] ?? [];

        // Extract payment method info (Paddle reports card details in transaction)
        $pm_type = $method_details['type'] ?? 'unknown';
        $brand   = '';
        $last4   = '';

        if ('card' === $pm_type && isset($method_details['card'])) {
            $brand = $method_details['card']['type'] ?? '';
            $last4 = $method_details['card']['last4'] ?? '';
        }

        // Store gateway meta on subscription
        $meta = [
            '_payment_gateway'           => $this->id,
            '_gateway_customer_id'       => $customer_id,
            '_gateway_payment_method_id' => $paddle_sub_id,
            '_gateway_status'            => 'active',
            '_payment_method_type'       => $pm_type,
            '_last_gateway_transaction_id' => $transaction_id,
        ];

        if (! empty($brand)) {
            $meta['_payment_method_brand'] = $brand;
        }

        if (! empty($last4)) {
            $meta['_payment_method_last4'] = $last4;
        }

        $meta[self::META_PADDLE_SUBSCRIPTION_ID] = $paddle_sub_id;
        if (! $this->persistCanonicalGatewayMeta($subscription_id, $meta)) {
            return $this->buildCaptureFailure('Paddle payment context could not be persisted.');
        }

        return [
            'success'                  => true,
            'gateway_slug'             => $this->id,
            'remote_customer_id'       => $customer_id,
            'remote_payment_method_id' => $paddle_sub_id,
            'remote_transaction_id'    => $transaction_id,
            'brand'                    => $brand,
            'last4'                    => $last4,
            'payment_method_type'      => $pm_type,
            'message'                  => __('Paddle payment context captured.', 'arraysubs'),
            'raw'                      => $transaction,
        ];
    }

    public function retryOfficialMetadataEvent(string $event_id, int $subscription_id, \WC_Order $order): array
    {
        return ['success' => false, 'message' => __('Paddle has no official event retry path.', 'arraysubs')];
    }

    /**
     * Cancel the billing context at Paddle.
     *
     * @param int   $subscription_id The subscription ID.
     * @param array $context         Cancellation context.
     * @return array{success: bool, outcome: string, message: string, raw: array}
     */
    public function cancelRemoteBillingContext(int $subscription_id, array $context = []): array
    {
        $paddle_sub_id = (string) get_post_meta($subscription_id, self::META_PADDLE_SUBSCRIPTION_ID, true);
        $expected_id   = trim((string) ($context['expected_remote_subscription_id'] ?? ''));

        if ('' !== $expected_id && ! hash_equals($expected_id, $paddle_sub_id)) {
            return [
                'success'    => false,
                'outcome'    => 'failed',
                'error_code' => 'binding_changed',
                'message'    => __('The Paddle subscription binding changed before cancellation.', 'arraysubs'),
                'raw'        => [],
            ];
        }

        if ('' === $paddle_sub_id) {
            return [
                'success' => true,
                'outcome' => GatewayRemoteCancellation::OUTCOME_ALREADY_ABSENT,
                'message' => __('No Paddle subscription exists to cancel.', 'arraysubs'),
                'raw'     => [],
            ];
        }

        if (1 !== preg_match('/^sub_[A-Za-z0-9_-]+$/', $paddle_sub_id)) {
            return [
                'success'    => false,
                'outcome'    => 'failed',
                'error_code' => 'invalid_remote_identifier',
                'message'    => __('The stored Paddle subscription identifier is invalid.', 'arraysubs'),
                'raw'        => [],
            ];
        }

        TwoWaySyncGuard::markInitiated('cancel', $subscription_id);

        $effective_from = 'next_billing_period' === ($context['effective_from'] ?? '')
            ? 'next_billing_period'
            : 'immediately';
        $result  = $this->getApi()->cancelSubscription($paddle_sub_id, $effective_from);
        $outcome = GatewayRemoteCancellation::OUTCOME_CANCELLED;

        if (is_wp_error($result)) {
            // If the provider accepted the cancellation but its response was
            // lost, or a webhook won the race, verify the requested immediate
            // or period-end cancellation state with a read-only request.
            $verified_outcome = $this->getPaddleCancellationOutcome(
                $paddle_sub_id,
                $effective_from
            );
            if ('' !== $verified_outcome) {
                $outcome = $verified_outcome;
                $result  = [];
            } else {
                TwoWaySyncGuard::clear('cancel', $subscription_id);

                return [
                    'success'    => false,
                    'outcome'    => 'failed',
                    'error_code' => sanitize_key((string) $result->get_error_code()) ?: 'paddle_cancellation_failed',
                    'message'    => $result->get_error_message(),
                    'raw'        => [],
                ];
            }
        }

        if (
            true !== ($context['preserve_local_context'] ?? false)
            && ! $this->persistCanonicalGatewayMeta($subscription_id, ['_gateway_status' => 'cancelled'])
        ) {
            return [
                'success'    => false,
                'outcome'    => 'failed',
                'error_code' => 'local_persistence_failed',
                'message'    => __('Paddle was cancelled, but its local billing status could not be saved.', 'arraysubs'),
                'raw'        => [],
            ];
        }

        $scheduled = 'next_billing_period' === $effective_from
            && GatewayRemoteCancellation::OUTCOME_CANCELLED === $outcome;

        if ($scheduled) {
            $note = sprintf(
                /* translators: %s: Paddle subscription ID */
                __('Paddle subscription %s scheduled to cancel at the next billing period.', 'arraysubs'),
                $paddle_sub_id
            );
            $message = __('Paddle subscription scheduled to cancel at the next billing period.', 'arraysubs');
        } elseif (GatewayRemoteCancellation::OUTCOME_CANCELLED === $outcome) {
            $note = sprintf(
                /* translators: %s: Paddle subscription ID */
                __('Paddle subscription %s cancelled.', 'arraysubs'),
                $paddle_sub_id
            );
            $message = __('Paddle subscription cancelled.', 'arraysubs');
        } else {
            $note = sprintf(
                /* translators: %s: Paddle subscription ID */
                __('Paddle subscription %s was already cancelled or absent.', 'arraysubs'),
                $paddle_sub_id
            );
            $message = __('Paddle subscription was already cancelled or absent.', 'arraysubs');
        }

        $this->addSubscriptionPrivateNote($subscription_id, $note);

        return [
            'success' => true,
            'outcome' => $outcome,
            'message' => $message,
            'raw'     => $result,
        ];
    }

    /**
     * Verify that a failed Paddle cancellation is already safely satisfied.
     *
     * @param string $paddle_sub_id Paddle subscription ID.
     * @return bool True when the object is absent or terminal.
     */
    private function isPaddleCancellationSatisfied(string $paddle_sub_id): bool
    {
        return '' !== $this->getPaddleCancellationOutcome($paddle_sub_id, 'immediately');
    }

    /**
     * Get the confirmed cancellation outcome for a Paddle subscription.
     *
     * @param string $paddle_sub_id Paddle subscription ID.
     * @param string $effective_from Cancellation timing being verified.
     * @return string Successful outcome, or empty when not confirmed.
     */
    private function getPaddleCancellationOutcome(
        string $paddle_sub_id,
        string $effective_from = 'immediately'
    ): string {
        $subscription = $this->getApi()->getSubscription($paddle_sub_id);

        if (is_wp_error($subscription)) {
            $error_data = $subscription->get_error_data();

            return is_array($error_data) && 404 === (int) ($error_data['status_code'] ?? 0)
                ? GatewayRemoteCancellation::OUTCOME_ALREADY_ABSENT
                : '';
        }

        $payload          = $subscription['data'] ?? $subscription;
        $status           = strtolower((string) ($payload['status'] ?? ''));
        $scheduled_change = is_array($payload['scheduled_change'] ?? null)
            ? $payload['scheduled_change']
            : [];

        if (in_array($status, ['canceled', 'cancelled'], true)) {
            return GatewayRemoteCancellation::OUTCOME_ALREADY_ABSENT;
        }

        if (
            'next_billing_period' === $effective_from
            && 'cancel' === strtolower((string) ($scheduled_change['action'] ?? ''))
        ) {
            return GatewayRemoteCancellation::OUTCOME_CANCELLED;
        }

        return '';
    }

    /**
     * Check whether the stored provider object is already absent or terminal.
     *
     * This is read-only and is used by the core auto-downgrade gate to avoid
     * replaying an already-completed cancellation request.
     *
     * @param int $subscription_id Subscription post ID.
     * @return bool
     */
    public function isRemoteBillingCancellationSatisfied(int $subscription_id): bool
    {
        $paddle_sub_id = (string) get_post_meta($subscription_id, self::META_PADDLE_SUBSCRIPTION_ID, true);

        return '' === $paddle_sub_id || $this->isPaddleCancellationSatisfied($paddle_sub_id);
    }

    /**
     * Verify cancellation for an exact persisted Paddle binding and timing.
     *
     * @param int   $subscription_id Subscription post ID.
     * @param array $context         Verification context.
     * @return string Successful outcome, or empty when cancellation is needed.
     */
    public function getRemoteBillingCancellationOutcome(int $subscription_id, array $context = []): string
    {
        $paddle_sub_id = (string) get_post_meta($subscription_id, self::META_PADDLE_SUBSCRIPTION_ID, true);
        $expected_id   = trim((string) ($context['expected_remote_subscription_id'] ?? ''));

        if ('' !== $expected_id && ! hash_equals($expected_id, $paddle_sub_id)) {
            return '';
        }

        if ('' === $paddle_sub_id) {
            return GatewayRemoteCancellation::OUTCOME_ALREADY_ABSENT;
        }

        $effective_from = 'next_billing_period' === ($context['effective_from'] ?? '')
            ? 'next_billing_period'
            : 'immediately';

        return $this->getPaddleCancellationOutcome($paddle_sub_id, $effective_from);
    }

    /**
     * Pull authoritative subscription state from Paddle.
     *
     * Returns the Paddle subscription's status, next_billed_at, payment method
     * details, and any recent transactions for reconciliation. The caller
     * decides which fields to apply.
     *
     * @param int $subscription_id Subscription ID.
     * @return array
     */
    public function syncFromGateway(int $subscription_id): array
    {
        $paddle_sub_id = (string) get_post_meta($subscription_id, self::META_PADDLE_SUBSCRIPTION_ID, true);

        if ('' === $paddle_sub_id) {
            return [
                'success'           => false,
                'message'           => __('No Paddle subscription linked.', 'arraysubs'),
                'gateway_status'    => '',
                'next_payment_date' => '',
                'payment_method'    => [],
                'recent_charges'    => [],
                'raw'               => [],
            ];
        }

        $sub = $this->getApi()->getSubscription($paddle_sub_id);
        if (is_wp_error($sub)) {
            return [
                'success'           => false,
                'message'           => $sub->get_error_message(),
                'gateway_status'    => '',
                'next_payment_date' => '',
                'payment_method'    => [],
                'recent_charges'    => [],
                'raw'               => [],
            ];
        }

        $payload = $sub['data'] ?? $sub;

        $status            = (string) ($payload['status'] ?? '');
        $next_billed_at    = (string) ($payload['next_billed_at'] ?? '');
        $next_payment_date = '';
        if ('' !== $next_billed_at) {
            $ts = strtotime($next_billed_at);
            if ($ts) {
                $next_payment_date = gmdate('Y-m-d H:i:s', $ts);
            }
        }

        $pm_data = [];
        $pm_block = $payload['payment_method'] ?? ($payload['default_payment_method'] ?? null);
        if (is_array($pm_block)) {
            $card = $pm_block['card'] ?? [];
            $pm_data = [
                'brand'        => (string) ($card['brand'] ?? ''),
                'last4'        => (string) ($card['last4'] ?? ''),
                'expiry_month' => (string) ($card['expiry_month'] ?? ''),
                'expiry_year'  => (string) ($card['expiry_year'] ?? ''),
                'detached'     => false,
            ];
        }

        return [
            'success'           => true,
            'message'           => __('Paddle state retrieved.', 'arraysubs'),
            'gateway_status'    => 'active' === $status ? 'active' : ('paused' === $status ? 'paused' : 'inactive'),
            'next_payment_date' => $next_payment_date,
            'payment_method'    => $pm_data,
            'recent_charges'    => [],
            'raw'               => $payload,
        ];
    }

    /**
     * Reverse a Paddle scheduled cancellation. Used when the customer or admin
     * undoes an end-of-period cancel before it fires.
     *
     * Implementation: PATCH /subscriptions/{id} with scheduled_change=null clears
     * any scheduled change (including a scheduled cancel).
     *
     * @param int   $subscription_id The subscription ID.
     * @param array $context         Restore context (unused).
     * @return array{success: bool, message: string, raw: array}
     */
    public function restoreScheduledCancel(int $subscription_id, array $context = []): array
    {
        $paddle_sub_id = get_post_meta($subscription_id, self::META_PADDLE_SUBSCRIPTION_ID, true);

        if (empty($paddle_sub_id)) {
            return [
                'success' => true,
                'message' => __('No Paddle subscription to restore.', 'arraysubs'),
                'raw'     => [],
            ];
        }

        $result = $this->getApi()->updateSubscription($paddle_sub_id, [
            'scheduled_change' => null,
        ]);

        if (is_wp_error($result)) {
            return [
                'success' => false,
                'message' => $result->get_error_message(),
                'raw'     => [],
            ];
        }

        if (! $this->persistCanonicalGatewayMeta($subscription_id, ['_gateway_status' => 'active'])) {
            return [
                'success' => false,
                'message' => __('Paddle resumed, but its local billing status could not be saved.', 'arraysubs'),
                'raw'     => [],
            ];
        }

        return [
            'success' => true,
            'message' => __('Paddle scheduled cancellation reversed.', 'arraysubs'),
            'raw'     => $result,
        ];
    }

    /**
     * Pause the subscription at Paddle.
     *
     * @param int   $subscription_id The subscription ID.
     * @param array $context         Pause context.
     * @return array{success: bool, message: string, raw: array}
     */
    public function pauseRemoteBillingContext(int $subscription_id, array $context = []): array
    {
        $paddle_sub_id = get_post_meta($subscription_id, self::META_PADDLE_SUBSCRIPTION_ID, true);

        if (empty($paddle_sub_id)) {
            return [
                'success' => false,
                'message' => __('No Paddle subscription to pause.', 'arraysubs'),
                'raw'     => [],
            ];
        }

        TwoWaySyncGuard::markInitiated('pause', $subscription_id);

        $result = $this->getApi()->pauseSubscription($paddle_sub_id);

        if (is_wp_error($result)) {
            return [
                'success' => false,
                'message' => $result->get_error_message(),
                'raw'     => [],
            ];
        }

        $this->addSubscriptionPrivateNote(
            $subscription_id,
            sprintf(
                /* translators: %s: Paddle subscription ID */
                __('Paddle subscription %s paused.', 'arraysubs'),
                $paddle_sub_id
            )
        );

        return [
            'success' => true,
            'message' => __('Paddle subscription paused.', 'arraysubs'),
            'raw'     => $result,
        ];
    }

    /**
     * Resume the subscription at Paddle.
     *
     * @param int   $subscription_id The subscription ID.
     * @param array $context         Resume context.
     * @return array{success: bool, message: string, raw: array}
     */
    public function resumeRemoteBillingContext(int $subscription_id, array $context = []): array
    {
        $paddle_sub_id = get_post_meta($subscription_id, self::META_PADDLE_SUBSCRIPTION_ID, true);

        if (empty($paddle_sub_id)) {
            return [
                'success' => false,
                'message' => __('No Paddle subscription to resume.', 'arraysubs'),
                'raw'     => [],
            ];
        }

        TwoWaySyncGuard::markInitiated('resume', $subscription_id);

        $result = $this->getApi()->resumeSubscription($paddle_sub_id);

        if (is_wp_error($result)) {
            return [
                'success' => false,
                'message' => $result->get_error_message(),
                'raw'     => [],
            ];
        }

        $this->addSubscriptionPrivateNote(
            $subscription_id,
            sprintf(
                /* translators: %s: Paddle subscription ID */
                __('Paddle subscription %s resumed.', 'arraysubs'),
                $paddle_sub_id
            )
        );

        return [
            'success' => true,
            'message' => __('Paddle subscription resumed.', 'arraysubs'),
            'raw'     => $result,
        ];
    }

    /**
     * Sync the next payment date from Paddle's schedule.
     *
     * @param int   $subscription_id       The subscription ID.
     * @param array $payload               Paddle webhook payload.
     * @param bool  $force_realign         Whether to repair actions even when the stored date matches.
     * @param bool  $use_billing_period_end Whether a recurring transaction may supply billing_period.ends_at.
     * @param int   $occurred_at           Paddle event timestamp.
     * @return void
     */
    private function syncNextPaymentDate(
        int $subscription_id,
        array $payload,
        bool $force_realign = false,
        bool $use_billing_period_end = false,
        int $occurred_at = 0
    ): void {
        $next_billed_at = is_string($payload['next_billed_at'] ?? null)
            ? trim($payload['next_billed_at'])
            : '';

        // Real Paddle transaction.completed payloads do not expose the
        // subscription object's next_billed_at field. For a validated
        // subscription_recurring transaction, billing_period.ends_at is the
        // provider's next billing boundary and matches the preceding
        // subscription.updated event. The caller enables this fallback only
        // after exact origin, gateway, transaction, and subscription binding.
        if (
            $use_billing_period_end
            && '' === $next_billed_at
            && is_array($payload['billing_period'] ?? null)
            && is_string($payload['billing_period']['ends_at'] ?? null)
        ) {
            $next_billed_at = trim($payload['billing_period']['ends_at']);
        }

        if ($force_realign && $occurred_at <= 0) {
            throw new \RuntimeException('Paddle recurring transaction is missing a valid event timestamp.');
        }

        if ('' === $next_billed_at) {
            if ($force_realign) {
                throw new \RuntimeException('Paddle recurring transaction is missing its next billing boundary.');
            }

            return;
        }

        $timestamp = strtotime($next_billed_at);

        if ($timestamp <= 0) {
            if ($force_realign) {
                throw new \RuntimeException('Paddle recurring transaction has an invalid next billing boundary.');
            }

            return;
        }

        if ($occurred_at <= 0) {
            // Old or manually invoked subscription hooks may not carry a
            // parsed provider timestamp. They may align the schedule but must
            // never overwrite a valid signed-event watermark with zero.
            $occurred_at = 0;
        }

        $stored_boundary = (string) get_post_meta(
            $subscription_id,
            self::META_PADDLE_SCHEDULE_BOUNDARY,
            true
        );
        $stored_boundary_ts = '' !== $stored_boundary
            ? strtotime($stored_boundary . ' UTC')
            : 0;
        $stored_event_ts = (int) get_post_meta(
            $subscription_id,
            self::META_PADDLE_SCHEDULE_EVENT_TIMESTAMP,
            true
        );

        // The watermark was introduced during this development cycle using
        // whole Unix seconds. Normalize that temporary representation before
        // comparing it with the nanosecond-precision provider timestamp.
        if ($stored_event_ts > 0 && $stored_event_ts < 1000000000000) {
            $stored_event_ts *= 1000000000;
        }
        $event_is_stale = $occurred_at > 0
            && $stored_event_ts > 0
            && $occurred_at < $stored_event_ts;
        $advance_watermark = ! $event_is_stale && $occurred_at > 0;

        // Paddle does not guarantee webhook delivery order. Once a newer
        // signed event establishes the provider boundary, an older recurring
        // transaction must account for its payment without rewinding the
        // subscription or any of its three scheduled legs.
        if ($event_is_stale) {
            if ($stored_boundary_ts <= 0) {
                throw new \RuntimeException('Stored Paddle schedule watermark is invalid.');
            }

            $timestamp = $stored_boundary_ts;
        }

        // A delayed daily-renewal webhook can arrive after its transaction
        // boundary has already elapsed. In that exceptional case, fetch the
        // exact current subscription snapshot instead of persisting a past
        // boundary that cannot be scheduled. Normal timely webhooks remain
        // local-only and use the signed event snapshot.
        if ($force_realign && $timestamp <= time()) {
            $current_schedule = $this->getCurrentPaddleSchedule($subscription_id);

            if ($current_schedule['event_timestamp'] < $stored_event_ts) {
                throw new \RuntimeException('Paddle returned a schedule snapshot older than the stored watermark.');
            }

            $timestamp   = $current_schedule['boundary_timestamp'];
            $occurred_at = max(
                $stored_event_ts,
                $occurred_at,
                $current_schedule['event_timestamp']
            );
            $advance_watermark = true;
        }

        $formatted  = gmdate('Y-m-d H:i:s', $timestamp);
        $date_moved = $formatted !== (string) get_post_meta(
            $subscription_id,
            '_next_payment_date',
            true
        );

        // Paddle owns this subscription's schedule. Align both the invoice
        // and payment actions whenever the provider changes its billing date.
        // An unmarked recurring finalization forces the same repair because a
        // prior attempt can persist the date and fail before it schedules the
        // actions; a gateway redelivery must heal that partial state.
        if ($date_moved || $force_realign) {
            if (! class_exists(RenewalScheduler::class)) {
                throw new \RuntimeException('ArraySubs renewal scheduling is unavailable.');
            }

            RenewalScheduler::unschedule($subscription_id);

            if ($timestamp > time()) {
                $renewal_action_id = RenewalScheduler::schedule($subscription_id, $timestamp);

                if (
                    ! $renewal_action_id
                    || ! $this->renewalActionsMatchProviderDate($subscription_id, $timestamp)
                ) {
                    RenewalScheduler::unschedule($subscription_id);
                    throw new \RuntimeException('Unable to realign Paddle renewal actions.');
                }
            }
        }

        // Persist only after successful action alignment. If scheduling fails,
        // keeping the previous value makes the provider's retry detect the
        // date change and retry the entire repair.
        update_post_meta($subscription_id, '_next_payment_date', $formatted);

        if ($advance_watermark) {
            update_post_meta(
                $subscription_id,
                self::META_PADDLE_SCHEDULE_BOUNDARY,
                $formatted
            );
            update_post_meta(
                $subscription_id,
                self::META_PADDLE_SCHEDULE_EVENT_TIMESTAMP,
                $occurred_at
            );
        }

        if (
            ! hash_equals(
                $formatted,
                (string) get_post_meta($subscription_id, '_next_payment_date', true)
            )
            || (
                $advance_watermark
                && ! hash_equals(
                    $formatted,
                    (string) get_post_meta(
                        $subscription_id,
                        self::META_PADDLE_SCHEDULE_BOUNDARY,
                        true
                    )
                )
            )
            || (
                $advance_watermark
                && $occurred_at !== (int) get_post_meta(
                    $subscription_id,
                    self::META_PADDLE_SCHEDULE_EVENT_TIMESTAMP,
                    true
                )
            )
        ) {
            RenewalScheduler::unschedule($subscription_id);
            throw new \RuntimeException('Unable to persist Paddle renewal date alignment.');
        }

        // RenewalScheduler::unschedule() also clears the reminder leg. Rebuild
        // it from the newly persisted provider date so customer messaging does
        // not remain on the superseded core-calculated cycle.
        if (($date_moved || $force_realign) && class_exists(EmailManager::class)) {
            EmailManager::scheduleRenewalReminder($subscription_id);
        }
    }

    /**
     * Fetch the exact current Paddle billing boundary for a delayed renewal.
     *
     * @param int $subscription_id Local subscription ID.
     * @return array{boundary_timestamp: int, event_timestamp: int} Current Paddle schedule snapshot.
     * @throws \RuntimeException When the remote subscription cannot be verified.
     */
    private function getCurrentPaddleSchedule(int $subscription_id): array
    {
        $paddle_subscription_id = (string) get_post_meta(
            $subscription_id,
            self::META_PADDLE_SUBSCRIPTION_ID,
            true
        );

        if (
            '' === $paddle_subscription_id
            || $subscription_id !== $this->findSubscriptionByPaddleId($paddle_subscription_id)
        ) {
            throw new \RuntimeException('Paddle subscription binding is unavailable for schedule recovery.');
        }

        $remote_subscription = $this->getApi()->getSubscription($paddle_subscription_id);
        if (is_wp_error($remote_subscription) || ! is_array($remote_subscription)) {
            throw new \RuntimeException('Unable to fetch Paddle subscription schedule.');
        }

        $remote_id          = (string) ($remote_subscription['id'] ?? '');
        $remote_next_billed = is_string($remote_subscription['next_billed_at'] ?? null)
            ? trim($remote_subscription['next_billed_at'])
            : '';
        $remote_timestamp   = '' !== $remote_next_billed
            ? strtotime($remote_next_billed)
            : 0;
        $remote_updated_at  = $this->parseEventTimestamp($remote_subscription['updated_at'] ?? null);

        if (
            '' === $remote_id
            || ! hash_equals($paddle_subscription_id, $remote_id)
            || $remote_timestamp <= time()
            || $remote_updated_at <= 0
        ) {
            throw new \RuntimeException('Paddle returned an invalid current subscription schedule.');
        }

        return [
            'boundary_timestamp' => $remote_timestamp,
            'event_timestamp'    => $remote_updated_at,
        ];
    }

    /**
     * Verify both renewal actions were scheduled from Paddle's provider date.
     *
     * @param int $subscription_id Local subscription ID.
     * @param int $renewal_ts      Provider renewal timestamp in UTC.
     * @return bool
     */
    private function renewalActionsMatchProviderDate(int $subscription_id, int $renewal_ts): bool
    {
        $spread_offset      = arraysubs_get_renewal_spread_offset($subscription_id);
        $expected_process   = $renewal_ts + $spread_offset;
        $scheduled_process  = ActionScheduler::getNextScheduledTime(
            ActionScheduler::HOOK_PROCESS_RENEWAL,
            [$subscription_id],
            ActionScheduler::GROUP_RENEWALS
        );
        $scheduled_invoice  = ActionScheduler::getNextScheduledTime(
            ActionScheduler::HOOK_GENERATE_RENEWAL_INVOICE,
            [$subscription_id],
            ActionScheduler::GROUP_BILLING
        );

        return $expected_process === $scheduled_process
            && is_int($scheduled_invoice)
            && $scheduled_invoice > time()
            && $scheduled_invoice < $scheduled_process;
    }

    /**
     * Sync local subscription status from Paddle status.
     *
     * @param int    $subscription_id The subscription ID.
     * @param string $paddle_status   Paddle subscription status.
     * @return bool True when no status change was needed or it was persisted.
     */
    private function syncStatusFromPaddle(int $subscription_id, string $paddle_status): bool
    {
        $status_map = [
            'active'   => 'active',
            'paused'   => 'paused',
            'canceled' => 'cancelled',
            'past_due' => 'active', // Grace period handles transitions
            'trialing' => 'active',
        ];

        $local_status = $status_map[$paddle_status] ?? '';

        if (empty($local_status)) {
            return true;
        }

        return $this->persistCanonicalGatewayMeta(
            $subscription_id,
            ['_gateway_status' => $local_status]
        );
    }

    /**
     * Create a renewal order retroactively (when Paddle charges before our cron).
     *
     * @param int $subscription_id The subscription ID.
     * @return \WC_Order|null The created order or null.
     */
    private function createRetroactiveRenewalOrder(int $subscription_id): ?\WC_Order
    {
        $subscription = arraysubs_get_subscription($subscription_id);

        if (! $subscription instanceof \WP_Post) {
            return null;
        }

        // Build exactly the same line items, locked recurring amount,
        // quantity, shipping, discounts, switch context, and audit metadata
        // as the scheduled renewal path. Provider evidence is deliberately
        // not an input to order construction.
        $order = (new OrderCreation())->createRenewalOrder($subscription_id);
        if (! $order instanceof \WC_Order) {
            return null;
        }

        $currency = strtoupper(trim((string) get_post_meta($subscription_id, '_currency', true)));
        if (1 !== preg_match('/^[A-Z]{3}$/', $currency)) {
            $order->delete(true);
            return null;
        }

        // wc_create_order() starts with the current store currency. A
        // subscription's captured currency is the canonical renewal currency
        // and remains authoritative if the store currency changes later.
        $order->set_currency($currency);
        $order->set_payment_method($this->id);
        $order->set_payment_method_title($this->method_title);
        $order->update_meta_data('_arraysubs_subscription_id', $subscription_id);

        $order->add_order_note(sprintf(
            /* translators: %d: subscription ID */
            __('Retroactive renewal order created for subscription #%d (Paddle charged before scheduled renewal).', 'arraysubs'),
            $subscription_id
        ));

        $order->save();

        arraysubs_add_subscription_order($subscription_id, $order->get_id());
        update_post_meta($subscription_id, '_pending_renewal_order_id', $order->get_id());

        return $order;
    }
}
