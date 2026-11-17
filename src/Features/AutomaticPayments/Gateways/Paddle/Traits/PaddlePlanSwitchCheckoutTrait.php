<?php

/**
 * Paddle Plan Switch Checkout Trait
 *
 * Split from PaddleGateway.php — verbatim method moves only, no logic changes.
 *
 * @package ArraySubs\Features\AutomaticPayments\Gateways\Paddle\Traits
 */

namespace ArraySubs\Features\AutomaticPayments\Gateways\Paddle\Traits;

defined('ABSPATH') || exit;

use ArraySubs\Features\PlanSwitching\Services\PlanManager;
use ArraySubs\Supports\ActionScheduler;

trait PaddlePlanSwitchCheckoutTrait
{
    /**
     * Prepare a paid Paddle plan switch under the global lifecycle lock order.
     *
     * The immutable order contract is used only to resolve the lock target
     * before acquisition. Local and provider state are reloaded and validated
     * after both locks are held, so a renewal, cancellation, or second switch
     * cannot race transaction creation against stale subscription state.
     *
     * @param \WC_Order $order Fresh plan-switch order.
     * @return array Checkout result.
     */
    private function preparePaddlePlanSwitchCheckoutPayment(\WC_Order $order): array
    {
        $contract = PlanManager::getProrationOrderContract($order);
        $subscription_id = is_array($contract)
            ? absint($contract['subscription_id'] ?? 0)
            : 0;
        if ($subscription_id <= 0) {
            wc_add_notice(
                __('This Paddle plan-switch payment could not be authenticated. Please refresh and try again.', 'arraysubs'),
                'error'
            );

            return ['result' => 'failure', 'redirect' => ''];
        }

        try {
            $refund_lock_ids = $this->getPaddlePlanSwitchRefundLockIds(
                $order,
                $contract
            );
            $refund_locks = $this->acquirePaddlePlanSwitchRefundLocks(
                $refund_lock_ids
            );
        } catch (\Throwable $throwable) {
            wc_add_notice(
                __('This plan switch is already being updated. Please wait and try again.', 'arraysubs'),
                'notice'
            );

            return ['result' => 'failure', 'redirect' => ''];
        }

        $subscription_locked = ActionScheduler::acquireLock(
            ActionScheduler::HOOK_SUBSCRIPTION_MUTATION,
            [$subscription_id],
            HOUR_IN_SECONDS
        );
        if (! $subscription_locked) {
            $this->releasePaddlePlanSwitchRefundLocks($refund_locks);
            wc_add_notice(
                __('This subscription is already being updated. Please wait and try again.', 'arraysubs'),
                'notice'
            );

            return ['result' => 'failure', 'redirect' => ''];
        }

        $order_locked = false;

        try {
            $order_locked = ActionScheduler::acquireLock(
                ActionScheduler::HOOK_GATEWAY_ORDER_PAYMENT,
                [$order->get_id()],
                HOUR_IN_SECONDS
            );
            if (! $order_locked) {
                wc_add_notice(
                    __('Paddle checkout setup is already in progress. Please wait and try again.', 'arraysubs'),
                    'notice'
                );

                return ['result' => 'failure', 'redirect' => ''];
            }

            $fresh_order = $this->reloadOrder($order->get_id());
            $fresh_subscription = arraysubs_get_subscription($subscription_id);
            $fresh_contract = $fresh_order instanceof \WC_Order
                ? PlanManager::getProrationOrderContract($fresh_order)
                : new \WP_Error('paddle_plan_switch_order_missing');
            if (
                ! $fresh_order instanceof \WC_Order
                || ! $fresh_subscription instanceof \WP_Post
                || ! is_array($fresh_contract)
                || absint($fresh_contract['subscription_id'] ?? 0) !== $subscription_id
            ) {
                wc_add_notice(
                    __('This Paddle plan-switch payment is no longer current. Please start the switch again.', 'arraysubs'),
                    'error'
                );

                return ['result' => 'failure', 'redirect' => ''];
            }

            $payment_guard = PlanManager::validateProrationOrderForPayment(
                $fresh_order,
                $this->id
            );
            if (is_wp_error($payment_guard)) {
                wc_add_notice($payment_guard->get_error_message(), 'error');

                return ['result' => 'failure', 'redirect' => ''];
            }

            return $this->prepareCheckoutPaymentUnderLock($fresh_order);
        } finally {
            if ($order_locked) {
                ActionScheduler::releaseLock(
                    ActionScheduler::HOOK_GATEWAY_ORDER_PAYMENT,
                    [$order->get_id()]
                );
            }

            ActionScheduler::releaseLock(
                ActionScheduler::HOOK_SUBSCRIPTION_MUTATION,
                [$subscription_id]
            );
            $this->releasePaddlePlanSwitchRefundLocks($refund_locks);
        }
    }

    /**
     * Refresh both locks protecting a Paddle plan-switch checkout.
     *
     * @param int $subscription_id Linked subscription ID.
     * @param int $order_id        Plan-switch order ID.
     * @return bool True only while this request owns both leases.
     */
    private function refreshPaddlePlanSwitchCheckoutLocks(
        int $subscription_id,
        int $order_id
    ): bool {
        return $subscription_id > 0
            && $order_id > 0
            && ActionScheduler::refreshLock(
                ActionScheduler::HOOK_SUBSCRIPTION_MUTATION,
                [$subscription_id],
                HOUR_IN_SECONDS
            )
            && ActionScheduler::refreshLock(
                ActionScheduler::HOOK_GATEWAY_ORDER_PAYMENT,
                [$order_id],
                HOUR_IN_SECONDS
            );
    }

    /**
     * Schedule closure of one exact unpaid switch checkout before Paddle's
     * recurring-agreement mutation restriction can be reached.
     *
     * @param \WC_Order $order          Plan-switch order.
     * @param array     $context        Authenticated provider context.
     * @param string    $transaction_id Exact Paddle transaction ID.
     * @return bool True only when the durable action was scheduled.
     */
    private function ensurePaddlePlanSwitchCheckoutExpiryScheduled(
        \WC_Order $order,
        array $context,
        string $transaction_id
    ): bool {
        $subscription_id = absint($context['subscription_id'] ?? 0);
        $cutoff_timestamp = strtotime((string) ($context['checkout_cutoff_at'] ?? ''));

        if (
            empty($context['valid'])
            || $subscription_id <= 0
            || 1 !== preg_match('/^txn_[A-Za-z0-9_-]+$/D', $transaction_id)
            || ! $this->orderMatchesPaddleTransaction($order, $transaction_id)
            || false === $cutoff_timestamp
            || $cutoff_timestamp <= time()
            || ! ActionScheduler::isAvailable()
        ) {
            return false;
        }

        $args = [$subscription_id, $order->get_id(), $transaction_id, 0];
        if (ActionScheduler::isScheduled(
            ActionScheduler::HOOK_EXPIRE_PADDLE_PLAN_SWITCH_CHECKOUT,
            $args,
            ActionScheduler::GROUP_GATEWAY
        )) {
            return true;
        }

        $scheduled = ActionScheduler::scheduleIfNotExists(
            ActionScheduler::HOOK_EXPIRE_PADDLE_PLAN_SWITCH_CHECKOUT,
            $cutoff_timestamp,
            $args,
            ActionScheduler::GROUP_GATEWAY
        );

        return false !== $scheduled || ActionScheduler::isScheduled(
            ActionScheduler::HOOK_EXPIRE_PADDLE_PLAN_SWITCH_CHECKOUT,
            $args,
            ActionScheduler::GROUP_GATEWAY
        );
    }

    /**
     * Cancel and abandon one authenticated unpaid Paddle switch checkout.
     *
     * The caller holds subscription and order locks. A lost PATCH response is
     * reconciled through GET; local abandonment occurs only after Paddle
     * authoritatively reports the exact transaction as cancelled.
     *
     * @param \WC_Order $order          Plan-switch order.
     * @param array     $context        Authenticated provider context.
     * @param string    $transaction_id Exact Paddle transaction ID.
     * @return bool True when the remote checkout and local claim are closed.
     */
    private function closePaddlePlanSwitchCheckoutTransaction(
        \WC_Order $order,
        array $context,
        string $transaction_id
    ): bool {
        $items = [
            [
                'priceId'  => (string) ($context['charge_price_id'] ?? ''),
                'quantity' => 1,
            ],
        ];
        $transaction = $this->getApi()->getTransaction($transaction_id);
        if (is_wp_error($transaction) || ! is_array($transaction)) {
            return false;
        }

        $status = sanitize_key((string) ($transaction['status'] ?? ''));
        if ('canceled' !== $status) {
            if (! $this->recoverableCheckoutTransactionMatches(
                $transaction,
                $order,
                $items,
                0,
                ['draft', 'ready'],
                $context
            )) {
                return false;
            }

            $this->getApi()->updateTransaction(
                $transaction_id,
                ['status' => 'canceled']
            );
            $transaction = $this->getApi()->getTransaction($transaction_id);
        }

        if (
            is_wp_error($transaction)
            || ! is_array($transaction)
            || ! $this->recoverableCheckoutTransactionMatches(
                $transaction,
                $order,
                $items,
                0,
                ['canceled'],
                $context
            )
            || ! method_exists(PlanManager::class, 'abandonPendingProrationOrder')
        ) {
            return false;
        }

        $abandoned = PlanManager::abandonPendingProrationOrder(
            (int) ($context['subscription_id'] ?? 0),
            $order->get_id(),
            __('Paddle plan-switch checkout closed before the provider billing cutoff.', 'arraysubs')
        );

        if (is_wp_error($abandoned)) {
            return false;
        }

        $this->persistOrderGatewayMeta(
            $order,
            [self::META_PADDLE_PLAN_SWITCH_CHECKOUT_CLOSED => $transaction_id]
        );
        $order = $this->reloadOrder($order->get_id());

        return $order instanceof \WC_Order
            && hash_equals(
                $transaction_id,
                (string) $order->get_meta(
                    self::META_PADDLE_PLAN_SWITCH_CHECKOUT_CLOSED,
                    true
                )
            );
    }

    /**
     * Recover one exact Paddle switch checkout after its safe payment window.
     *
     * This handler never trusts scheduled arguments as authorization. It takes
     * locks in the global lifecycle order, reloads the signed local contract,
     * and independently reads the exact provider transaction. Open checkouts
     * are canceled and read back. Completed checkouts are finalized or moved
     * into the durable full-refund compensation flow.
     *
     * @param int    $subscription_id Local subscription ID.
     * @param int    $order_id        Local plan-switch order ID.
     * @param string $transaction_id  Exact Paddle transaction ID.
     * @param int    $attempt         Recovery attempt number.
     * @return void
     */
    public function expirePlanSwitchCheckout(
        int $subscription_id,
        int $order_id,
        string $transaction_id,
        int $attempt
    ): void {
        if (
            $subscription_id <= 0
            || $order_id <= 0
            || 1 !== preg_match('/^txn_[A-Za-z0-9_-]+$/D', $transaction_id)
            || $attempt < 0
        ) {
            return;
        }

        $candidate_order = $this->reloadOrder($order_id);
        $candidate_context = $candidate_order instanceof \WC_Order
            ? $this->getPaddlePlanSwitchContext($candidate_order, false, true)
            : [];
        if (
            ! $candidate_order instanceof \WC_Order
            || empty($candidate_context['valid'])
            || (int) ($candidate_context['subscription_id'] ?? 0) !== $subscription_id
        ) {
            return;
        }

        try {
            $refund_locks = $this->acquirePaddlePlanSwitchRefundLocks(
                $this->getPaddlePlanSwitchRefundLockIds(
                    $candidate_order,
                    (array) ($candidate_context['contract'] ?? [])
                )
            );
        } catch (\Throwable $throwable) {
            $this->schedulePaddlePlanSwitchRecovery(
                $subscription_id,
                $order_id,
                $transaction_id,
                $attempt + 1
            );
            return;
        }

        $subscription_locked = false;
        $order_locked = false;

        try {
            $subscription_locked = ActionScheduler::acquireLock(
                ActionScheduler::HOOK_SUBSCRIPTION_MUTATION,
                [$subscription_id],
                HOUR_IN_SECONDS
            );
            if (! $subscription_locked) {
                $this->schedulePaddlePlanSwitchRecovery(
                    $subscription_id,
                    $order_id,
                    $transaction_id,
                    $attempt + 1
                );
                return;
            }

            $order_locked = ActionScheduler::acquireLock(
                ActionScheduler::HOOK_GATEWAY_ORDER_PAYMENT,
                [$order_id],
                HOUR_IN_SECONDS
            );
            if (! $order_locked) {
                $this->schedulePaddlePlanSwitchRecovery(
                    $subscription_id,
                    $order_id,
                    $transaction_id,
                    $attempt + 1
                );
                return;
            }

            $order = $this->reloadOrder($order_id);
            if (! $order instanceof \WC_Order || ! $this->isPaddlePlanSwitchOrder($order)) {
                return;
            }

            if (hash_equals(
                $transaction_id,
                (string) $order->get_meta(
                    self::META_PADDLE_PLAN_SWITCH_CHECKOUT_CLOSED,
                    true
                )
            )) {
                return;
            }

            $context = $this->getPaddlePlanSwitchContext($order, false, true);
            if (
                empty($context['valid'])
                || (int) ($context['subscription_id'] ?? 0) !== $subscription_id
                || ! $this->orderMatchesPaddleTransaction($order, $transaction_id)
            ) {
                $this->addPaddlePlanSwitchRecoveryNote(
                    $order,
                    __('Paddle plan-switch recovery stopped because its signed provider context no longer matches. Manual review is required.', 'arraysubs')
                );
                return;
            }

            $cutoff_timestamp = strtotime((string) ($context['checkout_cutoff_at'] ?? ''));
            if (false === $cutoff_timestamp) {
                return;
            }

            $transaction = $this->getApi()->getTransaction($transaction_id);
            if (is_wp_error($transaction) || ! is_array($transaction)) {
                $this->schedulePaddlePlanSwitchRecovery(
                    $subscription_id,
                    $order_id,
                    $transaction_id,
                    $attempt + 1
                );
                return;
            }

            $status = sanitize_key((string) ($transaction['status'] ?? ''));
            if (in_array($status, ['draft', 'ready', 'canceled'], true)) {
                // An action may be invoked manually or delivered early by a
                // clock-skewed runner. Open checkouts remain valid until their
                // authenticated cutoff; completed payments are handled below
                // immediately even when another signal queued recovery early.
                if ('canceled' !== $status && $cutoff_timestamp > time()) {
                    $this->schedulePaddlePlanSwitchRecovery(
                        $subscription_id,
                        $order_id,
                        $transaction_id,
                        $attempt + 1,
                        $cutoff_timestamp - time()
                    );
                    return;
                }

                if (! $this->closePaddlePlanSwitchCheckoutTransaction(
                    $order,
                    $context,
                    $transaction_id
                )) {
                    $this->schedulePaddlePlanSwitchRecovery(
                        $subscription_id,
                        $order_id,
                        $transaction_id,
                        $attempt + 1
                    );
                }
                return;
            }

            if ('completed' !== $status) {
                $this->schedulePaddlePlanSwitchRecovery(
                    $subscription_id,
                    $order_id,
                    $transaction_id,
                    $attempt + 1
                );
                return;
            }

            if (! $this->paddlePlanSwitchCompletedEvidenceMatches(
                $order,
                $transaction,
                $context,
                $transaction_id
            )) {
                $this->addPaddlePlanSwitchRecoveryNote(
                    $order,
                    __('Paddle reported a completed plan-switch charge whose exact payment evidence did not match. Manual review is required.', 'arraysubs')
                );
                return;
            }

            $refund = $this->reconcilePaddlePlanSwitchRefunds(
                $order,
                $context,
                $transaction
            );
            $refund_state = (string) ($refund['state'] ?? 'error');
            if ('approved' === $refund_state) {
                $recorded = $this->recordApprovedPaddlePlanSwitchRefund(
                    $order,
                    $context,
                    $transaction,
                    (array) ($refund['adjustment'] ?? [])
                );
                if (
                    is_wp_error($recorded)
                    && 'paddle_plan_switch_refund_after_partial_finalization'
                        === $recorded->get_error_code()
                ) {
                    $finalized = PlanManager::finalizeProrationOrder($order);
                    $order = $this->reloadOrder($order_id);
                    if (
                        ! is_wp_error($finalized)
                        && $order instanceof \WC_Order
                        && PlanManager::isProrationOrderFinalized($order)
                    ) {
                        $recorded = $this->recordApprovedPaddlePlanSwitchRefund(
                            $order,
                            $context,
                            $transaction,
                            (array) ($refund['adjustment'] ?? [])
                        );
                    }
                }
                if (is_wp_error($recorded)) {
                    $this->addPaddlePlanSwitchRecoveryNote(
                        $order,
                        __('Paddle approved the full plan-switch refund, but its exact local accounting record could not be completed. Recovery will retry.', 'arraysubs')
                    );
                    $this->schedulePaddlePlanSwitchRecovery(
                        $subscription_id,
                        $order_id,
                        $transaction_id,
                        $attempt + 1
                    );
                }
                return;
            }

            if ('error' === $refund_state) {
                $this->addPaddlePlanSwitchRecoveryNote(
                    $order,
                    __('Paddle refund activity for this plan-switch charge was partial, malformed, ambiguous, or unavailable. Automatic finalization stopped for manual review.', 'arraysubs')
                );
                $this->schedulePaddlePlanSwitchRecovery(
                    $subscription_id,
                    $order_id,
                    $transaction_id,
                    $attempt + 1
                );
                return;
            }

            if ('pending' === $refund_state) {
                // A completed charge is still accounting truth even while its
                // covering provider refund awaits approval. Persist payment only
                // after the refund ID/status marker is durable; the pre-finalize
                // filter independently reads it and refuses to apply the target.
                if (! $order->is_paid()) {
                    try {
                        $this->persistOrderGatewayMeta(
                            $order,
                            [
                                '_paddle_transaction_id'       => $transaction_id,
                                '_last_gateway_transaction_id' => $transaction_id,
                            ]
                        );
                        $order = $this->completeNonSubscriptionOrderAndReload(
                            $order,
                            $transaction_id
                        );
                    } catch (\Throwable $throwable) {
                        $this->schedulePaddlePlanSwitchRecovery(
                            $subscription_id,
                            $order_id,
                            $transaction_id,
                            $attempt + 1
                        );
                        return;
                    }
                }

                $this->addPaddlePlanSwitchRecoveryNote(
                    $order,
                    __('Paddle is reviewing a full refund for this completed plan-switch charge. Recovery will mirror an approval locally and will not apply or roll back a subscription plan from an unapproved refund.', 'arraysubs')
                );
                $this->schedulePaddlePlanSwitchRecovery(
                    $subscription_id,
                    $order_id,
                    $transaction_id,
                    $attempt + 1,
                    10 * MINUTE_IN_SECONDS
                );
                return;
            }

            if ($this->hasPaddlePlanSwitchLocalRefundState($order)) {
                $this->addPaddlePlanSwitchRecoveryNote(
                    $order,
                    __('The Paddle refund is no longer approved after this plan-switch charge entered protected local refund accounting. Automatic subscription changes remain blocked for urgent manual review.', 'arraysubs')
                );
                $this->schedulePaddlePlanSwitchRecovery(
                    $subscription_id,
                    $order_id,
                    $transaction_id,
                    $attempt + 1,
                    DAY_IN_SECONDS
                );
                return;
            }

            if (in_array($refund_state, ['rejected', 'reversed'], true)) {
                $provider_hard_cutoff = min(
                    (int) strtotime((string) ($context['next_billed_at'] ?? '')),
                    (int) strtotime((string) ($context['target_next_billed_at'] ?? ''))
                ) - self::PADDLE_PLAN_SWITCH_PROVIDER_HARD_BUFFER;
                if ($provider_hard_cutoff <= time()) {
                    $this->addPaddlePlanSwitchRecoveryNote(
                        $order,
                        __('Paddle did not approve the full plan-switch refund before the safe recurring-plan update window closed. Automatic alignment remains stopped for urgent manual review.', 'arraysubs')
                    );
                    $this->schedulePaddlePlanSwitchRecovery(
                        $subscription_id,
                        $order_id,
                        $transaction_id,
                        $attempt + 1,
                        DAY_IN_SECONDS
                    );
                    return;
                }
            }

            $terminal_evidence = PlanManager::getAuthenticatedProrationFinalizationEvidence(
                $order
            );
            if (is_array($terminal_evidence)) {
                $finalized = PlanManager::finalizeProrationOrder($order);
                if (is_wp_error($finalized)) {
                    $this->schedulePaddlePlanSwitchRecovery(
                        $subscription_id,
                        $order_id,
                        $transaction_id,
                        $attempt + 1
                    );
                }
                return;
            }

            ActionScheduler::releaseLock(
                ActionScheduler::HOOK_GATEWAY_ORDER_PAYMENT,
                [$order_id]
            );
            $order_locked = false;

            $processed = $this->processCheckoutPayment(
                $order_id,
                0,
                $transaction_id,
                $transaction
            );

            $order_locked = ActionScheduler::acquireLock(
                ActionScheduler::HOOK_GATEWAY_ORDER_PAYMENT,
                [$order_id],
                HOUR_IN_SECONDS
            );
            if (! $order_locked) {
                $this->schedulePaddlePlanSwitchRecovery(
                    $subscription_id,
                    $order_id,
                    $transaction_id,
                    $attempt + 1
                );
                return;
            }

            $order = $this->reloadOrder($order_id);
            if (
                ! empty($processed['success'])
                && $order instanceof \WC_Order
                && PlanManager::isProrationOrderFinalized($order)
            ) {
                return;
            }

            if (! $order instanceof \WC_Order) {
                $this->schedulePaddlePlanSwitchRecovery(
                    $subscription_id,
                    $order_id,
                    $transaction_id,
                    $attempt + 1
                );
                return;
            }

            $context = $this->getPaddlePlanSwitchContext($order, false, true);
            if (empty($context['valid'])) {
                $this->schedulePaddlePlanSwitchRecovery(
                    $subscription_id,
                    $order_id,
                    $transaction_id,
                    $attempt + 1
                );
                return;
            }

            // A provider charge can complete after the source subscription was
            // cancelled, expired, or detached locally. The normal checkout path
            // correctly refuses to finalize that stale switch, but the exact
            // one-time charge must still be recorded before compensation. This
            // boundary relies only on the signed core contract, HMAC provider
            // marker, stored transaction, and authoritative completed object.
            if (! $order->is_paid()) {
                try {
                    $this->persistOrderGatewayMeta(
                        $order,
                        [
                            '_paddle_transaction_id'       => $transaction_id,
                            '_last_gateway_transaction_id' => $transaction_id,
                        ]
                    );
                    $order = $this->completeNonSubscriptionOrderAndReload(
                        $order,
                        $transaction_id
                    );
                } catch (\Throwable $throwable) {
                    $this->log(
                        'error',
                        sprintf(
                            'Could not record recovered Paddle plan-switch charge for order %d.',
                            $order_id
                        )
                    );
                    $this->schedulePaddlePlanSwitchRecovery(
                        $subscription_id,
                        $order_id,
                        $transaction_id,
                        $attempt + 1
                    );
                    return;
                }

                if (PlanManager::isProrationOrderFinalized($order)) {
                    return;
                }

                $context = $this->getPaddlePlanSwitchContext($order, false, true);
                if (empty($context['valid'])) {
                    $this->schedulePaddlePlanSwitchRecovery(
                        $subscription_id,
                        $order_id,
                        $transaction_id,
                        $attempt + 1
                    );
                    return;
                }
            }

            if (! empty($context['remote_aligned'])) {
                $this->addPaddlePlanSwitchRecoveryNote(
                    $order,
                    __('Paddle accepted the target recurring plan, but the local plan switch can no longer be finalized automatically. Urgent manual review is required.', 'arraysubs')
                );
                $this->schedulePaddlePlanSwitchRecovery(
                    $subscription_id,
                    $order_id,
                    $transaction_id,
                    $attempt + 1,
                    DAY_IN_SECONDS
                );
                return;
            }

            $remote_disposition = $this->getPaddlePlanSwitchRemoteDisposition(
                $context
            );
            if ('target' === $remote_disposition) {
                $this->addPaddlePlanSwitchRecoveryNote(
                    $order,
                    __('Paddle accepted the target recurring plan, but the local plan switch has not finalized. Urgent operator review is required while automatic recovery continues.', 'arraysubs')
                );
                $this->schedulePaddlePlanSwitchRecovery(
                    $subscription_id,
                    $order_id,
                    $transaction_id,
                    $attempt + 1,
                    DAY_IN_SECONDS
                );
                return;
            }

            if ('unavailable' === $remote_disposition) {
                $this->schedulePaddlePlanSwitchRecovery(
                    $subscription_id,
                    $order_id,
                    $transaction_id,
                    $attempt + 1
                );
                return;
            }

            if (! in_array($remote_disposition, ['old', 'source_terminal'], true)) {
                $this->addPaddlePlanSwitchRecoveryNote(
                    $order,
                    __('The charged Paddle plan switch no longer matches either authenticated recurring agreement. Manual review is required before refund or finalization.', 'arraysubs')
                );
                return;
            }

            $hard_cutoff = min(
                (int) strtotime((string) ($context['next_billed_at'] ?? '')),
                (int) strtotime((string) ($context['target_next_billed_at'] ?? ''))
            ) - self::PADDLE_PLAN_SWITCH_PROVIDER_HARD_BUFFER;
            if ('old' === $remote_disposition && $hard_cutoff > time()) {
                $this->schedulePaddlePlanSwitchRecovery(
                    $subscription_id,
                    $order_id,
                    $transaction_id,
                    $attempt + 1,
                    min(5 * MINUTE_IN_SECONDS, max(MINUTE_IN_SECONDS, $hard_cutoff - time()))
                );
                return;
            }

            $compensation = $this->compensatePaddlePlanSwitchPayment(
                $order,
                $context,
                $transaction
            );
            if ('approved' !== $compensation) {
                $this->schedulePaddlePlanSwitchRecovery(
                    $subscription_id,
                    $order_id,
                    $transaction_id,
                    $attempt + 1,
                    in_array($compensation, ['rejected', 'reversed'], true)
                        ? DAY_IN_SECONDS
                        : 10 * MINUTE_IN_SECONDS
                );
            }
        } finally {
            if ($order_locked) {
                ActionScheduler::releaseLock(
                    ActionScheduler::HOOK_GATEWAY_ORDER_PAYMENT,
                    [$order_id]
                );
            }

            if ($subscription_locked) {
                ActionScheduler::releaseLock(
                    ActionScheduler::HOOK_SUBSCRIPTION_MUTATION,
                    [$subscription_id]
                );
            }

            $this->releasePaddlePlanSwitchRefundLocks($refund_locks);
        }
    }

    /**
     * Schedule the next recovery pass with bounded fast retries and a durable
     * slower sweep. An unresolved provider object is never silently abandoned.
     *
     * @param int    $subscription_id Local subscription ID.
     * @param int    $order_id        Local order ID.
     * @param string $transaction_id  Paddle transaction ID.
     * @param int    $attempt         Next attempt number.
     * @param int    $delay           Optional explicit delay.
     * @return bool True when the action was scheduled.
     */
    private function schedulePaddlePlanSwitchRecovery(
        int $subscription_id,
        int $order_id,
        string $transaction_id,
        int $attempt,
        int $delay = 0
    ): bool {
        if (! ActionScheduler::isAvailable()) {
            return false;
        }

        $attempt = max(1, min(1000000, $attempt));
        if ($delay <= 0) {
            $delay = $attempt <= 8
                ? min(HOUR_IN_SECONDS, 60 * (2 ** min(6, $attempt - 1)))
                : DAY_IN_SECONDS;
        }

        $args = [$subscription_id, $order_id, $transaction_id, $attempt];
        if (ActionScheduler::isScheduled(
            ActionScheduler::HOOK_EXPIRE_PADDLE_PLAN_SWITCH_CHECKOUT,
            $args,
            ActionScheduler::GROUP_GATEWAY
        )) {
            return true;
        }

        $scheduled = ActionScheduler::scheduleIfNotExists(
            ActionScheduler::HOOK_EXPIRE_PADDLE_PLAN_SWITCH_CHECKOUT,
            time() + max(MINUTE_IN_SECONDS, $delay),
            $args,
            ActionScheduler::GROUP_GATEWAY
        );
        if (
            false !== $scheduled
            || ActionScheduler::isScheduled(
                ActionScheduler::HOOK_EXPIRE_PADDLE_PLAN_SWITCH_CHECKOUT,
                $args,
                ActionScheduler::GROUP_GATEWAY
            )
        ) {
            return true;
        }

        $order = $this->reloadOrder($order_id);
        if ($order instanceof \WC_Order) {
            $this->addPaddlePlanSwitchRecoveryNote(
                $order,
                __('Paddle plan-switch recovery could not be queued. The recurring safety sweep will retry; urgent operator review is required if this note persists.', 'arraysubs')
            );
        }

        return false;
    }

    /**
     * Add one operator-visible recovery note without duplicating the same text.
     *
     * @param \WC_Order $order Order.
     * @param string    $note  Translatable note.
     * @return void
     */
    private function addPaddlePlanSwitchRecoveryNote(\WC_Order $order, string $note): void
    {
        $key = '_paddle_plan_switch_recovery_note_' . hash('sha256', $note);
        if ('yes' === (string) $order->get_meta($key, true)) {
            return;
        }

        $order->add_order_note($note);
        $order->update_meta_data($key, 'yes');
        $order->save();
    }

    /**
     * Classify the authoritative recurring Paddle agreement without mutating it.
     *
     * @param array $context Authenticated plan-switch context.
     * @return string old, source_terminal, target, conflict, or unavailable.
     */
    private function getPaddlePlanSwitchRemoteDisposition(array $context): string
    {
        if (empty($context['valid'])) {
            return 'conflict';
        }

        $contract = is_array($context['contract'] ?? null) ? $context['contract'] : [];
        $old_price_id = (string) ($context['old_price_id'] ?? '');
        $target_price_id = (string) ($context['target_price_id'] ?? '');
        $old_price = $this->getApi()->getPrice($old_price_id);
        $target_price = $this->getApi()->getPrice($target_price_id);
        if (is_wp_error($old_price) || is_wp_error($target_price)) {
            return 'unavailable';
        }

        if (
            ! $this->paddlePlanSwitchRecurringPriceMatchesPlan(
                (array) $old_price,
                $old_price_id,
                (string) ($context['old_product_id'] ?? ''),
                (array) ($contract['old_plan'] ?? []),
                (string) ($context['currency'] ?? '')
            )
            || ! $this->paddlePlanSwitchRecoveryTargetPriceMatchesContract(
                (array) $target_price,
                $target_price_id,
                (string) ($context['target_product_id'] ?? ''),
                $contract
            )
        ) {
            return 'conflict';
        }

        $remote = $this->getApi()->getSubscription(
            (string) ($context['remote_subscription_id'] ?? '')
        );
        if (is_wp_error($remote) || ! is_array($remote)) {
            return 'unavailable';
        }

        $old_matches = $this->paddlePlanSwitchRemoteSubscriptionMatches(
            $remote,
            (string) ($context['remote_subscription_id'] ?? ''),
            (string) ($context['remote_customer_id'] ?? ''),
            (string) ($context['currency'] ?? ''),
            $old_price_id,
            (int) ($contract['old_plan']['quantity'] ?? 0),
            (array) $old_price
        ) && (int) strtotime((string) ($context['next_billed_at'] ?? ''))
            === (int) strtotime((string) ($remote['next_billed_at'] ?? ''));
        $target_matches = $this->paddlePlanSwitchRemoteSubscriptionMatches(
            $remote,
            (string) ($context['remote_subscription_id'] ?? ''),
            (string) ($context['remote_customer_id'] ?? ''),
            (string) ($context['currency'] ?? ''),
            $target_price_id,
            (int) ($context['quantity'] ?? 0),
            (array) $target_price
        ) && (int) strtotime((string) ($context['target_next_billed_at'] ?? ''))
            === (int) strtotime((string) ($remote['next_billed_at'] ?? ''));
        $source_terminal_matches = $this->paddlePlanSwitchRemoteSubscriptionMatches(
            $remote,
            (string) ($context['remote_subscription_id'] ?? ''),
            (string) ($context['remote_customer_id'] ?? ''),
            (string) ($context['currency'] ?? ''),
            $old_price_id,
            (int) ($contract['old_plan']['quantity'] ?? 0),
            (array) $old_price,
            ['canceled']
        );

        if (
            ($old_matches && $target_matches)
            || ($old_matches && $source_terminal_matches)
            || ($target_matches && $source_terminal_matches)
        ) {
            return 'conflict';
        }

        if ($target_matches) {
            return 'target';
        }

        if ($old_matches) {
            return 'old';
        }

        return $source_terminal_matches ? 'source_terminal' : 'conflict';
    }

    /**
     * Whether the authenticated recurring-plan mutation window is still open.
     *
     * A completed one-time charge may be delivered or replayed after either
     * the source or target billing boundary. No caller may PATCH an agreement
     * from source to target once the shared safety buffer has begun. An
     * agreement already verified at the target remains safe to reconcile
     * locally because this guard protects provider mutation, not recovery.
     *
     * @param array $context Authenticated plan-switch context.
     * @return bool
     */
    private function paddlePlanSwitchProviderMutationWindowOpen(array $context): bool
    {
        $source_boundary = strtotime((string) ($context['next_billed_at'] ?? ''));
        $target_boundary = strtotime((string) ($context['target_next_billed_at'] ?? ''));
        if (false === $source_boundary || false === $target_boundary) {
            return false;
        }

        return min($source_boundary, $target_boundary)
            - self::PADDLE_PLAN_SWITCH_PROVIDER_HARD_BUFFER > time();
    }

    /**
     * Verify a stored Paddle transaction against its exact checkout order.
     *
     * @param array     $response        Paddle transaction response.
     * @param \WC_Order $order           Checkout order.
     * @param int       $subscription_id       Subscription ID or zero.
     * @param string    $expected_transaction_id Exact stored transaction ID.
     * @param string[]  $allowed_statuses Exact provider statuses allowed.
     * @return bool
     */
    private function paddleCheckoutObjectMatches(
        array $response,
        \WC_Order $order,
        int $subscription_id,
        string $expected_transaction_id,
        array $allowed_statuses = ['draft', 'ready'],
        ?array $plan_switch_context = null
    ): bool {
        $transaction = is_array($response['data'] ?? null) ? $response['data'] : $response;
        $custom      = is_array($transaction['custom_data'] ?? null) ? $transaction['custom_data'] : [];
        $remote_id   = (string) ($transaction['id'] ?? '');
        $status      = sanitize_key((string) ($transaction['status'] ?? ''));

        return '' !== $remote_id
            && hash_equals($expected_transaction_id, $remote_id)
            && in_array($status, $allowed_statuses, true)
            && (int) ($custom['order_id'] ?? 0) === $order->get_id()
            && (int) ($custom['subscription_id'] ?? 0) === $subscription_id
            && arraysubs_is_this_site_url((string) ($custom['site_url'] ?? ''))
            && hash_equals(
                $this->getCheckoutCreationKey($order->get_id(), $subscription_id),
                (string) ($custom['checkout_key'] ?? '')
            )
            && $this->paddlePlanSwitchCheckoutObjectMatches(
                $transaction,
                $order,
                $subscription_id,
                $plan_switch_context
            );
    }

    /**
     * Validate plan-switch-only checkout fields without changing normal checkout.
     *
     * @param array     $transaction    Paddle transaction.
     * @param \WC_Order $order          Local order.
     * @param int       $subscription_id Generic checkout subscription ID.
     * @return bool
     */
    private function paddlePlanSwitchCheckoutObjectMatches(
        array $transaction,
        \WC_Order $order,
        int $subscription_id,
        ?array $context = null
    ): bool {
        if (! $this->isPaddlePlanSwitchOrder($order)) {
            return true;
        }

        $context = is_array($context)
            ? $context
            : $this->getPaddlePlanSwitchContext($order, false);
        $custom = is_array($transaction['custom_data'] ?? null)
            ? $transaction['custom_data']
            : [];
        if (empty($context['valid'])) {
            return false;
        }

        $related_subscription_id = (int) $context['subscription_id'];
        $contract_hash = (string) $context['contract_hash'];

        return 0 === $subscription_id
            && empty($transaction['subscription_id'])
            && 'api' === sanitize_key((string) ($transaction['origin'] ?? ''))
            && 'automatic' === sanitize_key((string) ($transaction['collection_mode'] ?? ''))
            && hash_equals(
                (string) $context['remote_customer_id'],
                (string) ($transaction['customer_id'] ?? '')
            )
            && 'plan_switch' === (string) ($custom['order_type'] ?? '')
            && $related_subscription_id === (int) ($custom['related_subscription_id'] ?? 0)
            && empty($custom['subscription_id'])
            && hash_equals($contract_hash, (string) ($custom['switch_contract_hash'] ?? ''))
            && hash_equals(
                $this->getPaddlePlanSwitchKey(
                    $order->get_id(),
                    $related_subscription_id,
                    $contract_hash
                ),
                (string) ($custom['plan_switch_key'] ?? '')
            );
    }

    /**
     * Compare the immutable identity fields shared by webhook and API copies.
     *
     * A signed webhook proves origin, while the independently fetched object
     * proves current provider state. Both must describe the same transaction
     * before a payment or failure may be applied locally.
     *
     * @param array     $webhook_transaction Signed webhook transaction.
     * @param array     $provider_transaction Independently fetched transaction.
     * @param \WC_Order $order                Exact signed plan-switch order.
     * @return bool True when immutable identity and accounting fields agree.
     */
    private function paddlePlanSwitchTransactionCopiesMatch(
        array $webhook_transaction,
        array $provider_transaction,
        \WC_Order $order
    ): bool {
        $webhook_transaction = is_array($webhook_transaction['data'] ?? null)
            ? $webhook_transaction['data']
            : $webhook_transaction;
        $provider_transaction = is_array($provider_transaction['data'] ?? null)
            ? $provider_transaction['data']
            : $provider_transaction;
        $webhook_custom = is_array($webhook_transaction['custom_data'] ?? null)
            ? $webhook_transaction['custom_data']
            : [];
        $provider_custom = is_array($provider_transaction['custom_data'] ?? null)
            ? $provider_transaction['custom_data']
            : [];
        $currency = strtoupper((string) $order->get_currency());
        $expected_gross = $this->formatAmountForPaddle(
            (string) $order->get_total(),
            $currency
        );
        $completed = 'completed' === sanitize_key(
            (string) ($webhook_transaction['status'] ?? '')
        );
        $webhook_settlement = $this->getPaddlePlanSwitchSettlement(
            $webhook_transaction,
            $expected_gross,
            $completed
        );
        $provider_settlement = $this->getPaddlePlanSwitchSettlement(
            $provider_transaction,
            $expected_gross,
            $completed
        );

        return '' !== (string) ($webhook_transaction['id'] ?? '')
            && hash_equals(
                (string) ($webhook_transaction['id'] ?? ''),
                (string) ($provider_transaction['id'] ?? '')
            )
            && hash_equals(
                (string) ($webhook_transaction['status'] ?? ''),
                (string) ($provider_transaction['status'] ?? '')
            )
            && hash_equals(
                (string) ($webhook_transaction['customer_id'] ?? ''),
                (string) ($provider_transaction['customer_id'] ?? '')
            )
            && hash_equals(
                (string) ($webhook_transaction['subscription_id'] ?? ''),
                (string) ($provider_transaction['subscription_id'] ?? '')
            )
            && hash_equals(
                (string) ($webhook_transaction['currency_code'] ?? ''),
                (string) ($provider_transaction['currency_code'] ?? '')
            )
            && hash_equals(
                (string) ($webhook_transaction['origin'] ?? ''),
                (string) ($provider_transaction['origin'] ?? '')
            )
            && hash_equals(
                (string) ($webhook_transaction['collection_mode'] ?? ''),
                (string) ($provider_transaction['collection_mode'] ?? '')
            )
            && ! empty($webhook_settlement['valid'])
            && $webhook_settlement === $provider_settlement
            && hash_equals(
                $this->getPaddleItemsHash(
                    is_array($webhook_transaction['items'] ?? null)
                        ? $webhook_transaction['items']
                        : []
                ),
                $this->getPaddleItemsHash(
                    is_array($provider_transaction['items'] ?? null)
                        ? $provider_transaction['items']
                        : []
                )
            )
            && $this->canonicalizePaddleJsonValue($webhook_custom)
                === $this->canonicalizePaddleJsonValue($provider_custom);
    }

    /**
     * Validate Paddle's gross, tax, customer-credit, and cash settlement.
     *
     * The signed WooCommerce total is the tax-inclusive gross entitlement
     * value and must match Paddle's `total`. Customer credit reduces only
     * `grand_total`; it must never reduce the value used to authorize the plan
     * switch. Completed cash collection is independently proven from captured
     * payment attempts, while a fully credit-backed transaction may have none.
     *
     * @param array  $transaction   Paddle transaction object or envelope.
     * @param string $expected_gross Exact signed order total in minor units.
     * @param bool   $completed     Whether completed-payment proof is required.
     * @return array{valid:bool,gross_total?:int,customer_credit?:int,cash_total?:int,tax?:int,grand_total_tax?:int,captured_total?:int,captured_count?:int}
     */
    private function getPaddlePlanSwitchSettlement(
        array $transaction,
        string $expected_gross,
        bool $completed
    ): array {
        $invalid = ['valid' => false];
        $transaction = is_array($transaction['data'] ?? null)
            ? $transaction['data']
            : $transaction;
        $status = sanitize_key((string) ($transaction['status'] ?? ''));
        $totals = is_array($transaction['details']['totals'] ?? null)
            ? $transaction['details']['totals']
            : [];
        $expected_gross_amount = $this->getStrictPaddleMinorAmount($expected_gross);

        if (
            null === $expected_gross_amount
            || $expected_gross_amount <= 0
            || ($completed && 'completed' !== $status)
            || (
                ! $completed
                && ! in_array($status, ['draft', 'ready', 'canceled'], true)
            )
        ) {
            return $invalid;
        }

        $amounts = [];
        foreach (
            [
                'subtotal',
                'tax',
                'discount',
                'total',
                'credit',
                'credit_to_balance',
                'balance',
                'grand_total',
                'grand_total_tax',
            ] as $field
        ) {
            $amount = $this->getStrictPaddleMinorAmount($totals[$field] ?? null);
            if (null === $amount) {
                return $invalid;
            }
            $amounts[$field] = $amount;
        }

        if (
            $amounts['total'] !== $expected_gross_amount
            || 0 !== $amounts['discount']
            || 0 !== $amounts['credit_to_balance']
            || $amounts['subtotal'] > PHP_INT_MAX - $amounts['tax']
            || $amounts['subtotal'] + $amounts['tax'] !== $amounts['total']
            || $amounts['credit'] > $amounts['total']
            || $amounts['total'] - $amounts['credit'] !== $amounts['grand_total']
            || $amounts['grand_total_tax'] > $amounts['tax']
            || $amounts['grand_total_tax'] > $amounts['grand_total']
            || ($completed && 0 !== $amounts['balance'])
            || (
                ! $completed
                && 'canceled' !== $status
                && $amounts['grand_total'] !== $amounts['balance']
            )
            || (
                ! $completed
                && 'canceled' === $status
                && 0 !== $amounts['balance']
            )
            || ! array_key_exists('payments', $transaction)
            || ! is_array($transaction['payments'])
        ) {
            return $invalid;
        }

        $captured_total = 0;
        $captured_count = 0;
        $attempt_ids = [];
        $allowed_payment_statuses = [
            'authorized',
            'authorized_flagged',
            'canceled',
            'captured',
            'error',
            'action_required',
            'pending_no_action_required',
            'created',
            'unknown',
            'dropped',
        ];
        foreach ($transaction['payments'] as $payment) {
            if (! is_array($payment)) {
                return $invalid;
            }

            $attempt_id = trim((string) ($payment['payment_attempt_id'] ?? ''));
            $payment_status = sanitize_key((string) ($payment['status'] ?? ''));
            $payment_amount = $this->getStrictPaddleMinorAmount(
                $payment['amount'] ?? null
            );
            if (
                1 !== preg_match(
                    '/^[a-f0-9]{8}-[a-f0-9]{4}-[1-5][a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/Di',
                    $attempt_id
                )
                || isset($attempt_ids[strtolower($attempt_id)])
                || ! in_array($payment_status, $allowed_payment_statuses, true)
                || null === $payment_amount
            ) {
                return $invalid;
            }
            $attempt_ids[strtolower($attempt_id)] = true;

            if ('captured' !== $payment_status) {
                continue;
            }
            if (
                ! $completed
                || $payment_amount <= 0
                || $captured_total > PHP_INT_MAX - $payment_amount
            ) {
                return $invalid;
            }
            $captured_total += $payment_amount;
            ++$captured_count;
        }

        if ($completed && $captured_total !== $amounts['grand_total']) {
            return $invalid;
        }

        return [
            'valid'           => true,
            'gross_total'     => $amounts['total'],
            'customer_credit' => $amounts['credit'],
            'cash_total'      => $amounts['grand_total'],
            'tax'             => $amounts['tax'],
            'grand_total_tax' => $amounts['grand_total_tax'],
            'captured_total'  => $captured_total,
            'captured_count'  => $captured_count,
        ];
    }

    /**
     * Parse one canonical nonnegative Paddle minor-unit amount.
     *
     * @param mixed $value Candidate API amount.
     * @return int|null Exact amount or null for malformed/overflow input.
     */
    private function getStrictPaddleMinorAmount($value): ?int
    {
        if (
            ! is_string($value)
            || 1 !== preg_match('/^(?:0|[1-9][0-9]*)$/D', $value)
        ) {
            return null;
        }

        $amount = filter_var(
            $value,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 0]]
        );

        return false === $amount ? null : (int) $amount;
    }

    /**
     * Whether one completed settlement can be fully compensated by Paddle's
     * `type=full` refund without leaving consumed customer credit unrestored.
     *
     * @param array $settlement Validated plan-switch settlement.
     * @return bool True only when the entire gross value was paid in cash.
     */
    private function paddlePlanSwitchSettlementIsFullyCompensable(
        array $settlement
    ): bool {
        return ! empty($settlement['valid'])
            && (int) ($settlement['gross_total'] ?? 0) > 0
            && 0 === (int) ($settlement['customer_credit'] ?? -1)
            && (int) ($settlement['cash_total'] ?? -1)
                === (int) ($settlement['gross_total'] ?? 0)
            && (int) ($settlement['captured_total'] ?? -1)
                === (int) ($settlement['cash_total'] ?? 0);
    }

    /**
     * Canonicalize a JSON-like value without changing list order.
     *
     * Paddle may serialize object keys in a different order between a webhook
     * and a later API read. JSON object order has no semantic meaning, while
     * JSON array order does, so only associative-array keys are sorted.
     *
     * @param mixed $value JSON-decoded value.
     * @return mixed Canonicalized value.
     */
    private function canonicalizePaddleJsonValue($value)
    {
        if (! is_array($value)) {
            return $value;
        }

        $is_list = array_keys($value) === range(0, count($value) - 1);
        if (! $is_list) {
            ksort($value, SORT_STRING);
        }

        foreach ($value as $key => $item) {
            $value[$key] = $this->canonicalizePaddleJsonValue($item);
        }

        return $value;
    }
}
