<?php

namespace ArraySubs\Developer;

use ArraySubs\Features\MemberStyling\Services\StyleEngine;

defined('ABSPATH') || exit;

/** Styling policy and computed tokens; does not enqueue or inject output. */
final class MemberStyling extends MemberContext
{
    public function rules(array $args = [])
    {
        StyleEngine::clearCache();
        $this->refreshEvaluation();
        $effective = StyleEngine::getQualifyingRules($this->user_id, $this->subscription_id);
        $items = [];
        foreach (StyleEngine::getRules() as $rule) {
            $items[] = $this->describeRule($rule) + ['effective' => (arraysubs_is_module_enabled('member_access') && (bool) arraysubs_get_setting('member_styling.enabled', true)) && in_array($rule, $effective, true), 'context' => $rule['context'] ?? 'frontend', 'body_classes' => (string) ($rule['body_classes'] ?? ''), 'custom_css' => (string) ($rule['custom_css'] ?? '')];
        }
        return $this->rulePage($items, $args, ['effective', 'context', 'body_classes', 'custom_css']);
    }

    public function data(array $fields = [], string $display_context = 'frontend')
    {
        if (!in_array($display_context, ['frontend', 'admin'], true)) {
            return new \WP_Error('invalid_target', __('Use frontend or admin styling context.', 'arraysubs'));
        }
        StyleEngine::clearCache();
        $this->refreshEvaluation();
        $enabled = arraysubs_is_module_enabled('member_access') && (bool) arraysubs_get_setting('member_styling.enabled', true);
        return $this->selectGroups([
            'context' => $this->context() + ['display_context' => $display_context],
            'availability' => ['available' => true, 'enabled' => $enabled],
            'rules' => fn() => $this->rules(),
            'effective' => fn() => ['classes' => $enabled ? StyleEngine::getBodyClasses($this->user_id, $display_context, $this->subscription_id) : [], 'css' => $enabled ? StyleEngine::getCustomCss($this->user_id, $display_context, $this->subscription_id) : '', 'evaluated_at' => time()],
        ], $fields);
    }
}
