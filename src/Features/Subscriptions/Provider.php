<?php

/**
 * Subscriptions Feature Provider
 *
 * @package ArraySubs\Features\Subscriptions
 */

namespace ArraySubs\Features\Subscriptions;

defined('ABSPATH') || exit;

use ArraySubs\Supports\Abstracts\AbstractLoader;

/**
 * Subscriptions Feature entry point
 */
class Provider extends AbstractLoader
{
    /**
     * Constructor - Load feature classes
     */
    public function __construct()
    {
        $this->classLoader([
            plugin_dir_path(__FILE__) . 'Services',
        ]);
    }
}
