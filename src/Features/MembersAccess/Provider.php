<?php

/**
 * MembersAccess Provider
 *
 * Entry point for the Members Access (Content Gating) feature.
 * Enables membership-style content gating based on subscription status,
 * purchase history, feature values, and WordPress roles.
 *
 * @package ArraySubs\Features\MembersAccess
 * @since 1.0.0
 */

namespace ArraySubs\Features\MembersAccess;

defined('ABSPATH') || exit;

use ArraySubs\Supports\Abstracts\AbstractLoader;

/**
 * MembersAccess Provider
 */
class Provider extends AbstractLoader
{
    /** The Modules screen owns the feature's runtime and admin surfaces. */
    public const MODULE = 'member_access';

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
