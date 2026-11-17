<?php

/**
 * Emails Feature Provider
 *
 * Entry point for the Email Notifications feature.
 * Sends transactional emails to customers for subscription events.
 *
 * @package ArraySubs\Features\Emails
 * @since 1.0.0
 */

namespace ArraySubs\Features\Emails;

defined('ABSPATH') || exit;

use ArraySubs\Supports\Abstracts\AbstractLoader;

/**
 * Emails Feature Provider class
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
