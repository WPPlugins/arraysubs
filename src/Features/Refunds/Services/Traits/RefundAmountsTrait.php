<?php

/**
 * Refund Amounts Trait
 *
 * Split from Hooks.php — verbatim method moves only, no logic changes.
 *
 * @package ArraySubs\Features\Refunds\Services\Traits
 */

namespace ArraySubs\Features\Refunds\Services\Traits;

defined('ABSPATH') || exit;


trait RefundAmountsTrait
{
    /**
     * Allocate one WooCommerce refund delta across its validated subscriptions.
     *
     * @param \WC_Order_Refund $refund           Refund object.
     * @param \WC_Order        $order            Source order.
     * @param int[]            $subscription_ids Validated subscription IDs.
     * @return array<int, float>|null Refund amounts, or null when the complete
     *                                delta cannot be safely allocated.
     */
    private function getRefundAmountsBySubscription(
        \WC_Order_Refund $refund,
        \WC_Order $order,
        array $subscription_ids
    ): ?array
    {
        $subscription_ids = array_values(array_unique(array_filter(array_map('absint', $subscription_ids))));
        $refund_amount = abs((float) $refund->get_total());

        if (empty($subscription_ids)) {
            return [];
        }

        if ($refund->meta_exists('_arraysubs_refund_allocations')) {
            $state = function_exists('arraysubs_get_validated_persisted_refund_state')
                ? arraysubs_get_validated_persisted_refund_state($refund, $order)
                : null;
            $allocations = is_array($state) && empty($state['unrelated'])
                ? $state['allocations']
                : null;

            if ($allocations === null) {
                return null;
            }

            foreach (array_keys($allocations) as $subscription_id) {
                if (!in_array($subscription_id, $subscription_ids, true)) {
                    return null;
                }
            }

            $capacities = $this->getRemainingRefundCapacities(
                $order,
                array_keys($allocations),
                $refund->get_id()
            );

            foreach ($allocations as $subscription_id => $allocated_amount) {
                if (
                    !array_key_exists($subscription_id, $capacities)
                    || $this->toCurrencyUnits($allocated_amount)
                        > $this->toCurrencyUnits((float) $capacities[$subscription_id])
                ) {
                    return null;
                }
            }

            return $allocations;
        }

        $line_context = $this->getSubscriptionIdsForSavedRefundItems($refund, $order);

        if ($line_context['has_material_line']) {
            $line_subscription_ids = $line_context['subscription_ids'];
            sort($line_subscription_ids, SORT_NUMERIC);
            sort($subscription_ids, SORT_NUMERIC);

            if (
                !$line_context['valid']
                || $line_subscription_ids !== $subscription_ids
            ) {
                return null;
            }

            $allocations = $line_context['amounts'];
            $capacities = $this->getRemainingRefundCapacities(
                $order,
                array_keys($allocations),
                $refund->get_id()
            );

            foreach ($allocations as $subscription_id => $allocated_amount) {
                if (
                    !array_key_exists($subscription_id, $capacities)
                    || $this->toCurrencyUnits((float) $allocated_amount)
                        > $this->toCurrencyUnits((float) $capacities[$subscription_id])
                ) {
                    return null;
                }
            }

            return $allocations;
        }

        if ($refund_amount <= 0) {
            return [];
        }

        $capacities = $this->getRemainingRefundCapacities(
            $order,
            $subscription_ids,
            $refund->get_id()
        );
        if (
            $this->toCurrencyUnits($refund_amount)
            > $this->toCurrencyUnits(array_sum($capacities))
        ) {
            return null;
        }

        $weights = $this->getSubscriptionItemAmounts($refund, $subscription_ids);

        if ($weights === null) {
            return null;
        }

        if (array_sum($weights) <= 0) {
            $weights = $capacities;
        }

        $allocated = $this->allocateCurrencyAmount($refund_amount, $weights, $capacities);

        if (
            $this->toCurrencyUnits(array_sum($allocated))
            !== $this->toCurrencyUnits($refund_amount)
        ) {
            return null;
        }

        return $allocated;
    }

    /**
     * Get each subscription's remaining attributable amount on an order.
     *
     * @param \WC_Order $order            Source order.
     * @param int[]     $subscription_ids Subscription IDs.
     * @return array<int, float> Remaining amount keyed by subscription ID.
     */
    private function getRemainingRefundCapacities(
        \WC_Order $order,
        array $subscription_ids,
        int $exclude_refund_id = 0
    ): array
    {
        if (function_exists('arraysubs_get_subscription_order_refundable_amount')) {
            $capacities = [];

            foreach ($subscription_ids as $subscription_id) {
                $subscription_id = absint($subscription_id);
                if ($subscription_id <= 0) {
                    continue;
                }

                $capacities[$subscription_id] = arraysubs_get_subscription_order_refundable_amount(
                    $order,
                    $subscription_id,
                    $exclude_refund_id
                );
            }

            return $capacities;
        }

        $order_amount = abs((float) $order->get_total());
        $all_subscription_ids = $this->getChargeOwnerIdsForOrder($order);
        $weights = $this->getSubscriptionItemAmounts($order, $all_subscription_ids);
        $weights = is_array($weights) ? $weights : [];

        if (1 === count($all_subscription_ids)) {
            $base_amounts = [$all_subscription_ids[0] => $order_amount];
        } else {
            if (array_sum($weights) <= 0) {
                $weights = array_fill_keys($all_subscription_ids, 1.0);
            }

            $base_amounts = $this->allocateCurrencyAmount($order_amount, $weights);
        }

        $capacities = [];

        foreach ($subscription_ids as $subscription_id) {
            $recorded_amount = 0.0;
            $history = get_post_meta($subscription_id, '_refund_history', true);
            $history = is_array($history) ? $history : [];

            foreach ($history as $entry) {
                if (
                    absint($entry['order_id'] ?? 0) === $order->get_id()
                    && absint($entry['refund_id'] ?? 0) !== $exclude_refund_id
                ) {
                    $recorded_amount += abs((float) ($entry['amount'] ?? 0));
                }
            }

            $capacities[$subscription_id] = max(
                0.0,
                (float) ($base_amounts[$subscription_id] ?? 0) - $recorded_amount
            );
        }

        return $capacities;
    }

    /**
     * Sum linked order-item amounts for each subscription.
     *
     * @param \WC_Abstract_Order $order            Order or refund object.
     * @param int[]              $subscription_ids Allowed subscription IDs.
     * @return array<int, float>|null Item weights, or null for invalid refund attribution.
     */
    private function getSubscriptionItemAmounts(
        \WC_Abstract_Order $order,
        array $subscription_ids
    ): ?array
    {
        $amounts = array_fill_keys($subscription_ids, 0.0);
        $source_order = $order instanceof \WC_Order_Refund
            ? wc_get_order($order->get_parent_id())
            : null;

        foreach ($order->get_items(['line_item', 'fee', 'shipping']) as $item) {
            if ($source_order instanceof \WC_Order) {
                $source_item = $source_order->get_item(
                    absint($item->get_meta('_refunded_item_id', true))
                );

                if (!$source_item instanceof \WC_Order_Item) {
                    return null;
                }

                $refund_tax_data = $item->get_taxes();
                $refund_tax_values = is_array($refund_tax_data['total'] ?? null)
                    ? $refund_tax_data['total']
                    : [];
                $context = $this->getRefundAttributionForSourceItem(
                    $source_item,
                    $source_order,
                    [
                        'qty' => abs((float) $item->get_quantity()),
                        'refund_total' => -(float) $item->get_total(),
                        'refund_tax' => array_map(
                            static function ($tax_amount) {
                                return -(float) $tax_amount;
                            },
                            $refund_tax_values
                        ),
                    ],
                    $subscription_ids
                );

                if (!$context['valid']) {
                    return null;
                }

                $item_amounts = $context['amounts'];
            } elseif (function_exists('arraysubs_get_order_item_subscription_charge_amounts')) {
                $item_amounts = arraysubs_get_order_item_subscription_charge_amounts(
                    $item,
                    $order
                );
            } else {
                $subscription_id = absint($item->get_meta('_subscription_id', true));
                $item_amounts = $subscription_id > 0
                    ? [
                        $subscription_id => (float) $item->get_total()
                            + (float) $item->get_total_tax(),
                    ]
                    : [];
            }

            foreach ($item_amounts as $subscription_id => $item_amount) {
                $subscription_id = absint($subscription_id);

                if (array_key_exists($subscription_id, $amounts)) {
                    $amounts[$subscription_id] += (float) $item_amount;
                }
            }
        }

        foreach ($amounts as $subscription_id => $amount) {
            $amounts[$subscription_id] = max(0.0, (float) $amount);
        }

        return $amounts;
    }

    /**
     * Allocate a currency amount deterministically in integer minor units.
     *
     * @param float             $amount     Amount to allocate.
     * @param array<int, float> $weights    Relative subscription weights.
     * @param array<int, float> $capacities Optional per-subscription maximums.
     * @return array<int, float> Allocated amount keyed by subscription ID.
     */
    private function allocateCurrencyAmount(float $amount, array $weights, array $capacities = []): array
    {
        ksort($weights, SORT_NUMERIC);

        $precision = max(0, wc_get_price_decimals());
        $factor = 10 ** $precision;
        $amount_units = (int) round(max(0.0, $amount) * $factor);
        $weight_values = [];
        $capacity_units = [];
        $allocated_units = [];

        foreach ($weights as $subscription_id => $weight) {
            $subscription_id = absint($subscription_id);
            if ($subscription_id <= 0) {
                continue;
            }

            $weight_values[$subscription_id] = max(0.0, (float) $weight);
            $capacity_units[$subscription_id] = array_key_exists($subscription_id, $capacities)
                ? (int) round(max(0.0, (float) $capacities[$subscription_id]) * $factor)
                : $amount_units;
            $allocated_units[$subscription_id] = 0;
        }

        $remaining_units = min($amount_units, array_sum($capacity_units));

        while ($remaining_units > 0) {
            $active_ids = array_values(array_filter(
                array_keys($weight_values),
                static function ($subscription_id) use ($weight_values, $capacity_units, $allocated_units) {
                    return $weight_values[$subscription_id] > 0
                        && $allocated_units[$subscription_id] < $capacity_units[$subscription_id];
                }
            ));

            if (empty($active_ids)) {
                break;
            }

            $total_weight = array_sum(array_intersect_key($weight_values, array_flip($active_ids)));
            $distributed_units = 0;

            foreach ($active_ids as $subscription_id) {
                $share_units = (int) floor(
                    $remaining_units * ($weight_values[$subscription_id] / $total_weight)
                );
                $share_units = min(
                    $share_units,
                    $capacity_units[$subscription_id] - $allocated_units[$subscription_id]
                );

                if ($share_units <= 0) {
                    continue;
                }

                $allocated_units[$subscription_id] += $share_units;
                $distributed_units += $share_units;
            }

            if ($distributed_units <= 0) {
                $subscription_id = $active_ids[0];
                ++$allocated_units[$subscription_id];
                --$remaining_units;
                continue;
            }

            $remaining_units -= $distributed_units;
        }

        $allocated = [];

        foreach ($allocated_units as $subscription_id => $units) {
            if ($units > 0) {
                $allocated[$subscription_id] = $units / $factor;
            }
        }

        return $allocated;
    }

    /**
     * Convert a decimal currency amount to the store's integer minor units.
     *
     * @param float $amount Currency amount.
     * @return int
     */
    private function toCurrencyUnits(float $amount): int
    {
        $precision = max(0, wc_get_price_decimals());
        $factor = 10 ** $precision;

        return (int) round(max(0.0, $amount) * $factor);
    }

    /**
     * Convert a signed decimal currency component to integer minor units.
     *
     * @param float $amount Signed currency amount.
     * @return int
     */
    private function toSignedCurrencyUnits(float $amount): int
    {
        $precision = max(0, wc_get_price_decimals());
        $factor = 10 ** $precision;

        return (int) round($amount * $factor);
    }
}
