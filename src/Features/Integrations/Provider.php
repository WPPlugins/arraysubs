<?php

/**
 * Third-party integrations feature provider.
 *
 * Bundles the optional bridges to plugins ArraySubs does not own: LearnPress
 * (course access follows the subscription), Affiliates Manager by WP Insider
 * (renewal orders award commission), and CartFlows (one-click offers create
 * subscriptions). Each service detects its own plugin and registers nothing
 * when that plugin is absent.
 *
 * @package ArraySubs\Features\Integrations
 */

namespace ArraySubs\Features\Integrations;

defined('ABSPATH') || exit;

use ArraySubs\Supports\Abstracts\AbstractLoader;

/**
 * Class Provider
 */
class Provider extends AbstractLoader
{
    /**
     * Provider constructor.
     */
    public function __construct()
    {
        $this->classLoader([
            plugin_dir_path(__FILE__) . 'Services',
        ]);
    }
}
