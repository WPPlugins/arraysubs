<?php

/**
 * Shared product options for admin pickers.
 *
 * @package ArraySubs\Supports
 */

namespace ArraySubs\Supports;

defined('ABSPATH') || exit;

use WP_REST_Request;

/**
 * Resolves product searches and saved selections without feature-owned hooks.
 */
final class ProductSelectOptions
{
    /**
     * Return published product options, optionally limited to subscriptions.
     *
     * @return array<int, array{value: int, label: string}>
     */
    public static function get(WP_REST_Request $request): array
    {
        $search       = $request->get_param('search') ?? '';
        $type         = $request->get_param('type') ?? '';
        $product_type = $request->get_param('product_type') ?? '';
        $include      = $request->get_param('include') ?? '';
        $subscription_only = $product_type === 'subscription' || $type === 'subscription';

        $args = [
            'status'  => 'publish',
            'limit'   => 20,
            'orderby' => 'title',
            'order'   => 'ASC',
        ];

        // Saved selections resolve independently of the current search/filter.
        if (!empty($include)) {
            $ids = array_filter(array_map('absint', explode(',', $include)));
            if (!empty($ids)) {
                $args['include'] = $ids;
                $args['limit'] = count($ids);
            }
        } elseif (!empty($search)) {
            $args['s'] = $search;
        } else {
            $args['orderby'] = 'date';
            $args['order'] = 'DESC';
            $args['limit'] = 10;
        }

        if ($subscription_only && empty($args['include'])) {
            $args['meta_key'] = '_is_subscription';
            $args['meta_value'] = 'yes';
        }

        $options = [];
        foreach (wc_get_products($args) as $product) {
            $options[] = [
                'value' => $product->get_id(),
                'label' => $product->get_name(),
            ];
        }

        return $options;
    }
}
