<?php

/**
 * Paddle Plan Switch Finalization Trait
 *
 * Split from PaddleGateway.php — verbatim method moves only, no logic changes.
 *
 * @package ArraySubs\Features\AutomaticPayments\Gateways\Paddle\Traits
 */

namespace ArraySubs\Features\AutomaticPayments\Gateways\Paddle\Traits;

defined('ABSPATH') || exit;

use ArraySubs\Features\PlanSwitching\Services\PlanManager;
use ArraySubs\Supports\ActionScheduler;
use ArraySubs\Supports\GatewayMetaStore;

trait PaddlePlanSwitchFinalizationTrait
{
    /**
     * Fail closed for Paddle switches that have no authenticated payment order.
     *
     * Deferred and zero-charge switches need their own provider-specific
     * contract and recovery protocol. Until that exists, allowing core to
     * mutate only the local plan would silently leave Paddle billing the old
     * price. Other gateways retain the current filter result unchanged.
     *
     * @param mixed $result       Current filter result.
     * @param mixed $subscription Source subscription post.
     * @param array $context      Server-owned switch context.
     * @return true|\WP_Error Current success or a safe Paddle rejection.
     */
    public function prepareUnpaidPlanSwitchMutation(
        $result,
        $subscription,
        array $context
    ) {
        if (is_wp_error($result)) {
            return $result;
        }

        if (! $subscription instanceof \WP_Post) {
            return new \WP_Error(
                'paddle_plan_switch_subscription_invalid',
                __('The Paddle subscription could not be verified for this switch.', 'arraysubs')
            );
        }

        $subscription_id = (int) $subscription->ID;
        $gateway = sanitize_key((string) get_post_meta(
            $subscription_id,
            '_payment_gateway',
            true
        ));
        $remote_subscription_id = trim((string) get_post_meta(
            $subscription_id,
            self::META_PADDLE_SUBSCRIPTION_ID,
            true
        ));
        if ('' === $remote_subscription_id && ! hash_equals($this->id, $gateway)) {
            return $result;
        }

        if (
            $subscription_id !== (int) ($context['subscription_id'] ?? 0)
            || ! hash_equals($this->id, sanitize_key((string) ($context['billing_gateway'] ?? '')))
            || empty($context['requires_gateway_approval'])
            || ! hash_equals($this->id, $gateway)
            || 1 !== preg_match('/^sub_[A-Za-z0-9_-]+$/D', $remote_subscription_id)
            || GatewayMetaStore::isDetached($subscription_id)
            || ! in_array(
                (string) ($context['mode'] ?? ''),
                ['deferred', 'immediate_no_payment'],
                true
            )
        ) {
            return new \WP_Error(
                'paddle_plan_switch_context_invalid',
                __('The Paddle plan-switch request could not be authenticated.', 'arraysubs')
            );
        }

        // A switch with no payable balance is a downgrade, a same-price change, or
        // a deferred move. Paddle handles all three through a subscription update
        // with `do_not_bill`, so refusing them outright made downgrades
        // impossible — the plan change customers most often want instead of
        // cancelling.
        $target = $this->resolvePaddleSwitchTargetPrice($subscription_id, $context);

        if (is_wp_error($target)) {
            return $target;
        }

        $patched = $this->patchPaddleSubscriptionItems(
            $remote_subscription_id,
            (string) $target,
            max(1, (int) ($context['quantity'] ?? 1)),
            // Nothing is charged now: that is what an unpaid switch means. Paddle
            // applies the new price from the next billing date.
            'do_not_bill'
        );

        if (is_wp_error($patched)) {
            return $patched;
        }

        if (! $this->persistCanonicalGatewayMeta(
            $subscription_id,
            [self::META_PADDLE_PRICE_ID => (string) $target]
        )) {
            return new \WP_Error(
                'paddle_plan_switch_binding_failed',
                __('Paddle now holds the new plan but the change could not be recorded locally.', 'arraysubs')
            );
        }

        $this->addSubscriptionPrivateNote(
            $subscription_id,
            sprintf(
                /* translators: %s: Paddle price ID */
                __('Paddle subscription moved to price %s with no charge; the new amount applies from the next billing date.', 'arraysubs'),
                (string) $target
            )
        );

        return true;
    }

    /**
     * Approve checkout creation only after the frozen Paddle agreement is exact.
     *
     * Core defaults remote-managed orders to denied. This callback changes that
     * result to true only while the signed order, local subscription binding,
     * target catalogue objects, and current remote agreement all match.
     *
     * @param mixed      $result       Current provider approval.
     * @param \WC_Order  $order        Fresh plan-switch order.
     * @param mixed      $subscription Fresh linked subscription.
     * @param array      $contract     Authenticated core contract.
     * @return true|\WP_Error Unchanged result for other gateways, otherwise strict approval.
     */
    public function preparePlanSwitchOrderPayment(
        $result,
        \WC_Order $order,
        $subscription,
        array $contract
    ) {
        if (is_wp_error($result)) {
            return $result;
        }

        if (! $this->paddlePlanSwitchContractNeedsHandling($subscription, $contract)) {
            return $result;
        }

        if (! $this->paddlePlanSwitchCoreContractMatches($order, $subscription, $contract)) {
            return new \WP_Error(
                'paddle_plan_switch_payment_contract_invalid',
                __('The Paddle plan-switch payment contract could not be authenticated.', 'arraysubs')
            );
        }

        $context = $this->getPaddlePlanSwitchContext($order, true);
        if (
            empty($context['valid'])
            || (int) $subscription->ID !== (int) ($context['subscription_id'] ?? 0)
            || $contract !== (array) ($context['contract'] ?? [])
            || ! $this->paddlePlanSwitchProviderContextIsCurrent($order, $context)
        ) {
            return new \WP_Error(
                'paddle_plan_switch_payment_not_ready',
                __('The current Paddle agreement is not ready for this plan-switch payment.', 'arraysubs')
            );
        }

        return true;
    }

    /**
     * Prepare Paddle's recurring agreement before core commits a paid switch.
     *
     * @param mixed      $result       Current filter result.
     * @param \WC_Order  $order        Paid plan-switch order.
     * @param mixed      $subscription Subscription post supplied by core.
     * @param array      $contract     Authenticated core switch contract.
     * @return true|\WP_Error Unchanged success for other gateways, or a safe failure.
     */
    public function preparePlanSwitchOrderFinalization(
        $result,
        \WC_Order $order,
        $subscription,
        array $contract
    ) {
        if (is_wp_error($result)) {
            return $result;
        }

        if (! $this->paddlePlanSwitchContractNeedsHandling($subscription, $contract)) {
            return $result;
        }

        if (! $this->paddlePlanSwitchCoreContractMatches($order, $subscription, $contract)) {
            return new \WP_Error(
                'paddle_plan_switch_prerequisite_failed',
                __('The Paddle plan switch is not ready to finalize.', 'arraysubs')
            );
        }

        $context = $this->getPaddlePlanSwitchContext($order, false);
        $transaction_id = trim((string) $order->get_meta('_paddle_transaction_id', true));
        $paid_transaction_id = trim((string) $order->get_transaction_id());
        if (
            ! $subscription instanceof \WP_Post
            || empty($context['valid'])
            || (int) $subscription->ID !== (int) ($context['subscription_id'] ?? 0)
            || $contract !== (array) ($context['contract'] ?? [])
            || 1 !== preg_match('/^txn_[A-Za-z0-9_-]+$/D', $transaction_id)
            || ! hash_equals($transaction_id, $paid_transaction_id)
        ) {
            return new \WP_Error(
                'paddle_plan_switch_contract_invalid',
                __('The Paddle plan-switch contract could not be authenticated.', 'arraysubs')
            );
        }

        return $this->prepareLockedPaddlePlanSwitchOrderFinalization(
            $order->get_id(),
            (int) $subscription->ID,
            $contract,
            $transaction_id
        );
    }

    /**
     * Verify refund state and align Paddle while every shared order lock is held.
     *
     * Core owns the canonical refund, subscription, and payment lock scope
     * before invoking this filter and retains it through local finalization.
     * This makes the final refund-list snapshot, provider mutation, and durable
     * local commit one serialized decision with signed refund webhooks.
     *
     * @param int    $order_id       Exact paid plan-switch order ID.
     * @param int    $subscription_id Authenticated source subscription ID.
     * @param array  $contract        Authenticated frozen core contract.
     * @param string $transaction_id  Exact paid Paddle transaction ID.
     * @return true|\WP_Error Safe provider preparation result.
     */
    private function prepareLockedPaddlePlanSwitchOrderFinalization(
        int $order_id,
        int $subscription_id,
        array $contract,
        string $transaction_id
    ) {
        if (
            ! $this->ownsPaddlePlanSwitchRefundLocks(
                $this->reloadOrder($order_id),
                $contract
            )
            || ! ActionScheduler::ownsLock(
                ActionScheduler::HOOK_SUBSCRIPTION_MUTATION,
                [$subscription_id],
                HOUR_IN_SECONDS
            )
            || ! ActionScheduler::ownsLock(
                ActionScheduler::HOOK_GATEWAY_ORDER_PAYMENT,
                [$order_id],
                HOUR_IN_SECONDS
            )
        ) {
            return new \WP_Error(
                'paddle_plan_switch_lock_ownership_lost',
                __('The Paddle plan-switch state is not fully serialized. Please retry.', 'arraysubs')
            );
        }

        $order = $this->reloadOrder($order_id);
        clean_post_cache($subscription_id);
        wp_cache_delete($subscription_id, 'post_meta');
        $subscription = arraysubs_get_subscription($subscription_id);
        $context = $order instanceof \WC_Order
            ? $this->getPaddlePlanSwitchContext($order, false)
            : [];
        if (
            ! $order instanceof \WC_Order
            || ! $subscription instanceof \WP_Post
            || ! $this->paddlePlanSwitchCoreContractMatches(
                $order,
                $subscription,
                $contract
            )
            || empty($context['valid'])
            || $subscription_id !== (int) ($context['subscription_id'] ?? 0)
            || $contract !== (array) ($context['contract'] ?? [])
            || ! hash_equals(
                $transaction_id,
                trim((string) $order->get_meta('_paddle_transaction_id', true))
            )
            || ! hash_equals(
                $transaction_id,
                trim((string) $order->get_transaction_id())
            )
        ) {
            return new \WP_Error(
                'paddle_plan_switch_contract_changed',
                __('The Paddle plan-switch contract changed while finalization was being serialized.', 'arraysubs')
            );
        }

        $transaction_orders = $this->findOrdersByPaddleTransaction($transaction_id);
        if (
            1 !== count($transaction_orders)
            || (int) $transaction_orders[0]->get_id() !== $order_id
        ) {
            return new \WP_Error(
                'paddle_plan_switch_transaction_ambiguous',
                __('The Paddle plan-switch transaction is not uniquely linked to this order.', 'arraysubs')
            );
        }

        $transaction = $this->getApi()->getTransaction($transaction_id);
        if (
            is_wp_error($transaction)
            || ! is_array($transaction)
            || ! $this->paddlePlanSwitchCompletedEvidenceMatches(
                $order,
                $transaction,
                $context,
                $transaction_id
            )
        ) {
            return new \WP_Error(
                'paddle_plan_switch_payment_unverified',
                __('Paddle has not confirmed the exact plan-switch payment.', 'arraysubs')
            );
        }

        $refund = $this->reconcilePaddlePlanSwitchRefunds(
            $order,
            $context,
            $transaction
        );
        $order = $this->reloadOrder($order_id);
        if (! $order instanceof \WC_Order) {
            return new \WP_Error(
                'paddle_plan_switch_order_missing',
                __('The Paddle plan-switch order could not be reloaded.', 'arraysubs')
            );
        }

        $refund_state = (string) ($refund['state'] ?? 'error');
        if ('pending' === $refund_state) {
            return new \WP_Error(
                'paddle_plan_switch_refund_pending',
                __('Paddle is reviewing a full refund for this plan-switch charge. The target plan will not be applied.', 'arraysubs')
            );
        }

        if ('approved' === $refund_state) {
            $remote_disposition = $this->getPaddlePlanSwitchRemoteDisposition($context);
            if (
                'target' === $remote_disposition
                && empty($context['remote_aligned'])
            ) {
                $alignment = $this->alignPaddlePlanSwitchRemoteSubscription(
                    $order,
                    $context
                );
                $order = $this->reloadOrder($order->get_id());
                $context = $order instanceof \WC_Order
                    ? $this->getPaddlePlanSwitchContext($order, false, true)
                    : [];
                if (
                    is_wp_error($alignment)
                    || empty($context['valid'])
                    || empty($context['remote_aligned'])
                ) {
                    return new \WP_Error(
                        'paddle_plan_switch_partial_finalization_unverified',
                        __('The authenticated Paddle target agreement could not be recorded locally.', 'arraysubs')
                    );
                }
            }

            if (
                $this->hasPaddlePlanSwitchFinalizationStages($order, $context)
                || ! empty($context['remote_aligned'])
            ) {
                if (
                    'yes' !== (string) $order->get_meta(
                        self::META_PADDLE_PLAN_SWITCH_REMOTE_ALIGNED,
                        true
                    )
                    || 'target' !== $remote_disposition
                ) {
                    return new \WP_Error(
                        'paddle_plan_switch_partial_finalization_unverified',
                        __('The partially finalized Paddle plan switch no longer matches its authenticated target agreement.', 'arraysubs')
                    );
                }

                // Core stage recovery is idempotent. Once the target recurring
                // agreement and exact contract are reverified, let core finish
                // its interrupted local stages. The outer recovery call then
                // records the already-approved refund as accounting-only.
                return true;
            }

            return new \WP_Error(
                'paddle_plan_switch_refund_approved',
                __('Paddle refunded this plan-switch charge. The target plan will not be applied by payment finalization.', 'arraysubs')
            );
        }

        if ('error' === $refund_state) {
            return new \WP_Error(
                'paddle_plan_switch_refund_unverified',
                __('The Paddle plan-switch refund state could not be verified safely.', 'arraysubs')
            );
        }

        if ($this->hasPaddlePlanSwitchLocalRefundState($order)) {
            return new \WP_Error(
                'paddle_plan_switch_refund_already_recorded',
                __('This plan-switch charge has already entered a protected refund workflow.', 'arraysubs')
            );
        }

        return $this->alignPaddlePlanSwitchRemoteSubscription($order, $context);
    }

    /**
     * Determine whether Paddle owns the recurring agreement for a switch.
     *
     * A residual remote binding is deliberately treated as Paddle-owned even
     * when canonical gateway meta is missing or conflicting. That malformed
     * state must fail closed instead of silently switching only the local plan.
     *
     * @param mixed $subscription Candidate subscription.
     * @param array $contract     Authenticated core contract or context.
     * @return bool True when Paddle must approve the mutation.
     */
    private function paddlePlanSwitchContractNeedsHandling(
        $subscription,
        array $contract
    ): bool {
        $subscription_id = $subscription instanceof \WP_Post
            ? (int) $subscription->ID
            : absint($contract['subscription_id'] ?? 0);
        $remote_subscription_id = $subscription_id > 0
            ? trim((string) get_post_meta(
                $subscription_id,
                self::META_PADDLE_SUBSCRIPTION_ID,
                true
            ))
            : '';

        return hash_equals(
            $this->id,
            sanitize_key((string) ($contract['billing_gateway'] ?? ''))
        ) || '' !== $remote_subscription_id;
    }

    /**
     * Validate core's gateway fields against the exact recurring binding.
     *
     * @param \WC_Order $order        Plan-switch payment order.
     * @param mixed     $subscription Linked subscription.
     * @param array     $contract     Authenticated core contract.
     * @return bool True only for the exact Paddle-owned payment contract.
     */
    private function paddlePlanSwitchCoreContractMatches(
        \WC_Order $order,
        $subscription,
        array $contract
    ): bool {
        if (! $subscription instanceof \WP_Post) {
            return false;
        }

        $subscription_id = (int) $subscription->ID;
        $remote_subscription_id = trim((string) get_post_meta(
            $subscription_id,
            self::META_PADDLE_SUBSCRIPTION_ID,
            true
        ));

        return $this->isPaddlePlanSwitchOrder($order)
            && absint($contract['subscription_id'] ?? 0) === $subscription_id
            && ! empty($contract['requires_gateway_approval'])
            && hash_equals(
                $this->id,
                sanitize_key((string) ($contract['billing_gateway'] ?? ''))
            )
            && hash_equals(
                $this->id,
                sanitize_key((string) ($contract['payment_method'] ?? ''))
            )
            && hash_equals($this->id, sanitize_key((string) $order->get_payment_method()))
            && hash_equals(
                $this->id,
                sanitize_key((string) get_post_meta($subscription_id, '_payment_gateway', true))
            )
            && 1 === preg_match('/^sub_[A-Za-z0-9_-]+$/D', $remote_subscription_id)
            && ! GatewayMetaStore::isDetached($subscription_id);
    }

    /**
     * Verify an exact completed one-time transaction for a signed switch.
     *
     * @param \WC_Order $order          Plan-switch order.
     * @param array     $transaction    Paddle transaction object or envelope.
     * @param array     $context        Authenticated plan-switch context.
     * @param string    $transaction_id Expected transaction ID.
     * @return bool True only when every payment field matches.
     */
    private function paddlePlanSwitchCompletedEvidenceMatches(
        \WC_Order $order,
        array $transaction,
        array $context,
        string $transaction_id
    ): bool {
        $transaction = is_array($transaction['data'] ?? null)
            ? $transaction['data']
            : $transaction;
        $custom = is_array($transaction['custom_data'] ?? null)
            ? $transaction['custom_data']
            : [];
        $currency = strtoupper((string) ($transaction['currency_code'] ?? ''));
        $origin = sanitize_key((string) ($transaction['origin'] ?? ''));
        $expected_gross = $this->formatAmountForPaddle(
            (string) $order->get_total(),
            $currency
        );
        $settlement = $this->getPaddlePlanSwitchSettlement(
            $transaction,
            $expected_gross,
            true
        );
        $expected_items = [
            [
                'priceId'  => (string) ($context['charge_price_id'] ?? ''),
                'quantity' => 1,
            ],
        ];
        $expected_items_hash = $this->getPaddleItemsHash($expected_items);
        $remote_items_hash = $this->getPaddleItemsHash(
            is_array($transaction['items'] ?? null) ? $transaction['items'] : []
        );
        $stored_items_hash = (string) $order->get_meta(
            self::META_PADDLE_CHECKOUT_ITEMS_HASH,
            true
        );

        return ! empty($context['valid'])
            && 1 === preg_match('/^txn_[A-Za-z0-9_-]+$/D', $transaction_id)
            && hash_equals($transaction_id, (string) ($transaction['id'] ?? ''))
            && 'completed' === sanitize_key((string) ($transaction['status'] ?? ''))
            && 'api' === $origin
            && 'automatic' === sanitize_key((string) ($transaction['collection_mode'] ?? ''))
            && $this->orderMatchesPaddleTransaction($order, $transaction_id)
            && empty($transaction['subscription_id'])
            && hash_equals(
                (string) ($context['remote_customer_id'] ?? ''),
                (string) ($transaction['customer_id'] ?? '')
            )
            && (int) ($custom['order_id'] ?? 0) === $order->get_id()
            && empty($custom['subscription_id'])
            && arraysubs_is_this_site_url((string) ($custom['site_url'] ?? ''))
            && hash_equals(
                $this->getCheckoutCreationKey($order->get_id(), 0),
                (string) ($custom['checkout_key'] ?? '')
            )
            && $this->paddlePlanSwitchCheckoutObjectMatches(
                $transaction,
                $order,
                0,
                $context
            )
            && hash_equals(strtoupper((string) $order->get_currency()), $currency)
            && ! empty($settlement['valid'])
            && '' !== $expected_items_hash
            && hash_equals($expected_items_hash, $remote_items_hash)
            && hash_equals($expected_items_hash, $stored_items_hash)
            && $this->paddlePlanSwitchTransactionChargeItemMatches(
                $transaction,
                $order,
                $context
            );
    }

    /**
     * Validate a failed one-time plan-switch transaction without entering the
     * subscription renewal or dunning path.
     *
     * @param \WC_Order $order          Exact plan-switch order.
     * @param array     $transaction    Failed transaction payload.
     * @param array     $context        Authenticated plan-switch context.
     * @param string    $transaction_id Expected transaction ID.
     * @return bool True only for the exact unpaid checkout object.
     */
    private function paddlePlanSwitchFailureEvidenceMatches(
        \WC_Order $order,
        array $transaction,
        array $context,
        string $transaction_id
    ): bool {
        $transaction = is_array($transaction['data'] ?? null)
            ? $transaction['data']
            : $transaction;
        $custom = is_array($transaction['custom_data'] ?? null)
            ? $transaction['custom_data']
            : [];
        $currency = strtoupper((string) ($transaction['currency_code'] ?? ''));
        $origin = sanitize_key((string) ($transaction['origin'] ?? ''));
        $expected_gross = $this->formatAmountForPaddle(
            (string) $order->get_total(),
            $currency
        );
        $settlement = $this->getPaddlePlanSwitchSettlement(
            $transaction,
            $expected_gross,
            false
        );
        $expected_items_hash = $this->getPaddleItemsHash([
            [
                'priceId'  => (string) ($context['charge_price_id'] ?? ''),
                'quantity' => 1,
            ],
        ]);
        $remote_items_hash = $this->getPaddleItemsHash(
            is_array($transaction['items'] ?? null) ? $transaction['items'] : []
        );

        return ! empty($context['valid'])
            && 1 === preg_match('/^txn_[A-Za-z0-9_-]+$/D', $transaction_id)
            && hash_equals($transaction_id, (string) ($transaction['id'] ?? ''))
            // Paddle documents one-time API checkout payment failures as
            // remaining ready. past_due belongs to subscription dunning and
            // would not be reopenable under this one-time switch contract.
            && 'ready' === sanitize_key((string) ($transaction['status'] ?? ''))
            && 'api' === $origin
            && 'automatic' === sanitize_key((string) ($transaction['collection_mode'] ?? ''))
            && $this->orderMatchesPaddleTransaction($order, $transaction_id)
            && ! $order->is_paid()
            && empty($transaction['subscription_id'])
            && hash_equals(
                (string) ($context['remote_customer_id'] ?? ''),
                (string) ($transaction['customer_id'] ?? '')
            )
            && (int) ($custom['order_id'] ?? 0) === $order->get_id()
            && empty($custom['subscription_id'])
            && arraysubs_is_this_site_url((string) ($custom['site_url'] ?? ''))
            && hash_equals(
                $this->getCheckoutCreationKey($order->get_id(), 0),
                (string) ($custom['checkout_key'] ?? '')
            )
            && $this->paddlePlanSwitchCheckoutObjectMatches(
                $transaction,
                $order,
                0,
                $context
            )
            && hash_equals(strtoupper((string) $order->get_currency()), $currency)
            && ! empty($settlement['valid'])
            && '' !== $expected_items_hash
            && hash_equals($expected_items_hash, $remote_items_hash)
            && hash_equals(
                $expected_items_hash,
                (string) $order->get_meta(self::META_PADDLE_CHECKOUT_ITEMS_HASH, true)
            )
            && $this->paddlePlanSwitchTransactionChargeItemMatches(
                $transaction,
                $order,
                $context
            );
    }

    /**
     * Authenticate the immutable one-time price snapshot on a transaction.
     *
     * @param array     $transaction Paddle transaction object.
     * @param \WC_Order $order       Exact signed plan-switch order.
     * @param array     $context     Authenticated provider context.
     * @return bool True only for the committed fixed-gross price and quantity.
     */
    private function paddlePlanSwitchTransactionChargeItemMatches(
        array $transaction,
        \WC_Order $order,
        array $context
    ): bool {
        $items = is_array($transaction['items'] ?? null)
            ? $transaction['items']
            : [];
        if (1 !== count($items) || ! is_array($items[0])) {
            return false;
        }

        $price = is_array($items[0]['price'] ?? null)
            ? $items[0]['price']
            : [];
        $line_items = is_array($transaction['details']['line_items'] ?? null)
            ? $transaction['details']['line_items']
            : [];
        if (1 !== count($line_items) || ! is_array($line_items[0])) {
            return false;
        }

        $line_totals = is_array($line_items[0]['totals'] ?? null)
            ? $line_items[0]['totals']
            : [];
        $line_subtotal = $this->getStrictPaddleMinorAmount(
            $line_totals['subtotal'] ?? null
        );
        $line_tax = $this->getStrictPaddleMinorAmount($line_totals['tax'] ?? null);
        $line_discount = $this->getStrictPaddleMinorAmount(
            $line_totals['discount'] ?? null
        );
        $line_total = $this->getStrictPaddleMinorAmount(
            $line_totals['total'] ?? null
        );
        $contract = $this->buildPaddlePlanSwitchChargePriceContract(
            $order,
            $context
        );
        $fingerprint = ! empty($contract)
            ? hash('sha256', (string) wp_json_encode($contract))
            : '';

        return 1 === $this->getStrictPositiveInteger($items[0]['quantity'] ?? null)
            && 1 === $this->getStrictPositiveInteger($line_items[0]['quantity'] ?? null)
            && hash_equals(
                (string) ($context['charge_price_id'] ?? ''),
                (string) ($line_items[0]['price_id'] ?? '')
            )
            && null !== $line_subtotal
            && null !== $line_tax
            && 0 === $line_discount
            && null !== $line_total
            && $line_subtotal <= PHP_INT_MAX - $line_tax
            && $line_subtotal + $line_tax === $line_total
            && '' !== $fingerprint
            && hash_equals((string) $contract['amount'], (string) $line_total)
            && $this->paddlePlanSwitchChargePriceMatches(
                $price,
                (string) ($context['charge_price_id'] ?? ''),
                $fingerprint,
                $contract
            );
    }

    /**
     * Acknowledge one exact failed switch checkout idempotently.
     *
     * @param \WC_Order $order          Plan-switch order.
     * @param array     $payload        Signed webhook transaction payload.
     * @param string    $transaction_id Transaction ID.
     * @return array{success: bool, message: string}
     */
    private function acknowledgeFailedPaddlePlanSwitch(
        \WC_Order $order,
        array $payload,
        string $transaction_id
    ): array {
        $context = $this->getPaddlePlanSwitchContext($order, false);
        $provider_transaction = $this->getApi()->getTransaction($transaction_id);

        // Paddle does not guarantee webhook delivery order. Once the exact
        // transaction is authoritatively completed and the switch is fully
        // processed, an older payment_failed delivery is terminally stale.
        if (
            $order->is_paid()
            && PlanManager::isProrationOrderFinalized($order)
            && ! empty($context['valid'])
            && ! is_wp_error($provider_transaction)
            && is_array($provider_transaction)
            && $this->paddlePlanSwitchCompletedEvidenceMatches(
                $order,
                $provider_transaction,
                $context,
                $transaction_id
            )
        ) {
            return ['success' => true, 'message' => 'Stale failed Paddle plan-switch event acknowledged.'];
        }

        if (
            empty($context['valid'])
            || ! $this->paddlePlanSwitchFailureEvidenceMatches(
                $order,
                $payload,
                $context,
                $transaction_id
            )
            || is_wp_error($provider_transaction)
            || ! is_array($provider_transaction)
            || ! $this->paddlePlanSwitchFailureEvidenceMatches(
                $order,
                $provider_transaction,
                $context,
                $transaction_id
            )
            || ! $this->paddlePlanSwitchTransactionCopiesMatch(
                $payload,
                $provider_transaction,
                $order
            )
        ) {
            return ['success' => false, 'message' => 'Paddle plan-switch failure evidence is invalid.'];
        }

        $stored = (string) $order->get_meta(
            self::META_PADDLE_PLAN_SWITCH_FAILED_TRANSACTION_ID,
            true
        );
        if ('' !== $stored && ! hash_equals($stored, $transaction_id)) {
            return ['success' => false, 'message' => 'A different Paddle plan-switch failure is already recorded.'];
        }

        if ('' === $stored) {
            $this->persistOrderGatewayMeta(
                $order,
                [self::META_PADDLE_PLAN_SWITCH_FAILED_TRANSACTION_ID => $transaction_id]
            );
            $fresh_order = $this->reloadOrder($order->get_id());
            if (
                ! $fresh_order instanceof \WC_Order
                || ! hash_equals(
                    $transaction_id,
                    (string) $fresh_order->get_meta(
                        self::META_PADDLE_PLAN_SWITCH_FAILED_TRANSACTION_ID,
                        true
                    )
                )
            ) {
                return ['success' => false, 'message' => 'Paddle plan-switch failure could not be recorded.'];
            }
        }

        return ['success' => true, 'message' => 'Failed Paddle plan-switch checkout acknowledged.'];
    }

    /**
     * Replace the existing Paddle subscription item after exact payment proof.
     *
     * The PATCH is idempotent in intent. If its response is lost, the
     * authoritative GET accepts only the exact target state and repairs the
     * remaining local markers without creating a second subscription.
     *
     * @param \WC_Order $order   Paid plan-switch order.
     * @param array     $context Authenticated plan-switch context.
     * @return true|\WP_Error True when remote and local provider bindings agree.
     */
    private function alignPaddlePlanSwitchRemoteSubscription(
        \WC_Order $order,
        array $context
    ) {
        if (empty($context['valid'])) {
            return new \WP_Error(
                'paddle_plan_switch_context_invalid',
                __('The Paddle plan-switch context is invalid.', 'arraysubs')
            );
        }

        $subscription_id = (int) ($context['subscription_id'] ?? 0);
        $remote_subscription_id = (string) ($context['remote_subscription_id'] ?? '');
        $remote_customer_id = (string) ($context['remote_customer_id'] ?? '');
        $currency = (string) ($context['currency'] ?? '');
        $old_price_id = (string) ($context['old_price_id'] ?? '');
        $old_product_id = (string) ($context['old_product_id'] ?? '');
        $target_price_id = (string) ($context['target_price_id'] ?? '');
        $old_quantity = (int) ($context['contract']['old_plan']['quantity'] ?? 0);
        $target_quantity = (int) ($context['quantity'] ?? 0);
        $next_billed_at = (string) ($context['next_billed_at'] ?? '');
        $target_next_billed_at = (string) ($context['target_next_billed_at'] ?? '');

        $old_price = $this->getApi()->getPrice($old_price_id);
        if (
            is_wp_error($old_price)
            || ! $this->paddlePlanSwitchRecurringPriceMatchesPlan(
                (array) $old_price,
                $old_price_id,
                $old_product_id,
                (array) ($context['contract']['old_plan'] ?? []),
                $currency
            )
        ) {
            return new \WP_Error(
                'paddle_plan_switch_source_invalid',
                __('The Paddle source price is no longer valid.', 'arraysubs')
            );
        }

        $target_price = $this->getApi()->getPrice($target_price_id);
        if (
            is_wp_error($target_price)
            || ! $this->paddlePlanSwitchTargetPriceMatchesContract(
                (array) $target_price,
                $target_price_id,
                (string) ($context['target_product_id'] ?? ''),
                (array) ($context['contract'] ?? [])
            )
        ) {
            return new \WP_Error(
                'paddle_plan_switch_target_invalid',
                __('The Paddle target price is no longer valid.', 'arraysubs')
            );
        }

        $remote = $this->getApi()->getSubscription($remote_subscription_id);
        if (is_wp_error($remote) || ! is_array($remote)) {
            return new \WP_Error(
                'paddle_plan_switch_subscription_unavailable',
                __('The Paddle subscription could not be verified.', 'arraysubs')
            );
        }

        $old_matches = $this->paddlePlanSwitchRemoteSubscriptionMatches(
            $remote,
            $remote_subscription_id,
            $remote_customer_id,
            $currency,
            $old_price_id,
            $old_quantity,
            (array) $old_price
        );
        $target_matches = $this->paddlePlanSwitchRemoteSubscriptionMatches(
            $remote,
            $remote_subscription_id,
            $remote_customer_id,
            $currency,
            $target_price_id,
            $target_quantity,
            (array) $target_price
        );
        $remote_next_billed_at = (string) ($remote['next_billed_at'] ?? '');
        if (
            (! $old_matches && ! $target_matches)
            || ($old_matches && strtotime($next_billed_at) !== strtotime($remote_next_billed_at))
            || ($target_matches && strtotime($target_next_billed_at) !== strtotime($remote_next_billed_at))
        ) {
            return new \WP_Error(
                'paddle_plan_switch_remote_conflict',
                __('The Paddle subscription changed before the plan switch could finish.', 'arraysubs')
            );
        }

        if (
            $old_matches
            && ! $this->paddlePlanSwitchProviderMutationWindowOpen($context)
        ) {
            return new \WP_Error(
                'paddle_plan_switch_provider_window_closed',
                __('The safe Paddle recurring-plan update window has closed. Automatic alignment was stopped for refund recovery.', 'arraysubs')
            );
        }

        if ($old_matches) {
            $updated = $this->getApi()->updateSubscription(
                $remote_subscription_id,
                [
                    'items' => [
                        [
                            'price_id' => $target_price_id,
                            'quantity' => $target_quantity,
                        ],
                    ],
                    'proration_billing_mode' => 'do_not_bill',
                    'next_billed_at' => $target_next_billed_at,
                ]
            );

            // A mutation response may be lost after Paddle committed it. Do
            // not retry the PATCH here; reconcile through an authoritative
            // GET. The mutation response itself is never accepted as proof.
        }

        $remote = $this->getApi()->getSubscription($remote_subscription_id);
        if (
            is_wp_error($remote)
            || ! is_array($remote)
            || ! $this->paddlePlanSwitchRemoteSubscriptionMatches(
                $remote,
                $remote_subscription_id,
                $remote_customer_id,
                $currency,
                $target_price_id,
                $target_quantity,
                (array) $target_price
            )
            || strtotime($target_next_billed_at) !== strtotime((string) ($remote['next_billed_at'] ?? ''))
        ) {
            return new \WP_Error(
                'paddle_plan_switch_alignment_failed',
                __('Paddle did not confirm the target recurring plan.', 'arraysubs')
            );
        }

        $gateway_context = GatewayMetaStore::captureContext($subscription_id);
        if (is_wp_error($gateway_context)) {
            return new \WP_Error(
                'paddle_plan_switch_local_context_unavailable',
                __('The local Paddle binding could not be verified.', 'arraysubs')
            );
        }

        $stored_gateway = sanitize_key((string) ($gateway_context['_payment_gateway']['value'] ?? ''));
        $stored_remote_subscription = (string) (
            $gateway_context[self::META_PADDLE_SUBSCRIPTION_ID]['value']
            ?? ''
        );
        $stored_customer = (string) ($gateway_context['_gateway_customer_id']['value'] ?? '');
        $stored_price = (string) ($gateway_context[self::META_PADDLE_PRICE_ID]['value'] ?? '');
        if (
            ! hash_equals($this->id, $stored_gateway)
            || ! hash_equals($remote_subscription_id, $stored_remote_subscription)
            || ! hash_equals($remote_customer_id, $stored_customer)
            || (! hash_equals($old_price_id, $stored_price) && ! hash_equals($target_price_id, $stored_price))
        ) {
            return new \WP_Error(
                'paddle_plan_switch_local_context_conflict',
                __('The local Paddle binding changed before the plan switch could finish.', 'arraysubs')
            );
        }

        if (! hash_equals($target_price_id, $stored_price)) {
            $committed = GatewayMetaStore::compareAndMutate(
                $subscription_id,
                $gateway_context,
                [self::META_PADDLE_PRICE_ID => $target_price_id]
            );
            if (is_wp_error($committed)) {
                return new \WP_Error(
                    'paddle_plan_switch_local_alignment_failed',
                    __('The target Paddle price could not be saved locally.', 'arraysubs')
                );
            }
        }

        clean_post_cache($subscription_id);
        wp_cache_delete($subscription_id, 'post_meta');
        if (! hash_equals(
            $target_price_id,
            (string) get_post_meta($subscription_id, self::META_PADDLE_PRICE_ID, true)
        )) {
            return new \WP_Error(
                'paddle_plan_switch_local_alignment_unverified',
                __('The target Paddle price could not be verified locally.', 'arraysubs')
            );
        }

        $this->persistOrderGatewayMeta(
            $order,
            [self::META_PADDLE_PLAN_SWITCH_REMOTE_ALIGNED => 'yes']
        );
        $fresh_order = $this->reloadOrder($order->get_id());
        if (
            ! $fresh_order instanceof \WC_Order
            || 'yes' !== (string) $fresh_order->get_meta(
                self::META_PADDLE_PLAN_SWITCH_REMOTE_ALIGNED,
                true
            )
        ) {
            return new \WP_Error(
                'paddle_plan_switch_alignment_marker_failed',
                __('The confirmed Paddle plan switch could not be recorded locally.', 'arraysubs')
            );
        }

        return true;
    }

    /**
     * Validate the exact one-item Paddle subscription state.
     *
     * @param array  $remote_subscription Remote subscription object.
     * @param string $subscription_id     Expected Paddle subscription ID.
     * @param string $customer_id         Expected Paddle customer ID.
     * @param string $currency            Expected currency.
     * @param string $price_id            Expected recurring price ID.
     * @param int    $quantity            Expected quantity.
     * @param array  $expected_price       Independently fetched price copy.
     * @param array  $allowed_statuses     Exact subscription statuses allowed.
     * @return bool
     */
    private function paddlePlanSwitchRemoteSubscriptionMatches(
        array $remote_subscription,
        string $subscription_id,
        string $customer_id,
        string $currency,
        string $price_id,
        int $quantity,
        array $expected_price = [],
        array $allowed_statuses = ['active']
    ): bool {
        $items = is_array($remote_subscription['items'] ?? null)
            ? $remote_subscription['items']
            : [];
        if (1 !== count($items) || ! is_array($items[0])) {
            return false;
        }

        $price = is_array($items[0]['price'] ?? null) ? $items[0]['price'] : [];
        $item_price_id = trim((string) ($price['id'] ?? $items[0]['price_id'] ?? ''));
        $item_quantity = $this->getStrictPositiveInteger($items[0]['quantity'] ?? null);
        $status = sanitize_key((string) ($remote_subscription['status'] ?? ''));
        $remote_currency = strtoupper((string) ($remote_subscription['currency_code'] ?? ''));
        $collection_mode = sanitize_key((string) ($remote_subscription['collection_mode'] ?? ''));

        return hash_equals($subscription_id, (string) ($remote_subscription['id'] ?? ''))
            && hash_equals($customer_id, (string) ($remote_subscription['customer_id'] ?? ''))
            && hash_equals($currency, $remote_currency)
            && 'automatic' === $collection_mode
            // Positive-balance trial switches are deliberately rejected until
            // the local and Paddle trial schedules have a dedicated mutation
            // contract. Charging first while accepting trialing here could
            // shorten or duplicate a trial when the recurring item changes.
            && in_array($status, $allowed_statuses, true)
            && null === ($remote_subscription['scheduled_change'] ?? null)
            && hash_equals($price_id, $item_price_id)
            && $quantity > 0
            && $quantity === $item_quantity
            && (
                empty($expected_price)
                || $this->paddlePlanSwitchPriceCopiesMatch($price, $expected_price)
            );
    }

    /**
     * Compare immutable recurring-price fields from a subscription expansion
     * with an independent price read.
     *
     * @param array $embedded_price Price embedded in a subscription item.
     * @param array $provider_price Independently fetched Paddle price.
     * @return bool True when the billing contract is identical.
     */
    private function paddlePlanSwitchPriceCopiesMatch(
        array $embedded_price,
        array $provider_price
    ): bool {
        $embedded_unit = is_array($embedded_price['unit_price'] ?? null)
            ? $embedded_price['unit_price']
            : [];
        $provider_unit = is_array($provider_price['unit_price'] ?? null)
            ? $provider_price['unit_price']
            : [];
        $embedded_cycle = is_array($embedded_price['billing_cycle'] ?? null)
            ? $embedded_price['billing_cycle']
            : [];
        $provider_cycle = is_array($provider_price['billing_cycle'] ?? null)
            ? $provider_price['billing_cycle']
            : [];
        $embedded_trial = is_array($embedded_price['trial_period'] ?? null)
            ? $embedded_price['trial_period']
            : [];
        $provider_trial = is_array($provider_price['trial_period'] ?? null)
            ? $provider_price['trial_period']
            : [];

        return '' !== (string) ($provider_price['id'] ?? '')
            && hash_equals((string) ($provider_price['id'] ?? ''), (string) ($embedded_price['id'] ?? ''))
            && hash_equals(
                (string) ($provider_price['product_id'] ?? ''),
                (string) ($embedded_price['product_id'] ?? '')
            )
            && hash_equals(
                sanitize_key((string) ($provider_price['status'] ?? '')),
                sanitize_key((string) ($embedded_price['status'] ?? ''))
            )
            && hash_equals((string) ($provider_unit['amount'] ?? ''), (string) ($embedded_unit['amount'] ?? ''))
            && hash_equals(
                strtoupper((string) ($provider_unit['currency_code'] ?? '')),
                strtoupper((string) ($embedded_unit['currency_code'] ?? ''))
            )
            && hash_equals(
                sanitize_key((string) ($provider_cycle['interval'] ?? '')),
                sanitize_key((string) ($embedded_cycle['interval'] ?? ''))
            )
            && $this->getStrictPositiveInteger($provider_cycle['frequency'] ?? null)
                === $this->getStrictPositiveInteger($embedded_cycle['frequency'] ?? null)
            && $this->canonicalizePaddleJsonValue($provider_trial)
                === $this->canonicalizePaddleJsonValue($embedded_trial);
    }

    /**
     * Validate a provider recurring price against a signed plan snapshot.
     *
     * @param array  $price             Paddle price object.
     * @param string $price_id          Expected Paddle price ID.
     * @param string $remote_product_id Expected Paddle product ID.
     * @param array  $plan              Signed old or new plan snapshot.
     * @param string $currency          Signed order currency.
     * @return bool True only for the exact monetary and billing contract.
     */
    private function paddlePlanSwitchRecurringPriceMatchesPlan(
        array $price,
        string $price_id,
        string $remote_product_id,
        array $plan,
        string $currency
    ): bool {
        $unit_price = is_array($price['unit_price'] ?? null) ? $price['unit_price'] : [];
        $billing_cycle = is_array($price['billing_cycle'] ?? null) ? $price['billing_cycle'] : [];
        $amount = $this->formatAmountForPaddle((string) ($plan['price'] ?? ''), $currency);

        return 1 === preg_match('/^pri_[A-Za-z0-9_-]+$/D', $price_id)
            && 1 === preg_match('/^pro_[A-Za-z0-9_-]+$/D', $remote_product_id)
            && hash_equals($price_id, (string) ($price['id'] ?? ''))
            && hash_equals($remote_product_id, (string) ($price['product_id'] ?? ''))
            && in_array(sanitize_key((string) ($price['status'] ?? '')), ['active', 'archived'], true)
            && 1 === preg_match('/^[1-9][0-9]*$/D', $amount)
            && hash_equals($amount, (string) ($unit_price['amount'] ?? ''))
            && hash_equals($currency, strtoupper((string) ($unit_price['currency_code'] ?? '')))
            && hash_equals(
                sanitize_key((string) ($plan['billing_period'] ?? '')),
                sanitize_key((string) ($billing_cycle['interval'] ?? ''))
            )
            && (int) ($plan['billing_interval'] ?? 0) === $this->getStrictPositiveInteger(
                $billing_cycle['frequency'] ?? null
            );
    }
}
