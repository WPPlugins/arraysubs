<?php

/**
 * Easy Setup REST Controller
 *
 * Handles export and import of plugin settings with granular section control.
 *
 * @package ArraySubs\Features\EasySetup\REST
 * @since 1.8.0
 */

namespace ArraySubs\Features\EasySetup\REST;

defined('ABSPATH') || exit;

use ArraySubs\Features\EasySetup\Support\ModuleStatesTransfer;
use ArraySubs\Features\EasySetup\Services\PluginNotificationSettings;
use ArraySubs\Supports\BaseRestController;
use ArraySubs\Supports\Config;
use WP_REST_Request;
use WP_REST_Response;
use WP_Error;

/**
 * Setup REST Controller for export/import settings.
 */
class SetupController extends BaseRestController
{
    /**
     * Module version for export format compatibility.
     *
     * @var string
     */
    const MODULE_VERSION = '2.0.0';

    /**
     * Stable identifier for ArraySubs settings exports.
     *
     * @var string
     */
    const EXPORT_FORMAT = 'arraysubs-settings';

    const WIZARD_BUSINESS_OPTION = 'arraysubs_setup_wizard_business';
    const WIZARD_BUSINESS_KEYS = [
        'business_type', 'billing_cycle', 'billing_interval', 'billing_period',
        'plan_structure', 'offer_trials', 'trial_require_payment', 'one_trial_per_customer',
    ];

    /** Maximum encoded import payload size (5 MiB). */
    const MAX_IMPORT_BYTES = 5242880;

    /** Maximum nested array depth accepted from an import. */
    const MAX_IMPORT_DEPTH = 24;

    /** Maximum number of nested array entries accepted from an import. */
    const MAX_IMPORT_ITEMS = 25000;

    /**
     * Virtual section IDs allowed for import.
     *
     * @var array<string>
     */
    const ALLOWED_SECTIONS = [
        'subscription_settings',
        'cancellation_flow',
        'store_credit',
        'feature_manager',
        'myaccount_builder',
        'checkout_builder',
        'members_access',
        'toolkit',
        'integrations',
        'audits',
        'cart_info_editor',
        'emails',
        'profile_fields',
        // Module switches; see ModuleStatesTransfer.
        'modules',
    ];

    /**
     * Maps virtual sections to sub-keys within arraysubs_settings.
     *
     * @var array<string, array<string>>
     */
    const SETTINGS_KEY_MAP = [
        'subscription_settings' => [
            'defaults',
            'button_text',
            'multiple_subscriptions',
            'renewals',
            'payment_retry',
            'checkout',
            'trials',
            'customer_actions',
            'skip_renewal',
            'pause_subscription',
            'plan_switching',
            'proration',
            'refunds',
        ],
        'cancellation_flow' => ['cancellation'],
        'store_credit'    => ['store_credit'],
        'feature_manager' => ['feature_manager'],
        'checkout_builder' => ['checkout_builder'],
        'members_access'  => ['members_access', 'member_styling'],
        'integrations'    => ['integrations'],
        'audits'          => ['audits', 'audit_logging'],
        'cart_info_editor' => ['cart_info_editor'],
        'emails'          => ['emails'],
    ];

    /**
     * Maps virtual sections to individual paths within arraysubs_settings.
     *
     * Paths are deliberately disjoint so an unchecked section is never
     * changed as a side effect of importing another section.
     *
     * @var array<string, array<string>>
     */
    const SETTINGS_PATH_MAP = [
        'profile_fields' => [
            'profile_builder.custom_profile_fields_enabled',
        ],
        'myaccount_builder' => [
            'profile_builder.my_account_menu_items_enabled',
        ],
        'members_access' => [
            'toolkit.multi_login_prevention',
            'toolkit.multi_login_max_sessions',
            'toolkit.multi_login_include_admins',
        ],
        'toolkit' => [
            'toolkit.hide_admin_bar',
            'toolkit.restrict_wp_admin',
            'toolkit.wp_admin_redirect',
            'toolkit.allowed_roles',
            'toolkit.hide_wp_login',
            'toolkit.wp_login_redirect',
            'toolkit.login_as_user',
        ],
        'subscription_settings' => [
            // Gateway credentials are intentionally never exported. Keep the
            // portable toggle isolated so importing this section cannot erase
            // credentials already configured on the destination site.
            'automatic_payments.allow_auto_renew_toggle',
        ],
    ];

    /**
     * Maps virtual sections to standalone option keys.
     *
     * @var array<string, array<string>>
     */
    const OPTION_KEY_MAP = [
        'myaccount_builder' => ['arraysubs_myaccount_menu_config'],
        'profile_fields'    => ['arraysubs_profile_fields_config', 'arraysubs_avatar_settings'],
        'feature_manager'   => ['arraysubs_feature_templates'],
    ];

    /**
     * Wizard features that are module switches rather than settings.
     *
     * @var array<string>
     */
    const WIZARD_MODULES = [
        'store_credit',
        'feature_manager',
    ];

    /**
     * Settings-only wizard features whose owning module must be live. A
     * dormant or unlicensed provider's
     * classes still autoload, so class_exists() cannot tell.
     *
     * @var array<string, string> Wizard feature => boot-class fragment.
     */
    const WIZARD_LIVE_FEATURES = [
        'cancellation_flow' => 'Features\\CancellationFlow\\',
        'audit_logging'     => 'Features\\Audits\\',
        'multi_login'       => 'Features\\MultiLoginPrevention\\',
        'login_as_user'     => 'Features\\Toolkit\\',
        'hide_admin_bar'    => 'Features\\Toolkit\\',
        'restrict_dashboard' => 'Features\\Toolkit\\',
    ];

    /**
     * Sections that require ArraySubs Pro to sanitize or use their payload.
     *
     * @var array<string>
     */
    const PRO_SECTIONS = [
        'store_credit',
        'feature_manager',
        'myaccount_builder',
        'checkout_builder',
        'audits',
        'cart_info_editor',
        'profile_fields',
    ];

    /**
     * WooCommerce email IDs managed by the plugin.
     *
     * @var array<string>
     */
    const WC_EMAIL_IDS = [
        'arraysubs_admin_new_subscription',
        'arraysubs_admin_payment_failed',
        'arraysubs_admin_subscription_cancelled',
        'arraysubs_admin_subscription_pending_cancellation',
        'arraysubs_auto_downgrade',
        'arraysubs_card_expiring',
        'arraysubs_expiring_soon',
        'arraysubs_new_subscription',
        'arraysubs_payment_failed',
        'arraysubs_payment_successful',
        'arraysubs_renewal_invoice',
        'arraysubs_renewal_requires_verification',
        'arraysubs_renewal_reminder',
        'arraysubs_retention_discount_accepted',
        'arraysubs_subscription_cancelled',
        'arraysubs_subscription_expired',
        'arraysubs_subscription_on_hold',
        'arraysubs_subscription_pending_cancellation',
        'arraysubs_subscription_reactivated',
        'arraysubs_subscription_skipped',
        'arraysubs_skip_undone',
        'arraysubs_subscription_paused',
        'arraysubs_subscription_resumed',
        'arraysubs_trial_converted',
        'arraysubs_trial_started',
        'arraysubs_credit_added',
        'arraysubs_credit_expired',
        'arraysubs_credit_expiring',
        'arraysubs_credit_used',
    ];

    /**
     * Sensitive setting paths to strip from exports.
     *
     * @var array<string>
     */
    const SENSITIVE_PATHS = [
        'automatic_payments.stripe_secret_key',
        'automatic_payments.stripe_publishable_key',
        'automatic_payments.test_secret_key',
        'automatic_payments.test_publishable_key',
        'automatic_payments.live_secret_key',
        'automatic_payments.live_publishable_key',
        'automatic_payments.webhook_secret',
        'automatic_payments.test_webhook_secret',
        'automatic_payments.live_webhook_secret',
        'automatic_payments.secondary_webhook_secret',
        'automatic_payments.paypal_client_id',
        'automatic_payments.paypal_client_secret',
        'automatic_payments.client_id',
        'automatic_payments.client_secret',
        'automatic_payments.paddle_api_key',
        'automatic_payments.api_key',
        'automatic_payments.client_token',
        'automatic_payments.webhook_id',
        'automatic_payments.paddle_webhook_secret',
    ];

    /**
     * Customer email keys managed by the setup wizard.
     *
     * @var array<string>
     */
    const WIZARD_CUSTOMER_EMAILS = [
        'new_subscription',
        'subscription_on_hold',
        'subscription_pending_cancellation',
        'subscription_cancelled',
        'subscription_reactivated',
        'subscription_expired',
        'auto_downgrade',
        'renewal_upcoming',
        'renewal_invoice',
        'renewal_payment_received',
        'renewal_requires_verification',
        'payment_failed',
        'card_expiring',
        'trial_started',
        'trial_converted',
        'expiring_soon',
        'retention_discount_accepted',
        'subscription_skipped',
        'skip_undone',
        'subscription_paused',
        'subscription_resumed',
    ];

    /**
     * Email keys enabled when the wizard uses the essential preset.
     *
     * @var array<string>
     */
    const WIZARD_ESSENTIAL_EMAILS = [
        'new_subscription',
        'renewal_invoice',
        'renewal_payment_received',
        'payment_failed',
        'subscription_pending_cancellation',
        'subscription_cancelled',
        'subscription_expired',
        'subscription_resumed',
        'trial_started',
        'trial_converted',
    ];

    /**
     * Email keys enabled when the wizard uses the minimal preset.
     *
     * @var array<string>
     */
    const WIZARD_MINIMAL_EMAILS = [
        'payment_failed',
        'subscription_cancelled',
    ];

    /**
     * Register REST API routes.
     *
     * @return void
     */
    public function registerRoutes(): void
    {
        \register_rest_route($this->namespace, '/easy-setup/wizard', [
            'methods'             => 'GET',
            'callback'            => [$this, 'getWizardSettings'],
            'permission_callback' => [$this, 'checkPermission'],
        ]);

        \register_rest_route(
            $this->namespace,
            '/easy-setup/export',
            [
                'methods'             => 'GET',
                'callback'            => [$this, 'exportSettings'],
                'permission_callback' => [$this, 'checkPermission'],
            ]
        );

        \register_rest_route(
            $this->namespace,
            '/easy-setup/import',
            [
                'methods'             => 'POST',
                'callback'            => [$this, 'importSettings'],
                'permission_callback' => [$this, 'checkPermission'],
                'args'                => [
                    'data'     => [
                        'required'    => true,
                        'type'        => 'object',
                        'description' => \esc_html__('The exported settings JSON object', 'arraysubs'),
                    ],
                    'sections' => [
                        'required'    => true,
                        'type'        => 'array',
                        'description' => \esc_html__('Option keys to import', 'arraysubs'),
                        'items'       => [
                            'type' => 'string',
                        ],
                    ],
                ],
            ]
        );

        \register_rest_route(
            $this->namespace,
            '/easy-setup/wizard',
            [
                'methods'             => 'POST',
                'callback'            => [$this, 'applyWizard'],
                'permission_callback' => [$this, 'checkPermission'],
                'args'                => [
                    'answers' => [
                        'required'    => true,
                        'type'        => 'object',
                        'description' => \esc_html__('Wizard answer payload', 'arraysubs'),
                    ],
                    'initial_answers' => [
                        'required' => true,
                        'type'     => 'object',
                    ],
                ],
            ]
        );
    }

    /**
     * Check admin permission for easy setup endpoints.
     *
     * @return bool
     */
    public function checkPermission(): bool
    {
        return \current_user_can('manage_woocommerce') || \current_user_can('manage_options');
    }

    /** Return only saved settings represented by the wizard, without runtime defaults. */
    public function getWizardSettings(): WP_REST_Response
    {
        $saved = get_option('arraysubs_settings', []);
        $business = get_option(self::WIZARD_BUSINESS_OPTION, null);
        $settings = arraysubs_filter_settings_to_payload_shape(
            is_array($saved) ? $saved : [],
            $this->buildSettingsFromAnswers($this->getDefaultWizardAnswers())
        );

        // Store Credit and Feature Manager are module switches, not settings.
        $modules = [];
        foreach (self::WIZARD_MODULES as $module_id) {
            if ($this->isWizardFeatureAvailable($module_id)) {
                $modules[$module_id] = arraysubs_is_module_enabled($module_id);
            }
        }
        if (! empty($modules)) {
            $settings['modules'] = $modules;
        }

        return arraysubs_rest_response([
            'settings' => $settings,
            'plugin_notification_settings' => PluginNotificationSettings::getStored(),
            'notification_defaults' => PluginNotificationSettings::recipientDefaults(),
            'has_multiple_subscription_products' => arraysubs_has_multiple_published_subscription_products(),
            'has_subscription_products' => arraysubs_has_subscription_products(),
            'settings_last_saved_at' => arraysubs_format_timestamp_local((int) get_option('arraysubs_settings_last_saved_at', 0)),
            'business' => is_array($business) && ! empty($business)
                ? array_intersect_key($business, array_flip(self::WIZARD_BUSINESS_KEYS))
                : null,
        ]);
    }

    /**
     * Export all plugin settings.
     *
     * @return WP_REST_Response|WP_Error
     */
    public function exportSettings()
    {
        $main_settings = $this->buildExportMainSettings();
        if (\is_wp_error($main_settings)) {
            return $main_settings;
        }

        // Standalone Pro options are read directly so an export made while Pro
        // is temporarily inactive still carries the stored configuration.
        $stored_avatar_settings = \get_option('arraysubs_avatar_settings', []);

        $options = [
            'arraysubs_settings'              => $main_settings,
            'arraysubs_profile_fields_config' => (array) \get_option('arraysubs_profile_fields_config', []),
            'arraysubs_avatar_settings'       => is_array($stored_avatar_settings) && ! empty($stored_avatar_settings)
                ? $this->sanitizeAvatarSettings($stored_avatar_settings)
                : [
                    'enabled'       => false,
                    'max_file_size' => 2,
                ],
            'arraysubs_myaccount_menu_config' => (array) \get_option('arraysubs_myaccount_menu_config', []),
            'arraysubs_feature_templates'     => (array) \get_option('arraysubs_feature_templates', []),
        ];

        if ($this->isProActive()) {
            foreach (['arraysubs_profile_fields_config', 'arraysubs_myaccount_menu_config', 'arraysubs_feature_templates'] as $option_key) {
                $sanitized = $this->runSanitizerSafely(
                    function () use ($option_key, $options) {
                        return $this->sanitizeStandaloneOption($option_key, $options[$option_key]);
                    }
                );

                if (\is_wp_error($sanitized)) {
                    return $sanitized;
                }

                if (null === $sanitized) {
                    return new WP_Error(
                        'export_sanitizer_unavailable',
                        \esc_html__('A required ArraySubs Pro settings sanitizer is unavailable. Confirm that ArraySubs Pro is active and try again.', 'arraysubs'),
                        ['status' => 409, 'option' => $option_key]
                    );
                }

                $options[$option_key] = $sanitized;
            }
        }

        $wc_emails = [];
        foreach ($this->getWcEmailIds() as $email_id) {
            $option_key = 'woocommerce_' . $email_id . '_settings';
            $value      = \get_option($option_key, []);

            // Include every managed email explicitly. An empty object means
            // the source site uses that WC_Email class's defaults, allowing a
            // selected Emails import to clear stale destination overrides
            // instead of silently preserving them.
            $wc_emails[$option_key] = is_array($value)
                ? $this->sanitizeWcEmailOption($value)
                : [];
        }

        $options['wc_email_settings'] = $wc_emails;
        $options[ModuleStatesTransfer::OPTION_KEY] = ModuleStatesTransfer::export();

        $export = [
            'meta'    => $this->buildExportMeta($options),
            'options' => $options,
        ];

        return arraysubs_rest_response(
            $export,
            200,
            \esc_html__('Settings exported successfully', 'arraysubs')
        );
    }

    /**
     * Import selected settings sections.
     *
     * @param WP_REST_Request $request Request object.
     * @return WP_REST_Response|WP_Error
     */
    public function importSettings(WP_REST_Request $request)
    {
        $data     = $request->get_param('data');
        $sections = $request->get_param('sections');

        $validation = $this->validateImportPayload($data, $sections);
        if (\is_wp_error($validation)) {
            return $validation;
        }

        $options         = $data['options'];
        $main_settings   = $options['arraysubs_settings'];
        $selected        = array_values(array_unique($sections));
        $settings_patch  = [];
        $pending_options = [];
        $imported        = [];
        $skipped         = [];
        $warnings        = [];
        $pro_active      = $this->isProActive();
        $module_states   = null;

        foreach (self::ALLOWED_SECTIONS as $section) {
            if (! in_array($section, $selected, true)) {
                $skipped[] = $section;
                continue;
            }

            // Module switches are applied after the settings commit, through
            // the module API, so their side effects run as on the Modules screen.
            if (ModuleStatesTransfer::SECTION === $section) {
                $module_states = ModuleStatesTransfer::sanitize($options[ModuleStatesTransfer::OPTION_KEY] ?? null);
                if (\is_wp_error($module_states)) {
                    return $module_states;
                }
                continue;
            }

            if (in_array($section, self::PRO_SECTIONS, true) && ! $pro_active) {
                $skipped[] = $section;
                $warnings[] = sprintf(
                    /* translators: %s: settings section identifier. */
                    \esc_html__('The %s section requires ArraySubs Pro and was not imported.', 'arraysubs'),
                    $section
                );
                continue;
            }

            $section_main_settings = $main_settings;
            $pro_settings_skipped  = false;

            if ('members_access' === $section && ! $pro_active) {
                $section_main_settings = $this->removeUnavailableMembersAccessSettings(
                    $section_main_settings,
                    $pro_settings_skipped
                );

                if ($pro_settings_skipped) {
                    $warnings[] = \esc_html__(
                        'Concurrent-login settings require ArraySubs Pro and were not imported.',
                        'arraysubs'
                    );
                }
            }

            $result = $this->runSanitizerSafely(
                function () use ($section, $section_main_settings, $options) {
                    return $this->prepareImportSection($section, $section_main_settings, $options);
                }
            );
            if (\is_wp_error($result)) {
                return $result;
            }

            if (! $result['found']) {
                $skipped[] = $section;
                continue;
            }

            $settings_patch = $this->mergeSettingsPatches($settings_patch, $result['settings']);
            $pending_options = array_merge($pending_options, $result['options']);
            $imported[] = $section;
        }

        $current_settings = \get_option('arraysubs_settings', []);
        if (! is_array($current_settings)) {
            $current_settings = [];
        }

        $next_settings = $current_settings;

        if (! empty($settings_patch)) {
            $sanitized_patch = $this->sanitizeMainSettings($settings_patch);
            if (\is_wp_error($sanitized_patch)) {
                return $sanitized_patch;
            }

            $shape_check     = $this->validateSanitizedPatch($settings_patch, $sanitized_patch);

            if (\is_wp_error($shape_check)) {
                return $shape_check;
            }

            $next_settings = $this->applyImportedSettingsPatch(
                $current_settings,
                $sanitized_patch,
                $imported,
                $pro_active
            );
        }

        $defer_menu_flush = array_key_exists('arraysubs_myaccount_menu_config', $pending_options);
        if ($defer_menu_flush) {
            add_filter('arraysubs_defer_myaccount_editor_flush', '__return_true', PHP_INT_MAX);
        }

        try {
            $persisted = $this->persistImportChanges(
                $current_settings,
                $next_settings,
                $pending_options
            );
        } finally {
            if ($defer_menu_flush) {
                remove_filter('arraysubs_defer_myaccount_editor_flush', '__return_true', PHP_INT_MAX);
            }
        }

        if (\is_wp_error($persisted)) {
            return $persisted;
        }

        if (in_array('myaccount_builder', $imported, true)) {
            /**
             * Fires after a My Account menu import and every option write has
             * committed successfully. Pro uses this boundary to register the
             * imported endpoints and schedule one rewrite-rules flush.
             */
            do_action('arraysubs_myaccount_menu_config_committed');
        }

        $modules_changed = [];
        if (null !== $module_states) {
            $module_result = ModuleStatesTransfer::apply($module_states);
            if (null === $module_result) {
                return arraysubs_rest_response(
                    [],
                    500,
                    \esc_html__('Settings were imported, but the module switches could not be saved.', 'arraysubs')
                );
            }

            $imported[]      = ModuleStatesTransfer::SECTION;
            $modules_changed = $module_result['changed'];

            if (! empty($module_result['unavailable'])) {
                $warnings[] = sprintf(
                    /* translators: %d: number of module switches that were not applied. */
                    \esc_html(\_n(
                        '%d module switch was not applied because that module is not available on this site.',
                        '%d module switches were not applied because those modules are not available on this site.',
                        count($module_result['unavailable']),
                        'arraysubs'
                    )),
                    count($module_result['unavailable'])
                );
            }
        }

        $source_url = $data['meta']['site_url'] ?? '';
        if (is_string($source_url) && '' !== $source_url && untrailingslashit($source_url) !== untrailingslashit(\get_site_url())) {
            $warnings[] = \esc_html__(
                'This export came from a different site. Review any product, page, category, and content references after import.',
                'arraysubs'
            );
        }

        Config::add('settings', arraysubs_get_settings());

        return arraysubs_rest_response(
            [
                'imported' => $imported,
                'skipped'  => $skipped,
                'warnings' => $warnings,
                'changed'  => $persisted['changed'],
                'modules_changed' => $modules_changed,
            ],
            200,
            \esc_html__('Settings imported successfully', 'arraysubs')
        );
    }

    /**
     * Apply setup wizard answers to the current settings.
     *
     * @param WP_REST_Request $request Request object.
     * @return WP_REST_Response|WP_Error
     */
    public function applyWizard(WP_REST_Request $request)
    {
        $answers = $request->get_param('answers');
        $initial = $request->get_param('initial_answers');

        if (! \is_array($answers) || ! \is_array($initial)) {
            return new WP_Error(
                'invalid_answers',
                \esc_html__('Invalid wizard answers.', 'arraysubs'),
                ['status' => 400]
            );
        }

        $sanitized_answers = $this->sanitizeWizardAnswers($answers);
        if (\is_wp_error($sanitized_answers)) {
            return $sanitized_answers;
        }

        $initial = $this->sanitizeWizardAnswers($initial);
        if (\is_wp_error($initial)) {
            return $initial;
        }

        $wizard_settings   = $this->buildSettingsFromAnswers($sanitized_answers);
        $sanitized_patch   = $this->sanitizeMainSettings($wizard_settings);
        if (\is_wp_error($sanitized_patch)) {
            return $sanitized_patch;
        }

        $shape_check       = $this->validateSanitizedPatch($wizard_settings, $sanitized_patch);

        if (\is_wp_error($shape_check)) {
            return $shape_check;
        }

        $current_settings = \get_option('arraysubs_settings', []);
        if (! is_array($current_settings)) {
            $current_settings = [];
        }

        $initial_patch = $this->sanitizeMainSettings($this->buildSettingsFromAnswers($initial));
        if (\is_wp_error($initial_patch)) {
            return $initial_patch;
        }
        $sanitized_patch = $this->changedWizardSettings($sanitized_patch, $initial_patch, $current_settings);

        $merged_settings = arraysubs_merge_settings_recursive($current_settings, $sanitized_patch);
        $applied_keys    = arraysubs_get_changed_setting_keys($current_settings, $merged_settings);
        $saved           = arraysubs_save_settings($merged_settings);

        if (! $saved) {
            return arraysubs_rest_response(
                [],
                500,
                \esc_html__('Failed to apply setup wizard settings', 'arraysubs')
            );
        }

        $notification_settings_saved = PluginNotificationSettings::saveChanges(
            $sanitized_answers['plugin_notification_settings'],
            $initial['plugin_notification_settings']
        );
        if (\is_wp_error($notification_settings_saved)) {
            return arraysubs_rest_response(
                ['error_code' => $notification_settings_saved->get_error_code()],
                500,
                $notification_settings_saved->get_error_message()
            );
        }

        $module_keys = $this->applyWizardModules($sanitized_answers, $initial);
        if (null === $module_keys) {
            return arraysubs_rest_response(
                [],
                500,
                \esc_html__('Failed to apply setup wizard settings', 'arraysubs')
            );
        }
        $applied_keys = array_merge($applied_keys, $module_keys);

        Config::add('settings', arraysubs_get_settings());

        $business = array_intersect_key($sanitized_answers, array_flip(self::WIZARD_BUSINESS_KEYS));
        if (! update_option(self::WIZARD_BUSINESS_OPTION, $business, false)
            && get_option(self::WIZARD_BUSINESS_OPTION) !== $business) {
            return arraysubs_rest_response([], 500, \esc_html__('Failed to save business setup answers.', 'arraysubs'));
        }

        $message      = \sprintf(
            /* translators: %d: number of settings paths configured by the setup wizard. */
            \esc_html__('Setup wizard applied successfully. %d settings configured.', 'arraysubs'),
            \count($applied_keys)
        );

        return arraysubs_rest_response(
            [
                'applied_keys'              => $applied_keys,
                'settings_count'            => \count($applied_keys),
                'message'                   => $message,
                'has_subscription_products' => arraysubs_has_subscription_products(),
                'settings_last_saved_at'     => arraysubs_format_timestamp_local((int) get_option('arraysubs_settings_last_saved_at', 0)),
            ],
            200,
            $message
        );
    }

    /**
     * Switch the wizard's module-backed features on or off.
     *
     * Only answers the merchant changed in this run are applied, matching how
     * wizard settings are applied, and only modules that are available.
     *
     * @param array $answers Sanitized wizard answers.
     * @param array $initial Sanitized answers the wizard opened with.
     * @return string[]|null Changed setting paths, or null when saving failed.
     */
    private function applyWizardModules(array $answers, array $initial): ?array
    {
        $changes = [];

        foreach (self::WIZARD_MODULES as $module_id) {
            if (! $this->isWizardFeatureAvailable($module_id)) {
                continue;
            }

            $wanted = \in_array($module_id, $answers['additional_features'] ?? [], true);
            $opened = \in_array($module_id, $initial['additional_features'] ?? [], true);

            if ($wanted !== $opened && $wanted !== arraysubs_is_module_enabled($module_id)) {
                $changes[$module_id] = $wanted;
            }
        }

        if (empty($changes)) {
            return [];
        }

        if (! arraysubs_update_module_states($changes)) {
            return null;
        }

        return array_map(
            static fn(string $module_id): string => 'modules.' . $module_id,
            array_keys(array_filter(
                $changes,
                static fn(bool $wanted, string $module_id): bool => arraysubs_is_module_enabled($module_id) === $wanted,
                ARRAY_FILTER_USE_BOTH
            ))
        );
    }

    /**
     * Preflight and sanitize one selected import section without writing data.
     *
     * @param string $section       Virtual section ID.
     * @param array  $main_settings Imported arraysubs_settings data.
     * @param array  $options       Full imported options.
     * @return array{found: bool, settings: array, options: array<string, array>}|WP_Error
     */
    private function prepareImportSection(string $section, array $main_settings, array $options)
    {
        $settings_patch = [];
        $option_updates = [];
        $found          = false;

        foreach (self::SETTINGS_KEY_MAP[$section] ?? [] as $setting_key) {
            if (! array_key_exists($setting_key, $main_settings)) {
                continue;
            }

            if (! is_array($main_settings[$setting_key])) {
                return $this->invalidImportValue($setting_key);
            }

            $settings_patch[$setting_key] = $main_settings[$setting_key];
            $found = true;
        }

        foreach (self::SETTINGS_PATH_MAP[$section] ?? [] as $path) {
            $path_found = false;
            $value      = $this->getSettingPath($main_settings, $path, $path_found);

            if (! $path_found) {
                continue;
            }

            $this->setSettingPath($settings_patch, $path, $value);
            $found = true;
        }

        foreach (self::OPTION_KEY_MAP[$section] ?? [] as $option_key) {
            if (! array_key_exists($option_key, $options)) {
                continue;
            }

            if (! is_array($options[$option_key])) {
                return $this->invalidImportValue($option_key);
            }

            $sanitized = $this->sanitizeStandaloneOption($option_key, $options[$option_key]);
            if (null === $sanitized) {
                return new WP_Error(
                    'import_sanitizer_unavailable',
                    \esc_html__('A required ArraySubs Pro settings sanitizer is unavailable. Confirm that ArraySubs Pro is active and try again.', 'arraysubs'),
                    ['status' => 409, 'option' => $option_key]
                );
            }

            $option_updates[$option_key] = $sanitized;
            $found = true;
        }

        if ('emails' === $section) {
            $email_updates = $this->prepareWcEmailSettings($options);
            if (\is_wp_error($email_updates)) {
                return $email_updates;
            }

            if (! empty($email_updates)) {
                $option_updates = array_merge($option_updates, $email_updates);
                $found = true;
            }
        }

        return [
            'found'    => $found,
            'settings' => $settings_patch,
            'options'  => $option_updates,
        ];
    }

    /**
     * Remove Pro-only values from the mixed Members Access section.
     *
     * Members Access and member styling are core features, so the whole
     * section cannot be skipped when Pro is inactive. Concurrent-login rules
     * and toggles are Pro-owned, however, and must not be sanitized or applied
     * without their owning module.
     *
     * @param array $settings Main imported settings.
     * @param bool  $removed  Whether any unavailable values were removed.
     * @return array Filtered settings.
     */
    private function removeUnavailableMembersAccessSettings(array $settings, bool &$removed): array
    {
        $removed = false;

        if (
            isset($settings['members_access'])
            && is_array($settings['members_access'])
            && array_key_exists('login_limit_rules', $settings['members_access'])
        ) {
            unset($settings['members_access']['login_limit_rules']);
            $removed = true;

            if (empty($settings['members_access'])) {
                unset($settings['members_access']);
            }
        }

        if (! isset($settings['toolkit']) || ! is_array($settings['toolkit'])) {
            return $settings;
        }

        foreach (['multi_login_prevention', 'multi_login_max_sessions', 'multi_login_include_admins'] as $key) {
            if (array_key_exists($key, $settings['toolkit'])) {
                unset($settings['toolkit'][$key]);
                $removed = true;
            }
        }

        if (empty($settings['toolkit'])) {
            unset($settings['toolkit']);
        }

        return $settings;
    }

    /**
     * Create a consistent invalid-value import error.
     *
     * @param string $key Invalid setting path or option name.
     * @return WP_Error
     */
    private function invalidImportValue(string $key): WP_Error
    {
        return new WP_Error(
            'invalid_import_value',
            sprintf(
                /* translators: %s: invalid settings key. */
                \esc_html__('The imported value for %s must be an object or list.', 'arraysubs'),
                $key
            ),
            ['status' => 400, 'key' => $key]
        );
    }

    /**
     * Get default wizard answers.
     *
     * @return array<string, mixed>
     */
    private function getDefaultWizardAnswers(): array
    {
        return [
            'business_type'                => 'other',
            'billing_cycle'                => 'monthly',
            'billing_interval'             => '1',
            'billing_period'               => 'month',
            'plan_structure'               => 'multiple',
            'offer_trials'                 => 'no',
            'trial_require_payment'        => 'yes',
            'one_trial_per_customer'       => 'yes',
            'grace_period'                 => 'standard',
            'custom_grace_active_days'     => '3',
            'custom_grace_hold_days'       => '7',
            'invoice_timing'               => '6_hours',
            'renewal_sync'                 => 'no',
            'renewal_sync_first_charge_mode' => 'prorate',
            'allow_early_renew'            => false,
            'billing_flexibility'          => [],
            'max_skips'                    => '3',
            'skip_cutoff_days'             => '2',
            'max_pause_days'               => '30',
            'max_pauses'                   => '2',
            'multiple_subscriptions'       => 'allow',
            'auto_migrate'                 => 'yes',
            'mixed_cart'                   => 'yes',
            'allow_different_cycles'       => 'yes',
            'add_to_cart_text'             => '',
            'subscription_box_button_text' => '',
            'subscription_bundle_button_text' => '',
            'subscription_list_view'       => 'cards',
            'one_click_checkout'           => 'default',
            'disable_cart_page'            => 'no',
            'non_subscription_button_text' => '',
            'hide_first_billing_cycle_info' => false,
            'hide_shipping_charge_info'    => false,
            'hide_duration_info'           => false,
            'plan_switching'               => 'disabled',
            'proration_type'               => 'prorate_immediately',
            'cancel_timing'                => 'immediately',
            'require_cancel_reason'        => 'yes',
            'retention_offers'             => 'no',
            'retention_offer_types'        => ['discount'],
            'retention_discount_percent'   => '20',
            'retention_discount_cycles'    => '3',
            'refund_policy'                => 'none',
            'refund_auto_gateway'          => false,
            'refund_allow_prorated'         => false,
            'refund_minimum_amount'         => '0',
            'allow_cancellation'            => 'yes',
            'email_level'                  => 'all',
            'custom_emails'                => [
                'new_subscription',
                'subscription_on_hold',
                'subscription_pending_cancellation',
                'subscription_cancelled',
                'subscription_reactivated',
                'subscription_expired',
                'renewal_upcoming',
                'renewal_invoice',
                'renewal_payment_received',
                'payment_failed',
            ],
            'renewal_reminder_days'        => '3',
            'admin_emails'                 => [
                'admin_new_subscription',
                'admin_pending_cancellation',
                'admin_cancelled',
                'admin_payment_failed',
            ],
            'plugin_notification_settings' => PluginNotificationSettings::defaults(),
            'additional_features'          => ['audit_logging', 'login_as_user'],
            'store_credit_auto_apply'      => 'yes',
            'store_credit_expiration'      => '0',
            'feature_manager_product_page' => 'yes',
            'multi_login_max_sessions'     => '1',
            'dashboard_redirect'           => 'my_account',
        ];
    }

    /**
     * Sanitize wizard answer payload.
     *
     * @param array<string, mixed> $answers Raw wizard answers.
     * @return array<string, mixed>|WP_Error
     */
    private function sanitizeWizardAnswers(array $answers)
    {
        $defaults = $this->getDefaultWizardAnswers();
        $errors   = [];

        foreach (\array_diff(\array_keys($defaults), \array_keys($answers)) as $missing_key) {
            $errors[$missing_key] = \esc_html__('This answer is required.', 'arraysubs');
        }

        foreach ($defaults as $answer_key => $default_value) {
            if (! \array_key_exists($answer_key, $answers)) {
                continue;
            }

            if (\is_array($default_value) && ! \is_array($answers[$answer_key])) {
                $errors[$answer_key] = \esc_html__('This answer must be a list.', 'arraysubs');
            } elseif (\is_bool($default_value) && ! \is_bool($answers[$answer_key])) {
                $errors[$answer_key] = \esc_html__('This answer must be true or false.', 'arraysubs');
            } elseif (! \is_array($default_value) && ! \is_scalar($answers[$answer_key])) {
                $errors[$answer_key] = \esc_html__('This answer must be a single value.', 'arraysubs');
            }
        }

        foreach (\array_diff(\array_keys($answers), \array_keys($defaults)) as $unknown_key) {
            $errors[\sanitize_key((string) $unknown_key)] = \esc_html__('This answer key is not allowed.', 'arraysubs');
        }

        $sanitized = $defaults;

        $sanitized['business_type'] = $this->sanitizeEnum(
            $answers['business_type'] ?? $defaults['business_type'],
            ['saas', 'box', 'membership', 'content', 'services', 'nonprofit', 'other'],
            $defaults['business_type']
        );
        $sanitized['billing_cycle'] = $this->sanitizeEnum(
            $answers['billing_cycle'] ?? $defaults['billing_cycle'],
            ['weekly', 'monthly', 'yearly', 'custom'],
            $defaults['billing_cycle']
        );
        $sanitized['billing_interval'] = (string) $this->sanitizeInt(
            $answers['billing_interval'] ?? $defaults['billing_interval'],
            1,
            365
        );
        $sanitized['billing_period'] = $this->sanitizeEnum(
            $answers['billing_period'] ?? $defaults['billing_period'],
            ['day', 'week', 'month', 'year'],
            $defaults['billing_period']
        );
        $sanitized['plan_structure'] = $this->sanitizeEnum(
            $answers['plan_structure'] ?? $defaults['plan_structure'],
            ['single', 'multiple'],
            $defaults['plan_structure']
        );
        if ('single' === $sanitized['plan_structure'] && arraysubs_has_multiple_published_subscription_products()) {
            $errors['plan_structure'] = \esc_html__(
                'The store already has multiple published subscription products. Choose Multiple plans / tiers.',
                'arraysubs'
            );
        }
        $sanitized['offer_trials'] = $this->sanitizeEnum(
            $answers['offer_trials'] ?? $defaults['offer_trials'],
            ['yes', 'no'],
            $defaults['offer_trials']
        );
        $sanitized['trial_require_payment'] = $this->sanitizeEnum(
            $answers['trial_require_payment'] ?? $defaults['trial_require_payment'],
            ['yes', 'no'],
            $defaults['trial_require_payment']
        );
        $sanitized['one_trial_per_customer'] = $this->sanitizeEnum(
            $answers['one_trial_per_customer'] ?? $defaults['one_trial_per_customer'],
            ['yes', 'no'],
            $defaults['one_trial_per_customer']
        );
        $sanitized['grace_period'] = $this->sanitizeEnum(
            $answers['grace_period'] ?? $defaults['grace_period'],
            ['strict', 'standard', 'lenient', 'custom'],
            $defaults['grace_period']
        );
        $sanitized['custom_grace_active_days'] = (string) $this->sanitizeInt(
            $answers['custom_grace_active_days'] ?? $defaults['custom_grace_active_days'],
            0,
            30
        );
        $sanitized['custom_grace_hold_days'] = (string) $this->sanitizeInt(
            $answers['custom_grace_hold_days'] ?? $defaults['custom_grace_hold_days'],
            1,
            60
        );
        $invoice_timing = $answers['invoice_timing'] ?? $defaults['invoice_timing'];
        $sanitized['invoice_timing'] = is_scalar($invoice_timing) ? (string) $invoice_timing : '';
        if (! preg_match('/^(?:[1-9]|[12][0-9]|30)_(?:hours?|days?)$/D', $sanitized['invoice_timing'])) {
            $errors['invoice_timing'] = \esc_html__('Choose an invoice lead time from 1 to 30 hours or days.', 'arraysubs');
        }
        $sanitized['renewal_sync'] = $this->sanitizeEnum(
            $answers['renewal_sync'] ?? $defaults['renewal_sync'],
            ['yes', 'no'],
            $defaults['renewal_sync']
        );
        $sanitized['renewal_sync_first_charge_mode'] = $this->sanitizeEnum(
            $answers['renewal_sync_first_charge_mode'] ?? $defaults['renewal_sync_first_charge_mode'],
            ['prorate', 'full'],
            $defaults['renewal_sync_first_charge_mode']
        );
        foreach ([
            'max_skips' => [1, 12],
            'skip_cutoff_days' => [0, 30],
            'max_pause_days' => [1, 365],
            'max_pauses' => [1, 10],
            'retention_discount_percent' => [1, 100],
            'retention_discount_cycles' => [1, 12],
            'renewal_reminder_days' => [1, 30],
            'store_credit_expiration' => [0, 3650],
            'multi_login_max_sessions' => [1, 100],
        ] as $key => [$min, $max]) {
            $sanitized[$key] = (string) $this->sanitizeInt($answers[$key] ?? $defaults[$key], $min, $max);
        }

        $sanitized['billing_flexibility'] = $this->sanitizeWizardSelectionArray(
            $answers['billing_flexibility'] ?? $defaults['billing_flexibility'],
            ['skip', 'pause']
        );
        $sanitized['multiple_subscriptions'] = $this->sanitizeEnum(
            $answers['multiple_subscriptions'] ?? $defaults['multiple_subscriptions'],
            ['allow', 'one_per_customer', 'one_per_product'],
            $defaults['multiple_subscriptions']
        );
        $sanitized['auto_migrate'] = $this->sanitizeEnum(
            $answers['auto_migrate'] ?? $defaults['auto_migrate'],
            ['yes', 'no'],
            $defaults['auto_migrate']
        );
        $sanitized['mixed_cart'] = $this->sanitizeEnum(
            $answers['mixed_cart'] ?? $defaults['mixed_cart'],
            ['yes', 'no'],
            $defaults['mixed_cart']
        );
        $sanitized['allow_different_cycles'] = $this->sanitizeEnum(
            $answers['allow_different_cycles'] ?? $defaults['allow_different_cycles'],
            ['yes', 'no'],
            $defaults['allow_different_cycles']
        );
        $sanitized['subscription_list_view'] = $this->sanitizeEnum(
            $answers['subscription_list_view'] ?? $defaults['subscription_list_view'],
            ['cards', 'table'],
            $defaults['subscription_list_view']
        );
        $sanitized['one_click_checkout'] = $this->sanitizeEnum(
            $answers['one_click_checkout'] ?? $defaults['one_click_checkout'],
            ['default', 'subscription_items', 'all_items'],
            $defaults['one_click_checkout']
        );
        foreach ([
            'add_to_cart_text',
            'subscription_box_button_text',
            'subscription_bundle_button_text',
            'non_subscription_button_text',
        ] as $key) {
            $sanitized[$key] = \sanitize_text_field($answers[$key] ?? $defaults[$key]);
        }
        $sanitized['disable_cart_page'] = $this->sanitizeEnum(
            $answers['disable_cart_page'] ?? $defaults['disable_cart_page'],
            ['yes', 'no'],
            $defaults['disable_cart_page']
        );
        foreach (['hide_first_billing_cycle_info', 'hide_shipping_charge_info', 'hide_duration_info', 'allow_early_renew'] as $key) {
            $sanitized[$key] = true === ($answers[$key] ?? $defaults[$key]);
        }
        $sanitized['plan_switching'] = $this->sanitizeEnum(
            $answers['plan_switching'] ?? $defaults['plan_switching'],
            ['all', 'upgrades_downgrades', 'upgrades_only', 'disabled', 'custom'],
            $defaults['plan_switching']
        );
        $sanitized['proration_type'] = $this->sanitizeEnum(
            $answers['proration_type'] ?? $defaults['proration_type'],
            ['prorate_immediately', 'apply_at_renewal', 'no_proration'],
            $defaults['proration_type']
        );
        $sanitized['cancel_timing'] = $this->sanitizeEnum(
            $answers['cancel_timing'] ?? $defaults['cancel_timing'],
            ['immediately', 'end_of_period'],
            $defaults['cancel_timing']
        );
        $sanitized['require_cancel_reason'] = $this->sanitizeEnum(
            $answers['require_cancel_reason'] ?? $defaults['require_cancel_reason'],
            ['yes', 'no'],
            $defaults['require_cancel_reason']
        );
        $sanitized['retention_offers'] = $this->sanitizeEnum(
            $answers['retention_offers'] ?? $defaults['retention_offers'],
            ['yes', 'no'],
            $defaults['retention_offers']
        );
        $sanitized['retention_offer_types'] = $this->sanitizeWizardSelectionArray(
            $answers['retention_offer_types'] ?? $defaults['retention_offer_types'],
            ['discount', 'pause', 'downgrade', 'contact_support']
        );
        $sanitized['refund_policy'] = $this->sanitizeEnum(
            $answers['refund_policy'] ?? $defaults['refund_policy'],
            ['immediate', 'end_of_period', 'none'],
            $defaults['refund_policy']
        );
        $sanitized['refund_auto_gateway'] = true === ($answers['refund_auto_gateway'] ?? $defaults['refund_auto_gateway']);
        $sanitized['refund_allow_prorated'] = true === ($answers['refund_allow_prorated'] ?? $defaults['refund_allow_prorated']);
        $minimum_refund = $answers['refund_minimum_amount'] ?? $defaults['refund_minimum_amount'];
        if (! \is_numeric($minimum_refund) || ! \is_finite((float) $minimum_refund) || (float) $minimum_refund < 0 || (float) $minimum_refund > 10000) {
            $errors['refund_minimum_amount'] = \esc_html__('Enter a refund amount between 0 and 10000.', 'arraysubs');
        } else {
            $sanitized['refund_minimum_amount'] = (string) (float) $minimum_refund;
        }
        $sanitized['allow_cancellation'] = $this->sanitizeEnum(
            $answers['allow_cancellation'] ?? $defaults['allow_cancellation'],
            ['yes', 'no'],
            $defaults['allow_cancellation']
        );
        $sanitized['email_level'] = $this->sanitizeEnum(
            $answers['email_level'] ?? $defaults['email_level'],
            ['all', 'essential', 'minimal', 'custom'],
            $defaults['email_level']
        );
        $sanitized['custom_emails'] = $this->sanitizeWizardSelectionArray(
            $answers['custom_emails'] ?? $defaults['custom_emails'],
            self::WIZARD_CUSTOMER_EMAILS
        );
        $sanitized['admin_emails'] = $this->sanitizeWizardSelectionArray(
            $answers['admin_emails'] ?? $defaults['admin_emails'],
            ['admin_new_subscription', 'admin_pending_cancellation', 'admin_cancelled', 'admin_payment_failed']
        );
        $plugin_notifications = \is_array($answers['plugin_notification_settings'] ?? null)
            ? $answers['plugin_notification_settings']
            : $defaults['plugin_notification_settings'];
        $notification_settings = PluginNotificationSettings::sanitize($plugin_notifications);
        if (\is_wp_error($notification_settings)) {
            $errors['plugin_notification_settings'] = $notification_settings->get_error_message();
            $notification_settings = PluginNotificationSettings::defaults();
        }
        $sanitized['plugin_notification_settings'] = $notification_settings;
        $sanitized['additional_features'] = $this->sanitizeWizardSelectionArray(
            $answers['additional_features'] ?? $defaults['additional_features'],
            [
                'store_credit',
                'feature_manager',
                'audit_logging',
                'login_as_user',
                'hide_admin_bar',
                'restrict_dashboard',
                'multi_login',
            ]
        );
        if (! $this->isProActive()) {
            $sanitized['additional_features'] = array_values(array_diff(
                $sanitized['additional_features'],
                [
                    'store_credit',
                    'feature_manager',
                    'audit_logging',
                    'multi_login',
                ]
            ));
            $sanitized['retention_offers'] = 'no';
        }
        // Settings-only features are dropped while their owning module is not live.
        $sanitized['additional_features'] = array_values(array_filter(
            $sanitized['additional_features'],
            fn(string $feature): bool => ! isset(self::WIZARD_LIVE_FEATURES[$feature])
                || $this->isWizardFeatureAvailable($feature)
        ));
        $sanitized['store_credit_auto_apply'] = $this->sanitizeEnum(
            $answers['store_credit_auto_apply'] ?? $defaults['store_credit_auto_apply'],
            ['yes', 'no'],
            $defaults['store_credit_auto_apply']
        );
        $sanitized['feature_manager_product_page'] = $this->sanitizeEnum(
            $answers['feature_manager_product_page'] ?? $defaults['feature_manager_product_page'],
            ['yes', 'no'],
            $defaults['feature_manager_product_page']
        );
        $sanitized['dashboard_redirect'] = $this->sanitizeEnum(
            $answers['dashboard_redirect'] ?? $defaults['dashboard_redirect'],
            ['my_account', 'not_found'],
            $defaults['dashboard_redirect']
        );

        if ('custom' === $sanitized['billing_cycle'] && ! $this->isWizardIntegerInRange($answers['billing_interval'] ?? null, 1, 365)) {
            $errors['billing_interval'] = \esc_html__('Enter a billing interval between 1 and 365.', 'arraysubs');
        }

        if ('custom' === $sanitized['grace_period']) {
            if (! $this->isWizardIntegerInRange($answers['custom_grace_active_days'] ?? null, 0, 30)) {
                $errors['custom_grace_active_days'] = \esc_html__('Enter an active grace period from 0 to 30 days.', 'arraysubs');
            }

            if (! $this->isWizardIntegerInRange($answers['custom_grace_hold_days'] ?? null, 1, 60)) {
                $errors['custom_grace_hold_days'] = \esc_html__('Enter an on-hold grace period from 1 to 60 days.', 'arraysubs');
            }
        }

        if (! empty($errors)) {
            return new WP_Error(
                'invalid_answers',
                \esc_html__('Invalid wizard answers.', 'arraysubs'),
                [
                    'status' => 400,
                    'errors' => $errors,
                ]
            );
        }

        return $sanitized;
    }

    /**
     * Sanitize an array of wizard selections.
     *
     * @param mixed         $value   Raw value.
     * @param array<string> $allowed Allowed values.
     * @return array<string>
     */
    private function sanitizeWizardSelectionArray($value, array $allowed): array
    {
        if (! \is_array($value)) {
            return [];
        }

        $sanitized = [];
        foreach ($value as $selection) {
            if (! is_scalar($selection)) {
                continue;
            }

            $sanitized[] = \sanitize_key((string) $selection);
        }

        return \array_values(\array_intersect($sanitized, $allowed));
    }

    /**
     * Check whether an integer answer is within range.
     *
     * @param mixed $value Raw value.
     * @param int   $min   Minimum value.
     * @param int   $max   Maximum value.
     * @return bool
     */
    private function isWizardIntegerInRange($value, int $min, int $max): bool
    {
        if (! \is_scalar($value) || ! preg_match('/^-?\d+$/', (string) $value)) {
            return false;
        }

        $int_value = (int) $value;

        return $int_value >= $min && $int_value <= $max;
    }

    /**
     * Build partial settings from sanitized wizard answers.
     *
     * @param array<string, mixed> $answers Sanitized wizard answers.
     * @return array<string, mixed>
     */
    private function buildSettingsFromAnswers(array $answers): array
    {
        $billing_period_map = [
            'weekly'  => 'week',
            'monthly' => 'month',
            'yearly'  => 'year',
        ];
        $grace_map = [
            'strict'   => ['on_hold' => 1, 'cancel' => 3],
            'standard' => ['on_hold' => 3, 'cancel' => 7],
            'lenient'  => ['on_hold' => 5, 'cancel' => 14],
        ];

        $selected_flexibility = $answers['billing_flexibility'] ?? [];
        $selected_retention    = $answers['retention_offer_types'] ?? [];
        $selected_features     = $answers['additional_features'] ?? [];

        $billing_period = $billing_period_map[$answers['billing_cycle']] ?? $answers['billing_period'];
        $billing_interval = 'custom' === $answers['billing_cycle']
            ? (int) $answers['billing_interval']
            : 1;
        $grace_settings = 'custom' === $answers['grace_period']
            ? [
                'on_hold' => (int) $answers['custom_grace_active_days'],
                'cancel'  => (int) $answers['custom_grace_hold_days'],
            ]
            : ($grace_map[$answers['grace_period']] ?? $grace_map['standard']);
        [$invoice_value, $invoice_unit] = explode('_', $answers['invoice_timing']);
        $plan_switching_mode = 'single' === $answers['plan_structure']
            ? 'disabled'
            : $answers['plan_switching'];
        $retention_enabled = 'yes' === $answers['retention_offers'];

        $settings = [
            'defaults' => [
                'billing_period'   => $billing_period,
                'billing_interval' => $billing_interval,
            ],
            'renewals' => [
                'grace_days_before_on_hold' => $grace_settings['on_hold'],
                'grace_days_before_cancel'  => $grace_settings['cancel'],
                'invoice_before_due_value'  => (int) $invoice_value,
                'invoice_before_due_unit'   => rtrim($invoice_unit, 's') . 's',
                'sync_to_billing_cycle'     => 'yes' === $answers['renewal_sync'],
                'sync_first_charge_mode'    => $answers['renewal_sync_first_charge_mode'],
            ],
            'multiple_subscriptions' => [
                'allow_multiple_in_cart'   => 'one_per_customer' !== $answers['multiple_subscriptions'],
                'one_per_customer'         => 'one_per_customer' === $answers['multiple_subscriptions'],
                'auto_migrate_on_checkout' => 'one_per_customer' === $answers['multiple_subscriptions']
                    ? 'yes' === $answers['auto_migrate']
                    : false,
                'one_per_product'          => 'one_per_product' === $answers['multiple_subscriptions'],
                'allow_mixed_cart'         => 'one_per_customer' === $answers['multiple_subscriptions']
                    ? false
                    : 'yes' === $answers['mixed_cart'],
                'allow_different_cycles'   => 'yes' === $answers['allow_different_cycles'],
            ],
            'checkout' => [
                'one_click_mode'      => $answers['one_click_checkout'],
                'disable_cart_page'   => 'yes' === $answers['disable_cart_page'],
                'non_subscription_button_text' => $answers['non_subscription_button_text'],
            ],
            'button_text' => [
                'add_to_cart' => $answers['add_to_cart_text'],
                'subscription_box' => $answers['subscription_box_button_text'],
            ],
            'customer_portal' => [
                'subscription_list_view' => $answers['subscription_list_view'],
            ],
            'trials' => [
                'require_payment_method' => 'yes' === $answers['offer_trials']
                    ? 'yes' === $answers['trial_require_payment']
                    : true,
                'one_trial_per_customer' => 'yes' === $answers['offer_trials']
                    ? 'yes' === $answers['one_trial_per_customer']
                    : true,
            ],
            'customer_actions' => [
                'allow_cancellation' => 'yes' === $answers['allow_cancellation'],
            ],
            'plan_switching' => [
                'enabled'               => 'disabled' !== $plan_switching_mode,
                'allow_upgrades'        => \in_array($plan_switching_mode, ['all', 'upgrades_downgrades', 'upgrades_only'], true),
                'allow_downgrades'      => \in_array($plan_switching_mode, ['all', 'upgrades_downgrades'], true),
                'allow_crossgrades'     => 'all' === $plan_switching_mode,
                'allow_customer_switch' => 'disabled' !== $plan_switching_mode,
                'proration_type'        => $answers['proration_type'],
            ],
            'cancellation' => [
                'cancel_immediately' => 'immediately' === $answers['cancel_timing'],
                'require_reason'     => 'yes' === $answers['require_cancel_reason'],
            ],
            'refunds' => [
                'cancellation_behavior'  => $answers['refund_policy'],
                'auto_gateway_refund'    => $answers['refund_auto_gateway'],
                'allow_prorated_refunds' => $answers['refund_allow_prorated'],
                'minimum_amount'        => (float) $answers['refund_minimum_amount'],
            ],
            'emails' => $this->buildWizardEmailSettings($answers),
            'skip_renewal' => [
                'enabled'           => \in_array('skip', $selected_flexibility, true),
                'customer_can_skip' => \in_array('skip', $selected_flexibility, true),
                'max_cycles'        => (int) $answers['max_skips'],
                'cutoff_days'       => (int) $answers['skip_cutoff_days'],
            ],
            'pause_subscription' => [
                'enabled'                     => \in_array('pause', $selected_flexibility, true),
                'customer_can_pause'          => \in_array('pause', $selected_flexibility, true),
                'customer_can_resume'         => \in_array('pause', $selected_flexibility, true),
                'max_duration_days'           => (int) $answers['max_pause_days'],
                'max_pauses_per_subscription' => (int) $answers['max_pauses'],
                'access_during_pause'         => 'none',
            ],
            'toolkit' => [
                'login_as_user'     => \in_array('login_as_user', $selected_features, true),
                'hide_admin_bar'    => \in_array('hide_admin_bar', $selected_features, true),
                'restrict_wp_admin' => \in_array('restrict_dashboard', $selected_features, true),
                'wp_admin_redirect' => $answers['dashboard_redirect'],
            ],
        ];

        if (!arraysubs_is_module_enabled('toolkit')) {
            unset($settings['toolkit']);
        }

        if ('custom' === $plan_switching_mode) {
            $saved = get_option('arraysubs_settings', []);
            foreach (['enabled', 'allow_customer_switch', 'allow_upgrades', 'allow_downgrades', 'allow_crossgrades'] as $key) {
                $settings['plan_switching'][$key] = (bool) ($saved['plan_switching'][$key] ?? false);
            }
        }

        if ($this->isWizardFeatureAvailable('early_renew')) {
            $settings['customer_actions']['allow_early_renew'] = $answers['allow_early_renew'];
        }

        if ($this->isWizardFeatureAvailable('subscription_bundle')) {
            $settings['button_text']['subscription_bundle'] = $answers['subscription_bundle_button_text'];
        }

        if ($this->isWizardFeatureAvailable('cart_info_editor')) {
            $settings['cart_info_editor'] = [
                'hide_first_billing_cycle_info' => $answers['hide_first_billing_cycle_info'],
                'hide_shipping_charge_info'    => $answers['hide_shipping_charge_info'],
                'hide_duration_info'           => $answers['hide_duration_info'],
            ];
        }

        if ($this->isWizardFeatureAvailable('cancellation_flow')) {
            $settings['cancellation']['retention_offers_enabled'] = $retention_enabled;
            $settings['cancellation']['retention_offers'] = [
                'discount' => [
                    'enabled'          => $retention_enabled && \in_array('discount', $selected_retention, true),
                    'discount_percent' => (int) $answers['retention_discount_percent'],
                    'discount_cycles'  => (int) $answers['retention_discount_cycles'],
                ],
                'pause' => [
                    'enabled'        => $retention_enabled && \in_array('pause', $selected_retention, true),
                ],
                'downgrade' => [
                    'enabled' => $retention_enabled && \in_array('downgrade', $selected_retention, true),
                ],
                'skip' => [
                    'enabled' => false,
                ],
                'contact_support' => [
                    'enabled' => $retention_enabled && \in_array('contact_support', $selected_retention, true),
                ],
            ];
        }

        if ($this->isWizardFeatureAvailable('store_credit')) {
            $settings['store_credit'] = [
                'auto_apply_to_renewals' => 'yes' === $answers['store_credit_auto_apply'],
                'expiration_days'        => (int) $answers['store_credit_expiration'],
            ];
        }

        if ($this->isWizardFeatureAvailable('feature_manager')) {
            $settings['feature_manager'] = [
                'show_on_product_page' => 'yes' === $answers['feature_manager_product_page'],
            ];
        }

        if ($this->isWizardFeatureAvailable('audit_logging')) {
            $settings['audit_logging'] = [
                'product'  => \in_array('audit_logging', $selected_features, true),
                'coupon'   => \in_array('audit_logging', $selected_features, true),
                'email'    => \in_array('audit_logging', $selected_features, true),
                'settings' => \in_array('audit_logging', $selected_features, true),
            ];
        }

        if ($this->isWizardFeatureAvailable('multi_login')) {
            $settings['toolkit']['multi_login_prevention'] = \in_array('multi_login', $selected_features, true);
            $settings['toolkit']['multi_login_max_sessions'] = (int) $answers['multi_login_max_sessions'];
        }

        return $settings;
    }

    /** Keep existing values unless the wizard changed them; initialize missing values. */
    private function changedWizardSettings(array $patch, array $initial, array $saved): array
    {
        foreach ($patch as $key => $value) {
            if (is_array($value)) {
                $patch[$key] = $this->changedWizardSettings(
                    $value,
                    is_array($initial[$key] ?? null) ? $initial[$key] : [],
                    is_array($saved[$key] ?? null) ? $saved[$key] : []
                );
                if ([] === $patch[$key]) {
                    unset($patch[$key]);
                }
            } elseif (array_key_exists($key, $saved) && $value === ($initial[$key] ?? null)) {
                unset($patch[$key]);
            }
        }
        return $patch;
    }

    /**
     * Build email settings from wizard answers.
     *
     * @param array<string, mixed> $answers Sanitized wizard answers.
     * @return array<string, mixed>
     */
    private function buildWizardEmailSettings(array $answers): array
    {
        $enabled_emails = self::WIZARD_CUSTOMER_EMAILS;

        if ('essential' === $answers['email_level']) {
            $enabled_emails = self::WIZARD_ESSENTIAL_EMAILS;
        } elseif ('minimal' === $answers['email_level']) {
            $enabled_emails = self::WIZARD_MINIMAL_EMAILS;
        } elseif ('custom' === $answers['email_level']) {
            $enabled_emails = $answers['custom_emails'] ?? [];
        }

        $email_settings = [
            'admin_new_subscription'      => \in_array('admin_new_subscription', $answers['admin_emails'] ?? [], true),
            'admin_pending_cancellation'  => \in_array('admin_pending_cancellation', $answers['admin_emails'] ?? [], true),
            'admin_cancelled'             => \in_array('admin_cancelled', $answers['admin_emails'] ?? [], true),
            'admin_payment_failed'        => \in_array('admin_payment_failed', $answers['admin_emails'] ?? [], true),
        ];

        foreach (self::WIZARD_CUSTOMER_EMAILS as $email_key) {
            $email_settings[$email_key] = [
                'enabled' => \in_array($email_key, $enabled_emails, true),
            ];
        }

        $email_settings['renewal_upcoming']['days_before'] = (int) $answers['renewal_reminder_days'];

        return $email_settings;
    }

    /**
     * Sanitize integer within range.
     *
     * @param mixed $value Value to sanitize.
     * @param int   $min   Minimum value.
     * @param int   $max   Maximum value.
     * @return int
     */
    private function sanitizeInt($value, int $min, int $max): int
    {
        if (! is_scalar($value) || ! is_numeric($value)) {
            return $min;
        }

        return max($min, min($max, \absint($value)));
    }

    /**
     * Sanitize enum value.
     *
     * @param mixed         $value   Value to sanitize.
     * @param array<string> $allowed Allowed values.
     * @param string        $default Default value.
     * @return string
     */
    private function sanitizeEnum($value, array $allowed, string $default): string
    {
        if (! is_scalar($value)) {
            return $default;
        }

        $value = \sanitize_text_field((string) $value);

        return \in_array($value, $allowed, true) ? $value : $default;
    }

    /**
     * Preflight WooCommerce email notification settings for import.
     *
     * @param array $options Full imported options.
     * @return array<string, array>|WP_Error Canonical option updates.
     */
    private function prepareWcEmailSettings(array $options)
    {
        if (! array_key_exists('wc_email_settings', $options)) {
            return [];
        }

        if (! is_array($options['wc_email_settings'])) {
            return $this->invalidImportValue('wc_email_settings');
        }

        $allowed_keys = [];
        foreach ($this->getWcEmailIds() as $email_id) {
            $option_key = 'woocommerce_' . $email_id . '_settings';
            $allowed_keys[$option_key] = true;
        }

        $updates = [];
        foreach ($options['wc_email_settings'] as $option_key => $value) {
            if (! is_string($option_key) || ! isset($allowed_keys[$option_key])) {
                return new WP_Error(
                    'invalid_email_option',
                    \esc_html__('The import contains an unknown ArraySubs email option.', 'arraysubs'),
                    ['status' => 400]
                );
            }

            if (! is_array($value)) {
                return $this->invalidImportValue($option_key);
            }

            $updates[$option_key] = $this->sanitizeWcEmailOption($value);
        }

        return $updates;
    }

    /**
     * Sanitize a WooCommerce email option array.
     *
     * @param array $settings Raw email settings.
     * @return array Sanitized values.
     */
    private function sanitizeWcEmailOption(array $settings): array
    {
        $sanitized = [];
        $allowed   = [
            'enabled',
            'subject',
            'heading',
            'additional_content',
            'email_type',
            'recipient',
            'cc',
            'bcc',
            'preheader',
        ];

        foreach ($settings as $key => $value) {
            if (! is_string($key) || ! is_scalar($value)) {
                continue;
            }

            $safe_key = \sanitize_key($key);
            if (! in_array($safe_key, $allowed, true)) {
                continue;
            }

            if ('enabled' === $safe_key) {
                $sanitized[$safe_key] = in_array($value, ['yes', 'no'], true)
                    ? $value
                    : 'yes';
            } elseif ('email_type' === $safe_key) {
                $sanitized[$safe_key] = in_array($value, ['html', 'plain', 'multipart'], true)
                    ? $value
                    : 'html';
            } elseif (in_array($safe_key, ['recipient', 'cc', 'bcc'], true)) {
                $recipients = array_filter(array_map(
                    'sanitize_email',
                    array_map('trim', explode(',', (string) $value))
                ));
                $sanitized[$safe_key] = implode(', ', $recipients);
            } elseif ('additional_content' === $safe_key) {
                $sanitized[$safe_key] = \wp_kses_post((string) $value);
            } elseif ('preheader' === $safe_key) {
                $sanitized[$safe_key] = \wp_html_excerpt(
                    \sanitize_text_field((string) $value),
                    150,
                    ''
                );
            } else {
                $sanitized[$safe_key] = \sanitize_text_field((string) $value);
            }
        }

        return $sanitized;
    }

    /**
     * Sanitize a standalone option using its dedicated sanitizer.
     *
     * @param string $key   Option key.
     * @param array  $value Raw value.
     * @return array|null Sanitized value, or null when the owning sanitizer
     *                    (shipped with ArraySubs Pro) is unavailable.
     */
    private function sanitizeStandaloneOption(string $key, array $value): ?array
    {
        switch ($key) {
            case 'arraysubs_profile_fields_config':
                // Sanitizer ships with ArraySubs Pro (Profile Fields feature).
                return function_exists('arraysubs_sanitize_profile_fields_config')
                    ? arraysubs_sanitize_profile_fields_config($value)
                    : null;

            case 'arraysubs_avatar_settings':
                return $this->sanitizeAvatarSettings($value);

            case 'arraysubs_myaccount_menu_config':
                // Sanitizer ships with ArraySubs Pro (My Account Editor feature).
                return function_exists('arraysubs_sanitize_myaccount_menu_config')
                    ? arraysubs_sanitize_myaccount_menu_config($value)
                    : null;

            case 'arraysubs_feature_templates':
                $controller = '\\ArraySubsPro\\Features\\FeatureManager\\REST\\FeatureController';
                return is_callable([$controller, 'sanitizeTemplatesOption'])
                    ? $controller::sanitizeTemplatesOption($value)
                    : null;

            default:
                return null;
        }
    }

    /**
     * Build the explicit, portable arraysubs_settings export allowlist.
     *
     * @return array<string, mixed>|WP_Error
     */
    private function buildExportMainSettings()
    {
        $source = $this->stripSensitiveData(arraysubs_get_settings());

        // Checkout Builder owns a richer default layout than core should
        // duplicate. Include that canonical active-Pro default even before the
        // editor has written its first option, so importing the section clears
        // a destination's older custom layout instead of silently retaining it.
        $builder_controller = '\\ArraySubsPro\\Features\\CheckoutBuilder\\REST\\BuilderController';
        if (
            $this->isProActive()
            && ! array_key_exists('checkout_builder', $source)
            && is_callable([$builder_controller, 'getDefaultConfig'])
        ) {
            $source['checkout_builder'] = $builder_controller::getDefaultConfig();
        }

        $export = [];

        foreach (self::SETTINGS_KEY_MAP as $setting_keys) {
            foreach ($setting_keys as $setting_key) {
                if (array_key_exists($setting_key, $source)) {
                    $export[$setting_key] = $source[$setting_key];
                }
            }
        }

        foreach (self::SETTINGS_PATH_MAP as $paths) {
            foreach ($paths as $path) {
                $found = false;
                $value = $this->getSettingPath($source, $path, $found);
                if ($found) {
                    $this->setSettingPath($export, $path, $value);
                }
            }
        }

        $sanitized = $this->sanitizeMainSettings($export);
        if (\is_wp_error($sanitized)) {
            return $sanitized;
        }

        if ($this->isProActive()) {
            return $sanitized;
        }

        // Preserve dormant Pro-owned groups when the addon is temporarily
        // inactive. They are skipped during an inactive import and will be
        // canonically validated when Pro is active again.
        foreach (self::PRO_SECTIONS as $section) {
            foreach (self::SETTINGS_KEY_MAP[$section] ?? [] as $setting_key) {
                if (array_key_exists($setting_key, $export) && ! array_key_exists($setting_key, $sanitized)) {
                    $sanitized[$setting_key] = $export[$setting_key];
                }
            }
        }

        if (
            isset($export['members_access'])
            && is_array($export['members_access'])
            && array_key_exists('login_limit_rules', $export['members_access'])
        ) {
            if (! isset($sanitized['members_access']) || ! is_array($sanitized['members_access'])) {
                $sanitized['members_access'] = [];
            }

            $sanitized['members_access']['login_limit_rules'] = $export['members_access']['login_limit_rules'];
        }

        return $sanitized;
    }

    /**
     * Get the exact registered ArraySubs WooCommerce email IDs.
     *
     * The constant is the stable baseline; live discovery and the filter let
     * current/future Pro email classes participate without permitting foreign
     * WooCommerce option names.
     *
     * @return array<string>
     */
    private function getWcEmailIds(): array
    {
        $ids = self::WC_EMAIL_IDS;

        if (function_exists('WC') && WC() && is_callable([WC(), 'mailer'])) {
            try {
                $emails = WC()->mailer()->get_emails();
                foreach ($emails as $email) {
                    if (! is_object($email)) {
                        continue;
                    }

                    $email_id = '';
                    if (isset($email->id) && is_scalar($email->id)) {
                        // WC_Email exposes its identifier as a public property.
                        $email_id = (string) $email->id;
                    } elseif (is_callable([$email, 'get_id'])) {
                        // Retain compatibility with third-party mailer objects
                        // that expose an accessor instead of WC_Email::$id.
                        $email_id = (string) $email->get_id();
                    }

                    if (0 === strpos($email_id, 'arraysubs_')) {
                        $ids[] = $email_id;
                    }
                }
            } catch (\Throwable $throwable) {
                unset($throwable);
            }
        }

        $ids = (array) apply_filters('arraysubs_easy_setup_wc_email_ids', $ids);
        $ids = array_filter(array_map(
            static function ($email_id): string {
                return is_scalar($email_id) ? sanitize_key((string) $email_id) : '';
            },
            $ids
        ), static function (string $email_id): bool {
            return 0 === strpos($email_id, 'arraysubs_');
        });

        return array_values(array_unique($ids));
    }

    /**
     * Build the section manifest from the exact data included in an export.
     *
     * Empty standalone arrays still count as present so they can intentionally
     * clear the corresponding destination configuration.
     *
     * @param array<string, mixed> $options Export options.
     * @return array<string>
     */
    private function getAvailableExportSections(array $options): array
    {
        $main      = is_array($options['arraysubs_settings'] ?? null) ? $options['arraysubs_settings'] : [];
        $available = [];

        foreach (self::ALLOWED_SECTIONS as $section) {
            $complete = true;

            foreach (self::SETTINGS_KEY_MAP[$section] ?? [] as $setting_key) {
                if (! array_key_exists($setting_key, $main)) {
                    $complete = false;
                    break;
                }
            }

            if ($complete) {
                foreach (self::SETTINGS_PATH_MAP[$section] ?? [] as $path) {
                    $path_found = false;
                    $this->getSettingPath($main, $path, $path_found);
                    if (! $path_found) {
                        $complete = false;
                        break;
                    }
                }
            }

            if ($complete) {
                foreach (self::OPTION_KEY_MAP[$section] ?? [] as $option_key) {
                    if (! array_key_exists($option_key, $options)) {
                        $complete = false;
                        break;
                    }
                }
            }

            if ($complete && 'emails' === $section) {
                $wc_email_settings = $options['wc_email_settings'] ?? null;
                if (! is_array($wc_email_settings)) {
                    $complete = false;
                } else {
                    foreach ($this->getWcEmailIds() as $email_id) {
                        if (! array_key_exists('woocommerce_' . $email_id . '_settings', $wc_email_settings)) {
                            $complete = false;
                            break;
                        }
                    }
                }
            }

            if ($complete && ModuleStatesTransfer::SECTION === $section) {
                $complete = is_array($options[ModuleStatesTransfer::OPTION_KEY] ?? null)
                    && ! empty($options[ModuleStatesTransfer::OPTION_KEY]);
            }

            if ($complete) {
                $available[] = $section;
            }
        }

        return $available;
    }

    /**
     * Build export metadata.
     *
     * @param array<string, mixed> $options Export options.
     * @return array<string, mixed>
     */
    private function buildExportMeta(array $options): array
    {
        return [
            'format'         => self::EXPORT_FORMAT,
            'plugin_version' => defined('ARRAYSUBS_VERSION') ? ARRAYSUBS_VERSION : '0.0.0',
            'pro_version'    => defined('ARRAYSUBSPRO_VERSION') ? ARRAYSUBSPRO_VERSION : null,
            'module_version' => self::MODULE_VERSION,
            'sections'       => $this->getAvailableExportSections($options),
            'export_date'    => \current_time('c'),
            'site_url'       => \get_site_url(),
            'php_version'    => phpversion(),
            'wp_version'     => \get_bloginfo('version'),
            'wc_version'     => \defined('WC_VERSION') ? (string) \constant('WC_VERSION') : null,
        ];
    }

    /**
     * Strip sensitive data from settings before export.
     *
     * @param array|mixed $settings Settings array.
     * @return array|mixed
     */
    private function stripSensitiveData($settings)
    {
        if (! is_array($settings)) {
            return $settings;
        }

        foreach (self::SENSITIVE_PATHS as $path) {
            $keys    = explode('.', $path);
            $pointer = &$settings;

            foreach ($keys as $i => $segment) {
                if (! is_array($pointer) || ! array_key_exists($segment, $pointer)) {
                    break;
                }

                if ($i === count($keys) - 1) {
                    unset($pointer[$segment]);
                } else {
                    $pointer = &$pointer[$segment];
                }
            }

            unset($pointer);
        }

        return $settings;
    }

    /**
     * Validate the import payload structure.
     *
     * @param mixed $data     Import data.
     * @param mixed $sections Sections to import.
     * @return true|WP_Error
     */
    private function validateImportPayload($data, $sections)
    {
        if (! is_array($data) || ! isset($data['meta'], $data['options'])) {
            return new WP_Error(
                'invalid_import_data',
                \esc_html__('Import data is missing required structure (meta and options)', 'arraysubs'),
                ['status' => 400]
            );
        }

        if (! is_array($data['meta']) || ! is_array($data['options'])) {
            return new WP_Error(
                'invalid_import_data',
                \esc_html__('Import metadata and options must be objects.', 'arraysubs'),
                ['status' => 400]
            );
        }

        if (! is_array($sections) || empty($sections)) {
            return new WP_Error(
                'invalid_sections',
                \esc_html__('At least one section must be selected for import', 'arraysubs'),
                ['status' => 400]
            );
        }

        foreach ($sections as $section) {
            if (! is_string($section)) {
                return new WP_Error(
                    'invalid_sections',
                    \esc_html__('Every selected section must be a valid section identifier.', 'arraysubs'),
                    ['status' => 400]
                );
            }
        }

        $invalid_sections = array_diff(array_unique($sections), self::ALLOWED_SECTIONS);
        if (! empty($invalid_sections)) {
            return new WP_Error(
                'invalid_sections',
                \esc_html__('One or more selected sections are not allowed', 'arraysubs'),
                ['status' => 400]
            );
        }

        $format         = $data['meta']['format'] ?? null;
        $module_version = $data['meta']['module_version'] ?? null;
        $manifest       = $data['meta']['sections'] ?? null;

        if (self::EXPORT_FORMAT !== $format || self::MODULE_VERSION !== $module_version) {
            return new WP_Error(
                'incompatible_version',
                \esc_html__(
                    'This file uses an unsupported ArraySubs settings format. Export a fresh file with the current plugin version.',
                    'arraysubs'
                ),
                ['status' => 400]
            );
        }

        if (! is_array($manifest) || empty($manifest)) {
            return new WP_Error(
                'invalid_import_manifest',
                \esc_html__('The import file is missing its settings section manifest.', 'arraysubs'),
                ['status' => 400]
            );
        }

        foreach ($manifest as $manifest_section) {
            if (! is_string($manifest_section) || ! in_array($manifest_section, self::ALLOWED_SECTIONS, true)) {
                return new WP_Error(
                    'invalid_import_manifest',
                    \esc_html__('The import file contains an unknown settings section.', 'arraysubs'),
                    ['status' => 400]
                );
            }
        }

        if (! empty(array_diff($sections, $manifest))) {
            return new WP_Error(
                'invalid_sections',
                \esc_html__('A selected section is not present in this export file.', 'arraysubs'),
                ['status' => 400]
            );
        }

        $encoded = \wp_json_encode($data);
        if (false === $encoded || strlen($encoded) > self::MAX_IMPORT_BYTES) {
            return new WP_Error(
                'import_too_large',
                \esc_html__('The settings file is too large to import. The maximum size is 5 MB.', 'arraysubs'),
                ['status' => 413]
            );
        }

        $item_count = 0;
        if (! $this->validateImportComplexity($data, 0, $item_count)) {
            return new WP_Error(
                'import_too_complex',
                \esc_html__('The settings file is too deeply nested or contains too many values.', 'arraysubs'),
                ['status' => 400]
            );
        }

        $allowed_options = [
            'arraysubs_settings',
            'arraysubs_profile_fields_config',
            'arraysubs_avatar_settings',
            'arraysubs_myaccount_menu_config',
            'arraysubs_feature_templates',
            'wc_email_settings',
            ModuleStatesTransfer::OPTION_KEY,
        ];
        if (! empty(array_diff(array_keys($data['options']), $allowed_options))) {
            return new WP_Error(
                'unknown_import_option',
                \esc_html__('The settings file contains an unknown option.', 'arraysubs'),
                ['status' => 400]
            );
        }

        if (! isset($data['options']['arraysubs_settings']) || ! is_array($data['options']['arraysubs_settings'])) {
            return new WP_Error(
                'invalid_import_data',
                \esc_html__('The settings file is missing the ArraySubs settings object.', 'arraysubs'),
                ['status' => 400]
            );
        }

        $allowed_setting_keys = [];
        foreach (self::SETTINGS_KEY_MAP as $setting_keys) {
            $allowed_setting_keys = array_merge($allowed_setting_keys, $setting_keys);
        }
        foreach (self::SETTINGS_PATH_MAP as $paths) {
            foreach ($paths as $path) {
                $allowed_setting_keys[] = explode('.', $path, 2)[0];
            }
        }
        $allowed_setting_keys = array_unique($allowed_setting_keys);
        $main_settings        = $data['options']['arraysubs_settings'];

        if (! empty(array_diff(array_keys($main_settings), $allowed_setting_keys))) {
            return new WP_Error(
                'unknown_setting_group',
                \esc_html__('The settings file contains an unknown ArraySubs settings group.', 'arraysubs'),
                ['status' => 400]
            );
        }

        foreach ($main_settings as $key => $value) {
            if (! is_array($value)) {
                return $this->invalidImportValue((string) $key);
            }
        }

        foreach (self::OPTION_KEY_MAP as $option_keys) {
            foreach ($option_keys as $option_key) {
                if (array_key_exists($option_key, $data['options']) && ! is_array($data['options'][$option_key])) {
                    return $this->invalidImportValue($option_key);
                }
            }
        }

        if (array_key_exists('wc_email_settings', $data['options']) && ! is_array($data['options']['wc_email_settings'])) {
            return $this->invalidImportValue('wc_email_settings');
        }

        $email_validation = $this->prepareWcEmailSettings($data['options']);
        if (\is_wp_error($email_validation)) {
            return $email_validation;
        }

        if (count($manifest) !== count(array_unique($manifest))) {
            return new WP_Error(
                'invalid_import_manifest',
                \esc_html__('The import file contains duplicate settings sections.', 'arraysubs'),
                ['status' => 400]
            );
        }

        $manifest_sections = array_values($manifest);
        $payload_sections  = $this->getAvailableExportSections($data['options']);
        sort($manifest_sections);
        sort($payload_sections);

        if ($manifest_sections !== $payload_sections) {
            return new WP_Error(
                'invalid_import_manifest',
                \esc_html__('The settings section manifest does not match the exported option data.', 'arraysubs'),
                ['status' => 400]
            );
        }

        return true;
    }

    /**
     * Enforce bounded nesting and entry counts for decoded import data.
     *
     * @param mixed $value      Value to inspect.
     * @param int   $depth      Current array depth.
     * @param int   $item_count Running item count.
     * @return bool
     */
    private function validateImportComplexity($value, int $depth, int &$item_count): bool
    {
        if (! is_array($value)) {
            return true;
        }

        if ($depth > self::MAX_IMPORT_DEPTH) {
            return false;
        }

        $item_count += count($value);
        if ($item_count > self::MAX_IMPORT_ITEMS) {
            return false;
        }

        foreach ($value as $child) {
            if (! $this->validateImportComplexity($child, $depth + 1, $item_count)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Sanitize the main settings.
     *
     * Uses the same public sanitizers as each owning settings screen. The
     * result is filtered back to the submitted payload shape so a partial
     * wizard/import patch can never manufacture or overwrite sibling values.
     *
     * @param array $settings Raw settings.
     * @return array|WP_Error
     */
    private function sanitizeMainSettings(array $settings)
    {
        return $this->runSanitizerSafely(
            static function () use ($settings): array {
                $controller = new \ArraySubs\Features\MainAdmin\REST\SettingsController(false);
                $sanitized  = $controller->sanitizeSettings($settings);

                if (isset($settings['members_access']) && is_array($settings['members_access'])) {
                    $members_controller = new \ArraySubs\Features\MembersAccess\REST\RestrictionController(false);
                    $sanitized['members_access'] = $members_controller->sanitizeSettings($settings['members_access']);
                }

                if (isset($settings['member_styling']) && is_array($settings['member_styling'])) {
                    $styling_controller = new \ArraySubs\Features\MemberStyling\REST\StyleController(false);
                    $sanitized['member_styling'] = $styling_controller->sanitizeSettings($settings['member_styling']);
                }

                if (isset($settings['audit_logging']) && is_array($settings['audit_logging'])) {
                    $sanitized['audit_logging'] = [
                        'product'  => ! empty($settings['audit_logging']['product']),
                        'coupon'   => ! empty($settings['audit_logging']['coupon']),
                        'email'    => ! empty($settings['audit_logging']['email']),
                        'settings' => ! empty($settings['audit_logging']['settings']),
                    ];
                }

                return arraysubs_filter_settings_to_payload_shape($sanitized, $settings);
            }
        );
    }

    /**
     * Execute an import sanitizer without leaking PHP warnings or throwables.
     *
     * Sanitizers intentionally accept rich nested configuration. A malformed
     * nested value must become a client error, not a PHP warning or fatal REST
     * response. The previous handler is always restored before returning.
     *
     * @param callable $callback Sanitizer callback.
     * @return mixed|WP_Error Sanitized value or a generic validation error.
     */
    private function runSanitizerSafely(callable $callback)
    {
        $error_levels = E_WARNING
            | E_NOTICE
            | E_USER_WARNING
            | E_USER_NOTICE
            | E_DEPRECATED
            | E_USER_DEPRECATED
            | E_RECOVERABLE_ERROR;

        set_error_handler(
            static function (int $severity, string $message, string $file, int $line): bool {
                if (0 === (error_reporting() & $severity)) {
                    return false;
                }

                throw new \ErrorException($message, 0, $severity, $file, $line);
            },
            $error_levels
        );

        try {
            return $callback();
        } catch (\Throwable $throwable) {
            unset($throwable);

            return new WP_Error(
                'invalid_import_value',
                \esc_html__('The submitted settings contain a malformed value.', 'arraysubs'),
                ['status' => 400]
            );
        } finally {
            restore_error_handler();
        }
    }

    /**
     * Confirm every submitted settings path survived its canonical sanitizer.
     *
     * @param array $raw       Raw settings patch.
     * @param array $sanitized Sanitized settings patch.
     * @return true|WP_Error
     */
    private function validateSanitizedPatch(array $raw, array $sanitized)
    {
        $missing = $this->getUnsupportedSettingsPaths($raw, $sanitized);
        if (empty($missing)) {
            return true;
        }

        $visible_missing = array_slice($missing, 0, 10);
        if (count($missing) > count($visible_missing)) {
            $visible_missing[] = '...';
        }

        return new WP_Error(
            'unsupported_settings_group',
            sprintf(
                /* translators: %s: comma-separated setting paths. */
                \esc_html__('No active sanitizer is available for these settings paths: %s.', 'arraysubs'),
                implode(', ', array_map('sanitize_text_field', $visible_missing))
            ),
            ['status' => 409, 'paths' => array_values($missing)]
        );
    }

    /**
     * Find associative payload paths dropped by a canonical sanitizer.
     *
     * List entries may legitimately be discarded or normalized by their
     * owning sanitizer, so only object-shaped arrays are compared by key.
     *
     * @param array  $raw       Raw settings payload.
     * @param array  $sanitized Sanitized settings payload.
     * @param string $prefix    Dot-notated parent path.
     * @return array<string> Unsupported setting paths.
     */
    private function getUnsupportedSettingsPaths(array $raw, array $sanitized, string $prefix = ''): array
    {
        $missing = [];

        foreach ($raw as $key => $value) {
            $segment = (string) $key;
            $path    = '' === $prefix ? $segment : $prefix . '.' . $segment;

            if (! array_key_exists($key, $sanitized)) {
                $missing[] = $path;
                continue;
            }

            if (! is_array($value) || arraysubs_is_list_array($value)) {
                continue;
            }

            if (! is_array($sanitized[$key])) {
                $missing[] = $path;
                continue;
            }

            $missing = array_merge(
                $missing,
                $this->getUnsupportedSettingsPaths($value, $sanitized[$key], $path)
            );
        }

        return $missing;
    }

    /**
     * Merge two disjoint settings patches.
     *
     * @param array $base  Existing patch.
     * @param array $patch Additional patch.
     * @return array
     */
    private function mergeSettingsPatches(array $base, array $patch): array
    {
        return arraysubs_merge_settings_recursive($base, $patch);
    }

    /**
     * Apply sanitized imported groups/paths to the raw stored settings option.
     *
     * Whole groups are replaced because the user selected that section.
     * Individual paths remain isolated when two sections share a parent group.
     *
     * @param array         $current   Raw currently stored settings.
     * @param array         $sanitized Sanitized import patch.
     * @param array<string> $sections  Successfully prepared sections.
     * @param bool          $pro_active Whether the Pro addon is active.
     * @return array
     */
    private function applyImportedSettingsPatch(
        array $current,
        array $sanitized,
        array $sections,
        bool $pro_active
    ): array
    {
        $next = $current;

        foreach ($sections as $section) {
            foreach (self::SETTINGS_KEY_MAP[$section] ?? [] as $setting_key) {
                if (array_key_exists($setting_key, $sanitized)) {
                    $replacement = $sanitized[$setting_key];

                    if (
                        'members_access' === $setting_key
                        && ! $pro_active
                        && isset($current[$setting_key])
                        && is_array($current[$setting_key])
                        && array_key_exists('login_limit_rules', $current[$setting_key])
                    ) {
                        $replacement['login_limit_rules'] = $current[$setting_key]['login_limit_rules'];
                    }

                    $next[$setting_key] = $replacement;
                }
            }

            foreach (self::SETTINGS_PATH_MAP[$section] ?? [] as $path) {
                $found = false;
                $value = $this->getSettingPath($sanitized, $path, $found);
                if ($found) {
                    $this->setSettingPath($next, $path, $value);
                }
            }
        }

        return $next;
    }

    /**
     * Read a dot-notated setting path while distinguishing missing from null.
     *
     * @param array  $settings Settings array.
     * @param string $path     Dot-notated path.
     * @param bool   $found    Whether the path exists.
     * @return mixed
     */
    private function getSettingPath(array $settings, string $path, bool &$found)
    {
        $value = $settings;
        $found = true;

        foreach (explode('.', $path) as $segment) {
            if (! is_array($value) || ! array_key_exists($segment, $value)) {
                $found = false;
                return null;
            }

            $value = $value[$segment];
        }

        return $value;
    }

    /**
     * Set a dot-notated setting path.
     *
     * @param array  $settings Settings array, passed by reference.
     * @param string $path     Dot-notated path.
     * @param mixed  $value    Value to set.
     * @return void
     */
    private function setSettingPath(array &$settings, string $path, $value): void
    {
        $segments = explode('.', $path);
        $pointer  = &$settings;

        foreach ($segments as $index => $segment) {
            if ($index === count($segments) - 1) {
                $pointer[$segment] = $value;
                break;
            }

            if (! isset($pointer[$segment]) || ! is_array($pointer[$segment])) {
                $pointer[$segment] = [];
            }

            $pointer = &$pointer[$segment];
        }

        unset($pointer);
    }

    /**
     * Persist a fully preflighted import and roll back if an option write fails.
     *
     * @param array                $current_settings Original main settings option.
     * @param array                $next_settings    Next main settings option.
     * @param array<string, array> $option_updates   Sanitized standalone updates.
     * @return array{changed: bool}|WP_Error
     */
    private function persistImportChanges(
        array $current_settings,
        array $next_settings,
        array $option_updates
    ) {
        $next_settings    = arraysubs_migrate_customer_action_settings($next_settings);
        $settings_changed = $current_settings !== $next_settings;
        $snapshots        = [];
        $missing          = new \stdClass();
        $main_previous    = \get_option('arraysubs_settings', $missing);
        $main_snapshot    = [
            'exists' => $missing !== $main_previous,
            'value'  => $main_previous,
        ];

        foreach ($option_updates as $option_key => $value) {
            $previous = \get_option($option_key, $missing);
            $snapshots[$option_key] = [
                'exists' => $missing !== $previous,
                'value'  => $previous,
            ];
        }

        $failed_option = '';
        $active_option = 'arraysubs_settings';
        $changed       = $settings_changed;

        try {
            if ($settings_changed && ! $this->persistOptionValue('arraysubs_settings', $next_settings)) {
                $failed_option = 'arraysubs_settings';
            }

            if ('' === $failed_option) {
                foreach ($option_updates as $option_key => $value) {
                    if ($snapshots[$option_key]['exists'] && $snapshots[$option_key]['value'] === $value) {
                        continue;
                    }

                    $active_option = $option_key;
                    $changed       = true;
                    if (! $this->persistOptionValue($option_key, $value)) {
                        $failed_option = $option_key;
                        break;
                    }
                }
            }
        } catch (\Throwable $throwable) {
            unset($throwable);
            $failed_option = '' !== $failed_option ? $failed_option : $active_option;
        }

        if ('' === $failed_option) {
            if ($settings_changed) {
                arraysubs_dispatch_settings_updated($next_settings, $current_settings);
            }

            return ['changed' => $changed];
        }

        $main_restored    = $this->restoreOptionSnapshot('arraysubs_settings', $main_snapshot);
        $options_restored = $this->restoreOptionSnapshots($snapshots);

        if (! $main_restored || ! $options_restored) {
            return new WP_Error(
                'settings_import_rollback_failed',
                \esc_html__('The settings import failed and previous values could not be fully restored. Review the affected settings before retrying.', 'arraysubs'),
                ['status' => 500, 'option' => $failed_option]
            );
        }

        if ('arraysubs_settings' === $failed_option) {
            return new WP_Error(
                'settings_import_failed',
                \esc_html__('The main ArraySubs settings could not be saved. Previous values were restored.', 'arraysubs'),
                ['status' => 500, 'option' => $failed_option]
            );
        }

        return new WP_Error(
            'settings_import_failed',
            sprintf(
                /* translators: %s: WordPress option name. */
                \esc_html__('The settings import failed while saving %s. Previous values were restored.', 'arraysubs'),
                $failed_option
            ),
            ['status' => 500, 'option' => $failed_option]
        );
    }

    /**
     * Persist an array option and verify the stored value.
     *
     * @param string $option_key Option name.
     * @param array  $value      Sanitized value.
     * @return bool
     */
    private function persistOptionValue(string $option_key, array $value): bool
    {
        $current = \get_option($option_key, null);
        if ($current === $value) {
            return true;
        }

        return (bool) \update_option($option_key, $value)
            && \get_option($option_key, null) === $value;
    }

    /**
     * Restore standalone option values after a failed import write.
     *
     * @param array<string, array{exists: bool, value: mixed}> $snapshots Option snapshots.
     * @return bool Whether every option was restored and verified.
     */
    private function restoreOptionSnapshots(array $snapshots): bool
    {
        $restored = true;

        foreach ($snapshots as $option_key => $snapshot) {
            if (! $this->restoreOptionSnapshot($option_key, $snapshot)) {
                $restored = false;
            }
        }

        return $restored;
    }

    /**
     * Restore and verify one exact option snapshot.
     *
     * @param string                            $option_key Option name.
     * @param array{exists: bool, value: mixed} $snapshot   Original state.
     * @return bool Whether the original state was restored.
     */
    private function restoreOptionSnapshot(string $option_key, array $snapshot): bool
    {
        $missing = new \stdClass();
        $current = \get_option($option_key, $missing);

        if ($snapshot['exists']) {
            if ($missing !== $current && $current === $snapshot['value']) {
                return true;
            }

            \update_option($option_key, $snapshot['value']);

            return \get_option($option_key, $missing) === $snapshot['value'];
        }

        if ($missing === $current) {
            return true;
        }

        \delete_option($option_key);

        return $missing === \get_option($option_key, $missing);
    }

    /**
     * Sanitize avatar settings using the same rules as the save function.
     *
     * @param array $settings Raw avatar settings.
     * @return array
     */
    private function sanitizeAvatarSettings(array $settings): array
    {
        return [
            'enabled'       => ! empty($settings['enabled']),
            'max_file_size' => min(absint($settings['max_file_size'] ?? 2), 100),
        ];
    }

    /**
     * Check that the concrete Pro module behind a wizard option is available.
     *
     * WIZARD_MODULES (store_credit, feature_manager) are the switches
     * themselves and keep class_exists() so they stay offered while off.
     * Features in WIZARD_LIVE_FEATURES require their module to be live.
     *
     * @param string $feature Wizard feature identifier.
     * @return bool
     */
    private function isWizardFeatureAvailable(string $feature): bool
    {
        if (isset(self::WIZARD_LIVE_FEATURES[$feature])) {
            return 1 === arraysubs_has_module(self::WIZARD_LIVE_FEATURES[$feature]);
        }

        if (! $this->isProActive()) {
            return false;
        }

        $classes = [
            'subscription_bundle' => '\\ArraySubsPro\\Features\\SubscriptionBundle\\Services\\Settings',
            'early_renew'          => '\\ArraySubsPro\\Features\\EarlyRenew\\Services\\EarlyRenewManager',
            'cart_info_editor'     => '\\ArraySubsPro\\Features\\CartInfoEditor\\Services\\Hooks',
            'store_credit'         => '\\ArraySubsPro\\Features\\StoreCredit\\REST\\CreditController',
            'feature_manager'      => '\\ArraySubsPro\\Features\\FeatureManager\\REST\\FeatureController',
        ];

        return isset($classes[$feature]) && class_exists($classes[$feature]);
    }

    /**
     * Check whether the pro addon plugin is active.
     *
     * @return bool
     */
    private function isProActive(): bool
    {
        return \defined('ARRAYSUBSPRO_VERSION');
    }
}
