<?php

/**
 * Member Style Engine
 *
 * Evaluates member styling rules and resolves the body classes and custom CSS
 * that apply to a given user. Uses the shared ConditionEvaluator for membership
 * condition checks and the ScheduleEvaluator for content-dripping delays, with
 * request-level caching so the rules are only evaluated once per request.
 *
 * Flow:
 * 1. Rules are loaded from settings (member_styling.rules).
 * 2. For the current user, the engine pre-evaluates which rules qualify.
 * 3. Body classes and custom CSS are collected from the qualifying rules.
 *
 * Rules with no conditions apply to everyone, including logged-out visitors,
 * so guests (user_id 0) are never short-circuited here.
 *
 * Third-party hooks:
 * - arraysubs_member_styling_rules            — filter the raw rules before evaluation
 * - arraysubs_member_styling_qualifying_rules — filter the qualifying rules for a user
 * - arraysubs_member_styling_custom_css       — filter the resolved custom CSS
 *
 * @package ArraySubs\Features\MemberStyling\Services
 * @since 1.13.0
 */

namespace ArraySubs\Features\MemberStyling\Services;

defined('ABSPATH') || exit;

use ArraySubs\Features\MembersAccess\Services\ConditionEvaluator;
use ArraySubs\Features\MembersAccess\Services\ScheduleEvaluator;

/**
 * StyleEngine class
 */
class StyleEngine
{
    /**
     * Disable auto-loading — this is a static helper, not a hook service.
     *
     * @var bool
     */
    public static $loadable = false;

    /**
     * Loaded styling rules (request-level).
     *
     * @var array|null
     */
    private static ?array $rules = null;

    /**
     * Qualifying rules cache per user (request-level).
     *
     * @var array<int, array>
     */
    private static array $qualifying_cache = [];

    // ──────────────────────────────────────────────
    // Public API.
    // ──────────────────────────────────────────────

    /**
     * Get the configured member styling rules.
     *
     * @return array
     */
    public static function getRules(): array
    {
        if (self::$rules !== null) {
            return self::$rules;
        }

        $rules = arraysubs_get_setting('member_styling.rules', []);

        if (!is_array($rules)) {
            $rules = [];
        }

        /**
         * Filter member styling rules before evaluation.
         *
         * Allows third-party plugins to inject or modify styling rules
         * programmatically (e.g. seasonal themes, external CRM tiers).
         *
         * @since 1.13.0
         *
         * @param array $rules The raw styling rules from settings.
         */
        $filtered = apply_filters('arraysubs_member_styling_rules', $rules);

        self::$rules = is_array($filtered) ? $filtered : $rules;

        return self::$rules;
    }

    /**
     * Get all styling rules a user qualifies for.
     *
     * The result is cached per request so condition evaluation only runs once,
     * no matter how many surfaces ask for classes or CSS.
     *
     * A rule with no conditions qualifies for everyone, including guests.
     *
     * @param int $user_id User ID (0 = guest).
     * @return array Array of qualifying styling rule arrays.
     */
    public static function getQualifyingRules(int $user_id, ?int $subscription_id = null): array
    {
        if (!arraysubs_is_module_enabled('member_access') || !(bool) arraysubs_get_setting('member_styling.enabled', true)) {
            return [];
        }

        $cache_key = $user_id . '_' . ($subscription_id ?? 'all');
        if (isset(self::$qualifying_cache[$cache_key])) {
            return self::$qualifying_cache[$cache_key];
        }

        $rules = self::getRules();

        if (empty($rules)) {
            self::$qualifying_cache[$cache_key] = [];
            return [];
        }

        $evaluator          = new ConditionEvaluator('view', $subscription_id);
        $schedule_evaluator = new ScheduleEvaluator('view', $subscription_id);
        $qualifying         = [];

        foreach ($rules as $rule) {
            if (!is_array($rule) || empty($rule['enabled'])) {
                continue;
            }

            $conditions = isset($rule['conditions']) && is_array($rule['conditions'])
                ? $rule['conditions']
                : [];

            // No conditions ⇒ the rule applies to everyone, guests included.
            if (empty($conditions['rules'])) {
                if ($schedule_evaluator->isScheduleSatisfied($user_id, $rule)) {
                    $qualifying[] = $rule;
                }
                continue;
            }

            if (!$evaluator->evaluate($user_id, $conditions)) {
                continue;
            }

            // Conditions pass — check the dripping schedule.
            if ($schedule_evaluator->isScheduleSatisfied($user_id, $rule)) {
                $qualifying[] = $rule;
            }
        }

        /**
         * Filter the qualifying member styling rules for a user.
         *
         * @since 1.13.0
         *
         * @param array $qualifying Array of qualifying rule arrays.
         * @param int   $user_id    The user being evaluated (0 = guest).
         * @param array $rules      The full set of configured styling rules.
         */
        $qualifying = apply_filters('arraysubs_member_styling_qualifying_rules', $qualifying, $user_id, $rules);

        self::$qualifying_cache[$cache_key] = is_array($qualifying) ? $qualifying : [];

        return self::$qualifying_cache[$cache_key];
    }

    /**
     * Get the body classes that apply to a user.
     *
     * @param int    $user_id User ID (0 = guest).
     * @param string $context Context to resolve: 'frontend' or 'admin'.
     * @return string[] Sanitized, unique body class names.
     */
    public static function getBodyClasses(int $user_id, string $context = 'frontend', ?int $subscription_id = null): array
    {
        $classes = [];

        foreach (self::getQualifyingRules($user_id, $subscription_id) as $rule) {
            if (!self::ruleAppliesToContext($rule, $context)) {
                continue;
            }

            $raw = isset($rule['body_classes']) ? (string) $rule['body_classes'] : '';
            if ('' === trim($raw)) {
                continue;
            }

            $tokens = preg_split('/[\s,]+/', $raw);
            if (!is_array($tokens)) {
                continue;
            }

            foreach ($tokens as $token) {
                $class = sanitize_html_class((string) $token);

                if ('' === $class) {
                    continue;
                }

                $classes[] = $class;
            }
        }

        return array_values(array_unique($classes));
    }

    /**
     * Get the custom CSS that applies to a user.
     *
     * Each rule's CSS block is prefixed with a comment naming the rule so the
     * generated stylesheet stays debuggable in the browser inspector.
     *
     * @param int    $user_id User ID (0 = guest).
     * @param string $context Context to resolve: 'frontend' or 'admin'.
     * @return string Concatenated CSS, or an empty string when nothing applies.
     */
    public static function getCustomCss(int $user_id, string $context = 'frontend', ?int $subscription_id = null): string
    {
        if (!arraysubs_is_module_enabled('member_access') || !(bool) arraysubs_get_setting('member_styling.enabled', true)) {
            return '';
        }

        $blocks = [];

        foreach (self::getQualifyingRules($user_id, $subscription_id) as $rule) {
            if (!self::ruleAppliesToContext($rule, $context)) {
                continue;
            }

            $css = isset($rule['custom_css']) ? trim((string) $rule['custom_css']) : '';
            if ('' === $css) {
                continue;
            }

            // Strip every character that could close the comment early. A single
            // pass over the whole character class is required: removing "*/" with
            // str_replace() can splice the remaining characters into a brand new
            // "*/" (e.g. "**//" would collapse into one).
            $name = isset($rule['name']) ? (string) $rule['name'] : '';
            $name = (string) preg_replace('#[*/<>]+#', '', $name);

            $blocks[] = '/* rule: ' . $name . " */\n" . $css;
        }

        $output = trim(implode("\n", $blocks));

        /**
         * Filter the custom CSS resolved for a user.
         *
         * @since 1.13.0
         *
         * @param string $output  The concatenated custom CSS.
         * @param int    $user_id The user being styled (0 = guest).
         * @param string $context The resolved context ('frontend' or 'admin').
         */
        $output = apply_filters('arraysubs_member_styling_custom_css', $output, $user_id, $context);

        return trim((string) $output);
    }

    /**
     * Clear all request-level caches.
     *
     * Called on login/logout or when rules change.
     *
     * @return void
     */
    public static function clearCache(): void
    {
        self::$rules            = null;
        self::$qualifying_cache = [];
    }

    // ──────────────────────────────────────────────
    // Internal helpers.
    // ──────────────────────────────────────────────

    /**
     * Check whether a rule should be applied in the requested context.
     *
     * Admin styling is opt-in per rule via the `apply_admin` flag.
     *
     * @param array  $rule    Styling rule.
     * @param string $context Context to resolve: 'frontend' or 'admin'.
     * @return bool
     */
    private static function ruleAppliesToContext(array $rule, string $context): bool
    {
        if ('admin' === $context) {
            return !empty($rule['apply_admin']);
        }

        return true;
    }
}
