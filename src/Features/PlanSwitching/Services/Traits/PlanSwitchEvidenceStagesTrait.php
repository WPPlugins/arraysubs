<?php

/**
 * Plan Switch Evidence Stages Trait
 *
 * Split from PlanManager.php — verbatim method moves only, no logic changes.
 *
 * @package ArraySubs\Features\PlanSwitching\Services\Traits
 */

namespace ArraySubs\Features\PlanSwitching\Services\Traits;

defined('ABSPATH') || exit;


trait PlanSwitchEvidenceStagesTrait
{
    /**
     * Reject stage markers belonging to any other contract.
     *
     * @param \WC_Order $order                Plan-switch order.
     * @param string    $contract_fingerprint Expected contract key.
     * @return true|\WP_Error
     */
    private static function assertOrderStageMarkers(\WC_Order $order, string $contract_fingerprint)
    {
        foreach ([self::STAGE_LOCAL_META, self::STAGE_CREDIT_META, self::STAGE_EVENT_META] as $meta_key) {
            $stored = (string) $order->get_meta($meta_key);
            if ($stored !== '' && !hash_equals($contract_fingerprint, $stored)) {
                return new \WP_Error(
                    'plan_switch_stage_mismatch',
                    __('The plan-switch retry state does not match its payment contract.', 'arraysubs')
                );
            }
        }

        return true;
    }

    /**
     * Whether cancellation work newer than the paid switch is present.
     *
     * Status changes are validated separately. These two fields cover the
     * pending-cancellation lifecycle, which deliberately keeps an active/trial
     * post status and could otherwise be erased by a recovery replay.
     *
     * @param int $subscription_id Subscription ID.
     * @return bool
     */
    private static function hasPendingCancellationState(int $subscription_id): bool
    {
        return (bool) get_post_meta($subscription_id, '_waiting_cancellation', true)
            || '' !== (string) get_post_meta(
                $subscription_id,
                '_cancellation_scheduled_date',
                true
            );
    }

    /**
     * Persist or recover the signed context for retryable completion listeners.
     *
     * @param \WC_Order $order                Plan-switch order.
     * @param string    $contract_fingerprint Authenticated contract key.
     * @return array|\WP_Error Listener context or validation error.
     */
    private static function getOrCreateFinalizationEventContext(
        \WC_Order $order,
        array $contract,
        string $contract_fingerprint
    ) {
        $stored = $order->get_meta(self::EVENT_CONTEXT_META, true);

        if ('' === $stored) {
            $evidence = [
                'version' => self::FINALIZATION_EVIDENCE_VERSION,
                'contract_key' => $contract_fingerprint,
                'order_id' => $order->get_id(),
                'subscription_id' => absint($contract['subscription_id']),
                'event_time' => current_time('mysql', true),
            ];
            $stored = $evidence;
            $stored['signature'] = self::signFinalizationEvidence(
                'plan_switch_completed_event',
                $evidence
            );

            $order->update_meta_data(self::EVENT_CONTEXT_META, $stored);
            $order->save();
            $order = self::reloadOrder($order->get_id());
            if (!$order instanceof \WC_Order) {
                return new \WP_Error(
                    'plan_switch_event_context_persist_failed',
                    __('The plan-switch completion event context could not be stored.', 'arraysubs')
                );
            }

            $stored = $order->get_meta(self::EVENT_CONTEXT_META, true);
        }

        if (!self::isValidFinalizationEventContext(
            $stored,
            $order,
            $contract,
            $contract_fingerprint
        )) {
            return new \WP_Error(
                'plan_switch_event_context_mismatch',
                __('The plan-switch completion event context could not be authenticated.', 'arraysubs')
            );
        }

        return [
            'contract_key' => $contract_fingerprint,
            'event_id' => 'plan_switch:' . $contract_fingerprint,
            'order_id' => $order->get_id(),
            'event_time' => (string) $stored['event_time'],
        ];
    }

    /**
     * Validate the durable event context against the signed order contract.
     *
     * @param mixed     $stored               Stored event context.
     * @param \WC_Order $order                Plan-switch order.
     * @param array     $contract             Authenticated order contract.
     * @param string    $contract_fingerprint Authenticated contract key.
     * @return bool
     */
    private static function isValidFinalizationEventContext(
        $stored,
        \WC_Order $order,
        array $contract,
        string $contract_fingerprint
    ): bool {
        if (!is_array($stored)) {
            return false;
        }

        $evidence = [
            'version' => absint($stored['version'] ?? 0),
            'contract_key' => (string) ($stored['contract_key'] ?? ''),
            'order_id' => absint($stored['order_id'] ?? 0),
            'subscription_id' => absint($stored['subscription_id'] ?? 0),
            'event_time' => (string) ($stored['event_time'] ?? ''),
        ];
        $signature = (string) ($stored['signature'] ?? '');

        return self::FINALIZATION_EVIDENCE_VERSION === $evidence['version']
            && hash_equals($contract_fingerprint, $evidence['contract_key'])
            && $order->get_id() === $evidence['order_id']
            && absint($contract['subscription_id']) === $evidence['subscription_id']
            && self::isCanonicalUtcDate($evidence['event_time'])
            && 1 === preg_match('/^[a-f0-9]{64}$/D', $signature)
            && hash_equals(
                self::signFinalizationEvidence('plan_switch_completed_event', $evidence),
                $signature
            );
    }

    /**
     * Remove an unauthenticated terminal flag before retrying its missing stages.
     *
     * Conflicting contract keys remain fail-closed. Missing/torn evidence for
     * the same authenticated contract is repairable because every stage below
     * is assignment-based or independently idempotency-keyed.
     *
     * @param \WC_Order $order                Plan-switch order.
     * @param array     $contract             Authenticated order contract.
     * @param string    $contract_fingerprint Authenticated contract key.
     * @return \WC_Order|\WP_Error Fresh order or validation error.
     */
    private static function prepareProcessedMarkerForRetry(
        \WC_Order $order,
        string $contract_fingerprint
    ) {
        $processed_contract = (string) $order->get_meta(
            '_arraysubs_switch_processed_contract',
            true
        );
        if (
            '' !== $processed_contract
            && !hash_equals($contract_fingerprint, $processed_contract)
        ) {
            return new \WP_Error(
                'plan_switch_processed_contract_mismatch',
                __('The plan-switch completion marker belongs to a different contract.', 'arraysubs')
            );
        }

        if ('yes' !== (string) $order->get_meta('_arraysubs_switch_processed', true)) {
            return $order;
        }

        $order->delete_meta_data('_arraysubs_switch_processed');
        $order->save();
        $order = self::reloadOrder($order->get_id());

        if (
            !$order instanceof \WC_Order
            || 'yes' === (string) $order->get_meta('_arraysubs_switch_processed', true)
        ) {
            return new \WP_Error(
                'plan_switch_processed_marker_repair_failed',
                __('The incomplete plan-switch completion marker could not be repaired.', 'arraysubs')
            );
        }

        return $order;
    }

    /**
     * Commit the authenticated terminal marker with `processed=yes` last.
     *
     * @param \WC_Order $order                Plan-switch order.
     * @param array     $contract             Authenticated order contract.
     * @param string    $contract_fingerprint Authenticated contract key.
     * @return \WC_Order|\WP_Error Fresh order or persistence error.
     */
    private static function persistProcessedMarker(
        \WC_Order $order,
        array $contract,
        string $contract_fingerprint
    ) {
        foreach ([self::STAGE_LOCAL_META, self::STAGE_CREDIT_META, self::STAGE_EVENT_META] as $meta_key) {
            if (!hash_equals($contract_fingerprint, (string) $order->get_meta($meta_key, true))) {
                return new \WP_Error(
                    'plan_switch_processed_stages_incomplete',
                    __('The plan-switch completion stages are incomplete.', 'arraysubs')
                );
            }
        }

        $processed_at = current_time('mysql', true);
        $evidence = self::buildProcessedEvidence(
            $order,
            $contract,
            $contract_fingerprint,
            $processed_at
        );
        if (is_wp_error($evidence)) {
            return $evidence;
        }

        // Persist and verify every authenticated evidence field first. The
        // simple `yes` flag is a separate, final save and can never be the only
        // durable write produced by this implementation.
        $order->delete_meta_data('_arraysubs_switch_processed');
        $order->update_meta_data('_arraysubs_switch_processed_contract', $contract_fingerprint);
        $order->update_meta_data('_arraysubs_switch_processed_at', $processed_at);
        $order->update_meta_data(
            self::PROCESSED_SIGNATURE_META,
            self::signFinalizationEvidence('plan_switch_processed', $evidence)
        );
        $order->save();

        $order = self::reloadOrder($order->get_id());
        if (
            !$order instanceof \WC_Order
            || !self::hasAuthenticatedProcessedEvidence(
                $order,
                $contract,
                $contract_fingerprint,
                false
            )
        ) {
            return new \WP_Error(
                'plan_switch_processed_evidence_failed',
                __('The plan-switch completion evidence could not be stored.', 'arraysubs')
            );
        }

        $order->update_meta_data('_arraysubs_switch_processed', 'yes');
        $order->save();
        $order = self::reloadOrder($order->get_id());

        if (
            !$order instanceof \WC_Order
            || !self::hasAuthenticatedProcessedMarker(
                $order,
                $contract,
                $contract_fingerprint
            )
        ) {
            return new \WP_Error(
                'plan_switch_processed_marker_failed',
                __('The plan-switch completion marker could not be stored.', 'arraysubs')
            );
        }

        return $order;
    }

    /**
     * Whether all terminal evidence is complete and HMAC-authenticated.
     *
     * @param \WC_Order $order                Plan-switch order.
     * @param array     $contract             Authenticated order contract.
     * @param string    $contract_fingerprint Authenticated contract key.
     * @return bool
     */
    private static function hasAuthenticatedProcessedMarker(
        \WC_Order $order,
        array $contract,
        string $contract_fingerprint
    ): bool {
        return self::hasAuthenticatedProcessedEvidence(
            $order,
            $contract,
            $contract_fingerprint,
            true
        );
    }

    /**
     * Validate terminal evidence, optionally including its last `yes` commit.
     *
     * @param \WC_Order $order                Plan-switch order.
     * @param array     $contract             Authenticated order contract.
     * @param string    $contract_fingerprint Authenticated contract key.
     * @param bool      $require_commit        Whether `processed=yes` is required.
     * @return bool
     */
    private static function hasAuthenticatedProcessedEvidence(
        \WC_Order $order,
        array $contract,
        string $contract_fingerprint,
        bool $require_commit
    ): bool {
        if (
            ($require_commit && 'yes' !== (string) $order->get_meta('_arraysubs_switch_processed', true))
            || !hash_equals(
                $contract_fingerprint,
                (string) $order->get_meta('_arraysubs_switch_processed_contract', true)
            )
        ) {
            return false;
        }

        foreach ([self::STAGE_LOCAL_META, self::STAGE_CREDIT_META, self::STAGE_EVENT_META] as $meta_key) {
            if (!hash_equals($contract_fingerprint, (string) $order->get_meta($meta_key, true))) {
                return false;
            }
        }

        $processed_at = (string) $order->get_meta('_arraysubs_switch_processed_at', true);
        $evidence = self::buildProcessedEvidence(
            $order,
            $contract,
            $contract_fingerprint,
            $processed_at
        );
        if (is_wp_error($evidence)) {
            return false;
        }

        $signature = (string) $order->get_meta(self::PROCESSED_SIGNATURE_META, true);

        return 1 === preg_match('/^[a-f0-9]{64}$/D', $signature)
            && hash_equals(
                self::signFinalizationEvidence('plan_switch_processed', $evidence),
                $signature
            );
    }

    /**
     * Build the canonical terminal evidence covered by the processed HMAC.
     *
     * @param \WC_Order $order                Plan-switch order.
     * @param array     $contract             Authenticated order contract.
     * @param string    $contract_fingerprint Authenticated contract key.
     * @param string    $processed_at          Terminal commit time in UTC.
     * @return array|\WP_Error Evidence or validation error.
     */
    private static function buildProcessedEvidence(
        \WC_Order $order,
        array $contract,
        string $contract_fingerprint,
        string $processed_at
    ) {
        $event_context = $order->get_meta(self::EVENT_CONTEXT_META, true);
        if (
            !self::isCanonicalUtcDate($processed_at)
            || !self::isValidFinalizationEventContext(
                $event_context,
                $order,
                $contract,
                $contract_fingerprint
            )
        ) {
            return new \WP_Error(
                'plan_switch_processed_evidence_invalid',
                __('The plan-switch completion evidence is incomplete.', 'arraysubs')
            );
        }

        return [
            'version' => self::FINALIZATION_EVIDENCE_VERSION,
            'contract_key' => $contract_fingerprint,
            'order_id' => $order->get_id(),
            'subscription_id' => absint($contract['subscription_id']),
            'processed_at' => $processed_at,
            'event_signature' => (string) $event_context['signature'],
        ];
    }

    /**
     * Sign one canonical finalization evidence payload.
     *
     * @param string $purpose Domain-separation label.
     * @param array  $evidence Canonical evidence.
     * @return string
     */
    private static function signFinalizationEvidence(string $purpose, array $evidence): string
    {
        return hash_hmac(
            'sha256',
            sanitize_key($purpose) . '|' . self::encodeContractValue($evidence),
            wp_salt('auth')
        );
    }

    /**
     * Validate one canonical UTC MySQL datetime.
     *
     * @param string $value Candidate datetime.
     * @return bool
     */
    private static function isCanonicalUtcDate(string $value): bool
    {
        if (1 !== preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $value)) {
            return false;
        }

        $timestamp = strtotime($value . ' UTC');

        return false !== $timestamp && gmdate('Y-m-d H:i:s', $timestamp) === $value;
    }

    /**
     * Persist and re-read one durable finalization stage marker.
     *
     * @param \WC_Order $order                Plan-switch order.
     * @param string    $meta_key             Stage meta key.
     * @param string    $contract_fingerprint Contract key.
     * @return \WC_Order|\WP_Error Fresh order or error.
     */
    private static function persistOrderStage(
        \WC_Order $order,
        string $meta_key,
        string $contract_fingerprint
    ) {
        $order->update_meta_data($meta_key, $contract_fingerprint);
        $order->save();

        $fresh_order = self::reloadOrder($order->get_id());
        if (
            !$fresh_order instanceof \WC_Order
            || !hash_equals($contract_fingerprint, (string) $fresh_order->get_meta($meta_key))
        ) {
            return new \WP_Error(
                'plan_switch_stage_persist_failed',
                __('The plan-switch retry stage could not be stored.', 'arraysubs')
            );
        }

        return $fresh_order;
    }

    /**
     * Whether an exact contract-keyed subscription note already exists.
     *
     * @param int    $subscription_id Subscription ID.
     * @param string $event_type      Exact event key.
     * @return bool
     */
    private static function hasSubscriptionEventNote(int $subscription_id, string $event_type): bool
    {
        $note_ids = get_posts([
            'post_type' => 'arraysubs_sub_note',
            'post_status' => 'publish',
            'posts_per_page' => 1,
            'fields' => 'ids',
            'meta_query' => [
                [
                    'key' => '_subscription_id',
                    'value' => $subscription_id,
                    'compare' => '=',
                    'type' => 'NUMERIC',
                ],
                [
                    'key' => '_event_type',
                    'value' => sanitize_key($event_type),
                    'compare' => '=',
                ],
            ],
        ]);

        return !empty($note_ids);
    }
}
