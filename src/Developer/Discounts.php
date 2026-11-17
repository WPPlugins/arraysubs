<?php

namespace ArraySubs\Developer;

use ArraySubs\Features\MembersAccess\Services\DiscountEngine;

defined('ABSPATH') || exit;

/** Member discount policy; reading never changes a cart, coupon, order or product. */
final class Discounts extends MemberContext
{
    public function rules(array $args = [])
    {
        DiscountEngine::clearCache();
        $this->refreshEvaluation();
        $qualifying = DiscountEngine::getQualifyingRules($this->user_id, $this->subscription_id);
        $items = [];
        foreach (DiscountEngine::getRules() as $rule) {
            $items[] = $this->describeRule($rule, 'purchase') + [
                'effective' => arraysubs_is_members_access_enabled() && $this->user_id > 0 && in_array($rule, $qualifying, true),
                'discount_type' => $rule['discount_type'] ?? 'percentage',
                'discount_value' => (float) ($rule['discount_value'] ?? 0),
                'apply_to' => $rule['apply_to'] ?? 'per_item',
                'scope' => $rule['target_scope'] ?? 'all',
                'product_ids' => array_map('absint', $rule['target_product_ids'] ?? []),
                'category_ids' => array_map('absint', $rule['target_category_ids'] ?? []),
                'tag_ids' => array_map('absint', $rule['target_tag_ids'] ?? []),
                'excluded_product_ids' => array_map('absint', $rule['exclusion_product_ids'] ?? []),
                'excluded_category_ids' => array_map('absint', $rule['exclusion_category_ids'] ?? []),
            ];
        }
        return $this->rulePage($items, $args, ['effective', 'discount_type', 'discount_value', 'apply_to', 'scope', 'product_ids', 'category_ids', 'tag_ids', 'excluded_product_ids', 'excluded_category_ids']);
    }

    public function calculateProduct(int $product_id, int $quantity = 1)
    {
        $product = wc_get_product($product_id);
        if (!$product || $quantity < 1) {
            return new \WP_Error('invalid_target', __('Provide a product and positive quantity.', 'arraysubs'));
        }
        DiscountEngine::clearCache();
        $this->refreshEvaluation();
        $enabled = arraysubs_is_members_access_enabled();
        // A product priced from its contents (a Pro subscription bundle) costs
        // what the products inside it cost; a member pays their member prices.
        $base = DiscountEngine::getContentsUnitPrice($product, 0);
        if ($base === null) {
            $price = $enabled ? DiscountEngine::getDiscountedPriceForMode($product, $this->user_id, 'per_item', $this->subscription_id) : false;
            $base = (float) $product->get_price('edit');
        } else {
            $member = $enabled && $this->user_id > 0 ? DiscountEngine::getContentsUnitPrice($product, $this->user_id, $this->subscription_id) : null;
            $price = $member !== null && $member < $base ? $member : false;
        }
        return [
            'product_id' => $product_id, 'quantity' => $quantity, 'currency' => get_woocommerce_currency(),
            'catalog_unit_price' => $base, 'member_unit_price' => $price === false ? null : $price,
            'line_price' => round(($price === false ? $base : $price) * $quantity, wc_get_price_decimals()),
            'discount_applies' => $price !== false,
            'assumptions' => ['prices' => 'stored_catalog_prices', 'taxes' => 'not_recalculated', 'coupons' => 'not_applied', 'rule_combination' => 'best_matching_discount', 'checkout_total' => false],
        ];
    }

    public function data(array $fields = [])
    {
        return $this->selectGroups(['context' => $this->context(), 'availability' => ['available' => true, 'enabled' => arraysubs_is_members_access_enabled()], 'rules' => fn() => $this->rules(), 'policy' => ['rule_combination' => 'best_matching_discount', 'sale_stacking' => 'engine_filters', 'checkout_context_supplied' => false]], $fields);
    }
}
