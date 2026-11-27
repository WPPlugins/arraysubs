<?php

/**
 * Restriction helper functions
 *
 * Global helper functions for content restriction checks.
 *
 * @package ArraySubs\Functions
 */

defined('ABSPATH') || exit;

/**
 * Resolve a content restriction message: the gate or rule's own message, then
 * the default for the denied visitor, then the built-in default.
 *
 * Visitors who are not signed in get the Content Gate default message. Signed-in
 * visitors get the signed-in default instead, so they are never asked to sign
 * in; one still inside a rule's Timing delay is told when the content unlocks.
 *
 * Never translates, so admin screens and REST payloads keep the saved text;
 * page output uses arraysubs_restricted_message_for_display().
 *
 * @param string   $message    Optional message supplied by the gate or access rule.
 * @param int|null $user_id    Denied visitor; null means the current user, 0 a visitor who is not signed in.
 * @param int|null $unlocks_at UTC timestamp when a rule's Timing delay unlocks the content for this visitor.
 * @return string Safe HTML, without a surrounding notice container.
 */
function arraysubs_resolve_restricted_message(string $message = '', ?int $user_id = null, ?int $unlocks_at = null): string
{
    $signed_in = ($user_id ?? get_current_user_id()) > 0;
    $candidates = [$message];

    if ($signed_in && $unlocks_at !== null && $unlocks_at > 0) {
        $candidates[] = esc_html(sprintf(
            /* translators: %s: date and time the content unlocks */
            __('This content unlocks for you on %s.', 'arraysubs'),
            arraysubs_format_timestamp_local($unlocks_at)
        ));
    }

    if ($signed_in) {
        $candidates[] = (string) arraysubs_get_setting('members_access.default_member_message', '');
        $candidates[] = __('Your account does not include this content yet. Subscribe or upgrade your plan to access it.', 'arraysubs');
    } else {
        $candidates[] = (string) arraysubs_get_setting('members_access.default_message', '');
        $candidates[] = __('This content is restricted. Please subscribe to access.', 'arraysubs');
    }

    foreach ($candidates as $candidate) {
        $html = wp_kses_post($candidate);
        $text = html_entity_decode(wp_strip_all_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        // An empty rich editor can leave paragraphs, line breaks or non-breaking spaces.
        if (trim(str_replace("\xc2\xa0", ' ', $text)) !== '' || preg_match('/<img\b/i', $html)) {
            return $html;
        }
    }

    return '';
}

/**
 * Resolve a Member Access rule's enabled custom message or the visitor's default.
 *
 * @param array    $rule       Saved access rule.
 * @param int|null $user_id    Denied visitor; null means the current user.
 * @param int|null $unlocks_at UTC timestamp when the rule's Timing delay unlocks it for this visitor.
 * @return string Safe message HTML.
 */
function arraysubs_resolve_rule_restricted_message(array $rule, ?int $user_id = null, ?int $unlocks_at = null): string
{
    return arraysubs_resolve_restricted_message(
        rest_sanitize_boolean($rule['custom_message_enabled'] ?? false)
            ? (string) ($rule['message'] ?? '')
            : '',
        $user_id,
        $unlocks_at
    );
}

/**
 * When a signed-in visitor meets a content rule's conditions and only its
 * Timing (drip) delay still holds the content back, return when it unlocks.
 *
 * @param array    $rule    Saved URL or post type access rule.
 * @param int|null $user_id Visitor; null means the current user.
 * @return int|null UTC Unix timestamp, or null when the visitor is not waiting for this rule's Timing.
 */
function arraysubs_get_rule_unlock_timestamp(array $rule, ?int $user_id = null): ?int
{
    $user_id = $user_id ?? get_current_user_id();
    $schedule = new \ArraySubs\Features\MembersAccess\Services\ScheduleEvaluator();

    if ($user_id <= 0 || !$schedule->isScheduleEnabled($rule) || $schedule->isScheduleSatisfied($user_id, $rule)) {
        return null;
    }

    $conditions = is_array($rule['conditions'] ?? null) ? $rule['conditions'] : ['logic' => 'and', 'rules' => []];
    if (!(new \ArraySubs\Features\MembersAccess\Services\ConditionEvaluator())->evaluate($user_id, $conditions)) {
        return null;
    }

    return $schedule->getUnlockTimestamp($user_id, $rule);
}

/**
 * Resolve a restriction message for page output, translated for the visitor,
 * with its {site_name}, {login_link} and {pricing_link} merge tags expanded.
 *
 * Display sites call this once the gate has chosen the message, before
 * wpautop(); callers keep their own escaping.
 *
 * @param string   $message    Optional message supplied by the gate or access rule.
 * @param int|null $user_id    Denied visitor; null means the current user.
 * @param int|null $unlocks_at UTC timestamp when a rule's Timing delay unlocks it for this visitor.
 * @return string Safe HTML in the visitor's language, without a notice container.
 */
function arraysubs_restricted_message_for_display(string $message = '', ?int $user_id = null, ?int $unlocks_at = null): string
{
    return \ArraySubs\Features\MembersAccess\Services\ContentGating::expandMergeTags(
        arraysubs_translate_saved_text(arraysubs_resolve_restricted_message($message, $user_id, $unlocks_at))
    );
}

/**
 * Display variant of arraysubs_resolve_rule_restricted_message().
 *
 * @param array    $rule       Saved access rule.
 * @param int|null $user_id    Denied visitor; null means the current user.
 * @param int|null $unlocks_at UTC timestamp when the rule's Timing delay unlocks it for this visitor.
 * @return string Safe message HTML in the visitor's language.
 */
function arraysubs_rule_restricted_message_for_display(array $rule, ?int $user_id = null, ?int $unlocks_at = null): string
{
    return \ArraySubs\Features\MembersAccess\Services\ContentGating::expandMergeTags(
        arraysubs_translate_saved_text(arraysubs_resolve_rule_restricted_message($rule, $user_id, $unlocks_at))
    );
}

/**
 * URL of the Content Gate page (Settings → Content Gate) in the ArraySubs admin app.
 *
 * @param string $section Optional page section to open, such as `default-message`.
 * @return string
 */
function arraysubs_get_content_gate_admin_url(string $section = ''): string
{
    $url = add_query_arg('page', 'arraysubs-mainadmin', admin_url('admin.php')) . '#/settings/content-gate';

    return '' === $section ? $url : $url . '?section=' . rawurlencode($section);
}

/**
 * Get the configured entitlement behavior for a paused subscription.
 *
 * @return string One of none, limited, or full.
 */
function arraysubs_get_pause_access_mode(): string
{
    $mode = (string) arraysubs_get_setting('pause_subscription.access_during_pause', 'none');

    return in_array($mode, ['none', 'limited', 'full'], true) ? $mode : 'none';
}

/**
 * Return subscription statuses that grant member access for one capability.
 *
 * Limited pause access is deliberately view-only: it can render protected
 * pages/blocks/widgets, but cannot confer roles, downloads, purchase benefits,
 * sessions, comments, or third-party entitlements. Explicit
 * `subscription_status = paused` rules remain independent of this policy.
 *
 * @param string $scope Access capability being evaluated.
 * @return string[]
 */
function arraysubs_get_member_access_subscription_statuses(string $scope = 'view'): array
{
    $statuses = ['arraysubs-active', 'arraysubs-trial'];
    $mode = arraysubs_get_pause_access_mode();

    if ('full' === $mode || ('limited' === $mode && 'view' === $scope)) {
        $statuses[] = 'arraysubs-paused';
    }

    /**
     * Filter statuses that confer access for a specific capability.
     *
     * @param string[] $statuses Status slugs.
     * @param string   $scope    Capability scope.
     * @param string   $mode     Configured pause-access mode.
     */
    $statuses = apply_filters('arraysubs_member_access_statuses', $statuses, $scope, $mode);

    return array_values(array_unique(array_filter(array_map('strval', (array) $statuses))));
}

/**
 * Check if user has access to specific content
 *
 * @param int $user_id User ID.
 * @param int $post_id Post ID to check.
 * @return bool True if user can access.
 */
function arraysubs_user_can_access(int $user_id, int $post_id): bool
{
    $gating = new \ArraySubs\Features\MembersAccess\Services\ContentGating();
    return $gating->canUserAccessPost($user_id, $post_id);
}

/**
 * Check if current user can access specific content
 *
 * @param int $post_id Post ID to check.
 * @return bool True if user can access.
 */
function arraysubs_current_user_can_access(int $post_id): bool
{
    return arraysubs_user_can_access(get_current_user_id(), $post_id);
}

/**
 * Normalize membership condition logic across stored rules and integrations.
 *
 * @param mixed $value Raw logic value.
 * @return string Either and or or; unknown values require all rules to match.
 */
function arraysubs_normalize_condition_logic($value): string
{
    return is_string($value) && strtolower(trim($value)) === 'or' ? 'or' : 'and';
}

/**
 * Normalize condition groups without changing individual rule fields.
 *
 * @param mixed $tree Raw condition tree.
 * @return array Normalized condition tree.
 */
function arraysubs_normalize_conditions($tree): array
{
    $tree = is_array($tree) ? $tree : [];
    $tree['logic'] = arraysubs_normalize_condition_logic($tree['logic'] ?? null);
    $rules = is_array($tree['rules'] ?? null) ? $tree['rules'] : [];
    $tree['rules'] = [];

    foreach ($rules as $rule) {
        // Keep malformed rules failing instead of silently removing a condition.
        $rule = is_array($rule) ? $rule : ['type' => ''];
        $tree['rules'][] = ($rule['type'] ?? '') === 'group'
            ? arraysubs_normalize_conditions($rule)
            : $rule;
    }

    return $tree;
}

/**
 * Check if user meets specific conditions
 *
 * @param int   $user_id    User ID.
 * @param array $conditions Conditions array with 'logic' and 'rules' keys.
 * @return bool True if user meets all conditions.
 */
function arraysubs_user_meets_conditions(int $user_id, array $conditions): bool
{
    $evaluator = new \ArraySubs\Features\MembersAccess\Services\ConditionEvaluator();
    return $evaluator->evaluate($user_id, $conditions);
}

/**
 * Get user's lifetime purchase amount
 *
 * @param int $user_id User ID.
 * @return float Total amount spent.
 */
function arraysubs_get_user_lifetime_spent(int $user_id): float
{
    $history = new \ArraySubs\Features\MembersAccess\Services\PurchaseHistory();
    return $history->getLifetimeSpent($user_id);
}

/**
 * Check if user has purchased a specific product
 *
 * @param int  $user_id            User ID.
 * @param int  $product_id         Product ID.
 * @param bool $include_variations Check parent product when variation purchased.
 * @return bool True if user has purchased.
 */
function arraysubs_user_purchased_product(int $user_id, int $product_id, bool $include_variations = true): bool
{
    $history = new \ArraySubs\Features\MembersAccess\Services\PurchaseHistory();
    return $history->hasPurchasedProduct($user_id, $product_id, $include_variations);
}

/**
 * Check if user has active subscription
 *
 * @param int      $user_id    User ID.
 * @param int|null $product_id Optional product ID to check specific subscription.
 * @return bool True if user has active subscription.
 */
function arraysubs_user_has_active_subscription(int $user_id, ?int $product_id = null): bool
{
    $subscriptions = arraysubs_get_customer_subscriptions(
        $user_id,
        arraysubs_get_member_access_subscription_statuses('view')
    );

    if (empty($subscriptions)) {
        return false;
    }

    if ($product_id === null) {
        return true;
    }

    foreach ($subscriptions as $subscription) {
        $subscription_id = arraysubs_get_normalized_subscription_id($subscription);

        if ($subscription_id <= 0) {
            continue;
        }

        $sub_product_id = get_post_meta($subscription_id, '_product_id', true);
        if ((int) $sub_product_id === $product_id) {
            return true;
        }
    }

    return false;
}

/**
 * Get aggregated feature value from user's purchases
 *
 * @param int    $user_id     User ID.
 * @param string $feature_key Feature key to aggregate.
 * @param string $aggregation Aggregation mode: 'sum', 'max', 'any'.
 * @return mixed Aggregated feature value.
 */
function arraysubs_get_user_feature_value(int $user_id, string $feature_key, string $aggregation = 'sum')
{
    $evaluator = new \ArraySubs\Features\MembersAccess\Services\ConditionEvaluator();
    return $evaluator->getAggregatedFeatureValue($user_id, $feature_key, $aggregation);
}

/**
 * Get all content IDs accessible to user
 *
 * @param int    $user_id   User ID.
 * @param string $post_type Post type to check.
 * @return array Array of accessible post IDs.
 */
function arraysubs_get_accessible_content(int $user_id, string $post_type = 'post'): array
{
    $gating = new \ArraySubs\Features\MembersAccess\Services\ContentGating();
    return $gating->getAccessiblePostIds($user_id, $post_type);
}

/**
 * Check if a URL is restricted for a user
 *
 * @param string $url     URL to check.
 * @param int    $user_id User ID.
 * @return bool True if URL is restricted (user cannot access).
 */
function arraysubs_is_url_restricted(string $url, int $user_id): bool
{
    $restrictor = new \ArraySubs\Features\MembersAccess\Services\UrlRestrictor();
    return $restrictor->isUrlRestricted($url, $user_id);
}

/**
 * Check if Members Access feature is enabled
 *
 * @return bool True if enabled.
 */
function arraysubs_is_members_access_enabled(): bool
{
    return arraysubs_is_module_enabled('member_access')
        && (bool) arraysubs_get_setting('members_access.enabled', true);
}

/**
 * Get restricted message for a post
 *
 * @param int $post_id Post ID.
 * @return string Restricted message HTML.
 */
function arraysubs_get_restricted_message(int $post_id): string
{
    $gating = new \ArraySubs\Features\MembersAccess\Services\ContentGating();
    return $gating->getRestrictedMessage($post_id);
}

/**
 * Synchronize WordPress roles for a user based on their subscriptions
 *
 * @param int $user_id User ID.
 * @return void
 */
function arraysubs_sync_user_roles(int $user_id): void
{
    $manager = new \ArraySubs\Features\MembersAccess\Services\RoleManager();
    $manager->syncUserRoles($user_id);
}

// ============================================================================
// FEATURE & USAGE HELPER FUNCTIONS
// ============================================================================

/**
 * Get features from a product or variation
 *
 * @param int $product_id Product or variation ID.
 * @return array Array of enabled features.
 */
function arraysubs_get_product_features(int $product_id): array
{
    $features = arraysubs_read_stored_product_features($product_id);

    // A variation with no features of its own inherits the parent product's
    // list, so a merchant can configure one set of features for every plan of
    // a variable product instead of repeating it on each variation. The editor
    // stores an empty list as "[]", so an empty decode counts as "not set".
    if (empty($features) && get_post_type($product_id) === 'product_variation') {
        $parent_id = (int) wp_get_post_parent_id($product_id);

        if ($parent_id > 0) {
            $features = arraysubs_read_stored_product_features($parent_id);
        }
    }

    // Filter to only enabled features
    return array_filter($features, function ($f) {
        return !empty($f['enabled']);
    });
}

/**
 * Decode the raw feature list stored on one product or variation.
 *
 * No inheritance and no enabled filter — this is the object's own list.
 *
 * @param int $product_id Product or variation ID.
 * @return array
 */
function arraysubs_read_stored_product_features(int $product_id): array
{
    $features_json = get_post_meta($product_id, '_arraysubs_features', true);

    if (empty($features_json) || !is_string($features_json)) {
        return [];
    }

    $features = json_decode($features_json, true);

    return is_array($features) ? $features : [];
}

/**
 * Get a specific feature from a product
 *
 * @param int    $product_id  Product or variation ID.
 * @param string $feature_key Feature name/key.
 * @return array|null Feature array or null if not found.
 */
function arraysubs_get_product_feature(int $product_id, string $feature_key): ?array
{
    $features = arraysubs_get_product_features($product_id);

    foreach ($features as $feature) {
        if (isset($feature['name']) && $feature['name'] === $feature_key) {
            return $feature;
        }
    }

    return null;
}

/**
 * Normalize a subscription reference into a subscription ID.
 *
 * Internal subscription collections can contain either `WP_Post` objects or
 * raw integer IDs depending on the caller. Helper functions should accept both.
 *
 * @param mixed $subscription Subscription object or ID.
 * @return int
 */
function arraysubs_get_normalized_subscription_id($subscription): int
{
    if ($subscription instanceof \WP_Post) {
        return (int) $subscription->ID;
    }

    if (is_numeric($subscription)) {
        return absint($subscription);
    }

    return 0;
}

/**
 * Get aggregated features for a customer across all their active subscriptions
 *
 * @param int    $customer_id      Customer ID.
 * @param string $aggregation_mode Aggregation mode: 'combine', 'max', 'per_subscription'.
 * @return array Features data. For 'per_subscription' mode returns array grouped by subscription,
 *               otherwise returns aggregated feature array.
 */
function arraysubs_get_customer_features(int $customer_id, string $aggregation_mode = 'combine'): array
{
    $aggregation_mode = arraysubs_sanitize_feature_manager_aggregation_mode($aggregation_mode);
    $all_features = [];

    // Get active subscriptions
    $subscriptions = arraysubs_get_customer_subscriptions(
        $customer_id,
        arraysubs_get_member_access_subscription_statuses('view')
    );

    if (empty($subscriptions)) {
        return [];
    }

    // Stable order also makes equal-length text and equal limits deterministic.
    usort($subscriptions, static function ($left, $right) {
        return arraysubs_get_normalized_subscription_id($left) <=> arraysubs_get_normalized_subscription_id($right);
    });

    foreach ($subscriptions as $subscription) {
        $subscription_id = arraysubs_get_normalized_subscription_id($subscription);

        if ($subscription_id <= 0) {
            continue;
        }

        $product_id = get_post_meta($subscription_id, '_product_id', true);
        $variation_id = get_post_meta($subscription_id, '_variation_id', true);

        // Use variation features if available, otherwise product features
        $target_id = $variation_id ?: $product_id;

        if (!$target_id) {
            continue;
        }

        $features = arraysubs_get_product_features((int) $target_id);

        if (empty($features)) {
            continue;
        }

        if ($aggregation_mode === 'per_subscription') {
            $product = wc_get_product($target_id);
            $all_features[] = [
                'subscription_id' => $subscription_id,
                'product_id'      => (int) $target_id,
                'product_name'    => $product ? arraysubs_get_subscription_product_name($product) : __('Unknown Product', 'arraysubs'),
                'features'        => array_values($features),
            ];
        } else {
            // Aggregate features
            foreach ($features as $feature) {
                $key = $feature['name'] ?? '';
                if (empty($key)) {
                    continue;
                }

                if (!isset($all_features[$key])) {
                    $all_features[$key] = $feature;
                } else {
                    $all_features[$key] = arraysubs_aggregate_feature(
                        $all_features[$key],
                        $feature,
                        $aggregation_mode
                    );
                }
            }
        }
    }

    // For aggregation modes, convert back to indexed array
    if ($aggregation_mode !== 'per_subscription') {
        $all_features = array_values($all_features);
    }

    return $all_features;
}

/**
 * Aggregate two features based on aggregation mode
 *
 * @param array  $existing         Existing feature data.
 * @param array  $new              New feature to merge.
 * @param string $aggregation_mode Aggregation mode: 'combine', 'max'.
 * @return array Aggregated feature.
 */
function arraysubs_aggregate_feature(array $existing, array $new, string $aggregation_mode): array
{
    $result = $existing;
    $type = ($existing['type'] ?? 'text') === ($new['type'] ?? 'text')
        ? ($existing['type'] ?? 'text')
        : 'text';
    $result['type'] = $type;
    $aggregation_mode = arraysubs_sanitize_feature_manager_aggregation_mode($aggregation_mode);

    switch ($type) {
        case 'toggle':
            // OR boolean values - if either is Yes/true, result is Yes
            $existing_bool = in_array(strtolower($existing['value'] ?? ''), ['yes', 'true', '1', 'on'], true);
            $new_bool = in_array(strtolower($new['value'] ?? ''), ['yes', 'true', '1', 'on'], true);
            $result['value'] = ($existing_bool || $new_bool) ? 'Yes' : 'No';
            break;

        case 'number':
            $existing_val = $existing['value'] ?? 0;
            $new_val = $new['value'] ?? 0;

            // Check for "unlimited"
            if (strtolower((string) $existing_val) === 'unlimited' || strtolower((string) $new_val) === 'unlimited') {
                $result['value'] = 'Unlimited';
            } elseif ($aggregation_mode === 'combine') {
                $result['value'] = (string) (floatval($existing_val) + floatval($new_val));
            } else { // max
                $result['value'] = (string) max(floatval($existing_val), floatval($new_val));
            }
            break;

        default:
            // For text, prefer longer value
            if (strlen($new['value'] ?? '') > strlen($existing['value'] ?? '')) {
                $result['value'] = $new['value'];
            }
            break;
    }

    return $result;
}

/**
 * Get a specific feature value for a customer (aggregated)
 *
 * @param int    $customer_id  Customer ID.
 * @param string $feature_key  Feature name/key.
 * @param string $aggregation  Aggregation mode: 'sum', 'max', 'any'.
 * @return mixed Feature value or null if not found.
 */
function arraysubs_get_customer_feature_value(int $customer_id, string $feature_key, string $aggregation = 'sum')
{
    $evaluator = new \ArraySubs\Features\MembersAccess\Services\ConditionEvaluator();
    return $evaluator->getAggregatedFeatureValue($customer_id, $feature_key, $aggregation);
}
