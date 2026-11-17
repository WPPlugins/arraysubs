<?php

namespace ArraySubs\Supports;

defined('ABSPATH') || exit;

/** Official user guide URLs shared by core and Pro. */
final class Documentation
{
    public const BASE_URL = 'https://subscriptionplugin.pro/docs/';

    /** Build a URL from a published guide path, including its trailing slash. */
    public static function url(string $path = ''): string
    {
        return self::BASE_URL . ltrim($path, '/');
    }
}
