<?php

/**
 * Plan Switch Credit Source Trait
 *
 * Split from PlanManager.php — verbatim method moves only, no logic changes.
 *
 * @package ArraySubs\Features\PlanSwitching\Services\Traits
 */

namespace ArraySubs\Features\PlanSwitching\Services\Traits;

defined('ABSPATH') || exit;

use ArraySubs\Supports\ActionScheduler;

trait PlanSwitchCreditSourceTrait
{
    /**
     * Validate paid-cycle credit evidence and its exact proration amount.
     *
     * @param mixed $source        Candidate source evidence.
     * @param float $credit_amount Frozen plan-switch credit.
     * @param int   $decimals      Currency precision.
     * @return bool Whether the evidence is internally consistent.
     */
    private static function isValidProrationCreditSource(
        $source,
        float $credit_amount,
        int $decimals = 2
    ): bool {
        if (!is_array($source)) {
            return false;
        }

        $required = [
            'order_id',
            'charge_amount',
            'available_amount',
            'credit_amount',
            'value_basis',
            'source_type',
            'source_contract',
            'paid_at',
            'cycle_start',
            'cycle_end',
            'calculated_at',
            'cycle_seconds',
            'elapsed_seconds',
            'remaining_seconds',
            'cycle_days',
            'days_used',
            'days_remaining',
        ];
        if (array_diff($required, array_keys($source))) {
            return false;
        }

        foreach (['charge_amount', 'available_amount', 'credit_amount'] as $key) {
            if (!self::isFiniteNonNegativeAmount($source[$key])) {
                return false;
            }
        }

        if (
            !is_numeric($source['cycle_seconds'])
            || (int) $source['cycle_seconds'] !== absint($source['cycle_seconds'])
            || !is_numeric($source['elapsed_seconds'])
            || (int) $source['elapsed_seconds'] !== absint($source['elapsed_seconds'])
            || !is_numeric($source['remaining_seconds'])
            || (int) $source['remaining_seconds'] !== absint($source['remaining_seconds'])
            || !is_numeric($source['cycle_days'])
            || !is_finite((float) $source['cycle_days'])
            || (float) $source['cycle_days'] < 0
            ||
            !is_numeric($source['days_used'])
            || !is_finite((float) $source['days_used'])
            || (float) $source['days_used'] < 0
            || !is_numeric($source['days_remaining'])
            || !is_finite((float) $source['days_remaining'])
            || (float) $source['days_remaining'] < 0
        ) {
            return false;
        }

        $credit = self::normalizeContractAmount($credit_amount, $decimals);
        $source_credit = self::normalizeContractAmount($source['credit_amount'], $decimals);
        $charge = (float) self::normalizeContractAmount($source['charge_amount'], $decimals);
        $available = (float) self::normalizeContractAmount($source['available_amount'], $decimals);

        if (!hash_equals($credit, $source_credit)) {
            return false;
        }

        if ('customer_gross' !== sanitize_key((string) $source['value_basis'])) {
            return false;
        }

        if ((float) $credit <= 0) {
            return absint($source['order_id']) === 0
                && $charge === 0.0
                && $available === 0.0
                && '' === (string) $source['source_type']
                && '' === (string) $source['source_contract']
                && '' === (string) $source['paid_at']
                && '' === (string) $source['cycle_start']
                && '' === (string) $source['cycle_end']
                && '' === (string) $source['calculated_at']
                && 0 === absint($source['cycle_seconds'])
                && 0 === absint($source['elapsed_seconds'])
                && 0 === absint($source['remaining_seconds'])
                && 0.0 === (float) $source['cycle_days']
                && 0.0 === (float) $source['days_used']
                && 0.0 === (float) $source['days_remaining'];
        }

        $source_type = sanitize_key((string) $source['source_type']);
        $source_contract = strtolower((string) $source['source_contract']);
        $cycle_seconds = absint($source['cycle_seconds']);
        $elapsed_seconds = absint($source['elapsed_seconds']);
        $remaining_seconds = absint($source['remaining_seconds']);
        $cycle_days = (float) $source['cycle_days'];
        $days_used = (float) $source['days_used'];
        $days_remaining = (float) $source['days_remaining'];
        $start_timestamp = strtotime((string) $source['cycle_start'] . ' UTC');
        $end_timestamp = strtotime((string) $source['cycle_end'] . ' UTC');
        $calculated_timestamp = strtotime((string) $source['calculated_at'] . ' UTC');
        if (
            $cycle_seconds <= 0
            || false === $start_timestamp
            || false === $end_timestamp
            || false === $calculated_timestamp
        ) {
            return false;
        }

        $expected_credit = round(
            min(($charge / $cycle_seconds) * $remaining_seconds, $available),
            max(0, min(8, $decimals))
        );

        return absint($source['order_id']) > 0
            && in_array($source_type, ['order', 'plan_switch'], true)
            && (
                ('order' === $source_type && '' === $source_contract)
                || (
                    'plan_switch' === $source_type
                    && 1 === preg_match('/^[a-f0-9]{64}$/D', $source_contract)
                )
            )
            && self::isCanonicalUtcDate((string) $source['paid_at'])
            && self::isCanonicalUtcDate((string) $source['cycle_start'])
            && self::isCanonicalUtcDate((string) $source['cycle_end'])
            && self::isCanonicalUtcDate((string) $source['calculated_at'])
            && $end_timestamp > $start_timestamp
            && $calculated_timestamp >= $start_timestamp
            && $calculated_timestamp < $end_timestamp
            && ($end_timestamp - $start_timestamp) === $cycle_seconds
            && ($calculated_timestamp - $start_timestamp) === $elapsed_seconds
            && ($end_timestamp - $calculated_timestamp) === $remaining_seconds
            && ($elapsed_seconds + $remaining_seconds) === $cycle_seconds
            && abs($cycle_days - ($cycle_seconds / DAY_IN_SECONDS)) < 0.00000001
            && abs($days_used - ($elapsed_seconds / DAY_IN_SECONDS)) < 0.00000001
            && abs($days_remaining - ($remaining_seconds / DAY_IN_SECONDS)) < 0.00000001
            && $remaining_seconds > 0
            && $charge > 0
            && $available > 0
            && $available <= $charge
            && (float) $credit <= $available
            && hash_equals(
                $credit,
                self::normalizeContractAmount($expected_credit, $decimals)
            );
    }

    /**
     * Validate the target value that a finalized switch may carry forward.
     *
     * @param array $contract Signed plan-switch contract.
     * @return bool
     */
    private static function isValidProrationCycleValue(array $contract): bool
    {
        $value = is_array($contract['cycle_value'] ?? null)
            ? $contract['cycle_value']
            : [];
        if (array_diff(['value_basis', 'amount', 'starts_at', 'ends_at'], array_keys($value))) {
            return false;
        }

        $decimals = max(0, min(8, absint($contract['price_decimals'] ?? 0)));
        $starts_at = (string) ($value['starts_at'] ?? '');
        $ends_at = (string) ($value['ends_at'] ?? '');
        if (
            !self::isFiniteNonNegativeAmount($value['amount'] ?? null)
            || 'customer_gross' !== sanitize_key((string) ($value['value_basis'] ?? ''))
            || 'customer_gross' !== sanitize_key((string) ($contract['proration']['value_basis'] ?? ''))
            || !self::isCanonicalUtcDate($starts_at)
            || !self::isCanonicalUtcDate($ends_at)
            || strtotime($ends_at . ' UTC') <= strtotime($starts_at . ' UTC')
        ) {
            return false;
        }

        return hash_equals(
            self::normalizeContractAmount($contract['proration']['charge_amount'] ?? null, $decimals),
            self::normalizeContractAmount($value['amount'], $decimals)
        ) && hash_equals(
            sanitize_text_field((string) ($contract['new_plan']['next_payment_date'] ?? '')),
            $ends_at
        );
    }

    /**
     * Validate the exact monetary equations produced by immediate proration.
     *
     * Public calculation filters may decorate display data, but they may not
     * redefine the settlement. Recomputing every dependent amount prevents a
     * signed, internally contradictory payload from issuing more credit than
     * it reserved or charging a different total than the order contains.
     *
     * @param array $proration Candidate proration values.
     * @param int   $decimals  Currency precision.
     * @return bool Whether all dependent amounts are exact.
     */
    private static function isValidProrationEconomics(array $proration, int $decimals): bool
    {
        foreach (['credit_amount', 'charge_amount', 'net_amount', 'refund_amount'] as $key) {
            if (!self::isFiniteNonNegativeAmount($proration[$key] ?? null)) {
                return false;
            }
        }

        if (!self::isFiniteNonNegativeAmount($proration['switch_fee'] ?? 0)) {
            return false;
        }

        $decimals = max(0, min(8, $decimals));
        $credit = (float) $proration['credit_amount'];
        $charge = (float) $proration['charge_amount'];
        $fee = (float) ($proration['switch_fee'] ?? 0);
        $expected_refund = round(max($credit - $charge, 0), $decimals);
        $expected_net = round(max($charge - $credit, 0) + $fee, $decimals);

        return hash_equals(
            self::normalizeContractAmount($expected_refund, $decimals),
            self::normalizeContractAmount($proration['refund_amount'], $decimals)
        ) && hash_equals(
            self::normalizeContractAmount($expected_net, $decimals),
            self::normalizeContractAmount($proration['net_amount'], $decimals)
        );
    }

    /**
     * Validate order-level amounts against the frozen proration equations.
     *
     * @param array $contract Signed plan-switch contract.
     * @return bool Whether the order charge exactly matches its components.
     */
    private static function isValidProrationContractEconomics(array $contract): bool
    {
        if (!is_array($contract['proration'] ?? null)) {
            return false;
        }

        $decimals = max(0, min(8, absint($contract['price_decimals'] ?? 0)));
        $credit = (float) ($contract['proration']['credit_amount'] ?? 0);
        $charge = (float) ($contract['proration']['charge_amount'] ?? 0);
        $fee = (float) ($contract['proration']['switch_fee'] ?? 0);
        $net = (float) ($contract['proration']['net_amount'] ?? 0);
        $proration_charge = round(max($charge - $credit, 0), $decimals);

        return self::isValidProrationEconomics($contract['proration'], $decimals)
            && hash_equals(
                self::normalizeContractAmount($proration_charge, $decimals),
                self::normalizeContractAmount($contract['proration_amount'] ?? null, $decimals)
            )
            && hash_equals(
                self::normalizeContractAmount($fee, $decimals),
                self::normalizeContractAmount($contract['switch_fee_amount'] ?? null, $decimals)
            )
            && hash_equals(
                self::normalizeContractAmount($net, $decimals),
                self::normalizeContractAmount($contract['order_total'] ?? null, $decimals)
            );
    }

    /**
     * Verify paid-cycle source evidence before writing its reservation.
     *
     * @param int   $subscription_id Authenticated subscription ID.
     * @param array $proration       Server-calculated proration.
     * @param int   $locked_order_id Source order whose refund lock is held.
     * @return true|\WP_Error
     */
    private static function validateProrationCreditSourceBeforeReservation(
        int $subscription_id,
        array $proration,
        int $locked_order_id
    ) {
        $credit = (float) ($proration['credit_amount'] ?? 0);
        $source = is_array($proration['credit_source'] ?? null)
            ? $proration['credit_source']
            : [];
        $source_order_id = absint($source['order_id'] ?? 0);

        if ($credit <= 0) {
            return 0 === $source_order_id
                ? true
                : new \WP_Error(
                    'plan_switch_credit_source_invalid',
                    __('The plan-switch paid-cycle source is invalid.', 'arraysubs')
                );
        }

        if (
            $source_order_id <= 0
            || $source_order_id !== $locked_order_id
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

        $evidence = self::validateProrationCreditSourceOrderEvidence(
            $subscription_id,
            $source,
            strtoupper(sanitize_text_field((string) ($proration['currency'] ?? '')))
        );
        if (is_wp_error($evidence)) {
            return $evidence;
        }

        $available = self::getProrationCreditSourceAvailableAmount(
            $evidence,
            $subscription_id,
            $source
        );
        if (is_wp_error($available)) {
            return $available;
        }
        $decimals = max(0, min(8, (int) wc_get_price_decimals()));
        if (!hash_equals(
            self::normalizeContractAmount($available, $decimals),
            self::normalizeContractAmount($source['available_amount'] ?? null, $decimals)
        )) {
            return new \WP_Error(
                'plan_switch_credit_source_capacity_changed',
                __('The paid-cycle credit capacity changed while the plan switch was prepared.', 'arraysubs')
            );
        }

        return true;
    }

    /**
     * Revalidate a reserved paid-cycle source while its refund lock is held.
     *
     * @param array $contract Authenticated plan-switch contract.
     * @return true|\WP_Error
     */
    private static function validateCurrentProrationCreditSource(array $contract)
    {
        $credit = (float) ($contract['proration']['credit_amount'] ?? 0);
        $source = is_array($contract['credit_source'] ?? null)
            ? $contract['credit_source']
            : [];
        $source_order_id = absint($source['order_id'] ?? 0);
        if ($credit <= 0) {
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
                __('The paid cycle must remain locked while its plan-switch credit is verified.', 'arraysubs')
            );
        }

        $subscription_id = absint($contract['subscription_id'] ?? 0);
        $source_order = self::validateProrationCreditSourceOrderEvidence(
            $subscription_id,
            $source,
            strtoupper(sanitize_text_field((string) ($contract['currency'] ?? ''))),
            $contract
        );
        if (is_wp_error($source_order)) {
            return $source_order;
        }

        $reservation_error = self::validateProrationCreditReservation(
            $contract,
            self::hashContractValue($contract)
        );
        if (is_wp_error($reservation_error)) {
            return $reservation_error;
        }

        $capacity_before_this_contract = self::getProrationCreditSourceAvailableAmount(
            $source_order,
            $subscription_id,
            $source,
            $credit
        );
        if (is_wp_error($capacity_before_this_contract)) {
            return $capacity_before_this_contract;
        }

        $switch_reservations = arraysubs_get_order_plan_switch_credit_reservation_state($source_order);
        $all_switch_credit = (float) ($switch_reservations['allocations'][$subscription_id] ?? 0);
        $credit_units = arraysubs_currency_amount_to_minor_units($credit);
        $reserved_units = arraysubs_currency_amount_to_minor_units($all_switch_credit);
        $capacity_units = arraysubs_currency_amount_to_minor_units(
            max(0.0, $capacity_before_this_contract)
        );

        if (
            $reserved_units < $credit_units
            || $capacity_units < $credit_units
        ) {
            return new \WP_Error(
                'plan_switch_credit_source_exhausted',
                __('The paid-cycle value reserved for this plan switch is no longer available.', 'arraysubs')
            );
        }

        return true;
    }

    /**
     * Authenticate the immutable facts of one paid-cycle source order.
     *
     * @param int    $subscription_id Subscription receiving the credit.
     * @param array  $source          Signed source evidence.
     * @param string $currency        Signed currency.
     * @param array|null $switch_contract Outer switch contract during finalization.
     * @return \WC_Order|\WP_Error
     */
    private static function validateProrationCreditSourceOrderEvidence(
        int $subscription_id,
        array $source,
        string $currency,
        ?array $switch_contract = null
    ) {
        $source_order_id = absint($source['order_id'] ?? 0);
        $source_order = self::reloadOrder($source_order_id);
        $source_type = sanitize_key((string) ($source['source_type'] ?? ''));
        $paid_date = $source_order instanceof \WC_Order
            ? $source_order->get_date_paid('edit')
            : null;
        $customer_id = absint(get_post_meta($subscription_id, '_customer_id', true));

        if (
            !$source_order instanceof \WC_Order
            || $source_order instanceof \WC_Order_Refund
            || $customer_id <= 0
            || !hash_equals(
                strtoupper(sanitize_text_field((string) $source_order->get_currency())),
                $currency
            )
        ) {
            return new \WP_Error(
                'plan_switch_credit_source_changed',
                __('The paid cycle used for plan-switch credit can no longer be authenticated.', 'arraysubs')
            );
        }

        if ('plan_switch' === $source_type) {
            $proof = self::getAuthenticatedProrationFinalizationEvidence($source_order);
            if (is_wp_error($proof)) {
                return new \WP_Error(
                    'plan_switch_credit_source_changed',
                    __('The carried-forward plan-switch value could not be authenticated.', 'arraysubs')
                );
            }

            $source_contract = is_array($proof['contract'] ?? null)
                ? $proof['contract']
                : [];
            $source_fingerprint = strtolower((string) ($proof['fingerprint'] ?? ''));
            $source_value = is_array($source_contract['cycle_value'] ?? null)
                ? $source_contract['cycle_value']
                : [];
            $expected_plan = is_array($switch_contract)
                ? $switch_contract['old_plan']
                : null;
            $expected_references = is_array($expected_plan)
                ? [
                    'product_id' => absint($expected_plan['product_id'] ?? 0),
                    'variation_id' => absint($expected_plan['variation_id'] ?? 0),
                ]
                : self::getSubscriptionProductReferences($subscription_id);
            $expected_quantity = is_array($expected_plan)
                ? absint($expected_plan['quantity'] ?? 0)
                : max(1, absint(get_post_meta($subscription_id, '_quantity', true)));
            $expected_period = is_array($expected_plan)
                ? sanitize_key((string) ($expected_plan['billing_period'] ?? ''))
                : sanitize_key((string) get_post_meta($subscription_id, '_billing_period', true));
            $expected_interval = is_array($expected_plan)
                ? absint($expected_plan['billing_interval'] ?? 0)
                : max(1, absint(get_post_meta($subscription_id, '_billing_interval', true)));
            $expected_next_payment = is_array($expected_plan)
                ? sanitize_text_field((string) ($expected_plan['next_payment_date'] ?? ''))
                : sanitize_text_field((string) get_post_meta(
                    $subscription_id,
                    '_next_payment_date',
                    true
                ));
            $source_new_plan = is_array($source_contract['new_plan'] ?? null)
                ? $source_contract['new_plan']
                : [];

            if (
                !hash_equals(
                    strtolower((string) ($source['source_contract'] ?? '')),
                    $source_fingerprint
                )
                || absint($source_contract['subscription_id'] ?? 0) !== $subscription_id
                || absint($source_new_plan['product_id'] ?? 0) !== $expected_references['product_id']
                || absint($source_new_plan['variation_id'] ?? 0) !== $expected_references['variation_id']
                || absint($source_contract['quantity'] ?? 0) !== $expected_quantity
                || sanitize_key((string) ($source_new_plan['billing_period'] ?? '')) !== $expected_period
                || absint($source_new_plan['billing_interval'] ?? 0) !== $expected_interval
                || !hash_equals(
                    strtoupper(sanitize_text_field((string) ($source_contract['currency'] ?? ''))),
                    $currency
                )
                || !hash_equals(
                    (string) ($source_value['amount'] ?? ''),
                    self::normalizeContractAmount(
                        $source['charge_amount'] ?? null,
                        absint($source_contract['price_decimals'] ?? 0)
                    )
                )
                || !hash_equals(
                    (string) ($source_value['starts_at'] ?? ''),
                    (string) ($source['cycle_start'] ?? '')
                )
                || !hash_equals(
                    (string) ($source_value['ends_at'] ?? ''),
                    (string) ($source['cycle_end'] ?? '')
                )
                || !hash_equals(
                    $expected_next_payment,
                    (string) ($source['cycle_end'] ?? '')
                )
                || !hash_equals(
                    (string) ($proof['processed_at'] ?? ''),
                    (string) ($source['paid_at'] ?? '')
                )
                || !arraysubs_subscription_matches_order_customer($source_order, $subscription_id)
            ) {
                return new \WP_Error(
                    'plan_switch_credit_source_changed',
                    __('The carried-forward plan-switch value changed before settlement.', 'arraysubs')
                );
            }

            return $source_order;
        }

        $latest_order = function_exists('arraysubs_get_latest_settled_subscription_order')
            ? arraysubs_get_latest_settled_subscription_order($subscription_id)
            : null;
        $paid_at = $paid_date instanceof \WC_DateTime
            ? gmdate('Y-m-d H:i:s', $paid_date->getTimestamp())
            : '';
        $expected_cycle_start = 'yes' === (string) $source_order->get_meta(
            '_is_renewal_order',
            true
        )
            ? sanitize_text_field((string) $source_order->get_meta(
                '_renewal_scheduled_date',
                true
            ))
            : $paid_at;
        $allowed_cycle_ends = [sanitize_text_field((string) get_post_meta(
            $subscription_id,
            '_next_payment_date',
            true
        ))];
        if (is_array($switch_contract)) {
            $allowed_cycle_ends[] = sanitize_text_field((string) (
                $switch_contract['old_plan']['next_payment_date'] ?? ''
            ));
            $allowed_cycle_ends[] = sanitize_text_field((string) (
                $switch_contract['new_plan']['next_payment_date'] ?? ''
            ));
        }
        $allowed_cycle_ends = array_values(array_unique(array_filter($allowed_cycle_ends)));
        if (
            'order' !== $source_type
            || !$latest_order instanceof \WC_Order
            || $latest_order->get_id() !== $source_order_id
            || !$source_order->is_paid()
            || !$paid_date instanceof \WC_DateTime
            || absint($source_order->get_customer_id()) !== $customer_id
            || !hash_equals($paid_at, (string) ($source['paid_at'] ?? ''))
            || !hash_equals($expected_cycle_start, (string) ($source['cycle_start'] ?? ''))
            || !in_array((string) ($source['cycle_end'] ?? ''), $allowed_cycle_ends, true)
        ) {
            return new \WP_Error(
                'plan_switch_credit_source_changed',
                __('The paid cycle used for plan-switch credit can no longer be authenticated.', 'arraysubs')
            );
        }

        $charge = 0.0;
        foreach ($source_order->get_items('line_item') as $item) {
            $allocations = arraysubs_get_order_item_subscription_charge_allocations(
                $item,
                $source_order
            );
            $allocation = $allocations[$subscription_id] ?? null;
            if (!is_array($allocation) || !is_numeric($allocation['total'] ?? null)) {
                continue;
            }

            $line_amount = (float) $allocation['total']
                + array_sum(array_map('floatval', (array) ($allocation['taxes'] ?? [])));
            if (!is_finite($line_amount)) {
                return new \WP_Error(
                    'plan_switch_credit_source_changed',
                    __('The paid-cycle line attribution is invalid.', 'arraysubs')
                );
            }
            $charge += $line_amount;
        }

        $decimals = max(0, min(8, (int) wc_get_price_decimals()));
        if (!hash_equals(
            self::normalizeContractAmount(max(0.0, $charge), $decimals),
            self::normalizeContractAmount($source['charge_amount'] ?? null, $decimals)
        )) {
            return new \WP_Error(
                'plan_switch_credit_source_changed',
                __('The paid-cycle charge attribution changed before the plan switch finalized.', 'arraysubs')
            );
        }

        return $source_order;
    }

    /**
     * Calculate available signed source value with all concurrent claims removed.
     *
     * @param \WC_Order $source_order         Authenticated source order.
     * @param int       $subscription_id     Subscription ID.
     * @param array     $source              Signed source evidence.
     * @param float     $exclude_switch_value Current contract value to add back.
     * @return float|\WP_Error Available value or an invalid-ledger error.
     */
    private static function getProrationCreditSourceAvailableAmount(
        \WC_Order $source_order,
        int $subscription_id,
        array $source,
        float $exclude_switch_value = 0.0
    ) {
        $refund_reservations = arraysubs_get_order_refund_reservation_state($source_order);
        $switch_reservations = arraysubs_get_order_plan_switch_credit_reservation_state($source_order);
        if (empty($refund_reservations['valid']) || empty($switch_reservations['valid'])) {
            return new \WP_Error(
                'plan_switch_credit_source_ledger_invalid',
                __('The paid-cycle refund ledger could not be authenticated.', 'arraysubs')
            );
        }

        $attributed_refund = arraysubs_get_subscription_order_refunded_amount(
            $subscription_id,
            $source_order->get_id()
        );
        $refunded = $attributed_refund;
        if ('plan_switch' === sanitize_key((string) ($source['source_type'] ?? ''))) {
            $refunded = max(
                $attributed_refund,
                (float) $source_order->get_total_refunded()
            );
        }
        $pending_refund = (float) (
            $refund_reservations['allocations'][$subscription_id] ?? 0
        );
        $switch_reserved = max(
            0.0,
            (float) ($switch_reservations['allocations'][$subscription_id] ?? 0)
                - max(0.0, $exclude_switch_value)
        );

        return max(
            0.0,
            (float) ($source['charge_amount'] ?? 0)
                - $refunded
                - $pending_refund
                - $switch_reserved
        );
    }

    /**
     * Check that a monetary input can be safely frozen into a contract.
     *
     * @param mixed $amount Amount candidate.
     * @return bool
     */
    private static function isFiniteNonNegativeAmount($amount): bool
    {
        return is_numeric($amount)
            && is_finite((float) $amount)
            && (float) $amount >= 0;
    }
}
