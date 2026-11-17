<?php

/**
 * Download Manager Service
 *
 * Provides downloadable files based on subscription rules.
 * Works alongside WooCommerce native downloadable products (does not interfere with them).
 *
 * @package ArraySubs\Features\MembersAccess\Services
 * @since 1.0.0
 */

namespace ArraySubs\Features\MembersAccess\Services;

use ArraySubs\Supports\ActionScheduler;

defined('ABSPATH') || exit;

/**
 * DownloadManager class
 *
 * Manages download rules that provide files to customers based on subscription conditions.
 * These files appear on the My Account → Downloads page alongside WooCommerce native downloads.
 */
class DownloadManager
{

    /**
     * Add subscription-based downloads to customer's download list
     *
     * This method appends files from matching download rules to the customer's
     * My Account → Downloads page. It does NOT interfere with WooCommerce native downloads.
     *
     * @param array $downloads Existing WooCommerce downloads.
     * @return array Modified downloads array.
     */
    public function addSubscriptionDownloads(array $downloads): array
    {
        $user_id = get_current_user_id();
        if ($user_id <= 0) {
            return $downloads;
        }

        foreach ($this->getAvailableDownloads($user_id) as $download) {
            // Display names only; the served file keeps its stored name.
            $file_name = arraysubs_translate_saved_text((string) $download['file_name']);
            $rule_name = arraysubs_translate_saved_text((string) $download['rule_name']);

            $downloads[] = [
                'download_id'         => $download['download_id'],
                'download_url'        => $download['download_url'],
                'download_name'       => $file_name,
                'product_id'          => 0,
                'product_name'        => $rule_name,
                'product_url'         => '',
                'order_id'            => 0,
                'order_key'           => '',
                'downloads_remaining' => $download['downloads_remaining'],
                'access_expires'      => $download['access_expires'],
                'file'                => [
                    'file' => $download['file_url'],
                    'name' => $file_name,
                ],
            ];
        }

        return $downloads;
    }

    /**
     * Generate a reusable protected link for a saved rule/file pair.
     *
     * The link identifies the file; it never grants the current visitor access.
     */
    public function getFileDownloadUrl(array $rule, array $file): string
    {
        return $this->getSecureDownloadUrl($this->getFileDownloadId($rule, $file));
    }

    /**
     * Generate secure download URL
     *
     * @param string $download_id Unique download ID.
     * @return string Secure download URL.
     */
    private function getSecureDownloadUrl(string $download_id): string
    {
        return add_query_arg(
            [
                'arraysubs_download' => $download_id,
                'signature'          => $this->getDownloadSignature($download_id),
            ],
            home_url('/')
        );
    }

    /** Sign the opaque file identity independently of user sessions and nonce expiry. */
    private function getDownloadSignature(string $download_id): string
    {
        return hash_hmac('sha256', 'arraysubs_download:' . $download_id, wp_salt('auth'));
    }

    /**
     * Handle download requests for subscription files
     *
     * @return void
     */
    public function handleDownloadRequest(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if (empty($_GET['arraysubs_download'])) {
            return;
        }

        if (!arraysubs_is_members_access_enabled()) {
            wp_die(
                esc_html__('This download is currently unavailable.', 'arraysubs'),
                esc_html__('Download Error', 'arraysubs'),
                ['response' => 403]
            );
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $download_id = sanitize_text_field(wp_unslash($_GET['arraysubs_download']));
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $signature = isset($_GET['signature']) ? sanitize_text_field(wp_unslash($_GET['signature'])) : '';

        // Verify the reusable signature; authorization is checked for the current user below.
        if (!hash_equals($this->getDownloadSignature($download_id), $signature)) {
            wp_die(
                esc_html__('Invalid download link.', 'arraysubs'),
                esc_html__('Download Error', 'arraysubs'),
                ['response' => 403]
            );
        }

        // Must be logged in
        if (!is_user_logged_in()) {
            wp_die(
                esc_html__('You must be logged in to download this file.', 'arraysubs'),
                esc_html__('Download Error', 'arraysubs'),
                ['response' => 403]
            );
        }

        $user_id = get_current_user_id();

        // Resolve persistent rule/file identities so reordering cannot retarget a saved link.
        $matched = null;
        foreach (arraysubs_get_setting('members_access.download_rules', []) as $rule) {
            foreach ($rule['files'] ?? [] as $file) {
                if (hash_equals($this->getFileDownloadId($rule, $file), $download_id)) {
                    $matched = ['rule' => $rule, 'file' => $file];
                    break 2;
                }
            }
        }

        if ($matched === null || empty($matched['file']['url'])) {
            wp_die(
                esc_html__('Download not found.', 'arraysubs'),
                esc_html__('Download Error', 'arraysubs'),
                ['response' => 404]
            );
        }

        $rule = $matched['rule'];
        $file = $matched['file'];

        // Check if rule is enabled
        if (empty($rule['enabled'])) {
            wp_die(
                esc_html__('This download is currently unavailable.', 'arraysubs'),
                esc_html__('Download Error', 'arraysubs'),
                ['response' => 403]
            );
        }

        // Check if downloads are allowed for this rule
        if (isset($rule['allow_download']) && !$this->toBool($rule['allow_download'])) {
            wp_die(
                esc_html__('Downloads are not allowed for this rule.', 'arraysubs'),
                esc_html__('Download Error', 'arraysubs'),
                ['response' => 403]
            );
        }

        // Verify user still meets conditions
        $evaluator = new ConditionEvaluator('download');
        $conditions = $rule['conditions'] ?? ['logic' => 'and', 'rules' => []];

        if (!$evaluator->evaluate($user_id, $conditions)) {
            wp_die(
                esc_html__('You no longer have access to this download.', 'arraysubs'),
                esc_html__('Download Error', 'arraysubs'),
                ['response' => 403]
            );
        }

        // Check dripping schedule
        $schedule_evaluator = new ScheduleEvaluator();
        if (!$schedule_evaluator->isScheduleSatisfied($user_id, $rule)) {
            wp_die(
                esc_html__('This download is not yet available. Please check back later.', 'arraysubs'),
                esc_html__('Download Not Available', 'arraysubs'),
                ['response' => 403]
            );
        }

        $file_url = $file['url'];
        $local_path = $this->resolveLocalFile($file);
        if ($local_path === '') {
            wp_die(
                esc_html__('File not found.', 'arraysubs'),
                esc_html__('Download Error', 'arraysubs'),
                ['response' => 404]
            );
        }

        if ($local_path === null) {
            $file_url = $this->getExternalRedirectUrl($file_url);
            if ($file_url === '') {
                wp_die(
                    esc_html__('Invalid download URL.', 'arraysubs'),
                    esc_html__('Download Error', 'arraysubs'),
                    ['response' => 400]
                );
            }
        }

        // Check and increment under the same lock; concurrent requests cannot exceed the limit.
        $access = $this->getFileAccess($user_id, $rule, $file, true);
        if (is_wp_error($access)) {
            wp_die(
                esc_html($access->get_error_message()),
                esc_html__('Download Error', 'arraysubs'),
                ['response' => $access->get_error_data()['status'] ?? 403]
            );
        }

        // Serve the file
        $file_name = $local_path === null ? '' : $this->getDownloadFileName((string) ($file['name'] ?? ''), $local_path);
        $this->serveFile($local_path, $file_url, $file_name);
    }

    /**
     * Name a streamed file after its rule label while keeping the real file's extension.
     *
     * Compound archive suffixes such as `.tar.gz` are kept whole. A label that
     * already ends in the real extension, or in an alias of it that maps to the
     * same MIME type (`.jpeg` for a `.jpg` file), is left as is.
     *
     * @param string $label     Rule file display name (may omit the extension).
     * @param string $file_path Resolved local path being streamed.
     * @return string Unsanitized download file name.
     */
    private function getDownloadFileName(string $label, string $file_path): string
    {
        $label = trim($label);
        if ($label === '') {
            return wp_basename($file_path);
        }

        $extension = (string) pathinfo($file_path, PATHINFO_EXTENSION);
        if ($extension === '') {
            return $label;
        }

        if (preg_match('/\.(tar\.[a-z0-9]+)$/i', wp_basename($file_path), $matches)) {
            $extension = $matches[1];
        }

        if (str_ends_with(strtolower($label), '.' . strtolower($extension))) {
            return $label;
        }

        $label_extension = (string) pathinfo($label, PATHINFO_EXTENSION);
        if ($label_extension !== '') {
            $label_type = wp_check_filetype('file.' . $label_extension)['type'];
            if ($label_type && $label_type === wp_check_filetype($file_path)['type']) {
                return $label;
            }
        }

        return $label . '.' . $extension;
    }

    /**
     * Serve file for download
     *
     * @param string|null $local_path Validated local path, or null for a redirect.
     * @param string      $file_url   Validated redirect URL for non-local files.
     * @param string      $file_name  Display name for the file.
     * @return void
     */
    private function serveFile(?string $local_path, string $file_url, string $file_name): void
    {
        // Validated local files are streamed so protected uploads stay private.
        if ($local_path !== null) {
            $this->downloadLocalFile($local_path, $file_name);
            exit;
        }

        // Otherwise redirect to the file URL
        // (for external files or CDN-hosted files)
        // The saved external target was validated before consuming access.
        wp_redirect($file_url);
        exit;
    }

    /** Validate only the destination configured by the authorized download rule. */
    private function getExternalRedirectUrl(string $file_url): string
    {
        $file_url = esc_url_raw($file_url, ['http', 'https']);
        $parts = wp_parse_url($file_url);
        if (
            !is_array($parts)
            || empty($parts['host'])
            || !in_array($parts['scheme'] ?? '', ['http', 'https'], true)
            || isset($parts['user'])
            || isset($parts['pass'])
        ) {
            return '';
        }

        $allow_host = static function (array $hosts) use ($parts): array {
            $hosts[] = $parts['host'];
            return $hosts;
        };
        add_filter('allowed_redirect_hosts', $allow_host);
        try {
            return wp_validate_redirect($file_url, '');
        } finally {
            remove_filter('allowed_redirect_hosts', $allow_host);
        }
    }

    /**
     * Resolve a same-site file before recording a successful download request.
     *
     * Only regular files inside the uploads directory, or the exact stored file
     * of the media-library attachment the URL points to (e.g. a symlinked or
     * relocated uploads folder), are streamed. Same-site files elsewhere fall
     * back to the validated redirect, so PHP never reads them.
     *
     * @param array $file Saved download-rule file entry.
     * @return string|null Real path to stream; null when the URL is not a
     *                     streamable same-site file; '' when it must be denied.
     */
    private function resolveLocalFile(array $file): ?string
    {
        $file_url = (string) ($file['url'] ?? '');
        $upload_dir = wp_upload_dir();
        $relative = null;
        $base_path = '';
        foreach ([$upload_dir['baseurl'] . '/' => $upload_dir['basedir'], site_url('/') => ABSPATH] as $url => $path) {
            if (strpos($file_url, $url) === 0) {
                $relative = substr($file_url, strlen($url));
                $base_path = untrailingslashit($path);
                break;
            }
        }

        if ($relative === null) {
            return null;
        }

        $relative = rawurldecode(substr($relative, 0, strcspn($relative, '?#')));
        if (
            $relative === ''
            || strpos($relative, "\0") !== false
            || in_array('..', preg_split('#[/\\\\]+#', $relative), true)
        ) {
            return '';
        }

        $real_path = realpath($base_path . '/' . ltrim($relative, '/\\'));
        if ($real_path === false || !is_file($real_path) || !is_readable($real_path) || !$this->isServableFile($real_path)) {
            return '';
        }

        $uploads_root = realpath($upload_dir['basedir']);
        if ($uploads_root !== false && strpos($real_path, trailingslashit($uploads_root)) === 0) {
            return $real_path;
        }

        // Rule file IDs are UI row keys, not attachment IDs; resolve from the URL.
        $attachment_id = (int) attachment_url_to_postid(substr($file_url, 0, strcspn($file_url, '?#')));
        $attached_file = $attachment_id > 0 && get_post_type($attachment_id) === 'attachment'
            ? get_attached_file($attachment_id)
            : false;
        if ($attached_file && realpath($attached_file) === $real_path) {
            return $real_path;
        }

        return null;
    }

    /** Never stream executable, server-config, or credential files. */
    private function isServableFile(string $file_path): bool
    {
        $basename = strtolower(wp_basename($file_path));
        if ($basename === '' || $basename[0] === '.') {
            return false;
        }

        $blocked = [
            'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'pht', 'phps', 'phar', 'inc',
            'htaccess', 'htpasswd', 'ini', 'conf', 'config', 'env',
        ];
        $extension = strtolower((string) pathinfo($basename, PATHINFO_EXTENSION));

        return !in_array($extension, $blocked, true)
            && strpos($basename, 'wp-config') !== 0;
    }

    /**
     * Download a local file
     *
     * @param string $file_path Local file path.
     * @param string $file_name Display name for the file.
     * @return void
     */
    private function downloadLocalFile(string $file_path, string $file_name): void
    {
        // Get file info
        $mime_type = wp_check_filetype($file_path);
        $content_type = $mime_type['type'] ?: 'application/octet-stream';
        $file_size = filesize($file_path);

        // ASCII fallback for `filename`; RFC 5987 `filename*` carries the UTF-8
        // name. The UTF-8 name only drops header- and path-unsafe characters,
        // so accented Latin labels keep their accents (sanitize_file_name()
        // would transliterate them).
        $file_name = (string) preg_replace('/[\x00-\x1F\x7F"\\\\\/:*?<>|;]+/u', '', $file_name);
        $file_name = trim((string) preg_replace('/\s+/u', '-', $file_name), '.-_ ');
        $fallback_name = sanitize_file_name(remove_accents($file_name));
        $fallback_name = (string) preg_replace('/[^\x20-\x7E]+/', '', $fallback_name);
        if (trim((string) pathinfo($fallback_name, PATHINFO_FILENAME), '.-_ ') === '') {
            $fallback_extension = (string) pathinfo($fallback_name, PATHINFO_EXTENSION);
            $fallback_name = 'download' . ($fallback_extension !== '' ? '.' . $fallback_extension : '');
        }
        $disposition = 'attachment; filename="' . $fallback_name . '"';
        if ($file_name !== '' && $fallback_name !== $file_name) {
            $disposition .= "; filename*=UTF-8''" . rawurlencode($file_name);
        }

        // Send headers
        nocache_headers();
        header('Content-Type: ' . $content_type);
        header('Content-Disposition: ' . $disposition);
        header('Content-Length: ' . $file_size);
        header('Content-Transfer-Encoding: binary');
        header('X-Content-Type-Options: nosniff');

        // Clean output buffer
        if (ob_get_level()) {
            ob_end_clean();
        }

        // Serve file
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile
        readfile($file_path);
        exit;
    }

    /**
     * Get downloads available for a specific user
     *
     * @param int $user_id User ID.
     * @return array Array of available downloads.
     */
    public function getAvailableDownloads(int $user_id): array
    {
        if (!arraysubs_is_members_access_enabled()) {
            return [];
        }

        if ($user_id <= 0) {
            return [];
        }

        $available = [];
        $rules = arraysubs_get_setting('members_access.download_rules', []);

        if (empty($rules)) {
            return $available;
        }

        $evaluator = new ConditionEvaluator('download');
        $schedule_evaluator = new ScheduleEvaluator();

        foreach ($rules as $rule) {
            if (empty($rule['enabled'])) {
                continue;
            }

            if (isset($rule['allow_download']) && !$this->toBool($rule['allow_download'])) {
                continue;
            }

            $conditions = $rule['conditions'] ?? ['logic' => 'and', 'rules' => []];

            if (!$evaluator->evaluate($user_id, $conditions)) {
                continue;
            }

            if (!$schedule_evaluator->isScheduleSatisfied($user_id, $rule)) {
                continue;
            }

            $files = $rule['files'] ?? [];
            foreach ($files as $file) {
                if (empty($file['url'])) {
                    continue;
                }

                $access = $this->getFileAccess($user_id, $rule, $file);
                if (is_wp_error($access)) {
                    continue;
                }

                $download_id = $this->getFileDownloadId($rule, $file);

                $available[] = [
                    'download_id'  => $download_id,
                    'rule_name'    => $rule['name'] ?? __('Subscription Download', 'arraysubs'),
                    'file_name'    => $file['name'] ?: basename($file['url']),
                    'file_url'     => $file['url'],
                    'download_url' => $this->getFileDownloadUrl($rule, $file),
                    'downloads_remaining' => $access['remaining'],
                    'access_expires' => $access['expires'] === null
                        ? null
                        : gmdate('Y-m-d H:i:s', $access['expires']),
                ];
            }
        }

        return $available;
    }

    /** Preview per-file policy without creating grants, starting expiry, or consuming usage. */
    public function previewDownloads(int $user_id, ?int $subscription_id = null): array
    {
        $items = [];
        $enabled = arraysubs_is_members_access_enabled();
        $evaluator = new ConditionEvaluator('download', $subscription_id);
        $schedule = new ScheduleEvaluator('download', $subscription_id);
        foreach ((array) arraysubs_get_setting('members_access.download_rules', []) as $rule) {
            $conditions_met = $user_id > 0 && $evaluator->evaluate($user_id, (array) ($rule['conditions'] ?? []));
            $schedule_met = $schedule->isScheduleSatisfied($user_id, $rule);
            foreach ((array) ($rule['files'] ?? []) as $file) {
                if (empty($file['url'])) {
                    continue;
                }
                $download_id = $this->getFileDownloadId($rule, $file);
                $key = '_arraysubs_download_access_' . substr($download_id, strlen('arraysubs_'));
                $stored = get_user_meta($user_id, $key, true);
                $granted = is_array($stored) && isset($stored['granted_at'], $stored['used']);
                $access = $granted ? $stored : ['granted_at' => time(), 'used' => 0];
                $result = $this->evaluateFileAccess($rule, $access);
                $reason = !$enabled ? 'module_disabled' : (empty($rule['enabled']) ? 'rule_disabled' : (!$conditions_met ? 'conditions_failed' : (!$schedule_met ? 'schedule_pending' : 'eligible')));
                if (isset($rule['allow_download']) && !$this->toBool($rule['allow_download'])) {
                    $reason = 'rule_disabled';
                }
                if ($reason === 'eligible' && is_wp_error($result)) {
                    $reason = $result->get_error_code();
                }
                $limit = ($rule['download_limit'] ?? '') === '' ? null : max(0, (int) $rule['download_limit']);
                $items[] = [
                    'download_id' => $download_id,
                    'file_id' => (string) ($file['id'] ?? ''),
                    'file_name' => (string) ($file['name'] ?: basename(wp_parse_url($file['url'], PHP_URL_PATH) ?: 'download')),
                    'rule_id' => (string) ($rule['id'] ?? ''),
                    'eligible' => $reason === 'eligible',
                    'reason' => $reason,
                    'limit' => $limit,
                    'used' => absint($access['used']),
                    'remaining' => $limit === null ? null : max(0, $limit - absint($access['used'])),
                    'granted_at' => $granted ? (int) $access['granted_at'] : null,
                    'expires_at' => $granted && !is_wp_error($result) ? $result['expires'] : ($granted && (int) ($rule['download_expiry'] ?? 0) > 0 ? (int) $access['granted_at'] + (int) $rule['download_expiry'] * DAY_IN_SECONDS : null),
                    'expiry_days' => max(0, (int) ($rule['download_expiry'] ?? 0)),
                    'download_url' => $reason === 'eligible' ? $this->getFileDownloadUrl($rule, $file) : null,
                ];
            }
        }
        return $items;
    }

    /**
     * Render UTC expiry values in the site's timezone using the shared date helper.
     */
    public function renderDownloadExpiry(array $download): void
    {
        if (empty($download['access_expires'])) {
            esc_html_e('Never', 'woocommerce');
            return;
        }

        echo esc_html(arraysubs_format_date_local($download['access_expires'], get_option('date_format')));
    }

    /**
     * Stable identity independent of file/rule ordering or display names.
     */
    private function getFileDownloadId(array $rule, array $file): string
    {
        return 'arraysubs_' . hash('sha256', (string) $rule['id'] . "\0" . (string) $file['id']);
    }

    /**
     * Read or consume a customer's file access. Expiry starts at first availability.
     *
     * Each file has its own record, so other rules/files/customers cannot consume its quota.
     *
     * @return array|\WP_Error
     */
    private function getFileAccess(int $user_id, array $rule, array $file, bool $consume = false)
    {
        $download_id = $this->getFileDownloadId($rule, $file);
        $meta_key = '_arraysubs_download_access_' . substr($download_id, strlen('arraysubs_'));
        $access = get_user_meta($user_id, $meta_key, true);
        if (!$consume && is_array($access) && isset($access['granted_at'], $access['used'])) {
            return $this->evaluateFileAccess($rule, $access);
        }

        $lock_args = [$user_id, $download_id];
        if (!ActionScheduler::acquireLock(ActionScheduler::HOOK_MEMBER_DOWNLOAD_ACCESS, $lock_args)) {
            return new \WP_Error('download_busy', __('This download is being processed. Please try again.', 'arraysubs'), ['status' => 503]);
        }

        try {
            // Another request may have written a grant/count since our first read.
            wp_cache_delete($user_id, 'user_meta');
            $access = get_user_meta($user_id, $meta_key, true);
            if (!is_array($access) || !isset($access['granted_at'], $access['used'])) {
                $access = ['granted_at' => time(), 'used' => 0];
                if (!update_user_meta($user_id, $meta_key, $access)) {
                    return new \WP_Error('download_storage', __('Download access could not be saved. Please try again.', 'arraysubs'), ['status' => 500]);
                }
            }

            $result = $this->evaluateFileAccess($rule, $access);
            if (is_wp_error($result) || !$consume) {
                return $result;
            }

            $access['used'] = absint($access['used']) + 1;
            if (!update_user_meta($user_id, $meta_key, $access)) {
                return new \WP_Error('download_storage', __('Download usage could not be saved. Please try again.', 'arraysubs'), ['status' => 500]);
            }

            return $result;
        } finally {
            ActionScheduler::releaseLock(ActionScheduler::HOOK_MEMBER_DOWNLOAD_ACCESS, $lock_args);
        }
    }

    /**
     * Check precise expiry and lifetime count using raw UTC timestamps.
     *
     * @return array|\WP_Error
     */
    private function evaluateFileAccess(array $rule, array $access)
    {
        $expiry = $rule['download_expiry'] ?? '';
        $expires = (int) $expiry <= 0 ? null : absint($access['granted_at']) + (int) $expiry * DAY_IN_SECONDS;
        if ($expires !== null && time() >= $expires) {
            return new \WP_Error('download_expired', __('Access to this download has expired.', 'arraysubs'), ['status' => 403]);
        }

        $limit = $rule['download_limit'] ?? '';
        $remaining = $limit === '' ? '' : max(0, (int) $limit - absint($access['used']));
        if ($remaining !== '' && $remaining === 0) {
            return new \WP_Error('download_limit', __('You have reached the download limit for this file.', 'arraysubs'), ['status' => 403]);
        }

        return ['remaining' => $remaining, 'expires' => $expires];
    }

    /**
     * Normalize mixed values to boolean
     *
     * @param mixed $value Value to normalize.
     * @return bool
     */
    private function toBool($value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_string($value)) {
            $normalized = strtolower(trim($value));
            if (in_array($normalized, ['1', 'true', 'yes', 'on'], true)) {
                return true;
            }

            if (in_array($normalized, ['0', 'false', 'no', 'off', ''], true)) {
                return false;
            }
        }

        return !empty($value);
    }

}
