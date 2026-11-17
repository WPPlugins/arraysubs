<?php

/**
 * PlanSwitching Provider
 *
 * Entry point for the Plan Switching feature.
 * Handles upgrades, downgrades, crossgrades, and proration.
 *
 * @package ArraySubs\Features\PlanSwitching
 * @since 1.0.0
 */

namespace ArraySubs\Features\PlanSwitching;

defined('ABSPATH') || exit;

use ArraySubs\Supports\Abstracts\AbstractLoader;

/**
 * PlanSwitching Feature entry point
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
