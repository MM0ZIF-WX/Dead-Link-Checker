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
delete_option( 'dlc_scan_token' );

// Remove cached URL check results (transients and their timeouts).
// phpcs:ignore WordPress.DB.DirectDatabaseQuery
$wpdb->query(
	$wpdb->prepare(
		"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
		$wpdb->esc_like( '_transient_dlc_u_' ) . '%',
		$wpdb->esc_like( '_transient_timeout_dlc_u_' ) . '%'
	)
);

wp_clear_scheduled_hook( 'dlc_daily_scan_event' );
wp_clear_scheduled_hook( 'dlc_batch_scan_event' );
