<?php

namespace ArraySubs\Supports;

defined('ABSPATH') || exit;

/** Durable delivery of ArraySubs offboarding receipts. */
final class OffboardingDelivery
{
    private const PREFIX = 'arraysubs_offboarding_pending_';
    private const ENDPOINT = 'https://user-portal.arrayhash.com/api/plugins/offboarding/';

    /** Store before attempting HTTP so a timeout never loses the local receipt. */
    public static function enqueue(array $payload): bool
    {
        $key = self::PREFIX . $payload['event_id'];
        $record = ['payload' => $payload, 'attempt' => 0, 'retry_at' => 0];
        if (!add_option($key, $record, '', false) && !is_array(get_option($key))) {
            throw new \RuntimeException('Could not persist the offboarding receipt.');
        }

        return self::deliver($key);
    }

    /** Runs while ArraySubs is loaded, including after reactivation. */
    public static function recover(): void
    {
        if (!is_admin() || wp_doing_ajax()) {
            return;
        }

        add_action('shutdown', [self::class, 'flush']);
    }

    /** Limit recovery work and retain failed receipts until the portal acknowledges them. */
    public static function flush(): void
    {
        global $wpdb;
        $cursor = (int) get_option('arraysubs_offboarding_recovery_cursor', 0);
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT option_id, option_name FROM {$wpdb->options} WHERE option_name LIKE %s AND option_id > %d ORDER BY option_id ASC LIMIT 3",
            $wpdb->esc_like(self::PREFIX) . '%',
            $cursor
        ));
        foreach ($rows as $row) {
            self::deliver($row->option_name);
        }
        // Rotate through the outbox: older poison or backoff entries must never
        // starve later deactivations. Each admin request does bounded work.
        $last = !empty($rows) ? end($rows) : null;
        update_option('arraysubs_offboarding_recovery_cursor', count($rows) < 3 ? 0 : (int) $last->option_id, false);
    }

    private static function deliver(string $key): bool
    {
        $record = get_option($key);
        if (!is_array($record) || !is_array($record['payload'] ?? null)
            || PluginOffboarding::SLUG !== ($record['payload']['plugin_slug'] ?? '')) {
            return false;
        }
        if ((int) ($record['retry_at'] ?? 0) > time()) {
            return false;
        }

        // Set the next attempt before I/O. Concurrent deliveries are harmless:
        // the portal's unique event ID acknowledges the same receipt only once.
        $record['attempt'] = (int) ($record['attempt'] ?? 0) + 1;
        $record['retry_at'] = time() + min(HOUR_IN_SECONDS, 30 * (2 ** min(7, $record['attempt'])));
        update_option($key, $record, false);

        try {
            $url = esc_url_raw((string) apply_filters('arraysubs_offboarding_endpoint', self::ENDPOINT));
            if (!wp_http_validate_url($url)) {
                return false;
            }
            $response = wp_remote_post($url, [
                'timeout' => 3,
                'redirection' => 0,
                'headers' => ['Accept' => 'application/json', 'Content-Type' => 'application/json'],
                'body' => wp_json_encode($record['payload'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'data_format' => 'body',
            ]);
            if (is_wp_error($response)) {
                return false;
            }
            $status = (int) wp_remote_retrieve_response_code($response);
            $body = json_decode((string) wp_remote_retrieve_body($response), true);
            if ($status >= 200 && $status < 300 && is_array($body) && true === ($body['ok'] ?? false)
                && ($body['event_id'] ?? '') === $record['payload']['event_id']) {
                delete_option($key);
                return true;
            }
        } catch (\Throwable $exception) {
            // Deactivation remains available even when HTTP hooks throw.
        }

        return false;
    }
}
