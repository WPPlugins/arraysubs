<?php

/**
 * Mollie Availability
 *
 * Soft-gates the ArraySubs Mollie bridge on the official "Mollie Payments for
 * WooCommerce" plugin without blocking any other Pro feature.
 *
 * @package ArraySubs\Features\AutomaticPayments\Services
 */

namespace ArraySubs\Features\AutomaticPayments\Services;

defined('ABSPATH') || exit;

/**
 * Mollie availability service.
 */
class MollieAvailability
{
    /**
     * Enable auto-loading.
     *
     * @var bool
     */
    public static $loadable = true;

    /**
     * Minimum host plugin version.
     *
     * @var string
     */
    const MIN_VERSION = '7.0.0';

    /**
     * Version this bridge was verified against.
     *
     * @var string
     */
    const TESTED_VERSION = '8.1.9';

    /**
     * WooCommerce gateway ID prefix used by every Mollie payment method.
     *
     * @var string
     */
    const GATEWAY_ID_PREFIX = 'mollie_wc_gateway_';

    /**
     * Constructor.
     */
    public function __construct()
    {
        add_action('admin_notices', [$this, 'renderAdminNotice']);
    }

    /**
     * Whether the Mollie bridge can run.
     *
     * @return bool
     */
    public static function isAvailable(): bool
    {
        return 'available' === self::getStatus();
    }

    /**
     * Get availability status.
     *
     * @return string available|missing|too_old|misconfigured
     */
    public static function getStatus(): string
    {
        if (! self::isHostPluginPresent()) {
            return 'missing';
        }

        $version = self::getInstalledVersion();
        if ('' !== $version && version_compare($version, self::MIN_VERSION, '<')) {
            return 'too_old';
        }

        // Without customer storage Mollie strips the customer ID from every
        // payment, so no mandate is ever created and no renewal can be charged.
        if (! self::customerStorageEnabled()) {
            return 'misconfigured';
        }

        return 'available';
    }

    /**
     * Whether the host plugin is installed and loaded.
     *
     * @return bool
     */
    public static function isHostPluginPresent(): bool
    {
        return defined('M4W_FILE')
            || class_exists('\Mollie\WooCommerce\Shared\Data')
            || class_exists('\Mollie\WooCommerce\Shared\SharedDataDictionary');
    }

    /**
     * Get the installed host plugin version.
     *
     * @return string
     */
    public static function getInstalledVersion(): string
    {
        static $version = null;

        if (null !== $version) {
            return $version;
        }

        $stored = (string) get_option('mollie-plugin-version', '');
        if ('' !== $stored) {
            return $version = $stored;
        }

        // The plugin-directory scan is comparatively expensive; memoized so a
        // request that checks availability repeatedly only pays it once.
        if (! function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        foreach (get_plugins() as $plugin_file => $plugin_data) {
            if (
                false !== strpos($plugin_file, 'mollie-payments-for-woocommerce')
                && ! empty($plugin_data['Version'])
            ) {
                return $version = (string) $plugin_data['Version'];
            }
        }

        return $version = '';
    }

    /**
     * Whether the store is running Mollie in test mode.
     *
     * @return bool
     */
    public static function isTestMode(): bool
    {
        return 'yes' === get_option('mollie-payments-for-woocommerce_test_mode_enabled', 'no');
    }

    /**
     * Get the global Mollie mode.
     *
     * @return string test|live
     */
    public static function getGlobalMode(): string
    {
        return self::isTestMode() ? 'test' : 'live';
    }

    /**
     * Get the API key for a mode.
     *
     * @param string $mode test|live.
     * @return string
     */
    public static function getApiKey(string $mode): string
    {
        $option = 'test' === $mode
            ? 'mollie-payments-for-woocommerce_test_api_key'
            : 'mollie-payments-for-woocommerce_live_api_key';

        return (string) get_option($option, '');
    }

    /**
     * Whether Mollie is configured to store customers.
     *
     * Mandates only exist against a Mollie customer, so this is a hard
     * prerequisite for automatic renewals.
     *
     * @return bool
     */
    public static function customerStorageEnabled(): bool
    {
        // The host plugin's own check is a strict === 'yes'; any other stored
        // value makes it strip the customer ID from every payment, so we must
        // agree with it exactly or misreport availability.
        return 'yes' === get_option('mollie-payments-for-woocommerce_customer_details', 'yes');
    }

    /**
     * Whether a Mollie gateway is enabled, tolerating both option layouts.
     *
     * The host plugin stores gateway settings UNPREFIXED
     * (`mollie_wc_gateway_creditcard_settings`), unlike WooCommerce core's
     * `woocommerce_{id}_settings` convention — reading only the prefixed key
     * reports every Mollie gateway as disabled.
     *
     * @param string $wc_gateway_id WooCommerce gateway ID.
     * @return bool
     */
    public static function gatewayEnabledByOption(string $wc_gateway_id): bool
    {
        foreach ([$wc_gateway_id . '_settings', 'woocommerce_' . $wc_gateway_id . '_settings'] as $option_key) {
            $settings = get_option($option_key, []);

            if (is_array($settings) && 'yes' === ($settings['enabled'] ?? 'no')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Enumerate live Mollie gateways that can hold a mandate.
     *
     * Asked of the gateway objects because several Mollie methods (iDEAL,
     * Bancontact, …) are only mandate-capable when SEPA Direct Debit is
     * enabled on the merchant's Mollie profile — a fact only the live object
     * knows.
     *
     * @return array<string> Enabled, subscription-capable gateway IDs.
     */
    public static function subscriptionCapableGatewayIds(): array
    {
        if (! function_exists('WC') || ! WC()->payment_gateways()) {
            return [];
        }

        $capable = [];

        foreach (WC()->payment_gateways()->payment_gateways() as $gateway_id => $gateway) {
            if (0 !== strpos((string) $gateway_id, self::GATEWAY_ID_PREFIX)) {
                continue;
            }

            if (! $gateway instanceof \WC_Payment_Gateway || 'yes' !== $gateway->enabled) {
                continue;
            }

            try {
                if (method_exists($gateway, 'supports') && $gateway->supports('subscriptions')) {
                    $capable[] = (string) $gateway_id;
                }
            } catch (\Throwable $throwable) {
                continue;
            }
        }

        return $capable;
    }

    /**
     * Resolve the WooCommerce gateway object for a Mollie payment method ID.
     *
     * @param string $wc_gateway_id WooCommerce gateway ID.
     * @return \WC_Payment_Gateway|null
     */
    public static function getHostGateway(string $wc_gateway_id)
    {
        if (! function_exists('WC') || ! WC()->payment_gateways()) {
            return null;
        }

        $gateways = WC()->payment_gateways()->payment_gateways();
        $gateway  = $gateways[$wc_gateway_id] ?? null;

        return $gateway instanceof \WC_Payment_Gateway ? $gateway : null;
    }

    /**
     * Whether any mandate-capable Mollie gateway is enabled.
     *
     * Prefers the live gateway objects (which know about SEPA-conditional
     * methods like iDEAL and Bancontact); falls back to the host plugin's
     * option layout when WooCommerce gateways are not loaded yet.
     *
     * @param array<string> $wc_gateway_ids Fallback gateway IDs to probe by option.
     * @return bool
     */
    public static function anyGatewayEnabled(array $wc_gateway_ids): bool
    {
        if (! empty(self::subscriptionCapableGatewayIds())) {
            return true;
        }

        // Option fallback: cover the always-capable and SEPA-first methods,
        // not just the caller's alias list — an iDEAL-only store is a
        // legitimate Mollie subscription store.
        $candidates = array_unique(array_merge($wc_gateway_ids, [
            self::GATEWAY_ID_PREFIX . 'creditcard',
            self::GATEWAY_ID_PREFIX . 'ideal',
            self::GATEWAY_ID_PREFIX . 'bancontact',
        ]));

        foreach ($candidates as $wc_gateway_id) {
            if (self::gatewayEnabledByOption((string) $wc_gateway_id)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Render a scoped admin notice when the bridge cannot run.
     *
     * @return void
     */
    public function renderAdminNotice(): void
    {
        $status = self::getStatus();
        if ('available' === $status || 'missing' === $status) {
            // "missing" simply means the merchant does not use Mollie.
            return;
        }

        if (! current_user_can('manage_woocommerce')) {
            return;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only admin screen detection.
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        if (! in_array($page, ['wc-settings', 'arraysubs'], true)) {
            return;
        }

        $message = 'misconfigured' === $status
            ? __('ArraySubs Mollie automatic payments require the "Store customer details at Mollie" option to be enabled in the Mollie plugin settings. Without it Mollie never creates the mandate a renewal needs.', 'arraysubs')
            : sprintf(
                /* translators: 1: installed version, 2: minimum version */
                __('ArraySubs Mollie automatic payments require Mollie Payments for WooCommerce %2$s or newer. Installed version: %1$s. Other payment gateways and features remain available.', 'arraysubs'),
                self::getInstalledVersion(),
                self::MIN_VERSION
            );

        printf(
            '<div class="notice notice-warning is-dismissible"><p>%s</p></div>',
            esc_html($message)
        );
    }
}
