<?php

/**
 * Member Styling Hooks
 *
 * Wires the StyleEngine into WordPress:
 * - adds per-member body classes to the frontend <body> tag
 * - adds the same classes to the wp-admin <body> tag (opt-in per rule)
 * - injects the per-member custom CSS as an inline stylesheet
 *
 * Custom CSS is always delivered through wp_add_inline_style() on a src-less
 * style handle, never as a raw <style> block, per the plugin coding standards.
 *
 * @package ArraySubs\Features\MemberStyling\Services
 * @since 1.13.0
 */

namespace ArraySubs\Features\MemberStyling\Services;

defined('ABSPATH') || exit;

/**
 * StyleHooks class
 */
class StyleHooks
{
    /**
     * Enable auto-loading
     *
     * @var bool
     */
    public static $loadable = true;

    /**
     * Frontend inline style handle.
     */
    private const HANDLE_FRONTEND = 'arraysubs-member-styling';

    /**
     * Admin inline style handle.
     */
    private const HANDLE_ADMIN = 'arraysubs-member-styling-admin';

    /**
     * Constructor — registers the body class and inline style hooks.
     */
    public function __construct()
    {
        if (!arraysubs_is_module_enabled('member_access') || !(bool) arraysubs_get_setting('member_styling.enabled', true)) {
            return;
        }

        // ── Cache invalidation on login / logout ──
        add_action('wp_login', [StyleEngine::class, 'clearCache']);
        add_action('wp_logout', [StyleEngine::class, 'clearCache']);

        // ── wp-admin styling (opt-in per rule) ──
        add_filter('admin_body_class', [$this, 'filterAdminBodyClass']);
        add_action('admin_enqueue_scripts', [$this, 'enqueueAdminStyles'], 100);

        // ── Frontend styling — skipped in admin/REST/AJAX/WP-CLI contexts ──
        if ($this->isAdminContext()) {
            return;
        }

        add_filter('body_class', [$this, 'filterBodyClass']);
        add_action('wp_enqueue_scripts', [$this, 'enqueueFrontendStyles'], 100);
    }

    // ──────────────────────────────────────────────
    // Body classes.
    // ──────────────────────────────────────────────

    /**
     * Add member styling classes to the frontend body tag.
     *
     * @param string[] $classes Existing body classes.
     * @return string[]
     */
    public function filterBodyClass($classes): array
    {
        $classes = is_array($classes) ? $classes : [];

        $member_classes = StyleEngine::getBodyClasses(get_current_user_id(), 'frontend');

        if (empty($member_classes)) {
            return $classes;
        }

        return array_values(array_unique(array_merge($classes, $member_classes)));
    }

    /**
     * Add member styling classes to the wp-admin body tag.
     *
     * Unlike `body_class`, the `admin_body_class` filter passes and expects a
     * single space-separated string.
     *
     * @param string $classes Existing admin body classes.
     * @return string
     */
    public function filterAdminBodyClass($classes): string
    {
        $classes = is_string($classes) ? $classes : '';

        $member_classes = StyleEngine::getBodyClasses(get_current_user_id(), 'admin');

        if (empty($member_classes)) {
            return $classes;
        }

        return $classes . ' ' . implode(' ', $member_classes);
    }

    // ──────────────────────────────────────────────
    // Inline styles.
    // ──────────────────────────────────────────────

    /**
     * Enqueue the per-member custom CSS on the frontend.
     *
     * @return void
     */
    public function enqueueFrontendStyles(): void
    {
        $css = StyleEngine::getCustomCss(get_current_user_id(), 'frontend');

        if ('' === $css) {
            return;
        }

        wp_register_style(self::HANDLE_FRONTEND, false, [], ARRAYSUBS_VERSION);
        wp_enqueue_style(self::HANDLE_FRONTEND);
        wp_add_inline_style(self::HANDLE_FRONTEND, $css);
    }

    /**
     * Enqueue the per-member custom CSS inside wp-admin.
     *
     * @return void
     */
    public function enqueueAdminStyles(): void
    {
        $css = StyleEngine::getCustomCss(get_current_user_id(), 'admin');

        if ('' === $css) {
            return;
        }

        wp_register_style(self::HANDLE_ADMIN, false, [], ARRAYSUBS_VERSION);
        wp_enqueue_style(self::HANDLE_ADMIN);
        wp_add_inline_style(self::HANDLE_ADMIN, $css);
    }

    // ──────────────────────────────────────────────
    // Utilities.
    // ──────────────────────────────────────────────

    /**
     * Check whether the current request is a context where the frontend
     * styling hooks make no sense.
     *
     * Frontend body classes and inline styles should only be resolved for
     * real page renders — not wp-admin screens, AJAX handlers, REST requests,
     * or WP-CLI commands.
     *
     * @return bool True if the frontend hooks should be skipped.
     */
    private function isAdminContext(): bool
    {
        if (wp_doing_ajax()) {
            return true;
        }

        if (defined('REST_REQUEST') && REST_REQUEST) {
            return true;
        }

        if (defined('WP_CLI') && WP_CLI) {
            return true;
        }

        return is_admin();
    }
}
