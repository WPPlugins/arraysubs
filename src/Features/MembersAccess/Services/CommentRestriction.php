<?php

/**
 * Comment Restriction Service
 *
 * Enforces members-only comment rules on the frontend.
 * Handles hiding existing comments, closing the comment form,
 * replacing the theme comments template, block-theme comment blocks,
 * and server-side submission blocking for both classic POSTs and the REST API.
 *
 * Polarity: the IF conditions of a rule describe who is ALLOWED to comment.
 * Users who do not satisfy the conditions are the ones that get restricted.
 * Administrators and comment moderators always bypass.
 *
 * Third-party hooks:
 * - arraysubs_comment_rules                 — filter the raw rules before evaluation
 * - arraysubs_comment_restriction_rules     — filter the enabled rules only
 * - arraysubs_comment_restriction_for_post  — filter the resolved restriction for a post/user
 *
 * @package ArraySubs\Features\MembersAccess\Services
 * @since 1.13.0
 */

namespace ArraySubs\Features\MembersAccess\Services;

defined('ABSPATH') || exit;

use ArraySubs\Supports\Config;
use ArraySubs\Supports\StorefrontTemplate;

/**
 * CommentRestriction class
 */
class CommentRestriction
{
    /**
     * Enable auto-loading
     *
     * @var bool
     */
    public static $loadable = true;

    /**
     * Restriction notice markup handed to the replacement comments view.
     *
     * The `comments_template` filter stores the notice here because WordPress
     * requires the template from inside `comments_template()`, where locally
     * scoped variables from our callback are not available.
     *
     * @var string
     */
    public static string $view_notice = '';

    /**
     * Whether the replacement comments view should still render the comment form.
     *
     * True for the `hide_comments` mode, where only the existing comments are
     * hidden while posting stays open.
     *
     * @var bool
     */
    public static bool $view_show_comment_form = false;

    /** Whether the replacement view should keep the native WooCommerce review list. */
    public static bool $view_show_reviews = false;

    /**
     * Restriction modes that close the comment form.
     *
     * @var string[]
     */
    private const POSTING_BLOCKED_MODES = array('block_all', 'block_posting');

    /**
     * Restriction modes that hide existing comments.
     *
     * @var string[]
     */
    private const COMMENTS_HIDDEN_MODES = array('block_all', 'hide_comments');

    /**
     * Condition evaluator instance
     *
     * @var ConditionEvaluator
     */
    private ConditionEvaluator $evaluator;

    /**
     * Schedule evaluator instance
     *
     * @var ScheduleEvaluator
     */
    private ScheduleEvaluator $schedule_evaluator;

    /**
     * Cached rules for the current request
     *
     * @var array|null
     */
    private ?array $rules_cache = null;

    /**
     * Cached restriction results per "post_user" key
     *
     * @var array
     */
    private array $restriction_cache = array();

    /** Comment-bearing posts used by public, unscoped comment queries. */
    private ?array $comment_post_ids = null;

    /**
     * Posts whose notice has already been rendered OUTSIDE the comments area.
     *
     * Only the paths that emit the notice somewhere other than the comments
     * area itself set this — the content fallback and the WooCommerce reviews
     * tab. Everything that renders inside the comments area reads it (so it
     * never repeats a notice the visitor has already seen) but must not set it:
     * on a block theme the wrapping comments block renders after its children,
     * and would otherwise discard the notice a child had just emitted.
     *
     * @var array<int, bool>
     */
    private array $notice_rendered = array();

    /**
     * Constructor
     */
    public function __construct(bool $register_hooks = true)
    {
        $this->evaluator = new ConditionEvaluator('interact');
        $this->schedule_evaluator = new ScheduleEvaluator();
        if (!$register_hooks) {
            return;
        }
        if (! $this->isEnabled()) {
            return;
        }

        $this->evaluator          = new ConditionEvaluator('interact');
        $this->schedule_evaluator = new ScheduleEvaluator();

        // Classic theme comment output.
        add_filter('comments_open', array($this, 'filterCommentsOpen'), 20, 2);
        add_filter('comments_array', array($this, 'filterCommentsArray'), 20, 2);
        add_filter('get_comments_number', array($this, 'filterCommentsNumber'), 20, 2);
        add_filter('comments_template', array($this, 'filterCommentsTemplate'), 20);
        add_action('comment_form_comments_closed', array($this, 'renderClosedCommentsNotice'));

        // Fallback for themes that skip the comments area entirely, and for the
        // WooCommerce reviews tab, which is dropped when reviews are closed.
        add_filter('the_content', array($this, 'appendOrphanedRestrictionNotice'), 999);
        add_filter('woocommerce_product_tabs', array($this, 'filterProductReviewsTab'), 98);

        // Block themes / the Comments block.
        add_filter('pre_render_block', array($this, 'filterProductReviewBlocks'), 20, 3);
        add_filter('render_block', array($this, 'filterCommentBlocks'), 20, 2);

        // Server-side hard blocks — these are the ones that cannot be bypassed.
        add_action('comment_closed', array($this, 'blockClosedCommentSubmission'));
        add_filter('preprocess_comment', array($this, 'blockRestrictedCommentSubmission'), 5);
        add_filter('rest_pre_insert_comment', array($this, 'blockRestrictedRestComment'), 10, 2);

        // Filter read queries before their cache keys, counts and pages are built.
        add_filter('rest_comment_query', array($this, 'filterPublicCommentQuery'));
        add_filter('widget_comments_args', array($this, 'filterPublicCommentQuery'));
        add_filter('comment_feed_where', array($this, 'filterCommentFeedWhere'));
        add_filter('rest_request_before_callbacks', array($this, 'protectRestCommentRead'), 10, 3);
        add_filter('rest_dispatch_request', array($this, 'filterStoreReviewRequest'), 10, 4);
        add_filter('woocommerce_structured_data_product', array($this, 'filterProductReviewSchema'), 20, 2);

        // Frontend styles for the restriction notice.
        add_action('wp_enqueue_scripts', array($this, 'enqueueFrontendStyles'));
    }

    /**
     * Check if comment restrictions are enabled
     *
     * @return bool
     */
    private function isEnabled(): bool
    {
        return arraysubs_is_members_access_enabled();
    }

    // ─────────────────────────────────────────────────────────
    // Rule Loading & Matching
    // ─────────────────────────────────────────────────────────

    /**
     * Get comment rules from settings (cached per request)
     *
     * @return array
     */
    private function getRules(): array
    {
        if (null === $this->rules_cache) {
            $rules = arraysubs_get_setting('members_access.comment_rules', array());

            if (! is_array($rules)) {
                $rules = array();
            }

            /**
             * Filter the raw comment restriction rules before evaluation.
             *
             * @since 1.13.0
             *
             * @param array $rules The raw comment rules from settings.
             */
            $this->rules_cache = (array) apply_filters('arraysubs_comment_rules', $rules);
        }

        return $this->rules_cache;
    }

    /**
     * Get enabled rules only (public, filterable)
     *
     * @return array
     */
    public function getEnabledRules(): array
    {
        $enabled_rules = array_values(
            array_filter(
                $this->getRules(),
                function ($rule) {
                    return is_array($rule) && ! empty($rule['enabled']);
                }
            )
        );

        /**
         * Filter enabled comment restriction rules.
         *
         * @since 1.13.0
         *
         * @param array              $enabled_rules Enabled rules only.
         * @param array              $all_rules     All configured comment rules.
         * @param CommentRestriction $service       Current restriction service instance.
         */
        return apply_filters('arraysubs_comment_restriction_rules', $enabled_rules, $this->getRules(), $this);
    }

    public function getMatchingRuleCount(int $post_id): int
    {
        $post = get_post($post_id);
        if (!$post) {
            return 0;
        }
        $count = PostRestrictionConfig::isActive(PostRestrictionGate::getConfig($post_id)) ? 1 : 0;
        foreach ($this->getEnabledRules() as $rule) {
            if ($this->ruleAppliesToPost($rule, $post)) {
                ++$count;
            }
        }
        return $count;
    }

    /** Highest configured target, without applying a response or changing hooks. */
    public function getMatchingRule(int $post_id): ?array
    {
        $config = PostRestrictionGate::getConfig($post_id);
        if (PostRestrictionConfig::isActive($config)) {
            return ['enabled' => true, 'source' => 'post_config', 'source_post_id' => $post_id, 'post_config' => $config, 'conditions' => PostRestrictionConfig::buildConditions($config)];
        }
        $post = get_post($post_id);
        if ($post) {
            foreach (array_reverse($this->getEnabledRules()) as $rule) {
                if ($this->ruleAppliesToPost($rule, $post)) {
                    return $rule;
                }
            }
        }
        return null;
    }

    /**
     * Resolve the restriction rule that applies to a post for a user
     *
     * The highest-order enabled rule whose target covers the post decides access,
     * whether its conditions and schedule allow or deny the user.
     *
     * @param int $post_id Post ID.
     * @param int $user_id User ID (0 for guests).
     * @return array|null The restricting rule, or null when unrestricted.
     */
    public function getRestrictionForPost(int $post_id, int $user_id, ?int $subscription_id = null): ?array
    {
        if (!arraysubs_is_members_access_enabled()) {
            return null;
        }

        $post_id = absint($post_id);
        $user_id = absint($user_id);

        $cache_key = $post_id . '_' . $user_id . '_' . ($subscription_id ?? 'all');
        if (array_key_exists($cache_key, $this->restriction_cache)) {
            return $this->restriction_cache[$cache_key];
        }

        $restriction = null;
        $post_access = $post_id > 0 ? PostRestrictionGate::decide($user_id, $post_id, 'interact', $subscription_id) : null;

        if (false === $post_access) {
            $config = PostRestrictionGate::getConfig($post_id);
            $restriction = array(
                'restriction_mode' => 'block_all',
                'message' => PostRestrictionConfig::message($config),
                'custom_message_enabled' => true,
            );
        } elseif (null === $post_access && $post_id > 0 && ! $this->isPrivilegedUser($user_id)) {
            $post = get_post($post_id);

            if ($post instanceof \WP_Post) {
                foreach (array_reverse($this->getEnabledRules()) as $rule) {
                    if (! $this->ruleAppliesToPost($rule, $post)) {
                        continue;
                    }

                    $qualifies = (new ConditionEvaluator('interact', $subscription_id))->evaluate($user_id, (array) ($rule['conditions'] ?? array()));

                    if ($qualifies && ! (new ScheduleEvaluator('interact', $subscription_id))->isScheduleSatisfied($user_id, $rule)) {
                        $qualifies = false;
                    }

                    if (! $qualifies) {
                        $restriction = $rule;
                    }
                    break;
                }
            }
        }

        /**
         * Filter the comment restriction resolved for a post and user.
         *
         * Return null to grant access, or a rule array to restrict.
         *
         * @since 1.13.0
         *
         * @param array|null $restriction The matching restriction rule, or null.
         * @param int        $post_id     Post ID.
         * @param int        $user_id     User ID (0 for guests).
         */
        $restriction = apply_filters('arraysubs_comment_restriction_for_post', $restriction, $post_id, $user_id);

        if (! is_array($restriction)) {
            $restriction = null;
        }

        $this->restriction_cache[$cache_key] = $restriction;

        return $restriction;
    }

    /**
     * Check whether a rule's target scope covers a post
     *
     * @param array    $rule Rule configuration.
     * @param \WP_Post $post Post object.
     * @return bool
     */
    private function ruleAppliesToPost(array $rule, \WP_Post $post): bool
    {
        $target_type = $rule['target_type'] ?? 'all';

        switch ($target_type) {
            case 'all':
                return true;

            case 'post_type':
                $post_types = array_map('sanitize_key', (array) ($rule['post_types'] ?? array()));

                return in_array($post->post_type, $post_types, true);

            case 'taxonomy':
                $taxonomy = sanitize_key((string) ($rule['taxonomy'] ?? ''));
                $term_ids = array_map('absint', (array) ($rule['term_ids'] ?? array()));

                if (empty($taxonomy)) {
                    return false;
                }

                $post_terms = wp_get_object_terms($post->ID, $taxonomy, array('fields' => 'ids'));
                if (is_wp_error($post_terms) || empty($post_terms)) {
                    return false;
                }

                if (empty($term_ids)) {
                    // Any term in this taxonomy.
                    return true;
                }

                return ! empty(array_intersect(array_map('absint', $post_terms), $term_ids));

            case 'specific_posts':
                $post_ids = array_map('absint', (array) ($rule['post_ids'] ?? array()));

                return in_array((int) $post->ID, $post_ids, true);

            default:
                return false;
        }
    }

    /**
     * Check whether a user always bypasses comment restrictions
     *
     * @param int $user_id User ID (0 for guests).
     * @return bool
     */
    private function isPrivilegedUser(int $user_id): bool
    {
        if ($user_id <= 0) {
            return false;
        }

        return user_can($user_id, 'moderate_comments') || user_can($user_id, 'manage_options');
    }

    // ─────────────────────────────────────────────────────────
    // Restriction Mode Helpers
    // ─────────────────────────────────────────────────────────

    /**
     * Get the restriction mode configured on a rule
     *
     * @param array $rule Rule configuration.
     * @return string
     */
    private function getRestrictionMode(array $rule): string
    {
        $mode = sanitize_key((string) ($rule['restriction_mode'] ?? 'block_all'));

        return in_array($mode, array('block_all', 'block_posting', 'hide_comments'), true) ? $mode : 'block_all';
    }

    /**
     * Check whether posting is blocked for a post
     *
     * @param int $post_id Post ID.
     * @param int $user_id User ID (0 for guests).
     * @return array|null The restricting rule when posting is blocked, otherwise null.
     */
    private function getPostingBlockRule(int $post_id, int $user_id): ?array
    {
        $rule = $this->getRestrictionForPost($post_id, $user_id);

        if (null === $rule) {
            return null;
        }

        return in_array($this->getRestrictionMode($rule), self::POSTING_BLOCKED_MODES, true) ? $rule : null;
    }

    /**
     * Check whether existing comments are hidden for a post
     *
     * @param int $post_id Post ID.
     * @param int $user_id User ID (0 for guests).
     * @return array|null The restricting rule when comments are hidden, otherwise null.
     */
    private function getCommentsHiddenRule(int $post_id, int $user_id): ?array
    {
        $rule = $this->getRestrictionForPost($post_id, $user_id);

        if (null === $rule) {
            return null;
        }

        return in_array($this->getRestrictionMode($rule), self::COMMENTS_HIDDEN_MODES, true) ? $rule : null;
    }

    /** Resolve hidden posts without filtering unrelated internal comment queries. */
    private function getHiddenCommentPostIds(array $post_ids = array()): array
    {
        if (empty($post_ids)) {
            if (null === $this->comment_post_ids) {
                global $wpdb;
                $gate_clause = '';
                if (! $this->getEnabledRules()) {
                    // Without comment rules, only explicitly gated content can hide comments.
                    $gate_clause = $wpdb->prepare(
                        " AND EXISTS (SELECT 1 FROM {$wpdb->postmeta} m WHERE m.meta_key = %s AND m.meta_value = %s
                            AND (m.post_id = p.ID OR (p.post_type = %s AND m.post_id = p.post_parent)))",
                        PostRestrictionConfig::META_ENABLED, '1', 'product_variation'
                    );
                }
                $this->comment_post_ids = array_map('intval', $wpdb->get_col(
                    $wpdb->prepare(
                        "SELECT DISTINCT c.comment_post_ID FROM {$wpdb->comments} c
                            INNER JOIN {$wpdb->posts} p ON p.ID = c.comment_post_ID WHERE c.comment_post_ID > %d",
                        0
                    ) . $gate_clause
                ));
            }
            $post_ids = $this->comment_post_ids;
        }

        $user_id = get_current_user_id();
        _prime_post_caches($post_ids, false, true);
        return array_values(array_filter($post_ids, function ($post_id) use ($user_id) {
            return null !== $this->getCommentsHiddenRule((int) $post_id, $user_id);
        }));
    }

    /** Exclude hidden comments before WordPress calculates results and totals. */
    public function filterPublicCommentQuery(array $args): array
    {
        $post_ids = ! empty($args['post_id']) ? wp_parse_id_list($args['post_id'])
            : wp_parse_id_list($args['post__in'] ?? array());
        $hidden = $this->getHiddenCommentPostIds($post_ids);
        if ($hidden) {
            $args['post__not_in'] = array_values(array_unique(array_merge(
                wp_parse_id_list($args['post__not_in'] ?? array()), $hidden
            )));
        }
        return $args;
    }

    /** Comment feeds use a separate SQL query rather than WP_Comment_Query. */
    public function filterCommentFeedWhere(string $where): string
    {
        $hidden = $this->getHiddenCommentPostIds();
        if ($hidden) {
            global $wpdb;
            $placeholders = implode(',', array_fill(0, count($hidden), '%d'));
            $where .= $wpdb->prepare(" AND {$wpdb->comments}.comment_post_ID NOT IN ($placeholders)", ...$hidden);
        }
        return $where;
    }

    /** Protect individual public comment reads, preserving earlier responses and writes. */
    public function protectRestCommentRead($response, $handler, \WP_REST_Request $request)
    {
        if (null !== $response || ! in_array($request->get_method(), array('GET', 'HEAD'), true)
            || ! preg_match('#^/wp/v2/comments/(\d+)/?$#', $request->get_route(), $matches)) {
            return $response;
        }
        $comment = get_comment((int) $matches[1]);
        $rule = $comment ? $this->getCommentsHiddenRule((int) $comment->comment_post_ID, get_current_user_id()) : null;
        return null === $rule ? $response : new \WP_Error(
            'arraysubs_comment_restricted', $this->getRestrictionMessage($rule), array('status' => 403)
        );
    }

    /** Woo's public review route has no query-args filter; scope one to its callback. */
    public function filterStoreReviewRequest($result, \WP_REST_Request $request, $route, array $handler)
    {
        if (null !== $result || ! in_array($request->get_method(), array('GET', 'HEAD'), true)
            || ! preg_match('#^/wc/store(?:/v1)?/products/reviews/?$#', $request->get_route())) {
            return $result;
        }
        $filter = function (\WP_Comment_Query $query) {
            if (($query->query_vars['type'] ?? '') === 'review') {
                $query->query_vars = $this->filterPublicCommentQuery($query->query_vars);
            }
        };
        add_action('pre_get_comments', $filter, 20);
        try {
            return call_user_func($handler['callback'], $request);
        } finally {
            remove_action('pre_get_comments', $filter, 20);
        }
    }

    /** Hidden reviews must also be omitted from the public product JSON-LD. */
    public function filterProductReviewSchema(array $data, $product): array
    {
        if ($product instanceof \WC_Product
            && null !== $this->getCommentsHiddenRule($product->get_id(), get_current_user_id())) {
            unset($data['review'], $data['aggregateRating']);
        }
        return $data;
    }

    /**
     * Resolve the post ID for the content currently being rendered
     *
     * Never assumes the global post is set.
     *
     * @return int
     */
    private function getCurrentPostId(): int
    {
        $post_id = absint(get_the_ID());

        if ($post_id > 0) {
            return $post_id;
        }

        return absint(get_queried_object_id());
    }

    /**
     * Whether display-side filters should be skipped for the current context
     *
     * Restrictions are a frontend/REST concern — the admin screens keep
     * working normally for anyone who can reach them.
     *
     * `wp_is_serving_rest_request()` only exists from WordPress 6.5 onwards
     * while the plugin supports 6.0, so the `REST_REQUEST` constant is used as
     * the fallback on older installs.
     *
     * @return bool
     */
    private function shouldSkipDisplayContext(): bool
    {
        if (! is_admin()) {
            return false;
        }

        $is_rest_request = function_exists('wp_is_serving_rest_request')
            ? wp_is_serving_rest_request()
            : (defined('REST_REQUEST') && REST_REQUEST);

        return ! $is_rest_request;
    }

    // ─────────────────────────────────────────────────────────
    // Classic Theme Output
    // ─────────────────────────────────────────────────────────

    /**
     * Close the comment form for restricted users
     *
     * @param bool $open    Whether comments are open.
     * @param int  $post_id Post ID.
     * @return bool
     */
    public function filterCommentsOpen($open, $post_id = 0): bool
    {
        if (! $open || $this->shouldSkipDisplayContext()) {
            return (bool) $open;
        }

        $post_id = absint($post_id) ?: $this->getCurrentPostId();

        return null === $this->getPostingBlockRule($post_id, get_current_user_id());
    }

    /**
     * Hide existing comments for restricted users
     *
     * @param array $comments Comments for the post.
     * @param int   $post_id  Post ID.
     * @return array
     */
    public function filterCommentsArray($comments, $post_id = 0): array
    {
        $comments = is_array($comments) ? $comments : array();

        if (empty($comments) || $this->shouldSkipDisplayContext()) {
            return $comments;
        }

        $post_id = absint($post_id) ?: $this->getCurrentPostId();

        return null === $this->getCommentsHiddenRule($post_id, get_current_user_id()) ? $comments : array();
    }

    /**
     * Zero the comment count for restricted users
     *
     * @param int|string $count   Comment count.
     * @param int        $post_id Post ID.
     * @return int
     */
    public function filterCommentsNumber($count, $post_id = 0): int
    {
        $count = (int) $count;

        if ($count <= 0 || $this->shouldSkipDisplayContext()) {
            return $count;
        }

        $post_id = absint($post_id) ?: $this->getCurrentPostId();

        return null === $this->getCommentsHiddenRule($post_id, get_current_user_id()) ? $count : 0;
    }

    /**
     * Replace the theme comments template with the restriction notice
     *
     * Hide restricted comments, or retain a read-only WooCommerce review list
     * when its native template would otherwise return before rendering.
     *
     * @param string $theme_template Absolute path to the theme comments template.
     * @return string
     */
    public function filterCommentsTemplate($theme_template): string
    {
        $theme_template = (string) $theme_template;

        if ($this->shouldSkipDisplayContext()) {
            return $theme_template;
        }

        $post_id = $this->getCurrentPostId();
        if ($post_id <= 0 || ! $this->postHasNativeCommentsArea($post_id)) {
            return $theme_template;
        }

        // Another output path already printed the notice for this post — hand
        // back the theme template rather than repeating it here.
        if (! empty($this->notice_rendered[$post_id])) {
            return $theme_template;
        }

        $rule = $this->getRestrictionForPost($post_id, get_current_user_id());
        if (null === $rule || ('block_posting' === $this->getRestrictionMode($rule)
            && ('product' !== get_post_type($post_id) || ! $this->productHasNativeReviewsTab($post_id)))) {
            return $theme_template;
        }

        $view = StorefrontTemplate::locate('members-access/comment-restricted.php', dirname(__DIR__) . '/views/comment-restricted.php');
        if (! file_exists($view)) {
            return $theme_template;
        }

        self::$view_notice = $this->getRestrictionNotice($rule);

        // In hide_comments mode only the existing comments disappear, so the
        // replacement view still renders the comment form.
        self::$view_show_comment_form = ('hide_comments' === $this->getRestrictionMode($rule));
        self::$view_show_reviews = ('block_posting' === $this->getRestrictionMode($rule));

        // Deliberately does not set the rendered flag: this notice is emitted
        // INSIDE the comments area, and on a block theme the wrapping comments
        // block renders afterwards and would discard what was just emitted.
        return $view;
    }

    /**
     * Append the restriction notice when the theme drops the comments area
     *
     * Virtually every classic theme wraps `comments_template()` in
     * `if ( comments_open() || get_comments_number() )`. When a rule closes the
     * form *and* hides the existing comments, that guard fails, the template is
     * never loaded, and neither `comments_template` nor
     * `comment_form_comments_closed` ever fires — so the visitor would see the
     * comments silently vanish with no explanation.
     *
     * This runs only in exactly that situation: the post must genuinely have
     * had a comments area of its own (raw state), and both halves of the theme
     * guard — which are filtered by this service — must now be falsy. The
     * rendered flag then suppresses the other output paths so the notice can
     * never appear twice on the same post.
     *
     * WooCommerce products are excluded because their content renders inside
     * the Description tab — reviews are handled by filterProductReviewsTab().
     *
     * @param string $content Post content.
     * @return string
     */
    public function appendOrphanedRestrictionNotice($content): string
    {
        $content = (string) $content;

        if ($this->shouldSkipDisplayContext() || ! is_singular() || ! in_the_loop() || ! is_main_query()) {
            return $content;
        }

        $post_id = $this->getCurrentPostId();
        if ($post_id <= 0 || 'product' === get_post_type($post_id)) {
            return $content;
        }

        // Another output path already printed the notice for this post.
        if (! empty($this->notice_rendered[$post_id])) {
            return $content;
        }

        $rule = $this->getRestrictionForPost($post_id, get_current_user_id());
        if (null === $rule) {
            return $content;
        }

        // The post never had a comments area to begin with — comments are off
        // for its post type or for the post itself, so the theme is not
        // dropping anything and there is nothing to explain to the visitor.
        if (! $this->postHasNativeCommentsArea($post_id)) {
            return $content;
        }

        // The theme still renders a comments area — let the regular paths own
        // the notice so it stays in its natural position.
        if (comments_open($post_id) || get_comments_number($post_id) > 0) {
            return $content;
        }

        $this->notice_rendered[$post_id] = true;

        return $content . $this->getRestrictionNotice($rule);
    }

    /**
     * Check whether a post would natively render a comments area
     *
     * Deliberately reads the RAW comment state instead of `comments_open()`
     * and `get_comments_number()`: this class filters both accessors, so for a
     * restricted visitor they always report "closed" and "zero". Asking them
     * would make every post on the site look like one whose comments area the
     * theme had just dropped — including pages with comments switched off, post
     * types without `comments` support, and posts auto-closed by the
     * "close comments after N days" option, none of which ever had a comments
     * area to lose.
     *
     * @param int $post_id Post ID.
     * @return bool True when the post accepts comments or already has some.
     */
    private function postHasNativeCommentsArea(int $post_id): bool
    {
        $post = get_post($post_id);

        if (! $post instanceof \WP_Post) {
            return false;
        }

        if (! post_type_supports($post->post_type, 'comments')) {
            return false;
        }

        if ('open' === $post->comment_status && ! $this->isAutoClosedByAge($post)) {
            return true;
        }

        // get_comments_number() is filtered by this class, so count the
        // approved comments directly instead.
        $approved_comments = get_comments(
            array(
                'post_id' => $post_id,
                'count'   => true,
                'status'  => 'approve',
            )
        );

        return (int) $approved_comments > 0;
    }

    /** Follow WordPress's age policy, including its configurable post types. */
    private function isAutoClosedByAge(\WP_Post $post): bool
    {
        return ! _close_comments_for_old_post(true, $post->ID);
    }

    /**
     * Keep the WooCommerce reviews tab visible with the restriction notice
     *
     * WooCommerce only registers the Reviews tab when `comments_open()` is
     * true, so closing reviews for a restricted shopper removes the tab
     * outright. Restore the tab for posting restrictions and let the replacement
     * comments template render the permitted list and denial notice.
     *
     * @param array $tabs Registered product tabs.
     * @return array
     */
    public function filterProductReviewsTab($tabs): array
    {
        $tabs = is_array($tabs) ? $tabs : array();

        if ($this->shouldSkipDisplayContext()) {
            return $tabs;
        }

        $post_id = $this->getCurrentPostId();
        if ($post_id <= 0 || 'product' !== get_post_type($post_id)) {
            return $tabs;
        }

        $rule = $this->getRestrictionForPost($post_id, get_current_user_id());
        if (null === $rule) {
            return $tabs;
        }

        if (! in_array($this->getRestrictionMode($rule), self::POSTING_BLOCKED_MODES, true)) {
            return $tabs;
        }

        if (! $this->productHasNativeReviewsTab($post_id)) {
            return $tabs;
        }

        $existing = isset($tabs['reviews']) && is_array($tabs['reviews']) ? $tabs['reviews'] : array();

        $tabs['reviews'] = array(
            'title'    => $existing['title'] ?? __('Reviews', 'arraysubs'),
            'priority' => $existing['priority'] ?? 30,
            'callback' => static function () {
                comments_template();
            },
        );

        return $tabs;
    }

    /**
     * Check whether a product would natively show a Reviews tab
     *
     * WooCommerce registers the tab inside `if ( comments_open() )`, so a shop
     * with reviews switched off — or a product whose `comment_status` is
     * closed — never had one. The RAW `comment_status` is read here because
     * `comments_open()` is filtered by this class and would report closed for
     * every restricted shopper, causing a Reviews tab to be invented on
     * products that never accepted reviews.
     *
     * @param int $post_id Product post ID.
     * @return bool
     */
    private function productHasNativeReviewsTab(int $post_id): bool
    {
        if (function_exists('wc_reviews_enabled') && ! wc_reviews_enabled()) {
            return false;
        }

        $product_post = get_post($post_id);

        return $product_post instanceof \WP_Post && 'open' === $product_post->comment_status
            && ! $this->isAutoClosedByAge($product_post);
    }

    /**
     * Show the restriction notice where the closed comment form would be
     *
     * @return void
     */
    public function renderClosedCommentsNotice(): void
    {
        if ($this->shouldSkipDisplayContext()) {
            return;
        }

        $post_id = $this->getCurrentPostId();
        if ($post_id <= 0 || ! $this->postHasNativeCommentsArea($post_id)) {
            return;
        }

        // Another output path already printed the notice for this post.
        if (! empty($this->notice_rendered[$post_id])) {
            return;
        }

        $rule = $this->getPostingBlockRule($post_id, get_current_user_id());
        if (null === $rule) {
            return;
        }

        // Deliberately does not set the rendered flag: comment_form() runs
        // inside the comment form block on a block theme, whose wrapper renders
        // afterwards and would discard the notice this just echoed.
        echo wp_kses_post($this->getRestrictionNotice($rule));
    }

    // ─────────────────────────────────────────────────────────
    // Block Themes / Comments Block
    // ─────────────────────────────────────────────────────────

    /** Enforce modern review reading and posting separately, before child queries run. */
    public function filterProductReviewBlocks($pre_render, array $parsed_block, $parent_block)
    {
        $name = $parsed_block['blockName'] ?? '';
        $read_blocks = array(
            'woocommerce/product-review-template', 'woocommerce/product-reviews-title',
            'woocommerce/product-reviews-pagination', 'woocommerce/product-reviews-pagination-previous',
            'woocommerce/product-reviews-pagination-numbers', 'woocommerce/product-reviews-pagination-next',
        );
        if (null !== $pre_render || $this->shouldSkipDisplayContext()
            || ($name !== 'woocommerce/product-reviews' && ! in_array($name, $read_blocks, true))) {
            return $pre_render;
        }

        $context = $parent_block instanceof \WP_Block ? $parent_block->context : array();
        $post_id = absint($context['postId'] ?? $this->getCurrentPostId());
        $rule = $this->getRestrictionForPost($post_id, get_current_user_id());
        if (null === $rule || 'product' !== get_post_type($post_id)) {
            return $pre_render;
        }

        $mode = $this->getRestrictionMode($rule);
        if (in_array($name, $read_blocks, true)) {
            if (! in_array($mode, self::COMMENTS_HIDDEN_MODES, true)) {
                return $pre_render;
            }
            return $name === 'woocommerce/product-review-template' ? $this->getRestrictionNotice($rule) : '';
        }
        if (empty($parsed_block['innerBlocks']) || ! $this->productHasNativeReviewsTab($post_id)) {
            return $pre_render;
        }
        if ($mode === 'block_all') {
            return $this->getRestrictionNotice($rule);
        }
        if ($mode !== 'block_posting') {
            return $pre_render;
        }

        $context += array('postId' => $post_id, 'postType' => 'product');
        $block = new \WP_Block($parsed_block, $context);
        // Skip only the outer callback's comments_open() guard; children retain
        // native rendering, pagination, assets and server-side posting checks.
        $html = new \WP_HTML_Tag_Processor($block->render(array('dynamic' => false)));
        if ($html->next_tag()) {
            $html->set_attribute('data-wp-interactive', 'woocommerce/product-reviews');
            $html->set_attribute('data-wp-router-region', 'woocommerce/product-reviews');
        }
        return $html->get_updated_html();
    }

    /**
     * Replace core comment blocks with the restriction notice
     *
     * @param string $block_content Rendered block HTML.
     * @param array  $parsed_block  Parsed block data.
     * @return string
     */
    public function filterCommentBlocks($block_content, $parsed_block): string
    {
        $block_content = (string) $block_content;

        if ($this->shouldSkipDisplayContext()) {
            return $block_content;
        }

        $block_name = is_array($parsed_block) ? (string) ($parsed_block['blockName'] ?? '') : '';

        $supported_blocks = array(
            'core/comments',
            'core/comments-query-loop',
            'core/comment-template',
            'core/post-comments-form',
        );

        if (! in_array($block_name, $supported_blocks, true)) {
            return $block_content;
        }

        $post_id = $this->getCurrentPostId();
        if ($post_id <= 0 || ! $this->postHasNativeCommentsArea($post_id)) {
            return $block_content;
        }

        $rule = $this->getRestrictionForPost($post_id, get_current_user_id());
        if (null === $rule) {
            return $block_content;
        }

        // The content fallback already printed the notice for this post — drop
        // the comment blocks instead of repeating it.
        if (! empty($this->notice_rendered[$post_id])) {
            return '';
        }

        $mode = $this->getRestrictionMode($rule);

        switch ($block_name) {
            // The inner comment blocks deliberately do not set the rendered
            // flag: their wrapper renders after them and would then discard
            // the notice they just emitted.
            case 'core/post-comments-form':
                return in_array($mode, self::POSTING_BLOCKED_MODES, true)
                    ? $this->getRestrictionNotice($rule)
                    : $block_content;

            case 'core/comment-template':
                return in_array($mode, self::COMMENTS_HIDDEN_MODES, true)
                    ? $this->getRestrictionNotice($rule)
                    : $block_content;

            case 'core/comments':
            case 'core/comments-query-loop':
                // Replacing the wrapper removes the form too, so only do it
                // when both the list and the form are blocked.
                if ('block_all' !== $mode) {
                    return $block_content;
                }

                $this->notice_rendered[$post_id] = true;

                return $this->getRestrictionNotice($rule);
        }

        return $block_content;
    }

    // ─────────────────────────────────────────────────────────
    // Server-Side Submission Blocking
    // ─────────────────────────────────────────────────────────

    /**
     * Replace the generic "comments are closed" failure with the rule message
     *
     * `wp_handle_comment_submission()` checks `comments_open()` before
     * `preprocess_comment` ever runs, so a restricted submission would
     * otherwise die with WordPress's generic wording instead of the message
     * the merchant configured on the rule.
     *
     * @param int $post_id Post the comment was submitted to.
     * @return void
     */
    public function blockClosedCommentSubmission($post_id): void
    {
        $post_id = absint($post_id);
        if ($post_id <= 0) {
            return;
        }

        $rule = $this->getPostingBlockRule($post_id, get_current_user_id());
        if (null === $rule) {
            return;
        }

        wp_die(
            '<p>' . wp_kses_post($this->getRestrictionMessage($rule)) . '</p>',
            esc_html__('Comment Submission Failure', 'arraysubs'),
            array(
                'response'  => 403,
                'back_link' => true,
            )
        );
    }

    /**
     * Block restricted comment submissions before they are inserted
     *
     * Covers the classic `wp-comments-post.php` endpoint and any direct POST
     * that reaches `wp_new_comment()`.
     *
     * @param array $commentdata Comment data being processed.
     * @return array
     */
    public function blockRestrictedCommentSubmission($commentdata): array
    {
        $commentdata = is_array($commentdata) ? $commentdata : array();

        $post_id = absint($commentdata['comment_post_ID'] ?? 0);
        if ($post_id <= 0) {
            return $commentdata;
        }

        $rule = $this->getPostingBlockRule($post_id, get_current_user_id());
        if (null === $rule) {
            return $commentdata;
        }

        wp_die(
            '<p>' . wp_kses_post($this->getRestrictionMessage($rule)) . '</p>',
            esc_html__('Comment Submission Failure', 'arraysubs'),
            array(
                'response'  => 403,
                'back_link' => true,
            )
        );
    }

    /**
     * Block restricted comment submissions made through the REST API
     *
     * @param array|object     $prepared_comment Comment data prepared for insertion.
     * @param \WP_REST_Request $request          REST request instance.
     * @return array|object|\WP_Error
     */
    public function blockRestrictedRestComment($prepared_comment, $request)
    {
        $post_id = 0;

        if (is_array($prepared_comment)) {
            $post_id = absint($prepared_comment['comment_post_ID'] ?? 0);
        } elseif (is_object($prepared_comment)) {
            $post_id = absint($prepared_comment->comment_post_ID ?? 0);
        }

        if ($post_id <= 0 && $request instanceof \WP_REST_Request) {
            $post_id = absint($request->get_param('post'));
        }

        if ($post_id <= 0) {
            return $prepared_comment;
        }

        $rule = $this->getPostingBlockRule($post_id, get_current_user_id());
        if (null === $rule) {
            return $prepared_comment;
        }

        return new \WP_Error(
            'arraysubs_comment_restricted',
            $this->getRestrictionMessage($rule),
            array('status' => 403)
        );
    }

    // ─────────────────────────────────────────────────────────
    // Messaging & Assets
    // ─────────────────────────────────────────────────────────

    /**
     * Build the restriction notice markup for a rule
     *
     * @param array $rule Matching restriction rule.
     * @return string
     */
    public function getRestrictionNotice(array $rule): string
    {
        return sprintf(
            '<div class="arraysubs-comment-restricted">%s</div>',
            wp_kses_post(wpautop($this->getRestrictionMessage($rule)))
        );
    }

    /**
     * Resolve the message shown to restricted users
     *
     * @param array $rule Matching restriction rule.
     * @return string
     */
    private function getRestrictionMessage(array $rule): string
    {
        return arraysubs_rule_restricted_message_for_display($rule);
    }

    /**
     * Enqueue frontend styles for the comment restriction notice
     *
     * @return void
     */
    public function enqueueFrontendStyles(): void
    {
        if (is_admin()) {
            return;
        }

        if (! is_singular()) {
            return;
        }

        if (null === $this->getRestrictionForPost($this->getCurrentPostId(), get_current_user_id())) {
            return;
        }

        $asset_file = Config::get('plugin.public_path') . 'build/comment-restriction.asset.php';
        $asset      = file_exists($asset_file)
            ? require $asset_file
            : array(
                'dependencies' => array(),
                'version'      => Config::get('plugin.version'),
            );

        wp_enqueue_style(
            'arraysubs-comment-restriction',
            Config::get('plugin.public_url') . 'build/comment-restriction.css',
            array(),
            $asset['version']
        );
    }
}
