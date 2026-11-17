<?php

/**
 * Subscription Box REST Controller
 *
 * Schedule-aware option lists for the box configurator. A box bills as a
 * single recurring purchase, so only products that can share its cycle are
 * offered: non-subscription products, plus subscription products whose
 * billing period AND interval match the box schedule (and which do not use a
 * different renewal price).
 *
 * @package ArraySubs\Features\SubscriptionBox\REST
 */

namespace ArraySubs\Features\SubscriptionBox\REST;

use ArraySubs\Supports\BaseRestController;
use ArraySubs\Supports\ProductSelectOptions;
use ArraySubs\Features\SubscriptionBox\Services\BoxConfig;
use WP_REST_Request;
use WP_REST_Response;

defined('ABSPATH') || exit;

/**
 * Option endpoints for the box configurator
 */
class BoxController extends BaseRestController
{
    public static $loadable = true;

    /** Max rows returned per request. */
    private const LIMIT = 20;

    public function __construct()
    {
        parent::__construct();
    }

    /**
     * Register routes.
     */
    public function registerRoutes(): void
    {
        $schedule_args = [
            'search'   => ['type' => 'string', 'sanitize_callback' => 'sanitize_text_field'],
            'include'  => ['type' => 'string', 'sanitize_callback' => 'sanitize_text_field'],
            'mode'     => ['type' => 'string', 'sanitize_callback' => 'sanitize_key'],
            'flexible_periods' => ['type' => 'string', 'sanitize_callback' => 'sanitize_text_field'],
            'period'   => ['type' => 'string', 'sanitize_callback' => 'sanitize_key'],
            'interval' => ['type' => 'integer', 'sanitize_callback' => 'absint'],
        ];

        register_rest_route($this->namespace, '/subscription-box/products', [
            'methods'             => 'GET',
            'callback'            => [$this, 'getProducts'],
            'permission_callback' => [$this, 'checkPermission'],
            'args'                => $schedule_args,
        ]);

        register_rest_route($this->namespace, '/subscription-box/categories', [
            'methods'             => 'GET',
            'callback'            => [$this, 'getCategories'],
            'permission_callback' => [$this, 'checkPermission'],
            'args'                => $schedule_args,
        ]);

        // Freebies are independent of the recurring box's billing schedule.
        register_rest_route($this->namespace, '/subscription-box/freebie-products', [
            'methods'             => 'GET',
            'callback'            => [$this, 'getFreebieProducts'],
            'permission_callback' => [$this, 'checkPermission'],
            'args'                => array_intersect_key($schedule_args, array_flip(['search', 'include'])),
        ]);
    }

    /**
     * Read-only picker lists for users who can edit products.
     */
    public function checkPermission(): bool
    {
        return current_user_can('edit_products')
            || current_user_can('manage_woocommerce')
            || current_user_can('manage_options');
    }

    /** Published product options for freebie searches and saved selections. */
    public function getFreebieProducts(WP_REST_Request $request): WP_REST_Response
    {
        return new WP_REST_Response([
            'success' => true,
            'data'    => ProductSelectOptions::get($request),
        ], 200);
    }

    /**
     * Products eligible for the requested box schedule.
     */
    public function getProducts(WP_REST_Request $request): WP_REST_Response
    {
        $schedule = $this->resolveSchedule($request);
        $include = $this->parseInclude($request);

        $args = [
            'post_type'      => 'product',
            'post_status'    => 'publish',
            'orderby'        => 'title',
            'order'          => 'ASC',
            'fields'         => 'ids',
            'no_found_rows'  => true,
            // Over-fetch so post-filtering still fills a useful page.
            'posts_per_page' => !empty($include) ? count($include) : self::LIMIT * 5,
        ];

        if (!empty($include)) {
            $args['post__in'] = $include;
        } else {
            $search = (string) $request->get_param('search');
            if ($search !== '') {
                $args['s'] = $search;
            } else {
                $args['orderby'] = 'date';
                $args['order'] = 'DESC';
            }
        }

        $query = new \WP_Query($args);
        $options = [];

        foreach ($query->posts as $product_id) {
            $product_id = absint($product_id);
            if (!BoxConfig::isEligibleChildProduct($product_id, $schedule)) {
                continue;
            }
            $product = wc_get_product($product_id);
            if (!$product) {
                continue;
            }
            $options[] = [
                'value' => $product_id,
                'label' => html_entity_decode(wp_strip_all_tags($product->get_formatted_name()), ENT_QUOTES, 'UTF-8'),
            ];
            if (count($options) >= self::LIMIT) {
                break;
            }
        }

        return new WP_REST_Response(['success' => true, 'data' => $options], 200);
    }

    /**
     * Product categories that contain at least one eligible product.
     */
    public function getCategories(WP_REST_Request $request): WP_REST_Response
    {
        $schedule = $this->resolveSchedule($request);
        $include = $this->parseInclude($request);

        $args = [
            'taxonomy'   => 'product_cat',
            'hide_empty' => false,
            'number'     => !empty($include) ? count($include) : self::LIMIT * 3,
        ];

        if (!empty($include)) {
            $args['include'] = $include;
        } else {
            $search = (string) $request->get_param('search');
            if ($search !== '') {
                $args['search'] = $search;
            }
        }

        $terms = get_terms($args);
        $options = [];

        if (is_array($terms)) {
            foreach ($terms as $term) {
                $eligible = $this->countEligibleInTerm((int) $term->term_id, $schedule);

                // Saved values always resolve so admins can see/remove them.
                if ($eligible === 0 && empty($include)) {
                    continue;
                }

                $options[] = [
                    'value' => (int) $term->term_id,
                    'label' => html_entity_decode($term->name, ENT_QUOTES, 'UTF-8')
                        . ' (' . sprintf(
                            /* translators: %d: number of eligible products. */
                            _n('%d product', '%d products', $eligible, 'arraysubs'),
                            $eligible
                        ) . ')',
                ];

                if (count($options) >= self::LIMIT) {
                    break;
                }
            }
        }

        return new WP_REST_Response(['success' => true, 'data' => $options], 200);
    }

    /**
     * Count products in a term that match the box schedule (capped).
     */
    private function countEligibleInTerm(int $term_id, array $schedule): int
    {
        $query = new \WP_Query([
            'post_type'      => 'product',
            'post_status'    => 'publish',
            'posts_per_page' => BoxConfig::MAX_CATEGORY_PRODUCTS,
            'fields'         => 'ids',
            'no_found_rows'  => true,
            'tax_query'      => [
                [
                    'taxonomy' => 'product_cat',
                    'field'    => 'term_id',
                    'terms'    => $term_id,
                ],
            ],
        ]);

        $count = 0;
        foreach ($query->posts as $product_id) {
            if (BoxConfig::isEligibleChildProduct(absint($product_id), $schedule)) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Build the schedule from request params, falling back to defaults.
     */
    private function resolveSchedule(WP_REST_Request $request): array
    {
        $defaults = BoxConfig::defaultSchedule();

        $period = (string) $request->get_param('period');
        if (!in_array($period, BoxConfig::PERIODS, true)) {
            $period = $defaults['period'];
        }

        $interval = (int) $request->get_param('interval');
        $interval = $interval > 0 ? min($interval, 12) : $defaults['interval'];

        return BoxConfig::sanitizeSchedule([
            'mode' => (string) $request->get_param('mode'),
            'flexible_periods' => explode(',', (string) $request->get_param('flexible_periods')),
            'period'   => $period,
            'interval' => $interval,
            'length'   => $defaults['length'],
        ]);
    }

    /**
     * Parse the comma-separated `include` param into IDs.
     *
     * @return int[]
     */
    private function parseInclude(WP_REST_Request $request): array
    {
        $include = (string) $request->get_param('include');
        if ($include === '') {
            return [];
        }

        return array_values(array_filter(array_map('absint', explode(',', $include))));
    }
}
