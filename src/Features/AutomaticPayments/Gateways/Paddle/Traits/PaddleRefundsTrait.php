<?php

/**
 * Paddle Refunds Trait
 *
 * Split from PaddleGateway.php — verbatim method moves only, no logic changes.
 *
 * @package ArraySubs\Features\AutomaticPayments\Gateways\Paddle\Traits
 */

namespace ArraySubs\Features\AutomaticPayments\Gateways\Paddle\Traits;

defined('ABSPATH') || exit;

use ArraySubs\Features\AutomaticPayments\Services\PaymentLoggingService;
use ArraySubs\Features\AutomaticPayments\Services\DisputeRecorder;
use ArraySubs\Features\AutomaticPayments\Services\ExternalRefundRecorder;
use ArraySubs\Features\AutomaticPayments\Services\TwoWaySyncGuard;
use ArraySubs\Supports\ActionScheduler;

trait PaddleRefundsTrait
{
    /**
     * Remember which WooCommerce refund is being processed.
     *
     * WooCommerce creates the refund object and then calls `process_refund()`
     * without passing it, so the id is captured here on the way past. Paddle has
     * no idempotency key for adjustments, which makes an ArraySubs-side fence the
     * only thing standing between a repeated click and a second real refund.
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

        if (is_object($refund) && method_exists($refund, 'get_id') && (int) $refund->get_id() > 0) {
            $this->pending_refund_id = (int) $refund->get_id();
        }
    }

    /**
     * Execute a refund at Paddle via the Adjustment API.
     *
     * @param int        $order_id The WooCommerce order ID.
     * @param float|null $amount   The refund amount.
     * @param string     $reason   The refund reason.
     * @return bool|\WP_Error
     */
    protected function processGatewayRefund(int $order_id, ?float $amount, string $reason)
    {
        $order = wc_get_order($order_id);

        if (! $order) {
            return new \WP_Error('invalid_order', __('Order not found.', 'arraysubs'));
        }

        $transaction_id = $order->get_meta('_paddle_transaction_id');

        if (empty($transaction_id)) {
            return new \WP_Error('no_transaction', __('No Paddle transaction found for this order.', 'arraysubs'));
        }

        if ($this->isPaddlePlanSwitchOrder($order)) {
            return new \WP_Error(
                'paddle_plan_switch_refund_external_only',
                __('Paddle plan-switch charges cannot be refunded from WooCommerce. Create one full refund in Paddle; ArraySubs will verify the approved adjustment and mirror it locally without rolling back the switched subscription. Partial refunds are not supported.', 'arraysubs')
            );
        }

        $adjustment_params = [
            'action'         => 'refund',
            'transaction_id' => $transaction_id,
            'reason'         => ! empty($reason) ? $reason : __('Refund from store', 'arraysubs'),
        ];

        $refund_amount = null !== $amount ? (float) $amount : (float) $order->get_total();

        if (abs($refund_amount - (float) $order->get_total()) < 0.000001) {
            $adjustment_params['type'] = 'full';
        } else {
            // A partial refund needs an exact allocation across the
            // transaction's own `txnitm_*` items — inventing an id, or spreading
            // an amount across tax-inclusive lines, refunds the wrong money.
            $allocation = $this->buildPaddlePartialRefundAllocation(
                $order,
                (string) $transaction_id,
                $refund_amount
            );

            if (is_wp_error($allocation)) {
                return $allocation;
            }

            $adjustment_params['type']  = 'partial';
            $adjustment_params['items'] = $allocation;
        }

        // Refunds apply only to a completed transaction; a billed or past-due one
        // has not settled, so the money to give back is not there yet and Paddle
        // wants a credit instead. Getting this wrong returns a confusing API
        // error to the person clicking Refund.
        $transaction_action = $this->resolvePaddleAdjustmentAction((string) $transaction_id);

        if (is_wp_error($transaction_action)) {
            return $transaction_action;
        }

        $adjustment_params['action'] = $transaction_action;

        // One adjustment per WooCommerce refund attempt. Without this fence a
        // repeated click — or a retried request whose response was lost — issues
        // a second real refund.
        $fence_key = $this->buildPaddleRefundFenceKey($order, $refund_amount);

        if ('' === $fence_key) {
            return new \WP_Error(
                'paddle_refund_attempt_unidentified',
                __('This refund could not be given a unique reference, so it was not sent to Paddle. Please retry from the order screen.', 'arraysubs')
            );
        }

        if ($this->paddleRefundFenceIsClaimed($order, $fence_key)) {
            return new \WP_Error(
                'paddle_refund_already_issued',
                __('This refund has already been sent to Paddle. Reload the order to see its current state.', 'arraysubs')
            );
        }

        if (! $this->claimPaddleRefundFence($order, $fence_key)) {
            return new \WP_Error(
                'paddle_refund_fence_failed',
                __('The refund could not be recorded safely, so it was not sent to Paddle.', 'arraysubs')
            );
        }

        // Mark refund as locally initiated only after the request is valid.
        // An unsupported request must not suppress a future external refund
        // webhook.
        $subscription_ids = $this->getSubscriptionsForOrder($order);
        foreach ($subscription_ids as $sub_id) {
            TwoWaySyncGuard::markInitiated('refund', $sub_id);
        }

        $result = $this->getApi()->createAdjustment($adjustment_params);

        if (is_wp_error($result)) {
            // The claim stays: Paddle has no idempotency key for adjustments, so
            // a failed call may still have created one. Releasing it here would
            // let a retry refund the money twice. Reconciliation, or the
            // adjustment webhook, resolves it.
            foreach ($subscription_ids as $sub_id) {
                TwoWaySyncGuard::clear('refund', $sub_id);
            }

            $order->add_order_note(sprintf(
                /* translators: %s: reason reported by Paddle */
                __('The refund request to Paddle failed and its outcome is unknown: %s. Check the adjustment in your Paddle dashboard before retrying — ArraySubs will not send this refund again on its own.', 'arraysubs'),
                $result->get_error_message()
            ));

            return $result;
        }

        $this->recordPaddleRefundFenceResult(
            $order,
            $fence_key,
            (string) ($result['id'] ?? '')
        );

        $this->log('info', sprintf(
            'Paddle %1$s created for order %2$d, amount: %3$s',
            $adjustment_params['action'],
            $order_id,
            null !== $amount ? wc_format_decimal((string) $amount, wc_get_price_decimals()) : 'full'
        ));

        return true;
    }

    /**
     * Allocate a partial refund across a Paddle transaction's own items.
     *
     * Allocation is proportional to each item's settled total and the remainder
     * is placed on the largest item, so the parts always sum to exactly the
     * requested amount. A cent lost to rounding here is a refund that does not
     * match the WooCommerce refund record.
     *
     * @param \WC_Order $order          Order being refunded.
     * @param string    $transaction_id Paddle transaction ID.
     * @param float     $refund_amount  Requested refund amount, major units.
     * @return array<int, array<string, mixed>>|\WP_Error
     */
    private function buildPaddlePartialRefundAllocation(
        \WC_Order $order,
        string $transaction_id,
        float $refund_amount
    ) {
        $currency = strtoupper((string) $order->get_currency());
        $target   = (int) $this->formatAmountForPaddle(
            wc_format_decimal((string) $refund_amount, wc_get_price_decimals()),
            $currency
        );

        if ($target <= 0) {
            return new \WP_Error(
                'paddle_partial_refund_amount_invalid',
                __('A partial refund must be greater than zero.', 'arraysubs')
            );
        }

        $transaction = $this->getApi()->getTransaction($transaction_id);

        if (is_wp_error($transaction)) {
            return new \WP_Error(
                'paddle_partial_refund_transaction_unreadable',
                __('The Paddle transaction behind this order could not be read, so a partial refund cannot be allocated safely.', 'arraysubs')
            );
        }

        $items = [];

        foreach ((array) ($transaction['details']['line_items'] ?? []) as $line) {
            if (! is_array($line)) {
                continue;
            }

            $item_id = (string) ($line['id'] ?? '');
            $total   = (int) ($line['totals']['total'] ?? 0);

            if (1 !== preg_match('/^txnitm_[A-Za-z0-9_-]+$/D', $item_id) || $total <= 0) {
                continue;
            }

            $items[] = ['id' => $item_id, 'total' => $total];
        }

        if ([] === $items) {
            return new \WP_Error(
                'paddle_partial_refund_items_missing',
                __('Paddle did not report refundable items for this transaction, so a partial refund cannot be allocated.', 'arraysubs')
            );
        }

        $refundable = array_sum(array_column($items, 'total'));

        if ($target > $refundable) {
            return new \WP_Error(
                'paddle_partial_refund_amount_exceeds',
                __('The refund is larger than the amount Paddle settled for this transaction.', 'arraysubs')
            );
        }

        $allocation = [];
        $assigned   = 0;
        $largest    = 0;

        foreach ($items as $index => $item) {
            $share = (int) floor($target * $item['total'] / $refundable);

            $allocation[$index] = [
                'item_id' => $item['id'],
                'type'    => 'partial',
                'amount'  => $share,
            ];

            $assigned += $share;

            if ($item['total'] > $items[$largest]['total']) {
                $largest = $index;
            }
        }

        // Rounding down every share leaves a remainder; it goes on the largest
        // item so the allocation sums to exactly what was asked for.
        $allocation[$largest]['amount'] += ($target - $assigned);

        $payload = [];

        foreach ($allocation as $entry) {
            if ($entry['amount'] <= 0) {
                continue;
            }

            $payload[] = [
                'item_id' => $entry['item_id'],
                'type'    => 'partial',
                'amount'  => (string) $entry['amount'],
            ];
        }

        if ([] === $payload) {
            return new \WP_Error(
                'paddle_partial_refund_allocation_failed',
                __('The partial refund could not be allocated across the Paddle transaction items.', 'arraysubs')
            );
        }

        return $payload;
    }

    /**
     * Whether a Paddle transaction should be refunded or credited.
     *
     * A refund returns settled money; a credit cancels money not yet collected.
     * Paddle rejects the wrong one.
     *
     * @param string $transaction_id Paddle transaction ID.
     * @return string|\WP_Error `refund` or `credit`.
     */
    private function resolvePaddleAdjustmentAction(string $transaction_id)
    {
        $transaction = $this->getApi()->getTransaction($transaction_id);

        if (is_wp_error($transaction)) {
            return new \WP_Error(
                'paddle_refund_transaction_unreadable',
                __('The Paddle transaction behind this order could not be read, so the refund was not sent.', 'arraysubs')
            );
        }

        $status = sanitize_key((string) ($transaction['status'] ?? ''));

        if ('completed' === $status) {
            return 'refund';
        }

        if (in_array($status, ['billed', 'past_due'], true)) {
            return 'credit';
        }

        return new \WP_Error(
            'paddle_refund_transaction_not_adjustable',
            sprintf(
                /* translators: %s: Paddle transaction status */
                __('Paddle reports this transaction as %s, which cannot be refunded or credited.', 'arraysubs'),
                $status ?: __('unknown', 'arraysubs')
            )
        );
    }

    /**
     * Build the per-attempt refund fence key for an order.
     *
     * @param \WC_Order $order  Order being refunded.
     * @param float     $amount Refund amount.
     * @return string Empty when no refund can be identified.
     */
    private function buildPaddleRefundFenceKey(\WC_Order $order, float $amount): string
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

        return sprintf(
            'refund:%1$d:%2$s',
            $refund_id,
            wc_format_decimal((string) $amount, wc_get_price_decimals())
        );
    }

    /**
     * Whether a refund attempt has already been sent to Paddle.
     *
     * @param \WC_Order $order     Order being refunded.
     * @param string    $fence_key Attempt key.
     * @return bool
     */
    private function paddleRefundFenceIsClaimed(\WC_Order $order, string $fence_key): bool
    {
        $fence = $order->get_meta(self::META_PADDLE_REFUND_ATTEMPT_FENCE, true);

        return is_array($fence) && array_key_exists($fence_key, $fence);
    }

    /**
     * Claim a refund attempt before it is sent, and verify the readback.
     *
     * @param \WC_Order $order     Order being refunded.
     * @param string    $fence_key Attempt key.
     * @return bool
     */
    private function claimPaddleRefundFence(\WC_Order $order, string $fence_key): bool
    {
        $fence = $order->get_meta(self::META_PADDLE_REFUND_ATTEMPT_FENCE, true);
        $fence = is_array($fence) ? $fence : [];

        $fence[$fence_key] = [
            'state'      => 'sent',
            'claimed_at' => current_time('mysql', true),
        ];

        $order->update_meta_data(self::META_PADDLE_REFUND_ATTEMPT_FENCE, $fence);
        $order->save();

        $stored = wc_get_order($order->get_id());

        if (! $stored instanceof \WC_Order) {
            return false;
        }

        $readback = $stored->get_meta(self::META_PADDLE_REFUND_ATTEMPT_FENCE, true);

        return is_array($readback) && array_key_exists($fence_key, $readback);
    }

    /**
     * Record the adjustment id a claimed refund attempt produced.
     *
     * @param \WC_Order $order         Order being refunded.
     * @param string    $fence_key     Attempt key.
     * @param string    $adjustment_id Paddle adjustment ID.
     * @return void
     */
    private function recordPaddleRefundFenceResult(
        \WC_Order $order,
        string $fence_key,
        string $adjustment_id
    ): void {
        $order = wc_get_order($order->get_id());

        if (! $order instanceof \WC_Order) {
            return;
        }

        $fence = $order->get_meta(self::META_PADDLE_REFUND_ATTEMPT_FENCE, true);
        $fence = is_array($fence) ? $fence : [];

        $fence[$fence_key] = [
            'state'         => 'issued',
            'adjustment_id' => sanitize_text_field($adjustment_id),
            'issued_at'     => current_time('mysql', true),
        ];

        $order->update_meta_data(self::META_PADDLE_REFUND_ATTEMPT_FENCE, $fence);
        $order->save();
    }

    /**
     * Handle external refund created at Paddle.
     *
     * Triggered by adjustment.created webhook with action=refund.
     *
     * @param array $context Event context.
     * @return array{success: bool, message: string}
     */
    public function handleRefundCreated(array $context): array
    {
        $subscription_id = (int) ($context['subscription_id'] ?? 0);
        $order_id        = $context['order_id'] ?? 0;
        $payload         = $context['payload'] ?? [];

        if (0 === $subscription_id && $order_id > 0) {
            $order = $this->reloadOrder((int) $order_id);
            if (! $order instanceof \WC_Order || ! $this->isPaddlePlanSwitchOrder($order)) {
                return ['success' => false, 'message' => 'Plan-switch compensation order was not found.'];
            }

            $context_data = $this->getPaddlePlanSwitchContext($order, false, true);
            $transaction_id = (string) ($payload['transaction_id'] ?? '');
            if (
                empty($context_data['valid'])
                || 1 !== preg_match('/^txn_[A-Za-z0-9_-]+$/D', $transaction_id)
                || 'refund' !== sanitize_key((string) ($payload['action'] ?? ''))
                || ! $this->orderMatchesPaddleTransaction($order, $transaction_id)
            ) {
                return ['success' => false, 'message' => 'Plan-switch refund routing identity is invalid.'];
            }

            $resolved_subscription_id = (int) ($context_data['subscription_id'] ?? 0);
            $adjustment_id = trim((string) ($payload['id'] ?? ''));
            $adjustment_status = sanitize_key((string) ($payload['status'] ?? ''));
            $blocked_observation = false;
            $refund_locks = [];
            $subscription_locked = false;
            $order_locked = false;
            try {
                $refund_locks = $this->acquirePaddlePlanSwitchRefundLocks(
                    $this->getPaddlePlanSwitchRefundLockIds(
                        $order,
                        (array) ($context_data['contract'] ?? [])
                    )
                );
                $this->acquireSubscriptionMutationLock($resolved_subscription_id);
                $subscription_locked = true;
                $this->acquireOrderPaymentLock($order->get_id());
                $order_locked = true;

                // Re-read every input after locking. Persisting the signed
                // webhook observation first closes Paddle's possible
                // webhook-before-list consistency window: an empty list can no
                // longer be interpreted as permission to finalize the charge.
                $order = $this->reloadOrder($order->get_id());
                $context_data = $order instanceof \WC_Order
                    ? $this->getPaddlePlanSwitchContext($order, false, true)
                    : [];
                $stored_observation_id = $order instanceof \WC_Order
                    ? trim((string) $order->get_meta(
                        self::META_PADDLE_PLAN_SWITCH_REFUND_ID,
                        true
                    ))
                    : '';
                $stored_observation_status = $order instanceof \WC_Order
                    ? sanitize_key((string) $order->get_meta(
                        self::META_PADDLE_PLAN_SWITCH_REFUND_STATUS,
                        true
                    ))
                    : '';
                $strict_identity_matches = $order instanceof \WC_Order
                    && ! empty($context_data['valid'])
                    && $this->paddlePlanSwitchAdjustmentIdentityMatches(
                        (array) $payload,
                        $order,
                        $context_data,
                        $transaction_id
                    );
                if (
                    ! $order instanceof \WC_Order
                    || empty($context_data['valid'])
                    || (int) ($context_data['subscription_id'] ?? 0)
                        !== $resolved_subscription_id
                    || ! $this->orderMatchesPaddleTransaction($order, $transaction_id)
                ) {
                    return ['success' => false, 'message' => 'Plan-switch refund identity changed while locking.'];
                }

                if (! $strict_identity_matches) {
                    if (! $this->persistBlockedPaddlePlanSwitchRefundObservation(
                        $order,
                        (array) $payload,
                        'malformed_adjustment_identity',
                        $resolved_subscription_id,
                        $transaction_id
                    )) {
                        return ['success' => false, 'message' => 'Malformed plan-switch refund activity could not be recorded.'];
                    }
                    $blocked_observation = true;
                } elseif (! $this->paddlePlanSwitchSignedRefundShapeMatches(
                    (array) $payload,
                    $order,
                    $context_data
                )) {
                    // Type, status, and covering amount are already signed
                    // webhook facts. Persist their unsafe disposition before
                    // any eventually-consistent transaction/list read so a
                    // later same-ID provider copy cannot erase a partial or
                    // malformed refund observation.
                    if (! $this->persistBlockedPaddlePlanSwitchRefundObservation(
                        $order,
                        (array) $payload,
                        'non_covering_signed_adjustment',
                        $resolved_subscription_id,
                        $transaction_id
                    )) {
                        return ['success' => false, 'message' => 'Non-covering plan-switch refund activity could not be recorded.'];
                    }
                    $blocked_observation = true;
                }

                // Seed the exact signed observation before any provider read.
                // If transaction data is briefly unavailable or pre-completed,
                // this ID still makes every payment/list replay fail closed.
                if (
                    ! $blocked_observation
                    && '' !== $stored_observation_id
                    && ! hash_equals($stored_observation_id, $adjustment_id)
                ) {
                    if (! $this->persistBlockedPaddlePlanSwitchRefundObservation(
                        $order,
                        (array) $payload,
                        'additional_adjustment',
                        $resolved_subscription_id,
                        $transaction_id
                    )) {
                        return ['success' => false, 'message' => 'Conflicting plan-switch refund activity could not be recorded.'];
                    }
                    $blocked_observation = true;
                } elseif (! $blocked_observation && '' !== $stored_observation_id) {
                    $effective_signed_status = $this->mergePaddlePlanSwitchRefundStatus(
                        $stored_observation_status,
                        $adjustment_status
                    );
                    if ('' === $effective_signed_status) {
                        if (! $this->persistBlockedPaddlePlanSwitchRefundObservation(
                            $order,
                            (array) $payload,
                            'conflicting_adjustment_status',
                            $resolved_subscription_id,
                            $transaction_id
                        )) {
                            return ['success' => false, 'message' => 'Conflicting plan-switch refund status could not be recorded.'];
                        }
                        $blocked_observation = true;
                    } elseif (! hash_equals(
                        $stored_observation_status,
                        $effective_signed_status
                    )) {
                        $adjustment_status = $effective_signed_status;
                        $status_observation_order = $order;
                        $this->persistOrderGatewayMeta(
                            $order,
                            [
                                self::META_PADDLE_PLAN_SWITCH_REFUND_STATUS => $adjustment_status,
                            ]
                        );
                        $order = $this->reloadOrder($order->get_id());
                        if (
                            ! $order instanceof \WC_Order
                            || ! hash_equals(
                                $adjustment_status,
                                (string) $order->get_meta(
                                    self::META_PADDLE_PLAN_SWITCH_REFUND_STATUS,
                                    true
                                )
                            )
                        ) {
                            if (! $this->persistPaddlePlanSwitchRefundBlockFallback(
                                $order instanceof \WC_Order
                                    ? $order
                                    : $status_observation_order,
                                $resolved_subscription_id,
                                $transaction_id,
                                $adjustment_id,
                                'refund_status_persistence_failed'
                            )) {
                                return ['success' => false, 'message' => 'Plan-switch refund status and fallback could not be persisted.'];
                            }

                            return ['success' => false, 'message' => 'Plan-switch refund status could not be persisted.'];
                        }
                    }
                } elseif (! $blocked_observation && '' === $stored_observation_id) {
                    $observation_order = $order;
                    $expected_observation_status = '' !== $adjustment_status
                        ? $adjustment_status
                        : 'unknown';
                    $this->persistOrderGatewayMeta(
                        $order,
                        [
                            self::META_PADDLE_PLAN_SWITCH_REFUND_ID => $adjustment_id,
                            self::META_PADDLE_PLAN_SWITCH_REFUND_STATUS => $expected_observation_status,
                        ]
                    );
                    $order = $this->reloadOrder($order->get_id());
                    if (
                        ! $order instanceof \WC_Order
                        || ! hash_equals(
                            $adjustment_id,
                            (string) $order->get_meta(
                                self::META_PADDLE_PLAN_SWITCH_REFUND_ID,
                                true
                            )
                        )
                        || ! hash_equals(
                            $expected_observation_status,
                            (string) $order->get_meta(
                                self::META_PADDLE_PLAN_SWITCH_REFUND_STATUS,
                                true
                            )
                        )
                    ) {
                        if (! $this->persistPaddlePlanSwitchRefundBlockFallback(
                            $order instanceof \WC_Order ? $order : $observation_order,
                            $resolved_subscription_id,
                            $transaction_id,
                            1 === preg_match('/^adj_[A-Za-z0-9_-]+$/D', $adjustment_id)
                                ? $adjustment_id
                                : 'unsafe_' . substr(
                                    hash('sha256', (string) wp_json_encode($payload)),
                                    0,
                                    40
                                ),
                            'refund_observation_persistence_failed'
                        )) {
                            return ['success' => false, 'message' => 'Plan-switch refund observation and fallback could not be persisted.'];
                        }

                        return ['success' => false, 'message' => 'Plan-switch refund observation could not be persisted.'];
                    }
                }

                if ($blocked_observation) {
                    $transaction = null;
                } else {
                    $transaction = $this->getApi()->getTransaction($transaction_id);
                }
                if (
                    ! is_array($transaction)
                    || ! $this->paddlePlanSwitchCompletedEvidenceMatches(
                        $order,
                        $transaction,
                        $context_data,
                        $transaction_id
                    )
                ) {
                    if ($blocked_observation) {
                        $this->addPaddlePlanSwitchRecoveryNote(
                            $order,
                            __('Paddle reported partial, malformed, additional, or conflicting refund activity for this plan-switch charge. Automatic plan changes are blocked for urgent manual review.', 'arraysubs')
                        );
                    }
                    $this->schedulePaddlePlanSwitchRecovery(
                        $resolved_subscription_id,
                        $order->get_id(),
                        $transaction_id,
                        1,
                        MINUTE_IN_SECONDS
                    );
                    return [
                        'success' => true,
                        'message' => 'Plan-switch refund was recorded pending authoritative transaction verification.',
                    ];
                }

                $is_exact_full_refund = $this->paddlePlanSwitchCompensationMatches(
                    (array) $payload,
                    $order,
                    $context_data,
                    $transaction,
                    null
                );
                $settlement = $this->getPaddlePlanSwitchSettlement(
                    $transaction,
                    $this->formatAmountForPaddle(
                        (string) $order->get_total(),
                        strtoupper((string) $order->get_currency())
                    ),
                    true
                );
                $blocked_reason = '';
                if ('' !== $order->get_meta(
                    self::META_PADDLE_PLAN_SWITCH_REFUND_BLOCKED,
                    true
                )) {
                    $blocked_reason = 'existing_blocked_observation';
                } elseif (
                    '' === $stored_observation_id
                    && '' !== $stored_observation_status
                ) {
                    $blocked_reason = 'conflicting_adjustment_metadata';
                } elseif (
                    ! empty($settlement['valid'])
                    && (int) ($settlement['customer_credit'] ?? 0) > 0
                ) {
                    $blocked_reason = 'customer_credit_refund_requires_manual_review';
                } elseif (! $is_exact_full_refund) {
                    $blocked_reason = 'non_covering_adjustment';
                } else {
                    $effective_status = $this->mergePaddlePlanSwitchRefundStatus(
                        $stored_observation_status,
                        $adjustment_status
                    );
                    if ('' === $effective_status) {
                        $blocked_reason = 'conflicting_adjustment_status';
                    } else {
                        $adjustment_status = $effective_status;
                    }
                }

                if ('' !== $blocked_reason) {
                    if (! $this->persistBlockedPaddlePlanSwitchRefundObservation(
                        $order,
                        (array) $payload,
                        $blocked_reason,
                        $resolved_subscription_id
                    )) {
                        return ['success' => false, 'message' => 'Unsafe plan-switch refund activity could not be recorded.'];
                    }

                    $blocked_observation = true;
                    $this->addPaddlePlanSwitchRecoveryNote(
                        $order,
                        __('Paddle reported partial, malformed, additional, or conflicting refund activity for this plan-switch charge. Automatic plan changes are blocked for urgent manual review.', 'arraysubs')
                    );
                    $this->schedulePaddlePlanSwitchRecovery(
                        $resolved_subscription_id,
                        $order->get_id(),
                        $transaction_id,
                        1,
                        DAY_IN_SECONDS
                    );
                } else {
                    $this->persistOrderGatewayMeta(
                        $order,
                        [
                            self::META_PADDLE_PLAN_SWITCH_REFUND_ID     => $adjustment_id,
                            self::META_PADDLE_PLAN_SWITCH_REFUND_STATUS => $adjustment_status,
                        ]
                    );
                    $order = $this->reloadOrder($order->get_id());
                    if (
                        ! $order instanceof \WC_Order
                        || ! hash_equals(
                            $adjustment_id,
                            (string) $order->get_meta(
                                self::META_PADDLE_PLAN_SWITCH_REFUND_ID,
                                true
                            )
                        )
                        || ! hash_equals(
                            $adjustment_status,
                            (string) $order->get_meta(
                                self::META_PADDLE_PLAN_SWITCH_REFUND_STATUS,
                                true
                            )
                        )
                    ) {
                        return ['success' => false, 'message' => 'Plan-switch refund observation could not be persisted.'];
                    }

                    $this->expirePlanSwitchCheckout(
                        $resolved_subscription_id,
                        $order->get_id(),
                        $transaction_id,
                        0
                    );
                }
            } finally {
                if ($order_locked) {
                    ActionScheduler::releaseLock(
                        ActionScheduler::HOOK_GATEWAY_ORDER_PAYMENT,
                        [(int) $order_id]
                    );
                }
                if ($subscription_locked) {
                    ActionScheduler::releaseLock(
                        ActionScheduler::HOOK_SUBSCRIPTION_MUTATION,
                        [$resolved_subscription_id]
                    );
                }
                $this->releasePaddlePlanSwitchRefundLocks($refund_locks);
            }

            if ($blocked_observation) {
                return [
                    'success' => true,
                    'message' => 'Unsafe plan-switch refund activity was recorded and blocked for manual review.',
                ];
            }

            $order = $this->reloadOrder($order->get_id());
            $stored_id = $order instanceof \WC_Order
                ? trim((string) $order->get_meta(
                    self::META_PADDLE_PLAN_SWITCH_REFUND_ID,
                    true
                ))
                : '';
            $stored_status = $order instanceof \WC_Order
                ? sanitize_key((string) $order->get_meta(
                    self::META_PADDLE_PLAN_SWITCH_REFUND_STATUS,
                    true
                ))
                : '';

            if (
                $order instanceof \WC_Order
                && '' !== $adjustment_id
                && hash_equals($adjustment_id, $stored_id)
            ) {
                if ('approved' === $stored_status) {
                    foreach (
                        [
                            '_arraysubs_switch_compensated',
                            '_arraysubs_switch_accounting_refund',
                        ] as $meta_key
                    ) {
                        $local_refund = $order->get_meta($meta_key, true);
                        if (
                            is_array($local_refund)
                            && hash_equals(
                                $adjustment_id,
                                (string) ($local_refund['provider_refund_id'] ?? '')
                            )
                        ) {
                            return ['success' => true, 'message' => 'Approved plan-switch refund reconciled locally.'];
                        }
                    }
                } elseif (in_array($stored_status, ['rejected', 'reversed'], true)) {
                    return ['success' => true, 'message' => 'Plan-switch refund decision recorded for recovery.'];
                } elseif ('pending_approval' === $stored_status) {
                    $scheduled = $this->schedulePaddlePlanSwitchRecovery(
                        $resolved_subscription_id,
                        $order->get_id(),
                        $transaction_id,
                        1,
                        MINUTE_IN_SECONDS
                    );
                    if ($scheduled) {
                        return ['success' => true, 'message' => 'Pending plan-switch refund recorded and queued for reconciliation.'];
                    }
                }
            }

            $this->schedulePaddlePlanSwitchRecovery(
                $resolved_subscription_id,
                (int) $order_id,
                $transaction_id,
                1,
                MINUTE_IN_SECONDS
            );

            return ['success' => false, 'message' => 'Plan-switch refund has not yet been reconciled safely.'];
        }

        if (0 === $subscription_id) {
            return ['success' => false, 'message' => 'No subscription found for refund.'];
        }

        // Check two-way sync guard (skip if plugin-initiated)
        if (TwoWaySyncGuard::wasInitiatedLocally('refund', $subscription_id)) {
            TwoWaySyncGuard::clear('refund', $subscription_id);
            return ['success' => true, 'message' => 'Refund was plugin-initiated — skipping echo.'];
        }

        // Paddle's `action` set is refund | credit | chargeback |
        // chargeback_reverse | chargeback_warning | credit_reverse, and Paddle
        // raises the chargeback adjustments itself — pulling the funds back out
        // of the seller. Treating everything that is not a refund as "nothing
        // happened" meant a chargeback silently did nothing at all, and the
        // dispute handlers below were unreachable.
        $action = sanitize_key((string) ($payload['action'] ?? ''));

        switch ($action) {
            case 'chargeback':
            case 'chargeback_warning':
                return $this->handleDisputeCreated(array_merge($context, [
                    'paddle_action' => $action,
                ]));

            case 'chargeback_reverse':
                return $this->handleDisputeResolved(array_merge($context, [
                    'paddle_action' => $action,
                ]));

            case 'refund':
            case 'credit':
                break;

            default:
                // credit_reverse and anything Paddle adds later: acknowledged so
                // the delivery is not retried, and logged so it is not invisible.
                PaymentLoggingService::logWebhook(
                    $this->id,
                    'debug',
                    sprintf('Paddle adjustment action "%s" recorded without action.', $action ?: 'unknown')
                );

                return ['success' => true, 'message' => 'Adjustment recorded without action.'];
        }

        $adjustment_id = $payload['id'] ?? '';
        $refund_amount = $payload['totals']['total'] ?? '0';
        $currency_code = $payload['currency_code'] ?? '';

        $this->addSubscriptionPrivateNote(
            $subscription_id,
            sprintf(
                /* translators: 1: adjustment ID, 2: amount, 3: currency */
                __('External refund at Paddle. Adjustment: %1$s, Amount: %2$s %3$s', 'arraysubs'),
                $adjustment_id,
                $refund_amount,
                $currency_code
            )
        );

        if ($order_id > 0) {
            $order = wc_get_order($order_id);
            if ($order instanceof \WC_Order) {
                $order->add_order_note(sprintf(
                    /* translators: 1: adjustment ID, 2: amount, 3: currency */
                    __('External refund from Paddle — Adjustment: %1$s, Amount: %2$s %3$s', 'arraysubs'),
                    $adjustment_id,
                    $refund_amount,
                    $currency_code
                ));

                // A note is not a refund. Refunding in the Paddle dashboard is
                // the normal support workflow for a merchant of record, and
                // without this the WooCommerce order still reads as fully paid —
                // wrong in reports, wrong in the customer's account, and it lets
                // the same money be refunded twice.
                ExternalRefundRecorder::record(
                    $this->id,
                    $order,
                    $subscription_id,
                    [
                        'reference' => (string) $adjustment_id,
                        'amount'    => $this->normalizePaddleAdjustmentAmount(
                            (string) $refund_amount,
                            (string) $currency_code
                        ),
                        'currency'  => (string) $currency_code,
                        'reason'    => 'credit' === $action
                            ? __('Credit issued at Paddle', 'arraysubs')
                            : __('Refunded at Paddle', 'arraysubs'),
                    ]
                );
            }
        }

        $this->emitWebhookAction('arraysubs_gateway_refund_created', [
            $subscription_id,
            $order_id,
            $this->id,
            $payload,
        ]);

        return ['success' => true, 'message' => 'External refund recorded.'];
    }

    /**
     * Convert a Paddle adjustment total to a major-unit amount.
     *
     * Paddle reports adjustment totals in the currency's smallest unit.
     *
     * @param string $total    Adjustment total.
     * @param string $currency Currency code.
     * @return float
     */
    private function normalizePaddleAdjustmentAmount(string $total, string $currency): float
    {
        if (! is_numeric($total)) {
            return 0.0;
        }

        return $this->fromMinorUnits((float) $total, strtoupper($currency));
    }

    /**
     * Handle a Paddle chargeback or chargeback warning.
     *
     * Paddle being Merchant of Record does not make a chargeback a non-event for
     * the seller: Paddle automatically raises a chargeback adjustment that takes
     * the funds back out of the seller's balance. The seller needs to know, and
     * the order must not silently keep reading as fully paid.
     *
     * The order's *status* is deliberately left alone — see DisputeRecorder for
     * why moving a paid order out of its paid status stops billing entirely.
     *
     * @param array $context Event context.
     * @return array{success: bool, message: string}
     */
    public function handleDisputeCreated(array $context): array
    {
        $subscription_id = (int) ($context['subscription_id'] ?? 0);
        $order_id        = (int) ($context['order_id'] ?? 0);
        $payload         = is_array($context['payload'] ?? null) ? $context['payload'] : [];
        $action          = sanitize_key((string) ($context['paddle_action'] ?? 'chargeback'));
        $order           = $order_id > 0 ? wc_get_order($order_id) : null;

        DisputeRecorder::recordOpened(
            $this->id,
            $order instanceof \WC_Order ? $order : null,
            $subscription_id,
            [
                'reference'  => (string) ($payload['id'] ?? ''),
                'reason'     => (string) ($payload['reason'] ?? ''),
                'amount'     => (string) $this->normalizePaddleAdjustmentAmount(
                    (string) ($payload['totals']['total'] ?? '0'),
                    (string) ($payload['currency_code'] ?? '')
                ),
                'currency'   => (string) ($payload['currency_code'] ?? ''),
                'is_warning' => 'chargeback_warning' === $action,
                'note'       => __('Paddle handles the dispute as Merchant of Record; review it in your Paddle dashboard.', 'arraysubs'),
            ]
        );

        $this->emitWebhookAction('arraysubs_gateway_dispute_created', [
            $subscription_id,
            $order_id,
            $this->id,
            $payload,
        ]);

        return ['success' => true, 'message' => 'Paddle chargeback recorded.'];
    }

    /**
     * Handle dispute resolved.
     *
     * @param array $context Event context.
     * @return array{success: bool, message: string}
     */
    public function handleDisputeResolved(array $context): array
    {
        $subscription_id = (int) ($context['subscription_id'] ?? 0);
        $order_id        = (int) ($context['order_id'] ?? 0);
        $payload         = is_array($context['payload'] ?? null) ? $context['payload'] : [];
        $order           = $order_id > 0 ? wc_get_order($order_id) : null;

        // Paddle only reverses a chargeback when the seller wins it, so reaching
        // here is the win.
        DisputeRecorder::recordResolved(
            $this->id,
            $order instanceof \WC_Order ? $order : null,
            $subscription_id,
            [
                'reference' => (string) ($payload['id'] ?? ''),
                'won'       => true,
                'status'    => 'chargeback_reverse',
            ]
        );

        $this->emitWebhookAction('arraysubs_gateway_dispute_resolved', [
            $subscription_id,
            $order_id,
            $this->id,
            $payload,
        ]);

        return ['success' => true, 'message' => 'Paddle chargeback reversal recorded.'];
    }
}
