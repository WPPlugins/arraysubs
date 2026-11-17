<?php

/**
 * Product Lifecycle Provider
 *
 * Entry point for handling product lifecycle events that affect subscriptions.
 * Handles product deletion, trashing, and data caching.
 *
 * @package ArraySubs\Features\ProductLifecycle
 * @since 1.0.0
 */

namespace ArraySubs\Features\ProductLifecycle;

defined('ABSPATH') || exit;

use ArraySubs\Supports\Abstracts\AbstractLoader;

/**
 * Product Lifecycle Provider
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
        ]);
    }
}
