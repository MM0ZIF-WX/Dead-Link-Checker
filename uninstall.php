<?php
/**
 * Uninstall handler for Dead Link Checker & Replacer.
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;

$table_name = $wpdb->prefix . 'dlc_broken_links';
// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$wpdb->query( "DROP TABLE IF EXISTS {$table_name}" );

delete_option( 'dlc_settings' );
delete_option( 'dlc_db_version' );
delete_option( 'dlc_last_scan_stats' );
delete_option( 'dlc_scan_state' );

wp_clear_scheduled_hook( 'dlc_daily_scan_event' );
wp_clear_scheduled_hook( 'dlc_batch_scan_event' );
