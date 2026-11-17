<?php

/**
 * Refund Attribution Trait
 *
 * Split from Hooks.php — verbatim method moves only, no logic changes.
 *
 * @package ArraySubs\Features\Refunds\Services\Traits
 */

namespace ArraySubs\Features\Refunds\Services\Traits;

defined('ABSPATH') || exit;


trait RefundAttributionTrait
{
    /**
     * Resolve subscription scope from native WooCommerce refund line items.
     *
     * @param \WC_Order $order      Source order.
     * @param array     $line_items Refund line-item arguments keyed by source item ID.
     * @return array{
     *     valid: bool,
     *     has_material_line: bool,
     *     subscription_ids: int[],
     *     quantity_subscription_ids: int[],
     *     requested_amount_units: int,
     *     amounts: array<int, float>
     * }
     */
    private function getSubscriptionIdsForRefundLineItems(\WC_Order $order, array $line_items): array
    {
        $refund_eligible_ids = $this->getRefundEligibleIdsForOrder($order);
        $quantity_subscription_ids = [];
        $amounts = [];
        $has_material_line = false;
        $requested_amount_units = 0;

        foreach ($line_items as $item_id => $line_data) {
            if (!is_array($line_data)) {
                continue;
            }

            $line_is_material = $this->isRefundLineDataMaterial($line_data);

            if ($line_is_material === null) {
                return [
                    'valid' => false,
                    'has_material_line' => true,
                    'subscription_ids' => [],
                    'quantity_subscription_ids' => [],
                    'requested_amount_units' => 0,
                    'amounts' => [],
                ];
            }

            if (!$line_is_material) {
                continue;
            }

            $item = $order->get_item(absint($item_id));
            if (!$item instanceof \WC_Order_Item) {
                return [
                    'valid' => false,
                    'has_material_line' => true,
                    'subscription_ids' => [],
                    'quantity_subscription_ids' => [],
                    'requested_amount_units' => 0,
                    'amounts' => [],
                ];
            }

            $context = $this->getRefundAttributionForSourceItem(
                $item,
                $order,
                $line_data,
                $refund_eligible_ids
            );

            if (!$context['valid']) {
                return [
                    'valid' => false,
                    'has_material_line' => true,
                    'subscription_ids' => [],
                    'quantity_subscription_ids' => [],
                    'requested_amount_units' => 0,
                    'amounts' => [],
                ];
            }

            if (!$context['has_material_line']) {
                continue;
            }

            $has_material_line = true;
            $requested_amount_units += $context['requested_amount_units'];
            $quantity_subscription_ids = array_merge(
                $quantity_subscription_ids,
                $context['quantity_subscription_ids']
            );

            foreach ($context['amounts'] as $subscription_id => $line_amount) {
                $amounts[$subscription_id] = ($amounts[$subscription_id] ?? 0.0)
                    + $line_amount;
            }
        }

        $currency_factor = 10 ** max(0, wc_get_price_decimals());

        foreach ($amounts as $subscription_id => $amount) {
            $amount_units = $this->toSignedCurrencyUnits((float) $amount);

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

        return [
            'valid' => true,
            'has_material_line' => $has_material_line,
            'subscription_ids' => $subscription_ids,
            'quantity_subscription_ids' => $quantity_subscription_ids,
            'requested_amount_units' => $requested_amount_units,
            'amounts' => $amounts,
        ];
    }

    /**
     * Attribute one refund line through the source item's canonical charge map.
     *
     * Net and tax components are apportioned separately in integer minor units.
     * An unowned mixed-cart remainder participates in each denominator and is
     * deliberately omitted from the returned subscription amounts.
     *
     * @param \WC_Order_Item $item                Source order item.
     * @param \WC_Order      $order               Source order.
     * @param array          $line_data           WooCommerce refund line data.
     * @param int[]          $refund_eligible_ids Allowed subscription IDs.
     * @return array{
     *     valid: bool,
     *     has_material_line: bool,
     *     quantity_subscription_ids: int[],
     *     requested_amount_units: int,
     *     amounts: array<int,float>
     * }
     */
    private function getRefundAttributionForSourceItem(
        \WC_Order_Item $item,
        \WC_Order $order,
        array $line_data,
        array $refund_eligible_ids
    ): array
    {
        if (function_exists('arraysubs_get_refund_source_item_attribution')) {
            return arraysubs_get_refund_source_item_attribution(
                $item,
                $order,
                $line_data,
                $refund_eligible_ids
            );
        }

        $has_material_line = $this->isRefundLineDataMaterial($line_data);

        if ($has_material_line === null) {
            return $this->invalidRefundLineAttribution();
        }

        if (!$has_material_line) {
            return [
                'valid' => true,
                'has_material_line' => false,
                'quantity_subscription_ids' => [],
                'requested_amount_units' => 0,
                'amounts' => [],
            ];
        }

        $quantity_value = $line_data['qty'] ?? 0;
        $refund_total_value = $line_data['refund_total'] ?? 0;
        $refund_tax_values = $line_data['refund_tax'] ?? [];

        if (
            !is_numeric($quantity_value)
            || !is_numeric($refund_total_value)
            || !is_array($refund_tax_values)
        ) {
            return $this->invalidRefundLineAttribution();
        }

        $quantity = abs((float) $quantity_value);
        $refund_total = (float) $refund_total_value;

        if (!is_finite($quantity) || !is_finite($refund_total)) {
            return $this->invalidRefundLineAttribution();
        }

        $refund_taxes = [];
        $requested_amount_units = $this->toSignedCurrencyUnits($refund_total);

        foreach ($refund_tax_values as $rate_id => $tax_amount) {
            $rate_key = sanitize_key((string) $rate_id);

            if (
                '' === $rate_key
                || !is_numeric($tax_amount)
                || array_key_exists($rate_key, $refund_taxes)
            ) {
                return $this->invalidRefundLineAttribution();
            }

            $tax_amount = (float) $tax_amount;

            if (!is_finite($tax_amount)) {
                return $this->invalidRefundLineAttribution();
            }

            $refund_taxes[$rate_key] = $tax_amount;
            $requested_amount_units += $this->toSignedCurrencyUnits($tax_amount);
        }

        $direct_subscription_id = absint($item->get_meta('_subscription_id', true));
        $has_structured_owner_meta = $item->meta_exists(
            '_arraysubs_subscription_charge_allocations'
        );
        $has_owner_meta = $item->meta_exists('_subscription_id')
            || $has_structured_owner_meta;
        $allocation_envelope = (
            $has_structured_owner_meta
            && function_exists('arraysubs_get_order_item_subscription_charge_envelope')
        )
            ? arraysubs_get_order_item_subscription_charge_envelope($item, $order)
            : null;
        $allocations = function_exists('arraysubs_get_order_item_subscription_charge_allocations')
            ? arraysubs_get_order_item_subscription_charge_allocations($item, $order)
            : [];

        if ($has_structured_owner_meta && $allocation_envelope === null) {
            return $this->invalidRefundLineAttribution();
        }

        if (
            $has_structured_owner_meta
            && is_array($allocation_envelope)
            && empty($allocation_envelope['allocations'])
        ) {
            // A complete empty envelope proves this is ordinary-only value,
            // not a malformed subscription ownership record.
            return [
                'valid' => true,
                'has_material_line' => true,
                'quantity_subscription_ids' => [],
                'requested_amount_units' => $requested_amount_units,
                'amounts' => [],
            ];
        }

        // The charge-allocation getter intentionally omits zero-money owners.
        // Preserve selected zero-value product quantity lifecycle only through
        // the canonical direct owner key, after proving both the source and
        // refund components are actually zero and the owner is order-eligible.
        if (
            empty($allocations)
            && !$has_structured_owner_meta
            && $direct_subscription_id > 0
            && $this->isZeroValueRefundLine(
                $item,
                $refund_total,
                $refund_taxes
            )
        ) {
            if (!in_array($direct_subscription_id, $refund_eligible_ids, true)) {
                return $this->invalidRefundLineAttribution();
            }

            return [
                'valid' => true,
                'has_material_line' => true,
                'quantity_subscription_ids' => (
                    $quantity > 0
                    && $item->is_type('line_item')
                ) ? [$direct_subscription_id] : [],
                'requested_amount_units' => $requested_amount_units,
                'amounts' => [],
            ];
        }

        if (empty($allocations) && !$has_owner_meta) {
            // Ordinary mixed-cart value is valid but deliberately unowned.
            return [
                'valid' => true,
                'has_material_line' => true,
                'quantity_subscription_ids' => [],
                'requested_amount_units' => $requested_amount_units,
                'amounts' => [],
            ];
        }

        if (empty($allocations)) {
            return $this->invalidRefundLineAttribution();
        }

        $eligible_allocations = array_intersect_key(
            $allocations,
            array_flip($refund_eligible_ids)
        );
        $source_tax_data = $item->get_taxes();
        $source_tax_values = is_array($source_tax_data['total'] ?? null)
            ? $source_tax_data['total']
            : [];
        $source_taxes = [];

        foreach ($source_tax_values as $rate_id => $tax_amount) {
            $rate_key = sanitize_key((string) $rate_id);

            if ('' !== $rate_key && is_numeric($tax_amount) && is_finite((float) $tax_amount)) {
                $source_taxes[$rate_key] = ($source_taxes[$rate_key] ?? 0.0)
                    + (float) $tax_amount;
            }
        }

        $net_allocations = [];
        $tax_allocations = [];
        $quantity_subscription_ids = [];

        foreach ($eligible_allocations as $subscription_id => $allocation) {
            $subscription_id = absint($subscription_id);
            $net_allocations[$subscription_id] = (float) ($allocation['total'] ?? 0);

            foreach ((array) ($allocation['taxes'] ?? []) as $rate_id => $tax_amount) {
                $rate_key = sanitize_key((string) $rate_id);

                if ('' !== $rate_key) {
                    $tax_allocations[$rate_key][$subscription_id] = (float) $tax_amount;
                }
            }

            $allocated_gross = $net_allocations[$subscription_id]
                + array_sum(array_map(
                    'floatval',
                    (array) ($allocation['taxes'] ?? [])
                ));

            if (
                $quantity > 0
                && $item->is_type('line_item')
                && 0 === $this->toSignedCurrencyUnits($allocated_gross)
            ) {
                $quantity_subscription_ids[] = $subscription_id;
            }
        }

        $amounts = $this->allocateRefundComponentToSubscriptions(
            $refund_total,
            (float) $item->get_total(),
            $net_allocations
        );

        if ($amounts === null) {
            return $this->invalidRefundLineAttribution();
        }

        foreach ($refund_taxes as $rate_key => $refund_tax) {
            $tax_amounts = $this->allocateRefundComponentToSubscriptions(
                $refund_tax,
                (float) ($source_taxes[$rate_key] ?? 0),
                (array) ($tax_allocations[$rate_key] ?? [])
            );

            if ($tax_amounts === null) {
                return $this->invalidRefundLineAttribution();
            }

            foreach ($tax_amounts as $subscription_id => $tax_amount) {
                $amounts[$subscription_id] = ($amounts[$subscription_id] ?? 0.0)
                    + $tax_amount;
            }
        }

        return [
            'valid' => true,
            'has_material_line' => true,
            'quantity_subscription_ids' => array_values(array_unique($quantity_subscription_ids)),
            'requested_amount_units' => $requested_amount_units,
            'amounts' => $amounts,
        ];
    }

    /**
     * Check that a source line and its requested refund contain no money.
     *
     * @param \WC_Order_Item $item         Source order item.
     * @param float          $refund_total Requested net refund.
     * @param array          $refund_taxes Requested tax refunds.
     * @return bool
     */
    private function isZeroValueRefundLine(
        \WC_Order_Item $item,
        float $refund_total,
        array $refund_taxes
    ): bool {
        if (
            0 !== $this->toSignedCurrencyUnits((float) $item->get_total())
            || 0 !== $this->toSignedCurrencyUnits($refund_total)
        ) {
            return false;
        }

        $source_tax_data = $item->get_taxes();
        $source_taxes = is_array($source_tax_data['total'] ?? null)
            ? $source_tax_data['total']
            : [];

        foreach (array_merge(array_values($source_taxes), array_values($refund_taxes)) as $tax_amount) {
            if (
                !is_numeric($tax_amount)
                || !is_finite((float) $tax_amount)
                || 0 !== $this->toSignedCurrencyUnits((float) $tax_amount)
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * Proportion one signed refund component across canonical owners.
     *
     * @param float             $refund_component      Signed refund component.
     * @param float             $source_component      Signed source component.
     * @param array<int, float> $subscription_amounts  Signed owned source amounts.
     * @return array<int,float>|null Allocations, or null for invalid input.
     */
    private function allocateRefundComponentToSubscriptions(
        float $refund_component,
        float $source_component,
        array $subscription_amounts
    ): ?array
    {
        $refund_units = $this->toSignedCurrencyUnits($refund_component);
        $source_units = $this->toSignedCurrencyUnits($source_component);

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
            $subscription_units = $this->toSignedCurrencyUnits((float) $subscription_amount);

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

        $precision = max(0, wc_get_price_decimals());
        $factor = 10 ** $precision;
        $allocated = arraysubs_allocate_currency_amount_by_weights(
            $refund_units / $factor,
            $weights
        );
        unset($allocated['unowned']);

        return array_map('floatval', $allocated);
    }

    /**
     * Build the common fail-closed refund-line result.
     *
     * @return array{
     *     valid: false,
     *     has_material_line: true,
     *     quantity_subscription_ids: array,
     *     requested_amount_units: int,
     *     amounts: array
     * }
     */
    private function invalidRefundLineAttribution(): array
    {
        return [
            'valid' => false,
            'has_material_line' => true,
            'quantity_subscription_ids' => [],
            'requested_amount_units' => 0,
            'amounts' => [],
        ];
    }

    /**
     * Validate whether raw WooCommerce refund line data changes money or qty.
     *
     * @param array $line_data Refund line data.
     * @return bool|null Material state, or null for malformed data.
     */
    private function isRefundLineDataMaterial(array $line_data): ?bool
    {
        $quantity = $line_data['qty'] ?? 0;
        $refund_total = $line_data['refund_total'] ?? 0;
        $refund_taxes = $line_data['refund_tax'] ?? [];

        if (
            !is_numeric($quantity)
            || !is_numeric($refund_total)
            || !is_array($refund_taxes)
            || !is_finite((float) $quantity)
            || !is_finite((float) $refund_total)
        ) {
            return null;
        }

        if (
            abs((float) $quantity) > 0
            || 0 !== $this->toSignedCurrencyUnits((float) $refund_total)
        ) {
            return true;
        }

        foreach ($refund_taxes as $rate_id => $tax_amount) {
            if (
                '' === sanitize_key((string) $rate_id)
                || !is_numeric($tax_amount)
                || !is_finite((float) $tax_amount)
            ) {
                return null;
            }

            if (0 !== $this->toSignedCurrencyUnits((float) $tax_amount)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Reconstruct exact attribution from persisted WooCommerce refund items.
     *
     * This is a fail-closed fallback for externally created refunds and also
     * validates stamped line allocations before they are trusted on replay.
     * Ordinary/unowned lines remain in the signed cash-total proof while only
     * subscription-owned amounts enter the returned ledger allocation.
     *
     * @param \WC_Order_Refund $refund Refund object.
     * @param \WC_Order        $order  Source order.
     * @return array{
     *     valid: bool,
     *     has_material_line: bool,
     *     subscription_ids: int[],
     *     quantity_subscription_ids: int[],
     *     requested_amount_units: int,
     *     amounts: array<int,float>
     * }
     */
    private function getSubscriptionIdsForSavedRefundItems(
        \WC_Order_Refund $refund,
        \WC_Order $order
    ): array {
        if (function_exists('arraysubs_get_saved_refund_line_attribution')) {
            return arraysubs_get_saved_refund_line_attribution($refund, $order);
        }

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
     * Resolve and validate the subscriptions a refund is allowed to affect.
     *
     * @param \WC_Order_Refund $refund Refund object.
     * @param \WC_Order        $order  Source order.
     * @return int[]
     */
    private function getSubscriptionIdsForRefund(
        \WC_Order_Refund $refund,
        \WC_Order $order
    ): array
    {
        if (
            'yes' === $refund->get_meta('_arraysubs_refund_context_invalid', true)
            || 'yes' === $refund->get_meta('_arraysubs_refund_context_ambiguous', true)
            || 'yes' === $refund->get_meta('_arraysubs_refund_context_unrelated', true)
        ) {
            return [];
        }

        $has_refund_context = $refund->meta_exists('_subscription_id')
            || $refund->meta_exists('_subscription_ids');
        $refund_ids = [];
        $single_id = absint($refund->get_meta('_subscription_id', true));

        if ($single_id > 0) {
            $refund_ids[] = $single_id;
        }

        $multiple_ids = $refund->get_meta('_subscription_ids', true);
        if (is_array($multiple_ids)) {
            $refund_ids = array_merge($refund_ids, array_map('absint', $multiple_ids));
        }

        $linked_ids = $this->getRefundEligibleIdsForOrder($order);
        $refund_ids = array_values(array_unique(array_filter($refund_ids)));

        if (!$has_refund_context) {
            $line_context = $this->getSubscriptionIdsForSavedRefundItems($refund, $order);

            if ($line_context['valid']) {
                return $line_context['subscription_ids'];
            }

            // Material refund items with missing or foreign source ownership
            // are invalid evidence, not an amount-only refund. Never fall back
            // from them to the order's sole charge owner.
            if ($line_context['has_material_line']) {
                return [];
            }

            $charge_owner_ids = $this->getChargeOwnerIdsForOrder($order);

            return 1 === count($charge_owner_ids) ? $charge_owner_ids : [];
        }

        if (empty($refund_ids) || !empty(array_diff($refund_ids, $linked_ids))) {
            return [];
        }

        return $refund_ids;
    }
}
