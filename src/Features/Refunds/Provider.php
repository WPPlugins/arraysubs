<?php

/**
 * Refunds Provider
 *
 * Entry point for the Refunds feature.
 * Handles subscription refund processing via WooCommerce native refund system.
 *
 * @package ArraySubs\Features\Refunds
 * @since 1.0.0
 */

namespace ArraySubs\Features\Refunds;

defined('ABSPATH') || exit;

use ArraySubs\Supports\Abstracts\AbstractLoader;

/**
 * Refunds Feature entry point
 */
class Provider extends AbstractLoader
{
    /**
     * Constructor
     */
    public function __construct()
    {
        $this->classLoader([
            plugin_dir_path(__FILE__) . 'Services',
            plugin_dir_path(__FILE__) . 'REST',
        ]);
    }
}
