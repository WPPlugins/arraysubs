<?php

/**
 * Subscription Box Upload Handler
 *
 * AJAX endpoint for upload elements in the box builder. Files are validated
 * against the element's preset type groups and size cap, stored under a
 * protected directory with random names, and referenced through signed
 * tokens so the client can never point the cart at arbitrary paths.
 *
 * @package ArraySubs\Features\SubscriptionBox\Services
 */

namespace ArraySubs\Features\SubscriptionBox\Services;

defined('ABSPATH') || exit;

/**
 * Handles box builder file uploads
 */
class UploadHandler
{
    public static $loadable = true;

    /** Nonce action shared by the box frontend AJAX endpoints. */
    public const NONCE_ACTION = 'arraysubs_box_frontend';

    /** Subdirectory inside wp uploads. */
    private const UPLOAD_SUBDIR = 'arraysubs-box-uploads';

    /** Query var that requests a stored box upload through the gated endpoint. */
    public const DOWNLOAD_QUERY = 'arraysubs_box_file';

    public function __construct()
    {
        add_action('wp_ajax_arraysubs_box_upload', [$this, 'handleUpload']);
        add_action('wp_ajax_nopriv_arraysubs_box_upload', [$this, 'handleUpload']);

        // Customer uploads are private documents (IDs, artwork, customer
        // lists), so they are served through an authorised PHP endpoint rather
        // than linked straight out of wp-content/uploads.
        add_action('template_redirect', [$this, 'handleDownloadRequest']);
    }

    /**
     * AJAX: validate + store one uploaded file for an upload element.
     */
    public function handleUpload(): void
    {
        check_ajax_referer(self::NONCE_ACTION, 'nonce');

        // Rate-limit to blunt disk-exhaustion attempts against this
        // unauthenticated endpoint (per-client transient counter).
        if (!self::withinRateLimit()) {
            wp_send_json_error([
                'message' => __('Too many uploads. Please wait a moment and try again.', 'arraysubs'),
            ], 429);
        }

        $product_id = isset($_POST['product_id']) ? absint($_POST['product_id']) : 0;
        $element_id = isset($_POST['element_id']) ? sanitize_key(wp_unslash($_POST['element_id'])) : '';

        $product = $product_id > 0 ? wc_get_product($product_id) : null;
        if (!$product || !BoxConfig::isBoxProduct($product)) {
            wp_send_json_error(['message' => __('Invalid subscription box.', 'arraysubs')], 400);
        }

        $config = BoxConfig::getConfig($product_id);
        $element = $config ? self::findUploadElement($config, $element_id) : null;
        if ($element === null) {
            wp_send_json_error(['message' => __('Invalid upload field.', 'arraysubs')], 400);
        }

        if (empty($_FILES['file']) || !is_array($_FILES['file'])) {
            wp_send_json_error(['message' => __('No file was uploaded.', 'arraysubs')], 400);
        }

        // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- validated field-by-field below.
        $file = $_FILES['file'];

        if (!empty($file['error']) || empty($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
            wp_send_json_error(['message' => __('The upload failed. Please try again.', 'arraysubs')], 400);
        }

        $max_bytes = min(
            (int) $element['settings']['max_size_mb'] * MB_IN_BYTES,
            wp_max_upload_size()
        );
        if ((int) $file['size'] <= 0 || (int) $file['size'] > $max_bytes) {
            wp_send_json_error([
                'message' => sprintf(
                    /* translators: %s: formatted max size. */
                    __('The file is too large. Maximum size is %s.', 'arraysubs'),
                    size_format($max_bytes)
                ),
            ], 400);
        }

        $mimes = self::getAllowedMimes($element['settings']['allowed_types']);
        $original_name = sanitize_file_name((string) $file['name']);
        $check = wp_check_filetype_and_ext($file['tmp_name'], $original_name, $mimes);

        if (empty($check['ext']) || empty($check['type'])) {
            wp_send_json_error(['message' => __('This file type is not allowed.', 'arraysubs')], 400);
        }

        $dir = self::getUploadDir();
        if ($dir === null) {
            wp_send_json_error(['message' => __('Uploads are not available right now.', 'arraysubs')], 500);
        }

        // Lowercase the extension so it matches the strict resolveToken regex
        // (an uppercase .PNG would otherwise store fine but fail resolution).
        $stored_name = wp_generate_password(20, false, false) . '.' . strtolower($check['ext']);
        $destination = trailingslashit($dir['path']) . $stored_name;

        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- failure handled explicitly.
        if (!@move_uploaded_file($file['tmp_name'], $destination)) {
            wp_send_json_error(['message' => __('Could not store the uploaded file.', 'arraysubs')], 500);
        }

        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
        @chmod($destination, 0644);

        self::maybeCleanupOrphans($dir['path']);

        $relative = self::UPLOAD_SUBDIR . '/' . $stored_name;

        wp_send_json_success([
            'token' => [
                'path' => $relative,
                'name' => $original_name,
                'sig'  => self::sign($relative . '|' . $original_name),
            ],
            'name'  => $original_name,
        ]);
    }

    /**
     * Resolve a client-provided token back to a verified stored file.
     *
     * @param array $token ['path','name','sig'].
     * @return array|null ['name','path','url'] or null when invalid.
     */
    public static function resolveToken(array $token): ?array
    {
        $relative = isset($token['path']) ? (string) $token['path'] : '';
        $name = isset($token['name']) ? sanitize_file_name((string) $token['name']) : '';
        $sig = isset($token['sig']) ? (string) $token['sig'] : '';

        if ($relative === '' || $sig === '') {
            return null;
        }

        // Tokens only ever reference our own subdir with a flat random name.
        if (!preg_match('#^' . preg_quote(self::UPLOAD_SUBDIR, '#') . '/[A-Za-z0-9]+\.[a-z0-9]+$#', $relative)) {
            return null;
        }

        if (!hash_equals(self::sign($relative . '|' . $name), $sig)) {
            return null;
        }

        $uploads = wp_get_upload_dir();
        $path = trailingslashit($uploads['basedir']) . $relative;
        if (!file_exists($path)) {
            return null;
        }

        return [
            'name' => $name !== '' ? $name : basename($relative),
            'path' => $relative,
            'url'  => self::getDownloadUrl($relative),
        ];
    }

    /**
     * Build the authorised download URL for a stored box upload.
     *
     * The raw uploads URL is never published: the signature only proves the
     * link came from us, the endpoint still checks who is asking.
     *
     * @param string $relative Stored path relative to the uploads basedir.
     * @return string Empty string when the path is not one of ours.
     */
    public static function getDownloadUrl(string $relative): string
    {
        if (!self::isStoredPath($relative)) {
            return '';
        }

        return add_query_arg(
            [
                self::DOWNLOAD_QUERY => rawurlencode($relative),
                'sig'                => self::signDownload($relative),
            ],
            home_url('/')
        );
    }

    /**
     * Serve a stored box upload to someone entitled to see it.
     *
     * @return void
     */
    public function handleDownloadRequest(): void
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- signed link, authorisation is enforced below.
        if (empty($_GET[self::DOWNLOAD_QUERY])) {
            return;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- signed link, authorisation is enforced below.
        $relative = sanitize_text_field(rawurldecode(wp_unslash($_GET[self::DOWNLOAD_QUERY])));
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- signed link, authorisation is enforced below.
        $sig = isset($_GET['sig']) ? sanitize_text_field(wp_unslash($_GET['sig'])) : '';

        if (!self::isStoredPath($relative) || !hash_equals(self::signDownload($relative), $sig)) {
            wp_die(
                esc_html__('This file link is not valid.', 'arraysubs'),
                esc_html__('File unavailable', 'arraysubs'),
                ['response' => 403]
            );
        }

        if (!self::currentUserCanReadUpload($relative)) {
            wp_die(
                esc_html__('You do not have permission to view this file.', 'arraysubs'),
                esc_html__('File unavailable', 'arraysubs'),
                ['response' => 403]
            );
        }

        $uploads = wp_get_upload_dir();
        $path = trailingslashit($uploads['basedir']) . $relative;

        if (!file_exists($path) || !is_readable($path)) {
            wp_die(
                esc_html__('This file is no longer available.', 'arraysubs'),
                esc_html__('File unavailable', 'arraysubs'),
                ['response' => 404]
            );
        }

        $this->streamFile($path, self::displayNameFor($relative));
    }

    /**
     * Whether the current request may read a stored upload.
     *
     * Shop managers can always fetch it (they have to fulfil the box); a
     * customer only gets their own file, matched through the frozen contents
     * snapshot on their orders and subscriptions.
     *
     * @param string $relative Stored path relative to the uploads basedir.
     * @return bool
     */
    private static function currentUserCanReadUpload(string $relative): bool
    {
        if (current_user_can('manage_woocommerce') || current_user_can('edit_shop_orders')) {
            return true;
        }

        $user_id = get_current_user_id();

        if ($user_id <= 0) {
            return false;
        }

        return in_array($user_id, self::ownerIdsForUpload($relative), true);
    }

    /**
     * Customer IDs entitled to a stored upload.
     *
     * @param string $relative Stored path relative to the uploads basedir.
     * @return int[]
     */
    private static function ownerIdsForUpload(string $relative): array
    {
        global $wpdb;

        $like = '%' . $wpdb->esc_like(basename($relative)) . '%';
        $owners = [];

        // Order lines carry the snapshot on the box item.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off lookup on a signed download.
        $order_ids = $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT oi.order_id
             FROM {$wpdb->prefix}woocommerce_order_itemmeta AS oim
             INNER JOIN {$wpdb->prefix}woocommerce_order_items AS oi ON oi.order_item_id = oim.order_item_id
             WHERE oim.meta_key = %s AND oim.meta_value LIKE %s
             LIMIT 50",
            BoxConfig::META_CONTENTS,
            $like
        ));

        foreach ((array) $order_ids as $order_id) {
            $order = function_exists('wc_get_order') ? wc_get_order((int) $order_id) : null;

            if ($order instanceof \WC_Order && (int) $order->get_customer_id() > 0) {
                $owners[] = (int) $order->get_customer_id();
            }
        }

        // Renewal orders read their inputs from the subscription instead.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off lookup on a signed download.
        $subscription_ids = $wpdb->get_col($wpdb->prepare(
            "SELECT DISTINCT post_id FROM {$wpdb->postmeta}
             WHERE meta_key = %s AND meta_value LIKE %s
             LIMIT 50",
            BoxConfig::META_CONTENTS,
            $like
        ));

        foreach ((array) $subscription_ids as $subscription_id) {
            $customer_id = (int) get_post_meta((int) $subscription_id, '_customer_id', true);

            if ($customer_id > 0) {
                $owners[] = $customer_id;
            }
        }

        return array_values(array_unique(array_filter($owners)));
    }

    /**
     * Original file name recorded for a stored upload, falling back to the
     * stored basename.
     *
     * @param string $relative Stored path relative to the uploads basedir.
     * @return string
     */
    private static function displayNameFor(string $relative): string
    {
        return basename($relative);
    }

    /**
     * Stream a stored upload as an attachment.
     *
     * Always an attachment with `nosniff`: these files are customer-supplied,
     * so they must never be rendered inline in the site's own origin.
     *
     * @param string $path      Absolute file path.
     * @param string $file_name Download file name.
     * @return void
     */
    private function streamFile(string $path, string $file_name): void
    {
        $type = wp_check_filetype($path);
        $content_type = $type['type'] ?: 'application/octet-stream';

        nocache_headers();
        header('Content-Type: ' . $content_type);
        header('Content-Disposition: attachment; filename="' . sanitize_file_name($file_name) . '"');
        header('Content-Length: ' . (string) filesize($path));
        header('X-Content-Type-Options: nosniff');

        if (ob_get_level()) {
            ob_end_clean();
        }

        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile
        readfile($path);
        exit;
    }

    /**
     * Whether a path is one of our flat, random-named stored uploads.
     *
     * @param string $relative Stored path relative to the uploads basedir.
     * @return bool
     */
    private static function isStoredPath(string $relative): bool
    {
        return (bool) preg_match(
            '#^' . preg_quote(self::UPLOAD_SUBDIR, '#') . '/[A-Za-z0-9]+\.[a-z0-9]+$#',
            $relative
        );
    }

    /**
     * HMAC for download links, kept separate from the upload token signature.
     *
     * @param string $relative Stored path relative to the uploads basedir.
     * @return string
     */
    private static function signDownload(string $relative): string
    {
        return hash_hmac('sha256', 'download|' . $relative, wp_salt('auth'));
    }

    /**
     * Bump an in-cart upload file's mtime so orphan cleanup treats it as fresh.
     *
     * @param string $relative Stored path relative to the uploads basedir.
     */
    public static function touchStoredFile(string $relative): void
    {
        if (!preg_match('#^' . preg_quote(self::UPLOAD_SUBDIR, '#') . '/[A-Za-z0-9]+\.[a-z0-9]+$#', $relative)) {
            return;
        }
        $uploads = wp_get_upload_dir();
        $path = trailingslashit($uploads['basedir']) . $relative;
        if (file_exists($path)) {
            // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
            @touch($path);
        }
    }

    /**
     * Locate an upload element by id inside a config.
     */
    private static function findUploadElement(array $config, string $element_id): ?array
    {
        foreach ($config['steps'] as $step) {
            foreach ($step['elements'] as $element) {
                if ($element['id'] === $element_id && $element['type'] === 'upload') {
                    return $element;
                }
            }
        }
        return null;
    }

    /**
     * Merge preset groups into a wp_check_filetype mime map.
     *
     * @param string[] $groups Selected preset groups.
     */
    private static function getAllowedMimes(array $groups): array
    {
        $mimes = [];
        foreach ($groups as $group) {
            if (isset(BoxConfig::UPLOAD_TYPE_GROUPS[$group])) {
                $mimes = array_merge($mimes, BoxConfig::UPLOAD_TYPE_GROUPS[$group]);
            }
        }
        return $mimes;
    }

    /**
     * Ensure the protected upload dir exists.
     *
     * @return array|null ['path','url'] or null on failure.
     */
    private static function getUploadDir(): ?array
    {
        $uploads = wp_get_upload_dir();
        if (!empty($uploads['error'])) {
            return null;
        }

        $path = trailingslashit($uploads['basedir']) . self::UPLOAD_SUBDIR;

        if (!is_dir($path) && !wp_mkdir_p($path)) {
            return null;
        }

        // Nothing here is meant to be fetched directly: the store links to the
        // gated endpoint instead. Block listing, and deny direct access on the
        // servers where a plugin can (Apache/LiteSpeed, IIS).
        if (!file_exists($path . '/index.html')) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
            @file_put_contents($path . '/index.html', '');
        }

        if (!file_exists($path . '/.htaccess')) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
            @file_put_contents(
                $path . '/.htaccess',
                "# Box uploads are served through the plugin's authorised endpoint.\n"
                    . "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n"
                    . "<IfModule !mod_authz_core.c>\nOrder deny,allow\nDeny from all\n</IfModule>\n"
            );
        }

        if (!file_exists($path . '/web.config')) {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
            @file_put_contents(
                $path . '/web.config',
                "<configuration><system.webServer><authorization>"
                    . "<deny users=\"*\" /></authorization></system.webServer></configuration>\n"
            );
        }

        return [
            'path' => $path,
            'url'  => trailingslashit($uploads['baseurl']) . self::UPLOAD_SUBDIR,
        ];
    }

    /**
     * HMAC for upload tokens.
     */
    private static function sign(string $payload): string
    {
        return hash_hmac('sha256', $payload, wp_salt('auth'));
    }

    /**
     * Per-client upload rate limit (transient counter, sliding minute window).
     * Filterable cap; defaults to 20 uploads/minute.
     */
    private static function withinRateLimit(): bool
    {
        $limit = (int) apply_filters('arraysubs_box_upload_rate_limit', 20);
        if ($limit <= 0) {
            return true;
        }

        $client = is_user_logged_in()
            ? 'u' . get_current_user_id()
            : 'ip' . md5((string) ($_SERVER['REMOTE_ADDR'] ?? 'unknown'));
        $key = 'arraysubs_box_upl_' . $client;

        $count = (int) get_transient($key);
        if ($count >= $limit) {
            return false;
        }

        set_transient($key, $count + 1, MINUTE_IN_SECONDS);
        return true;
    }

    /**
     * Delete abandoned uploads (never checked out) older than 72h.
     * Runs at most once a day, capped batch, referenced files are kept.
     */
    private static function maybeCleanupOrphans(string $dir): void
    {
        if (get_transient('arraysubs_box_upload_cleanup')) {
            return;
        }
        set_transient('arraysubs_box_upload_cleanup', 1, DAY_IN_SECONDS);

        $files = glob(trailingslashit($dir) . '*.*');
        if (!is_array($files)) {
            return;
        }

        global $wpdb;
        $checked = 0;

        foreach ($files as $file) {
            if ($checked >= 50) {
                break;
            }
            $basename = basename($file);
            if (
                in_array($basename, ['index.html', 'web.config', '.htaccess'], true)
                || filemtime($file) > time() - 3 * DAY_IN_SECONDS
            ) {
                continue;
            }
            $checked++;

            $like = '%' . $wpdb->esc_like($basename) . '%';
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery
            $referenced = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->prefix}woocommerce_order_itemmeta WHERE meta_key = %s AND meta_value LIKE %s LIMIT 1",
                BoxConfig::META_CONTENTS,
                $like
            ));

            if ($referenced === 0) {
                wp_delete_file($file);
            }
        }
    }
}
