<?php

namespace ArraySubs\Features\MembersAccess\Services;

defined('ABSPATH') || exit;

/** Shared cache maintenance and safe rendering of saved content while off. */
class RuntimeSupport
{
    public static $loadable = true;

    public static $runsWhenModuleDisabled = true;

    public function __construct()
    {
        // Purchase conditions are also used by integrations outside this module.
        add_action('woocommerce_order_status_changed', [PurchaseHistory::class, 'onOrderStatusChanged']);

        if (arraysubs_is_members_access_enabled()) {
            return;
        }

        add_action('init', [$this, 'registerInactiveShortcode']);
        add_action('template_redirect', [$this, 'denyInactiveDownload']);
    }

    /** Keep saved wrappers from printing shortcode syntax after switch-off. */
    public function registerInactiveShortcode(): void
    {
        add_shortcode('arraysubs_restrict', [$this, 'renderContent']);
    }

    public function renderContent($atts, $content = null): string
    {
        $content = is_string($content) ? $content : '';

        return is_array($atts) && ($atts['prerendered'] ?? '') === 'true'
            ? $content : do_shortcode($content);
    }

    /** Saved protected URLs cannot grant files while member downloads are off. */
    public function denyInactiveDownload(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if (empty($_GET['arraysubs_download'])) {
            return;
        }

        wp_die(
            esc_html__('This download is currently unavailable.', 'arraysubs'),
            esc_html__('Download Error', 'arraysubs'),
            ['response' => 403]
        );
    }
}
