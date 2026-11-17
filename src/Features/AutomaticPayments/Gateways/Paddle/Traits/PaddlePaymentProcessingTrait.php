<?php

/**
 * Paddle Payment Processing Trait
 *
 * Split from PaddleGateway.php — verbatim method moves only, no logic changes.
 *
 * @package ArraySubs\Features\AutomaticPayments\Gateways\Paddle\Traits
 */

namespace ArraySubs\Features\AutomaticPayments\Gateways\Paddle\Traits;

defined('ABSPATH') || exit;

use ArraySubs\Features\AutomaticPayments\Services\PaymentMetaNormalizer;
use ArraySubs\Features\AutomaticPayments\Services\ProviderPaymentCompletion;
use ArraySubs\Features\SubscriptionBox\Services\BoxConfig;
use ArraySubsPro\Features\SubscriptionBundle\Services\BundleConfig;
use ArraySubs\Features\PlanSwitching\Services\PlanManager;
use ArraySubs\Features\RecurringBilling\Services\OrderCreation;
use ArraySubs\Supports\ActionScheduler;

trait PaddlePaymentProcessingTrait
{
    /**
     * Complete an exact Paddle checkout transaction under entity locks.
     *
     * @param int    $order_id        Local order ID.
     * @param int    $subscription_id Local subscription ID, or zero for one-time checkout.
     * @param string $transaction_id  Paddle transaction ID.
     * @param array  $payload         Paddle transaction payload.
     * @return array{success: bool, message: string}
     */
    private function processCheckoutPayment(
        int $order_id,
        int $subscription_id,
        string $transaction_id,
        array $payload
    ): array {
        $refund_locks = [];
        $subscription_locked = false;
        $order_locked        = false;
        $locked_subscription_id = $subscription_id;
        $is_candidate_plan_switch = false;
        $candidate_contract = [];

        // Plan-switch transactions are intentionally one-time, so entity
        // resolution returns subscription_id=0. Resolve the authenticated
        // linked subscription before taking locks to preserve the global lock
        // order: order refund, subscription mutation, then order payment.
        if (0 === $locked_subscription_id) {
            $candidate_order = $this->reloadOrder($order_id);
            if (
                $candidate_order instanceof \WC_Order
                && $this->isPaddlePlanSwitchOrder($candidate_order)
            ) {
                $is_candidate_plan_switch = true;
                $candidate_context = $this->getPaddlePlanSwitchContext(
                    $candidate_order,
                    false
                );
                if (empty($candidate_context['valid'])) {
                    return ['success' => false, 'message' => 'Paddle plan-switch context is invalid.'];
                }
                $locked_subscription_id = (int) ($candidate_context['subscription_id'] ?? 0);
                $candidate_contract = (array) ($candidate_context['contract'] ?? []);
            }
        }

        try {
            if ($is_candidate_plan_switch) {
                $refund_locks = $this->acquirePaddlePlanSwitchRefundLocks(
                    $this->getPaddlePlanSwitchRefundLockIds(
                        $candidate_order,
                        $candidate_contract
                    )
                );
            }

            if ($locked_subscription_id > 0) {
                $this->acquireSubscriptionMutationLock($locked_subscription_id);
                $subscription_locked = true;
            }

            $this->acquireOrderPaymentLock($order_id);
            $order_locked = true;

            $order = $this->reloadOrder($order_id);
            if (! $order instanceof \WC_Order) {
                return ['success' => false, 'message' => 'Paddle checkout order was not found.'];
            }

            $is_plan_switch = 0 === $subscription_id
                && $this->isPaddlePlanSwitchOrder($order);
            $plan_switch_context = [];
            if ($is_plan_switch) {
                $plan_switch_context = $this->getPaddlePlanSwitchContext($order, false);
                if (
                    empty($plan_switch_context['valid'])
                    || (int) ($plan_switch_context['subscription_id'] ?? 0) !== $locked_subscription_id
                ) {
                    return ['success' => false, 'message' => 'Paddle plan-switch lock context changed.'];
                }

                $provider_transaction = $this->getApi()->getTransaction($transaction_id);
                if (
                    ! $this->paddlePlanSwitchCompletedEvidenceMatches(
                        $order,
                        $payload,
                        $plan_switch_context,
                        $transaction_id
                    )
                    || is_wp_error($provider_transaction)
                    || ! is_array($provider_transaction)
                    || ! $this->paddlePlanSwitchCompletedEvidenceMatches(
                        $order,
                        $provider_transaction,
                        $plan_switch_context,
                        $transaction_id
                    )
                    || ! $this->paddlePlanSwitchTransactionCopiesMatch(
                        $payload,
                        $provider_transaction,
                        $order
                    )
                ) {
                    return ['success' => false, 'message' => 'Paddle plan-switch payment evidence is invalid.'];
                }
            }

            $transaction_orders = $this->findOrdersByPaddleTransaction($transaction_id);
            if (count($transaction_orders) > 1) {
                return ['success' => false, 'message' => 'Ambiguous Paddle checkout transaction is linked locally.'];
            }

            if ($subscription_id > 0) {
                $initial_evidence = $this->validateInitialPaddlePaymentEvidence(
                    $subscription_id,
                    $order,
                    $payload,
                    true
                );
                if (empty($initial_evidence['valid'])) {
                    return ['success' => false, 'message' => 'Paddle initial payment evidence is invalid.'];
                }

                $lifecycle = $this->guardInitialPaddleMutation($subscription_id);
                if (empty($lifecycle['allowed'])) {
                    return [
                        'success' => ! empty($lifecycle['success']),
                        'message' => (string) $lifecycle['message'],
                    ];
                }
            }

            $is_refunded_plan_switch_charge = $is_plan_switch
                && $order->has_status('refunded')
                && $order->get_date_paid() instanceof \WC_DateTime;
            if ($order->is_paid() || $is_refunded_plan_switch_charge) {
                $paid_transaction_id = (string) $order->get_transaction_id();

                if ($subscription_id > 0) {
                    $completion = $this->completeProviderPaddlePayment(
                        $subscription_id,
                        $order,
                        $payload,
                        'initial'
                    );

                    return ! empty($completion['success'])
                        ? ['success' => true, 'message' => 'Paddle checkout payment was already processed.']
                        : ['success' => false, 'message' => 'Paid Paddle checkout failed provider evidence validation.'];
                }

                if (
                    ! $this->orderMatchesPaddleTransaction($order, $transaction_id)
                    || '' === $paid_transaction_id
                    || ! hash_equals($transaction_id, $paid_transaction_id)
                ) {
                    return ['success' => false, 'message' => 'Paid order has a different Paddle transaction.'];
                }

                if ($is_plan_switch) {
                    $refund = $this->reconcilePaddlePlanSwitchRefunds(
                        $order,
                        $plan_switch_context,
                        $provider_transaction
                    );
                    $refund_state = (string) ($refund['state'] ?? 'error');
                    if ('approved' === $refund_state) {
                        $recorded = $this->recordApprovedPaddlePlanSwitchRefund(
                            $order,
                            $plan_switch_context,
                            $provider_transaction,
                            (array) ($refund['adjustment'] ?? [])
                        );
                        if (is_wp_error($recorded)) {
                            $this->schedulePaddlePlanSwitchRecovery(
                                $locked_subscription_id,
                                $order_id,
                                $transaction_id,
                                1
                            );
                            return ['success' => false, 'message' => 'Approved Paddle plan-switch refund is awaiting local reconciliation.'];
                        }

                        return ['success' => true, 'message' => 'Approved Paddle plan-switch refund was reconciled locally.'];
                    }

                    if (in_array($refund_state, ['pending', 'error'], true)) {
                        $this->addPaddlePlanSwitchRecoveryNote(
                            $order,
                            'pending' === $refund_state
                                ? __('Paddle is reviewing a full refund for this paid plan-switch charge. The target plan remains unapplied while recovery continues.', 'arraysubs')
                                : __('Paddle refund activity for this paid plan-switch charge could not be authenticated. Automatic finalization stopped for manual review.', 'arraysubs')
                        );
                        $this->schedulePaddlePlanSwitchRecovery(
                            $locked_subscription_id,
                            $order_id,
                            $transaction_id,
                            1,
                            'pending' === $refund_state
                                ? 10 * MINUTE_IN_SECONDS
                                : MINUTE_IN_SECONDS
                        );
                        return ['success' => false, 'message' => 'Paid Paddle plan switch is awaiting refund reconciliation.'];
                    }

                    if ($this->hasPaddlePlanSwitchLocalRefundState($order)) {
                        $this->addPaddlePlanSwitchRecoveryNote(
                            $order,
                            __('The provider refund state changed after this plan-switch charge entered local refund accounting. Automatic finalization remains blocked for urgent review.', 'arraysubs')
                        );
                        $this->schedulePaddlePlanSwitchRecovery(
                            $locked_subscription_id,
                            $order_id,
                            $transaction_id,
                            1,
                            DAY_IN_SECONDS
                        );
                        return ['success' => false, 'message' => 'Paid Paddle plan switch has protected refund state.'];
                    }

                    // A refunded order is not payable in WooCommerce even
                    // though it retains an authenticated completed charge. Only
                    // an approved exact provider adjustment plus the protected
                    // local mirror above may acknowledge that terminal state.
                    if ($is_refunded_plan_switch_charge) {
                        $this->addPaddlePlanSwitchRecoveryNote(
                            $order,
                            __('This Paddle plan-switch order is refunded without an approved exact provider adjustment. Automatic finalization stopped for manual review.', 'arraysubs')
                        );
                        return ['success' => false, 'message' => 'Refunded Paddle plan-switch order requires manual review.'];
                    }

                    $alignment = $this->alignPaddlePlanSwitchRemoteSubscription(
                        $order,
                        $plan_switch_context
                    );
                    if (is_wp_error($alignment)) {
                        return ['success' => false, 'message' => 'Paid Paddle plan switch is awaiting provider alignment.'];
                    }

                    $finalized = PlanManager::finalizeProrationOrder($order);
                    $order = $this->reloadOrder($order_id);
                    if (
                        is_wp_error($finalized)
                        || ! $order instanceof \WC_Order
                        || ! PlanManager::isProrationOrderFinalized($order)
                    ) {
                        return ['success' => false, 'message' => 'Paid Paddle plan switch is awaiting safe finalization.'];
                    }

                    return ['success' => true, 'message' => 'Paddle plan-switch payment was already processed.'];
                }

                return ['success' => true, 'message' => 'Paddle checkout payment was already processed.'];
            }

            if (
                ! $order->has_status(['pending', 'on-hold', 'failed'])
                || ! $this->orderMatchesPaddleTransaction($order, $transaction_id)
            ) {
                return ['success' => false, 'message' => 'Paddle transaction does not match a payable local order.'];
            }

            if (1 === count($transaction_orders)) {
                $transaction_order = reset($transaction_orders);
                if ($transaction_order->get_id() !== $order_id) {
                    return ['success' => false, 'message' => 'Paddle transaction belongs to another local order.'];
                }
            }

            if ($subscription_id > 0) {
                $subscription = arraysubs_get_subscription($subscription_id);
                if (
                    ! $subscription instanceof \WP_Post
                    || 'arraysubs_data' !== $subscription->post_type
                    || ! $this->orderContainsSubscription($order, $subscription_id)
                ) {
                    return ['success' => false, 'message' => 'Paddle subscription does not belong to local order.'];
                }

                $paddle_sub_id        = sanitize_text_field((string) ($payload['subscription_id'] ?? ''));
                $stored_paddle_sub_id = (string) get_post_meta(
                    $subscription_id,
                    self::META_PADDLE_SUBSCRIPTION_ID,
                    true
                );

                if (
                    '' !== $stored_paddle_sub_id
                    && (
                        '' === $paddle_sub_id
                        || ! hash_equals($stored_paddle_sub_id, $paddle_sub_id)
                    )
                ) {
                    return ['success' => false, 'message' => 'Paddle subscription ID conflicts with local subscription.'];
                }

                if ('' !== $paddle_sub_id) {
                    if (! $this->persistCanonicalGatewayMeta(
                        $subscription_id,
                        [self::META_PADDLE_SUBSCRIPTION_ID => $paddle_sub_id]
                    )) {
                        throw new \RuntimeException('Unable to persist the Paddle subscription binding.');
                    }
                }

                // Store payout/earnings for MoR reconciliation.
                $payout = $payload['details']['payout_totals']['total'] ?? null;
                if (null !== $payout) {
                    $currency_code = $payload['details']['payout_totals']['currency_code'] ?? '';
                    update_post_meta(
                        $subscription_id,
                        self::META_PADDLE_PAYOUT_AMOUNT,
                        sanitize_text_field($payout . ' ' . $currency_code)
                    );
                }

                $capture = $this->capturePaymentContext($order, $subscription_id);
                if (empty($capture['success'])) {
                    throw new \RuntimeException('Unable to persist the Paddle payment context.');
                }
            }

            $this->persistOrderGatewayMeta($order, [
                '_paddle_transaction_id'       => $transaction_id,
                '_last_gateway_transaction_id' => $transaction_id,
            ]);
            if ($subscription_id > 0) {
                $completion = $this->completeProviderPaddlePayment(
                    $subscription_id,
                    $order,
                    $payload,
                    'initial'
                );
                if (empty($completion['success'])) {
                    throw new \RuntimeException('Paddle initial payment failed provider evidence validation.');
                }
                $order = $this->reloadOrder($order_id);
            } else {
                $order = $this->completeNonSubscriptionOrderAndReload($order, $transaction_id);
            }

            if (! $order instanceof \WC_Order) {
                throw new \RuntimeException('Paddle checkout order could not be reloaded after completion.');
            }

            if ($is_plan_switch) {
                $refund = $this->reconcilePaddlePlanSwitchRefunds(
                    $order,
                    $plan_switch_context,
                    $provider_transaction
                );
                $refund_state = (string) ($refund['state'] ?? 'error');
                if ('approved' === $refund_state) {
                    $recorded = $this->recordApprovedPaddlePlanSwitchRefund(
                        $order,
                        $plan_switch_context,
                        $provider_transaction,
                        (array) ($refund['adjustment'] ?? [])
                    );
                    if (is_wp_error($recorded)) {
                        $this->schedulePaddlePlanSwitchRecovery(
                            $locked_subscription_id,
                            $order_id,
                            $transaction_id,
                            1
                        );
                        return ['success' => false, 'message' => 'Approved Paddle plan-switch refund is awaiting local reconciliation.'];
                    }

                    return ['success' => true, 'message' => 'Approved Paddle plan-switch refund was reconciled locally.'];
                }

                if (in_array($refund_state, ['pending', 'error'], true)) {
                    $this->addPaddlePlanSwitchRecoveryNote(
                        $order,
                        'pending' === $refund_state
                            ? __('Paddle is reviewing a full refund for this plan-switch charge. Automatic recovery will reconcile the final provider decision.', 'arraysubs')
                            : __('Paddle refund activity for this plan-switch charge could not be authenticated. Automatic recurring-plan alignment was stopped.', 'arraysubs')
                    );
                    $this->schedulePaddlePlanSwitchRecovery(
                        $locked_subscription_id,
                        $order_id,
                        $transaction_id,
                        1,
                        'pending' === $refund_state
                            ? 10 * MINUTE_IN_SECONDS
                            : MINUTE_IN_SECONDS
                    );
                    return ['success' => false, 'message' => 'Paddle plan switch is awaiting refund reconciliation.'];
                }

                if ($this->hasPaddlePlanSwitchLocalRefundState($order)) {
                    $this->addPaddlePlanSwitchRecoveryNote(
                        $order,
                        __('This plan-switch charge already entered protected local refund accounting. Automatic recurring-plan alignment remains blocked.', 'arraysubs')
                    );
                    return ['success' => false, 'message' => 'Paddle plan switch has protected refund state.'];
                }
            }

            // Record the authoritatively completed one-time charge before the
            // second, independent provider mutation. If Paddle later refuses
            // or times out while changing the recurring agreement, the paid
            // order is durable evidence for the exactly-once compensation
            // path rather than an invisible charged-but-unpaid local order.
            if ($is_plan_switch) {
                $alignment = $this->alignPaddlePlanSwitchRemoteSubscription(
                    $order,
                    $plan_switch_context
                );
                if (is_wp_error($alignment)) {
                    return ['success' => false, 'message' => 'Paid Paddle plan switch is awaiting provider alignment.'];
                }
                $order = $this->reloadOrder($order_id);
                if (! $order instanceof \WC_Order) {
                    throw new \RuntimeException('Paddle plan-switch order could not be reloaded after alignment.');
                }
            }

            if ($subscription_id > 0) {
                $this->addSubscriptionPrivateNote(
                    $subscription_id,
                    sprintf(
                        /* translators: 1: transaction ID, 2: order ID */
                        __('Paddle payment succeeded. Transaction: %1$s, Order: #%2$d', 'arraysubs'),
                        $transaction_id,
                        $order_id
                    )
                );

                $this->emitWebhookAction('arraysubs_gateway_payment_succeeded', [
                    $subscription_id,
                    $order_id,
                    $this->id,
                    $payload,
                ]);
            } elseif ($is_plan_switch) {
                $finalized = PlanManager::finalizeProrationOrder($order);
                $order = $this->reloadOrder($order_id);
                if (
                    is_wp_error($finalized)
                    || ! $order instanceof \WC_Order
                    || ! PlanManager::isProrationOrderFinalized($order)
                ) {
                    return ['success' => false, 'message' => 'Paddle plan switch is awaiting safe finalization.'];
                }
            }

            return [
                'success' => true,
                'message' => $subscription_id > 0
                    ? 'Initial payment completed.'
                    : ($is_plan_switch
                        ? 'Paddle plan-switch payment processed.'
                        : 'Non-subscription payment processed.'),
            ];
        } finally {
            if ($order_locked) {
                ActionScheduler::releaseLock(ActionScheduler::HOOK_GATEWAY_ORDER_PAYMENT, [$order_id]);
            }

            if ($subscription_locked) {
                ActionScheduler::releaseLock(
                    ActionScheduler::HOOK_SUBSCRIPTION_MUTATION,
                    [$locked_subscription_id]
                );
            }

            $this->releasePaddlePlanSwitchRefundLocks($refund_locks);
        }
    }

    /**
     * Process a provider-confirmed recurring payment under one subscription lock.
     *
     * @param int    $subscription_id Local subscription ID.
     * @param string $transaction_id  Paddle transaction ID.
     * @param array  $payload         Paddle transaction payload.
     * @param int    $occurred_at     Paddle event timestamp.
     * @return array{success: bool, message: string}
     */
    private function processRecurringPaymentSuccess(
        int $subscription_id,
        string $transaction_id,
        array $payload,
        int $occurred_at
    ): array {
        $this->acquireSubscriptionMutationLock($subscription_id);

        try {
            // Keep the invoice mutex through selection and payment. Otherwise
            // core can create order B after an exact half-persisted order A is
            // selected, and A's payment fan-out would delete B's pointer.
            $this->acquireRenewalInvoiceCreationLock($subscription_id);

            try {
                $transaction_orders = $this->findOrdersByPaddleTransaction($transaction_id);

                if (count($transaction_orders) > 1) {
                    return ['success' => false, 'message' => 'Ambiguous Paddle transaction is linked locally.'];
                }

                $renewal_order_id = PaymentMetaNormalizer::findOrderForSubscription($subscription_id, 'renewal');
                $pointer_order    = $renewal_order_id > 0
                    ? $this->reloadOrder($renewal_order_id)
                    : null;

                if (1 === count($transaction_orders)) {
                    $transaction_order = reset($transaction_orders);
                    $transaction_order = $this->reloadOrder($transaction_order->get_id());

                    if ($transaction_order instanceof \WC_Order && $transaction_order->is_paid()) {
                        $completion = $this->completeProviderPaddlePayment(
                            $subscription_id,
                            $transaction_order,
                            $payload,
                            'renewal'
                        );
                        if (empty($completion['success'])) {
                            throw new \RuntimeException('Paid Paddle renewal failed provider evidence validation.');
                        }
                        $this->finalizePaidRecurringOrder(
                            $subscription_id,
                            $transaction_order->get_id(),
                            $transaction_id,
                            $payload,
                            $occurred_at
                        );

                        return ['success' => true, 'message' => 'Paddle transaction was already processed.'];
                    }

                    if (! $this->isValidPendingPaddleRenewalOrder($transaction_order, $subscription_id)) {
                        return ['success' => true, 'message' => 'Paddle transaction is linked to another local order.'];
                    }

                    if (
                        $pointer_order instanceof \WC_Order
                        && $pointer_order->get_id() !== $transaction_order->get_id()
                        && $this->isValidPendingPaddleRenewalOrder($pointer_order, $subscription_id)
                    ) {
                        throw new \RuntimeException(
                            'Paddle transaction order conflicts with the canonical pending renewal order.'
                        );
                    }

                    // Missing and invalid/foreign pointers are safe to repair
                    // while the invoice mutex excludes a new canonical order.
                    if ($renewal_order_id !== $transaction_order->get_id()) {
                        update_post_meta(
                            $subscription_id,
                            '_pending_renewal_order_id',
                            $transaction_order->get_id()
                        );
                    }

                    $renewal_order = $transaction_order;
                } else {
                    $renewal_order = $this->isValidPendingPaddleRenewalOrder($pointer_order, $subscription_id)
                        ? $pointer_order
                        : $this->createRetroactiveRenewalOrder($subscription_id);
                }

                if (! $this->isValidPendingPaddleRenewalOrder($renewal_order, $subscription_id)) {
                    throw new \RuntimeException('Unable to create a valid Paddle renewal order.');
                }

                $order_lock_id = $renewal_order->get_id();
                $this->acquireOrderPaymentLock($order_lock_id);

                try {
                    $renewal_order = $this->reloadOrder($order_lock_id);

                    if ($renewal_order instanceof \WC_Order && $renewal_order->is_paid()) {
                        $completion = $this->completeProviderPaddlePayment(
                            $subscription_id,
                            $renewal_order,
                            $payload,
                            'renewal'
                        );
                        if (empty($completion['success'])) {
                            throw new \RuntimeException('Paid Paddle renewal failed provider evidence validation.');
                        }
                        $this->finalizeRecurringPayment(
                            $subscription_id,
                            $renewal_order,
                            $transaction_id,
                            $payload,
                            $occurred_at
                        );

                        return ['success' => true, 'message' => 'Paddle transaction was already processed.'];
                    }

                    if (! $this->isValidPendingPaddleRenewalOrder($renewal_order, $subscription_id)) {
                        throw new \RuntimeException('Paddle renewal order changed before payment completion.');
                    }

                    $current_pointer_id = PaymentMetaNormalizer::findOrderForSubscription(
                        $subscription_id,
                        'renewal'
                    );
                    if ($current_pointer_id !== $renewal_order->get_id()) {
                        throw new \RuntimeException('Paddle renewal order lost its canonical pointer.');
                    }

                    $this->persistOrderGatewayMeta($renewal_order, [
                        '_paddle_transaction_id'       => $transaction_id,
                        '_last_gateway_transaction_id' => $transaction_id,
                    ]);
                    $completion = $this->completeProviderPaddlePayment(
                        $subscription_id,
                        $renewal_order,
                        $payload,
                        'renewal'
                    );
                    if (empty($completion['success'])) {
                        throw new \RuntimeException('Paddle renewal payment failed provider evidence validation.');
                    }
                    $renewal_order = $this->reloadOrder($renewal_order->get_id());
                    if (! $renewal_order instanceof \WC_Order) {
                        throw new \RuntimeException('Paddle renewal order could not be reloaded after completion.');
                    }
                    $this->finalizeRecurringPayment(
                        $subscription_id,
                        $renewal_order,
                        $transaction_id,
                        $payload,
                        $occurred_at
                    );
                } finally {
                    ActionScheduler::releaseLock(
                        ActionScheduler::HOOK_GATEWAY_ORDER_PAYMENT,
                        [$order_lock_id]
                    );
                }

                return ['success' => true, 'message' => 'Renewal payment completed.'];
            } finally {
                ActionScheduler::releaseLock(
                    ActionScheduler::HOOK_RENEWAL_INVOICE_CREATION,
                    [$subscription_id]
                );
            }
        } finally {
            ActionScheduler::releaseLock(ActionScheduler::HOOK_SUBSCRIPTION_MUTATION, [$subscription_id]);
        }
    }

    /**
     * Process a provider-confirmed recurring failure exactly once per transaction.
     *
     * @param int    $subscription_id Local subscription ID.
     * @param string $transaction_id  Paddle transaction ID.
     * @param array  $payload         Paddle transaction payload.
     * @return array{success: bool, message: string}
     */
    private function processRecurringPaymentFailure(int $subscription_id, string $transaction_id, array $payload): array
    {
        $this->acquireSubscriptionMutationLock($subscription_id);

        try {
            if ($this->isFailedTransactionProcessed($subscription_id, $transaction_id)) {
                return ['success' => true, 'message' => 'Paddle payment failure was already processed.'];
            }

            $transaction_orders = $this->findOrdersByPaddleTransaction($transaction_id);

            if (count($transaction_orders) > 1) {
                return ['success' => false, 'message' => 'Ambiguous Paddle failure transaction is linked locally.'];
            }

            if (1 === count($transaction_orders)) {
                $transaction_order = reset($transaction_orders);

                // A late failure for a transaction already settled locally is
                // stale provider delivery, not a new dunning event.
                if ($transaction_order->is_paid()) {
                    return ['success' => true, 'message' => 'Paid Paddle transaction failure was ignored.'];
                }

                if (! $this->isValidPendingPaddleRenewalOrder($transaction_order, $subscription_id)) {
                    return ['success' => true, 'message' => 'Paddle failure transaction is linked to another local order.'];
                }

                $renewal_order    = $transaction_order;
                $renewal_order_id = $transaction_order->get_id();
            } else {
                $renewal_order_id = PaymentMetaNormalizer::findOrderForSubscription($subscription_id, 'renewal');
                $renewal_order    = $renewal_order_id > 0 ? wc_get_order($renewal_order_id) : null;
            }

            $error_code    = sanitize_text_field((string) ($payload['payments'][0]['error_code'] ?? 'unknown'));
            $error_message = sanitize_text_field((string) (
                $payload['payments'][0]['method_details']['error']['type']
                ?? __('Payment declined', 'arraysubs')
            ));
            if ($this->isValidPendingPaddleRenewalOrder($renewal_order, $subscription_id)) {
                $this->persistOrderGatewayMeta($renewal_order, [
                    '_paddle_transaction_id'       => $transaction_id,
                    '_last_gateway_transaction_id' => $transaction_id,
                ]);
                $this->recordPaymentFailure($renewal_order, $subscription_id, $error_code, $error_message);
            } else {
                $renewal_order_id = 0;
            }

            update_post_meta($subscription_id, '_last_payment_failure', time());

            $this->addSubscriptionPrivateNote(
                $subscription_id,
                sprintf(
                    /* translators: 1: error code, 2: error message */
                    __('Paddle payment failed — %1$s: %2$s. Grace period will handle status transitions.', 'arraysubs'),
                    $error_code,
                    $error_message
                )
            );

            $this->emitWebhookAction('arraysubs_gateway_payment_failed', [
                $subscription_id,
                $renewal_order_id,
                $this->id,
                ['error_code' => $error_code, 'error_message' => $error_message],
            ]);

            add_post_meta(
                $subscription_id,
                self::META_PADDLE_FAILED_TRANSACTION_ID,
                sanitize_text_field($transaction_id)
            );

            return ['success' => true, 'message' => 'Payment failure recorded.'];
        } finally {
            ActionScheduler::releaseLock(ActionScheduler::HOOK_SUBSCRIPTION_MUTATION, [$subscription_id]);
        }
    }

    /**
     * Acquire the shared subscription mutation lock or fail the webhook request.
     *
     * Throwing after bounded contention makes WebhookRouter return HTTP 500 and
     * release the event claim, allowing Paddle to retry instead of losing it.
     *
     * @param int $subscription_id Local subscription ID.
     * @return void
     * @throws \RuntimeException When another mutation keeps the lock.
     */
    private function acquireSubscriptionMutationLock(int $subscription_id): void
    {
        for ($attempt = 0; $attempt < 4; $attempt++) {
            if (ActionScheduler::acquireLock(ActionScheduler::HOOK_SUBSCRIPTION_MUTATION, [$subscription_id])) {
                return;
            }

            if ($attempt < 3) {
                sleep(1);
            }
        }

        throw new \RuntimeException('Paddle webhook could not acquire the subscription mutation lock.');
    }

    /**
     * Acquire core's renewal-invoice creation lock or fail for gateway retry.
     *
     * Lock order is subscription mutation first, renewal invoice creation
     * second, matching the order documented by the centralized scheduler.
     *
     * @param int $subscription_id Local subscription ID.
     * @return void
     * @throws \RuntimeException When invoice creation keeps the lock.
     */
    private function acquireRenewalInvoiceCreationLock(int $subscription_id): void
    {
        for ($attempt = 0; $attempt < 4; $attempt++) {
            if (ActionScheduler::acquireLock(ActionScheduler::HOOK_RENEWAL_INVOICE_CREATION, [$subscription_id])) {
                return;
            }

            if ($attempt < 3) {
                sleep(1);
            }
        }

        throw new \RuntimeException('Paddle webhook could not acquire the renewal invoice creation lock.');
    }

    /**
     * Acquire the gateway-side payment-completion lock for one order.
     *
     * @param int $order_id Local order ID.
     * @return void
     * @throws \RuntimeException When another payment worker keeps the lock.
     */
    private function acquireOrderPaymentLock(int $order_id): void
    {
        for ($attempt = 0; $attempt < 4; $attempt++) {
            if (ActionScheduler::acquireLock(ActionScheduler::HOOK_GATEWAY_ORDER_PAYMENT, [$order_id])) {
                return;
            }

            if ($attempt < 3) {
                sleep(1);
            }
        }

        throw new \RuntimeException('Paddle webhook could not acquire the order payment lock.');
    }

    /**
     * Acquire core's order-refund creation lock before plan-switch recovery.
     *
     * This is the first lock in the shared plan-switch payment/refund order.
     * Holding it through provider adjustment reconciliation prevents a refund
     * from appearing between the final provider read and local finalization.
     *
     * @param int $order_id Local order ID.
     * @return void
     * @throws \RuntimeException When another refund worker keeps the lock.
     */
    private function acquireOrderRefundLock(int $order_id): void
    {
        for ($attempt = 0; $attempt < 4; $attempt++) {
            if (ActionScheduler::acquireLock(
                ActionScheduler::HOOK_ORDER_REFUND_CREATION,
                [$order_id]
            )) {
                return;
            }

            if ($attempt < 3) {
                sleep(1);
            }
        }

        throw new \RuntimeException('Paddle webhook could not acquire the order refund lock.');
    }

    /**
     * Reload an order directly through its data store.
     *
     * wc_get_order() may return the process-local object cache. A direct read
     * is required after lock acquisition and after payment_complete() so a
     * concurrent or partially failed transition cannot be acknowledged from
     * stale in-memory state.
     *
     * @param int $order_id Local order ID.
     * @return \WC_Order|null Fresh order, or null when it no longer exists.
     */
    private function reloadOrder(int $order_id): ?\WC_Order
    {
        $order = wc_get_order($order_id);
        if (! $order instanceof \WC_Order) {
            return null;
        }

        $order->get_data_store()->read($order);
        $order->read_meta_data(true);

        return $order;
    }

    /**
     * Complete an exact signed Paddle transaction through the shared provider
     * payment boundary.
     *
     * @param int       $subscription_id Local subscription ID.
     * @param \WC_Order $order           Exact initial or renewal order.
     * @param array     $payload         Signed transaction.completed payload.
     * @param string    $order_type      Initial or renewal.
     * @return array
     */
    private function completeProviderPaddlePayment(
        int $subscription_id,
        \WC_Order $order,
        array $payload,
        string $order_type
    ): array {
        $transaction_id = (string) ($payload['id'] ?? '');
        $remote_sub_id  = (string) ($payload['subscription_id'] ?? '');
        $remote_customer = (string) ($payload['customer_id'] ?? '');
        $custom         = is_array($payload['custom_data'] ?? null)
            ? $payload['custom_data']
            : [];
        $currency       = strtoupper((string) ($payload['currency_code'] ?? ''));
        $minor_total    = (string) (
            $payload['details']['totals']['grand_total']
            ?? $payload['details']['totals']['total']
            ?? ''
        );
        $initial_order_id = PaymentMetaNormalizer::findOrderForSubscription(
            $subscription_id,
            'initial'
        );
        $normalized_order_type = sanitize_key($order_type);
        $allowed_linked_ids = [$subscription_id];
        $billing_owner_mode = 'positive';

        if ('initial' === $normalized_order_type) {
            $initial_evidence = $this->validateInitialPaddlePaymentEvidence(
                $subscription_id,
                $order,
                $payload,
                true
            );

            if (empty($initial_evidence['valid'])) {
                return [
                    'success'        => false,
                    'completed'      => false,
                    'transaction_id' => '',
                    'error_code'     => 'provider_payment_evidence_invalid',
                ];
            }

            $allowed_linked_ids = (array) ($initial_evidence['linked_subscriptions'] ?? []);
            $billing_owner_mode = (string) ($initial_evidence['billing_owner_mode'] ?? '');
        }

        if (
            'renewal' === $normalized_order_type
            && ! $this->paddleRenewalEvidenceMatchesCanonicalOrder(
                $order,
                $subscription_id,
                $payload
            )
        ) {
            return [
                'success'        => false,
                'completed'      => false,
                'transaction_id' => '',
                'error_code'     => 'provider_payment_evidence_invalid',
            ];
        }

        if (
            1 !== preg_match('/^txn_[A-Za-z0-9_-]+$/', $transaction_id)
            || 1 !== preg_match('/^sub_[A-Za-z0-9_-]+$/', $remote_sub_id)
            || 1 !== preg_match('/^ctm_[A-Za-z0-9_-]+$/', $remote_customer)
            || 'completed' !== sanitize_key((string) ($payload['status'] ?? ''))
            || (int) ($custom['subscription_id'] ?? 0) !== $subscription_id
            || (int) ($custom['order_id'] ?? 0) !== $initial_order_id
            || ! arraysubs_is_this_site_url((string) ($custom['site_url'] ?? ''))
            || '' === $currency
            || '' === $minor_total
        ) {
            return [
                'success'        => false,
                'completed'      => false,
                'transaction_id' => '',
                'error_code'     => 'provider_payment_evidence_invalid',
            ];
        }

        return ProviderPaymentCompletion::complete(
            $subscription_id,
            $order,
            [
                'transaction_id'                => $transaction_id,
                'order_id'                      => $order->get_id(),
                'subscription_id'               => $subscription_id,
                'order_type'                    => $normalized_order_type,
                'allowed_linked_subscription_ids' => $allowed_linked_ids,
                'allowed_order_gateways'        => [$this->id],
                'allowed_subscription_gateways' => [$this->id],
                'site_url'                      => arraysubs_get_site_identity_url(),
                'amount'                        => $this->parseAmountFromPaddle($minor_total, $currency),
                'currency'                      => $currency,
                'remote_customer_id'            => $remote_customer,
                'remote_binding_key'            => self::META_PADDLE_SUBSCRIPTION_ID,
                'remote_binding_value'          => $remote_sub_id,
                'billing_owner_mode'            => $billing_owner_mode,
                'billing_owner_subscription_ids' => [$subscription_id],
            ]
        );
    }

    /**
     * Validate exact initial Paddle evidence without mutating local state.
     *
     * @param int       $subscription_id  Local subscription ID.
     * @param \WC_Order $order            Exact initial order.
     * @param array     $payload          Paddle transaction object.
     * @param bool      $must_be_complete Whether completed status is required.
     * @return array{valid: bool, linked_subscriptions?: array, billing_owner_mode?: string}
     */
    private function validateInitialPaddlePaymentEvidence(
        int $subscription_id,
        \WC_Order $order,
        array $payload,
        bool $must_be_complete
    ): array {
        $invalid = ['valid' => false];
        $transaction_id = (string) ($payload['id'] ?? '');
        $remote_sub_id = (string) ($payload['subscription_id'] ?? '');
        $remote_customer = (string) ($payload['customer_id'] ?? '');
        $custom = is_array($payload['custom_data'] ?? null)
            ? $payload['custom_data']
            : [];
        $currency = strtoupper((string) ($payload['currency_code'] ?? ''));
        $minor_total = (string) (
            $payload['details']['totals']['grand_total']
            ?? $payload['details']['totals']['total']
            ?? ''
        );
        $status = sanitize_key((string) ($payload['status'] ?? ''));
        $composite = $this->getPaddleCheckoutCompositeContext(
            $order,
            $order->get_items('line_item')
        );

        if (
            $subscription_id <= 0
            || empty($composite['valid'])
            || [$subscription_id] !== (array) ($composite['billing_owners'] ?? [])
            || ! in_array(
                (string) ($composite['billing_owner_mode'] ?? ''),
                ['positive', 'zero_trial'],
                true
            )
            || ! $this->paddleInitialEvidenceMatchesCommittedOrder($order, $payload)
            || ! $this->orderMatchesPaddleTransaction($order, $transaction_id)
            || 1 !== preg_match('/^txn_[A-Za-z0-9_-]+$/D', $transaction_id)
            || 1 !== preg_match('/^sub_[A-Za-z0-9_-]+$/D', $remote_sub_id)
            || 1 !== preg_match('/^ctm_[A-Za-z0-9_-]+$/D', $remote_customer)
            || ($must_be_complete && 'completed' !== $status)
            || (! $must_be_complete && ! in_array($status, ['ready', 'billed', 'paid', 'completed'], true))
            || (int) ($custom['subscription_id'] ?? 0) !== $subscription_id
            || (int) ($custom['order_id'] ?? 0) !== $order->get_id()
            || ! arraysubs_is_this_site_url((string) ($custom['site_url'] ?? ''))
            || '' === $currency
            || ! hash_equals(strtoupper((string) $order->get_currency()), $currency)
            || '' === $minor_total
            || ! hash_equals(
                $this->formatAmountForPaddle((string) $order->get_total(), $currency),
                $minor_total
            )
        ) {
            return $invalid;
        }

        return [
            'valid'                => true,
            'linked_subscriptions' => (array) ($composite['linked_subscriptions'] ?? []),
            'billing_owner_mode'   => (string) $composite['billing_owner_mode'],
        ];
    }

    /**
     * Match signed initial transaction items to the pre-create local commit.
     *
     * @param \WC_Order $order   Canonical initial order.
     * @param array     $payload Signed Paddle transaction payload.
     * @return bool
     */
    private function paddleInitialEvidenceMatchesCommittedOrder(
        \WC_Order $order,
        array $payload
    ): bool {
        $stored_hash = trim((string) $order->get_meta(
            self::META_PADDLE_CHECKOUT_ITEMS_HASH,
            true
        ));
        $remote_hash = $this->getPaddleItemsHash(
            is_array($payload['items'] ?? null) ? $payload['items'] : []
        );

        return $this->id === $order->get_payment_method()
            && 'yes' !== (string) $order->get_meta('_is_renewal_order', true)
            && 1 === preg_match('/^[a-f0-9]{64}$/D', $stored_hash)
            && '' !== $remote_hash
            && hash_equals($stored_hash, $remote_hash);
    }

    /**
     * Compare signed Paddle renewal evidence with a canonical local order.
     *
     * Amount, currency, price IDs, and quantities are all independently
     * derived from local subscription/order data. No provider field is used
     * to construct or repair the order being validated.
     *
     * @param \WC_Order $order           Canonical renewal order.
     * @param int       $subscription_id Local subscription ID.
     * @param array     $payload         Signed transaction payload.
     * @return bool True only for an exact billing match.
     */
    private function paddleRenewalEvidenceMatchesCanonicalOrder(
        \WC_Order $order,
        int $subscription_id,
        array $payload
    ): bool {
        if (! $this->isPaddleRenewalOrderForSubscription($order, $subscription_id)) {
            return false;
        }

        $subscription_currency = strtoupper(trim((string) get_post_meta(
            $subscription_id,
            '_currency',
            true
        )));
        $order_currency = strtoupper(trim((string) $order->get_currency()));
        $remote_currency = strtoupper(trim((string) ($payload['currency_code'] ?? '')));
        $remote_total = (string) (
            $payload['details']['totals']['grand_total']
            ?? $payload['details']['totals']['total']
            ?? ''
        );

        if (
            1 !== preg_match('/^[A-Z]{3}$/', $subscription_currency)
            || ! hash_equals($subscription_currency, $order_currency)
            || ! hash_equals($subscription_currency, $remote_currency)
            || '' === $remote_total
            || ! hash_equals(
                $this->formatAmountForPaddle(
                    (string) $order->get_total(),
                    $subscription_currency
                ),
                $remote_total
            )
        ) {
            return false;
        }

        $owner = $this->getCanonicalPaddleRenewalOwner($subscription_id);
        $composite = ! empty($owner['valid'])
            ? $this->getPaddleCompositeRenewalExpectation($subscription_id, $owner)
            : ['valid' => false, 'type' => '', 'children' => []];

        if (empty($owner['valid']) || empty($composite['valid'])) {
            return false;
        }

        $expected_items = [];
        $actual_children = [];
        $owner_found = false;

        foreach ($order->get_items('line_item') as $item) {
            if (! $item instanceof \WC_Order_Item_Product) {
                return false;
            }

            $box_child_flag = (string) $item->get_meta('_arraysubs_box_child', true);
            $bundle_child_flag = (string) $item->get_meta('_arraysubs_bundle_child', true);

            if ('yes' === $box_child_flag || 'yes' === $bundle_child_flag) {
                $child = $this->getValidatedPaddleCompositeDisplayChild(
                    $item,
                    'renewal_' . $subscription_id,
                    $composite
                );

                if (empty($child['valid'])) {
                    return false;
                }

                $child_key = (string) $child['key'];
                $actual_children[$child_key] = ($actual_children[$child_key] ?? 0)
                    + (int) $child['quantity'];
                continue;
            }

            // No ordinary line may be hidden behind an unknown composite
            // marker. Exact "yes" is the only authored child flag value.
            if ('' !== $box_child_flag || '' !== $bundle_child_flag) {
                return false;
            }

            $quantity = $this->getStrictPositiveInteger($item->get_quantity());
            $item_product_id = $item->get_variation_id() ?: $item->get_product_id();
            $price_id = trim((string) get_post_meta(
                $subscription_id,
                self::META_PADDLE_PRICE_ID,
                true
            ));

            if (
                $owner_found
                || (int) $owner['product_id'] !== (int) $item_product_id
                || (int) $owner['quantity'] !== $quantity
                || $subscription_id !== (int) $item->get_meta('_subscription_id', true)
                || 1 !== preg_match('/^pri_[A-Za-z0-9_-]+$/', $price_id)
            ) {
                return false;
            }

            $expected_items[$price_id] = ($expected_items[$price_id] ?? 0) + $quantity;
            $owner_found = true;
        }

        ksort($actual_children, SORT_STRING);
        $expected_children = (array) $composite['children'];
        ksort($expected_children, SORT_STRING);

        if (! $owner_found || $actual_children !== $expected_children) {
            return false;
        }

        $remote_items = [];
        $payload_items = $payload['items'] ?? null;
        if (! is_array($payload_items)) {
            return false;
        }

        foreach ($payload_items as $item) {
            if (! is_array($item)) {
                return false;
            }

            $price = is_array($item['price'] ?? null) ? $item['price'] : [];
            $price_id = trim((string) ($price['id'] ?? $item['price_id'] ?? ''));
            $quantity_value = $item['quantity'] ?? null;
            $integer_quantity = is_int($quantity_value)
                || (is_string($quantity_value) && ctype_digit($quantity_value));

            if (
                1 !== preg_match('/^pri_[A-Za-z0-9_-]+$/', $price_id)
                || ! $integer_quantity
            ) {
                return false;
            }

            $quantity = (int) $quantity_value;
            if ($quantity <= 0) {
                return false;
            }

            $remote_items[$price_id] = ($remote_items[$price_id] ?? 0) + $quantity;
        }

        ksort($expected_items, SORT_STRING);
        ksort($remote_items, SORT_STRING);

        return ! empty($expected_items) && $expected_items === $remote_items;
    }

    /**
     * Resolve the single recurring owner line built by core OrderCreation.
     *
     * @param int $subscription_id Local subscription ID.
     * @return array{valid: bool, product_id: int, base_product_id: int, quantity: int, pending_switch: bool}
     */
    private function getCanonicalPaddleRenewalOwner(int $subscription_id): array
    {
        $product_id = (int) get_post_meta($subscription_id, '_product_id', true);
        $variation_id = (int) get_post_meta($subscription_id, '_variation_id', true);
        $quantity = (int) get_post_meta($subscription_id, '_quantity', true) ?: 1;
        $pending_switch = function_exists('arraysubs_get_pending_switch')
            ? arraysubs_get_pending_switch($subscription_id)
            : null;

        if (null !== $pending_switch) {
            if (! is_array($pending_switch)) {
                return [
                    'valid'           => false,
                    'product_id'      => 0,
                    'base_product_id' => 0,
                    'quantity'        => 0,
                    'pending_switch'  => true,
                ];
            }

            $variation_id = (int) ($pending_switch['target_variation_id'] ?? 0);
            $product_id = (int) ($pending_switch['target_product_id'] ?? $product_id);
            $quantity = max(1, (int) ($pending_switch['quantity'] ?? $quantity));
        }

        $effective_product_id = $variation_id > 0 ? $variation_id : $product_id;

        return [
            'valid'           => $effective_product_id > 0 && $quantity > 0,
            'product_id'      => $effective_product_id,
            'base_product_id' => $product_id,
            'quantity'        => $quantity,
            'pending_switch'  => null !== $pending_switch,
        ];
    }

    /**
     * Build the exact zero-value display-child set authored by Box or Bundle.
     *
     * @param int   $subscription_id Local subscription ID.
     * @param array $owner           Canonical owner data.
     * @return array{valid: bool, type: string, children: array<string, int>}
     */
    private function getPaddleCompositeRenewalExpectation(
        int $subscription_id,
        array $owner
    ): array {
        // Both composite modules intentionally omit children from the pending
        // switch order because it is built for the target plan.
        if (! empty($owner['pending_switch'])) {
            return ['valid' => true, 'type' => '', 'children' => []];
        }

        $base_product_id = (int) ($owner['base_product_id'] ?? 0);
        $is_box = class_exists(BoxConfig::class) && BoxConfig::isBoxProduct($base_product_id);
        $is_bundle = class_exists(BundleConfig::class) && BundleConfig::isBundleProduct($base_product_id);

        if ($is_box && $is_bundle) {
            return ['valid' => false, 'type' => '', 'children' => []];
        }

        if (! $is_box && ! $is_bundle) {
            return ['valid' => true, 'type' => '', 'children' => []];
        }

        $type = $is_box ? 'box' : 'bundle';
        $meta_key = $is_box ? self::BOX_CONTENTS_META : self::BUNDLE_CONTENTS_META;
        $other_meta_key = $is_box ? self::BUNDLE_CONTENTS_META : self::BOX_CONTENTS_META;
        $contents_json = (string) get_post_meta($subscription_id, $meta_key, true);

        if (
            '' === $contents_json
            || '' !== (string) get_post_meta($subscription_id, $other_meta_key, true)
        ) {
            return ['valid' => false, 'type' => $type, 'children' => []];
        }

        return $this->buildPaddleCompositeChildExpectation(
            $type,
            $contents_json,
            (int) ($owner['product_id'] ?? 0)
        );
    }

    /**
     * Build an exact child multiset from a frozen Box/Bundle snapshot.
     *
     * @param string $type             Composite type (box or bundle).
     * @param string $contents_json    Frozen composite contents JSON.
     * @param int    $owner_product_id Effective owner product ID.
     * @return array{valid: bool, type: string, children: array<string, int>}
     */
    private function buildPaddleCompositeChildExpectation(
        string $type,
        string $contents_json,
        int $owner_product_id
    ): array {
        if (! in_array($type, ['box', 'bundle'], true) || '' === $contents_json) {
            return ['valid' => false, 'type' => $type, 'children' => []];
        }

        $contents = json_decode($contents_json, true);
        if (! is_array($contents) || ! is_array($contents['children'] ?? null)) {
            return ['valid' => false, 'type' => $type, 'children' => []];
        }

        $definitions = [
            'child' => $contents['children'],
        ];

        if ('box' === $type) {
            if (! is_array($contents['freebies'] ?? null)) {
                return ['valid' => false, 'type' => $type, 'children' => []];
            }
            $definitions['freebie'] = $contents['freebies'];
        }

        $children = [];
        foreach ($definitions as $kind => $rows) {
            foreach ($rows as $row) {
                if (! is_array($row)) {
                    return ['valid' => false, 'type' => $type, 'children' => []];
                }

                $child_product_id = $this->getStrictPositiveInteger($row['product_id'] ?? null);
                $quantity = $this->getStrictPositiveInteger($row['qty'] ?? null);
                if (
                    $child_product_id <= 0
                    || $quantity <= 0
                    || $child_product_id === $owner_product_id
                ) {
                    return ['valid' => false, 'type' => $type, 'children' => []];
                }

                $key = implode(':', [$type, $kind, $child_product_id]);
                $children[$key] = ($children[$key] ?? 0) + $quantity;
            }
        }

        return [
            'valid'    => ! empty($children),
            'type'     => $type,
            'children' => $children,
        ];
    }

    /**
     * Validate one Box/Bundle display child against its authored ownership.
     *
     * @param \WC_Order_Item_Product $item            Candidate child line.
     * @param string                 $expected_parent Exact owning line key.
     * @param array                  $composite       Expected composite data.
     * @param \WC_Order|null         $order           Initial order, or null for renewal display lines.
     * @param int                    $parent_subscription_id Canonical initial owner ID.
     * @return array{valid: bool, key: string, quantity: int, subscription_id: int}
     */
    private function getValidatedPaddleCompositeDisplayChild(
        \WC_Order_Item_Product $item,
        string $expected_parent,
        array $composite,
        ?\WC_Order $order = null,
        int $parent_subscription_id = 0
    ): array {
        $type = (string) ($composite['type'] ?? '');
        $box_flag = (string) $item->get_meta('_arraysubs_box_child', true);
        $bundle_flag = (string) $item->get_meta('_arraysubs_bundle_child', true);
        $box_parent = (string) $item->get_meta('_arraysubs_box_parent_key', true);
        $bundle_parent = (string) $item->get_meta('_arraysubs_bundle_parent_key', true);
        $freebie_flag = (string) $item->get_meta('_arraysubs_box_freebie', true);
        $kind = 'child';

        if ('box' === $type) {
            if (
                'yes' !== $box_flag
                || '' !== $bundle_flag
                || ! hash_equals($expected_parent, $box_parent)
                || '' !== $bundle_parent
                || ! in_array($freebie_flag, ['', 'yes'], true)
            ) {
                return ['valid' => false, 'key' => '', 'quantity' => 0, 'subscription_id' => 0];
            }
            $kind = 'yes' === $freebie_flag ? 'freebie' : 'child';
        } elseif ('bundle' === $type) {
            if (
                'yes' !== $bundle_flag
                || '' !== $box_flag
                || ! hash_equals($expected_parent, $bundle_parent)
                || '' !== $box_parent
                || '' !== $freebie_flag
            ) {
                return ['valid' => false, 'key' => '', 'quantity' => 0, 'subscription_id' => 0];
            }
        } else {
            return ['valid' => false, 'key' => '', 'quantity' => 0, 'subscription_id' => 0];
        }

        if (
            '' !== (string) $item->get_meta(self::BOX_CONTENTS_META, true)
            || '' !== (string) $item->get_meta(self::BUNDLE_CONTENTS_META, true)
            || ! $this->isZeroValuePaddleCompositeDisplayChild($item)
        ) {
            return ['valid' => false, 'key' => '', 'quantity' => 0, 'subscription_id' => 0];
        }

        $product_id = $item->get_variation_id() ?: $item->get_product_id();
        $quantity = $this->getStrictPositiveInteger($item->get_quantity());
        $key = implode(':', [$type, $kind, (int) $product_id]);
        $raw_subscription_id = $this->getPersistedPaddleOrderItemSubscriptionId($item);
        $child_subscription_id = $this->getStrictPositiveInteger($raw_subscription_id);
        $is_subscription_product = function_exists('arraysubs_is_subscription_product')
            && arraysubs_is_subscription_product((int) $product_id);

        if (null === $order) {
            if ('' !== (string) $raw_subscription_id) {
                return ['valid' => false, 'key' => '', 'quantity' => 0, 'subscription_id' => 0];
            }
        } elseif ($is_subscription_product) {
            if (! $this->isCanonicalPaddleCompositeChildSubscription(
                $order,
                $item,
                $child_subscription_id,
                $parent_subscription_id,
                $type
            )) {
                return ['valid' => false, 'key' => '', 'quantity' => 0, 'subscription_id' => 0];
            }
        } elseif ('' !== (string) $raw_subscription_id) {
            return ['valid' => false, 'key' => '', 'quantity' => 0, 'subscription_id' => 0];
        }

        return [
            'valid'    => $quantity > 0 && isset($composite['children'][$key]),
            'key'      => $key,
            'quantity' => $quantity,
            'subscription_id' => $child_subscription_id,
        ];
    }

    /**
     * Confirm that a composite display line contributes no local value.
     *
     * @param \WC_Order_Item_Product $item Candidate child line.
     * @return bool True only when line and tax values are exactly zero.
     */
    private function isZeroValuePaddleCompositeDisplayChild(
        \WC_Order_Item_Product $item
    ): bool {
        foreach (
            [
                $item->get_subtotal(),
                $item->get_total(),
                $item->get_subtotal_tax(),
                $item->get_total_tax(),
            ] as $amount
        ) {
            if (! is_numeric($amount) || 0.0 !== (float) $amount) {
                return false;
            }
        }

        foreach ((array) $item->get_taxes() as $taxes) {
            if (! is_array($taxes)) {
                return false;
            }
            foreach ($taxes as $amount) {
                if (! is_numeric($amount) || 0.0 !== (float) $amount) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Read an order item's authoritative persisted subscription link.
     *
     * @param \WC_Order_Item_Product $item Order line.
     * @return mixed Raw metadata value.
     */
    private function getPersistedPaddleOrderItemSubscriptionId(
        \WC_Order_Item_Product $item
    ) {
        if ($item->get_id() <= 0) {
            return null;
        }

        return wc_get_order_item_meta($item->get_id(), '_subscription_id', true);
    }

    /**
     * Verify one ordinary subscription owner on an initial checkout order.
     *
     * @param \WC_Order              $order           Initial order.
     * @param \WC_Order_Item_Product $item            Owner line.
     * @param int                    $subscription_id Subscription ID.
     * @return bool
     */
    private function isCanonicalPaddleCheckoutSubscriptionOwner(
        \WC_Order $order,
        \WC_Order_Item_Product $item,
        int $subscription_id
    ): bool {
        if (
            $subscription_id <= 0
            || $order->get_id() <= 0
            || $item->get_id() <= 0
            || $this->id !== $order->get_payment_method()
            || 'yes' === (string) $order->get_meta('_is_renewal_order', true)
            || ! function_exists('arraysubs_get_subscription')
            || ! function_exists('arraysubs_subscription_matches_order_customer')
        ) {
            return false;
        }

        $subscription = arraysubs_get_subscription($subscription_id);
        $product_id = $this->getStrictPositiveInteger(
            get_post_meta($subscription_id, '_product_id', true)
        );
        $variation_id = $this->getStrictNonNegativeInteger(
            get_post_meta($subscription_id, '_variation_id', true)
        );
        $quantity = $this->getStrictPositiveInteger(
            get_post_meta($subscription_id, '_quantity', true)
        );

        return $subscription instanceof \WP_Post
            && 'arraysubs_data' === $subscription->post_type
            && $order->get_id() === $this->getStrictPositiveInteger(
                get_post_meta($subscription_id, '_parent_order_id', true)
            )
            && arraysubs_subscription_matches_order_customer($order, $subscription_id)
            && (int) $item->get_product_id() === $product_id
            && (int) $item->get_variation_id() === $variation_id
            && $this->getStrictPositiveInteger($item->get_quantity()) === $quantity
            && $this->id === (string) get_post_meta($subscription_id, '_payment_method', true)
            && hash_equals(
                strtoupper((string) $order->get_currency()),
                strtoupper((string) get_post_meta($subscription_id, '_currency', true))
            );
    }

    /**
     * Verify a linked zero-value Box/Bundle child subscription exactly.
     *
     * @param \WC_Order              $order                  Initial order.
     * @param \WC_Order_Item_Product $item                   Child line.
     * @param int                    $child_subscription_id  Child subscription ID.
     * @param int                    $parent_subscription_id Parent subscription ID.
     * @param string                 $type                   Composite type.
     * @return bool
     */
    private function isCanonicalPaddleCompositeChildSubscription(
        \WC_Order $order,
        \WC_Order_Item_Product $item,
        int $child_subscription_id,
        int $parent_subscription_id,
        string $type
    ): bool {
        if (
            $child_subscription_id <= 0
            || $parent_subscription_id <= 0
            || ! in_array($type, ['box', 'bundle'], true)
            || ! function_exists('arraysubs_get_subscription')
            || ! function_exists('arraysubs_subscription_matches_order_customer')
        ) {
            return false;
        }

        $subscription = arraysubs_get_subscription($child_subscription_id);
        $parent_meta = 'box' === $type
            ? self::BOX_PARENT_META
            : self::BUNDLE_PARENT_META;
        $other_parent_meta = 'box' === $type
            ? self::BUNDLE_PARENT_META
            : self::BOX_PARENT_META;
        $included_meta = 'box' === $type
            ? '_arraysubs_box_included'
            : '_arraysubs_bundle_included';
        $other_included_meta = 'box' === $type
            ? '_arraysubs_bundle_included'
            : '_arraysubs_box_included';

        return $subscription instanceof \WP_Post
            && 'arraysubs_data' === $subscription->post_type
            && $parent_subscription_id === $this->getStrictPositiveInteger(
                get_post_meta($child_subscription_id, $parent_meta, true)
            )
            && '' === (string) get_post_meta($child_subscription_id, $other_parent_meta, true)
            && 'yes' === (string) get_post_meta($child_subscription_id, $included_meta, true)
            && '' === (string) get_post_meta($child_subscription_id, $other_included_meta, true)
            && $order->get_id() === $this->getStrictPositiveInteger(
                get_post_meta($child_subscription_id, '_parent_order_id', true)
            )
            && arraysubs_subscription_matches_order_customer($order, $child_subscription_id)
            && (int) $item->get_product_id() === $this->getStrictPositiveInteger(
                get_post_meta($child_subscription_id, '_product_id', true)
            )
            && (int) $item->get_variation_id() === $this->getStrictNonNegativeInteger(
                get_post_meta($child_subscription_id, '_variation_id', true)
            )
            && $this->getStrictPositiveInteger($item->get_quantity()) === $this->getStrictPositiveInteger(
                get_post_meta($child_subscription_id, '_quantity', true)
            )
            && $this->isStrictZeroPaddleAmount(
                get_post_meta($child_subscription_id, '_subscription_price', true)
            )
            && $this->isStrictZeroPaddleAmount(
                get_post_meta($child_subscription_id, '_recurring_amount', true)
            )
            && $this->id === (string) get_post_meta($child_subscription_id, '_payment_method', true)
            && hash_equals(
                strtoupper((string) $order->get_currency()),
                strtoupper((string) get_post_meta($child_subscription_id, '_currency', true))
            );
    }

    /**
     * Read an exact parent-maintained child subscription index.
     *
     * @param int    $subscription_id Parent subscription ID.
     * @param string $type            Composite type.
     * @return int[]|null Exact IDs, or null for malformed storage.
     */
    private function getStrictPaddleCompositeChildIndex(
        int $subscription_id,
        string $type
    ): ?array {
        $meta_key = 'box' === $type
            ? self::BOX_CHILDREN_META
            : self::BUNDLE_CHILDREN_META;
        $raw = get_post_meta($subscription_id, $meta_key, true);
        $values = is_string($raw) && '' !== $raw ? json_decode($raw, true) : $raw;

        if ('' === $raw) {
            return [];
        }

        if (! is_array($values)) {
            return null;
        }

        $ids = [];
        foreach ($values as $value) {
            $id = $this->getStrictPositiveInteger($value);
            if ($id <= 0 || in_array($id, $ids, true)) {
                return null;
            }
            $ids[] = $id;
        }

        return $ids;
    }

    /**
     * Read the exact direct order-level subscription index.
     *
     * @param \WC_Order $order Initial order.
     * @return int[]|null Sorted IDs, or null for malformed storage.
     */
    private function getStrictPaddleOrderSubscriptionIndex(\WC_Order $order): ?array
    {
        $values = $order->get_meta('_subscription_ids', true);
        if (! is_array($values)) {
            return null;
        }

        $ids = [];
        foreach ($values as $value) {
            $id = $this->getStrictPositiveInteger($value);
            if ($id <= 0 || in_array($id, $ids, true)) {
                return null;
            }
            $ids[] = $id;
        }

        sort($ids, SORT_NUMERIC);
        return $ids;
    }

    /**
     * Accept only canonical numeric representations of zero.
     *
     * @param mixed $amount Stored amount.
     * @return bool
     */
    private function isStrictZeroPaddleAmount($amount): bool
    {
        if (is_int($amount) || is_float($amount)) {
            return 0.0 === (float) $amount;
        }

        return is_string($amount)
            && 1 === preg_match('/^[+-]?(?:0+(?:\.0+)?|\.0+)$/D', $amount);
    }

    /**
     * Parse an exact positive integer without accepting numeric prefixes.
     *
     * @param mixed $value Candidate integer.
     * @return int Positive integer, or zero when invalid.
     */
    private function getStrictPositiveInteger($value): int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : 0;
        }

        if (
            ! is_string($value)
            || 1 !== preg_match('/^[1-9][0-9]*$/', $value)
        ) {
            return 0;
        }

        $integer = (int) $value;

        return $integer > 0 && (string) $integer === $value ? $integer : 0;
    }

    /**
     * Parse an exact non-negative integer without accepting numeric prefixes.
     *
     * @param mixed $value Candidate integer.
     * @return int Non-negative integer, or -1 when invalid.
     */
    private function getStrictNonNegativeInteger($value): int
    {
        if (is_int($value)) {
            return $value >= 0 ? $value : -1;
        }

        if (
            ! is_string($value)
            || 1 !== preg_match('/^(?:0|[1-9][0-9]*)$/', $value)
        ) {
            return -1;
        }

        $integer = (int) $value;

        return $integer >= 0 && (string) $integer === $value ? $integer : -1;
    }

    /**
     * Complete a WooCommerce order and verify the durable paid state.
     *
     * @param \WC_Order $order          Local order.
     * @param string    $transaction_id Paddle transaction ID.
     * @return \WC_Order Fresh paid order.
     * @throws \RuntimeException When WooCommerce did not durably complete payment.
     */
    private function completeNonSubscriptionOrderAndReload(
        \WC_Order $order,
        string $transaction_id
    ): \WC_Order
    {
        if ($this->isSubscriptionOrder($order)) {
            throw new \RuntimeException('Subscription payments must use the provider completion boundary.');
        }

        $order_id          = $order->get_id();
        $payment_completed = $this->markOrderPaid($order, $transaction_id);
        $fresh_order       = $this->reloadOrder($order_id);

        if (
            ! $fresh_order instanceof \WC_Order
            || ! $fresh_order->is_paid()
            || ! hash_equals($transaction_id, (string) $fresh_order->get_transaction_id())
        ) {
            throw new \RuntimeException('WooCommerce did not complete the Paddle order payment.');
        }

        if (! $payment_completed) {
            $this->log(
                'warning',
                'WooCommerce reported a payment-complete callback failure after the Paddle order was durably paid.',
                [
                    'order_id'       => $order_id,
                    'transaction_id' => $transaction_id,
                ]
            );
        }

        return $fresh_order;
    }

    /**
     * Resume finalization for an exact paid recurring order under its lock.
     *
     * @param int    $subscription_id Local subscription ID.
     * @param int    $order_id        Paid renewal order ID.
     * @param string $transaction_id  Paddle transaction ID.
     * @param array  $payload         Paddle transaction payload.
     * @param int    $occurred_at     Paddle event timestamp.
     * @return void
     */
    private function finalizePaidRecurringOrder(
        int $subscription_id,
        int $order_id,
        string $transaction_id,
        array $payload,
        int $occurred_at
    ): void {
        $this->acquireOrderPaymentLock($order_id);

        try {
            $order = $this->reloadOrder($order_id);

            if (
                ! $order instanceof \WC_Order
                || ! $order->is_paid()
                || ! hash_equals($transaction_id, (string) $order->get_transaction_id())
                || ! $this->orderMatchesPaddleTransaction($order, $transaction_id)
                || ! $this->isPaddleRenewalOrderForSubscription($order, $subscription_id)
            ) {
                throw new \RuntimeException('Paid Paddle renewal order failed exact binding validation.');
            }

            $this->finalizeRecurringPayment(
                $subscription_id,
                $order,
                $transaction_id,
                $payload,
                $occurred_at
            );
        } finally {
            ActionScheduler::releaseLock(ActionScheduler::HOOK_GATEWAY_ORDER_PAYMENT, [$order_id]);
        }
    }

    /**
     * Finish Paddle-specific renewal work exactly once for a paid transaction.
     *
     * This intentionally runs after WooCommerce's order-paid fan-out. The
     * order meta is written last so an exception in the note, action, or save
     * leaves the event retryable. A provider redelivery can therefore resume
     * finalization even when payment_complete() previously returned false
     * after durably saving the paid order.
     *
     * @param int       $subscription_id Local subscription ID.
     * @param \WC_Order $order           Fresh paid renewal order.
     * @param string    $transaction_id  Paddle transaction ID.
     * @param array     $payload         Paddle transaction payload.
     * @param int       $occurred_at     Paddle event timestamp.
     * @return void
     */
    private function finalizeRecurringPayment(
        int $subscription_id,
        \WC_Order $order,
        string $transaction_id,
        array $payload,
        int $occurred_at
    ): void {
        if (
            ! $order->is_paid()
            || ! hash_equals($transaction_id, (string) $order->get_transaction_id())
            || ! $this->orderMatchesPaddleTransaction($order, $transaction_id)
            || ! $this->isPaddleRenewalOrderForSubscription($order, $subscription_id)
        ) {
            throw new \RuntimeException('Paddle renewal finalization failed exact binding validation.');
        }

        $this->syncLastPaddleTransaction(
            $subscription_id,
            $transaction_id,
            $occurred_at
        );

        if ('yes' !== $order->get_meta('_subscription_payment_processed', true)) {
            do_action('arraysubs_order_paid', $order->get_id(), $order);
            $order = $this->reloadOrder($order->get_id());

            if (
                ! $order instanceof \WC_Order
                || 'yes' !== $order->get_meta('_subscription_payment_processed', true)
            ) {
                throw new \RuntimeException('ArraySubs did not finalize the paid Paddle renewal order.');
            }
        }

        $finalized_transaction_id = (string) $order->get_meta(
            self::META_PADDLE_RENEWAL_FINALIZED_TRANSACTION_ID,
            true
        );

        if (
            '' !== $finalized_transaction_id
            && hash_equals($transaction_id, $finalized_transaction_id)
        ) {
            return;
        }

        $this->syncNextPaymentDate(
            $subscription_id,
            $payload,
            true,
            true,
            $occurred_at
        );

        $this->addSubscriptionPrivateNote(
            $subscription_id,
            sprintf(
                /* translators: 1: transaction ID, 2: order ID */
                __('Paddle renewal payment succeeded. Transaction: %1$s, Order: #%2$d', 'arraysubs'),
                $transaction_id,
                $order->get_id()
            )
        );

        $this->emitWebhookAction('arraysubs_gateway_payment_succeeded', [
            $subscription_id,
            $order->get_id(),
            $this->id,
            $payload,
        ]);

        $order->update_meta_data(
            self::META_PADDLE_RENEWAL_FINALIZED_TRANSACTION_ID,
            $transaction_id
        );
        $order->save();

        $order = $this->reloadOrder($order->get_id());
        if (
            ! $order instanceof \WC_Order
            || ! hash_equals(
                $transaction_id,
                (string) $order->get_meta(self::META_PADDLE_RENEWAL_FINALIZED_TRANSACTION_ID, true)
            )
        ) {
            throw new \RuntimeException('Paddle renewal finalization was not persisted.');
        }
    }

    /**
     * Persist the newest authenticated Paddle renewal transaction without
     * allowing an out-of-order webhook to rewind the subscription audit link.
     *
     * This method runs only after the caller has verified an exact paid order,
     * provider transaction, subscription, customer, site, currency, and amount
     * binding while holding the subscription mutation lock.
     *
     * @param int    $subscription_id Local subscription ID.
     * @param string $transaction_id  Authenticated Paddle transaction ID.
     * @param int    $occurred_at     Signed Paddle event timestamp in nanoseconds.
     * @return void
     */
    private function syncLastPaddleTransaction(
        int $subscription_id,
        string $transaction_id,
        int $occurred_at
    ): void {
        if (
            $subscription_id <= 0
            || $occurred_at <= 0
            || 1 !== preg_match('/^txn_[A-Za-z0-9_-]+$/D', $transaction_id)
        ) {
            throw new \RuntimeException('Paddle renewal transaction audit evidence is invalid.');
        }

        $stored_transaction_id = trim((string) get_post_meta(
            $subscription_id,
            '_last_gateway_transaction_id',
            true
        ));
        $stored_event_timestamp = (int) get_post_meta(
            $subscription_id,
            self::META_PADDLE_LAST_TRANSACTION_EVENT_TIMESTAMP,
            true
        );

        // Normalize the temporary seconds representation used by early
        // development fixtures before comparing provider nanoseconds.
        if ($stored_event_timestamp > 0 && $stored_event_timestamp < 1000000000000) {
            $stored_event_timestamp *= 1000000000;
        }

        if ($stored_event_timestamp > $occurred_at) {
            if ('' === $stored_transaction_id) {
                throw new \RuntimeException('Stored Paddle transaction watermark has no transaction.');
            }

            return;
        }

        if ($stored_event_timestamp === $occurred_at && $stored_event_timestamp > 0) {
            if (
                '' !== $stored_transaction_id
                && hash_equals($stored_transaction_id, $transaction_id)
            ) {
                return;
            }

            if ('' !== $stored_transaction_id) {
                throw new \RuntimeException('Paddle transaction watermark conflicts with another transaction.');
            }
        }

        if (! $this->persistCanonicalGatewayMeta(
            $subscription_id,
            [
                '_last_gateway_transaction_id' => $transaction_id,
                self::META_PADDLE_LAST_TRANSACTION_EVENT_TIMESTAMP => (string) $occurred_at,
            ]
        )) {
            throw new \RuntimeException('Paddle renewal transaction audit metadata could not be persisted.');
        }

        $stored_transactions = get_post_meta(
            $subscription_id,
            '_last_gateway_transaction_id',
            false
        );
        $stored_timestamps   = get_post_meta(
            $subscription_id,
            self::META_PADDLE_LAST_TRANSACTION_EVENT_TIMESTAMP,
            false
        );

        if (
            1 !== count($stored_transactions)
            || 1 !== count($stored_timestamps)
            || ! hash_equals($transaction_id, (string) reset($stored_transactions))
            || ! hash_equals((string) $occurred_at, (string) reset($stored_timestamps))
        ) {
            throw new \RuntimeException('Paddle renewal transaction audit metadata was not persisted canonically.');
        }
    }

    /**
     * Verify a paid order is a canonical Paddle renewal for a subscription.
     *
     * @param \WC_Order $order           Local order.
     * @param int       $subscription_id Local subscription ID.
     * @return bool
     */
    private function isPaddleRenewalOrderForSubscription(\WC_Order $order, int $subscription_id): bool
    {
        return $this->id === $order->get_payment_method()
            && 'yes' === $order->get_meta('_is_renewal_order', true)
            && $subscription_id === (int) $order->get_meta('_subscription_id', true)
            && $subscription_id === (int) $order->get_meta('_subscription_renewal', true);
    }

    /**
     * Check whether a recurring failure transaction was already handled.
     *
     * @param int    $subscription_id Local subscription ID.
     * @param string $transaction_id  Paddle transaction ID.
     * @return bool True when the failure is already in the durable ledger.
     */
    private function isFailedTransactionProcessed(int $subscription_id, string $transaction_id): bool
    {
        $processed_transactions = array_map(
            'strval',
            get_post_meta($subscription_id, self::META_PADDLE_FAILED_TRANSACTION_ID, false)
        );

        return in_array($transaction_id, $processed_transactions, true);
    }

    /**
     * Verify that a Paddle transaction belongs to the local checkout order.
     *
     * @param \WC_Order $order          WooCommerce order.
     * @param string    $transaction_id Paddle transaction ID.
     * @return bool True when both sides match exactly.
     */
    private function orderMatchesPaddleTransaction(\WC_Order $order, string $transaction_id): bool
    {
        $stored_transaction_id = (string) $order->get_meta('_paddle_transaction_id', true);

        return $this->id === $order->get_payment_method()
            && '' !== $transaction_id
            && '' !== $stored_transaction_id
            && hash_equals($stored_transaction_id, $transaction_id);
    }

    /**
     * Verify that a subscription is canonically linked to an exact order.
     *
     * @param \WC_Order $order           WooCommerce order.
     * @param int       $subscription_id Local subscription ID.
     * @return bool True when the order owns the subscription relationship.
     */
    private function orderContainsSubscription(\WC_Order $order, int $subscription_id): bool
    {
        return $subscription_id > 0
            && in_array(
                $subscription_id,
                PaymentMetaNormalizer::findSubscriptionIdsForOrder($order->get_id()),
                true
            );
    }

    /**
     * Validate the order referenced as the pending Paddle renewal invoice.
     *
     * @param mixed $order           Order-like value.
     * @param int   $subscription_id Local subscription ID.
     * @return bool True only for an unpaid Paddle renewal owned by the subscription.
     */
    private function isValidPendingPaddleRenewalOrder($order, int $subscription_id): bool
    {
        return $order instanceof \WC_Order
            && $order->has_status(['pending', 'on-hold', 'failed'])
            && $this->id === $order->get_payment_method()
            && 'yes' === (string) $order->get_meta('_is_renewal_order', true)
            && $this->orderContainsSubscription($order, $subscription_id);
    }

    /**
     * Verify a transaction's Paddle subscription against local gateway scope.
     *
     * @param int   $subscription_id Local subscription ID.
     * @param array $payload         Paddle transaction payload.
     * @return bool True when the remote subscription IDs match exactly.
     */
    private function payloadMatchesPaddleSubscription(int $subscription_id, array $payload): bool
    {
        $payload_subscription_id = (string) ($payload['subscription_id'] ?? '');
        $stored_subscription_id  = (string) get_post_meta(
            $subscription_id,
            self::META_PADDLE_SUBSCRIPTION_ID,
            true
        );

        $subscription = arraysubs_get_subscription($subscription_id);

        return $subscription instanceof \WP_Post
            && 'arraysubs_data' === $subscription->post_type
            && $this->id === (string) get_post_meta($subscription_id, '_payment_gateway', true)
            && '' !== $payload_subscription_id
            && '' !== $stored_subscription_id
            && hash_equals($stored_subscription_id, $payload_subscription_id)
            && $subscription_id === $this->findSubscriptionByPaddleId($payload_subscription_id);
    }

    /**
     * Find local orders carrying an exact Paddle transaction ID.
     *
     * @param string $transaction_id Paddle transaction ID.
     * @return \WC_Order[] Unique matching orders.
     */
    private function findOrdersByPaddleTransaction(string $transaction_id): array
    {
        if ('' === $transaction_id) {
            return [];
        }

        $meta_orders = wc_get_orders([
            'limit'          => 2,
            'return'         => 'objects',
            'payment_method' => $this->id,
            'meta_key'       => '_paddle_transaction_id', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
            'meta_value'     => $transaction_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
        ]);

        $transaction_orders = wc_get_orders([
            'limit'          => 2,
            'return'         => 'objects',
            'payment_method' => $this->id,
            'transaction_id' => $transaction_id,
        ]);
        $orders             = [];

        foreach (array_merge($meta_orders, $transaction_orders) as $order) {
            if ($order instanceof \WC_Order) {
                $orders[$order->get_id()] = $order;
            }
        }

        return array_values($orders);
    }
}
