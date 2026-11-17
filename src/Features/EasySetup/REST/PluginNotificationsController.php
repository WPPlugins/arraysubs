<?php

namespace ArraySubs\Features\EasySetup\REST;

defined('ABSPATH') || exit;

use ArraySubs\Features\EasySetup\Services\PluginNotificationSettings;
use ArraySubs\Supports\BaseRestController;
use WP_REST_Request;
use WP_REST_Response;

/** Admin-only editing of the wizard's shared notification preferences. */
class PluginNotificationsController extends BaseRestController
{
    public function registerRoutes(): void
    {
        $properties = [
            'name' => ['type' => 'string', 'maxLength' => 120],
            'email' => ['type' => 'string', 'maxLength' => 254],
        ];
        foreach (PluginNotificationSettings::NOTIFICATION_KEYS as $key) {
            $properties[$key] = ['type' => 'boolean'];
        }
        $settings_arg = [
            'required' => true,
            'type' => 'object',
            'properties' => $properties,
            'additionalProperties' => false,
        ];

        register_rest_route($this->namespace, '/plugin-notifications', [
            [
                'methods' => 'GET',
                'callback' => [$this, 'getSettings'],
                'permission_callback' => [$this, 'checkPermission'],
            ],
            [
                'methods' => 'POST',
                'callback' => [$this, 'saveSettings'],
                'permission_callback' => [$this, 'checkPermission'],
                'args' => [
                    'settings' => $settings_arg,
                    'initial_settings' => $settings_arg,
                ],
            ],
        ]);
    }

    public function getSettings(): WP_REST_Response
    {
        return arraysubs_rest_response([
            'settings' => PluginNotificationSettings::getStored(),
            'defaults' => PluginNotificationSettings::recipientDefaults(),
        ]);
    }

    public function saveSettings(WP_REST_Request $request)
    {
        $settings = PluginNotificationSettings::sanitize((array) $request->get_param('settings'));
        if (is_wp_error($settings)) {
            return $settings;
        }
        $initial = PluginNotificationSettings::sanitize((array) $request->get_param('initial_settings'));
        if (is_wp_error($initial)) {
            return $initial;
        }
        $saved = PluginNotificationSettings::saveChanges($settings, $initial);
        if (is_wp_error($saved)) {
            return arraysubs_rest_response([], 500, $saved->get_error_message());
        }

        return $this->getSettings();
    }
}
