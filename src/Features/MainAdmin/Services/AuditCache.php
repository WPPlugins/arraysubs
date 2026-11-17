<?php

namespace ArraySubs\Features\MainAdmin\Services;

defined('ABSPATH') || exit;

use ArraySubs\Supports\AuditDataCache;

/** Register the shared audit cache for core routes and premium extensions. */
class AuditCache
{
    public static $loadable = true;

    public function __construct()
    {
        AuditDataCache::register();
    }
}
