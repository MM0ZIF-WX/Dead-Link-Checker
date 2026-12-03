<?php
/**
 * Plugin Name:       Dead Link Checker & Replacer
 * Plugin URI:        https://github.com/MM0ZIF-WX/Dead-Link-Checker
 * Description:       Automatically scans your WordPress content every 24 hours for broken links, lists all dead links found, and lets you update them to a new URL directly from the dashboard.
 * Version:           1.2.1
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

define( 'DLC_VERSION', '1.2.1' );
define( 'DLC_PLUGIN_FILE', __FILE__ );
define( 'DLC_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'DLC_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
// DB version 1.2.2: adds the 'kind' column (link vs broken-image records)
// and changes the unique key to (post_id, source_type, kind, url_hash).
// The plugin header stays 1.2.1 until Marcus ships this as 1.2.2;
// the DB version alone is what triggers the schema upgrade on init.
define( 'DLC_DB_VERSION', '1.2.2' );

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
			add_option( 'dlc_settings', self::get_default_settings() );
		}
	}

	/**
	 * Default plugin settings.
	 *
	 * @return array
	 */
	public static function get_default_settings() {
		return array(
			'post_types'      => array( 'post', 'page' ),
			'scan_excerpts'   => 1,
			'scan_menus'      => 1,
			'timeout'         => 10,
			'check_internal'  => 1,
			'check_external'  => 1,
			'ignored_domains' => array(),
			'email_notify'    => 0,
			'notify_email'    => get_option( 'admin_email' ),
		);
	}

	/**
	 * Retrieve plugin settings merged with defaults.
	 *
	 * @return array
	 */
	public static function get_settings() {
		$defaults = self::get_default_settings();
		$saved    = get_option( 'dlc_settings', array() );
		if ( ! is_array( $saved ) ) {
			$saved = array();
		}

		$merged = wp_parse_args( $saved, $defaults );
		if ( ! is_array( $merged['ignored_domains'] ) ) {
			$merged['ignored_domains'] = self::parse_ignored_domains( (string) $merged['ignored_domains'] );
		}

		return $merged;
	}

	/**
	 * Parse and normalize a domain ignore list from textarea input or array.
	 *
	 * @param string|array $raw Raw domain lines or array.
	 * @return string[] Normalized unique domain patterns.
	 */
	public static function parse_ignored_domains( $raw ) {
		$lines = is_array( $raw ) ? $raw : preg_split( '/\r\n|\r|\n/', (string) $raw );
		if ( ! is_array( $lines ) ) {
			return array();
		}

		$domains = array();
		foreach ( $lines as $line ) {
			$line = strtolower( trim( (string) $line ) );
			if ( '' === $line || 0 === strpos( $line, '#' ) ) {
				continue;
			}

			// Extract host if a full URL was pasted.
			if ( false !== strpos( $line, '://' ) ) {
				$host = wp_parse_url( $line, PHP_URL_HOST );
				$line = $host ? strtolower( (string) $host ) : '';
			} else {
				// Strip any accidental trailing path or port.
				$wildcard = ( 0 === strpos( $line, '*.' ) );
				$clean    = $wildcard ? substr( $line, 2 ) : $line;
				$clean    = explode( '/', $clean, 2 )[0];
				$clean    = explode( ':', $clean, 2 )[0];
				$line     = $wildcard ? '*.' . $clean : $clean;
			}

			$line = trim( $line, " \t\n\r\0\x0B." );
			if ( '' !== $line && preg_match( '/^(\*\.)?[a-z0-9.-]+\.[a-z]{2,}$/i', $line ) ) {
				$domains[ $line ] = $line;
			} elseif ( '' !== $line && 'localhost' === $line ) {
				$domains[ $line ] = $line;
			}
		}

		return array_values( $domains );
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
