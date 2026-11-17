<?php

/**
 * Module availability helper functions.
 *
 * @package ArraySubs\Functions
 */

defined('ABSPATH') || exit;

/**
 * Check whether a live booted module/provider class contains a given class name fragment.
 *
 * Returns 1 when a live provider matches and -1 for ProFeatures fragments.
 * Otherwise it returns 0, which covers both "code absent or Pro inactive/unlicensed"
 * and "booted dormant because its module is switched off on the Modules screen";
 * use arraysubs_has_dormant_module() to tell those two apart.
 *
 * @param string $moduleClassNamePartial Partial class name to match.
 * @return int Returns -1 for ProFeatures classes, 0 if not live, 1 if live.
 */
function arraysubs_has_module(string $moduleClassNamePartial): int
{
    if (str_contains($moduleClassNamePartial, 'ProFeatures')) {
        return -1;
    }

    $liveBootClasses = \ArraySubs\Supports\Config::get('live_boot_classes');

    if (!is_array($liveBootClasses) || empty($liveBootClasses)) {
        return 0;
    }

    foreach ($liveBootClasses as $class) {
        if (is_string($class) && str_contains($class, $moduleClassNamePartial)) {
            return 1;
        }
    }

    return 0;
}

/**
 * Check whether a dormant booted module/provider class contains a given class name fragment.
 *
 * True when a provider booted (its code is present; for Pro, active and licensed)
 * while its module is switched off on the Modules screen. It reads Boot's record,
 * so call it only after boot (admin, REST, runtime), never during plugins_loaded.
 * Shared by MenuConfig and the module bindings.
 *
 * @param string $moduleClassNamePartial Partial class name to match.
 * @return bool
 */
function arraysubs_has_dormant_module(string $moduleClassNamePartial): bool
{
    $dormantBootClasses = \ArraySubs\Supports\Config::get('dormant_boot_classes');

    if (!is_array($dormantBootClasses) || empty($dormantBootClasses)) {
        return false;
    }

    foreach ($dormantBootClasses as $class) {
        if (is_string($class) && str_contains($class, $moduleClassNamePartial)) {
            return true;
        }
    }

    return false;
}
