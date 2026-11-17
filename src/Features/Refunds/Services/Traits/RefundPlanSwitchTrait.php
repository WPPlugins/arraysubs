<?php

/**
 * Refund Plan Switch Trait
 *
 * Split from Hooks.php — verbatim method moves only, no logic changes.
 *
 * @package ArraySubs\Features\Refunds\Services\Traits
 */

namespace ArraySubs\Features\Refunds\Services\Traits;

defined('ABSPATH') || exit;

use ArraySubs\Features\PlanSwitching\Services\PlanManager;

trait RefundPlanSwitchTrait
{
    /**
     * Whether refund args carry a complete signed-switch compensation stamp.
     *
     * @param array $args Refund creation arguments.
     * @return bool
     */
    private function isPlanSwitchCompensationArgs(array $args): bool
    {
        return $this->isAuthenticatedProtectedPlanSwitchRefundArgs(
            $args,
            'arraysubs_plan_switch_compensation',
            '_arraysubs_switch_compensation_pending',
            false
        );
    }

    /**
     * Whether refund args mirror an approved full provider refund after a
     * signed plan switch was already finalized.
     *
     * @param array $args Refund creation arguments.
     * @return bool
     */
    private function isPlanSwitchAccountingRefundArgs(array $args): bool
    {
        return $this->isAuthenticatedProtectedPlanSwitchRefundArgs(
            $args,
            'arraysubs_plan_switch_accounting_refund',
            '_arraysubs_switch_accounting_refund_pending',
            true
        );
    }

    /**
     * Authenticate one internal full-refund bridge for a signed switch charge.
     *
     * The caller-controlled argument and pending order meta are not sufficient
     * authority by themselves. Bind both to core's HMAC-authenticated contract,
     * exact paid transaction, exact full amount, and the workflow's required
     * finalization state before allowing WooCommerce to persist a refund.
     *
     * @param array  $args               Refund creation arguments.
     * @param string $context_key        Protected argument key.
     * @param string $pending_meta_key   Pending workflow meta key.
     * @param bool   $requires_finalized Whether terminal evidence is required.
     * @return bool
     */
    private function isAuthenticatedProtectedPlanSwitchRefundArgs(
        array $args,
        string $context_key,
        string $pending_meta_key,
        bool $requires_finalized
    ): bool {
        $context = $args[$context_key] ?? null;
        $order = wc_get_order(absint($args['order_id'] ?? 0));
        $pending = $order instanceof \WC_Order
            ? $order->get_meta($pending_meta_key, true)
            : null;
        $context_keys = is_array($context) ? array_keys($context) : [];
        $pending_keys = is_array($pending) ? array_keys($pending) : [];

        if (
            !is_array($context)
            || !$order instanceof \WC_Order
            || !is_array($pending)
            || count($context_keys) !== 3
            || !empty(array_diff(
                $context_keys,
                ['contract_key', 'transaction_id', 'provider_refund_id']
            ))
            || count($pending_keys) !== 4
            || !empty(array_diff(
                $pending_keys,
                [
                    'subscription_id',
                    'contract_key',
                    'transaction_id',
                    'provider_refund_id',
                ]
            ))
            || !array_key_exists('refund_payment', $args)
            || false !== $args['refund_payment']
            || !array_key_exists('restock_items', $args)
            || false !== $args['restock_items']
            || absint($args['refund_id'] ?? 0) > 0
            || !is_array($args['line_items'] ?? null)
            || !empty($args['line_items'])
            || !is_string($args['reason'] ?? null)
            || sanitize_text_field($args['reason']) === ''
            || !is_numeric($args['amount'] ?? null)
            || !is_finite((float) $args['amount'])
        ) {
            return false;
        }

        try {
            $proof = PlanManager::getAuthenticatedProrationOrderProof($order, true);
        } catch (\Throwable) {
            return false;
        }

        if (is_wp_error($proof) || !is_array($proof['contract'] ?? null)) {
            return false;
        }

        $contract = $proof['contract'];
        $fingerprint = (string) ($proof['fingerprint'] ?? '');
        $subscription_id = absint($contract['subscription_id'] ?? 0);
        $transaction_id = sanitize_text_field((string) ($context['transaction_id'] ?? ''));
        $provider_refund_id = sanitize_text_field(
            (string) ($context['provider_refund_id'] ?? '')
        );
        $price_decimals = max(0, min(8, absint($contract['price_decimals'] ?? 0)));
        $expected_amount = number_format(
            (float) ($contract['order_total'] ?? 0),
            $price_decimals,
            '.',
            ''
        );
        $requested_amount = number_format(
            (float) $args['amount'],
            $price_decimals,
            '.',
            ''
        );

        if (
            $subscription_id <= 0
            || preg_match('/^[a-f0-9]{64}$/', $fingerprint) !== 1
            || preg_match('/^[a-f0-9]{64}$/', (string) ($context['contract_key'] ?? '')) !== 1
            || $transaction_id === ''
            || $provider_refund_id === ''
            || !($order->get_date_paid() instanceof \WC_DateTime)
            || !hash_equals($transaction_id, (string) $order->get_transaction_id())
            || !hash_equals($expected_amount, $requested_amount)
            || (float) $expected_amount <= 0
            || absint($pending['subscription_id'] ?? 0) !== $subscription_id
            || !hash_equals($fingerprint, (string) ($context['contract_key'] ?? ''))
            || !hash_equals($fingerprint, (string) ($pending['contract_key'] ?? ''))
            || !hash_equals(
                $transaction_id,
                (string) ($pending['transaction_id'] ?? '')
            )
            || !hash_equals(
                $provider_refund_id,
                (string) ($pending['provider_refund_id'] ?? '')
            )
        ) {
            return false;
        }

        try {
            $finalization = PlanManager::getAuthenticatedProrationFinalizationEvidence($order);
        } catch (\Throwable) {
            return false;
        }

        return $requires_finalized
            ? !is_wp_error($finalization)
            : is_wp_error($finalization);
    }

    /**
     * Validate either protected signed-switch full-refund mode.
     *
     * @param array $args Refund creation arguments.
     * @return bool
     */
    private function isProtectedPlanSwitchRefundArgs(array $args): bool
    {
        $has_compensation = array_key_exists(
            'arraysubs_plan_switch_compensation',
            $args
        );
        $has_accounting = array_key_exists(
            'arraysubs_plan_switch_accounting_refund',
            $args
        );

        return $has_compensation !== $has_accounting
            && (
                ($has_compensation && $this->isPlanSwitchCompensationArgs($args))
                || ($has_accounting && $this->isPlanSwitchAccountingRefundArgs($args))
            );
    }

    /**
     * Whether an order carries a complete authenticated plan-switch contract.
     *
     * Signed plan-switch charges have a dedicated compensation lifecycle and
     * must never enter the generic subscription-refund ledger or cancellation
     * flow. Authentication deliberately ignores current subscription state and
     * allows terminal order statuses, because those may drift after checkout
     * creation or be the very status transition this refund callback observes.
     *
     * @param \WC_Order $order Candidate parent order.
     * @return bool
     */
    private function isAuthenticatedPlanSwitchOrder(\WC_Order $order): bool
    {
        if (sanitize_key((string) $order->get_meta('_arraysubs_order_type', true)) !== 'plan_switch') {
            return false;
        }

        return !is_wp_error(
            PlanManager::getProrationOrderContract($order, true, false, true)
        );
    }

    /**
     * Whether an order paid for a plan change made at checkout (checkout migration).
     *
     * Such an order charges only the plan change; the subscription keeps the
     * billing cycle its own orders paid for. Its refunds are logged on the
     * subscription, but a full refund never cancels it. The order type alone
     * decides, whether or not the switch was applied: a refused migration
     * order still names the subscription it was meant to change.
     *
     * @param \WC_Order $order Candidate parent order.
     * @return bool
     */
    private function isCheckoutMigrationOrder(\WC_Order $order): bool
    {
        return 'plan_switch_checkout' === sanitize_key((string) $order->get_meta('_arraysubs_order_type', true));
    }

    /**
     * Whether a renewal order was never paid while it records a payment the
     * gateway took for it but could not apply (Stripe or Mollie). Refunding
     * that payment returns money the order never received, so it must not
     * cancel the subscription or count as a refund of it.
     *
     * @param \WC_Order $order Order.
     * @return bool
     */
    private function isUnpaidTakenRenewalOrder(\WC_Order $order): bool
    {
        // Paid, or processed as paid (an order set to Processing by hand may
        // carry no paid date): an ordinary paid renewal.
        if (
            null !== $order->get_date_paid('edit')
            || 'yes' === (string) $order->get_meta('_subscription_payment_processed', true)
        ) {
            return false;
        }

        foreach (['_arraysubs_stripe_paid_after_order', '_arraysubs_stripe_taken_refunded', '_arraysubs_mollie_paid_after_order'] as $meta_key) {
            if ('' !== (string) $order->get_meta($meta_key, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Enforce source-order plan-switch reservations before money can move.
     *
     * WooCommerce's remaining amount already deducts persisted Woo refunds. The
     * plan-switch reservation is an additional, independently authenticated
     * claim, so it is subtracted exactly once from that remaining cash capacity.
     *
     * @param \WC_Order_Refund $refund In-flight refund object.
     * @param \WC_Order        $order  Locked source order.
     * @param array            $args   WooCommerce refund arguments.
     * @return void
     * @throws \Exception When the reservation or requested amount is unsafe.
     */
    private function assertPlanSwitchCreditRefundCapacity(
        \WC_Order_Refund $refund,
        \WC_Order $order,
        array $args
    ): void
    {
        $requested_amount = $args['amount'] ?? 0;
        if (!is_numeric($requested_amount) || !is_finite((float) $requested_amount)) {
            $this->rejectUnsafeRefundCreation(
                $refund,
                __('The requested refund amount is invalid.', 'arraysubs')
            );
        }

        $requested_amount = (float) $requested_amount;
        if ($requested_amount <= 0) {
            return;
        }

        $reservation_state = $this->getPlanSwitchCreditReservationState($order);
        if (!$reservation_state['valid']) {
            $this->rejectUnsafeRefundCreation(
                $refund,
                __('The paid-cycle plan-switch credit reservation could not be authenticated.', 'arraysubs')
            );
        }

        $remaining_units = $this->getWooRefundUnitsBeforeCurrent(
            $order,
            absint($refund->get_id())
        );
        if ($remaining_units === null) {
            $this->rejectUnsafeRefundCreation(
                $refund,
                __('The source order refund history could not be verified.', 'arraysubs')
            );
        }

        $reserved_units = $this->toCurrencyUnits($reservation_state['total']);
        $safe_units = max(0, $remaining_units - $reserved_units);

        if ($this->toCurrencyUnits($requested_amount) > $safe_units) {
            $this->rejectUnsafeRefundCreation(
                $refund,
                __('The refund would reuse value reserved for a plan-switch credit.', 'arraysubs')
            );
        }
    }

    /**
     * Load and strictly validate the authenticated plan-switch reservation map.
     *
     * @param \WC_Order $order Locked source order.
     * @return array{valid:bool,allocations:array<int,float>,total:float}
     */
    private function getPlanSwitchCreditReservationState(\WC_Order $order): array
    {
        $invalid = ['valid' => false, 'allocations' => [], 'total' => 0.0];
        $empty = ['valid' => true, 'allocations' => [], 'total' => 0.0];

        if (!function_exists('arraysubs_get_order_plan_switch_credit_reservation_state')) {
            return $order->meta_exists(self::PLAN_SWITCH_CREDIT_RESERVATIONS_META)
                ? $invalid
                : $empty;
        }

        try {
            $state = arraysubs_get_order_plan_switch_credit_reservation_state($order);
        } catch (\Throwable) {
            return $invalid;
        }

        if (
            !is_array($state)
            || ($state['valid'] ?? null) !== true
            || !is_array($state['allocations'] ?? null)
            || !is_numeric($state['total'] ?? null)
            || !is_finite((float) $state['total'])
            || (float) $state['total'] < 0
        ) {
            return $invalid;
        }

        $allocations = [];
        $allocation_units = 0;
        foreach ($state['allocations'] as $subscription_id => $amount) {
            $subscription_id = absint($subscription_id);
            if (
                $subscription_id <= 0
                || array_key_exists($subscription_id, $allocations)
                || !is_numeric($amount)
                || !is_finite((float) $amount)
                || (float) $amount <= 0
            ) {
                return $invalid;
            }

            $allocations[$subscription_id] = (float) $amount;
            $allocation_units += $this->toCurrencyUnits((float) $amount);
        }

        $total = (float) $state['total'];
        if ($allocation_units !== $this->toCurrencyUnits($total)) {
            return $invalid;
        }

        return [
            'valid' => true,
            'allocations' => $allocations,
            'total' => $total,
        ];
    }
}
