<?php

namespace ArraySubs\Features\QuickProductCreation\Services;

use ArraySubs\Features\SubscriptionProducts\Services\AdminPricing;

defined('ABSPATH') || exit;

/** Shared, bounded catalog queries for the subscription plan admin screen. */
class PlanCatalog
{
    public const TYPES = [
        'simple' => 'simple',
        'variable' => 'variable',
        'box' => 'arraysubs_subscription_box',
        'bundle' => 'arraysubs_subscription_bundle',
    ];

    public static function type(int $id): string
    {
        if ('product_variation' === get_post_type($id)) {
            return 'simple';
        }
        $types = wp_get_post_terms($id, 'product_type', ['fields' => 'slugs']);
        return is_wp_error($types) ? '' : (array_search($types[0] ?? 'simple', self::TYPES, true) ?: 'simple');
    }

    public static function isPlan(int $id): bool
    {
        if (!in_array(get_post_type($id), ['product', 'product_variation'], true)
            || 'yes' !== get_post_meta($id, '_is_subscription', true)) {
            return false;
        }
        if ('product_variation' === get_post_type($id)) {
            return 'yes' === get_post_meta(wp_get_post_parent_id($id), '_is_subscription', true);
        }
        $types = wp_get_post_terms($id, 'product_type', ['fields' => 'slugs']);
        return !is_wp_error($types) && (empty($types) || (bool) array_intersect($types, self::TYPES));
    }

    public static function args(\WP_REST_Request $request): array
    {
        $type = sanitize_key((string) $request->get_param('product_type'));
        $types = isset(self::TYPES[$type]) ? [self::TYPES[$type]] : array_values(self::TYPES);
        $statuses = array_values(array_intersect((array) ($request->get_param('status') ?: ['publish', 'draft', 'pending', 'private', 'future']), ['publish', 'draft', 'pending', 'private', 'future', 'trash']));
        $args = [
            'post_type' => 'product',
            'post_status' => $statuses ?: ['publish', 'draft', 'pending', 'private', 'future'],
            'posts_per_page' => min(100, max(1, absint($request->get_param('per_page') ?: 20))),
            'paged' => max(1, absint($request->get_param('page'))),
            's' => sanitize_text_field((string) $request->get_param('search')),
            'meta_query' => [['key' => '_is_subscription', 'value' => 'yes']],
            'tax_query' => [['taxonomy' => 'product_type', 'field' => 'slug', 'terms' => $types]],
            'orderby' => in_array($request->get_param('orderby'), ['title', 'date', 'id'], true) ? $request->get_param('orderby') : 'date',
            'order' => 'asc' === strtolower((string) $request->get_param('order')) ? 'ASC' : 'DESC',
        ];
        if ('id' === $args['orderby']) {
            $args['orderby'] = 'ID';
        }
        if (!current_user_can('edit_others_products')) {
            $args['author'] = get_current_user_id();
        }
        return $args;
    }

    public static function row(\WC_Product $product): array
    {
        $id = $product->get_id();
        $type = self::type($id);
        $labels = [
            'simple' => __('Simple subscription', 'arraysubs'),
            'variable' => __('Variable Subscription', 'arraysubs'),
            'box' => __('Subscription box', 'arraysubs'),
            'bundle' => __('Subscription bundles', 'arraysubs'),
        ];
        $terms = static function (string $taxonomy) use ($id): array {
            $items = wp_get_post_terms($id, $taxonomy);
            return is_wp_error($items) ? [] : array_map(static fn($term) => ['name' => $term->name, 'id' => $term->term_id], $items);
        };
        $edit_url = add_query_arg('arraysubs_from', 'plans', get_edit_post_link($id, 'raw'));
        return [
            'id' => $id,
            'name' => $product->get_name(),
            'status' => $product->get_status(),
            'status_label' => get_post_status_object($product->get_status())->label ?? $product->get_status(),
            'type' => $type,
            'type_label' => $labels[$type] ?? $type,
            'sku' => $product->get_sku(),
            'stock' => $product->get_stock_status(),
            'stock_quantity' => $product->get_stock_quantity(),
            'price_html' => wp_kses_post($product->get_price_html()),
            'price_details_html' => AdminPricing::detailsHtml($product),
            'categories' => $terms('product_cat'),
            'tags' => $terms('product_tag'),
            'featured' => $product->get_featured(),
            'image' => wp_get_attachment_image_url($product->get_image_id(), 'thumbnail') ?: wc_placeholder_img_src('thumbnail'),
            'date_display' => $product->get_date_created() ? arraysubs_format_timestamp_local($product->get_date_created()->getTimestamp()) : '',
            'edit_url' => $edit_url,
            'billing_url' => add_query_arg('arraysubs_edit', 'billing', $edit_url),
            'view_url' => 'publish' === $product->get_status() ? get_permalink($id) : get_preview_post_link($id),
            'can_edit' => current_user_can('edit_post', $id),
            'can_duplicate' => current_user_can('edit_post', $id) && current_user_can('publish_products'),
            'can_delete' => current_user_can('delete_post', $id),
        ];
    }
}
