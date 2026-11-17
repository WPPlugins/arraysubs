<?php

/**
 * Overview dashboard REST endpoint.
 *
 * @package ArraySubs\Features\MainAdmin\REST
 */

namespace ArraySubs\Features\MainAdmin\REST;

use ArraySubs\Supports\BaseRestController;
use ArraySubs\Features\MainAdmin\Support\Overview\Builder;
use ArraySubs\Features\MainAdmin\Support\Overview\Onboarding;
use ArraySubs\Features\MainAdmin\Support\Overview\Range;
use ArraySubs\Features\MainAdmin\Support\Overview\ReportCards;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

defined('ABSPATH') || exit;

class OverviewController extends BaseRestController
{
    /**
     * Enable auto-loading of this controller.
     *
     * @var bool
     */
    public static $loadable = true;

    /**
     * Register the overview routes.
     *
     * @return void
     */
    public function registerRoutes(): void
    {
        register_rest_route(
            $this->namespace,
            '/overview',
            [
                'methods'             => \WP_REST_Server::READABLE,
                'callback'            => [$this, 'getOverview'],
                'permission_callback' => [$this, 'checkAdminPermission'],
                'args'                => $this->rangeArgs(),
            ]
        );

        // The add-on widgets and the report summaries load separately, after
        // the core figures, so the page can show each part as it arrives
        // instead of waiting for the slowest one.
        register_rest_route(
            $this->namespace,
            '/overview/widgets',
            [
                'methods'             => \WP_REST_Server::READABLE,
                'callback'            => [$this, 'getWidgets'],
                'permission_callback' => [$this, 'checkAdminPermission'],
                'args'                => $this->rangeArgs(),
            ]
        );

        register_rest_route(
            $this->namespace,
            '/overview/report-cards',
            [
                'methods'             => \WP_REST_Server::READABLE,
                'callback'            => [$this, 'getReportCards'],
                'permission_callback' => [$this, 'checkAdminPermission'],
                'args'                => $this->rangeArgs(),
            ]
        );

        register_rest_route(
            $this->namespace,
            '/overview/onboarding',
            [
                'methods'             => \WP_REST_Server::READABLE,
                'callback'            => [$this, 'getOnboarding'],
                'permission_callback' => [$this, 'checkAdminPermission'],
            ]
        );

        register_rest_route(
            $this->namespace,
            '/overview/onboarding/dismiss',
            [
                'methods'             => \WP_REST_Server::CREATABLE,
                'callback'            => [$this, 'dismissOnboarding'],
                'permission_callback' => [$this, 'checkAdminPermission'],
            ]
        );
    }

    /**
     * Return current setup facts without building the reporting dashboard.
     *
     * @return WP_REST_Response
     */
    public function getOnboarding(): WP_REST_Response
    {
        return new WP_REST_Response(['success' => true, 'data' => Onboarding::snapshot()], 200);
    }

    /**
     * Permanently dismiss onboarding once settings and a product are ready.
     * Payment setup is optional. Dismissal applies to the entire site.
     * Cookie-authenticated REST requests must also supply WordPress's REST nonce.
     *
     * @return WP_REST_Response|WP_Error
     */
    public function dismissOnboarding(): WP_REST_Response|WP_Error
    {
        $onboarding = Onboarding::snapshot();

        // Repeated requests remain successful even if setup changes afterward.
        if (!$onboarding['dismissed']) {
            if (!$onboarding['settings'] || !$onboarding['product']) {
                return new WP_Error(
                    'arraysubs_onboarding_incomplete',
                    __('Complete subscription setup and add a subscription product before hiding this card.', 'arraysubs'),
                    ['status' => 409]
                );
            }

            update_option(Onboarding::OPTION_DISMISSED, true, false);

            if (!get_option(Onboarding::OPTION_DISMISSED, false)) {
                return new WP_Error(
                    'arraysubs_onboarding_dismiss_failed',
                    __('Could not hide the onboarding card. Please try again.', 'arraysubs'),
                    ['status' => 500]
                );
            }
        }

        return new WP_REST_Response(['success' => true, 'data' => ['dismissed' => true]], 200);
    }

    /**
     * Permission check.
     *
     * Matches the capability the ArraySubs admin menu itself is registered
     * with, so anyone who can open the page can load its data — and nobody
     * else can.
     *
     * @return bool
     */
    public function checkAdminPermission(): bool
    {
        return is_user_logged_in() && current_user_can('manage_woocommerce');
    }

    /**
     * Arguments shared by the range-scoped overview routes.
     *
     * @return array<string, array<string, mixed>>
     */
    private function rangeArgs(): array
    {
        return [
            'range' => [
                'description'       => __('Reporting window for the range-scoped metrics.', 'arraysubs'),
                'type'              => 'string',
                'default'           => '30d',
                'enum'              => Range::keys(),
                'sanitize_callback' => 'sanitize_key',
            ],
            'refresh' => [
                'description' => __('Rebuild the cached data instead of serving it.', 'arraysubs'),
                'type'        => 'boolean',
                'default'     => false,
            ],
        ];
    }

    /**
     * Return the core dashboard figures.
     *
     * @param WP_REST_Request $request Request.
     * @return WP_REST_Response
     */
    public function getOverview(WP_REST_Request $request): WP_REST_Response
    {
        $range   = (string) $request->get_param('range');
        $refresh = (bool) $request->get_param('refresh');

        $payload = Builder::get($range, $refresh);

        // Resolved per request rather than stored with the payload: which
        // edition is running is a fact about right now, and a cached copy would
        // keep claiming Pro for the rest of the TTL after Pro is deactivated.
        $payload['is_pro'] = defined('ARRAYSUBSPRO_VERSION');
        // Tells the page whether to ask for add-on widgets at all.
        $payload['has_widgets'] = (bool) has_filter('arraysubs_overview_widgets');
        // Setup can change while the reporting payload is still cached.
        $payload['onboarding'] = Onboarding::snapshot();

        return $this->success($payload);
    }

    /**
     * Return add-on widgets for the dashboard.
     *
     * Reads the core figures from the cache the core request just filled, so
     * the widgets describe the same reporting window as the rest of the page.
     *
     * @param WP_REST_Request $request Request.
     * @return WP_REST_Response
     */
    public function getWidgets(WP_REST_Request $request): WP_REST_Response
    {
        $range   = (string) $request->get_param('range');
        $refresh = (bool) $request->get_param('refresh');
        $payload = Builder::get($range);

        /**
         * Filter the add-on widgets shown on the Overview dashboard.
         *
         * Add-ons append their own widgets. The core payload is read-only
         * context: its range, totals, revenue and MRR history.
         *
         * @param array<int, array<string, mixed>> $widgets Widgets to show.
         * @param array<string, mixed>             $payload Core dashboard payload.
         * @param string                           $range   Requested range key.
         * @param bool                             $refresh Whether the caller asked for a rebuild.
         */
        $widgets = apply_filters('arraysubs_overview_widgets', [], $payload, $range, $refresh);

        return $this->success([
            'range'   => $payload['range'],
            'widgets' => array_values(is_array($widgets) ? $widgets : []),
        ]);
    }

    /**
     * Return the module report summaries for the dashboard.
     *
     * @param WP_REST_Request $request Request.
     * @return WP_REST_Response
     */
    public function getReportCards(WP_REST_Request $request): WP_REST_Response
    {
        $range   = (string) $request->get_param('range');
        $refresh = (bool) $request->get_param('refresh');
        $payload = Builder::get($range);

        return $this->success([
            'range'        => $payload['range'],
            'report_cards' => ReportCards::get($payload, $refresh),
        ]);
    }

    /**
     * Wrap a dashboard response.
     *
     * @param array<string, mixed> $data Response data.
     * @return WP_REST_Response
     */
    private function success(array $data): WP_REST_Response
    {
        return new WP_REST_Response(['success' => true, 'data' => $data], 200);
    }
}
