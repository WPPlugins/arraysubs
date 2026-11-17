<?php

/**
 * Plan Switch Credit Reservation Trait
 *
 * Split from PlanManager.php — verbatim method moves only, no logic changes.
 *
 * @package ArraySubs\Features\PlanSwitching\Services\Traits
 */

namespace ArraySubs\Features\PlanSwitching\Services\Traits;

defined('ABSPATH') || exit;

use ArraySubs\Supports\ActionScheduler;

trait PlanSwitchCreditReservationTrait
{
    /**
     * Persist and verify one authenticated paid-cycle credit reservation.
     *
     * @param \WC_Order $switch_order Signed plan-switch order.
     * @param array     $contract     Authenticated contract payload.
     * @return true|\WP_Error
     */
    private static function persistProrationCreditReservation(
        \WC_Order $switch_order,
        array $contract
    ) {
        $amount = (float) ($contract['proration']['credit_amount'] ?? 0);
        $source_order_id = absint($contract['credit_source']['order_id'] ?? 0);

        if ($amount <= 0) {
            return 0 === $source_order_id
                ? true
                : new \WP_Error(
                    'plan_switch_credit_source_invalid',
                    __('The plan-switch paid-cycle source is invalid.', 'arraysubs')
                );
        }

        if (
            $source_order_id <= 0
            || !ActionScheduler::ownsLock(
                ActionScheduler::HOOK_ORDER_REFUND_CREATION,
                [$source_order_id],
                HOUR_IN_SECONDS
            )
        ) {
            return new \WP_Error(
                'plan_switch_credit_source_unlocked',
                __('The paid cycle could not be locked for plan-switch credit.', 'arraysubs')
            );
        }

        $source_order = self::reloadOrder($source_order_id);
        if (!$source_order instanceof \WC_Order) {
            return new \WP_Error(
                'plan_switch_credit_source_missing',
                __('The paid cycle used for plan-switch credit is missing.', 'arraysubs')
            );
        }

        $records = $source_order->meta_exists(self::CREDIT_RESERVATIONS_META)
            ? $source_order->get_meta(self::CREDIT_RESERVATIONS_META, true)
            : [];
        if (!is_array($records)) {
            return new \WP_Error(
                'plan_switch_credit_reservations_invalid',
                __('The paid cycle has invalid plan-switch credit reservations.', 'arraysubs')
            );
        }

        $switch_order_id = $switch_order->get_id();
        $fingerprint = self::hashContractValue($contract);
        $record = [
            'version' => 1,
            'source_order_id' => $source_order_id,
            'switch_order_id' => $switch_order_id,
            'subscription_id' => absint($contract['subscription_id'] ?? 0),
            'amount' => self::normalizeContractAmount(
                $amount,
                absint($contract['price_decimals'] ?? 0)
            ),
            'contract_key' => $fingerprint,
        ];

        if (isset($records[$switch_order_id]) && $records[$switch_order_id] !== $record) {
            return new \WP_Error(
                'plan_switch_credit_reservation_conflict',
                __('The paid cycle is reserved by different plan-switch evidence.', 'arraysubs')
            );
        }

        $records[$switch_order_id] = $record;
        ksort($records, SORT_NUMERIC);
        $source_order->update_meta_data(self::CREDIT_RESERVATIONS_META, $records);
        $source_order->save();

        return self::validateProrationCreditReservation($contract, $fingerprint);
    }

    /**
     * Verify that the source order retains this exact signed reservation.
     *
     * @param array       $contract    Signed plan-switch contract.
     * @param string|null $fingerprint Optional known fingerprint.
     * @return true|\WP_Error
     */
    private static function validateProrationCreditReservation(
        array $contract,
        ?string $fingerprint = null
    ) {
        $amount = (float) ($contract['proration']['credit_amount'] ?? 0);
        $source_order_id = absint($contract['credit_source']['order_id'] ?? 0);
        if ($amount <= 0) {
            return 0 === $source_order_id
                ? true
                : new \WP_Error(
                    'plan_switch_credit_source_invalid',
                    __('The plan-switch paid-cycle source is invalid.', 'arraysubs')
                );
        }

        $source_order = self::reloadOrder($source_order_id);
        $switch_order_id = absint($contract['order_id'] ?? 0);
        $records = $source_order instanceof \WC_Order
            ? $source_order->get_meta(self::CREDIT_RESERVATIONS_META, true)
            : null;
        $record = is_array($records) ? ($records[$switch_order_id] ?? null) : null;
        $fingerprint = $fingerprint ?: self::hashContractValue($contract);

        if (!is_array($record)) {
            $switch_order = self::reloadOrder($switch_order_id);
            if (
                $switch_order instanceof \WC_Order
                && self::hasAuthenticatedProrationCreditReservationRelease(
                    $switch_order,
                    $contract,
                    $fingerprint
                )
            ) {
                return true;
            }
        }

        if (
            !is_array($record)
            || 1 !== absint($record['version'] ?? 0)
            || absint($record['source_order_id'] ?? 0) !== $source_order_id
            || absint($record['switch_order_id'] ?? 0) !== $switch_order_id
            || absint($record['subscription_id'] ?? 0) !== absint($contract['subscription_id'] ?? 0)
            || !is_numeric($record['amount'] ?? null)
            || !hash_equals($fingerprint, (string) ($record['contract_key'] ?? ''))
            || self::normalizeContractAmount(
                $record['amount'],
                absint($contract['price_decimals'] ?? 0)
            ) !== self::normalizeContractAmount(
                $amount,
                absint($contract['price_decimals'] ?? 0)
            )
        ) {
            return new \WP_Error(
                'plan_switch_credit_reservation_missing',
                __('The paid-cycle plan-switch credit reservation could not be authenticated.', 'arraysubs')
            );
        }

        return true;
    }

    /**
     * Remove only this contract's still-pending source reservation.
     *
     * Finalized switches deliberately never call this method: their credit has
     * permanently consumed the corresponding paid-cycle refund capacity.
     *
     * @param \WC_Order $switch_order Signed plan-switch order.
     * @param array     $contract     Authenticated contract payload.
     * @return true|\WP_Error
     */
    private static function releaseProrationCreditReservation(
        \WC_Order $switch_order,
        array $contract,
        string $reason
    ) {
        $amount = (float) ($contract['proration']['credit_amount'] ?? 0);
        $source_order_id = absint($contract['credit_source']['order_id'] ?? 0);
        if ($amount <= 0 && 0 === $source_order_id) {
            return true;
        }

        if (
            $source_order_id <= 0
            || !ActionScheduler::ownsLock(
                ActionScheduler::HOOK_ORDER_REFUND_CREATION,
                [$source_order_id],
                HOUR_IN_SECONDS
            )
        ) {
            return new \WP_Error(
                'plan_switch_credit_source_unlocked',
                __('The paid-cycle credit reservation could not be released safely.', 'arraysubs')
            );
        }

        $source_order = self::reloadOrder($source_order_id);
        if (!$source_order instanceof \WC_Order) {
            return new \WP_Error(
                'plan_switch_credit_source_missing',
                __('The paid-cycle credit reservation source is missing.', 'arraysubs')
            );
        }

        $records = $source_order->meta_exists(self::CREDIT_RESERVATIONS_META)
            ? $source_order->get_meta(self::CREDIT_RESERVATIONS_META, true)
            : [];
        if (!is_array($records)) {
            return new \WP_Error(
                'plan_switch_credit_reservations_invalid',
                __('The paid cycle has invalid plan-switch credit reservations.', 'arraysubs')
            );
        }
        $switch_order_id = $switch_order->get_id();
        $record = $records[$switch_order_id] ?? null;
        if ($record === null) {
            return self::persistProrationCreditReservationRelease(
                $switch_order,
                $contract,
                $reason
            );
        }

        $fingerprint = self::hashContractValue($contract);
        if (
            !is_array($record)
            || absint($record['source_order_id'] ?? 0) !== $source_order_id
            || absint($record['switch_order_id'] ?? 0) !== $switch_order_id
            || !hash_equals($fingerprint, (string) ($record['contract_key'] ?? ''))
        ) {
            return new \WP_Error(
                'plan_switch_credit_reservation_conflict',
                __('The paid-cycle credit reservation belongs to different evidence.', 'arraysubs')
            );
        }

        $release_result = self::persistProrationCreditReservationRelease(
            $switch_order,
            $contract,
            $reason
        );
        if (is_wp_error($release_result)) {
            return $release_result;
        }

        unset($records[$switch_order_id]);
        if (empty($records)) {
            $source_order->delete_meta_data(self::CREDIT_RESERVATIONS_META);
        } else {
            ksort($records, SORT_NUMERIC);
            $source_order->update_meta_data(self::CREDIT_RESERVATIONS_META, $records);
        }
        $source_order->save();
        $source_order = self::reloadOrder($source_order_id);

        $stored = $source_order instanceof \WC_Order
            ? $source_order->get_meta(self::CREDIT_RESERVATIONS_META, true)
            : null;
        if (is_array($stored) && array_key_exists($switch_order_id, $stored)) {
            return new \WP_Error(
                'plan_switch_credit_reservation_release_failed',
                __('The paid-cycle credit reservation could not be released.', 'arraysubs')
            );
        }

        return true;
    }

    /**
     * Whether this source order has already released the exact reservation.
     *
     * @param int   $switch_order_id Switch order ID.
     * @param array $contract        Authenticated contract.
     * @return bool
     */
    private static function isProrationCreditReservationAbsent(
        int $switch_order_id,
        array $contract
    ): bool {
        $source_order_id = absint($contract['credit_source']['order_id'] ?? 0);
        if ($source_order_id <= 0) {
            return true;
        }

        $source_order = self::reloadOrder($source_order_id);
        if (!$source_order instanceof \WC_Order) {
            return false;
        }

        $records = $source_order->get_meta(self::CREDIT_RESERVATIONS_META, true);

        return !is_array($records) || !array_key_exists($switch_order_id, $records);
    }

    /**
     * Persist a signed tombstone before removing a source reservation.
     *
     * @param \WC_Order $switch_order Terminal switch order.
     * @param array     $contract     Authenticated contract.
     * @param string    $reason       Terminal release reason.
     * @return true|\WP_Error
     */
    private static function persistProrationCreditReservationRelease(
        \WC_Order $switch_order,
        array $contract,
        string $reason
    ) {
        $reason = sanitize_key($reason);
        $fingerprint = self::hashContractValue($contract);
        $compensation = $switch_order->get_meta(self::COMPENSATED_META, true);
        $terminal = in_array($reason, ['abandoned', 'creation_failed'], true)
            ? $switch_order->has_status('cancelled')
            : (
                'compensated' === $reason
                && is_array($compensation)
                && hash_equals(
                    $fingerprint,
                    (string) ($compensation['contract_key'] ?? '')
                )
            );

        if (
            !$terminal
            || !self::hasNoFinalizationStages($switch_order)
            || 'yes' === (string) $switch_order->get_meta('_arraysubs_switch_processed', true)
        ) {
            return new \WP_Error(
                'plan_switch_credit_release_state_invalid',
                __('The paid-cycle credit reservation is not safe to release.', 'arraysubs')
            );
        }

        $existing = $switch_order->get_meta(self::CREDIT_RESERVATION_RELEASE_META, true);
        if ($existing !== '') {
            return self::hasAuthenticatedProrationCreditReservationRelease(
                $switch_order,
                $contract,
                $fingerprint
            ) && $reason === sanitize_key((string) ($existing['reason'] ?? ''))
                ? true
                : new \WP_Error(
                    'plan_switch_credit_release_conflict',
                    __('The paid-cycle credit release evidence conflicts with this settlement.', 'arraysubs')
                );
        }

        $evidence = [
            'version' => 1,
            'contract_key' => $fingerprint,
            'source_order_id' => absint($contract['credit_source']['order_id'] ?? 0),
            'switch_order_id' => $switch_order->get_id(),
            'subscription_id' => absint($contract['subscription_id'] ?? 0),
            'amount' => self::normalizeContractAmount(
                $contract['proration']['credit_amount'] ?? 0,
                absint($contract['price_decimals'] ?? 0)
            ),
            'reason' => $reason,
            'released_at' => current_time('mysql', true),
        ];
        $switch_order->update_meta_data(self::CREDIT_RESERVATION_RELEASE_META, $evidence);
        $switch_order->update_meta_data(
            self::CREDIT_RESERVATION_RELEASE_SIGNATURE_META,
            self::signFinalizationEvidence('plan_switch_credit_release', $evidence)
        );
        $switch_order->save();
        $switch_order = self::reloadOrder($switch_order->get_id());

        if (
            !$switch_order instanceof \WC_Order
            || !self::hasAuthenticatedProrationCreditReservationRelease(
                $switch_order,
                $contract,
                $fingerprint
            )
        ) {
            return new \WP_Error(
                'plan_switch_credit_release_evidence_failed',
                __('The paid-cycle credit release evidence could not be stored.', 'arraysubs')
            );
        }

        return true;
    }

    /**
     * Authenticate a terminal source-reservation release tombstone.
     *
     * @param \WC_Order  $switch_order Switch order.
     * @param array      $contract     Signed contract.
     * @param string|null $fingerprint Optional contract key.
     * @return bool
     */
    private static function hasAuthenticatedProrationCreditReservationRelease(
        \WC_Order $switch_order,
        array $contract,
        ?string $fingerprint = null
    ): bool {
        $evidence = $switch_order->get_meta(self::CREDIT_RESERVATION_RELEASE_META, true);
        $signature = (string) $switch_order->get_meta(
            self::CREDIT_RESERVATION_RELEASE_SIGNATURE_META,
            true
        );
        if (!is_array($evidence) || 1 !== preg_match('/^[a-f0-9]{64}$/D', $signature)) {
            return false;
        }

        $fingerprint = $fingerprint ?: self::hashContractValue($contract);
        $reason = sanitize_key((string) ($evidence['reason'] ?? ''));
        $compensation = $switch_order->get_meta(self::COMPENSATED_META, true);
        $terminal = in_array($reason, ['abandoned', 'creation_failed'], true)
            ? $switch_order->has_status('cancelled')
            : (
                'compensated' === $reason
                && is_array($compensation)
                && hash_equals(
                    $fingerprint,
                    (string) ($compensation['contract_key'] ?? '')
                )
            );
        $expected_amount = self::normalizeContractAmount(
            $contract['proration']['credit_amount'] ?? 0,
            absint($contract['price_decimals'] ?? 0)
        );

        return $terminal
            && self::hasNoFinalizationStages($switch_order)
            && 'yes' !== (string) $switch_order->get_meta('_arraysubs_switch_processed', true)
            && 1 === absint($evidence['version'] ?? 0)
            && hash_equals($fingerprint, (string) ($evidence['contract_key'] ?? ''))
            && absint($evidence['source_order_id'] ?? 0)
                === absint($contract['credit_source']['order_id'] ?? 0)
            && absint($evidence['switch_order_id'] ?? 0) === $switch_order->get_id()
            && absint($evidence['subscription_id'] ?? 0)
                === absint($contract['subscription_id'] ?? 0)
            && hash_equals($expected_amount, (string) ($evidence['amount'] ?? ''))
            && in_array($reason, ['abandoned', 'creation_failed', 'compensated'], true)
            && self::isCanonicalUtcDate((string) ($evidence['released_at'] ?? ''))
            && hash_equals(
                self::signFinalizationEvidence('plan_switch_credit_release', $evidence),
                $signature
            );
    }
}
