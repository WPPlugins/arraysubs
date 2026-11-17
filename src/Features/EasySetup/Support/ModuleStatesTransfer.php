<?php

/**
 * Module switches in settings export and import.
 *
 * Exports carry every toggleable module's switch; imports apply them through
 * arraysubs_update_module_states(), so products of switched-off modules are
 * drafted or restored and rewrite rules refresh exactly as when the switches
 * are changed on the Modules screen.
 *
 * Lives in Support/ so the feature Provider never auto-instantiates it.
 *
 * @package ArraySubs\Features\EasySetup\Support
 */

namespace ArraySubs\Features\EasySetup\Support;

defined('ABSPATH') || exit;

use ArraySubs\Features\Modules\Support\Registry;
use WP_Error;

/**
 * Class ModuleStatesTransfer
 */
final class ModuleStatesTransfer
{
    /**
     * Export section ID.
     */
    public const SECTION = 'modules';

    /**
     * Key of the switch map inside the export's `options`.
     */
    public const OPTION_KEY = 'arraysubs_module_states';

    /**
     * Every toggleable module's current switch, keyed by module ID.
     *
     * Includes modules that are unavailable on this site (for example Pro
     * modules while Pro is inactive), so their saved choice still travels.
     *
     * @return array<string, bool>
     */
    public static function export(): array
    {
        $states = [];

        foreach (Registry::adminPayload()['modules'] as $module) {
            if (!empty($module['toggleable'])) {
                $states[$module['id']] = (bool) $module['enabled'];
            }
        }

        return $states;
    }

    /**
     * Validate an imported switch map.
     *
     * @param mixed $raw Value from the import file.
     * @return array<string, bool>|WP_Error
     */
    public static function sanitize($raw)
    {
        if (!is_array($raw) || empty($raw)) {
            return self::invalid();
        }

        $states = [];

        foreach ($raw as $module_id => $enabled) {
            $module_id = sanitize_key((string) $module_id);

            if ('' === $module_id || !is_bool($enabled)) {
                return self::invalid();
            }

            $states[$module_id] = $enabled;
        }

        return $states;
    }

    /**
     * Apply imported switches.
     *
     * Modules this site does not have, or cannot run, are left as they are
     * and reported back.
     *
     * @param array<string, bool> $states Sanitized switch map.
     * @return array{changed: string[], unavailable: string[]}|null Null when saving failed.
     */
    public static function apply(array $states): ?array
    {
        $applicable  = Registry::sanitizeStates($states);
        $unavailable = array_keys(array_diff_key($states, $applicable));
        $changed     = [];

        foreach ($applicable as $module_id => $enabled) {
            if (arraysubs_is_module_enabled($module_id) !== $enabled) {
                $changed[] = $module_id;
            }
        }

        if (!empty($changed) && !arraysubs_update_module_states($applicable)) {
            return null;
        }

        return [
            'changed'     => $changed,
            'unavailable' => $unavailable,
        ];
    }

    /**
     * Error for a malformed switch map.
     *
     * @return WP_Error
     */
    private static function invalid(): WP_Error
    {
        return new WP_Error(
            'invalid_import_value',
            esc_html__('The module switches in this file are invalid. Export a fresh file and try again.', 'arraysubs'),
            ['status' => 400]
        );
    }
}
