<?php

/**
 * Toolkit provider.
 *
 * @package ArraySubs\Features\Toolkit
 */

namespace ArraySubs\Features\Toolkit;

defined('ABSPATH') || exit;

use ArraySubs\Supports\Abstracts\AbstractLoader;

/**
 * Loads the optional WordPress access and login tools.
 */
class Provider extends AbstractLoader
{
    public const MODULE = 'toolkit';

    public function __construct()
    {
        $this->classLoader([
            plugin_dir_path(__FILE__) . 'Services',
            plugin_dir_path(__FILE__) . 'REST',
        ]);
    }
}
