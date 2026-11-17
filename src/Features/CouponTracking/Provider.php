<?php

/**
 * CouponTracking Provider
 *
 * Entry point for subscription coupon tracking feature.
 *
 * @package ArraySubs\Features\CouponTracking
 * @since 1.7.0
 */

namespace ArraySubs\Features\CouponTracking;

defined('ABSPATH') || exit;

use ArraySubs\Supports\Abstracts\AbstractLoader;

/**
 * Feature entry point
 */
class Provider extends AbstractLoader
{
    /**
     * Initialize the feature.
     */
    public function __construct()
    {
        $this->classLoader([
            plugin_dir_path(__FILE__) . 'Services',
        ]);
    }
}
