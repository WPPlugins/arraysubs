<?php

/**
 * Refund Helper Functions
 *
 * Global helper functions for subscription refund operations.
 *
 * @package ArraySubs
 * @since 1.0.0
 */

defined('ABSPATH') || exit;

use ArraySubs\Features\PlanSwitching\Services\ProrationCalculator;
use ArraySubs\Features\Refunds\Services\RefundProcessor;

/**
 * Calculate prorated refund amount for a subscription
 *
 * Calculates refund based on unused days remaining in the current billing cycle.
 *
 * @param int         $subscription_id Subscription ID
 * @param string|null $cancel_date     Optional cancel date (defaults to now)
 * @return float Prorated refund amount
 */
function arraysubs_calculate_prorated_refund(int $subscription_id, ?string $cancel_date = null): float
{
    $proration = ProrationCalculator::calculateProrationRefund($subscription_id, $cancel_date);

    if (!$proration['success']) {
        return 0.0;
    }

    return floatval($proration['refund_amount']);
}

/**
 * Get detailed prorated refund calculation
 *
 * Returns full calculation details including days used/unused.
 *
 * @param int         $subscription_id Subscription ID
 * @param string|null $cancel_date     Optional cancel date
 * @return array Calculation details with keys: success, refund_amount, days_used, days_unused, etc.
 */
function arraysubs_get_prorated_refund_details(int $subscription_id, ?string $cancel_date = null): array
{
    return ProrationCalculator::calculateProrationRefund($subscription_id, $cancel_date);
}

/**
 * Check if a subscription can be refunded
 *
 * @param int $subscription_id Subscription ID
 * @return bool
 */
function arraysubs_can_refund_subscription(int $subscription_id): bool
{
    $result = RefundProcessor::canRefund($subscription_id);
    return $result['can_refund'] ?? false;
}

/**
 * Get maximum refundable amount for a subscription
 *
 * @param int $subscription_id Subscription ID
 * @return float Maximum refundable amount
 */
function arraysubs_get_max_refundable_amount(int $subscription_id): float
{
    $result = RefundProcessor::canRefund($subscription_id);
    return floatval($result['max_amount'] ?? 0);
}

/**
 * Get total amount refunded for a subscription
 *
 * @param int $subscription_id Subscription ID
 * @return float Total refunded
 */
function arraysubs_get_total_refunded(int $subscription_id): float
{
    return RefundProcessor::getTotalRefunded($subscription_id);
}

/**
 * Get refund history for a subscription
 *
 * @param int $subscription_id Subscription ID
 * @return array Array of refund history entries
 */
function arraysubs_get_refund_history(int $subscription_id): array
{
    return RefundProcessor::getRefundHistory($subscription_id);
}

/**
 * Process a prorated refund for a subscription
 *
 * @param int    $subscription_id Subscription ID
 * @param string $reason          Refund reason
 * @param bool   $cancel_after    Whether to cancel after refund
 * @return array Result with 'success', 'refund_id', 'amount', etc.
 */
function arraysubs_process_prorated_refund(int $subscription_id, string $reason = '', bool $cancel_after = true): array
{
    return RefundProcessor::processProratedRefund($subscription_id, $reason, $cancel_after);
}

/**
 * Process a full refund for an order
 *
 * @param int    $order_id Order ID
 * @param string $reason   Refund reason
 * @return array Result with 'success', 'refund_id', etc.
 */
function arraysubs_process_full_order_refund(int $order_id, string $reason = ''): array
{
    return RefundProcessor::processFullRefund($order_id, $reason);
}

/**
 * Process a partial refund for an order
 *
 * @param int    $order_id Order ID
 * @param float  $amount   Refund amount
 * @param string $reason   Refund reason
 * @return array Result with 'success', 'refund_id', etc.
 */
function arraysubs_process_partial_order_refund(int $order_id, float $amount, string $reason = ''): array
{
    return RefundProcessor::processPartialRefund($order_id, $amount, $reason);
}

/**
 * Check if an order is fully refunded
 *
 * @param int|\WC_Order $order Order ID or object
 * @return bool
 */
function arraysubs_is_order_fully_refunded($order): bool
{
    if (is_int($order)) {
        $order = wc_get_order($order);
    }

    if (!$order instanceof \WC_Order) {
        return false;
    }

    $total = floatval($order->get_total());
    $refunded = floatval($order->get_total_refunded());

    // Use small tolerance for floating point comparison
    return ($total - $refunded) < 0.01;
}

/**
 * Get refundable amount for an order
 *
 * @param int|\WC_Order $order Order ID or object
 * @return float Refundable amount
 */
function arraysubs_get_order_refundable_amount($order): float
{
    if (is_int($order)) {
        $order = wc_get_order($order);
    }

    if (!$order instanceof \WC_Order) {
        return 0.0;
    }

    return max(0, floatval($order->get_total()) - floatval($order->get_total_refunded()));
}

/**
 * Get refunds already attributed to a subscription for one order.
 *
 * A refund ID may be excluded when replaying a saved refund, allowing callers
 * to reconstruct the capacity that existed immediately before that refund.
 *
 * @param int $subscription_id   Subscription ID.
 * @param int $order_id          Order ID.
 * @param int $exclude_refund_id Refund ID to omit from the total.
 * @return float Attributed refunded amount.
 */
function arraysubs_get_subscription_order_refunded_amount(
    int $subscription_id,
    int $order_id,
    int $exclude_refund_id = 0
): float
{
    $subscription_id = absint($subscription_id);
    $order_id = absint($order_id);
    $exclude_refund_id = absint($exclude_refund_id);

    if ($subscription_id <= 0 || $order_id <= 0) {
        return 0.0;
    }

    $history = get_post_meta($subscription_id, '_refund_history', true);
    $history = is_array($history) ? $history : [];
    $refunded_amount = 0.0;
    $counted_refunds = [];

    foreach ($history as $entry) {
        if (!is_array($entry) || absint($entry['order_id'] ?? 0) !== $order_id) {
            continue;
        }

        if (
            $exclude_refund_id > 0
            && absint($entry['refund_id'] ?? 0) === $exclude_refund_id
        ) {
            continue;
        }

        $entry_amount = $entry['amount'] ?? null;

        if (!is_numeric($entry_amount) || !is_finite((float) $entry_amount)) {
            continue;
        }

        $entry_amount = abs((float) $entry_amount);
        $entry_refund_id = absint($entry['refund_id'] ?? 0);

        if ($entry_refund_id > 0 && isset($counted_refunds[$entry_refund_id])) {
            if (
                arraysubs_currency_amount_to_minor_units($counted_refunds[$entry_refund_id])
                === arraysubs_currency_amount_to_minor_units($entry_amount)
            ) {
                continue;
            }
        }

        $refunded_amount += $entry_amount;

        if ($entry_refund_id > 0) {
            $counted_refunds[$entry_refund_id] = $entry_amount;
        }
    }

    return max(0.0, $refunded_amount);
}

/**
 * Build a common invalid source-line attribution result.
 *
 * @return array
 */
function arraysubs_invalid_refund_source_attribution(): array
{
    return [
        'valid' => false,
        'has_material_line' => true,
        'proven_ordinary' => false,
        'quantity_subscription_ids' => [],
        'requested_amount_units' => 0,
        'amounts' => [],
    ];
}

/**
 * Allocate one signed refund component through canonical source ownership.
 *
 * @param float             $refund_component     Signed requested component.
 * @param float             $source_component     Signed source component.
 * @param array<int,float>  $subscription_amounts Signed owner components.
 * @return array<int,float>|null Allocations, or null for invalid input.
 */
function arraysubs_allocate_refund_component_to_subscriptions(
    float $refund_component,
    float $source_component,
    array $subscription_amounts
): ?array {
    $refund_units = arraysubs_currency_amount_to_minor_units($refund_component);
    $source_units = arraysubs_currency_amount_to_minor_units($source_component);

    if (0 === $refund_units) {
        return [];
    }

    if (
        0 === $source_units
        || ($refund_units > 0) !== ($source_units > 0)
        || abs($refund_units) > abs($source_units)
        || !function_exists('arraysubs_allocate_currency_amount_by_weights')
    ) {
        return null;
    }

    $weights = [];
    $owned_units = 0;

    foreach ($subscription_amounts as $subscription_id => $subscription_amount) {
        $subscription_id = absint($subscription_id);

        if (!is_numeric($subscription_amount)) {
            return null;
        }

        $subscription_amount = (float) $subscription_amount;

        if (!is_finite($subscription_amount)) {
            return null;
        }

        $subscription_units = arraysubs_currency_amount_to_minor_units(
            $subscription_amount
        );

        if (0 === $subscription_units) {
            continue;
        }

        if (
            $subscription_id <= 0
            || ($subscription_units > 0) !== ($source_units > 0)
        ) {
            return null;
        }

        $weights[$subscription_id] = abs($subscription_units);
        $owned_units += abs($subscription_units);
    }

    if ($owned_units > abs($source_units)) {
        return null;
    }

    $unowned_units = abs($source_units) - $owned_units;

    if ($unowned_units > 0) {
        $weights['unowned'] = $unowned_units;
    }

    $factor = 10 ** max(0, wc_get_price_decimals());
    $allocated = arraysubs_allocate_currency_amount_by_weights(
        $refund_units / $factor,
        $weights
    );
    unset($allocated['unowned']);

    return array_map('floatval', $allocated);
}

/**
 * Determine whether an ownerless source item is provably ordinary cart value.
 *
 * @param \WC_Order_Item $item  Source order item.
 * @param \WC_Order      $order Source order.
 * @return bool
 */
function arraysubs_is_proven_ordinary_refund_source_item(
    \WC_Order_Item $item,
    \WC_Order $order
): bool {
    if ($item->meta_exists('_arraysubs_subscription_charge_allocations')) {
        if (!function_exists('arraysubs_get_order_item_subscription_charge_envelope')) {
            return false;
        }

        $envelope = arraysubs_get_order_item_subscription_charge_envelope($item, $order);

        return is_array($envelope) && empty($envelope['allocations']);
    }

    if (
        $item->meta_exists('_subscription_id')
        || !$item->is_type('line_item')
        || !is_callable([$item, 'get_product_id'])
        || !function_exists('arraysubs_is_subscription_product')
        || !arraysubs_order_has_canonical_item_charge_attribution($order)
    ) {
        return false;
    }

    $product_id = absint($item->get_product_id());

    if (is_callable([$item, 'get_variation_id'])) {
        $variation_id = absint($item->get_variation_id());

        if ($variation_id > 0) {
            $product_id = $variation_id;
        }
    }

    return $product_id > 0 && !arraysubs_is_subscription_product($product_id);
}

/**
 * Check whether an order has canonical subscription ownership on any item.
 *
 * This distinguishes a new mixed order's ownerless ordinary line from a
 * legacy single-owner order whose only subscription line simply lacks item
 * metadata. Order-level linkage alone is not sufficient proof.
 *
 * @param \WC_Order $order Source order.
 * @return bool
 */
function arraysubs_order_has_canonical_item_charge_attribution(\WC_Order $order): bool
{
    $linked_ids = arraysubs_get_subscription_ids_for_order($order);

    foreach ($order->get_items(['line_item', 'fee', 'shipping']) as $order_item) {
        $direct_id = absint($order_item->get_meta('_subscription_id', true));

        if ($direct_id > 0 && in_array($direct_id, $linked_ids, true)) {
            return true;
        }

        if (
            !$order_item->meta_exists('_arraysubs_subscription_charge_allocations')
            || !function_exists('arraysubs_get_order_item_subscription_charge_envelope')
        ) {
            continue;
        }

        $envelope = arraysubs_get_order_item_subscription_charge_envelope(
            $order_item,
            $order
        );

        if (is_array($envelope) && !empty($envelope['allocations'])) {
            return true;
        }
    }

    return false;
}

/**
 * Attribute one persisted-refund source line through canonical ownership.
 *
 * @param \WC_Order_Item $item                Source order item.
 * @param \WC_Order      $order               Source order.
 * @param array          $line_data           Source-facing refund line data.
 * @param int[]          $refund_eligible_ids Canonical eligible IDs.
 * @return array
 */
function arraysubs_get_refund_source_item_attribution(
    \WC_Order_Item $item,
    \WC_Order $order,
    array $line_data,
    array $refund_eligible_ids
): array {
    $quantity_value = $line_data['qty'] ?? 0;
    $refund_total_value = $line_data['refund_total'] ?? 0;
    $refund_tax_values = $line_data['refund_tax'] ?? [];

    if (
        !is_numeric($quantity_value)
        || !is_numeric($refund_total_value)
        || !is_array($refund_tax_values)
    ) {
        return arraysubs_invalid_refund_source_attribution();
    }

    $quantity = abs((float) $quantity_value);
    $refund_total = (float) $refund_total_value;

    if (!is_finite($quantity) || !is_finite($refund_total)) {
        return arraysubs_invalid_refund_source_attribution();
    }

    $refund_taxes = [];
    $requested_amount_units = arraysubs_currency_amount_to_minor_units($refund_total);

    foreach ($refund_tax_values as $rate_id => $tax_amount) {
        $rate_key = sanitize_key((string) $rate_id);

        if (
            '' === $rate_key
            || !is_numeric($tax_amount)
            || array_key_exists($rate_key, $refund_taxes)
        ) {
            return arraysubs_invalid_refund_source_attribution();
        }

        $tax_amount = (float) $tax_amount;

        if (!is_finite($tax_amount)) {
            return arraysubs_invalid_refund_source_attribution();
        }

        $refund_taxes[$rate_key] = $tax_amount;
        $requested_amount_units += arraysubs_currency_amount_to_minor_units($tax_amount);
    }

    $refund_components_zero = 0 === arraysubs_currency_amount_to_minor_units(
        $refund_total
    );

    foreach ($refund_taxes as $tax_amount) {
        if (0 !== arraysubs_currency_amount_to_minor_units((float) $tax_amount)) {
            $refund_components_zero = false;
            break;
        }
    }

    $has_material_line = $quantity > 0 || !$refund_components_zero;

    if (!$has_material_line) {
        return [
            'valid' => true,
            'has_material_line' => false,
            'proven_ordinary' => false,
            'quantity_subscription_ids' => [],
            'requested_amount_units' => 0,
            'amounts' => [],
        ];
    }

    $refund_eligible_ids = array_values(array_unique(array_filter(array_map(
        'absint',
        $refund_eligible_ids
    ))));
    $direct_subscription_id = absint($item->get_meta('_subscription_id', true));
    $has_structured_meta = $item->meta_exists(
        '_arraysubs_subscription_charge_allocations'
    );
    $allocations = function_exists('arraysubs_get_order_item_subscription_charge_allocations')
        ? arraysubs_get_order_item_subscription_charge_allocations($item, $order)
        : [];

    if ($has_structured_meta) {
        if (!function_exists('arraysubs_get_order_item_subscription_charge_envelope')) {
            return arraysubs_invalid_refund_source_attribution();
        }

        $envelope = arraysubs_get_order_item_subscription_charge_envelope($item, $order);

        if (!is_array($envelope)) {
            return arraysubs_invalid_refund_source_attribution();
        }
    }

    if (empty($allocations) && !$has_structured_meta && $direct_subscription_id > 0) {
        $source_tax_data = $item->get_taxes();
        $source_taxes = is_array($source_tax_data['total'] ?? null)
            ? $source_tax_data['total']
            : [];
        $all_zero = 0 === arraysubs_currency_amount_to_minor_units((float) $item->get_total())
            && $refund_components_zero;

        foreach (array_values($source_taxes) as $tax_amount) {
            if (
                !is_numeric($tax_amount)
                || !is_finite((float) $tax_amount)
                || 0 !== arraysubs_currency_amount_to_minor_units((float) $tax_amount)
            ) {
                $all_zero = false;
                break;
            }
        }

        if (
            !$all_zero
            || !in_array($direct_subscription_id, $refund_eligible_ids, true)
        ) {
            return arraysubs_invalid_refund_source_attribution();
        }

        return [
            'valid' => true,
            'has_material_line' => true,
            'proven_ordinary' => false,
            'quantity_subscription_ids' => (
                $quantity > 0 && $item->is_type('line_item')
            ) ? [$direct_subscription_id] : [],
            'requested_amount_units' => $requested_amount_units,
            'amounts' => [],
        ];
    }

    if (empty($allocations)) {
        if (!arraysubs_is_proven_ordinary_refund_source_item($item, $order)) {
            return arraysubs_invalid_refund_source_attribution();
        }

        $source_tax_data = $item->get_taxes();
        $source_taxes = is_array($source_tax_data['total'] ?? null)
            ? $source_tax_data['total']
            : [];

        if (
            null === arraysubs_allocate_refund_component_to_subscriptions(
                $refund_total,
                (float) $item->get_total(),
                []
            )
        ) {
            return arraysubs_invalid_refund_source_attribution();
        }

        foreach ($refund_taxes as $rate_key => $refund_tax) {
            if (
                null === arraysubs_allocate_refund_component_to_subscriptions(
                    $refund_tax,
                    (float) ($source_taxes[$rate_key] ?? 0),
                    []
                )
            ) {
                return arraysubs_invalid_refund_source_attribution();
            }
        }

        return [
            'valid' => true,
            'has_material_line' => true,
            'proven_ordinary' => true,
            'quantity_subscription_ids' => [],
            'requested_amount_units' => $requested_amount_units,
            'amounts' => [],
        ];
    }

    if (!empty(array_diff(array_map('absint', array_keys($allocations)), $refund_eligible_ids))) {
        return arraysubs_invalid_refund_source_attribution();
    }

    $source_tax_data = $item->get_taxes();
    $source_tax_values = is_array($source_tax_data['total'] ?? null)
        ? $source_tax_data['total']
        : [];
    $source_taxes = [];

    foreach ($source_tax_values as $rate_id => $tax_amount) {
        $rate_key = sanitize_key((string) $rate_id);

        if (
            '' === $rate_key
            || !is_numeric($tax_amount)
            || !is_finite((float) $tax_amount)
            || array_key_exists($rate_key, $source_taxes)
        ) {
            return arraysubs_invalid_refund_source_attribution();
        }

        $source_taxes[$rate_key] = (float) $tax_amount;
    }

    $net_allocations = [];
    $tax_allocations = [];
    $quantity_subscription_ids = [];

    foreach ($allocations as $subscription_id => $allocation) {
        $subscription_id = absint($subscription_id);
        $net_allocations[$subscription_id] = (float) ($allocation['total'] ?? 0);

        foreach ((array) ($allocation['taxes'] ?? []) as $rate_id => $tax_amount) {
            $rate_key = sanitize_key((string) $rate_id);

            if ('' !== $rate_key) {
                $tax_allocations[$rate_key][$subscription_id] = (float) $tax_amount;
            }
        }

        $allocated_gross = $net_allocations[$subscription_id]
            + array_sum(array_map('floatval', (array) ($allocation['taxes'] ?? [])));

        if (
            $quantity > 0
            && $item->is_type('line_item')
            && 0 === arraysubs_currency_amount_to_minor_units($allocated_gross)
        ) {
            $quantity_subscription_ids[] = $subscription_id;
        }
    }

    $amounts = arraysubs_allocate_refund_component_to_subscriptions(
        $refund_total,
        (float) $item->get_total(),
        $net_allocations
    );

    if ($amounts === null) {
        return arraysubs_invalid_refund_source_attribution();
    }

    foreach ($refund_taxes as $rate_key => $refund_tax) {
        $tax_amounts = arraysubs_allocate_refund_component_to_subscriptions(
            $refund_tax,
            (float) ($source_taxes[$rate_key] ?? 0),
            (array) ($tax_allocations[$rate_key] ?? [])
        );

        if ($tax_amounts === null) {
            return arraysubs_invalid_refund_source_attribution();
        }

        foreach ($tax_amounts as $subscription_id => $tax_amount) {
            $amounts[$subscription_id] = ($amounts[$subscription_id] ?? 0.0)
                + $tax_amount;
        }
    }

    return [
        'valid' => true,
        'has_material_line' => true,
        'proven_ordinary' => false,
        'quantity_subscription_ids' => array_values(array_unique($quantity_subscription_ids)),
        'requested_amount_units' => $requested_amount_units,
        'amounts' => $amounts,
    ];
}

/**
 * Reconstruct exact ownership and signed value from persisted refund items.
 *
 * @param \WC_Order_Refund $refund Persisted refund.
 * @param \WC_Order        $order  Source order.
 * @return array
 */
function arraysubs_get_saved_refund_line_attribution(
    \WC_Order_Refund $refund,
    \WC_Order $order
): array {
    $linked_ids = arraysubs_get_subscription_ids_for_order($order);
    $eligible_ids = array_values(array_filter(
        $linked_ids,
        static function ($subscription_id) use ($order) {
            return (bool) apply_filters(
                'arraysubs_subscription_owns_order_charge',
                true,
                $order,
                absint($subscription_id)
            );
        }
    ));
    $amounts = [];
    $quantity_subscription_ids = [];
    $has_material_line = false;
    $all_material_lines_proven_ordinary = true;
    $requested_amount_units = 0;

    foreach ($refund->get_items(['line_item', 'fee', 'shipping']) as $refund_item) {
        $source_item = $order->get_item(
            absint($refund_item->get_meta('_refunded_item_id', true))
        );

        if (!$source_item instanceof \WC_Order_Item) {
            return arraysubs_invalid_saved_refund_line_attribution();
        }

        $refund_tax_data = $refund_item->get_taxes();
        $refund_tax_values = is_array($refund_tax_data['total'] ?? null)
            ? $refund_tax_data['total']
            : [];
        $context = arraysubs_get_refund_source_item_attribution(
            $source_item,
            $order,
            [
                'qty' => abs((float) $refund_item->get_quantity()),
                'refund_total' => -(float) $refund_item->get_total(),
                'refund_tax' => array_map(
                    static function ($tax_amount) {
                        return -(float) $tax_amount;
                    },
                    $refund_tax_values
                ),
            ],
            $eligible_ids
        );

        if (!$context['valid']) {
            return arraysubs_invalid_saved_refund_line_attribution();
        }

        if (!$context['has_material_line']) {
            continue;
        }

        $has_material_line = true;
        $all_material_lines_proven_ordinary = $all_material_lines_proven_ordinary
            && $context['proven_ordinary'];
        $requested_amount_units += $context['requested_amount_units'];
        $quantity_subscription_ids = array_merge(
            $quantity_subscription_ids,
            $context['quantity_subscription_ids']
        );

        foreach ($context['amounts'] as $subscription_id => $amount) {
            $amounts[$subscription_id] = ($amounts[$subscription_id] ?? 0.0)
                + (float) $amount;
        }
    }

    $currency_factor = 10 ** max(0, wc_get_price_decimals());

    foreach ($amounts as $subscription_id => $amount) {
        $amount_units = arraysubs_currency_amount_to_minor_units((float) $amount);

        if ($amount_units <= 0) {
            unset($amounts[$subscription_id]);
            continue;
        }

        $amounts[$subscription_id] = $amount_units / $currency_factor;
    }

    $quantity_subscription_ids = array_values(array_unique(array_filter(array_map(
        'absint',
        $quantity_subscription_ids
    ))));
    $subscription_ids = array_values(array_unique(array_merge(
        array_map('absint', array_keys($amounts)),
        $quantity_subscription_ids
    )));
    $valid = $has_material_line
        && $requested_amount_units === arraysubs_currency_amount_to_minor_units(
            abs((float) $refund->get_total())
        );

    return [
        'valid' => $valid,
        'has_material_line' => $has_material_line,
        'proven_ordinary_only' => $valid
            && $all_material_lines_proven_ordinary
            && empty($subscription_ids),
        'subscription_ids' => $subscription_ids,
        'quantity_subscription_ids' => $quantity_subscription_ids,
        'requested_amount_units' => $requested_amount_units,
        'amounts' => $amounts,
    ];
}

/**
 * Build a common invalid saved-refund attribution result.
 *
 * @return array
 */
function arraysubs_invalid_saved_refund_line_attribution(): array
{
    return [
        'valid' => false,
        'has_material_line' => true,
        'proven_ordinary_only' => false,
        'subscription_ids' => [],
        'quantity_subscription_ids' => [],
        'requested_amount_units' => 0,
        'amounts' => [],
    ];
}

/**
 * Compare positive allocation maps in store minor units.
 *
 * @param array<int,float> $left  First map.
 * @param array<int,float> $right Second map.
 * @return bool
 */
function arraysubs_refund_allocation_maps_match(array $left, array $right): bool
{
    if (count($left) !== count($right)) {
        return false;
    }

    foreach ($left as $subscription_id => $amount) {
        if (
            !array_key_exists($subscription_id, $right)
            || arraysubs_currency_amount_to_minor_units((float) $amount)
                !== arraysubs_currency_amount_to_minor_units(
                    (float) $right[$subscription_id]
                )
        ) {
            return false;
        }
    }

    return true;
}

/**
 * Validate one persisted refund's committed subscription allocation.
 *
 * @param \WC_Order_Refund $refund Persisted refund.
 * @param \WC_Order        $order  Source order.
 * @return array{allocations:array<int,float>,unrelated:bool}|null
 */
function arraysubs_get_validated_persisted_refund_state(
    \WC_Order_Refund $refund,
    \WC_Order $order
): ?array {
    if ($refund->get_parent_id() !== $order->get_id()) {
        return null;
    }

    $has_invalid_context = 'yes' === $refund->get_meta(
        '_arraysubs_refund_context_invalid',
        true
    );
    $has_ambiguous_context = 'yes' === $refund->get_meta(
        '_arraysubs_refund_context_ambiguous',
        true
    );
    $has_unrelated_context = 'yes' === $refund->get_meta(
        '_arraysubs_refund_context_unrelated',
        true
    );

    if ($has_invalid_context || $has_ambiguous_context) {
        return null;
    }

    $line_context = arraysubs_get_saved_refund_line_attribution($refund, $order);

    if ($has_unrelated_context) {
        if (
            $refund->meta_exists('_arraysubs_refund_allocations')
            || !$line_context['valid']
            || !$line_context['proven_ordinary_only']
        ) {
            return null;
        }

        return [
            'allocations' => [],
            'unrelated' => true,
        ];
    }

    if (!$refund->meta_exists('_arraysubs_refund_allocations')) {
        $has_refund_context = $refund->meta_exists('_subscription_id')
            || $refund->meta_exists('_subscription_ids');

        if ($has_refund_context || !$line_context['valid']) {
            return null;
        }

        if ($line_context['proven_ordinary_only']) {
            return [
                'allocations' => [],
                'unrelated' => true,
            ];
        }

        $charge_amounts = arraysubs_get_subscription_order_charge_amounts($order);
        $linked_ids = arraysubs_get_subscription_ids_for_order($order);
        $reconstructed_allocations = $line_context['amounts'];

        if (empty($reconstructed_allocations)) {
            return null;
        }

        foreach ($reconstructed_allocations as $subscription_id => $amount) {
            $subscription_id = absint($subscription_id);

            if (
                $subscription_id <= 0
                || !in_array($subscription_id, $linked_ids, true)
                || !array_key_exists($subscription_id, $charge_amounts)
                || !is_numeric($amount)
                || !is_finite((float) $amount)
                || (float) $amount <= 0
                || arraysubs_currency_amount_to_minor_units((float) $amount)
                    > arraysubs_currency_amount_to_minor_units(
                        (float) $charge_amounts[$subscription_id]
                    )
            ) {
                return null;
            }
        }

        return [
            'allocations' => $reconstructed_allocations,
            'unrelated' => false,
        ];
    }

    $stored_allocations = $refund->get_meta('_arraysubs_refund_allocations', true);

    if (!is_array($stored_allocations)) {
        return null;
    }

    $context_ids = [];
    $single_id = absint($refund->get_meta('_subscription_id', true));

    if ($single_id > 0) {
        $context_ids[] = $single_id;
    }

    $multiple_ids = $refund->get_meta('_subscription_ids', true);

    if (is_array($multiple_ids)) {
        $context_ids = array_merge($context_ids, array_map('absint', $multiple_ids));
    }

    $context_ids = array_values(array_unique(array_filter($context_ids)));
    $linked_ids = arraysubs_get_subscription_ids_for_order($order);

    if (
        empty($context_ids)
        || !empty(array_diff($context_ids, $linked_ids))
    ) {
        return null;
    }

    $charge_amounts = arraysubs_get_subscription_order_charge_amounts($order);
    $allocations = [];

    foreach ($stored_allocations as $subscription_id => $allocated_amount) {
        $subscription_id = absint($subscription_id);

        if (
            $subscription_id <= 0
            || array_key_exists($subscription_id, $allocations)
            || !in_array($subscription_id, $context_ids, true)
            || !array_key_exists($subscription_id, $charge_amounts)
            || !is_numeric($allocated_amount)
        ) {
            return null;
        }

        $allocated_amount = (float) $allocated_amount;

        if (
            !is_finite($allocated_amount)
            || $allocated_amount <= 0
            || arraysubs_currency_amount_to_minor_units($allocated_amount)
                > arraysubs_currency_amount_to_minor_units(
                    (float) $charge_amounts[$subscription_id]
                )
        ) {
            return null;
        }

        $allocations[$subscription_id] = $allocated_amount;
    }

    $has_line_items = $refund->get_meta('_arraysubs_refund_has_line_items', true);

    if ('yes' === $has_line_items) {
        $line_ids = $line_context['subscription_ids'];
        $sorted_context_ids = $context_ids;
        sort($line_ids, SORT_NUMERIC);
        sort($sorted_context_ids, SORT_NUMERIC);

        if (
            !$line_context['valid']
            || $line_ids !== $sorted_context_ids
            || !arraysubs_refund_allocation_maps_match(
                $allocations,
                $line_context['amounts']
            )
        ) {
            return null;
        }
    } elseif (
        'no' !== $has_line_items
        || $line_context['has_material_line']
        || (
            arraysubs_currency_amount_to_minor_units(abs((float) $refund->get_total())) > 0
            && empty($allocations)
        )
        || arraysubs_currency_amount_to_minor_units(array_sum($allocations))
            > arraysubs_currency_amount_to_minor_units(abs((float) $refund->get_total()))
    ) {
        return null;
    }

    return [
        'allocations' => $allocations,
        'unrelated' => false,
    ];
}

/**
 * Resolve pending committed allocations for all charge owners on an order.
 *
 * Any unresolved positive refund fails closed for every owner, because its
 * cash cannot safely be reassigned to a different subscription.
 *
 * @param \WC_Order $order             Source order.
 * @param int       $exclude_refund_id Current refund ID during replay.
 * @return array{valid:bool,allocations:array<int,float>}
 */
function arraysubs_get_order_refund_reservation_state(
    \WC_Order $order,
    int $exclude_refund_id = 0
): array {
    $exclude_refund_id = absint($exclude_refund_id);
    $charge_amounts = arraysubs_get_subscription_order_charge_amounts($order);
    $reservations = array_fill_keys(array_keys($charge_amounts), 0.0);
    $ledger_amounts = [];

    foreach (array_keys($charge_amounts) as $subscription_id) {
        $history = get_post_meta($subscription_id, '_refund_history', true);
        $history = is_array($history) ? $history : [];

        foreach ($history as $entry) {
            if (
                !is_array($entry)
                || absint($entry['order_id'] ?? 0) !== $order->get_id()
            ) {
                continue;
            }

            $refund_id = absint($entry['refund_id'] ?? 0);
            $amount = $entry['amount'] ?? null;

            if (
                $refund_id <= 0
                || !is_numeric($amount)
                || !is_finite((float) $amount)
            ) {
                continue;
            }

            $amount = abs((float) $amount);

            if (isset($ledger_amounts[$subscription_id][$refund_id])) {
                if (
                    arraysubs_currency_amount_to_minor_units(
                        $ledger_amounts[$subscription_id][$refund_id]
                    ) !== arraysubs_currency_amount_to_minor_units($amount)
                ) {
                    return ['valid' => false, 'allocations' => []];
                }

                continue;
            }

            $ledger_amounts[$subscription_id][$refund_id] = $amount;
        }
    }

    foreach ($order->get_refunds() as $refund) {
        if (!$refund instanceof \WC_Order_Refund) {
            return ['valid' => false, 'allocations' => []];
        }

        $refund_id = $refund->get_id();

        if ($refund_id === $exclude_refund_id) {
            continue;
        }

        $raw_refund_amount = $refund->get_total();

        if (!is_numeric($raw_refund_amount)) {
            return ['valid' => false, 'allocations' => []];
        }

        $refund_amount = abs((float) $raw_refund_amount);

        if (
            !is_finite($refund_amount)
            || arraysubs_currency_amount_to_minor_units($refund_amount) <= 0
        ) {
            continue;
        }

        $state = arraysubs_get_validated_persisted_refund_state($refund, $order);

        if ($state === null) {
            return ['valid' => false, 'allocations' => []];
        }

        if ($state['unrelated']) {
            continue;
        }

        foreach ($state['allocations'] as $subscription_id => $amount) {
            if (!array_key_exists($subscription_id, $reservations)) {
                return ['valid' => false, 'allocations' => []];
            }

            $ledger_amount = $ledger_amounts[$subscription_id][$refund_id] ?? null;

            if ($ledger_amount !== null) {
                if (
                    arraysubs_currency_amount_to_minor_units($ledger_amount)
                    !== arraysubs_currency_amount_to_minor_units($amount)
                ) {
                    return ['valid' => false, 'allocations' => []];
                }

                continue;
            }

            $reservations[$subscription_id] += $amount;
        }
    }

    return [
        'valid' => true,
        'allocations' => array_filter(
            $reservations,
            static function ($amount) {
                return $amount > 0;
            }
        ),
    ];
}

/**
 * Authenticate paid-cycle value reserved by plan-switch contracts.
 *
 * Each source-order record is only an index. The referenced switch order's
 * HMAC contract is authoritative and must bind the same source order,
 * subscription, currency, fingerprint and full old-plan credit amount. Any
 * malformed or missing record fails closed for the whole source order.
 *
 * @param int|\WC_Order $order Source subscription order.
 * @return array{valid:bool,allocations:array<int,float>,total:float}
 */
function arraysubs_get_order_plan_switch_credit_reservation_state($order): array
{
    if (is_numeric($order)) {
        $order = wc_get_order(absint($order));
    }

    $invalid = ['valid' => false, 'allocations' => [], 'total' => 0.0];
    $empty = ['valid' => true, 'allocations' => [], 'total' => 0.0];

    if (!$order instanceof \WC_Order || $order instanceof \WC_Order_Refund) {
        return $invalid;
    }

    $meta_key = '_arraysubs_plan_switch_credit_reservations';
    if (!$order->meta_exists($meta_key)) {
        return $empty;
    }

    $records = $order->get_meta($meta_key, true);
    if (!is_array($records)) {
        return $invalid;
    }

    if ([] === $records) {
        return $empty;
    }

    if (
        !class_exists(\ArraySubs\Features\PlanSwitching\Services\PlanManager::class)
        || !method_exists(
            \ArraySubs\Features\PlanSwitching\Services\PlanManager::class,
            'getAuthenticatedProrationOrderProof'
        )
    ) {
        return $invalid;
    }

    $allocations = [];
    $seen_switch_orders = [];
    $source_order_id = $order->get_id();
    $source_currency = strtoupper(sanitize_text_field((string) $order->get_currency()));

    foreach ($records as $record_key => $record) {
        if (!is_array($record)) {
            return $invalid;
        }

        $required = [
            'version',
            'source_order_id',
            'switch_order_id',
            'subscription_id',
            'amount',
            'contract_key',
        ];
        $switch_order_id = absint($record['switch_order_id'] ?? 0);
        $subscription_id = absint($record['subscription_id'] ?? 0);
        $amount = $record['amount'] ?? null;
        $contract_key = strtolower((string) ($record['contract_key'] ?? ''));

        if (
            array_diff($required, array_keys($record))
            || 1 !== absint($record['version'] ?? 0)
            || absint($record['source_order_id'] ?? 0) !== $source_order_id
            || absint($record_key) !== $switch_order_id
            || $switch_order_id <= 0
            || $switch_order_id === $source_order_id
            || isset($seen_switch_orders[$switch_order_id])
            || $subscription_id <= 0
            || !is_numeric($amount)
            || !is_finite((float) $amount)
            || (float) $amount <= 0
            || 1 !== preg_match('/^[a-f0-9]{64}$/D', $contract_key)
        ) {
            return $invalid;
        }

        $switch_order = wc_get_order($switch_order_id);
        if (
            !$switch_order instanceof \WC_Order
            || $switch_order instanceof \WC_Order_Refund
            || $switch_order->has_status('trash')
        ) {
            return $invalid;
        }

        $proof = \ArraySubs\Features\PlanSwitching\Services\PlanManager::getAuthenticatedProrationOrderProof(
            $switch_order,
            true
        );
        if (is_wp_error($proof)) {
            return $invalid;
        }

        $contract = is_array($proof['contract'] ?? null) ? $proof['contract'] : [];
        $fingerprint = strtolower((string) ($proof['fingerprint'] ?? ''));
        $credit_source = is_array($contract['credit_source'] ?? null)
            ? $contract['credit_source']
            : [];
        $contract_amount = $contract['proration']['credit_amount'] ?? null;
        $decimals = max(0, min(8, absint($contract['price_decimals'] ?? 0)));

        if (
            !hash_equals($contract_key, $fingerprint)
            || absint($contract['order_id'] ?? 0) !== $switch_order_id
            || absint($contract['subscription_id'] ?? 0) !== $subscription_id
            || absint($credit_source['order_id'] ?? 0) !== $source_order_id
            || !is_numeric($contract_amount)
            || !is_numeric($credit_source['credit_amount'] ?? null)
            || arraysubs_currency_amount_to_minor_units((float) $amount)
                !== arraysubs_currency_amount_to_minor_units((float) $contract_amount)
            || arraysubs_currency_amount_to_minor_units((float) $amount)
                !== arraysubs_currency_amount_to_minor_units((float) $credit_source['credit_amount'])
            || number_format((float) $amount, $decimals, '.', '')
                !== number_format((float) $contract_amount, $decimals, '.', '')
            || !hash_equals(
                $source_currency,
                strtoupper(sanitize_text_field((string) ($contract['currency'] ?? '')))
            )
            || !function_exists('arraysubs_subscription_matches_order_customer')
            || !arraysubs_subscription_matches_order_customer($order, $subscription_id)
        ) {
            return $invalid;
        }

        $seen_switch_orders[$switch_order_id] = true;
        $allocations[$subscription_id] = ($allocations[$subscription_id] ?? 0.0)
            + (float) $amount;
    }

    ksort($allocations, SORT_NUMERIC);

    return [
        'valid' => true,
        'allocations' => $allocations,
        'total' => array_sum($allocations),
    ];
}

/**
 * Get one subscription's remaining attributable charge on an order.
 *
 * @param int|\WC_Order $order             Order ID or object.
 * @param int           $subscription_id   Subscription ID.
 * @param int           $exclude_refund_id Refund ID to omit from history.
 * @return float Remaining attributable amount.
 */
function arraysubs_get_subscription_order_refundable_amount(
    $order,
    int $subscription_id,
    int $exclude_refund_id = 0
): float
{
    if (is_numeric($order)) {
        $order = wc_get_order($order);
    }

    if (!$order instanceof \WC_Order) {
        return 0.0;
    }

    $subscription_id = absint($subscription_id);
    $charge_amounts = arraysubs_get_subscription_order_charge_amounts($order);
    $charge_amount = (float) ($charge_amounts[$subscription_id] ?? 0);

    if ($charge_amount <= 0) {
        return 0.0;
    }

    $refunded_amount = arraysubs_get_subscription_order_refunded_amount(
        $subscription_id,
        $order->get_id(),
        $exclude_refund_id
    );
    $reservation_state = arraysubs_get_order_refund_reservation_state(
        $order,
        $exclude_refund_id
    );

    if (!$reservation_state['valid']) {
        return 0.0;
    }

    $switch_reservation_state = arraysubs_get_order_plan_switch_credit_reservation_state($order);
    if (!$switch_reservation_state['valid']) {
        return 0.0;
    }

    $pending_amount = (float) (
        $reservation_state['allocations'][$subscription_id] ?? 0
    );
    $switch_reserved_amount = (float) (
        $switch_reservation_state['allocations'][$subscription_id] ?? 0
    );

    return max(
        0.0,
        $charge_amount - $refunded_amount - $pending_amount - $switch_reserved_amount
    );
}

/**
 * Check if order is the most recent renewal for a subscription
 *
 * @param int $order_id        Order ID
 * @param int $subscription_id Subscription ID
 * @return bool
 */
function arraysubs_is_most_recent_renewal_order(int $order_id, int $subscription_id): bool
{
    $order_id = absint($order_id);
    $subscription_id = absint($subscription_id);

    if ($order_id <= 0 || !(arraysubs_get_subscription($subscription_id) instanceof \WP_Post)) {
        return false;
    }

    $latest_order = arraysubs_get_latest_settled_subscription_order($subscription_id);

    return $latest_order instanceof \WC_Order
        && $order_id === $latest_order->get_id()
        && 'yes' === $latest_order->get_meta('_is_renewal_order', true);
}

/**
 * Get subscription completed payment count
 *
 * @param int $subscription_id Subscription ID
 * @return int Number of completed payments
 */
function arraysubs_get_subscription_completed_payments(int $subscription_id): int
{
    $completed_payments = get_post_meta($subscription_id, '_completed_payments', true);
    return absint($completed_payments);
}

/**
 * Check if automatic gateway refund is enabled
 *
 * @return bool
 */
function arraysubs_is_auto_gateway_refund_enabled(): bool
{
    return (bool) arraysubs_get_setting('refunds.auto_gateway_refund', true);
}

/**
 * Get refund cancellation behavior setting
 *
 * @return string 'immediate', 'end_of_period', or 'none'
 */
function arraysubs_get_refund_cancellation_behavior(): string
{
    return arraysubs_get_setting('refunds.cancellation_behavior', 'immediate');
}

/**
 * Get minimum refund amount setting
 *
 * @return float Minimum amount
 */
function arraysubs_get_minimum_refund_amount(): float
{
    return floatval(arraysubs_get_setting('refunds.minimum_amount', 0));
}

/**
 * Check if refund amount meets minimum threshold
 *
 * @param float $amount Refund amount to check
 * @return bool
 */
function arraysubs_meets_minimum_refund_amount(float $amount): bool
{
    $minimum = arraysubs_get_minimum_refund_amount();
    return $amount >= $minimum;
}

/**
 * Get all refunds for an order
 *
 * @param int $order_id Order ID
 * @return array Array of WC_Order_Refund objects
 */
function arraysubs_get_order_refunds(int $order_id): array
{
    $order = wc_get_order($order_id);
    if (!$order) {
        return [];
    }

    return $order->get_refunds();
}

/**
 * Format refund amount with currency
 *
 * @param float       $amount        Refund amount
 * @param string|null $currency      Currency code (defaults to store currency)
 * @return string Formatted price
 */
function arraysubs_format_refund_amount(float $amount, ?string $currency = null): string
{
    $args = [];
    if ($currency) {
        $args['currency'] = $currency;
    }

    return wc_price($amount, $args);
}
