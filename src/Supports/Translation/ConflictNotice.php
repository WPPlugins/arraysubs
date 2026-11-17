<?php

namespace ArraySubs\Supports\Translation;

defined('ABSPATH') || exit;

/** Persistent admin notice while TranslatePress and Polylang are both active. */
final class ConflictNotice
{
    public function __construct()
    {
        add_action('admin_notices', [$this, 'render']);
    }

    public function render(): void
    {
        if (!current_user_can('manage_options') || !$this->onTargetScreen()) {
            return;
        }
        $provider = Providers::active();
        $message = sprintf(
            /* translators: %s: name of the multilingual plugin ArraySubs is using. */
            __('ArraySubs translates saved text with one multilingual plugin at a time. TranslatePress and Polylang are both active, so ArraySubs is using %s. Deactivate one of them.', 'arraysubs'),
            $provider ? $provider->label() : 'TranslatePress'
        );
        echo '<div class="notice notice-warning"><p>' . esc_html($message) . '</p></div>';
    }

    /** Every ArraySubs admin screen (the SPA slug is arraysubs-mainadmin) and the Plugins list. */
    private function onTargetScreen(): bool
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only page scoping.
        $page = isset($_GET['page']) && is_string($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        return str_starts_with($page, 'arraysubs') || ($GLOBALS['pagenow'] ?? '') === 'plugins.php';
    }
}
