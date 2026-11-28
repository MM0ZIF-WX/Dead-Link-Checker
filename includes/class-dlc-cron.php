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
	}

	/**
	 * Start a fresh 24-hour scan.
	 */
	public static function handle_daily_scan() {
		update_option(
			'dlc_scan_state',
			array(
				'links_checked' => 0,
				'broken_found'  => 0,
			),
			false
		);

		self::handle_batch_scan( 0 );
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
			$result = DLC_Scanner::run_batch( $offset, 10, $state );
			$state  = array(
				'links_checked' => $result['links_checked'],
				'broken_found'  => $result['broken_found'],
			);
			update_option( 'dlc_scan_state', $state, false );

			if ( $result['completed'] ) {
				delete_option( 'dlc_scan_state' );
				self::maybe_send_notification();
				return;
			}

			$offset = $result['next_offset'];
		} while ( ( time() - $start_time ) < 20 );

		// Continue remaining posts in a follow-up single cron event to avoid timeouts.
		wp_schedule_single_event( time() + 5, self::BATCH_HOOK, array( $offset ) );
	}

	/**
	 * Send email alert if configured and broken links exist.
	 */
	private static function maybe_send_notification() {
		$settings = DLC_Plugin::get_settings();
		if ( empty( $settings['email_notify'] ) ) {
			return;
		}

		$counts = DLC_Database::get_status_counts();
		$broken = (int) $counts[ DLC_Database::STATUS_BROKEN ];
		if ( $broken <= 0 ) {
			return;
		}

		$to = sanitize_email( $settings['notify_email'] );
		if ( empty( $to ) ) {
			$to = get_option( 'admin_email' );
		}

		$site_name = wp_specialchars_decode( get_option( 'blogname' ), ENT_QUOTES );
		$subject   = sprintf(
			/* translators: 1: Site name, 2: Broken link count */
			__( '[%1$s] %2$d broken link(s) detected', 'dead-link-checker' ),
			$site_name,
			$broken
		);

		$admin_url = admin_url( 'admin.php?page=dead-link-checker' );
		$body      = sprintf(
			/* translators: 1: Broken link count, 2: Admin dashboard URL */
			__( "The 24-hour Dead Link Checker scan found %1\$d broken link(s) on your site.\n\nReview and update them here:\n%2\$s", 'dead-link-checker' ),
			$broken,
			$admin_url
		);

		wp_mail( $to, $subject, $body );
	}
}
