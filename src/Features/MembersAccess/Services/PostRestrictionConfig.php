<?php

/**
 * Per-post restriction configuration store.
 *
 * Owns the `_arraysubs_restrict_config` post meta: its shape, sanitisation, and
 * the translation of that shape into the `{logic, rules}` condition array the
 * shared ConditionEvaluator already understands. The configuration mirrors the
 * `arraysubs/content-restricted` Gutenberg block attributes one-for-one, plus a
 * denial action (message or redirect) that only makes sense for a whole page.
 *
 * Saving also mirrors the derived values into the pre-existing per-post meta
 * (`_arraysubs_restrict_enabled` / `_conditions` / `_message`) so ContentGating
 * and the access-rule conflict detector keep working unchanged.
 *
 * @package ArraySubs\Features\MembersAccess\Services
 */

namespace ArraySubs\Features\MembersAccess\Services;

defined('ABSPATH') || exit;

/**
 * Class PostRestrictionConfig
 */
class PostRestrictionConfig
{
    /**
     * Canonical configuration meta key (JSON encoded).
     */
    const META_CONFIG = '_arraysubs_restrict_config';

    /**
     * Legacy/derived meta keys consumed by ContentGating and the conflict detector.
     */
    const META_ENABLED    = '_arraysubs_restrict_enabled';
    const META_CONDITIONS = '_arraysubs_restrict_conditions';
    const META_MESSAGE    = '_arraysubs_restrict_message';

    /**
     * REST field name exposed on every supported post type.
     */
    const REST_FIELD = 'arraysubs_restriction';

    /**
     * Default configuration.
     *
     * @return array<string,mixed>
     */
    public static function defaults(): array
    {
        return [
            'accessVersion'  => RestrictionCompatibility::CURRENT_VERSION,
            'enabled'        => false,
            'status'         => [],
            'roles'          => [],
            'products'       => [],
            'variations'     => [],
            'purchased'      => [],
            'lifetimeSpent'  => '',
            'condition'      => 'and',
            'feature'        => '',
            'featureMatch'   => 'has',
            'featureValue'   => '',
            'featureOp'      => '>=',
            'aggregation'    => 'sum',
            'deniedAction'   => 'message',
            'message'        => '',
            'useDefaultMessage' => true,
            'redirectType'   => 'page',
            'redirectPageId' => 0,
            'redirectPageLabel' => '',
            'redirectUrl'    => '',
            'loginRequired'  => false,
            'showToAdmins'   => true,
        ];
    }

    /**
     * Normalise an untrusted configuration payload (array or JSON string).
     *
     * @param mixed $raw Raw configuration.
     * @return array<string,mixed>
     */
    public static function sanitize($raw): array
    {
        $raw = RestrictionCompatibility::normalizeRaw($raw);

        $defaults = self::defaults();
        $legacy_post = (int) ($raw['accessVersion'] ?? 2) === RestrictionCompatibility::LEGACY_VERSION
            && (($raw['legacy']['surface'] ?? 'post') === 'post');

        $condition     = arraysubs_normalize_condition_logic($raw['condition'] ?? null);
        $feature_match = in_array($raw['featureMatch'] ?? '', ['has', 'min_total', 'min_single', 'custom'], true)
            ? $raw['featureMatch']
            : $defaults['featureMatch'];
        $feature_op    = in_array($raw['featureOp'] ?? '', ['=', '!=', '>', '<', '>=', '<='], true)
            ? $raw['featureOp']
            : $defaults['featureOp'];
        $aggregation   = in_array($raw['aggregation'] ?? '', ['sum', 'max'], true) ? $raw['aggregation'] : $defaults['aggregation'];
        $denied        = (($raw['deniedAction'] ?? '') === 'redirect') ? 'redirect' : 'message';
        $redirect_type = (($raw['redirectType'] ?? '') === 'url') ? 'url' : 'page';

        $config = [
            'accessVersion'  => (int) ($raw['accessVersion'] ?? RestrictionCompatibility::CURRENT_VERSION) === RestrictionCompatibility::LEGACY_VERSION
                ? RestrictionCompatibility::LEGACY_VERSION : RestrictionCompatibility::CURRENT_VERSION,
            'enabled'        => self::sanitizeBoolean($raw, 'enabled', false, $legacy_post),
            'status'         => self::sanitizeKeyList($raw['status'] ?? []),
            'roles'          => self::sanitizeKeyList($raw['roles'] ?? []),
            'products'       => self::sanitizeIdList($raw['products'] ?? []),
            'variations'     => self::sanitizeIdList($raw['variations'] ?? []),
            'purchased'      => self::sanitizeIdList($raw['purchased'] ?? []),
            'lifetimeSpent'  => self::sanitizeNumericString($raw['lifetimeSpent'] ?? ''),
            'condition'      => $condition,
            'feature'        => sanitize_text_field((string) ($raw['feature'] ?? '')),
            'featureMatch'   => $feature_match,
            'featureValue'   => self::sanitizeNumericString($raw['featureValue'] ?? ''),
            'featureOp'      => $feature_op,
            'aggregation'    => $aggregation,
            'deniedAction'   => $denied,
            'message'        => wp_kses_post((string) ($raw['message'] ?? '')),
            'useDefaultMessage' => rest_sanitize_boolean($raw['useDefaultMessage'] ?? ((int) ($raw['accessVersion'] ?? 2) !== RestrictionCompatibility::LEGACY_VERSION)),
            'redirectType'   => $redirect_type,
            'redirectPageId' => absint($raw['redirectPageId'] ?? 0),
            // Display-only: the picked page's title, so the editor summary can
            // name the destination without a second REST round-trip.
            'redirectPageLabel' => sanitize_text_field((string) ($raw['redirectPageLabel'] ?? '')),
            'redirectUrl'    => esc_url_raw(trim((string) ($raw['redirectUrl'] ?? ''))),
            'loginRequired'  => self::sanitizeBoolean($raw, 'loginRequired', false, $legacy_post),
            'showToAdmins'   => self::sanitizeBoolean($raw, 'showToAdmins', true, $legacy_post),
        ];

        // Member conditions require an identity. This prerequisite never enters
        // the ALL/ANY group and therefore cannot make an OR rule always pass.
        if ($config['accessVersion'] === RestrictionCompatibility::LEGACY_VERSION) {
            // A legacy per-post payload used PHP's !empty boolean contract.
            // Normalize before deriving its original login-only override.
            $raw['loginRequired'] = $config['loginRequired'];
            $config['legacy'] = RestrictionCompatibility::legacy($raw);
            // Preserve the original source fields during an unrelated edit.
            if (array_key_exists('mode', $raw)) {
                $config['mode'] = ($raw['mode'] ?? '') === 'visibility' ? 'visibility' : 'restrict';
            }
            if (array_key_exists('visShow', $raw)) {
                $config['visShow'] = ($raw['visShow'] ?? '') === 'logged_out' ? 'logged_out' : 'logged_in';
            }
            if (array_key_exists('visFallback', $raw)) {
                $config['visFallback'] = wp_kses_post((string) $raw['visFallback']);
            }
        } else {
            $config['loginRequired'] = $config['loginRequired'] || self::hasConditions($config);
        }

        return $config;
    }

    /** Normalize a saved record while retaining the original access contract. */
    public static function fromStored($raw, string $surface = 'post'): array
    {
        $raw = RestrictionCompatibility::normalizeRaw($raw);

        if (RestrictionCompatibility::isLegacy($raw, $surface)) {
            if (($raw['legacy']['surface'] ?? $surface) === 'post') {
                foreach (['enabled' => false, 'loginRequired' => false, 'showToAdmins' => true] as $key => $default) {
                    $raw[$key] = self::sanitizeBoolean($raw, $key, $default, true);
                }
            }
            $raw['legacy'] = RestrictionCompatibility::legacy($raw, $surface);
            $raw['accessVersion'] = RestrictionCompatibility::LEGACY_VERSION;
            // Old custom messages were implicitly enabled. An explicit later
            // default/custom choice must survive without being inferred again.
            if (!array_key_exists('useDefaultMessage', $raw)) {
                $raw['useDefaultMessage'] = false;
            }
        } else {
            $raw['accessVersion'] = RestrictionCompatibility::CURRENT_VERSION;
        }

        if (!array_key_exists('enabled', $raw) && $surface === 'gutenberg') {
            $raw['enabled'] = true;
        }

        return self::sanitize($raw);
    }

    /**
     * Read the stored configuration for a post.
     *
     * @param int $post_id Post ID.
     * @return array<string,mixed>
     */
    public static function get(int $post_id): array
    {
        $config = self::getCanonical($post_id);

        if (self::isActive($config)) {
            return $config;
        }

        // Variations inherit an active parent before direct-meta fallback runs.
        // Do not promote a dormant child tree above that existing precedence.
        if (get_post_type($post_id) === 'product_variation') {
            $parent_id = wp_get_post_parent_id($post_id);
            if ($parent_id > 0 && $parent_id !== $post_id && self::isActive(self::getCanonical($parent_id))) {
                return $config;
            }
        }

        // Legacy integrations can still write these keys after a disabled or
        // empty configurator record exists. The live gate falls back to them,
        // so the editor must expose the same effective tree before saving.
        if (get_post_meta($post_id, self::META_ENABLED, true) !== '1') {
            return $config;
        }
        $conditions = get_post_meta($post_id, self::META_CONDITIONS, true);
        if (is_string($conditions)) {
            $conditions = json_decode($conditions, true);
        }
        if (!is_array($conditions)) {
            return $config;
        }

        return self::fromStored([
            'enabled' => true,
            'accessVersion' => RestrictionCompatibility::LEGACY_VERSION,
            'message' => get_post_meta($post_id, self::META_MESSAGE, true),
            'showToAdmins' => false,
            'legacy' => [
                'mode' => 'conditions',
                'conditions' => $conditions,
                'surface' => 'meta',
                'loginOnly' => false,
            ],
        ], 'meta');
    }

    /** Read only the configurator record, without promoting legacy fallback meta. */
    public static function getCanonical(int $post_id): array
    {
        $stored = get_post_meta($post_id, self::META_CONFIG, true);

        return empty($stored) ? self::defaults() : self::fromStored($stored);
    }

    /**
     * Persist a configuration and mirror the values ContentGating reads.
     *
     * @param int   $post_id Post ID.
     * @param array $config  Raw (unsanitised) configuration.
     * @return array<string,mixed> The sanitised configuration that was stored.
     */
    public static function save(int $post_id, $config): array
    {
        if (!arraysubs_is_module_enabled('member_access')) {
            return self::get($post_id);
        }

        $raw = RestrictionCompatibility::normalizeRaw($config);
        $explicit_legacy = (int) ($raw['accessVersion'] ?? 0) === RestrictionCompatibility::LEGACY_VERSION
            || isset($raw['legacy'])
            || array_key_exists('mode', $raw)
            || array_key_exists('visShow', $raw)
            || array_key_exists('visFallback', $raw);
        // An editor loaded before the update can still submit its original
        // shape. Preserve that contract until an explicit conversion is saved.
        $config = $explicit_legacy && (int) ($raw['accessVersion'] ?? 0) < RestrictionCompatibility::CURRENT_VERSION
            ? self::fromStored($raw) : self::sanitize($raw);

        // A cached editor may post the exact inactive record that predates a
        // legacy integration's effective fallback. Preserve that unchanged
        // payload; today's deliberate Off action carries a different descriptor.
        $stored_raw = RestrictionCompatibility::normalizeRaw(get_post_meta($post_id, self::META_CONFIG, true));
        if (!self::isActive($config) && $raw !== [] && $raw === $stored_raw) {
            $effective = self::get($post_id);
            if (self::isActive($effective) && ($effective['legacy']['surface'] ?? '') === 'meta') {
                $config = $effective;
            }
        }

        // Refresh the cached page title so a renamed target never shows a stale
        // label in the editor summary.
        if ($config['redirectType'] === 'page' && $config['redirectPageId'] > 0) {
            $config['redirectPageLabel'] = (string) get_the_title($config['redirectPageId']);
        }

        $active = self::isActive($config);

        update_post_meta($post_id, self::META_CONFIG, wp_slash(wp_json_encode($config)));

        if ($active) {
            update_post_meta($post_id, self::META_ENABLED, '1');
            update_post_meta(
                $post_id,
                self::META_CONDITIONS,
                wp_slash(wp_json_encode(self::buildConditions($config)))
            );
        } else {
            delete_post_meta($post_id, self::META_ENABLED);
            delete_post_meta($post_id, self::META_CONDITIONS);
        }

        // Retain the message as a fallback for an empty or self-referencing redirect.
        if ($active && !$config['useDefaultMessage'] && $config['message'] !== '') {
            update_post_meta($post_id, self::META_MESSAGE, wp_slash($config['message']));
        } else {
            delete_post_meta($post_id, self::META_MESSAGE);
        }

        return $config;
    }

    /**
     * Whether the configuration is switched on AND expresses a real rule.
     *
     * An enabled-but-empty configuration is treated as "no restriction" so the
     * absence of rules cannot silently lock a page nobody gated. Login-only
     * is itself an explicit restriction.
     *
     * @param array $config Sanitised configuration.
     * @return bool
     */
    public static function isActive(array $config): bool
    {
        if (empty($config['enabled'])) {
            return false;
        }

        if ((int) ($config['accessVersion'] ?? 2) === RestrictionCompatibility::LEGACY_VERSION) {
            $legacy = RestrictionCompatibility::legacy($config);
            if ($legacy['mode'] === 'visibility' || $legacy['mode'] === 'conditions' || $legacy['loginOnly']) {
                return true;
            }
        }

        return !empty($config['loginRequired']) || self::hasConditions($config);
    }

    /** Whether any of the optional member conditions has a value. */
    public static function hasConditions(array $config): bool
    {
        return !empty($config['status'])
            || !empty($config['roles'])
            || !empty($config['products'])
            || !empty($config['variations'])
            || !empty($config['purchased'])
            || (isset($config['lifetimeSpent']) && trim((string) $config['lifetimeSpent']) !== '')
            || trim((string) ($config['feature'] ?? '')) !== '';
    }

    /**
     * The gate's own message while Use custom message is on, otherwise empty.
     *
     * Display sites resolve an empty message to the default for the denied
     * visitor (see arraysubs_resolve_restricted_message()), so a signed-in
     * visitor never gets the message written for visitors who are not signed in.
     */
    public static function message(array $config): string
    {
        return rest_sanitize_boolean($config['useDefaultMessage'] ?? true)
            ? '' : (string) ($config['message'] ?? '');
    }

    /**
     * Translate the configuration into ConditionEvaluator rules.
     *
     * @param array $config Sanitised configuration.
     * @return array{logic:string,rules:array<int,array<string,mixed>>}
     */
    public static function buildConditions(array $config): array
    {
        if ((int) ($config['accessVersion'] ?? 2) === RestrictionCompatibility::LEGACY_VERSION) {
            $legacy = RestrictionCompatibility::legacy($config);
            if ($legacy['loginOnly'] || $legacy['mode'] === 'visibility') {
                return [
                    'logic' => 'and',
                    'rules' => [[
                        'type' => 'user_login_status',
                        'login_status' => $legacy['loginOnly'] ? 'logged_in' : $legacy['show'],
                    ]],
                ];
            }
            if ($legacy['mode'] === 'conditions') {
                return $legacy['conditions'];
            }
        }

        $rules = [];

        if (!empty($config['status'])) {
            $rules[] = ['type' => 'subscription_status', 'statuses' => $config['status']];
        }

        if (!empty($config['products'])) {
            $rules[] = ['type' => 'has_active_subscription', 'product_ids' => $config['products']];
        }

        if (!empty($config['variations'])) {
            $rules[] = ['type' => 'has_subscription_variation', 'variation_ids' => $config['variations']];
        }

        if (!empty($config['purchased'])) {
            $rules[] = ['type' => 'purchased_product', 'product_ids' => $config['purchased']];
        }

        if ($config['lifetimeSpent'] !== '') {
            $rules[] = [
                'type'     => 'lifetime_spent',
                'operator' => '>=',
                'amount'   => (float) $config['lifetimeSpent'],
            ];
        }

        if ($config['feature'] !== '') {
            $feature = self::featureRule($config);
            $rules[] = [
                'type'        => 'feature_value',
                'feature_key' => $config['feature'],
                'operator'    => $feature['operator'],
                'value'       => $feature['value'],
                'aggregation' => $feature['aggregation'],
            ];
        }

        if (!empty($config['roles'])) {
            $rules[] = ['type' => 'user_role', 'roles' => $config['roles']];
        }

        return [
            'logic' => $config['condition'],
            'rules' => $rules,
        ];
    }

    /**
     * Translate the guided "How to check it" mode into evaluator arguments.
     *
     * Mirrors GutenbergIntegration\Services\Hooks::featureAttributes().
     *
     * @param array $config Sanitised configuration.
     * @return array{operator:string,value:float,aggregation:string}
     */
    private static function featureRule(array $config): array
    {
        $amount = $config['featureValue'] !== '' ? (float) $config['featureValue'] : 1.0;

        switch ($config['featureMatch']) {
            case 'min_total':
                return ['operator' => '>=', 'value' => $amount, 'aggregation' => 'sum'];

            case 'min_single':
                return ['operator' => '>=', 'value' => $amount, 'aggregation' => 'max'];

            case 'custom':
                return [
                    'operator'    => $config['featureOp'],
                    'value'       => $amount,
                    'aggregation' => $config['aggregation'],
                ];

            case 'has':
            default:
                return ['operator' => '>=', 'value' => 1.0, 'aggregation' => 'any'];
        }
    }

    /**
     * Sanitise a list of slugs.
     *
     * @param mixed $value Raw list.
     * @return string[]
     */
    private static function sanitizeKeyList($value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $out = [];
        foreach ($value as $item) {
            $item = sanitize_key((string) $item);
            if ($item !== '') {
                $out[$item] = $item;
            }
        }

        return array_values($out);
    }

    /**
     * Sanitise a list of post IDs.
     *
     * @param mixed $value Raw list.
     * @return int[]
     */
    private static function sanitizeIdList($value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $out = [];
        foreach ($value as $item) {
            $id = absint($item);
            if ($id > 0) {
                $out[$id] = $id;
            }
        }

        return array_values($out);
    }

    /**
     * Keep a numeric field as a string ('' when unset) so "0" survives round-trips.
     *
     * @param mixed $value Raw value.
     * @return string
     */
    private static function sanitizeNumericString($value): string
    {
        if ($value === null || $value === '' || is_array($value)) {
            return '';
        }

        return is_numeric($value) ? (string) ($value + 0) : '';
    }

    /** Keep old per-post truthiness while distinguishing explicit null from absence. */
    private static function sanitizeBoolean(array $raw, string $key, bool $default, bool $original = false): bool
    {
        if (!array_key_exists($key, $raw)) {
            return $default;
        }

        return $original ? !empty($raw[$key]) : rest_sanitize_boolean($raw[$key]);
    }
}
