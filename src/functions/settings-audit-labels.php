<?php

/**
 * Settings audit labels.
 *
 * Settings audit entries name each changed `arraysubs_settings` key. These
 * helpers turn a key such as `customer_actions.allow_cancellation` into the
 * label an admin sees on the settings screen ("Customer Actions › Allow
 * Cancellation") and turn stored values into display values ("Yes", "Per
 * Subscription").
 *
 * Module and integration names come from their registries. Other keys use the
 * maps below, which follow the settings screens; a key without an entry is
 * humanized ("min_subscription_value" becomes "Min subscription value").
 *
 * @package ArraySubs\Functions
 */

defined('ABSPATH') || exit;

/**
 * Section labels keyed by setting key prefix.
 *
 * @return array<string, string>
 */
function arraysubs_get_setting_audit_section_labels(): array
{
    $sections = [
        'defaults'                                     => __('Defaults', 'arraysubs'),
        'button_text'                                  => __('Button Text', 'arraysubs'),
        'customer_portal'                              => __('My Account', 'arraysubs'),
        'multiple_subscriptions'                       => __('Multiple Subscriptions', 'arraysubs'),
        'renewals'                                     => __('Renewal Settings', 'arraysubs'),
        'payment_retry'                                => __('Payment Retry', 'arraysubs'),
        'audits'                                       => __('Logging Settings', 'arraysubs'),
        'store_credit'                                 => __('Store Credit', 'arraysubs'),
        'cart_info_editor'                             => __('Cart Info Editor', 'arraysubs'),
        'cancellation'                                 => __('Cancellation', 'arraysubs'),
        'cancellation.retention_offers'                => __('Retention Offers', 'arraysubs'),
        'cancellation.retention_offers.discount'       => __('Discount Offer', 'arraysubs'),
        'cancellation.retention_offers.pause'          => __('Pause Offer', 'arraysubs'),
        'cancellation.retention_offers.skip'           => __('Skip Offer', 'arraysubs'),
        'cancellation.retention_offers.downgrade'      => __('Downgrade Offer', 'arraysubs'),
        'cancellation.retention_offers.contact_support' => __('Contact Support Offer', 'arraysubs'),
        'cancellation.form_config'                     => __('Cancellation Form', 'arraysubs'),
        'plan_switching'                               => __('Plan Switching', 'arraysubs'),
        'proration'                                    => __('Proration', 'arraysubs'),
        'proration.switch_fees'                        => __('Switch Fees', 'arraysubs'),
        'refunds'                                      => __('Refunds', 'arraysubs'),
        'feature_manager'                              => __('Feature Manager', 'arraysubs'),
        'checkout'                                     => __('Checkout', 'arraysubs'),
        'trials'                                       => __('Trials', 'arraysubs'),
        'customer_actions'                             => __('Customer Actions', 'arraysubs'),
        'pause_subscription'                           => __('Pause', 'arraysubs'),
        'skip_renewal'                                 => __('Skip Renewal', 'arraysubs'),
        'profile_builder'                              => __('Profile & My Account', 'arraysubs'),
        'emails'                                       => __('Emails', 'arraysubs'),
        'emails.renewal_upcoming'                      => __('Renewal Reminder', 'arraysubs'),
        'emails.expiring_soon'                         => __('Expiring Soon Reminder', 'arraysubs'),
        'automatic_payments'                           => __('Automatic Payments', 'arraysubs'),
        'members_access'                               => __('Member Access', 'arraysubs'),
        'members_access.download_settings'             => __('Downloads', 'arraysubs'),
        'member_styling'                               => __('Member Styling', 'arraysubs'),
        'toolkit'                                      => __('Toolkit', 'arraysubs'),
        'audit_logging'                                => __('Activity Logging', 'arraysubs'),
        'integrations'                                 => __('Integrations', 'arraysubs'),
        'checkout_builder'                             => __('Checkout Builder', 'arraysubs'),
        'checkout_builder.default'                     => __('Single-Page Layout', 'arraysubs'),
        'checkout_builder.multistep'                   => __('Multi-Step Layout', 'arraysubs'),
        'checkout_builder.multistep.design'            => __('Multi-Step Design', 'arraysubs'),
        'modules'                                      => __('Modules', 'arraysubs'),
    ];

    if (class_exists(\ArraySubs\Features\Integrations\Support\Registry::class)) {
        foreach (\ArraySubs\Features\Integrations\Support\Registry::all() as $id => $integration) {
            $label = is_array($integration) ? (string) ($integration['label'] ?? '') : '';

            if ('' !== $label) {
                $sections['integrations.' . $id] = $label;
            }
        }
    }

    /**
     * Filter the section labels used for settings audit entries.
     *
     * @param array<string, string> $sections Labels keyed by setting key prefix.
     */
    return (array) apply_filters('arraysubs_setting_audit_section_labels', $sections);
}

/**
 * Field labels keyed by full setting key, as shown on the settings screens.
 *
 * @return array<string, string>
 */
function arraysubs_get_setting_audit_field_labels(): array
{
    $fields = [
        'defaults.billing_period'                          => __('Billing Period', 'arraysubs'),
        'defaults.billing_interval'                        => __('Billing Interval', 'arraysubs'),
        'button_text.add_to_cart'                          => __('Subscription Purchase Button Text', 'arraysubs'),
        'button_text.subscription_box'                     => __('Subscription Box Button Text', 'arraysubs'),
        'button_text.subscription_bundle'                  => __('Subscription Bundle Button Text', 'arraysubs'),
        'customer_portal.subscription_list_view'           => __('Subscription List View', 'arraysubs'),
        'multiple_subscriptions.allow_multiple_in_cart'    => __('Allow Multiple Subscriptions in Cart', 'arraysubs'),
        'multiple_subscriptions.one_per_customer'          => __('One Subscription per Customer', 'arraysubs'),
        'multiple_subscriptions.auto_migrate_on_checkout'  => __('Auto Migrate to New Subscription Upon Checkout', 'arraysubs'),
        'multiple_subscriptions.one_per_product'           => __('One Subscription per Product', 'arraysubs'),
        'multiple_subscriptions.allow_mixed_cart'          => __('Allow Mixed Checkout', 'arraysubs'),
        'multiple_subscriptions.allow_different_cycles'    => __('Allow Different Billing Cycles', 'arraysubs'),
        'renewals.grace_days_before_on_hold'               => __('Days Active After Due', 'arraysubs'),
        'renewals.grace_days_before_cancel'                => __('Days On-Hold Before Cancel', 'arraysubs'),
        'renewals.invoice_before_due_value'                => __('Generate Invoice Before Due', 'arraysubs'),
        'renewals.invoice_before_due_unit'                 => __('Generate Invoice Before Due (Unit)', 'arraysubs'),
        'renewals.sync_to_billing_cycle'                   => __('Sync Renewals to Next Billing Cycle', 'arraysubs'),
        'renewals.sync_first_charge_mode'                  => __('First Charge', 'arraysubs'),
        'renewals.spread_window_hours'                     => __('Spread Renewals Over (Hours)', 'arraysubs'),
        'renewals.queue_concurrent_batches'                => __('Parallel Queue Runners', 'arraysubs'),
        'renewals.sweep_batch_size'                        => __('Sweep Batch Size', 'arraysubs'),
        'payment_retry.interval_hours'                     => __('Retry Intervals (Hours)', 'arraysubs'),
        'audits.job_log_mode'                              => __('Scheduled-Job Logging', 'arraysubs'),
        'audits.job_log_retention_days'                    => __('Keep Job Logs For (Days)', 'arraysubs'),
        'store_credit.enabled'                             => __('Enable Store Credit', 'arraysubs'),
        'store_credit.auto_apply_to_renewals'              => __('Auto-Apply to Renewals', 'arraysubs'),
        'store_credit.apply_at_checkout'                   => __('Allow at Checkout', 'arraysubs'),
        'store_credit.min_order_amount'                    => __('Minimum Order Amount', 'arraysubs'),
        'store_credit.expiration_days'                     => __('Expiration Period (Days)', 'arraysubs'),
        'store_credit.enable_purchase'                     => __('Enable Credit Purchases', 'arraysubs'),
        'store_credit.min_purchase_amount'                 => __('Minimum Purchase Amount', 'arraysubs'),
        'store_credit.max_purchase_amount'                 => __('Maximum Purchase Amount', 'arraysubs'),
        'store_credit.default_purchase_amount'             => __('Default Purchase Amount', 'arraysubs'),
        'cart_info_editor.hide_first_billing_cycle_info'   => __('Hide First Billing Cycle Info', 'arraysubs'),
        'cart_info_editor.hide_shipping_charge_info'       => __('Hide Shipping Charge Info', 'arraysubs'),
        'cart_info_editor.hide_duration_info'              => __('Hide Duration Info', 'arraysubs'),
        'cancellation.cancel_immediately'                  => __('Cancel Immediately', 'arraysubs'),
        'cancellation.require_reason'                      => __('Require Cancellation Reason', 'arraysubs'),
        'cancellation.reasons'                             => __('Cancellation Reasons', 'arraysubs'),
        'cancellation.retention_offers_enabled'            => __('Enable Retention Offers', 'arraysubs'),
        'cancellation.form_builder_enabled'                => __('Custom Cancellation Form', 'arraysubs'),
        'cancellation.form_config'                         => __('Cancellation Form', 'arraysubs'),
        'plan_switching.enabled'                           => __('Enable Plan Switching', 'arraysubs'),
        'plan_switching.allow_upgrades'                    => __('Allow Upgrades', 'arraysubs'),
        'plan_switching.allow_downgrades'                  => __('Allow Downgrades', 'arraysubs'),
        'plan_switching.allow_crossgrades'                 => __('Allow Crossgrades (Same Tier)', 'arraysubs'),
        'plan_switching.proration_type'                    => __('Default Proration Type', 'arraysubs'),
        'plan_switching.allow_customer_switch'             => __('Allow Customer-Initiated Switches', 'arraysubs'),
        'plan_switching.auto_downgrade_timing'             => __('Auto-Downgrade Timing', 'arraysubs'),
        'proration.rounding_method'                        => __('Proration Rounding', 'arraysubs'),
        'proration.switch_fees.upgrade'                    => __('Upgrade Fee', 'arraysubs'),
        'proration.switch_fees.downgrade'                  => __('Downgrade Fee', 'arraysubs'),
        'proration.switch_fees.crossgrade'                 => __('Crossgrade Fee', 'arraysubs'),
        'proration.minimum_charge'                         => __('Minimum Proration Charge', 'arraysubs'),
        'refunds.cancellation_behavior'                    => __('Refund on Cancellation', 'arraysubs'),
        'refunds.auto_gateway_refund'                      => __('Automatic Gateway Refund', 'arraysubs'),
        'refunds.allow_prorated_refunds'                   => __('Allow Prorated Refunds', 'arraysubs'),
        'refunds.minimum_amount'                           => __('Minimum Refund Amount', 'arraysubs'),
        'feature_manager.enabled'                          => __('Enable Feature Manager', 'arraysubs'),
        'feature_manager.show_on_product_page'             => __('Show on Product Page', 'arraysubs'),
        'feature_manager.show_in_my_account'               => __('Show in My Account', 'arraysubs'),
        'feature_manager.aggregation_mode'                 => __('Feature Aggregation Mode', 'arraysubs'),
        'feature_manager.show_usage_count_in_my_account'   => __('Show Usage Count in My Account', 'arraysubs'),
        'feature_manager.show_usage_count_in_admin'        => __('Show Usage Count in Admin', 'arraysubs'),
        'feature_manager.my_account_page_title'            => __('My Account Page Title', 'arraysubs'),
        'checkout.one_click_mode'                          => __('One Click Checkout', 'arraysubs'),
        'checkout.disable_cart_page'                       => __('Disable Cart Page', 'arraysubs'),
        'checkout.non_subscription_button_text'            => __('Non-Subscription One-Click Checkout Text', 'arraysubs'),
        'checkout.auto_create_account'                     => __('Create Customer Accounts Automatically', 'arraysubs'),
        'trials.require_payment_method'                    => __('Require Payment Method for Trials', 'arraysubs'),
        'trials.one_trial_per_customer'                    => __('One Trial per Customer', 'arraysubs'),
        'customer_actions.allow_cancellation'              => __('Allow Cancellation', 'arraysubs'),
        'customer_actions.allow_early_renew'               => __('Allow Early Renew', 'arraysubs'),
        'pause_subscription.enabled'                       => __('Enable Pause Subscription', 'arraysubs'),
        'pause_subscription.max_duration_days'             => __('Maximum Pause Duration (Days)', 'arraysubs'),
        'pause_subscription.max_pauses_per_subscription'   => __('Maximum Pauses per Subscription', 'arraysubs'),
        'pause_subscription.min_days_between_pauses'       => __('Cooldown Between Pauses (Days)', 'arraysubs'),
        'pause_subscription.customer_can_pause'            => __('Allow Customers to Pause', 'arraysubs'),
        'pause_subscription.customer_can_resume'           => __('Allow Resume', 'arraysubs'),
        'pause_subscription.require_reason'                => __('Require Pause Reason', 'arraysubs'),
        'pause_subscription.access_during_pause'           => __('Content Access', 'arraysubs'),
        'skip_renewal.enabled'                             => __('Enable Skip Renewal', 'arraysubs'),
        'skip_renewal.max_cycles'                          => __('Maximum Cycles to Skip', 'arraysubs'),
        'skip_renewal.cutoff_days'                         => __('Skip Cutoff (Days)', 'arraysubs'),
        'skip_renewal.customer_can_skip'                   => __('Allow Customers to Skip', 'arraysubs'),
        'profile_builder.custom_profile_fields_enabled'    => __('Custom Profile Fields', 'arraysubs'),
        'profile_builder.my_account_menu_items_enabled'    => __('Custom My Account Menu', 'arraysubs'),
        'emails.renewal_reminder_rate_limit'               => __('Reminder Emails Per Minute', 'arraysubs'),
        'emails.renewal_upcoming.days_before'              => __('Days Before Renewal', 'arraysubs'),
        'emails.expiring_soon.days_before'                 => __('Days Before Expiry', 'arraysubs'),
        'automatic_payments.allow_auto_renew_toggle'       => __('Allow Customers to Turn Off Auto-Renew', 'arraysubs'),
        'members_access.enabled'                           => __('Enable Member Access', 'arraysubs'),
        'members_access.default_redirect_url'              => __('Default Redirect URL', 'arraysubs'),
        'members_access.default_message'                   => __('Default Restriction Message', 'arraysubs'),
        'members_access.default_member_message'            => __('Default Signed-In Message', 'arraysubs'),
        'members_access.cache_compatibility'               => __('Cache Compatibility', 'arraysubs'),
        'members_access.require_login'                     => __('Require Login', 'arraysubs'),
        'members_access.role_mapping_rules'                => __('Role Mapping Rules', 'arraysubs'),
        'members_access.url_rules'                         => __('URL Rules', 'arraysubs'),
        'members_access.cpt_rules'                         => __('Post Type Rules', 'arraysubs'),
        'members_access.download_rules'                    => __('Download Rules', 'arraysubs'),
        'members_access.discount_rules'                    => __('Discount Rules', 'arraysubs'),
        'members_access.ecommerce_rules'                   => __('Shop Access Rules', 'arraysubs'),
        'members_access.comment_rules'                     => __('Comment Rules', 'arraysubs'),
        'members_access.purchase_limit_rules'              => __('Purchase Limit Rules', 'arraysubs'),
        'members_access.login_limit_rules'                 => __('Login Limit Rules', 'arraysubs'),
        'members_access.download_settings.protected_directories' => __('Protected Directories', 'arraysubs'),
        'members_access.download_settings.serve_via_php'   => __('Serve Files Through PHP', 'arraysubs'),
        'members_access.download_settings.signed_url_expiry' => __('Signed Link Lifetime (Seconds)', 'arraysubs'),
        'member_styling.enabled'                           => __('Enable Member Styling', 'arraysubs'),
        'member_styling.rules'                             => __('Styling Rules', 'arraysubs'),
        'toolkit.hide_admin_bar'                           => __('Hide Admin Bar for Non-Admin Users', 'arraysubs'),
        'toolkit.restrict_wp_admin'                        => __('Restrict wp-admin Access', 'arraysubs'),
        'toolkit.wp_admin_redirect'                        => __('Redirect Unauthorized Users To', 'arraysubs'),
        'toolkit.allowed_roles'                            => __('Allowed Roles', 'arraysubs'),
        'toolkit.hide_wp_login'                            => __('Hide WordPress Login Page', 'arraysubs'),
        'toolkit.wp_login_redirect'                        => __('Redirect Login Page To', 'arraysubs'),
        'toolkit.login_as_user'                            => __('Enable Login as User', 'arraysubs'),
        'toolkit.multi_login_prevention'                   => __('Enable Multi-Login Prevention', 'arraysubs'),
        'toolkit.multi_login_max_sessions'                 => __('Default Max Sessions per User', 'arraysubs'),
        'toolkit.multi_login_include_admins'               => __('Apply to Administrators', 'arraysubs'),
        'audit_logging.product'                            => __('Product', 'arraysubs'),
        'audit_logging.coupon'                             => __('Coupon', 'arraysubs'),
        'audit_logging.email'                              => __('Email', 'arraysubs'),
        'audit_logging.settings'                           => __('Settings', 'arraysubs'),
        'checkout_builder.enabled'                         => __('Enable Checkout Builder', 'arraysubs'),
        'checkout_builder.mode'                            => __('Checkout Layout', 'arraysubs'),
        'checkout_builder.copy_to_subscription'            => __('Copy Fields to Subscription', 'arraysubs'),
        'checkout_builder.copy_to_renewal'                 => __('Copy Fields to Renewal Orders', 'arraysubs'),
    ];

    // Retention offers share their field names, so label them once here.
    $offer_fields = [
        'enabled'                   => __('Enabled', 'arraysubs'),
        'headline'                  => __('Headline', 'arraysubs'),
        'description'               => __('Description', 'arraysubs'),
        'button_text'               => __('Button Text', 'arraysubs'),
        'trigger_reasons'           => __('Show for These Reasons', 'arraysubs'),
        'discount_percent'          => __('Discount Percentage', 'arraysubs'),
        'discount_cycles'           => __('Number of Billing Cycles', 'arraysubs'),
        'max_pause_days'            => __('Maximum Pause Duration (Days)', 'arraysubs'),
        'support_url'               => __('Support Hub URL', 'arraysubs'),
        'min_subscription_value'    => __('Minimum Subscription Value', 'arraysubs'),
        'max_subscription_value'    => __('Maximum Subscription Value', 'arraysubs'),
        'min_user_total_value'      => __('Minimum Customer Lifetime Value', 'arraysubs'),
        'max_user_total_value'      => __('Maximum Customer Lifetime Value', 'arraysubs'),
        'min_remaining_days'        => __('Minimum Days Until Renewal', 'arraysubs'),
        'max_remaining_days'        => __('Maximum Days Until Renewal', 'arraysubs'),
        'min_subscription_age_days' => __('Minimum Subscription Age (Days)', 'arraysubs'),
    ];

    foreach (['discount', 'pause', 'skip', 'downgrade', 'contact_support'] as $offer) {
        foreach ($offer_fields as $field => $label) {
            $fields['cancellation.retention_offers.' . $offer . '.' . $field] = $label;
        }
    }

    if (class_exists(\ArraySubs\Features\Modules\Support\Registry::class)) {
        foreach (\ArraySubs\Features\Modules\Support\Registry::all() as $id => $module) {
            $title = is_array($module) ? (string) ($module['title'] ?? '') : '';

            if ('' !== $title) {
                $fields['modules.' . $id] = $title;
            }
        }
    }

    /**
     * Filter the field labels used for settings audit entries.
     *
     * @param array<string, string> $fields Labels keyed by full setting key.
     */
    return (array) apply_filters('arraysubs_setting_audit_field_labels', $fields);
}

/**
 * Display labels for stored choice values, keyed by setting key and value.
 *
 * @return array<string, array<string, string>>
 */
function arraysubs_get_setting_audit_value_labels(): array
{
    $values = [
        'customer_portal.subscription_list_view' => [
            'cards' => __('Insightful Cards', 'arraysubs'),
            'table' => __('Compact Table', 'arraysubs'),
        ],
        'renewals.invoice_before_due_unit' => [
            'hours' => __('Hours', 'arraysubs'),
            'days'  => __('Days', 'arraysubs'),
        ],
        'renewals.sync_first_charge_mode' => [
            'prorate' => __('Prorate until the synced renewal date', 'arraysubs'),
            'full'    => __('Charge the full recurring amount', 'arraysubs'),
        ],
        'audits.job_log_mode' => [
            'all'      => __('Log every execution', 'arraysubs'),
            'failures' => __('Log failures only', 'arraysubs'),
            'off'      => __('Off', 'arraysubs'),
        ],
        'plan_switching.proration_type' => [
            'prorate_immediately' => __('Prorate Immediately', 'arraysubs'),
            'apply_at_renewal'    => __('Apply at Next Renewal', 'arraysubs'),
            'no_proration'        => __('No Proration', 'arraysubs'),
        ],
        'plan_switching.auto_downgrade_timing' => [
            'on_expire'       => __('On Expiration', 'arraysubs'),
            'on_cancel'       => __('On Cancellation', 'arraysubs'),
            'on_trial_expire' => __('On Trial Expiry', 'arraysubs'),
        ],
        'proration.rounding_method' => [
            'round'      => __('Round to nearest cent', 'arraysubs'),
            'round_up'   => __('Round up', 'arraysubs'),
            'round_down' => __('Round down', 'arraysubs'),
        ],
        'refunds.cancellation_behavior' => [
            'immediate'     => __('Allow Immediate Refund', 'arraysubs'),
            'end_of_period' => __('Refund at End of Period', 'arraysubs'),
            'none'          => __('No Automatic Refund', 'arraysubs'),
        ],
        'feature_manager.aggregation_mode' => [
            'per_subscription' => __('Per Subscription', 'arraysubs'),
            'combine'          => __('Combine', 'arraysubs'),
            'max'              => __('Highest value', 'arraysubs'),
        ],
        'checkout.one_click_mode' => [
            'default'            => __('Default', 'arraysubs'),
            'subscription_items' => __('Enabled for subscription items', 'arraysubs'),
            'all_items'          => __('Enabled for all items', 'arraysubs'),
        ],
        'pause_subscription.access_during_pause' => [
            'none'    => __('No access (fully restricted)', 'arraysubs'),
            'limited' => __('Limited access (view-only)', 'arraysubs'),
            'full'    => __('Full access (same as active)', 'arraysubs'),
        ],
    ];

    /**
     * Filter the value labels used for settings audit entries.
     *
     * @param array<string, array<string, string>> $values Labels keyed by setting key, then stored value.
     */
    return (array) apply_filters('arraysubs_setting_audit_value_labels', $values);
}

/**
 * Turn a setting key segment into words ("allow_early_renew" becomes "Allow early renew").
 *
 * @param string $segment Key segment.
 * @return string
 */
function arraysubs_humanize_setting_key_segment(string $segment): string
{
    $words = trim(str_replace(['_', '-'], ' ', $segment));

    return '' !== $words ? ucfirst($words) : $segment;
}

/**
 * Get the admin label for a changed setting key.
 *
 * The label is the screen section, the sub-section when the key has one, and
 * the field: "Customer Actions › Allow Cancellation", "Cancellation ›
 * Discount Offer › Headline".
 *
 * @param string $key Setting key in dot notation.
 * @return string
 */
function arraysubs_get_setting_audit_label(string $key): string
{
    static $cache    = [];
    static $sections = null;
    static $fields   = null;

    if (isset($cache[$key])) {
        return $cache[$key];
    }

    $segments = array_values(array_filter(explode('.', $key), 'strlen'));

    if (empty($segments)) {
        return $key;
    }

    // Labels are translated and registries build lazily; before `init` use plain words.
    if (! did_action('init')) {
        return implode(' › ', array_map('arraysubs_humanize_setting_key_segment', $segments));
    }

    $sections ??= arraysubs_get_setting_audit_section_labels();
    $fields   ??= arraysubs_get_setting_audit_field_labels();
    $top      = $segments[0];
    $parts    = [$sections[$top] ?? arraysubs_humanize_setting_key_segment($top)];

    // Deepest labelled sub-section below the top section, if any.
    $field_start = 1;
    for ($depth = count($segments) - 1; $depth > 1; $depth--) {
        $prefix = implode('.', array_slice($segments, 0, $depth));

        if (isset($sections[$prefix])) {
            $parts[]     = $sections[$prefix];
            $field_start = $depth;
            break;
        }
    }

    if (count($segments) > 1) {
        if (isset($fields[$key])) {
            $parts[] = $fields[$key];
        } elseif (isset($sections[$key])) {
            $parts[] = $sections[$key];
        } else {
            $parts[] = implode(
                ' › ',
                array_map('arraysubs_humanize_setting_key_segment', array_slice($segments, $field_start))
            );
        }
    }

    $cache[$key] = implode(' › ', $parts);

    return $cache[$key];
}

/**
 * Format a stored setting value for a settings audit entry.
 *
 * @param string $key   Setting key in dot notation.
 * @param mixed  $value Stored value.
 * @return string
 */
function arraysubs_format_setting_audit_value(string $key, $value): string
{
    $value_labels = did_action('init') ? (arraysubs_get_setting_audit_value_labels()[$key] ?? []) : [];

    if (is_scalar($value) && ! is_bool($value) && isset($value_labels[(string) $value])) {
        return $value_labels[(string) $value];
    }

    if (is_array($value) && arraysubs_is_list_array($value) && [] !== $value) {
        $is_scalar_list = ! in_array(false, array_map('is_scalar', $value), true);

        if ($is_scalar_list) {
            $is_reason_list = str_ends_with($key, '.trigger_reasons') && function_exists('arraysubs_get_cancellation_reason_label');
            $items          = [];

            foreach ($value as $item) {
                $item = (string) $item;

                if (isset($value_labels[$item])) {
                    $items[] = $value_labels[$item];
                } elseif ($is_reason_list) {
                    $items[] = arraysubs_get_cancellation_reason_label($item);
                } else {
                    $items[] = $item;
                }
            }

            return implode(', ', $items);
        }

        // Lists of labelled items, such as cancellation reasons, read best by
        // their labels rather than as raw JSON with internal IDs.
        $item_labels = arraysubs_get_setting_audit_item_labels($value);

        if (null !== $item_labels) {
            return implode(', ', $item_labels);
        }
    }

    return arraysubs_format_audit_value($value);
}

/**
 * Get the display labels of a list of setting items.
 *
 * @param array $items List of setting items.
 * @return string[]|null Labels, or null when any item has no label.
 */
function arraysubs_get_setting_audit_item_labels(array $items): ?array
{
    $labels = [];

    foreach ($items as $item) {
        if (! is_array($item)) {
            return null;
        }

        $label = '';

        foreach (['label', 'title', 'name'] as $field) {
            if (isset($item[$field]) && is_scalar($item[$field])) {
                $label = trim(wp_strip_all_tags((string) $item[$field]));

                if ('' !== $label) {
                    break;
                }
            }
        }

        if ('' === $label) {
            return null;
        }

        $labels[] = $label;
    }

    return $labels;
}

/**
 * Build the audit change row for one changed setting.
 *
 * @param string $key       Setting key in dot notation.
 * @param mixed  $old_value Previous stored value.
 * @param mixed  $new_value New stored value.
 * @return array<string, string>
 */
function arraysubs_create_setting_audit_change_entry(string $key, $old_value, $new_value): array
{
    $previous = arraysubs_format_setting_audit_value($key, $old_value);
    $changed  = arraysubs_format_setting_audit_value($key, $new_value);

    // A labelled list whose labels stayed the same changed in another item
    // detail, so show the full values to keep the difference visible.
    if ($previous === $changed) {
        $previous = arraysubs_format_audit_value($old_value);
        $changed  = arraysubs_format_audit_value($new_value);
    }

    return arraysubs_create_audit_change_entry(
        arraysubs_get_setting_audit_label($key),
        $previous,
        $changed
    );
}
