<?php

/**
 * Role options for the Toolkit access settings.
 *
 * @package ArraySubs\Features\Toolkit\REST
 */

namespace ArraySubs\Features\Toolkit\REST;

defined('ABSPATH') || exit;

use ArraySubs\Supports\BaseRestController;
use WP_REST_Response;

/**
 * Keeps the Toolkit role picker independent of Member Access.
 */
class RoleOptionsController extends BaseRestController
{
    public function registerRoutes(): void
    {
        register_rest_route($this->namespace, '/toolkit/select/roles', [
            'methods'             => 'GET',
            'callback'            => [$this, 'getRoleOptions'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);
    }

    public function checkPermission(): bool
    {
        return current_user_can('manage_woocommerce') || current_user_can('manage_options');
    }

    public function getRoleOptions(): WP_REST_Response
    {
        $options = [];

        foreach (wp_roles()->roles as $slug => $role) {
            $options[] = [
                'value' => $slug,
                'label' => translate_user_role($role['name']),
            ];
        }

        return new WP_REST_Response([
            'success' => true,
            'data'    => $options,
        ], 200);
    }
}
