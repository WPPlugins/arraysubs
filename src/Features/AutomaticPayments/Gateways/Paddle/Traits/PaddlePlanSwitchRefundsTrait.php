<?php

/**
 * Paddle Plan Switch Refunds Trait
 *
 * Split from PaddleGateway.php — verbatim method moves only, no logic changes.
 *
 * @package ArraySubs\Features\AutomaticPayments\Gateways\Paddle\Traits
 */

namespace ArraySubs\Features\AutomaticPayments\Gateways\Paddle\Traits;

defined('ABSPATH') || exit;

use ArraySubs\Features\PlanSwitching\Services\PlanManager;
use ArraySubs\Supports\ActionScheduler;

trait PaddlePlanSwitchRefundsTrait
{
    /**
     * Persist a signed unsafe refund observation as a permanent fail-closed
     * boundary for automatic plan-switch mutation.
     *
     * @param \WC_Order $order           Exact plan-switch order.
     * @param array     $adjustment      Signed adjustment payload.
     * @param string    $reason          Machine-readable blocking reason.
     * @param int       $subscription_id Signed subscription ID.
     * @param string    $transaction_id  Exact transaction fallback for an
     *                                   unparseable provider list entry.
     * @return bool
     */
    private function persistBlockedPaddlePlanSwitchRefundObservation(
        \WC_Order $order,
        array $adjustment,
        string $reason,
        int $subscription_id,
        string $transaction_id = ''
    ): bool {
        if (
            ! ActionScheduler::ownsLock(
                ActionScheduler::HOOK_ORDER_REFUND_CREATION,
                [$order->get_id()],
                HOUR_IN_SECONDS
            )
            || ! ActionScheduler::ownsLock(
                ActionScheduler::HOOK_SUBSCRIPTION_MUTATION,
                [$subscription_id],
                HOUR_IN_SECONDS
            )
            || ! ActionScheduler::ownsLock(
                ActionScheduler::HOOK_GATEWAY_ORDER_PAYMENT,
                [$order->get_id()],
                HOUR_IN_SECONDS
            )
        ) {
            return false;
        }

        $existing = $order->get_meta(
            self::META_PADDLE_PLAN_SWITCH_REFUND_BLOCKED,
            true
        );
        if ('' !== $existing) {
            return true;
        }

        $adjustment_id = sanitize_text_field((string) ($adjustment['id'] ?? ''));
        $reported_transaction_id = sanitize_text_field(
            (string) ($adjustment['transaction_id'] ?? '')
        );
        $transaction_id = sanitize_text_field($transaction_id);
        $observed_transaction_id = '' !== $transaction_id
            ? $transaction_id
            : $reported_transaction_id;
        $status = sanitize_key((string) ($adjustment['status'] ?? ''));
        if ('' === $status) {
            $status = 'unknown';
        }
        $reason = sanitize_key($reason);
        if (1 !== preg_match('/^adj_[A-Za-z0-9_-]+$/D', $adjustment_id)) {
            $adjustment_id = 'unsafe_' . substr(
                hash('sha256', (string) wp_json_encode($adjustment)),
                0,
                40
            );
        }

        if (
            1 !== preg_match('/^(?:adj_|unsafe_)[A-Za-z0-9_-]+$/D', $adjustment_id)
            || 1 !== preg_match('/^txn_[A-Za-z0-9_-]+$/D', $observed_transaction_id)
            || '' === $reason
        ) {
            return false;
        }

        $marker = [
            'adjustment_id' => $adjustment_id,
            'transaction_id' => $observed_transaction_id,
            'reported_transaction_id' => $reported_transaction_id,
            'status' => $status,
            'type' => sanitize_key((string) ($adjustment['type'] ?? '')),
            'total' => sanitize_text_field((string) ($adjustment['totals']['total'] ?? '')),
            'reason' => $reason,
            'observed_at' => current_time('mysql', true),
        ];
        $order->update_meta_data(
            self::META_PADDLE_PLAN_SWITCH_REFUND_BLOCKED,
            $marker
        );

        $stored_id = trim((string) $order->get_meta(
            self::META_PADDLE_PLAN_SWITCH_REFUND_ID,
            true
        ));
        if ('' === $stored_id) {
            $order->update_meta_data(
                self::META_PADDLE_PLAN_SWITCH_REFUND_ID,
                $adjustment_id
            );
            $order->update_meta_data(
                self::META_PADDLE_PLAN_SWITCH_REFUND_STATUS,
                $status
            );
        }
        $order->save();

        $fallback_order = $order;
        $fresh_order = $this->reloadOrder($order->get_id());
        $stored = $fresh_order instanceof \WC_Order
            ? $fresh_order->get_meta(
                self::META_PADDLE_PLAN_SWITCH_REFUND_BLOCKED,
                true
            )
            : null;

        $persisted = is_array($stored)
            && hash_equals($adjustment_id, (string) ($stored['adjustment_id'] ?? ''))
            && hash_equals($observed_transaction_id, (string) ($stored['transaction_id'] ?? ''))
            && hash_equals($reason, (string) ($stored['reason'] ?? ''));

        if ($persisted) {
            delete_option(
                self::PADDLE_PLAN_SWITCH_REFUND_BLOCK_OPTION_PREFIX
                    . $fallback_order->get_id()
            );
            return true;
        }

        return $this->persistPaddlePlanSwitchRefundBlockFallback(
            $fallback_order,
            $subscription_id,
            $observed_transaction_id,
            $adjustment_id,
            $reason
        );
    }

    /**
     * Store an HMAC-authenticated fallback block outside the order data store.
     *
     * This is used only after the normal order-meta write/read-back failed. It
     * prevents a later empty eventually-consistent list from reopening an
     * unsafe switch while the order data store is unhealthy.
     *
     * @param \WC_Order $order           Exact plan-switch order.
     * @param int       $subscription_id Signed subscription ID.
     * @param string    $transaction_id  Exact provider transaction ID.
     * @param string    $adjustment_id   Exact or synthetic observation ID.
     * @param string    $reason          Machine-readable block reason.
     * @return bool
     */
    private function persistPaddlePlanSwitchRefundBlockFallback(
        \WC_Order $order,
        int $subscription_id,
        string $transaction_id,
        string $adjustment_id,
        string $reason
    ): bool {
        $marker = [
            'order_id' => $order->get_id(),
            'subscription_id' => $subscription_id,
            'transaction_id' => $transaction_id,
            'adjustment_id' => $adjustment_id,
            'reason' => $reason,
            'contract_hash' => (string) $order->get_meta(
                self::META_PADDLE_PLAN_SWITCH_CONTRACT_HASH,
                true
            ),
        ];
        $marker['signature'] = $this->signPaddlePlanSwitchRefundBlockFallback(
            $marker
        );
        $option_name = self::PADDLE_PLAN_SWITCH_REFUND_BLOCK_OPTION_PREFIX
            . $order->get_id();
        update_option($option_name, $marker, false);
        $stored = get_option($option_name, null);

        return is_array($stored)
            && $this->paddlePlanSwitchRefundBlockFallbackMatches(
                $stored,
                $order,
                $subscription_id,
                $transaction_id
            );
    }

    /**
     * Whether the independent unsafe-refund fallback authenticates exactly.
     *
     * @param array     $marker          Stored fallback marker.
     * @param \WC_Order $order           Exact plan-switch order.
     * @param int       $subscription_id Signed subscription ID.
     * @param string    $transaction_id  Exact transaction ID.
     * @return bool
     */
    private function paddlePlanSwitchRefundBlockFallbackMatches(
        array $marker,
        \WC_Order $order,
        int $subscription_id,
        string $transaction_id
    ): bool {
        $signature = (string) ($marker['signature'] ?? '');

        return 1 === preg_match('/^[a-f0-9]{64}$/D', $signature)
            && absint($marker['order_id'] ?? 0) === $order->get_id()
            && absint($marker['subscription_id'] ?? 0) === $subscription_id
            && hash_equals(
                $transaction_id,
                (string) ($marker['transaction_id'] ?? '')
            )
            && hash_equals(
                (string) $order->get_meta(
                    self::META_PADDLE_PLAN_SWITCH_CONTRACT_HASH,
                    true
                ),
                (string) ($marker['contract_hash'] ?? '')
            )
            && hash_equals(
                $this->signPaddlePlanSwitchRefundBlockFallback($marker),
                $signature
            );
    }

    /**
     * Sign a deterministic unsafe-refund fallback payload.
     *
     * @param array $marker Marker with or without its signature.
     * @return string
     */
    private function signPaddlePlanSwitchRefundBlockFallback(array $marker): string
    {
        unset($marker['signature']);
        ksort($marker);

        return hash_hmac(
            'sha256',
            (string) wp_json_encode($marker),
            wp_salt('secure_auth')
        );
    }

    /**
     * Read and authenticate the independent unsafe-refund fallback marker.
     *
     * @param \WC_Order $order           Exact plan-switch order.
     * @param int       $subscription_id Signed subscription ID.
     * @param string    $transaction_id  Exact transaction ID.
     * @return bool
     */
    private function hasPaddlePlanSwitchRefundBlockFallback(
        \WC_Order $order,
        int $subscription_id,
        string $transaction_id
    ): bool {
        $marker = get_option(
            self::PADDLE_PLAN_SWITCH_REFUND_BLOCK_OPTION_PREFIX
                . $order->get_id(),
            null
        );

        return is_array($marker)
            && $this->paddlePlanSwitchRefundBlockFallbackMatches(
                $marker,
                $order,
                $subscription_id,
                $transaction_id
            );
    }

    /**
     * Whether a plan-switch charge has entered a protected local refund path.
     *
     * Any value, including malformed metadata, is terminal for automatic local
     * finalization. Recovery must authenticate and finish that same path rather
     * than interpreting damaged state as permission to apply the target plan.
     *
     * @param \WC_Order $order Plan-switch order.
     * @return bool
     */
    private function hasPaddlePlanSwitchLocalRefundState(\WC_Order $order): bool
    {
        foreach (
            [
                '_arraysubs_switch_compensated',
                '_arraysubs_switch_compensation_pending',
                '_arraysubs_switch_accounting_refund',
                '_arraysubs_switch_accounting_refund_pending',
                self::META_PADDLE_PLAN_SWITCH_REFUND_BLOCKED,
            ] as $meta_key
        ) {
            if ('' !== $order->get_meta($meta_key, true)) {
                return true;
            }
        }

        $contract = class_exists(PlanManager::class)
            ? PlanManager::getProrationOrderContract($order, true, false, true)
            : null;
        $subscription_id = is_array($contract)
            ? absint($contract['subscription_id'] ?? 0)
            : 0;
        $transaction_id = trim((string) $order->get_meta(
            '_paddle_transaction_id',
            true
        ));
        if (
            $subscription_id > 0
            && 1 === preg_match('/^txn_[A-Za-z0-9_-]+$/D', $transaction_id)
            && $this->hasPaddlePlanSwitchRefundBlockFallback(
                $order,
                $subscription_id,
                $transaction_id
            )
        ) {
            return true;
        }

        return false;
    }

    /**
     * Authenticate a stored provider refund-ordering fence.
     *
     * @param array     $marker         Stored fence marker.
     * @param \WC_Order $order          Exact finalized order.
     * @param array     $evidence       Authenticated core terminal evidence.
     * @param string    $transaction_id Exact Paddle transaction ID.
     * @return bool
     */
    private function paddlePlanSwitchRefundFenceMatches(
        array $marker,
        \WC_Order $order,
        array $evidence,
        string $transaction_id
    ): bool {
        $expected_keys = [
            'version',
            'order_id',
            'subscription_id',
            'contract_fingerprint',
            'transaction_id',
            'processed_at',
            'processed_signature',
            'event_signature',
            'provider_fence_end_ns',
            'signature',
        ];
        $actual_keys = array_keys($marker);
        sort($actual_keys);
        sort($expected_keys);
        if ($actual_keys !== $expected_keys) {
            return false;
        }

        $signature = (string) ($marker['signature'] ?? '');
        $provider_fence = filter_var(
            $marker['provider_fence_end_ns'] ?? null,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );

        return self::PADDLE_PLAN_SWITCH_REFUND_FENCE_VERSION
                === (int) ($marker['version'] ?? 0)
            && absint($marker['order_id'] ?? 0) === $order->get_id()
            && absint($marker['subscription_id'] ?? 0)
                === absint($evidence['subscription_id'] ?? 0)
            && 1 === preg_match('/^[a-f0-9]{64}$/D', $signature)
            && false !== $provider_fence
            && hash_equals(
                (string) ($evidence['fingerprint'] ?? ''),
                (string) ($marker['contract_fingerprint'] ?? '')
            )
            && hash_equals(
                $transaction_id,
                (string) ($marker['transaction_id'] ?? '')
            )
            && hash_equals(
                (string) ($evidence['processed_at'] ?? ''),
                (string) ($marker['processed_at'] ?? '')
            )
            && hash_equals(
                (string) ($evidence['processed_signature'] ?? ''),
                (string) ($marker['processed_signature'] ?? '')
            )
            && hash_equals(
                (string) ($evidence['event_signature'] ?? ''),
                (string) ($marker['event_signature'] ?? '')
            )
            && hash_equals(
                $this->signPaddlePlanSwitchRefundFence($marker),
                $signature
            );
    }

    /**
     * Sign one deterministic provider refund-ordering fence.
     *
     * @param array $marker Fence payload with or without its signature.
     * @return string
     */
    private function signPaddlePlanSwitchRefundFence(array $marker): string
    {
        unset($marker['signature']);
        ksort($marker);

        return hash_hmac(
            'sha256',
            (string) wp_json_encode($marker),
            wp_salt('secure_auth')
        );
    }

    /**
     * Read the exact authenticated refund-ordering fence for a finalized order.
     *
     * @param \WC_Order $order          Exact finalized order.
     * @param array     $evidence       Authenticated core terminal evidence.
     * @param string    $transaction_id Exact Paddle transaction ID.
     * @return array|\WP_Error
     */
    private function getPaddlePlanSwitchRefundFence(
        \WC_Order $order,
        array $evidence,
        string $transaction_id
    ) {
        $marker = $order->get_meta(
            self::META_PADDLE_PLAN_SWITCH_REFUND_FENCE,
            true
        );
        if (
            ! is_array($marker)
            || ! $this->paddlePlanSwitchRefundFenceMatches(
                $marker,
                $order,
                $evidence,
                $transaction_id
            )
        ) {
            return new \WP_Error(
                'paddle_plan_switch_refund_fence_invalid',
                __('The Paddle refund-ordering evidence could not be authenticated.', 'arraysubs')
            );
        }

        return $marker;
    }

    /**
     * Validate provider-owned adjustment creation and update timestamps.
     *
     * @param array $adjustment Authoritative Paddle adjustment.
     * @return array{created_at_ns:int,updated_at_ns:int}|\WP_Error
     */
    private function getPaddleAdjustmentTimestamps(array $adjustment)
    {
        $created_at_ns = $this->parseEventTimestamp($adjustment['created_at'] ?? null);
        $updated_at_ns = $this->parseEventTimestamp($adjustment['updated_at'] ?? null);
        if (0 === $created_at_ns || $updated_at_ns < $created_at_ns) {
            return new \WP_Error(
                'paddle_adjustment_timestamp_invalid',
                __('Paddle returned invalid refund ordering timestamps.', 'arraysubs')
            );
        }

        return [
            'created_at_ns' => $created_at_ns,
            'updated_at_ns' => $updated_at_ns,
        ];
    }

    /**
     * Permanently block an adjustment that cannot be ordered after finalization.
     *
     * @param \WC_Order $order           Exact plan-switch order.
     * @param array     $adjustment      Authoritative adjustment.
     * @param string    $reason          Machine-readable timing failure.
     * @param int       $subscription_id Exact subscription ID.
     * @param string    $transaction_id  Exact Paddle transaction ID.
     * @return \WP_Error
     */
    private function blockPaddlePlanSwitchRefundTiming(
        \WC_Order $order,
        array $adjustment,
        string $reason,
        int $subscription_id,
        string $transaction_id
    ): \WP_Error {
        $persisted = $this->persistBlockedPaddlePlanSwitchRefundObservation(
            $order,
            $adjustment,
            $reason,
            $subscription_id,
            $transaction_id
        );
        if ($persisted) {
            $this->addPaddlePlanSwitchRecoveryNote(
                $order,
                __('Paddle refund timing could not be proven to follow the completed plan switch. Automatic accounting is blocked for urgent manual review.', 'arraysubs')
            );
        }

        $this->schedulePaddlePlanSwitchRecovery(
            $subscription_id,
            $order->get_id(),
            $transaction_id,
            1,
            $persisted ? DAY_IN_SECONDS : MINUTE_IN_SECONDS
        );

        return new \WP_Error(
            $persisted
                ? 'paddle_plan_switch_refund_timing_blocked'
                : 'paddle_plan_switch_refund_timing_block_failed',
            $persisted
                ? __('The Paddle refund requires manual timing review.', 'arraysubs')
                : __('The unsafe Paddle refund timing could not be recorded.', 'arraysubs')
        );
    }

    /**
     * Reconcile every provider refund covering an exact plan-switch charge.
     *
     * The caller must own refund, subscription, and order locks. A partial,
     * malformed, additional, missing-after-observation, or otherwise ambiguous
     * adjustment fails closed. The exact adjustment ID and status are written
     * before the caller may decide whether alignment or local finalization is
     * still safe.
     *
     * @param \WC_Order $order       Signed plan-switch order.
     * @param array     $context     Authenticated Paddle switch context.
     * @param array     $transaction Authoritative completed transaction.
     * @return array{state:string,adjustment:array}
     */
    private function reconcilePaddlePlanSwitchRefunds(
        \WC_Order $order,
        array $context,
        array $transaction,
        bool $require_order_payment_lock = true
    ): array {
        $error = ['state' => 'error', 'adjustment' => []];
        $subscription_id = (int) ($context['subscription_id'] ?? 0);
        $transaction_id = trim((string) ($transaction['id'] ?? ''));
        if (
            ! $this->ownsPaddlePlanSwitchRefundLocks(
                $order,
                (array) ($context['contract'] ?? [])
            )
            || ! ActionScheduler::ownsLock(
                ActionScheduler::HOOK_SUBSCRIPTION_MUTATION,
                [$subscription_id],
                HOUR_IN_SECONDS
            )
            || (
                $require_order_payment_lock
                && ! ActionScheduler::ownsLock(
                    ActionScheduler::HOOK_GATEWAY_ORDER_PAYMENT,
                    [$order->get_id()],
                    HOUR_IN_SECONDS
                )
            )
            || empty($context['valid'])
            || ! $this->paddlePlanSwitchCompletedEvidenceMatches(
                $order,
                $transaction,
                $context,
                $transaction_id
            )
        ) {
            return $error;
        }

        // Any signed partial, malformed, additional, or conflicting refund
        // observation is a durable manual-review boundary. Never let a later
        // empty or eventually-consistent list response turn it back into
        // permission to apply the target plan.
        if ('' !== $order->get_meta(
            self::META_PADDLE_PLAN_SWITCH_REFUND_BLOCKED,
            true
        ) || $this->hasPaddlePlanSwitchRefundBlockFallback(
            $order,
            $subscription_id,
            $transaction_id
        )) {
            return $error;
        }

        $adjustments = $this->getApi()->listAllAdjustments([
            'transaction_id' => $transaction_id,
            'action'         => 'refund',
        ]);
        if (is_wp_error($adjustments)) {
            return $error;
        }

        $settlement = $this->getPaddlePlanSwitchSettlement(
            $transaction,
            $this->formatAmountForPaddle(
                (string) $order->get_total(),
                strtoupper((string) $order->get_currency())
            ),
            true
        );
        if (empty($settlement['valid'])) {
            return $error;
        }
        if (
            (int) ($settlement['customer_credit'] ?? 0) > 0
            && ! empty($adjustments)
        ) {
            $first_adjustment = reset($adjustments);
            $first_adjustment = is_array($first_adjustment)
                ? $first_adjustment
                : [];
            $blocked = $this->persistBlockedPaddlePlanSwitchRefundObservation(
                $order,
                $first_adjustment,
                'customer_credit_refund_requires_manual_review',
                $subscription_id,
                $transaction_id
            );
            if (! $blocked) {
                $this->schedulePaddlePlanSwitchRecovery(
                    $subscription_id,
                    $order->get_id(),
                    $transaction_id,
                    1,
                    MINUTE_IN_SECONDS
                );
            }

            return $error;
        }

        $fresh_order = $this->reloadOrder($order->get_id());
        if (
            ! $fresh_order instanceof \WC_Order
            || '' !== $fresh_order->get_meta(
                self::META_PADDLE_PLAN_SWITCH_REFUND_BLOCKED,
                true
            )
            || $this->hasPaddlePlanSwitchRefundBlockFallback(
                $fresh_order,
                $subscription_id,
                $transaction_id
            )
        ) {
            return $error;
        }
        $order = $fresh_order;

        $matches = [];
        $unsafe_adjustments = [];
        $unsafe_reason = '';
        $finalization_evidence = PlanManager::getAuthenticatedProrationFinalizationEvidence(
            $order
        );
        $refund_fence = is_array($finalization_evidence)
            ? $this->getPaddlePlanSwitchRefundFence(
                $order,
                $finalization_evidence,
                $transaction_id
            )
            : null;
        foreach ((array) $adjustments as $adjustment) {
            $timestamps = is_array($adjustment)
                ? $this->getPaddleAdjustmentTimestamps($adjustment)
                : new \WP_Error('paddle_adjustment_timestamp_invalid');
            if (is_wp_error($timestamps)) {
                $unsafe_reason = 'malformed_adjustment_timestamps';
                $unsafe_adjustments[] = is_array($adjustment)
                    ? $adjustment
                    : [];
                continue;
            }

            if (is_array($finalization_evidence)) {
                if (is_wp_error($refund_fence) || ! is_array($refund_fence)) {
                    $unsafe_reason = 'finalized_refund_fence_invalid';
                    $unsafe_adjustments[] = $adjustment;
                    continue;
                }

                if (
                    (int) $timestamps['created_at_ns']
                    <= (int) $refund_fence['provider_fence_end_ns']
                ) {
                    $unsafe_reason = 'refund_pre_or_concurrent_finalization';
                    $unsafe_adjustments[] = $adjustment;
                    continue;
                }
            }

            if (
                ! is_array($adjustment)
                || ! $this->paddlePlanSwitchCompensationMatches(
                    $adjustment,
                    $order,
                    $context,
                    $transaction,
                    null
                )
            ) {
                $unsafe_adjustments[] = is_array($adjustment)
                    ? $adjustment
                    : [];
                continue;
            }
            $matches[] = $adjustment;
        }

        if (! empty($unsafe_adjustments) || count($matches) > 1) {
            $observations = array_merge($matches, $unsafe_adjustments);
            $first = is_array(reset($observations)) ? reset($observations) : [];
            $blocked = $this->persistBlockedPaddlePlanSwitchRefundObservation(
                $order,
                $first,
                count($observations) > 1
                    ? 'ambiguous_adjustment_list'
                    : ($unsafe_reason ?: 'unsafe_adjustment_list'),
                $subscription_id,
                $transaction_id
            );
            if (! $blocked) {
                $this->schedulePaddlePlanSwitchRecovery(
                    $subscription_id,
                    $order->get_id(),
                    $transaction_id,
                    1,
                    MINUTE_IN_SECONDS
                );
            }

            return $error;
        }

        $stored_id = trim((string) $order->get_meta(
            self::META_PADDLE_PLAN_SWITCH_REFUND_ID,
            true
        ));
        $stored_status = sanitize_key((string) $order->get_meta(
            self::META_PADDLE_PLAN_SWITCH_REFUND_STATUS,
            true
        ));
        if (empty($matches)) {
            // Once a covering refund was observed, its disappearance from the
            // same bounded authoritative query is not evidence that charging
            // became safe again.
            return '' === $stored_id && '' === $stored_status
                ? ['state' => 'none', 'adjustment' => []]
                : $error;
        }

        $adjustment = reset($matches);
        $adjustment_id = trim((string) ($adjustment['id'] ?? ''));
        $status = sanitize_key((string) ($adjustment['status'] ?? ''));
        $effective_status = $this->mergePaddlePlanSwitchRefundStatus(
            $stored_status,
            $status
        );
        $conflict_reason = '';
        if ('' !== $stored_id && ! hash_equals($stored_id, $adjustment_id)) {
            $conflict_reason = 'additional_adjustment_list';
        } elseif ('' === $stored_id && '' !== $stored_status) {
            $conflict_reason = 'conflicting_adjustment_metadata';
        } elseif ('' === $effective_status) {
            $conflict_reason = 'conflicting_adjustment_status';
        }
        if ('' !== $conflict_reason) {
            $blocked = $this->persistBlockedPaddlePlanSwitchRefundObservation(
                $order,
                $adjustment,
                $conflict_reason,
                $subscription_id,
                $transaction_id
            );
            if (! $blocked) {
                $this->schedulePaddlePlanSwitchRecovery(
                    $subscription_id,
                    $order->get_id(),
                    $transaction_id,
                    1,
                    MINUTE_IN_SECONDS
                );
            }

            return $error;
        }
        $status = $effective_status;
        $adjustment['status'] = $status;

        $this->persistOrderGatewayMeta(
            $order,
            [
                self::META_PADDLE_PLAN_SWITCH_REFUND_ID     => $adjustment_id,
                self::META_PADDLE_PLAN_SWITCH_REFUND_STATUS => $status,
            ]
        );
        $fresh_order = $this->reloadOrder($order->get_id());
        if (
            ! $fresh_order instanceof \WC_Order
            || ! hash_equals(
                $adjustment_id,
                (string) $fresh_order->get_meta(
                    self::META_PADDLE_PLAN_SWITCH_REFUND_ID,
                    true
                )
            )
            || ! hash_equals(
                $status,
                (string) $fresh_order->get_meta(
                    self::META_PADDLE_PLAN_SWITCH_REFUND_STATUS,
                    true
                )
            )
        ) {
            $fallback_order = $fresh_order instanceof \WC_Order
                ? $fresh_order
                : $order;
            if (! $this->persistPaddlePlanSwitchRefundBlockFallback(
                $fallback_order,
                $subscription_id,
                $transaction_id,
                $adjustment_id,
                'refund_list_observation_persistence_failed'
            )) {
                $this->schedulePaddlePlanSwitchRecovery(
                    $subscription_id,
                    $order->get_id(),
                    $transaction_id,
                    1,
                    MINUTE_IN_SECONDS
                );
            }

            return $error;
        }

        return [
            'state'      => 'pending_approval' === $status ? 'pending' : $status,
            'adjustment' => $adjustment,
        ];
    }

    /**
     * Mirror one authoritative approved full refund without provider replay.
     *
     * Unprocessed switches enter core's protected compensation path and never
     * apply the target plan. Already-finalized switches receive an accounting-
     * only WooCommerce refund while their applied subscription remains intact.
     *
     * @param \WC_Order $order       Signed plan-switch order.
     * @param array     $context     Authenticated Paddle switch context.
     * @param array     $transaction Authoritative completed transaction.
     * @param array     $adjustment  Authoritative approved full adjustment.
     * @return true|\WP_Error
     */
    private function recordApprovedPaddlePlanSwitchRefund(
        \WC_Order $order,
        array $context,
        array $transaction,
        array $adjustment
    ) {
        $transaction_id = trim((string) ($transaction['id'] ?? ''));
        $adjustment_id = trim((string) ($adjustment['id'] ?? ''));
        $subscription_id = (int) ($context['subscription_id'] ?? 0);
        if (
            'approved' !== sanitize_key((string) ($adjustment['status'] ?? ''))
            || ! $this->paddlePlanSwitchCompensationMatches(
                $adjustment,
                $order,
                $context,
                $transaction,
                null
            )
        ) {
            return new \WP_Error(
                'paddle_plan_switch_refund_invalid',
                __('The Paddle plan-switch refund could not be authenticated.', 'arraysubs')
            );
        }

        $settlement = $this->getPaddlePlanSwitchSettlement(
            $transaction,
            $this->formatAmountForPaddle(
                (string) $order->get_total(),
                strtoupper((string) $order->get_currency())
            ),
            true
        );
        if (
            empty($settlement['valid'])
            || (int) ($settlement['customer_credit'] ?? 0) > 0
        ) {
            $this->persistBlockedPaddlePlanSwitchRefundObservation(
                $order,
                $adjustment,
                'customer_credit_refund_requires_manual_review',
                $subscription_id,
                $transaction_id
            );

            return new \WP_Error(
                'paddle_plan_switch_credit_refund_manual_review',
                __('Paddle refunded only the cash portion of a customer-credit-backed plan switch. Automatic local full-refund accounting is blocked until the credit restoration is verified manually.', 'arraysubs')
            );
        }

        $has_recorded_charge = $order->is_paid()
            || (
                $order->has_status('refunded')
                && $order->get_date_paid() instanceof \WC_DateTime
                && hash_equals($transaction_id, (string) $order->get_transaction_id())
            );
        if (! $has_recorded_charge) {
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
                return new \WP_Error(
                    'paddle_plan_switch_charge_record_failed',
                    __('The refunded Paddle charge could not be recorded locally.', 'arraysubs')
                );
            }
        }

        $order = $this->reloadOrder($order->get_id());
        if (
            ! $order instanceof \WC_Order
            || ! ($order->get_date_paid() instanceof \WC_DateTime)
            || ! $order->has_status(['processing', 'completed', 'refunded'])
            || ! hash_equals($transaction_id, (string) $order->get_transaction_id())
        ) {
            return new \WP_Error(
                'paddle_plan_switch_charge_record_failed',
                __('The refunded Paddle charge could not be authenticated locally.', 'arraysubs')
            );
        }

        $finalization_evidence = PlanManager::getAuthenticatedProrationFinalizationEvidence(
            $order
        );
        if (is_array($finalization_evidence)) {
            $refund_fence = $this->getPaddlePlanSwitchRefundFence(
                $order,
                $finalization_evidence,
                $transaction_id
            );
            if (is_wp_error($refund_fence)) {
                return $this->blockPaddlePlanSwitchRefundTiming(
                    $order,
                    $adjustment,
                    'finalized_refund_fence_invalid',
                    $subscription_id,
                    $transaction_id
                );
            }

            $timestamps = $this->getPaddleAdjustmentTimestamps($adjustment);
            if (is_wp_error($timestamps)) {
                return $this->blockPaddlePlanSwitchRefundTiming(
                    $order,
                    $adjustment,
                    'malformed_adjustment_timestamps',
                    $subscription_id,
                    $transaction_id
                );
            }

            if (
                (int) $timestamps['created_at_ns']
                <= (int) $refund_fence['provider_fence_end_ns']
            ) {
                return $this->blockPaddlePlanSwitchRefundTiming(
                    $order,
                    $adjustment,
                    'refund_pre_or_concurrent_finalization',
                    $subscription_id,
                    $transaction_id
                );
            }

            if (! method_exists(PlanManager::class, 'recordFinalizedProrationOrderRefund')) {
                return new \WP_Error(
                    'paddle_plan_switch_accounting_unavailable',
                    __('The finalized plan-switch refund recorder is unavailable.', 'arraysubs')
                );
            }

            return PlanManager::recordFinalizedProrationOrderRefund(
                $subscription_id,
                $order->get_id(),
                $transaction_id,
                $adjustment_id,
                __('Paddle approved a full refund of the finalized plan-switch charge. The applied subscription plan was not rolled back.', 'arraysubs')
            );
        }

        $remote_disposition = $this->getPaddlePlanSwitchRemoteDisposition($context);
        if ('target' === $remote_disposition && empty($context['remote_aligned'])) {
            $alignment = $this->alignPaddlePlanSwitchRemoteSubscription($order, $context);
            if (is_wp_error($alignment)) {
                return $alignment;
            }

            $order = $this->reloadOrder($order->get_id());
            $context = $order instanceof \WC_Order
                ? $this->getPaddlePlanSwitchContext($order, false, true)
                : [];
            if (empty($context['valid']) || empty($context['remote_aligned'])) {
                return new \WP_Error(
                    'paddle_plan_switch_remote_alignment_recovery_failed',
                    __('The authenticated Paddle target agreement could not be recorded locally.', 'arraysubs')
                );
            }
        }

        if (
            $this->hasPaddlePlanSwitchFinalizationStages($order, $context)
            || ! empty($context['remote_aligned'])
        ) {
            return new \WP_Error(
                'paddle_plan_switch_refund_after_partial_finalization',
                __('The approved refund arrived while this plan switch was finishing. Recovery must complete the authenticated switch before recording its accounting-only refund.', 'arraysubs')
            );
        }

        if (! in_array($remote_disposition, ['old', 'source_terminal'], true)) {
            return new \WP_Error(
                'paddle_plan_switch_refund_remote_state_unverified',
                __('The recurring Paddle agreement does not match a safe source state for compensation.', 'arraysubs')
            );
        }

        if (! method_exists(PlanManager::class, 'compensatePaidProrationOrder')) {
            return new \WP_Error(
                'paddle_plan_switch_compensation_unavailable',
                __('The plan-switch compensation recorder is unavailable.', 'arraysubs')
            );
        }

        return PlanManager::compensatePaidProrationOrder(
            $subscription_id,
            $order->get_id(),
            $transaction_id,
            $adjustment_id,
            __('Paddle approved a full refund before the paid plan switch could finalize.', 'arraysubs')
        );
    }

    /**
     * Whether core began applying the authenticated switch but did not persist
     * its terminal processed marker.
     *
     * @param \WC_Order $order   Plan-switch order.
     * @param array     $context Authenticated switch context.
     * @return bool
     */
    private function hasPaddlePlanSwitchFinalizationStages(
        \WC_Order $order,
        array $context
    ): bool {
        $contract = is_array($context['contract'] ?? null) ? $context['contract'] : [];
        $encoded = wp_json_encode($contract);
        $contract_hash = is_string($encoded) ? hash('sha256', $encoded) : '';
        if (1 !== preg_match('/^[a-f0-9]{64}$/D', $contract_hash)) {
            return false;
        }

        $has_stage = false;
        foreach (
            [
                '_arraysubs_switch_local_contract',
                '_arraysubs_switch_credit_contract',
                '_arraysubs_switch_event_contract',
            ] as $meta_key
        ) {
            $stored = trim((string) $order->get_meta($meta_key, true));
            if ('' === $stored) {
                continue;
            }

            if (! hash_equals($contract_hash, $stored)) {
                return false;
            }
            $has_stage = true;
        }

        $recovery_contract = trim((string) get_post_meta(
            (int) ($context['subscription_id'] ?? 0),
            '_arraysubs_last_plan_switch_contract',
            true
        ));

        return $has_stage
            || ('' !== $recovery_contract && hash_equals($contract_hash, $recovery_contract));
    }

    /**
     * Reconcile or create the one full refund for a charged switch that could
     * not update its recurring Paddle agreement.
     *
     * @param \WC_Order $order       Paid plan-switch order.
     * @param array     $context     Authenticated provider context.
     * @param array     $transaction Authoritative completed transaction.
     * @return string pending, approved, rejected, reversed, or error.
     */
    private function compensatePaddlePlanSwitchPayment(
        \WC_Order $order,
        array $context,
        array $transaction
    ): string {
        $transaction_id = trim((string) ($transaction['id'] ?? ''));
        $pending_local_compensation = $order->get_meta(
            '_arraysubs_switch_compensation_pending',
            true
        );
        $completed_local_compensation = $order->get_meta(
            '_arraysubs_switch_compensated',
            true
        );
        $has_local_compensation_state = is_array($pending_local_compensation)
            || is_array($completed_local_compensation);
        $compensation_key = $this->getPaddlePlanSwitchCompensationKey(
            $order->get_id(),
            $transaction_id
        );
        $reason = sprintf(
            'ArraySubs plan switch compensation %s',
            $compensation_key
        );

        if (
            ! $this->ownsPaddlePlanSwitchRefundLocks(
                $order,
                (array) ($context['contract'] ?? [])
            )
            || ! ActionScheduler::ownsLock(
                ActionScheduler::HOOK_SUBSCRIPTION_MUTATION,
                [(int) ($context['subscription_id'] ?? 0)],
                HOUR_IN_SECONDS
            )
            || ! ActionScheduler::ownsLock(
                ActionScheduler::HOOK_GATEWAY_ORDER_PAYMENT,
                [$order->get_id()],
                HOUR_IN_SECONDS
            )
            || empty($context['valid'])
            || ! empty($context['remote_aligned'])
            || (! $order->is_paid() && ! $has_local_compensation_state)
            || ! is_wp_error(
                PlanManager::getAuthenticatedProrationFinalizationEvidence($order)
            )
            || ! $this->paddlePlanSwitchCompletedEvidenceMatches(
                $order,
                $transaction,
                $context,
                $transaction_id
            )
            || ! in_array(
                $this->getPaddlePlanSwitchRemoteDisposition($context),
                ['old', 'source_terminal'],
                true
            )
        ) {
            return 'error';
        }

        // Revalidate local refund capacity only after owning the same lock used
        // by every normal WooCommerce refund. Provider money must never move if
        // a local/admin refund already consumed any part of this charge.
        $order = $this->reloadOrder($order->get_id());
        if (! $order instanceof \WC_Order) {
            return 'error';
        }

        if (! $has_local_compensation_state && '' === trim((string) $order->get_meta(
            self::META_PADDLE_PLAN_SWITCH_COMPENSATION_KEY,
            true
        ))) {
            $contract = is_array($context['contract'] ?? null)
                ? $context['contract']
                : [];
            $decimals = absint($contract['price_decimals'] ?? wc_get_price_decimals());
            $expected_remaining = wc_format_decimal(
                (string) ($contract['order_total'] ?? ''),
                $decimals
            );
            $actual_remaining = wc_format_decimal(
                $order->get_remaining_refund_amount(),
                $decimals
            );
            if (
                '' === $expected_remaining
                || ! hash_equals($expected_remaining, $actual_remaining)
                || ! empty($order->get_refunds())
            ) {
                $this->addPaddlePlanSwitchRecoveryNote(
                    $order,
                    __('The charged Paddle plan switch already has local refund activity. Automatic provider compensation was stopped for urgent manual review.', 'arraysubs')
                );
                return 'error';
            }
        }

        $adjustments = $this->getApi()->listAllAdjustments([
            'transaction_id' => $transaction_id,
            'action'         => 'refund',
            'status'         => 'pending_approval,approved,rejected,reversed',
        ]);
        if (is_wp_error($adjustments)) {
            return 'error';
        }

        $settlement = $this->getPaddlePlanSwitchSettlement(
            $transaction,
            $this->formatAmountForPaddle(
                (string) $order->get_total(),
                strtoupper((string) $order->get_currency())
            ),
            true
        );
        if (empty($settlement['valid'])) {
            return 'error';
        }
        if (! $this->paddlePlanSwitchSettlementIsFullyCompensable($settlement)) {
            $first_adjustment = reset($adjustments);
            $first_adjustment = is_array($first_adjustment)
                ? $first_adjustment
                : [];
            $blocked = $this->persistBlockedPaddlePlanSwitchRefundObservation(
                $order,
                $first_adjustment,
                'customer_credit_compensation_incomplete',
                (int) ($context['subscription_id'] ?? 0),
                $transaction_id
            );
            if ($blocked) {
                $this->addPaddlePlanSwitchRecoveryNote(
                    $order,
                    __('This Paddle plan-switch charge used customer credit. Automatic cash-only compensation was stopped because Paddle does not prove that the consumed credit was restored. Manual settlement review is required.', 'arraysubs')
                );
            }

            return 'error';
        }

        $matches = [];
        $covering_refunds = [];
        $other_refunds = [];
        foreach ((array) $adjustments as $adjustment) {
            if (
                ! is_array($adjustment)
                || is_wp_error($this->getPaddleAdjustmentTimestamps($adjustment))
            ) {
                $this->persistBlockedPaddlePlanSwitchRefundObservation(
                    $order,
                    is_array($adjustment) ? $adjustment : [],
                    'malformed_adjustment_timestamps',
                    (int) ($context['subscription_id'] ?? 0),
                    $transaction_id
                );
                return 'error';
            }

            if ($this->paddlePlanSwitchCompensationMatches(
                $adjustment,
                $order,
                $context,
                $transaction,
                $reason
            )) {
                $matches[] = $adjustment;
            } elseif ($this->paddlePlanSwitchCompensationMatches(
                $adjustment,
                $order,
                $context,
                $transaction,
                null
            )) {
                $covering_refunds[] = $adjustment;
            } else {
                $other_refunds[] = $adjustment;
            }
        }

        if (empty($matches) && 1 === count($covering_refunds)) {
            $matches = $covering_refunds;
            $covering_refunds = [];
        }

        if (
            count($matches) > 1
            || ! empty($covering_refunds)
            || ! empty($other_refunds)
        ) {
            $this->addPaddlePlanSwitchRecoveryNote(
                $order,
                __('Paddle already has another or ambiguous refund for this charged plan switch. Manual review is required before any compensation retry.', 'arraysubs')
            );
            return 'error';
        }

        if (empty($matches)) {
            $stored_key = trim((string) $order->get_meta(
                self::META_PADDLE_PLAN_SWITCH_COMPENSATION_KEY,
                true
            ));
            if ('' !== $stored_key && ! hash_equals($compensation_key, $stored_key)) {
                return 'error';
            }

            if (
                '' !== $stored_key
                && 'creation_rejected' === (string) $order->get_meta(
                    self::META_PADDLE_PLAN_SWITCH_COMPENSATION_STATUS,
                    true
                )
            ) {
                return 'rejected';
            }

            if ('' === $stored_key) {
                $this->persistOrderGatewayMeta(
                    $order,
                    [self::META_PADDLE_PLAN_SWITCH_COMPENSATION_KEY => $compensation_key]
                );
                $order = $this->reloadOrder($order->get_id());
                if (
                    ! $order instanceof \WC_Order
                    || ! hash_equals(
                        $compensation_key,
                        (string) $order->get_meta(
                            self::META_PADDLE_PLAN_SWITCH_COMPENSATION_KEY,
                            true
                        )
                    )
                ) {
                    return 'error';
                }

                $created = $this->getApi()->createAdjustment([
                    'action'         => 'refund',
                    'type'           => 'full',
                    'transaction_id' => $transaction_id,
                    'reason'         => $reason,
                ]);
                if (is_wp_error($created)) {
                    $error_data = $created->get_error_data();
                    $status_code = is_array($error_data)
                        ? (int) ($error_data['status_code'] ?? 0)
                        : 0;
                    if ($this->isDefinitivePaddleCreateFailure($status_code)) {
                        $this->persistOrderGatewayMeta(
                            $order,
                            [
                                self::META_PADDLE_PLAN_SWITCH_COMPENSATION_STATUS => 'creation_rejected',
                            ]
                        );
                        $this->addPaddlePlanSwitchRecoveryNote(
                            $order,
                            __('Paddle definitively rejected the automatic full refund for this charged plan switch. Urgent manual review is required.', 'arraysubs')
                        );
                        return 'rejected';
                    }
                }
                if (
                    ! is_wp_error($created)
                    && is_array($created)
                ) {
                    if (is_wp_error($this->getPaddleAdjustmentTimestamps($created))) {
                        $this->persistBlockedPaddlePlanSwitchRefundObservation(
                            $order,
                            $created,
                            'malformed_adjustment_timestamps',
                            (int) ($context['subscription_id'] ?? 0),
                            $transaction_id
                        );
                        return 'error';
                    }

                    if ($this->paddlePlanSwitchCompensationMatches(
                        $created,
                        $order,
                        $context,
                        $transaction,
                        $reason
                    )) {
                        $matches[] = $created;
                    }
                }
            }

            // A persisted reservation with no exact remote match is the
            // response-lost state. Never POST again; the next pass performs a
            // fresh bounded list reconciliation.
            if (empty($matches)) {
                return 'pending';
            }
        }

        $adjustment = reset($matches);
        $adjustment_id = (string) ($adjustment['id'] ?? '');
        $status = sanitize_key((string) ($adjustment['status'] ?? ''));
        $this->persistOrderGatewayMeta(
            $order,
            [
                self::META_PADDLE_PLAN_SWITCH_COMPENSATION_ID     => $adjustment_id,
                self::META_PADDLE_PLAN_SWITCH_COMPENSATION_STATUS => $status,
            ]
        );

        if ('approved' === $status) {
            if (is_array($completed_local_compensation)) {
                return 'approved';
            }

            if (! method_exists(PlanManager::class, 'compensatePaidProrationOrder')) {
                return 'error';
            }

            $compensated = PlanManager::compensatePaidProrationOrder(
                (int) ($context['subscription_id'] ?? 0),
                $order->get_id(),
                $transaction_id,
                $adjustment_id,
                __('Paddle refunded the charged plan switch because the recurring agreement could not be updated safely.', 'arraysubs')
            );

            return is_wp_error($compensated) ? 'error' : 'approved';
        }

        if (in_array($status, ['rejected', 'reversed'], true)) {
            $this->addPaddlePlanSwitchRecoveryNote(
                $order,
                'rejected' === $status
                    ? __('Paddle rejected the automatic full refund for this failed paid plan switch. Urgent manual review is required.', 'arraysubs')
                    : __('Paddle reversed the automatic full refund for this failed paid plan switch. Urgent manual review is required.', 'arraysubs')
            );
        }

        return 'pending_approval' === $status ? 'pending' : $status;
    }

    /**
     * Validate every immutable field on one compensation adjustment.
     *
     * @param array     $adjustment  Paddle adjustment.
     * @param \WC_Order $order       Paid plan-switch order.
     * @param array     $context     Authenticated provider context.
     * @param array     $transaction Authoritative transaction.
     * @param string|null $reason    Exact HMAC-bearing reason, or null for any
     *                               authoritative full refund covering the charge.
     * @return bool True only for the exact full refund.
     */
    private function paddlePlanSwitchCompensationMatches(
        array $adjustment,
        \WC_Order $order,
        array $context,
        array $transaction,
        ?string $reason
    ): bool {
        $status = sanitize_key((string) ($adjustment['status'] ?? ''));
        $currency = strtoupper((string) $order->get_currency());
        $settlement = $this->getPaddlePlanSwitchSettlement(
            $transaction,
            $this->formatAmountForPaddle(
                (string) $order->get_total(),
                $currency
            ),
            true
        );
        $adjustment_totals = is_array($adjustment['totals'] ?? null)
            ? $adjustment['totals']
            : [];
        $subtotal = $this->getStrictPaddleMinorAmount(
            $adjustment_totals['subtotal'] ?? null
        );
        $tax = $this->getStrictPaddleMinorAmount(
            $adjustment_totals['tax'] ?? null
        );
        $total = $this->getStrictPaddleMinorAmount(
            $adjustment_totals['total'] ?? null
        );

        return $this->paddlePlanSwitchAdjustmentIdentityMatches(
            $adjustment,
            $order,
            $context,
            (string) ($transaction['id'] ?? '')
        )
            && 'full' === sanitize_key((string) ($adjustment['type'] ?? ''))
            && in_array($status, ['pending_approval', 'approved', 'rejected', 'reversed'], true)
            && (
                null === $reason
                || hash_equals($reason, (string) ($adjustment['reason'] ?? ''))
            )
            && ! empty($settlement['valid'])
            && null !== $subtotal
            && null !== $tax
            && null !== $total
            && $total > 0
            && $subtotal <= PHP_INT_MAX - $tax
            && $subtotal + $tax === $total
            // Paddle's documented `full` adjustment covers grand_total: the
            // cash due after customer credit, never the signed gross value.
            && $total === (int) $settlement['cash_total'];
    }

    /**
     * Match immutable adjustment identity without assuming it is a safe full
     * refund.
     *
     * Signed partial, malformed, or unknown-status refund events still need to
     * resolve to their exact plan-switch order so a durable fail-closed marker
     * can be stored before any payment-finalization replay. Amount, type, and
     * status validation deliberately remain in the stricter matcher above.
     *
     * @param array     $adjustment    Signed or authoritative adjustment.
     * @param \WC_Order $order         Exact plan-switch order.
     * @param array     $context       Authenticated provider context.
     * @param string    $transaction_id Exact one-time transaction ID.
     * @return bool
     */
    private function paddlePlanSwitchAdjustmentIdentityMatches(
        array $adjustment,
        \WC_Order $order,
        array $context,
        string $transaction_id
    ): bool {
        return 1 === preg_match(
            '/^adj_[A-Za-z0-9_-]+$/D',
            (string) ($adjustment['id'] ?? '')
        )
            && 1 === preg_match('/^txn_[A-Za-z0-9_-]+$/D', $transaction_id)
            && 'refund' === sanitize_key((string) ($adjustment['action'] ?? ''))
            && hash_equals(
                $transaction_id,
                (string) ($adjustment['transaction_id'] ?? '')
            )
            && empty($adjustment['subscription_id'])
            && hash_equals(
                (string) ($context['remote_customer_id'] ?? ''),
                (string) ($adjustment['customer_id'] ?? '')
            )
            && hash_equals(
                strtoupper((string) $order->get_currency()),
                strtoupper((string) ($adjustment['currency_code'] ?? ''))
            );
    }

    /**
     * Validate signed refund facts that do not require a provider read.
     *
     * A signed adjustment with the exact immutable identity can still be a
     * partial refund, carry an impossible initial status, or contain malformed
     * totals. The exact covering amount depends on authoritative transaction
     * credit data and is checked after that independent provider read.
     *
     * @param array     $adjustment Signed adjustment payload.
     * @param \WC_Order $order      Exact signed plan-switch order.
     * @param array     $context    Authenticated provider context.
     * @return bool True only for a structurally possible full refund.
     */
    private function paddlePlanSwitchSignedRefundShapeMatches(
        array $adjustment,
        \WC_Order $order,
        array $context
    ): bool {
        $totals = is_array($adjustment['totals'] ?? null)
            ? $adjustment['totals']
            : [];
        $subtotal = $this->getStrictPaddleMinorAmount($totals['subtotal'] ?? null);
        $tax = $this->getStrictPaddleMinorAmount($totals['tax'] ?? null);
        $total = $this->getStrictPaddleMinorAmount($totals['total'] ?? null);
        $status = sanitize_key((string) ($adjustment['status'] ?? ''));

        return 'full' === sanitize_key((string) ($adjustment['type'] ?? ''))
            && in_array($status, ['pending_approval', 'approved', 'rejected'], true)
            && null !== $subtotal
            && null !== $tax
            && null !== $total
            && $total > 0
            && $subtotal <= PHP_INT_MAX - $tax
            && $subtotal + $tax === $total;
    }

    /**
     * Merge two observations for one exact adjustment without moving its
     * state backwards because an eventually-consistent list response is stale.
     *
     * @param string $stored_status   Durable prior signed/listed status.
     * @param string $observed_status Newly observed signed/listed status.
     * @return string Effective status, or an empty string on conflict.
     */
    private function mergePaddlePlanSwitchRefundStatus(
        string $stored_status,
        string $observed_status
    ): string {
        $allowed = ['pending_approval', 'approved', 'rejected', 'reversed'];
        $stored_status = sanitize_key($stored_status);
        $observed_status = sanitize_key($observed_status);
        if (! in_array($observed_status, $allowed, true)) {
            return '';
        }

        if ('' === $stored_status) {
            return 'reversed' === $observed_status ? '' : $observed_status;
        }

        if (! in_array($stored_status, $allowed, true)) {
            return '';
        }

        if (hash_equals($stored_status, $observed_status)) {
            return $stored_status;
        }

        // Paddle documents only pending -> approved or pending -> rejected for
        // refunds, with approved and rejected both final. Preserve an older
        // decisive state against a stale pending response, but fail closed on
        // every impossible decisive transition (including pending/approved ->
        // reversed for a refund adjustment). The signed webhook handler then
        // persists that conflict in the durable blocked-observation marker.
        if ('pending_approval' === $stored_status) {
            return in_array($observed_status, ['approved', 'rejected'], true)
                ? $observed_status
                : '';
        }
        if ('pending_approval' === $observed_status) {
            return $stored_status;
        }

        return '';
    }

    /**
     * Authenticate the durable compensation reservation for one charge.
     *
     * @param int    $order_id       Local order ID.
     * @param string $transaction_id Paddle transaction ID.
     * @return string HMAC reservation token.
     */
    private function getPaddlePlanSwitchCompensationKey(
        int $order_id,
        string $transaction_id
    ): string {
        $payload = wp_json_encode([
            'environment'    => $this->getPaddleEnvironment(),
            'site_url'       => arraysubs_get_site_identity_key(),
            'order_id'       => $order_id,
            'transaction_id' => $transaction_id,
            'purpose'        => 'paddle_plan_switch_full_refund',
        ]);
        $secret = function_exists('wp_salt')
            ? wp_salt('secure_auth')
            : (defined('SECURE_AUTH_KEY') ? (string) SECURE_AUTH_KEY : 'arraysubs-paddle-compensation');

        return hash_hmac('sha256', (string) $payload, $secret);
    }

    /**
     * Resolve every refund lock covered by a signed plan-switch contract.
     *
     * The paid-cycle source precedes the switch charge in the global lock
     * order. Sorting numeric IDs keeps independent provider/webhook workers in
     * the same deterministic order even when the source ID is newer.
     *
     * @param mixed $order    Candidate authenticated switch order.
     * @param array $contract Authenticated core contract.
     * @return int[] Sorted unique order IDs.
     * @throws \RuntimeException When credit has no source order.
     */
    private function getPaddlePlanSwitchRefundLockIds(
        \WC_Order $order,
        array $contract
    ): array {
        $credit = (float) ($contract['proration']['credit_amount'] ?? 0);
        $source_order_id = absint($contract['credit_source']['order_id'] ?? 0);
        if ($credit > 0 && $source_order_id <= 0) {
            throw new \RuntimeException('Paddle plan-switch credit has no authenticated source order.');
        }

        $order_ids = [$order->get_id()];
        if ($source_order_id > 0) {
            $order_ids[] = $source_order_id;
        }
        $order_ids = array_values(array_unique(array_map('absint', $order_ids)));
        sort($order_ids, SORT_NUMERIC);

        return $order_ids;
    }

    /**
     * Acquire a sorted plan-switch refund-lock set.
     *
     * @param int[] $order_ids Order IDs in canonical order.
     * @return int[] Successfully acquired IDs.
     * @throws \RuntimeException When any lock cannot be acquired.
     */
    private function acquirePaddlePlanSwitchRefundLocks(array $order_ids): array
    {
        $acquired = [];
        try {
            foreach ($order_ids as $order_id) {
                $this->acquireOrderRefundLock(absint($order_id));
                $acquired[] = absint($order_id);
            }
        } catch (\Throwable $throwable) {
            $this->releasePaddlePlanSwitchRefundLocks($acquired);
            throw $throwable;
        }

        return $acquired;
    }

    /**
     * Release a plan-switch refund-lock set in reverse order.
     *
     * @param int[] $order_ids Acquired order IDs.
     * @return void
     */
    private function releasePaddlePlanSwitchRefundLocks(array $order_ids): void
    {
        foreach (array_reverse($order_ids) as $order_id) {
            ActionScheduler::releaseLock(
                ActionScheduler::HOOK_ORDER_REFUND_CREATION,
                [absint($order_id)]
            );
        }
    }

    /**
     * Verify ownership of every source/switch refund lock.
     *
     * @param \WC_Order $order    Authenticated switch order.
     * @param array     $contract Authenticated core contract.
     * @return bool
     */
    private function ownsPaddlePlanSwitchRefundLocks(
        $order,
        array $contract
    ): bool {
        if (! $order instanceof \WC_Order) {
            return false;
        }

        try {
            $order_ids = $this->getPaddlePlanSwitchRefundLockIds($order, $contract);
        } catch (\Throwable $throwable) {
            return false;
        }

        foreach ($order_ids as $order_id) {
            if (! ActionScheduler::ownsLock(
                ActionScheduler::HOOK_ORDER_REFUND_CREATION,
                [$order_id],
                HOUR_IN_SECONDS
            )) {
                return false;
            }
        }

        return true;
    }

    /**
     * Persist an authenticated provider-clock boundary after finalization.
     *
     * Core invokes this callback after its terminal HMAC is durable, while it
     * still owns the refund, subscription, and payment locks and retains the
     * pending-order claim. Paddle's complete adjustment list must be empty at
     * this boundary. Any provider adjustment already visible is necessarily
     * pre-finalization or concurrent and therefore requires manual review.
     *
     * @param mixed      $result       Current post-finalize result.
     * @param \WC_Order  $order        Authenticated finalized order.
     * @param mixed      $subscription Final subscription post.
     * @param array      $contract     Authenticated core contract.
     * @param string     $manager      Core manager class name.
     * @return true|\WP_Error
     */
    public function persistPlanSwitchRefundOrderingFence(
        $result,
        \WC_Order $order,
        $subscription,
        array $contract,
        string $manager
    ) {
        if (is_wp_error($result)) {
            return $result;
        }

        if (! $this->paddlePlanSwitchContractNeedsHandling($subscription, $contract)) {
            return $result;
        }

        $order_id = $order->get_id();
        $subscription_id = absint($contract['subscription_id'] ?? 0);
        $transaction_id = trim((string) $order->get_meta(
            '_paddle_transaction_id',
            true
        ));
        if (
            $result !== true
            || ! hash_equals(PlanManager::class, $manager)
            || ! $subscription instanceof \WP_Post
            || (int) $subscription->ID !== $subscription_id
            || ! $this->paddlePlanSwitchCoreContractMatches(
                $order,
                $subscription,
                $contract
            )
            || ! $this->ownsPaddlePlanSwitchRefundLocks($order, $contract)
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
            || 1 !== preg_match('/^txn_[A-Za-z0-9_-]+$/D', $transaction_id)
            || ! hash_equals($transaction_id, trim((string) $order->get_transaction_id()))
        ) {
            return new \WP_Error(
                'paddle_plan_switch_refund_fence_prerequisite_failed',
                __('The Paddle refund-ordering boundary could not be established safely.', 'arraysubs')
            );
        }

        $evidence = PlanManager::getAuthenticatedProrationFinalizationEvidence($order);
        $context = $this->getPaddlePlanSwitchContext($order, false, true);
        if (
            is_wp_error($evidence)
            || ! is_array($evidence)
            || (int) ($evidence['order_id'] ?? 0) !== $order_id
            || (int) ($evidence['subscription_id'] ?? 0) !== $subscription_id
            || $contract !== (array) ($evidence['contract'] ?? [])
            || empty($context['valid'])
            || $subscription_id !== (int) ($context['subscription_id'] ?? 0)
            || $contract !== (array) ($context['contract'] ?? [])
        ) {
            $this->schedulePaddlePlanSwitchRecovery(
                $subscription_id,
                $order_id,
                $transaction_id,
                1,
                MINUTE_IN_SECONDS
            );

            return new \WP_Error(
                'paddle_plan_switch_refund_fence_evidence_invalid',
                __('The finalized plan-switch evidence could not be authenticated for Paddle.', 'arraysubs')
            );
        }

        $stored_marker = $order->get_meta(
            self::META_PADDLE_PLAN_SWITCH_REFUND_FENCE,
            true
        );
        if ('' !== $stored_marker) {
            if (
                is_array($stored_marker)
                && $this->paddlePlanSwitchRefundFenceMatches(
                    $stored_marker,
                    $order,
                    $evidence,
                    $transaction_id
                )
            ) {
                return true;
            }

            $this->schedulePaddlePlanSwitchRecovery(
                $subscription_id,
                $order_id,
                $transaction_id,
                1,
                DAY_IN_SECONDS
            );

            return new \WP_Error(
                'paddle_plan_switch_refund_fence_conflict',
                __('Stored Paddle refund-ordering evidence is invalid. Manual review is required.', 'arraysubs')
            );
        }

        $transaction_orders = $this->findOrdersByPaddleTransaction($transaction_id);
        $transaction = $this->getApi()->getTransaction($transaction_id);
        if (
            1 !== count($transaction_orders)
            || (int) $transaction_orders[0]->get_id() !== $order_id
            || is_wp_error($transaction)
            || ! is_array($transaction)
            || ! $this->paddlePlanSwitchCompletedEvidenceMatches(
                $order,
                $transaction,
                $context,
                $transaction_id
            )
        ) {
            $this->schedulePaddlePlanSwitchRecovery(
                $subscription_id,
                $order_id,
                $transaction_id,
                1,
                MINUTE_IN_SECONDS
            );

            return new \WP_Error(
                'paddle_plan_switch_refund_fence_transaction_invalid',
                __('The exact Paddle plan-switch transaction could not be reverified.', 'arraysubs')
            );
        }

        $fenced_list = $this->getApi()->listAllAdjustmentsWithProviderFence([
            'transaction_id' => $transaction_id,
            'action'         => 'refund',
        ]);
        if (is_wp_error($fenced_list)) {
            $this->schedulePaddlePlanSwitchRecovery(
                $subscription_id,
                $order_id,
                $transaction_id,
                1,
                MINUTE_IN_SECONDS
            );

            return new \WP_Error(
                'paddle_plan_switch_refund_fence_unavailable',
                __('Paddle refund-ordering evidence is temporarily unavailable.', 'arraysubs')
            );
        }

        $adjustments = is_array($fenced_list['adjustments'] ?? null)
            ? $fenced_list['adjustments']
            : null;
        $provider_fence = filter_var(
            $fenced_list['provider_fence_end_ns'] ?? null,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );
        if (null === $adjustments || false === $provider_fence) {
            $this->schedulePaddlePlanSwitchRecovery(
                $subscription_id,
                $order_id,
                $transaction_id,
                1,
                MINUTE_IN_SECONDS
            );

            return new \WP_Error(
                'paddle_plan_switch_refund_fence_response_invalid',
                __('Paddle returned invalid refund-ordering evidence.', 'arraysubs')
            );
        }

        if (! empty($adjustments)) {
            $first_adjustment = is_array(reset($adjustments))
                ? reset($adjustments)
                : [];
            return $this->blockPaddlePlanSwitchRefundTiming(
                $order,
                $first_adjustment,
                count($adjustments) > 1
                    ? 'pre_or_concurrent_adjustments'
                    : 'pre_or_concurrent_adjustment',
                $subscription_id,
                $transaction_id
            );
        }

        // Re-read all local evidence after the network boundary. Locks prevent
        // local lifecycle/refund writers, but this detects storage corruption
        // or a changed provider binding before the HMAC is committed.
        $order = $this->reloadOrder($order_id);
        $fresh_evidence = $order instanceof \WC_Order
            ? PlanManager::getAuthenticatedProrationFinalizationEvidence($order)
            : new \WP_Error('paddle_plan_switch_order_missing');
        $fresh_context = $order instanceof \WC_Order
            ? $this->getPaddlePlanSwitchContext($order, false, true)
            : [];
        if (
            ! $order instanceof \WC_Order
            || is_wp_error($fresh_evidence)
            || ! is_array($fresh_evidence)
            || $evidence !== $fresh_evidence
            || empty($fresh_context['valid'])
            || $contract !== (array) ($fresh_context['contract'] ?? [])
            || ! hash_equals(
                $transaction_id,
                trim((string) $order->get_transaction_id())
            )
        ) {
            $this->schedulePaddlePlanSwitchRecovery(
                $subscription_id,
                $order_id,
                $transaction_id,
                1,
                MINUTE_IN_SECONDS
            );

            return new \WP_Error(
                'paddle_plan_switch_refund_fence_state_changed',
                __('The finalized Paddle plan-switch state changed while its refund boundary was being established.', 'arraysubs')
            );
        }

        $marker = [
            'version' => self::PADDLE_PLAN_SWITCH_REFUND_FENCE_VERSION,
            'order_id' => $order_id,
            'subscription_id' => $subscription_id,
            'contract_fingerprint' => (string) $fresh_evidence['fingerprint'],
            'transaction_id' => $transaction_id,
            'processed_at' => (string) $fresh_evidence['processed_at'],
            'processed_signature' => (string) $fresh_evidence['processed_signature'],
            'event_signature' => (string) $fresh_evidence['event_signature'],
            'provider_fence_end_ns' => (string) $provider_fence,
        ];
        $marker['signature'] = $this->signPaddlePlanSwitchRefundFence($marker);
        $order->update_meta_data(
            self::META_PADDLE_PLAN_SWITCH_REFUND_FENCE,
            $marker
        );
        $order->save();

        $order = $this->reloadOrder($order_id);
        $stored_marker = $order instanceof \WC_Order
            ? $order->get_meta(
                self::META_PADDLE_PLAN_SWITCH_REFUND_FENCE,
                true
            )
            : null;
        if (
            ! $order instanceof \WC_Order
            || ! is_array($stored_marker)
            || $marker !== $stored_marker
            || ! $this->paddlePlanSwitchRefundFenceMatches(
                $stored_marker,
                $order,
                $fresh_evidence,
                $transaction_id
            )
        ) {
            $this->schedulePaddlePlanSwitchRecovery(
                $subscription_id,
                $order_id,
                $transaction_id,
                1,
                MINUTE_IN_SECONDS
            );

            return new \WP_Error(
                'paddle_plan_switch_refund_fence_persistence_failed',
                __('The Paddle refund-ordering evidence was not persisted.', 'arraysubs')
            );
        }

        return true;
    }
}
