<?php

/**
 * Registry of third-party integrations.
 *
 * One declaration per integration drives the settings defaults, the REST
 * sanitiser, and the detection flags handed to the admin app — so adding an
 * integration touches this file rather than three unrelated ones.
 *
 * This class lives in Support/ rather than Services/ on purpose: the feature
 * Provider only class-scans Services/, so nothing here is ever auto-instantiated.
 *
 * @package ArraySubs\Features\Integrations\Support
 */

namespace ArraySubs\Features\Integrations\Support;

defined('ABSPATH') || exit;

/**
 * Class Registry
 */
final class Registry
{
    /**
     * Every integration ArraySubs knows about.
     *
     * `detect` names a helper in src/functions/integration-helpers.php. `settings`
     * declares the stored shape: each entry is [type, default], where type drives
     * both the default value and how the REST controller sanitises it.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function all(): array
    {
        $integrations = [
            'flowmattic' => [
                'label' => 'FlowMattic',
                'detect' => 'arraysubs_is_flowmattic_active',
                'settings' => [
                    'enabled' => ['type' => 'bool', 'default' => false],
                ],
            ],
            'learnpress' => [
                'label'    => 'LearnPress',
                'detect'   => 'arraysubs_is_learnpress_active',
                'settings' => [
                    'enabled'            => ['type' => 'bool', 'default' => false],
                    'restricted_message' => ['type' => 'textarea', 'default' => ''],
                ],
            ],
            'affiliates_manager' => [
                'label'    => 'Affiliates Manager',
                'detect'   => 'arraysubs_is_affiliates_manager_active',
                'settings' => [
                    'enabled' => ['type' => 'bool', 'default' => false],
                ],
            ],
            'cartflows' => [
                'label'    => 'CartFlows',
                'detect'   => 'arraysubs_is_cartflows_active',
                'settings' => [
                    'enabled' => ['type' => 'bool', 'default' => false],
                ],
            ],
            'wp_fusion' => [
                'label'    => 'WP Fusion',
                'detect'   => 'arraysubs_is_wp_fusion_active',
                'settings' => [
                    'enabled' => ['type' => 'bool', 'default' => false],
                ],
            ],
            'fluentcrm' => [
                'label'    => 'FluentCRM',
                'detect'   => 'arraysubs_is_fluentcrm_active',
                'settings' => [
                    'enabled' => ['type' => 'bool', 'default' => false],
                ],
            ],
            'tutor_lms' => [
                'label'    => 'Tutor LMS',
                'detect'   => 'arraysubs_is_tutor_lms_active',
                'settings' => [
                    'enabled' => ['type' => 'bool', 'default' => false],
                ],
            ],
            'academy_lms' => [
                'label'    => 'Academy LMS',
                'detect'   => 'arraysubs_is_academy_lms_active',
                'settings' => [
                    'enabled' => ['type' => 'bool', 'default' => false],
                ],
            ],
            'license_manager' => [
                'label'    => 'License Manager for WooCommerce',
                'detect'   => 'arraysubs_is_license_manager_active',
                'settings' => [
                    'enabled'                => ['type' => 'bool', 'default' => false],
                    'release_seats_on_lapse' => ['type' => 'bool', 'default' => false],
                ],
            ],
        ];

        /**
         * Filter the registered third-party integrations.
         *
         * @param array $integrations Integration declarations keyed by slug.
         */
        return (array) apply_filters('arraysubs_registered_integrations', $integrations);
    }

    /**
     * Default values for the `integrations` settings group.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function settingsDefaults(): array
    {
        $defaults = [];

        foreach (self::all() as $slug => $integration) {
            foreach ($integration['settings'] ?? [] as $key => $spec) {
                $defaults[$slug][$key] = $spec['default'] ?? null;
            }
        }

        return $defaults;
    }

    /**
     * Sanitise a posted `integrations` settings group against the registry.
     *
     * Unknown slugs and unknown keys are dropped rather than stored.
     *
     * @param mixed $posted Raw posted value.
     * @return array<string, array<string, mixed>>
     */
    public static function sanitizeSettings($posted): array
    {
        $posted    = is_array($posted) ? $posted : [];
        $sanitized = [];

        foreach (self::all() as $slug => $integration) {
            $posted_integration = is_array($posted[$slug] ?? null) ? $posted[$slug] : [];

            foreach ($integration['settings'] ?? [] as $key => $spec) {
                $value   = $posted_integration[$key] ?? ($spec['default'] ?? null);
                $type    = $spec['type'] ?? 'text';

                switch ($type) {
                    case 'bool':
                        $sanitized[$slug][$key] = (bool) $value;
                        break;

                    case 'textarea':
                        $sanitized[$slug][$key] = is_scalar($value)
                            ? sanitize_textarea_field((string) $value)
                            : (is_scalar($spec['default'] ?? null) ? (string) $spec['default'] : '');
                        break;

                    case 'int':
                        $sanitized[$slug][$key] = is_numeric($value)
                            ? absint($value)
                            : (is_numeric($spec['default'] ?? null) ? absint($spec['default']) : 0);
                        break;

                    case 'list':
                        $list = [];
                        foreach (is_array($value) ? $value : [] as $item) {
                            if (is_scalar($item)) {
                                $item = sanitize_text_field((string) $item);
                                if ('' !== $item) {
                                    $list[] = $item;
                                }
                            }
                        }
                        $sanitized[$slug][$key] = array_values($list);
                        break;

                    default:
                        $sanitized[$slug][$key] = is_scalar($value)
                            ? sanitize_text_field((string) $value)
                            : (is_scalar($spec['default'] ?? null) ? (string) $spec['default'] : '');
                        break;
                }
            }
        }

        return $sanitized;
    }

    /**
     * Which third-party plugins are actually present right now.
     *
     * @return array<string, bool>
     */
    public static function detected(): array
    {
        $detected = [];

        foreach (self::all() as $slug => $integration) {
            $callback = $integration['detect'] ?? '';

            $detected[$slug] = is_string($callback)
                && $callback !== ''
                && function_exists($callback)
                && (bool) call_user_func($callback);
        }

        return $detected;
    }
}
