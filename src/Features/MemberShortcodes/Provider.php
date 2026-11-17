<?php

/**
 * MemberShortcodes Provider
 *
 * @package ArraySubs\Features\MemberShortcodes
 * @since 1.9.0
 */

namespace ArraySubs\Features\MemberShortcodes;

defined('ABSPATH') || exit;

use ArraySubs\Supports\Abstracts\AbstractLoader;

/**
 * Feature entry point for membership/account shortcodes.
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
