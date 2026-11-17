<?php

/**
 * Billing Context Recovery Provider
 *
 * Entry point for the recovery of subscriptions whose stored gateway binding
 * was written by a version that could not resolve a complete billing context.
 *
 * @package ArraySubs\Features\BillingContextRecovery
 */

namespace ArraySubs\Features\BillingContextRecovery;

defined('ABSPATH') || exit;

use ArraySubs\Supports\Abstracts\AbstractLoader;

/**
 * Billing Context Recovery feature entry point.
 */
class Provider extends AbstractLoader
{
    /**
     * Constructor.
     */
    public function __construct()
    {
        $this->classLoader([
            plugin_dir_path(__FILE__) . 'Services',
        ]);
    }
}
