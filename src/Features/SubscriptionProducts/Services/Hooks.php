<?php

/**
 * Subscription Products Hooks
 *
 * @package ArraySubs\Features\SubscriptionProducts\Services
 */

namespace ArraySubs\Features\SubscriptionProducts\Services;

use ArraySubs\Supports\Config;
use ArraySubs\Supports\StorefrontTemplate;

defined('ABSPATH') || exit;

/**
 * WordPress hooks for subscription product functionality
 */
class Hooks
{
    /**
     * Hidden order-item meta containing the subscription rows shown in emails.
     *
     * @var string
     */
    public const ORDER_ITEM_EMAIL_DATA_META = '_arraysubs_subscription_email_item_data';

    /**
     * Enable auto-loading
     *
     * @var bool
     */
    public static $loadable = true;

    /**
     * Product IDs whose validation errors were already added this request.
     *
     * @var array<int,bool>
     */
    private array $reported_product_validation_errors = [];

    /**
     * Product IDs whose supplemental terms were already rendered this request.
     *
     * @var array<int,bool>
     */
    private array $rendered_subscription_info = [];

    /**
     * Resolve the current single-product object without trusting the global blindly.
     *
     * @return \WC_Product|null
     */
    private function getCurrentProduct(): ?\WC_Product
    {
        global $product;

        if ($product instanceof \WC_Product) {
            return $product;
        }

        if (!function_exists('is_product') || !is_product() || !function_exists('wc_get_product')) {
            return null;
        }

        $product_id = (int) get_queried_object_id();

        if ($product_id <= 0) {
            return null;
        }

        $queried_product = wc_get_product($product_id);

        return $queried_product instanceof \WC_Product ? $queried_product : null;
    }

    /**
     * Constructor
     */
    public function __construct()
    {
        // Product data tabs (Simple products)
        add_filter('woocommerce_product_data_tabs', [$this, 'addSubscriptionTab'], 10, 1);
        add_action('woocommerce_product_data_panels', [$this, 'addSubscriptionPanel']);

        // Add subscription checkbox to product type options header (next to Virtual/Downloadable)
        add_filter('product_type_options', [$this, 'addSubscriptionTypeOption'], 10, 1);

        // Variable product settings
        add_action('woocommerce_product_after_variable_attributes', [$this, 'addVariationFields'], 10, 3);

        // Save product meta. The guard runs before WooCommerce's own save at
        // priority 10 so it can still veto the posted product type.
        add_action('woocommerce_process_product_meta', [$this, 'guardBlockedProductTypeChange'], 1, 1);
        add_action('woocommerce_process_product_meta', [$this, 'saveProductMeta'], 10, 1);
        add_action('woocommerce_process_product_meta', [$this, 'clearUnsupportedProductMeta'], 20, 1);
        add_action('woocommerce_save_product_variation', [$this, 'saveVariationMeta'], 10, 2);

        // Variations get the same rules as a simple product; WooCommerce hands
        // us the object before it is persisted so invalid prices never land.
        add_action('woocommerce_admin_process_variation_object', [$this, 'validateVariation'], 5, 2);

        // Replay a blocked save's values into the reloaded product editor.
        add_action('load-post.php', [$this, 'replayBlockedProductValues']);

        // Same for the Variations tab, which reloads over AJAX. Priority 0:
        // WooCommerce builds the variation objects the price fields render
        // from as soon as its own handler starts.
        add_action('wp_ajax_woocommerce_load_variations', [$this, 'replayBlockedVariationValues'], 0);

        // Admin products list indicator
        add_action('manage_product_posts_custom_column', [$this, 'renderProductListSubscriptionIndicator'], 20, 2);
        add_action('manage_product_posts_custom_column', [$this, 'renderProductListSubscriptionPriceInfo'], 15, 2);

        // Frontend display - Product page
        add_action('woocommerce_single_product_summary', [$this, 'displaySubscriptionInfo'], 11);
        add_filter('woocommerce_get_price_html', [$this, 'subscriptionPriceHtml'], 20, 2);
        add_filter('render_block_woocommerce/product-price', [$this, 'appendSubscriptionInfoToPriceBlock'], 10, 3);

        // Add subscription data to variation JSON for frontend display
        add_filter('woocommerce_available_variation', [$this, 'addVariationSubscriptionData'], 10, 3);

        // Enqueue frontend scripts for variable products
        add_action('wp_enqueue_scripts', [$this, 'enqueueVariableProductScripts']);
        add_action('wp_enqueue_scripts', [$this, 'enqueueCartCheckoutStyles']);

        // Line-item subscription details, shown under the product name
        add_filter('woocommerce_get_item_data', [$this, 'cartItemData'], 20, 2);
        add_action('woocommerce_checkout_create_order_line_item', [$this, 'addOrderItemEmailData'], 20, 4);

        // Mini-cart / Widget cart display
        add_filter('woocommerce_mini_cart_item_class', [$this, 'miniCartItemClass'], 10, 3);

        // Price the cart before a classic mini-cart renders: an AJAX fragments
        // refresh restores the cart from the session without calculating it.
        add_action('woocommerce_before_mini_cart', [$this, 'calculateTotalsBeforeMiniCart'], 1);

        // Display fees and total in mini-cart using multiple hooks to ensure visibility
        add_action('woocommerce_widget_shopping_cart_total', [$this, 'displayWidgetCartFees'], 20);
        add_action('woocommerce_widget_shopping_cart_before_buttons', [$this, 'displayWidgetCartFees'], 10);

        // Order items display
        add_filter('woocommerce_order_item_name', [$this, 'orderItemName'], 10, 2);

        // Add signup fee to cart - runs on all cart calculations including AJAX
        add_action('woocommerce_cart_calculate_fees', [$this, 'addSignupFeeToCart'], 20, 1);

        // Force cart fragments refresh when subscription product added
        add_filter('woocommerce_add_to_cart_fragments', [$this, 'addCartFragments'], 10, 1);

        // Ensure fees are recalculated on checkout AJAX updates
        add_action('woocommerce_before_calculate_totals', [$this, 'beforeCalculateTotals'], 10, 1);

        // Button text
        add_filter('woocommerce_product_single_add_to_cart_text', [$this, 'addToCartButtonText'], 10, 2);
        add_filter('woocommerce_product_add_to_cart_text', [$this, 'addToCartButtonText'], 10, 2);

        // Validation
        add_filter('wp_insert_post_data', [$this, 'preserveProductStatusForInvalidSubscriptionSave'], 10, 2);
        add_filter('woocommerce_admin_process_product_object', [$this, 'validateProduct'], 10, 1);
    }

    /**
     * Render product row indicators below the product title in the products list.
     *
     * @param string $column_name Column name.
     * @param int    $post_id     Product post ID.
     * @return void
     */
    public function renderProductListSubscriptionIndicator(string $column_name, int $post_id): void
    {
        if ('name' !== $column_name || $post_id <= 0) {
            return;
        }

        if (!function_exists('wc_get_product') || !function_exists('wc_get_product_types')) {
            return;
        }

        $product = wc_get_product($post_id);

        if (!$product instanceof \WC_Product) {
            return;
        }

        $tags = [];
        $product_type = (string) $product->get_type();
        $product_types = wc_get_product_types();

        if ('' !== $product_type) {
            $tags[] = [
                'class' => 'arraysubs-product-list-indicator__tag arraysubs-product-list-indicator__tag--type',
                'label' => $product_types[$product_type] ?? ucwords(str_replace(['-', '_'], ' ', $product_type)),
            ];
        }

        $is_subscription = function_exists('arraysubs_is_subscription_product') && arraysubs_is_subscription_product($post_id);

        if ($is_subscription) {
            $tags[] = [
                'class' => 'arraysubs-product-list-indicator__tag arraysubs-product-list-indicator__tag--subscription',
                'label' => __('Subscription', 'arraysubs'),
            ];

            $has_trial = false;

            if ($product->is_type('variable')) {
                foreach ($product->get_children() as $variation_id) {
                    if ((int) get_post_meta($variation_id, '_trial_length', true) > 0) {
                        $has_trial = true;
                        break;
                    }
                }
            } elseif (function_exists('arraysubs_get_product_subscription_data')) {
                $sub_data = arraysubs_get_product_subscription_data($post_id);
                $has_trial = $sub_data && (int) ($sub_data['trial_length'] ?? 0) > 0;
            }

            if ($has_trial) {
                $tags[] = [
                    'class' => 'arraysubs-product-list-indicator__tag arraysubs-product-list-indicator__tag--trial',
                    'label' => __('Trial', 'arraysubs'),
                ];
            }
        }

        if (empty($tags)) {
            return;
        }

        echo '<div class="arraysubs-product-list-indicator">';

        foreach ($tags as $tag) {
            echo '<span class="' . esc_attr($tag['class']) . '">' . esc_html($tag['label']) . '</span>';
        }

        echo '</div>';
    }

    /**
     * Render subscription pricing details in the product price column.
     *
     * @param string $column_name Column name.
     * @param int    $post_id     Product post ID.
     * @return void
     */
    public function renderProductListSubscriptionPriceInfo(string $column_name, int $post_id): void
    {
        if ('price' !== $column_name || $post_id <= 0) {
            return;
        }

        if (!function_exists('wc_get_product') || !function_exists('arraysubs_is_subscription_product')) {
            return;
        }

        $product = wc_get_product($post_id);

        if (!$product instanceof \WC_Product || !arraysubs_is_subscription_product($post_id)) {
            return;
        }

        echo AdminPricing::detailsHtml($product); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- shared formatter escapes all pricing details.
    }

    /**
     * Add Subscription checkbox to product type options header
     *
     * Adds the "Subscription" checkbox next to Virtual/Downloadable in the product data header.
     *
     * @param array $options Product type options
     * @return array Modified options
     */
    public function addSubscriptionTypeOption(array $options): array
    {
        $options['is_subscription'] = [
            'id'            => '_is_subscription',
            'wrapper_class' => 'show_if_simple show_if_variable',
            'label'         => __('Subscription [AS]', 'arraysubs'),
            'description'   => __('Enable subscription for this product', 'arraysubs'),
            'default'       => 'no',
        ];

        return $options;
    }

    /**
     * Add Subscription tab to product data tabs
     *
     * @param array $tabs Product data tabs
     * @return array Modified tabs
     */
    public function addSubscriptionTab(array $tabs): array
    {
        $tabs['arraysubs'] = [
            'label'    => __('Subscription Billings [AS]', 'arraysubs'),
            'target'   => 'arraysubs_product_data',
            'class'    => ['show_if_simple'],
            'priority' => 25, // Before Advanced tab (30)
        ];

        return $tabs;
    }

    /**
     * Add Subscription panel content
     */
    public function addSubscriptionPanel(): void
    {
        global $post;
        include dirname(__DIR__) . '/views/simple-product-fields.php';
    }

    /**
     * Add subscription fields to variations
     *
     * @param int      $loop           Variation loop index
     * @param array    $variation_data Variation data
     * @param \WP_Post $variation      Variation post object
     */
    public function addVariationFields(int $loop, array $variation_data, \WP_Post $variation): void
    {
        $arraysubs_variation_id = $variation->ID;

        // The Variations tab saves over AJAX and re-renders straight after.
        // `replayBlockedVariationValues()` has already put the refused values
        // back; this only needs the messages that go with them (the snapshot is
        // memoized, so reading it again is free).
        $arraysubs_variation_errors = BlockedSaveState::consume((int) $arraysubs_variation_id)['errors'];

        include dirname(__DIR__) . '/views/variation-fields.php';
    }

    /** Clear hidden subscription fields after both core and Pro product savers. */
    public function clearUnsupportedProductMeta(int $post_id): void
    {
        if (!isset($_POST['woocommerce_meta_nonce'])
            || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['woocommerce_meta_nonce'])), 'woocommerce_save_data')
            || !current_user_can('edit_post', $post_id)) {
            return;
        }

        $type = sanitize_key(wp_unslash($_POST['product-type'] ?? ''));
        if (!in_array($type, ['grouped', 'external'], true)) {
            return;
        }

        // Reuse the core/Pro subscription panel registry, keeping ordinary prices.
        foreach (array_diff(BlockedSaveState::fieldKeys(), ['_regular_price', '_sale_price']) as $key) {
            delete_post_meta($post_id, $key);
        }
    }

    /**
     * Save product meta for simple products.
     *
     * @param int $post_id Product post ID.
     */
    public function saveProductMeta(int $post_id): void
    {
        // Verify nonce
        if (!isset($_POST['woocommerce_meta_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['woocommerce_meta_nonce'])), 'woocommerce_save_data')) {
            return;
        }

        /**
         * Allow custom product types (e.g. Subscription Box) to take
         * ownership of the subscription engine meta. When skipped, this
         * saver neither writes nor deletes any subscription fields.
         *
         * @param bool $skip    Whether to skip the core subscription save.
         * @param int  $post_id Product ID.
         */
        if (apply_filters('arraysubs_skip_subscription_product_save', false, $post_id)) {
            return;
        }

        $validation_errors = $this->getPostedSubscriptionProductValidationErrors(null, $post_id);
        if (!empty($validation_errors)) {
            BlockedSaveState::block($post_id, $validation_errors);
            BlockedSaveState::captureProduct($post_id);
            $this->addProductValidationErrors($post_id, $validation_errors);
            return;
        }

        // Save subscription fields
        // Note: _subscription_price is removed as we use product's regular/sale price
        $fields = [
            '_is_subscription'                   => 'sanitize_text_field',
            '_subscription_period'               => 'sanitize_text_field',
            '_subscription_interval'             => 'absint',
            '_subscription_length'               => 'absint',
            '_trial_length'                      => 'absint',
            '_trial_period'                      => 'sanitize_text_field',
            '_signup_fee'                        => 'floatval',
            '_enable_renewal_price'              => 'sanitize_text_field',
            '_renewal_price'                     => 'floatval',
            '_renewal_price_after'               => 'absint',
        ];

        if (!\ArraySubs\Features\MainAdmin\REST\LicenseController::status()) {
            unset($fields['_enable_renewal_price'], $fields['_renewal_price'], $fields['_renewal_price_after']);
        }

        // Shipping settings only when pro shipping module is active
        if (function_exists('arraysubs_has_module') && arraysubs_has_module('SubscriptionShipping') === 1) {
            $fields['_arraysubs_shipping_type']             = 'sanitize_text_field';
            $fields['_arraysubs_initial_shipping_override'] = 'floatval';
            $fields['_arraysubs_renewal_shipping_override'] = 'floatval';
        }

        $old_values = [];
        foreach (array_keys($fields) as $key) {
            $old_values[$key] = get_post_meta($post_id, $key, true);
        }

        // Checkbox fields that need value normalization (header checkboxes post 'on', panel ones post 'yes')
        $checkbox_fields = ['_is_subscription', '_enable_renewal_price'];

        foreach ($fields as $key => $sanitize_callback) {
            if (isset($_POST[$key])) {
                if (in_array($key, $checkbox_fields, true)) {
                    // Normalize checkbox value to 'yes' regardless of posted value ('on' or 'yes')
                    $value = 'yes';
                } else {
                    $raw_value = sanitize_text_field(wp_unslash($_POST[$key]));
                    $value = call_user_func($sanitize_callback, $raw_value);
                }
                update_post_meta($post_id, $key, $value);
            } else {
                // Delete meta if not set (for checkboxes)
                delete_post_meta($post_id, $key);
            }
        }

        // Safety: lifetime deals have no recurring cycle or finite billing length.
        $this->normalizeLifetimeMeta($post_id);

        // For variable products: sync _is_subscription to all variations
        $product = wc_get_product($post_id);
        if ($product && $product->is_type('variable')) {
            $is_subscription = isset($_POST['_is_subscription']) ? 'yes' : '';
            $variations = $product->get_children();
            foreach ($variations as $variation_id) {
                if ($is_subscription === 'yes') {
                    update_post_meta($variation_id, '_is_subscription', 'yes');
                } else {
                    delete_post_meta($variation_id, '_is_subscription');
                }
            }
        }

        $audit_changes = $this->getChangedProductAuditChanges($post_id, $old_values, $fields);
        $changed_fields = array_map(static fn(array $change): string => $change['label'], $audit_changes);

        if (!empty($changed_fields) && function_exists('arraysubs_add_global_note')) {
            $product = wc_get_product($post_id);
            $product_name = $product ? arraysubs_get_subscription_product_name($product) : '#' . $post_id;
            $actor_id = get_current_user_id();

            arraysubs_add_global_note(
                sprintf(
                    /* translators: 1: product ID, 2: product name, 3: changed field labels. */
                    __('Product #%1$d settings updated for %2$s: %3$s.', 'arraysubs'),
                    $post_id,
                    esc_html($product_name),
                    esc_html(implode(', ', $changed_fields))
                ),
                'private',
                $actor_id > 0 ? $actor_id : 0,
                $audit_changes,
                'product'
            );
        }
    }

    /**
     * Save variation meta
     *
     * @param int $variation_id Variation post ID
     * @param int $loop         Loop index
     */
    public function saveVariationMeta(int $variation_id, int $loop): void
    {
        // Verify WooCommerce nonce (regular save or AJAX save)
        $nonce_verified = false;
        if (
            isset($_POST['woocommerce_meta_nonce'])
            && wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['woocommerce_meta_nonce'])), 'woocommerce_save_data')
        ) {
            $nonce_verified = true;
        }
        if (
            !$nonce_verified && isset($_POST['security'])
            && wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['security'])), 'save-variations')
        ) {
            $nonce_verified = true;
        }
        if (!$nonce_verified) {
            return;
        }

        // Validation already refused this row — writing here would persist the
        // exact settings the merchant was told were rejected.
        if (BlockedSaveState::isBlocked($variation_id)) {
            return;
        }

        // Note: _subscription_price is removed as we use variation's regular/sale price
        $fields = [
            '_is_subscription'                     => 'sanitize_text_field',
            '_subscription_period'                 => 'sanitize_text_field',
            '_subscription_interval'               => 'absint',
            '_subscription_length'                 => 'absint',
            '_trial_length'                        => 'absint',
            '_trial_period'                        => 'sanitize_text_field',
            '_signup_fee'                          => 'floatval',
            '_enable_renewal_price'                => 'sanitize_text_field',
            '_renewal_price'                       => 'floatval',
            '_renewal_price_after'                 => 'absint',
        ];

        if (!\ArraySubs\Features\MainAdmin\REST\LicenseController::status()) {
            unset($fields['_enable_renewal_price'], $fields['_renewal_price'], $fields['_renewal_price_after']);
        }

        // Shipping settings only when pro shipping module is active
        if (function_exists('arraysubs_has_module') && arraysubs_has_module('SubscriptionShipping') === 1) {
            $fields['_arraysubs_shipping_type']             = 'sanitize_text_field';
            $fields['_arraysubs_initial_shipping_override'] = 'floatval';
            $fields['_arraysubs_renewal_shipping_override'] = 'floatval';
        }

        $old_values = [];
        foreach (array_keys($fields) as $key) {
            $old_values[$key] = get_post_meta($variation_id, $key, true);
        }

        foreach ($fields as $key => $sanitize_callback) {
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized via callback below
            if (isset($_POST[$key][$loop])) {
                // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized via callback
                $value = call_user_func($sanitize_callback, wp_unslash($_POST[$key][$loop]));
                update_post_meta($variation_id, $key, $value);
            } else {
                delete_post_meta($variation_id, $key);
            }
        }

        // Safety: lifetime deals have no recurring cycle or finite billing length.
        $this->normalizeLifetimeMeta($variation_id);

        $audit_changes = $this->getChangedProductAuditChanges($variation_id, $old_values, $fields);
        $changed_fields = array_map(static fn(array $change): string => $change['label'], $audit_changes);

        if (!empty($changed_fields) && function_exists('arraysubs_add_global_note')) {
            $product = wc_get_product($variation_id);
            $product_name = $product ? arraysubs_get_subscription_product_name($product) : '#' . $variation_id;
            $actor_id = get_current_user_id();

            arraysubs_add_global_note(
                sprintf(
                    /* translators: 1: variation ID, 2: variation name, 3: changed field labels. */
                    __('Product variation #%1$d settings updated for %2$s: %3$s.', 'arraysubs'),
                    $variation_id,
                    esc_html($product_name),
                    esc_html(implode(', ', $changed_fields))
                ),
                'private',
                $actor_id > 0 ? $actor_id : 0,
                $audit_changes,
                'product'
            );
        }
    }

    /**
     * Neutralize the settings a Lifetime Deal cannot have.
     *
     * A lifetime deal is charged once and never renews, so a billing interval,
     * a finite length, a trial and a different renewal price are all
     * meaningless for it. The editor hides those controls, and this makes the
     * stored data match what the merchant is shown.
     *
     * @param int $object_id Product or variation ID.
     * @return void
     */
    private function normalizeLifetimeMeta(int $object_id): void
    {
        if (get_post_meta($object_id, '_subscription_period', true) !== 'lifetime') {
            return;
        }

        update_post_meta($object_id, '_subscription_interval', 1);
        update_post_meta($object_id, '_subscription_length', 0);
        update_post_meta($object_id, '_trial_length', 0);

        delete_post_meta($object_id, '_enable_renewal_price');
        delete_post_meta($object_id, '_renewal_price');
        delete_post_meta($object_id, '_renewal_price_after');
    }

    /**
     * Build structured changed product field entries for audit notes.
     *
     * @param int   $post_id    Product or variation ID.
     * @param array $old_values Previous values.
     * @param array $fields     Supported field list.
     * @return array<int, array<string, string>>
     */
    private function getChangedProductAuditChanges(int $post_id, array $old_values, array $fields): array
    {
        $config = [
            '_is_subscription' => ['label' => __('Subscription enabled', 'arraysubs'), 'context' => 'toggle'],
            '_subscription_period' => ['label' => __('Billing period', 'arraysubs')],
            '_subscription_interval' => ['label' => __('Billing interval', 'arraysubs')],
            '_subscription_length' => ['label' => __('Subscription length', 'arraysubs')],
            '_trial_length' => ['label' => __('Trial length', 'arraysubs')],
            '_trial_period' => ['label' => __('Trial period', 'arraysubs')],
            '_signup_fee' => ['label' => __('Signup fee', 'arraysubs'), 'context' => 'money'],
            '_enable_renewal_price' => ['label' => __('Different renewal price toggle', 'arraysubs'), 'context' => 'toggle'],
            '_renewal_price' => ['label' => __('Different renewal price', 'arraysubs'), 'context' => 'money'],
            '_renewal_price_after' => ['label' => __('Different renewal price after', 'arraysubs')],
            '_arraysubs_shipping_type' => ['label' => __('Shipping type', 'arraysubs')],
            '_arraysubs_initial_shipping_override' => ['label' => __('Initial shipping override', 'arraysubs'), 'context' => 'money'],
            '_arraysubs_renewal_shipping_override' => ['label' => __('Renewal shipping override', 'arraysubs'), 'context' => 'money'],
        ];

        $changes = [];

        foreach (array_keys($fields) as $key) {
            $old_value = $old_values[$key] ?? '';
            $new_value = get_post_meta($post_id, $key, true);

            if ((string) $old_value !== (string) $new_value) {
                $field_config = $config[$key] ?? ['label' => $key, 'context' => 'text'];
                $context = $field_config['context'] ?? 'text';

                if ($context === 'toggle') {
                    $old_display = arraysubs_format_audit_value((string) $old_value === 'yes');
                    $new_display = arraysubs_format_audit_value((string) $new_value === 'yes');
                } elseif ($context === 'money') {
                    $old_display = arraysubs_format_audit_value($old_value, 'money');
                    $new_display = arraysubs_format_audit_value($new_value, 'money');
                } else {
                    $old_display = arraysubs_format_audit_value($old_value);
                    $new_display = arraysubs_format_audit_value($new_value);
                }

                $changes[] = arraysubs_create_audit_change_entry(
                    $field_config['label'],
                    $old_display,
                    $new_display
                );
            }
        }

        return $changes;
    }

    /**
     * Display subscription info on product page
     * Handles both simple products (static display) and variable products (container for JS)
     */
    public function displaySubscriptionInfo(): void
    {
        $product = $this->getCurrentProduct();

        if (!$product instanceof \WC_Product) {
            return;
        }

        echo $this->getSubscriptionInfoHtml($product); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Included views escape their output.
    }

    /**
     * Append supplemental subscription terms to WooCommerce's Product Price block.
     *
     * Classic templates use woocommerce_single_product_summary above. Block
     * themes render the price through this dynamic block instead.
     *
     * @param string   $block_content Rendered Product Price block.
     * @param array    $parsed_block  Parsed block data.
     * @param \WP_Block $block         Block instance containing product context.
     * @return string
     */
    public function appendSubscriptionInfoToPriceBlock(string $block_content, array $parsed_block, $block): string
    {
        if (!function_exists('is_product') || !is_product() || !function_exists('wc_get_product')) {
            return $block_content;
        }

        $queried_product_id = (int) get_queried_object_id();
        $context_product_id = $block instanceof \WP_Block
            ? (int) ($block->context['postId'] ?? 0)
            : 0;

        if ($queried_product_id <= 0 || ($context_product_id > 0 && $context_product_id !== $queried_product_id)) {
            return $block_content;
        }

        $product = wc_get_product($context_product_id ?: $queried_product_id);

        if (!$product instanceof \WC_Product) {
            return $block_content;
        }

        return $block_content . $this->getSubscriptionInfoHtml($product);
    }

    /**
     * Build the supplemental subscription terms shared by classic and block themes.
     *
     * @param \WC_Product $product Product being rendered.
     * @return string
     */
    private function getSubscriptionInfoHtml(\WC_Product $product): string
    {
        $product_id = (int) $product->get_id();

        if ($product_id <= 0 || isset($this->rendered_subscription_info[$product_id])) {
            return '';
        }

        ob_start();

        // For variable products with subscription variations
        if ($product->is_type('variable') && arraysubs_has_subscription_variations($product)) {
            include StorefrontTemplate::locate('subscription-products/variable-product-subscription-info.php', dirname(__DIR__) . '/views/variable-product-subscription-info.php');
        } elseif (
            $product->is_type('simple')
            && get_post_meta($product_id, '_is_subscription', true) === 'yes'
        ) {
            include StorefrontTemplate::locate('subscription-products/product-subscription-info.php', dirname(__DIR__) . '/views/product-subscription-info.php');
        }

        $html = (string) ob_get_clean();

        if (trim($html) !== '') {
            $this->rendered_subscription_info[$product_id] = true;
        }

        return $html;
    }

    /**
     * Add compact billing suffixes to subscription product prices.
     *
     * @param string      $price_html Existing WooCommerce price HTML.
     * @param \WC_Product $product    Product object.
     * @return string
     */
    public function subscriptionPriceHtml(string $price_html, \WC_Product $product): string
    {
        if (
            !function_exists('arraysubs_is_subscription_product')
            || !function_exists('arraysubs_get_product_subscription_data')
            || !function_exists('arraysubs_get_billing_price_suffix')
            || !($product instanceof \WC_Product)
        ) {
            return $price_html;
        }

        // A variable parent shows a price range before a variation is chosen.
        // Its own subscription meta describes nothing the customer can buy, so
        // the suffix comes from the variations themselves — and only when they
        // agree, because "$15.00 – $25.00 / month" would be a lie otherwise.
        if ($product->is_type('variable')) {
            $schedule = $this->getVariableSubscriptionSuffix($product);

            if ($schedule === '' || trim($price_html) === '') {
                return $price_html;
            }

            return $price_html . ' <span class="arraysubs-subscription-price-suffix">/ ' . esc_html($schedule) . '</span>';
        }

        if (
            !$product->is_type(['simple', 'variation'])
            || !arraysubs_is_subscription_product($product)
        ) {
            return $price_html;
        }

        $data = arraysubs_get_product_subscription_data($product);

        if (!$data) {
            return $price_html;
        }

        if (trim($price_html) === '') {
            $price_html = wc_price((float) ($data['price'] ?? 0));
        }

        if (($data['period'] ?? '') === 'lifetime' || trim($price_html) === '') {
            return $price_html;
        }

        $schedule = arraysubs_get_billing_price_suffix((int) $data['interval'], (string) $data['period']);

        return $price_html . ' <span class="arraysubs-subscription-price-suffix">/ ' . esc_html($schedule) . '</span>';
    }

    /**
     * Shared billing suffix for a variable product's subscription variations.
     *
     * Returns an empty string when the product has no subscription variations,
     * when they do not all bill on the same schedule, or when that schedule is
     * a lifetime deal (which has no recurring suffix).
     *
     * @param \WC_Product $product Variable product.
     * @return string
     */
    private function getVariableSubscriptionSuffix(\WC_Product $product): string
    {
        static $cache = [];

        $product_id = (int) $product->get_id();

        if (isset($cache[$product_id])) {
            return $cache[$product_id];
        }

        $schedule = '';
        $signature = null;

        foreach ($product->get_children() as $variation_id) {
            $variation_id = (int) $variation_id;

            if ($variation_id <= 0 || get_post_meta($variation_id, '_is_subscription', true) !== 'yes') {
                continue;
            }

            $period = (string) (get_post_meta($variation_id, '_subscription_period', true) ?: 'month');
            $interval = (int) (get_post_meta($variation_id, '_subscription_interval', true) ?: 1);
            $current = $period . '|' . $interval;

            if ($signature === null) {
                $signature = $current;
                $schedule = $period === 'lifetime'
                    ? ''
                    : arraysubs_get_billing_price_suffix($interval, $period);
                continue;
            }

            if ($signature !== $current) {
                $schedule = '';
                break;
            }
        }

        $cache[$product_id] = $schedule;

        return $schedule;
    }

    /**
     * Add subscription data to variation JSON for frontend display
     *
     * @param array                 $variation_data Variation data array
     * @param \WC_Product_Variable  $product        Parent variable product
     * @param \WC_Product_Variation $variation     Variation product
     * @return array Modified variation data
     */
    public function addVariationSubscriptionData(array $variation_data, $product, $variation): array
    {
        $variation_id = $variation->get_id();
        $is_subscription = get_post_meta($variation_id, '_is_subscription', true);

        if ($is_subscription === 'yes') {
            $data = arraysubs_get_product_subscription_data($variation_id);

            if ($data) {
                $billing_schedule = arraysubs_get_billing_schedule_string($data['interval'], $data['period']);

                $variation_data['arraysubs_is_subscription'] = true;
                $variation_data['arraysubs_data'] = [
                    'period'                        => $data['period'],
                    'interval'                      => $data['interval'],
                    'length'                        => $data['length'],
                    'show_configured_length'        => arraysubs_should_show_configured_subscription_length($variation),
                    'billing_schedule'              => $billing_schedule,
                    'trial_length'                  => $data['trial_length'],
                    'trial_period'                  => $data['trial_period'],
                    'signup_fee'                    => $data['signup_fee'],
                    'signup_fee_html'               => $data['signup_fee'] > 0 ? wc_price($data['signup_fee']) : '',
                    'enable_different_renewal_price' => $data['enable_different_renewal_price'],
                    'different_renewal_price'       => $data['different_renewal_price'],
                    'different_renewal_price_html'  => $data['different_renewal_price'] ? wc_price($data['different_renewal_price']) : '',
                    'different_renewal_price_after' => $data['different_renewal_price_after'],
                    'trial_downgrade'               => $this->getVariationTrialDowngradeData($data),
                ];
            }
        } else {
            $variation_data['arraysubs_is_subscription'] = false;
        }

        return $variation_data;
    }

    /**
     * Variation JSON for a trial that changes to its downgrade plan when it
     * ends: the plan's name and price, and its own length, which the
     * subscription takes at the change.
     *
     * @param array $data Variation subscription data.
     * @return array|null Null when the trial is charged as usual.
     */
    private function getVariationTrialDowngradeData(array $data): ?array
    {
        $target = CartSummary::trialDowngradeTarget($data);
        $target_data = $target instanceof \WC_Product ? arraysubs_get_product_subscription_data($target) : null;

        if (!$target instanceof \WC_Product || !is_array($target_data)) {
            return null;
        }

        return [
            'plan_html'              => CartSummary::planWithTerms($target),
            'period'                 => $target_data['period'],
            'interval'               => $target_data['interval'],
            'length'                 => $target_data['length'],
            'show_configured_length' => arraysubs_should_show_configured_subscription_length($target),
        ];
    }

    /**
     * Enqueue frontend scripts for variable subscription products
     */
    public function enqueueVariableProductScripts(): void
    {
        if (!function_exists('is_product') || !is_product()) {
            return;
        }

        $product = $this->getCurrentProduct();

        if (!$product instanceof \WC_Product || !$product->is_type('variable')) {
            return;
        }

        // Only enqueue if this variable product has subscription variations
        if (!arraysubs_has_subscription_variations($product)) {
            return;
        }

        $asset_file = Config::get('plugin.public_path') . 'build/subscription-variable-product.asset.php';
        $asset = file_exists($asset_file)
            ? require $asset_file
            : ['dependencies' => ['jquery'], 'version' => ARRAYSUBS_VERSION];

        $dependencies = array_unique(array_merge($asset['dependencies'], ['jquery', 'wc-add-to-cart-variation']));

        wp_enqueue_script(
            'arraysubs-subscription-variable-product',
            Config::get('plugin.public_url') . 'build/subscription-variable-product.js',
            $dependencies,
            $asset['version'],
            true
        );

        $arraysubs_variable_product_data = [
            'i18n' => [
                /* translators: %1$s renewal price html, %2$s billing schedule text, %3$d payment count */
                'renewalAfterN' => __('Renews at %1$s %2$s after %3$d payments.', 'arraysubs'),
                /* translators: %1$s renewal price html, %2$s billing schedule text */
                'renewalAfterFirst' => __('Then %1$s %2$s.', 'arraysubs'),
                /* translators: %1$s signup fee html */
                'signupFee' => __('+ %1$s signup fee', 'arraysubs'),
                /* translators: %1$d trial length, %2$s trial period */
                'trialInfo' => __('Includes %1$d-%2$s free trial', 'arraysubs'),
                /* translators: %1$d trial length, %2$s trial period, %3$s plan the subscription changes to when the trial ends, with its price, such as "Basic ($5.00 every month)" */
                'trialDowngradeInfo' => __('Includes %1$d-%2$s free trial, then changes to %3$s', 'arraysubs'),
                /* translators: %1$d total periods, %2$s period unit */
                'subscriptionLength' => __('Subscription length: %1$d %2$s', 'arraysubs'),
            ],
        ];

        $arraysubs_json_flags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;

        wp_add_inline_script(
            'arraysubs-subscription-variable-product',
            'window.arraySubsVariableProduct = ' . wp_json_encode($arraysubs_variable_product_data, $arraysubs_json_flags) . ';',
            'before'
        );
    }

    /**
     * Enqueue cart and checkout subscription detail assets.
     *
     * @return void
     */
    public function enqueueCartCheckoutStyles(): void
    {
        if (!is_cart() && !is_checkout()) {
            return;
        }

        $asset_file = Config::get('plugin.public_path') . 'build/store-api-cart-subscription.asset.php';
        $asset = file_exists($asset_file)
            ? require $asset_file
            : ['dependencies' => [], 'version' => ARRAYSUBS_VERSION];

        wp_enqueue_style(
            'arraysubs-store-api-cart-subscription',
            Config::get('plugin.public_url') . 'build/store-api-cart-subscription.css',
            [],
            $asset['version']
        );

        $dependencies = array_unique(
            array_merge($asset['dependencies'] ?? [], ['wc-blocks-checkout'])
        );

        wp_enqueue_script(
            'arraysubs-store-api-cart-subscription',
            Config::get('plugin.public_url') . 'build/store-api-cart-subscription.js',
            $dependencies,
            $asset['version'],
            true
        );
    }

    /**
     * Add detailed subscription metadata to cart and checkout line items.
     *
     * This powers classic cart/checkout templates, WooCommerce Blocks item data,
     * and third-party renderers that rely on WooCommerce cart item meta output.
     *
     * @param array $item_data Existing cart item data.
     * @param array $cart_item Cart item data.
     * @return array
     */
    public function cartItemData(array $item_data, array $cart_item): array
    {
        $product_id = (int) ($cart_item['product_id'] ?? 0);
        $variation_id = (int) ($cart_item['variation_id'] ?? 0);
        $check_id = $variation_id > 0 ? $variation_id : $product_id;

        if ($check_id <= 0 || !arraysubs_is_subscription_product($check_id)) {
            return $item_data;
        }

        $data = arraysubs_get_cart_item_subscription_data($cart_item);

        if (!is_array($data) || empty($data)) {
            return $item_data;
        }

        $quantity = max(1, absint($cart_item['quantity'] ?? 1));
        $subscription_details = $this->getSubscriptionCartItemData($data, $quantity, $cart_item);

        if (empty($subscription_details)) {
            return $item_data;
        }

        return array_merge($item_data, $subscription_details);
    }

    /**
     * Snapshot subscription display rows for order emails.
     *
     * The structured values are stored as one hidden meta record so native and
     * third-party order-item metadata remain untouched. Capturing at checkout
     * also keeps the purchased terms stable if the product changes later.
     *
     * @param \WC_Order_Item_Product $item          Order line item.
     * @param string                 $cart_item_key Cart item key.
     * @param array                  $values        Cart item data.
     * @param \WC_Order              $order         Order object.
     * @return void
     */
    public function addOrderItemEmailData($item, string $cart_item_key, array $values, $order): void
    {
        unset($cart_item_key, $order);

        if (!($item instanceof \WC_Order_Item_Product)) {
            return;
        }

        $product_id = (int) ($values['product_id'] ?? 0);
        $variation_id = (int) ($values['variation_id'] ?? 0);
        $check_id = $variation_id > 0 ? $variation_id : $product_id;

        if ($check_id <= 0 || !arraysubs_is_subscription_product($check_id)) {
            return;
        }

        $data = arraysubs_get_cart_item_subscription_data($values);

        if (!is_array($data) || empty($data)) {
            return;
        }

        $quantity = max(1, absint($values['quantity'] ?? 1));
        $details = $this->getSubscriptionCartItemData($data, $quantity, $values, 'email_snapshot');

        if (empty($details)) {
            return;
        }

        $item->add_meta_data(self::ORDER_ITEM_EMAIL_DATA_META, $details, true);
    }

    /**
     * Build structured subscription details for cart item metadata.
     *
     * @param array  $data      Subscription product data.
     * @param int    $quantity  Cart item quantity.
     * @param array  $cart_item Cart item data.
     * @param string $context   Display context: cart or email_snapshot.
     * @return array
     */
    private function getSubscriptionCartItemData(array $data, int $quantity, array $cart_item, string $context = 'cart'): array
    {
        $details = [];
        $is_lifetime = ($data['period'] ?? '') === 'lifetime';
        $has_trial = !$is_lifetime && CartSummary::hasTrial($data, $cart_item);
        // One short row per fact: amounts due today stay in the price
        // columns and the signup fee in the totals. A downgrade trial is never charged for the plan being
        // tried, so the rows name the plan it changes to, once.
        $downgrade_target = CartSummary::trialDowngradeTarget($data, $cart_item);
        $downgrade_class = null !== $downgrade_target ? ' arraysubs-subscription-meta--trial-downgrade' : '';

        if ($has_trial) {
            $details[] = [
                'key'       => __('Free trial', 'arraysubs'),
                'value'     => esc_html(arraysubs_get_duration_string((int) $data['trial_length'], (string) $data['trial_period'])),
                'className' => 'arraysubs-subscription-meta arraysubs-subscription-meta--trial',
            ];
        }

        if ($is_lifetime) {
            $details[] = [
                'key'       => __('Subscription', 'arraysubs'),
                'value'     => __('Lifetime Deal — No recurring charges', 'arraysubs'),
                'className' => 'arraysubs-subscription-meta arraysubs-subscription-meta--lifetime',
            ];
        } else {
            $details[] = [
                'key'       => $has_trial ? __('After trial', 'arraysubs') : __('Renewals', 'arraysubs'),
                'value'     => CartSummary::afterTrial($data, $quantity, $cart_item),
                'className' => 'arraysubs-subscription-meta arraysubs-subscription-meta--renewals' . $downgrade_class,
            ];
        }

        if (!$is_lifetime) {
            if (null !== $downgrade_target) {
                $next_charge_label = __('Trial ends', 'arraysubs');
            } else {
                $next_charge_label = $has_trial ? __('First charge', 'arraysubs') : __('Next charge', 'arraysubs');
            }

            $details[] = [
                'key'       => $next_charge_label,
                'value'     => CartSummary::nextCharge($data, $quantity, $cart_item),
                'className' => 'arraysubs-subscription-meta arraysubs-subscription-meta--next-charge' . $downgrade_class,
            ];

            // The downgrade takes the target plan's length. A subscription
            // that runs until cancelled has no duration worth a row.
            $duration_data = null !== $downgrade_target
                ? (arraysubs_get_product_subscription_data($downgrade_target) ?: $data)
                : $data;
            $length = absint($duration_data['length'] ?? 0);

            if ($length > 0) {
                $details[] = [
                    'key'       => __('Duration', 'arraysubs'),
                    'value'     => sprintf(
                        /* translators: %d: number of billing cycles */
                        _n('%d billing cycle', '%d billing cycles', $length, 'arraysubs'),
                        $length
                    ),
                    'className' => 'arraysubs-subscription-meta arraysubs-subscription-meta--duration' . $downgrade_class,
                ];
            }
        }

        /**
         * Filter subscription cart item metadata rows.
         *
         * @param array  $details   Structured subscription metadata rows.
         * @param array  $cart_item Cart item data.
         * @param array  $data      Subscription product data.
         * @param int    $quantity  Cart item quantity.
         * @param string $context   Display context: cart or email_snapshot.
         */
        return apply_filters('arraysubs_subscription_cart_item_data', $details, $cart_item, $data, $quantity, $context);
    }

    /**
     * Add subscription signup fees to cart as fees
     *
     * @param \WC_Cart $cart Cart object
     */
    public function addSignupFeeToCart($cart): void
    {
        // Skip in admin unless it's an AJAX request
        if (is_admin() && !defined('DOING_AJAX')) {
            return;
        }

        // Allow REST API requests (needed for Block Checkout / Store API)
        // But still prevent renewal order creation from adding fees (handled by specific action check below)

        // Check if this is a renewal order context - skip signup fee for renewals
        if (did_action('arraysubs_creating_renewal_order')) {
            return;
        }

        // Check existing fees to prevent duplicates
        $fees = $cart->get_fees();
        foreach ($fees as $fee) {
            if ($fee->name === __('Subscription Signup Fee', 'arraysubs')) {
                // Fee already exists, don't add again
                return;
            }
        }

        $total_signup_fee = 0;
        $charge_source_weights = [];

        foreach ($cart->get_cart() as $cart_item_key => $cart_item) {
            $product_id = $cart_item['product_id'];
            $variation_id = $cart_item['variation_id'] ?? 0;
            $check_id = $variation_id > 0 ? $variation_id : $product_id;

            if (!arraysubs_is_subscription_product($check_id)) {
                continue;
            }

            $data = arraysubs_get_product_subscription_data($check_id);

            if (!$data || empty($data['signup_fee'])) {
                continue;
            }

            // Signup fee is per subscription item in cart (not multiplied by quantity)
            $signup_fee = max(0, (float) $data['signup_fee']);

            if ($signup_fee <= 0) {
                continue;
            }

            $total_signup_fee += $signup_fee;
            $charge_source_weights[(string) $cart_item_key] = $signup_fee;
        }

        if ($total_signup_fee > 0) {
            // Keep one visible checkout row while carrying server-side source
            // weights into the saved fee item for per-subscription attribution.
            $cart->fees_api()->add_fee([
                'name'       => __('Subscription Signup Fee', 'arraysubs'),
                'amount'     => $total_signup_fee,
                'taxable'    => true,
                'tax_class'  => '',
                'arraysubs_charge_source_weights' => $charge_source_weights,
                'arraysubs_charge_kind' => 'signup_fee',
            ]);
        }
    }

    /**
     * Adjust cart prices for trial subscriptions.
     *
     * When a subscription product has a free trial, the line-item price must be
     * set to $0 so that WooCommerce does not charge the recurring amount at
     * checkout.  Signup fees are handled separately via addSignupFeeToCart().
     *
     * @param \WC_Cart $cart Cart object.
     */
    public function beforeCalculateTotals($cart): void
    {
        if (is_admin() && !defined('DOING_AJAX')) {
            return;
        }

        if (did_action('arraysubs_creating_renewal_order')) {
            return;
        }

        foreach ($cart->get_cart() as $cart_item) {
            $product_id   = $cart_item['product_id'];
            $variation_id = $cart_item['variation_id'] ?? 0;
            $check_id     = $variation_id > 0 ? $variation_id : $product_id;

            if (!arraysubs_is_subscription_product($check_id)) {
                continue;
            }

            $data = arraysubs_get_cart_item_subscription_data($cart_item);

            if (!$data) {
                continue;
            }

            $has_trial = !empty($data['trial_length']) && (int) $data['trial_length'] > 0;

            if (!isset($cart_item['data']) || !method_exists($cart_item['data'], 'set_price')) {
                continue;
            }

            if ($has_trial) {
                $cart_item['data']->set_price(0);
                continue;
            }

            $quantity = max(1, absint($cart_item['quantity'] ?? 1));
            $gateway_context = function_exists('arraysubs_get_current_renewal_sync_gateway_context')
                ? arraysubs_get_current_renewal_sync_gateway_context()
                : ['id' => '', 'gateway' => null];
            $sync_context = function_exists('arraysubs_get_renewal_sync_context')
                ? arraysubs_get_renewal_sync_context($data, $quantity, '', (string) $gateway_context['id'], $gateway_context['gateway'])
                : ['applies' => false];

            if (!empty($sync_context['applies'])) {
                $cart_item['data']->set_price((float) $sync_context['initial_unit_amount']);
                continue;
            }

            $cart_item['data']->set_price((float) $data['price']);
        }
    }

    /**
     * Add custom cart fragments for mini-cart and AJAX cart updates
     *
     * @param array $fragments Cart fragments
     * @return array Modified fragments
     */
    public function addCartFragments(array $fragments): array
    {
        // Add subscription info to cart fragments for 3rd party plugins
        $cart = WC()->cart;

        if (!$cart) {
            return $fragments;
        }

        $has_subscription = false;
        $total_signup_fee = 0;

        foreach ($cart->get_cart() as $cart_item) {
            $product_id = $cart_item['product_id'];
            $variation_id = $cart_item['variation_id'] ?? 0;
            $check_id = $variation_id > 0 ? $variation_id : $product_id;

            if (arraysubs_is_subscription_product($check_id)) {
                $has_subscription = true;
                $data = arraysubs_get_product_subscription_data($check_id);
                if ($data && !empty($data['signup_fee'])) {
                    $total_signup_fee += (float) $data['signup_fee'];
                }
            }
        }

        if ($has_subscription) {
            // Add custom fragment with subscription cart info
            $fragments['div.arraysubs-cart-info'] = '<div class="arraysubs-cart-info" data-has-subscription="1" data-signup-fee="' . esc_attr($total_signup_fee) . '"></div>';
        }

        return $fragments;
    }

    /**
     * Add CSS class to mini-cart items that are subscriptions
     *
     * @param string $class      Item class
     * @param array  $cart_item  Cart item data
     * @param string $cart_item_key Cart item key
     * @return string Modified class
     */
    public function miniCartItemClass(string $class, array $cart_item, string $cart_item_key): string
    {
        $product_id = $cart_item['product_id'];
        $variation_id = $cart_item['variation_id'] ?? 0;
        $check_id = $variation_id > 0 ? $variation_id : $product_id;

        if (arraysubs_is_subscription_product($check_id)) {
            $class .= ' arraysubs-mini-cart-item';
        }

        return $class;
    }

    /**
     * Add subscription info to order item name
     *
     * @param string         $item_name Order item name
     * @param \WC_Order_Item $item Order item object
     * @return string Modified item name
     */
    public function orderItemName(string $item_name, $item): string
    {
        if (!is_a($item, 'WC_Order_Item_Product')) {
            return $item_name;
        }

        $product_id = $item->get_product_id();
        $variation_id = $item->get_variation_id();
        $check_id = $variation_id > 0 ? $variation_id : $product_id;

        $is_subscription = get_post_meta($check_id, '_is_subscription', true);

        if ($is_subscription !== 'yes') {
            return $item_name;
        }

        $data = arraysubs_get_order_item_subscription_data($item);

        // A trial that changed, or will change, to another plan never renewed
        // on this item's schedule.
        if ($this->orderItemTrialEndsWithDowngrade($item, $data) || $this->orderScreenListsItemSubscription($item)) {
            return $item_name;
        }

        /**
         * Filter whether an order line's name carries its billing schedule.
         *
         * Return false where the line's subscription rows already show the
         * schedule, so the screen does not say it twice.
         *
         * @param bool                   $shows_schedule Whether to append the schedule.
         * @param \WC_Order_Item_Product $item           Order line item.
         */
        if (!apply_filters('arraysubs_order_item_name_shows_schedule', true, $item)) {
            return $item_name;
        }

        if (is_array($data)) {
            $period = (string) ($data['period'] ?? 'month');
            $interval = (int) ($data['interval'] ?? 1);
        } else {
            $period = get_post_meta($check_id, '_subscription_period', true);
            $interval = (int) get_post_meta($check_id, '_subscription_interval', true);
        }

        $billing_schedule = arraysubs_get_billing_schedule_string($interval, $period);

        return $item_name . ' <small>(' . esc_html($billing_schedule) . ')</small>';
    }

    /**
     * Whether the screen showing this line also lists its subscription.
     *
     * Order-received and account order screens list the order's
     * subscriptions, with their schedules, right below the items. Emails and
     * the order-pay page do not.
     *
     * @param \WC_Order_Item_Product $item Order line item.
     * @return bool
     */
    private function orderScreenListsItemSubscription(\WC_Order_Item_Product $item): bool
    {
        if (doing_action('woocommerce_email_order_details') || !(is_order_received_page() || is_wc_endpoint_url('view-order'))) {
            return false;
        }

        return null !== arraysubs_get_subscription(absint($item->get_meta('_subscription_id', true)));
    }

    /**
     * Whether a purchase line's trial ends, or ended, by changing to another
     * plan instead of renewing the plan bought.
     *
     * The subscription the line started decides once it exists; before then
     * (an order email sent ahead of subscription creation) the product's
     * current settings do. Renewal orders are never purchase lines, and a
     * plan switch at checkout has no trial.
     *
     * @param \WC_Order_Item_Product $item Order line item.
     * @param array|null             $data Subscription data for the line.
     * @return bool
     */
    private function orderItemTrialEndsWithDowngrade(\WC_Order_Item_Product $item, ?array $data): bool
    {
        $subscription_id = absint($item->get_meta('_subscription_id', true));

        if ($subscription_id > 0 && arraysubs_get_subscription($subscription_id)) {
            if ((int) $item->get_order_id() !== absint(get_post_meta($subscription_id, '_parent_order_id', true))) {
                return false;
            }

            return 0 === strpos(\ArraySubs\Features\RecurringBilling\Services\TrialConverter::trialEndOutcome($subscription_id), 'downgraded:')
                || '' !== arraysubs_get_trial_downgrade_product_name($subscription_id);
        }

        // A plan switch at checkout has no trial.
        if ('yes' === (string) $item->get_meta('_arraysubs_checkout_migration', true)) {
            return false;
        }

        return is_array($data) && null !== CartSummary::trialDowngradeTarget($data);
    }

    /**
     * Change add to cart button text for subscriptions
     *
     * @param string      $text    Button text
     * @param \WC_Product $product Product object
     * @return string Modified button text
     */
    public function addToCartButtonText(string $text, $product): string
    {
        if (!$product) {
            return $text;
        }

        $product_id = $product->get_id();

        // Saved button texts are shown in the visitor's language; the gettext
        // defaults the getters fall back to are already localized.
        if (function_exists('arraysubs_is_subscription_checkout_product') && arraysubs_is_subscription_checkout_product($product_id)) {
            return arraysubs_translate_saved_text(arraysubs_get_add_to_cart_text());
        }

        if (function_exists('arraysubs_is_one_click_checkout_for_all_items') && arraysubs_is_one_click_checkout_for_all_items()) {
            return arraysubs_translate_saved_text(arraysubs_get_one_click_non_subscription_button_text());
        }

        return $text;
    }

    /**
     * Refuse a product-type change away from a subscription-engine owner type
     * while the resulting subscription settings are invalid.
     *
     * Switching a Subscription Box (or Bundle) to another type used to apply
     * the new type and drop the box marker even though the core subscription
     * save was then blocked by validation — leaving a published product that is
     * no longer a box, still flagged `_is_subscription`, and has no price.
     * The type change belongs to the same transaction, so it is vetoed too.
     *
     * Runs at priority 1, before WooCommerce builds the product object from
     * `$_POST['product-type']` at priority 10.
     *
     * @param int $post_id Product ID.
     * @return void
     */
    public function guardBlockedProductTypeChange(int $post_id): void
    {
        if (
            !isset($_POST['woocommerce_meta_nonce'])
            || !is_string($_POST['woocommerce_meta_nonce'])
            || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['woocommerce_meta_nonce'])), 'woocommerce_save_data')
        ) {
            return;
        }

        // A fresh save supersedes whatever the previous one left behind.
        BlockedSaveState::forget($post_id);

        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified above.
        $posted_type = isset($_POST['product-type']) ? sanitize_key(wp_unslash($_POST['product-type'])) : '';

        if ($posted_type === '' || $post_id <= 0) {
            return;
        }

        // Only a move to `simple` is guarded: that is the conversion the
        // product-level subscription rules actually apply to. Variable saves
        // are validated per variation, container types validate themselves, and
        // grouped/external do not carry a subscription at all — refusing those
        // would trap a merchant behind a checkbox their type does not show.
        if ($posted_type !== 'simple') {
            return;
        }

        $current_type = \WC_Product_Factory::get_product_type($post_id);

        if (!is_string($current_type) || $current_type === '' || $current_type === $posted_type) {
            return;
        }

        $owner_types = function_exists('arraysubs_get_subscription_engine_owner_product_types')
            ? arraysubs_get_subscription_engine_owner_product_types()
            : [];

        if (!in_array($current_type, $owner_types, true)) {
            return;
        }

        $errors = $this->getPostedSubscriptionProductValidationErrors(null, $post_id);

        if (empty($errors)) {
            return;
        }

        // Put the stored type back so every saver downstream — WooCommerce's
        // own included — treats this as an ordinary re-save of the box/bundle.
        $_POST['product-type'] = $current_type;

        $type_labels = function_exists('wc_get_product_types') ? wc_get_product_types() : [];
        $current_label = (string) ($type_labels[$current_type] ?? $current_type);

        $errors[] = sprintf(
            /* translators: %s: current product type label. */
            __('The product type was left as "%s" because the subscription settings above are not valid yet. Fix them, save, then change the type.', 'arraysubs'),
            $current_label
        );

        BlockedSaveState::block($post_id, $errors);
        BlockedSaveState::captureProduct($post_id);
        $this->addProductValidationErrors($post_id, $errors);
    }

    /**
     * Replay the values of a blocked save into the reloaded product editor.
     *
     * A blocked save writes nothing, so without this the merchant's whole
     * subscription configuration disappears from the form on the redirect while
     * only the error notice remains.
     *
     * @return void
     */
    public function replayBlockedProductValues(): void
    {
        if (!isset($_SERVER['REQUEST_METHOD']) || strtoupper(sanitize_text_field(wp_unslash($_SERVER['REQUEST_METHOD']))) !== 'GET') {
            return;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only screen check; WordPress authorizes the edit screen itself.
        $post_id = isset($_GET['post']) ? absint(wp_unslash($_GET['post'])) : 0;

        if ($post_id <= 0 || get_post_type($post_id) !== 'product' || !current_user_can('edit_post', $post_id)) {
            return;
        }

        $snapshot = BlockedSaveState::consume($post_id);

        if (empty($snapshot['values'])) {
            return;
        }

        BlockedSaveState::startReplay($post_id, $snapshot['values']);
    }

    /**
     * Replay a blocked variation save into the reloading Variations tab.
     *
     * Runs before WooCommerce's own AJAX handler so the variation objects it
     * builds — and therefore the price inputs it renders — carry the values the
     * merchant actually submitted, not the ones the save refused to overwrite.
     *
     * @return void
     */
    public function replayBlockedVariationValues(): void
    {
        if (
            !isset($_POST['security'])
            || !is_string($_POST['security'])
            || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['security'])), 'load-variations')
        ) {
            return;
        }

        // Nothing was blocked for this user, so there is no point scanning a
        // product that can have hundreds of variations.
        if (!BlockedSaveState::hasVariationSnapshots()) {
            return;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified above.
        $product_id = isset($_POST['product_id']) ? absint(wp_unslash($_POST['product_id'])) : 0;

        if ($product_id <= 0 || !current_user_can('edit_post', $product_id)) {
            return;
        }

        $product = wc_get_product($product_id);

        if (!$product instanceof \WC_Product) {
            return;
        }

        foreach ($product->get_children() as $variation_id) {
            $variation_id = (int) $variation_id;
            $snapshot = BlockedSaveState::consume($variation_id);

            if (!empty($snapshot['values'])) {
                BlockedSaveState::startReplay($variation_id, $snapshot['values']);
            }
        }
    }

    /**
     * Keep an invalid subscription product save from publishing the product.
     *
     * @param array $data    Slashed post data prepared for insert/update.
     * @param array $postarr Raw post array.
     * @return array
     */
    public function preserveProductStatusForInvalidSubscriptionSave(array $data, array $postarr): array
    {
        if (($data['post_type'] ?? '') !== 'product') {
            return $data;
        }

        $post_id = absint($postarr['ID'] ?? ($_POST['post_ID'] ?? 0));

        if (!$this->isSubscriptionProductSaveRequest($post_id)) {
            return $data;
        }

        $errors = $this->getPostedSubscriptionProductValidationErrors(null, $post_id);
        if (empty($errors)) {
            return $data;
        }

        if ($post_id > 0) {
            $existing_status = get_post_status($post_id);
            if (!empty($existing_status)) {
                $data['post_status'] = $existing_status;
            }
        } else {
            $data['post_status'] = 'draft';
        }

        return $data;
    }

    /**
     * Validate product before WooCommerce persists product props.
     *
     * @param \WC_Product $product Product object.
     * @return \WC_Product Product object.
     */
    public function validateProduct($product): \WC_Product
    {
        $product_id = $product->get_id();
        $errors = $this->getPostedSubscriptionProductValidationErrors($product, $product_id);

        if (empty($errors)) {
            return $product;
        }

        BlockedSaveState::block($product_id, $errors);
        BlockedSaveState::captureProduct($product_id);
        $this->addProductValidationErrors($product_id, $errors);
        $this->restoreProductPricingFromSavedMeta($product);

        return $product;
    }

    /**
     * Validate a variation with the same rules as a simple subscription product.
     *
     * WooCommerce runs no subscription validation of its own for variations, so
     * a priceless or out-of-range variation used to save silently and then
     * vanish from the storefront's variation dropdown. Runs before the object is
     * persisted, so the invalid price is never written.
     *
     * @param \WC_Product_Variation $variation Variation object with posted props applied.
     * @param int                   $loop      Variation loop index.
     * @return void
     */
    public function validateVariation($variation, $loop): void
    {
        if (!$variation instanceof \WC_Product_Variation) {
            return;
        }

        $variation_id = (int) $variation->get_id();
        $loop = (int) $loop;

        if ($variation_id <= 0 || !$this->verifyVariationSaveNonce()) {
            return;
        }

        // A fresh save supersedes whatever the previous one left behind, even
        // when this row is no longer a subscription.
        BlockedSaveState::forget($variation_id);

        if (!$this->isVariationSubscriptionSaveRequest($loop)) {
            return;
        }

        $errors = $this->getPostedVariationValidationErrors($variation, $loop);

        if (empty($errors)) {
            return;
        }

        BlockedSaveState::block($variation_id, $errors);
        BlockedSaveState::captureVariation($variation_id, $loop);

        // Keep the stored pricing so the variation does not become priceless.
        $variation->set_regular_price(get_post_meta($variation_id, '_regular_price', true));
        $variation->set_sale_price(get_post_meta($variation_id, '_sale_price', true));
        $variation->set_price(get_post_meta($variation_id, '_price', true));

        $this->addVariationValidationErrors($variation, $errors);
    }

    /**
     * Whether the posted variation row is being saved as a subscription.
     *
     * @param int $loop Variation loop index.
     * @return bool
     */
    private function isVariationSubscriptionSaveRequest(int $loop): bool
    {
        if (!$this->verifyVariationSaveNonce()) {
            return false;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified above.
        return isset($_POST['_is_subscription'][$loop]);
    }

    /**
     * Verify either WooCommerce variation save nonce.
     *
     * @return bool
     */
    private function verifyVariationSaveNonce(): bool
    {
        if (
            isset($_POST['woocommerce_meta_nonce'])
            && is_string($_POST['woocommerce_meta_nonce'])
            && wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['woocommerce_meta_nonce'])), 'woocommerce_save_data')
        ) {
            return true;
        }

        return isset($_POST['security'])
            && is_string($_POST['security'])
            && (bool) wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['security'])), 'save-variations');
    }

    /**
     * Get validation errors for one posted variation row.
     *
     * @param \WC_Product_Variation $variation Variation object with posted props applied.
     * @param int                   $loop      Variation loop index.
     * @return string[]
     */
    private function getPostedVariationValidationErrors($variation, int $loop): array
    {
        $errors = [];
        $variation_id = (int) $variation->get_id();

        $regular_price = $variation->get_regular_price('edit');

        if ($regular_price === '' || $regular_price === null || (float) $regular_price <= 0) {
            $errors[] = __('Subscription variations must have a valid regular price greater than zero.', 'arraysubs');
        }

        $sale_price = $variation->get_sale_price('edit');

        if ($sale_price !== '' && $sale_price !== null && (float) $sale_price <= 0) {
            $errors[] = __('A subscription variation sale price must be greater than zero.', 'arraysubs');
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- callers verify the WooCommerce save nonce.
        $period = isset($_POST['_subscription_period'][$loop])
            // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized inline.
            ? sanitize_text_field(wp_unslash($_POST['_subscription_period'][$loop]))
            : (string) get_post_meta($variation_id, '_subscription_period', true);

        if ($period !== 'lifetime') {
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- callers verify the WooCommerce save nonce.
            $interval = isset($_POST['_subscription_interval'][$loop])
                // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized inline.
                ? sanitize_text_field(wp_unslash($_POST['_subscription_interval'][$loop]))
                : (string) get_post_meta($variation_id, '_subscription_interval', true);

            if ($interval === '' || (int) $interval < 1 || (int) $interval > 12) {
                $errors[] = __('Billing interval must be between 1 and 12.', 'arraysubs');
            }
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- callers verify the WooCommerce save nonce.
        $enable_renewal_price = isset($_POST['_enable_renewal_price'][$loop])
            // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized inline.
            ? sanitize_text_field(wp_unslash($_POST['_enable_renewal_price'][$loop]))
            : '';

        if (\ArraySubs\Features\MainAdmin\REST\LicenseController::status()
            && ($enable_renewal_price === 'yes' || $enable_renewal_price === 'on')) {
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- callers verify the WooCommerce save nonce.
            $renewal_price = isset($_POST['_renewal_price'][$loop])
                // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized inline.
                ? sanitize_text_field(wp_unslash($_POST['_renewal_price'][$loop]))
                : '';

            if ($renewal_price === '' || (float) $renewal_price <= 0) {
                $errors[] = __('If different renewal price is enabled, you must set a valid renewal price.', 'arraysubs');
            }

            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- callers verify the WooCommerce save nonce.
            $renewal_price_after = isset($_POST['_renewal_price_after'][$loop])
                // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized inline.
                ? sanitize_text_field(wp_unslash($_POST['_renewal_price_after'][$loop]))
                : '';

            if ($renewal_price_after === '' || (int) $renewal_price_after < 1) {
                $errors[] = __('Renewal price after period must be at least 1.', 'arraysubs');
            }
        }

        return array_values(array_unique($errors));
    }

    /**
     * Surface variation validation errors.
     *
     * The full product save shows them as WooCommerce meta-box errors; the
     * Variations tab saves over AJAX, so the same messages are also replayed
     * inside the variation panel that re-renders straight after the save.
     *
     * @param \WC_Product_Variation $variation Variation object.
     * @param string[]              $errors    Error messages.
     * @return void
     */
    private function addVariationValidationErrors($variation, array $errors): void
    {
        if (!class_exists('\WC_Admin_Meta_Boxes')) {
            return;
        }

        $label = $variation->get_name();

        foreach ($errors as $error) {
            \WC_Admin_Meta_Boxes::add_error(esc_html(sprintf(
                /* translators: 1: variation name, 2: validation message. */
                __('%1$s: %2$s', 'arraysubs'),
                $label,
                $error
            )));
        }
    }

    /**
     * Detect whether the current request is saving a subscription product.
     *
     * @param int $post_id Product post ID.
     * @return bool
     */
    private function isSubscriptionProductSaveRequest(int $post_id): bool
    {
        if (empty($_POST['woocommerce_meta_nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['woocommerce_meta_nonce'])), 'woocommerce_save_data')) {
            return false;
        }

        $product_type = sanitize_text_field(wp_unslash($_POST['product-type'] ?? ($_POST['product_type'] ?? '')));
        if (in_array($product_type, ['variable', 'grouped', 'external'], true)) {
            return false;
        }

        // Product types that own the subscription engine meta (e.g. the pro
        // Subscription Box) price themselves at runtime, so the product-level
        // rules below do not apply. The header "Subscription [AS]"
        // checkbox is only hidden by CSS for those types, so it still posts —
        // without this guard they would fail validation on every re-save.
        if (apply_filters('arraysubs_skip_subscription_product_save', false, $post_id)) {
            return false;
        }

        return isset($_POST['_is_subscription']);
    }

    /**
     * Get validation errors for posted subscription product values.
     *
     * @param \WC_Product|null $product Product object with posted props applied.
     * @param int              $post_id Product post ID.
     * @return string[]
     */
    private function getPostedSubscriptionProductValidationErrors($product = null, int $post_id = 0): array
    {
        if (!$this->isSubscriptionProductSaveRequest($post_id)) {
            return [];
        }

        $errors = [];
        $regular_price = $product instanceof \WC_Product
            ? $product->get_regular_price()
            : sanitize_text_field(wp_unslash($_POST['_regular_price'] ?? ''));

        if ($regular_price === '' || (float) $regular_price <= 0) {
            $errors[] = __('Subscription products must have a valid regular price greater than zero.', 'arraysubs');
        }

        $subscription_period = sanitize_text_field(wp_unslash($_POST['_subscription_period'] ?? get_post_meta($post_id, '_subscription_period', true)));
        if ($subscription_period !== 'lifetime') {
            $billing_interval = sanitize_text_field(wp_unslash($_POST['_subscription_interval'] ?? get_post_meta($post_id, '_subscription_interval', true)));
            if ($billing_interval === '' || (int) $billing_interval < 1 || (int) $billing_interval > 12) {
                $errors[] = __('Billing interval must be between 1 and 12.', 'arraysubs');
            }
        }

        $enable_renewal_price = isset($_POST['_enable_renewal_price'])
            ? sanitize_text_field(wp_unslash($_POST['_enable_renewal_price']))
            : '';

        if (\ArraySubs\Features\MainAdmin\REST\LicenseController::status()
            && ($enable_renewal_price === 'yes' || $enable_renewal_price === 'on')) {
            $renewal_price = sanitize_text_field(wp_unslash($_POST['_renewal_price'] ?? ''));
            if ($renewal_price === '' || (float) $renewal_price <= 0) {
                $errors[] = __('If different renewal price is enabled, you must set a valid renewal price.', 'arraysubs');
            }

            $renewal_price_after = sanitize_text_field(wp_unslash($_POST['_renewal_price_after'] ?? ''));
            if ($renewal_price_after === '' || (int) $renewal_price_after < 1) {
                $errors[] = __('Renewal price after period must be at least 1.', 'arraysubs');
            }
        }

        return array_values(array_unique($errors));
    }

    /**
     * Add WooCommerce admin errors once per product save.
     *
     * @param int      $product_id Product ID.
     * @param string[] $errors     Error messages.
     * @return void
     */
    private function addProductValidationErrors(int $product_id, array $errors): void
    {
        if (isset($this->reported_product_validation_errors[$product_id])) {
            return;
        }

        $this->reported_product_validation_errors[$product_id] = true;

        if (!class_exists('\WC_Admin_Meta_Boxes')) {
            return;
        }

        foreach ($errors as $error) {
            \WC_Admin_Meta_Boxes::add_error(esc_html($error));
        }
    }

    /**
     * Restore price props so WooCommerce does not persist invalid posted prices.
     *
     * @param \WC_Product $product Product object.
     * @return void
     */
    private function restoreProductPricingFromSavedMeta(\WC_Product $product): void
    {
        $product_id = $product->get_id();

        $product->set_regular_price(get_post_meta($product_id, '_regular_price', true));
        $product->set_sale_price(get_post_meta($product_id, '_sale_price', true));
        $product->set_price(get_post_meta($product_id, '_price', true));
    }

    /**
     * Calculate cart totals before a classic mini-cart renders.
     *
     * A mini-cart refreshed by AJAX restores the cart from the session without
     * calculating it, so a line priced while totals are calculated (free
     * trial, prorated first charge, plan change at checkout, box, store
     * credit) would show its catalog price and the signup fee rows would be
     * missing. Calculates once, only for a cart holding such a line, and only
     * when nothing has calculated the cart in this request yet.
     *
     * @return void
     */
    public function calculateTotalsBeforeMiniCart(): void
    {
        // The cart pricing hooks skip the admin outside AJAX; calculating there
        // would store unpriced totals in the session.
        if (is_admin() && !defined('DOING_AJAX')) {
            return;
        }

        $cart = function_exists('WC') ? WC()->cart : null;

        if (
            !$cart instanceof \WC_Cart
            || $cart->is_empty()
            // Already calculated in this request.
            || did_action('woocommerce_after_calculate_totals')
            // A calculation is running: never start another one from inside it.
            || did_action('woocommerce_before_calculate_totals') > did_action('woocommerce_after_calculate_totals')
        ) {
            return;
        }

        foreach ($cart->get_cart() as $cart_item) {
            $variation_id = (int) ($cart_item['variation_id'] ?? 0);
            $check_id = $variation_id > 0 ? $variation_id : (int) ($cart_item['product_id'] ?? 0);

            if ($check_id <= 0) {
                continue;
            }

            // Subscription lines, and lines an extension treats like them
            // (store credit purchases are priced the same way).
            $is_subscription_line = function_exists('arraysubs_is_subscription_checkout_product')
                ? arraysubs_is_subscription_checkout_product($check_id)
                : arraysubs_is_subscription_product($check_id);

            if ($is_subscription_line) {
                $cart->calculate_totals();
                return;
            }
        }
    }

    /**
     * Display the signup fee rows and today's total in the widget/mini-cart.
     *
     * Each signup fee (subscription, box and bundle lines) is printed the way
     * the cart and checkout print fee rows, so it follows the cart's tax
     * display like the item amounts above it. Due Today is the cart total.
     */
    public function displayWidgetCartFees(): void
    {
        // Prevent duplicate display if we hook into multiple places
        static $displayed = false;
        if ($displayed) {
            return;
        }

        $cart = WC()->cart;

        if (!$cart) {
            return;
        }

        $has_fees = false;

        foreach ($cart->get_fees() as $fee) {
            // Signup fees are named per line type ("Subscription Signup Fee",
            // "Box Signup Fee", ...) but always carry this charge kind.
            if ('signup_fee' !== (string) ($fee->arraysubs_charge_kind ?? '')) {
                continue;
            }

            $has_fees = true;
            echo '<p class="woocommerce-mini-cart__total total array-subscription-signup-fee">';
            echo '<strong>' . esc_html($fee->name) . ':</strong> ';
            // The amount WooCommerce's fee rows show: with tax when the cart
            // shows prices including tax.
            echo wp_kses_post(wc_price(
                $cart->display_prices_including_tax()
                    ? (float) $fee->total + (float) $fee->tax
                    : (float) $fee->total
            ));
            echo '</p>';
            $displayed = true;
        }

        // If we showed a fee, let's also show the "Total Due Today" to be helpful
        if ($has_fees) {
            // The total includes tax: say so when the rows above leave it out.
            $tax_label = !$cart->display_prices_including_tax() && (float) $cart->get_total_tax() > 0
                ? ' <small class="tax_label">' . esc_html(WC()->countries->inc_tax_or_vat()) . '</small>'
                : '';

            echo '<p class="woocommerce-mini-cart__total total array-subscription-due-today">';
            echo '<strong>' . esc_html__('Due Today', 'arraysubs') . ':</strong> ';
            echo wp_kses_post($cart->get_total() . $tax_label);
            echo '</p>';
        }
    }
}
