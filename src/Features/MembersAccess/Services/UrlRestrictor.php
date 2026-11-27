<?php

/**
 * URL Restrictor Service
 *
 * Handles URL pattern-based access restrictions.
 * Protects entire sections of the site using URL patterns.
 *
 * @package ArraySubs\Features\MembersAccess\Services
 * @since 1.0.0
 */

namespace ArraySubs\Features\MembersAccess\Services;

defined('ABSPATH') || exit;

/**
 * UrlRestrictor class
 */
class UrlRestrictor
{
    /** Apply the highest saved matching URL rule unless a per-post gate owns it. */
    public function checkCurrentUrl(): bool
    {
        if (!arraysubs_is_members_access_enabled()) {
            return false;
        }

        if ($this->hasPerPostRestriction()) {
            return false;
        }

        $user_id = get_current_user_id();
        $rule = $this->getMatchingRule($this->getCurrentUrl());
        if ($rule === null || $this->userHasAccess($user_id, $rule)) {
            return false;
        }

        $rule['message'] = arraysubs_rule_restricted_message_for_display($rule, $user_id, arraysubs_get_rule_unlock_timestamp($rule, $user_id));
        (new RestrictionResponse())->deny($rule);
        return true;
    }

    public function getMatchingRuleCount(string $url): int
    {
        $count = 0;
        foreach ($this->getRules() as $rule) {
            if (!empty($rule['enabled']) && $this->urlMatchesPattern($url, $rule) && !$this->isExcluded($url, $rule)) {
                ++$count;
            }
        }
        return $count;
    }

    /** Target matching is independent of whether its allow conditions pass. */
    public function getMatchingRule(string $url): ?array
    {
        foreach (array_reverse($this->getRules()) as $rule) {
            if (!empty($rule['enabled']) && $this->urlMatchesPattern($url, $rule)
                && !$this->isExcluded($url, $rule)) {
                return $rule;
            }
        }

        return null;
    }

    /** Whether a saved URL rule targets this request, whether or not the visitor passes it. */
    public function matchesCurrentUrl(): bool
    {
        return arraysubs_is_members_access_enabled() && $this->getMatchingRule($this->getCurrentUrl()) !== null;
    }

    private function userHasAccess(int $user_id, array $rule): bool
    {
        return (new ConditionEvaluator())->evaluate($user_id, $rule['conditions'] ?? ['logic' => 'and', 'rules' => []])
            && (new ScheduleEvaluator())->isScheduleSatisfied($user_id, $rule);
    }

    /**
     * Whether the current singular request carries its own per-post restriction.
     *
     * @return bool
     */
    private function hasPerPostRestriction(): bool
    {
        if (!is_singular()) {
            return false;
        }

        $post_id = (int) get_queried_object_id();

        if ($post_id <= 0) {
            return false;
        }

        return PostRestrictionConfig::isActive(PostRestrictionConfig::get($post_id));
    }

    /**
     * Get current URL path
     *
     * @return string
     */
    private function getCurrentUrl(): string
    {
        $request_uri = isset($_SERVER['REQUEST_URI'])
            ? wp_unslash($_SERVER['REQUEST_URI'])
            : '/';

        // Remove query string
        $url = explode('?', $request_uri, 2)[0];

        // Normalize
        $url = '/' . ltrim($url, '/');

        return $url;
    }

    /**
     * Get URL restriction rules
     *
     * @return array
     */
    private function getRules(): array
    {
        return arraysubs_get_setting('members_access.url_rules', []);
    }

    /**
     * Check if URL matches rule pattern
     *
     * @param string $url  Current URL.
     * @param array  $rule Rule configuration.
     * @return bool
     */
    private function urlMatchesPattern(string $url, array $rule): bool
    {
        return UrlRuleMatcher::matches($url, $rule);
    }

    /**
     * Check if URL is in exclusion list
     *
     * @param string $url  Current URL.
     * @param array  $rule Rule configuration.
     * @return bool
     */
    private function isExcluded(string $url, array $rule): bool
    {
        return UrlRuleMatcher::excludes($url, $rule);
    }

    /**
     * Check if a specific URL is restricted for a user
     *
     * @param string $url     URL to check.
     * @param int    $user_id User ID.
     * @return bool True if URL is restricted (user cannot access).
     */
    public function isUrlRestricted(string $url, int $user_id): bool
    {
        if (!arraysubs_is_members_access_enabled()) {
            return false;
        }

        // The helper must give the same per-post decision as a singular visit.
        $post_id = url_to_postid(str_starts_with($url, '/') ? home_url($url) : $url);
        if ($post_id > 0) {
            $decision = PostRestrictionGate::decide($user_id, $post_id);
            if ($decision !== null) {
                return !$decision;
            }
        }

        $path = wp_parse_url($url, PHP_URL_PATH);
        $rule = $this->getMatchingRule(is_string($path) ? $path : $url);
        return $rule !== null && !$this->userHasAccess($user_id, $rule);
    }
}
