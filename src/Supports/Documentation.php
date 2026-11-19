<?php

namespace ArraySubs\Supports;

defined('ABSPATH') || exit;

/** Official user guide URLs shared by core and Pro. */
final class Documentation
{
    private const BASE_URL = 'https://subscriptionplugin.pro/docs/';

    /** Build a tracked URL from a published guide path, including its trailing slash. */
    public static function url(string $path = ''): string
    {
        $path = ltrim($path, '/');

        return add_query_arg(
            [
                'utm_source'   => defined('ARRAYSUBSPRO_VERSION') ? 'arraysubs-pro' : 'arraysubs-free',
                'utm_medium'   => 'plugin',
                'utm_campaign' => 'documentation',
                'utm_content'  => '' === $path ? 'browse' : trim($path, '/'),
            ],
            self::BASE_URL . $path
        );
    }
}
