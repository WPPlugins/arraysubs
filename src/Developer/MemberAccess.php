<?php

namespace ArraySubs\Developer;

use ArraySubs\Features\MembersAccess\Services\ContentGating;
use ArraySubs\Features\MembersAccess\Services\PostRestrictionGate;
use ArraySubs\Features\MembersAccess\Services\PostRestrictionConfig;
use ArraySubs\Features\MembersAccess\Services\UrlRestrictor;
use ArraySubs\Features\MembersAccess\Services\EcommerceRestriction;
use ArraySubs\Features\MembersAccess\Services\CommentRestriction;

defined('ABSPATH') || exit;

/** Read-only content decisions. Excludes separate benefit and role-management APIs. */
final class MemberAccess extends MemberContext
{
    public static function supportedEntities(): array
    {
        return ['post', 'url', 'product', 'comments'];
    }

    public function evaluateConditions(array $conditions): bool
    {
        $this->refreshEvaluation();
        return $this->evaluator()->evaluate($this->user_id, $conditions);
    }

    public function rules(array $args = [])
    {
        $this->refreshEvaluation();
        $items = [];
        foreach (['cpt', 'url', 'ecommerce', 'comment'] as $domain) {
            foreach ((array) arraysubs_get_setting('members_access.' . $domain . '_rules', []) as $rule) {
                $items[] = ['domain' => $domain] + $this->describeRule($rule, $domain === 'ecommerce' ? 'purchase' : ($domain === 'comment' ? 'interact' : 'view'));
            }
        }
        return $this->rulePage($items, $args, ['domain']);
    }

    public function check(string $entity, $target, array $fields = [])
    {
        $this->refreshEvaluation();
        if (!in_array($entity, self::supportedEntities(), true)) {
            return new \WP_Error('unsupported_entity', __('This access entity is not supported.', 'arraysubs'));
        }
        $rule = null;
        $matching_count = 0;
        $scope = $entity === 'product' ? 'purchase' : ($entity === 'comments' ? 'interact' : 'view');
        $post_id = 0;
        if ($entity === 'url') {
            if (!is_string($target) || $target === '' || str_starts_with($target, '//')) {
                return new \WP_Error('invalid_target', __('Provide a local URL or path.', 'arraysubs'));
            }
            $absolute = str_starts_with($target, '/') ? home_url($target) : $target;
            $parts = wp_parse_url($absolute);
            $home = wp_parse_url(home_url());
            if (!is_array($parts) || !in_array($parts['scheme'] ?? '', ['http', 'https'], true)
                || isset($parts['user']) || isset($parts['pass'])
                || strtolower($parts['host'] ?? '') !== strtolower($home['host'] ?? '')
                || (int) ($parts['port'] ?? 0) !== (int) ($home['port'] ?? 0)) {
                return new \WP_Error('invalid_target', __('Only local URLs can be checked.', 'arraysubs'));
            }
            $post_id = url_to_postid($absolute);
            $matching_count = (new UrlRestrictor())->getMatchingRuleCount((string) wp_parse_url($absolute, PHP_URL_PATH));
            if ($post_id && PostRestrictionConfig::isActive(PostRestrictionGate::getConfig($post_id))) {
                $rule = (new ContentGating())->getConfiguredRule($post_id);
                ++$matching_count;
            } else {
                $rule = (new UrlRestrictor())->getMatchingRule((string) wp_parse_url($absolute, PHP_URL_PATH));
            }
        } else {
            $post_id = $target instanceof \WP_Post ? $target->ID : (is_int($target) ? $target : 0);
            $post = $post_id > 0 ? get_post($post_id) : null;
            if (!$post || ($entity === 'product' && !wc_get_product($post_id))) {
                return new \WP_Error('invalid_target', __('The requested access target does not exist.', 'arraysubs'));
            }
            if ($entity === 'post') {
                $rule = (new ContentGating())->getConfiguredRule($post_id);
                $matching_count = (new ContentGating())->getMatchingRuleCount($post_id);
            } elseif ($entity === 'product') {
                $rule = (new EcommerceRestriction(false))->getMatchingRule($post_id);
                $matching_count = (new EcommerceRestriction(false))->getMatchingRuleCount($post_id);
            } else {
                $rule = (new CommentRestriction(false))->getMatchingRule($post_id);
                $matching_count = (new CommentRestriction(false))->getMatchingRuleCount($post_id);
            }
        }
        $enabled = arraysubs_is_members_access_enabled();
        $details = $rule ? $this->describeRule($rule, $scope) : null;
        $allowed = !$enabled || $rule === null || $details['qualifies'];
        if ($enabled && $rule && isset($rule['post_config'])) {
            $allowed = PostRestrictionGate::evaluate($this->user_id, $rule['post_config'], $scope, $this->subscription_id);
        } elseif ($enabled && $entity === 'product') {
            $allowed = (new EcommerceRestriction(false))->userCanAccessProductForUser($post_id, $this->user_id, $rule, $this->subscription_id);
        } elseif ($enabled && $entity === 'comments') {
            $allowed = (new CommentRestriction(false))->getRestrictionForPost($post_id, $this->user_id, $this->subscription_id) === null;
        }
        $reason = !$enabled ? 'module_disabled' : (!$rule ? ($allowed ? 'no_matching_rule' : 'extension_denied') : ($allowed ? 'conditions_satisfied' : (!$details['conditions_met'] ? 'conditions_failed' : 'schedule_pending')));
        if ($enabled && $rule) {
            $config = $rule['post_config'] ?? null;
            if ($config && !empty($config['showToAdmins']) && $this->user_id > 0 && user_can($this->user_id, 'manage_options')) {
                $reason = 'administrator_bypass';
            } elseif ($config && !empty($config['loginRequired']) && $this->user_id <= 0) {
                $reason = 'login_required';
            } elseif ($config && !empty($config['loginRequired']) && !PostRestrictionConfig::hasConditions($config)) {
                $reason = $allowed ? 'login_only_allowed' : 'login_required';
            } elseif (!$config && in_array($entity, ['product', 'comments'], true) && $this->user_id > 0
                && (user_can($this->user_id, 'manage_options') || user_can($this->user_id, 'manage_woocommerce'))) {
                $reason = 'privileged_bypass';
            } elseif ($allowed !== $details['qualifies']) {
                $reason = $allowed ? 'extension_allowed' : 'extension_denied';
            }
        }
        return Fields::select([
            'context' => $this->context(),
            'target' => ['entity' => $entity, 'id' => $post_id ?: null, 'url' => $entity === 'url' ? $target : null],
            'availability' => ['available' => true, 'enabled' => $enabled],
            'decision' => ['allowed' => $allowed, 'status' => !$enabled || (!$rule && $allowed) ? 'unrestricted' : ($allowed ? 'conditional' : 'denied'), 'reason' => $reason, 'evaluated_at' => time()],
            'rule' => $details,
            'precedence' => ['policy' => 'post_config_then_highest_saved_rule', 'winning_rule_id' => $details['id'] ?? null, 'matching_rule_count' => $matching_count, 'shadowed_rule_count' => max(0, $matching_count - 1)],
        ], $fields);
    }
}
