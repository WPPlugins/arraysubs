<?php

/**
 * HPOS order editor hooks.
 *
 * @package ArraySubs\Features\SubscriptionAdmin\Services
 */

namespace ArraySubs\Features\SubscriptionAdmin\Services;

defined('ABSPATH') || exit;

use Automattic\WooCommerce\Utilities\OrderUtil;

/**
 * Keep WordPress post autosave behavior out of the WooCommerce HPOS editor.
 */
class HposOrderEditorHooks
{
    /**
     * Enable auto-loading via AbstractLoader.
     *
     * @var bool
     */
    public static $loadable = true;

    /**
     * Register hooks.
     */
    public function __construct()
    {
        add_action('admin_enqueue_scripts', [$this, 'disablePostAutosave'], 100);
    }

    /**
     * Disable unsupported post autosaving on an HPOS order edit screen.
     *
     * WooCommerce loads WordPress's `post` script for third-party compatibility
     * and its `autosave` script for lost-connection handling. The HPOS form is
     * not a post form, however, so core submits an empty post autosave and then
     * requests a sample permalink without the nonce or fields that a post edit
     * screen provides. Suspending the save engines leaves the heartbeat, order
     * lock, lost-connection UI, and the enqueued compatibility scripts intact.
     *
     * @param string $hook_suffix Current admin page hook suffix.
     * @return void
     */
    public function disablePostAutosave(string $hook_suffix): void
    {
        if (
            'woocommerce_page_wc-orders' !== $hook_suffix
            || !class_exists(OrderUtil::class)
            || !OrderUtil::custom_orders_table_usage_is_enabled()
        ) {
            return;
        }

        $screen = get_current_screen();
        $action = '';
        $order_id = 0;

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen scoping.
        if (isset($_GET['action']) && is_string($_GET['action'])) {
            $action = sanitize_key(wp_unslash($_GET['action']));
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen scoping.
        if (isset($_GET['id']) && is_string($_GET['id'])) {
            $order_id = absint(wp_unslash($_GET['id']));
        }

        if (
            !$screen
            || 'woocommerce_page_wc-orders' !== $screen->id
            || 'edit' !== $action
            || $order_id <= 0
            || !function_exists('wc_get_order')
            || !wp_script_is('post', 'enqueued')
            || !wp_script_is('autosave', 'enqueued')
        ) {
            return;
        }

        $order = wc_get_order($order_id);
        if (!($order instanceof \WC_Order)) {
            return;
        }

        $order_type = get_post_type_object($order->get_type());
        $can_edit_order = $order_type && current_user_can($order_type->cap->edit_post, $order_id);

        if (!$can_edit_order && !current_user_can('manage_woocommerce')) {
            return;
        }

        wp_add_inline_script(
            'autosave',
            <<<'JS'
(function ($, wp) {
    'use strict';

    if (!$ || !wp || !wp.autosave) {
        return;
    }

    if (wp.autosave.local && typeof wp.autosave.local.suspend === 'function') {
        wp.autosave.local.suspend();
    }

    if (wp.autosave.server && typeof wp.autosave.server.suspend === 'function') {
        wp.autosave.server.suspend();
    }

    $(document).off('after-autosave.update-post-slug');
})(window.jQuery, window.wp);
JS,
            'after'
        );
    }
}
