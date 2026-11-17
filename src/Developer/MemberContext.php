<?php

namespace ArraySubs\Developer;

use ArraySubs\Features\MembersAccess\Services\ConditionEvaluator;
use ArraySubs\Features\MembersAccess\Services\ScheduleEvaluator;

defined('ABSPATH') || exit;

/** Explicit identity shared by read-only member benefit APIs. Trusted server PHP. */
abstract class MemberContext
{
    protected int $user_id;
    protected ?int $subscription_id;

    final protected function __construct(int $user_id, ?int $subscription_id = null)
    {
        $this->user_id = $user_id;
        $this->subscription_id = $subscription_id;
    }

    public static function fromUserId(int $user_id)
    {
        if ($user_id < 0 || ($user_id > 0 && !get_userdata($user_id))) {
            return new \WP_Error('invalid_customer', __('The customer does not exist.', 'arraysubs'));
        }
        return new static($user_id);
    }

    public static function fromUser(\WP_User $user)
    {
        return static::fromUserId($user->ID);
    }

    public static function fromCustomer(\WC_Customer $customer)
    {
        return static::fromUserId($customer->get_id());
    }

    public static function fromSubscriptionId(int $subscription_id)
    {
        $subscription = $subscription_id > 0 ? arraysubs_get_subscription($subscription_id) : null;
        if (!$subscription) {
            return new \WP_Error('invalid_subscription', __('The subscription does not exist.', 'arraysubs'));
        }
        $user_id = (int) get_post_meta($subscription_id, '_customer_id', true);
        if ($user_id <= 0 || !get_userdata($user_id)) {
            return new \WP_Error('invalid_customer', __('The subscription has no valid customer.', 'arraysubs'));
        }
        return new static($user_id, $subscription_id);
    }

    public static function fromSubscription(\WP_Post $subscription)
    {
        return static::fromSubscriptionId($subscription->ID);
    }

    public function context(): array
    {
        return ['user_id' => $this->user_id, 'subscription_id' => $this->subscription_id];
    }

    /** A new API read must observe mutations made earlier in this PHP request. */
    protected function refreshEvaluation(): void
    {
        ConditionEvaluator::clearCache();
        ScheduleEvaluator::clearCache();
    }

    protected function evaluator(string $scope = 'view'): ConditionEvaluator
    {
        return new ConditionEvaluator($scope, $this->subscription_id);
    }

    protected function schedule(string $scope = 'view'): ScheduleEvaluator
    {
        return new ScheduleEvaluator($scope, $this->subscription_id);
    }

    /** Shared explainable evaluation; never invokes enforcement/rendering hooks. */
    protected function describeRule(array $rule, string $scope = 'view'): array
    {
        $conditions = arraysubs_normalize_conditions($rule['conditions'] ?? []);
        $schedule = $this->schedule($scope);
        $conditions_met = $this->evaluator($scope)->evaluate($this->user_id, $conditions);
        $schedule_met = $schedule->isScheduleSatisfied($this->user_id, $rule);
        $sources = [];
        if ($conditions_met) {
            $subscriptions = $this->subscription_id === null
                ? arraysubs_get_customer_subscriptions($this->user_id, arraysubs_get_member_access_subscription_statuses($scope))
                : [$this->subscription_id];
            foreach ($subscriptions as $subscription) {
                $id = arraysubs_get_normalized_subscription_id($subscription);
                if ($id && (new ConditionEvaluator($scope, $id))->evaluate($this->user_id, $conditions)) {
                    $sources[] = $id;
                }
            }
        }
        return [
            'id' => (string) ($rule['id'] ?? ''),
            'enabled' => !empty($rule['enabled']),
            'source' => $rule['source'] ?? 'saved_rule',
            'source_post_id' => isset($rule['source_post_id']) ? (int) $rule['source_post_id'] : null,
            'conditions' => $conditions,
            'conditions_met' => $conditions_met,
            'schedule' => ['enabled' => $schedule->isScheduleEnabled($rule), 'satisfied' => $schedule_met, 'unlocks_at' => $schedule->getUnlockTimestamp($this->user_id, $rule)],
            'qualifies' => !empty($rule['enabled']) && $conditions_met && $schedule_met,
            'source_subscription_ids' => array_values(array_unique($sources)),
        ];
    }

    /** Validate projection before evaluating expensive optional groups. */
    protected function selectGroups(array $groups, array $fields)
    {
        $selected = Fields::select(array_fill_keys(array_keys($groups), null), $fields);
        if (is_wp_error($selected)) {
            return $selected;
        }
        foreach ($selected as $key => $unused) {
            $selected[$key] = $groups[$key] instanceof \Closure ? $groups[$key]() : $groups[$key];
        }
        return $selected;
    }

    protected function rulePage(array $rules, array $args = [], array $extra_fields = [])
    {
        if (array_diff(array_keys($args), ['page', 'per_page', 'include', 'fields', 'output'])) {
            return new \WP_Error('invalid_query', __('An unknown collection option was supplied.', 'arraysubs'));
        }
        $page = Query::page($args);
        if (is_wp_error($page)) {
            return $page;
        }
        $output = $args['output'] ?? 'data';
        $fields = $args['fields'] ?? [];
        if (!in_array($output, ['data', 'ids'], true) || !is_array($fields)) {
            return new \WP_Error('invalid_query', __('Use data or ids output and an array of fields.', 'arraysubs'));
        }
        $schema_keys = in_array('download_id', $extra_fields, true) ? $extra_fields
            : array_merge(['id', 'enabled', 'source', 'source_post_id', 'conditions', 'conditions_met', 'schedule', 'qualifies', 'source_subscription_ids'], $extra_fields);
        $schema = array_fill_keys($schema_keys, null);
        $projection = Fields::select($schema, $fields);
        if (is_wp_error($projection)) {
            return $projection;
        }
        if (isset($args['include'])) {
            if (!is_array($args['include']) || count($args['include']) > 100
                || array_filter($args['include'], static fn($id) => !is_scalar($id) || (string) $id === '')) {
                return new \WP_Error('invalid_query', __('Include accepts up to 100 rule or download IDs.', 'arraysubs'));
            }
            $include = array_map('strval', $args['include']);
            $rules = array_values(array_filter($rules, static fn($item) => in_array((string) ($item['download_id'] ?? $item['id'] ?? ''), $include, true)));
        }
        $items = array_slice($rules, $page['offset'], $page['per_page']);
        foreach ($items as &$item) {
            $item = $output === 'ids' ? (string) ($item['download_id'] ?? $item['id'] ?? '')
                : ($fields ? array_intersect_key($item, $projection) : $item);
        }
        unset($item);
        return Query::result($items, $page, count($rules) > $page['offset'] + $page['per_page'], count($rules));
    }
}
