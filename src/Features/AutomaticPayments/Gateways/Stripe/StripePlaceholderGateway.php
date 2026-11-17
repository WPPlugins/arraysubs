<?php

/**
 * Stripe Placeholder Gateway
 *
 * Admin-only setup placeholder shown when the official WooCommerce Stripe
 * Gateway plugin is not active.
 *
 * @package ArraySubs\Features\AutomaticPayments\Gateways\Stripe
 */

namespace ArraySubs\Features\AutomaticPayments\Gateways\Stripe;

defined('ABSPATH') || exit;

use ArraySubs\Features\AutomaticPayments\Services\StripeAvailability;
use ArraySubs\Features\AutomaticPayments\Services\GatewayDocumentation;

/**
 * Stripe placeholder gateway.
 */
class StripePlaceholderGateway extends \WC_Payment_Gateway
{
    /**
     * Gateway ID used only for the setup placeholder.
     *
     * @var string
     */
    const GATEWAY_ID = 'arraysubs_stripe_setup';

    /**
     * Constructor.
     */
    public function __construct()
    {
        $this->id                 = self::GATEWAY_ID;
        $this->method_title       = __('Stripe (ArraySubs)', 'arraysubs');
        $this->method_description = __('Stripe automatic payments for ArraySubs require the official WooCommerce Stripe Gateway plugin.', 'arraysubs');
        $this->title              = __('Stripe (ArraySubs)', 'arraysubs');
        $this->description        = __('Stripe setup is required before this payment method can be used for ArraySubs subscriptions.', 'arraysubs');
        $this->has_fields         = false;
        $this->enabled            = 'no';
        $this->icon               = '';
        $this->supports           = ['products'];

        $this->init_form_fields();
        $this->init_settings();
    }

    /**
     * Decide whether the placeholder should be registered.
     *
     * @return bool
     */
    public static function shouldRegister(): bool
    {
        return 'missing' === StripeAvailability::getStatus();
    }

    /**
     * Keep the placeholder out of checkout.
     *
     * @return bool
     */
    public function is_available(): bool
    {
        return false;
    }

    /**
     * Mark the gateway as requiring setup in WooCommerce admin.
     *
     * @return bool
     */
    public function needs_setup(): bool
    {
        return true;
    }

    /**
     * The official Stripe account is not connected while this placeholder is shown.
     *
     * @return bool
     */
    public function is_account_connected(): bool
    {
        return false;
    }

    /**
     * The placeholder is always waiting for onboarding/setup.
     *
     * @return bool
     */
    public function is_onboarding_started(): bool
    {
        return false;
    }

    /**
     * The placeholder is never considered fully onboarded.
     *
     * @return bool
     */
    public function is_onboarding_completed(): bool
    {
        return false;
    }

    /**
     * WooCommerce can route the setup action to this placeholder details page.
     *
     * @return bool
     */
    public function is_onboarding_supported($country_code = ''): bool
    {
        return true;
    }

    /**
     * Get the placeholder settings page URL.
     *
     * @return string
     */
    public function get_settings_url(): string
    {
        return add_query_arg(
            [
                'page'    => 'wc-settings',
                'tab'     => 'checkout',
                'section' => self::GATEWAY_ID,
            ],
            admin_url('admin.php')
        );
    }

    /**
     * Get the setup/onboarding URL used by WooCommerce's payments list.
     *
     * @param string $return_url Unused return URL.
     * @return string
     */
    public function get_connection_url($return_url = ''): string
    {
        return $this->get_settings_url();
    }

    /**
     * Get WooCommerce Payments provider links.
     *
     * @param string $country_code Store country code.
     * @return array<int, array{_type: string, url: string}>
     */
    public function get_provider_links($country_code = ''): array
    {
        return GatewayDocumentation::getProviderLinks(self::GATEWAY_ID);
    }

    /**
     * There are no editable settings until the official Stripe gateway is active.
     *
     * @return void
     */
    public function init_form_fields(): void
    {
        $this->form_fields = [];
    }

    /**
     * Render the setup instructions on the gateway settings screen.
     *
     * @return void
     */
    public function admin_options(): void
    {
        global $hide_save_button;

        $hide_save_button = true;

        $installed_version = StripeAvailability::getInstalledVersion();
        $dependency_text   = '' !== $installed_version
            ? sprintf(
                /* translators: %s: installed plugin version */
                __('The official WooCommerce Stripe Gateway plugin appears to be installed, but it is not active. Installed version: %s.', 'arraysubs'),
                $installed_version
            )
            : __('The official WooCommerce Stripe Gateway plugin is not installed or not active.', 'arraysubs');

        echo '<h2>' . esc_html($this->get_method_title()) . '</h2>';
        echo wp_kses_post(wpautop($this->get_method_description()));

        echo '<div class="notice notice-warning inline"><p>' . esc_html($dependency_text) . '</p></div>';

        echo '<table class="form-table" role="presentation">';
        echo '<tbody>';
        echo '<tr>';
        echo '<th scope="row">' . esc_html__('Setup required', 'arraysubs') . '</th>';
        echo '<td>';
        echo '<p>' . esc_html__('ArraySubs uses WooCommerce Stripe for customer checkout, saved payment methods, Stripe connection settings, and Stripe account authentication. ArraySubs then handles subscription renewals, retry logic, webhook reconciliation, and subscription lifecycle automation.', 'arraysubs') . '</p>';
        echo '<ol>';
        echo '<li>' . esc_html__('Install and activate the official WooCommerce Stripe Gateway plugin.', 'arraysubs') . '</li>';
        echo '<li>' . esc_html__('Open WooCommerce > Settings > Payments > Stripe and connect your Stripe account or enter your Stripe API keys.', 'arraysubs') . '</li>';
        echo '<li>' . esc_html__('Return to the ArraySubs Stripe configuration tab to confirm the secondary webhook status.', 'arraysubs') . '</li>';
        echo '</ol>';
        echo '<p>' . esc_html__('After the official Stripe gateway is active, this placeholder is removed automatically and the WooCommerce Stripe gateway appears in its place.', 'arraysubs') . '</p>';
        echo '<p>';
        echo '<a class="button button-primary" href="' . esc_url(self::getManualUrl()) . '" target="_blank" rel="noopener noreferrer">' . esc_html__('Read Stripe setup guide', 'arraysubs') . '</a> ';
        echo '<a class="button" href="' . esc_url(self::getOfficialPluginUrl()) . '" target="_blank" rel="noopener noreferrer">' . esc_html__('Open WooCommerce Stripe plugin', 'arraysubs') . '</a>';
        echo '</p>';
        echo '</td>';
        echo '</tr>';
        echo '</tbody>';
        echo '</table>';
    }

    /**
     * Prevent accidental checkout processing if the gateway is forced into use.
     *
     * @param int $order_id Order ID.
     * @return array{result: string, redirect: string}
     */
    public function process_payment($order_id): array
    {
        wc_add_notice(
            __('Stripe is not configured for ArraySubs. Install and activate the official WooCommerce Stripe Gateway plugin first.', 'arraysubs'),
            'error'
        );

        return [
            'result'   => 'failure',
            'redirect' => '',
        ];
    }

    /**
     * Get the ArraySubs Stripe setup guide URL.
     *
     * @return string
     */
    private static function getManualUrl(): string
    {
        $url = (string) apply_filters(
            'arraysubs_stripe_setup_manual_url',
            GatewayDocumentation::getUrl(self::GATEWAY_ID)
        );

        return (string) apply_filters('arraysubspro_stripe_setup_manual_url', $url);
    }

    /**
     * Get the official WooCommerce Stripe Gateway plugin URL.
     *
     * @return string
     */
    private static function getOfficialPluginUrl(): string
    {
        $url = (string) apply_filters(
            'arraysubs_stripe_gateway_plugin_url',
            'https://wordpress.org/plugins/woocommerce-gateway-stripe/'
        );

        return (string) apply_filters('arraysubspro_stripe_gateway_plugin_url', $url);
    }
}
