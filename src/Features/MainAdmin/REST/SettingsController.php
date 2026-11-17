<?php

namespace ArraySubs\Features\MainAdmin\REST;

defined('ABSPATH') || exit;

use ArraySubs\Supports\BaseRestController;
use ArraySubs\Supports\Config;
use WP_REST_Request;
use WP_REST_Response;
use WP_Error;

/**
 * Settings REST Controller
 *
 * Handles REST API endpoints for settings management.
 */
class SettingsController extends BaseRestController
{

    /**
     * Constructor.
     */
    public function __construct(bool $register_routes = true)
    {
        if ($register_routes) {
            parent::__construct();
        }
    }

    /**
     * Register REST API routes.
     *
     * @return void
     */
    public function registerRoutes(): void
    {
        // Get settings data
        \register_rest_route(
            $this->namespace,
            '/settings/data',
            [
                'methods' => 'GET',
                'callback' => [$this, 'getData'],
                'permission_callback' => [$this, 'checkAdminPermission'],
            ]
        );

        // Save settings
        \register_rest_route(
            $this->namespace,
            '/settings/save',
            [
                'methods' => 'POST',
                'callback' => [$this, 'saveSettings'],
                'permission_callback' => [$this, 'checkAdminPermission'],
                'args' => [
                    'settings' => [
                        'required' => true,
                        'type' => 'object',
                        'description' => \esc_html__('Settings data to save', 'arraysubs'),
                    ],
                ],
            ]
        );

        // Reset settings to defaults
        \register_rest_route(
            $this->namespace,
            '/settings/reset',
            [
                'methods' => 'POST',
                'callback' => [$this, 'resetSettings'],
                'permission_callback' => [$this, 'checkAdminPermission'],
            ]
        );
    }

    /**
     * Check admin permission for settings endpoints.
     *
     * @return bool
     */
    public function checkAdminPermission(): bool
    {
        return current_user_can('manage_woocommerce') || current_user_can('manage_options');
    }

    /**
     * Get settings data.
     *
     * @return WP_REST_Response|WP_Error
     */
    public function getData()
    {
        $settings = arraysubs_get_settings();

        return arraysubs_rest_response(
            [
                'values' => $settings,
                'settings_last_saved_at' => arraysubs_format_timestamp_local((int) get_option('arraysubs_settings_last_saved_at', 0)),
            ],
            200,
            \esc_html__('Settings retrieved', 'arraysubs')
        );
    }

    /**
     * Save settings.
     *
     * @param WP_REST_Request $request Request object.
     * @return WP_REST_Response|WP_Error
     */
    public function saveSettings(WP_REST_Request $request)
    {
        $settings = $request->get_param('settings');

        if (!is_array($settings)) {
            return arraysubs_rest_response(
                [],
                400,
                \esc_html__('Invalid settings data', 'arraysubs')
            );
        }

        // The shared settings route stays available for other pages. Ignore
        // writes to switched-off modules, preserving their saved settings.
        if (isset($settings['toolkit']) && is_array($settings['toolkit'])) {
            foreach (array_keys($settings['toolkit']) as $key) {
                $module = in_array($key, ['multi_login_prevention', 'multi_login_max_sessions', 'multi_login_include_admins'], true)
                    ? 'member_access' : 'toolkit';
                if (!arraysubs_is_module_enabled($module)) {
                    unset($settings['toolkit'][$key]);
                }
            }
            if (!$settings['toolkit']) {
                unset($settings['toolkit']);
            }
        }

        $sanitized = arraysubs_filter_settings_to_payload_shape(
            $this->sanitizeSettings($settings),
            $settings
        );

        // Merge sanitized partial payload with existing stored settings so
        // saving one page/field does not wipe sibling settings.
        $existing = get_option('arraysubs_settings', []);
        if (is_array($existing)) {
            $sanitized = arraysubs_merge_settings_recursive($existing, $sanitized);
        }

        // NOTE: invoice-lead and spread-window changes are re-anchored by
        // RenewalRespreader, which listens on the arraysubs_settings_updated
        // action fired inside arraysubs_save_settings() — covering this
        // save path AND EasySetup imports uniformly.
        $saved = arraysubs_save_settings($sanitized);

        if (!$saved) {
            return arraysubs_rest_response(
                [],
                500,
                \esc_html__('Failed to save settings', 'arraysubs')
            );
        }

        // Update Config for current request
        Config::add('settings', arraysubs_get_settings());

        return arraysubs_rest_response(
            [
                'values' => arraysubs_get_settings(),
                'settings_last_saved_at' => arraysubs_format_timestamp_local((int) get_option('arraysubs_settings_last_saved_at', 0)),
            ],
            200,
            \esc_html__('Settings saved successfully', 'arraysubs')
        );
    }

    /**
     * Reset settings to defaults.
     *
     * @return WP_REST_Response|WP_Error
     */
    public function resetSettings()
    {
        $defaults = arraysubs_get_default_settings();

        // Module switches are not settings: they change only through
        // arraysubs_update_module_states(), which also drafts or restores
        // module products and flushes rewrite rules. Keep them as they are.
        $stored = get_option('arraysubs_settings', []);
        if (is_array($stored) && is_array($stored['modules'] ?? null)) {
            $defaults['modules'] = $stored['modules'];
        }

        arraysubs_save_settings($defaults);
        Config::add('settings', arraysubs_get_settings());

        return arraysubs_rest_response(
            [
                'values' => $defaults,
                'settings_last_saved_at' => arraysubs_format_timestamp_local((int) get_option('arraysubs_settings_last_saved_at', 0)),
            ],
            200,
            \esc_html__('Settings reset to defaults', 'arraysubs')
        );
    }

    /**
     * Sanitize all settings
     *
     * @param array $settings Settings to sanitize
     * @return array Sanitized settings
     */
    public function sanitizeSettings(array $settings): array
    {
        $sanitized = [];

        // Defaults
        if (isset($settings['defaults']) && is_array($settings['defaults'])) {
            $sanitized['defaults'] = [
                'billing_period' => $this->sanitizeEnum(
                    $settings['defaults']['billing_period'] ?? 'month',
                    ['day', 'week', 'month', 'year', 'lifetime'],
                    'month'
                ),
                'billing_interval' => $this->sanitizeInt($settings['defaults']['billing_interval'] ?? 1, 1, 365),
            ];
        }

        // Button text
        if (isset($settings['button_text']) && is_array($settings['button_text'])) {
            $sanitized['button_text'] = [
                'add_to_cart' => $this->sanitizeText($settings['button_text']['add_to_cart'] ?? ''),
                'subscription_box' => $this->sanitizeText($settings['button_text']['subscription_box'] ?? ''),
            ];
        }

        // Customer portal presentation
        if (isset($settings['customer_portal']) && is_array($settings['customer_portal'])) {
            $sanitized['customer_portal'] = [
                'subscription_list_view' => $this->sanitizeEnum(
                    $settings['customer_portal']['subscription_list_view'] ?? 'cards',
                    ['table', 'cards'],
                    'cards'
                ),
            ];
        }

        // Multiple subscriptions
        if (isset($settings['multiple_subscriptions']) && is_array($settings['multiple_subscriptions'])) {
            $sanitized['multiple_subscriptions'] = [
                'allow_multiple_in_cart' => (bool) ($settings['multiple_subscriptions']['allow_multiple_in_cart'] ?? true),
                'one_per_customer' => (bool) ($settings['multiple_subscriptions']['one_per_customer'] ?? false),
                'auto_migrate_on_checkout' => (bool) ($settings['multiple_subscriptions']['auto_migrate_on_checkout'] ?? false),
                'one_per_product' => (bool) ($settings['multiple_subscriptions']['one_per_product'] ?? false),
                'allow_mixed_cart' => (bool) ($settings['multiple_subscriptions']['allow_mixed_cart'] ?? true),
                'allow_different_cycles' => (bool) ($settings['multiple_subscriptions']['allow_different_cycles'] ?? true),
            ];
        }

        // Renewals
        if (isset($settings['renewals']) && is_array($settings['renewals'])) {
            $unit = $this->sanitizeText($settings['renewals']['invoice_before_due_unit'] ?? 'hours', 'hours');
            $valid_units = ['hours', 'days'];
            $unit = in_array($unit, $valid_units, true) ? $unit : 'hours';
            $sync_first_charge_mode = $this->sanitizeEnum(
                $settings['renewals']['sync_first_charge_mode'] ?? 'prorate',
                ['prorate', 'full'],
                'prorate'
            );

            $sanitized['renewals'] = [
                'grace_days_before_on_hold' => $this->sanitizeInt($settings['renewals']['grace_days_before_on_hold'] ?? 3, 0, 30),
                'grace_days_before_cancel' => $this->sanitizeInt($settings['renewals']['grace_days_before_cancel'] ?? 7, 1, 60),
                'invoice_before_due_value' => $this->sanitizeInt($settings['renewals']['invoice_before_due_value'] ?? 6, 1, 30),
                'invoice_before_due_unit' => $unit,
                'sync_to_billing_cycle' => (bool) ($settings['renewals']['sync_to_billing_cycle'] ?? false),
                'sync_first_charge_mode' => $sync_first_charge_mode,
                // Cap 24: offsets >= 24h would push the charge and the
                // day-granularity reminder onto the next calendar day.
                // Defaults fall back to the CURRENTLY STORED values (not
                // hardcoded) so an EasySetup import of a pre-1.3.0 export —
                // which replaces the whole renewals group and lacks these
                // keys — cannot silently reset a store's tuning. The admin
                // save path is unaffected: filterSanitizedSettingsToPayloadShape
                // drops keys absent from the payload before merge anyway.
                'spread_window_hours' => $this->sanitizeInt(
                    $settings['renewals']['spread_window_hours'] ?? arraysubs_get_setting('renewals.spread_window_hours', 6),
                    0,
                    24
                ),
                'queue_concurrent_batches' => $this->sanitizeInt(
                    $settings['renewals']['queue_concurrent_batches'] ?? arraysubs_get_setting('renewals.queue_concurrent_batches', 2),
                    1,
                    4
                ),
                'sweep_batch_size' => $this->sanitizeInt(
                    $settings['renewals']['sweep_batch_size'] ?? arraysubs_get_setting('renewals.sweep_batch_size', 50),
                    10,
                    500
                ),
            ];
        }

        // Payment retry: eligibility and hard-decline stops are engine policy.
        if (isset($settings['payment_retry']) && is_array($settings['payment_retry'])) {
            $sanitized['payment_retry'] = arraysubs_sanitize_payment_retry_settings($settings['payment_retry']);
        }

        // Automatic Payments
        if (isset($settings['automatic_payments']) && is_array($settings['automatic_payments'])) {
            $sanitized['automatic_payments'] = [
                'allow_auto_renew_toggle' => (bool) ($settings['automatic_payments']['allow_auto_renew_toggle'] ?? false),
            ];
        }

        // Feature Manager
        if (isset($settings['feature_manager']) && is_array($settings['feature_manager'])) {
            $aggregation_mode = $settings['feature_manager']['aggregation_mode'] ?? 'per_subscription';

            $sanitized['feature_manager'] = [
                'show_on_product_page' => (bool) ($settings['feature_manager']['show_on_product_page'] ?? true),
                'show_in_my_account' => (bool) ($settings['feature_manager']['show_in_my_account'] ?? true),
                'aggregation_mode' => arraysubs_sanitize_feature_manager_aggregation_mode(
                    is_scalar($aggregation_mode) ? $aggregation_mode : 'per_subscription'
                ),
                'show_usage_count_in_my_account' => (bool) ($settings['feature_manager']['show_usage_count_in_my_account'] ?? true),
                'show_usage_count_in_admin' => (bool) ($settings['feature_manager']['show_usage_count_in_admin'] ?? true),
            ];
        }

        // Checkout
        if (isset($settings['checkout']) && is_array($settings['checkout'])) {
            $sanitized['checkout'] = [
                'one_click_mode' => $this->sanitizeEnum(
                    $settings['checkout']['one_click_mode'] ?? 'default',
                    ['default', 'subscription_items', 'all_items'],
                    'default'
                ),
                'disable_cart_page' => (bool) ($settings['checkout']['disable_cart_page'] ?? false),
                'non_subscription_button_text' => $this->sanitizeText($settings['checkout']['non_subscription_button_text'] ?? ''),
            ];
        }

        // Trials
        if (isset($settings['trials']) && is_array($settings['trials'])) {
            $sanitized['trials'] = [
                'require_payment_method' => (bool) ($settings['trials']['require_payment_method'] ?? true),
                'one_trial_per_customer' => (bool) ($settings['trials']['one_trial_per_customer'] ?? true),
            ];
        }

        // Customer Actions
        if (isset($settings['customer_actions']) && is_array($settings['customer_actions'])) {
            $sanitized['customer_actions'] = [
                'allow_cancellation' => (bool) ($settings['customer_actions']['allow_cancellation'] ?? true),
                'allow_early_renew' => (bool) ($settings['customer_actions']['allow_early_renew'] ?? false),
            ];
        }

        // Profile Builder
        if (isset($settings['profile_builder']) && is_array($settings['profile_builder'])) {
            $sanitized['profile_builder'] = [
                'custom_profile_fields_enabled' => (bool) ($settings['profile_builder']['custom_profile_fields_enabled'] ?? true),
                'my_account_menu_items_enabled' => (bool) ($settings['profile_builder']['my_account_menu_items_enabled'] ?? true),
            ];
        }

        // Emails
        if (isset($settings['emails']) && is_array($settings['emails'])) {
            $sanitized['emails'] = $this->sanitizeEmailSettings($settings['emails']);
        }

        // Skip Renewal
        if (isset($settings['skip_renewal']) && is_array($settings['skip_renewal'])) {
            $sanitized['skip_renewal'] = [
                'enabled' => (bool) ($settings['skip_renewal']['enabled'] ?? true),
                'max_cycles' => $this->sanitizeInt($settings['skip_renewal']['max_cycles'] ?? 3, 1, 12),
                'cutoff_days' => $this->sanitizeInt($settings['skip_renewal']['cutoff_days'] ?? 2, 0, 30),
                'customer_can_skip' => (bool) ($settings['skip_renewal']['customer_can_skip'] ?? true),
            ];
        }

        // Pause Subscription
        if (isset($settings['pause_subscription']) && is_array($settings['pause_subscription'])) {
            $access_during_pause = $settings['pause_subscription']['access_during_pause'] ?? 'none';

            $sanitized['pause_subscription'] = [
                'enabled' => (bool) ($settings['pause_subscription']['enabled'] ?? true),
                'max_duration_days' => $this->sanitizeInt($settings['pause_subscription']['max_duration_days'] ?? 30, 1, 365),
                'max_pauses_per_subscription' => $this->sanitizeInt($settings['pause_subscription']['max_pauses_per_subscription'] ?? 2, 1, 10),
                'min_days_between_pauses' => $this->sanitizeInt($settings['pause_subscription']['min_days_between_pauses'] ?? 30, 0, 365),
                'customer_can_pause' => (bool) ($settings['pause_subscription']['customer_can_pause'] ?? false),
                'customer_can_resume' => (bool) ($settings['pause_subscription']['customer_can_resume'] ?? true),
                'require_reason' => (bool) ($settings['pause_subscription']['require_reason'] ?? false),
                'access_during_pause' => $this->sanitizeEnum(
                    $access_during_pause,
                    ['none', 'limited', 'full'],
                    'none'
                ),
            ];
        }

        // Store Credit
        if (isset($settings['store_credit']) && is_array($settings['store_credit'])) {
            $sanitized['store_credit'] = [
                'auto_apply_to_renewals' => (bool) ($settings['store_credit']['auto_apply_to_renewals'] ?? true),
                'apply_at_checkout' => (bool) ($settings['store_credit']['apply_at_checkout'] ?? false),
                'min_order_amount' => $this->sanitizeFloat($settings['store_credit']['min_order_amount'] ?? 0, 0, 100000),
                'expiration_days' => $this->sanitizeInt($settings['store_credit']['expiration_days'] ?? 0, 0, 3650),
                'enable_purchase' => (bool) ($settings['store_credit']['enable_purchase'] ?? false),
                'min_purchase_amount' => $this->sanitizeFloat($settings['store_credit']['min_purchase_amount'] ?? 10, 0, 100000),
                'max_purchase_amount' => $this->sanitizeFloat($settings['store_credit']['max_purchase_amount'] ?? 500, 0, 100000),
                'default_purchase_amount' => $this->sanitizeFloat($settings['store_credit']['default_purchase_amount'] ?? 50, 0, 100000),
            ];
        }

        // Cancellation
        if (isset($settings['cancellation']) && is_array($settings['cancellation'])) {
            // Sanitize custom reasons from repeater
            $reasons = [];
            $has_custom_reasons = isset($settings['cancellation']['reasons']) && is_array($settings['cancellation']['reasons']);

            if ($has_custom_reasons) {
                foreach ($settings['cancellation']['reasons'] as $reason) {
                    $reason_key = is_array($reason) && is_scalar($reason['key'] ?? null)
                        ? sanitize_key((string) $reason['key'])
                        : '';
                    $reason_label = is_array($reason) && is_scalar($reason['label'] ?? null)
                        ? sanitize_text_field((string) $reason['label'])
                        : '';

                    if ('' !== $reason_key && '' !== $reason_label) {
                        $reason_id = is_scalar($reason['id'] ?? null)
                            ? sanitize_key((string) $reason['id'])
                            : '';
                        $reasons[] = [
                            'id' => $reason_id,
                            'key' => $reason_key,
                            'label' => $reason_label,
                        ];
                    }
                }
            }

            // Default reasons only when the reasons payload is missing entirely.
            if (!$has_custom_reasons) {
                $reasons = [
                    ['id' => 'too_expensive', 'key' => 'too_expensive', 'label' => __('Too expensive', 'arraysubs')],
                    ['id' => 'not_using', 'key' => 'not_using', 'label' => __('Not using it enough', 'arraysubs')],
                    ['id' => 'found_alternative', 'key' => 'found_alternative', 'label' => __('Found a better alternative', 'arraysubs')],
                    ['id' => 'missing_features', 'key' => 'missing_features', 'label' => __('Missing features I need', 'arraysubs')],
                    ['id' => 'technical_issues', 'key' => 'technical_issues', 'label' => __('Technical issues', 'arraysubs')],
                    ['id' => 'temporary_pause', 'key' => 'temporary_pause', 'label' => __('Just need a temporary break', 'arraysubs')],
                    ['id' => 'other', 'key' => 'other', 'label' => __('Other', 'arraysubs')],
                ];
            }

            if (function_exists('arraysubs_normalize_cancellation_reasons')) {
                $reasons = arraysubs_normalize_cancellation_reasons($reasons);
            }

            $sanitized['cancellation'] = [
                'cancel_immediately' => (bool) ($settings['cancellation']['cancel_immediately'] ?? true),
                'require_reason' => (bool) ($settings['cancellation']['require_reason'] ?? true),
                'reasons' => $reasons,
                'retention_offers_enabled' => (bool) ($settings['cancellation']['retention_offers_enabled'] ?? true),
                'retention_offers' => $this->sanitizeRetentionOffers(
                    is_array($settings['cancellation']['retention_offers'] ?? null)
                        ? $settings['cancellation']['retention_offers']
                        : []
                ),
                'form_builder_enabled' => (bool) ($settings['cancellation']['form_builder_enabled'] ?? false),
                'form_config' => $this->sanitizeCancellationFormConfig($settings['cancellation']['form_config'] ?? []),
            ];
        }

        // Plan Switching
        if (isset($settings['plan_switching']) && is_array($settings['plan_switching'])) {
            $sanitized['plan_switching'] = [
                'enabled' => (bool) ($settings['plan_switching']['enabled'] ?? true),
                'allow_upgrades' => (bool) ($settings['plan_switching']['allow_upgrades'] ?? true),
                'allow_downgrades' => (bool) ($settings['plan_switching']['allow_downgrades'] ?? true),
                'allow_crossgrades' => (bool) ($settings['plan_switching']['allow_crossgrades'] ?? true),
                'allow_customer_switch' => (bool) ($settings['plan_switching']['allow_customer_switch'] ?? true),
                'auto_downgrade_timing' => $this->sanitizeEnum(
                    $settings['plan_switching']['auto_downgrade_timing'] ?? 'on_expire',
                    ['on_expire', 'on_cancel', 'on_trial_expire'],
                    'on_expire'
                ),
                'proration_type' => $this->sanitizeEnum(
                    $settings['plan_switching']['proration_type'] ?? 'prorate_immediately',
                    ['prorate_immediately', 'apply_at_renewal', 'no_proration'],
                    'prorate_immediately'
                ),
            ];
        }

        // Proration
        if (isset($settings['proration']) && is_array($settings['proration'])) {
            $switch_fees = is_array($settings['proration']['switch_fees'] ?? null)
                ? $settings['proration']['switch_fees']
                : [];
            $sanitized['proration'] = [
                'rounding_method' => $this->sanitizeEnum(
                    $settings['proration']['rounding_method'] ?? 'round',
                    ['round', 'round_up', 'round_down'],
                    'round'
                ),
                'minimum_charge' => $this->sanitizeFloat($settings['proration']['minimum_charge'] ?? 0, 0, 1000),
                'switch_fees' => [
                    'upgrade' => $this->sanitizeFloat($switch_fees['upgrade'] ?? 0, 0, 1000),
                    'downgrade' => $this->sanitizeFloat($switch_fees['downgrade'] ?? 0, 0, 1000),
                    'crossgrade' => $this->sanitizeFloat($switch_fees['crossgrade'] ?? 0, 0, 1000),
                ],
            ];
        }

        // Toolkit
        if (isset($settings['toolkit']) && is_array($settings['toolkit'])) {
            $allowed_roles = [];
            if (isset($settings['toolkit']['allowed_roles']) && is_array($settings['toolkit']['allowed_roles'])) {
                foreach ($settings['toolkit']['allowed_roles'] as $role) {
                    if (!is_scalar($role)) {
                        continue;
                    }

                    $role = sanitize_key((string) $role);
                    if ('' !== $role) {
                        $allowed_roles[] = $role;
                    }
                }

                $allowed_roles = array_values(array_unique($allowed_roles));
            }

            $sanitized['toolkit'] = [
                'hide_admin_bar'    => (bool) ($settings['toolkit']['hide_admin_bar'] ?? false),
                'restrict_wp_admin' => (bool) ($settings['toolkit']['restrict_wp_admin'] ?? false),
                'wp_admin_redirect' => $this->sanitizeEnum(
                    $settings['toolkit']['wp_admin_redirect'] ?? 'my_account',
                    ['my_account', 'not_found'],
                    'my_account'
                ),
                'allowed_roles'     => $allowed_roles,
                'hide_wp_login'     => (bool) ($settings['toolkit']['hide_wp_login'] ?? false),
                'wp_login_redirect' => $this->sanitizeEnum(
                    $settings['toolkit']['wp_login_redirect'] ?? 'my_account',
                    ['my_account', 'not_found'],
                    'my_account'
                ),
                'login_as_user'              => (bool) ($settings['toolkit']['login_as_user'] ?? true),
                'multi_login_prevention'     => (bool) ($settings['toolkit']['multi_login_prevention'] ?? false),
                'multi_login_max_sessions'   => $this->sanitizeInt($settings['toolkit']['multi_login_max_sessions'] ?? 1, 1, 100),
                'multi_login_include_admins' => (bool) ($settings['toolkit']['multi_login_include_admins'] ?? false),
            ];
        }

        // Refunds
        if (isset($settings['refunds']) && is_array($settings['refunds'])) {
            $sanitized['refunds'] = [
                'cancellation_behavior' => $this->sanitizeEnum(
                    $settings['refunds']['cancellation_behavior'] ?? 'immediate',
                    ['immediate', 'end_of_period', 'none'],
                    'immediate'
                ),
                'auto_gateway_refund' => (bool) ($settings['refunds']['auto_gateway_refund'] ?? true),
                'allow_prorated_refunds' => (bool) ($settings['refunds']['allow_prorated_refunds'] ?? true),
                'minimum_amount' => $this->sanitizeFloat($settings['refunds']['minimum_amount'] ?? 0, 0, 10000),
            ];
        }

        // Third-party integrations — shape and sanitisation come from the registry.
        if (isset($settings['integrations']) && is_array($settings['integrations'])) {
            $sanitized['integrations'] = \ArraySubs\Features\Integrations\Support\Registry::sanitizeSettings(
                $settings['integrations']
            );
        }

        /**
         * Filter sanitized settings before they are saved.
         *
         * Allows addon plugins to sanitize and persist their own settings
         * sections while reusing the shared core settings controller.
         *
         * @param array              $sanitized Sanitized settings ready to save.
         * @param array              $settings  Raw settings payload from the request.
         * @param SettingsController $controller Current settings controller instance.
         */
        return apply_filters('arraysubs_sanitize_settings', $sanitized, $settings, $this);
    }

    /**
     * Sanitize email settings section
     *
     * @param array $emails Email settings to sanitize
     * @return array Sanitized email settings
     */
    private function sanitizeEmailSettings(array $emails): array
    {
        $sanitized = [
            'admin_email' => is_scalar($emails['admin_email'] ?? null)
                ? sanitize_email((string) $emails['admin_email'])
                : '',
            'admin_new_subscription' => (bool) ($emails['admin_new_subscription'] ?? true),
            'admin_cancelled' => (bool) ($emails['admin_cancelled'] ?? true),
            'admin_pending_cancellation' => (bool) ($emails['admin_pending_cancellation'] ?? true),
            'admin_payment_failed' => (bool) ($emails['admin_payment_failed'] ?? true),
            // Stored-value default (not hardcoded) so imports of exports
            // predating this key cannot silently reset it. 0 = unlimited.
            'renewal_reminder_rate_limit' => $this->sanitizeInt(
                $emails['renewal_reminder_rate_limit'] ?? arraysubs_get_setting('emails.renewal_reminder_rate_limit', 0),
                0,
                5000
            ),
        ];

        $email_types = [
            'new_subscription' => null,
            'subscription_on_hold' => null,
            'subscription_pending_cancellation' => null,
            'subscription_cancelled' => null,
            'subscription_expired' => null,
            'auto_downgrade' => null,
            'renewal_upcoming' => 3,
            'renewal_invoice' => null,
            'renewal_payment_received' => null,
            'payment_failed' => null,
            'retention_discount_accepted' => null,
            'subscription_reactivated' => null,
            'trial_started' => null,
            'trial_converted' => null,
            'expiring_soon' => 7,
            'card_expiring' => null,
            'renewal_requires_verification' => null,
            'subscription_skipped' => null,
            'skip_undone' => null,
            'subscription_paused' => null,
            'subscription_resumed' => null,
        ];

        foreach ($email_types as $type => $days_default) {
            $email = is_array($emails[$type] ?? null) ? $emails[$type] : [];
            $sanitized[$type] = [
                'enabled' => (bool) ($email['enabled'] ?? true),
            ];

            if (null !== $days_default) {
                $max_days = 'expiring_soon' === $type ? 60 : 30;
                $sanitized[$type]['days_before'] = $this->sanitizeInt(
                    $email['days_before'] ?? $days_default,
                    1,
                    $max_days
                );
            }
        }

        return $sanitized;
    }

    /**
     * Sanitize integer within range
     *
     * @param mixed $value Value to sanitize
     * @param int   $min   Minimum value
     * @param int   $max   Maximum value
     * @return int Sanitized integer
     */
    private function sanitizeInt($value, int $min, int $max): int
    {
        if (!is_numeric($value)) {
            return $min;
        }

        $value = (float) $value;
        if (!is_finite($value)) {
            return $min;
        }

        return (int) max($min, min($max, $value));
    }

    /**
     * Sanitize enum value
     *
     * @param mixed  $value   Value to sanitize
     * @param array  $allowed Allowed values
     * @param string $default Default value
     * @return string Sanitized enum value
     */
    private function sanitizeEnum($value, array $allowed, string $default): string
    {
        if (!is_scalar($value)) {
            return $default;
        }

        $value = sanitize_text_field((string) $value);
        return in_array($value, $allowed, true) ? $value : $default;
    }

    /**
     * Sanitize a scalar single-line setting without emitting PHP type warnings.
     *
     * @param mixed  $value   Raw setting value.
     * @param string $default Fallback for arrays, objects, and resources.
     * @return string
     */
    private function sanitizeText($value, string $default = ''): string
    {
        return is_scalar($value) ? sanitize_text_field((string) $value) : $default;
    }

    /**
     * Sanitize a scalar multi-line setting without emitting PHP type warnings.
     *
     * @param mixed $value Raw setting value.
     * @return string
     */
    private function sanitizeTextarea($value): string
    {
        return is_scalar($value) ? sanitize_textarea_field((string) $value) : '';
    }

    /**
     * Sanitize float within range
     *
     * @param mixed $value Value to sanitize
     * @param float $min   Minimum value
     * @param float $max   Maximum value
     * @return float Sanitized float
     */
    private function sanitizeFloat($value, float $min, float $max): float
    {
        if (!is_numeric($value)) {
            return $min;
        }

        $value = (float) $value;
        if (!is_finite($value)) {
            return $min;
        }

        return max($min, min($max, $value));
    }

    /**
     * Sanitize the optional cancellation form-builder configuration.
     *
     * @param mixed $config Form configuration.
     * @return array
     */
    private function sanitizeCancellationFormConfig($config): array
    {
        if (!is_array($config) || empty($config)) {
            return [];
        }

        $raw_layout = $config['layout'] ?? 'single';
        $layout = is_scalar($raw_layout) ? sanitize_key((string) $raw_layout) : 'single';
        $layout = in_array($layout, ['single', 'multi-step'], true) ? $layout : 'single';
        $fields = [];

        foreach ((array) ($config['fields'] ?? []) as $field) {
            if (!is_array($field)) {
                continue;
            }

            $raw_field_id = $field['id'] ?? '';
            $field_id = is_scalar($raw_field_id) ? sanitize_key((string) $raw_field_id) : '';
            if ('' === $field_id) {
                continue;
            }

            $options = [];
            foreach ((array) ($field['options'] ?? []) as $option_key => $option) {
                if (is_scalar($option)) {
                    $safe_option_key = is_int($option_key) ? $option_key : sanitize_key((string) $option_key);
                    if (is_int($safe_option_key) || '' !== $safe_option_key) {
                        $options[$safe_option_key] = sanitize_text_field((string) $option);
                    }
                    continue;
                }

                if (
                    is_array($option)
                    && isset($option['value'])
                    && is_scalar($option['value'])
                ) {
                    $raw_option_label = $option['label'] ?? $option['value'];
                    $options[] = [
                        'value' => sanitize_text_field((string) $option['value']),
                        'label' => is_scalar($raw_option_label)
                            ? sanitize_text_field((string) $raw_option_label)
                            : '',
                    ];
                }
            }

            $show_when = null;
            if (isset($field['show_when']) && is_array($field['show_when'])) {
                $raw_show_field = $field['show_when']['field'] ?? '';
                $raw_show_value = $field['show_when']['value'] ?? '';
                $show_when = [
                    'field' => is_scalar($raw_show_field) ? sanitize_key((string) $raw_show_field) : '',
                    'value' => is_scalar($raw_show_value) ? sanitize_text_field((string) $raw_show_value) : '',
                ];
            }

            $raw_type = $field['type'] ?? 'text';
            $raw_label = $field['label'] ?? '';

            $fields[] = [
                'id' => $field_id,
                'type' => is_scalar($raw_type) ? sanitize_key((string) $raw_type) : 'text',
                'label' => is_scalar($raw_label) ? sanitize_text_field((string) $raw_label) : '',
                'required' => (bool) ($field['required'] ?? false),
                'options' => $options,
                'show_when' => $show_when,
            ];
        }

        return [
            'layout' => $layout,
            'require_reason' => (bool) ($config['require_reason'] ?? false),
            'show_retention_offers' => (bool) ($config['show_retention_offers'] ?? true),
            'fields' => $fields,
        ];
    }

    /**
     * Sanitize retention offers settings
     *
     * @param array $offers Retention offers settings
     * @return array Sanitized retention offers
     */
    private function sanitizeRetentionOffers(array $offers): array
    {
        $discount = is_array($offers['discount'] ?? null) ? $offers['discount'] : [];
        $pause = is_array($offers['pause'] ?? null) ? $offers['pause'] : [];
        $downgrade = is_array($offers['downgrade'] ?? null) ? $offers['downgrade'] : [];
        $skip = is_array($offers['skip'] ?? null) ? $offers['skip'] : [];
        $contact_support = is_array($offers['contact_support'] ?? null) ? $offers['contact_support'] : [];

        // Discount offer
        $sanitized['discount'] = array_merge([
            'enabled' => (bool) ($discount['enabled'] ?? true),
            'trigger_reasons' => $this->sanitizeTriggerReasons($discount),
            'discount_percent' => $this->sanitizeInt($discount['discount_percent'] ?? 20, 1, 100),
            'discount_cycles' => $this->sanitizeInt($discount['discount_cycles'] ?? 3, 1, 12),
            'headline' => $this->sanitizeText($discount['headline'] ?? ''),
            'description' => $this->sanitizeTextarea($discount['description'] ?? ''),
        ], $this->sanitizeRetentionConditions($discount));

        // Pause offer
        $sanitized['pause'] = array_merge([
            'enabled' => (bool) ($pause['enabled'] ?? true),
            'trigger_reasons' => $this->sanitizeTriggerReasons($pause),
            'max_pause_days' => $this->sanitizeInt($pause['max_pause_days'] ?? 30, 7, 90),
            'headline' => $this->sanitizeText($pause['headline'] ?? ''),
            'description' => $this->sanitizeTextarea($pause['description'] ?? ''),
        ], $this->sanitizeRetentionConditions($pause));

        // Downgrade offer
        $sanitized['downgrade'] = array_merge([
            'enabled' => (bool) ($downgrade['enabled'] ?? true),
            'trigger_reasons' => $this->sanitizeTriggerReasons($downgrade),
            'headline' => $this->sanitizeText($downgrade['headline'] ?? ''),
            'description' => $this->sanitizeTextarea($downgrade['description'] ?? ''),
        ], $this->sanitizeRetentionConditions($downgrade));

        // Skip offer
        $sanitized['skip'] = array_merge([
            'enabled' => (bool) ($skip['enabled'] ?? false),
            'trigger_reasons' => $this->sanitizeTriggerReasons($skip),
            'headline' => $this->sanitizeText($skip['headline'] ?? ''),
            'description' => $this->sanitizeTextarea($skip['description'] ?? ''),
        ], $this->sanitizeRetentionConditions($skip));

        // Contact Support offer
        $sanitized['contact_support'] = array_merge([
            'enabled' => (bool) ($contact_support['enabled'] ?? false),
            'trigger_reasons' => $this->sanitizeTriggerReasons($contact_support),
            'support_url' => is_scalar($contact_support['support_url'] ?? null)
                ? esc_url_raw((string) $contact_support['support_url'])
                : '',
            'headline' => $this->sanitizeText($contact_support['headline'] ?? ''),
            'description' => $this->sanitizeTextarea($contact_support['description'] ?? ''),
            'button_text' => $this->sanitizeText($contact_support['button_text'] ?? ''),
        ], $this->sanitizeRetentionConditions($contact_support));

        return $sanitized;
    }

    /**
     * Sanitize a retention offer's cancellation-reason allowlist.
     *
     * @param array $offer Offer settings.
     * @return array<int, string>
     */
    private function sanitizeTriggerReasons(array $offer): array
    {
        $reasons = is_array($offer['trigger_reasons'] ?? null) ? $offer['trigger_reasons'] : [];
        $sanitized = [];

        foreach ($reasons as $reason) {
            if (!is_scalar($reason)) {
                continue;
            }

            $reason = sanitize_key((string) $reason);
            if ('' !== $reason) {
                $sanitized[] = $reason;
            }
        }

        return array_values(array_unique($sanitized));
    }

    /**
     * Sanitize shared retention-offer eligibility conditions.
     *
     * @param array $offer Offer settings.
     * @return array<string, int|float>
     */
    private function sanitizeRetentionConditions(array $offer): array
    {
        return [
            'min_subscription_age_days' => $this->sanitizeNonNegativeInt($offer['min_subscription_age_days'] ?? 0),
            'min_subscription_value' => $this->sanitizeNonNegativeFloat($offer['min_subscription_value'] ?? 0),
            'max_subscription_value' => $this->sanitizeNonNegativeFloat($offer['max_subscription_value'] ?? 0),
            'min_user_total_value' => $this->sanitizeNonNegativeFloat($offer['min_user_total_value'] ?? 0),
            'max_user_total_value' => $this->sanitizeNonNegativeFloat($offer['max_user_total_value'] ?? 0),
            'min_remaining_days' => $this->sanitizeNonNegativeInt($offer['min_remaining_days'] ?? 0),
            'max_remaining_days' => $this->sanitizeNonNegativeInt($offer['max_remaining_days'] ?? 0),
        ];
    }

    /**
     * Sanitize a non-negative integer without coercing arrays or objects.
     *
     * @param mixed $value Raw integer.
     * @return int
     */
    private function sanitizeNonNegativeInt($value): int
    {
        return is_numeric($value) ? absint($value) : 0;
    }

    /**
     * Sanitize an unbounded non-negative amount used by retention eligibility.
     *
     * @param mixed $value Raw amount.
     * @return float
     */
    private function sanitizeNonNegativeFloat($value): float
    {
        if (!is_numeric($value)) {
            return 0.0;
        }

        $value = (float) $value;

        return is_finite($value) && $value >= 0 ? $value : 0.0;
    }
}
