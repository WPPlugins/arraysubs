<?php

/**
 * Plan Switch Compensation Refund Trait
 *
 * Split from PlanManager.php — verbatim method moves only, no logic changes.
 *
 * @package ArraySubs\Features\PlanSwitching\Services\Traits
 */

namespace ArraySubs\Features\PlanSwitching\Services\Traits;

defined('ABSPATH') || exit;


trait PlanSwitchCompensationRefundTrait
{
    /**
     * Safely abandon the current unpaid plan-switch order.
     *
     * The caller must hold the subscription mutation lock. The authenticated
     * order is cancelled only when it still owns the subscription's exact
     * pending-order claim. Repeated calls after cancellation or conditional
     * claim cleanup are successful no-ops.
     *
     * @param int    $subscription_id Subscription ID.
     * @param int    $order_id        Plan-switch order ID.
     * @param string $reason          Optional internal cancellation note.
     * @param string    $reason       Terminal release reason.
     * @return true|\WP_Error
     */
    public static function abandonPendingProrationOrder(
        int $subscription_id,
        int $order_id,
        string $reason = ''
    ) {
        if ($subscription_id <= 0 || $order_id <= 0) {
            return new \WP_Error(
                'invalid_plan_switch_order',
                __('The pending plan-switch payment is invalid.', 'arraysubs')
            );
        }

        $order = self::reloadOrder($order_id);
        if (!$order instanceof \WC_Order) {
            return new \WP_Error(
                'plan_switch_order_missing',
                __('The plan-switch order could not be reloaded.', 'arraysubs')
            );
        }

        $contract = self::getProrationOrderContract($order, true, false);
        if (is_wp_error($contract)) {
            return $contract;
        }

        $source_order_id = absint($contract['credit_source']['order_id'] ?? 0);
        if (!self::acquireProrationLifecycleLocks($order_id, $subscription_id, $source_order_id)) {
            return new \WP_Error(
                'plan_switch_abandonment_locked',
                __('The pending plan-switch settlement is already being updated.', 'arraysubs')
            );
        }

        try {
            $order = self::reloadOrder($order_id);
            if (!$order instanceof \WC_Order) {
                return new \WP_Error(
                    'plan_switch_order_missing',
                    __('The plan-switch order could not be reloaded.', 'arraysubs')
                );
            }
            $contract = self::getProrationOrderContract($order, true, false);
            if (is_wp_error($contract)) {
                return $contract;
            }

        if (absint($contract['subscription_id']) !== $subscription_id) {
            return new \WP_Error(
                'plan_switch_subscription_mismatch',
                __('The plan-switch payment does not belong to this subscription.', 'arraysubs')
            );
        }

        if (
            $order->get_meta('_arraysubs_switch_processed') === 'yes'
            || $order->is_paid()
            || $order->has_status(['processing', 'completed', self::CREDIT_ONLY_ORDER_STATUS, 'refunded'])
        ) {
            return new \WP_Error(
                'paid_plan_switch_order_cannot_be_abandoned',
                __('A paid plan-switch order cannot be abandoned.', 'arraysubs')
            );
        }

        if (!$order->has_status('cancelled')) {
            $reason = sanitize_text_field($reason);
            $order->update_status(
                'cancelled',
                $reason !== ''
                    ? $reason
                    : __('Plan-switch payment abandoned before provider checkout.', 'arraysubs')
            );

            $order = self::reloadOrder($order_id);
            if (!$order instanceof \WC_Order || !$order->has_status('cancelled')) {
                return new \WP_Error(
                    'plan_switch_order_cancel_failed',
                    __('The pending plan-switch payment could not be cancelled.', 'arraysubs')
                );
            }
        }

        $release_result = self::releaseProrationCreditReservation(
            $order,
            $contract,
            'abandoned'
        );
        if (is_wp_error($release_result)) {
            return $release_result;
        }
        if (!self::isProrationCreditReservationAbsent($order_id, $contract)) {
            return new \WP_Error(
                'plan_switch_credit_reservation_release_failed',
                __('The paid-cycle credit reservation could not be released.', 'arraysubs')
            );
        }

        self::clearPendingOrderClaim($subscription_id, $order_id);
        if (absint(get_post_meta($subscription_id, self::PENDING_ORDER_META, true)) === $order_id) {
            return new \WP_Error(
                'plan_switch_order_claim_clear_failed',
                __('The pending plan-switch payment claim could not be cleared.', 'arraysubs')
            );
        }

        return true;
        } finally {
            self::releaseProrationLifecycleLocks($order_id, $subscription_id, $source_order_id);
        }
    }

    /**
     * Record a provider-approved full compensation for a paid switch order.
     *
     * The caller must hold the subscription mutation lock and must pass the
     * exact paid transaction ID plus the authoritative provider refund ID. This
     * creates WooCommerce's local full-refund record without calling a gateway,
     * marks the signed order terminally compensated, and conditionally clears
     * only its own pending claim. It never mutates the subscription or fires
     * plan-switch completion, credit, or subscription-refund lifecycle events.
     *
     * @param int    $subscription_id    Subscription ID.
     * @param int    $order_id           Paid plan-switch order ID.
     * @param string $transaction_id     Exact paid provider transaction ID.
     * @param string $provider_refund_id Authoritative provider full-refund ID.
     * @param string $reason             Safe compensation reason.
     * @return true|\WP_Error
     */
    public static function compensatePaidProrationOrder(
        int $subscription_id,
        int $order_id,
        string $transaction_id,
        string $provider_refund_id,
        string $reason
    ) {
        if ($subscription_id <= 0 || $order_id <= 0) {
            return new \WP_Error(
                'invalid_plan_switch_order',
                __('The paid plan-switch order is invalid.', 'arraysubs')
            );
        }

        $transaction_id = sanitize_text_field($transaction_id);
        $provider_refund_id = sanitize_text_field($provider_refund_id);
        $reason = sanitize_text_field($reason);
        if ($transaction_id === '' || $provider_refund_id === '' || $reason === '') {
            return new \WP_Error(
                'invalid_plan_switch_compensation',
                __('The plan-switch compensation evidence is incomplete.', 'arraysubs')
            );
        }

        $order = self::reloadOrder($order_id);
        $contract = $order instanceof \WC_Order
            ? self::getProrationOrderContract($order, true, false, true)
            : new \WP_Error('plan_switch_order_missing');
        if (is_wp_error($contract)) {
            return $contract;
        }
        if (absint($contract['subscription_id'] ?? 0) !== $subscription_id) {
            return new \WP_Error(
                'plan_switch_subscription_mismatch',
                __('The plan-switch payment does not belong to this subscription.', 'arraysubs')
            );
        }

        $source_order_id = absint($contract['credit_source']['order_id'] ?? 0);
        if (!self::acquireProrationLifecycleLocks($order_id, $subscription_id, $source_order_id)) {
            return new \WP_Error(
                'plan_switch_compensation_locked',
                __('Another refund is already being processed for this plan-switch order.', 'arraysubs')
            );
        }

        try {
            return self::compensatePaidProrationOrderLocked(
                $subscription_id,
                $order_id,
                $transaction_id,
                $provider_refund_id,
                $reason
            );
        } finally {
            self::releaseProrationLifecycleLocks($order_id, $subscription_id, $source_order_id);
        }
    }

    /**
     * Reconcile compensation while this request owns the order refund lock.
     *
     * @param int    $subscription_id    Subscription ID.
     * @param int    $order_id           Paid plan-switch order ID.
     * @param string $transaction_id     Exact paid transaction ID.
     * @param string $provider_refund_id Authoritative provider refund ID.
     * @param string $reason             Safe compensation reason.
     * @return true|\WP_Error
     */
    private static function compensatePaidProrationOrderLocked(
        int $subscription_id,
        int $order_id,
        string $transaction_id,
        string $provider_refund_id,
        string $reason
    ) {

        $order = self::reloadOrder($order_id);
        if (!$order instanceof \WC_Order) {
            return new \WP_Error(
                'plan_switch_order_missing',
                __('The plan-switch order could not be reloaded.', 'arraysubs')
            );
        }

        $contract = self::getProrationOrderContract($order, true, false, true);
        if (is_wp_error($contract)) {
            return $contract;
        }

        if (absint($contract['subscription_id']) !== $subscription_id) {
            return new \WP_Error(
                'plan_switch_subscription_mismatch',
                __('The plan-switch payment does not belong to this subscription.', 'arraysubs')
            );
        }

        $contract_fingerprint = self::hashContractValue($contract);
        $recovery_contract = (string) get_post_meta(
            $subscription_id,
            '_arraysubs_last_plan_switch_contract',
            true
        );
        if (
            $order->get_meta('_arraysubs_switch_processed') === 'yes'
            || !self::hasNoFinalizationStages($order)
            || ($recovery_contract !== '' && hash_equals($contract_fingerprint, $recovery_contract))
        ) {
            return new \WP_Error(
                'plan_switch_already_finalized',
                __('A locally finalized plan switch cannot be compensated through this recovery path.', 'arraysubs')
            );
        }

        if (
            !($order->get_date_paid() instanceof \WC_DateTime)
            || !$order->has_status(['processing', 'completed', 'refunded'])
            || !hash_equals($transaction_id, (string) $order->get_transaction_id())
        ) {
            return new \WP_Error(
                'plan_switch_payment_evidence_mismatch',
                __('The paid plan-switch transaction could not be authenticated.', 'arraysubs')
            );
        }

        $existing_compensation = $order->get_meta(self::COMPENSATED_META, true);
        if (is_array($existing_compensation)) {
            $refund_id = absint($existing_compensation['refund_id'] ?? 0);
            if (
                !hash_equals($contract_fingerprint, (string) ($existing_compensation['contract_key'] ?? ''))
                || !hash_equals($provider_refund_id, (string) ($existing_compensation['provider_refund_id'] ?? ''))
                || !hash_equals($transaction_id, (string) ($existing_compensation['transaction_id'] ?? ''))
                || absint($existing_compensation['subscription_id'] ?? 0) !== $subscription_id
                || $refund_id <= 0
            ) {
                return new \WP_Error(
                    'plan_switch_compensation_mismatch',
                    __('This plan-switch order was compensated with different provider evidence.', 'arraysubs')
                );
            }

            $refund_error = self::validateProrationCompensationRefund(
                wc_get_order($refund_id),
                $order_id,
                $contract,
                $contract_fingerprint,
                $transaction_id,
                $provider_refund_id
            );
            if (is_wp_error($refund_error)) {
                return $refund_error;
            }

            if ($order->get_meta(self::COMPENSATION_PENDING_META, true) !== '') {
                $order->delete_meta_data(self::COMPENSATION_PENDING_META);
                $order->save();
            }

            $release_result = self::releaseProrationCreditReservation(
                $order,
                $contract,
                'compensated'
            );
            if (is_wp_error($release_result)) {
                return $release_result;
            }
            if (!self::isProrationCreditReservationAbsent($order_id, $contract)) {
                return new \WP_Error(
                    'plan_switch_credit_reservation_release_failed',
                    __('The paid-cycle credit reservation could not be released.', 'arraysubs')
                );
            }

            self::clearPendingOrderClaim($subscription_id, $order_id);
            if (absint(get_post_meta($subscription_id, self::PENDING_ORDER_META, true)) === $order_id) {
                return new \WP_Error(
                    'plan_switch_order_claim_clear_failed',
                    __('The pending plan-switch payment claim could not be cleared.', 'arraysubs')
                );
            }

            return true;
        }

        $pending_compensation = $order->get_meta(self::COMPENSATION_PENDING_META, true);
        if (
            $pending_compensation !== ''
            && (
                !is_array($pending_compensation)
                || absint($pending_compensation['subscription_id'] ?? 0) !== $subscription_id
                || !hash_equals($contract_fingerprint, (string) ($pending_compensation['contract_key'] ?? ''))
                || !hash_equals($transaction_id, (string) ($pending_compensation['transaction_id'] ?? ''))
                || !hash_equals($provider_refund_id, (string) ($pending_compensation['provider_refund_id'] ?? ''))
            )
        ) {
            return new \WP_Error(
                'plan_switch_compensation_mismatch',
                __('This plan-switch order has different pending compensation evidence.', 'arraysubs')
            );
        }

        $refund = self::findProrationCompensationRefund($order_id, $contract_fingerprint);
        if (!$refund instanceof \WC_Order_Refund) {
            $remaining_amount = self::normalizeContractAmount(
                $order->get_remaining_refund_amount(),
                absint($contract['price_decimals'])
            );
            if (!hash_equals((string) $contract['order_total'], $remaining_amount)) {
                return new \WP_Error(
                    'plan_switch_compensation_not_full',
                    __('Only an uncompensated full plan-switch payment can use this recovery path.', 'arraysubs')
                );
            }

            $order->update_meta_data(self::COMPENSATION_PENDING_META, [
                'subscription_id' => $subscription_id,
                'contract_key' => $contract_fingerprint,
                'transaction_id' => $transaction_id,
                'provider_refund_id' => $provider_refund_id,
            ]);
            $order->save();

            try {
                $refund = wc_create_refund([
                    'amount' => (float) $contract['order_total'],
                    'reason' => $reason,
                    'order_id' => $order_id,
                    'refund_payment' => false,
                    'restock_items' => false,
                    'arraysubs_plan_switch_compensation' => [
                        'contract_key' => $contract_fingerprint,
                        'transaction_id' => $transaction_id,
                        'provider_refund_id' => $provider_refund_id,
                    ],
                ]);
            } catch (\Throwable $throwable) {
                self::logInternalFailure(
                    'Paid plan-switch compensation record creation failed.',
                    $subscription_id,
                    $throwable
                );

                return new \WP_Error(
                    'plan_switch_compensation_refund_failed',
                    __('The local full-refund record could not be created.', 'arraysubs')
                );
            }

            if (is_wp_error($refund)) {
                return new \WP_Error(
                    'plan_switch_compensation_refund_failed',
                    __('The local full-refund record could not be created.', 'arraysubs')
                );
            }
        }

        $refund = wc_get_order($refund->get_id());
        $refund_error = self::validateProrationCompensationRefund(
            $refund,
            $order_id,
            $contract,
            $contract_fingerprint,
            $transaction_id,
            $provider_refund_id
        );
        if (is_wp_error($refund_error)) {
            return $refund_error;
        }

        $order = self::reloadOrder($order_id);
        if (!$order instanceof \WC_Order) {
            return new \WP_Error('plan_switch_order_missing', __('The plan-switch order could not be reloaded.', 'arraysubs'));
        }

        $order->update_meta_data(self::COMPENSATED_META, [
            'subscription_id' => $subscription_id,
            'contract_key' => $contract_fingerprint,
            'transaction_id' => $transaction_id,
            'provider_refund_id' => $provider_refund_id,
            'refund_id' => $refund->get_id(),
            'reason' => $reason,
            'compensated_at' => current_time('mysql', true),
        ]);
        $order->delete_meta_data(self::COMPENSATION_PENDING_META);
        $order->save();

        $order = self::reloadOrder($order_id);
        $stored = $order instanceof \WC_Order
            ? $order->get_meta(self::COMPENSATED_META, true)
            : [];
        if (
            !is_array($stored)
            || absint($stored['refund_id'] ?? 0) !== $refund->get_id()
            || !hash_equals($provider_refund_id, (string) ($stored['provider_refund_id'] ?? ''))
        ) {
            return new \WP_Error(
                'plan_switch_compensation_marker_failed',
                __('The plan-switch compensation marker could not be stored.', 'arraysubs')
            );
        }

        $release_result = self::releaseProrationCreditReservation(
            $order,
            $contract,
            'compensated'
        );
        if (is_wp_error($release_result)) {
            return $release_result;
        }
        if (!self::isProrationCreditReservationAbsent($order_id, $contract)) {
            return new \WP_Error(
                'plan_switch_credit_reservation_release_failed',
                __('The paid-cycle credit reservation could not be released.', 'arraysubs')
            );
        }

        self::clearPendingOrderClaim($subscription_id, $order_id);
        if (absint(get_post_meta($subscription_id, self::PENDING_ORDER_META, true)) === $order_id) {
            return new \WP_Error(
                'plan_switch_order_claim_clear_failed',
                __('The pending plan-switch payment claim could not be cleared.', 'arraysubs')
            );
        }

        return true;
    }

    /**
     * Mirror one provider-approved full refund after a switch was finalized.
     *
     * This is deliberately separate from compensation. The authenticated
     * target plan remains applied, no subscription lifecycle hooks are fired,
     * and WooCommerce is told not to call the gateway again. The exact provider
     * refund ID and paid transaction are persisted on both the refund and its
     * parent order so an interrupted request can safely resume exactly once.
     *
     * @param int    $subscription_id    Subscription ID from the signed contract.
     * @param int    $order_id           Finalized plan-switch order ID.
     * @param string $transaction_id     Exact paid provider transaction ID.
     * @param string $provider_refund_id Authoritative provider full-refund ID.
     * @param string $reason             Safe accounting reason.
     * @return true|\WP_Error
     */
    public static function recordFinalizedProrationOrderRefund(
        int $subscription_id,
        int $order_id,
        string $transaction_id,
        string $provider_refund_id,
        string $reason
    ) {
        if ($subscription_id <= 0 || $order_id <= 0) {
            return new \WP_Error(
                'invalid_plan_switch_order',
                __('The finalized plan-switch order is invalid.', 'arraysubs')
            );
        }

        $transaction_id = sanitize_text_field($transaction_id);
        $provider_refund_id = sanitize_text_field($provider_refund_id);
        $reason = sanitize_text_field($reason);
        if ($transaction_id === '' || $provider_refund_id === '' || $reason === '') {
            return new \WP_Error(
                'invalid_plan_switch_accounting_refund',
                __('The finalized plan-switch refund evidence is incomplete.', 'arraysubs')
            );
        }

        $order = self::reloadOrder($order_id);
        $contract = $order instanceof \WC_Order
            ? self::getProrationOrderContract($order, false, false, true)
            : new \WP_Error('plan_switch_order_missing');
        if (is_wp_error($contract)) {
            return $contract;
        }
        if (absint($contract['subscription_id'] ?? 0) !== $subscription_id) {
            return new \WP_Error(
                'plan_switch_subscription_mismatch',
                __('The finalized plan-switch payment does not belong to this subscription.', 'arraysubs')
            );
        }

        $source_order_id = absint($contract['credit_source']['order_id'] ?? 0);
        if (!self::acquireProrationLifecycleLocks(
            $order_id,
            $subscription_id,
            $source_order_id
        )) {
            return new \WP_Error(
                'plan_switch_accounting_refund_locked',
                __('Another refund is already being processed for this plan-switch order.', 'arraysubs')
            );
        }

        try {
            return self::recordFinalizedProrationOrderRefundLocked(
                $subscription_id,
                $order_id,
                $transaction_id,
                $provider_refund_id,
                $reason,
                $source_order_id
            );
        } finally {
            self::releaseProrationLifecycleLocks(
                $order_id,
                $subscription_id,
                $source_order_id
            );
        }
    }

    /**
     * Persist one finalized-switch accounting refund under its order lock.
     *
     * @param int    $subscription_id    Signed subscription ID.
     * @param int    $order_id           Signed order ID.
     * @param string $transaction_id     Exact paid transaction ID.
     * @param string $provider_refund_id Exact provider refund ID.
     * @param string $reason             Safe accounting reason.
     * @param int    $locked_source_id   Source order locked by the outer scope.
     * @return true|\WP_Error
     */
    private static function recordFinalizedProrationOrderRefundLocked(
        int $subscription_id,
        int $order_id,
        string $transaction_id,
        string $provider_refund_id,
        string $reason,
        int $locked_source_id
    ) {
        $order = self::reloadOrder($order_id);
        if (!$order instanceof \WC_Order) {
            return new \WP_Error(
                'plan_switch_order_missing',
                __('The finalized plan-switch order could not be reloaded.', 'arraysubs')
            );
        }

        $contract = self::getProrationOrderContract($order, true, false, true);
        if (is_wp_error($contract)) {
            return $contract;
        }

        $contract_fingerprint = self::hashContractValue($contract);
        if (
            absint($contract['subscription_id']) !== $subscription_id
            || absint($contract['credit_source']['order_id'] ?? 0) !== $locked_source_id
            || !self::hasAuthenticatedProcessedMarker(
                $order,
                $contract,
                $contract_fingerprint
            )
            || !($order->get_date_paid() instanceof \WC_DateTime)
            || !$order->has_status(['processing', 'completed', 'refunded'])
            || !hash_equals($transaction_id, (string) $order->get_transaction_id())
            || !hash_equals(
                $contract_fingerprint,
                (string) $order->get_meta('_arraysubs_switch_processed_contract', true)
            )
            || !hash_equals($contract_fingerprint, (string) $order->get_meta(self::STAGE_LOCAL_META, true))
            || !hash_equals($contract_fingerprint, (string) $order->get_meta(self::STAGE_CREDIT_META, true))
            || !hash_equals($contract_fingerprint, (string) $order->get_meta(self::STAGE_EVENT_META, true))
            || self::hasProrationCompensationState($order)
        ) {
            return new \WP_Error(
                'plan_switch_accounting_refund_state_mismatch',
                __('Only an authenticated, fully finalized plan switch can record this refund.', 'arraysubs')
            );
        }

        $credit_source_error = self::validateCurrentProrationCreditSource($contract);
        if (is_wp_error($credit_source_error)) {
            return $credit_source_error;
        }

        $existing = $order->get_meta(self::ACCOUNTING_REFUND_META, true);
        if (is_array($existing)) {
            $refund_id = absint($existing['refund_id'] ?? 0);
            if (
                !hash_equals($contract_fingerprint, (string) ($existing['contract_key'] ?? ''))
                || !hash_equals($provider_refund_id, (string) ($existing['provider_refund_id'] ?? ''))
                || !hash_equals($transaction_id, (string) ($existing['transaction_id'] ?? ''))
                || absint($existing['subscription_id'] ?? 0) !== $subscription_id
                || $refund_id <= 0
            ) {
                return new \WP_Error(
                    'plan_switch_accounting_refund_mismatch',
                    __('This plan-switch order already records different refund evidence.', 'arraysubs')
                );
            }

            $refund_error = self::validateProrationAccountingRefund(
                wc_get_order($refund_id),
                $order_id,
                $contract,
                $contract_fingerprint,
                $transaction_id,
                $provider_refund_id
            );
            if (is_wp_error($refund_error)) {
                return $refund_error;
            }

            if ($order->get_meta(self::ACCOUNTING_REFUND_PENDING_META, true) !== '') {
                $order->delete_meta_data(self::ACCOUNTING_REFUND_PENDING_META);
                $order->save();
            }

            return true;
        }

        $pending = $order->get_meta(self::ACCOUNTING_REFUND_PENDING_META, true);
        if (
            $pending !== ''
            && (
                !is_array($pending)
                || absint($pending['subscription_id'] ?? 0) !== $subscription_id
                || !hash_equals($contract_fingerprint, (string) ($pending['contract_key'] ?? ''))
                || !hash_equals($transaction_id, (string) ($pending['transaction_id'] ?? ''))
                || !hash_equals($provider_refund_id, (string) ($pending['provider_refund_id'] ?? ''))
            )
        ) {
            return new \WP_Error(
                'plan_switch_accounting_refund_mismatch',
                __('This plan-switch order has different pending refund evidence.', 'arraysubs')
            );
        }

        $refund = self::findProrationAccountingRefund($order_id, $contract_fingerprint);
        if (!$refund instanceof \WC_Order_Refund) {
            $remaining_amount = self::normalizeContractAmount(
                $order->get_remaining_refund_amount(),
                absint($contract['price_decimals'])
            );
            if (!hash_equals((string) $contract['order_total'], $remaining_amount)) {
                return new \WP_Error(
                    'plan_switch_accounting_refund_not_full',
                    __('Only one previously unrefunded full plan-switch charge can be mirrored.', 'arraysubs')
                );
            }

            $pending = [
                'subscription_id' => $subscription_id,
                'contract_key' => $contract_fingerprint,
                'transaction_id' => $transaction_id,
                'provider_refund_id' => $provider_refund_id,
            ];
            $order->update_meta_data(self::ACCOUNTING_REFUND_PENDING_META, $pending);
            $order->save();

            try {
                $refund = wc_create_refund([
                    'amount' => (float) $contract['order_total'],
                    'reason' => $reason,
                    'order_id' => $order_id,
                    'refund_payment' => false,
                    'restock_items' => false,
                    'arraysubs_plan_switch_accounting_refund' => [
                        'contract_key' => $contract_fingerprint,
                        'transaction_id' => $transaction_id,
                        'provider_refund_id' => $provider_refund_id,
                    ],
                ]);
            } catch (\Throwable $throwable) {
                self::logInternalFailure(
                    'Finalized plan-switch accounting refund creation failed.',
                    $subscription_id,
                    $throwable
                );

                return new \WP_Error(
                    'plan_switch_accounting_refund_failed',
                    __('The local full-refund record could not be created.', 'arraysubs')
                );
            }

            if (is_wp_error($refund)) {
                return new \WP_Error(
                    'plan_switch_accounting_refund_failed',
                    __('The local full-refund record could not be created.', 'arraysubs')
                );
            }
        }

        $refund = wc_get_order($refund->get_id());
        $refund_error = self::validateProrationAccountingRefund(
            $refund,
            $order_id,
            $contract,
            $contract_fingerprint,
            $transaction_id,
            $provider_refund_id
        );
        if (is_wp_error($refund_error)) {
            return $refund_error;
        }

        $order = self::reloadOrder($order_id);
        if (!$order instanceof \WC_Order) {
            return new \WP_Error(
                'plan_switch_order_missing',
                __('The finalized plan-switch order could not be reloaded.', 'arraysubs')
            );
        }

        $order->update_meta_data(self::ACCOUNTING_REFUND_META, [
            'subscription_id' => $subscription_id,
            'contract_key' => $contract_fingerprint,
            'transaction_id' => $transaction_id,
            'provider_refund_id' => $provider_refund_id,
            'refund_id' => $refund->get_id(),
            'reason' => $reason,
            'recorded_at' => current_time('mysql', true),
        ]);
        $order->delete_meta_data(self::ACCOUNTING_REFUND_PENDING_META);
        $order->save();

        $order = self::reloadOrder($order_id);
        $stored = $order instanceof \WC_Order
            ? $order->get_meta(self::ACCOUNTING_REFUND_META, true)
            : [];
        if (
            !is_array($stored)
            || absint($stored['refund_id'] ?? 0) !== $refund->get_id()
            || !hash_equals($provider_refund_id, (string) ($stored['provider_refund_id'] ?? ''))
        ) {
            return new \WP_Error(
                'plan_switch_accounting_refund_marker_failed',
                __('The finalized plan-switch refund marker could not be stored.', 'arraysubs')
            );
        }

        return true;
    }

    /**
     * Whether an order has entered the terminal compensation workflow.
     *
     * @param \WC_Order $order Plan-switch order.
     * @return bool
     */
    private static function hasProrationCompensationState(\WC_Order $order): bool
    {
        return $order->get_meta(self::COMPENSATED_META, true) !== ''
            || $order->get_meta(self::COMPENSATION_PENDING_META, true) !== '';
    }

    /**
     * Find a locally persisted full-refund record for one contract.
     *
     * @param int    $order_id             Parent order ID.
     * @param string $contract_fingerprint Contract key.
     * @return \WC_Order_Refund|null
     */
    private static function findProrationCompensationRefund(
        int $order_id,
        string $contract_fingerprint
    ): ?\WC_Order_Refund {
        $order = self::reloadOrder($order_id);
        if (!$order instanceof \WC_Order) {
            return null;
        }

        foreach ($order->get_refunds() as $refund) {
            if (
                $refund instanceof \WC_Order_Refund
                && hash_equals(
                    $contract_fingerprint,
                    (string) $refund->get_meta('_arraysubs_switch_compensation_contract', true)
                )
            ) {
                return $refund;
            }
        }

        return null;
    }

    /**
     * Authenticate one local full-refund record against provider evidence.
     *
     * @param mixed  $refund               Candidate refund object.
     * @param int    $order_id             Parent order ID.
     * @param array  $contract             Signed plan-switch contract.
     * @param string $contract_fingerprint Contract key.
     * @param string $transaction_id       Paid transaction ID.
     * @param string $provider_refund_id   Provider refund ID.
     * @return true|\WP_Error
     */
    private static function validateProrationCompensationRefund(
        $refund,
        int $order_id,
        array $contract,
        string $contract_fingerprint,
        string $transaction_id,
        string $provider_refund_id
    ) {
        if (
            !$refund instanceof \WC_Order_Refund
            || $refund->get_parent_id() !== $order_id
            || $refund->get_meta('_arraysubs_switch_compensation', true) !== 'yes'
            || !hash_equals($contract_fingerprint, (string) $refund->get_meta('_arraysubs_switch_compensation_contract', true))
            || !hash_equals($provider_refund_id, (string) $refund->get_meta('_arraysubs_switch_provider_refund_id', true))
            || !hash_equals($transaction_id, (string) $refund->get_meta('_arraysubs_switch_transaction_id', true))
            || !hash_equals(
                (string) $contract['order_total'],
                self::normalizeContractAmount(abs((float) $refund->get_amount()), absint($contract['price_decimals']))
            )
        ) {
            return new \WP_Error(
                'plan_switch_compensation_refund_mismatch',
                __('The local full-refund record could not be authenticated.', 'arraysubs')
            );
        }

        return true;
    }

    /**
     * Find an accounting-only refund created for a finalized switch contract.
     *
     * @param int    $order_id             Parent order ID.
     * @param string $contract_fingerprint Contract key.
     * @return \WC_Order_Refund|null
     */
    private static function findProrationAccountingRefund(
        int $order_id,
        string $contract_fingerprint
    ): ?\WC_Order_Refund {
        $order = self::reloadOrder($order_id);
        if (!$order instanceof \WC_Order) {
            return null;
        }

        foreach ($order->get_refunds() as $refund) {
            if (
                $refund instanceof \WC_Order_Refund
                && hash_equals(
                    $contract_fingerprint,
                    (string) $refund->get_meta(
                        '_arraysubs_switch_accounting_refund_contract',
                        true
                    )
                )
            ) {
                return $refund;
            }
        }

        return null;
    }

    /**
     * Authenticate an accounting-only local refund against provider evidence.
     *
     * @param mixed  $refund               Candidate refund object.
     * @param int    $order_id             Parent order ID.
     * @param array  $contract             Signed plan-switch contract.
     * @param string $contract_fingerprint Contract key.
     * @param string $transaction_id       Paid transaction ID.
     * @param string $provider_refund_id   Provider refund ID.
     * @return true|\WP_Error
     */
    private static function validateProrationAccountingRefund(
        $refund,
        int $order_id,
        array $contract,
        string $contract_fingerprint,
        string $transaction_id,
        string $provider_refund_id
    ) {
        if (
            !$refund instanceof \WC_Order_Refund
            || $refund->get_parent_id() !== $order_id
            || $refund->get_meta('_arraysubs_switch_accounting_refund', true) !== 'yes'
            || !hash_equals(
                $contract_fingerprint,
                (string) $refund->get_meta(
                    '_arraysubs_switch_accounting_refund_contract',
                    true
                )
            )
            || !hash_equals(
                $provider_refund_id,
                (string) $refund->get_meta(
                    '_arraysubs_switch_provider_refund_id',
                    true
                )
            )
            || !hash_equals(
                $transaction_id,
                (string) $refund->get_meta('_arraysubs_switch_transaction_id', true)
            )
            || !hash_equals(
                (string) $contract['order_total'],
                self::normalizeContractAmount(
                    abs((float) $refund->get_amount()),
                    absint($contract['price_decimals'])
                )
            )
            || $refund->get_refunded_payment()
        ) {
            return new \WP_Error(
                'plan_switch_accounting_refund_mismatch',
                __('The finalized plan-switch refund record could not be authenticated.', 'arraysubs')
            );
        }

        return true;
    }
}
