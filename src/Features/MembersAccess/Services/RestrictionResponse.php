<?php

namespace ArraySubs\Features\MembersAccess\Services;

defined('ABSPATH') || exit;

use ArraySubs\Supports\Config;
use ArraySubs\Supports\StorefrontTemplate;

/** Shared response details for denied access. */
class RestrictionResponse
{
    /** Preserve the requested path and query without trusting the request host. */
    public static function currentUrl(): string
    {
        $site = wp_parse_url(home_url('/'));
        $origin = $site['scheme'] . '://' . $site['host'];
        if (isset($site['port'])) {
            $origin .= ':' . $site['port'];
        }

        $request = isset($_SERVER['REQUEST_URI']) ? wp_unslash($_SERVER['REQUEST_URI']) : '/';
        return esc_url_raw($origin . '/' . ltrim($request, '/'));
    }

    /** Redirect only when the destination is safe and resolves to another page. */
    public static function redirect(string $target): bool
    {
        if (trim($target) === '') {
            return false;
        }

        $target = wp_validate_redirect(esc_url_raw(\WP_Http::make_absolute_url($target, self::currentUrl())), '');
        if ($target === '') {
            return false;
        }

        $current = wp_parse_url(self::currentUrl());
        $destination = wp_parse_url($target);
        $current_port = $current['port'] ?? ($current['scheme'] === 'https' ? 443 : 80);
        $destination_port = $destination['port'] ?? ($destination['scheme'] === 'https' ? 443 : 80);
        if (strtolower($current['host']) === strtolower($destination['host'])
            && $current['scheme'] === $destination['scheme'] && $current_port === $destination_port) {
            $current_id = is_singular() ? (int) get_queried_object_id() : 0;
            $target_id = $current_id > 0 ? url_to_postid($target) : 0;
            $path = static fn(array $url): string => strtolower(untrailingslashit(rawurldecode($url['path'] ?? '/')));
            $same_page = $path($current) === $path($destination) && (!$target_id || $target_id === $current_id);
            if (!$same_page && $target_id > 0 && $target_id === $current_id) {
                // Account endpoints share a page ID but are different destinations.
                // Only the actual permalink and its plain-query aliases identify the same page.
                $canonical_path = $path(wp_parse_url(get_permalink($current_id)));
                $home_path = $path(wp_parse_url(home_url('/')));
                $is_permalink = static function (array $url) use ($path, $canonical_path, $home_path, $current_id): bool {
                    if ($path($url) === $canonical_path) {
                        return true;
                    }
                    if (!in_array($path($url), [$home_path, $home_path . '/index.php'], true)) {
                        return false;
                    }
                    wp_parse_str($url['query'] ?? '', $query);
                    foreach (['p', 'page_id', 'attachment_id'] as $key) {
                        if (isset($query[$key]) && absint($query[$key]) === $current_id) {
                            return true;
                        }
                    }
                    return false;
                };
                $same_page = $is_permalink($current) && $is_permalink($destination);
            }
            if ($same_page) {
                return false;
            }
        }

        return wp_safe_redirect($target);
    }

    /**
     * Redirect the current guest request to login with a return URL.
     *
     * @return void
     */
    private function redirectToLogin(): void
    {
        $current_url = self::currentUrl();

        wp_safe_redirect(wp_login_url($current_url));
        exit;
    }

    /**
     * Apply restriction action
     *
     * @param array $rule Rule configuration; `message` is the resolved message, translated for the visitor.
     * @return void
     */
    public function deny(array $rule): void
    {
        // Every outcome below, including the in-page message, is visitor-specific.
        RestrictionCache::markUncacheable('denial');

        $action = $rule['action'] ?? 'redirect';
        $redirect_url = $rule['redirect_url'] ?? '';
        $message = $rule['message'] ?? '';

        if ($action === 'redirect') {
            $target = $redirect_url ?: arraysubs_get_setting('members_access.default_redirect_url', '/pricing');
            if (self::redirect((string) $target)) {
                exit;
            }
            $action = 'message';
        }

        // A signed-in visitor cannot sign in again; tell them why they were denied.
        if ($action === 'login' && is_user_logged_in()) {
            $action = 'message';
        }

        switch ($action) {
            case 'login':
                // Redirect to login with return URL
                $this->redirectToLogin();
                exit;

            case '403':
                status_header(403);
                $this->render403Page($message);
                exit;

            case 'message':
                // Display message on current page
                add_filter('the_content', function () use ($message) {
                    return $this->getRestrictedMessage($message);
                }, 999);
                break;

            default:
                status_header(403);
                $this->render403Page($message);
                exit;
        }
    }

    /**
     * Render 403 forbidden page
     *
     * @param string $message Custom message.
     * @return void
     */
    private function render403Page(string $message = ''): void
    {
        $message = $this->displayMessage($message);

        $this->enqueueAccessDeniedStyles();

        // A specific ArraySubs override wins over the theme's general 403 page.
        $default_template = plugin_dir_path(__DIR__) . 'views/access-denied.php';
        $plugin_template = StorefrontTemplate::locate('members-access/access-denied.php', $default_template);
        $template = $plugin_template !== $default_template ? $plugin_template : locate_template('403.php');

        if ($template) {
            // Set up global for template
            global $arraysubs_restricted_message;
            $arraysubs_restricted_message = $message;
            include $template;
            return;
        }

        // Check for plugin view template
        if (file_exists($plugin_template)) {
            $arraysubs_restricted_message = $message;
            include $plugin_template;
            return;
        }

        // Fallback to basic HTML
?>
        <!DOCTYPE html>
        <html>

        <head>
            <title><?php esc_html_e('Access Denied', 'arraysubs'); ?></title>
            <?php wp_print_styles('arraysubs-members-access-denied'); ?>
        </head>

        <body class="arraysubs-access-denied-page">
            <div class="arraysubs-access-denied">
                <h1 class="arraysubs-access-denied__title"><?php esc_html_e('Access Denied', 'arraysubs'); ?></h1>
                <div class="arraysubs-access-denied__message"><?php echo wp_kses_post(wpautop($message)); ?></div>
                <p class="arraysubs-access-denied__links">
                    <a class="arraysubs-access-denied__link" href="<?php echo esc_url(home_url()); ?>"><?php esc_html_e('Return to Home', 'arraysubs'); ?></a>
                </p>
            </div>
        </body>

        </html>
<?php
    }

    /**
     * Enqueue styles for access denied pages.
     *
     * @return void
     */
    private function enqueueAccessDeniedStyles(): void
    {
        if (wp_style_is('arraysubs-members-access-denied', 'enqueued')) {
            return;
        }

        $asset_file = Config::get('plugin.public_path') . 'build/members-access-denied.asset.php';
        $asset = file_exists($asset_file)
            ? require $asset_file
            : ['dependencies' => [], 'version' => ARRAYSUBS_VERSION];

        wp_enqueue_style(
            'arraysubs-members-access-denied',
            Config::get('plugin.public_url') . 'build/members-access-denied.css',
            $asset['dependencies'] ?? [],
            $asset['version'] ?? ARRAYSUBS_VERSION
        );
    }

    /**
     * Get restricted message HTML
     *
     * @param string $message Custom message.
     * @return string
     */
    private function getRestrictedMessage(string $message = ''): string
    {
        $message = $this->displayMessage($message);

        return sprintf(
            '<div class="arraysubs-restricted-content arraysubs-restricted-url">
                %s
            </div>',
            wp_kses_post(wpautop($message))
        );
    }

    /**
     * Callers pass the resolved message, already translated for the visitor;
     * only a missing one is resolved and translated here.
     */
    private function displayMessage(string $message): string
    {
        return $message === ''
            ? arraysubs_restricted_message_for_display()
            : arraysubs_resolve_restricted_message($message);
    }
}
