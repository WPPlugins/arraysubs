<?php

/**
 * Subscription Box Feature Provider
 *
 * Registers the "Subscription Box [ArraySubs]" product type: admins configure
 * multi-step box builders with pricing rules; customers assemble a box in
 * steps and subscribe to it as a single recurring purchase.
 *
 * @package ArraySubs\Features\SubscriptionBox
 */

namespace ArraySubs\Features\SubscriptionBox;

use ArraySubs\Supports\Abstracts\AbstractLoader;

defined('ABSPATH') || exit;

/**
 * Boots the Subscription Box services
 */
class Provider extends AbstractLoader
{
    public function __construct()
    {
        $this->classLoader([
            plugin_dir_path(__FILE__) . 'Services',
            plugin_dir_path(__FILE__) . 'REST',
        ]);
    }
}
