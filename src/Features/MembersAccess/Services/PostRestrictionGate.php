<?php

/**
 * Per-post restriction gate.
 *
 * Owns the access decision for a single post that carries a per-post
 * restriction configuration, plus the resolution of the "denied" behaviour
 * (replace the content with a message, or redirect the visitor elsewhere).
 *
 * Condition evaluation itself is delegated to the shared ConditionEvaluator —
 * nothing is reimplemented here.
 *
 * @package ArraySubs\Features\MembersAccess\Services
 */

namespace ArraySubs\Features\MembersAccess\Services;

defined('ABSPATH') || exit;

/**
 * Class PostRestrictionGate
 */
class PostRestrictionGate
{
    /** Variations inherit product access unless they carry an active override. */
    public static function getConfig(int $post_id): array
    {
        $config = PostRestrictionConfig::get($post_id);
        if (!PostRestrictionConfig::isActive($config) && get_post_type($post_id) === 'product_variation') {
            $config = PostRestrictionConfig::getCanonical(wp_get_post_parent_id($post_id));
        }
        return $config;
    }

    /**
     * Decide whether a user may access a post that has a per-post restriction.
     *
     * @param int $user_id User ID (0 for guests).
     * @param int $post_id Post ID.
     * @param string $scope Capability scope for the shared entitlement policy.
     * @return bool|null True/false when a restriction applies, null when the post is not gated.
     */
    public static function decide(int $user_id, int $post_id, string $scope = 'view', ?int $subscription_id = null): ?bool
    {
        if (!arraysubs_is_members_access_enabled()) {
            return null;
        }

        $config = self::getConfig($post_id);

        if (!PostRestrictionConfig::isActive($config)) {
            return null;
        }

        return self::evaluate($user_id, $config, $scope, $subscription_id);
    }

    /**
     * Evaluate an already-loaded configuration for a user.
     *
     * @param int   $user_id User ID (0 for guests).
     * @param array $config  Sanitised configuration.
     * @param string $scope  Capability scope for the shared entitlement policy.
     * @return bool
     */
    public static function evaluate(int $user_id, array $config, string $scope = 'view', ?int $subscription_id = null): bool
    {
        if (!arraysubs_is_members_access_enabled()) {
            return true;
        }

        $config = PostRestrictionConfig::sanitize($config);
        if (!$config['enabled']) {
            return true;
        }
        // Administrators bypass the gate when the author asked for it, so a
        // mis-configured rule can never lock the site owner out of their page.
        if (!empty($config['showToAdmins']) && $user_id > 0 && user_can($user_id, 'manage_options')) {
            return true;
        }

        if ($config['accessVersion'] !== RestrictionCompatibility::LEGACY_VERSION && $config['loginRequired'] && $user_id <= 0) {
            return false;
        }

        $evaluator = new ConditionEvaluator($scope, $subscription_id);

        return $evaluator->evaluate($user_id, PostRestrictionConfig::buildConditions($config));
    }

    /**
     * Resolve the redirect destination for a denied visitor.
     *
     * @param array $config Sanitised configuration.
     * @return string Absolute URL, or an empty string when no target is set.
     */
    public static function redirectUrl(array $config): string
    {
        if (($config['deniedAction'] ?? 'message') !== 'redirect') {
            return '';
        }

        if (($config['redirectType'] ?? 'page') === 'page') {
            $page_id = absint($config['redirectPageId'] ?? 0);

            if ($page_id <= 0) {
                return '';
            }

            $permalink = get_permalink($page_id);

            return $permalink ? (string) $permalink : '';
        }

        return (string) ($config['redirectUrl'] ?? '');
    }
}
