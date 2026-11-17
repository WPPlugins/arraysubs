<?php

/**
 * Stripe Settings Section
 *
 * Adds a Stripe-adjacent WooCommerce settings section for ArraySubs-only Stripe
 * settings such as the secondary webhook signing secret.
 *
 * @package ArraySubs\Features\AutomaticPayments\Services
 */

namespace ArraySubs\Features\AutomaticPayments\Services;

defined('ABSPATH') || exit;

use ArraySubs\Supports\Config;

/**
 * Stripe settings section.
 */
class StripeSettingsTab
{
    /**
     * Enable auto-loading.
     *
     * @var bool
     */
    public static $loadable = true;

    /**
     * Option key.
     *
     * @var string
     */
    const OPTION_KEY = 'arraysubs_stripe_extras';

    /**
     * Constructor.
     */
    public function __construct()
    {
        add_filter('woocommerce_get_settings_checkout', [$this, 'getSettings'], 10, 2);
        add_action('woocommerce_admin_field_arraysubs_stripe_tabs', [$this, 'outputTabsField']);
        add_action('admin_enqueue_scripts', [$this, 'enqueueStripeSettingsScript']);
        add_action('admin_init', [$this, 'maybeHandleWebhookRefresh']);
        add_action('woocommerce_update_options_checkout_arraysubs_stripe', [$this, 'saveSettings']);
    }

    /**
     * Enqueue the dedicated script on the WooCommerce Stripe settings panel.
     *
     * @param string $hook Current admin page hook.
     * @return void
     */
    public function enqueueStripeSettingsScript(string $hook): void
    {
        if ('woocommerce_page_wc-settings' !== $hook) {
            return;
        }

        if ('wc-settings' !== $this->getQueryString('page') || 'checkout' !== $this->getQueryString('tab')) {
            return;
        }

        // Load across the entire Checkout settings tab, not just the Stripe
        // section. WooCommerce navigates between the payments list and the
        // Stripe panel client-side (no full reload), so admin_enqueue_scripts
        // does not fire again on that navigation. The script must already be
        // present beforehand to inject the "ArraySubs Config" tab into
        // WooCommerce Stripe's React tab bar. The JS decides at runtime, from
        // the live URL, whether the current view is the Stripe panel.

        $asset_file = Config::get('plugin.public_path') . 'build/admin/stripe-settings.asset.php';
        $asset      = file_exists($asset_file)
            ? require $asset_file
            : ['dependencies' => [], 'version' => ARRAYSUBS_VERSION];

        wp_enqueue_script(
            'arraysubspro-stripe-settings',
            Config::get('plugin.public_url') . 'build/admin/stripe-settings.js',
            $asset['dependencies'],
            $asset['version'],
            true
        );

        $style_file = Config::get('plugin.public_path') . 'build/admin/stripe-settings.css';
        if (file_exists($style_file)) {
            wp_enqueue_style(
                'arraysubspro-stripe-settings',
                Config::get('plugin.public_url') . 'build/admin/stripe-settings.css',
                [],
                $asset['version']
            );
        }

        $payments_url = add_query_arg(
            [
                'page' => 'wc-settings',
                'tab'  => 'checkout',
            ],
            admin_url('admin.php')
        );

        $config = wp_json_encode(
            [
                'arraysubsConfigLabel' => __('ArraySubs Config', 'arraysubs'),
                'arraysubsConfigUrl'   => esc_url_raw($this->getSettingsUrl()),
                'returnUrl'            => esc_url_raw($payments_url),
                'returnLabel'          => __('Return to payments', 'arraysubs'),
                'title'                => __('Stripe', 'arraysubs'),
            ],
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        );

        wp_add_inline_script(
            'arraysubspro-stripe-settings',
            'window.arraySubsStripeSettings = ' . $config . ';' .
                'window.arraySubsProStripeSettings = window.arraySubsStripeSettings;',
            'before'
        );
    }

    /**
     * Get settings for the ArraySubs Stripe section.
     *
     * @param array  $settings        Existing settings.
     * @param string $current_section Current section.
     * @return array
     */
    public function getSettings(array $settings, string $current_section): array
    {
        if ('arraysubs_stripe' !== $current_section) {
            return $settings;
        }

        $mode   = StripeWebhookProvisioner::getCurrentMode();
        $status = StripeWebhookProvisioner::getStoredStatus();

        return [
            [
                'type'      => 'arraysubs_stripe_tabs',
                'id'        => 'arraysubs_stripe_tabs',
                'is_option' => false,
            ],
            [
                'title' => ' ',
                'type'  => 'title',
                'id'    => 'arraysubs_stripe_configs_title',
                'desc'  => $this->getHelpHtml(),
            ],
            [
                'title'    => __('Secondary webhook signing secret', 'arraysubs'),
                'id'       => self::OPTION_KEY . '[secondary_webhook_secret]',
                'type'     => 'password',
                'default'  => '',
                'value'    => self::getSecondaryWebhookSecret($mode),
                'desc_tip' => __('Auto-managed from the active WooCommerce Stripe connection. Paste a whsec_ value only when manually repairing the endpoint.', 'arraysubs'),
            ],
            [
                'title'             => __('Secondary webhook endpoint ID', 'arraysubs'),
                'id'                => self::OPTION_KEY . '[secondary_webhook_endpoint_id]',
                'type'              => 'text',
                'default'           => '',
                'value'             => $status['endpoint_id'] ?? '',
                'desc_tip'          => __('Created automatically in the Stripe account connected through WooCommerce Stripe.', 'arraysubs'),
                'custom_attributes' => [
                    'readonly' => 'readonly',
                ],
            ],
            [
                'type' => 'sectionend',
                'id'   => 'arraysubs_stripe_configs_end',
            ],
        ];
    }

    /**
     * Output the Stripe settings tab links.
     *
     * WooCommerce core settings fields do not include a tab header type, so this
     * uses the settings API's custom field hook for page-level navigation.
     *
     * @return void
     */
    public function outputTabsField(): void
    {
        $tabs = [
            [
                'label'  => __('Payment Methods', 'arraysubs'),
                'url'    => $this->getStripeSettingsUrl('methods'),
                'active' => false,
            ],
            [
                'label'  => __('Settings', 'arraysubs'),
                'url'    => $this->getStripeSettingsUrl('settings'),
                'active' => false,
            ],
            [
                'label'  => __('ArraySubs Config', 'arraysubs'),
                'url'    => $this->getSettingsUrl(),
                'active' => true,
            ],
        ];

        echo '<nav class="arraysubspro-stripe-settings-tabs" aria-label="' . esc_attr__('Stripe settings sections', 'arraysubs') . '">';

        foreach ($tabs as $tab) {
            $class = 'arraysubspro-stripe-settings-tabs__item';
            if ($tab['active']) {
                $class .= ' is-active';
                echo '<span class="' . esc_attr($class) . '" aria-current="page">' . esc_html($tab['label']) . '</span>';
                continue;
            }

            echo '<a class="' . esc_attr($class) . '" href="' . esc_url($tab['url']) . '">' . esc_html($tab['label']) . '</a>';
        }

        echo '</nav>';
    }

    /**
     * Save settings.
     *
     * @return void
     */
    public function saveSettings(): void
    {
        if (! current_user_can('manage_woocommerce')) {
            return;
        }

        check_admin_referer('woocommerce-settings');

        $raw = isset($_POST[self::OPTION_KEY]) && is_array($_POST[self::OPTION_KEY])
            ? wc_clean(wp_unslash($_POST[self::OPTION_KEY]))
            : [];

        $settings = self::getOptions();
        $mode     = StripeWebhookProvisioner::getCurrentMode();
        $secret   = sanitize_text_field((string) ($raw['secondary_webhook_secret'] ?? ''));

        if ('' !== $secret) {
            $settings[self::modeKey($mode, 'secondary_webhook_secret')] = $secret;
            $settings['secondary_webhook_secret']                       = $secret;
            $settings['secondary_webhook_mode']                         = $mode;
        }

        update_option(self::OPTION_KEY, $settings);
    }

    /**
     * Handle the manual webhook refresh action from the settings page.
     *
     * @return void
     */
    public function maybeHandleWebhookRefresh(): void
    {
        if (! is_admin() || ! current_user_can('manage_woocommerce')) {
            return;
        }

        if ('1' !== $this->getQueryString('arraysubs_stripe_webhook_refresh')) {
            return;
        }

        $page    = $this->getQueryString('page');
        $tab     = $this->getQueryString('tab');
        $section = $this->getQueryString('section');

        if ('wc-settings' !== $page || 'checkout' !== $tab || 'arraysubs_stripe' !== $section) {
            return;
        }

        check_admin_referer('arraysubs_stripe_webhook_refresh');

        StripeWebhookProvisioner::ensureEndpoint(['force_check' => true]);

        wp_safe_redirect($this->getSettingsUrl());
        exit;
    }

    /**
     * Get stored settings.
     *
     * @return array
     */
    public static function getOptions(): array
    {
        $option = get_option(self::OPTION_KEY, []);
        return is_array($option) ? $option : [];
    }

    /**
     * Get secondary webhook secret.
     *
     * @return string
     */
    public static function getSecondaryWebhookSecret(?string $mode = null): string
    {
        $options = self::getOptions();
        $mode    = $mode ?: StripeWebhookProvisioner::getCurrentMode();
        $secret  = (string) ($options[self::modeKey($mode, 'secondary_webhook_secret')] ?? '');

        if ('' !== $secret) {
            return $secret;
        }

        $legacy_mode = (string) ($options['secondary_webhook_mode'] ?? '');
        if ('' !== $legacy_mode && $legacy_mode !== $mode) {
            return '';
        }

        return (string) ($options['secondary_webhook_secret'] ?? '');
    }

    /**
     * Get secondary webhook endpoint ID.
     *
     * @param string|null $mode Stripe mode.
     * @return string
     */
    public static function getSecondaryWebhookEndpointId(?string $mode = null): string
    {
        $options = self::getOptions();
        $mode    = $mode ?: StripeWebhookProvisioner::getCurrentMode();
        $id      = (string) ($options[self::modeKey($mode, 'secondary_webhook_endpoint_id')] ?? '');

        if ('' !== $id) {
            return $id;
        }

        $legacy_mode = (string) ($options['secondary_webhook_mode'] ?? '');
        if ('' !== $legacy_mode && $legacy_mode !== $mode) {
            return '';
        }

        return (string) ($options['secondary_webhook_endpoint_id'] ?? '');
    }

    /**
     * Build a mode-prefixed option key.
     *
     * @param string $mode Stripe mode.
     * @param string $key  Base key.
     * @return string
     */
    private static function modeKey(string $mode, string $key): string
    {
        return StripeWebhookProvisioner::modeKey($mode, $key);
    }

    /**
     * Build help text.
     *
     * @return string
     */
    private function getHelpHtml(): string
    {
        $webhook_url = StripeWebhookProvisioner::getEndpointUrl();
        $health      = StripeWebhookProvisioner::checkEndpointHealth();
        $last_event  = $this->getLastEventLabel();
        $status      = StripeWebhookProvisioner::getStoredStatus();
        $mode_label  = 'test' === ($status['mode'] ?? 'test') ? __('Test mode', 'arraysubs') : __('Live mode', 'arraysubs');
        $last_error  = (string) ($status['last_error'] ?? '');

        return wp_kses_post(
            '<p>' . esc_html__('Used by ArraySubs to receive Stripe events that the official Stripe plugin does not internally process for ArraySubs subscriptions.', 'arraysubs') . '</p>' .
                '<p>' . esc_html__('ArraySubs now creates and repairs this endpoint automatically using the active WooCommerce Stripe connection. Test mode and live mode keep separate endpoint secrets.', 'arraysubs') . '</p>' .
                '<ol>' .
                '<li>' . esc_html__('Configure WooCommerce Stripe first, then save the Stripe settings or visit this page while logged in as a store manager.', 'arraysubs') . '</li>' .
                '<li>' . sprintf(
                    /* translators: %s: webhook URL */
                    esc_html__('Endpoint URL: %s', 'arraysubs'),
                    '<code>' . esc_url($webhook_url) . '</code>'
                ) . '</li>' .
                '<li>' . esc_html__('Manual setup is only needed if Stripe API permissions are unavailable. In that case, create the endpoint in Stripe and paste the whsec_ signing secret below.', 'arraysubs') . '</li>' .
                '</ol>' .
                $this->getWebhookStatusHtml($health) .
                '<p><strong>' . esc_html__('Active mode:', 'arraysubs') . '</strong> ' . esc_html($mode_label) . '</p>' .
                '<p><strong>' . esc_html__('Last received event:', 'arraysubs') . '</strong> ' . esc_html($last_event) . '</p>'
                . ('' !== $last_error ? '<p><strong>' . esc_html__('Last automatic setup error:', 'arraysubs') . '</strong> ' . esc_html($last_error) . '</p>' : '')
        );
    }

    /**
     * Build the live webhook status line.
     *
     * @param array<string, mixed> $health Webhook health data.
     * @return string
     */
    private function getWebhookStatusHtml(array $health): string
    {
        $is_healthy            = ! empty($health['healthy']);
        $is_enabled_incomplete = ! $is_healthy
            && 'enabled' === (string) ($health['endpoint_status'] ?? '')
            && ! empty($health['missing_events']);
        $badge_class           = $is_healthy ? 'yes' : 'no';
        $badge_text            = $is_healthy
            ? __('Enabled', 'arraysubs')
            : ($is_enabled_incomplete ? __('Enabled but missing events', 'arraysubs') : __('Disabled', 'arraysubs'));
        $message               = (string) ($health['message'] ?? '');

        if ('' === $message) {
            $message = $is_healthy
                ? __('The ArraySubs Stripe webhook endpoint is enabled.', 'arraysubs')
                : __('The ArraySubs Stripe webhook endpoint needs attention.', 'arraysubs');
        }

        return sprintf(
            '<p><strong>%1$s</strong> <mark class="%2$s">%3$s</mark></p><p>%4$s <a href="%5$s">%6$s</a></p>',
            esc_html__('Webhook', 'arraysubs'),
            esc_attr($badge_class),
            esc_html($badge_text),
            esc_html($message),
            esc_url($this->getRefreshUrl()),
            esc_html__('Refresh', 'arraysubs')
        );
    }

    /**
     * Get the ArraySubs Stripe settings URL.
     *
     * @return string
     */
    private function getSettingsUrl(): string
    {
        return add_query_arg(
            [
                'page'    => 'wc-settings',
                'tab'     => 'checkout',
                'section' => 'arraysubs_stripe',
            ],
            admin_url('admin.php')
        );
    }

    /**
     * Get an official WooCommerce Stripe settings panel URL.
     *
     * @param string $panel Stripe panel key.
     * @return string
     */
    private function getStripeSettingsUrl(string $panel): string
    {
        return add_query_arg(
            [
                'page'    => 'wc-settings',
                'tab'     => 'checkout',
                'section' => 'stripe',
                'panel'   => $panel,
            ],
            admin_url('admin.php')
        );
    }

    /**
     * Get the nonce-protected webhook refresh URL.
     *
     * @return string
     */
    private function getRefreshUrl(): string
    {
        return wp_nonce_url(
            add_query_arg(
                'arraysubs_stripe_webhook_refresh',
                '1',
                $this->getSettingsUrl()
            ),
            'arraysubs_stripe_webhook_refresh'
        );
    }

    /**
     * Get a sanitized scalar query string value.
     *
     * @param string $key Query arg key.
     * @return string
     */
    private function getQueryString(string $key): string
    {
        if (! isset($_GET[$key]) || ! is_scalar($_GET[$key])) {
            return '';
        }

        return sanitize_key(wp_unslash((string) $_GET[$key]));
    }

    /**
     * Get last secondary webhook event label.
     *
     * @return string
     */
    private function getLastEventLabel(): string
    {
        global $wpdb;

        $table = $wpdb->prefix . 'arraysubs_webhook_events';

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $table_exists = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table));
        if (! $table_exists) {
            return __('No events received yet.', 'arraysubs');
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
        $event = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT event_type, processed_at FROM {$table} WHERE gateway_slug = %s ORDER BY processed_at DESC LIMIT 1", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                'arraysubs_stripe'
            ),
            ARRAY_A
        );

        if (empty($event)) {
            return __('No events received yet.', 'arraysubs');
        }

        return sprintf(
            /* translators: 1: timestamp, 2: event type */
            __('%1$s (event: %2$s)', 'arraysubs'),
            $event['processed_at'],
            $event['event_type']
        );
    }
}
