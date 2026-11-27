<?php

namespace ArraySubs;

defined('ABSPATH') || exit;


use ArraySubs\Features;
use ArraySubs\Supports\AutomaticPaymentsCompatibility;
use ArraySubs\Supports\Config;
use ArraySubs\Supports\CustomEndpoints;

class Boot
{
    public function __construct()
    {
        Config::add('plugin.src_path', __DIR__);
        new Supports\Translations();
        // Saved-text provider (TranslatePress or Polylang): request hooks, REST bridge, conflict notice.
        Supports\Translation\Providers::boot();

        add_action('admin_enqueue_scripts', [$this, 'enqueueAdminAssets'], 9);
        add_action('init', [$this, 'registerCronSchedules']);
        add_action('parse_request', [$this, 'routePrettyRestFallback'], 0);
        add_filter('action_scheduler_allow_async_request_runner', [$this, 'allowActionSchedulerAsyncRequestRunner']);

        // Queue-runner tuning must apply regardless of licensing or the
        // arraysubs_boot_classes filter — instantiate directly, always.
        new Supports\ActionSchedulerTuning();

        $liveBootClasses = [];
        $filteredBootClasses = apply_filters('arraysubs_boot_classes', [

            // Members Access (Content Gating / Membership)
            Features\MembersAccess\Provider::class,

            // Member Styling (per-member body classes + custom CSS)
            Features\MemberStyling\Provider::class,

            // Skip Renewal / Vacation Mode (skip cycles, pause subscriptions)
            Features\SkipRenewal\Provider::class,

            // Product Lifecycle (handle product deletion affecting subscriptions)
            Features\ProductLifecycle\Provider::class,

            // Third-party integrations (LearnPress, Affiliates Manager, CartFlows)
            Features\Integrations\Provider::class,
        ]);

        $coreAutomaticPaymentsProvider = Features\AutomaticPayments\Provider::class;
        $legacyAutomaticPaymentsProvider = 'ArraySubsPro\\Features\\AutomaticPayments\\Provider';
        $automaticPaymentsBootClasses = [];
        $legacyAutomaticPaymentsSeen = false;
        $legacyAutomaticPaymentsCapable = !defined('ArraySubsPro::AUTOMATIC_PAYMENTS_FALLBACK_ONLY')
            && class_exists($legacyAutomaticPaymentsProvider)
            && !defined($legacyAutomaticPaymentsProvider . '::CORE_PAYMENT_PROVIDER_DORMANT');

        // Normalize the transition boundary before booting anything. An older
        // Pro release may add its provider to this list, while integrations
        // can accidentally add either provider more than once. Preserve the
        // first legacy provider in its original position and remove every
        // duplicate/core competitor so a request can never own two payment
        // hook graphs.
        $filteredBootClasses = array_values(array_filter(
            $filteredBootClasses,
            static function ($bootClass) use (
                $coreAutomaticPaymentsProvider,
                $legacyAutomaticPaymentsProvider,
                $legacyAutomaticPaymentsCapable,
                &$legacyAutomaticPaymentsSeen
            ): bool {
                if ($bootClass === $legacyAutomaticPaymentsProvider) {
                    if (!$legacyAutomaticPaymentsCapable || $legacyAutomaticPaymentsSeen) {
                        return false;
                    }

                    $legacyAutomaticPaymentsSeen = true;
                    return true;
                }

                return $bootClass !== $coreAutomaticPaymentsProvider;
            }
        ));

        // During the transition release, an older ArraySubsPro may still add
        // its payment provider to the shared boot list. Let that legacy
        // provider remain the sole owner for this request; once Pro is
        // upgraded (or inactive), core takes ownership automatically. This
        // avoids duplicate gateway, webhook, and renewal callbacks while
        // allowing the two plugins to be updated in either order.
        if (!$legacyAutomaticPaymentsSeen) {
            $automaticPaymentsBootClasses[] = $coreAutomaticPaymentsProvider;
            AutomaticPaymentsCompatibility::register();
        }

        $filteredBootClasses = array_merge([
            // Supports
            CustomEndpoints::class,
            Features\MainAdmin\Provider::class,
            Features\CustomerPortal\Provider::class,
            Features\ProductEdit\Provider::class,

            // Core Subscription Features
            Features\Subscriptions\Provider::class,
            Features\SubscriptionProducts\Provider::class,
            Features\SubscriptionBox\Provider::class,
            Features\SubscriptionCheckout\Provider::class,
            Features\RecurringBilling\Provider::class,
            ...$automaticPaymentsBootClasses,

            // Recovery of billing contexts written by earlier versions.
            // Must boot after the gateways it probes through.
            Features\BillingContextRecovery\Provider::class,
            Features\SubscriptionAdmin\Provider::class,
            Features\MemberInsight\Provider::class,
            Features\SubscriptionNotes\Provider::class,
            Features\Emails\Provider::class,

            // Plan Switching & Refunds
            Features\PlanSwitching\Provider::class,
            Features\Refunds\Provider::class,

            // Coupon Tracking (recurring discounts on renewals)
            Features\CouponTracking\Provider::class,

            // Member Shortcodes (login, logout, user, visibility)
            Features\MemberShortcodes\Provider::class,

            // Elementor Integration (container restriction controls)
            Features\ElementorIntegration\Provider::class,

            // Gutenberg Integration (content restricted container block)
            Features\GutenbergIntegration\Provider::class,

            // Login as User (admin impersonation)
            Features\LoginAsUser\Provider::class,

            // Optional WordPress admin and login access tools.
            Features\Toolkit\Provider::class,

            // Easy Setup (import/export settings)
            Features\EasySetup\Provider::class,

            // Modules screen (module registry and switches)
            Features\Modules\Provider::class,

            // Shared quick product wizard and creation endpoint.
            Features\QuickProductCreation\Provider::class,

        ], $filteredBootClasses);

        if (!is_array($filteredBootClasses) || empty($filteredBootClasses)) {
            return;
        }

        $dormantBootClasses = [];

        foreach ($filteredBootClasses as $bootClass) {
            if (!is_string($bootClass) || !class_exists($bootClass)) {
                continue;
            }

            // A provider that declares `public const MODULE = '<module_id>'`
            // still boots while its module is switched off, but AbstractLoader
            // then loads only the classes that opt in with
            // `$runsWhenModuleDisabled`. It is reported as dormant rather than
            // live, so arraysubs_has_module() and the admin app treat it as off.
            $module = defined($bootClass . '::MODULE') ? (string) constant($bootClass . '::MODULE') : '';

            if ('' !== $module && !arraysubs_is_module_enabled($module)) {
                $dormantBootClasses[] = $bootClass;
            } else {
                $liveBootClasses[] = $bootClass;
            }

            new $bootClass();
        }

        // add live boot classes to config for reference (if needed by other parts of the plugin)
        Config::add('live_boot_classes', $liveBootClasses);
        Config::add('dormant_boot_classes', $dormantBootClasses);
    }

    /**
     * Prevent admin/web traffic from draining due scheduled actions when WP-Cron is disabled.
     *
     * @param bool $allow Current Action Scheduler async-runner decision.
     * @return bool
     */
    public function allowActionSchedulerAsyncRequestRunner(bool $allow): bool
    {
        if (defined('DISABLE_WP_CRON') && DISABLE_WP_CRON) {
            return false;
        }

        return $allow;
    }

    /**
     * Route ArraySubs pretty REST URLs when WordPress has no rewrite rules.
     *
     * @param \WP $wp WordPress request object.
     * @return void
     */
    public function routePrettyRestFallback(\WP $wp): void
    {
        if (!empty($wp->query_vars['rest_route'])) {
            return;
        }

        $request_uri = (string) ($_SERVER['REQUEST_URI'] ?? '');
        $path = wp_parse_url($request_uri, PHP_URL_PATH);

        if (!is_string($path) || $path === '') {
            return;
        }

        $rest_prefix = '/' . trim(rest_get_url_prefix(), '/');
        $marker = $rest_prefix . '/arraysubs/v1/';
        $marker_position = strpos($path, $marker);

        if ($marker_position === false) {
            return;
        }

        $route = '/' . ltrim(substr($path, $marker_position + strlen($rest_prefix)), '/');
        $route = untrailingslashit(rawurldecode($route));

        if (strpos($route, '/arraysubs/v1/') !== 0) {
            return;
        }

        $wp->query_vars['rest_route'] = $route;
        $_GET['rest_route'] = $route;
    }

    public function enqueueAdminAssets()
    {
        // Only load on app page
        if (
            !is_admin()
        ) {
            return;
        }

        // Load dependencies from webpack asset file
        $asset_file = Config::get('plugin.public_path') . 'build/boot.asset.php';
        $asset = file_exists($asset_file) ? require $asset_file : ['dependencies' => ['react', 'react-dom', 'react-jsx-runtime'], 'version' => ARRAYSUBS_VERSION];

        wp_enqueue_style(
            'arraysubs-boot',
            Config::get('plugin.public_url') . 'build/boot.css',
            [],
            $asset['version']
        );

        wp_enqueue_script(
            'arraysubs-boot',
            Config::get('plugin.public_url') . 'build/boot.js',
            $asset['dependencies'],
            $asset['version'],
            true
        );

        // Set the public path for webpack chunk loading BEFORE the script executes
        $arraysubs_json_flags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;

        wp_add_inline_script(
            'arraysubs-boot',
            'window.arraySubs.publicPath = ' . wp_json_encode(Config::get('plugin.public_url') . 'build/', $arraysubs_json_flags) . '; ' .
                'window.arraySubs.env = ' . wp_json_encode($this->reactEnvVars(), $arraysubs_json_flags) . ';' .
                'window.arraySubs.settings = ' . wp_json_encode($this->reactSettingsVars(), $arraysubs_json_flags) . ';' .
                'window.arraySubs.liveBootClasses = ' . wp_json_encode(Config::get('live_boot_classes'), $arraysubs_json_flags) . ';',
            'after'
        );
    }

    /**
     * Adds JavaScript variables to the admin head.
     *
     * @return array
     */
    public function reactEnvVars(): array
    {
        $countries = [];
        $shipping_countries = [];
        $states = [];

        if (function_exists('WC') && WC() && !empty(WC()->countries)) {
            $countries = WC()->countries->get_allowed_countries();
            $shipping_countries = WC()->countries->get_shipping_countries();
            $states = WC()->countries->get_states();
        }

        return [
            'version' => ARRAYSUBS_VERSION,
            'appTitle' => esc_html__('ArraySubs', 'arraysubs'),
            'websiteUrl' => esc_url_raw(Config::get('plugin.website_url')),
            'documentationUrl' => Supports\Documentation::url(),
            'defaultLocale' => get_locale() ?: 'en_US',
            // get wp timezone and format
            'timezone' => wp_timezone_string() ?: 'UTC',
            'gmtOffset' => (float) get_option('gmt_offset', 0),
            'dateFormat' => get_option('date_format') ?: 'Y-m-d',
            'timeFormat' => get_option('time_format') ?: 'H:i:s',
            'mainadminRootDomId' => 'arraysubs-mainadmin-root',
            'publicUrl' => esc_url_raw(Config::get('plugin.public_url')),
            'nonce' => wp_create_nonce('wp_rest'),
            'apiBaseUrl' => esc_url_raw(rest_url()),
            'wpAdminUrl' => esc_url_raw(Config::get('wp.wp_admin_url')),
            // WordPress's max upload size (whole MB): the hard cap for any upload limit set in the admin.
            // 0 means WordPress reports no limit, matching the Profile Fields REST value.
            'maxUploadSizeMb' => wp_max_upload_size() > 0 ? max(1, (int) floor(wp_max_upload_size() / MB_IN_BYTES)) : 0,
            'countries' => $countries,
            'shippingCountries' => $shipping_countries,
            'states' => $states,
            // Store currency for admin amount fields; position is WooCommerce's
            // left, right, left_space, or right_space.
            'currencySymbol' => function_exists('get_woocommerce_currency_symbol')
                ? html_entity_decode(get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8')
                : '',
            'currencyPosition' => (string) get_option('woocommerce_currency_pos', 'left'),
            // Active saved-text provider and its target languages for the per-field translate control.
            'translations' => $this->translationLanguages(),
        ];
    }

    /** provider, languages, sourceLanguage, conflict; languages are empty for users who may not translate. */
    private function translationLanguages(): array
    {
        return Supports\Translation\Providers::env();
    }

    private function reactSettingsVars(): array
    {
        $settings = arraysubs_get_settings();

        return [
            'toolkit' => [
                'multi_login_prevention' => !empty($settings['toolkit']['multi_login_prevention']),
            ],
            // Which third-party plugins are actually installed, so the
            // Integrations screen can say what is live rather than guess.
            'integrationsDetected' => Features\Integrations\Support\Registry::detected(),
        ];
    }

    /**
     * Register cron schedules for attachment cleanup.
     *
     * @return void
     */
    public function registerCronSchedules(): void {}
}
