<?php

namespace ArraySubs\Developer;

defined('ABSPATH') || exit;

/** Feature configuration and metering with an explicit product/member context. */
final class Features
{
    private string $scope;
    private int $id;
    private string $mode;

    private function __construct(string $scope, int $id, string $mode = 'per_subscription')
    {
        $this->scope = $scope;
        $this->id = $id;
        $this->mode = $mode;
    }

    public static function forSubscription(int $subscription_id)
    {
        return arraysubs_get_subscription($subscription_id) instanceof \WP_Post
            ? new self('subscription', $subscription_id)
            : new \WP_Error('not_found', __('Subscription not found.', 'arraysubs'));
    }

    public static function forCustomer(int $customer_id, ?string $mode = null)
    {
        if (!get_user_by('id', $customer_id)) {
            return new \WP_Error('not_found', __('Customer not found.', 'arraysubs'));
        }
        return new self('customer', $customer_id, arraysubs_sanitize_feature_manager_aggregation_mode($mode ?? arraysubs_get_feature_manager_aggregation_mode()));
    }

    public static function forProduct(int $product_id)
    {
        $product = wc_get_product($product_id);
        return $product instanceof \WC_Product ? new self('product', $product_id)
            : new \WP_Error('not_found', __('Product not found.', 'arraysubs'));
    }

    private function productId(): int
    {
        return 'product' === $this->scope ? $this->id
            : ((int) get_post_meta($this->id, '_variation_id', true) ?: (int) get_post_meta($this->id, '_product_id', true));
    }

    /** Internal feature types are restricted to authenticated merchant configuration. */
    private static function publicRows(array $rows): array
    {
        foreach ($rows as &$row) {
            unset($row['type']);
        }
        unset($row);
        return array_values($rows);
    }

    /** Documented groups; configuration/entitlement collections are independently paged. */
    public function data(array $fields = [], array $args = [])
    {
        $selected = Fields::select(array_fill_keys(['identity', 'availability', 'configuration', 'effective'], null), $fields);
        if (is_wp_error($selected)) {
            return $selected;
        }
        $data = [];
        foreach (array_keys($selected) as $group) {
            switch ($group) {
                case 'identity':
                    $data[$group] = ['scope' => $this->scope, 'id' => $this->id, 'aggregation_mode' => $this->mode];
                    break;
                case 'availability':
                    $data[$group] = apply_filters('arraysubs_developer_feature_availability', ['configuration_updates' => false, 'stored_reads' => true, 'usage_mutations' => true]);
                    break;
                case 'configuration':
                    $data[$group] = 'customer' === $this->scope
                        ? ['supported' => false, 'reason' => 'product_context_required']
                        : $this->configuration($args);
                    break;
                case 'effective':
                    $data[$group] = $this->effective($args);
                    break;
            }
            if (is_wp_error($data[$group])) {
                return $data[$group];
            }
        }
        return $data;
    }

    public function configuration(array $args = [])
    {
        if ('customer' === $this->scope) {
            return new \WP_Error('unsupported', __('Choose a product or subscription for configuration.', 'arraysubs'));
        }
        if (array_diff(array_keys($args), ['page', 'per_page'])) {
            return new \WP_Error('invalid_query', __('Unknown feature query option.', 'arraysubs'));
        }
        $page = Query::page($args);
        if (is_wp_error($page)) {
            return $page;
        }
        $product_id = $this->productId();
        $rows = arraysubs_read_stored_product_features($product_id);
        $inherited = false;
        $source_id = $product_id;
        if (!$rows && 'product_variation' === get_post_type($product_id)) {
            $source_id = (int) wp_get_post_parent_id($product_id);
            $rows = arraysubs_read_stored_product_features($source_id);
            $inherited = true;
        }
        $items = array_slice($rows, $page['offset'], $page['per_page']);
        if (!current_user_can('manage_woocommerce')) {
            $items = self::publicRows($items);
        }
        $result = Query::result(array_values($items), $page, count($rows) > $page['offset'] + $page['per_page'], count($rows));
        return array_merge($result, ['product_id' => $product_id, 'source_product_id' => $source_id, 'inherited' => $inherited, 'configuration_types_included' => current_user_can('manage_woocommerce')]);
    }

    public function effective(array $args = [])
    {
        if (array_diff(array_keys($args), ['page', 'per_page'])) {
            return new \WP_Error('invalid_query', __('Unknown feature query option.', 'arraysubs'));
        }
        $page = Query::page($args);
        if (is_wp_error($page)) {
            return $page;
        }
        if ('customer' === $this->scope) {
            $rows = arraysubs_get_customer_features($this->id, $this->mode);
            if ('per_subscription' === $this->mode) {
                foreach ($rows as &$group) {
                    $group['features'] = self::publicRows($group['features']);
                    foreach ($group['features'] as &$feature) {
                        $usage = arraysubs_get_feature_usage($group['subscription_id'], $feature['name']);
                        $feature['usage'] = $usage['defined'] ? $usage : null;
                    }
                    unset($feature);
                }
                unset($group);
            } else {
                $rows = self::publicRows($rows);
                foreach ($rows as &$feature) {
                    $usage = arraysubs_get_customer_feature_usage($this->id, $feature['name'], $this->mode);
                    $feature['usage'] = $usage['defined'] ? $usage : null;
                }
                unset($feature);
            }
        } else {
            $product_id = $this->productId();
            $rows = self::publicRows(arraysubs_get_product_features($product_id));
            foreach ($rows as &$feature) {
                $feature['source_product_id'] = $product_id;
                $feature['source_subscription_id'] = 'subscription' === $this->scope ? $this->id : null;
                $usage = 'subscription' === $this->scope ? arraysubs_get_feature_usage($this->id, $feature['name']) : null;
                $feature['usage'] = $usage && $usage['defined'] ? $usage : null;
            }
            unset($feature);
        }
        return Query::result(array_slice($rows, $page['offset'], $page['per_page']), $page, count($rows) > $page['offset'] + $page['per_page'], count($rows));
    }

    public function usage(string $name, int $subscription_id = 0)
    {
        if ('product' === $this->scope) {
            return new \WP_Error('unsupported', __('Usage belongs to a subscription or customer.', 'arraysubs'));
        }
        return 'subscription' === $this->scope ? arraysubs_get_feature_usage($this->id, $name)
            : arraysubs_get_customer_feature_usage($this->id, $name, $this->mode, $subscription_id);
    }

    /** Existing assignment only: no new feature, deletion, rename or raw meta writes. */
    public function updateConfiguration(string $name, array $changes, array $context = [])
    {
        if ('product' !== $this->scope) {
            return new \WP_Error('unsupported', __('Use a product context for configuration changes.', 'arraysubs'));
        }
        if (!$changes || array_diff(array_keys($changes), ['value', 'enabled', 'reset_period'])) {
            return new \WP_Error('invalid_field', __('Choose supported feature configuration fields.', 'arraysubs'));
        }
        return apply_filters('arraysubs_developer_feature_update', new \WP_Error('unavailable', __('Feature Manager is unavailable.', 'arraysubs')), $this->productId(), $name, $changes, $context);
    }

    private function mutate(string $operation, string $name, float $amount, array $context)
    {
        if ('product' === $this->scope) {
            return new \WP_Error('unsupported', __('Usage belongs to a subscription or customer.', 'arraysubs'));
        }
        if (!is_string($context['reason'] ?? null) || '' === trim($context['reason'])) {
            return new \WP_Error('validation', __('Provide a reason for this usage change.', 'arraysubs'));
        }
        if ('customer' === $this->scope) {
            if ('consume' !== $operation) {
                return new \WP_Error('unsupported', __('Set, increment and reset require a subscription context.', 'arraysubs'));
            }
            return arraysubs_consume_customer_feature_usage($this->id, $name, $amount, array_merge($context, ['aggregation_mode' => $this->mode]));
        }
        return arraysubs_mutate_feature_usage($this->id, $name, $operation, $amount, $context);
    }

    public function set(string $name, float $used, array $context = [])
    {
        return $this->mutate('set', $name, $used, $context);
    }

    public function increment(string $name, float $amount = 1, array $context = [])
    {
        return $this->mutate('increment', $name, $amount, $context);
    }

    public function reset(string $name, array $context = [])
    {
        return $this->mutate('reset', $name, 0, $context);
    }

    public function consume(string $name, float $amount = 1, array $context = [])
    {
        return $this->mutate('consume', $name, $amount, $context);
    }
}
