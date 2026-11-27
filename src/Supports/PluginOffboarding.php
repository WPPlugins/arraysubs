<?php

namespace ArraySubs\Supports;

defined('ABSPATH') || exit;

require_once __DIR__ . '/OffboardingDelivery.php';

/** ArraySubs deactivation feedback, registered independently of feature boot. */
final class PluginOffboarding
{
    public const SLUG = 'arraysubs';
    private const NONCE_ACTION = 'arraysubs_offboarding_arraysubs';

    public function __construct(private string $pluginFile, private string $version)
    {
        add_action('admin_enqueue_scripts', [$this, 'enqueueAssets']);
        add_action('wp_ajax_arraysubs_offboarding_help', [$this, 'requestHelp']);
        add_action('deactivated_plugin', [$this, 'deactivated']);
        add_action('wp_loaded', [OffboardingDelivery::class, 'recover']);
    }

    private static function reasons(): array
    {
        return [
            'missing_feature' => __('Missing a feature I am looking for.', 'arraysubs'),
            'not_working' => __('Not working, a bug or an issue.', 'arraysubs'),
            'found_alternative' => __('Found something else that suits me better.', 'arraysubs'),
            'cannot_find_settings' => __('Could not find the settings for my work.', 'arraysubs'),
            'needs_improvement' => __('Needs more improvement.', 'arraysubs'),
            'getting_started' => __('Do not know where to start.', 'arraysubs'),
            'other' => __('Something else.', 'arraysubs'),
        ];
    }

    /** Only use the recipient actually configured by Help or onboarding. */
    private static function subscribedEmail(): string
    {
        $stored = get_option('arraysubs_plugin_notification_settings', '');
        $settings = is_string($stored) ? json_decode($stored, true) : null;
        if (!is_array($settings)) {
            return '';
        }
        $email = $settings['email'] ?? '';
        if (empty($email)) {
            // Empty overrides represent the same effective admin recipient used
            // by PluginNotificationSettings::buildPayloadData().
            if (function_exists('arraysubs_get_admin_email')) {
                $email = arraysubs_get_admin_email();
            } else {
                $plugin_settings = get_option('arraysubs_settings', []);
                $email = is_array($plugin_settings) ? ($plugin_settings['emails']['admin_email'] ?? '') : '';
                $email = $email ?: get_option('admin_email', '');
            }
        }
        return is_string($email) && is_email($email) ? sanitize_email($email) : '';
    }

    private static function contactUrl(): string
    {
        return esc_url_raw(add_query_arg([
            'utm_source'   => 'arraysubs-free',
            'utm_medium'   => 'plugin',
            'utm_campaign' => 'offboarding',
            'utm_content'  => 'deactivation-modal',
        ], 'https://subscriptionplugin.pro/contact/'));
    }

    public function enqueueAssets(string $hook): void
    {
        $file = plugin_basename($this->pluginFile);
        if ('plugins.php' !== $hook || !current_user_can('deactivate_plugin', $file)) {
            return;
        }
        $root = dirname(__DIR__, 2) . '/';
        $asset_file = $root . 'public/build/admin/offboarding.asset.php';
        if (!is_readable($asset_file)) {
            return;
        }
        $asset = require $asset_file;
        $url = plugin_dir_url($this->pluginFile) . 'public/build/admin/offboarding';
        wp_enqueue_script('arraysubs-offboarding', $url . '.js', $asset['dependencies'], $asset['version'], true);
        wp_enqueue_style('arraysubs-offboarding', $url . '.css', [], $asset['version']);
        wp_set_script_translations('arraysubs-offboarding', 'arraysubs', $root . 'languages');
        wp_add_inline_script('arraysubs-offboarding', 'window.arraySubsOffboarding = ' . wp_json_encode([
            'plugin' => [
                'slug' => self::SLUG,
                'file' => $file,
                'nonce' => wp_create_nonce(self::NONCE_ACTION),
                'contactUrl' => self::contactUrl(),
            ],
            'reasons' => self::reasons(),
            'ajaxUrl' => admin_url('admin-ajax.php'),
        ]) . ';', 'before');
    }

    /** Help requests never deactivate the plugin. */
    public function requestHelp(): void
    {
        $slug = isset($_POST['plugin_slug']) && is_string($_POST['plugin_slug'])
            ? sanitize_key(wp_unslash($_POST['plugin_slug'])) : '';
        if (self::SLUG !== $slug || !current_user_can('deactivate_plugin', plugin_basename($this->pluginFile))) {
            wp_send_json_error(['message' => __('You cannot manage this plugin.', 'arraysubs')], 403);
        }
        check_ajax_referer(self::NONCE_ACTION, 'offboarding_nonce');
        $payload = $this->payload('help_requested', true);
        // Reuse the dialog's event ID for double clicks and retries. Deactivations
        // always get a fresh ID, even when made later from this same page.
        $event_id = isset($_POST['event_id']) && is_string($_POST['event_id'])
            ? sanitize_text_field(wp_unslash($_POST['event_id'])) : '';
        if (1 === preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/i', $event_id)) {
            $payload['event_id'] = strtolower($event_id);
        }
        $receipt_key = 'arraysubs_offboarding_help_' . $payload['event_id'];
        $previous = get_transient($receipt_key);
        if (is_array($previous) && ($previous['plugin_slug'] ?? '') === $slug) {
            $payload = $previous;
        } else {
            set_transient($receipt_key, $payload, DAY_IN_SECONDS);
        }
        try {
            $sent = OffboardingDelivery::enqueue($payload);
        } catch (\Throwable $exception) {
            wp_send_json_error(['message' => __('Could not save your feedback. You can still contact us in the new tab.', 'arraysubs')], 500);
        }
        wp_send_json_success(['delivered' => $sent]);
    }

    /** Captures direct links, bulk deactivations and WP-CLI as well as the dialog. */
    public function deactivated(string $file): void
    {
        if (plugin_basename($this->pluginFile) !== $file) {
            return;
        }

        try {
            $nonce = isset($_POST['offboarding_nonce']) && is_string($_POST['offboarding_nonce'])
                ? sanitize_text_field(wp_unslash($_POST['offboarding_nonce'])) : '';
            $feedback = current_user_can('deactivate_plugin', $file)
                && wp_verify_nonce($nonce, self::NONCE_ACTION);
            OffboardingDelivery::enqueue($this->payload('deactivated', $feedback));
        } catch (\Throwable $exception) {
            // Feedback infrastructure must never prevent plugin deactivation.
        }
    }

    /** Match textarea maxLength and the portal's UTF-16 limit without requiring mbstring. */
    private static function limitFeedbackText(string $text): string
    {
        // sanitize_textarea_field() has already validated UTF-8. Walk complete
        // characters so neither UTF-8 bytes nor a UTF-16 surrogate pair is split.
        $offset = 0;
        $units = 0;
        $length = strlen($text);
        while ($offset < $length && $units < 4000) {
            $lead = ord($text[$offset]);
            $bytes = $lead < 0x80 ? 1 : ($lead < 0xE0 ? 2 : ($lead < 0xF0 ? 3 : 4));
            $character_units = $bytes === 4 ? 2 : 1;
            if ($units + $character_units > 4000) {
                break;
            }
            $units += $character_units;
            $offset += $bytes;
        }
        return substr($text, 0, $offset);
    }

    /** Report the first real activation when lifecycle tracking has recorded one. */
    private static function firstActivatedAt(): ?string
    {
        $timestamp = get_option('arraysubs_first_activated_at', 0);
        if (!is_numeric($timestamp) || (int) $timestamp <= 0) {
            return null;
        }

        return gmdate('Y-m-d\TH:i:s\Z', (int) $timestamp);
    }

    /**
     * Capture the installed WordPress plugin inventory at deactivation time.
     *
     * The regular Plugins screen, must-use plugins, and drop-ins can all affect
     * a site's behavior, so distinguish their states in the report.
     */
    private static function installedPlugins(): array
    {
        if (!function_exists('get_plugins')) {
            $plugin_functions = ABSPATH . 'wp-admin/includes/plugin.php';
            if (is_readable($plugin_functions)) {
                require_once $plugin_functions;
            }
        }

        if (!function_exists('get_plugins')) {
            return [];
        }

        $active = get_option('active_plugins', []);
        $active = is_array($active)
            ? array_fill_keys(array_filter($active, 'is_string'), true)
            : [];
        $network_active = is_multisite() ? get_site_option('active_sitewide_plugins', []) : [];
        $network_active = is_array($network_active) ? $network_active : [];
        $plugins = [];

        foreach (get_plugins() as $file => $data) {
            if (!is_string($file) || !is_array($data)) {
                continue;
            }
            $status = isset($network_active[$file]) ? 'network_active'
                : (isset($active[$file]) ? 'active' : 'inactive');
            self::addInstalledPlugin($plugins, $file, $data, $status);
        }

        if (function_exists('get_mu_plugins')) {
            foreach (get_mu_plugins() as $file => $data) {
                if (is_string($file) && is_array($data)) {
                    self::addInstalledPlugin($plugins, $file, $data, 'must_use');
                }
            }
        }

        if (function_exists('get_dropins')) {
            foreach (get_dropins() as $file => $data) {
                if (is_string($file) && is_array($data)) {
                    self::addInstalledPlugin($plugins, $file, $data, 'drop_in');
                }
            }
        }

        ksort($plugins, SORT_NATURAL | SORT_FLAG_CASE);

        return array_values($plugins);
    }

    /** Add a compact, display-safe inventory item keyed by its WordPress scope and file. */
    private static function addInstalledPlugin(array &$plugins, string $file, array $data, string $status): void
    {
        $file = self::installedPluginText($file);
        if ('' === $file) {
            return;
        }

        $name = self::installedPluginText($data['Name'] ?? '');
        $plugins[$status . ':' . $file] = [
            'file' => $file,
            'name' => '' === $name ? $file : $name,
            'version' => self::installedPluginText($data['Version'] ?? ''),
            'status' => $status,
        ];
    }

    private static function installedPluginText($value): string
    {
        return trim(str_replace(["\r", "\n", "\0"], ' ', wp_strip_all_tags((string) $value)));
    }

    private function payload(string $type, bool $feedback): array
    {
        $selected = $feedback && isset($_POST['reasons']) && is_array($_POST['reasons'])
            ? array_filter(wp_unslash($_POST['reasons']), 'is_string') : [];
        $reasons = array_values(array_intersect(array_keys(self::reasons()), $selected));
        $other = $feedback && in_array('other', $reasons, true)
            && isset($_POST['other_reason']) && is_string($_POST['other_reason'])
            ? sanitize_textarea_field(wp_unslash($_POST['other_reason'])) : '';
        $other = self::limitFeedbackText($other);
        $payload = [
            'event_id' => wp_generate_uuid4(),
            'plugin_slug' => self::SLUG,
            'plugin_version' => $this->version,
            'event_type' => $type,
            'reasons' => $reasons,
            'other_reason' => $other,
            'email' => self::subscribedEmail(),
            'site_url' => home_url('/'),
            'occurred_at' => gmdate('Y-m-d\TH:i:s\Z'),
        ];

        if ('deactivated' === $type) {
            $payload['first_activated_at'] = self::firstActivatedAt();
            $payload['installed_plugins'] = self::installedPlugins();
        }

        return $payload;
    }
}
