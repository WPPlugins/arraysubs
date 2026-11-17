<?php

/**
 * Module Products
 *
 * Keeps products whose type belongs to a switched-off module out of sale:
 * switching the module off moves its published products to draft, they stay
 * draft while it is off, and switching it back on restores the status each
 * product had. Existing subscriptions are untouched — the product's code
 * keeps loading, so renewals and portal views carry on as before.
 *
 * @package ArraySubs\Features\Modules\Services
 */

namespace ArraySubs\Features\Modules\Services;

defined('ABSPATH') || exit;

use ArraySubs\Features\Modules\Support\Registry;
use WC_Product;
use WC_Product_Factory;
use WP_Post;

/**
 * Class ModuleProducts
 */
class ModuleProducts
{
    /**
     * Enable auto-loading.
     *
     * @var bool
     */
    public static $loadable = true;

    /**
     * Post meta holding the status a product had before its module drafted it.
     */
    public const PREVIOUS_STATUS_META = '_arraysubs_module_previous_status';

    /**
     * Statuses that put a product on sale (now or on schedule).
     */
    private const SELLING_STATUSES = ['publish', 'future', 'pending', 'private'];

    /**
     * Constructor.
     */
    public function __construct()
    {
        add_action('arraysubs_modules_saved', [$this, 'syncProductStatuses'], 10, 2);

        // Keep them drafted however they are saved: admin edit, quick and
        // bulk edit, the WooCommerce REST API, imports, or plain wp_update_post.
        add_filter('wp_insert_post_data', [$this, 'keepPostDrafted'], 99, 2);
        add_action('woocommerce_before_product_object_save', [$this, 'keepProductObjectDrafted']);

        add_filter('product_type_selector', [$this, 'filterProductTypeSelector'], 999);
        add_filter('woocommerce_rest_pre_insert_product_object', [$this, 'rejectRestCreation'], 10, 3);
        add_filter('woocommerce_duplicate_product_exclude_meta', [$this, 'excludeFromDuplicates']);
        add_action('post_submitbox_misc_actions', [$this, 'renderPublishBoxNotice']);
        add_filter('admin_body_class', [$this, 'addLockedBodyClass']);
    }

    /**
     * Product types owned by each module, keyed by module ID.
     *
     * Translation-free, so it is safe to read at any point of the request.
     *
     * @return array<string, string[]>
     */
    public static function productTypes(): array
    {
        $types = [
            'subscription_box'    => ['arraysubs_subscription_box'],
            'subscription_bundle' => ['arraysubs_subscription_bundle'],
            'store_credit'        => ['arraysubs_store_credit'],
        ];

        /**
         * Filter the product types each module owns.
         *
         * While a module is switched off, products of its types are kept in
         * draft and the type is not offered for new products.
         *
         * @param array<string, string[]> $types Product type slugs keyed by module ID.
         */
        $filtered = apply_filters('arraysubs_module_product_types', $types);

        $normalized = [];

        foreach (is_array($filtered) ? $filtered : [] as $module_id => $module_types) {
            $module_id = sanitize_key((string) $module_id);

            if ('' === $module_id) {
                continue;
            }

            $normalized[$module_id] = array_values(array_filter(
                array_map('sanitize_key', array_filter((array) $module_types, 'is_scalar')),
                'strlen'
            ));
        }

        return $normalized;
    }

    /**
     * The switched-off module that owns a product type, or '' when none does.
     *
     * @param string $type Product type slug.
     * @return string
     */
    public static function disabledModuleForType(string $type): string
    {
        if ('' === $type) {
            return '';
        }

        foreach (self::productTypes() as $module_id => $types) {
            if (in_array($type, $types, true) && !arraysubs_is_module_enabled($module_id)) {
                return $module_id;
            }
        }

        return '';
    }

    /**
     * The switched-off module that owns a product, or '' when none does.
     *
     * Reads the stored product type term, so it works even when the
     * product's class is not loaded.
     *
     * @param int $product_id Product ID.
     * @return string
     */
    public static function disabledModuleForProduct(int $product_id): string
    {
        if ($product_id <= 0 || !self::canResolveProductTypes() || 'product' !== get_post_type($product_id)) {
            return '';
        }

        $type = WC_Product_Factory::get_product_type($product_id);

        return is_string($type) ? self::disabledModuleForType($type) : '';
    }

    /**
     * Whether a product's type can be read yet.
     *
     * WooCommerce caches a product's type for the rest of the request. Asked
     * before the `product_type` taxonomy is registered, it answers `simple`,
     * and every later lookup — including the product edit screen — would
     * then treat the product as simple.
     *
     * @return bool
     */
    private static function canResolveProductTypes(): bool
    {
        return class_exists(WC_Product_Factory::class) && taxonomy_exists('product_type');
    }

    /**
     * Draft or restore products when module switches change.
     *
     * @param array<string, bool> $states   Saved states, keyed by module ID.
     * @param array<string, bool> $previous States before the save.
     * @return void
     */
    public function syncProductStatuses($states, $previous): void
    {
        $previous = is_array($previous) ? $previous : [];

        foreach (self::productTypes() as $module_id => $types) {
            if (empty($types)) {
                continue;
            }

            $was_on = (bool) ($previous[$module_id] ?? true);

            if (!arraysubs_is_module_enabled($module_id)) {
                // Also catches products that reached a selling status by a
                // route that bypassed the save filters.
                $this->draftProducts($types);
            } elseif (!$was_on) {
                $this->restoreProducts($types);
            }
        }
    }

    /**
     * Force a draft on any save of a product owned by a switched-off module.
     *
     * @param array $data    Sanitized post data about to be written.
     * @param array $postarr Raw post array; `ID` is the post being updated.
     * @return array
     */
    public function keepPostDrafted($data, $postarr)
    {
        if (
            !is_array($data)
            || 'product' !== ($data['post_type'] ?? '')
            || !in_array($data['post_status'] ?? '', self::SELLING_STATUSES, true)
        ) {
            return $data;
        }

        $product_id = is_array($postarr) ? absint($postarr['ID'] ?? 0) : 0;

        if ('' !== self::disabledModuleForProduct($product_id)) {
            $data['post_status'] = 'draft';
        }

        return $data;
    }

    /**
     * Keep a product object drafted when WooCommerce saves it, including a
     * new product created through the REST API with a switched-off type.
     *
     * @param WC_Product $product Product being saved.
     * @return void
     */
    public function keepProductObjectDrafted($product): void
    {
        if (
            !$product instanceof WC_Product
            || !in_array($product->get_status('edit'), self::SELLING_STATUSES, true)
        ) {
            return;
        }

        if ('' !== self::disabledModuleForType((string) $product->get_type())) {
            $product->set_status('draft');
        }
    }

    /**
     * Hide switched-off modules' product types in the product editor.
     *
     * Only the product edit screen's type dropdown changes. Everywhere else
     * this filter is WooCommerce's list of known product types — REST
     * schemas, CSV export and import, product queries — and removing a type
     * there would hide or reject the drafted products themselves.
     *
     * The type stays (labelled as switched off) on the edit screen of an
     * existing product of that type; removing it there would make
     * WooCommerce select Simple and convert the product on the next save.
     *
     * @param array $types Product type labels keyed by slug.
     * @return array
     */
    public function filterProductTypeSelector($types)
    {
        if (!is_array($types) || !self::canResolveProductTypes() || !$this->isProductEditScreen()) {
            return $types;
        }

        $edited_type = $this->editedProductType();

        foreach (array_keys($types) as $type) {
            if ('' === self::disabledModuleForType((string) $type)) {
                continue;
            }

            if ($type !== $edited_type) {
                unset($types[$type]);
                continue;
            }

            $types[$type] = sprintf(
                /* translators: %s: product type label. */
                __('%s (module off)', 'arraysubs'),
                $types[$type]
            );
        }

        return $types;
    }

    /**
     * Refuse to create a product of a switched-off module's type through the
     * WooCommerce REST API. Updates to existing products are allowed and stay
     * drafted.
     *
     * @param WC_Product|\WP_Error $product  Product about to be saved.
     * @param \WP_REST_Request      $request  Request.
     * @param bool                  $creating Whether the product is new.
     * @return WC_Product|\WP_Error
     */
    public function rejectRestCreation($product, $request, $creating)
    {
        if (!$creating || !$product instanceof WC_Product) {
            return $product;
        }

        // WooCommerce REST builds a WC_Product_Simple for types without a
        // WC_Product_* class, so also check the type that was asked for.
        $requested = $request instanceof \WP_REST_Request ? $request->get_param('type') : null;
        $type      = is_string($requested) && '' !== $requested ? sanitize_key($requested) : (string) $product->get_type();

        if ('' !== self::disabledModuleForType($type)) {
            return new \WP_Error(
                'arraysubs_module_disabled',
                __('This product type belongs to a module that is switched off. Switch the module on to create these products.', 'arraysubs'),
                ['status' => 400]
            );
        }

        return $product;
    }

    /**
     * Don't copy the drafted-by-module marker to a duplicated product.
     *
     * @param string[] $meta_keys Meta keys WooCommerce skips when duplicating.
     * @return string[]
     */
    public function excludeFromDuplicates($meta_keys)
    {
        $meta_keys   = is_array($meta_keys) ? $meta_keys : [];
        $meta_keys[] = self::PREVIOUS_STATUS_META;

        return $meta_keys;
    }

    /**
     * Explain the lock inside the Publish box of a locked product.
     *
     * @param WP_Post $post Product being edited.
     * @return void
     */
    public function renderPublishBoxNotice($post): void
    {
        if (!$post instanceof WP_Post || 'product' !== $post->post_type) {
            return;
        }

        $module_id = self::disabledModuleForProduct((int) $post->ID);

        if ('' === $module_id) {
            return;
        }

        $modules = Registry::all();
        $title   = $modules[$module_id]['title'] ?? $module_id;
        ?>
        <div class="misc-pub-section arraysubs-module-product-notice">
            <div class="notice notice-warning inline">
                <p>
                    <strong>
                        <?php
                        printf(
                            /* translators: %s: module title. */
                            esc_html__('The %s module is switched off.', 'arraysubs'),
                            esc_html($title)
                        );
                        ?>
                    </strong>
                </p>
                <p><?php esc_html_e('This product stays a draft and cannot be published until the module is switched back on. Existing subscriptions to it keep renewing as before.', 'arraysubs'); ?></p>
                <?php if (current_user_can('manage_woocommerce') || current_user_can('manage_options')) : ?>
                    <p>
                        <a class="button button-primary" href="<?php echo esc_url(arraysubs_get_modules_admin_url()); ?>">
                            <?php esc_html_e('Go to Modules', 'arraysubs'); ?>
                        </a>
                    </p>
                <?php endif; ?>
            </div>
        </div>
        <?php
    }

    /**
     * Mark the edit screen of a locked product so its publish controls hide.
     *
     * @param string $classes Space-separated body classes.
     * @return string
     */
    public function addLockedBodyClass($classes)
    {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;

        if (!$screen || 'product' !== $screen->id || 'post' !== $screen->base) {
            return $classes;
        }

        $post_id = $this->editedProductId();

        if ($post_id > 0 && '' !== self::disabledModuleForProduct($post_id)) {
            $classes .= ' arraysubs-module-product-locked';
        }

        return $classes;
    }

    /**
     * Move every selling product of the given types to draft, remembering
     * each product's status so it can be restored.
     *
     * @param string[] $types Product type slugs.
     * @return void
     */
    private function draftProducts(array $types): void
    {
        foreach ($this->findProducts($types, self::SELLING_STATUSES) as $product_id) {
            $status = get_post_status($product_id);

            if (!in_array($status, self::SELLING_STATUSES, true)) {
                continue;
            }

            update_post_meta($product_id, self::PREVIOUS_STATUS_META, $status);
            wp_update_post([
                'ID'          => $product_id,
                'post_status' => 'draft',
            ]);
        }
    }

    /**
     * Restore products this service drafted to the status they had.
     *
     * Products the merchant moved on (trashed, or already republished) are
     * left as they are.
     *
     * @param string[] $types Product type slugs.
     * @return void
     */
    private function restoreProducts(array $types): void
    {
        // Clear the marker on every product that carries it, so a product the
        // merchant trashed or kept unfinished can't be republished by a later
        // off/on cycle; only products still in draft go back on sale.
        foreach ($this->findProducts($types, ['any', 'trash'], true) as $product_id) {
            $status = (string) get_post_meta($product_id, self::PREVIOUS_STATUS_META, true);
            delete_post_meta($product_id, self::PREVIOUS_STATUS_META);

            if (!in_array($status, self::SELLING_STATUSES, true) || 'draft' !== get_post_status($product_id)) {
                continue;
            }

            wp_update_post([
                'ID'          => $product_id,
                'post_status' => $status,
            ]);
        }
    }

    /**
     * IDs of products of the given types and statuses.
     *
     * @param string[] $types           Product type slugs.
     * @param string[] $statuses        Post statuses.
     * @param bool     $module_drafted  Only products this service drafted.
     * @return int[]
     */
    private function findProducts(array $types, array $statuses, bool $module_drafted = false): array
    {
        $args = [
            'post_type'        => 'product',
            'post_status'      => $statuses,
            'posts_per_page'   => -1,
            'fields'           => 'ids',
            'no_found_rows'    => true,
            'suppress_filters' => true,
            'tax_query'        => [
                [
                    'taxonomy' => 'product_type',
                    'field'    => 'slug',
                    'terms'    => $types,
                ],
            ],
        ];

        if ($module_drafted) {
            $args['meta_key'] = self::PREVIOUS_STATUS_META;
        }

        return array_map('intval', get_posts($args));
    }

    /**
     * Whether the current request renders the classic product editor
     * (new or existing product).
     *
     * @return bool
     */
    private function isProductEditScreen(): bool
    {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;

        return $screen && 'product' === $screen->id && 'post' === $screen->base;
    }

    /**
     * Product type of the product open on the edit screen, or ''.
     *
     * @return string
     */
    private function editedProductType(): string
    {
        $post_id = $this->editedProductId();

        if ($post_id <= 0 || !self::canResolveProductTypes() || 'product' !== get_post_type($post_id)) {
            return '';
        }

        $type = WC_Product_Factory::get_product_type($post_id);

        return is_string($type) ? $type : '';
    }

    /**
     * ID of the post open on an admin edit screen, or 0.
     *
     * Only decides what the screen displays; nothing is saved from it.
     *
     * @return int
     */
    private function editedProductId(): int
    {
        if (!is_admin()) {
            return 0;
        }

        global $post;

        if ($post instanceof WP_Post) {
            return (int) $post->ID;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only screen context.
        return isset($_GET['post']) ? absint(wp_unslash($_GET['post'])) : 0;
    }
}
