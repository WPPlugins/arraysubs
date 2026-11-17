<?php

/**
 * Keep WooCommerce's inactive Mini-Cart fallback from loading its interactive module.
 *
 * @package ArraySubs\Features\SubscriptionCheckout\Services
 */

namespace ArraySubs\Features\SubscriptionCheckout\Services;

defined('ABSPATH') || exit;

use WP_HTML_Tag_Processor;

class MiniCartCompatibility
{
    /**
     * Enable service loading.
     *
     * @var bool
     */
    public static $loadable = true;

    public function __construct()
    {
        add_filter('render_block_woocommerce/mini-cart', [$this, 'skipInactiveModule']);
    }

    /**
     * WooCommerce skips shared cart state when rendering its Cart/Checkout fallback,
     * but WordPress still enqueues the module declared in the block metadata.
     * The render filter runs after that enqueue, so remove only the unused module.
     * Keep an interactive implementation intact if WooCommerce renders one instead.
     *
     * @param string $content Rendered Mini-Cart markup.
     * @return string
     */
    public function skipInactiveModule(string $content): string
    {
        if (!is_cart() && !is_checkout()) {
            return $content;
        }

        $html = new WP_HTML_Tag_Processor($content);

        while ($html->next_tag()) {
            if ($html->get_attribute('data-wp-interactive') !== null) {
                return $content;
            }
        }

        wp_dequeue_script_module('woocommerce/mini-cart');

        return $content;
    }
}
