<?php

use ArraySubs\Supports\Config;
use ArraySubs\Supports\ActivationOnboarding;
use ArraySubs\Supports\PluginLifecycle;
use ArraySubs\Supports\PluginOffboarding;

defined('ABSPATH') || exit;

/**
 * Plugin Name: ArraySubs - Subscriptions for WooCommerce Recurring Payments with Membership Content Restriction
 * Description: Manage WooCommerce subscriptions with Stripe automatic payments, subscription box builder, recurring billing, membership & content restriction.
 * Plugin URI: https://subscriptionplugin.pro/?utm_source=arraysubs-free&utm_medium=plugin&utm_campaign=plugins-list&utm_content=plugin-uri
 * Author: Emran
 * Version: 2.1.3
 * Author URI: https://subscriptionplugin.pro/?utm_source=arraysubs-free&utm_medium=plugin&utm_campaign=plugins-list&utm_content=author-uri
 * License: GPLv3 or later
 * License URI: https://www.gnu.org/licenses/gpl-3.0.html
 * Requires at least: 6.6
 * Tested up to: 7.1
 * Requires PHP: 8.1
 * WC requires at least: 9.0
 * WC tested up to: 11
 *
 * Text Domain: arraysubs
 * Domain Path: /languages
 */


// define version constant 
if (!defined('ARRAYSUBS_VERSION')) {
	define('ARRAYSUBS_VERSION', '2.1.3');
}

// plugin prefix constant
if (!defined('ARRAYSUBS_PREFIX')) {
	define('ARRAYSUBS_PREFIX', 'arraysubs');
}

// database table prefix constant: wpdb prefix + plugin prefix
if (!defined('ARRAYSUBS_DB_PREFIX')) {
	global $wpdb;
	define('ARRAYSUBS_DB_PREFIX', $wpdb->prefix . ARRAYSUBS_PREFIX . '_');
}


final class ArraySubs
{
	protected static $pluginDir;
	protected static $initiated;

	public function __construct()
	{
		// initiate only once
		if (self::$initiated === true) {
			return;
		}
		self::$initiated = true;
		self::$pluginDir = plugin_dir_path(__FILE__);
		// Plugins-list help must also work when dependencies prevent normal boot.
		require_once self::$pluginDir . 'src/Supports/Documentation.php';

		add_action('plugins_loaded', [$this, 'initiate'], 10);
		add_filter('plugin_action_links_' . plugin_basename(__FILE__), [$this, 'addPluginActionLinks']);
		add_filter('plugin_row_meta', [$this, 'addPluginRowMeta'], 10, 2);
		register_activation_hook(__FILE__, [$this, 'activatePlugin']);
		register_deactivation_hook(__FILE__, [$this, 'deactivatePlugin']);

		// Polylang settles its AJAX context and page language at plugins_loaded 1,
		// before this plugin boots; these guards must already be registered then.
		require_once self::$pluginDir . 'src/Supports/Translation/PolylangRequests.php';
		\ArraySubs\Supports\Translation\PolylangRequests::registerEarly();

		// Activation can run before Composer and the feature providers are loaded.
		require_once self::$pluginDir . 'src/Supports/PluginLifecycle.php';
		new PluginLifecycle(
			__FILE__,
			'arraysubs',
			ARRAYSUBS_VERSION,
			static fn(): bool => did_action('arraysubs_after_boot') > 0
		);

		require_once self::$pluginDir . 'src/Supports/ActivationOnboarding.php';
		new ActivationOnboarding(__FILE__);

		// Feedback must also work when missing dependencies prevent feature boot.
		require_once self::$pluginDir . 'src/Supports/PluginOffboarding.php';
		new PluginOffboarding(__FILE__, ARRAYSUBS_VERSION);

		// Track every settings write, including callers that bypass our helpers.
		add_action('add_option_arraysubs_settings', [self::class, 'recordSettingsSavedAt'], 10, 0);
		add_action('update_option_arraysubs_settings', [self::class, 'recordSettingsSavedAt'], 10, 0);
	}

	/**
	 * Record the latest settings save as a UTC Unix timestamp.
	 *
	 * This is separate from the settings payload and is not autoloaded.
	 *
	 * @return void
	 */
	public static function recordSettingsSavedAt(): void
	{
		update_option('arraysubs_settings_last_saved_at', time(), false);
	}

	public static function manageConfig()
	{
		// Add plugin configurations individually
		// src path is added from Boot.php
		Config::add('plugin.name', 'ArraySubs');
		Config::add('plugin.version', ARRAYSUBS_VERSION);
		Config::add('plugin.path', trailingslashit(plugin_dir_path(__FILE__)));
		Config::add('plugin.url', trailingslashit(plugin_dir_url(__FILE__)));
		Config::add('plugin.website_url', 'https://subscriptionplugin.pro/');
		Config::add('plugin.public_url', trailingslashit(plugin_dir_url(__FILE__)) . 'public/');
		Config::add('plugin.public_path', trailingslashit(plugin_dir_path(__FILE__)) . 'public/');
		Config::add('plugin.resources_url', trailingslashit(plugin_dir_url(__FILE__)) . 'src/resources/');
		Config::add('plugin.resources_path', trailingslashit(plugin_dir_path(__FILE__)) . 'src/resources/');
		Config::add('plugin.text_domain', 'arraysubs');
		Config::add('plugin.prefix', ARRAYSUBS_PREFIX);
		Config::add('plugin.file', __FILE__);
		// WordPress related configurations
		Config::add('wp.wp_version', get_bloginfo('version'));
		Config::add('wp.wp_upload_dir', wp_upload_dir());
		// wp-admin dashboard url
		Config::add('wp.wp_admin_url', admin_url());

		// Load user settings into config (merged with defaults)
		$settings = arraysubs_get_settings();
		Config::add('settings', $settings);
	}

	public static function loadFunctions()
	{
		// include all files from functions directory: src/functions/*.php
		// could not use autoloader's classmap due to prefixing vendors.
		foreach (glob(self::$pluginDir . 'src/functions/*.php') as $file) {
			include_once $file;
		}
	}

	public function initiate()
	{
		// dependency check
		include_once self::$pluginDir . 'dependency_check.php';
		$fails = arraysubs_check_dependency();
		if (!empty($fails)) {
			add_action('admin_notices', function () use ($fails) {
?>
				<div class="notice notice-error">
					<h4><?php esc_html_e('ArraySubs is not activated, Additional plugins are required:', 'arraysubs'); ?></h4>
					<ul>
						<?php foreach ($fails as $fail) : ?>
							<li>
								<?php
								$action = arraysubs_dependency_action($fail);
								printf(
									'activate' === $action['type']
										/* translators: 1: linked platform name, 2: platform name, 4: dependency action link. */
										? esc_html__('The %1$s version is not supported or installed. Please %4$s your %2$s.', 'arraysubs')
										/* translators: 1: linked platform name, 2: platform name, 3: required version, 4: dependency action link. */
										: esc_html__('The %1$s version is not supported or installed. Please %4$s your %2$s to at least %3$s.', 'arraysubs'),
									arraysubs_dependency_name($fail),
									esc_html($fail['dependency']),
									esc_html($fail['required_version']),
									$action['html']
								);
								?>
							</li>
						<?php endforeach; ?>
					</ul>
				</div>
<?php
			});
			return;
		}

		// Declare HPOS compatibility
		add_action('before_woocommerce_init', function () {
			if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
				\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
			}
		});

		// autoload composer dependencies
		// check if self::$pluginDir . 'vendor-prefixed/' dir exists
		if (is_dir(self::$pluginDir . 'vendor-prefixed/')) {
			require_once self::$pluginDir . 'vendor-prefixed/scoper-autoload.php';
		} else {
			require_once self::$pluginDir . 'vendor/scoper-autoload.php';
		}

		self::loadFunctions();
		self::manageConfig();

		// Expose the former automatic-payments namespace before integrations
		// receive arraysubs_before_boot unless an older Pro release still owns it.
		if (
			!defined('ARRAYSUBSPRO_VERSION')
			|| defined('ArraySubsPro::AUTOMATIC_PAYMENTS_FALLBACK_ONLY')
		) {
			\ArraySubs\Supports\AutomaticPaymentsCompatibility::register();
		}

		do_action('arraysubs_before_boot');
		new \ArraySubs\Boot();
		do_action('arraysubs_after_boot');
	}


	public function activatePlugin()
	{
		// include all files from activation directory by name asc: self::$pluginDir . 'src/plugin-lifecycle/activate-plugin/*-worker.php'
		foreach (glob(self::$pluginDir . 'src/plugin-lifecycle/activate-plugin/*-worker.php') as $file) {
			include_once $file;
		}
	}

	public function deactivatePlugin() {}

	/**
	 * Add shortcuts beside the core plugin's activation controls.
	 *
	 * @param string[] $links Existing plugin action links.
	 * @return string[]
	 */
	public function addPluginActionLinks(array $links): array
	{
		if (!current_user_can('manage_woocommerce') || !did_action('arraysubs_after_boot')) {
			return $links;
		}

		$admin_url = add_query_arg('page', 'arraysubs-mainadmin', admin_url('admin.php'));
		$shortcuts = [
			'quick_setup' => '<a href="' . esc_url($admin_url . '#/easy-setup?wizard=1') . '">' . esc_html__('Setup in 1 minute', 'arraysubs') . '</a>',
			'help' => '<a href="' . esc_url($admin_url . '#/help') . '">' . esc_html__('Help', 'arraysubs') . '</a>',
		];

		if (!defined('ARRAYSUBSPRO_VERSION')) {
			$shortcuts['you_may_need'] = '<a href="' . esc_url(Config::get('plugin.website_url')) . '" style="color: #d63638;" target="_blank" rel="noopener noreferrer">' . esc_html__('You may also need', 'arraysubs') . '</a>';
		}

		$shortcuts['review'] = '<a href="https://wordpress.org/support/plugin/arraysubs/reviews/#new-post" target="_blank" rel="noopener noreferrer">' . esc_html__('Review', 'arraysubs') . '</a>';

		return $links + $shortcuts;
	}

	/**
	 * Add extra links to the plugin row in the Plugins list table.
	 *
	 * @param string[] $links Existing row meta links.
	 * @param string   $plugin_file Plugin basename.
	 * @return string[]
	 */
	public function addPluginRowMeta(array $links, string $plugin_file): array
	{
		if (plugin_basename(__FILE__) !== $plugin_file) {
			return $links;
		}

		$links[] = '<a href="' . esc_url(\ArraySubs\Supports\Documentation::url()) . '" target="_blank" rel="noopener noreferrer">' . esc_html__('User Manual', 'arraysubs') . '</a>';
		$website_url = add_query_arg(
			[
				'utm_source'   => 'arraysubs-free',
				'utm_medium'   => 'plugin',
				'utm_campaign' => 'plugins-list',
				'utm_content'  => 'row-website',
			],
			'https://subscriptionplugin.pro/'
		);
		$links[] = '<a href="' . esc_url($website_url) . '" target="_blank" rel="noopener noreferrer">' . esc_html__('Website', 'arraysubs') . '</a>';

		return $links;
	}
}

new  ArraySubs();
