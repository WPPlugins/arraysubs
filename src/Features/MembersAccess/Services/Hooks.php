<?php

/**
 * MembersAccess Hooks
 *
 * Handles WordPress hooks for the Members Access feature.
 * Registers shortcodes, filters, and actions for content gating.
 *
 * @package ArraySubs\Features\MembersAccess\Services
 * @since 1.0.0
 */

namespace ArraySubs\Features\MembersAccess\Services;

defined('ABSPATH') || exit;

/**
 * Hooks class
 */
class Hooks
{
    /**
     * Enable auto-loading
     *
     * @var bool
     */
    public static $loadable = true;

    /**
     * Constructor
     */
    public function __construct()
    {
        // Check if Members Access is enabled in settings
        if (!$this->isEnabled()) {
            return;
        }

        // Initialize services
        add_action('init', [$this, 'init'], 15);

        // Register before WooCommerce builds the account download list or serves a file.
        $download_manager = new DownloadManager();
        add_filter('woocommerce_customer_get_downloadable_products', [$download_manager, 'addSubscriptionDownloads'], 20, 1);
        add_action('woocommerce_account_downloads_column_download-expires', [$download_manager, 'renderDownloadExpiry']);
        add_action('template_redirect', [$download_manager, 'handleDownloadRequest']);

        // Register shortcodes
        add_action('init', [$this, 'registerShortcodes']);
        add_filter('arraysubs_shortcode_registry', [$this, 'addShortcodeRegistry']);

        // Content filtering hooks
        add_filter('the_content', [$this, 'filterContent'], 999);
        add_filter('the_title', [$this, 'filterArchiveTitle'], 20, 2);
        add_action('template_redirect', [$this, 'checkUrlRestrictions']);

        // Archive filtering - hide restricted posts
        add_filter('posts_where', [$this, 'filterArchiveQuery'], 10, 2);
        add_filter('query_loop_block_query_vars', [new ContentGating(), 'filterQueryBlockArgs']);

        // Role assignment hooks (subscription status changes)
        add_action('arraysubs_data_status_changed', [$this, 'onSubscriptionStatusChanged'], 10, 3);
        add_action('arraysubs_plan_switch_completed', [$this, 'onPlanSwitchCompleted'], 10, 5);
        add_action('arraysubs_settings_updated', [$this, 'onPauseAccessSettingsUpdated'], 10, 3);

        // Enqueue assets for admin
        add_action('admin_enqueue_scripts', [$this, 'enqueueAdminAssets'], 100);

        // My Account download usage display
    }

    /**
     * Add Members Access shortcodes to the shared registry.
     *
     * @param array $shortcodes Existing shortcode registry.
     * @return array
     */
    public function addShortcodeRegistry(array $shortcodes): array
    {
        $shortcodes[] = [
            'tag' => 'arraysubs_restrict',
            'title' => __('Content Restriction', 'arraysubs'),
            'description' => __('Restrict wrapped content based on subscription status, purchases, features, roles, and login state.', 'arraysubs'),
            'availability' => 'free',
            'group' => __('Membership', 'arraysubs'),
            'usage' => '[arraysubs_restrict status="active,trial"]Premium content[/arraysubs_restrict]',
            'examples' => [
                '[arraysubs_restrict status="active"]Active subscriber content[/arraysubs_restrict]',
                '[arraysubs_restrict products="123,456" message="Subscribe to view this section."]Members-only content[/arraysubs_restrict]',
            ],
            'attributes' => [
                ['name' => 'status', 'description' => __('Subscription statuses to allow, such as active, trial, or paused.', 'arraysubs')],
                ['name' => 'products', 'description' => __('Comma-separated subscription product IDs the customer must have.', 'arraysubs')],
                ['name' => 'variations', 'description' => __('Comma-separated subscription variation IDs the customer must have.', 'arraysubs')],
                ['name' => 'purchased', 'description' => __('Comma-separated purchased product IDs required for access.', 'arraysubs')],
                ['name' => 'lifetime_spent', 'description' => __('Minimum customer lifetime spend required.', 'arraysubs')],
                ['name' => 'feature', 'description' => __('Feature Manager entitlement key to evaluate.', 'arraysubs')],
                ['name' => 'feature_min', 'description' => __('Minimum feature value required when using the feature attribute.', 'arraysubs')],
                ['name' => 'roles', 'description' => __('Comma-separated WordPress roles that are allowed to view the content.', 'arraysubs')],
                ['name' => 'condition', 'description' => __('Match all conditions (and) or any condition (or); case-insensitive.', 'arraysubs')],
                ['name' => 'message', 'description' => __('Message shown when access is denied.', 'arraysubs')],
                ['name' => 'redirect', 'description' => __('Optional redirect URL for unauthorized visitors.', 'arraysubs')],
                ['name' => 'login_required', 'description' => __('Require login before checking the selected conditions. Login alone grants access only when no other conditions are set.', 'arraysubs')],
            ],
        ];

        return $shortcodes;
    }

    /**
     * Check if Members Access is enabled
     *
     * @return bool
     */
    private function isEnabled(): bool
    {
        return arraysubs_is_members_access_enabled();
    }

    /**
     * Initialize services after WordPress is fully loaded
     *
     * @return void
     */
    public function init(): void
    {
        // Initialize any services that need WordPress to be fully loaded
    }

    /**
     * Register shortcodes
     *
     * @return void
     */
    public function registerShortcodes(): void
    {
        add_shortcode('arraysubs_restrict', [$this, 'restrictContentShortcode']);
    }

    /**
     * Restrict content shortcode handler
     *
     * Usage:
     * [arraysubs_restrict status="active" products="123,456" message="Subscribe to view"]
     *   Premium content here...
     * [/arraysubs_restrict]
     *
     * @param array       $atts    Shortcode attributes.
     * @param string|null $content Shortcode content.
     * @return string
     */
    public function restrictContentShortcode($atts, $content = null): string
    {
        // Ensure $atts is an array (WordPress may pass empty string)
        $atts = is_array($atts) ? $atts : [];

        $atts = shortcode_atts([
            'status'          => '',                 // active, trial, paused, active,trial (empty = policy-qualified status)
            'products'        => '',                 // Subscription product IDs (comma-separated)
            'variations'      => '',                 // Subscription variation IDs (comma-separated)
            'purchased'       => '',                 // Purchased product IDs (any purchase, comma-separated)
            'lifetime_spent'  => '',                 // Minimum lifetime purchase amount
            'feature'         => '',                 // Feature key from Feature Manager
            'feature_min'     => '',                 // Minimum feature value required
            'feature_op'      => '>=',               // Feature operator: =, !=, >, <, >=, <=
            'aggregation'     => 'sum',              // Feature aggregation: sum, max, any
            'roles'           => '',                 // WordPress roles (comma-separated)
            'condition'       => 'and',              // Logic operator: and or or
            'message'         => '',                 // Custom message for unauthorized users
            'redirect'        => '',                 // URL to redirect unauthorized users
            'login_required'  => 'false',            // Original shortcodes use login-only; version 2 uses a prerequisite
            'show_to_admins'  => 'true',             // Always show content to admins
            'prerendered'     => '',                 // Internal: content already shortcode-expanded (skip re-running do_shortcode)
            'access_version'  => '1',                // Integrations explicitly opt into version 2 access semantics
        ], $atts, 'arraysubs_restrict');

        // When the caller passes already-rendered content (e.g. the Elementor
        // container integration), skip the second do_shortcode pass on grant.
        $render = static function ($value) use ($atts) {
            return ($atts['prerendered'] === 'true') ? $value : do_shortcode($value);
        };

        // Ensure content is a string
        $content = is_string($content) ? $content : '';

        if (!arraysubs_is_members_access_enabled()) {
            return $render($content);
        }

        RestrictionCache::markUncacheable('gate');

        $user_id = get_current_user_id();

        // Always show to admins if enabled
        if ($atts['show_to_admins'] === 'true' && current_user_can('manage_options')) {
            return $render($content);
        }

        // Preserve existing authored shortcodes and old editor settings. Their
        // login-only switch deliberately bypassed all member conditions.
        if ((int) $atts['access_version'] < 2 && $atts['login_required'] === 'true') {
            return $user_id > 0
                ? $render($content)
                : $this->getAccessDeniedMessage($atts, 'login_required');
        }

        // Build conditions from shortcode attributes
        $conditions = $this->buildConditionsFromShortcode($atts);

        // Login is a prerequisite, never an alternative inside the ANY group.
        // Populated member conditions cannot be evaluated for anonymous visitors.
        $login_denied = (int) $atts['access_version'] >= 2 && $user_id <= 0
            && ($atts['login_required'] === 'true' || !empty($conditions['rules']));

        // If no conditions specified, show content (no restrictions)
        if (empty($conditions['rules']) && !$login_denied) {
            return $render($content);
        }

        // Evaluate conditions
        $evaluator = new ConditionEvaluator();
        $has_access = !$login_denied && $evaluator->evaluate($user_id, $conditions);

        if ($has_access) {
            return $render($content);
        }

        // Handle redirect
        if (!empty($atts['redirect'])) {
            // Only redirect on frontend, not in admin/REST
            if (!is_admin() && !defined('REST_REQUEST')) {
                wp_safe_redirect(esc_url($atts['redirect']));
                exit;
            }
        }

        return $this->getAccessDeniedMessage($atts, $login_denied ? 'login_required' : 'no_access');
    }

    /**
     * Build conditions array from shortcode attributes
     *
     * @param array $atts Shortcode attributes.
     * @return array
     */
    private function buildConditionsFromShortcode(array $atts): array
    {
        $conditions = [
            'logic' => arraysubs_normalize_condition_logic($atts['condition'] ?? null),
            'rules' => [],
        ];

        // Subscription status condition (only if explicitly set)
        if (!empty($atts['status'])) {
            $statuses = array_map('trim', explode(',', $atts['status']));
            $conditions['rules'][] = [
                'type'     => 'subscription_status',
                'statuses' => $statuses,
            ];
        }

        // Product-specific subscription condition
        if (!empty($atts['products'])) {
            $product_ids = array_map('absint', explode(',', $atts['products']));
            $product_ids = array_filter($product_ids);
            if (!empty($product_ids)) {
                $conditions['rules'][] = [
                    'type'        => 'has_active_subscription',
                    'product_ids' => $product_ids,
                ];
            }
        }

        // Variation-specific subscription condition
        if (!empty($atts['variations'])) {
            $variation_ids = array_map('absint', explode(',', $atts['variations']));
            $variation_ids = array_filter($variation_ids);
            if (!empty($variation_ids)) {
                $conditions['rules'][] = [
                    'type'          => 'has_subscription_variation',
                    'variation_ids' => $variation_ids,
                ];
            }
        }

        // Purchased product condition (any purchase, not just subscriptions)
        if (!empty($atts['purchased'])) {
            $purchased_ids = array_map('absint', explode(',', $atts['purchased']));
            $purchased_ids = array_filter($purchased_ids);
            if (!empty($purchased_ids)) {
                $conditions['rules'][] = [
                    'type'        => 'purchased_product',
                    'product_ids' => $purchased_ids,
                ];
            }
        }

        // Lifetime spent condition
        if ($atts['lifetime_spent'] !== '' && is_numeric($atts['lifetime_spent'])) {
            $conditions['rules'][] = [
                'type'     => 'lifetime_spent',
                'operator' => '>=',
                'amount'   => floatval($atts['lifetime_spent']),
            ];
        }

        // Feature value condition
        if (!empty($atts['feature'])) {
            $operator = in_array($atts['feature_op'], ['=', '!=', '>', '<', '>=', '<='], true)
                ? $atts['feature_op']
                : '>=';
            $aggregation = in_array(strtolower(trim($atts['aggregation'])), ['sum', 'max', 'any'], true)
                ? $atts['aggregation']
                : 'sum';

            $conditions['rules'][] = [
                'type'        => 'feature_value',
                'feature_key' => sanitize_text_field($atts['feature']),
                'operator'    => $operator,
                'value'       => is_numeric($atts['feature_min']) ? floatval($atts['feature_min']) : 1,
                'aggregation' => $aggregation,
            ];
        }

        // Role-based condition
        if (!empty($atts['roles'])) {
            $roles = array_map('trim', explode(',', $atts['roles']));
            $roles = array_filter($roles);
            if (!empty($roles)) {
                $conditions['rules'][] = [
                    'type'  => 'user_role',
                    'roles' => $roles,
                ];
            }
        }

        return $conditions;
    }

    /**
     * Get access denied message
     *
     * @param array  $atts   Shortcode attributes.
     * @param string $reason Denial reason: login_required, no_access.
     * @return string
     */
    private function getAccessDeniedMessage(array $atts, string $reason): string
    {
        $message = arraysubs_restricted_message_for_display((string) ($atts['message'] ?? ''));

        $class = 'arraysubs-restricted-content';
        if ($reason === 'login_required') {
            $class .= ' arraysubs-login-required';
        }

        return sprintf(
            '<div class="%s">%s</div>',
            esc_attr($class),
            wp_kses_post(wpautop($message))
        );
    }

    /**
     * Filter post content based on restrictions
     *
     * @param string $content Post content.
     * @return string
     */
    public function filterContent(string $content): string
    {
        // Skip in admin or REST context
        if (is_admin() || defined('REST_REQUEST')) {
            return $content;
        }

        $post_id = get_the_ID();
        if (!$post_id) {
            return $content;
        }

        // Check if this post has restrictions
        $content_gating = new ContentGating();
        $user_id = get_current_user_id();

        if (!$content_gating->canUserAccessPost($user_id, $post_id)) {
            RestrictionCache::markUncacheable('post');
            return $content_gating->getRestrictedMessage($post_id);
        }

        // A member's copy of restricted content is just as visitor-specific.
        if (!RestrictionCache::isMarked() && $content_gating->isRestricted($post_id)) {
            RestrictionCache::markUncacheable('post');
        }

        return $content;
    }

    /** Add the selected lock indicator only to denied post titles in a listing. */
    public function filterArchiveTitle(string $title, int $post_id = 0): string
    {
        // Other blocks reuse titles for image labels and screen-reader links.
        $block_name = \WP_Block_Supports::$block_to_render['blockName'] ?? '';
        if ($title === '' || $post_id <= 0 || is_admin() || is_singular() || is_feed()
            || (defined('REST_REQUEST') && REST_REQUEST) || !in_the_loop()
            || $post_id !== get_the_ID() || ($block_name !== '' && $block_name !== 'core/post-title')) {
            return $title;
        }

        $rule = (new ContentGating())->getDeniedCptRule(get_current_user_id(), $post_id);
        if (($rule['archive_behavior'] ?? '') !== 'show_lock') {
            return $title;
        }

        RestrictionCache::markUncacheable('post');

        return $title . sprintf(
            ' <svg class="arraysubs-restricted-post-lock" role="img" aria-label="%s" width="1em" height="1em" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"></rect><path d="M7 11V7a5 5 0 0 1 10 0v4"></path></svg>',
            esc_attr__('Restricted content', 'arraysubs')
        );
    }

    /**
     * Check URL-based restrictions on template redirect
     *
     * @return void
     */
    public function checkUrlRestrictions(): void
    {
        // Skip in admin
        if (is_admin()) {
            return;
        }

        $url_restrictor = new UrlRestrictor();
        if ($url_restrictor->checkCurrentUrl() || !is_singular() || is_feed()) {
            return;
        }

        $gating = new ContentGating();
        $user_id = get_current_user_id();
        $rule = $gating->getDeniedCptRule($user_id, (int) get_queried_object_id());
        if ($rule && in_array((string) ($rule['action'] ?? 'message'), ['redirect', '403'], true)) {
            $rule['message'] = arraysubs_rule_restricted_message_for_display($rule, $user_id, arraysubs_get_rule_unlock_timestamp($rule, $user_id));
            (new RestrictionResponse())->deny($rule);
        }
    }

    /**
     * Handle subscription status change for role assignment
     *
     * @param int    $subscription_id Subscription ID.
     * @param string $new_status      New status.
     * @param string $old_status      Old status.
     * @return void
     */
    public function onSubscriptionStatusChanged(int $subscription_id, string $new_status, string $old_status): void
    {
        $role_manager = new RoleManager();
        $role_manager->handleStatusChange($subscription_id, $new_status, $old_status);
    }

    /**
     * Reconcile cached conditions and WordPress roles when the merchant changes
     * the entitlement policy for subscriptions that are already paused.
     */
    public function onPauseAccessSettingsUpdated(array $settings, array $previous, array $changed_keys): void
    {
        if (!in_array('pause_subscription.access_during_pause', $changed_keys, true)) {
            return;
        }

        ConditionEvaluator::clearCache();
        ScheduleEvaluator::clearCache();

        $subscription_ids = get_posts([
            'post_type'      => 'arraysubs_data',
            'post_status'    => 'arraysubs-paused',
            'posts_per_page' => -1,
            'fields'         => 'ids',
            'no_found_rows'  => true,
        ]);
        $customer_ids = [];

        foreach ($subscription_ids as $subscription_id) {
            $customer_id = absint(get_post_meta($subscription_id, '_customer_id', true));
            if ($customer_id > 0) {
                $customer_ids[$customer_id] = true;
            }
        }

        $role_manager = new RoleManager();
        foreach (array_keys($customer_ids) as $customer_id) {
            $role_manager->syncUserRoles((int) $customer_id);
        }
    }

    /**
     * Re-evaluate role mapping rules after a plan switch changes the effective
     * subscription product without necessarily changing the status.
     *
     * @param int    $subscription_id Subscription ID.
     * @param int    $old_product_id  Old product ID.
     * @param int    $new_product_id  New product ID.
     * @param string $switch_type     Switch type.
     * @param array  $context         Optional signed-order completion context.
     * @return void
     */
    public function onPlanSwitchCompleted(
        int $subscription_id,
        int $old_product_id,
        int $new_product_id,
        string $switch_type,
        array $context = []
    ): void {
        if (!arraysubs_is_members_access_enabled()) {
            return;
        }

        unset($old_product_id, $new_product_id, $switch_type);

        $contract_key = strtolower((string) ($context['contract_key'] ?? ''));
        $is_contract_event = 1 === preg_match('/^[a-f0-9]{64}$/D', $contract_key);
        $marker_key = '_arraysubs_member_roles_switch_contract';

        if (
            $is_contract_event
            && hash_equals(
                $contract_key,
                (string) get_post_meta($subscription_id, $marker_key, true)
            )
        ) {
            return;
        }

        $customer_id = (int) get_post_meta($subscription_id, '_customer_id', true);

        if ($customer_id <= 0) {
            return;
        }

        $role_manager = new RoleManager();
        $role_manager->syncUserRoles($customer_id);

        if ($is_contract_event) {
            update_post_meta($subscription_id, $marker_key, $contract_key);
        }
    }

    /**
     * Filter archive query to hide restricted posts
     *
     * @param string    $where    WHERE clause.
     * @param \WP_Query $wp_query Query object.
     * @return string
     */
    public function filterArchiveQuery(string $where, \WP_Query $wp_query): string
    {
        $content_gating = new ContentGating();
        return $content_gating->filterArchiveQuery($where, $wp_query);
    }

    /**
     * Enqueue admin assets
     *
     * @param string $hook Current admin page hook.
     * @return void
     */
    public function enqueueAdminAssets(string $hook): void
    {
        // Only load on ArraySubs admin pages
        if (strpos($hook, 'arraysubs') === false) {
            return;
        }

        // Assets will be loaded via the main admin when needed
    }
}
