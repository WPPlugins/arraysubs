<?php

/**
 * Recurring Billing Provider
 *
 * Entry point for the recurring billing feature that handles automated
 * subscription renewals, payment processing, and schedule management.
 *
 * @package ArraySubs\Features\RecurringBilling
 * @since 1.0.0
 */

namespace ArraySubs\Features\RecurringBilling;

defined('ABSPATH') || exit;

use ArraySubs\Supports\Abstracts\AbstractLoader;

/**
 * Recurring Billing feature entry point
 */
class Provider extends AbstractLoader
{
    /**
     * Initialize the recurring billing feature
     */
    public function __construct()
    {
        $this->classLoader([
            plugin_dir_path(__FILE__) . 'Services',
            plugin_dir_path(__FILE__) . 'REST',
        ]);
    }
}
