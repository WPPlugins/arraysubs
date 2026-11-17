<?php

namespace ArraySubs\Features\SubscriptionAdmin\Services;

defined('ABSPATH') || exit;

/** Safe, read-only metadata inspection for authenticated store administrators. */
class SubscriptionMetadata
{
    /** Preserve every key and repeated meta row, decoding stored structures for display. */
    public static function forSubscription(int $subscription_id): array
    {
        $stored = get_post_meta($subscription_id);
        ksort($stored, SORT_NATURAL | SORT_FLAG_CASE);
        $metadata = [];
        foreach ($stored as $key => $values) {
            $redacted = false;
            $decoded = [];
            foreach ($values as $value) {
                $decoded[] = self::value(maybe_unserialize($value), (string) $key, $redacted);
            }
            $metadata[] = ['key' => (string) $key, 'values' => $decoded, 'redacted' => $redacted];
        }
        return $metadata;
    }

    /** Retain JSON-safe values while removing credentials and private file locations. */
    private static function value($value, string $key, bool &$redacted, int $depth = 0)
    {
        if ($depth > 32 || self::sensitiveKey($key)) {
            $redacted = true;
            return '[Redacted]';
        }
        if (is_string($value)) {
            $trimmed = ltrim($value);
            if (isset($trimmed[0]) && ($trimmed[0] === '[' || $trimmed[0] === '{')) {
                $decoded = json_decode($value, true, 32);
                if (JSON_ERROR_NONE === json_last_error() && is_array($decoded)) {
                    return self::value($decoded, '', $redacted, $depth + 1);
                }
            }
            if (self::sensitiveString($value)) {
                $redacted = true;
                return '[Redacted]';
            }
            // Invalid byte sequences must not break the entire REST response.
            return wp_check_invalid_utf8($value, true);
        }
        if ($value instanceof \stdClass) {
            $value = get_object_vars($value);
        }
        if (is_array($value)) {
            $safe = [];
            foreach ($value as $child_key => $child) {
                $safe[$child_key] = self::value($child, is_string($child_key) ? $child_key : '', $redacted, $depth + 1);
            }
            return $safe;
        }
        if ($value === null || is_bool($value) || is_int($value) || (is_float($value) && is_finite($value))) {
            return $value;
        }
        $redacted = true;
        return '[Unsupported value]';
    }

    /** Keys remain visible even when their values contain privileged material. */
    private static function sensitiveKey(string $key): bool
    {
        $key = strtolower(preg_replace('/([a-z])([A-Z])/', '$1_$2', $key));
        return (bool) preg_match('/(?:^|[_-])(?:password|passwd|secret|token|tokens|credential|credentials|auth|authorization|nonce|session|signature|scope|cart)(?:[_-]|$)/', $key)
            || (bool) preg_match('/(?:^|[_-])(?:api|private|encryption|signing|access|refresh|consumer)[_-]?key(?:[_-]|$)/', $key)
            || (bool) preg_match('/(?:^|[_-])(?:path|file_path|tmp_name|storage_path|private_path|encrypted_path|relative_path|attached_file)(?:[_-]|$)/', $key)
            || in_array($key, ['_order_key', 'order_key'], true);
    }

    /** Detect secrets embedded in otherwise ordinary-looking string values. */
    private static function sensitiveString(string $value): bool
    {
        if (preg_match('~(?:arraysubs-checkout-uploads[/\\\\]|-----BEGIN (?:[A-Z ]+ )?PRIVATE KEY-----|\b(?:sk|rk)_(?:live|test)_|\b(?:pi|seti)_[A-Za-z0-9]+_secret_|\bwc_order_[A-Za-z0-9]+|\bBearer\s+\S+)~i', $value)
            || preg_match('~^(?:/(?:Users|home|root|var|tmp|private|srv|opt|etc|usr|mnt|Volumes|data|www|html|storage|app|run)/|[A-Z]:[\\\\/]|(?:\.\./)+)~i', $value)) {
            return true;
        }
        $url = wp_parse_url($value);
        if (!is_array($url) || !isset($url['scheme'])) {
            return false;
        }
        if (isset($url['user']) || isset($url['pass'])) {
            return true;
        }
        if (empty($url['query'])) {
            return false;
        }
        parse_str($url['query'], $query);
        foreach (array_keys($query) as $key) {
            if (self::sensitiveKey((string) $key) || in_array(strtolower((string) $key), ['key', 'signature', 'sig'], true)) {
                return true;
            }
        }
        return false;
    }
}
