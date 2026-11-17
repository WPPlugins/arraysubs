<?php

/**
 * Modules REST Controller
 *
 * Lists the registered modules for the Modules screen and saves their
 * switches into the shared settings store.
 *
 * @package ArraySubs\Features\Modules\REST
 */

namespace ArraySubs\Features\Modules\REST;

defined('ABSPATH') || exit;

use ArraySubs\Features\Modules\Support\Registry;
use ArraySubs\Supports\BaseRestController;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Class ModulesController
 */
class ModulesController extends BaseRestController
{
    /**
     * Register REST API routes.
     *
     * @return void
     */
    public function registerRoutes(): void
    {
        \register_rest_route(
            $this->namespace,
            '/modules',
            [
                'methods'             => 'GET',
                'callback'            => [$this, 'getModules'],
                'permission_callback' => [$this, 'checkAdminPermission'],
            ]
        );

        \register_rest_route(
            $this->namespace,
            '/modules/save',
            [
                'methods'             => 'POST',
                'callback'            => [$this, 'saveModules'],
                'permission_callback' => [$this, 'checkAdminPermission'],
                'args'                => [
                    'modules' => [
                        'required'    => true,
                        'type'        => 'object',
                        'description' => \esc_html__('Module switch states keyed by module ID', 'arraysubs'),
                    ],
                ],
            ]
        );
    }

    /**
     * Module switches are settings: admin-only, like the settings endpoints.
     *
     * @return bool
     */
    public function checkAdminPermission(): bool
    {
        return current_user_can('manage_woocommerce') || current_user_can('manage_options');
    }

    /**
     * List modules, in display order, with their saved states.
     *
     * @return WP_REST_Response
     */
    public function getModules(): WP_REST_Response
    {
        return arraysubs_rest_response(
            $this->payload(),
            200,
            \esc_html__('Modules retrieved', 'arraysubs')
        );
    }

    /**
     * Save module switches.
     *
     * Only toggleable modules whose code is present are written; every other
     * stored state, including those of addons that are currently inactive,
     * is kept as it was.
     *
     * @param WP_REST_Request $request Request object.
     * @return WP_REST_Response
     */
    public function saveModules(WP_REST_Request $request): WP_REST_Response
    {
        $posted = $request->get_param('modules');

        if (!is_array($posted)) {
            return arraysubs_rest_response(
                [],
                400,
                \esc_html__('Invalid modules data', 'arraysubs')
            );
        }

        if (!arraysubs_update_module_states($posted)) {
            return arraysubs_rest_response(
                [],
                500,
                \esc_html__('Failed to save modules', 'arraysubs')
            );
        }

        return arraysubs_rest_response(
            $this->payload(),
            200,
            \esc_html__('Modules saved successfully', 'arraysubs')
        );
    }

    /**
     * Response body shared by both routes.
     *
     * @return array<string, mixed>
     */
    private function payload(): array
    {
        return Registry::adminPayload() + [
            'settings_last_saved_at' => arraysubs_format_timestamp_local((int) get_option('arraysubs_settings_last_saved_at', 0)),
        ];
    }
}
