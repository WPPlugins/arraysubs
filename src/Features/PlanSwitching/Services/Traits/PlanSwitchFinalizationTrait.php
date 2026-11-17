<?php

/**
 * Plan Switch Finalization Trait
 *
 * Split from PlanManager.php — verbatim method moves only, no logic changes.
 *
 * @package ArraySubs\Features\PlanSwitching\Services\Traits
 */

namespace ArraySubs\Features\PlanSwitching\Services\Traits;

defined('ABSPATH') || exit;



trait PlanSwitchFinalizationTrait
{
    /**
     * Expose an authenticated plan-switch contract and its canonical fingerprint.
     *
     * Extensions may use this proof to persist idempotent side-effect audits
     * without reading private signed-order metadata or reproducing core's
     * contract authentication. Payment state remains the caller's concern.
     *
     * @param \WC_Order $order          Plan-switch order.
     * @param bool      $allow_terminal Whether cancelled/compensated proof is allowed.
     * @return array{contract: array, fingerprint: string}|\WP_Error Authenticated proof or validation error.
     */
    public static function getAuthenticatedProrationOrderProof(
        \WC_Order $order,
        bool $allow_terminal = false
    )
    {
        $contract = self::getProrationOrderContract(
            $order,
            $allow_terminal,
            !$allow_terminal,
            $allow_terminal
        );
        if (is_wp_error($contract)) {
            return $contract;
        }

        return [
            'contract' => $contract,
            'fingerprint' => self::hashContractValue($contract),
        ];
    }

    /**
     * Whether an order has completed its full authenticated finalization.
     *
     * The signed terminal marker proves core's local commit. The order remains
     * incomplete while it still owns the subscription claim, because an
     * extension post-finalization boundary or the final claim deletion may
     * still need an idempotent retry. Raw `processed` order meta is never
     * authoritative by itself.
     *
     * @param \WC_Order $order Candidate plan-switch order.
     * @return bool
     */
    public static function isProrationOrderFinalized(\WC_Order $order): bool
    {
        $contract = self::getProrationOrderContract($order, false, false, true);
        if (is_wp_error($contract)) {
            return false;
        }

        if (!self::hasAuthenticatedProcessedMarker(
            $order,
            $contract,
            self::hashContractValue($contract)
        )) {
            return false;
        }

        if (
            self::isCreditOnlySettlementContract($order, $contract)
            && !$order->has_status(self::CREDIT_ONLY_ORDER_STATUS)
        ) {
            return false;
        }

        return absint(get_post_meta(
            absint($contract['subscription_id']),
            self::PENDING_ORDER_META,
            true
        )) !== $order->get_id();
    }

    /**
     * Whether an authenticated order may enter the local finalizer now.
     *
     * Charged orders require WooCommerce payment evidence. A credit-only
     * downgrade is intentionally payable by nobody and instead relies on its
     * signed zero-settlement invariants and pending/completed audit status.
     *
     * @param \WC_Order $order Candidate plan-switch order.
     * @return bool
     */
    public static function isProrationOrderReadyForFinalization(\WC_Order $order): bool
    {
        $contract = self::getProrationOrderContract($order, false, false);
        if (is_wp_error($contract)) {
            return false;
        }

        if (self::isCreditOnlySettlementContract($order, $contract)) {
            return $order->has_status([
                'pending',
                'on-hold',
                self::CREDIT_ONLY_ORDER_STATUS,
            ]);
        }

        return $order->is_paid() || $order->has_status(['processing', 'completed']);
    }

    /**
     * Whether an order is an authenticated credit-only switch settlement.
     *
     * @param \WC_Order $order           Candidate order.
     * @param bool      $allow_cancelled Whether to authenticate a cancelled terminal order.
     * @return bool
     */
    public static function isProrationOrderCreditOnlySettlement(
        \WC_Order $order,
        bool $allow_cancelled = false
    ): bool {
        $contract = self::getProrationOrderContract(
            $order,
            $allow_cancelled,
            false,
            true
        );

        return !is_wp_error($contract)
            && self::isCreditOnlySettlementContract($order, $contract);
    }

    /**
     * Expose the authenticated terminal evidence for a finalized switch.
     *
     * Extensions must use this boundary instead of trusting the independently
     * writable processed order fields. The returned signature authenticates
     * the contract key, exact order and subscription, terminal time, and the
     * signed completion-event evidence.
     *
     * @param \WC_Order $order Candidate finalized plan-switch order.
     * @return array{contract: array, fingerprint: string, order_id: int, subscription_id: int, processed_at: string, processed_signature: string, event_signature: string}|\WP_Error
     */
    public static function getAuthenticatedProrationFinalizationEvidence(\WC_Order $order)
    {
        $order = self::reloadOrder($order->get_id());
        if (!$order instanceof \WC_Order) {
            return new \WP_Error(
                'plan_switch_order_missing',
                __('The finalized plan-switch order could not be reloaded.', 'arraysubs')
            );
        }

        $contract = self::getProrationOrderContract($order, false, false, true);
        if (is_wp_error($contract)) {
            return $contract;
        }

        $contract_fingerprint = self::hashContractValue($contract);
        if (!self::hasAuthenticatedProcessedMarker($order, $contract, $contract_fingerprint)) {
            return new \WP_Error(
                'plan_switch_not_finalized',
                __('The plan-switch completion evidence could not be authenticated.', 'arraysubs')
            );
        }

        $event_context = $order->get_meta(self::EVENT_CONTEXT_META, true);

        return [
            'contract' => $contract,
            'fingerprint' => $contract_fingerprint,
            'order_id' => $order->get_id(),
            'subscription_id' => absint($contract['subscription_id']),
            'processed_at' => (string) $order->get_meta('_arraysubs_switch_processed_at', true),
            'processed_signature' => (string) $order->get_meta(self::PROCESSED_SIGNATURE_META, true),
            'event_signature' => is_array($event_context)
                ? (string) ($event_context['signature'] ?? '')
                : '',
        ];
    }

    /**
     * Finalize a paid proration order exactly once.
     *
     * Gateway extensions may perform their remote recurring-contract update
     * through `arraysubs_plan_switch_order_pre_finalize`. Returning WP_Error
     * keeps the local subscription and processed marker unchanged so a verified
     * provider webhook redelivery can retry the operation safely.
     *
     * @param \WC_Order $order Paid proration order.
     * @return bool|\WP_Error True when complete/already complete, otherwise error.
     */
    public static function finalizeProrationOrder(\WC_Order $order)
    {
        $order = self::reloadOrder($order->get_id());
        if (!$order instanceof \WC_Order) {
            return new \WP_Error(
                'plan_switch_order_missing',
                __('The plan-switch order could not be reloaded.', 'arraysubs')
            );
        }

        $contract = self::getProrationOrderContract($order);
        if (is_wp_error($contract)) {
            return $contract;
        }

        $order_id = $order->get_id();
        $subscription_id = absint($contract['subscription_id']);
        $source_order_id = absint($contract['credit_source']['order_id'] ?? 0);
        $contract_fingerprint = self::hashContractValue($contract);
        $already_finalized = self::hasAuthenticatedProcessedMarker(
            $order,
            $contract,
            $contract_fingerprint
        );
        $credit_only_settlement = self::isCreditOnlySettlementContract($order, $contract);
        if (
            !$already_finalized
            && !$credit_only_settlement
            && !$order->is_paid()
            && !$order->has_status(['processing', 'completed'])
        ) {
            return new \WP_Error(
                'plan_switch_order_not_paid',
                __('The plan-switch order has not been paid.', 'arraysubs')
            );
        }

        if (!self::acquireProrationLifecycleLocks($order_id, $subscription_id, $source_order_id)) {
            return new \WP_Error(
                'plan_switch_finalization_locked',
                __('This plan-switch payment is already being updated. The plan switch will be retried.', 'arraysubs')
            );
        }

        try {
            $order = self::reloadOrder($order->get_id());
            if (!$order instanceof \WC_Order) {
                return new \WP_Error(
                    'plan_switch_order_missing',
                    __('The plan-switch order could not be reloaded.', 'arraysubs')
                );
            }

            $contract = self::getProrationOrderContract($order);
            if (is_wp_error($contract)) {
                return $contract;
            }

            if (absint($contract['subscription_id']) !== $subscription_id) {
                return new \WP_Error(
                    'plan_switch_order_contract_changed',
                    __('The plan-switch order contract changed while finalization was being locked.', 'arraysubs')
                );
            }

            $source_error = self::validateCurrentProrationCreditSource($contract);
            if (is_wp_error($source_error)) {
                return $source_error;
            }

            $contract_fingerprint = self::hashContractValue($contract);
            if (self::hasAuthenticatedProcessedMarker($order, $contract, $contract_fingerprint)) {
                self::refreshSubscriptionState($subscription_id);
                $post_finalize = self::runPostFinalizeBoundary(
                    $order,
                    arraysubs_get_subscription($subscription_id),
                    $contract
                );
                if (is_wp_error($post_finalize)) {
                    return $post_finalize;
                }

                $order = self::completeCreditOnlySettlement($order, $contract);
                if (is_wp_error($order)) {
                    return $order;
                }

                self::clearPendingOrderClaim($subscription_id, $order->get_id());
                if (absint(get_post_meta($subscription_id, self::PENDING_ORDER_META, true)) === $order->get_id()) {
                    return new \WP_Error(
                        'plan_switch_order_claim_clear_failed',
                        __('The completed plan-switch order claim could not be cleared.', 'arraysubs')
                    );
                }

                return true;
            }

            $credit_ready = self::validateContractCreditAvailability($contract);
            if (is_wp_error($credit_ready)) {
                return $credit_ready;
            }

            $credit_only_settlement = self::isCreditOnlySettlementContract($order, $contract);
            if (
                !$credit_only_settlement
                && !$order->is_paid()
                && !$order->has_status(['processing', 'completed'])
            ) {
                return new \WP_Error(
                    'plan_switch_order_not_paid',
                    __('The plan-switch order has not been paid.', 'arraysubs')
                );
            }

            $pending_order_id = absint(get_post_meta($subscription_id, self::PENDING_ORDER_META, true));
            if ($pending_order_id !== $order->get_id()) {
                return new \WP_Error(
                    'plan_switch_order_claim_mismatch',
                    __('This is not the subscription\'s current plan-switch payment.', 'arraysubs')
                );
            }

            self::refreshSubscriptionState($subscription_id);
            $subscription = arraysubs_get_subscription($subscription_id);

            /**
             * Prepare an external billing contract before local finalization.
             *
             * A remote-billed gateway must return true only after its remote
             * subscription is verified on the frozen target price/quantity.
             * Return WP_Error to leave the local switch retryable and fail closed.
             *
             * @param true|\WP_Error $result       Current preparation result.
             * @param \WC_Order      $order        Paid proration order.
             * @param \WP_Post       $subscription Subscription being switched.
             * @param array          $contract     Authenticated frozen contract.
             */
            $pre_finalize = apply_filters(
                'arraysubs_plan_switch_order_pre_finalize',
                empty($contract['requires_gateway_approval']),
                $order,
                $subscription,
                $contract
            );

            if (is_wp_error($pre_finalize)) {
                return $pre_finalize;
            }

            if ($pre_finalize !== true) {
                return new \WP_Error(
                    'plan_switch_gateway_not_ready',
                    __('The billing gateway has not confirmed the target plan.', 'arraysubs')
                );
            }

            // A provider call may take long enough for order or subscription
            // state to move. Bypass process-local caches before the irreversible
            // local mutation while the complete lifecycle lock scope is held.
            $order = self::reloadOrder($order->get_id());
            if (!$order instanceof \WC_Order) {
                return new \WP_Error(
                    'plan_switch_order_missing',
                    __('The plan-switch order could not be reloaded.', 'arraysubs')
                );
            }
            self::refreshSubscriptionState($subscription_id);
            $contract = self::getProrationOrderContract($order);
            if (is_wp_error($contract)) {
                return $contract;
            }

            $source_error = self::validateCurrentProrationCreditSource($contract);
            if (is_wp_error($source_error)) {
                return $source_error;
            }

            if (absint(get_post_meta($subscription_id, self::PENDING_ORDER_META, true)) !== $order->get_id()) {
                return new \WP_Error(
                    'plan_switch_order_claim_mismatch',
                    __('This is not the subscription\'s current plan-switch payment.', 'arraysubs')
                );
            }

            $contract_fingerprint = self::hashContractValue($contract);

            $order = self::prepareProcessedMarkerForRetry(
                $order,
                $contract_fingerprint
            );
            if (is_wp_error($order)) {
                return $order;
            }

            $stage_error = self::assertOrderStageMarkers($order, $contract_fingerprint);
            if (is_wp_error($stage_error)) {
                return $stage_error;
            }

            // Recheck after provider calls, before local state can change.
            $credit_ready = self::validateContractCreditAvailability($contract);
            if (is_wp_error($credit_ready)) {
                return $credit_ready;
            }

            if (!hash_equals($contract_fingerprint, (string) $order->get_meta(self::STAGE_LOCAL_META))) {
                // This recovery token is written before the individually
                // persisted subscription fields. It is accepted only while
                // every field is exactly a frozen source, target, or known
                // write-order intermediate value.
                update_post_meta(
                    $subscription_id,
                    '_arraysubs_last_plan_switch_contract',
                    $contract_fingerprint
                );

                if (!hash_equals(
                    $contract_fingerprint,
                    (string) get_post_meta($subscription_id, '_arraysubs_last_plan_switch_contract', true)
                )) {
                    return new \WP_Error(
                        'plan_switch_recovery_marker_failed',
                        __('The plan-switch recovery marker could not be stored.', 'arraysubs')
                    );
                }

                $result = self::applyContractLocalState($contract);
                if (is_wp_error($result)) {
                    return $result;
                }

                $order = self::persistOrderStage($order, self::STAGE_LOCAL_META, $contract_fingerprint);
                if (is_wp_error($order)) {
                    return $order;
                }
            }

            self::refreshSubscriptionState($subscription_id);
            $final_state_error = self::validateSubscriptionFinalState(
                arraysubs_get_subscription($subscription_id),
                $contract
            );
            if (is_wp_error($final_state_error)) {
                return $final_state_error;
            }

            if (!hash_equals($contract_fingerprint, (string) $order->get_meta(self::STAGE_CREDIT_META))) {
                $credit_result = self::applyContractCredit($contract, $contract_fingerprint);
                if (is_wp_error($credit_result)) {
                    return $credit_result;
                }

                $order = self::persistOrderStage($order, self::STAGE_CREDIT_META, $contract_fingerprint);
                if (is_wp_error($order)) {
                    return $order;
                }
            }

            if (!hash_equals($contract_fingerprint, (string) $order->get_meta(self::STAGE_EVENT_META))) {
                $event_context = self::getOrCreateFinalizationEventContext(
                    $order,
                    $contract,
                    $contract_fingerprint
                );
                if (is_wp_error($event_context)) {
                    return $event_context;
                }

                /**
                 * Fires after the contract's local state and exact credit are durable.
                 *
                 * Delivery is retryable. Listeners should use `contract_key` as
                 * their idempotency key; shipped history/note handlers do so.
                 *
                 * @param int    $subscription_id Subscription ID.
                 * @param int    $old_product_id  Frozen source product/variation ID.
                 * @param int    $new_product_id  Frozen target product/variation ID.
                 * @param string $switch_type     Switch type.
                 * @param array  $context         Contract-keyed event context.
                 */
                do_action(
                    'arraysubs_plan_switch_completed',
                    $subscription_id,
                    absint($contract['old_product_id']),
                    absint($contract['new_product_id']),
                    sanitize_key((string) $contract['switch_type']),
                    $event_context
                );

                $order = self::persistOrderStage($order, self::STAGE_EVENT_META, $contract_fingerprint);
                if (is_wp_error($order)) {
                    return $order;
                }
            }

            $order = self::persistProcessedMarker(
                $order,
                $contract,
                $contract_fingerprint
            );
            if (is_wp_error($order)) {
                return $order;
            }

            self::refreshSubscriptionState($subscription_id);
            $post_finalize = self::runPostFinalizeBoundary(
                $order,
                arraysubs_get_subscription($subscription_id),
                $contract
            );
            if (is_wp_error($post_finalize)) {
                return $post_finalize;
            }

            $order = self::completeCreditOnlySettlement($order, $contract);
            if (is_wp_error($order)) {
                return $order;
            }

            self::clearPendingOrderClaim($subscription_id, $order->get_id());
            if (absint(get_post_meta($subscription_id, self::PENDING_ORDER_META, true)) === $order->get_id()) {
                return new \WP_Error(
                    'plan_switch_order_claim_clear_failed',
                    __('The completed plan-switch order claim could not be cleared.', 'arraysubs')
                );
            }

            return true;
        } catch (\Throwable $throwable) {
            self::logInternalFailure(
                'Paid plan-switch finalization failed.',
                $subscription_id,
                $throwable
            );

            return new \WP_Error(
                'plan_switch_finalization_failed',
                __('The paid plan switch could not be finalized and will be retried.', 'arraysubs')
            );
        } finally {
            self::releaseProrationLifecycleLocks($order_id, $subscription_id, $source_order_id);
        }
    }

    /**
     * Run extension-owned durable work after the authenticated terminal commit.
     *
     * This boundary executes while the refund, subscription, and payment locks
     * remain held and before the canonical pending-order claim is released. It
     * is also replayed for an authenticated finalized order, so extensions must
     * make their work idempotent and return WP_Error on any uncertain state.
     *
     * @param \WC_Order $order        Authenticated finalized order.
     * @param mixed     $subscription Current subscription object.
     * @param array     $contract     Authenticated frozen contract.
     * @return true|\WP_Error
     */
    private static function runPostFinalizeBoundary(
        \WC_Order $order,
        $subscription,
        array $contract
    ) {
        if (!$subscription instanceof \WP_Post) {
            return new \WP_Error(
                'plan_switch_subscription_missing',
                __('The finalized subscription could not be reloaded.', 'arraysubs')
            );
        }

        /**
         * Persist gateway-owned evidence after local finalization is durable.
         *
         * Returning WP_Error retains the order claim and causes the completion
         * outbox to retry while the full lifecycle lock scope is still closed.
         *
         * @param true|\WP_Error $result       Current result.
         * @param \WC_Order      $order        Authenticated finalized order.
         * @param \WP_Post       $subscription Final subscription state.
         * @param array          $contract     Authenticated frozen contract.
         * @param string         $manager      Core manager class name.
         */
        $result = apply_filters(
            'arraysubs_plan_switch_order_post_finalize',
            true,
            $order,
            $subscription,
            $contract,
            self::class
        );

        if (is_wp_error($result)) {
            return $result;
        }

        if ($result !== true) {
            return new \WP_Error(
                'plan_switch_post_finalize_incomplete',
                __('The billing gateway has not completed its finalization evidence.', 'arraysubs')
            );
        }

        return true;
    }

    /**
     * Mark a credit-only audit order complete without manufacturing payment.
     *
     * WooCommerce normally assigns a paid date when an order enters completed
     * status. This settlement represents issued subscription credit, not money
     * received, so the paid date and transaction ID are explicitly kept empty.
     * The status is changed only after every signed finalization stage and the
     * extension post-finalize boundary have succeeded.
     *
     * @param \WC_Order $order    Authenticated terminal order.
     * @param array     $contract Authenticated frozen contract.
     * @return \WC_Order|\WP_Error Fresh completed order or validation error.
     */
    private static function completeCreditOnlySettlement(
        \WC_Order $order,
        array $contract
    ) {
        if (!self::isCreditOnlySettlementContract($order, $contract)) {
            return $order;
        }

        if (!$order->has_status(self::CREDIT_ONLY_ORDER_STATUS)) {
            if (!$order->has_status(['pending', 'on-hold'])) {
                return new \WP_Error(
                    'credit_only_plan_switch_status_invalid',
                    __('The downgrade settlement order has an invalid status.', 'arraysubs')
                );
            }

            $order->set_status(
                self::CREDIT_ONLY_ORDER_STATUS,
                __('Credit-only plan-switch settlement finalized without payment.', 'arraysubs')
            );
            $order->set_transaction_id('');
            $order->set_date_paid(null);
            $order->save();
            $order = self::reloadOrder($order->get_id());
        }

        if (
            !$order instanceof \WC_Order
            || !$order->has_status(self::CREDIT_ONLY_ORDER_STATUS)
            || !self::isCreditOnlySettlementContract($order, $contract)
        ) {
            return new \WP_Error(
                'credit_only_plan_switch_completion_failed',
                __('The credit-only downgrade settlement could not be completed safely.', 'arraysubs')
            );
        }

        return $order;
    }

    /**
     * Whether no local finalization stage has begun for an order.
     *
     * @param \WC_Order $order Plan-switch order.
     * @return bool
     */
    private static function hasNoFinalizationStages(\WC_Order $order): bool
    {
        foreach ([self::STAGE_LOCAL_META, self::STAGE_CREDIT_META, self::STAGE_EVENT_META] as $meta_key) {
            if ((string) $order->get_meta($meta_key, true) !== '') {
                return false;
            }
        }

        return true;
    }
}
