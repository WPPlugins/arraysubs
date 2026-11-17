<?php

namespace ArraySubs\Features\MemberInsight\Services;

defined('ABSPATH') || exit;

use ArraySubs\Features\MemberInsight\Support\CustomerRevenue;

/** Supply the same customer summary to WooCommerce's native Customers report. */
class CustomerReport
{
    public static $loadable = true;

    private array $summaries = [];

    public function __construct()
    {
        add_action('rest_api_init', [$this, 'registerRestField']);
        add_filter('woocommerce_analytics_customers_select_query', [$this, 'primeSummaries'], 10, 2);
    }

    public function registerRestField(): void
    {
        register_rest_field('report_customers', 'arraysubs_customer_summary', [
            'get_callback' => [$this, 'getSummary'],
            'schema'       => [
                'description' => __('Current recurring revenue and available store credit.', 'arraysubs'),
                'type'        => ['object', 'null'],
                'context'     => ['view'],
                'readonly'    => true,
            ],
        ]);
    }

    public function primeSummaries($results, array $args)
    {
        $rows = is_object($results) ? ($results->data ?? []) : ($results['data'] ?? []);
        $user_ids = [];
        foreach ($rows as $row) {
            $user_ids[] = (int) (is_array($row) ? ($row['user_id'] ?? 0) : ($row->user_id ?? 0));
        }
        $this->loadSummaries($user_ids);
        return $results;
    }

    public function getSummary($item): ?array
    {
        if (!current_user_can('manage_woocommerce') && !current_user_can('manage_options')) {
            return null;
        }

        $user_id = (int) (is_array($item) ? ($item['user_id'] ?? 0) : ($item->user_id ?? 0));
        if ($user_id <= 0) {
            return null;
        }
        if (!isset($this->summaries[$user_id])) {
            $this->loadSummaries([$user_id]);
        }
        return $this->summaries[$user_id] ?? null;
    }

    private function loadSummaries(array $user_ids): void
    {
        $user_ids = array_values(array_unique(array_filter(array_map('absint', $user_ids))));
        $user_ids = array_values(array_diff($user_ids, array_keys($this->summaries)));
        if (!$user_ids) {
            return;
        }

        update_meta_cache('user', $user_ids);
        foreach (CustomerRevenue::forCustomers($user_ids) as $user_id => $revenue) {
            $this->summaries[$user_id] = apply_filters('arraysubs_member_list_item', array_merge([
                'id'                   => $user_id,
                'store_credit_enabled' => false,
            ], $revenue), $user_id);
        }
    }
}
