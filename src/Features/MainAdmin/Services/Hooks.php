<?php

/**
 * Class AppPage
 * 
 * @package ArraySubs
 * @since 1.0.0
 *
 * Handles the admin menu pages and assets for the ArraySubs plugin.
 * Creates and manages the main plugin menu, dashboard, and widget builder pages.
 */

namespace ArraySubs\Features\MainAdmin\Services;

use ArraySubs\Features\BillingContextRecovery\Services\RecoveryNotice;
use ArraySubs\Features\EasySetup\Services\PluginNotificationSettings;
use ArraySubs\Features\MainAdmin\REST\LicenseController;
use ArraySubs\Features\Modules\Support\Registry as ModuleRegistry;
use ArraySubs\Supports\Config;
use ArraySubs\Features\MainAdmin\Services\MenuConfig;
use ArraySubs\Features\RecurringBilling\Services\CronHealthMonitor;

if (! defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

class Hooks
{
    private const EXTERNAL_MENU_LINK_CLASS = 'arraysubs-external-menu-link';

    public static $loadable = true;

    private string $capability = 'manage_woocommerce';
    private string $menu_slug = 'arraysubs-mainadmin';
    private ?string $menu_icon = null;

    /**
     * Constructor.
     * 
     * Initializes the class by registering WordPress admin menu and asset hooks.
     */
    public function __construct()
    {
        add_action('admin_menu', [$this, 'registerMenu']);
        add_action('admin_notices', [$this, 'renderBillingNotices']);

        add_action('admin_enqueue_scripts', [$this, 'enqueueMenuIconStyles']);
        add_action('admin_enqueue_scripts', [$this, 'enqueueAssets'], 100);
    }

    /**
     * Show billing notices on Site Health Status and WooCommerce Scheduled Actions.
     */
    public function renderBillingNotices(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only screen detection.
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only tab detection.
        $tab = isset($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : '';
        $screen = get_current_screen();

        $show_notices = ($screen instanceof \WP_Screen && 'site-health' === $screen->id)
            ? '' === $tab
            : 'wc-status' === $page && 'action-scheduler' === $tab;

        if ($show_notices) {
            // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Both renderers return escaped notice markup.
            echo CronHealthMonitor::getAdminNoticeHtml(), RecoveryNotice::getAdminNoticeHtml();
        }
    }

    /**
     * Styles the custom ArraySubs menu icon to match native WordPress menu icons.
     *
     * The SVG is used as a mask so it inherits the active admin color scheme,
     * including the normal, hover, and active menu states.
     *
     * @return void
     */
    public function enqueueMenuIconStyles(): void
    {
        if (!is_admin()) {
            return;
        }

        $icon_url = $this->getMenuIcon();
        $selector = '#toplevel_page_' . $this->menu_slug;
        $styles = sprintf(
            '%1$s .wp-menu-image {' .
                'background-image: none !important;' .
                'background-color: #f3f1f1;' .
                '-webkit-mask: url("%2$s") center / 20px 20px no-repeat;' .
                'mask: url("%2$s") center / 20px 20px no-repeat;' .
                '}' .
                '%1$s:hover .wp-menu-image,' .
                '%1$s:focus-within .wp-menu-image,' .
                '%1$s.current .wp-menu-image,' .
                '%1$s.wp-has-current-submenu .wp-menu-image {background-color: #ffffff;} ',
            $selector,
            $icon_url
        );

        wp_register_style('arraysubs-admin-menu-icon', false, [], ARRAYSUBS_VERSION);
        wp_enqueue_style('arraysubs-admin-menu-icon');
        wp_add_inline_style('arraysubs-admin-menu-icon', $styles);
    }

    /**
     * Gets the SVG as a WordPress-compatible custom menu icon.
     *
     * @return string
     */
    private function getMenuIcon(): string
    {
        if (null !== $this->menu_icon) {
            return $this->menu_icon;
        }

        $this->menu_icon = Config::get('plugin.url') . 'arraysubs-admin-menu-icon.webp';

        return $this->menu_icon;
    }

    /**
     * Enqueues the required CSS and JavaScript files.
     *
     * @param string $hook The current admin page hook.
     * @return void
     */
    public function enqueueAssets($hook): void
    {
        // Only load on app page
        if (
            !is_admin() ||
            !current_user_can($this->capability) ||
            $hook !== 'toplevel_page_' . $this->menu_slug
        ) {
            return;
        }

        wp_enqueue_media();
        wp_enqueue_editor();

        // Load dependencies and version from webpack asset file.
        $asset_file = Config::get('plugin.public_path') . 'build/admin/mainadmin.asset.php';
        $asset = file_exists($asset_file) ? require $asset_file : ['dependencies' => ['arraysubs-boot'], 'version' => ARRAYSUBS_VERSION];

        // Enqueue main CSS
        wp_enqueue_style(
            'arraysubs-mainadmin',
            Config::get('plugin.public_url') . 'build/admin/mainadmin.css',
            [],
            $asset['version']
        );

        // Enqueue main JS - webpack will lazy load chunks automatically
        wp_enqueue_script(
            'arraysubs-mainadmin',
            Config::get('plugin.public_url') . 'build/admin/mainadmin.js',
            array_merge($asset['dependencies'], ['arraysubs-boot', 'wp-element']),
            $asset['version'],
            true
        );

        // Load translations for React components
        wp_set_script_translations(
            'arraysubs-mainadmin',
            'arraysubs',
            Config::get('plugin.path') . 'languages'
        );

        // Pass menu config to JavaScript
        $json_flags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
        $gateway_health_fragment = '#/renewal-flow/gateway-logs';
        $gateway_health_url = admin_url('admin.php?page=' . $this->menu_slug . $gateway_health_fragment);

        wp_add_inline_script(
            'arraysubs-mainadmin',
            'window.arraySubs.menu = ' . wp_json_encode([
                'items' => MenuConfig::getMenuItems(),
            ], $json_flags) . ';' .
                'window.arraySubs.shortcodes = ' . wp_json_encode($this->getShortcodeRegistry(), $json_flags) . ';' .
                'window.arraySubs.billingNotices = ' . wp_json_encode(
                    CronHealthMonitor::getAdminNoticeHtml($gateway_health_fragment) .
                        RecoveryNotice::getAdminNoticeHtml($gateway_health_url),
                    $json_flags
                ) . ';' .
                'window.arraySubs.emails = ' . wp_json_encode($this->getEmailRegistry(), $json_flags) . ';' .
                'window.arraySubs.generalSettingsButtonTextFields = ' . wp_json_encode(
                    apply_filters('arraysubs_general_settings_button_text_fields', []),
                    $json_flags
                ) . ';' .
                'window.arraySubs.showProOffer = ' . wp_json_encode(!LicenseController::status(), $json_flags) . ';' .
                'window.arraySubs.easySetup = ' . wp_json_encode([
                    'hasMultiplePublishedSubscriptionProducts' => arraysubs_has_multiple_published_subscription_products(),
                    'adminName'                                => PluginNotificationSettings::getCurrentAdminName(),
                    'adminEmail'                               => arraysubs_get_admin_email(),
                ], $json_flags) . ';' .
                'window.arraySubs.modules = ' . wp_json_encode($this->getModuleStates(), $json_flags) . ';' .
                'window.arraySubs.plans = ' . wp_json_encode([
                    'canCreate' => current_user_can('edit_products') && current_user_can('publish_products'),
                ], $json_flags) . ';',
            'before'
        );
    }

    /**
     * Registered ArraySubs emails, including emails from active Pro features.
     *
     * @return array<string, mixed>
     */
    private function getEmailRegistry(): array
    {
        $items = [];

        if (function_exists('WC') && WC()) {
            foreach (WC()->mailer()->get_emails() as $key => $email) {
                if (!$email instanceof \WC_Email || strpos($email->id, 'arraysubs_') !== 0) {
                    continue;
                }

                $items[] = [
                    'id'          => $email->id,
                    'title'       => wp_strip_all_tags($email->get_title()),
                    'description' => wp_strip_all_tags($email->get_description()),
                    'isCustomer'  => $email->is_customer_email(),
                    'recipient'   => $email->is_customer_email()
                        ? __('Customer', 'arraysubs')
                        : (wp_strip_all_tags($email->get_recipient()) ?: __('Store administrator', 'arraysubs')),
                    // WooCommerce uses the registry key, which can differ from the email ID.
                    'section'     => strtolower($key),
                ];
            }
        }

        return [
            'items'       => $items,
            'settingsUrl' => admin_url('admin.php?page=wc-settings&tab=email'),
        ];
    }

    /**
     * Module states for the admin app's route gates, keyed by module ID.
     *
     * @return array<string, array{title: string, enabled: bool, available: bool, toggleable: bool}>|object
     */
    private function getModuleStates()
    {
        $modules = [];

        foreach (ModuleRegistry::adminPayload()['modules'] as $module) {
            $modules[$module['id']] = [
                'title'      => $module['title'],
                'enabled'    => (bool) $module['enabled'],
                'available'  => (bool) $module['available'],
                'toggleable' => (bool) $module['toggleable'],
            ];
        }

        // Encode an empty map as {} rather than [].
        return $modules ?: (object) [];
    }

    /**
     * Get shortcode registry data for the admin UI.
     *
     * @return array<int, array<string, mixed>>
     */
    private function getShortcodeRegistry(): array
    {
        $shortcodes = apply_filters('arraysubs_shortcode_registry', []);

        if (!is_array($shortcodes)) {
            return [];
        }

        usort(
            $shortcodes,
            static function ($left, $right): int {
                $left_title = is_array($left) && isset($left['title']) ? (string) $left['title'] : '';
                $right_title = is_array($right) && isset($right['title']) ? (string) $right['title'] : '';

                return strcasecmp($left_title, $right_title);
            }
        );

        return $shortcodes;
    }

    /**
     * Registers the plugin's admin menu and submenu pages.
     *
     * Creates the main menu item and adds Dashboard and Widget Builder as submenus.
     *
     * @return void
     */
    public function registerMenu(): void
    {
        global $submenu;

        add_menu_page(
            esc_html__('Dashboard', 'arraysubs'),
            esc_html__('ArraySubs', 'arraysubs'),
            $this->capability,
            $this->menu_slug,
            [$this, 'render'],
            $this->getMenuIcon(),
            30
        );

        // Register submenus from MenuConfig
        $menuItems = MenuConfig::getMenuItems();
        foreach ($menuItems as $item) {
            $item_visibility = isset($item['visiblity']) ? (int) $item['visiblity'] : 1;

            if (0 === $item_visibility) {
                continue;
            }

            if (isset($item['url'])) {
                if (current_user_can($this->capability)) {
                    $title = esc_html($item['title']);
                    $item_class = sanitize_html_class('arraysubs-menu-link-' . $item['id']);
                    // WordPress renders submenu URLs directly when no page callback is registered.
                    $submenu[$this->menu_slug][] = [
                        $title . ' <span class="screen-reader-text">' . esc_html__('(opens in a new tab)', 'arraysubs') . '</span>',
                        $this->capability,
                        esc_url($item['url']),
                        $title,
                        self::EXTERNAL_MENU_LINK_CLASS . ' ' . $item_class,
                    ];
                    add_action('admin_footer', [$this, 'setExternalMenuLinkTargets']);
                }
                continue;
            }

            $path = $item['path'] ?? '/';

            if (isset($item['children']) && is_array($item['children'])) {
                foreach ($item['children'] as $child) {
                    $child_visibility = isset($child['visiblity']) ? (int) $child['visiblity'] : 1;

                    if (0 !== $child_visibility && isset($child['path']) && is_string($child['path'])) {
                        $path = $child['path'];
                        break;
                    }
                }
            }

            add_submenu_page(
                $this->menu_slug,
                esc_html($item['title']),
                esc_html($item['title']),
                $this->capability,
                $this->menu_slug . '#' . $path,
                [$this, 'render']
            );
        }

        // Remove the duplicate first submenu created by add_menu_page
        remove_submenu_page($this->menu_slug, $this->menu_slug);
    }

    /**
     * Set the new-tab attributes on links rendered by the WordPress sidebar.
     */
    public function setExternalMenuLinkTargets(): void
    {
        $selector = '#toplevel_page_' . $this->menu_slug . ' .wp-submenu a.' . self::EXTERNAL_MENU_LINK_CLASS;

        wp_print_inline_script_tag(
            'document.querySelectorAll(' . wp_json_encode($selector) . ').forEach(function (link) {
                link.target = "_blank";
                link.rel = "noopener noreferrer";
            });',
            ['id' => 'arraysubs-external-menu-links']
        );
    }

    /**
     * Renders the app page content with react router.
     *
     * @return void
     */
    public function render(): void
    {
        $view_file = dirname(__DIR__) . '/views/mainadmin.php';
        $fs = \ArraySubs\Supports\FileSystem::getInstance();
        if ($fs->exists($view_file)) {
            include $view_file;
        }
    }
}
