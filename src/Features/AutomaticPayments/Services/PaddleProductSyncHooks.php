<?php

/**
 * Paddle Product Sync Hooks
 *
 * Synchronizes eligible ArraySubs products with Paddle after WooCommerce has
 * persisted the complete simple-product configuration.
 *
 * @package ArraySubs\Features\AutomaticPayments\Services
 * @since 1.0.0
 */

namespace ArraySubs\Features\AutomaticPayments\Services;

defined('ABSPATH') || exit;

use ArraySubs\Features\AutomaticPayments\Gateways\Paddle\PaddleGateway;

/**
 * Paddle product-save integration.
 */
class PaddleProductSyncHooks
{
    /**
     * Enable auto-loading via AbstractLoader.
     *
     * @var bool
     */
    public static $loadable = true;

    /**
     * Products whose sync failure was already reported in this request.
     *
     * @var array<int, bool>
     */
    private array $reported_errors = [];

    /**
     * Register product-save hooks after all product metadata savers.
     */
    public function __construct()
    {
        add_action('woocommerce_process_product_meta', [$this, 'syncSimpleProduct'], 100, 1);
    }

    /**
     * Sync an eligible simple product after an authenticated admin save.
     *
     * @param int $product_id Product ID.
     * @return void
     */
    public function syncSimpleProduct(int $product_id): void
    {
        if (! $this->isAuthorizedSimpleSave($product_id)) {
            return;
        }

        // Validation refused this save, so the product is still in whatever
        // state it was before. Syncing it now would fail on the half-written
        // configuration and stack a second, scarier notice on top of the real
        // error the merchant has to fix.
        if (function_exists('arraysubs_is_blocked_product_save') && arraysubs_is_blocked_product_save($product_id)) {
            return;
        }

        $product = $this->loadEligibleProduct($product_id, 'simple');

        if (! $product instanceof \WC_Product) {
            return;
        }

        $this->syncProduct($product);
    }

    /**
     * Verify the exact WooCommerce simple-product save request.
     *
     * @param int $product_id Product ID.
     * @return bool
     */
    private function isAuthorizedSimpleSave(int $product_id): bool
    {
        if (! $this->isAuthenticatedAdminRequest() || $product_id <= 0) {
            return false;
        }

        if (! isset($_POST['post_ID'], $_POST['woocommerce_meta_nonce'])) {
            return false;
        }

        $posted_product_id = absint(wp_unslash($_POST['post_ID']));
        $nonce             = sanitize_text_field(wp_unslash($_POST['woocommerce_meta_nonce']));

        return $product_id === $posted_product_id
            && wp_verify_nonce($nonce, 'woocommerce_save_data')
            && current_user_can('edit_post', $product_id);
    }

    /**
     * Whether this is an authenticated WooCommerce admin request.
     *
     * @return bool
     */
    private function isAuthenticatedAdminRequest(): bool
    {
        if (! is_admin() || ! is_user_logged_in()) {
            return false;
        }

        return ! (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE);
    }

    /**
     * Load a fresh, published recurring ArraySubs product of the exact type.
     *
     * @param int    $product_id    Product or variation ID.
     * @param string $expected_type Expected WooCommerce product type.
     * @return \WC_Product|null
     */
    private function loadEligibleProduct(int $product_id, string $expected_type): ?\WC_Product
    {
        if (
            ! function_exists('wc_get_product_object')
            || ! function_exists('arraysubs_is_subscription_product')
            || ! function_exists('arraysubs_get_product_subscription_data')
        ) {
            return null;
        }

        $post_type = 'variation' === $expected_type ? 'product_variation' : 'product';

        if ($post_type !== get_post_type($product_id)) {
            return null;
        }

        $product_type = \WC_Product_Factory::get_product_type($product_id);

        if ($expected_type !== $product_type) {
            return null;
        }

        // Construct a new instance instead of accepting WooCommerce's optional
        // request-level product cache, which may predate later metadata savers.
        $product = wc_get_product_object($product_type, $product_id);

        if (
            ! $product instanceof \WC_Product
            || ! $product->is_type($expected_type)
            || 'publish' !== $product->get_status()
            || ! arraysubs_is_subscription_product($product)
        ) {
            return null;
        }

        $subscription_data = arraysubs_get_product_subscription_data($product);
        $period            = is_array($subscription_data)
            ? sanitize_key((string) ($subscription_data['period'] ?? ''))
            : '';

        if (! in_array($period, ['day', 'week', 'month', 'year'], true)) {
            return null;
        }

        return $product;
    }

    /**
     * Resolve Paddle and synchronize the product.
     *
     * @param \WC_Product $product Product or variation.
     * @return void
     */
    private function syncProduct(\WC_Product $product): void
    {
        $gateway = GatewayRegistry::get('arraysubs_paddle');

        if (
            ! $gateway instanceof PaddleGateway
            || ! $gateway->isGatewayEnabled()
            || $gateway->gatewayNeedsSetup()
        ) {
            return;
        }

        try {
            $result = $gateway->syncProduct($product);
        } catch (\Throwable) {
            $this->addSyncError($product->get_id());
            return;
        }

        if (! is_array($result) || true !== ($result['success'] ?? false)) {
            $this->addSyncError($product->get_id());
        }
    }

    /**
     * Add a generic, escaped WooCommerce admin error once per product.
     *
     * Provider responses stay in the dedicated sanitized sync log and are not
     * echoed into the product editor.
     *
     * @param int $product_id Product or variation ID.
     * @return void
     */
    private function addSyncError(int $product_id): void
    {
        if (
            isset($this->reported_errors[$product_id])
            || ! class_exists('\WC_Admin_Meta_Boxes')
        ) {
            return;
        }

        $this->reported_errors[$product_id] = true;

        // WooCommerce escapes nothing it is handed, so the message is escaped
        // here and only the log link is allowed through as markup.
        \WC_Admin_Meta_Boxes::add_error(
            sprintf(
                /* translators: 1: WooCommerce product or variation ID, 2: link to the Paddle sync log. */
                esc_html__('Paddle catalogue synchronization failed for product #%1$d. %2$s, then save the product again.', 'arraysubs'),
                $product_id,
                '<a href="' . esc_url($this->getSyncLogUrl()) . '">'
                    . esc_html__('Review the Paddle sync log', 'arraysubs')
                    . '</a>'
            )
        );
    }

    /**
     * WooCommerce log viewer filtered to the Paddle catalogue sync source.
     *
     * @return string
     */
    private function getSyncLogUrl(): string
    {
        return add_query_arg(
            [
                'page'   => 'wc-status',
                'tab'    => 'logs',
                'source' => 'arraysubs_paddle_sync',
            ],
            admin_url('admin.php')
        );
    }
}
