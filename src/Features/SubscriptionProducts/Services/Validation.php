<?php

/**
 * Product Validation Service
 *
 * @package ArraySubs\Features\SubscriptionProducts\Services
 */

namespace ArraySubs\Features\SubscriptionProducts\Services;

defined('ABSPATH') || exit;

/**
 * Product query support for subscription products.
 *
 * Subscription validation itself lives in `Hooks::validateProduct()`, which is
 * the version actually wired into the WooCommerce save. The duplicate rules
 * that used to sit here were never hooked and only drifted.
 */
class Validation
{
    /**
     * Enable auto-loading
     *
     * @var bool
     */
    public static $loadable = true;

    /**
     * Constructor
     */
    public function __construct()
    {
        add_filter('woocommerce_product_data_store_cpt_get_products_query', [$this, 'handleCustomQuery'], 10, 2);
    }

    /**
     * Handle custom product queries
     *
     * @param array $query      Query arguments
     * @param array $query_vars Query variables
     * @return array Modified query
     */
    public function handleCustomQuery(array $query, array $query_vars): array
    {
        // Add support for querying subscription products
        if (!empty($query_vars['is_subscription'])) {
            $query['meta_query'][] = [
                'key'     => '_is_subscription',
                'value'   => 'yes',
                'compare' => '=',
            ];
        }

        return $query;
    }
}
