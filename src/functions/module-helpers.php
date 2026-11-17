<?php

/**
 * Module state helper functions.
 *
 * The Modules screen saves one switch per toggleable module into the shared
 * `arraysubs_settings` option under `modules` (`module_id => bool`). These
 * helpers read that map straight from the option and never build the module
 * registry, so they are safe to call while plugins boot, before translations
 * load.
 *
 * @package ArraySubs\Functions
 */

defined('ABSPATH') || exit;

/**
 * Saved module switch states, keyed by module ID.
 *
 * Modules the merchant has never saved are absent; treat them as on.
 *
 * @return array<string, bool>
 */
function arraysubs_get_module_states(): array
{
    $settings = get_option('arraysubs_settings', []);
    $stored   = is_array($settings) && is_array($settings['modules'] ?? null) ? $settings['modules'] : [];
    $states   = [];

    foreach ($stored as $module_id => $enabled) {
        $module_id = sanitize_key((string) $module_id);

        if ('' !== $module_id) {
            $states[$module_id] = (bool) $enabled;
        }
    }

    return $states;
}

/**
 * Whether a module is switched on.
 *
 * A module is on until the merchant switches it off on the Modules screen.
 * Always-on (core) modules have no switch and therefore always report on.
 *
 * @param string $module_id Module ID, as registered through `arraysubs_modules`.
 * @return bool
 */
function arraysubs_is_module_enabled(string $module_id): bool
{
    $module_id = sanitize_key($module_id);
    $states    = arraysubs_get_module_states();

    /**
     * Filter whether a module is switched on.
     *
     * @param bool   $enabled   Saved state, or true when never saved.
     * @param string $module_id Module ID.
     */
    return (bool) apply_filters('arraysubs_is_module_enabled', $states[$module_id] ?? true, $module_id);
}

/**
 * URL of the Modules screen in the ArraySubs admin app.
 *
 * @return string
 */
function arraysubs_get_modules_admin_url(): string
{
    return add_query_arg('page', 'arraysubs-mainadmin', admin_url('admin.php')) . '#/modules';
}

/**
 * Save module switch states.
 *
 * The one write path for module switches — the Modules screen and the Easy
 * Setup wizard both use it. Only toggleable modules whose code is present
 * are written; unknown IDs, always-on modules, and unavailable modules keep
 * their stored state. Fires `arraysubs_modules_saved` when the save succeeds.
 *
 * Builds the module registry, so call it only after `init` (admin, REST).
 *
 * @param array $posted `module_id => bool` map.
 * @return bool True when the states were saved (or already matched).
 */
function arraysubs_update_module_states(array $posted): bool
{
    $previous = arraysubs_get_module_states();
    $states   = \ArraySubs\Features\Modules\Support\Registry::sanitizeStates($posted);
    $stored   = get_option('arraysubs_settings', []);
    $settings = arraysubs_merge_settings_recursive(
        is_array($stored) ? $stored : [],
        [\ArraySubs\Features\Modules\Support\Registry::SETTINGS_KEY => $states]
    );

    if (!arraysubs_save_settings($settings)) {
        return false;
    }

    // Keep the runtime settings snapshot current for this request.
    \ArraySubs\Supports\Config::add('settings', arraysubs_get_settings());

    /**
     * Fires after module switches are saved.
     *
     * @param array<string, bool> $states   Saved states, keyed by module ID.
     * @param array<string, bool> $previous States before this save.
     */
    do_action('arraysubs_modules_saved', arraysubs_get_module_states(), $previous);

    return true;
}
