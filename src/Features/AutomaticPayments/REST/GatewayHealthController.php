<?php

/**
 * Gateway Health REST Controller
 *
 * Admin-only endpoints for the Gateway Health Dashboard.
 * Provides webhook event logs, per-gateway connection status,
 * subscription counts, and admin actions (detach, reattach).
 *
 * @package ArraySubs\Features\AutomaticPayments\REST
 * @since 1.0.0
 */

namespace ArraySubs\Features\AutomaticPayments\REST;

defined('ABSPATH') || exit;

use ArraySubs\Supports\BaseRestController;
use ArraySubs\Supports\ActionScheduler;
use ArraySubs\Supports\GatewayMetaStore;
use ArraySubs\Features\AutomaticPayments\Services\GatewayRegistry;
use ArraySubs\Features\AutomaticPayments\Services\PaymentLoggingService;
use ArraySubs\Features\AutomaticPayments\Services\RemoteCancellationRetry;
use ArraySubs\Features\AutomaticPayments\Services\StripeAvailability;
use ArraySubs\Features\AutomaticPayments\Services\StripeSettingsTab;
use ArraySubs\Features\AutomaticPayments\Services\StripeWebhookProvisioner;
use ArraySubs\Features\AutomaticPayments\Services\MollieAvailability;
use ArraySubs\Features\AutomaticPayments\Services\MollieTrialAvailability;
use ArraySubs\Features\AutomaticPayments\Gateways\PayPal\PayPalGateway;
use ArraySubs\Features\AutomaticPayments\Gateways\Stripe\StripePlaceholderGateway;
use ArraySubs\Features\AutomaticPayments\Gateways\Paddle\PaddleApiClient;
use ArraySubs\Features\AutomaticPayments\Gateways\Paddle\PaddleTaxResolver;

/**
 * Gateway Health REST Controller
 */
class GatewayHealthController extends BaseRestController
{
    /**
     * REST base path.
     *
     * @var string
     */
    protected $rest_base = 'gateway-health';

    /**
     * Register gateway health routes.
     *
     * @return void
     */
    public function registerRoutes(): void
    {
        // Dashboard overview
        register_rest_route(
            $this->namespace,
            '/' . $this->rest_base,
            [
                [
                    'methods'             => 'GET',
                    'callback'            => [$this, 'getDashboard'],
                    'permission_callback' => [$this, 'checkAdminPermission'],
                ],
            ]
        );

        // Webhook event log
        register_rest_route(
            $this->namespace,
            '/' . $this->rest_base . '/webhook-log',
            [
                [
                    'methods'             => 'GET',
                    'callback'            => [$this, 'getWebhookLog'],
                    'permission_callback' => [$this, 'checkAdminPermission'],
                    'args'                => [
                        'gateway' => [
                            'type'              => 'string',
                            'sanitize_callback' => 'sanitize_text_field',
                        ],
                        'event_type' => [
                            'type'              => 'string',
                            'sanitize_callback' => 'sanitize_text_field',
                        ],
                        'per_page' => [
                            'type'              => 'integer',
                            'default'           => 50,
                            'sanitize_callback' => 'absint',
                        ],
                        'page' => [
                            'type'              => 'integer',
                            'default'           => 1,
                            'sanitize_callback' => 'absint',
                        ],
                    ],
                ],
            ]
        );

        // Detach gateway from subscription
        register_rest_route(
            $this->namespace,
            '/' . $this->rest_base . '/detach/(?P<subscription_id>[\d]+)',
            [
                [
                    'methods'             => 'POST',
                    'callback'            => [$this, 'detachGateway'],
                    'permission_callback' => [$this, 'checkAdminPermission'],
                    'args'                => [
                        'subscription_id' => [
                            'required'          => true,
                            'type'              => 'integer',
                            'sanitize_callback' => 'absint',
                        ],
                    ],
                ],
            ]
        );
    }

    /**
     * Check admin permission.
     *
     * @return bool
     */
    public function checkAdminPermission(): bool
    {
        if (! is_user_logged_in()) {
            return false;
        }

        return current_user_can('manage_woocommerce') || current_user_can('manage_options');
    }

    /**
     * Get gateway health dashboard data.
     *
     * Lists all registered gateways with connection status,
     * subscription counts, and last webhook timestamp.
     *
     * @param \WP_REST_Request $request The REST request.
     * @return \WP_REST_Response
     */
    public function getDashboard(\WP_REST_Request $request): \WP_REST_Response
    {
        $gateways      = GatewayRegistry::getAll();
        $dashboard_data = [];

        foreach ($gateways as $gateway) {
            $slug          = $gateway->getGatewaySlug();
            $enabled       = $gateway->isGatewayEnabled();
            $needs_setup   = $gateway->gatewayNeedsSetup();
            $available     = $gateway->isGatewayAvailable();
            $test_mode     = $gateway->isTestMode();
            $capabilities  = $gateway->getSubscriptionCapabilities();
            $settings_link = $this->getGatewaySettingsLink($slug);

            // Count subscriptions using this gateway
            $subscription_count = $this->countSubscriptionsForGateway($slug);

            // Get last webhook timestamp
            $last_webhook = $this->getLastWebhookTimestamp($slug);

            // Build webhook URL
            $webhook_url = 'stripe' === $slug
                ? $this->getOfficialStripeWebhookUrl()
                : rest_url($this->namespace . '/webhooks/' . $slug);

            $dashboard_data[] = [
                'slug'               => $slug,
                'title'              => $gateway->getGatewayTitle(),
                'description'        => $gateway->getGatewayDescription(),
                'enabled'            => $enabled,
                'needs_setup'        => $needs_setup,
                'available'          => $available,
                'test_mode'          => $test_mode,
                'subscription_count' => $subscription_count,
                'last_webhook_at'    => $last_webhook,
                'webhook_url'        => $webhook_url,
                'settings_url'       => $settings_link['url'],
                'settings_label'     => $settings_link['label'],
                'capabilities'       => $capabilities,
                'capability_notes'   => $this->getCapabilityNotes($gateway, $capabilities),
            ];

            // Every gateway gets a diagnostics block. The panel used to carry a
            // rich Stripe section and nothing at all for the others, which is how
            // it came to report PayPal as ready while its Webhook ID was unset —
            // the exact state in which every PayPal notification is rejected.
            if ('stripe' === $slug) {
                $dashboard_data[count($dashboard_data) - 1]['stripe'] = $this->getStripeHealthData();
            } elseif ('arraysubs_paypal' === $slug) {
                $dashboard_data[count($dashboard_data) - 1]['paypal'] = $this->getPayPalHealthData($gateway);
            } elseif ('arraysubs_paddle' === $slug) {
                $dashboard_data[count($dashboard_data) - 1]['paddle'] = $this->getPaddleHealthData($gateway);
            } elseif ('mollie' === $slug) {
                $dashboard_data[count($dashboard_data) - 1]['mollie'] = $this->getMollieHealthData();
            }
        }

        return new \WP_REST_Response(
            [
                'success' => true,
                'data'    => $dashboard_data,
            ],
            200
        );
    }

    /**
     * Resolve the provider's actual settings or setup page.
     *
     * Delegate slugs are not necessarily WooCommerce settings sections, and
     * inactive host plugins cannot render their settings pages.
     *
     * @param string $slug ArraySubs gateway slug.
     * @return array{url: string, label: string}
     */
    private function getGatewaySettingsLink(string $slug): array
    {
        $link = [
            'url'   => admin_url('admin.php?page=wc-settings&tab=checkout'),
            'label' => __('WooCommerce Settings', 'arraysubs'),
        ];

        if ('mollie' === $slug) {
            if (MollieAvailability::isHostPluginPresent()) {
                $link['url'] = admin_url('admin.php?page=wc-settings&tab=mollie_settings');
            } elseif (current_user_can('activate_plugins')) {
                $link['url'] = add_query_arg(
                    ['s' => 'mollie', 'plugin_status' => 'all'],
                    admin_url('plugins.php')
                );
                $link['label'] = __('Set up Mollie', 'arraysubs');
            }

            return $link;
        }

        $wc_gateways = WC()->payment_gateways()->payment_gateways();
        $gateway_id  = $slug;

        if ('stripe' === $slug && ! isset($wc_gateways[$gateway_id])) {
            $gateway_id = StripePlaceholderGateway::GATEWAY_ID;
        }

        if (! isset($wc_gateways[$gateway_id])) {
            return $link;
        }

        $gateway     = $wc_gateways[$gateway_id];
        $link['url'] = add_query_arg(
            ['page' => 'wc-settings', 'tab' => 'checkout', 'section' => $gateway->id],
            admin_url('admin.php')
        );

        if (is_callable([$gateway, 'get_settings_url'])) {
            $native_url = (string) $gateway->get_settings_url();

            if ('' !== $native_url) {
                $link['url'] = $native_url;
            }
        }

        return $link;
    }

    /**
     * Get webhook event log.
     *
     * @param \WP_REST_Request $request The REST request.
     * @return \WP_REST_Response
     */
    public function getWebhookLog(\WP_REST_Request $request): \WP_REST_Response
    {
        global $wpdb;

        $gateway    = sanitize_text_field($request->get_param('gateway') ?? '');
        $event_type = sanitize_text_field($request->get_param('event_type') ?? '');
        $per_page   = absint($request->get_param('per_page') ?? 50);
        $page       = absint($request->get_param('page') ?? 1);
        $offset     = ($page - 1) * $per_page;

        // Clamp per_page to reasonable limits
        $per_page = min(max($per_page, 1), 100);

        $table = $wpdb->prefix . 'arraysubs_webhook_events';

        // Check table existence
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $table_exists = $wpdb->get_var(
            $wpdb->prepare('SHOW TABLES LIKE %s', $table)
        );

        if (! $table_exists) {
            return new \WP_REST_Response(
                [
                    'success'     => true,
                    'data'        => [],
                    'total'       => 0,
                    'pages'       => 0,
                    'event_types' => [],
                ],
                200
            );
        }

        // The gateway clause is kept on its own because the event-type option
        // list must reflect the selected gateway but must NOT collapse to the
        // single event type that is currently selected.
        $gateway_clause = '';
        $gateway_values = [];

        if (! empty($gateway)) {
            $gateway_slugs  = $this->getWebhookLogSlugsForGateway($gateway);
            $placeholders   = implode(',', array_fill(0, count($gateway_slugs), '%s'));
            $gateway_clause = "gateway_slug IN ({$placeholders})"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            $gateway_values = $gateway_slugs;
        }

        $where_clauses = [];
        $where_values  = [];

        if ('' !== $gateway_clause) {
            $where_clauses[] = $gateway_clause;
            $where_values    = array_merge($where_values, $gateway_values);
        }

        if (! empty($event_type)) {
            $where_clauses[] = 'event_type = %s';
            $where_values[]  = $event_type;
        }

        $where = '';
        if (! empty($where_clauses)) {
            $where_sql = ' WHERE ' . implode(' AND ', $where_clauses);
            $where     = $wpdb->prepare($where_sql, ...$where_values); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
        }

        // Event types actually recorded for the current gateway scope. Each
        // gateway emits its own vocabulary (Stripe `payment_intent.*`, Paddle
        // `transaction.*`, ...), so a hardcoded list can only ever filter one
        // of them.
        $event_type_where = '';
        if ('' !== $gateway_clause) {
            $event_type_where = $wpdb->prepare(" WHERE {$gateway_clause}", ...$gateway_values); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $event_types = $wpdb->get_col(
            "SELECT DISTINCT event_type FROM {$table}{$event_type_where} ORDER BY event_type ASC"
        );

        $event_types = array_values(array_filter((array) $event_types, static function ($type) {
            return '' !== (string) $type;
        }));

        // Get total count
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $total = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$table}{$where}");

        // Get paginated events
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        $events = $wpdb->get_results(
            $wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                "SELECT gateway_slug, event_id, event_type, processed_at FROM {$table}{$where} ORDER BY processed_at DESC LIMIT %d OFFSET %d",
                $per_page,
                $offset
            ),
            ARRAY_A
        );

        return new \WP_REST_Response(
            [
                'success'     => true,
                'data'        => $events ?: [],
                'total'       => $total,
                'pages'       => (int) ceil($total / $per_page),
                'page'        => $page,
                'event_types' => $event_types,
            ],
            200
        );
    }

    /**
     * Detach gateway from a subscription.
     *
     * Removes all gateway meta, setting the subscription to manual payment.
     *
     * @param \WP_REST_Request $request The REST request.
     * @return \WP_REST_Response
     */
    public function detachGateway(\WP_REST_Request $request): \WP_REST_Response
    {
        $subscription_id = absint($request->get_param('subscription_id'));
        $subscription    = arraysubs_get_subscription($subscription_id);

        if (! $subscription instanceof \WP_Post) {
            return new \WP_REST_Response(
                [
                    'success' => false,
                    'message' => __('Subscription not found.', 'arraysubs'),
                ],
                404
            );
        }

        // The lifecycle mutex is outermost and remains held from the provider
        // proof through the authoritative context refresh, local tombstone,
        // and retry unscheduling. A sync, renewal, or second detach therefore
        // cannot observe or create the unsafe gap between those phases.
        if (! ActionScheduler::acquireLock(
            ActionScheduler::HOOK_SUBSCRIPTION_MUTATION,
            [$subscription_id]
        )) {
            return new \WP_REST_Response(
                [
                    'success' => false,
                    'message' => __('Subscription state is changing. Try detaching the gateway again.', 'arraysubs'),
                ],
                503
            );
        }

        try {
            $gateway_slug = (string) get_post_meta($subscription_id, '_payment_gateway', true);

            if ('' === $gateway_slug) {
                return new \WP_REST_Response(
                    [
                        'success' => false,
                        'message' => __('No gateway attached to this subscription.', 'arraysubs'),
                    ],
                    400
                );
            }

            // Provider-owned recurring billing must be conclusively stopped
            // before its only local identifiers are destroyed. This action
            // fails closed: inconclusive I/O leaves every identifier intact.
            $cancellation = RemoteCancellationRetry::request(
                $subscription_id,
                $gateway_slug,
                [
                    'purpose'        => 'admin_detach',
                    'reason'         => 'gateway_detached_by_admin',
                    'source'         => 'admin:' . get_current_user_id(),
                    'effective_from' => 'immediately',
                ],
                false
            );

            if (! $cancellation['success']) {
                PaymentLoggingService::logPayment(
                    sanitize_key($gateway_slug),
                    $subscription_id,
                    sprintf(
                        'Admin gateway detach blocked because remote cancellation was not confirmed (%s).',
                        sanitize_key((string) ($cancellation['error_code'] ?? 'gateway_cancellation_failed'))
                    ),
                    'error'
                );

                return new \WP_REST_Response(
                    [
                        'success' => false,
                        'message' => __('Remote recurring billing could not be confirmed as cancelled. No gateway data was detached; please try again.', 'arraysubs'),
                    ],
                    in_array(
                        ($cancellation['error_code'] ?? ''),
                        ['operation_busy', 'lifecycle_lock_busy'],
                        true
                    ) ? 503 : 502
                );
            }

            $gateway_context = (array) ($cancellation['gateway_context'] ?? []);
            $context_keys    = GatewayMetaStore::detachContextKeys();

            if (
                count($gateway_context) !== count($context_keys)
                || ! empty(array_diff(array_keys($gateway_context), $context_keys))
                || ! empty(array_diff($context_keys, array_keys($gateway_context)))
            ) {
                return new \WP_REST_Response(
                    [
                        'success' => false,
                        'message' => __('Remote cancellation was confirmed, but its gateway context could not be verified for detach. No gateway data was detached; please try again.', 'arraysubs'),
                    ],
                    500
                );
            }

            // Refresh all 27 managed keys after provider I/O. The flat
            // cancellation proof must describe this exact authoritative
            // generation before detach performs its own locked comparison.
            $authoritative_context = GatewayMetaStore::captureContext($subscription_id);

            if (is_wp_error($authoritative_context)) {
                return new \WP_REST_Response(
                    [
                        'success' => false,
                        'message' => __('Gateway context could not be verified after remote cancellation. No gateway data was detached; please try again.', 'arraysubs'),
                    ],
                    'arraysubs_gateway_meta_lock_timeout' === $authoritative_context->get_error_code() ? 503 : 500
                );
            }

            foreach ($context_keys as $key) {
                $entry = $authoritative_context[$key] ?? [];

                if (
                    absint($entry['rows'] ?? 0) > 1
                    || ! hash_equals((string) $gateway_context[$key], (string) ($entry['value'] ?? ''))
                ) {
                    return new \WP_REST_Response(
                        [
                            'success' => false,
                            'message' => __('Gateway context changed during remote cancellation. The newer context was preserved; refresh before retrying.', 'arraysubs'),
                        ],
                        409
                    );
                }
            }

            $mutated = GatewayMetaStore::detach(
                $subscription_id,
                $gateway_context
            );

            if (is_wp_error($mutated) || ! GatewayMetaStore::isFullyDetached($subscription_id)) {
                $status = 500;

                if (is_wp_error($mutated)) {
                    $error_data = $mutated->get_error_data();
                    $status     = is_array($error_data) ? absint($error_data['status'] ?? 0) : 0;
                    if ($status < 400 || $status > 599) {
                        $status = 'arraysubs_gateway_meta_lock_timeout' === $mutated->get_error_code() ? 503 : 500;
                    }
                }

                return new \WP_REST_Response(
                    [
                        'success' => false,
                        'message' => __('Gateway could not be detached. Please try again.', 'arraysubs'),
                    ],
                    $status
                );
            }

            ActionScheduler::unscheduleAllForSubscriptionArg(
                ActionScheduler::HOOK_GATEWAY_META_RETRY,
                $subscription_id,
                ActionScheduler::GROUP_GATEWAY
            );
            ActionScheduler::unscheduleAllForSubscriptionArg(
                ActionScheduler::HOOK_RETRY_GATEWAY_REMOTE_CANCELLATION,
                $subscription_id,
                ActionScheduler::GROUP_GATEWAY
            );
            ActionScheduler::unscheduleAllForSubscriptionArg(
                ActionScheduler::HOOK_RETRY_AUTO_DOWNGRADE,
                $subscription_id,
                ActionScheduler::GROUP_STATUS
            );

            PaymentLoggingService::logPayment(
                $gateway_slug,
                $subscription_id,
                sprintf(
                    'Gateway detached by admin (user #%d). Subscription reverted to manual payment.',
                    get_current_user_id()
                )
            );

            return new \WP_REST_Response(
                [
                    'success' => true,
                    'message' => __('Gateway detached. Subscription reverted to manual payment.', 'arraysubs'),
                ],
                200
            );
        } finally {
            ActionScheduler::releaseLock(
                ActionScheduler::HOOK_SUBSCRIPTION_MUTATION,
                [$subscription_id]
            );
        }
    }

    /**
     * Collect a gateway's explanations for the capabilities it does not support.
     *
     * Lets the dashboard say why a feature is missing on this gateway instead
     * of leaving the merchant to guess. Gateways opt in by implementing
     * getUnsupportedCapabilityMessages(); the method is duck-typed so
     * AutomaticGatewayContract stays unchanged.
     *
     * @param mixed $gateway      Gateway instance.
     * @param array $capabilities Capability map.
     * @return array<string, string>
     */
    private function getCapabilityNotes($gateway, array $capabilities): array
    {
        if (! is_object($gateway) || ! method_exists($gateway, 'getUnsupportedCapabilityMessages')) {
            return [];
        }

        $messages = (array) $gateway->getUnsupportedCapabilityMessages();
        $notes    = [];

        foreach ($messages as $capability => $message) {
            // Only explain what is actually switched off.
            if (empty($capabilities[$capability]) && is_string($message) && '' !== $message) {
                $notes[(string) $capability] = $message;
            }
        }

        return $notes;
    }

    /**
     * Count active subscriptions using a specific gateway.
     *
     * @param string $gateway_slug The gateway slug.
     * @return int
     */
    private function countSubscriptionsForGateway(string $gateway_slug): int
    {
        global $wpdb;

        // Legacy subscriptions can carry the host gateway's raw WooCommerce
        // payment-method ID instead of the canonical delegate slug; count
        // those too so the dashboard reflects reality.
        $slugs   = [$gateway_slug];
        $gateway = GatewayRegistry::get($gateway_slug);

        if ($gateway && method_exists($gateway, 'getGatewayAliases')) {
            foreach ((array) $gateway->getGatewayAliases() as $alias) {
                $slugs[] = sanitize_key((string) $alias);
            }
        }

        $slugs        = array_values(array_unique(array_filter($slugs)));
        $placeholders = implode(',', array_fill(0, count($slugs), '%s'));

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $count = $wpdb->get_var(
            $wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                "SELECT COUNT(DISTINCT p.ID)
                FROM {$wpdb->posts} p
                INNER JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id
                WHERE p.post_type = 'arraysubs_data'
                AND p.post_status IN ('arraysubs-active', 'arraysubs-paused', 'arraysubs-on-hold', 'arraysubs-trial', 'arraysubs-pending')
                AND pm.meta_key = '_payment_gateway'
                AND pm.meta_value IN ({$placeholders})",
                ...$slugs
            )
        );

        return (int) $count;
    }

    /**
     * Get the last webhook event timestamp for a gateway.
     *
     * @param string $gateway_slug The gateway slug.
     * @return string|null ISO 8601 date or null.
     */
    private function getLastWebhookTimestamp(string $gateway_slug): ?string
    {
        global $wpdb;

        $table = $wpdb->prefix . 'arraysubs_webhook_events';

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $table_exists = $wpdb->get_var(
            $wpdb->prepare('SHOW TABLES LIKE %s', $table)
        );

        if (! $table_exists) {
            return null;
        }

        $gateway_slugs = $this->getWebhookLogSlugsForGateway($gateway_slug);
        $placeholders  = implode(',', array_fill(0, count($gateway_slugs), '%s'));

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $last = $wpdb->get_var(
            $wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                "SELECT processed_at FROM {$table} WHERE gateway_slug IN ({$placeholders}) ORDER BY processed_at DESC LIMIT 1",
                ...$gateway_slugs
            )
        );

        return $last ?: null;
    }

    /**
     * Get official Stripe plugin health data.
     *
     * @return array
     */
    /**
     * Diagnostics for the PayPal gateway.
     *
     * @param mixed $gateway Gateway instance.
     * @return array
     */
    private function getPayPalHealthData($gateway): array
    {
        $settings = get_option('woocommerce_arraysubs_paypal_settings', []);
        $settings = is_array($settings) ? $settings : [];

        $webhook_id = (string) ($settings['webhook_id'] ?? '');

        return [
            'credentials_configured' => '' !== (string) ($settings['client_id'] ?? '')
                && '' !== (string) ($settings['client_secret'] ?? ''),
            // Reported first-class because a missing Webhook ID is not a warning,
            // it is a broken integration: nothing PayPal sends can be verified.
            'webhook_id_configured'  => '' !== $webhook_id,
            'webhook_url'            => rest_url($this->namespace . '/webhooks/arraysubs_paypal'),
            'required_events'        => PayPalGateway::getRequiredWebhookEvents(),
            'last_webhook_at'        => $this->getLastWebhookTimestamp('arraysubs_paypal'),
            'blocking_issues'        => '' === $webhook_id
                ? [__('No PayPal Webhook ID is configured. Until one is set, ArraySubs cannot verify anything PayPal sends, so no payment can be recognised — PayPal is therefore hidden at checkout.', 'arraysubs')]
                : [],
        ];
    }

    /**
     * Diagnostics for the Paddle gateway.
     *
     * @param mixed $gateway Gateway instance.
     * @return array
     */
    private function getPaddleHealthData($gateway): array
    {
        $settings = get_option('woocommerce_arraysubs_paddle_settings', []);
        $settings = is_array($settings) ? $settings : [];

        $webhook_secret = (string) ($settings['webhook_secret'] ?? '');
        $issues         = [];

        if ('' === $webhook_secret) {
            $issues[] = __('No Paddle webhook secret is configured. Paddle notifications are the only way payments are recognised, so nothing would complete — Paddle is therefore hidden at checkout.', 'arraysubs');
        }

        $tax_drift = PaddleTaxResolver::getTaxModeDrift();

        if ([] !== $tax_drift) {
            $issues[] = sprintf(
                /* translators: 1: tax mode Paddle stored, 2: tax mode ArraySubs requested */
                __('Paddle stored tax mode "%1$s" on a price ArraySubs created with "%2$s". Amounts cannot be reconciled against WooCommerce order totals until the account allows the requested mode.', 'arraysubs'),
                (string) ($tax_drift['served'] ?? ''),
                (string) ($tax_drift['pinned'] ?? '')
            );
        }

        $version_drift = PaddleApiClient::getObservedVersionDrift();

        if ('' !== $version_drift) {
            $issues[] = sprintf(
                /* translators: 1: version Paddle served, 2: version ArraySubs pinned */
                __('Paddle served API version %1$s while ArraySubs requested %2$s. Response shapes may differ from the version this integration was tested against.', 'arraysubs'),
                $version_drift,
                PaddleApiClient::getApiVersion()
            );
        }

        return [
            'credentials_configured' => '' !== (string) ($settings['api_key'] ?? '')
                && '' !== (string) ($settings['client_token'] ?? ''),
            'webhook_secret_configured' => '' !== $webhook_secret,
            'webhook_url'            => rest_url($this->namespace . '/webhooks/arraysubs_paddle'),
            'api_version'            => PaddleApiClient::getApiVersion(),
            'api_version_drift'      => $version_drift,
            'tax_mode'               => PaddleTaxResolver::getTaxMode(),
            'tax_mode_drift'         => $tax_drift,
            'early_renewal_enabled'  => is_object($gateway)
                && method_exists($gateway, 'supportsSubscriptionCapability')
                && $gateway->supportsSubscriptionCapability('early_renewal'),
            'last_webhook_at'        => $this->getLastWebhookTimestamp('arraysubs_paddle'),
            'blocking_issues'        => $issues,
        ];
    }

    /**
     * Diagnostics for the Mollie delegate.
     *
     * @return array
     */
    private function getMollieHealthData(): array
    {
        $mode    = MollieAvailability::getGlobalMode();
        $api_key = MollieAvailability::getApiKey($mode);
        $issues  = [];

        if ('' === $api_key) {
            $issues[] = __('No Mollie API key is configured for the store\'s current mode, so ArraySubs cannot charge renewals.', 'arraysubs');
        }

        if (! MollieAvailability::customerStorageEnabled()) {
            $issues[] = __('Mollie customer storage is switched off in the Mollie plugin. Without a stored customer Mollie holds no mandate, so renewals cannot be charged automatically.', 'arraysubs');
        }

        $capable = MollieAvailability::subscriptionCapableGatewayIds();

        if ([] === $capable) {
            $issues[] = __('No enabled Mollie method can hold a mandate. Several methods are only mandate-capable when SEPA Direct Debit is enabled on your Mollie profile.', 'arraysubs');
        }

        return [
            'availability'            => MollieAvailability::getStatus(),
            'installed_version'       => MollieAvailability::getInstalledVersion(),
            'mode'                    => $mode,
            'api_key_configured'      => '' !== $api_key,
            'customer_storage_enabled' => MollieAvailability::customerStorageEnabled(),
            'mandate_capable_methods' => $capable,
            'trial_capable_methods'   => MollieTrialAvailability::getTrialCapableGatewayIds(),
            'webhook_url'             => rest_url($this->namespace . '/webhooks/mollie'),
            'last_webhook_at'         => $this->getLastWebhookTimestamp('mollie'),
            'blocking_issues'         => $issues,
        ];
    }

    /**
     * Diagnostics for the Stripe delegate.
     *
     * @return array
     */
    private function getStripeHealthData(): array
    {
        $settings          = get_option('woocommerce_stripe_settings', []);
        $settings          = is_array($settings) ? $settings : [];
        $official_secret   = '' !== $this->getOfficialStripeWebhookSecret($settings);
        $secondary_secret  = '' !== StripeSettingsTab::getSecondaryWebhookSecret();
        $official_webhook  = $this->getOfficialStripeWebhookUrl($settings);
        $secondary_status  = StripeWebhookProvisioner::getStoredStatus();
        $secondary_webhook = StripeWebhookProvisioner::getEndpointUrl();
        $account           = [];

        if (StripeAvailability::isAvailable() && class_exists('\WC_Stripe_API')) {
            try {
                $response = \WC_Stripe_API::retrieve('account');
                if (is_object($response) && empty($response->error)) {
                    $account = [
                        'id'              => isset($response->id) ? (string) $response->id : '',
                        'display_name'    => isset($response->settings->dashboard->display_name) ? (string) $response->settings->dashboard->display_name : '',
                        'charges_enabled' => ! empty($response->charges_enabled),
                        'payouts_enabled' => ! empty($response->payouts_enabled),
                    ];
                }
            } catch (\Throwable $throwable) {
                $account = [
                    'error' => $throwable->getMessage(),
                ];
            }
        }

        return [
            'availability'                    => StripeAvailability::getStatus(),
            'installed_version'               => StripeAvailability::getInstalledVersion(),
            'minimum_version'                 => StripeAvailability::getMinVersion(),
            'tested_version'                  => StripeAvailability::getTestedVersion(),
            'official_webhook_configured'     => $official_secret,
            'official_webhook_url'            => $official_webhook,
            'secondary_webhook_configured'    => $secondary_secret,
            'secondary_webhook_url'           => $secondary_webhook,
            'secondary_webhook_endpoint_id'    => $secondary_status['endpoint_id'] ?? '',
            'secondary_webhook_mode'           => $secondary_status['mode'] ?? '',
            'secondary_webhook_last_error'     => $secondary_status['last_error'] ?? '',
            'secondary_last_webhook_at'       => $this->getLastWebhookTimestamp('arraysubs_stripe'),
            'account'                         => $account,
        ];
    }

    /**
     * Get webhook event table slugs that belong to a visible gateway.
     *
     * @param string $gateway_slug Gateway slug.
     * @return array<int, string>
     */
    private function getWebhookLogSlugsForGateway(string $gateway_slug): array
    {
        $gateway_slug = sanitize_key($gateway_slug);

        // Delegates record events under their secondary webhook slug; without
        // this mapping the dashboard reports a working integration as never
        // having received a webhook.
        $secondary_slugs = [
            'stripe' => ['stripe', 'arraysubs_stripe'],
            'mollie' => ['mollie', 'arraysubs_mollie'],
        ];

        return $secondary_slugs[$gateway_slug] ?? [$gateway_slug];
    }

    /**
     * Get the active Woo Stripe webhook signing secret.
     *
     * @param array<string, mixed> $settings Woo Stripe settings.
     * @return string
     */
    private function getOfficialStripeWebhookSecret(array $settings): string
    {
        $test_mode = $this->isOfficialStripeTestMode($settings);
        $primary   = $test_mode ? 'test_webhook_secret' : 'webhook_secret';
        $fallback  = $test_mode ? 'webhook_secret' : 'test_webhook_secret';

        $secret = trim((string) ($settings[$primary] ?? ''));
        if ('' !== $secret) {
            return $secret;
        }

        return trim((string) ($settings[$fallback] ?? ''));
    }

    /**
     * Check whether the official Stripe plugin is in test mode.
     *
     * @param array<string, mixed> $settings Woo Stripe settings.
     * @return bool
     */
    private function isOfficialStripeTestMode(array $settings): bool
    {
        if (class_exists('\WC_Stripe_Mode')) {
            return (bool) \WC_Stripe_Mode::is_test();
        }

        return 'yes' === ($settings['testmode'] ?? 'no');
    }

    /**
     * Get the official Woo Stripe webhook URL.
     *
     * @param array<string, mixed>|null $settings Woo Stripe settings.
     * @return string
     */
    private function getOfficialStripeWebhookUrl(?array $settings = null): string
    {
        $settings = is_array($settings) ? $settings : get_option('woocommerce_stripe_settings', []);
        $settings = is_array($settings) ? $settings : [];

        $data_key = $this->isOfficialStripeTestMode($settings) ? 'test_webhook_data' : 'webhook_data';
        $data     = $settings[$data_key] ?? [];

        if (is_array($data) && ! empty($data['url'])) {
            return esc_url_raw((string) $data['url']);
        }

        return add_query_arg('wc-api', 'wc_stripe', home_url('/'));
    }
}
