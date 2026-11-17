<?php

/**
 * Theme overrides for customer-facing PHP views shared by core and Pro.
 *
 * @package ArraySubs
 */

namespace ArraySubs\Supports;

defined('ABSPATH') || exit;

final class StorefrontTemplate
{
    /**
     * Locate a view without changing its caller's variables or object scope.
     *
     * Callers must include the returned path themselves. Keep $default_file
     * anchored to the plugin, including when called by a copied theme partial.
     *
     * @param string $template     Relative path below the plugin's theme folder.
     * @param string $default_file Absolute bundled template path.
     * @param string $plugin       Theme folder: arraysubs or arraysubspro.
     * @return string Child theme, parent theme, or bundled template path.
     */
    public static function locate(string $template, string $default_file, string $plugin = 'arraysubs'): string
    {
        // Only plugin-owned relative PHP paths are eligible for theme lookup.
        if (
            !in_array($plugin, ['arraysubs', 'arraysubspro'], true)
            || !preg_match('#\A[a-z0-9_-]+(?:/[a-z0-9_-]+)*\.php\z#D', $template)
        ) {
            return $default_file;
        }

        $relative_path = $plugin . '/' . $template;
        $theme_directories = array_unique([get_stylesheet_directory(), get_template_directory()]);

        foreach ($theme_directories as $theme_directory) {
            $candidate = trailingslashit($theme_directory) . $relative_path;
            if (is_file($candidate) && is_readable($candidate)) {
                return $candidate;
            }
        }

        return $default_file;
    }
}
