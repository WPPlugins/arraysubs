<?php

/**
 * LoginAsUser Provider
 *
 * @package ArraySubs\Features\LoginAsUser
 * @since 1.0.0
 */

namespace ArraySubs\Features\LoginAsUser;

defined('ABSPATH') || exit;

use ArraySubs\Supports\Abstracts\AbstractLoader;

/**
 * Feature entry point.
 */
class Provider extends AbstractLoader
{
    public const MODULE = 'toolkit';

    /**
     * Constructor.
     */
    public function __construct()
    {
        // Return-to-admin handling must survive turning off the toolkit or
        // its Login as User setting while an impersonated session is open.
        $this->classLoader([
            plugin_dir_path(__FILE__) . 'Services',
        ]);
    }
}
