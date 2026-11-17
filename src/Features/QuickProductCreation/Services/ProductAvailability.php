<?php

namespace ArraySubs\Features\QuickProductCreation\Services;

defined('ABSPATH') || exit;

/** Shared catalogue prerequisites for the core box and premium bundle pickers. */
class ProductAvailability
{
    public static function catalog(): array
    {
        return [
            'subscription_product' => self::hasProduct(true),
            'regular_product' => self::hasProduct(false),
        ];
    }

    public static function missingProducts(array $catalog): array
    {
        return array_keys(array_filter($catalog, static fn($available) => !$available));
    }

    public static function option(string $value, string $label, array $requirements = []): array
    {
        return [
            'value' => $value,
            'label' => $label,
            'available' => empty($requirements),
            'requirements' => array_values($requirements),
        ];
    }

    private static function hasProduct(bool $subscription): bool
    {
        // Preserve the picker's purchasable-simple-product checks, but require
        // one of each kind instead of accepting any two subscription products.
        $ids = get_posts([
            'post_type' => 'product',
            'post_status' => 'publish',
            'posts_per_page' => 1,
            'fields' => 'ids',
            'no_found_rows' => true,
            'tax_query' => [['taxonomy' => 'product_type', 'field' => 'slug', 'terms' => ['simple']]],
            'meta_query' => [
                ['key' => '_price', 'value' => 0, 'compare' => '>', 'type' => 'DECIMAL(20,6)'],
                ['key' => '_stock_status', 'value' => ['instock', 'onbackorder'], 'compare' => 'IN'],
                ['relation' => 'OR', ['key' => '_enable_renewal_price', 'compare' => 'NOT EXISTS'], ['key' => '_enable_renewal_price', 'value' => 'yes', 'compare' => '!=']],
                ['relation' => 'OR', ['key' => '_subscription_period', 'compare' => 'NOT EXISTS'], ['key' => '_subscription_period', 'value' => 'lifetime', 'compare' => '!=']],
                $subscription
                    ? ['key' => '_is_subscription', 'value' => 'yes']
                    : ['relation' => 'OR', ['key' => '_is_subscription', 'compare' => 'NOT EXISTS'], ['key' => '_is_subscription', 'value' => 'yes', 'compare' => '!=']],
            ],
        ]);
        return !empty($ids);
    }
}
