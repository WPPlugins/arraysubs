<?php

/**
 * Role Manager Service
 *
 * Handles automatic WordPress role assignment based on subscription events.
 * Maps subscription products to WordPress roles for third-party plugin compatibility.
 *
 * @package ArraySubs\Features\MembersAccess\Services
 * @since 1.0.0
 */

namespace ArraySubs\Features\MembersAccess\Services;

defined('ABSPATH') || exit;

/**
 * RoleManager class
 */
class RoleManager
{
    /**
     * Capabilities that make a role privileged. Role mapping rules are editable
     * by shop managers, so they must never grant or strip roles carrying these:
     * user/site administration, unfiltered markup, and anything that installs,
     * edits, or replaces executable code.
     *
     * @var string[]
     */
    private const PRIVILEGED_CAPABILITIES = [
        'manage_options',
        'promote_users',
        'edit_users',
        'create_users',
        'delete_users',
        'remove_users',
        'manage_woocommerce',
        'unfiltered_html',
        'unfiltered_upload',
        'activate_plugins',
        'install_plugins',
        'edit_plugins',
        'update_plugins',
        'delete_plugins',
        'install_themes',
        'edit_themes',
        'switch_themes',
        'update_themes',
        'delete_themes',
        'edit_files',
        'update_core',
        'manage_network',
        'manage_sites',
        'manage_network_users',
        'manage_network_plugins',
        'manage_network_themes',
        'manage_network_options',
        'upgrade_network',
        'setup_network',
    ];

    /**
     * Whether a role may be added or removed by role mapping rules.
     *
     * Only existing, non-privileged roles qualify.
     *
     * @param string $role Role slug.
     * @return bool
     */
    public static function isAssignableRole(string $role): bool
    {
        $role = sanitize_key($role);
        if ($role === '' || $role === 'administrator') {
            return false;
        }

        $role_object = get_role($role);
        if (!$role_object instanceof \WP_Role) {
            return false;
        }

        foreach (self::PRIVILEGED_CAPABILITIES as $capability) {
            if (!empty($role_object->capabilities[$capability])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Keep only unique assignable role slugs.
     *
     * @param mixed $roles Role slugs.
     * @return string[]
     */
    public static function filterAssignableRoles($roles): array
    {
        $roles = array_map(
            static fn($role): string => is_scalar($role) ? sanitize_key((string) $role) : '',
            (array) $roles
        );

        return array_values(array_unique(array_filter($roles, [self::class, 'isAssignableRole'])));
    }

    /**
     * Whether a user already holds every capability a role grants, so granting
     * that role hands out nothing beyond the user's own access.
     *
     * Checks primitive capabilities only; capabilities a user gets solely from
     * a runtime `user_has_cap` filter do not count.
     *
     * @param string   $role Role slug.
     * @param \WP_User $user User to compare against.
     * @return bool
     */
    public static function userHoldsRoleCapabilities(string $role, \WP_User $user): bool
    {
        $role_object = get_role(sanitize_key($role));
        if (!$role_object instanceof \WP_Role) {
            return false;
        }

        foreach ($role_object->capabilities as $capability => $granted) {
            if ($granted && empty($user->allcaps[$capability])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Handle subscription status change
     *
     * @param int    $subscription_id Subscription ID.
     * @param string $new_status      New status.
     * @param string $old_status      Old status.
     * @return void
     */
    public function handleStatusChange(int $subscription_id, string $new_status, string $old_status): void
    {
        if (!arraysubs_is_members_access_enabled()) {
            return;
        }

        $subscription = arraysubs_get_subscription($subscription_id);
        if (!$subscription instanceof \WP_Post) {
            return;
        }

        $customer_id = (int) get_post_meta($subscription_id, '_customer_id', true);
        if ($customer_id <= 0) {
            return;
        }

        // Get matching role mapping rules.
        $rules = $this->getMatchingRules($customer_id);

        if (!$this->isActiveStatus($new_status)) {
            $rules = $this->mergeRules(
                $rules,
                $this->getRulesGrantingCurrentRoles($customer_id)
            );
        }

        $this->applyRules($rules, $customer_id, $new_status, $subscription_id);

        $this->debugLog($subscription_id, $customer_id, $new_status, $old_status);
    }

    /** Get enabled rules whose conditions match the customer's subscriptions. */
    private function getMatchingRules(int $customer_id): array
    {
        $rules = arraysubs_get_setting('members_access.role_mapping_rules', []);
        if (empty($rules)) {
            return [];
        }

        $matching_rules = [];

        $evaluator = new ConditionEvaluator('role');
        foreach ($rules as $index => $rule) {
            if (!isset($rule['enabled']) || !$rule['enabled']) {
                continue;
            }

            // Check if rule conditions match this subscription
            $conditions = $rule['conditions'] ?? [];
            if (empty($conditions['rules'])) {
                // No conditions = matches all subscriptions
                $matching_rules[$index] = $rule;
                continue;
            }

            // Evaluate conditions
            if ($evaluator->evaluate($customer_id, $conditions)) {
                $matching_rules[$index] = $rule;
            }
        }

        return $matching_rules;
    }

    /** Resolve all matching rules before changing roles; later decisions win per role. */
    private function applyRules(array $rules, int $user_id, string $status, int $subscription_id): void
    {
        $user = get_userdata($user_id);
        if (!$user) {
            return;
        }

        $actions = [];
        $fallback = '';
        foreach ($rules as $rule) {
            if ($this->isActiveStatus($status)) {
                $actions = array_replace($actions, $this->getRuleActions($rule));
            } elseif ($this->isOnHoldStatus($status)) {
                foreach ($rule['add_roles'] ?? [] as $role) {
                    $actions[$role] = ($rule['on_hold_behavior'] ?? 'keep') === 'keep'
                        && in_array($role, $user->roles, true);
                }
            } elseif ($this->isEndedStatus($status)) {
                $actions = array_replace($actions, array_fill_keys($rule['add_roles'] ?? [], false));
                $fallback = $rule['fallback_role'] ?? '';
            }
        }

        // An ended subscription must not undo another active entitlement.
        if (!$this->isActiveStatus($status)) {
            $actions = array_replace($actions, $this->getActiveRoleActions($user_id));
        }
        $this->applyRoleActions($user, $actions, $fallback, $subscription_id);
    }

    /** Roles explicitly added or removed by one matching rule. */
    private function getRuleActions(array $rule): array
    {
        return array_replace(
            array_fill_keys($rule['add_roles'] ?? [], true),
            array_fill_keys($rule['remove_roles'] ?? [], false)
        );
    }

    /** Resolve current entitlements in saved order without mutating roles during evaluation. */
    private function getActiveRoleActions(int $user_id): array
    {
        $subscriptions = arraysubs_get_customer_subscriptions(
            $user_id,
            arraysubs_get_member_access_subscription_statuses('role')
        );
        if (!$subscriptions) {
            return [];
        }

        // Conditions describe the user's subscriptions as a whole.
        $actions = [];
        foreach ($this->getMatchingRules($user_id) as $rule) {
            $actions = array_replace($actions, $this->getRuleActions($rule));
        }
        return $actions;
    }

    /** Synchronize saved rules using the same ordered role decisions as status changes. */
    public function syncUserRoles(int $user_id): void
    {
        if (!arraysubs_is_members_access_enabled()) {
            return;
        }

        $user = get_userdata($user_id);
        if (!$user) {
            return;
        }

        $actions = [];
        $fallback = '';
        $held = arraysubs_get_customer_subscriptions($user_id, ['arraysubs-on-hold', 'arraysubs-pending']);
        $matching = $this->getMatchingRules($user_id);
        foreach (arraysubs_get_setting('members_access.role_mapping_rules', []) as $index => $rule) {
            if (empty($rule['enabled'])) {
                continue;
            }
            // Clear stale assignments only when no matching rule claims the role.
            foreach ($rule['add_roles'] ?? [] as $role) {
                $actions[$role] = $held && ($rule['on_hold_behavior'] ?? 'keep') === 'keep'
                    && in_array($role, $user->roles, true);
            }
            if (isset($matching[$index]) || array_intersect($rule['add_roles'] ?? [], $user->roles)) {
                $fallback = $rule['fallback_role'] ?? '';
            }
        }
        $active_actions = $this->getActiveRoleActions($user_id);
        $actions = array_replace($actions, $active_actions);
        $this->applyRoleActions($user, $actions, ($held || $active_actions) ? '' : $fallback);
    }

    /** Apply final decisions once, then use the highest-order fallback if needed. */
    private function applyRoleActions(\WP_User $user, array $actions, string $fallback, int $subscription_id = 0): void
    {
        foreach ($actions as $role => $add) {
            if ($add) {
                $this->addUserRole($user, $role, $subscription_id);
            } else {
                $this->removeUserRole($user, $role, $subscription_id);
            }
        }
        if (!$user->roles && $fallback !== '') {
            $this->addUserRole($user, $fallback, $subscription_id, true);
        }
    }

    /**
     * Get enabled rules whose assigned roles are currently present on the user.
     *
     * @param int $user_id User ID.
     * @return array
     */
    private function getRulesGrantingCurrentRoles(int $user_id): array
    {
        $user = get_userdata($user_id);
        if (!$user || empty($user->roles)) {
            return [];
        }

        $all_rules = arraysubs_get_setting('members_access.role_mapping_rules', []);
        if (empty($all_rules)) {
            return [];
        }

        $rules = [];

        foreach ($all_rules as $index => $rule) {
            if (!isset($rule['enabled']) || !$rule['enabled']) {
                continue;
            }

            $add_roles = $rule['add_roles'] ?? [];
            if (empty($add_roles) || empty(array_intersect($add_roles, $user->roles))) {
                continue;
            }

            $rules[$index] = $rule;
        }

        return $rules;
    }

    /**
     * Merge rule arrays without duplicates.
     *
     * @param array ...$rule_sets Rule arrays.
     * @return array
     */
    private function mergeRules(array ...$rule_sets): array
    {
        $merged = array_replace([], ...$rule_sets);
        ksort($merged, SORT_NUMERIC);
        return $merged;
    }

    /**
     * Check whether status is access-active.
     *
     * @param string $status Subscription status.
     * @return bool
     */
    private function isActiveStatus(string $status): bool
    {
        return in_array($status, arraysubs_get_member_access_subscription_statuses('role'), true);
    }

    /**
     * Check whether status is held/pending access.
     *
     * @param string $status Subscription status.
     * @return bool
     */
    private function isOnHoldStatus(string $status): bool
    {
        return in_array($status, ['arraysubs-on-hold', 'arraysubs-pending'], true);
    }

    /**
     * Check whether status has ended access.
     *
     * @param string $status Subscription status.
     * @return bool
     */
    private function isEndedStatus(string $status): bool
    {
        return in_array($status, ['arraysubs-cancelled', 'arraysubs-expired'], true)
            || ('arraysubs-paused' === $status && !$this->isActiveStatus($status));
    }

    /**
     * Add role and audit only when it changes.
     *
     * @param \WP_User $user            User object.
     * @param string   $role            Role slug.
     * @param int      $subscription_id Subscription ID.
     * @param bool     $fallback        Whether this is fallback assignment.
     * @return void
     */
    private function addUserRole(\WP_User $user, string $role, int $subscription_id = 0, bool $fallback = false): void
    {
        $role = sanitize_key($role);
        if (!self::isAssignableRole($role) || in_array($role, $user->roles, true)) {
            return;
        }

        $user->add_role($role);
        $this->logRoleChange($user, $role, 'assigned', $subscription_id, $fallback);
    }

    /**
     * Remove role and audit only when it changes.
     *
     * @param \WP_User $user            User object.
     * @param string   $role            Role slug.
     * @param int      $subscription_id Subscription ID.
     * @return void
     */
    private function removeUserRole(\WP_User $user, string $role, int $subscription_id = 0): void
    {
        $role = sanitize_key($role);
        if (!self::isAssignableRole($role) || !in_array($role, $user->roles, true)) {
            return;
        }

        $user->remove_role($role);
        $this->logRoleChange($user, $role, 'removed', $subscription_id);
    }

    /**
     * Add member audit note for role changes.
     *
     * @param \WP_User $user            User object.
     * @param string   $role            Role slug.
     * @param string   $action          assigned|removed.
     * @param int      $subscription_id Subscription ID.
     * @param bool     $fallback        Whether this is fallback assignment.
     * @return void
     */
    private function logRoleChange(\WP_User $user, string $role, string $action, int $subscription_id = 0, bool $fallback = false): void
    {
        if (!function_exists('arraysubs_add_global_note')) {
            return;
        }

        $label = $action === 'removed'
            ? __('Role removed', 'arraysubs')
            : ($fallback ? __('Role assigned (fallback)', 'arraysubs') : __('Role assigned', 'arraysubs'));

        $subscription_text = $subscription_id > 0
            ? sprintf(
                /* translators: %d: subscription ID. */
                __(' Subscription #%d.', 'arraysubs'),
                $subscription_id
            )
            : '';

        $content = sprintf(
            /* translators: 1: audit label, 2: user ID, 3: user email, 4: role slug, 5: optional subscription text. */
            __('%1$s: user #%2$d (%3$s), role %4$s.%5$s', 'arraysubs'),
            $label,
            (int) $user->ID,
            esc_html($user->user_email),
            esc_html($role),
            $subscription_text
        );

        $audit_changes = [];
        if (function_exists('arraysubs_create_audit_change_entry')) {
            $audit_changes[] = arraysubs_create_audit_change_entry(
                __('Role', 'arraysubs'),
                $action === 'removed' ? $role : '',
                $action === 'removed' ? '' : $role
            );
        }

        arraysubs_add_global_note(
            $content,
            'private',
            get_current_user_id() ?: 0,
            $audit_changes,
            'member'
        );
    }

    /**
     * Debug log for role changes
     *
     * @param int    $subscription_id Subscription ID.
     * @param int    $user_id         User ID.
     * @param string $new_status      New status.
     * @param string $old_status      Old status.
     * @return void
     */
    private function debugLog(int $subscription_id, int $user_id, string $new_status, string $old_status): void
    {
        if (!defined('WP_DEBUG') || !WP_DEBUG) {
            return;
        }
    }
}
