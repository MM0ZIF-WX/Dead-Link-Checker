<?php
/**
 * Plugin Name:       Dead Link Checker & Replacer
 * Plugin URI:        https://github.com/MM0ZIF-WX/Dead-Link-Checker
 * Description:       Automatically scans your WordPress content every 24 hours for broken links, lists all dead links found, and lets you update them to a new URL directly from the dashboard.
 * Version:           1.0.2
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Author:            Marcus Hazel-McGown - MM0ZIF.
 * License:           GPL v2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       dead-link-checker
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'DLC_VERSION', '1.0.0' );
define( 'DLC_PLUGIN_FILE', __FILE__ );
define( 'DLC_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'DLC_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
define( 'DLC_DB_VERSION', '1.0.0' );

require_once DLC_PLUGIN_DIR . 'includes/class-dlc-database.php';
require_once DLC_PLUGIN_DIR . 'includes/class-dlc-scanner.php';
require_once DLC_PLUGIN_DIR . 'includes/class-dlc-replacer.php';
require_once DLC_PLUGIN_DIR . 'includes/class-dlc-cron.php';
require_once DLC_PLUGIN_DIR . 'includes/class-dlc-admin.php';

/**
 * Main plugin bootstrap class.
 */
final class DLC_Plugin {

	/**
	 * Singleton instance.
	 *
	 * @var DLC_Plugin|null
	 */
	private static $instance = null;

	/**
	 * Get singleton instance.
	 *
	 * @return DLC_Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Constructor.
	 */
	private function __construct() {
		DLC_Database::init();
		DLC_Cron::init();

		if ( is_admin() ) {
			DLC_Admin::init();
		}
	}

	/**
	 * Plugin activation callback.
	 */
	public static function activate() {
		DLC_Database::create_tables();
		self::set_default_options();
		DLC_Cron::schedule_events();
	}

	/**
	 * Plugin deactivation callback.
	 */
	public static function deactivate() {
		DLC_Cron::clear_scheduled_events();
	}

	/**
	 * Initialize default plugin options if not already saved.
	 */
	private static function set_default_options() {
		if ( false === get_option( 'dlc_settings' ) ) {
			add_option(
				'dlc_settings',
				array(
					'post_types'     => array( 'post', 'page' ),
					'timeout'        => 10,
					'check_internal' => 1,
					'check_external' => 1,
					'email_notify'   => 0,
					'notify_email'   => get_option( 'admin_email' ),
				)
			);
		}
	}

	/**
	 * Retrieve plugin settings merged with defaults.
	 *
	 * @return array
	 */
	public static function get_settings() {
		$defaults = array(
			'post_types'     => array( 'post', 'page' ),
			'timeout'        => 10,
			'check_internal' => 1,
			'check_external' => 1,
			'email_notify'   => 0,
			'notify_email'   => get_option( 'admin_email' ),
		);

		$saved = get_option( 'dlc_settings', array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}

		return wp_parse_args( $saved, $defaults );
	}
}

register_activation_hook( __FILE__, array( 'DLC_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'DLC_Plugin', 'deactivate' ) );

add_action(
	'plugins_loaded',
	static function () {
		DLC_Plugin::instance();
	}
);
