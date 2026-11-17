<?php

namespace ArraySubs\Developer;

defined('ABSPATH') || exit;

/** Pro-backed session policy, with a predictable core-only availability result. */
final class LoginLimits extends MemberContext
{
    public function data(array $fields = [], array $context = [])
    {
        if (array_diff(array_keys($context), ['impersonating']) || (isset($context['impersonating']) && !is_bool($context['impersonating']))) {
            return new \WP_Error('invalid_context', __('Use a boolean impersonating context.', 'arraysubs'));
        }
        $this->refreshEvaluation();
        $data = apply_filters('arraysubs_developer_login_limits', null, $this->user_id, $this->subscription_id, $context);
        if (is_wp_error($data)) {
            return $data;
        }
        if (!is_array($data)) {
            $data = ['availability' => ['available' => false, 'enabled' => false, 'requires' => 'arraysubspro'], 'policy' => ['applies' => false, 'reason' => 'module_unavailable', 'maximum' => null, 'configured_maximum' => null, 'source' => null, 'source_rule_ids' => [], 'admin_exempt' => false, 'impersonating' => !empty($context['impersonating'])], 'sessions' => ['active' => null, 'remaining' => null]];
        }
        return Fields::select(['context' => $this->context()] + $data, $fields);
    }
}
