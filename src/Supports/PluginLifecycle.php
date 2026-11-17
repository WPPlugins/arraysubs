<?php

namespace ArraySubs\Supports;

defined('ABSPATH') || exit;

/**
 * Persist plugin installation metadata after version-dependent work can run.
 *
 * Loaded before Composer so activation is tracked even before the plugin boots.
 */
class PluginLifecycle
{
    private string $pluginFile;
    private string $optionPrefix;
    private string $version;
    private \Closure $isReady;

    public function __construct(
        string $plugin_file,
        string $option_prefix,
        string $version,
        \Closure $is_ready
    ) {
        $this->pluginFile = $plugin_file;
        $this->optionPrefix = $option_prefix;
        $this->version = $version;
        $this->isReady = $is_ready;

        add_action('activated_plugin', [$this, 'recordFirstActivation'], PHP_INT_MAX, 1);
        add_action('wp_loaded', [$this, 'maybeUpdateVersion'], PHP_INT_MAX, 0);
    }

    /**
     * Record the first observed real activation, never an inferred install date.
     *
     * @param string $plugin Activated plugin basename.
     * @return void
     */
    public function recordFirstActivation(string $plugin): void
    {
        if (plugin_basename($this->pluginFile) !== $plugin) {
            return;
        }

        add_option($this->optionPrefix . '_first_activated_at', time(), '', false);
    }

    /**
     * Commit the running version last, including updates deployed without WP's upgrader.
     *
     * Activation and the upgrader usually run after wp_loaded. The next request
     * loads the new code and its migrations before this callback can advance the
     * marker. Ordinary requests and same-version replacements do not rewrite it.
     *
     * @return void
     */
    public function maybeUpdateVersion(): void
    {
        // Failed plugin initialization must not skip migrations on a later boot.
        if (!(($this->isReady)())) {
            return;
        }

        $option = $this->optionPrefix . '_current_version';
        $previous_version = (string) get_option($option, '');

        if ($previous_version === $this->version || !$this->isRunningInstalledVersion()) {
            return;
        }

        /**
         * Run synchronous version migrations before the stored marker advances.
         *
         * The previous version is an empty string when no version was recorded.
         * A thrown exception prevents the write. Migrations must be idempotent.
         *
         * @param string $previous_version Previously recorded version.
         * @param string $version          Newly loaded version.
         */
        do_action($this->optionPrefix . '_before_version_update', $previous_version, $this->version);

        /**
         * Allow failed or asynchronous migrations to retain the previous marker.
         *
         * Only boolean true permits the write. Return false or WP_Error to defer
         * it and retry on a later request after the migration completes.
         *
         * @param bool   $ready            Whether migrations have completed.
         * @param string $previous_version Previously recorded version.
         * @param string $version          Newly loaded version.
         */
        $ready = apply_filters(
            $this->optionPrefix . '_version_update_ready',
            true,
            $previous_version,
            $this->version
        );

        // Files can be replaced while a request or a migration is still running.
        // Never let that older PHP request stamp its version over the new build.
        if (true !== $ready || !$this->isRunningInstalledVersion()) {
            return;
        }

        update_option($option, $this->version, false);
    }

    /**
     * Check the file directly; loaded constants and plugin caches can be stale.
     *
     * @return bool
     */
    private function isRunningInstalledVersion(): bool
    {
        $headers = get_file_data($this->pluginFile, ['Version' => 'Version']);

        return $this->version === $headers['Version'];
    }
}
