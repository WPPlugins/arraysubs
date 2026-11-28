<?php

/**
 * Access-rule conflict detection.
 *
 * A single piece of content can be covered by three different access systems:
 *
 * 1. the per-post restriction set in the editor (sidebar panel / metabox),
 * 2. a Members Access URL pattern rule,
 * 3. a Members Access CPT rule (post type, taxonomy, or specific posts).
 *
 * Whenever a site-wide rule overlaps a post that also carries its own per-post
 * restriction, the two can disagree. The per-post restriction always wins at
 * runtime (see ContentGating::canUserAccessPost), so this detector surfaces the
 * overlaps for the Access-Rule Conflicts screen instead of letting merchants
 * discover them through a mis-gated page.
 *
 * @package ArraySubs\Features\MembersAccess\Services
 */

namespace ArraySubs\Features\MembersAccess\Services;

defined('ABSPATH') || exit;

/**
 * Class AccessRuleConflictDetector
 */
class AccessRuleConflictDetector
{
    /**
     * Maximum posts inspected per detection run.
     */
    const POST_SCAN_LIMIT = 200;

    /**
     * Detect every overlap between a site-wide rule and a per-post restriction.
     *
     * @return array<int,array<string,mixed>>
     */
    public function detect(): array
    {
        $post_ids = $this->getRestrictedPostIds();

        if (empty($post_ids)) {
            return [];
        }

        return array_merge(
            $this->detectUrlRuleConflicts($post_ids),
            $this->detectCptRuleConflicts($post_ids)
        );
    }

    /**
     * Look up a single detected conflict by its id.
     *
     * @param string $conflict_id Conflict id.
     * @return array<string,mixed>|null
     */
    public function find(string $conflict_id): ?array
    {
        foreach ($this->detect() as $conflict) {
            if ($conflict['id'] === $conflict_id) {
                return $conflict;
            }
        }

        return null;
    }

    /**
     * Priority order shown on the conflicts screen, strongest first.
     *
     * @return string[]
     */
    public function priorityOrder(): array
    {
        return [
            __('Per-post restriction', 'arraysubs'),
            __('Highest saved rule number within each rule type', 'arraysubs'),
        ];
    }

    /**
     * Posts that carry a per-post restriction.
     *
     * @return int[]
     */
    private function getRestrictedPostIds(): array
    {
        $post_ids = get_posts([
            'post_type'      => 'any',
            'post_status'    => 'publish',
            'posts_per_page' => self::POST_SCAN_LIMIT,
            'fields'         => 'ids',
            'meta_query'     => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Conflict detector must find posts with per-post overrides.
                [
                    'key'   => PostRestrictionConfig::META_ENABLED,
                    'value' => '1',
                ],
            ],
        ]);

        return array_map('absint', (array) $post_ids);
    }

    /**
     * URL pattern rules that cover a post with its own restriction.
     *
     * @param int[] $post_ids Restricted post IDs.
     * @return array<int,array<string,mixed>>
     */
    private function detectUrlRuleConflicts(array $post_ids): array
    {
        $url_rules = arraysubs_get_setting('members_access.url_rules', []);

        if (empty($url_rules) || ! is_array($url_rules)) {
            return [];
        }

        $conflicts = [];

        foreach ($url_rules as $index => $url_rule) {
            if (empty($url_rule['enabled']) || (string) ($url_rule['pattern'] ?? '') === '') {
                continue;
            }

            foreach ($post_ids as $post_id) {
                $path = $this->getPostUrlPath($post_id);

                if ('' === $path || ! $this->urlMatchesRule($path, $url_rule) || $this->urlExcludedByRule($path, $url_rule)) {
                    continue;
                }

                $post_rule = $this->buildPostRule($post_id);
                if (null === $post_rule) {
                    continue;
                }

                $conflicts[] = $this->formatConflict(
                    'url_rule',
                    $post_id,
                    $path,
                    [
                        'id'                => (string) ($url_rule['id'] ?? ''),
                        'name'              => (string) ($url_rule['name'] ?? __('URL rule', 'arraysubs')),
                        'type'              => __('URL pattern rule', 'arraysubs'),
                        'scope'             => sprintf(
                            /* translators: 1: pattern type, 2: pattern. */
                            __('URL %1$s: %2$s', 'arraysubs'),
                            (string) ($url_rule['pattern_type'] ?? 'prefix'),
                            (string) ($url_rule['pattern'] ?? '')
                        ),
                        'pattern'           => (string) ($url_rule['pattern'] ?? ''),
                        'pattern_type'      => (string) ($url_rule['pattern_type'] ?? 'prefix'),
                        'order'             => $index + 1,
                        'effect'            => __('Deny when conditions fail', 'arraysubs'),
                        'conditions'        => $url_rule['conditions'] ?? ['logic' => 'and', 'rules' => []],
                        'conditions_label'  => $this->summarizeConditions($url_rule['conditions'] ?? []),
                    ],
                    $post_rule,
                    __('Per-post restrictions have higher priority than URL pattern rules.', 'arraysubs')
                );
            }
        }

        return $conflicts;
    }

    /**
     * CPT rules (post type / taxonomy / specific posts) that cover a post with
     * its own restriction.
     *
     * @param int[] $post_ids Restricted post IDs.
     * @return array<int,array<string,mixed>>
     */
    private function detectCptRuleConflicts(array $post_ids): array
    {
        $cpt_rules = arraysubs_get_setting('members_access.cpt_rules', []);

        if (empty($cpt_rules) || ! is_array($cpt_rules)) {
            return [];
        }

        $conflicts = [];

        foreach ($cpt_rules as $index => $cpt_rule) {
            if (empty($cpt_rule['enabled'])) {
                continue;
            }

            foreach ($post_ids as $post_id) {
                $post = get_post($post_id);

                if (! $post instanceof \WP_Post || ! $this->cptRuleAppliesToPost($cpt_rule, $post)) {
                    continue;
                }

                $post_rule = $this->buildPostRule($post_id);
                if (null === $post_rule) {
                    continue;
                }

                $conflicts[] = $this->formatConflict(
                    'cpt_rule',
                    $post_id,
                    $this->getPostUrlPath($post_id),
                    [
                        'id'                => (string) ($cpt_rule['id'] ?? ('index_' . $index)),
                        'index'             => (int) $index,
                        'name'              => (string) ($cpt_rule['name'] ?? __('Content rule', 'arraysubs')),
                        'type'              => $this->cptRuleTypeLabel($cpt_rule),
                        'scope'             => $this->cptRuleScopeLabel($cpt_rule),
                        'order'             => $index + 1,
                        'effect'            => $this->cptRuleEffectLabel($cpt_rule),
                        'conditions'        => $cpt_rule['conditions'] ?? ['logic' => 'and', 'rules' => []],
                        'conditions_label'  => $this->summarizeConditions($cpt_rule['conditions'] ?? []),
                    ],
                    $post_rule,
                    __('Per-post restrictions are evaluated first, so this content rule never runs for this post.', 'arraysubs')
                );
            }
        }

        return $conflicts;
    }

    /**
     * Whether a CPT rule targets a given post.
     *
     * Mirrors ContentGating::ruleAppliesToPost() so the conflict list and the
     * runtime gate agree on coverage.
     *
     * @param array    $rule CPT rule.
     * @param \WP_Post $post Post object.
     * @return bool
     */
    private function cptRuleAppliesToPost(array $rule, \WP_Post $post): bool
    {
        switch ($rule['target_type'] ?? 'post_type') {
            case 'post_type':
                return $post->post_type === ($rule['post_type'] ?? '');

            case 'taxonomy':
                $taxonomy = (string) ($rule['taxonomy'] ?? '');
                if ('' === $taxonomy) {
                    return false;
                }

                $post_terms = wp_get_object_terms($post->ID, $taxonomy, ['fields' => 'ids']);
                if (is_wp_error($post_terms) || empty($post_terms)) {
                    return false;
                }

                $term_ids = array_map('absint', (array) ($rule['term_ids'] ?? []));

                // No terms selected means "any post in this taxonomy".
                return empty($term_ids) || ! empty(array_intersect($post_terms, $term_ids));

            case 'specific_posts':
                return in_array($post->ID, array_map('absint', (array) ($rule['post_ids'] ?? [])), true);

            default:
                return false;
        }
    }

    /**
     * Human label for the CPT rule's targeting mode.
     *
     * @param array $rule CPT rule.
     * @return string
     */
    private function cptRuleTypeLabel(array $rule): string
    {
        switch ($rule['target_type'] ?? 'post_type') {
            case 'taxonomy':
                return __('Taxonomy rule', 'arraysubs');

            case 'specific_posts':
                return __('Specific posts rule', 'arraysubs');

            case 'post_type':
            default:
                return __('Post type rule', 'arraysubs');
        }
    }

    /**
     * Human label describing what the CPT rule covers.
     *
     * @param array $rule CPT rule.
     * @return string
     */
    private function cptRuleScopeLabel(array $rule): string
    {
        switch ($rule['target_type'] ?? 'post_type') {
            case 'taxonomy':
                $terms = array_map('absint', (array) ($rule['term_ids'] ?? []));
                $names = [];

                foreach ($terms as $term_id) {
                    $term = get_term($term_id);
                    if ($term instanceof \WP_Term) {
                        $names[] = $term->name;
                    }
                }

                return sprintf(
                    /* translators: 1: taxonomy name, 2: term list. */
                    __('Taxonomy %1$s: %2$s', 'arraysubs'),
                    (string) ($rule['taxonomy'] ?? ''),
                    empty($names) ? __('any term', 'arraysubs') : implode(', ', $names)
                );

            case 'specific_posts':
                return sprintf(
                    /* translators: %d: number of selected posts. */
                    _n('%d selected post', '%d selected posts', count((array) ($rule['post_ids'] ?? [])), 'arraysubs'),
                    count((array) ($rule['post_ids'] ?? []))
                );

            case 'post_type':
            default:
                $post_type = (string) ($rule['post_type'] ?? '');
                $object    = $post_type ? get_post_type_object($post_type) : null;

                return sprintf(
                    /* translators: %s: post type label. */
                    __('Every entry in %s', 'arraysubs'),
                    $object ? $object->labels->name : $post_type
                );
        }
    }

    /**
     * Human label for what the CPT rule does when its conditions fail.
     *
     * @param array $rule CPT rule.
     * @return string
     */
    private function cptRuleEffectLabel(array $rule): string
    {
        switch ($rule['action'] ?? 'redirect') {
            case 'message':
                return __('Show message when conditions fail', 'arraysubs');

            case '403':
                return __('Show 403 when conditions fail', 'arraysubs');

            case 'redirect':
            default:
                return __('Redirect when conditions fail', 'arraysubs');
        }
    }

    /**
     * Build the per-post side of a conflict row.
     *
     * @param int $post_id Post ID.
     * @return array<string,mixed>|null
     */
    private function buildPostRule(int $post_id): ?array
    {
        $config = PostRestrictionConfig::get($post_id);

        if (! PostRestrictionConfig::isActive($config)) {
            return null;
        }

        return [
            'id'                => 'post_' . $post_id,
            'name'              => __('Per-post restriction', 'arraysubs'),
            'type'              => __('Per-post restriction', 'arraysubs'),
            'scope'             => __('This single piece of content', 'arraysubs'),
            'effect'            => $this->postRuleEffectLabel($config),
            'conditions'        => PostRestrictionConfig::buildConditions($config),
            'conditions_label'  => $this->summarizeConditions(PostRestrictionConfig::buildConditions($config)),
        ];
    }

    /**
     * Human label for the per-post denial behaviour.
     *
     * @param array $config Sanitised per-post configuration.
     * @return string
     */
    private function postRuleEffectLabel(array $config): string
    {
        if ('redirect' !== ($config['deniedAction'] ?? 'message')) {
            return __('Replace content with a message when conditions fail', 'arraysubs');
        }

        $target = PostRestrictionGate::redirectUrl($config);

        return $target !== ''
            ? sprintf(
                /* translators: %s: redirect destination. */
                __('Redirect to %s when conditions fail', 'arraysubs'),
                $target
            )
            : __('Redirect when conditions fail (no destination set)', 'arraysubs');
    }

    /**
     * Assemble one conflict row.
     *
     * @param string $source    Conflict source: url_rule or cpt_rule.
     * @param int    $post_id   Post ID.
     * @param string $path      Post URL path.
     * @param array  $site_rule Site-wide rule summary.
     * @param array  $post_rule Per-post rule summary.
     * @param string $reason    Why the per-post rule wins.
     * @return array<string,mixed>
     */
    private function formatConflict(
        string $source,
        int $post_id,
        string $path,
        array $site_rule,
        array $post_rule,
        string $reason
    ): array {
        $post = get_post($post_id);

        return [
            'id'        => md5($source . '|' . ($site_rule['id'] ?? '') . '|' . $post_id),
            'source'    => $source,
            'target'    => [
                'post_id'   => $post_id,
                'title'     => $post ? get_the_title($post) : sprintf(
                    /* translators: %d: post ID. */
                    __('Post #%d', 'arraysubs'),
                    $post_id
                ),
                'post_type' => $post ? $post->post_type : '',
                'url'       => $path,
                'edit_url'  => get_edit_post_link($post_id, ''),
                'view_url'  => get_permalink($post_id),
            ],
            'site_rule' => $site_rule,
            'post_rule' => $post_rule,
            'winner'    => [
                'rule'              => 'post_rule',
                'label'             => __('Per-post restriction wins', 'arraysubs'),
                'effect'            => $post_rule['effect'],
                'reason'            => $reason,
            ],
        ];
    }
    /**
     * Get URL path for a post.
     *
     * @param int $post_id Post ID.
     * @return string
     */
    private function getPostUrlPath(int $post_id): string
    {
        $permalink = get_permalink($post_id);
        if (! $permalink) {
            return '';
        }

        $path = wp_parse_url($permalink, PHP_URL_PATH);

        if ($path && '/' !== $path) {
            return '/' . ltrim((string) $path, '/');
        }

        $post = get_post($post_id);
        if ($post instanceof \WP_Post && 'page' === $post->post_type) {
            $page_uri = get_page_uri($post_id);

            return $page_uri ? '/' . ltrim($page_uri, '/') : '';
        }

        return $post instanceof \WP_Post && $post->post_name
            ? '/' . ltrim($post->post_name, '/')
            : '';
    }

    /**
     * Check whether a URL path matches a URL rule.
     *
     * @param string $path URL path.
     * @param array  $rule URL rule.
     * @return bool
     */
    private function urlMatchesRule(string $path, array $rule): bool
    {
        return UrlRuleMatcher::matches($path, $rule);
    }

    /**
     * Check whether a URL path is excluded by a URL rule.
     *
     * @param string $path URL path.
     * @param array  $rule URL rule.
     * @return bool
     */
    private function urlExcludedByRule(string $path, array $rule): bool
    {
        return UrlRuleMatcher::excludes($path, $rule);
    }

    /**
     * Summarize a condition tree.
     *
     * @param array $conditions Conditions.
     * @return string
     */
    private function summarizeConditions(array $conditions): string
    {
        $rules = $conditions['rules'] ?? [];
        if (empty($rules) || ! is_array($rules)) {
            return __('No conditions configured', 'arraysubs');
        }

        $logic = strtoupper(arraysubs_normalize_condition_logic($conditions['logic'] ?? null));
        $parts = [];

        foreach ($rules as $rule) {
            if (! is_array($rule)) {
                continue;
            }

            if ('group' === ($rule['type'] ?? '')) {
                $parts[] = '(' . $this->summarizeConditions([
                    'logic' => arraysubs_normalize_condition_logic($rule['logic'] ?? null),
                    'rules' => $rule['rules'] ?? [],
                ]) . ')';
                continue;
            }

            $parts[] = $this->summarizeConditionRule($rule);
        }

        return implode(' ' . $logic . ' ', array_filter($parts));
    }

    /**
     * Summarize a single condition.
     *
     * @param array $rule Condition rule.
     * @return string
     */
    private function summarizeConditionRule(array $rule): string
    {
        $type = (string) ($rule['type'] ?? '');

        switch ($type) {
            case 'subscription_status':
                $statuses = array_map(
                    static fn($status) => '' === (string) $status
                        ? ''
                        : arraysubs_get_subscription_status_name((string) $status),
                    (array) ($rule['statuses'] ?? [])
                );
                return sprintf(
                    /* translators: %s: subscription status list. */
                    __('Subscription status is %s', 'arraysubs'),
                    $this->formatList($statuses)
                );

            case 'user_role':
                $role_names = arraysubs_get_role_names();
                $roles      = array_map(
                    static fn($role) => $role_names[(string) $role] ?? (string) $role,
                    (array) ($rule['roles'] ?? [])
                );
                return sprintf(
                    /* translators: %s: role list. */
                    __('User role is %s', 'arraysubs'),
                    $this->formatList($roles)
                );

            case 'has_active_subscription':
                $product_ids = $rule['product_ids'] ?? [];
                return empty($product_ids)
                    ? __('Has any active subscription', 'arraysubs')
                    : sprintf(
                        /* translators: %s: product ID list. */
                        _n('Has active subscription to product %s', 'Has active subscription to products %s', count((array) $product_ids), 'arraysubs'),
                        $this->formatList($product_ids)
                    );

            case 'has_subscription_variation':
                $variation_ids = $rule['variation_ids'] ?? [];
                return sprintf(
                    /* translators: %s: variation ID list. */
                    _n('Has subscription variation %s', 'Has subscription variations %s', count((array) $variation_ids), 'arraysubs'),
                    $this->formatList($variation_ids)
                );

            case 'user_login_status':
                return ('logged_out' === ($rule['login_status'] ?? 'logged_in'))
                    ? __('User is not logged in', 'arraysubs')
                    : __('User is logged in', 'arraysubs');

            case 'has_not_subscription':
                $product_ids = $rule['product_ids'] ?? [];
                return empty($product_ids)
                    ? __('Has no active subscription', 'arraysubs')
                    : sprintf(
                        /* translators: %s: product ID list. */
                        _n('Has no active subscription to product %s', 'Has no active subscription to products %s', count((array) $product_ids), 'arraysubs'),
                        $this->formatList($product_ids)
                    );

            case 'has_not_subscription_variation':
                $variation_ids = $rule['variation_ids'] ?? [];
                return empty($variation_ids)
                    ? __('Has no subscription variation', 'arraysubs')
                    : sprintf(
                        /* translators: %s: variation ID list. */
                        _n('Has no subscription variation %s', 'Has no subscription variations %s', count((array) $variation_ids), 'arraysubs'),
                        $this->formatList($variation_ids)
                    );

            case 'lifetime_spent':
                return sprintf(
                    /* translators: 1: operator, 2: amount. */
                    __('Lifetime spent %1$s %2$s', 'arraysubs'),
                    (string) ($rule['operator'] ?? '>='),
                    (string) ($rule['amount'] ?? 0)
                );

            default:
                return ucwords(str_replace('_', ' ', $type ?: __('Condition', 'arraysubs')));
        }
    }

    /**
     * Format a scalar list for display.
     *
     * @param mixed $value Raw value.
     * @return string
     */
    private function formatList($value): string
    {
        if (! is_array($value)) {
            return (string) $value;
        }

        $items = array_filter(array_map('strval', $value));

        return empty($items) ? __('any', 'arraysubs') : implode(', ', $items);
    }
}
