<?php

/**
 * Plan Switch Order Contract Trait
 *
 * Split from PlanManager.php — verbatim method moves only, no logic changes.
 *
 * @package ArraySubs\Features\PlanSwitching\Services\Traits
 */

namespace ArraySubs\Features\PlanSwitching\Services\Traits;

defined('ABSPATH') || exit;


trait PlanSwitchOrderContractTrait
{
    /**
     * Build the immutable plan-switch order contract.
     *
     * @param \WC_Order $order              Newly-created proration order.
     * @param \WP_Post  $subscription       Source subscription.
     * @param array     $proration           Server-calculated proration data.
     * @param int       $quantity            Target quantity.
     * @param float     $proration_amount    Aggregate proration charge.
     * @param float     $switch_fee_amount   Aggregate switch fee.
     * @param string    $billing_gateway     Authenticated recurring provider slug.
     * @param string    $payment_method      Subscription's own payment method at signing.
     * @param bool      $payment_method_locked Whether the order must be paid with that method.
     * @param bool      $requires_approval   Whether a provider must approve both stages.
     * @param string    $settlement_mode     Payment or credit-only settlement.
     * @return array
     */
    private static function buildProrationOrderContract(
        \WC_Order $order,
        \WP_Post $subscription,
        array $proration,
        int $quantity,
        float $proration_amount,
        float $switch_fee_amount,
        string $billing_gateway,
        string $payment_method,
        bool $payment_method_locked,
        bool $requires_approval,
        string $settlement_mode
    ): array {
        $subscription_id = $subscription->ID;
        $price_decimals = max(0, min(8, (int) wc_get_price_decimals()));
        $new_plan = is_array($proration['new_plan'] ?? null) ? $proration['new_plan'] : [];
        $old_product_references = self::getSubscriptionProductReferences($subscription_id);
        $new_product_references = self::getTargetProductReferences(absint($proration['new_product_id'] ?? 0));

        return [
            'version' => self::ORDER_CONTRACT_VERSION,
            'order_id' => $order->get_id(),
            'subscription_id' => $subscription_id,
            'customer_id' => absint(get_post_meta($subscription_id, '_customer_id', true)),
            'old_product_id' => function_exists('arraysubs_get_subscription_effective_product_id')
                ? arraysubs_get_subscription_effective_product_id($subscription_id)
                : absint(
                    get_post_meta($subscription_id, '_variation_id', true)
                    ?: get_post_meta($subscription_id, '_product_id', true)
                ),
            'new_product_id' => absint($proration['new_product_id'] ?? 0),
            'quantity' => $quantity,
            'switch_type' => sanitize_key((string) ($proration['switch_type'] ?? '')),
            'proration_type' => sanitize_key((string) ($proration['proration_type'] ?? '')),
            'currency' => strtoupper(sanitize_text_field((string) ($proration['currency'] ?? ''))),
            'billing_gateway' => sanitize_key($billing_gateway),
            'payment_method' => sanitize_key($payment_method),
            'payment_method_locked' => $payment_method_locked,
            'requires_gateway_approval' => $requires_approval,
            'settlement_mode' => sanitize_key($settlement_mode),
            'credit_destination' => (float) ($proration['refund_amount'] ?? 0) > 0 ? 'subscription' : 'none',
            'price_decimals' => $price_decimals,
            'proration_amount' => self::normalizeContractAmount($proration_amount, $price_decimals),
            'switch_fee_amount' => self::normalizeContractAmount($switch_fee_amount, $price_decimals),
            'order_total' => self::normalizeContractAmount($order->get_total(), $price_decimals),
            'old_plan' => [
                'status' => sanitize_key($subscription->post_status),
                'product_id' => $old_product_references['product_id'],
                'variation_id' => $old_product_references['variation_id'],
                'price' => self::normalizeContractAmount(
                    get_post_meta($subscription_id, '_recurring_amount', true),
                    $price_decimals
                ),
                'quantity' => max(1, absint(get_post_meta($subscription_id, '_quantity', true))),
                'billing_period' => sanitize_key((string) get_post_meta($subscription_id, '_billing_period', true)),
                'billing_interval' => max(1, absint(get_post_meta($subscription_id, '_billing_interval', true))),
                'currency' => strtoupper(sanitize_text_field((string) get_post_meta($subscription_id, '_currency', true))),
                'next_payment_date' => sanitize_text_field((string) get_post_meta($subscription_id, '_next_payment_date', true)),
            ],
            'new_plan' => [
                'product_id' => $new_product_references['product_id'],
                'variation_id' => $new_product_references['variation_id'],
                'price' => self::normalizeContractAmount($new_plan['price'] ?? 0, $price_decimals),
                'gross_price' => self::normalizeContractAmount(
                    $new_plan['gross_price'] ?? 0,
                    $price_decimals
                ),
                'billing_period' => sanitize_key((string) ($new_plan['billing_period'] ?? '')),
                'billing_interval' => max(1, absint($new_plan['billing_interval'] ?? 0)),
                'next_payment_date' => sanitize_text_field((string) ($proration['new_next_payment_date'] ?? '')),
            ],
            'proration' => [
                'value_basis' => sanitize_key((string) ($proration['value_basis'] ?? '')),
                'credit_amount' => self::normalizeContractAmount($proration['credit_amount'] ?? 0, $price_decimals),
                'charge_amount' => self::normalizeContractAmount($proration['charge_amount'] ?? 0, $price_decimals),
                'net_amount' => self::normalizeContractAmount($proration['net_amount'] ?? 0, $price_decimals),
                'switch_fee' => self::normalizeContractAmount($proration['switch_fee'] ?? 0, $price_decimals),
                'refund_amount' => self::normalizeContractAmount($proration['refund_amount'] ?? 0, $price_decimals),
            ],
            'credit_source' => self::normalizeProrationCreditSource(
                is_array($proration['credit_source'] ?? null)
                    ? $proration['credit_source']
                    : [],
                $price_decimals
            ),
            'cycle_value' => [
                'value_basis' => sanitize_key((string) ($proration['value_basis'] ?? '')),
                'amount' => self::normalizeContractAmount(
                    $proration['charge_amount'] ?? 0,
                    $price_decimals
                ),
                'starts_at' => sanitize_text_field((string) ($proration['calculated_at'] ?? '')),
                'ends_at' => sanitize_text_field((string) ($proration['new_next_payment_date'] ?? '')),
            ],
            'proration_hash' => self::hashContractValue($proration),
        ];
    }

    /**
     * Validate that an order contains only the signed plan-switch charges.
     *
     * @param \WC_Order $order    Proration order.
     * @param array     $contract                  Authenticated order contract.
     * @param bool      $allow_compensation_refund Whether a stamped compensation refund may be present.
     * @return true|\WP_Error
     */
    private static function validateProrationOrderLayout(
        \WC_Order $order,
        array $contract,
        bool $allow_compensation_refund = false
    ) {
        $price_decimals = absint($contract['price_decimals']);
        if ($price_decimals > 8) {
            return new \WP_Error(
                'invalid_plan_switch_precision',
                __('The plan-switch order precision is invalid.', 'arraysubs')
            );
        }

        if (
            !empty($order->get_items('line_item'))
            || !empty($order->get_items('shipping'))
            || !empty($order->get_items('coupon'))
            || !empty($order->get_items('tax'))
        ) {
            return new \WP_Error(
                'invalid_plan_switch_items',
                __('The plan-switch order contains unsupported items.', 'arraysubs')
            );
        }

        if (
            !$allow_compensation_refund
            && !self::hasAuthenticatedProcessedMarker(
                $order,
                $contract,
                self::hashContractValue($contract)
            )
            && (float) $order->get_total_refunded() > 0
        ) {
            return new \WP_Error(
                'refunded_plan_switch_order',
                __('The refunded plan-switch order cannot update the subscription.', 'arraysubs')
            );
        }

        $expected = [];
        if (self::SETTLEMENT_MODE_PAYMENT === $contract['settlement_mode']) {
            if ((float) $contract['proration_amount'] > 0 || (float) $contract['switch_fee_amount'] <= 0) {
                $expected[self::ORDER_CHARGE_ROLE_PRORATION] = (string) $contract['proration_amount'];
            }
            if ((float) $contract['switch_fee_amount'] > 0) {
                $expected[self::ORDER_CHARGE_ROLE_SWITCH_FEE] = (string) $contract['switch_fee_amount'];
            }
        }

        $actual = [];
        foreach ($order->get_fees() as $fee) {
            $role = sanitize_key((string) $fee->get_meta(self::ORDER_CHARGE_ROLE_META, true));
            if (!isset($expected[$role]) || isset($actual[$role])) {
                return new \WP_Error(
                    'invalid_plan_switch_fees',
                    __('The plan-switch order fee layout could not be verified.', 'arraysubs')
                );
            }

            $actual[$role] = self::normalizeContractAmount($fee->get_total(), $price_decimals);
        }

        ksort($actual, SORT_STRING);
        ksort($expected, SORT_STRING);

        if ($actual !== $expected) {
            return new \WP_Error(
                'plan_switch_fee_mismatch',
                __('The plan-switch charge no longer matches its payment contract.', 'arraysubs')
            );
        }

        $order_total = self::normalizeContractAmount($order->get_total(), $price_decimals);
        $fee_total = self::normalizeContractAmount(
            array_sum(array_map('floatval', array_values($actual))),
            $price_decimals
        );

        $expected_total = self::normalizeContractAmount(
            $contract['proration']['net_amount'],
            $price_decimals
        );

        $valid_total = hash_equals((string) $contract['order_total'], $order_total)
            && hash_equals((string) $contract['order_total'], $fee_total)
            && hash_equals((string) $contract['order_total'], $expected_total);

        if (self::SETTLEMENT_MODE_CREDIT_ONLY === $contract['settlement_mode']) {
            $valid_total = $valid_total
                && [] === $actual
                && (float) $contract['order_total'] === 0.0
                && (float) $order->get_total_refunded() === 0.0
                && '' === trim((string) $order->get_transaction_id())
                && !($order->get_date_paid('edit') instanceof \WC_DateTime);
        } else {
            $valid_total = $valid_total && (float) $contract['order_total'] > 0;
        }

        if (!$valid_total) {
            return new \WP_Error(
                'plan_switch_total_mismatch',
                __('The plan-switch order total no longer matches its payment contract.', 'arraysubs')
            );
        }

        return true;
    }

    /**
     * Reconstruct the trusted update payload from a signed order contract.
     *
     * @param array $contract Authenticated order contract.
     * @return array
     */
    private static function buildProrationFromContract(array $contract): array
    {
        $proration = $contract['proration'];
        $new_plan = $contract['new_plan'];

        return [
            'success' => true,
            'subscription_id' => absint($contract['subscription_id']),
            'current_product_id' => absint($contract['old_product_id']),
            'new_product_id' => absint($contract['new_product_id']),
            'switch_type' => sanitize_key((string) $contract['switch_type']),
            'proration_type' => sanitize_key((string) $contract['proration_type']),
            'currency' => strtoupper(sanitize_text_field((string) $contract['currency'])),
            'value_basis' => sanitize_key((string) ($proration['value_basis'] ?? '')),
            'credit_amount' => (float) ($proration['credit_amount'] ?? 0),
            'charge_amount' => (float) ($proration['charge_amount'] ?? 0),
            'net_amount' => (float) ($proration['net_amount'] ?? 0),
            'switch_fee' => (float) ($proration['switch_fee'] ?? 0),
            'refund_amount' => (float) ($proration['refund_amount'] ?? 0),
            'new_plan' => [
                'price' => (float) ($new_plan['price'] ?? 0),
                'gross_price' => (float) ($new_plan['gross_price'] ?? 0),
                'billing_period' => sanitize_key((string) ($new_plan['billing_period'] ?? '')),
                'billing_interval' => max(1, absint($new_plan['billing_interval'] ?? 0)),
            ],
            'new_next_payment_date' => sanitize_text_field((string) ($new_plan['next_payment_date'] ?? '')),
        ];
    }

    /**
     * Whether a paid plan-change order was a one-time payment.
     *
     * A plan change paid at checkout, and the plan-switch order of a manually
     * billed subscription, settle the change only: the payment method that paid
     * them is not the subscription's renewal method, which stays as it is.
     * Only a plan-switch order whose signed contract locks it to the
     * subscription's own automatic billing may hand its payment credential to
     * the subscription. An order without an authentic contract never does.
     *
     * Reads only the signed contract, so it answers the same before and after
     * the switch is applied to the subscription.
     *
     * @param \WC_Order $order Paid or paying order.
     * @return bool
     */
    public static function isOneTimePlanChangePayment(\WC_Order $order): bool
    {
        $order_type = sanitize_key((string) $order->get_meta('_arraysubs_order_type', true));

        if ('plan_switch_checkout' === $order_type) {
            return true;
        }

        if ('plan_switch' !== $order_type) {
            return false;
        }

        $contract = $order->get_meta(self::ORDER_CONTRACT_META);
        $signature = (string) $order->get_meta(self::ORDER_CONTRACT_SIGNATURE_META);

        return !is_array($contract)
            || '' === $signature
            || !hash_equals(self::signProrationOrderContract($contract), $signature)
            || true !== ($contract['payment_method_locked'] ?? null);
    }

    /**
     * Sign a canonical plan-switch contract.
     *
     * @param array $contract Contract payload.
     * @return string
     */
    private static function signProrationOrderContract(array $contract): string
    {
        return hash_hmac('sha256', self::encodeContractValue($contract), wp_salt('auth'));
    }

    /**
     * Hash a canonical contract value.
     *
     * @param mixed $value Value to hash.
     * @return string
     */
    private static function hashContractValue($value): string
    {
        return hash('sha256', self::encodeContractValue($value));
    }

    /**
     * Encode a value with stable associative-key ordering.
     *
     * @param mixed $value Value to encode.
     * @return string
     */
    private static function encodeContractValue($value): string
    {
        $encoded = wp_json_encode(self::canonicalizeContractValue($value));

        return is_string($encoded) ? $encoded : '';
    }

    /**
     * Recursively sort associative arrays without changing list order.
     *
     * @param mixed $value Value to canonicalize.
     * @return mixed
     */
    private static function canonicalizeContractValue($value)
    {
        if (!is_array($value)) {
            return $value;
        }

        $is_list = $value === [] || array_keys($value) === range(0, count($value) - 1);
        if (!$is_list) {
            ksort($value, SORT_STRING);
        }

        foreach ($value as $key => $child) {
            $value[$key] = self::canonicalizeContractValue($child);
        }

        return $value;
    }

    /**
     * Normalize a monetary amount for exact contract comparisons.
     *
     * @param mixed $amount   Amount.
     * @param int   $decimals Decimal precision.
     * @return string
     */
    private static function normalizeContractAmount($amount, int $decimals): string
    {
        return number_format((float) $amount, max(0, min(8, $decimals)), '.', '');
    }

    /**
     * Normalize paid-cycle credit evidence for a signed contract.
     *
     * @param array $source   Raw proration source evidence.
     * @param int   $decimals Currency precision.
     * @return array
     */
    private static function normalizeProrationCreditSource(array $source, int $decimals): array
    {
        return [
            'order_id' => absint($source['order_id'] ?? 0),
            'charge_amount' => self::normalizeContractAmount($source['charge_amount'] ?? 0, $decimals),
            'available_amount' => self::normalizeContractAmount($source['available_amount'] ?? 0, $decimals),
            'credit_amount' => self::normalizeContractAmount($source['credit_amount'] ?? 0, $decimals),
            'value_basis' => sanitize_key((string) ($source['value_basis'] ?? '')),
            'source_type' => sanitize_key((string) ($source['source_type'] ?? '')),
            'source_contract' => strtolower(sanitize_text_field((string) ($source['source_contract'] ?? ''))),
            'paid_at' => sanitize_text_field((string) ($source['paid_at'] ?? '')),
            'cycle_start' => sanitize_text_field((string) ($source['cycle_start'] ?? '')),
            'cycle_end' => sanitize_text_field((string) ($source['cycle_end'] ?? '')),
            'calculated_at' => sanitize_text_field((string) ($source['calculated_at'] ?? '')),
            'cycle_seconds' => absint($source['cycle_seconds'] ?? 0),
            'elapsed_seconds' => absint($source['elapsed_seconds'] ?? 0),
            'remaining_seconds' => absint($source['remaining_seconds'] ?? 0),
            'cycle_days' => number_format(max(0.0, (float) ($source['cycle_days'] ?? 0)), 8, '.', ''),
            'days_used' => number_format(max(0.0, (float) ($source['days_used'] ?? 0)), 8, '.', ''),
            'days_remaining' => number_format(max(0.0, (float) ($source['days_remaining'] ?? 0)), 8, '.', ''),
        ];
    }
}
