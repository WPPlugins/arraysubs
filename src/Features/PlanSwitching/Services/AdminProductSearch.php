<?php

/**
 * Admin plan-switch target search.
 *
 * @package ArraySubs\Features\PlanSwitching\Services
 */

namespace ArraySubs\Features\PlanSwitching\Services;

defined('ABSPATH') || exit;

/**
 * Restrict product-edit selectors to eligible subscription plans.
 */
class AdminProductSearch
{
    /**
     * Enable auto-loading via AbstractLoader.
     *
     * @var bool
     */
    public static $loadable = true;

    /**
     * Maximum results returned to SelectWoo.
     */
    private const RESULT_LIMIT = 30;

    /**
     * Search at most the first five result windows before filtering.
     */
    private const CANDIDATE_LIMIT = 150;

    /**
     * Register the direction-specific WooCommerce product searches.
     */
    public function __construct()
    {
        add_action('wp_ajax_arraysubs_json_search_upgrade_products', [$this, 'searchUpgradeProducts']);
        add_action('wp_ajax_arraysubs_json_search_downgrade_products', [$this, 'searchDowngradeProducts']);
        add_action('wp_ajax_arraysubs_json_search_crossgrade_products', [$this, 'searchCrossgradeProducts']);
    }

    /**
     * Search eligible upgrade targets.
     */
    public function searchUpgradeProducts(): void
    {
        $this->searchProducts('upgrade');
    }

    /**
     * Search eligible downgrade targets.
     */
    public function searchDowngradeProducts(): void
    {
        $this->searchProducts('downgrade');
    }

    /**
     * Search eligible crossgrade targets.
     */
    public function searchCrossgradeProducts(): void
    {
        $this->searchProducts('crossgrade');
    }

    /**
     * Keep only target IDs that runtime plan switching can use for a direction.
     *
     * @param int          $source_product_id Source product or variation ID.
     * @param array<mixed> $target_ids        Candidate target IDs.
     * @param string       $switch_type       Upgrade, downgrade, or crossgrade.
     * @return int[]
     */
    public static function filterEligibleTargetIds(
        int $source_product_id,
        array $target_ids,
        string $switch_type
    ): array {
        $eligible_ids = [];

        foreach ($target_ids as $target_id) {
            $target_id = absint($target_id);

            if (self::isEligibleTarget($source_product_id, $target_id, $switch_type)) {
                $eligible_ids[] = $target_id;
            }
        }

        return array_values(array_unique($eligible_ids));
    }

    /**
     * Check whether one product is an eligible target for a source plan.
     *
     * This mirrors the product-level portions of runtime validation. The
     * configured source relationship is intentionally omitted because this
     * service is responsible for creating that relationship.
     *
     * @param int    $source_product_id Source product or variation ID.
     * @param int    $target_product_id Target product or variation ID.
     * @param string $switch_type       Upgrade, downgrade, or crossgrade.
     * @return bool
     */
    public static function isEligibleTarget(
        int $source_product_id,
        int $target_product_id,
        string $switch_type
    ): bool {
        if (
            $source_product_id <= 0
            || $target_product_id <= 0
            || $source_product_id === $target_product_id
            || !in_array($switch_type, ['upgrade', 'downgrade', 'crossgrade'], true)
        ) {
            return false;
        }

        $source_product = wc_get_product($source_product_id);
        $target_product = wc_get_product($target_product_id);

        if (
            !$source_product instanceof \WC_Product
            || !$target_product instanceof \WC_Product
            || $target_product->get_status() !== 'publish'
            || !function_exists('arraysubs_is_subscription_product')
            || !arraysubs_is_subscription_product($target_product)
            || !$target_product->is_in_stock()
        ) {
            return false;
        }

        if ($target_product->is_type('variation')) {
            $parent_product = wc_get_product($target_product->get_parent_id());

            if (!$parent_product instanceof \WC_Product || $parent_product->get_status() !== 'publish') {
                return false;
            }
        }

        return ProrationCalculator::determineSwitchType(
            $source_product_id,
            $target_product_id
        ) === $switch_type;
    }

    /**
     * Return SelectWoo-compatible product search results.
     *
     * @param string $switch_type Upgrade, downgrade, or crossgrade.
     */
    private function searchProducts(string $switch_type): void
    {
        check_ajax_referer('search-products', 'security');

        if (!current_user_can('edit_products')) {
            wp_die(-1);
        }

        $source_product_id = $this->getSourceProductId();
        $term = isset($_GET['term'])
            ? (string) wc_clean(wp_unslash($_GET['term']))
            : '';

        if ($source_product_id <= 0 || '' === $term) {
            wp_send_json([]);
        }

        $requested_limit = !empty($_GET['limit']) ? absint($_GET['limit']) : self::RESULT_LIMIT;
        $result_limit = max(1, min(self::RESULT_LIMIT, $requested_limit));
        $include_ids = !empty($_GET['include'])
            ? array_map('absint', (array) wp_unslash($_GET['include']))
            : [];
        $exclude_ids = !empty($_GET['exclude'])
            ? array_map('absint', (array) wp_unslash($_GET['exclude']))
            : [];
        $exclude_ids[] = $source_product_id;
        $exclude_ids = array_values(array_unique(array_filter($exclude_ids)));

        $data_store = \WC_Data_Store::load('product');
        $candidate_ids = $data_store->search_products(
            $term,
            '',
            true,
            false,
            self::CANDIDATE_LIMIT,
            $include_ids,
            $exclude_ids
        );

        _prime_post_caches($candidate_ids);

        $products = [];
        foreach ($candidate_ids as $candidate_id) {
            $candidate_id = absint($candidate_id);

            if (!self::isEligibleTarget($source_product_id, $candidate_id, $switch_type)) {
                continue;
            }

            $product = wc_get_product($candidate_id);
            if (!$product instanceof \WC_Product || !wc_products_array_filter_readable($product)) {
                continue;
            }

            $formatted_name = rawurldecode(wp_strip_all_tags($product->get_formatted_name()));
            $formatted_rate = html_entity_decode(
                wp_strip_all_tags(wc_price(ProrationCalculator::getProductDailyRate($candidate_id))),
                ENT_QUOTES,
                get_bloginfo('charset') ?: 'UTF-8'
            );

            $products[$candidate_id] = sprintf(
                /* translators: 1: product name, 2: normalized daily price. */
                __('%1$s — %2$s/day', 'arraysubs'),
                $formatted_name,
                $formatted_rate
            );

            if (count($products) >= $result_limit) {
                break;
            }
        }

        wp_send_json($products);
    }

    /**
     * Resolve the source plan from the selector's exclusion value.
     *
     * WooCommerce sends data-exclude with every product-search request. Each
     * plan-switch selector excludes exactly its source product or variation,
     * so the same value also provides the comparison baseline.
     *
     * @return int
     */
    private function getSourceProductId(): int
    {
        $excluded_ids = !empty($_GET['exclude'])
            ? array_map('absint', (array) wp_unslash($_GET['exclude']))
            : [];

        return absint(reset($excluded_ids));
    }
}
