<?php

namespace ArraySubs\Features\QuickProductCreation\REST;

use ArraySubs\Features\QuickProductCreation\Services\ProductSettings;
use ArraySubs\Features\QuickProductCreation\Services\ProductAvailability;
use ArraySubs\Features\SubscriptionBox\Services\BoxConfig;
use ArraySubs\Features\SubscriptionBox\Services\ProductType;
use ArraySubs\Supports\BaseRestController;
use ArraySubs\Supports\ActionScheduler;

defined('ABSPATH') || exit;

/** Admin-only creation, with validation before writes and retry protection. */
class ProductController extends BaseRestController
{
    private const HOOK_CREATE_PRODUCT = 'arraysubs_quick_product_creation';

    public function registerRoutes(): void
    {
        register_rest_route($this->namespace, '/quick-products/options', [
            'methods' => 'GET',
            'callback' => [$this, 'getOptions'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);
        register_rest_route($this->namespace, '/quick-products', [
            'methods' => 'POST',
            'callback' => [$this, 'createProduct'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);
    }

    public function checkPermission(): bool
    {
        return is_user_logged_in()
            && (current_user_can('manage_woocommerce') || current_user_can('manage_options'))
            && current_user_can('edit_products')
            && current_user_can('publish_products');
    }

    public function getOptions(): \WP_REST_Response
    {
        return arraysubs_rest_response($this->options());
    }

    private function options(): array
    {
        $catalog = ProductAvailability::catalog();
        $products = ProductAvailability::missingProducts($catalog);
        $box = arraysubs_has_module('SubscriptionBox') === 1 ? [] : ['box_module'];
        $pro_plugin_active = defined('ARRAYSUBSPRO_VERSION');
        $license_active = \ArraySubs\Features\MainAdmin\REST\LicenseController::status();
        $types = [
            ProductAvailability::option('simple', __('Simple subscription', 'arraysubs')),
            ProductAvailability::option('variable', __('Variable Subscription', 'arraysubs')),
            ProductAvailability::option('box', __('Subscription box', 'arraysubs'), array_merge($box, $products)),
            // Pro replaces availability, not visibility, through the shared filter.
            ProductAvailability::option('bundle', __('Subscription bundles', 'arraysubs'), array_merge(['pro'], $products)),
            ProductAvailability::option('store_credit', __('Store credit', 'arraysubs'), ['pro']),
        ];

        $options = apply_filters('arraysubs_quick_product_options', [
            'types' => $types,
            'catalog' => $catalog,
            'currency_symbol' => html_entity_decode(get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8'),
            'billing_periods' => arraysubs_get_billing_periods(),
            'defaults' => ProductSettings::defaults(),
            'capabilities' => [
                'pro_plugin_active' => $pro_plugin_active,
                'license_active' => $license_active,
                'different_renewal_price' => $license_active,
                'renewal_sync' => false,
                'flexible_subscription' => false,
                'fixed_period_membership' => false,
                'shipping' => false,
                'store_credit' => false,
            ],
            'box' => [
                'nonce' => wp_create_nonce('wp_rest'),
                'apiUrl' => rest_url('arraysubs/v1/'),
                'currencySymbol' => html_entity_decode(get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8'),
                'uploadMaxMb' => max(1, (int) floor(wp_max_upload_size() / MB_IN_BYTES)),
                'flexibleSubscriptionAvailable' => (bool) apply_filters('arraysubs_flexible_subscription_available', false),
            ],
        ]);

        // A switched-off module's product type is not offered, and prepare()
        // rejects it because it is no longer listed.
        $type_modules = [
            'box' => 'subscription_box',
            'bundle' => 'subscription_bundle',
            'store_credit' => 'store_credit',
        ];
        $options['types'] = array_values(array_filter(
            (array) ($options['types'] ?? []),
            static fn($option) => !isset($type_modules[$option['value'] ?? ''])
                || arraysubs_is_module_enabled($type_modules[$option['value']])
        ));

        return $options;
    }

    public function createProduct(\WP_REST_Request $request)
    {
        $input = $request->get_json_params();
        if (!is_array($input) || strlen((string) $request->get_body()) > 262144) {
            return ProductSettings::error(__('The product details are invalid or too large.', 'arraysubs'));
        }
        $request_id = $input['request_id'] ?? '';
        if (!is_string($request_id) || !preg_match('/^[a-zA-Z0-9_-]{8,80}$/D', $request_id)) {
            return ProductSettings::error(__('The creation request is invalid. Reopen the product wizard and try again.', 'arraysubs'));
        }
        $key = hash('sha256', get_current_user_id() . ':' . $request_id);
        $fingerprint = hash('sha256', wp_json_encode($input));
        $existing = $this->findCreated($key, $fingerprint);
        if (null !== $existing) {
            return $existing;
        }

        try {
            $prepared = $this->prepare($input);
        } catch (\Throwable $error) {
            return ProductSettings::error(__('The product settings contain an invalid value.', 'arraysubs'));
        }
        if (is_wp_error($prepared)) {
            return $prepared;
        }
        // Reuse the shared expiring, ownership-aware lock for parallel retries.
        if (!ActionScheduler::acquireLock(self::HOOK_CREATE_PRODUCT, [$key])) {
            return new \WP_Error('arraysubs_quick_product_busy', __('This product is already being created. Try again shortly.', 'arraysubs'), ['status' => 409]);
        }
        $product_id = 0;
        try {
            $existing = $this->findCreated($key, $fingerprint);
            if (null !== $existing) {
                return $existing;
            }
            $class = \WC_Product_Factory::get_product_classname(0, $prepared['product_type']);
            $product = new $class();
            $product->set_name($prepared['title']);
            $product->set_description($prepared['description']);
            $product->set_status('draft');
            $product->set_catalog_visibility('visible');
            $product->set_virtual($prepared['virtual']);
            $product->set_sold_individually(!empty($prepared['sold_individually']));
            $product->set_regular_price($prepared['regular_price']);
            $product->set_sale_price($prepared['sale_price']);
            $product->set_price('' !== $prepared['sale_price'] ? $prepared['sale_price'] : $prepared['regular_price']);
            foreach ($prepared['meta'] as $key_name => $value) {
                $product->update_meta_data($key_name, $value);
            }
            $product->update_meta_data('_arraysubs_quick_creation_key', $key);
            $product->update_meta_data('_arraysubs_quick_creation_payload', $fingerprint);
            $product_id = $product->save();
            if (!$product_id) {
                throw new \RuntimeException('Product save failed.');
            }
            if (!empty($prepared['persist'])) {
                call_user_func($prepared['persist'], $product_id, $prepared['config']);
            }
            // Reload after owner persistence; its derived price/meta is canonical.
            $product = wc_get_product($product_id);
            if (!$product instanceof \WC_Product) {
                throw new \RuntimeException('Product reload failed.');
            }
            $product->set_status('publish');
            $product->save();
            wc_delete_product_transients($product_id);
            return $this->response($product_id, 201);
        } catch (\Throwable $error) {
            if ($product_id) {
                wp_delete_post($product_id, true);
            }
            return new \WP_Error('arraysubs_quick_product_failed', __('The product could not be created. Your details have been kept; please try again.', 'arraysubs'), ['status' => 500]);
        } finally {
            ActionScheduler::releaseLock(self::HOOK_CREATE_PRODUCT, [$key]);
        }
    }

    private function prepare(array $input)
    {
        foreach (['type', 'title', 'description'] as $key) {
            if (isset($input[$key]) && !is_string($input[$key])) {
                return ProductSettings::error(__('The product details contain an invalid value.', 'arraysubs'));
            }
        }
        $type = $input['type'] ?? 'simple';
        $options = $this->options();
        $selected = array_values(array_filter($options['types'], static fn($option) => $option['value'] === $type));
        if (empty($selected) || empty($selected[0]['available']) || !empty($selected[0]['requirements'])) {
            return ProductSettings::error(__('This product type is not currently available.', 'arraysubs'));
        }
        // The variable option opens a guide; variations belong in the WooCommerce editor.
        if ('variable' === $type) {
            return ProductSettings::error(__('Create variable subscriptions in the WooCommerce product editor.', 'arraysubs'));
        }
        $title = sanitize_text_field($input['title'] ?? '');
        if ('' === trim($title) || mb_strlen($title) > 200) {
            return ProductSettings::error(__('Enter a product title of up to 200 characters.', 'arraysubs'));
        }
        $settings = $input['settings'] ?? [];
        if (!is_array($settings) || (isset($input['config']) && !is_array($input['config']))) {
            return ProductSettings::error(__('The product settings are invalid.', 'arraysubs'));
        }
        foreach ($settings as $key => $value) {
            if ('_arraysubs_flexible_periods' === $key) {
                if (!is_array($value) || count($value) > 4 || count(array_filter($value, 'is_string')) !== count($value)) {
                    return ProductSettings::error(__('Choose valid flexible billing periods.', 'arraysubs'));
                }
            } elseif (!is_scalar($value) && null !== $value) {
                return ProductSettings::error(__('The product settings contain an invalid value.', 'arraysubs'));
            }
        }
        $prepared = [
            'title' => $title,
            'description' => wp_kses_post($input['description'] ?? ''),
            'virtual' => ProductSettings::checked($input['virtual'] ?? false),
            'product_type' => 'simple',
            'regular_price' => '',
            'sale_price' => '',
            'meta' => [],
        ];
        if ('simple' === $type) {
            $prepared['meta'] = ProductSettings::simple($settings);
            if (is_wp_error($prepared['meta'])) {
                return $prepared['meta'];
            }
            $prices = $this->prices($input);
            if (is_wp_error($prices)) {
                return $prices;
            }
            $prepared = array_merge($prepared, $prices);
        } elseif ('box' === $type) {
            $config = BoxConfig::sanitizeConfig($input['config'] ?? []);
            $labels_valid = BoxConfig::validateLabels($config);
            if (is_wp_error($labels_valid)) {
                $labels_valid->add_data(['status' => 400]);
                return $labels_valid;
            }
            $valid = BoxConfig::validateAvailability(0, $config);
            if (is_wp_error($valid)) {
                $valid->add_data(['status' => 400]);
                return $valid;
            }
            // A text-only builder cannot produce a purchasable subscription.
            $has_products = false;
            foreach ($config['steps'] as $step) {
                foreach ($step['elements'] as $element) {
                    if (in_array($element['type'], ['product', 'categories'], true)
                        && !empty(BoxConfig::getSelectableChildIds($element, $config['schedule']))) {
                        $has_products = true;
                    }
                }
            }
            if (!$has_products) {
                return ProductSettings::error(__('Add an available product to the subscription box.', 'arraysubs'));
            }
            $prepared['product_type'] = BoxConfig::PRODUCT_TYPE;
            $prepared['config'] = $config;
            $prepared['persist'] = [ProductType::class, 'saveConfiguration'];
        } elseif ('store_credit' === $type) {
            $prices = $this->prices($input);
            if (is_wp_error($prices)) {
                return $prices;
            }
            $prepared = array_merge($prepared, $prices);
        }

        return apply_filters('arraysubs_quick_product_prepare', $prepared, $input, $options);
    }

    private function prices(array $input)
    {
        $regular = ProductSettings::decimal($input['regular_price'] ?? '');
        $sale = ProductSettings::decimal($input['sale_price'] ?? '', true);
        if (is_wp_error($regular) || (float) $regular <= 0) {
            return ProductSettings::error(__('Enter a regular price greater than zero.', 'arraysubs'));
        }
        if (is_wp_error($sale) || ('' !== $sale && ((float) $sale <= 0 || (float) $sale >= (float) $regular))) {
            return ProductSettings::error(__('The sale price must be greater than zero and lower than the regular price.', 'arraysubs'));
        }
        return ['regular_price' => $regular, 'sale_price' => $sale];
    }

    private function findCreated(string $key, string $fingerprint)
    {
        $ids = get_posts([
            'post_type' => 'product', 'post_status' => 'publish', 'fields' => 'ids',
            'posts_per_page' => 1, 'meta_key' => '_arraysubs_quick_creation_key', 'meta_value' => $key,
        ]);
        if (empty($ids)) {
            return null;
        }
        if (!hash_equals((string) get_post_meta($ids[0], '_arraysubs_quick_creation_payload', true), $fingerprint)) {
            return new \WP_Error('arraysubs_quick_product_duplicate', __('This request already created a product with different details. Reopen the wizard to create another.', 'arraysubs'), ['status' => 409]);
        }
        return $this->response((int) $ids[0]);
    }

    private function response(int $product_id, int $status = 200): \WP_REST_Response
    {
        return arraysubs_rest_response([
            'id' => $product_id,
            'title' => get_the_title($product_id),
            'product_url' => get_permalink($product_id),
            'edit_url' => get_edit_post_link($product_id, 'raw'),
            'member_access_url' => admin_url('admin.php?page=arraysubs-mainadmin#/members-access'),
        ], $status);
    }
}
