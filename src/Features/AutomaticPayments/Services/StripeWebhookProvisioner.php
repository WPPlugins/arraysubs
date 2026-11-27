<?php

/**
 * Stripe secondary webhook provisioning.
 *
 * Creates and repairs the ArraySubs Stripe webhook endpoint using the active
 * WooCommerce Stripe Gateway API connection.
 *
 * @package ArraySubs\Features\AutomaticPayments\Services
 */

namespace ArraySubs\Features\AutomaticPayments\Services;

defined('ABSPATH') || exit;

/**
 * Stripe webhook provisioning service.
 */
class StripeWebhookProvisioner
{
    /**
     * Enable auto-loading.
     *
     * @var bool
     */
    public static $loadable = true;

    /**
     * Auto-check transient prefix.
     *
     * @var string
     */
    private const AUTO_CHECK_TRANSIENT = 'arraysubs_stripe_secondary_webhook_checked_';

    /**
     * Constructor.
     */
    public function __construct()
    {
        add_action('admin_init', [$this, 'maybeEnsureWebhook']);
        add_action('woocommerce_update_options_checkout_stripe', [$this, 'ensureWebhookAfterSettingsSave'], 90);
        add_action('woocommerce_update_options_checkout_arraysubs_stripe', [$this, 'ensureWebhookAfterSettingsSave'], 90);
    }

    /**
     * Provision the webhook after Woo/ArraySubs Stripe settings are saved.
     *
     * @return void
     */
    public function ensureWebhookAfterSettingsSave(): void
    {
        if (! current_user_can('manage_woocommerce')) {
            return;
        }

        self::ensureEndpoint(['force_check' => true]);
    }

    /**
     * Ensure the webhook exists after Stripe credentials become available.
     *
     * @return void
     */
    public function maybeEnsureWebhook(): void
    {
        if (! is_admin() || wp_doing_ajax() || ! current_user_can('manage_woocommerce')) {
            return;
        }

        if (! self::isWooStripeEnabled() || self::hasStoredEndpoint()) {
            return;
        }

        $mode          = self::getCurrentMode();
        $transient_key = self::AUTO_CHECK_TRANSIENT . $mode;

        if (get_transient($transient_key)) {
            return;
        }

        set_transient($transient_key, '1', 15 * MINUTE_IN_SECONDS);

        self::ensureEndpoint();
    }

    /**
     * Create or repair the ArraySubs secondary Stripe webhook endpoint.
     *
     * @param array<string, mixed> $args Provisioning args.
     * @return array<string, mixed>
     */
    public static function ensureEndpoint(array $args = []): array
    {
        $force_check = ! empty($args['force_check']);
        $mode        = self::getCurrentMode();
        $url         = self::getEndpointUrl();

        if (! StripeAvailability::isAvailable() || ! class_exists('\WC_Stripe_API')) {
            return self::recordFailure(
                __('WooCommerce Stripe Gateway is not available.', 'arraysubs'),
                $mode
            );
        }

        self::setWooStripeMode($mode);

        if ('' === self::getActiveSecretKey()) {
            return self::recordFailure(
                __('WooCommerce Stripe API credentials are not configured for the active mode.', 'arraysubs'),
                $mode
            );
        }

        $stored_secret = StripeSettingsTab::getSecondaryWebhookSecret($mode);
        $stored_id     = StripeSettingsTab::getSecondaryWebhookEndpointId($mode);

        if (! $force_check && '' !== $stored_secret && '' !== $stored_id) {
            return self::buildResult(true, __('ArraySubs Stripe webhook is already configured.', 'arraysubs'), [
                'configured' => true,
                'created'    => false,
                'endpoint_id' => $stored_id,
                'mode'        => $mode,
                'url'         => $url,
            ]);
        }

        $list = self::listWebhookEndpoints();
        if (is_wp_error($list)) {
            return self::recordFailure($list->get_error_message(), $mode);
        }

        $health = self::inspectEndpointHealth($list, $mode, $url, $stored_secret, $stored_id);
        if (! empty($health['healthy'])) {
            $endpoint = is_array($health['_endpoint'] ?? null) ? $health['_endpoint'] : [];
            if (! empty($endpoint)) {
                self::storeEndpointMetadata($endpoint, $mode, $stored_secret);
            }

            return self::buildResult(true, __('ArraySubs Stripe webhook endpoint is enabled.', 'arraysubs'), array_merge(
                self::removeInternalHealthFields($health),
                [
                    'configured' => true,
                    'created'    => false,
                ]
            ));
        }

        $existing_endpoint = is_array($health['_endpoint'] ?? null) ? $health['_endpoint'] : [];
        if (self::canRepairEndpointInPlace($existing_endpoint, $url, $stored_secret, $stored_id)) {
            $repaired = self::repairEndpointInPlace($existing_endpoint, $mode, $url, $stored_secret, $stored_id);
            if (is_wp_error($repaired)) {
                return self::recordFailure($repaired->get_error_message(), $mode);
            }

            return $repaired;
        }

        $matching = self::filterMatchingEndpoints($list, $url);

        foreach ($matching as $endpoint) {
            if (! is_array($endpoint) || empty($endpoint['id'])) {
                continue;
            }

            $deleted = self::deleteWebhookEndpoint((string) $endpoint['id']);
            if (is_wp_error($deleted)) {
                return self::recordFailure($deleted->get_error_message(), $mode);
            }
        }

        $created = self::createWebhookEndpoint($url);
        if (is_wp_error($created)) {
            return self::recordFailure($created->get_error_message(), $mode);
        }

        $secret = (string) ($created['secret'] ?? '');
        if ('' === $secret) {
            return self::recordFailure(
                __('Stripe did not return a webhook signing secret for the new endpoint.', 'arraysubs'),
                $mode
            );
        }

        self::storeEndpointMetadata($created, $mode, $secret);

        return self::buildResult(true, __('ArraySubs Stripe webhook endpoint created.', 'arraysubs'), [
            'configured'   => true,
            'created'      => true,
            'endpoint_id'  => (string) ($created['id'] ?? ''),
            'mode'         => $mode,
            'secret_saved' => true,
            'url'          => $url,
        ]);
    }

    /**
     * Check whether the active ArraySubs Stripe webhook exists remotely and is usable.
     *
     * This method is intentionally read-only. Call ensureEndpoint() when repair
     * should be attempted.
     *
     * @return array<string, mixed>
     */
    public static function checkEndpointHealth(): array
    {
        $mode          = self::getCurrentMode();
        $url           = self::getEndpointUrl();
        $stored_secret = StripeSettingsTab::getSecondaryWebhookSecret($mode);
        $stored_id     = StripeSettingsTab::getSecondaryWebhookEndpointId($mode);

        if (! StripeAvailability::isAvailable() || ! class_exists('\WC_Stripe_API')) {
            return self::buildHealthResult(false, __('WooCommerce Stripe Gateway is not available.', 'arraysubs'), [
                'mode'           => $mode,
                'url'            => $url,
                'secret_present' => '' !== $stored_secret,
            ]);
        }

        self::setWooStripeMode($mode);

        if ('' === self::getActiveSecretKey()) {
            return self::buildHealthResult(false, __('WooCommerce Stripe API credentials are not configured for the active mode.', 'arraysubs'), [
                'mode'           => $mode,
                'url'            => $url,
                'secret_present' => '' !== $stored_secret,
            ]);
        }

        $list = self::listWebhookEndpoints();
        if (is_wp_error($list)) {
            return self::buildHealthResult(false, $list->get_error_message(), [
                'mode'           => $mode,
                'url'            => $url,
                'secret_present' => '' !== $stored_secret,
            ]);
        }

        return self::removeInternalHealthFields(
            self::inspectEndpointHealth($list, $mode, $url, $stored_secret, $stored_id)
        );
    }

    /**
     * Get current Woo Stripe mode.
     *
     * @return string test|live
     */
    public static function getCurrentMode(): string
    {
        if (class_exists('\WC_Stripe_Mode')) {
            return \WC_Stripe_Mode::is_test() ? 'test' : 'live';
        }

        $settings = get_option('woocommerce_stripe_settings', []);
        $settings = is_array($settings) ? $settings : [];

        return 'yes' === (string) ($settings['testmode'] ?? 'no') ? 'test' : 'live';
    }

    /**
     * Get the endpoint URL.
     *
     * @return string
     */
    public static function getEndpointUrl(): string
    {
        return rest_url('arraysubs/v1/webhooks/arraysubs_stripe');
    }

    /**
     * Whether a Stripe endpoint URL serves the expected endpoint URL.
     *
     * A request without HTTPS (a system cron) builds an http:// URL when the
     * saved site address is http:// although the site is served over HTTPS;
     * an https endpoint at the same address still serves it. A stored http://
     * endpoint seen from an HTTPS request does not, so moving a site to HTTPS
     * still recreates it.
     *
     * @param string $expected Expected endpoint URL, from {@see self::getEndpointUrl()}.
     * @param string $actual   URL of the endpoint at Stripe.
     * @return bool
     */
    private static function endpointUrlMatches(string $expected, string $actual): bool
    {
        return $expected === $actual
            || ('' !== $actual && set_url_scheme($expected, 'https') === $actual);
    }

    /**
     * Get stored status for the active webhook endpoint.
     *
     * @return array<string, mixed>
     */
    public static function getStoredStatus(): array
    {
        $mode    = self::getCurrentMode();
        $options = StripeSettingsTab::getOptions();

        return [
            'mode'               => $mode,
            'endpoint_id'        => StripeSettingsTab::getSecondaryWebhookEndpointId($mode),
            'url'                => (string) ($options[self::modeKey($mode, 'secondary_webhook_url')] ?? self::getEndpointUrl()),
            'secret_present'     => '' !== StripeSettingsTab::getSecondaryWebhookSecret($mode),
            'schema_fingerprint' => (string) ($options[self::modeKey($mode, 'secondary_webhook_schema_fingerprint')] ?? ''),
            'last_error'         => (string) ($options[self::modeKey($mode, 'secondary_webhook_last_error')] ?? ''),
            'updated_at'         => (string) ($options[self::modeKey($mode, 'secondary_webhook_updated_at')] ?? ''),
        ];
    }

    /**
     * Get required Stripe events for the secondary endpoint.
     *
     * @return array<int, string>
     */
    public static function getRequiredEvents(): array
    {
        return [
            'payment_intent.succeeded',
            'payment_intent.payment_failed',
            'payment_intent.requires_action',
            'invoice.payment_succeeded',
            'invoice.payment_failed',
            'charge.succeeded',
            'charge.refunded',
            'charge.dispute.created',
            'charge.dispute.closed',
            'setup_intent.succeeded',
            'customer.source.expiring',
            'payment_method.updated',
            'payment_method.automatically_updated',
            'payment_method.card_automatically_updated',
            // The provisioner drives the remote endpoint's event list, so an
            // event added to the delegate's map but not here is never delivered.
            // customer.updated reports a changed default card (Billing Portal or
            // My Account "Make default"), which is what binds a new card;
            // payment_method.attached only refreshes an already bound card.
            'payment_method.attached',
            'customer.updated',
            // A bank-debit mandate (SEPA Direct Debit, …) revoked or expired
            // at Stripe: the bound method can no longer be debited.
            'mandate.updated',
        ];
    }

    /**
     * Get a stable fingerprint for the required remote endpoint schema.
     *
     * The fingerprint makes event-list changes self-migrating without tying the
     * migration to a plugin version number.
     *
     * @return string
     */
    public static function getRequiredEventsFingerprint(): string
    {
        $events = array_values(array_unique(self::getRequiredEvents()));
        sort($events, SORT_STRING);

        return hash('sha256', implode("\n", $events));
    }

    /**
     * Check whether the official WooCommerce Stripe gateway is enabled.
     *
     * @return bool
     */
    public static function isWooStripeEnabled(): bool
    {
        $settings = get_option('woocommerce_stripe_settings', []);
        $settings = is_array($settings) ? $settings : [];

        return 'yes' === (string) ($settings['enabled'] ?? 'no');
    }

    /**
     * Check whether the active endpoint appears fully stored locally.
     *
     * @return bool
     */
    public static function hasStoredEndpoint(): bool
    {
        $mode = self::getCurrentMode();

        return '' !== StripeSettingsTab::getSecondaryWebhookSecret($mode)
            && '' !== StripeSettingsTab::getSecondaryWebhookEndpointId($mode);
    }

    /**
     * Set Woo Stripe API to the active mode before making Stripe API calls.
     *
     * @param string $mode Stripe mode.
     * @return void
     */
    private static function setWooStripeMode(string $mode): void
    {
        if (method_exists('\WC_Stripe_API', 'set_secret_key_for_mode')) {
            \WC_Stripe_API::set_secret_key_for_mode($mode);
        }
    }

    /**
     * Get the active Woo Stripe secret API key.
     *
     * @return string
     */
    private static function getActiveSecretKey(): string
    {
        if (method_exists('\WC_Stripe_API', 'get_secret_key')) {
            return trim((string) \WC_Stripe_API::get_secret_key());
        }

        $settings = get_option('woocommerce_stripe_settings', []);
        $settings = is_array($settings) ? $settings : [];
        $mode     = self::getCurrentMode();

        return trim((string) ($settings['test' === $mode ? 'test_secret_key' : 'secret_key'] ?? ''));
    }

    /**
     * List Stripe webhook endpoints for the active account/mode.
     *
     * @return array<int, array<string, mixed>>|\WP_Error
     */
    private static function listWebhookEndpoints()
    {
        $response = self::stripeRetrieve('webhook_endpoints?limit=100');
        if (is_wp_error($response)) {
            return $response;
        }

        return is_array($response['data'] ?? null) ? $response['data'] : [];
    }

    /**
     * Create a Stripe webhook endpoint.
     *
     * @param string $url Endpoint URL.
     * @return array<string, mixed>|\WP_Error
     */
    private static function createWebhookEndpoint(string $url)
    {
        $params = [
            'url'            => esc_url_raw($url),
            'enabled_events' => self::getRequiredEvents(),
            'description'    => 'ArraySubs secondary Stripe webhook',
        ];

        if (defined('WC_Stripe_API::STRIPE_API_VERSION')) {
            $params['api_version'] = \WC_Stripe_API::STRIPE_API_VERSION;
        }

        return self::stripeRequest($params, 'webhook_endpoints', 'POST');
    }

    /**
     * Check whether an existing endpoint can be safely repaired in place.
     *
     * Updating the existing endpoint preserves both its ID and its signing
     * secret. Re-creation remains the fallback for deleted endpoints, URL
     * mismatches, and local records without a signing secret.
     *
     * @param array<string, mixed> $endpoint     Stripe endpoint data.
     * @param string               $url          Expected endpoint URL.
     * @param string               $stored_secret Stored signing secret.
     * @param string               $stored_id    Stored endpoint ID.
     * @return bool
     */
    private static function canRepairEndpointInPlace(array $endpoint, string $url, string $stored_secret, string $stored_id): bool
    {
        if ('' === $stored_secret || '' === $stored_id || empty($endpoint['id'])) {
            return false;
        }

        if ($stored_id !== (string) $endpoint['id'] || ! self::endpointUrlMatches($url, (string) ($endpoint['url'] ?? ''))) {
            return false;
        }

        if (self::isEndpointDeleted($endpoint)) {
            return false;
        }

        return ! self::isEndpointEnabled($endpoint)
            || ! empty(self::getMissingRequiredEvents($endpoint));
    }

    /**
     * Repair the stored endpoint schema and status without rotating its secret.
     *
     * @param array<string, mixed> $endpoint      Stripe endpoint data.
     * @param string               $mode          Stripe mode.
     * @param string               $url           Expected endpoint URL.
     * @param string               $stored_secret Stored signing secret.
     * @param string               $stored_id     Stored endpoint ID.
     * @return array<string, mixed>|\WP_Error
     */
    private static function repairEndpointInPlace(array $endpoint, string $mode, string $url, string $stored_secret, string $stored_id)
    {
        $enabled_events = self::getEndpointEnabledEvents($endpoint);

        if (! in_array('*', $enabled_events, true)) {
            $enabled_events = array_values(array_unique(array_merge($enabled_events, self::getRequiredEvents())));
            sort($enabled_events, SORT_STRING);
        }

        $params = [
            'enabled_events' => $enabled_events,
        ];

        if (! self::isEndpointEnabled($endpoint)) {
            $params['disabled'] = 'false';
        }

        $updated = self::stripeRequest(
            $params,
            'webhook_endpoints/' . rawurlencode($stored_id),
            'POST'
        );

        if (is_wp_error($updated)) {
            return $updated;
        }

        $list = self::listWebhookEndpoints();
        if (is_wp_error($list)) {
            return $list;
        }

        $health = self::inspectEndpointHealth($list, $mode, $url, $stored_secret, $stored_id);
        if (empty($health['healthy'])) {
            return new \WP_Error(
                'arraysubs_stripe_webhook_repair_unverified',
                (string) ($health['message'] ?? __('Stripe did not confirm the webhook repair.', 'arraysubs'))
            );
        }

        $verified_endpoint = is_array($health['_endpoint'] ?? null) ? $health['_endpoint'] : [];
        if (empty($verified_endpoint)) {
            return new \WP_Error(
                'arraysubs_stripe_webhook_repair_missing',
                __('Stripe did not return the repaired webhook endpoint during verification.', 'arraysubs')
            );
        }

        self::storeEndpointMetadata($verified_endpoint, $mode, $stored_secret);

        return self::buildResult(true, __('ArraySubs Stripe webhook endpoint repaired in place.', 'arraysubs'), array_merge(
            self::removeInternalHealthFields($health),
            [
                'configured' => true,
                'created'    => false,
                'updated'    => true,
            ]
        ));
    }

    /**
     * Delete a Stripe webhook endpoint.
     *
     * @param string $endpoint_id Endpoint ID.
     * @return array<string, mixed>|\WP_Error
     */
    private static function deleteWebhookEndpoint(string $endpoint_id)
    {
        return self::stripeRequest([], 'webhook_endpoints/' . rawurlencode($endpoint_id), 'DELETE');
    }

    /**
     * Filter endpoint list down to active ArraySubs endpoint URL matches.
     *
     * @param array<int, array<string, mixed>> $endpoints Endpoint list.
     * @param string                           $url       Endpoint URL.
     * @return array<int, array<string, mixed>>
     */
    private static function filterMatchingEndpoints(array $endpoints, string $url): array
    {
        return array_values(array_filter($endpoints, static function ($endpoint) use ($url): bool {
            if (! is_array($endpoint)) {
                return false;
            }

            return self::endpointUrlMatches($url, (string) ($endpoint['url'] ?? ''))
                && 'deleted' !== (string) ($endpoint['status'] ?? '');
        }));
    }

    /**
     * Inspect the remote endpoint list for the active ArraySubs webhook.
     *
     * @param array<int, array<string, mixed>> $endpoints     Endpoint list.
     * @param string                           $mode          Stripe mode.
     * @param string                           $url           Expected endpoint URL.
     * @param string                           $stored_secret Stored signing secret.
     * @param string                           $stored_id     Stored endpoint ID.
     * @return array<string, mixed>
     */
    private static function inspectEndpointHealth(array $endpoints, string $mode, string $url, string $stored_secret, string $stored_id): array
    {
        $matching        = self::filterMatchingEndpoints($endpoints, $url);
        $stored_endpoint = '' !== $stored_id ? self::findEndpointById($endpoints, $stored_id) : null;
        $endpoint        = null;

        if (is_array($stored_endpoint)) {
            if (self::isEndpointDeleted($stored_endpoint)) {
                return self::buildHealthResult(false, __('The stored ArraySubs Stripe webhook endpoint was deleted in Stripe. Refresh to recreate it.', 'arraysubs'), [
                    'mode'                    => $mode,
                    'url'                     => $url,
                    'endpoint_id'             => $stored_id,
                    'endpoint_status'         => (string) ($stored_endpoint['status'] ?? ''),
                    'secret_present'          => '' !== $stored_secret,
                    'matching_endpoint_count' => count($matching),
                ]);
            }

            if (! self::endpointUrlMatches($url, (string) ($stored_endpoint['url'] ?? ''))) {
                return self::buildHealthResult(false, __('The stored ArraySubs Stripe webhook endpoint points to a different URL. Refresh to recreate it.', 'arraysubs'), [
                    'mode'                    => $mode,
                    'url'                     => $url,
                    'endpoint_id'             => $stored_id,
                    'endpoint_status'         => (string) ($stored_endpoint['status'] ?? ''),
                    'secret_present'          => '' !== $stored_secret,
                    'matching_endpoint_count' => count($matching),
                ]);
            }

            $endpoint = $stored_endpoint;
        } elseif ('' !== $stored_id) {
            return self::buildHealthResult(false, __('The stored ArraySubs Stripe webhook endpoint was not found in Stripe. Refresh to recreate it.', 'arraysubs'), [
                'mode'                    => $mode,
                'url'                     => $url,
                'endpoint_id'             => $stored_id,
                'secret_present'          => '' !== $stored_secret,
                'matching_endpoint_count' => count($matching),
            ]);
        } elseif (! empty($matching)) {
            $endpoint = reset($matching);
        }

        if (! is_array($endpoint)) {
            return self::buildHealthResult(false, __('No active ArraySubs Stripe webhook endpoint was found in Stripe. Refresh to recreate it.', 'arraysubs'), [
                'mode'                    => $mode,
                'url'                     => $url,
                'secret_present'          => '' !== $stored_secret,
                'matching_endpoint_count' => 0,
            ]);
        }

        $endpoint_id     = (string) ($endpoint['id'] ?? '');
        $endpoint_status = (string) ($endpoint['status'] ?? '');

        if ('' === $stored_secret) {
            return self::buildHealthResult(false, __('The Stripe endpoint exists, but ArraySubs does not have its signing secret. Refresh to recreate it and save a new secret.', 'arraysubs'), [
                'mode'                    => $mode,
                'url'                     => $url,
                'endpoint_id'             => $endpoint_id,
                'endpoint_status'         => $endpoint_status,
                'secret_present'          => false,
                'matching_endpoint_count' => count($matching),
                '_endpoint'               => $endpoint,
            ]);
        }

        if (! self::isEndpointEnabled($endpoint)) {
            return self::buildHealthResult(false, __('The ArraySubs Stripe webhook endpoint exists but is disabled. ArraySubs will retry enabling it automatically.', 'arraysubs'), [
                'mode'                    => $mode,
                'url'                     => $url,
                'endpoint_id'             => $endpoint_id,
                'endpoint_status'         => $endpoint_status,
                'secret_present'          => true,
                'matching_endpoint_count' => count($matching),
                '_endpoint'               => $endpoint,
            ]);
        }

        $missing_events = self::getMissingRequiredEvents($endpoint);
        if (! empty($missing_events)) {
            return self::buildHealthResult(false, sprintf(
                /* translators: %s: comma-separated Stripe event names */
                __('The ArraySubs Stripe webhook endpoint is enabled but missing required events: %s. ArraySubs will retry adding them automatically.', 'arraysubs'),
                implode(', ', $missing_events)
            ), [
                'mode'                    => $mode,
                'url'                     => $url,
                'endpoint_id'             => $endpoint_id,
                'endpoint_status'         => $endpoint_status,
                'secret_present'          => true,
                'missing_events'          => $missing_events,
                'matching_endpoint_count' => count($matching),
                '_endpoint'               => $endpoint,
            ]);
        }

        return self::buildHealthResult(true, __('The ArraySubs Stripe webhook endpoint is enabled and listening for all required events.', 'arraysubs'), [
            'mode'                    => $mode,
            'url'                     => $url,
            'endpoint_id'             => $endpoint_id,
            'endpoint_status'         => $endpoint_status,
            'secret_present'          => true,
            'event_count'             => count(self::getEndpointEnabledEvents($endpoint)),
            'matching_endpoint_count' => count($matching),
            '_endpoint'               => $endpoint,
        ]);
    }

    /**
     * Find a webhook endpoint by ID.
     *
     * @param array<int, mixed> $endpoints   Endpoint list.
     * @param string            $endpoint_id Endpoint ID.
     * @return array<string, mixed>|null
     */
    private static function findEndpointById(array $endpoints, string $endpoint_id): ?array
    {
        foreach ($endpoints as $endpoint) {
            if (! is_array($endpoint)) {
                continue;
            }

            if ($endpoint_id === (string) ($endpoint['id'] ?? '')) {
                return $endpoint;
            }
        }

        return null;
    }

    /**
     * Check whether a Stripe endpoint is deleted.
     *
     * @param array<string, mixed> $endpoint Endpoint data.
     * @return bool
     */
    private static function isEndpointDeleted(array $endpoint): bool
    {
        return 'deleted' === (string) ($endpoint['status'] ?? '');
    }

    /**
     * Check whether a Stripe endpoint is enabled.
     *
     * @param array<string, mixed> $endpoint Endpoint data.
     * @return bool
     */
    private static function isEndpointEnabled(array $endpoint): bool
    {
        $status = (string) ($endpoint['status'] ?? '');

        return '' === $status || 'enabled' === $status;
    }

    /**
     * Get normalized enabled events from a Stripe endpoint.
     *
     * @param array<string, mixed> $endpoint Endpoint data.
     * @return array<int, string>
     */
    private static function getEndpointEnabledEvents(array $endpoint): array
    {
        $events = $endpoint['enabled_events'] ?? [];
        if (! is_array($events)) {
            return [];
        }

        return array_values(array_filter(array_map(static function ($event): string {
            return sanitize_text_field((string) $event);
        }, $events)));
    }

    /**
     * Get required events that are missing from a Stripe endpoint.
     *
     * @param array<string, mixed> $endpoint Endpoint data.
     * @return array<int, string>
     */
    private static function getMissingRequiredEvents(array $endpoint): array
    {
        $enabled_events = self::getEndpointEnabledEvents($endpoint);
        if (in_array('*', $enabled_events, true)) {
            return [];
        }

        return array_values(array_diff(self::getRequiredEvents(), $enabled_events));
    }

    /**
     * Store endpoint metadata and signing secret.
     *
     * @param array<string, mixed> $endpoint Endpoint data.
     * @param string               $mode     Stripe mode.
     * @param string               $secret   Signing secret.
     * @return void
     */
    private static function storeEndpointMetadata(array $endpoint, string $mode, string $secret): void
    {
        $options          = StripeSettingsTab::getOptions();
        $original_options = $options;

        $options[self::modeKey($mode, 'secondary_webhook_secret')]             = sanitize_text_field($secret);
        $options[self::modeKey($mode, 'secondary_webhook_endpoint_id')]         = sanitize_text_field((string) ($endpoint['id'] ?? ''));
        $options[self::modeKey($mode, 'secondary_webhook_url')]                 = esc_url_raw((string) ($endpoint['url'] ?? self::getEndpointUrl()));
        $options[self::modeKey($mode, 'secondary_webhook_schema_fingerprint')]  = self::getRequiredEventsFingerprint();
        unset($options[self::modeKey($mode, 'secondary_webhook_last_error')]);

        $options['secondary_webhook_secret']      = $options[self::modeKey($mode, 'secondary_webhook_secret')];
        $options['secondary_webhook_endpoint_id'] = $options[self::modeKey($mode, 'secondary_webhook_endpoint_id')];
        $options['secondary_webhook_url']         = $options[self::modeKey($mode, 'secondary_webhook_url')];
        $options['secondary_webhook_mode']        = $mode;

        if ($options !== $original_options) {
            $options[self::modeKey($mode, 'secondary_webhook_updated_at')] = current_time('mysql', true);
            update_option(StripeSettingsTab::OPTION_KEY, $options);
        }

        /**
         * Fires after Stripe confirms that the secondary webhook is healthy.
         *
         * @param string $mode Stripe mode.
         */
        do_action('arraysubs_stripe_secondary_webhook_healthy', $mode);
    }

    /**
     * Store last provisioning failure.
     *
     * @param string $message Error message.
     * @param string $mode    Stripe mode.
     * @return array<string, mixed>
     */
    private static function recordFailure(string $message, string $mode): array
    {
        $options = StripeSettingsTab::getOptions();
        $options[self::modeKey($mode, 'secondary_webhook_last_error')] = sanitize_text_field($message);
        update_option(StripeSettingsTab::OPTION_KEY, $options);

        return self::buildResult(false, $message, [
            'configured' => false,
            'healthy'    => false,
            'mode'       => $mode,
            'url'        => self::getEndpointUrl(),
        ]);
    }

    /**
     * Retrieve from Stripe via Woo Stripe API.
     *
     * @param string $endpoint Endpoint path.
     * @return array<string, mixed>|\WP_Error
     */
    private static function stripeRetrieve(string $endpoint)
    {
        try {
            $response = \WC_Stripe_API::retrieve($endpoint);
        } catch (\Throwable $throwable) {
            return new \WP_Error('stripe_exception', $throwable->getMessage());
        }

        return self::normalizeStripeResponse($response);
    }

    /**
     * Request Stripe via Woo Stripe API.
     *
     * @param array<string, mixed> $params   Request params.
     * @param string               $endpoint Endpoint path.
     * @param string               $method   HTTP method.
     * @return array<string, mixed>|\WP_Error
     */
    private static function stripeRequest(array $params, string $endpoint, string $method)
    {
        try {
            $response = \WC_Stripe_API::request($params, $endpoint, $method);
        } catch (\Throwable $throwable) {
            return new \WP_Error('stripe_exception', $throwable->getMessage());
        }

        return self::normalizeStripeResponse($response);
    }

    /**
     * Normalize Stripe API response.
     *
     * @param mixed $response Stripe response.
     * @return array<string, mixed>|\WP_Error
     */
    private static function normalizeStripeResponse($response)
    {
        if (is_wp_error($response)) {
            return $response;
        }

        $data = json_decode(wp_json_encode($response), true);
        $data = is_array($data) ? $data : [];

        if (! empty($data['error']) && is_array($data['error'])) {
            return new \WP_Error(
                'stripe_api_error',
                (string) ($data['error']['message'] ?? __('Stripe API error.', 'arraysubs')),
                $data['error']
            );
        }

        return $data;
    }

    /**
     * Build result payload.
     *
     * @param bool                 $success Success flag.
     * @param string               $message Message.
     * @param array<string, mixed> $extra   Extra result fields.
     * @return array<string, mixed>
     */
    private static function buildResult(bool $success, string $message, array $extra = []): array
    {
        return array_merge(
            [
                'success' => $success,
                'message' => $message,
            ],
            $extra
        );
    }

    /**
     * Build a normalized health-check payload.
     *
     * @param bool                 $healthy Healthy flag.
     * @param string               $message Status message.
     * @param array<string, mixed> $extra   Extra result fields.
     * @return array<string, mixed>
     */
    private static function buildHealthResult(bool $healthy, string $message, array $extra = []): array
    {
        return array_merge(
            [
                'success'                 => $healthy,
                'healthy'                 => $healthy,
                'configured'              => $healthy,
                'message'                 => $message,
                'mode'                    => self::getCurrentMode(),
                'url'                     => self::getEndpointUrl(),
                'endpoint_id'             => '',
                'endpoint_status'         => '',
                'secret_present'          => false,
                'missing_events'          => [],
                'event_count'             => 0,
                'matching_endpoint_count' => 0,
            ],
            $extra
        );
    }

    /**
     * Remove internal-only health inspection fields from a result payload.
     *
     * @param array<string, mixed> $health Health payload.
     * @return array<string, mixed>
     */
    private static function removeInternalHealthFields(array $health): array
    {
        unset($health['_endpoint']);

        return $health;
    }

    /**
     * Build a mode-prefixed option key.
     *
     * @param string $mode Stripe mode.
     * @param string $key  Base key.
     * @return string
     */
    public static function modeKey(string $mode, string $key): string
    {
        return ('live' === $mode ? 'live' : 'test') . '_' . $key;
    }
}
