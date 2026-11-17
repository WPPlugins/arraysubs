<?php

/**
 * MemberStyling Provider
 *
 * Entry point for the Member Styling feature.
 * Lets merchants attach custom body classes and custom CSS to
 * specific members based on subscription, purchase, role, or
 * login-status conditions.
 *
 * @package ArraySubs\Features\MemberStyling
 * @since 1.13.0
 */

namespace ArraySubs\Features\MemberStyling;

defined('ABSPATH') || exit;

use ArraySubs\Supports\Abstracts\AbstractLoader;

/**
 * MemberStyling Provider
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
