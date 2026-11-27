<?php

/**
 * Settings helper functions
 *
 * @package ArraySubs\Functions
 */

defined('ABSPATH') || exit;

/**
 * Get default settings
 *
 * @return array
 */
function arraysubs_get_default_settings(): array
{
    return apply_filters('arraysubs_default_settings', [
        'defaults' => [
            'billing_period' => 'month',
            'billing_interval' => 1,
        ],
        'button_text' => [
            'add_to_cart' => '',
            'subscription_box' => '',
        ],
        'customer_portal' => [
            'subscription_list_view' => 'cards',
        ],
        'multiple_subscriptions' => [
            'allow_multiple_in_cart' => true,
            'one_per_customer' => false,
            'auto_migrate_on_checkout' => false,
            'one_per_product' => false,
            'allow_mixed_cart' => true,
            'allow_different_cycles' => true,
        ],
        'renewals' => [
            'grace_days_before_on_hold' => 3,
            'grace_days_before_cancel' => 7,
            'invoice_before_due_value' => 6,
            'invoice_before_due_unit' => 'hours',
            'sync_to_billing_cycle' => false,
            'sync_first_charge_mode' => 'prorate',
            // Spread same-moment renewals over N hours using a deterministic
            // per-subscription offset. Displayed renewal dates never change;
            // only the scheduled execution moves. 0 = off. Large stores
            // (20k+ synced subscriptions) should raise this to 18-24.
            'spread_window_hours' => 6,
            // Parallel Action Scheduler runner lanes (1-4). Above 1 the
            // per-minute cron invocations overlap and process concurrently.
            'queue_concurrent_batches' => 2,
            // Rows per batch for the recurring renewal/overdue/trial sweeps.
            'sweep_batch_size' => 50,
        ],
        // Dunning: how a failed automatic renewal is retried. Owned here rather
        // than per gateway because ArraySubs runs the retry engine — Stripe Smart
        // Retries cannot apply, there being no Stripe Invoice object involved.
        'payment_retry' => [
            // Three retries, each delayed by 6h, 12h, 1 day, or 2 days.
            'interval_hours' => [24, 24, 24],
        ],
        // Audit-log settings (consumed by the pro Audits feature; inert
        // without pro, present here so the settings UI has initial values).
        'audits' => [
            'job_log_mode' => 'all',
            'job_log_retention_days' => 30,
        ],
        // Pro-owned features that save through the shared settings store.
        // Keeping their inert defaults here makes the REST settings contract
        // and portable exports complete before a merchant saves each screen.
        'store_credit' => [
            'auto_apply_to_renewals' => true,
            'apply_at_checkout' => false,
            'min_order_amount' => 0,
            'expiration_days' => 0,
            'enable_purchase' => false,
            'min_purchase_amount' => 10,
            'max_purchase_amount' => 500,
            'default_purchase_amount' => 50,
        ],
        'cart_info_editor' => [
            'hide_first_billing_cycle_info' => false,
            'hide_shipping_charge_info' => false,
            'hide_duration_info' => false,
        ],
        'cancellation' => [
            'cancel_immediately' => true,
            'require_reason' => true,
            'reasons' => [
                ['id' => 'too_expensive', 'key' => 'too_expensive', 'label' => 'Too expensive'],
                ['id' => 'not_using', 'key' => 'not_using', 'label' => 'Not using it enough'],
                ['id' => 'found_alternative', 'key' => 'found_alternative', 'label' => 'Found a better alternative'],
                ['id' => 'missing_features', 'key' => 'missing_features', 'label' => 'Missing features I need'],
                ['id' => 'technical_issues', 'key' => 'technical_issues', 'label' => 'Technical issues'],
                ['id' => 'temporary_pause', 'key' => 'temporary_pause', 'label' => 'Just need a temporary break'],
                ['id' => 'other', 'key' => 'other', 'label' => 'Other'],
            ],
            'retention_offers_enabled' => true,
            'retention_offers' => [
                'discount' => [
                    'enabled' => true,
                    'trigger_reasons' => [],
                    'discount_percent' => 20,
                    'discount_cycles' => 3,       // Number of billing cycles discount applies
                    'headline' => '',
                    'description' => '',
                    'min_subscription_age_days' => 0,
                    'min_subscription_value' => 0.0,
                    'max_subscription_value' => 0.0,
                    'min_user_total_value' => 0.0,
                    'max_user_total_value' => 0.0,
                    'min_remaining_days' => 0,
                    'max_remaining_days' => 0,
                ],
                'pause' => [
                    'enabled' => true,
                    'trigger_reasons' => [],
                    'max_pause_days' => 30,
                    'headline' => '',
                    'description' => '',
                    'min_subscription_age_days' => 0,
                    'min_subscription_value' => 0.0,
                    'max_subscription_value' => 0.0,
                    'min_user_total_value' => 0.0,
                    'max_user_total_value' => 0.0,
                    'min_remaining_days' => 0,
                    'max_remaining_days' => 0,
                ],
                'downgrade' => [
                    'enabled' => true,
                    'trigger_reasons' => [],
                    'headline' => '',
                    'description' => '',
                    'min_subscription_age_days' => 0,
                    'min_subscription_value' => 0.0,
                    'max_subscription_value' => 0.0,
                    'min_user_total_value' => 0.0,
                    'max_user_total_value' => 0.0,
                    'min_remaining_days' => 0,
                    'max_remaining_days' => 0,
                ],
                'skip' => [
                    'enabled' => false,
                    'trigger_reasons' => [],
                    'headline' => '',
                    'description' => '',
                    'min_subscription_age_days' => 0,
                    'min_subscription_value' => 0.0,
                    'max_subscription_value' => 0.0,
                    'min_user_total_value' => 0.0,
                    'max_user_total_value' => 0.0,
                    'min_remaining_days' => 0,
                    'max_remaining_days' => 0,
                ],
                'contact_support' => [
                    'enabled' => false,
                    'trigger_reasons' => [],
                    'support_url' => '',
                    'headline' => '',
                    'description' => '',
                    'button_text' => '',
                    'min_subscription_age_days' => 0,
                    'min_subscription_value' => 0.0,
                    'max_subscription_value' => 0.0,
                    'min_user_total_value' => 0.0,
                    'max_user_total_value' => 0.0,
                    'min_remaining_days' => 0,
                    'max_remaining_days' => 0,
                ],
            ],
            'form_builder_enabled' => false,
            'form_config' => [],                  // FormBuilder JSON config for custom cancellation form
        ],
        'plan_switching' => [
            'enabled' => true,
            'allow_upgrades' => true,
            'allow_downgrades' => true,
            'allow_crossgrades' => true,
            'proration_type' => 'prorate_immediately',  // Options: prorate_immediately, apply_at_renewal, no_proration
            'allow_customer_switch' => true,            // Allow customers to initiate switches from portal
            'auto_downgrade_timing' => 'on_expire',     // Options: on_expire, on_cancel, on_trial_expire
        ],
        'proration' => [
            'rounding_method' => 'round',          // Options: round, round_up, round_down
            'switch_fees' => [
                'upgrade' => 0.0,
                'downgrade' => 0.0,
                'crossgrade' => 0.0,
            ],
            'minimum_charge' => 0.0,               // Minimum proration charge amount
        ],
        'refunds' => [
            'cancellation_behavior' => 'immediate',  // Options: immediate, end_of_period, none
            'auto_gateway_refund' => true,           // Attempt automatic refund via payment gateway
            'allow_prorated_refunds' => true,        // Allow prorated refunds on cancellation
            'minimum_amount' => 0.0,                 // Minimum refund amount
        ],
        'feature_manager' => [
            'show_on_product_page' => true,          // Display features on frontend product page
            'show_in_my_account' => true,            // Display features in customer My Account
            'aggregation_mode' => 'per_subscription', // Options: per_subscription, combine, max
            'show_usage_count_in_my_account' => true,
            'show_usage_count_in_admin' => true,
        ],
        'checkout' => [
            'one_click_mode' => 'default',
            'disable_cart_page' => false,
            'non_subscription_button_text' => '',
        ],
        'trials' => [
            'require_payment_method' => true,
            'one_trial_per_customer' => true,
        ],
        'customer_actions' => [
            'allow_cancellation' => true,
            'allow_early_renew' => false,
        ],
        'pause_subscription' => [
            'enabled' => true,
            'max_duration_days' => 30,
            'max_pauses_per_subscription' => 2,
            'min_days_between_pauses' => 30,
            'customer_can_pause' => false,
            'customer_can_resume' => true,
            'require_reason' => false,
            'access_during_pause' => 'none',
        ],
        'skip_renewal' => [
            'enabled' => true,
            'max_cycles' => 3,
            'cutoff_days' => 2,
            'customer_can_skip' => true,
        ],
        'profile_builder' => [
            'custom_profile_fields_enabled' => true,
            'my_account_menu_items_enabled' => true,
        ],
        'emails' => [
            'admin_email' => '',
            'admin_new_subscription' => true,
            'admin_cancelled' => true,
            'admin_pending_cancellation' => true,
            'admin_payment_failed' => true,
            // Max renewal-reminder emails sent per minute. 0 = unlimited.
            // Renewal spread already staggers reminders across the window;
            // this caps the residual per-minute burst for SMTP providers
            // with hard rate limits. Saturated sends are deferred 1-3
            // minutes with jitter, never dropped.
            'renewal_reminder_rate_limit' => 0,
            // These are feature-level gates. Subjects, headings, and message
            // content are owned by each WooCommerce email's settings option.
            'new_subscription' => ['enabled' => true],
            'subscription_on_hold' => ['enabled' => true],
            'subscription_pending_cancellation' => ['enabled' => true],
            'subscription_cancelled' => ['enabled' => true],
            'subscription_expired' => ['enabled' => true],
            'auto_downgrade' => ['enabled' => true],
            'renewal_upcoming' => [
                'enabled' => true,
                'days_before' => 3,
            ],
            'renewal_invoice' => ['enabled' => true],
            'renewal_payment_received' => ['enabled' => true],
            'payment_failed' => ['enabled' => true],
            'retention_discount_accepted' => ['enabled' => true],
            'subscription_reactivated' => ['enabled' => true],
            'trial_started' => ['enabled' => true],
            'trial_converted' => ['enabled' => true],
            'expiring_soon' => [
                'enabled' => true,
                'days_before' => 7,
            ],
            'card_expiring' => ['enabled' => true],
            'renewal_requires_verification' => ['enabled' => true],
            'subscription_skipped' => ['enabled' => true],
            'skip_undone' => ['enabled' => true],
            'subscription_paused' => ['enabled' => true],
            'subscription_resumed' => ['enabled' => true],
        ],
        'automatic_payments' => [
            'allow_auto_renew_toggle' => false,
        ],
        'members_access' => [
            'enabled' => true,
            'default_redirect_url' => '/pricing',
            'default_message' => 'This content is restricted. Please subscribe to access.',
            // Empty uses the built-in message for signed-in visitors without access.
            'default_member_message' => '',
            'cache_compatibility' => true,
            'role_mapping_rules' => [],
            'url_rules' => [],
            'cpt_rules' => [],
            'download_rules' => [],
            'discount_rules' => [],
            'ecommerce_rules' => [],
            'comment_rules' => [],
            'purchase_limit_rules' => [],
            'download_settings' => [
                'protected_directories' => [],
                'serve_via_php' => false,
                'signed_url_expiry' => 3600,
            ],
        ],
        'member_styling' => apply_filters(
            'arraysubs_member_styling_default_settings',
            [
                'enabled' => true,
                'rules'   => [],
            ]
        ),
        'toolkit' => [
            'hide_admin_bar'              => false,
            'restrict_wp_admin'           => false,
            'wp_admin_redirect'           => 'my_account',
            'allowed_roles'               => [],
            'hide_wp_login'               => false,
            'wp_login_redirect'           => 'my_account',
            'login_as_user'               => true,
            'multi_login_prevention'      => false,
            'multi_login_max_sessions'    => 1,
            'multi_login_include_admins'  => false,
        ],
        'audit_logging' => [
            'product'  => true,
            'coupon'   => true,
            'email'    => true,
            'settings' => true,
        ],
        // Declared by the integrations registry. Every integration defaults to
        // off: each changes something consequential the moment it activates —
        // withdrawing course access, creating affiliate commission liabilities,
        // or starting new billing obligations — so none may switch themselves on
        // during an update just because the third-party plugin is installed.
        'integrations' => \ArraySubs\Features\Integrations\Support\Registry::settingsDefaults(),
    ]);
}

/**
 * Sanitize the store's three automatic-payment retry delays.
 *
 * Retry eligibility and hard-decline handling are fixed engine policies, not
 * merchant settings. Keeping only the schedule also removes retired switches
 * from storage, REST responses and portable settings imports/exports.
 *
 * @param mixed $settings Payment retry settings.
 * @return array{interval_hours: array<int, int>}
 */
function arraysubs_sanitize_payment_retry_settings($settings): array
{
    $raw = is_array($settings) ? ($settings['interval_hours'] ?? null) : null;
    $raw = is_array($raw) ? array_values($raw) : [];
    $intervals = [];

    for ($index = 0; $index < 3; $index++) {
        $hours = $raw[$index] ?? null;
        $hours = is_numeric($hours) ? (float) $hours : 0.0;
        $intervals[] = is_finite($hours) && in_array($hours, [6.0, 12.0, 24.0, 48.0], true)
            ? (int) $hours : 24;
    }

    return ['interval_hours' => $intervals];
}

/**
 * Get all settings merged with defaults
 *
 * @return array
 */
function arraysubs_get_settings(): array
{
    $stored = get_option('arraysubs_settings', []);
    $saved = is_array($stored)
        ? arraysubs_migrate_email_settings(arraysubs_migrate_customer_action_settings($stored))
        : [];

    // Legacy 'cart' group migration: older builds stored the mixed-cart and
    // multiple-subscriptions toggles under 'cart', which nothing reads
    // anymore. Map any value into multiple_subscriptions.* when the modern
    // key was never saved, then drop the legacy keys so a stale group can
    // never contradict runtime behavior again.
    if (isset($saved['cart']) && is_array($saved['cart'])) {
        $legacy_map = [
            'allow_mixed_cart'             => 'allow_mixed_cart',
            'allow_multiple_subscriptions' => 'allow_multiple_in_cart',
        ];

        if (isset($saved['multiple_subscriptions']) && !is_array($saved['multiple_subscriptions'])) {
            unset($saved['multiple_subscriptions']);
        }

        foreach ($legacy_map as $legacy_key => $modern_key) {
            if (
                array_key_exists($legacy_key, $saved['cart'])
                && !isset($saved['multiple_subscriptions'][$modern_key])
            ) {
                $saved['multiple_subscriptions'][$modern_key] = (bool) $saved['cart'][$legacy_key];
            }

            unset($saved['cart'][$legacy_key]);
        }

        if (empty($saved['cart'])) {
            unset($saved['cart']);
        }
    }

    // Store Credit, Feature Manager and Checkout Builder are switched on and
    // off on the Modules screen (`modules.*`); drop their retired master
    // switches so a stale value can never reach REST, exports or a reader.
    foreach (['store_credit', 'feature_manager', 'checkout_builder'] as $arraysubs_module_group) {
        if (isset($saved[$arraysubs_module_group]) && is_array($saved[$arraysubs_module_group])) {
            unset($saved[$arraysubs_module_group]['enabled']);
        }
    }
    // Feature Manager's comparison toggle never had a reader; it is retired.
    if (isset($saved['feature_manager']) && is_array($saved['feature_manager'])) {
        unset($saved['feature_manager']['show_comparison']);
    }

    if (array_key_exists('payment_retry', $saved)) {
        $saved['payment_retry'] = arraysubs_sanitize_payment_retry_settings($saved['payment_retry']);
    }

    // Persist one-time shape migrations so retired controls disappear from
    // storage as well as from the merged runtime/REST representation.
    if (is_array($stored) && $saved !== $stored) {
        update_option('arraysubs_settings', $saved);
    }

    $defaults = arraysubs_get_default_settings();
    $settings = arraysubs_merge_settings_recursive($defaults, $saved);

    if (isset($settings['cancellation']['reasons']) && is_array($settings['cancellation']['reasons'])) {
        $settings['cancellation']['reasons'] = arraysubs_normalize_cancellation_reasons($settings['cancellation']['reasons']);
    }

    if (isset($settings['renewals']) && is_array($settings['renewals'])) {
        unset($settings['renewals']['sync_show_at_checkout']);
    }

    if (isset($settings['feature_manager']) && is_array($settings['feature_manager'])) {
        $settings['feature_manager']['aggregation_mode'] = arraysubs_sanitize_feature_manager_aggregation_mode(
            $settings['feature_manager']['aggregation_mode'] ?? 'per_subscription'
        );
    }

    return $settings;
}

/**
 * Move legacy portal/customer action permissions to their current owners.
 *
 * Older builds stored these permissions under Customer Actions or the
 * retired portal group. Preserve the saved choices when a modern value has
 * not been saved yet, then remove every obsolete key so they cannot leak
 * through the settings REST contract or contradict the pause module.
 *
 * @param array $settings Settings to migrate.
 * @return array Migrated settings.
 */
function arraysubs_migrate_customer_action_settings(array $settings): array
{
    $legacy_groups = ['customer_actions', 'portal'];
    $legacy_map = [
        'allow_suspension' => 'customer_can_pause',
        'allow_reactivation' => 'customer_can_resume',
    ];

    foreach ($legacy_map as $legacy_key => $modern_key) {
        foreach ($legacy_groups as $group) {
            if (!isset($settings[$group]) || !is_array($settings[$group]) || !array_key_exists($legacy_key, $settings[$group])) {
                continue;
            }

            if (!isset($settings['pause_subscription']) || !is_array($settings['pause_subscription'])) {
                $settings['pause_subscription'] = [];
            }

            if (!array_key_exists($modern_key, $settings['pause_subscription'])) {
                $settings['pause_subscription'][$modern_key] = (bool) $settings[$group][$legacy_key];
            }

            unset($settings[$group][$legacy_key]);
        }
    }

    if (isset($settings['portal']) && is_array($settings['portal']) && array_key_exists('allow_cancellation', $settings['portal'])) {
        if (!isset($settings['customer_actions']) || !is_array($settings['customer_actions'])) {
            $settings['customer_actions'] = [];
        }

        if (!array_key_exists('allow_cancellation', $settings['customer_actions'])) {
            $settings['customer_actions']['allow_cancellation'] = (bool) $settings['portal']['allow_cancellation'];
        }

        unset($settings['portal']['allow_cancellation']);
    }

    if (isset($settings['portal']) && is_array($settings['portal'])) {
        unset(
            $settings['portal']['menu_title'],
            $settings['portal']['menu_position'],
            $settings['portal']['allow_payment_method_change']
        );

        if (empty($settings['portal'])) {
            unset($settings['portal']);
        }
    }

    return $settings;
}

/**
 * Remove retired email settings from the shared settings option.
 *
 * Email subjects and bodies are configured through WooCommerce's own email
 * options. Keeping duplicate content here made exports ambiguous and allowed
 * stale values to reappear after imports. The retired notification IDs below
 * do not have a registered ArraySubs email class.
 *
 * @param array $settings Settings to migrate.
 * @return array Migrated settings.
 */
function arraysubs_migrate_email_settings(array $settings): array
{
    if (!array_key_exists('emails', $settings)) {
        return $settings;
    }

    if (!is_array($settings['emails'])) {
        unset($settings['emails']);

        return $settings;
    }

    $retired_types = [
        'subscription_activated',
        'trial_ending',
        'plan_switch',
        'credit_added',
        'credit_used',
        'credit_expiring',
        'credit_expired',
    ];

    foreach ($retired_types as $type) {
        unset($settings['emails'][$type]);
    }

    foreach ($settings['emails'] as &$email) {
        if (is_array($email)) {
            unset($email['subject'], $email['body']);
        }
    }
    unset($email);

    return $settings;
}

/**
 * Normalize legacy default cancellation reasons.
 *
 * Older stored defaults missed the temporary pause reason. Preserve custom
 * reason lists, but repair the old untouched six-row default list.
 *
 * @param array $reasons Cancellation reason rows.
 * @return array Normalized reason rows.
 */
function arraysubs_normalize_cancellation_reasons(array $reasons): array
{
    $keys = [];

    foreach ($reasons as $reason) {
        if (is_array($reason) && is_scalar($reason['key'] ?? null) && '' !== (string) $reason['key']) {
            $keys[] = (string) $reason['key'];
        }
    }

    $legacy_default_keys = [
        'too_expensive',
        'not_using',
        'found_alternative',
        'missing_features',
        'technical_issues',
        'other',
    ];

    if ($keys !== $legacy_default_keys || in_array('temporary_pause', $keys, true)) {
        return $reasons;
    }

    $normalized = [];

    foreach ($reasons as $reason) {
        if (is_array($reason) && ($reason['key'] ?? '') === 'other') {
            $normalized[] = [
                'id' => 'temporary_pause',
                'key' => 'temporary_pause',
                'label' => 'Just need a temporary break',
            ];
        }

        $normalized[] = $reason;
    }

    return $normalized;
}

/**
 * Normalize the Feature Manager's public aggregation vocabulary.
 *
 * @param mixed $mode Aggregation mode.
 * @return string
 */
function arraysubs_sanitize_feature_manager_aggregation_mode($mode): string
{
    $mode = is_scalar($mode) ? strtolower(trim(sanitize_text_field((string) $mode))) : '';

    return in_array($mode, ['per_subscription', 'combine', 'max'], true)
        ? $mode
        : 'per_subscription';
}

/**
 * Save settings to database
 *
 * Note: update_option() returns false both on failure AND when the value
 * hasn't changed. We compare before saving so unchanged data is not
 * treated as an error.
 *
 * @param array $settings Settings to save
 * @return bool
 */
function arraysubs_save_settings(array $settings): bool
{
    $settings = arraysubs_migrate_customer_action_settings($settings);
    if (array_key_exists('payment_retry', $settings)) {
        $settings['payment_retry'] = arraysubs_sanitize_payment_retry_settings($settings['payment_retry']);
    }
    $current = get_option('arraysubs_settings', []);

    // If the stored value already matches, nothing to update — not an error.
    if ($current === $settings) {
        ArraySubs::recordSettingsSavedAt();
        return true;
    }

    $saved = update_option('arraysubs_settings', $settings);

    if ($saved) {
        arraysubs_dispatch_settings_updated($settings, is_array($current) ? $current : []);
    }

    return $saved;
}

/**
 * Run the side effects associated with a successfully committed settings write.
 *
 * Keeping these effects separate lets multi-option operations persist and
 * verify every option before observers react to the new main settings value.
 *
 * @param array $settings New settings.
 * @param array $current  Previous settings.
 * @return void
 */
function arraysubs_dispatch_settings_updated(array $settings, array $current): void
{
    $changed_keys  = arraysubs_get_changed_setting_keys($current, $settings);
    $audit_changes = arraysubs_get_changed_setting_audit_entries($current, $settings);

    if (!empty($changed_keys) && function_exists('arraysubs_add_global_note')) {
        $visible_keys = array_slice($changed_keys, 0, 8);
        $summary      = implode(', ', $visible_keys);
        $actor_id     = get_current_user_id();

        if (count($changed_keys) > 8) {
            $summary .= sprintf(
                /* translators: %d: number of additional changed settings keys. */
                __(' and %d more', 'arraysubs'),
                count($changed_keys) - 8
            );
        }

        arraysubs_add_global_note(
            sprintf(
                /* translators: %s: comma-separated changed setting keys. */
                __('Settings updated: %s.', 'arraysubs'),
                esc_html($summary)
            ),
            'private',
            $actor_id > 0 ? $actor_id : 0,
            $audit_changes,
            'settings'
        );
    }

    do_action('arraysubs_settings_updated', $settings, $current, $changed_keys);
}

/**
 * Update a single setting using dot notation.
 *
 * @param string $key   Setting key in dot notation.
 * @param mixed  $value Setting value.
 * @return bool
 */
function arraysubs_update_setting(string $key, $value): bool
{
    $settings = arraysubs_get_settings();
    $keys     = array_filter(explode('.', $key), 'strlen');

    if (empty($keys)) {
        return false;
    }

    $cursor = &$settings;

    foreach ($keys as $index => $segment) {
        if ($index === count($keys) - 1) {
            $cursor[$segment] = $value;
            break;
        }

        if (!isset($cursor[$segment]) || !is_array($cursor[$segment])) {
            $cursor[$segment] = [];
        }

        $cursor = &$cursor[$segment];
    }

    return arraysubs_save_settings($settings);
}

/**
 * Recursively collect changed settings keys.
 *
 * @param array  $old    Previous settings.
 * @param array  $new    New settings.
 * @param string $prefix Current key prefix.
 * @return string[]
 */
function arraysubs_get_changed_setting_keys(array $old, array $new, string $prefix = ''): array
{
    $changed  = [];
    $all_keys = array_unique(array_merge(array_keys($old), array_keys($new)));

    foreach ($all_keys as $key) {
        $path      = $prefix === '' ? (string) $key : $prefix . '.' . $key;
        $old_value = $old[$key] ?? null;
        $new_value = $new[$key] ?? null;

        if (is_array($old_value) && is_array($new_value)) {
            if (arraysubs_is_list_array($old_value) || arraysubs_is_list_array($new_value)) {
                if ($old_value !== $new_value) {
                    $changed[] = $path;
                }

                continue;
            }

            $changed = array_merge(
                $changed,
                arraysubs_get_changed_setting_keys($old_value, $new_value, $path)
            );

            continue;
        }

        if ($old_value !== $new_value) {
            $changed[] = $path;
        }
    }

    return array_values(array_unique($changed));
}

/**
 * Recursively build structured setting audit changes.
 *
 * @param array  $old    Previous settings.
 * @param array  $new    New settings.
 * @param string $prefix Current key prefix.
 * @return array<int, array<string, string>>
 */
function arraysubs_get_changed_setting_audit_entries(array $old, array $new, string $prefix = ''): array
{
    $changes  = [];
    $all_keys = array_unique(array_merge(array_keys($old), array_keys($new)));

    foreach ($all_keys as $key) {
        $path      = $prefix === '' ? (string) $key : $prefix . '.' . $key;
        $old_value = $old[$key] ?? null;
        $new_value = $new[$key] ?? null;

        if (is_array($old_value) && is_array($new_value)) {
            if (arraysubs_is_list_array($old_value) || arraysubs_is_list_array($new_value)) {
                if ($old_value !== $new_value) {
                    $changes[] = arraysubs_create_audit_change_entry(
                        $path,
                        arraysubs_format_audit_value($old_value),
                        arraysubs_format_audit_value($new_value)
                    );
                }

                continue;
            }

            $changes = array_merge(
                $changes,
                arraysubs_get_changed_setting_audit_entries($old_value, $new_value, $path)
            );

            continue;
        }

        if ($old_value !== $new_value) {
            $changes[] = arraysubs_create_audit_change_entry(
                $path,
                arraysubs_format_audit_value($old_value),
                arraysubs_format_audit_value($new_value)
            );
        }
    }

    return $changes;
}

/**
 * Determine whether an array is a sequential list.
 *
 * PHP 8.0 compatibility helper for list-style arrays that should be replaced
 * instead of recursively merged with defaults.
 *
 * @param array $array Array to inspect.
 * @return bool
 */
function arraysubs_is_list_array(array $array): bool
{
    if ([] === $array) {
        return true;
    }

    return array_keys($array) === range(0, count($array) - 1);
}

/**
 * Keep only values whose keys exist in a request payload.
 *
 * Settings sanitizers may expand a partial payload with runtime defaults. Use
 * this before merging a partial save into the raw stored option so untouched
 * defaults do not become persisted configuration.
 *
 * @param array $settings Sanitized settings.
 * @param array $payload  Raw payload that defines the allowed shape.
 * @return array
 */
function arraysubs_filter_settings_to_payload_shape(array $settings, array $payload): array
{
    $filtered = [];

    foreach ($settings as $key => $value) {
        if (!array_key_exists($key, $payload)) {
            continue;
        }

        $payload_value = $payload[$key];

        if (is_array($value) && is_array($payload_value) && !arraysubs_is_list_array($value) && !arraysubs_is_list_array($payload_value)) {
            $filtered[$key] = arraysubs_filter_settings_to_payload_shape($value, $payload_value);
            continue;
        }

        $filtered[$key] = $value;
    }

    return $filtered;
}

/**
 * Deep merge settings with defaults (recursive)
 *
 * @param array $defaults Default values
 * @param array $saved    Saved values
 * @return array Merged array
 */
function arraysubs_merge_settings_recursive(array $defaults, array $saved): array
{
    if (arraysubs_is_list_array($defaults) && arraysubs_is_list_array($saved)) {
        return $saved;
    }

    $result = $defaults;

    foreach ($saved as $key => $value) {
        if (is_array($value) && isset($result[$key]) && is_array($result[$key])) {
            $result[$key] = arraysubs_merge_settings_recursive($result[$key], $value);
        } else {
            $result[$key] = $value;
        }
    }

    return $result;
}

/**
 * Get a specific setting value using dot notation
 *
 * @param string $key     Setting key in dot notation (e.g., 'renewals.grace_days_before_on_hold')
 * @param mixed  $default Default value if setting not found
 * @return mixed
 */
function arraysubs_get_setting(string $key, $default = null)
{
    $settings = arraysubs_get_settings();
    $keys = explode('.', $key);
    $value = $settings;

    foreach ($keys as $k) {
        if (!isset($value[$k])) {
            return $default;
        }
        $value = $value[$k];
    }

    return $value;
}

// =====================================================
// Convenience Functions for Common Settings Access
// =====================================================

/**
 * Get grace days before subscription goes on-hold
 *
 * @return int
 */
function arraysubs_get_grace_days_before_on_hold(): int
{
    return (int) arraysubs_get_setting('renewals.grace_days_before_on_hold', 3);
}

/**
 * Get grace days before subscription is cancelled
 *
 * @return int
 */
function arraysubs_get_grace_days_before_cancel(): int
{
    return (int) arraysubs_get_setting('renewals.grace_days_before_cancel', 7);
}

/**
 * Get hours before due date to generate invoice
 * Converts the value+unit setting to hours
 *
 * @return int Hours before due date
 */
function arraysubs_get_invoice_hours_before_due(): int
{
    $value = (int) arraysubs_get_setting('renewals.invoice_before_due_value', 6);
    $unit = arraysubs_get_setting('renewals.invoice_before_due_unit', 'hours');

    if ($unit === 'days') {
        return $value * 24;
    }

    return $value;
}

/**
 * Get invoice before due raw settings (value and unit)
 *
 * @return array ['value' => int, 'unit' => string]
 */
function arraysubs_get_invoice_before_due_settings(): array
{
    return [
        'value' => (int) arraysubs_get_setting('renewals.invoice_before_due_value', 6),
        'unit' => arraysubs_get_setting('renewals.invoice_before_due_unit', 'hours'),
    ];
}

/**
 * Check if one subscription per customer is enforced
 *
 * @return bool
 */
function arraysubs_is_one_subscription_per_customer(): bool
{
    return (bool) arraysubs_get_setting('multiple_subscriptions.one_per_customer', false);
}

/**
 * Check if checkout should auto-migrate an existing subscription instead of blocking checkout.
 *
 * This setting only takes effect when one subscription per customer is enabled.
 *
 * @return bool
 */
function arraysubs_can_auto_migrate_subscription_on_checkout(): bool
{
    if (!arraysubs_is_one_subscription_per_customer()) {
        return false;
    }

    return (bool) arraysubs_get_setting('multiple_subscriptions.auto_migrate_on_checkout', false);
}

/**
 * Check if one subscription per product per customer is enforced
 *
 * @return bool
 */
function arraysubs_is_one_subscription_per_product(): bool
{
    return (bool) arraysubs_get_setting('multiple_subscriptions.one_per_product', false);
}

/**
 * Get admin email for notifications
 *
 * @return string
 */
function arraysubs_get_admin_email(): string
{
    $email = arraysubs_get_setting('emails.admin_email', '');
    return !empty($email) ? $email : get_option('admin_email');
}

/**
 * Get add to cart button text
 *
 * @return string
 */
function arraysubs_get_add_to_cart_text(): string
{
    $text = arraysubs_get_setting('button_text.add_to_cart', '');
    return !empty($text) ? $text : __('Subscribe Now', 'arraysubs');
}

/**
 * Get the subscription box button text.
 *
 * @return string
 */
function arraysubs_get_subscription_box_button_text(): string
{
    $text = (string) arraysubs_get_setting('button_text.subscription_box', '');
    return $text !== '' ? $text : __('Create Subscription Box', 'arraysubs');
}

/**
 * Check if a customer can pause a subscription.
 *
 * @return bool
 */
function arraysubs_can_customer_pause(): bool
{
    if (!(bool) arraysubs_get_setting('pause_subscription.enabled', false)) {
        return false;
    }

    return (bool) arraysubs_get_setting('pause_subscription.customer_can_pause', false);
}

/**
 * Check if a customer can manually resume a paused subscription.
 *
 * @return bool
 */
function arraysubs_can_customer_resume(): bool
{
    if (!(bool) arraysubs_get_setting('pause_subscription.enabled', false)) {
        return false;
    }

    return (bool) arraysubs_get_setting('pause_subscription.customer_can_resume', true);
}

/**
 * Check whether customers are allowed to renew a subscription early.
 *
 * Store-level gate for the "Allow Early Renew" Customer Actions setting.
 * Whether an individual subscription can actually be renewed early also
 * depends on its gateway — see the
 * `arraysubs_subscription_supports_early_renew` filter, which the pro
 * plugin uses to exclude gateways that own the billing schedule remotely.
 *
 * @return bool
 */
function arraysubs_is_early_renew_allowed(): bool
{
    return (bool) arraysubs_get_setting('customer_actions.allow_early_renew', false);
}

/**
 * Check if customer can change payment method
 *
 * Payment method changes are controlled by gateway capabilities instead of
 * a General Settings toggle. This helper remains for backward compatibility.
 *
 * @return bool
 */
function arraysubs_can_customer_change_payment_method(): bool
{
    return true;
}

/**
 * Check whether custom profile fields are enabled.
 *
 * @return bool
 */
function arraysubs_is_custom_profile_fields_enabled(): bool
{
    return (bool) arraysubs_get_setting('profile_builder.custom_profile_fields_enabled', true);
}

/**
 * Check whether custom My Account menu items are enabled.
 *
 * @return bool
 */
function arraysubs_is_myaccount_menu_items_enabled(): bool
{
    return (bool) arraysubs_get_setting('profile_builder.my_account_menu_items_enabled', true);
}

/**
 * Check if payment method is required for trials
 *
 * @return bool
 */
function arraysubs_trial_requires_payment_method(): bool
{
    return (bool) arraysubs_get_setting('trials.require_payment_method', true);
}

/**
 * Check if one trial per customer is enforced
 *
 * @return bool
 */
function arraysubs_is_one_trial_per_customer(): bool
{
    return (bool) arraysubs_get_setting('trials.one_trial_per_customer', true);
}

/**
 * Get default billing period
 *
 * @return string
 */
function arraysubs_get_default_billing_period(): string
{
    return (string) arraysubs_get_setting('defaults.billing_period', 'month');
}

/**
 * Get default billing interval
 *
 * @return int
 */
function arraysubs_get_default_billing_interval(): int
{
    return (int) arraysubs_get_setting('defaults.billing_interval', 1);
}

/**
 * Get one-click checkout mode.
 *
 * @return string
 */
function arraysubs_get_one_click_checkout_mode(): string
{
    return (string) arraysubs_get_setting('checkout.one_click_mode', 'default');
}

/**
 * Check if one-click checkout is enabled.
 *
 * @return bool
 */
function arraysubs_is_one_click_checkout_enabled(): bool
{
    return arraysubs_get_one_click_checkout_mode() !== 'default';
}

/**
 * Check if one-click checkout is enabled for all items.
 *
 * @return bool
 */
function arraysubs_is_one_click_checkout_for_all_items(): bool
{
    return arraysubs_get_one_click_checkout_mode() === 'all_items';
}

/**
 * Check if the cart page should redirect to checkout.
 *
 * @return bool
 */
function arraysubs_is_cart_page_disabled_for_one_click(): bool
{
    if (!arraysubs_is_one_click_checkout_enabled()) {
        return false;
    }

    return (bool) arraysubs_get_setting('checkout.disable_cart_page', false);
}

/**
 * Get one-click button text for non-subscription items.
 *
 * @return string
 */
function arraysubs_get_one_click_non_subscription_button_text(): string
{
    $text = trim((string) arraysubs_get_setting('checkout.non_subscription_button_text', ''));

    return $text !== '' ? $text : __('Purchase now', 'arraysubs');
}

/**
 * Check whether a product should be treated like a subscription item for checkout behavior.
 *
 * @param int $product_id Product or variation ID.
 * @return bool
 */
function arraysubs_is_subscription_checkout_product(int $product_id): bool
{
    if ($product_id <= 0) {
        return false;
    }

    $is_subscription = function_exists('arraysubs_is_subscription_product')
        && arraysubs_is_subscription_product($product_id);

    /**
     * Filter whether a product should use subscription-style checkout behavior.
     *
     * This allows addon features like store credit purchases to reuse the same
     * one-click checkout rules without duplicating core checkout logic.
     *
     * @param bool $is_subscription Whether the product already qualifies.
     * @param int  $product_id       Product or variation ID.
     */
    return (bool) apply_filters('arraysubs_is_subscription_checkout_product', $is_subscription, $product_id);
}

/**
 * Check whether a product should use one-click checkout behavior.
 *
 * @param int $product_id Product or variation ID.
 * @return bool
 */
function arraysubs_is_one_click_checkout_product(int $product_id): bool
{
    $mode = arraysubs_get_one_click_checkout_mode();

    if ($mode === 'all_items') {
        return $product_id > 0;
    }

    if ($mode !== 'subscription_items') {
        return false;
    }

    return arraysubs_is_subscription_checkout_product($product_id);
}

/**
 * Check if cancellation should be immediate (vs end of billing period)
 *
 * @return bool True for immediate cancellation, false for end of billing period
 */
function arraysubs_cancel_immediately(): bool
{
    return (bool) arraysubs_get_setting('cancellation.cancel_immediately', true);
}

/**
 * Check if cancellation reason is required
 *
 * @return bool
 */
function arraysubs_require_cancel_reason(): bool
{
    return (bool) arraysubs_get_setting('cancellation.require_reason', true);
}

// =====================================================
// Cancellation Flow & Retention Offers Settings
// =====================================================

/**
 * Check if retention offers are enabled
 *
 * Single choke point for retention offers. Offers run only while the Pro
 * Cancellation Flow provider is live (ArraySubs Pro active and licensed, and
 * the cancellation_flow module switched on) and the "Enable Retention Offers"
 * sub-setting is on. Do not call it before Boot records live_boot_classes;
 * every current caller runs at request time.
 *
 * @return bool
 */
function arraysubs_is_retention_offers_enabled(): bool
{
    return 1 === arraysubs_has_module('Features\\CancellationFlow\\')
        && (bool) arraysubs_get_setting('cancellation.retention_offers_enabled', true);
}

/**
 * Get enabled retention offer types
 *
 * @return array Array of enabled offer type IDs
 */
function arraysubs_get_enabled_retention_offers(): array
{
    $offers = arraysubs_get_setting('cancellation.retention_offers', []);
    $enabled = [];

    foreach ($offers as $offer_id => $offer_config) {
        if (isset($offer_config['enabled']) && $offer_config['enabled']) {
            $enabled[] = $offer_id;
        }
    }

    return $enabled;
}

/**
 * Check if customer-initiated plan switching is allowed
 *
 * @return bool
 */
function arraysubs_is_customer_switch_allowed(): bool
{
    if (!arraysubs_get_setting('plan_switching.enabled', true)) {
        return false;
    }
    return (bool) arraysubs_get_setting('plan_switching.allow_customer_switch', true);
}

/**
 * Check if prorated refunds are allowed
 *
 * @return bool
 */
function arraysubs_is_prorated_refund_allowed(): bool
{
    return (bool) arraysubs_get_setting('refunds.allow_prorated_refunds', true);
}

/**
 * Get the normalized Feature Manager aggregation mode.
 *
 * @return string
 */
function arraysubs_get_feature_manager_aggregation_mode(): string
{
    return arraysubs_sanitize_feature_manager_aggregation_mode(
        arraysubs_get_setting('feature_manager.aggregation_mode', 'per_subscription')
    );
}

/**
 * Check whether usage counts should be shown in My Account.
 *
 * @return bool
 */
function arraysubs_show_feature_usage_in_my_account(): bool
{
    return (bool) arraysubs_get_setting('feature_manager.show_usage_count_in_my_account', true);
}

/**
 * Check whether usage counts should be shown in admin feature views.
 *
 * @return bool
 */
function arraysubs_show_feature_usage_in_admin(): bool
{
    return (bool) arraysubs_get_setting('feature_manager.show_usage_count_in_admin', true);
}
