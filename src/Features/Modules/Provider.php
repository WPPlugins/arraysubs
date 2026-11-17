<?php

/**
 * Modules feature provider.
 *
 * Lists every ArraySubs module — built-in core, optional free and Pro, and
 * addon modules registered through the `arraysubs_modules` filter — on the
 * Modules screen, and saves a switch for each toggleable one.
 *
 * @package ArraySubs\Features\Modules
 */

namespace ArraySubs\Features\Modules;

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
            plugin_dir_path(__FILE__) . 'REST',
        ]);
    }
}
