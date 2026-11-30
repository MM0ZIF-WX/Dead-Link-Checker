<?php
/**
 * 24-hour WP-Cron scheduler and background batch processor.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DLC_Cron {

	/**
	 * Primary 24-hour cron hook.
	 */
	const DAILY_HOOK = 'dlc_daily_scan_event';

	/**
	 * Continuation batch hook for large sites.
	 */
	const BATCH_HOOK = 'dlc_batch_scan_event';

	/**
	 * Custom cron schedule key.
	 */
	const INTERVAL_KEY = 'dlc_every_24_hours';

	/**
	 * Initialize hooks.
	 */
	public static function init() {
		add_filter( 'cron_schedules', array( __CLASS__, 'register_schedule' ) );
		add_action( 'init', array( __CLASS__, 'ensure_scheduled' ) );
		add_action( self::DAILY_HOOK, array( __CLASS__, 'handle_daily_scan' ) );
		add_action( self::BATCH_HOOK, array( __CLASS__, 'handle_batch_scan' ), 10, 1 );
		add_action( 'delete_post', array( 'DLC_Database', 'delete_by_post' ) );
		add_action( 'wp_trash_post', array( 'DLC_Database', 'delete_by_post' ) );
	}

	/**
	 * Register the 24-hour recurrence interval.
	 *
	 * @param array $schedules Existing cron schedules.
	 * @return array
	 */
	public static function register_schedule( array $schedules ) {
		if ( ! isset( $schedules[ self::INTERVAL_KEY ] ) ) {
			$schedules[ self::INTERVAL_KEY ] = array(
				'interval' => DAY_IN_SECONDS,
				'display'  => __( 'Every 24 Hours', 'dead-link-checker' ),
			);
		}
		return $schedules;
	}

	/**
	 * Schedule the recurring 24-hour scan if not already scheduled.
	 */
	public static function schedule_events() {
		add_filter( 'cron_schedules', array( __CLASS__, 'register_schedule' ) );

		if ( ! wp_next_scheduled( self::DAILY_HOOK ) ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, self::INTERVAL_KEY, self::DAILY_HOOK );
		}
	}

	/**
	 * Ensure the 24-hour cron event stays scheduled.
	 */
	public static function ensure_scheduled() {
		if ( ! wp_next_scheduled( self::DAILY_HOOK ) ) {
			wp_schedule_event( time() + DAY_IN_SECONDS, self::INTERVAL_KEY, self::DAILY_HOOK );
		}
	}

	/**
	 * Clear all scheduled cron events on deactivation.
	 */
	public static function clear_scheduled_events() {
		wp_clear_scheduled_hook( self::DAILY_HOOK );
		wp_clear_scheduled_hook( self::BATCH_HOOK );
		delete_option( 'dlc_scan_state' );
		delete_transient( 'dlc_scan_lock' );
	}

	/**
	 * Start a fresh 24-hour scan.
	 */
	public static function handle_daily_scan() {
		// Never run two scans at once (cron vs. manual "Scan Now").
		if ( ! self::acquire_scan_lock() ) {
			return;
		}

		update_option(
			'dlc_scan_state',
			array(
				'offset'        => 0,
				'links_checked' => 0,
				'broken_found'  => 0,
			),
			false
		);

		self::handle_batch_scan( 0 );
	}

	/**
	 * Claim the scan lock (a transient). Returns false if a scan is already running.
	 *
	 * The lock lives for 5 minutes and is refreshed by every batch, so a crashed
	 * scan frees itself on its own; a healthy scan holds it until it completes.
	 *
	 * @return bool
	 */
	public static function acquire_scan_lock() {
		if ( get_transient( 'dlc_scan_lock' ) ) {
			return false;
		}
		set_transient( 'dlc_scan_lock', time(), 5 * MINUTE_IN_SECONDS );
		return true;
	}

	/**
	 * Refresh the scan lock so a long scan is not mistaken for a crashed one.
	 */
	public static function refresh_scan_lock() {
		set_transient( 'dlc_scan_lock', time(), 5 * MINUTE_IN_SECONDS );
	}

	/**
	 * Release the scan lock once a scan has finished.
	 */
	public static function release_scan_lock() {
		delete_transient( 'dlc_scan_lock' );
	}

	/**
	 * Execute batches up to a safe time budget, scheduling continuation if needed.
	 *
	 * @param int $offset Starting post offset.
	 */
	public static function handle_batch_scan( $offset = 0 ) {
		$start_time = time();
		$state      = get_option( 'dlc_scan_state', array() );
		if ( ! is_array( $state ) ) {
			$state = array();
		}

		$offset = absint( $offset );

		do {
			self::refresh_scan_lock();
			$result = DLC_Scanner::run_batch( $offset, 10, $state );
			$state  = array(
				'offset'        => $result['next_offset'],
				'links_checked' => $result['links_checked'],
				'broken_found'  => $result['broken_found'],
			);
			update_option( 'dlc_scan_state', $state, false );

			if ( $result['completed'] ) {
				delete_option( 'dlc_scan_state' );
				self::release_scan_lock();
				self::maybe_send_notification();
				return;
			}

			$offset = $result['next_offset'];
		} while ( ( time() - $start_time ) < 20 );

		// Continue remaining posts in a follow-up single cron event to avoid timeouts.
		wp_schedule_single_event( time() + 5, self::BATCH_HOOK, array( $offset ) );
	}

	/**
	 * Send an email alert listing links that are newly confirmed broken.
	 *
	 * A link is only emailed once, and only after it has failed on at least two separate scans
	 * (see DLC_Database::NOTIFY_AFTER_FAILURES). "Needs review" (uncertain) links never trigger email.
	 */
	private static function maybe_send_notification() {
		$settings = DLC_Plugin::get_settings();
		if ( empty( $settings['email_notify'] ) ) {
			return;
		}

		$pending = DLC_Database::get_pending_notifications( 500 );
		if ( empty( $pending ) ) {
			return;
		}

		$to = sanitize_email( $settings['notify_email'] );
		if ( empty( $to ) ) {
			$to = get_option( 'admin_email' );
		}

		$total     = count( $pending );
		$site_name = wp_specialchars_decode( get_option( 'blogname' ), ENT_QUOTES );
		$subject   = sprintf(
			/* translators: 1: Site name, 2: Broken link count */
			_n( '[%1$s] %2$d new broken link detected', '[%1$s] %2$d new broken links detected', $total, 'dead-link-checker' ),
			$site_name,
			$total
		);

		$lines = array();
		foreach ( array_slice( $pending, 0, 25 ) as $row ) {
			if ( DLC_Database::SOURCE_MENU === $row->source_type ) {
				$where = __( 'Navigation menu', 'dead-link-checker' );
			} else {
				$where = $row->post_title ? wp_strip_all_tags( $row->post_title ) : __( '(untitled)', 'dead-link-checker' );
			}

			$detail  = $row->http_code ? 'HTTP ' . (int) $row->http_code : wp_strip_all_tags( (string) $row->error_message );
			$lines[] = sprintf( '- %1$s (%2$s) - %3$s', $row->url, $detail, $where );
		}

		if ( $total > count( $lines ) ) {
			$lines[] = sprintf(
				/* translators: %d: number of additional links not listed */
				__( '...and %d more.', 'dead-link-checker' ),
				$total - count( $lines )
			);
		}

		$admin_url = admin_url( 'admin.php?page=dead-link-checker' );
		$body      = sprintf(
			/* translators: 1: Broken link count, 2: List of links, 3: Admin dashboard URL */
			__( "The Dead Link Checker confirmed %1\$d new broken link(s) on your site (each failed on at least two separate scans):\n\n%2\$s\n\nReview and update them here:\n%3\$s", 'dead-link-checker' ),
			$total,
			implode( "\n", $lines ),
			$admin_url
		);

		// Mark as notified only if the mail was handed off, so a failed send is retried after the next scan.
		if ( wp_mail( $to, $subject, $body ) ) {
			DLC_Database::mark_notified( wp_list_pluck( $pending, 'id' ) );
		}
	}
}
