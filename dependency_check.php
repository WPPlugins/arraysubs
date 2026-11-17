<?php

defined('ABSPATH') || exit;

// if function not exists
if (!function_exists('arraysubs_check_dependency')) {
    function arraysubs_check_dependency()
    {
        $fails = [];
        $dependencies = [
            // check for php version
            'PHP' => [
                'version' => '8.1',
                'condition' => (version_compare(PHP_VERSION, '8.1', '>='))
            ],
            'WordPress' => [
                'version' => '6.6',
                'condition' => (version_compare(get_bloginfo('version'), '6.6', '>='))
            ],
            // check for WooCommerce
            'WooCommerce' => [
                'version' => '9.0',
                'slug' => 'woocommerce',
                'condition' => (
                    class_exists('WooCommerce') &&
                    defined('WC_VERSION') &&
                    version_compare(WC_VERSION, '9.0', '>=')
                )
            ],
        ];

        foreach ($dependencies as $dependency => $config) {
            if (!$config['condition']) {
                $fails[] = [
                    'dependency' => $dependency,
                    'required_version' => $config['version'],
                    'slug' => $config['slug'] ?? '',
                ];
            }
        }
        return $fails;
    }
}

if (!function_exists('arraysubs_dependency_name')) {
    function arraysubs_dependency_name(array $fail): string
    {
        $name = esc_html($fail['dependency']);
        $slug = sanitize_key($fail['slug'] ?? '');
        if ('' === $slug) {
            return $name;
        }

        return '<a href="' . esc_url('https://wordpress.org/plugins/' . $slug . '/') . '" target="_blank" rel="noopener noreferrer">' . $name . '</a>';
    }
}

if (!function_exists('arraysubs_dependency_action')) {
    function arraysubs_dependency_action(array $fail): array
    {
        $action = ['type' => 'upgrade', 'html' => esc_html__('Upgrade', 'arraysubs')];
        $slug = sanitize_key($fail['slug'] ?? '');
        if ('' === $slug) {
            return $action;
        }

        require_once ABSPATH . 'wp-admin/includes/plugin.php';
        $plugins = get_plugins();
        $file = '';
        foreach ([$slug . '/' . $slug . '.php', $slug . '.php'] as $candidate) {
            if (isset($plugins[$candidate])) {
                $file = $candidate;
                break;
            }
        }
        if ('' === $file) {
            foreach ($plugins as $candidate => $data) {
                if (dirname($candidate) === $slug || ($data['TextDomain'] ?? '') === $slug) {
                    $file = $candidate;
                    break;
                }
            }
        }

        if ('' === $file) {
            $action = ['type' => 'install', 'html' => esc_html__('Install', 'arraysubs')];
            if (!current_user_can('install_plugins') || !current_user_can('activate_plugins')) {
                return $action;
            }
            $url = add_query_arg([
                'action' => 'install-plugin',
                'plugin' => $slug,
                'arraysubs_activate_dependency' => '1',
                '_wpnonce' => wp_create_nonce('install-plugin_' . $slug),
            ], self_admin_url('update.php'));
        } elseif (version_compare($plugins[$file]['Version'], $fail['required_version'], '<')) {
            if (!current_user_can('update_plugins')) {
                return $action;
            }
            $url = add_query_arg([
                'action' => 'upgrade-plugin',
                'plugin' => $file,
                '_wpnonce' => wp_create_nonce('upgrade-plugin_' . $file),
            ], self_admin_url('update.php'));
        } elseif (is_plugin_inactive($file)) {
            $action = ['type' => 'activate', 'html' => esc_html__('Activate', 'arraysubs')];
            if (!current_user_can('activate_plugin', $file)) {
                return $action;
            }
            $url = add_query_arg([
                'action' => 'activate',
                'plugin' => $file,
                'networkwide' => is_network_admin() ? 1 : false,
                '_wpnonce' => wp_create_nonce('activate-plugin_' . $file),
            ], self_admin_url('plugins.php'));
        } else {
            return $action;
        }

        $action['html'] = '<a href="' . esc_url($url) . '">' . $action['html'] . '</a>';
        return $action;
    }
}

// Continue a notice's Install action through WordPress's normal
// activation screen after its installer has successfully installed the plugin.
add_filter('install_plugin_complete_actions', static function ($actions, $api, $plugin_file) {
    if (
        '1' !== ($_GET['arraysubs_activate_dependency'] ?? '') ||
        'install-plugin' !== ($_GET['action'] ?? '') ||
        !is_string($_GET['plugin'] ?? null) ||
        !is_string($_GET['_wpnonce'] ?? null)
    ) {
        return $actions;
    }

    $slug = sanitize_key(wp_unslash($_GET['plugin']));
    if (
        ($api->slug ?? '') !== $slug ||
        !$plugin_file ||
        !wp_verify_nonce(sanitize_text_field(wp_unslash($_GET['_wpnonce'])), 'install-plugin_' . $slug) ||
        !current_user_can('install_plugins') ||
        !current_user_can('activate_plugin', $plugin_file) ||
        is_plugin_active($plugin_file)
    ) {
        return $actions;
    }

    $url = add_query_arg([
        'action' => 'activate',
        'plugin' => $plugin_file,
        'networkwide' => is_network_admin() ? 1 : false,
        '_wpnonce' => wp_create_nonce('activate-plugin_' . $plugin_file),
    ], self_admin_url('plugins.php'));
    wp_enqueue_script('updates');
    wp_add_inline_script('updates', 'window.location.assign(' . wp_json_encode($url, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ');');

    return $actions;
}, 10, 3);
