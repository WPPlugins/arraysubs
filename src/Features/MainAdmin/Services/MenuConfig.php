<?php

/**
 * Menu Configuration
 *
 * @package ArraySubs
 * @since 1.0.0
 */

namespace ArraySubs\Features\MainAdmin\Services;

use ArraySubs\Supports\Config;

if (!defined('ABSPATH')) {
    exit;
}

class MenuConfig
{
    /**
     * Normalize a menu item by ensuring visiblity has a default value.
     *
     * @param array<string, mixed> $item Raw menu item.
     * @return array<string, mixed>
     */
    private static function normalizeMenuItem(array $item): array
    {
        $item['visiblity'] = isset($item['visiblity']) ? (int) $item['visiblity'] : 1;

        if (isset($item['children']) && is_array($item['children'])) {
            $item['children'] = array_map([self::class, 'normalizeMenuItem'], $item['children']);
        }

        return $item;
    }

    /**
     * Resolve module visiblity from live boot classes.
     *
     * @param string $moduleClassNamePartial Partial class name to match.
     * @return int
     */
    private static function moduleVisiblity(string $moduleClassNamePartial): int
    {
        return \arraysubs_has_module($moduleClassNamePartial);
    }

    /**
     * Resolve visiblity for Pro pages that stay listed as an upsell lock when Pro cannot run them.
     *
     * 1 = live.
     * 0 = switched off on the Modules screen. Hidden from the React menu and the
     *     WP submenu (MainAdmin/Services/Hooks.php skips 0); Easy Setup completion
     *     cards whose route is 0 also hide.
     * -1 = Pro inactive or unlicensed. The item stays with the lock, ModuleGate
     *     shows the Pro message and Main.jsx adds the arraysubs-pro-only-route body class.
     *
     * @param string $moduleClassNamePartial Partial class name to match.
     * @return int
     */
    private static function proModuleVisiblity(string $moduleClassNamePartial): int
    {
        if (1 === self::moduleVisiblity($moduleClassNamePartial)) {
            return 1;
        }

        return \arraysubs_has_dormant_module($moduleClassNamePartial) ? 0 : -1;
    }

    /**
     * Get menu items configuration
     *
     * @return array
     */
    public static function getMenuItems(): array
    {
        $module_visibilities = [
            // Requested modules list.
            'feature_manager' => self::moduleVisiblity('Features\\FeatureManager\\'),
            'skip_renewal' => self::moduleVisiblity('Features\\SkipRenewal\\'),
            'subscription_shipping' => self::moduleVisiblity('Features\\SubscriptionShipping\\'),
            'analytics' => self::moduleVisiblity('Features\\Analytics\\'),
            'automatic_payments' => self::moduleVisiblity('Features\\AutomaticPayments\\'),
            'member_insight' => self::moduleVisiblity('Features\\MemberInsight\\'),
            'member_access' => self::moduleVisiblity('Features\\MembersAccess\\'),
            'toolkit' => self::moduleVisiblity('Features\\Toolkit\\'),
            'multi_login_prevention' => self::moduleVisiblity('Features\\MultiLoginPrevention\\'),
            'integrations' => self::moduleVisiblity('Features\\Integrations\\'),
            // Pro Webhooks page and audit: shown only while the Pro module is live.
            'webhooks' => self::moduleVisiblity('Features\\Webhooks\\'),
            // Pro pages kept as an upsell lock while Pro cannot run them:
            // proModuleVisiblity() returns 1 when live, 0 when the module is
            // switched off on the Modules screen (hidden), and -1 when Pro is
            // inactive or unlicensed (locked). Plain moduleVisiblity() hides in
            // both of the last two cases.
            'audits' => self::proModuleVisiblity('Features\\Audits\\'),
            'store_credit' => self::proModuleVisiblity('Features\\StoreCredit\\'),
            'checkout_builder' => self::proModuleVisiblity('Features\\CheckoutBuilder\\'),
            'cancellation_flow' => self::proModuleVisiblity('Features\\CancellationFlow\\'),
            'profile_fields' => self::proModuleVisiblity('Features\\ProfileFields\\'),
            'my_account_editor' => self::proModuleVisiblity('Features\\MyAccountEditor\\'),
        ];

        $items = [
            [
                'id' => 'overview',
                'title' => __('Home', 'arraysubs'),
                'icon' => 'LayoutDashboard',
                'path' => '/overview',
            ],
            [
                'id' => 'you-may-need',
                'title' => __('You may need', 'arraysubs'),
                'url' => add_query_arg(
                    [
                        'utm_source'   => 'arraysubs-free',
                        'utm_medium'   => 'plugin',
                        'utm_campaign' => 'admin-menu',
                        'utm_content'  => 'you-may-need',
                    ],
                    Config::get('plugin.website_url')
                ),
                // Free-plugin only: hidden when ArraySubs Pro is installed and active.
                'visiblity' => defined('ARRAYSUBSPRO_VERSION') ? 0 : 1,
            ],
            [
                'id' => 'plans',
                'title' => __('Subscription Plans', 'arraysubs'),
                'icon' => 'Package',
                'path' => '/plans',
            ],
            [
                'id' => 'subscriptions',
                'title' => __('Subscriptions', 'arraysubs'),
                'icon' => 'Repeat',
                'children' => [
                    [
                        'id' => 'all-subscriptions',
                        'title' => __('All Subscriptions', 'arraysubs'),
                        'path' => '/subscriptions',
                    ],
                    [
                        'id' => 'add-subscription',
                        'title' => __('New custom subscription', 'arraysubs'),
                        'path' => '/subscriptions/form',
                    ],
                ],
            ],
            [
                'id' => 'manage-members',
                'title' => __('Manage Members', 'arraysubs'),
                'icon' => 'UserSearch',
                'path' => '/manage-members',
                'visiblity' => $module_visibilities['member_insight'],
            ],
            [
                'id' => 'store-credit',
                'title' => __('Store Credit', 'arraysubs'),
                'icon' => 'Wallet',
                'visiblity' => $module_visibilities['store_credit'],
                'children' => [
                    [
                        'id' => 'store-credit-manage',
                        'title' => __('Manage Credits', 'arraysubs'),
                        'path' => '/store-credit',
                        'visiblity' => $module_visibilities['store_credit'],
                    ],
                    [
                        'id' => 'store-credit-history',
                        'title' => __('Credit History', 'arraysubs'),
                        'path' => '/store-credit/history',
                        'visiblity' => $module_visibilities['store_credit'],
                    ],
                    [
                        'id' => 'settings-store-credit',
                        'title' => __('Settings', 'arraysubs'),
                        'path' => '/store-credit/settings',
                        'visiblity' => $module_visibilities['store_credit'],
                    ],
                ],
            ],

            [
                'id' => 'cancellation-flow',
                'title' => __('Cancellation Flow', 'arraysubs'),
                'icon' => 'HeartHandshake',
                'path' => '/cancellation-flow',
                'visiblity' => $module_visibilities['cancellation_flow'],
            ],
            [
                'id' => 'renewal-flow',
                'title' => __('Renewal Flow', 'arraysubs'),
                'icon' => 'RefreshCw',
                'children' => [
                    [
                        'id' => 'renewal-flow-grace-period',
                        'title' => __('Grace Period', 'arraysubs'),
                        'path' => '/renewal-flow/grace-period',
                    ],
                    [
                        'id' => 'renewal-flow-email-reminders',
                        'title' => __('Email Reminders', 'arraysubs'),
                        'path' => '/renewal-flow/email-reminders',
                    ],
                    [
                        'id' => 'renewal-flow-gateway-logs',
                        'title' => __('Gateway health', 'arraysubs'),
                        'path' => '/renewal-flow/gateway-logs',
                        'visiblity' => $module_visibilities['automatic_payments'],
                    ],
                    [
                        'id' => 'renewal-flow-renewal-failures',
                        'title' => __('Renewal Failures', 'arraysubs'),
                        'path' => '/renewal-flow/renewal-failures',
                    ],
                    [
                        'id' => 'renewal-flow-settings',
                        'title' => __('Renewal Settings', 'arraysubs'),
                        'path' => '/renewal-flow/settings',
                    ],
                ],
            ],
            [
                'id' => 'members-access',
                'title' => __('Member Access', 'arraysubs'),
                'visiblity' => $module_visibilities['member_access'],
                'icon' => 'Shield',
                'children' => [
                    [
                        'id' => 'members-access-role-mapping',
                        'title' => __('Role Mapping', 'arraysubs'),
                        'path' => '/members-access',
                    ],
                    [
                        'id'    => 'members-access-discount-rules',
                        'title' => __('Discount', 'arraysubs'),
                        'path'  => '/members-access/discount-rules',
                    ],
                    [
                        'id'    => 'members-access-downloads-rules',
                        'title' => __('Downloads', 'arraysubs'),
                        'path' => '/members-access/downloads-rules',
                    ],
                    [
                        'id'    => 'members-access-ecommerce-rules',
                        'title' => __('Shop Access', 'arraysubs'),
                        'path'  => '/members-access/ecommerce-rules',
                    ],
                    [
                        'id' => 'members-access-url-rules',
                        'title' => __('URL', 'arraysubs'),
                        'path' => '/members-access/url-rules',
                    ],
                    [
                        'id'    => 'members-access-cpt-rules',
                        'title' => __('Post Types', 'arraysubs'),
                        'path' => '/members-access/cpt-rules',
                    ],
                    [
                        'id'    => 'members-access-comment-rules',
                        'title' => __('Comments', 'arraysubs'),
                        'path'  => '/members-access/comment-rules',
                    ],
                    [
                        'id'    => 'members-access-purchase-limit-rules',
                        'title' => __('Purchase Limit', 'arraysubs'),
                        'path'  => '/members-access/purchase-limit-rules',
                    ],
                    [
                        'id'         => 'members-access-login-limit',
                        'title'      => __('Login Limit', 'arraysubs'),
                        'path'       => '/members-access/login-limit',
                        'visiblity'  => $module_visibilities['multi_login_prevention'],
                    ],
                    [
                        'id'    => 'member-styling',
                        'title' => __('Styling', 'arraysubs'),
                        'path'  => '/member-styling',
                    ],
                ],
            ],
            [
                'id' => 'checkout-builder',
                'title' => __('Checkout Builder', 'arraysubs'),
                'icon' => 'PenTool',
                'path' => '/checkout-builder',
                'visiblity' => $module_visibilities['checkout_builder'],
            ],
            [
                'id' => 'profile-builder',
                'title' => __('Profile & My Account', 'arraysubs'),
                'icon' => 'UserCog',
                'visiblity' => max($module_visibilities['profile_fields'], $module_visibilities['my_account_editor']),
                'children' => [
                    [
                        'id' => 'profile-builder-form',
                        'title' => __('Profile Form', 'arraysubs'),
                        'path' => '/profile-builder/profile-form',
                        'visiblity' => $module_visibilities['profile_fields'],
                    ],
                    [
                        'id' => 'profile-builder-my-account',
                        'title' => __('My Account', 'arraysubs'),
                        'path' => '/profile-builder/my-account',
                        'visiblity' => $module_visibilities['my_account_editor'],
                    ],
                ],
            ],
            [
                'id' => 'shortcodes',
                'title' => __('Shortcodes', 'arraysubs'),
                'icon' => 'Code',
                'children' => [
                    [
                        'id' => 'shortcodes-list',
                        'title' => __('Shortcodes', 'arraysubs'),
                        'path' => '/shortcodes',
                    ],
                    [
                        'id' => 'shortcodes-full-page',
                        'title' => __('Full Page Access Gate', 'arraysubs'),
                        'path' => '/shortcodes/full-page',
                    ],
                    [
                        'id' => 'shortcodes-gutenberg',
                        'title' => __('Gutenberg', 'arraysubs'),
                        'path' => '/shortcodes/gutenberg',
                    ],
                    [
                        'id' => 'shortcodes-elementor',
                        'title' => __('Elementor', 'arraysubs'),
                        'path' => '/shortcodes/elementor',
                    ],
                    [
                        'id' => 'shortcodes-php',
                        'title' => __('For Developers', 'arraysubs'),
                        'path' => '/shortcodes/php',
                    ],
                ],
            ],
            [
                'id' => 'integrations',
                'title' => __('Integrations', 'arraysubs'),
                'icon' => 'Plug',
                'path' => '/integrations',
                'visiblity' => $module_visibilities['integrations'],
            ],
            [
                'id' => 'webhooks',
                'title' => __('Webhooks', 'arraysubs'),
                'icon' => 'Webhook',
                'visiblity' => $module_visibilities['webhooks'],
                'children' => [
                    [
                        'id' => 'webhooks-endpoints',
                        'title' => __('Webhook endpoints', 'arraysubs'),
                        'path' => '/webhooks',
                    ],
                    [
                        'id' => 'webhooks-how-to',
                        'title' => __('How-to', 'arraysubs'),
                        'path' => '/webhooks/how-to',
                    ],
                ],
            ],
            [
                'id' => 'settings',
                'title' => __('Settings', 'arraysubs'),
                'children' => [
                    [
                        'id' => 'settings-general',
                        'title' => __('General', 'arraysubs'),
                        'path' => '/settings/general',
                    ],
                    [
                        'id' => 'settings-toolkit',
                        'title' => __('Toolkit', 'arraysubs'),
                        'visiblity' => $module_visibilities['toolkit'],
                        'path' => '/settings/toolkit',
                    ],
                    [
                        'id' => 'settings-plan-switching',
                        'title' => __('Plan Switching', 'arraysubs'),
                        'path' => '/settings/plan-switching',
                    ],
                    [
                        'id' => 'settings-refunds',
                        'title' => __('Refunds', 'arraysubs'),
                        'path' => '/settings/refunds',
                    ],
                    [
                        'id' => 'settings-skip-pause',
                        'title' => __('Skip & Pause', 'arraysubs'),
                        'path' => '/settings/skip-pause',
                        'visiblity' => $module_visibilities['skip_renewal'],
                    ],
                    [
                        'id' => 'settings-feature-manager',
                        'title' => __('Feature Manager', 'arraysubs'),
                        'path' => '/settings/feature-manager',
                        'visiblity' => $module_visibilities['feature_manager'],
                    ],
                    [
                        'id' => 'settings-content-gate',
                        'title' => __('Content Gate', 'arraysubs'),
                        'visiblity' => $module_visibilities['member_access'],
                        'path' => '/settings/content-gate',
                    ],
                    [
                        'id' => 'settings-emails',
                        'title' => __('Emails', 'arraysubs'),
                        'path' => '/settings/emails',
                    ],
                ],
            ],
            [
                'id' => 'audits',
                'title' => __('Audit Logs', 'arraysubs'),
                'icon' => 'Activity',
                'visiblity' => \arraysubs_is_module_enabled('audits') ? $module_visibilities['audits'] : 0,
                'children' => [
                    [
                        'id' => 'activity-audits',
                        'title' => __('Activities', 'arraysubs'),
                        'path' => '/audits/activity-audits',
                        'visiblity' => $module_visibilities['audits'],
                    ],
                    [
                        'id' => 'gateway-logs',
                        'title' => __('Gateway health', 'arraysubs'),
                        'path' => '/settings/gateways',
                        'visiblity' => $module_visibilities['automatic_payments'],
                    ],
                    [
                        'id' => 'renewal-failures',
                        'title' => __('Renewal Errors', 'arraysubs'),
                        'path' => '/audits/renewal-failures',
                    ],
                    [
                        'id' => 'portal-action-failures',
                        'title' => __('Portal Errors', 'arraysubs'),
                        'path' => '/audits/portal-action-failures',
                        'visiblity' => $module_visibilities['audits'],
                    ],
                    // Member Access diagnostic, independent of the Pro Audits module.
                    [
                        'id' => 'access-rule-conflicts',
                        'title' => __('Access-Rule Conflicts', 'arraysubs'),
                        'visiblity' => $module_visibilities['member_access'],
                        'path' => '/audits/access-rule-conflicts',
                    ],
                    [
                        'id' => 'scheduled-job-logs',
                        'title' => __('Jobs', 'arraysubs'),
                        'path' => '/audits/scheduled-job-logs',
                        'visiblity' => $module_visibilities['audits'],
                    ],
                    // Pro Webhooks module page; also linked from Webhooks
                    // so it stays reachable while the Audits module is off.
                    [
                        'id' => 'webhook-audit',
                        'title' => __('Webhooks', 'arraysubs'),
                        'path' => '/audits/webhooks',
                        'visiblity' => $module_visibilities['webhooks'],
                    ],
                    [
                        'id' => 'audits-logging-settings',
                        'title' => __('Logging Settings', 'arraysubs'),
                        'path' => '/audits/logging-settings',
                        'show_in_tabs' => false,
                        'visiblity' => $module_visibilities['audits'],
                    ],
                ],
            ],
            [
                'id' => 'license',
                'title' => __('License', 'arraysubs'),
                'icon' => 'KeyRound',
                'path' => '/license',
                'visiblity' => defined('ARRAYSUBSPRO_VERSION') ? 1 : 0,
            ],
            [
                'id' => 'easy-setup',
                'title' => __('Easy Setup & Import Export', 'arraysubs'),
                'icon' => 'Settings2',
                'path' => '/easy-setup',
            ],
            [
                'id' => 'help',
                'title' => __('Help', 'arraysubs'),
                'path' => '/help',
            ],
        ];

        $items = apply_filters('arraysubs_main_admin_menu_items', $items);

        return array_map([self::class, 'normalizeMenuItem'], $items);
    }

    /**
     * Get menu items as JSON for JavaScript
     *
     * @return string
     */
    public static function getMenuItemsJson(): string
    {
        return wp_json_encode(self::getMenuItems());
    }
}
