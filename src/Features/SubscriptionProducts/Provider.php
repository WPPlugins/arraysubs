<?php

/**
 * Subscription Products Feature Provider
 *
 * @package ArraySubs\Features\SubscriptionProducts
 */

namespace ArraySubs\Features\SubscriptionProducts;

defined('ABSPATH') || exit;

use ArraySubs\Supports\Abstracts\AbstractLoader;

/**
 * SubscriptionProducts Feature entry point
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
