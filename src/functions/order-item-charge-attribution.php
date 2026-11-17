<?php

/**
 * Order-item subscription charge-attribution helpers.
 *
 * @package ArraySubs\Functions
 */

defined('ABSPATH') || exit;

/**
 * Convert a currency amount to the store's integer minor units.
 *
 * @param float $amount Currency amount.
 * @return int
 */
function arraysubs_currency_amount_to_minor_units(float $amount): int
{
    $precision = max(0, wc_get_price_decimals());
    $factor = 10 ** $precision;

    return (int) round($amount * $factor);
}

/**
 * Allocate a signed currency amount across arbitrary weighted keys.
 *
 * The largest-remainder method keeps the result exact in the store's minor
 * units. Stable key ordering makes equal-remainder allocation deterministic.
 *
 * @param float $amount  Currency amount to allocate.
 * @param array $weights Positive weights keyed by the desired result keys.
 * @return array Allocated currency amounts keyed like $weights.
 */
function arraysubs_allocate_currency_amount_by_weights(float $amount, array $weights): array
{
    if (!is_finite($amount)) {
        return [];
    }

    $normalized_weights = [];

    foreach ($weights as $key => $weight) {
        if ((!is_int($key) && !is_string($key)) || '' === (string) $key || !is_numeric($weight)) {
            continue;
        }

        $weight = (float) $weight;

        if (is_finite($weight) && $weight > 0) {
            $normalized_weights[$key] = $weight;
        }
    }

    if (empty($normalized_weights)) {
        return [];
    }

    uksort($normalized_weights, static function ($left, $right): int {
        return strcmp((string) $left, (string) $right);
    });

    $precision = max(0, wc_get_price_decimals());
    $factor = 10 ** $precision;
    $amount_sign = $amount < 0 ? -1 : 1;
    $amount_units = abs((int) round($amount * $factor));
    $total_weight = array_sum($normalized_weights);
    $allocated_units = [];
    $remainders = [];
    $distributed_units = 0;

    foreach ($normalized_weights as $key => $weight) {
        $raw_units = $amount_units * ($weight / $total_weight);
        $whole_units = (int) floor($raw_units);

        $allocated_units[$key] = $whole_units;
        $distributed_units += $whole_units;
        $remainders[] = [
            'key'       => $key,
            'remainder' => $raw_units - $whole_units,
        ];
    }

    usort($remainders, static function (array $left, array $right): int {
        if ($left['remainder'] === $right['remainder']) {
            return strcmp((string) $left['key'], (string) $right['key']);
        }

        return $left['remainder'] > $right['remainder'] ? -1 : 1;
    });

    $remaining_units = $amount_units - $distributed_units;
    $remainder_count = count($remainders);

    for ($index = 0; $remaining_units > 0 && $remainder_count > 0; ++$index) {
        $key = $remainders[$index % $remainder_count]['key'];
        ++$allocated_units[$key];
        --$remaining_units;
    }

    $allocations = [];

    foreach ($allocated_units as $key => $units) {
        $allocations[$key] = $amount_sign * ($units / $factor);
    }

    return $allocations;
}

/**
 * Resolve the canonical source order for an order-item allocation read.
 *
 * @param \WC_Order_Item $item  Order item.
 * @param mixed          $order Optional source order or order ID.
 * @return \WC_Order|null
 */
function arraysubs_get_charge_allocation_source_order($item, $order = null): ?\WC_Order
{
    if ($order instanceof \WC_Order_Refund) {
        $order = wc_get_order($order->get_parent_id());
    }

    if ($order instanceof \WC_Order) {
        $item_order_id = $item instanceof \WC_Order_Item ? $item->get_order_id() : 0;

        if ($item_order_id > 0 && $item_order_id !== $order->get_id()) {
            $item_order = wc_get_order($item_order_id);

            if (
                !$item_order instanceof \WC_Order_Refund
                || $item_order->get_parent_id() !== $order->get_id()
            ) {
                return null;
            }
        }

        return $order;
    }

    if (is_numeric($order)) {
        $order = wc_get_order(absint($order));

        return $order instanceof \WC_Order
            ? arraysubs_get_charge_allocation_source_order($item, $order)
            : null;
    }

    if (!$item instanceof \WC_Order_Item || $item->get_order_id() <= 0) {
        return null;
    }

    $item_order = wc_get_order($item->get_order_id());

    if ($item_order instanceof \WC_Order_Refund) {
        $item_order = wc_get_order($item_order->get_parent_id());
    }

    return $item_order instanceof \WC_Order ? $item_order : null;
}

/**
 * Validate and normalize structured subscription allocations for one item.
 *
 * Allocation IDs may only refine subscriptions already linked to the source
 * order. The stored net and per-rate tax components must fit inside the actual
 * WooCommerce item components; malformed or over-attributed maps fail closed.
 *
 * @param \WC_Order_Item $item        Order item.
 * @param array          $allocations Candidate allocation map.
 * @param mixed          $order       Optional source order or order ID.
 * @return array<int,array{total:float,taxes:array<string,float>}>
 */
function arraysubs_validate_order_item_subscription_charge_allocations(
    $item,
    array $allocations,
    $order = null
): array {
    if (
        !$item instanceof \WC_Order_Item
        || !is_callable([$item, 'get_total'])
        || !is_callable([$item, 'get_taxes'])
        || empty($allocations)
    ) {
        return [];
    }

    $source_order = arraysubs_get_charge_allocation_source_order($item, $order);

    if (!$source_order instanceof \WC_Order || !function_exists('arraysubs_get_subscription_ids_for_order')) {
        return [];
    }

    $allowed_ids = array_values(array_unique(array_filter(array_map(
        'absint',
        arraysubs_get_subscription_ids_for_order($source_order)
    ))));

    if (empty($allowed_ids)) {
        return [];
    }

    $item_total = (float) $item->get_total();

    if (!is_finite($item_total)) {
        return [];
    }

    $item_total_units = arraysubs_currency_amount_to_minor_units($item_total);
    $item_taxes = $item->get_taxes();
    $item_tax_totals = is_array($item_taxes['total'] ?? null) ? $item_taxes['total'] : [];
    $item_tax_units = [];

    foreach ($item_tax_totals as $rate_id => $tax_amount) {
        $rate_key = sanitize_key((string) $rate_id);
        $tax_amount = (float) $tax_amount;

        if (
            '' !== $rate_key
            && is_finite($tax_amount)
            && !array_key_exists($rate_key, $item_tax_units)
        ) {
            $item_tax_units[$rate_key] = arraysubs_currency_amount_to_minor_units(
                $tax_amount
            );
        } else {
            return [];
        }
    }

    $normalized = [];
    $allocated_total_units = 0;
    $allocated_tax_units = [];

    foreach ($allocations as $subscription_id => $allocation) {
        $subscription_id = absint($subscription_id);

        if (
            $subscription_id <= 0
            || !in_array($subscription_id, $allowed_ids, true)
            || isset($normalized[$subscription_id])
            || !is_array($allocation)
            || !isset($allocation['total'])
            || !is_numeric($allocation['total'])
            || (isset($allocation['taxes']) && !is_array($allocation['taxes']))
        ) {
            return [];
        }

        $allocation_total = (float) $allocation['total'];

        if (!is_finite($allocation_total)) {
            return [];
        }

        $total_units = arraysubs_currency_amount_to_minor_units($allocation_total);

        if (
            (0 === $item_total_units && 0 !== $total_units)
            || ($item_total_units > 0 && $total_units < 0)
            || ($item_total_units < 0 && $total_units > 0)
        ) {
            return [];
        }

        $taxes = [];

        foreach ((array) ($allocation['taxes'] ?? []) as $rate_id => $tax_amount) {
            $rate_key = sanitize_key((string) $rate_id);

            if (
                '' === $rate_key
                || !is_numeric($tax_amount)
                || array_key_exists($rate_key, $taxes)
            ) {
                return [];
            }

            $tax_amount = (float) $tax_amount;

            if (!is_finite($tax_amount)) {
                return [];
            }

            $tax_units = arraysubs_currency_amount_to_minor_units($tax_amount);

            if (0 === $tax_units) {
                continue;
            }

            if (!array_key_exists($rate_key, $item_tax_units)) {
                return [];
            }

            if (
                (0 === $item_tax_units[$rate_key] && 0 !== $tax_units)
                || ($item_tax_units[$rate_key] > 0 && $tax_units < 0)
                || ($item_tax_units[$rate_key] < 0 && $tax_units > 0)
            ) {
                return [];
            }

            $taxes[$rate_key] = $tax_units / (10 ** max(0, wc_get_price_decimals()));
            $allocated_tax_units[$rate_key] = ($allocated_tax_units[$rate_key] ?? 0) + abs($tax_units);
        }

        if (0 === $total_units && empty($taxes)) {
            continue;
        }

        $allocated_total_units += abs($total_units);
        $normalized[$subscription_id] = [
            'total' => $total_units / (10 ** max(0, wc_get_price_decimals())),
            'taxes' => $taxes,
        ];
    }

    if ($allocated_total_units > abs($item_total_units)) {
        return [];
    }

    foreach ($allocated_tax_units as $rate_key => $tax_units) {
        if ($tax_units > abs($item_tax_units[$rate_key] ?? 0)) {
            return [];
        }
    }

    ksort($normalized, SORT_NUMERIC);

    return $normalized;
}

/**
 * Validate a complete shared charge-attribution envelope for one order item.
 *
 * The envelope proves both the subscription-owned amounts and the ordinary,
 * unowned remainder. Every net and tax component must add back to the current
 * WooCommerce item exactly in store minor units. This makes a later fee/tax
 * mutation stale and invalid instead of silently accepting a smaller historic
 * allocation that could overstate refundable subscription capacity.
 *
 * @param \WC_Order_Item $item     Order item.
 * @param array          $envelope Candidate attribution envelope.
 * @param mixed          $order    Optional source order or order ID.
 * @return array{version:int,allocations:array<int,array{total:float,taxes:array<string,float>}>,unowned:array{total:float,taxes:array<string,float>}}|null
 */
function arraysubs_validate_order_item_subscription_charge_envelope(
    $item,
    array $envelope,
    $order = null
): ?array {
    if (
        !$item instanceof \WC_Order_Item
        || !is_callable([$item, 'get_total'])
        || !is_callable([$item, 'get_taxes'])
        || 1 !== absint($envelope['version'] ?? 0)
        || !isset($envelope['allocations'])
        || !is_array($envelope['allocations'])
        || !isset($envelope['unowned'])
        || !is_array($envelope['unowned'])
        || !array_key_exists('total', $envelope['unowned'])
        || !is_numeric($envelope['unowned']['total'])
        || (isset($envelope['unowned']['taxes']) && !is_array($envelope['unowned']['taxes']))
    ) {
        return null;
    }

    $source_order = arraysubs_get_charge_allocation_source_order($item, $order);

    if (
        !$source_order instanceof \WC_Order
        || !function_exists('arraysubs_get_subscription_ids_for_order')
        || empty(arraysubs_get_subscription_ids_for_order($source_order))
    ) {
        return null;
    }

    $allocations = [];

    if (!empty($envelope['allocations'])) {
        $allocations = arraysubs_validate_order_item_subscription_charge_allocations(
            $item,
            $envelope['allocations'],
            $source_order
        );

        if (empty($allocations)) {
            return null;
        }
    }

    $item_total = (float) $item->get_total();
    $unowned_total = (float) $envelope['unowned']['total'];

    if (!is_finite($item_total) || !is_finite($unowned_total)) {
        return null;
    }

    $item_total_units = arraysubs_currency_amount_to_minor_units($item_total);
    $unowned_total_units = arraysubs_currency_amount_to_minor_units($unowned_total);

    if (
        (0 === $item_total_units && 0 !== $unowned_total_units)
        || ($item_total_units > 0 && $unowned_total_units < 0)
        || ($item_total_units < 0 && $unowned_total_units > 0)
    ) {
        return null;
    }

    $allocated_total_units = 0;

    foreach ($allocations as $allocation) {
        $allocated_total_units += arraysubs_currency_amount_to_minor_units(
            (float) $allocation['total']
        );
    }

    if (($allocated_total_units + $unowned_total_units) !== $item_total_units) {
        return null;
    }

    $item_tax_data = $item->get_taxes();
    $raw_item_taxes = is_array($item_tax_data['total'] ?? null) ? $item_tax_data['total'] : [];
    $item_tax_units = [];

    foreach ($raw_item_taxes as $rate_id => $tax_amount) {
        $rate_key = sanitize_key((string) $rate_id);
        $tax_amount = (float) $tax_amount;

        if (
            '' === $rate_key
            || !is_finite($tax_amount)
            || array_key_exists($rate_key, $item_tax_units)
        ) {
            return null;
        }

        $item_tax_units[$rate_key] = arraysubs_currency_amount_to_minor_units($tax_amount);
    }

    $unowned_taxes = [];

    foreach ((array) ($envelope['unowned']['taxes'] ?? []) as $rate_id => $tax_amount) {
        $rate_key = sanitize_key((string) $rate_id);

        if (
            '' === $rate_key
            || !is_numeric($tax_amount)
            || array_key_exists($rate_key, $unowned_taxes)
            || !array_key_exists($rate_key, $item_tax_units)
        ) {
            return null;
        }

        $tax_amount = (float) $tax_amount;

        if (!is_finite($tax_amount)) {
            return null;
        }

        $tax_units = arraysubs_currency_amount_to_minor_units($tax_amount);

        if (
            (0 === $item_tax_units[$rate_key] && 0 !== $tax_units)
            || ($item_tax_units[$rate_key] > 0 && $tax_units < 0)
            || ($item_tax_units[$rate_key] < 0 && $tax_units > 0)
        ) {
            return null;
        }

        if (0 !== $tax_units) {
            $unowned_taxes[$rate_key] = $tax_units / (10 ** max(0, wc_get_price_decimals()));
        }
    }

    foreach ($item_tax_units as $rate_key => $item_units) {
        $allocated_units = 0;

        foreach ($allocations as $allocation) {
            $allocated_units += arraysubs_currency_amount_to_minor_units(
                (float) ($allocation['taxes'][$rate_key] ?? 0)
            );
        }

        $unowned_units = arraysubs_currency_amount_to_minor_units(
            (float) ($unowned_taxes[$rate_key] ?? 0)
        );

        if (($allocated_units + $unowned_units) !== $item_units) {
            return null;
        }
    }

    return [
        'version' => 1,
        'allocations' => $allocations,
        'unowned' => [
            'total' => $unowned_total_units / (10 ** max(0, wc_get_price_decimals())),
            'taxes' => $unowned_taxes,
        ],
    ];
}

/**
 * Read and validate a persisted shared charge-attribution envelope.
 *
 * A null result means no trustworthy complete envelope is present. A valid
 * envelope may intentionally contain no subscription allocations when every
 * source belongs to ordinary cart lines.
 *
 * @param \WC_Order_Item $item  Order item.
 * @param mixed          $order Optional source order or order ID.
 * @return array{version:int,allocations:array<int,array{total:float,taxes:array<string,float>}>,unowned:array{total:float,taxes:array<string,float>}}|null
 */
function arraysubs_get_order_item_subscription_charge_envelope($item, $order = null): ?array
{
    if (!$item instanceof \WC_Order_Item) {
        return null;
    }

    $meta_key = '_arraysubs_subscription_charge_allocations';

    if (!$item->meta_exists($meta_key)) {
        return null;
    }

    $stored = $item->get_meta($meta_key, true);

    if (!is_array($stored)) {
        return null;
    }

    return arraysubs_validate_order_item_subscription_charge_envelope(
        $item,
        $stored,
        $order
    );
}

/**
 * Read validated per-subscription charge allocations from an order item.
 *
 * The structured shared-allocation meta takes precedence. Canonical direct
 * `_subscription_id` ownership is exposed through the same return shape so
 * consumers need only one item-attribution API.
 *
 * @param \WC_Order_Item $item  Order item.
 * @param mixed          $order Optional source order or order ID.
 * @return array<int,array{total:float,taxes:array<string,float>}>
 */
function arraysubs_get_order_item_subscription_charge_allocations($item, $order = null): array
{
    if (
        !$item instanceof \WC_Order_Item
        || !is_callable([$item, 'get_total'])
        || !is_callable([$item, 'get_taxes'])
    ) {
        return [];
    }

    if ($item->meta_exists('_arraysubs_subscription_charge_allocations')) {
        $envelope = arraysubs_get_order_item_subscription_charge_envelope($item, $order);

        return is_array($envelope) ? $envelope['allocations'] : [];
    }

    $subscription_id = absint($item->get_meta('_subscription_id', true));

    if ($subscription_id <= 0) {
        return [];
    }

    $taxes = $item->get_taxes();
    $taxes = is_array($taxes['total'] ?? null) ? $taxes['total'] : [];

    return arraysubs_validate_order_item_subscription_charge_allocations(
        $item,
        [
            $subscription_id => [
                'total' => $item->get_total(),
                'taxes' => $taxes,
            ],
        ],
        $order
    );
}

/**
 * Persist a validated structured charge allocation on an order item.
 *
 * The caller owns saving an already-persisted item so this helper also works
 * for the unsaved item objects present during classic checkout order creation.
 *
 * @param \WC_Order_Item $item        Order item.
 * @param array          $allocations Allocation map.
 * @param mixed          $order       Optional source order or order ID.
 * @return bool True when a complete valid attribution envelope was stored.
 */
function arraysubs_set_order_item_subscription_charge_allocations(
    $item,
    array $allocations,
    $order = null
): bool {
    if (!$item instanceof \WC_Order_Item) {
        return false;
    }

    $source_order = arraysubs_get_charge_allocation_source_order($item, $order);

    if (
        !$source_order instanceof \WC_Order
        || !function_exists('arraysubs_get_subscription_ids_for_order')
        || empty(arraysubs_get_subscription_ids_for_order($source_order))
    ) {
        $item->delete_meta_data('_arraysubs_subscription_charge_allocations');
        return false;
    }

    $normalized = [];

    if (!empty($allocations)) {
        $normalized = arraysubs_validate_order_item_subscription_charge_allocations(
            $item,
            $allocations,
            $source_order
        );

        if (empty($normalized)) {
            $item->delete_meta_data('_arraysubs_subscription_charge_allocations');
            return false;
        }
    }

    $precision = max(0, wc_get_price_decimals());
    $allocated_total_units = 0;
    $allocated_tax_units = [];

    foreach ($normalized as &$allocation) {
        $allocated_total_units += arraysubs_currency_amount_to_minor_units(
            (float) $allocation['total']
        );
        $allocation['total'] = wc_format_decimal($allocation['total'], $precision);

        foreach ($allocation['taxes'] as $rate_key => &$tax_amount) {
            $allocated_tax_units[$rate_key] = ($allocated_tax_units[$rate_key] ?? 0)
                + arraysubs_currency_amount_to_minor_units((float) $tax_amount);
            $tax_amount = wc_format_decimal($tax_amount, $precision);
        }
        unset($tax_amount);
    }
    unset($allocation);

    $item_tax_data = $item->get_taxes();
    $raw_item_taxes = is_array($item_tax_data['total'] ?? null) ? $item_tax_data['total'] : [];
    $unowned_taxes = [];

    foreach ($raw_item_taxes as $rate_id => $tax_amount) {
        $rate_key = sanitize_key((string) $rate_id);

        if ('' === $rate_key || !is_numeric($tax_amount) || !is_finite((float) $tax_amount)) {
            $item->delete_meta_data('_arraysubs_subscription_charge_allocations');
            return false;
        }

        $unowned_units = arraysubs_currency_amount_to_minor_units((float) $tax_amount)
            - (int) ($allocated_tax_units[$rate_key] ?? 0);

        if (0 !== $unowned_units) {
            $unowned_taxes[$rate_key] = wc_format_decimal(
                $unowned_units / (10 ** $precision),
                $precision
            );
        }
    }

    $unowned_total_units = arraysubs_currency_amount_to_minor_units((float) $item->get_total())
        - $allocated_total_units;
    $envelope = [
        'version' => 1,
        'allocations' => $normalized,
        'unowned' => [
            'total' => wc_format_decimal(
                $unowned_total_units / (10 ** $precision),
                $precision
            ),
            'taxes' => $unowned_taxes,
        ],
    ];

    if (null === arraysubs_validate_order_item_subscription_charge_envelope(
        $item,
        $envelope,
        $source_order
    )) {
        $item->delete_meta_data('_arraysubs_subscription_charge_allocations');
        return false;
    }

    $item->update_meta_data('_arraysubs_subscription_charge_allocations', $envelope);

    return true;
}

/**
 * Get gross charge ownership amounts for an order item.
 *
 * @param \WC_Order_Item $item  Order item.
 * @param mixed          $order Optional source order or order ID.
 * @return array<int,float> Gross amount keyed by subscription ID.
 */
function arraysubs_get_order_item_subscription_charge_amounts($item, $order = null): array
{
    $amounts = [];

    foreach (arraysubs_get_order_item_subscription_charge_allocations($item, $order) as $subscription_id => $allocation) {
        $amounts[$subscription_id] = (float) $allocation['total']
            + array_sum(array_map('floatval', $allocation['taxes']));
    }

    return $amounts;
}
