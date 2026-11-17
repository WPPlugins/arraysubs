<?php

namespace ArraySubs\Features\MembersAccess\Services;

defined('ABSPATH') || exit;

/** Keep URL enforcement, validation and conflict detection on the same matcher. */
class UrlRuleMatcher
{
    public static function matches(string $path, array $rule): bool
    {
        $pattern = (string) ($rule['pattern'] ?? '');
        if ($pattern === '') {
            return false;
        }
        $path = self::normalizePath($path);
        $type = $rule['pattern_type'] ?? 'prefix';
        if ($type === 'regex') {
            return self::matchRegex($pattern, $path) === 1;
        }
        // Treat only an actual trailing star as prefix syntax, not an encoded literal star.
        $pattern = rawurldecode($type === 'prefix' ? rtrim($pattern, '*') : $pattern);
        switch ($type) {
            case 'exact':
                return strcasecmp($path, $pattern) === 0;
            case 'prefix':
                return stripos($path, $pattern) === 0;
            case 'contains':
                return stripos($path, $pattern) !== false;
            default:
                return false;
        }
    }

    public static function excludes(string $path, array $rule): bool
    {
        $path = self::normalizePath($path);
        foreach ($rule['exclusions'] ?? [] as $exclusion) {
            $exclusion = trim((string) $exclusion);
            if ($exclusion !== '' && stripos($path, rawurldecode(rtrim($exclusion, '*'))) === 0) {
                return true;
            }
        }
        return false;
    }

    private static function normalizePath(string $path): string
    {
        // Split the real query first, then decode once; preserve literal plus and encoded question marks.
        return rawurldecode(explode('?', $path, 2)[0]);
    }

    /** Preserve PCRE escapes and quoted literals by using a delimiter absent from the source. */
    public static function matchRegex(string $pattern, string $path): int|false
    {
        foreach (['~', '#', '%', '!', ';', '@', '`', "\x01"] as $delimiter) {
            if (!str_contains($pattern, $delimiter)) {
                return @preg_match($delimiter . $pattern . $delimiter . 'i', $path);
            }
        }
        return false;
    }
}
