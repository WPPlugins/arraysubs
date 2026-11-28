<?php

/**
 * WordPress role helper functions
 *
 * @package ArraySubs\Functions
 */

defined('ABSPATH') || exit;

/**
 * Translated display names of the registered WordPress roles, keyed by slug.
 *
 * Built the way the wp-admin Users screen builds its role list:
 * wp_roles()->role_names passed through translate_user_role(), so built-in
 * roles show in the viewer's language and custom roles keep their own name.
 *
 * @return array<string, string>
 */
function arraysubs_get_role_names(): array
{
    if (!function_exists('wp_roles')) {
        return [];
    }

    $names = [];

    foreach (wp_roles()->role_names as $slug => $name) {
        $names[(string) $slug] = translate_user_role((string) $name);
    }

    return $names;
}

/**
 * Registered WordPress roles as { value, label } options for role pickers.
 *
 * @return array<int, array{value: string, label: string}>
 */
function arraysubs_get_role_options(): array
{
    $options = [];

    foreach (arraysubs_get_role_names() as $slug => $name) {
        $options[] = [
            'value' => $slug,
            'label' => $name,
        ];
    }

    return $options;
}
