<?php

/**
 * Read old restriction settings without changing their access decisions.
 *
 * The editor and the runtime share a versioned configuration. Version 1 keeps
 * the original login-only/visibility semantics; version 2 uses login as a
 * prerequisite. Reading an old record never rewrites the source record.
 *
 * @package ArraySubs\Features\MembersAccess\Services
 */

namespace ArraySubs\Features\MembersAccess\Services;

defined('ABSPATH') || exit;

final class RestrictionCompatibility
{
    public const CURRENT_VERSION = 2;
    public const LEGACY_VERSION  = 1;

    /** Decode saved JSON before defaults erase the distinction between formats. */
    public static function normalizeRaw($raw): array
    {
        if (is_string($raw)) {
            $raw = json_decode($raw, true);
        }

        return is_array($raw) ? $raw : [];
    }

    /** Identify the format using fields actually present in the saved record. */
    public static function isLegacy($raw, string $surface = 'post'): bool
    {
        $raw = self::normalizeRaw($raw);
        if (isset($raw['accessVersion']) && (int) $raw['accessVersion'] >= self::CURRENT_VERSION) {
            return false;
        }
        if ((int) ($raw['accessVersion'] ?? 0) === self::LEGACY_VERSION || isset($raw['legacy'])) {
            return true;
        }

        foreach (['mode', 'visShow', 'visFallback'] as $key) {
            if (array_key_exists($key, $raw)) {
                return true;
            }
        }

        // These fields were introduced with the unified flow, before the
        // explicit version existed. An explicitly saved choice takes priority.
        if (array_key_exists('useDefaultMessage', $raw)) {
            return false;
        }
        if ($surface === 'gutenberg' && array_key_exists('enabled', $raw)) {
            return false;
        }

        // Gutenberg omits default-valued attributes. An unmarked block can be
        // an original login-only rule, so retain its original access semantics.
        return $surface !== 'post' || $raw !== [];
    }

    /** Build the small descriptor retained by subsequent editor saves. */
    public static function legacy(array $raw, string $surface = 'post'): array
    {
        $saved = isset($raw['legacy']) && is_array($raw['legacy']) ? $raw['legacy'] : [];
        $mode = $saved['mode'] ?? ($raw['mode'] ?? 'restrict');
        $mode = in_array($mode, ['restrict', 'visibility', 'conditions'], true) ? $mode : 'restrict';
        $show = $saved['show'] ?? ($raw['visShow'] ?? 'logged_in');
        $source = $saved['surface'] ?? $surface;

        $descriptor = [
            'mode'      => $mode,
            'show'      => $show === 'logged_out' ? 'logged_out' : 'logged_in',
            'loginOnly' => rest_sanitize_boolean($saved['loginOnly'] ?? ($raw['loginRequired'] ?? false)),
            'fallback'  => wp_kses_post((string) ($saved['fallback'] ?? ($raw['visFallback'] ?? ''))),
            'surface'   => in_array($source, ['post', 'gutenberg', 'elementor', 'meta'], true) ? $source : 'post',
        ];

        if ($mode === 'conditions') {
            // Arbitrary nested trees predate the configurator and cannot be
            // represented faithfully by the new flat optional fields.
            $descriptor['conditions'] = arraysubs_normalize_conditions($saved['conditions'] ?? ($raw['conditions'] ?? []));
        }

        return $descriptor;
    }
}
