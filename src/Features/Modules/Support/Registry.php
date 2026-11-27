<?php

/**
 * Registry of ArraySubs modules.
 *
 * One filterable array declares every module shown on the Modules screen:
 * the built-in core modules, the optional free and Pro modules, and any
 * module an addon plugin registers. Badges are filterable the same way, so a
 * third-party addon can add its own badge without touching ArraySubs code.
 *
 * The screen is one flat grid: always-on modules first, then switchable
 * ones, each run sorted by display priority and then title.
 *
 * Saved switch states live in the shared `arraysubs_settings` option under
 * the `modules` key (`module_id => bool`). Reading them never builds this
 * registry — see arraysubs_get_module_states() — so boot-time checks stay
 * free of translation calls.
 *
 * This class lives in Support/ rather than Services/ on purpose: the feature
 * Provider only class-scans Services/ and REST/, so nothing here is ever
 * auto-instantiated.
 *
 * @package ArraySubs\Features\Modules\Support
 */

namespace ArraySubs\Features\Modules\Support;

defined('ABSPATH') || exit;

use ArraySubs\Supports\Config;
use ArraySubs\Supports\Documentation;

/**
 * Class Registry
 */
final class Registry
{
    /**
     * Key of the module states inside the shared settings option.
     */
    public const SETTINGS_KEY = 'modules';

    /**
     * Display priority for modules without a valid explicit order.
     */
    private const DEFAULT_ORDER = 1000;

    /**
     * Badge tones the admin stylesheet styles. Anything else renders neutral.
     */
    private const BADGE_TONES = ['core', 'free', 'pro', 'addon', 'neutral'];

    /**
     * Badges a module can reference by ID.
     *
     * Declaration shape:
     *
     *     'my_brand' => [
     *         'label' => __('Acme', 'my-addon'),
     *         'tone'  => 'addon', // core | free | pro | addon | neutral
     *     ]
     *
     * @return array<string, array{id: string, label: string, tone: string}>
     */
    public static function badges(): array
    {
        $badges = [
            'core' => [
                'label' => __('Core', 'arraysubs'),
                'tone'  => 'core',
            ],
            'free' => [
                'label' => __('Free', 'arraysubs'),
                'tone'  => 'free',
            ],
            'pro' => [
                'label' => __('Pro', 'arraysubs'),
                'tone'  => 'pro',
            ],
        ];

        /**
         * Filter the badges modules can reference by ID.
         *
         * @param array $badges Badge declarations keyed by badge ID.
         */
        $filtered = apply_filters('arraysubs_module_badges', $badges);

        $normalized = [];

        foreach (is_array($filtered) ? $filtered : [] as $id => $badge) {
            $id = sanitize_key((string) $id);

            if ('' === $id || !is_array($badge)) {
                continue;
            }

            $normalized[$id] = [
                'id'    => $id,
                'label' => self::text($badge['label'] ?? ''),
                'tone'  => self::tone($badge['tone'] ?? 'neutral'),
            ];
        }

        return $normalized;
    }

    /**
     * Every registered module, normalized and in display order: always-on
     * modules first, then switchable ones, each run sorted by order and title.
     *
     * Declaration shape (only `title` is required):
     *
     *     'my_module' => [
     *         'title'               => __('My Module', 'my-addon'),
     *         'description'         => __('One line shown under the title.', 'my-addon'),
     *         'keywords'            => [__('Related search phrase', 'my-addon')], // optional synonyms
     *         'icon'                => 'Puzzle',      // Lucide icon name the admin app bundles
     *         'icon_url'            => '',            // or an image URL for a custom icon
     *         'badge'               => 'pro',         // a badge ID, a plain label, or ['label' => ..., 'tone' => ...]
     *         'toggleable'          => true,          // false = always on, no switch
     *         'order'               => 30,            // integer; lower first within its group; default 1000
     *         'available'           => true,          // false = its code is not present; no switch
     *         'unavailable_message' => '',            // shown instead of the switch when unavailable
     *         'unavailable_url'     => '',            // optional link for that message
     *         'configure_url'       => '',            // "Configure" link, shown while the module is on
     *         'configure_label'     => '',            // optional link text; defaults to "Configure"
     *         'docs_url'            => '',            // published documentation page for the card
     *     ]
     *
     * A module switches on by default. Read its saved state with
     * arraysubs_is_module_enabled( 'my_module' ).
     *
     * @return array<string, array<string, mixed>>
     */
    public static function all(): array
    {
        /**
         * Filter the modules listed on the Modules screen.
         *
         * @param array $modules Module declarations keyed by module ID.
         */
        $modules = apply_filters('arraysubs_modules', self::builtInModules());

        $badges     = self::badges();
        $normalized = [];

        foreach (is_array($modules) ? $modules : [] as $id => $module) {
            if (!is_array($module)) {
                continue;
            }

            $module = self::normalizeModule((string) $id, $module, $badges);

            if (null !== $module) {
                $normalized[$module['id']] = $module;
            }
        }

        uasort($normalized, [self::class, 'compareForDisplay']);

        return $normalized;
    }

    /**
     * Keep only states the merchant may change: registered modules that are
     * toggleable and whose code is present.
     *
     * Unknown IDs, always-on modules, and unavailable modules are dropped, so
     * their stored state is left as it was.
     *
     * @param mixed $posted Raw `module_id => bool` map.
     * @return array<string, bool>
     */
    public static function sanitizeStates($posted): array
    {
        $posted    = is_array($posted) ? $posted : [];
        $sanitized = [];

        foreach (self::all() as $id => $module) {
            if (!$module['toggleable'] || !$module['available'] || !array_key_exists($id, $posted)) {
                continue;
            }

            $sanitized[$id] = rest_sanitize_boolean($posted[$id]);
        }

        return $sanitized;
    }

    /**
     * Modules for the admin app, in display order, with each module's saved
     * state.
     *
     * @return array{modules: array<int, array<string, mixed>>}
     */
    public static function adminPayload(): array
    {
        $states  = arraysubs_get_module_states();
        $modules = [];

        foreach (self::all() as $id => $module) {
            // An always-on module has no saved state; it is simply on.
            $module['enabled'] = $module['toggleable'] ? ($states[$id] ?? true) : true;
            if ('multilingual' === $id) {
                $module['translation_languages'] = TranslationCatalogs::languages();
            }
            $modules[]         = $module;
        }

        return ['modules' => $modules];
    }

    /**
     * Built-in module declarations. Display order comes from
     * compareForDisplay(), not from the order declared here.
     *
     * Every switchable built-in module is bound to its switch (see
     * documentations/architecture/modules.md, Binding). Core modules have no
     * switch. Every built-in card links to a published guide.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function builtInModules(): array
    {
        $pro = self::proAvailability();

        return [
            // This informational card intentionally stays in English in every locale.
            'multilingual' => [
                'title'       => 'Multilingual',
                'description' => 'Translation ready - ArraySubs and ArraySubs PRO. Fully compatible with Loco Translate, TranslatePress, and Polylang.',
                'keywords'    => ['languages', 'localization', 'Loco Translate', 'TranslatePress', 'Polylang'],
                'icon'        => 'Languages',
                'badge'       => ['label' => 'Core', 'tone' => 'core'],
                'toggleable'  => false,
                'configure_url' => TranslationCatalogs::downloadUrl(),
                'configure_label' => 'Download Translations',
                'docs_url'    => Documentation::url('modules-and-settings/install-translations/'),
                'order'       => 0,
            ],
            // Optional modules.
            'cancellation_flow' => [
                'title'         => __('Cancellation Flow', 'arraysubs'),
                'order'         => 40,
                'description'   => __('Customize cancellation reasons and show retention offers before customers leave.', 'arraysubs'),
                'keywords'      => [
                    __('unsubscribe', 'arraysubs'),
                    __('cancel subscription', 'arraysubs'),
                    __('retention', 'arraysubs'),
                    __('reduce churn', 'arraysubs'),
                    __('save customers', 'arraysubs'),
                    __('discount offers', 'arraysubs'),
                    __('downgrade', 'arraysubs'),
                    __('exit survey', 'arraysubs'),
                ],
                'icon'          => 'HeartHandshake',
                'badge'         => 'pro',
                'configure_url' => self::appUrl('/cancellation-flow'),
                'docs_url'      => Documentation::url('retention/cancellation-flow-explained/'),
            ] + self::proModule($pro, 'CancellationFlow'),
            'store_credit' => [
                'title'         => __('Store Credit', 'arraysubs'),
                'order'         => 80,
                'description'   => __('Give customers a credit balance they can spend on renewals and at checkout.', 'arraysubs'),
                'keywords'      => [
                    __('wallet', 'arraysubs'),
                    __('customer balance', 'arraysubs'),
                    __('credits', 'arraysubs'),
                    __('top up', 'arraysubs'),
                    __('refund credit', 'arraysubs'),
                    __('prepaid', 'arraysubs'),
                    __('credit expiration', 'arraysubs'),
                    __('credit history', 'arraysubs'),
                ],
                'icon'          => 'Wallet',
                'badge'         => 'pro',
                'configure_url' => self::appUrl('/store-credit/settings'),
                'docs_url'      => Documentation::url('store-credit/store-credit-explained/'),
            ] + self::proModule($pro, 'StoreCredit'),
            'checkout_builder' => [
                'title'         => __('Checkout Builder', 'arraysubs'),
                'order'         => 50,
                'description'   => __('Add custom checkout fields and arrange checkout steps and layout.', 'arraysubs'),
                'keywords'      => [
                    __('checkout form', 'arraysubs'),
                    __('custom fields', 'arraysubs'),
                    __('multi step', 'arraysubs'),
                    __('page design', 'arraysubs'),
                    __('drag and drop', 'arraysubs'),
                    __('order fields', 'arraysubs'),
                    __('file upload', 'arraysubs'),
                    __('columns', 'arraysubs'),
                ],
                'icon'          => 'PenTool',
                'badge'         => 'pro',
                'configure_url' => self::appUrl('/checkout-builder'),
                'docs_url'      => Documentation::url('checkout-builder/get-started-with-checkout-builder/'),
            ] + self::proModule($pro, 'CheckoutBuilder'),
            'profile_builder' => [
                'title'         => __('Profile & My Account', 'arraysubs'),
                'order'         => 70,
                'description'   => __('Add custom profile fields and rearrange the My Account menu and pages.', 'arraysubs'),
                'keywords'      => [
                    __('profile builder', 'arraysubs'),
                    __('customer account', 'arraysubs'),
                    __('custom fields', 'arraysubs'),
                    __('avatar', 'arraysubs'),
                    __('account tabs', 'arraysubs'),
                    __('navigation', 'arraysubs'),
                    __('account dashboard', 'arraysubs'),
                    __('edit account', 'arraysubs'),
                ],
                'icon'          => 'UserCog',
                'badge'         => 'pro',
                'configure_url' => self::appUrl('/profile-builder/profile-form'),
                'configure_label' => __('Profile Form', 'arraysubs'),
                'docs_url'      => Documentation::url('my-account/'),
            ] + self::proModule($pro, 'ProfileFields', 'MyAccountEditor'),
            'audits' => [
                'title'         => __('Audit Logs', 'arraysubs'),
                'order'         => 90,
                'description'   => __('Review activity history, portal-action failures, and scheduled-job logs, with shortcuts to renewal troubleshooting.', 'arraysubs'),
                'keywords'      => [
                    __('audit trail', 'arraysubs'),
                    __('activity log', 'arraysubs'),
                    __('debug', 'arraysubs'),
                    __('errors', 'arraysubs'),
                    __('troubleshooting', 'arraysubs'),
                    __('action scheduler', 'arraysubs'),
                    __('job queue', 'arraysubs'),
                    __('customer actions', 'arraysubs'),
                ],
                'icon'          => 'Activity',
                'badge'         => 'pro',
                'configure_url' => self::appUrl('/audits/logging-settings'),
                'docs_url'      => Documentation::url('audit-logs/audit-logs-explained/'),
            ] + self::proModule($pro, 'Audits'),
            'subscription_bundle' => [
                'title'         => __('Subscription Bundle', 'arraysubs'),
                'order'         => 20,
                'description'   => __('Sell a curated set of products together as one subscription.', 'arraysubs'),
                'keywords'      => [
                    __('product bundle', 'arraysubs'),
                    __('grouped products', 'arraysubs'),
                    __('package', 'arraysubs'),
                    __('product kit', 'arraysubs'),
                    __('curated collection', 'arraysubs'),
                    __('combined subscription', 'arraysubs'),
                    __('bundle items', 'arraysubs'),
                ],
                'icon'          => 'Boxes',
                'badge'         => 'pro',
                'configure_url' => self::appUrl('/plans?create=bundle'),
                'configure_label' => __('Add New', 'arraysubs'),
                'docs_url'      => Documentation::url('boxes-and-bundles/create-a-subscription-bundle/'),
            ] + self::proModule($pro, 'SubscriptionBundle'),
            'subscription_box' => [
                'title'         => __('Subscription Box', 'arraysubs'),
                'order'         => 10,
                'description'   => __('Let customers build their own box of products on a recurring plan.', 'arraysubs'),
                'keywords'      => [
                    __('build a box', 'arraysubs'),
                    __('mix and match', 'arraysubs'),
                    __('pick products', 'arraysubs'),
                    __('choose items', 'arraysubs'),
                    __('customizable box', 'arraysubs'),
                    __('monthly box', 'arraysubs'),
                    __('freebies', 'arraysubs'),
                ],
                'icon'          => 'PackageOpen',
                'badge'         => 'free',
                'configure_url' => self::appUrl('/plans?create=box'),
                'configure_label' => __('Add New', 'arraysubs'),
                'docs_url'      => Documentation::url('boxes-and-bundles/create-a-subscription-box/'),
            ],
            'feature_manager' => [
                'title'         => __('Feature Manager', 'arraysubs'),
                'order'         => 60,
                'description'   => __('Attach features and usage limits to plans and show them to customers.', 'arraysubs'),
                'keywords'      => [
                    __('plan benefits', 'arraysubs'),
                    __('entitlements', 'arraysubs'),
                    __('usage quota', 'arraysubs'),
                    __('allowance', 'arraysubs'),
                    __('metered usage', 'arraysubs'),
                    __('feature templates', 'arraysubs'),
                    __('usage tracking', 'arraysubs'),
                    __('plan comparison', 'arraysubs'),
                ],
                'icon'          => 'ListChecks',
                'badge'         => 'pro',
                'configure_url' => self::appUrl('/settings/feature-manager'),
                'docs_url'      => Documentation::url('feature-manager/plan-features-explained/'),
            ] + self::proModule($pro, 'FeatureManager'),
            'webhooks' => [
                'title'         => __('Webhooks', 'arraysubs'),
                'order'         => 110,
                'description'   => __('Send signed subscription events to other apps and services, with automatic retries.', 'arraysubs'),
                'keywords'      => [
                    __('API', 'arraysubs'),
                    __('Zapier', 'arraysubs'),
                    __('Make', 'arraysubs'),
                    __('n8n', 'arraysubs'),
                    __('automation', 'arraysubs'),
                    __('HTTP callbacks', 'arraysubs'),
                    __('event notifications', 'arraysubs'),
                    __('CRM sync', 'arraysubs'),
                ],
                'icon'          => 'Webhook',
                'badge'         => 'pro',
                'configure_url' => self::appUrl('/webhooks'),
                'docs_url'      => Documentation::url('webhooks/webhooks-explained/'),
            ] + self::proModule($pro, 'Webhooks'),

            // Core modules stay on; free modules may expose a switch.
            'skip_pause' => [
                'title'         => __('Skip & Pause', 'arraysubs'),
                'order'         => 30,
                'description'   => __('Let customers skip a renewal or pause their subscription for a while.', 'arraysubs'),
                'keywords'      => [
                    __('vacation', 'arraysubs'),
                    __('holiday', 'arraysubs'),
                    __('take a break', 'arraysubs'),
                    __('suspend', 'arraysubs'),
                    __('resume', 'arraysubs'),
                    __('postpone payment', 'arraysubs'),
                    __('defer renewal', 'arraysubs'),
                    __('reschedule', 'arraysubs'),
                ],
                'icon'          => 'CirclePause',
                'badge'         => 'core',
                'toggleable'    => false,
                'configure_url' => self::appUrl('/settings/skip-pause'),
                'docs_url'      => Documentation::url('subscription-changes/how-subscription-changes-interact/'),
            ],
            'automatic_payments' => [
                'title'         => __('Automatic Payments', 'arraysubs'),
                'order'         => 20,
                'description'   => __('Charge renewals automatically through supported payment gateways.', 'arraysubs'),
                'keywords'      => [
                    __('auto renew', 'arraysubs'),
                    __('recurring payments', 'arraysubs'),
                    __('billing', 'arraysubs'),
                    __('credit card', 'arraysubs'),
                    __('Stripe', 'arraysubs'),
                    __('PayPal', 'arraysubs'),
                    __('Paddle', 'arraysubs'),
                    __('WooPayments', 'arraysubs'),
                ],
                'icon'          => 'CreditCard',
                'badge'         => 'core',
                'toggleable'    => false,
                'configure_url' => add_query_arg(
                    ['page' => 'wc-settings', 'tab' => 'checkout', 'from' => 'PAYMENTS_MENU_ITEM'],
                    admin_url('admin.php')
                ),
                'docs_url'      => Documentation::url('payments/how-automatic-payments-work/'),
            ],
            // List the existing renewal settings only; renewal processing stays unconditional.
            'renewal_flow' => [
                'title'         => __('Renewal Flow', 'arraysubs'),
                'order'         => 25,
                'description'   => __('Manage grace periods, renewal reminders, payment retries, and renewal troubleshooting.', 'arraysubs'),
                'keywords'      => [
                    __('grace period', 'arraysubs'),
                    __('email reminders', 'arraysubs'),
                    __('payment retries', 'arraysubs'),
                    __('renewal sync', 'arraysubs'),
                    __('gateway health', 'arraysubs'),
                    __('renewal failures', 'arraysubs'),
                ],
                'icon'          => 'Calendar',
                'badge'         => 'core',
                'toggleable'    => false,
                'configure_url' => self::appUrl('/renewal-flow'),
                'docs_url'      => Documentation::url('renewals/how-renewals-work/'),
            ],
            'subscription_products' => [
                'title'         => __('Subscription Products', 'arraysubs'),
                'order'         => 10,
                'description'   => __('Sell WooCommerce products on recurring billing schedules, with optional free trials.', 'arraysubs'),
                'keywords'      => [
                    __('subscription plans', 'arraysubs'),
                    __('membership products', 'arraysubs'),
                    __('recurring pricing', 'arraysubs'),
                    __('billing cycle', 'arraysubs'),
                    __('sign up fee', 'arraysubs'),
                    __('variable subscriptions', 'arraysubs'),
                    __('lifetime', 'arraysubs'),
                    __('trial period', 'arraysubs'),
                ],
                'icon'          => 'Repeat',
                'badge'         => 'core',
                'toggleable'    => false,
                'configure_url' => self::appUrl('/settings/general'),
                'docs_url'      => Documentation::url('products/subscription-products-explained/'),
            ],
            'member_access' => [
                'title'         => __('Member Access & Content Gate', 'arraysubs'),
                'order'         => 30,
                'description'   => __('Restrict content, downloads, and shop access to active subscribers.', 'arraysubs'),
                'keywords'      => [
                    __('membership', 'arraysubs'),
                    __('paywall', 'arraysubs'),
                    __('content protection', 'arraysubs'),
                    __('permissions', 'arraysubs'),
                    __('member discounts', 'arraysubs'),
                    __('free shipping', 'arraysubs'),
                    __('user roles', 'arraysubs'),
                    __('login limits', 'arraysubs'),
                    __('concurrent sessions', 'arraysubs'),
                ],
                'icon'          => 'ShieldCheck',
                'badge'         => 'free',
                'toggleable'    => true,
                'configure_url' => self::appUrl('/members-access'),
                'configure_label' => __('Manage Rules', 'arraysubs'),
                'docs_url'      => Documentation::url('member-access/member-access-explained/'),
            ],
            'emails' => [
                'title'         => __('Emails', 'arraysubs'),
                'order'         => 40,
                'description'   => __('Send subscription lifecycle emails to customers and store admins.', 'arraysubs'),
                'keywords'      => [
                    __('notifications', 'arraysubs'),
                    __('messages', 'arraysubs'),
                    __('reminders', 'arraysubs'),
                    __('email templates', 'arraysubs'),
                    __('customer alerts', 'arraysubs'),
                    __('admin alerts', 'arraysubs'),
                    __('mail', 'arraysubs'),
                ],
                'icon'          => 'Mail',
                'badge'         => 'core',
                'toggleable'    => false,
                'configure_url' => self::appUrl('/settings/emails'),
                'docs_url'      => Documentation::url('emails/subscription-emails-explained/'),
            ],
            'analytics' => [
                'title'         => __('Analytics', 'arraysubs'),
                'order'         => 60,
                'description'   => __('Track recurring revenue, renewals, churn, and subscriber growth.', 'arraysubs'),
                'keywords'      => [
                    __('reports', 'arraysubs'),
                    __('dashboard', 'arraysubs'),
                    __('statistics', 'arraysubs'),
                    __('metrics', 'arraysubs'),
                    __('MRR', 'arraysubs'),
                    __('ARR', 'arraysubs'),
                    __('YRR', 'arraysubs'),
                    __('sales performance', 'arraysubs'),
                ],
                'icon'          => 'ChartColumn',
                'badge'         => 'core',
                'toggleable'    => false,
                'configure_url' => self::appUrl('/overview'),
                'configure_label' => __('Overview', 'arraysubs'),
                'docs_url'      => Documentation::url('reports/reports-explained/'),
            ],
            'member_insight' => [
                'title'         => __('Manage Members', 'arraysubs'),
                'order'         => 50,
                'description'   => __('View and edit customer profiles, addresses, subscriptions, and purchases.', 'arraysubs'),
                'keywords'      => [
                    __('customers', 'arraysubs'),
                    __('users', 'arraysubs'),
                    __('member insight', 'arraysubs'),
                    __('customer details', 'arraysubs'),
                    __('order history', 'arraysubs'),
                    __('total spending', 'arraysubs'),
                    __('billing address', 'arraysubs'),
                    __('shipping address', 'arraysubs'),
                ],
                'icon'          => 'UserSearch',
                'badge'         => 'core',
                'toggleable'    => false,
                'configure_url' => self::appUrl('/manage-members'),
                'configure_label' => __('Manage', 'arraysubs'),
                'docs_url'      => Documentation::url('members/look-up-a-member/'),
            ],
            'toolkit' => [
                'title'         => __('Toolkit', 'arraysubs'),
                'order'         => 100,
                'description'   => __('Control admin bar, wp-admin access, the login page, and Login as User.', 'arraysubs'),
                'keywords'      => [
                    __('toolbar', 'arraysubs'),
                    __('hide admin bar', 'arraysubs'),
                    __('dashboard access', 'arraysubs'),
                    __('login redirect', 'arraysubs'),
                    __('impersonate', 'arraysubs'),
                    __('login as customer', 'arraysubs'),
                    __('WordPress login', 'arraysubs'),
                ],
                'icon'          => 'Wrench',
                'badge'         => 'free',
                'toggleable'    => true,
                'configure_url' => self::appUrl('/settings/toolkit'),
                'docs_url'      => Documentation::url('site-tools/'),
            ],
        ];
    }

    /**
     * Whether ArraySubs Pro can run its features, and what to tell the
     * merchant when it cannot.
     *
     * Pro boots no features without an active license, so an installed but
     * unlicensed copy counts as unavailable, with a pointer to the License page.
     *
     * @return array{ready: bool, message: string, url: string}
     */
    private static function proAvailability(): array
    {
        if (Config::has('proplugin.file')) {
            return ['ready' => true, 'message' => '', 'url' => ''];
        }

        if (defined('ARRAYSUBSPRO_VERSION')) {
            return [
                'ready'   => false,
                'message' => __('Activate your ArraySubs Pro license to use this module.', 'arraysubs'),
                'url'     => self::appUrl('/license'),
            ];
        }

        return [
            'ready'   => false,
            'message' => __('Requires ArraySubs Pro.', 'arraysubs'),
            'url'     => Config::get('plugin.website_url'),
        ];
    }

    /**
     * Availability keys for a module implemented by ArraySubs Pro.
     *
     * Checks a feature provider exists as well, so a Pro release that does
     * not ship a module yet never shows a switch for it. This deliberately
     * does not look at which providers booted: once modules honour their
     * switch, a switched-off module must still be shown as available so it
     * can be switched back on.
     *
     * @param array{ready: bool, message: string, url: string} $pro Pro availability.
     * @param string ...$features Pro feature directory names; any one present is enough.
     * @return array{available: bool, unavailable_message: string, unavailable_url: string}
     */
    private static function proModule(array $pro, string ...$features): array
    {
        $available = false;

        if ($pro['ready']) {
            foreach ($features as $feature) {
                if (class_exists('ArraySubsPro\\Features\\' . $feature . '\\Provider')) {
                    $available = true;
                    break;
                }
            }
        }

        if ($available) {
            return [
                'available'           => true,
                'unavailable_message' => '',
                'unavailable_url'     => '',
            ];
        }

        return [
            'available'           => false,
            'unavailable_message' => $pro['ready']
                ? __('Update ArraySubs Pro to use this module.', 'arraysubs')
                : $pro['message'],
            'unavailable_url'     => $pro['ready'] ? '' : $pro['url'],
        ];
    }

    /**
     * URL of a screen in the ArraySubs admin app.
     *
     * @param string $route App route, e.g. '/settings/general'.
     * @return string
     */
    private static function appUrl(string $route): string
    {
        return add_query_arg('page', 'arraysubs-mainadmin', admin_url('admin.php')) . '#' . $route;
    }

    /**
     * Normalize one module declaration, or null when it is unusable.
     *
     * @param string $id     Module ID.
     * @param array  $module Raw declaration.
     * @param array  $badges Normalized badges.
     * @return array<string, mixed>|null
     */
    private static function normalizeModule(string $id, array $module, array $badges): ?array
    {
        $id    = sanitize_key($id);
        $title = self::text($module['title'] ?? '');

        if ('' === $id || '' === $title) {
            return null;
        }

        $available = array_key_exists('available', $module) ? (bool) $module['available'] : true;
        $icon      = is_scalar($module['icon'] ?? null) ? preg_replace('/[^A-Za-z0-9]/', '', (string) $module['icon']) : '';
        $order     = $module['order'] ?? null;
        $order     = is_int($order) || is_string($order) ? filter_var($order, FILTER_VALIDATE_INT) : false;

        return [
            'id'                  => $id,
            'title'               => $title,
            'description'         => self::text($module['description'] ?? ''),
            'keywords'            => self::keywords($module['keywords'] ?? []),
            'icon'                => (string) $icon,
            'icon_url'            => self::url($module['icon_url'] ?? ''),
            'badge'               => self::badge($module['badge'] ?? '', $badges),
            'toggleable'          => array_key_exists('toggleable', $module) ? (bool) $module['toggleable'] : true,
            'order'               => false === $order ? self::DEFAULT_ORDER : $order,
            'available'           => $available,
            'unavailable_message' => $available ? '' : self::text($module['unavailable_message'] ?? ''),
            'unavailable_url'     => $available ? '' : self::url($module['unavailable_url'] ?? ''),
            // Nothing to configure while the module's code is missing.
            'configure_url'       => $available ? self::url($module['configure_url'] ?? '') : '',
            'configure_label'     => self::text($module['configure_label'] ?? __('Configure', 'arraysubs')),
            'docs_url'            => self::url($module['docs_url'] ?? ''),
        ];
    }

    /**
     * Plain-text search synonyms; invalid values and duplicates are dropped.
     *
     * @param mixed $keywords Raw keyword list.
     * @return string[]
     */
    private static function keywords($keywords): array
    {
        $normalized = [];

        foreach (is_array($keywords) ? $keywords : [] as $keyword) {
            $keyword = self::text($keyword);

            if ('' !== $keyword) {
                $normalized[] = $keyword;
            }
        }

        return array_values(array_unique($normalized));
    }

    /**
     * Resolve a module's badge from an ID, a plain label, or an inline array.
     *
     * @param mixed $badge  Raw badge value.
     * @param array $badges Normalized registered badges.
     * @return array{id: string, label: string, tone: string}
     */
    private static function badge($badge, array $badges): array
    {
        if (is_array($badge)) {
            $label = self::text($badge['label'] ?? '');

            return [
                'id'    => sanitize_key(is_scalar($badge['id'] ?? null) ? (string) $badge['id'] : $label),
                'label' => $label,
                'tone'  => self::tone($badge['tone'] ?? 'neutral'),
            ];
        }

        $value = is_scalar($badge) ? (string) $badge : '';
        $id    = sanitize_key($value);

        if ('' !== $id && isset($badges[$id])) {
            return $badges[$id];
        }

        // An unregistered value is used as the label itself.
        return [
            'id'    => $id,
            'label' => self::text($value),
            'tone'  => 'neutral',
        ];
    }

    /**
     * Restrict a badge tone to the ones the stylesheet knows.
     *
     * @param mixed $tone Raw tone.
     * @return string
     */
    private static function tone($tone): string
    {
        $tone = is_scalar($tone) ? sanitize_key((string) $tone) : '';

        return in_array($tone, self::BADGE_TONES, true) ? $tone : 'neutral';
    }

    /**
     * Plain single-line text from a declaration value.
     *
     * @param mixed $value Raw value.
     * @return string
     */
    private static function text($value): string
    {
        return is_scalar($value) ? sanitize_text_field((string) $value) : '';
    }

    /**
     * URL from a declaration value; unsafe schemes come back empty.
     *
     * @param mixed $value Raw value.
     * @return string
     */
    private static function url($value): string
    {
        return is_scalar($value) ? esc_url_raw((string) $value) : '';
    }

    /**
     * Display order: always-on modules first, then switchable ones, each run
     * sorted by integer order (lower first), then title, ignoring case and
     * accents. Equal orders and titles keep their declaration order (PHP 8
     * sorts are stable). Saved switch states and availability do not affect it.
     *
     * @param array $left  Left module.
     * @param array $right Right module.
     * @return int
     */
    private static function compareForDisplay(array $left, array $right): int
    {
        if ($left['toggleable'] !== $right['toggleable']) {
            return $left['toggleable'] ? 1 : -1;
        }

        if ($left['order'] !== $right['order']) {
            return $left['order'] <=> $right['order'];
        }

        return strnatcasecmp(remove_accents($left['title']), remove_accents($right['title']));
    }
}
