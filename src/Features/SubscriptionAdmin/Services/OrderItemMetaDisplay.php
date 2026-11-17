<?php

/**
 * Order Item Meta Display
 *
 * Turns the raw plumbing meta the plugin stamps on order line items into
 * readable rows on the WooCommerce order screen. Underscore-prefixed keys are
 * hidden from customers by WooCommerce but shown verbatim in wp-admin, which
 * is where `_renewal_sync_first_full_renewal_date: 2026-09-01 00:00:00` ends
 * up staring at shop managers.
 *
 * Keys are described once in a schema (label + value format) that other
 * features extend through the `arraysubs_order_item_meta_display` filter.
 * Anything unmapped but clearly ours falls back to a humanized key so new meta
 * never regresses to a raw slug.
 *
 * @package ArraySubs\Features\SubscriptionAdmin\Services
 */

namespace ArraySubs\Features\SubscriptionAdmin\Services;

defined('ABSPATH') || exit;

/**
 * Human-readable labels and values for plugin order item meta
 */
class OrderItemMetaDisplay
{
    /**
     * Enable auto-loading via AbstractLoader
     *
     * @var bool
     */
    public static $loadable = true;

    /**
     * Key prefixes that get a humanized label when the schema has no entry.
     *
     * Value is the portion stripped before humanizing. `_subscription_` is
     * deliberately absent: those keys are shared with other subscription
     * plugins and only the ones we own are mapped explicitly.
     *
     * @var array<string,string>
     */
    private const HUMANIZE_PREFIXES = [
        '_arraysubs_'    => '_arraysubs_',
        '_renewal_sync_' => '_',
    ];

    /**
     * Constructor
     */
    public function __construct()
    {
        add_filter('woocommerce_order_item_display_meta_key', [$this, 'filterDisplayKey'], 10, 3);
        add_filter('woocommerce_order_item_display_meta_value', [$this, 'filterDisplayValue'], 10, 3);
    }

    /**
     * Describe every order item meta key the plugin renders.
     *
     * Supported formats: `bool`, `choice` (with `choices`), `utc_date`,
     * `price`, `subscription`, `product`. Omitting `format` labels the row
     * without touching its value.
     *
     * @return array<string,array<string,mixed>>
     */
    public static function getSchema(): array
    {
        static $schema = null;

        if ($schema !== null) {
            return $schema;
        }

        $subscription_label = __('Subscription', 'arraysubs');

        $definitions = [
            // Subscription linkage.
            '_subscription_id'           => [
                'label'  => $subscription_label,
                'format' => 'subscription',
            ],
            '_arraysubs_subscription_id' => [
                'label'  => $subscription_label,
                'format' => 'subscription',
            ],

            // Flexible Renewal Sync (first charge aligned to the billing cycle).
            '_renewal_sync_enabled'                  => [
                'label'  => __('Renewal sync', 'arraysubs'),
                'format' => 'bool',
            ],
            '_renewal_sync_first_charge_mode'        => [
                'label'   => __('First charge', 'arraysubs'),
                'format'  => 'choice',
                'choices' => [
                    'full'       => __('Full amount', 'arraysubs'),
                    'prorate'    => __('Prorated amount', 'arraysubs'),
                    'next_cycle' => __('Full amount, covers the next cycle', 'arraysubs'),
                ],
            ],
            '_renewal_sync_cycle_start_date'         => [
                'label'  => __('Billing cycle starts', 'arraysubs'),
                'format' => 'utc_date',
            ],
            '_renewal_sync_first_full_renewal_date'  => [
                'label'  => __('First full renewal', 'arraysubs'),
                'format' => 'utc_date',
            ],
            '_renewal_sync_initial_recurring_amount' => [
                'label'  => __('First charge amount', 'arraysubs'),
                'format' => 'price',
            ],

            // Renewal shipping.
            '_subscription_renewal_shipping' => [
                'label'  => __('Renewal shipping', 'arraysubs'),
                'format' => 'bool',
            ],

            // Coupon + retention fee lines.
            '_subscription_coupon' => [
                'label'  => __('Recurring coupon', 'arraysubs'),
                'format' => 'bool',
            ],
            '_coupon_code'         => [
                'label' => __('Coupon code', 'arraysubs'),
            ],
            '_retention_discount'  => [
                'label'  => __('Retention discount', 'arraysubs'),
                'format' => 'bool',
            ],
            '_discount_type'       => [
                'label'   => __('Discount type', 'arraysubs'),
                'format'  => 'choice',
                'choices' => [
                    'percent'       => __('Percentage', 'arraysubs'),
                    'fixed'         => __('Fixed amount', 'arraysubs'),
                    'fixed_cart'    => __('Fixed cart discount', 'arraysubs'),
                    'fixed_product' => __('Fixed product discount', 'arraysubs'),
                ],
            ],
            '_discount_amount'     => [
                'label' => __('Discount amount', 'arraysubs'),
            ],

            // Checkout migration / plan switch.
            '_arraysubs_checkout_migration' => [
                'label'  => __('Subscription migration', 'arraysubs'),
                'format' => 'bool',
            ],
            '_arraysubs_new_product_id'     => [
                'label'  => __('Switching to', 'arraysubs'),
                'format' => 'product',
            ],
        ];

        /**
         * Filter the order item meta display schema.
         *
         * Each entry is keyed by meta key and accepts `label`, `format`, and —
         * for the `choice` format — a `choices` value map.
         *
         * @param array<string,array<string,mixed>> $definitions Schema entries.
         */
        $schema = (array) apply_filters('arraysubs_order_item_meta_display', $definitions);

        return $schema;
    }

    /**
     * Replace the raw meta key with its readable label.
     *
     * @param string         $display_key Current display key.
     * @param object         $meta        Meta object (key/value).
     * @param \WC_Order_Item $item        Order item.
     * @return string
     */
    public function filterDisplayKey($display_key, $meta, $item)
    {
        $key = is_object($meta) ? (string) $meta->key : '';

        if ($key === '') {
            return $display_key;
        }

        $schema = self::getSchema();

        if (isset($schema[$key]['label'])) {
            return (string) $schema[$key]['label'];
        }

        foreach (self::HUMANIZE_PREFIXES as $prefix => $strip) {
            if (strpos($key, $prefix) === 0) {
                return $this->humanize(substr($key, strlen($strip)));
            }
        }

        return $display_key;
    }

    /**
     * Format the meta value according to its schema entry.
     *
     * @param string         $display_value Current display value.
     * @param object         $meta          Meta object (key/value).
     * @param \WC_Order_Item $item          Order item.
     * @return string
     */
    public function filterDisplayValue($display_value, $meta, $item)
    {
        $key = is_object($meta) ? (string) $meta->key : '';

        if ($key === '') {
            return $display_value;
        }

        $schema = self::getSchema();

        if (!isset($schema[$key]) || !is_array($schema[$key])) {
            return $display_value;
        }

        $formatted = $this->formatValue($schema[$key], (string) $meta->value, $item);

        return $formatted === null ? $display_value : $formatted;
    }

    /**
     * Render one value for its declared format.
     *
     * @param array          $rule  Schema entry.
     * @param string         $value Raw meta value.
     * @param \WC_Order_Item $item  Order item.
     * @return string|null Null keeps WooCommerce's own output.
     */
    private function formatValue(array $rule, string $value, $item): ?string
    {
        $format = isset($rule['format']) ? (string) $rule['format'] : '';

        if ($format === '' || $value === '') {
            return null;
        }

        switch ($format) {
            case 'bool':
                return in_array(strtolower($value), ['yes', '1', 'true'], true)
                    ? esc_html__('Yes', 'arraysubs')
                    : esc_html__('No', 'arraysubs');

            case 'choice':
                $choices = isset($rule['choices']) && is_array($rule['choices']) ? $rule['choices'] : [];

                return isset($choices[$value])
                    ? esc_html((string) $choices[$value])
                    : esc_html($this->humanize($value));

            case 'utc_date':
                if (!function_exists('arraysubs_format_date_local')) {
                    return null;
                }

                $date = arraysubs_format_date_local($value);

                return $date !== '' ? esc_html($date) : null;

            case 'price':
                return $this->formatPrice($value, $item);

            case 'subscription':
                return $this->subscriptionLink((int) $value);

            case 'product':
                return $this->productLink((int) $value);
        }

        return null;
    }

    /**
     * Format a stored amount in the order's currency.
     *
     * @param string         $value Raw amount.
     * @param \WC_Order_Item $item  Order item.
     * @return string|null
     */
    private function formatPrice(string $value, $item): ?string
    {
        if (!is_numeric($value) || !function_exists('wc_price')) {
            return null;
        }

        $args = [];
        $order = $item instanceof \WC_Order_Item ? $item->get_order() : null;

        if ($order instanceof \WC_Abstract_Order) {
            $args['currency'] = $order->get_currency();
        }

        return wc_price((float) $value, $args);
    }

    /**
     * Render a subscription reference, linked for users who can manage them.
     *
     * @param int $subscription_id Subscription post ID.
     * @return string|null
     */
    private function subscriptionLink(int $subscription_id): ?string
    {
        if ($subscription_id <= 0) {
            return null;
        }

        $label = '#' . $subscription_id;

        if (!is_admin() || !current_user_can('manage_woocommerce')) {
            return esc_html($label);
        }

        $url = admin_url('admin.php?page=arraysubs-mainadmin#/subscriptions/detail/' . $subscription_id);

        return '<a href="' . esc_url($url) . '">' . esc_html($label) . '</a>';
    }

    /**
     * Render a product reference by name, linked to its edit screen in admin.
     *
     * @param int $product_id Product or variation ID.
     * @return string|null
     */
    private function productLink(int $product_id): ?string
    {
        if ($product_id <= 0 || !function_exists('wc_get_product')) {
            return null;
        }

        $product = wc_get_product($product_id);
        $label = $product instanceof \WC_Product ? $product->get_name() : '#' . $product_id;
        $url = is_admin() && current_user_can('edit_products') ? get_edit_post_link($product_id) : '';

        if (empty($url)) {
            return esc_html($label);
        }

        return '<a href="' . esc_url($url) . '">' . esc_html($label) . '</a>';
    }

    /**
     * Turn a slug into sentence case ("next_cycle" => "Next cycle").
     *
     * @param string $value Slug.
     * @return string
     */
    private function humanize(string $value): string
    {
        $value = trim(str_replace(['-', '_'], ' ', $value));

        return $value === '' ? '' : ucfirst($value);
    }
}
