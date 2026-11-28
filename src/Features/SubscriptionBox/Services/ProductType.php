<?php

/**
 * Subscription Box Product Type
 *
 * Registers the `arraysubs_subscription_box` WooCommerce product type,
 * renders the General-tab settings (billing schedule + box configuration
 * summary/modal root), and persists product meta on save.
 *
 * @package ArraySubs\Features\SubscriptionBox\Services
 */

namespace ArraySubs\Features\SubscriptionBox\Services;

use ArraySubs\Supports\Config;
use ArraySubs\Supports\RenewalSegmentPlan as SegmentPlan;

defined('ABSPATH') || exit;

/**
 * WC product object for subscription boxes.
 */
class SubscriptionBoxProduct extends \WC_Product_Simple
{
    /**
     * Custom type slug so admin reloads keep the dropdown selection.
     *
     * @return string
     */
    public function get_type()
    {
        return BoxConfig::PRODUCT_TYPE;
    }

    /**
     * Boxes are priced by the customer's selection, so an empty stored price
     * must not make them unpurchasable. A valid step config is required.
     *
     * The `woocommerce_is_purchasable` filter is applied exactly as
     * `WC_Product::is_purchasable()` does it, so access-restriction features
     * (Member Access shop rules) can still block a box.
     *
     * @return bool
     */
    public function is_purchasable()
    {
        $purchasable = true;

        if (!$this->exists()) {
            $purchasable = false;
        } elseif ('publish' !== $this->get_status() && !current_user_can('edit_post', $this->get_id())) {
            $purchasable = false;
        } elseif (BoxConfig::getConfig($this->get_id()) === null) {
            $purchasable = false;
        }

        return apply_filters('woocommerce_is_purchasable', $purchasable, $this);
    }

    /**
     * One box per cart line; quantity is always 1.
     *
     * @param string $context Request context.
     * @return bool
     */
    public function get_sold_individually($context = 'view')
    {
        return true;
    }

    /**
     * Boxes have no regular price: a box costs the total of its contents.
     *
     * Saving a box clears its stored prices, and a product save writes these
     * empty values, but a price can still be left in the product meta, for
     * example by a database import or a direct meta write. It is never read,
     * so a box is never presented as on sale: no sale flash, no
     * struck-through price in the cart, and coupons that exclude sale items
     * still apply to it.
     *
     * @param string $context Request context.
     * @return string
     */
    public function get_regular_price($context = 'view')
    {
        return '';
    }

    /**
     * Boxes have no sale price (see get_regular_price()).
     *
     * @param string $context Request context.
     * @return string
     */
    public function get_sale_price($context = 'view')
    {
        return '';
    }

    /**
     * The box must be assembled on the product page.
     *
     * @return string
     */
    public function add_to_cart_url()
    {
        return get_permalink($this->get_id());
    }

    /**
     * Disable archive AJAX add-to-cart; the builder lives on the product page.
     *
     * @param string $feature Feature slug.
     * @return bool
     */
    public function supports($feature)
    {
        if ('ajax_add_to_cart' === $feature) {
            return false;
        }
        return parent::supports($feature);
    }
}

/**
 * Admin-side registration + persistence for the box product type
 */
class ProductType
{
    public static $loadable = true;

    /** Billing periods offered for boxes (no lifetime — boxes always renew). */
    private const PERIODS = ['day', 'week', 'month', 'year'];

    public function __construct()
    {
        add_action('init', [$this, 'registerProductMeta']);
        add_filter('product_type_selector', [$this, 'addProductType']);
        add_filter('woocommerce_product_class', [$this, 'productClass'], 10, 2);
        add_action('woocommerce_product_options_general_product_data', [$this, 'renderGeneralTabFields']);
        add_action('woocommerce_process_product_meta', [$this, 'saveProductMeta'], 15);
        add_action('admin_enqueue_scripts', [$this, 'enqueueAdminAssets'], 20);

        // The box feature owns the subscription engine meta for its type —
        // keep the core saver from deleting/rewriting it on every save.
        add_filter('arraysubs_skip_subscription_product_save', [$this, 'skipCoreSubscriptionSave'], 10, 2);

        // Announce the type so core can guard a product-type change away from
        // it while the resulting subscription settings are still invalid.
        add_filter('arraysubs_subscription_engine_owner_product_types', [$this, 'registerEngineOwnerType']);
    }

    /**
     * Register the box type as an owner of the subscription engine meta.
     *
     * @param array $types Product type slugs.
     * @return array
     */
    public function registerEngineOwnerType($types): array
    {
        $types = is_array($types) ? $types : [];
        $types[] = BoxConfig::PRODUCT_TYPE;

        return $types;
    }

    /**
     * Skip the free plugin's subscription meta saver for box product saves.
     *
     * @param bool $skip    Current skip state.
     * @param int  $post_id Product ID.
     */
    public function skipCoreSubscriptionSave($skip, $post_id): bool
    {
        if ($skip) {
            return true;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- caller verified the WC save nonce.
        $product_type = isset($_POST['product-type']) ? sanitize_key(wp_unslash($_POST['product-type'])) : '';

        return $product_type === BoxConfig::PRODUCT_TYPE;
    }

    /**
     * Register the config meta with sanitize/auth callbacks.
     */
    public function registerProductMeta(): void
    {
        register_post_meta('product', BoxConfig::META_CONFIG, [
            'type'              => 'string',
            'single'            => true,
            'show_in_rest'      => false,
            'default'           => '',
            'sanitize_callback' => [BoxConfig::class, 'sanitizeConfigJson'],
            'auth_callback'     => static function () {
                return current_user_can('edit_products');
            },
        ]);
    }

    /**
     * Add the dropdown entry.
     *
     * @param array $types Product types.
     */
    public function addProductType(array $types): array
    {
        $types[BoxConfig::PRODUCT_TYPE] = __('Subscription Box [ArraySubs]', 'arraysubs');
        return $types;
    }

    /**
     * Map the type slug to the product class.
     */
    public function productClass(string $classname, string $product_type): string
    {
        if ($product_type === BoxConfig::PRODUCT_TYPE) {
            return SubscriptionBoxProduct::class;
        }
        return $classname;
    }

    /**
     * Render the General-tab section (billing schedule + box details).
     */
    public function renderGeneralTabFields(): void
    {
        global $post;

        if (!$post instanceof \WP_Post || $post->post_type !== 'product') {
            return;
        }

        include dirname(__DIR__) . '/views/general-tab.php';
    }

    /**
     * Persist box meta on product save (priority 15 — after the free plugin's
     * subscription save at 10, which deletes engine meta for non-posted fields).
     *
     * @param int $post_id Product ID.
     */
    public function saveProductMeta(int $post_id): void
    {
        if (
            !isset($_POST['woocommerce_meta_nonce'])
            || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['woocommerce_meta_nonce'])), 'woocommerce_save_data')
        ) {
            return;
        }

        $product_type = isset($_POST['product-type']) ? sanitize_key(wp_unslash($_POST['product-type'])) : '';

        if ($product_type !== BoxConfig::PRODUCT_TYPE) {
            // Type switched away: drop the marker, keep the config for a switch back.
            if (get_post_meta($post_id, BoxConfig::META_MARKER, true) === 'yes') {
                delete_post_meta($post_id, BoxConfig::META_MARKER);
            }
            return;
        }

        $config_json = null;
        if (isset($_POST[BoxConfig::META_CONFIG])) {
            // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- deep-sanitized in sanitizeConfigJson.
            $config_json = BoxConfig::sanitizeConfigJson(wp_unslash($_POST[BoxConfig::META_CONFIG]));
            $labels_valid = BoxConfig::validateLabels(json_decode($config_json, true) ?: []);
            if (is_wp_error($labels_valid)) {
                \WC_Admin_Meta_Boxes::add_error($labels_valid->get_error_message());
                return;
            }
        }
        self::persistConfiguration($post_id, $config_json);
    }

    /**
     * Save configuration from an already authorized product creation workflow.
     */
    public static function saveConfiguration(int $post_id, array $config): void
    {
        $config = BoxConfig::sanitizeConfig($config);
        $labels_valid = BoxConfig::validateLabels($config);
        if (is_wp_error($labels_valid)) {
            throw new \InvalidArgumentException($labels_valid->get_error_message());
        }
        self::persistConfiguration($post_id, BoxConfig::sanitizeConfigJson($config));
    }

    /** A null config leaves the existing builder configuration untouched. */
    private static function persistConfiguration(int $post_id, ?string $config_json): void
    {
        // Marker + engine opt-in. The engine treats the box like any other
        // subscription product (checkout creation, renewals, portal).
        update_post_meta($post_id, BoxConfig::META_MARKER, 'yes');
        update_post_meta($post_id, '_is_subscription', 'yes');

        // Boxes have no trial / product-level signup fee / renewal-price switch.
        // (Child signup fees are summed at add-to-cart when enabled.)
        update_post_meta($post_id, '_trial_length', 0);
        update_post_meta($post_id, '_signup_fee', 0);
        delete_post_meta($post_id, '_enable_renewal_price');

        // Dynamic pricing: one box per order line, no stored price.
        update_post_meta($post_id, '_sold_individually', 'yes');
        update_post_meta($post_id, '_price', '');
        update_post_meta($post_id, '_regular_price', '');
        update_post_meta($post_id, '_sale_price', '');

        // The builder config JSON (hidden input synced by the React editor).
        // The schedule and renewal-sync blocks inside it are the single source
        // of truth; they are mirrored onto engine meta below.
        if ($config_json !== null) {
            update_post_meta($post_id, BoxConfig::META_CONFIG, wp_slash($config_json));

            $decoded = $config_json !== '' ? json_decode($config_json, true) : null;

            self::syncScheduleMeta($post_id, is_array($decoded) ? $decoded : null);
            self::syncRenewalSyncMeta($post_id, is_array($decoded) ? $decoded : null);

            if (empty($decoded['steps']) && class_exists('\WC_Admin_Meta_Boxes')) {
                \WC_Admin_Meta_Boxes::add_error(
                    esc_html__('Subscription Box: add at least one box step with a product or category element — the product stays unpurchasable until the box is configured.', 'arraysubs')
                );
            }
        }

        if (function_exists('arraysubs_add_global_note')) {
            $product = wc_get_product($post_id);
            arraysubs_add_global_note(
                sprintf(
                    /* translators: 1: product ID, 2: product name. */
                    __('Subscription Box #%1$d settings updated for %2$s.', 'arraysubs'),
                    $post_id,
                    esc_html($product ? $product->get_name() : ('#' . $post_id))
                ),
                'private',
                get_current_user_id(),
                [],
                'product'
            );
        }
    }

    /**
     * Mirror the modal's schedule block onto the engine's subscription meta.
     *
     * @param int        $post_id Product ID.
     * @param array|null $config  Sanitized config.
     */
    private static function syncScheduleMeta(int $post_id, ?array $config): void
    {
        $schedule = is_array($config) && isset($config['schedule'])
            ? $config['schedule']
            : BoxConfig::defaultSchedule();

        update_post_meta($post_id, '_subscription_period', $schedule['period']);
        update_post_meta($post_id, '_subscription_interval', (int) $schedule['interval']);
        update_post_meta($post_id, '_subscription_length', (int) $schedule['length']);
        do_action('arraysubs_compound_subscription_schedule_saved', $post_id, $schedule);
    }

    /**
     * Mirror the modal's renewal-sync block onto the SegmentPlan meta keys the
     * existing Flexible Renewal Sync engine reads.
     *
     * @param int        $post_id Product ID.
     * @param array|null $config  Sanitized config.
     */
    private static function syncRenewalSyncMeta(int $post_id, ?array $config): void
    {
        if (!class_exists(SegmentPlan::class)) {
            return;
        }

        $sync = is_array($config) && isset($config['renewal_sync']) ? $config['renewal_sync'] : null;

        if ($sync === null || empty($sync['enabled'])) {
            delete_post_meta($post_id, SegmentPlan::META_ENABLED);
            return;
        }

        $schedule = $config['schedule'] ?? BoxConfig::defaultSchedule();
        $cycle_days = SegmentPlan::getNominalCycleDays((string) $schedule['period'], (int) $schedule['interval']);
        $slider_days = max(SegmentPlan::MIN_CYCLE_DAYS, $cycle_days);

        [$seg1, $seg2] = ((int) $sync['seg1_end'] >= 1 && (int) $sync['seg2_end'] >= 1)
            ? SegmentPlan::sanitizeBoundaries((int) $sync['seg1_end'], (int) $sync['seg2_end'], $slider_days)
            : SegmentPlan::getDefaultBoundaries($slider_days);
        $active_count = count(array_filter([$sync['seg1_active'], $sync['seg2_active'], $sync['seg3_active']]));
        if ($active_count === 2) {
            $seg1 = SegmentPlan::sanitizeSingleBoundary((int) $sync['seg1_end'], $slider_days);
        }

        update_post_meta($post_id, SegmentPlan::META_ENABLED, 'yes');
        update_post_meta($post_id, SegmentPlan::META_SEG1_END, $seg1);
        update_post_meta($post_id, SegmentPlan::META_SEG2_END, $seg2);
        update_post_meta($post_id, SegmentPlan::META_SEG1_ACTIVE, !empty($sync['seg1_active']) ? 'yes' : 'no');
        update_post_meta($post_id, SegmentPlan::META_SEG2_ACTIVE, !empty($sync['seg2_active']) ? 'yes' : 'no');
        update_post_meta($post_id, SegmentPlan::META_SEG3_ACTIVE, !empty($sync['seg3_active']) ? 'yes' : 'no');
    }

    /**
     * Enqueue the admin bundle on product edit screens.
     *
     * @param string $hook_suffix Current admin page.
     */
    public function enqueueAdminAssets(string $hook_suffix): void
    {
        if (!in_array($hook_suffix, ['post.php', 'post-new.php'], true)) {
            return;
        }

        $screen = get_current_screen();
        if (!$screen || $screen->id !== 'product') {
            return;
        }

        $asset_file = Config::get('plugin.public_path') . 'build/admin/subscription-box.asset.php';
        $asset = file_exists($asset_file)
            ? require $asset_file
            : ['dependencies' => ['wp-element', 'wp-i18n'], 'version' => ARRAYSUBS_VERSION];

        wp_enqueue_style(
            'arraysubs-subscription-box-admin',
            Config::get('plugin.public_url') . 'build/admin/subscription-box.css',
            ['woocommerce_admin_styles'],
            $asset['version']
        );

        wp_enqueue_script(
            'arraysubs-subscription-box-admin',
            Config::get('plugin.public_url') . 'build/admin/subscription-box.js',
            array_unique(array_merge($asset['dependencies'], ['jquery', 'wc-admin-product-meta-boxes'])),
            $asset['version'],
            true
        );

        wp_set_script_translations(
            'arraysubs-subscription-box-admin',
            'arraysubs',
            Config::get('plugin.path') . 'languages'
        );

        $runtime = [
            'flexibleSubscriptionAvailable' => (bool) apply_filters('arraysubs_flexible_subscription_available', false),
            'nonce'          => wp_create_nonce('wp_rest'),
            'apiUrl'         => rest_url('arraysubs/v1/'),
            'currencySymbol' => html_entity_decode(get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8'),
            'uploadMaxMb'    => max(1, (int) floor(wp_max_upload_size() / MB_IN_BYTES)),
        ];

        $flags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
        wp_add_inline_script(
            'arraysubs-subscription-box-admin',
            'window.arraySubsBox = ' . wp_json_encode($runtime, $flags) . ';',
            'before'
        );
    }
}
