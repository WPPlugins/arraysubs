<?php

/** Preserve the original block schema before reading an unversioned record. */
namespace ArraySubs\Features\GutenbergIntegration\Services;

defined('ABSPATH') || exit;

use ArraySubs\Features\MembersAccess\Services\RestrictionCompatibility;
use ArraySubs\Features\MembersAccess\Services\PostRestrictionConfig;

final class LegacyAttributes
{
    /** Apply the schema which the original server renderer received. */
    public static function normalize(array $raw): array
    {
        if (!RestrictionCompatibility::isLegacy($raw, 'gutenberg')
            || (int) ($raw['accessVersion'] ?? 0) === RestrictionCompatibility::LEGACY_VERSION
            || isset($raw['legacy'])) {
            return $raw;
        }

        $schemas = [
            'mode' => ['type' => 'string', 'default' => 'restrict'],
            'visShow' => ['type' => 'string', 'default' => 'logged_in'],
            'visFallback' => ['type' => 'string', 'default' => ''],
            'status' => ['type' => 'array', 'default' => [], 'items' => ['type' => 'string']],
            'roles' => ['type' => 'array', 'default' => [], 'items' => ['type' => 'string']],
            'products' => ['type' => 'array', 'default' => [], 'items' => ['type' => 'integer']],
            'variations' => ['type' => 'array', 'default' => [], 'items' => ['type' => 'integer']],
            'purchased' => ['type' => 'array', 'default' => [], 'items' => ['type' => 'integer']],
            'lifetimeSpent' => ['type' => 'string', 'default' => ''],
            'condition' => ['type' => 'string', 'default' => 'and'],
            'feature' => ['type' => 'string', 'default' => ''],
            'featureMatch' => ['type' => 'string', 'default' => 'has'],
            'featureValue' => ['type' => 'string', 'default' => ''],
            'featureOp' => ['type' => 'string', 'default' => '>='],
            'aggregation' => ['type' => 'string', 'default' => 'sum'],
            'message' => ['type' => 'string', 'default' => ''],
            'loginRequired' => ['type' => 'boolean', 'default' => false],
            'showToAdmins' => ['type' => 'boolean', 'default' => true],
        ];
        foreach ($schemas as $key => $schema) {
            if (!array_key_exists($key, $raw)
                || is_wp_error(rest_validate_value_from_schema($raw[$key], $schema, $key))) {
                $raw[$key] = $schema['default'];
            }
        }

        // The old block had no enable switch. A new explicit version/descriptor
        // is required before that control can disable a previously saved rule.
        $raw['enabled'] = true;
        // Valid REST-schema boolean strings reached the original gate verbatim,
        // where !empty(), rather than REST boolean coercion, decided overrides.
        $raw['loginRequired'] = !empty($raw['loginRequired']);
        $raw['showToAdmins'] = !empty($raw['showToAdmins']);

        return $raw;
    }

    /** Retain the exact original shortcode inputs across ordinary editor saves. */
    public static function shortcodeAttributes(array $raw): ?array
    {
        if (!RestrictionCompatibility::isLegacy($raw, 'gutenberg')) {
            return null;
        }
        $saved = $raw['legacy']['shortcodeAttributes'] ?? null;
        $keys = ['status', 'products', 'variations', 'purchased', 'roles', 'lifetime_spent', 'feature', 'feature_min', 'feature_op', 'aggregation', 'condition'];
        if (is_array($saved) && count(array_intersect($keys, array_keys($saved))) === count($keys)) {
            $valid = true;
            foreach ($keys as $key) {
                $valid = $valid && is_string($saved[$key]);
            }
            if ($valid) {
                return array_intersect_key($saved, array_flip($keys));
            }
        }
        $original = self::normalize($raw);
        $feature = Hooks::featureAttributes($original);
        return [
            'status' => Hooks::toCsv($original['status'] ?? ''),
            'products' => Hooks::toCsv($original['products'] ?? ''),
            'variations' => Hooks::toCsv($original['variations'] ?? ''),
            'purchased' => Hooks::toCsv($original['purchased'] ?? ''),
            'roles' => Hooks::toCsv($original['roles'] ?? ''),
            'lifetime_spent' => isset($original['lifetimeSpent']) ? (string) $original['lifetimeSpent'] : '',
            'feature' => $feature['feature'],
            'feature_min' => $feature['feature_min'],
            'feature_op' => $feature['feature_op'],
            'aggregation' => $feature['aggregation'],
            'condition' => arraysubs_normalize_condition_logic($original['condition'] ?? null),
        ];
    }

    /** Canonical editor data, without rewriting the original condition meanings. */
    public static function forEditor(array $raw): array
    {
        $contract = self::shortcodeAttributes($raw);
        if ($contract === null) {
            return $raw;
        }
        $config = PostRestrictionConfig::fromStored(self::normalize($raw), 'gutenberg');
        $config['legacy']['shortcodeAttributes'] = $contract;
        return array_merge($raw, $config);
    }
}
