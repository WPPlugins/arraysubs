<?php

/**
 * Subscription Box Frontend Hooks
 *
 * Product and catalogue rendering of the box builder (trigger button + overlay
 * wizard), price HTML, add-to-cart labels, and frontend asset wiring.
 *
 * @package ArraySubs\Features\SubscriptionBox\Services
 */

namespace ArraySubs\Features\SubscriptionBox\Services;

use ArraySubs\Supports\Config;
use ArraySubs\Supports\StorefrontTemplate;

defined('ABSPATH') || exit;

/**
 * Storefront behavior for subscription boxes
 */
class FrontendHooks
{
    public static $loadable = true;

    public function __construct()
    {
        // Per-type add-to-cart template hook replaces the default form.
        add_action('woocommerce_' . BoxConfig::PRODUCT_TYPE . '_add_to_cart', [$this, 'renderBuilder'], 20);

        add_filter('woocommerce_get_price_html', [$this, 'filterPriceHtml'], 20, 2);
        // Product-specific labels take precedence over the general subscription label.
        add_filter('woocommerce_product_add_to_cart_text', [$this, 'filterAddToCartText'], 20, 2);
        add_filter('woocommerce_product_single_add_to_cart_text', [$this, 'filterAddToCartText'], 20, 2);
        add_filter('woocommerce_loop_add_to_cart_link', [$this, 'renderLoopBuilder'], 20, 2);

        add_action('wp_enqueue_scripts', [$this, 'enqueueAssets']);
    }

    /**
     * Render the builder (button + overlay wizard) on the product page.
     */
    public function renderBuilder(): void
    {
        global $product;

        if (!$product instanceof \WC_Product || !BoxConfig::isBoxProduct($product)) {
            return;
        }

        echo $this->getBuilderMarkup($product); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- template escapes its output.
    }

    /**
     * Classic loops and Product Button blocks share this filter. Retain the
     * permalink as a fallback, but open the builder in place for one-click boxes.
     */
    public function renderLoopBuilder($html, $product)
    {
        if (
            !$product instanceof \WC_Product || !BoxConfig::isBoxProduct($product)
            || !arraysubs_is_one_click_checkout_product($product->get_id())
            || !$product->is_purchasable() || !$product->is_in_stock()
        ) {
            return $html;
        }

        $config = BoxConfig::getConfig($product->get_id());
        if ($config === null || is_wp_error(BoxConfig::validateAvailability($product->get_id(), $config))) {
            return $html;
        }

        $button = new \WP_HTML_Tag_Processor($html);
        if (!$button->next_tag('a')) {
            return $html;
        }

        $overlay_id = 'arraysubs-box-overlay-' . wp_generate_uuid4();
        $button->set_attribute('data-arraysubs-box-open', $overlay_id);
        $button->set_attribute('aria-controls', $overlay_id);
        $button->set_attribute('aria-haspopup', 'dialog');
        $button->set_attribute('aria-label', $this->filterAddToCartText('', $product) . ': ' . $product->get_name());
        $button->remove_attribute('data-wp-on--click');
        $button->remove_class('ajax_add_to_cart');

        return $button->get_updated_html() . $this->getBuilderMarkup($product, false, $overlay_id);
    }

    /** Render the same builder with isolated runtime data on every surface. */
    private function getBuilderMarkup(\WC_Product $box, bool $show_launcher = true, string $overlay_id = ''): string
    {
        $this->enqueueAssets(true);
        $arraysubs_box_product = $box;
        $arraysubs_box_config = BoxConfig::getConfig($box->get_id());
        $arraysubs_box_runtime = $this->getRuntime($box);
        $arraysubs_box_show_launcher = $show_launcher;
        $arraysubs_box_overlay_id = $overlay_id ?: 'arraysubs-box-overlay-' . wp_generate_uuid4();

        // Existing extension renderers resolve the current product from this
        // global. Restore it after rendering related or archive box products.
        $previous_product = $GLOBALS['product'] ?? null;
        $GLOBALS['product'] = $box;
        ob_start();
        try {
            include StorefrontTemplate::locate('subscription-box/box-builder.php', dirname(__DIR__) . '/views/box-builder.php');
            return (string) ob_get_contents();
        } finally {
            ob_end_clean();
            $GLOBALS['product'] = $previous_product;
        }
    }

    /**
     * Boxes have no stored price — describe the dynamic pricing instead.
     *
     * @param string      $price_html Price HTML.
     * @param \WC_Product $product    Product.
     */
    public function filterPriceHtml($price_html, $product)
    {
        if (!$product instanceof \WC_Product || $product->get_type() !== BoxConfig::PRODUCT_TYPE) {
            return $price_html;
        }

        $interval = (int) (get_post_meta($product->get_id(), '_subscription_interval', true) ?: 1);
        $period = (string) (get_post_meta($product->get_id(), '_subscription_period', true) ?: 'month');

        $schedule = function_exists('arraysubs_get_billing_price_suffix')
            ? arraysubs_get_billing_price_suffix($interval, $period)
            : trim($interval . ' ' . $period);

        $label = sprintf(
            /* translators: %s: billing schedule, e.g. "month" or "2 weeks". */
            __('Priced by your selection / %s', 'arraysubs'),
            $schedule
        );

        /**
         * Filter the storefront price label for subscription boxes.
         *
         * @param string      $label   Label text.
         * @param \WC_Product $product Box product.
         */
        $label = apply_filters('arraysubs_box_price_label', $label, $product);

        return '<span class="arraysubs-box-price-label">' . esc_html($label) . '</span>';
    }

    /**
     * Button label for loop + single contexts.
     *
     * @param string      $text    Button text.
     * @param \WC_Product $product Product.
     */
    public function filterAddToCartText($text, $product)
    {
        if ($product instanceof \WC_Product && $product->get_type() === BoxConfig::PRODUCT_TYPE) {
            /**
             * Filter the box add-to-cart button label.
             *
             * @param string      $label   Label.
             * @param \WC_Product $product Box product.
             */
            return apply_filters(
                'arraysubs_box_add_to_cart_text',
                arraysubs_translate_saved_text(arraysubs_get_subscription_box_button_text()),
                $product
            );
        }
        return $text;
    }

    /**
     * Frontend assets for box builders and one-click catalogues.
     */
    public function enqueueAssets(bool $builder = false): void
    {
        $asset_file = Config::get('plugin.public_path') . 'build/subscription-box-frontend.asset.php';
        $asset = file_exists($asset_file)
            ? require $asset_file
            : ['dependencies' => [], 'version' => ARRAYSUBS_VERSION];

        // Style-only pages: the account portal renders the contents rows, and
        // cart/checkout render them plus the sale <del>/<ins> pricing. No
        // builder script is needed on any of them.
        $style_only = (function_exists('is_account_page') && is_account_page())
            || (function_exists('is_cart') && is_cart())
            || (function_exists('is_checkout') && is_checkout());

        if ($style_only && !$builder) {
            wp_enqueue_style(
                'arraysubs-subscription-box-frontend',
                Config::get('plugin.public_url') . 'build/subscription-box-frontend.css',
                [],
                $asset['version']
            );
            return;
        }

        if (!$builder) {
            // Load before the head for one-click catalogues, including blocks
            // that replace their product list through client-side navigation.
            $product = is_product() ? wc_get_product(get_queried_object_id()) : null;
            if (!arraysubs_is_one_click_checkout_enabled() && (!$product || !BoxConfig::isBoxProduct($product))) {
                return;
            }
        }

        wp_enqueue_style(
            'arraysubs-subscription-box-frontend',
            Config::get('plugin.public_url') . 'build/subscription-box-frontend.css',
            [],
            $asset['version']
        );

        wp_enqueue_script(
            'arraysubs-subscription-box-frontend',
            Config::get('plugin.public_url') . 'build/subscription-box-frontend.js',
            array_unique(array_merge($asset['dependencies'], ['jquery'])),
            $asset['version'],
            true
        );
    }

    /** Runtime belongs to the rendered box, not to the page's main product. */
    private function getRuntime(\WC_Product $product): array
    {
        $config = BoxConfig::getConfig($product->get_id());
        $discounts = $config['discounts'] ?? ['basis' => 'total_value', 'boundaries' => [], 'ranges' => []];

        // Freebie names for the live tier hint.
        $freebie_names = [];
        foreach ($discounts['ranges'] as $range) {
            foreach ($range['freebies'] as $freebie_id) {
                if (!isset($freebie_names[$freebie_id])) {
                    $freebie = wc_get_product($freebie_id);
                    if ($freebie) {
                        $freebie_names[$freebie_id] = arraysubs_translate_dynamic_text($freebie->get_name());
                    }
                }
            }
        }

        return [
            'ajaxUrl'      => arraysubs_localize_request_url(admin_url('admin-ajax.php')),
            'nonce'        => wp_create_nonce(UploadHandler::NONCE_ACTION),
            'productId'    => $product->get_id(),
            'discounts'    => $discounts,
            'freebieNames' => $freebie_names,
            'currency'     => [
                'symbol'       => html_entity_decode(get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8'),
                'decimals'     => wc_get_price_decimals(),
                'decimalSep'   => wc_get_price_decimal_separator(),
                'thousandSep'  => wc_get_price_thousand_separator(),
                'format'       => get_woocommerce_price_format(),
            ],
            'i18n'         => [
                'required'        => __('This field is required.', 'arraysubs'),
                /* translators: %d: minimum number of selected items. */
                'selectAtLeast'   => __('Please select at least %d item(s) in this step.', 'arraysubs'),
                /* translators: %d: maximum number of selected items. */
                'selectAtMost'    => __('You can select at most %d item(s) in this step.', 'arraysubs'),
                /* translators: %d: maximum item quantity. */
                'maxQty'          => __('Maximum quantity for this item is %d.', 'arraysubs'),
                'emptyBox'        => __('Please add at least one product to your box.', 'arraysubs'),
                'adding'          => arraysubs_is_one_click_checkout_product($product->get_id())
                    ? __('Going to checkout…', 'arraysubs') : __('Adding…', 'arraysubs'),
                'uploading'       => __('Uploading…', 'arraysubs'),
                'uploadFailed'    => __('Upload failed. Please try again.', 'arraysubs'),
                /* translators: %s: maximum size in MB. */
                'fileTooLarge'    => __('File is too large. Maximum size is %s MB.', 'arraysubs'),
                'genericError'    => __('Something went wrong. Please try again.', 'arraysubs'),
                /* translators: %s: formatted savings amount. */
                'discountHint'    => __('You save %s', 'arraysubs'),
                /* translators: %s: gift product name. */
                'freebieHint'     => __('Includes free gift: %s', 'arraysubs'),
                /* translators: 1: formatted amount still required, 2: unlocked reward. */
                'nextTierValue'   => __('Add %1$s more to unlock: %2$s', 'arraysubs'),
                /* translators: 1: number of additional items required, 2: unlocked reward. */
                'nextTierCount'   => __('Add %1$d more item(s) to unlock: %2$s', 'arraysubs'),
                'percentOff'      => __('%s%% off', 'arraysubs'),
                'amountOff'       => __('%s off', 'arraysubs'),
            ],
        ];
    }
}
