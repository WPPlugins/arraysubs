<?php

namespace ArraySubs\Supports;

defined('ABSPATH') || exit;

use WP_REST_Request;
use WP_REST_Response;

/**
 * Shared, permission-checked snapshots for the audit and troubleshooting pages.
 *
 * The dispatch filter runs after WordPress authenticates the request and calls
 * the matched route's permission callback. Cached data can never bypass it.
 */
class AuditDataCache
{
    public const CACHE_TTL = 15 * MINUTE_IN_SECONDS;

    private const PREFIX = 'arraysubs_audit_data_v1_';
    private const GENERATION_OPTION = 'arraysubs_audit_cache_generation';
    private const ROUTES = [
        '/arraysubs/v1/audits/activity-logs',
        '/arraysubs/v1/audits/scheduled-job-logs',
        '/arraysubs/v1/audits/portal-action-failures',
        '/arraysubs/v1/audits/renewal-failures',
        '/arraysubs/v1/audits/queue-health',
        '/arraysubs/v1/audits/logging-settings',
        '/arraysubs/v1/gateway-health',
        '/arraysubs/v1/gateway-health/webhook-log',
        '/arraysubs/v1/members-access/conflicts',
    ];

    private static bool $registered = false;

    /** @var array<string, array{key: string, generation: string}> */
    private static array $pending = [];

    /** Register once, even if another feature also needs this shared cache. */
    public static function register(): void
    {
        if (self::$registered) {
            return;
        }

        self::$registered = true;
        add_filter('rest_dispatch_request', [self::class, 'read'], 20, 4);
        add_filter('rest_request_after_callbacks', [self::class, 'write'], 20, 3);
        add_action('arraysubs_settings_updated', [self::class, 'invalidate']);
    }

    /**
     * Serve a successful snapshot only after the original route's permissions.
     *
     * @param mixed $result A prior dispatch result, if another filter supplied it.
     * @return mixed
     */
    public static function read($result, WP_REST_Request $request, string $route, array $handler)
    {
        if (null !== $result || !self::isCacheable($request)) {
            return $result;
        }

        $refresh = rest_sanitize_boolean($request->get_param('refresh')) || rest_sanitize_boolean($request->get_param('fresh'));
        if ($refresh) {
            // Retire the old generation before rebuilding. An older in-flight
            // read cannot overwrite this refresh, even across PHP requests.
            // A failed refresh also leaves its old snapshot inaccessible.
            self::invalidate();
        }

        $generation = self::generation();
        $key = self::key($request, $generation);
        self::$pending[spl_object_hash($request)] = compact('key', 'generation');

        if ($refresh) {
            return null;
        }

        $entry = get_transient($key);
        if (!is_array($entry) || !isset($entry['data'], $entry['expires_at']) || $entry['expires_at'] <= time()) {
            return null;
        }

        unset(self::$pending[spl_object_hash($request)]);
        $data = $entry['data'];
        if ('/arraysubs/v1/audits/queue-health' === $request->get_route() && is_array($data)) {
            $data['cached'] = true;
        }

        $response = new WP_REST_Response($data, 200, $entry['headers'] ?? []);
        self::headers($response, 'hit', (int) $entry['expires_at']);

        return $response;
    }

    /**
     * Persist completed reads, and retire snapshots after successful mutations.
     *
     * @param mixed $result Endpoint result.
     * @return mixed
     */
    public static function write($result, array $handler, WP_REST_Request $request)
    {
        $request_id = spl_object_hash($request);
        $pending = self::$pending[$request_id] ?? null;
        unset(self::$pending[$request_id]);

        if (is_wp_error($result)) {
            return $result;
        }

        $response = rest_ensure_response($result);
        if (is_wp_error($response) || $response->get_status() < 200 || $response->get_status() >= 300) {
            return $result;
        }

        $data = $response->get_data();
        if (is_array($data) && (
            (isset($data['success']) && false === $data['success'])
            || (isset($data['code']) && is_numeric($data['code']) && (int) $data['code'] >= 400)
        )) {
            return $result;
        }

        if (!in_array($request->get_method(), ['GET', 'HEAD', 'OPTIONS'], true)) {
            if (0 === strpos($request->get_route(), '/arraysubs/v1/')) {
                self::invalidate();
            }
            return $result;
        }

        if (!$pending) {
            return $result;
        }

        // A concurrent settings/save/resolve request wins over an older read.
        if ($pending['generation'] !== self::generation() || $pending['key'] !== self::key($request, $pending['generation'])) {
            return $result;
        }

        $expires_at = time() + self::CACHE_TTL;
        // Preserve pagination headers without persisting authentication cookies
        // or request-specific nonces supplied by other REST filters.
        $headers = array_intersect_key($response->get_headers(), array_flip(['X-WP-Total', 'X-WP-TotalPages']));
        set_transient($pending['key'], compact('data', 'expires_at', 'headers'), self::CACHE_TTL);
        self::headers($response, 'miss', $expires_at);

        return $response;
    }

    /** Invalidate all query/page variants without scanning the options table. */
    public static function invalidate(): void
    {
        update_option(self::GENERATION_OPTION, wp_generate_uuid4(), false);
    }

    private static function isCacheable(WP_REST_Request $request): bool
    {
        if ('GET' !== $request->get_method()) {
            return false;
        }

        $route = $request->get_route();
        return in_array($route, self::ROUTES, true)
            || ('/arraysubs/v1/settings/data' === $route && rest_sanitize_boolean($request->get_param('audit_cache')));
    }

    private static function generation(): string
    {
        return (string) get_option(self::GENERATION_OPTION, '0');
    }

    private static function key(WP_REST_Request $request, string $generation): string
    {
        $params = $request->get_params();
        unset($params['refresh'], $params['fresh'], $params['_wpnonce'], $params['audit_cache']);
        ksort($params);
        $user = wp_get_current_user();
        $caps = $user->allcaps;
        ksort($caps);

        $scope = [
            get_current_blog_id(), get_current_user_id(), $caps,
            wp_get_session_token(), $request->get_header('X-WP-Nonce'),
            defined('ARRAYSUBS_VERSION') ? ARRAYSUBS_VERSION : '',
            defined('ARRAYSUBSPRO_VERSION') ? ARRAYSUBSPRO_VERSION : '',
            determine_locale(), get_option('timezone_string'), get_option('gmt_offset'),
            get_option('date_format'), get_option('time_format'),
            // Snapshots can hold wc_price() strings (such as a renewal order
            // total), so a price format change must not serve old ones.
            arraysubs_get_price_settings_scope(),
            get_option('arraysubs_settings', []), get_option('active_plugins', []),
            get_site_option('active_sitewide_plugins', []),
            $generation, $request->get_route(), $params,
        ];

        return self::PREFIX . hash('sha256', wp_json_encode($scope));
    }

    private static function headers(WP_REST_Response $response, string $state, int $expires_at): void
    {
        $response->header('X-ArraySubs-Cache', $state);
        $response->header('X-ArraySubs-Cache-Expires', (string) $expires_at);
        // These snapshots belong to the authenticated admin's application cache.
        $response->header('Cache-Control', 'no-store, private');
    }
}
