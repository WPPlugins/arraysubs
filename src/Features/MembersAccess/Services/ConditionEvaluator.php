<?php

/**
 * Condition Evaluator Service
 *
 * Core service that evaluates restriction conditions against a user.
 * Supports subscription status, purchase history, feature values,
 * and WordPress roles with AND/OR logic.
 *
 * @package ArraySubs\Features\MembersAccess\Services
 * @since 1.0.0
 */

namespace ArraySubs\Features\MembersAccess\Services;

defined('ABSPATH') || exit;

/**
 * ConditionEvaluator class
 */
class ConditionEvaluator
{
    /**
     * Cache for evaluation results
     *
     * @var array
     */
    private static array $cache = [];

    /**
     * Purchase history service
     *
     * @var PurchaseHistory
     */
    private PurchaseHistory $purchase_history;

    /**
     * Capability scope used for implicit "active subscription" conditions.
     */
    private string $access_scope;

    private ?int $subscription_id;

    /**
     * Constructor
     */
    public function __construct(string $access_scope = 'view', ?int $subscription_id = null)
    {
        $this->purchase_history = new PurchaseHistory();
        $this->access_scope = sanitize_key($access_scope) ?: 'view';
        $this->subscription_id = $subscription_id;
    }

    /**
     * Evaluate conditions for a user
     *
     * @param int   $user_id    User ID (0 for guest).
     * @param array $conditions Conditions array with 'logic' and 'rules'.
     * @return bool True if user meets conditions.
     */
    public function evaluate(int $user_id, array $conditions): bool
    {
        $conditions = arraysubs_normalize_conditions($conditions);

        if (empty($conditions['rules'])) {
            return true; // No conditions = access granted
        }

        // Generate cache key
        $cache_key = $this->getCacheKey($user_id, $conditions);
        if (isset(self::$cache[$cache_key])) {
            return self::$cache[$cache_key];
        }

        $logic = $conditions['logic'] ?? 'and';
        $rules = $conditions['rules'];

        $results = [];
        foreach ($rules as $rule) {
            $result = $this->evaluateRule($user_id, $rule);
            $results[] = $result;

            // Short-circuit evaluation
            if ($logic === 'and' && !$result) {
                self::$cache[$cache_key] = false;
                return false;
            }
            if ($logic === 'or' && $result) {
                self::$cache[$cache_key] = true;
                return true;
            }
        }

        // Final evaluation
        $final_result = ($logic === 'and') ? !in_array(false, $results, true) : in_array(true, $results, true);
        self::$cache[$cache_key] = $final_result;

        $this->debugLog($user_id, $conditions, $final_result);

        return $final_result;
    }

    /**
     * Evaluate a single rule
     *
     * @param int   $user_id User ID.
     * @param array $rule    Rule configuration.
     * @return bool
     */
    private function evaluateRule(int $user_id, array $rule): bool
    {
        $type = $rule['type'] ?? '';

        switch ($type) {
            case 'group':
                // Nested group - recursive evaluation
                return $this->evaluate($user_id, $rule);

            case 'subscription_status':
                return $this->evaluateSubscriptionStatus($user_id, $rule);

            case 'has_active_subscription':
                return $this->evaluateHasActiveSubscription($user_id, $rule);

            case 'has_subscription_variation':
                return $this->evaluateHasSubscriptionVariation($user_id, $rule);

            case 'user_login_status':
                return $this->evaluateUserLoginStatus($user_id, $rule);

            case 'has_not_subscription':
                return !$this->evaluateHasActiveSubscription($user_id, $rule);

            case 'has_not_subscription_variation':
                return $this->evaluateHasNotSubscriptionVariation($user_id, $rule);

            case 'lifetime_spent':
                return $this->evaluateLifetimeSpent($user_id, $rule);

            case 'purchased_product':
                return $this->evaluatePurchasedProduct($user_id, $rule);

            case 'purchased_variation':
                return $this->evaluatePurchasedVariation($user_id, $rule);

            case 'purchased_from_group':
                return $this->evaluatePurchasedFromGroup($user_id, $rule);

            case 'feature_value':
                return $this->evaluateFeatureValue($user_id, $rule);

            case 'user_role':
                return $this->evaluateUserRole($user_id, $rule);

            default:
                // Unknown rule type - log and skip
                $this->debugLog($user_id, ['unknown_rule' => $type], false);
                return false;
        }
    }

    /**
     * Evaluate subscription status condition
     *
     * @param int   $user_id User ID.
     * @param array $rule    Rule with 'statuses' key.
     * @return bool
     */
    private function evaluateSubscriptionStatus(int $user_id, array $rule): bool
    {
        if ($user_id === 0) {
            return false;
        }

        $required_statuses = array_key_exists('statuses', $rule) ? $rule['statuses'] : ['active'];
        if (!is_array($required_statuses) || empty($required_statuses)) {
            return false;
        }

        // Map simple status names to full status names
        $status_map = [
            'active'    => 'arraysubs-active',
            'trial'     => 'arraysubs-trial',
            'paused'    => 'arraysubs-paused',
            'on-hold'   => 'arraysubs-on-hold',
            'cancelled' => 'arraysubs-cancelled',
            'expired'   => 'arraysubs-expired',
            'pending'   => 'arraysubs-pending',
        ];

        $full_statuses = [];
        $known_statuses = arraysubs_get_subscription_statuses();
        foreach ($required_statuses as $status) {
            if (!is_string($status)) {
                continue;
            }
            $full_status = $status_map[$status] ?? $status;
            if (!isset($known_statuses[$full_status])
                && (strpos($full_status, 'arraysubs-') !== 0 || !get_post_status_object($full_status))) {
                continue;
            }
            $full_statuses[$full_status] = $full_status;
        }

        // WP_Query drops unknown status filters and treats "any" as a
        // wildcard. Never let an invalid access rule become an unfiltered query.
        if ($full_statuses === []) {
            return false;
        }

        // Get user subscriptions with required statuses
        $subscriptions = $this->getSubscriptions($user_id, array_values($full_statuses));

        return !empty($subscriptions);
    }

    /**
     * Evaluate has active subscription condition
     *
     * @param int   $user_id User ID.
     * @param array $rule    Rule with optional 'product_ids' key.
     * @return bool
     */
    private function evaluateHasActiveSubscription(int $user_id, array $rule): bool
    {
        if ($user_id === 0) {
            return false;
        }

        $product_ids = $rule['product_ids'] ?? [];

        // Get active subscriptions
        $subscriptions = $this->getSubscriptions(
            $user_id,
            arraysubs_get_member_access_subscription_statuses($this->access_scope)
        );

        if (empty($subscriptions)) {
            return false;
        }

        // If no specific products required, any active subscription is enough
        if (empty($product_ids)) {
            return true;
        }

        // Check if any subscription is for the specified products
        foreach ($subscriptions as $subscription) {
            $subscription_id = arraysubs_get_normalized_subscription_id($subscription);

            if ($subscription_id <= 0) {
                continue;
            }

            $sub_product_id = get_post_meta($subscription_id, '_product_id', true);
            if (in_array((int) $sub_product_id, $product_ids, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Evaluate has subscription variation condition
     *
     * @param int   $user_id User ID.
     * @param array $rule    Rule with 'variation_ids' key.
     * @return bool
     */
    private function evaluateHasSubscriptionVariation(int $user_id, array $rule): bool
    {
        if ($user_id === 0) {
            return false;
        }

        $variation_ids = $rule['variation_ids'] ?? [];
        if (empty($variation_ids)) {
            return false;
        }

        // Get active subscriptions
        $subscriptions = $this->getSubscriptions(
            $user_id,
            arraysubs_get_member_access_subscription_statuses($this->access_scope)
        );

        if (empty($subscriptions)) {
            return false;
        }

        // Check if any subscription is for the specified variations
        foreach ($subscriptions as $subscription) {
            $subscription_id = arraysubs_get_normalized_subscription_id($subscription);

            if ($subscription_id <= 0) {
                continue;
            }

            $sub_variation_id = get_post_meta($subscription_id, '_variation_id', true);
            if ($sub_variation_id && in_array((int) $sub_variation_id, $variation_ids, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Evaluate the "has NOT subscription variation" condition.
     *
     * With specific variations selected this is the strict inverse of
     * has_subscription_variation. With no variations selected it means the user
     * holds no active subscription tied to any variation at all.
     *
     * @param int   $user_id User ID.
     * @param array $rule    Rule with optional 'variation_ids' key.
     * @return bool
     */
    private function evaluateHasNotSubscriptionVariation(int $user_id, array $rule): bool
    {
        $variation_ids = $rule['variation_ids'] ?? [];

        if (!empty($variation_ids)) {
            return !$this->evaluateHasSubscriptionVariation($user_id, $rule);
        }

        if ($user_id === 0) {
            return true;
        }

        $subscriptions = $this->getSubscriptions(
            $user_id,
            arraysubs_get_member_access_subscription_statuses($this->access_scope)
        );

        foreach ($subscriptions as $subscription) {
            $subscription_id = arraysubs_get_normalized_subscription_id($subscription);

            if ($subscription_id <= 0) {
                continue;
            }

            if ((int) get_post_meta($subscription_id, '_variation_id', true) > 0) {
                return false;
            }
        }

        return true;
    }

    /**
     * Evaluate user login status condition
     *
     * Unlike every other condition this one is meaningful for guests, so it
     * must not short-circuit on a zero user ID.
     *
     * @param int   $user_id User ID (0 for guest).
     * @param array $rule    Rule with 'login_status' key.
     * @return bool
     */
    private function evaluateUserLoginStatus(int $user_id, array $rule): bool
    {
        $required = $rule['login_status'] ?? 'logged_in';

        if ($required === 'logged_out') {
            return $user_id === 0;
        }

        return $user_id > 0;
    }

    /**
     * Evaluate lifetime spent condition
     *
     * @param int   $user_id User ID.
     * @param array $rule    Rule with 'operator' and 'amount' keys.
     * @return bool
     */
    private function evaluateLifetimeSpent(int $user_id, array $rule): bool
    {
        if ($user_id === 0) {
            return false;
        }

        $operator = $rule['operator'] ?? '>=';
        $amount = floatval($rule['amount'] ?? 0);

        $lifetime_spent = $this->purchase_history->getLifetimeSpent($user_id);

        return $this->compareValues($lifetime_spent, $operator, $amount);
    }

    /**
     * Evaluate purchased product condition
     *
     * @param int   $user_id User ID.
     * @param array $rule    Rule with 'product_ids' key.
     * @return bool
     */
    private function evaluatePurchasedProduct(int $user_id, array $rule): bool
    {
        if ($user_id === 0) {
            return false;
        }

        $product_ids = $rule['product_ids'] ?? [];
        if (empty($product_ids)) {
            return false;
        }

        // Check if user has purchased ANY of the specified products
        foreach ($product_ids as $product_id) {
            if ($this->purchase_history->hasPurchasedProduct($user_id, (int) $product_id)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Evaluate purchased variation condition
     *
     * @param int   $user_id User ID.
     * @param array $rule    Rule with 'variation_ids' key.
     * @return bool
     */
    private function evaluatePurchasedVariation(int $user_id, array $rule): bool
    {
        if ($user_id === 0) {
            return false;
        }

        $variation_ids = $rule['variation_ids'] ?? [];
        if (empty($variation_ids)) {
            return false;
        }

        // Check if user has purchased ANY of the specified variations
        foreach ($variation_ids as $variation_id) {
            if ($this->purchase_history->hasPurchasedVariation($user_id, (int) $variation_id)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Evaluate purchased from group (category/tag) condition
     *
     * @param int   $user_id User ID.
     * @param array $rule    Rule with 'taxonomy' and 'term_ids' keys.
     * @return bool
     */
    private function evaluatePurchasedFromGroup(int $user_id, array $rule): bool
    {
        if ($user_id === 0) {
            return false;
        }

        $taxonomy = $rule['taxonomy'] ?? '';
        $term_ids = $rule['term_ids'] ?? [];

        if (empty($taxonomy) || empty($term_ids)) {
            return false;
        }

        return $this->purchase_history->hasPurchasedFromGroup($user_id, $taxonomy, $term_ids);
    }

    /**
     * Evaluate feature value condition
     *
     * @param int   $user_id User ID.
     * @param array $rule    Rule with 'feature_key', 'operator', 'value', 'aggregation' keys.
     * @return bool
     */
    private function evaluateFeatureValue(int $user_id, array $rule): bool
    {
        if ($user_id === 0) {
            return false;
        }

        $feature_key = $rule['feature_key'] ?? '';
        $operator = $rule['operator'] ?? '>=';
        $required_value = $rule['value'] ?? 0;
        $aggregation = $rule['aggregation'] ?? 'sum';

        if (empty($feature_key)) {
            return false;
        }

        $user_feature_value = $this->getAggregatedFeatureValue($user_id, $feature_key, $aggregation);

        return $this->compareValues($user_feature_value, $operator, $required_value);
    }

    /**
     * Get aggregated feature value from user's purchased products
     *
     * @param int    $user_id     User ID.
     * @param string $feature_key Feature key.
     * @param string $aggregation Aggregation mode: sum, max, any.
     * @return mixed
     */
    public function getAggregatedFeatureValue(int $user_id, string $feature_key, string $aggregation = 'sum')
    {
        $aggregation = strtolower(trim($aggregation));
        $items = $this->subscription_id === null ? $this->purchase_history->getPurchasedItems($user_id) : [];
        $holdings = [];
        $variation_parents = [];

        $subscriptions = $this->getSubscriptions(
            $user_id,
            arraysubs_get_member_access_subscription_statuses($this->access_scope)
        );

        foreach ($subscriptions as $subscription) {
            $subscription_id = arraysubs_get_normalized_subscription_id($subscription);
            if ($subscription_id <= 0) {
                continue;
            }

            $effective_id = arraysubs_get_subscription_effective_product_id($subscription_id);
            if ($effective_id > 0) {
                $holdings[$effective_id] = $effective_id;
            }

            $variation_id = absint(get_post_meta($subscription_id, '_variation_id', true));
            if ($variation_id > 0) {
                $parent_id = absint(get_post_meta($subscription_id, '_product_id', true));
                $variation_parents[$parent_id ?: wp_get_post_parent_id($variation_id)] = true;
            }
        }

        foreach ($items as $item) {
            if ($item['variation_id'] > 0) {
                $variation_parents[$item['product_id']] = true;
            }
        }

        foreach ($items as $item) {
            // Manual-payment orders can contain only a variable parent. When
            // its variation is known, that ambiguous order line is not a second plan.
            if (!$item['variation_id'] && isset($variation_parents[$item['product_id']])) {
                continue;
            }
            $key = $item['variation_id'] ?: $item['product_id'];
            $holdings[$key] = $key;
        }

        $values = [];
        foreach ($holdings as $product_id) {
            foreach (arraysubs_get_product_features($product_id) as $feature) {
                if (($feature['name'] ?? '') !== $feature_key) {
                    continue;
                }

                $type = in_array($feature['type'] ?? '', ['number', 'toggle'], true) ? $feature['type'] : 'text';
                $value = $this->normalizeFeatureValue($feature);
                if ($aggregation === 'any') {
                    if ($type === 'text' ? $value !== '' : $value > 0) {
                        return true;
                    }
                } elseif ($value !== null && $type !== 'text') {
                    if ($value === PHP_INT_MAX) {
                        return PHP_INT_MAX;
                    }
                    $values[] = $value;
                }
                // A feature list has one entitlement per exact feature name.
                break;
            }
        }

        if ($aggregation === 'any') {
            return false;
        }

        return $aggregation === 'max' ? ($values ? max($values) : 0) : array_sum($values);
    }

    /**
     * Convert one feature according to its configured type.
     *
     * @param array $feature Feature row.
     * @return int|float|string|null Normalized value; malformed numbers are absent.
     */
    private function normalizeFeatureValue(array $feature)
    {
        $value = $feature['value'] ?? '';
        $type = $feature['type'] ?? 'text';

        if ($type === 'toggle') {
            return is_scalar($value) && in_array(strtolower(trim((string) $value)), ['yes', 'true', '1', 'on'], true) ? 1 : 0;
        }
        if ($type === 'number') {
            if (is_string($value) && strcasecmp(trim($value), 'unlimited') === 0) {
                return PHP_INT_MAX;
            }
            return is_numeric($value) ? $value + 0 : null;
        }

        return is_scalar($value) ? trim((string) $value) : '';
    }

    /**
     * Evaluate user role condition
     *
     * @param int   $user_id User ID.
     * @param array $rule    Rule with 'roles' key.
     * @return bool
     */
    private function evaluateUserRole(int $user_id, array $rule): bool
    {
        if ($user_id === 0) {
            return false;
        }

        $required_roles = $rule['roles'] ?? [];
        if (empty($required_roles)) {
            return false;
        }

        $user = get_userdata($user_id);
        if (!$user) {
            return false;
        }

        $user_roles = $user->roles;

        // Check if user has ANY of the required roles
        $intersection = array_intersect($user_roles, $required_roles);
        return !empty($intersection);
    }

    /**
     * Compare values using operator
     *
     * @param mixed  $value    Value to check.
     * @param string $operator Comparison operator.
     * @param mixed  $target   Target value.
     * @return bool
     */
    private function compareValues($value, string $operator, $target): bool
    {
        switch ($operator) {
            case '=':
            case '==':
                if (is_numeric($value) && is_numeric($target)) {
                    return (float) $value === (float) $target;
                }
                return (string) $value === (string) $target;

            case '!=':
            case '<>':
                if (is_numeric($value) && is_numeric($target)) {
                    return (float) $value !== (float) $target;
                }
                return (string) $value !== (string) $target;

            case '>':
                return $value > $target;

            case '>=':
                return $value >= $target;

            case '<':
                return $value < $target;

            case '<=':
                return $value <= $target;

            case 'contains':
                return is_string($value) && strpos($value, $target) !== false;

            case 'not_contains':
                return is_string($value) && strpos($value, $target) === false;

            case 'in':
                return is_array($target) && in_array($value, $target, true);

            case 'not_in':
                return is_array($target) && !in_array($value, $target, true);

            case 'empty':
                return empty($value);

            case 'not_empty':
                return !empty($value);

            default:
                return false;
        }
    }

    /** Select only the explicit subscription when a developer supplied one. */
    private function getSubscriptions(int $user_id, array $statuses): array
    {
        if ($this->subscription_id === null) {
            return arraysubs_get_customer_subscriptions($user_id, $statuses);
        }
        $subscription = arraysubs_get_subscription($this->subscription_id);
        return $subscription && (int) get_post_meta($subscription->ID, '_customer_id', true) === $user_id
            && in_array($subscription->post_status, $statuses, true) ? [$subscription] : [];
    }

    /**
     * Generate cache key for conditions
     *
     * @param int   $user_id    User ID.
     * @param array $conditions Conditions array.
     * @return string
     */
    private function getCacheKey(int $user_id, array $conditions): string
    {
        return 'user_' . $user_id . '_' . $this->access_scope . '_' . ($this->subscription_id ?? 'all') . '_' . md5(wp_json_encode($conditions));
    }

    /**
     * Debug log for condition evaluation
     *
     * @param int   $user_id    User ID.
     * @param array $conditions Conditions evaluated.
     * @param bool  $result     Evaluation result.
     * @return void
     */
    private function debugLog(int $user_id, array $conditions, bool $result): void
    {
        if (!defined('WP_DEBUG') || !WP_DEBUG) {
            return;
        }
    }

    /**
     * Clear evaluation cache
     *
     * @return void
     */
    public static function clearCache(): void
    {
        self::$cache = [];
    }
}
