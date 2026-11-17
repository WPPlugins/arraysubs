<?php

namespace ArraySubs\Supports;

defined('ABSPATH') || exit;

/**
 * Open setup after a real core activation when no settings have been saved.
 *
 * Registered before Composer: WordPress includes newly activated plugins after
 * plugins_loaded, so a feature provider cannot observe that activation.
 */
class ActivationOnboarding
{
    private string $pluginFile;

    public function __construct(string $plugin_file)
    {
        $this->pluginFile = $plugin_file;

        add_action('activated_plugin', [$this, 'queueRedirect'], 10, 2);
        add_action('admin_init', [$this, 'maybeRedirect']);
    }

    /**
     * Let WordPress finish activation (including a bulk activation) first.
     */
    public function queueRedirect(string $plugin, bool $network_wide): void
    {
        if (plugin_basename($this->pluginFile) !== $plugin) {
            return;
        }

        $key = $this->redirectKey();
        delete_transient($key);

        if (
            $network_wide
            || (defined('WP_CLI') && WP_CLI)
            || !get_current_user_id()
            || !current_user_can('manage_woocommerce')
            || $this->hasSavedSettings()
        ) {
            return;
        }

        set_transient($key, 1, 5 * MINUTE_IN_SECONDS);
    }

    /**
     * Only the activating administrator's next normal admin page redirects.
     */
    public function maybeRedirect(): void
    {
        if (
            !is_admin()
            || is_network_admin()
            || wp_doing_ajax()
            || wp_doing_cron()
            || (defined('REST_REQUEST') && REST_REQUEST)
            || (defined('WP_CLI') && WP_CLI)
            || 'GET' !== ($_SERVER['REQUEST_METHOD'] ?? '')
            || !get_current_user_id()
        ) {
            return;
        }

        $key = $this->redirectKey();
        if (!get_transient($key)) {
            return;
        }

        delete_transient($key);

        if (
            !did_action('arraysubs_after_boot')
            || !current_user_can('manage_woocommerce')
            || $this->hasSavedSettings()
        ) {
            return;
        }

        $url = add_query_arg('page', 'arraysubs-mainadmin', admin_url('admin.php'));
        wp_safe_redirect($url . '#/easy-setup?wizard=1');
        exit;
    }

    private function hasSavedSettings(): bool
    {
        // Read actual storage, not runtime defaults or activation/save dates.
        $settings = get_option('arraysubs_settings', []);

        return is_array($settings) && !empty($settings);
    }

    private function redirectKey(): string
    {
        return 'arraysubs_activation_setup_' . get_current_user_id();
    }
}
