<?php

/**
 * Content Gating Service
 *
 * Handles post/page/CPT access restrictions.
 * Manages taxonomy-based and individual post restrictions.
 *
 * @package ArraySubs\Features\MembersAccess\Services
 * @since 1.0.0
 */

namespace ArraySubs\Features\MembersAccess\Services;

defined('ABSPATH') || exit;

/**
 * ContentGating class
 */
class ContentGating
{
    private array $hidden_ids_cache = [];

    /**
     * Check if user can access a specific post
     *
     * @param int $user_id User ID.
     * @param int $post_id Post ID.
     * @return bool True if user can access.
     */
    public function canUserAccessPost(int $user_id, int $post_id): bool
    {
        if (!arraysubs_is_members_access_enabled()) {
            return true;
        }

        $post = get_post($post_id);
        if (!$post) {
            return true; // Post doesn't exist
        }

        // Per-post configurator (block-editor sidebar / classic metabox) wins over
        // every site-wide rule. The gate owns the admin bypass and the login
        // pre-check, so those never participate in the AND/OR rule logic.
        $post_decision = PostRestrictionGate::decide($user_id, $post_id);
        if ($post_decision !== null) {
            return $post_decision;
        }

        // Per-post conditions written directly to meta (no configurator payload).
        $post_restriction = $this->getPostRestriction($post_id);
        if ($post_restriction !== null) {
            $evaluator = new ConditionEvaluator();
            return $evaluator->evaluate($user_id, $post_restriction);
        }

        return $this->getDeniedCptRule($user_id, $post_id) === null;
    }

    /** The highest saved rule number owns both access and denial behavior. */
    public function getDeniedCptRule(int $user_id, int $post_id): ?array
    {
        if (!arraysubs_is_members_access_enabled()) {
            return null;
        }

        $post = get_post($post_id);
        if (!$post || PostRestrictionConfig::isActive(PostRestrictionGate::getConfig($post_id))
            || $this->getPostRestriction($post_id) !== null) {
            return null;
        }

        $evaluator = new ConditionEvaluator();
        $schedule = new ScheduleEvaluator();
        foreach (array_reverse($this->getCptRules()) as $rule) {
            if (empty($rule['enabled']) || !$this->ruleAppliesToPost($rule, $post)) {
                continue;
            }

            $conditions = $rule['conditions'] ?? ['logic' => 'and', 'rules' => []];
            if (!$evaluator->evaluate($user_id, $conditions) || !$schedule->isScheduleSatisfied($user_id, $rule)) {
                return $rule;
            }

            return null;
        }

        return null;
    }

    /** Count overlapping saved targets using the same post matcher as enforcement. */
    public function getMatchingRuleCount(int $post_id): int
    {
        $post = get_post($post_id);
        if (!$post) {
            return 0;
        }
        $count = PostRestrictionConfig::isActive(PostRestrictionGate::getConfig($post_id)) || $this->getPostRestriction($post_id) !== null ? 1 : 0;
        foreach ($this->getCptRules() as $rule) {
            if (!empty($rule['enabled']) && $this->ruleAppliesToPost($rule, $post)) {
                ++$count;
            }
        }
        return $count;
    }

    /** Return the same winning configuration used by the post gate, without rendering. */
    public function getConfiguredRule(int $post_id): ?array
    {
        $post = get_post($post_id);
        if (!$post) {
            return null;
        }
        $config = PostRestrictionGate::getConfig($post_id);
        if (PostRestrictionConfig::isActive($config)) {
            return ['source' => 'post_config', 'source_post_id' => $post_id, 'post_config' => $config, 'enabled' => true, 'conditions' => PostRestrictionConfig::buildConditions($config)];
        }
        $conditions = $this->getPostRestriction($post_id);
        if ($conditions !== null) {
            return ['source' => 'post_meta', 'source_post_id' => $post_id, 'enabled' => true, 'conditions' => $conditions];
        }
        foreach (array_reverse($this->getCptRules()) as $rule) {
            if (!empty($rule['enabled']) && $this->ruleAppliesToPost($rule, $post)) {
                $rule['source'] = 'cpt_rule';
                return $rule;
            }
        }
        return null;
    }

    /** Whether a per-post or post type rule decides who may view the post. */
    public function isRestricted(int $post_id): bool
    {
        return arraysubs_is_members_access_enabled() && $this->getConfiguredRule($post_id) !== null;
    }

    /**
     * Get per-post restriction conditions
     *
     * @param int $post_id Post ID.
     * @return array|null Conditions array or null if no restriction.
     */
    private function getPostRestriction(int $post_id): ?array
    {
        $restriction_enabled = get_post_meta($post_id, '_arraysubs_restrict_enabled', true);

        if ($restriction_enabled !== '1') {
            return null;
        }

        $conditions_json = get_post_meta($post_id, '_arraysubs_restrict_conditions', true);
        if (empty($conditions_json)) {
            return null;
        }

        $conditions = json_decode($conditions_json, true);
        if (!is_array($conditions)) {
            return null;
        }

        return $conditions;
    }

    /**
     * Get CPT restriction rules
     *
     * @return array
     */
    private function getCptRules(): array
    {
        return arraysubs_get_setting('members_access.cpt_rules', []);
    }

    /**
     * Check if a CPT rule applies to a specific post
     *
     * @param array    $rule Rule configuration.
     * @param \WP_Post $post Post object.
     * @return bool
     */
    private function ruleAppliesToPost(array $rule, \WP_Post $post): bool
    {
        $target_type = $rule['target_type'] ?? 'post_type';

        switch ($target_type) {
            case 'post_type':
                $target_post_type = $rule['post_type'] ?? '';
                return $post->post_type === $target_post_type;

            case 'taxonomy':
                $taxonomy = $rule['taxonomy'] ?? '';
                $term_ids = $rule['term_ids'] ?? [];

                if (empty($taxonomy)) {
                    return false;
                }

                if (empty($term_ids)) {
                    // All posts with any term in taxonomy
                    $post_terms = wp_get_object_terms($post->ID, $taxonomy, ['fields' => 'ids']);
                    return !empty($post_terms) && !is_wp_error($post_terms);
                }

                // Specific terms
                $post_terms = wp_get_object_terms($post->ID, $taxonomy, ['fields' => 'ids']);
                if (is_wp_error($post_terms)) {
                    return false;
                }

                return !empty(array_intersect($post_terms, $term_ids));

            case 'specific_posts':
                $post_ids = $rule['post_ids'] ?? [];
                return in_array($post->ID, $post_ids, true);

            default:
                return false;
        }
    }

    /**
     * Get restricted message for a post
     *
     * @param int $post_id Post ID.
     * @return string
     */
    public function getRestrictedMessage(int $post_id): string
    {
        // Message precedence must follow the gate: an active per-post rule wins.
        $config = PostRestrictionGate::getConfig($post_id);
        if (PostRestrictionConfig::isActive($config)) {
            return $this->formatRestrictedMessage(arraysubs_restricted_message_for_display(PostRestrictionConfig::message($config)));
        }

        // Check for per-post custom message
        $custom_message = get_post_meta($post_id, '_arraysubs_restrict_message', true);
        if (!empty($custom_message)) {
            return $this->formatRestrictedMessage(arraysubs_restricted_message_for_display((string) $custom_message));
        }

        $user_id = get_current_user_id();
        $rule = $this->getDeniedCptRule($user_id, $post_id);
        if ($rule !== null) {
            return $this->formatRestrictedMessage(
                arraysubs_rule_restricted_message_for_display($rule, $user_id, arraysubs_get_rule_unlock_timestamp($rule, $user_id))
            );
        }

        // Default message
        return $this->formatRestrictedMessage(arraysubs_restricted_message_for_display());
    }

    /**
     * Format restricted message HTML
     *
     * @param string $message Display-ready message from arraysubs_restricted_message_for_display().
     * @return string
     */
    private function formatRestrictedMessage(string $message): string
    {
        return sprintf(
            '<div class="arraysubs-restricted-content arraysubs-restricted-post">
                <div class="arraysubs-restricted-content__message">
                    %s
                </div>
            </div>',
            wp_kses_post(wpautop($message))
        );
    }

    /**
     * Process merge tags in message
     *
     * @param string $message Message with possible merge tags.
     * @return string
     */
    public function processMergeTags(string $message): string
    {
        return self::expandMergeTags($message);
    }

    /**
     * Replace the message merge tags with their current values.
     *
     * Display sites run arraysubs_translate_saved_text() before this. A
     * provider that translates the rendered page (TranslatePress) stores the
     * expanded text, so the translate dialog expands the same tags before it
     * splits a message; a provider without an output buffer (Polylang) stores
     * the saved text with the tags intact and translates it first.
     */
    public static function expandMergeTags(string $message): string
    {
        if (strpos($message, '{') === false) {
            return $message;
        }

        $tags = [
            '{site_name}'    => get_bloginfo('name'),
            '{pricing_link}' => self::pricingUrl(),
            '{login_link}'   => self::loginUrl(),
        ];

        return str_replace(array_keys($tags), array_values($tags), $message);
    }

    /** The sign-in page, returning the visitor to the page they were denied on. */
    public static function loginUrl(): string
    {
        return wp_login_url(self::loginReturnUrl());
    }

    /** The storefront page to come back to after signing in, or '' when there is none. */
    private static function loginReturnUrl(): string
    {
        if (wp_doing_cron() || (defined('WP_CLI') && WP_CLI)) {
            return '';
        }

        $method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper(sanitize_key(wp_unslash($_SERVER['REQUEST_METHOD']))) : 'GET';
        if (!is_admin() && !wp_doing_ajax() && !(defined('REST_REQUEST') && REST_REQUEST)
            && in_array($method, ['GET', 'HEAD'], true)) {
            return RestrictionResponse::currentUrl();
        }

        // Comment posts, AJAX and REST calls are sent from the page the visitor
        // is reading; admin screens have no storefront page to return to.
        $referer = (string) wp_get_raw_referer();
        $referer = $referer !== '' ? (string) wp_validate_redirect(esc_url_raw($referer), '') : '';

        return $referer !== '' && strpos($referer, admin_url()) !== 0 ? $referer : '';
    }

    /** The configured pricing page; the setting may hold a path or an absolute URL. */
    public static function pricingUrl(): string
    {
        $setting = (string) arraysubs_get_setting('members_access.default_redirect_url', '/pricing');

        return preg_match('#^https?://#i', $setting) ? $setting : home_url($setting);
    }

    /**
     * Get all accessible post IDs for a user
     *
     * @param int    $user_id   User ID.
     * @param string $post_type Post type to check.
     * @return array Array of post IDs.
     */
    public function getAccessiblePostIds(int $user_id, string $post_type = 'post'): array
    {
        // Get all published posts of this type
        $posts = get_posts([
            'post_type'      => $post_type,
            'post_status'    => 'publish',
            'posts_per_page' => -1,
            'fields'         => 'ids',
        ]);

        $accessible = [];
        foreach ($posts as $post_id) {
            if ($this->canUserAccessPost($user_id, $post_id)) {
                $accessible[] = $post_id;
            }
        }

        return $accessible;
    }

    /**
     * Get all restricted post IDs for a post type
     *
     * @param string $post_type Post type.
     * @return array Array of restricted post IDs.
     */
    public function getRestrictedPostIds(string $post_type = 'post'): array
    {
        if (!arraysubs_is_members_access_enabled()) {
            return [];
        }

        // Posts with per-post restrictions
        $restricted = get_posts([
            'post_type'      => $post_type,
            'post_status'    => 'publish',
            'posts_per_page' => -1,
            'fields'         => 'ids',
            'meta_query'     => [
                [
                    'key'   => '_arraysubs_restrict_enabled',
                    'value' => '1',
                ],
            ],
        ]);

        // Add posts restricted by CPT rules
        $cpt_rules = $this->getCptRules();

        foreach ($cpt_rules as $rule) {
            if (!isset($rule['enabled']) || !$rule['enabled']) {
                continue;
            }

            $target_type = $rule['target_type'] ?? 'post_type';

            if ($target_type === 'post_type' && ($rule['post_type'] ?? '') === $post_type) {
                // All posts of this type are restricted
                $all_posts = get_posts([
                    'post_type'      => $post_type,
                    'post_status'    => 'publish',
                    'posts_per_page' => -1,
                    'fields'         => 'ids',
                ]);
                $restricted = array_merge($restricted, $all_posts);
            }

            if ($target_type === 'taxonomy') {
                $taxonomy = $rule['taxonomy'] ?? '';
                $term_ids = $rule['term_ids'] ?? [];

                if (!empty($taxonomy)) {
                    $query_args = [
                        'post_type'      => $post_type,
                        'post_status'    => 'publish',
                        'posts_per_page' => -1,
                        'fields'         => 'ids',
                        'tax_query'      => [
                            [
                                'taxonomy' => $taxonomy,
                                'field'    => 'term_id',
                                'terms'    => !empty($term_ids) ? $term_ids : get_terms([
                                    'taxonomy' => $taxonomy,
                                    'fields'   => 'ids',
                                ]),
                            ],
                        ],
                    ];

                    $taxonomy_posts = get_posts($query_args);
                    $restricted = array_merge($restricted, $taxonomy_posts);
                }
            }

            if ($target_type === 'specific_posts') {
                $post_ids = $rule['post_ids'] ?? [];
                $restricted = array_merge($restricted, $post_ids);
            }
        }

        return array_unique($restricted);
    }

    /**
     * Filter posts_where to hide restricted posts from archives
     *
     * @param string    $where    WHERE clause.
     * @param \WP_Query $wp_query Query object.
     * @return string
     */
    public function filterArchiveQuery(string $where, \WP_Query $wp_query): string
    {
        // Only filter frontend queries
        if (is_admin() || !$wp_query->is_main_query()) {
            return $where;
        }

        // Don't filter single posts
        if ($wp_query->is_singular()) {
            return $where;
        }

        global $wpdb;
        $user_id = get_current_user_id();

        // Get IDs of posts that should be hidden
        $hidden_ids = $this->getHiddenPostIds($user_id);

        if (!empty($hidden_ids)) {
            RestrictionCache::markHiddenFromListing($wp_query, $hidden_ids);
            $ids_string = implode(',', array_map('intval', $hidden_ids));
            $where .= " AND {$wpdb->posts}.ID NOT IN ({$ids_string})";
        }

        return $where;
    }

    /** Apply archive visibility to public Query Loops without filtering internal queries. */
    public function filterQueryBlockArgs(array $args): array
    {
        if (is_admin()) {
            return $args;
        }

        $hidden = $this->getHiddenPostIds(get_current_user_id());
        if (!$hidden) {
            return $args;
        }

        $excluded = array_values(array_unique(array_merge(wp_parse_id_list($args['post__not_in'] ?? []), $hidden)));
        $args['post__not_in'] = $excluded;
        if (!empty($args['post__in'])) {
            $args['post__in'] = array_values(array_diff(wp_parse_id_list($args['post__in']), $excluded)) ?: [0];
        }
        return $args;
    }

    /**
     * Get post IDs that should be hidden from a user
     *
     * @param int $user_id User ID.
     * @return array
     */
    private function getHiddenPostIds(int $user_id): array
    {
        if (!arraysubs_is_members_access_enabled()) {
            return [];
        }

        // Try to get from cache for this request
        if (isset($this->hidden_ids_cache[$user_id])) {
            return $this->hidden_ids_cache[$user_id];
        }

        $hidden = [];
        $cpt_rules = $this->getCptRules();

        foreach ($cpt_rules as $rule) {
            if (!isset($rule['enabled']) || !$rule['enabled']) {
                continue;
            }

            $archive_behavior = $rule['archive_behavior'] ?? 'hide';
            if ($archive_behavior !== 'hide') {
                continue;
            }

            // Check if user meets conditions
            $evaluator = new ConditionEvaluator();
            $conditions = $rule['conditions'] ?? ['logic' => 'and', 'rules' => []];

            if ($evaluator->evaluate($user_id, $conditions)) {
                // Conditions pass — check dripping schedule
                $schedule_evaluator = new ScheduleEvaluator();
                if ($schedule_evaluator->isScheduleSatisfied($user_id, $rule)) {
                    continue; // User has access and schedule is met
                }
            }

            // User doesn't have access - get posts to hide
            $target_type = $rule['target_type'] ?? 'post_type';

            switch ($target_type) {
                case 'specific_posts':
                    $hidden = array_merge($hidden, array_map('absint', $rule['post_ids'] ?? []));
                    break;

                case 'post_type':
                    $post_type = $rule['post_type'] ?? '';
                    if (!empty($post_type)) {
                        $posts = get_posts([
                            'post_type'      => $post_type,
                            'post_status'    => 'publish',
                            'posts_per_page' => -1,
                            'fields'         => 'ids',
                        ]);
                        $hidden = array_merge($hidden, $posts);
                    }
                    break;

                case 'taxonomy':
                    $taxonomy = $rule['taxonomy'] ?? '';
                    $term_ids = $rule['term_ids'] ?? [];
                    $taxonomy_object = get_taxonomy($taxonomy);

                    if ($taxonomy_object && !empty($taxonomy_object->object_type)) {
                        $posts = get_posts([
                            'post_type'      => $taxonomy_object->object_type,
                            'post_status'    => 'publish',
                            'posts_per_page' => -1,
                            'fields'         => 'ids',
                            'tax_query'      => [
                                [
                                    'taxonomy'         => $taxonomy,
                                    'field'            => 'term_id',
                                    'terms'            => $term_ids,
                                    'operator'         => empty($term_ids) ? 'EXISTS' : 'IN',
                                    'include_children' => false,
                                ],
                            ],
                        ]);
                        $hidden = array_merge($hidden, $posts);
                    }
                    break;
            }
        }

        // A lower rule cannot hide content allowed by a higher rule, change its
        // archive behavior, or override an active per-post configuration.
        $candidates = array_unique($hidden);
        _prime_post_caches($candidates);
        return $this->hidden_ids_cache[$user_id] = array_values(array_filter(
            $candidates,
            function ($post_id) use ($user_id) {
                $rule = $this->getDeniedCptRule($user_id, (int) $post_id);
                return $rule !== null && ($rule['archive_behavior'] ?? 'hide') === 'hide';
            }
        ));
    }
}
