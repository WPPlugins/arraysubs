<?php

/**
 * Subscription Admin Provider
 *
 * Entry point for the admin subscription management interface.
 *
 * @package ArraySubs\Features\SubscriptionAdmin
 * @since 1.0.0
 */

namespace ArraySubs\Features\SubscriptionAdmin;

defined('ABSPATH') || exit;

use ArraySubs\Supports\Abstracts\AbstractLoader;

/**
 * Subscription admin feature entry point
 */
class Provider extends AbstractLoader
{
    /**
     * Initialize the subscription admin feature
     */
    public function __construct()
    {
        $this->classLoader([
            plugin_dir_path(__FILE__) . 'Services',
            plugin_dir_path(__FILE__) . 'REST',
        ]);
    }
}
