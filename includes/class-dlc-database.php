<?php
/**
 * Database layer for Dead Link Checker & Replacer.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DLC_Database {

	/**
	 * Allowed link record statuses.
	 */
	const STATUS_BROKEN    = 'broken';
	const STATUS_UNCERTAIN = 'uncertain';
	const STATUS_FIXED     = 'fixed';
	const STATUS_IGNORED   = 'ignored';

	/**
	 * Minimum seconds between two scans before a repeat failure counts as a new "consecutive" failure.
	 */
	const FAIL_COUNT_INTERVAL = 6 * HOUR_IN_SECONDS;

	/**
	 * Consecutive failing scans required before a confirmed-broken link is included in an email alert.
	 */
	const NOTIFY_AFTER_FAILURES = 2;

	/**
	 * Allowed source types.
	 */
	const SOURCE_CONTENT = 'content';
	const SOURCE_EXCERPT = 'excerpt';
	const SOURCE_MENU    = 'menu';

	/**
	 * Record kinds: what the broken URL is.
	 *
	 * 'link' is a normal anchor href. The 'image-*' kinds are broken
	 * images, stored by the Pro add-on: the URL of an <img src>, one
	 * entry of a srcset list, or a url() inside an inline style
	 * attribute. The kind is part of the record's unique key, so the
	 * same URL can be both a link and an image in one post without the
	 * two records colliding (e.g. a linked image: <a href="x.jpg"><img
	 * src="x.jpg"></a>).
	 */
	const KIND_LINK             = 'link';
	const KIND_IMAGE_SRC        = 'image-src';
	const KIND_IMAGE_SRCSET     = 'image-srcset';
	const KIND_IMAGE_BACKGROUND = 'image-background';

	/**
	 * All allowed record kinds.
	 *
	 * @return string[]
	 */
	public static function allowed_kinds() {
		return array(
			self::KIND_LINK,
			self::KIND_IMAGE_SRC,
			self::KIND_IMAGE_SRCSET,
			self::KIND_IMAGE_BACKGROUND,
		);
	}

	/**
	 * Check whether a record kind is a broken image rather than a link.
	 *
	 * @param string $kind Record kind.
	 * @return bool
	 */
	public static function is_image_kind( $kind ) {
		return 0 === strpos( (string) $kind, 'image-' );
	}

	/**
	 * Human-readable label for a record kind, for the admin list.
	 *
	 * @param string $kind Record kind.
	 * @return string Empty for plain links; e.g. 'Image · srcset' for images.
	 */
	public static function kind_label( $kind ) {
		$labels = array(
			self::KIND_IMAGE_SRC        => __( 'Image · src', 'dead-link-checker' ),
			self::KIND_IMAGE_SRCSET     => __( 'Image · srcset', 'dead-link-checker' ),
			self::KIND_IMAGE_BACKGROUND => __( 'Image · background', 'dead-link-checker' ),
		);

		return $labels[ $kind ] ?? '';
	}

	/**
	 * Initialize hooks (handles DB upgrades if needed).
	 *
	 * Runs on 'init' rather than 'admin_init' so WP-Cron scans never hit a table that is missing new columns.
	 */
	public static function init() {
		add_action( 'init', array( __CLASS__, 'maybe_upgrade_db' ), 5 );
	}

	/**
	 * Get custom table name.
	 *
	 * @return string
	 */
	public static function get_table_name() {
		global $wpdb;
		return $wpdb->prefix . 'dlc_broken_links';
	}

	/**
	 * Upgrade DB schema if version changed.
	 */
	public static function maybe_upgrade_db() {
		$installed_version = (string) get_option( 'dlc_db_version', '' );
		if ( DLC_DB_VERSION !== $installed_version ) {
			self::create_tables();
		}
	}

	/**
	 * Drop legacy post_url unique index before adding source_type to the composite key.
	 *
	 * Also drops the pre-kind unique key 'post_source_url' (post_id,
	 * source_type, url_hash): the key now includes the record kind, so
	 * the same URL can be both a link and an image in one post. dbDelta
	 * creates the new key; it never drops the old one, so it is removed
	 * here first. Existing rows all get kind 'link' from the column
	 * default, and they were unique under the old key, so they stay
	 * unique under the new one.
	 */
	private static function migrate_legacy_index() {
		global $wpdb;

		$table  = self::get_table_name();
		$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
		if ( $exists !== $table ) {
			return;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$has_legacy_index = $wpdb->get_var( "SHOW INDEX FROM {$table} WHERE Key_name = 'post_url'" );
		if ( $has_legacy_index ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( "ALTER TABLE {$table} DROP INDEX post_url" );
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$has_old_key = $wpdb->get_var( "SHOW INDEX FROM {$table} WHERE Key_name = 'post_source_url'" );
		if ( $has_old_key ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query( "ALTER TABLE {$table} DROP INDEX post_source_url" );
		}
	}

	/**
	 * Create or update the custom broken links table.
	 */
	public static function create_tables() {
		global $wpdb;

		self::migrate_legacy_index();

		$table_name      = self::get_table_name();
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table_name} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			post_id bigint(20) unsigned NOT NULL,
			source_type varchar(20) NOT NULL DEFAULT 'content',
			kind varchar(20) NOT NULL DEFAULT 'link',
			url text NOT NULL,
			raw_url text NOT NULL,
			url_hash char(32) NOT NULL,
			anchor_text text NOT NULL,
			http_code smallint(5) unsigned NOT NULL DEFAULT 0,
			error_message varchar(255) NOT NULL DEFAULT '',
			status varchar(20) NOT NULL DEFAULT 'broken',
			fail_count tinyint(3) unsigned NOT NULL DEFAULT 1,
			notified tinyint(1) unsigned NOT NULL DEFAULT 0,
			replaced_with text NULL,
			last_checked datetime NOT NULL,
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY post_source_kind_url (post_id, source_type, kind, url_hash),
			KEY status (status),
			KEY source_type (source_type),
			KEY kind (kind),
			KEY url_hash (url_hash),
			KEY post_id (post_id)
		) {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );

		update_option( 'dlc_db_version', DLC_DB_VERSION );
	}

	/**
	 * Insert or update a broken link record.
	 *
	 * @param array $data Link attributes.
	 * @return int|false Record ID or false on failure.
	 */
	public static function upsert_broken_link( array $data ) {
		global $wpdb;

		$table       = self::get_table_name();
		$post_id     = absint( $data['post_id'] );
		$source_type = sanitize_key( $data['source_type'] ?? self::SOURCE_CONTENT );
		if ( ! in_array( $source_type, array( self::SOURCE_CONTENT, self::SOURCE_EXCERPT, self::SOURCE_MENU ), true ) ) {
			$source_type = self::SOURCE_CONTENT;
		}
		$kind = sanitize_key( $data['kind'] ?? self::KIND_LINK );
		if ( ! in_array( $kind, self::allowed_kinds(), true ) ) {
			$kind = self::KIND_LINK;
		}
		$url      = (string) $data['url'];
		$raw_url  = (string) ( $data['raw_url'] ?? $url );
		$url_hash = md5( $url );
		$now      = current_time( 'mysql' );

		$existing = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT id, status, fail_count, last_checked FROM {$table} WHERE post_id = %d AND source_type = %s AND kind = %s AND url_hash = %s",
				$post_id,
				$source_type,
				$kind,
				$url_hash
			)
		);

		$anchor_text   = wp_strip_all_tags( (string) ( $data['anchor_text'] ?? '' ) );
		$http_code     = absint( $data['http_code'] ?? 0 );
		$error_message = sanitize_text_field( (string) ( $data['error_message'] ?? '' ) );
		$count_failure = ! isset( $data['count_failure'] ) || ! empty( $data['count_failure'] );

		// Only broken/uncertain are valid for an upsert from a scan; anything else defaults to broken.
		$data['status'] = in_array( $data['status'] ?? self::STATUS_BROKEN, array( self::STATUS_BROKEN, self::STATUS_UNCERTAIN ), true )
			? ( $data['status'] ?? self::STATUS_BROKEN )
			: self::STATUS_BROKEN;

		if ( $existing ) {
			// Preserve 'ignored' status across automatic scans unless explicitly requested.
			$new_status = ( self::STATUS_IGNORED === $existing->status && empty( $data['force_status'] ) )
				? self::STATUS_IGNORED
				: ( $data['status'] ?? self::STATUS_BROKEN );

			$fail_count = max( 1, (int) $existing->fail_count );
			$notified   = null;

			if ( self::STATUS_FIXED === $existing->status ) {
				// Re-broken after being fixed: start counting again and allow a fresh alert.
				$fail_count = 1;
				$notified   = 0;
			} elseif ( $count_failure ) {
				// Only count a repeat failure if enough time has passed since the previous check,
				// so manual re-scans and rechecks do not inflate the "consecutive scans" counter.
				$last_ts = strtotime( (string) $existing->last_checked );
				$now_ts  = strtotime( $now );
				if ( $last_ts && $now_ts && ( $now_ts - $last_ts ) >= self::FAIL_COUNT_INTERVAL ) {
					$fail_count = min( 250, $fail_count + 1 );
				}
			}

			$update  = array(
				'url'           => $url,
				'raw_url'       => $raw_url,
				'anchor_text'   => $anchor_text,
				'http_code'     => $http_code,
				'error_message' => $error_message,
				'status'        => $new_status,
				'fail_count'    => $fail_count,
				'last_checked'  => $now,
			);
			$formats = array( '%s', '%s', '%s', '%d', '%s', '%s', '%d', '%s' );

			if ( null !== $notified ) {
				$update['notified'] = $notified;
				$formats[]          = '%d';
			}

			if ( self::STATUS_FIXED === $existing->status ) {
				// A link that broke again after being fixed must not keep
				// pointing at the old replacement URL in the Fixed list.
				$update['replaced_with'] = '';
				$formats[]               = '%s';
			}

			$wpdb->update( $table, $update, array( 'id' => (int) $existing->id ), $formats, array( '%d' ) );

			return (int) $existing->id;
		}

		$inserted = $wpdb->insert(
			$table,
			array(
				'post_id'       => $post_id,
				'source_type'   => $source_type,
				'kind'          => $kind,
				'url'           => $url,
				'raw_url'       => $raw_url,
				'url_hash'      => $url_hash,
				'anchor_text'   => $anchor_text,
				'http_code'     => $http_code,
				'error_message' => $error_message,
				'status'        => $data['status'],
				'fail_count'    => 1,
				'notified'      => 0,
				'last_checked'  => $now,
				'created_at'    => $now,
			),
			array( '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%d', '%d', '%s', '%s' )
		);

		return $inserted ? (int) $wpdb->insert_id : false;
	}

	/**
	 * Remove any previously-recorded broken links for a post + source type that are no longer broken/present.
	 *
	 * @param int    $post_id             Post ID.
	 * @param array  $still_broken_hashes Array of md5 URL hashes still found broken on this source.
	 * @param string $source_type         Source type ('content', 'excerpt', 'menu').
	 */
	public static function prune_resolved_for_post( $post_id, array $still_broken_hashes, $source_type = self::SOURCE_CONTENT ) {
		global $wpdb;

		$table       = self::get_table_name();
		$post_id     = absint( $post_id );
		$source_type = sanitize_key( $source_type );

		if ( empty( $still_broken_hashes ) ) {
			$wpdb->query(
				$wpdb->prepare(
					"DELETE FROM {$table} WHERE post_id = %d AND source_type = %s AND status IN (%s, %s)",
					$post_id,
					$source_type,
					self::STATUS_BROKEN,
					self::STATUS_UNCERTAIN
				)
			);
			return;
		}

		$placeholders = implode( ',', array_fill( 0, count( $still_broken_hashes ), '%s' ) );
		$params       = array_merge( array( $post_id, $source_type, self::STATUS_BROKEN, self::STATUS_UNCERTAIN ), $still_broken_hashes );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$table} WHERE post_id = %d AND source_type = %s AND status IN (%s, %s) AND url_hash NOT IN ({$placeholders})",
				$params
			)
		);
	}

	/**
	 * Remove previously-recorded broken links for a post + source type that were
	 * actually checked in this scan and are no longer broken.
	 *
	 * Unlike prune_resolved_for_post(), links that were skipped this scan
	 * (ignored domain, internal/external checking switched off, or not found in
	 * the content) are left alone instead of being deleted unseen.
	 *
	 * @param int    $post_id             Post ID.
	 * @param array  $checked_hashes      Array of md5 URL hashes checked in this scan.
	 * @param array  $still_broken_hashes Array of md5 URL hashes still found broken.
	 * @param string $source_type         Source type ('content', 'excerpt', 'menu').
	 * @param string|null $kind           Record kind to prune ('link', 'image-src', ...).
	 *                                     Null prunes every kind — used for menu items,
	 *                                     which have no images. Pass a kind when pruning
	 *                                     one kind's hashes so a link and an image sharing
	 *                                     the same URL do not prune each other.
	 */
	public static function prune_checked_for_post( $post_id, array $checked_hashes, array $still_broken_hashes, $source_type = self::SOURCE_CONTENT, $kind = null ) {
		global $wpdb;

		if ( empty( $checked_hashes ) ) {
			return;
		}

		$table       = self::get_table_name();
		$post_id     = absint( $post_id );
		$source_type = sanitize_key( $source_type );

		$checked_hashes      = array_values( array_unique( $checked_hashes ) );
		$still_broken_hashes = array_values( array_unique( $still_broken_hashes ) );

		$kind_sql    = '';
		$kind_params = array();
		if ( null !== $kind ) {
			$kind        = sanitize_key( (string) $kind );
			$kind_sql    = ' AND kind = %s';
			$kind_params = array( $kind );
		}

		$checked_placeholders = implode( ',', array_fill( 0, count( $checked_hashes ), '%s' ) );
		$params               = array_merge(
			array( $post_id, $source_type, self::STATUS_BROKEN, self::STATUS_UNCERTAIN ),
			$kind_params,
			$checked_hashes
		);

		if ( empty( $still_broken_hashes ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			$wpdb->query(
				$wpdb->prepare(
					"DELETE FROM {$table} WHERE post_id = %d AND source_type = %s AND status IN (%s, %s){$kind_sql} AND url_hash IN ({$checked_placeholders})",
					$params
				)
			);
			return;
		}

		$still_placeholders = implode( ',', array_fill( 0, count( $still_broken_hashes ), '%s' ) );
		$params             = array_merge( $params, $still_broken_hashes );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$table} WHERE post_id = %d AND source_type = %s AND status IN (%s, %s){$kind_sql} AND url_hash IN ({$checked_placeholders}) AND url_hash NOT IN ({$still_placeholders})",
				$params
			)
		);
	}

	/**
	 * Mark any currently-broken links matching ignored domains as 'ignored'.
	 *
	 * @param array $ignored_domains Optional list of domain patterns; defaults to saved settings.
	 * @return int Number of updated rows.
	 */
	public static function apply_ignored_domains( array $ignored_domains = array() ) {
		global $wpdb;

		if ( empty( $ignored_domains ) ) {
			$settings        = DLC_Plugin::get_settings();
			$ignored_domains = $settings['ignored_domains'];
		}

		if ( empty( $ignored_domains ) ) {
			return 0;
		}

		$table = self::get_table_name();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, url FROM {$table} WHERE status IN (%s, %s)",
				self::STATUS_BROKEN,
				self::STATUS_UNCERTAIN
			)
		);

		if ( empty( $rows ) ) {
			return 0;
		}

		$to_ignore = array();
		foreach ( $rows as $row ) {
			if ( DLC_Scanner::is_domain_ignored( $row->url, $ignored_domains ) ) {
				$to_ignore[] = (int) $row->id;
			}
		}

		if ( empty( $to_ignore ) ) {
			return 0;
		}

		return self::update_status( $to_ignore, self::STATUS_IGNORED );
	}

	/**
	 * Get a single link record by ID.
	 *
	 * @param int $id Record ID.
	 * @return object|null
	 */
	public static function get_link( $id ) {
		global $wpdb;
		$table = self::get_table_name();

		return $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", absint( $id ) )
		);
	}

	/**
	 * Get all broken/ignored records matching a URL hash.
	 *
	 * @param string      $url_hash MD5 hash of the resolved URL.
	 * @param string|null $kind     Record kind to match ('link', 'image-src', ...).
	 *                              Null matches every kind — the pre-kind
	 *                              behaviour. Callers replacing one kind
	 *                              pass that kind so a link and an image
	 *                              sharing a URL are never replaced together.
	 * @return array
	 */
	public static function get_links_by_hash( $url_hash, $kind = null ) {
		global $wpdb;
		$table = self::get_table_name();

		if ( null !== $kind ) {
			return $wpdb->get_results(
				$wpdb->prepare(
					"SELECT * FROM {$table} WHERE url_hash = %s AND kind = %s AND status != %s",
					$url_hash,
					sanitize_key( (string) $kind ),
					self::STATUS_FIXED
				)
			);
		}

		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE url_hash = %s AND status != %s",
				$url_hash,
				self::STATUS_FIXED
			)
		);
	}

	/**
	 * Query links for the admin table with pagination, filtering, and search.
	 *
	 * The 'kind' argument filters by record kind: 'link' for anchor links,
	 * 'image' for broken images of any kind (image-src / image-srcset /
	 * image-background), '' for both. Anything else is treated as ''.
	 *
	 * @param array $args Query arguments.
	 * @return array{items: array, total: int}
	 */
	public static function query_links( array $args = array() ) {
		global $wpdb;

		$table = self::get_table_name();
		$posts = $wpdb->posts;

		$defaults = array(
			'status'   => self::STATUS_BROKEN,
			'search'   => '',
			'kind'     => '',
			'orderby'  => 'last_checked',
			'order'    => 'DESC',
			'per_page' => 20,
			'paged'    => 1,
		);

		$args = wp_parse_args( $args, $defaults );

		$where  = array( '1=1' );
		$params = array();

		$allowed_statuses = array( self::STATUS_BROKEN, self::STATUS_UNCERTAIN, self::STATUS_FIXED, self::STATUS_IGNORED );
		if ( ! empty( $args['status'] ) && in_array( $args['status'], $allowed_statuses, true ) ) {
			$where[]  = 'l.status = %s';
			$params[] = $args['status'];
		}

		if ( 'link' === $args['kind'] ) {
			$where[] = "l.kind = 'link'";
		} elseif ( 'image' === $args['kind'] ) {
			$where[] = "l.kind LIKE 'image-%'";
		}

		if ( ! empty( $args['search'] ) ) {
			$like     = '%' . $wpdb->esc_like( $args['search'] ) . '%';
			$where[]  = '(l.url LIKE %s OR l.anchor_text LIKE %s OR p.post_title LIKE %s OR l.error_message LIKE %s)';
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
			$params[] = $like;
		}

		$where_sql = implode( ' AND ', $where );

		$allowed_orderby = array(
			'url'          => 'l.url',
			'http_code'    => 'l.http_code',
			'post_title'   => 'p.post_title',
			'last_checked' => 'l.last_checked',
		);
		$orderby_sql = $allowed_orderby[ $args['orderby'] ] ?? 'l.last_checked';
		$order_sql   = ( 'ASC' === strtoupper( $args['order'] ) ) ? 'ASC' : 'DESC';

		$per_page = max( 1, absint( $args['per_page'] ) );
		$paged    = max( 1, absint( $args['paged'] ) );
		$offset   = ( $paged - 1 ) * $per_page;

		$count_sql = "SELECT COUNT(*) FROM {$table} l LEFT JOIN {$posts} p ON l.post_id = p.ID WHERE {$where_sql}";
		if ( ! empty( $params ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$total = (int) $wpdb->get_var( $wpdb->prepare( $count_sql, $params ) );
		} else {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$total = (int) $wpdb->get_var( $count_sql );
		}

		$query_params   = array_merge( $params, array( $per_page, $offset ) );
		$select_sql     = "SELECT l.*, p.post_title, p.post_type, p.post_status
			FROM {$table} l
			LEFT JOIN {$posts} p ON l.post_id = p.ID
			WHERE {$where_sql}
			ORDER BY {$orderby_sql} {$order_sql}, l.id DESC
			LIMIT %d OFFSET %d";

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$items = $wpdb->get_results( $wpdb->prepare( $select_sql, $query_params ) );

		return array(
			'items' => $items ? $items : array(),
			'total' => $total,
		);
	}

	/**
	 * Count records per status.
	 *
	 * Counts include every record kind: broken images count towards the
	 * same 'broken' / 'uncertain' totals as broken links, so the admin
	 * badge and tab counts stay a single "things to fix" number.
	 * 'images_broken' / 'images_uncertain' break the image kinds out
	 * for the summary card; both are 0 when Pro's image checks are off.
	 *
	 * @return array{broken: int, uncertain: int, fixed: int, ignored: int, all: int, images_broken: int, images_uncertain: int}
	 */
	public static function get_status_counts() {
		global $wpdb;
		$table = self::get_table_name();

		$rows = $wpdb->get_results(
			"SELECT status, kind, COUNT(*) AS cnt FROM {$table} GROUP BY status, kind"
		);

		$counts = array(
			self::STATUS_BROKEN    => 0,
			self::STATUS_UNCERTAIN => 0,
			self::STATUS_FIXED     => 0,
			self::STATUS_IGNORED   => 0,
			'all'                  => 0,
			'images_broken'        => 0,
			'images_uncertain'     => 0,
		);

		if ( $rows ) {
			foreach ( $rows as $row ) {
				if ( isset( $counts[ $row->status ] ) ) {
					// Several rows per status now (one per kind): accumulate.
					$counts[ $row->status ] += (int) $row->cnt;
				}
				$counts['all'] += (int) $row->cnt;

				if ( self::is_image_kind( $row->kind ?? '' ) ) {
					if ( self::STATUS_BROKEN === $row->status ) {
						$counts['images_broken'] += (int) $row->cnt;
					} elseif ( self::STATUS_UNCERTAIN === $row->status ) {
						$counts['images_uncertain'] += (int) $row->cnt;
					}
				}
			}
		}

		return $counts;
	}

	/**
	 * Count records per kind (links vs images) within a status filter.
	 *
	 * The kind tabs show per-kind totals within the currently selected
	 * status view (e.g. with the Broken tab active, the counts are broken
	 * links / broken images), so the numbers always match the rows those
	 * tabs would show. Search is not applied to the counts, matching the
	 * status tabs. An empty $status (or 'all') counts every status. Rows
	 * whose kind is missing or unexpected fall in the links bucket.
	 *
	 * @param string $status Status to count within, or '' for all statuses.
	 * @return array{all: int, link: int, image: int}
	 */
	public static function get_kind_counts( $status = '' ) {
		global $wpdb;
		$table = self::get_table_name();

		$where  = '1=1';
		$params = array();

		$allowed_statuses = array( self::STATUS_BROKEN, self::STATUS_UNCERTAIN, self::STATUS_FIXED, self::STATUS_IGNORED );
		if ( '' !== $status && in_array( $status, $allowed_statuses, true ) ) {
			$where    = 'status = %s';
			$params[] = $status;
		}

		$sql = "SELECT (kind LIKE 'image-%') AS is_image, COUNT(*) AS cnt FROM {$table} WHERE {$where} GROUP BY is_image";
		if ( ! empty( $params ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$rows = $wpdb->get_results( $wpdb->prepare( $sql, $params ) );
		} else {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$rows = $wpdb->get_results( $sql );
		}

		$counts = array(
			'all'   => 0,
			'link'  => 0,
			'image' => 0,
		);

		if ( $rows ) {
			foreach ( $rows as $row ) {
				$cnt            = (int) $row->cnt;
				$counts['all'] += $cnt;
				if ( (int) $row->is_image ) {
					$counts['image'] += $cnt;
				} else {
					$counts['link'] += $cnt;
				}
			}
		}

		return $counts;
	}

	/**
	 * Update status of one or more link records.
	 *
	 * @param array  $ids    Array of record IDs.
	 * @param string $status New status.
	 * @return int Number of affected rows.
	 */
	public static function update_status( array $ids, $status ) {
		global $wpdb;

		$ids = array_filter( array_map( 'absint', $ids ) );
		if ( empty( $ids ) ) {
			return 0;
		}

		$allowed = array( self::STATUS_BROKEN, self::STATUS_UNCERTAIN, self::STATUS_FIXED, self::STATUS_IGNORED );
		if ( ! in_array( $status, $allowed, true ) ) {
			return 0;
		}

		$table        = self::get_table_name();
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$params       = array_merge( array( $status ), $ids );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET status = %s WHERE id IN ({$placeholders})",
				$params
			)
		);
	}

	/**
	 * Mark a link record as fixed with the new replacement URL.
	 *
	 * @param int    $id      Record ID.
	 * @param string $new_url New URL.
	 * @return bool
	 */
	public static function mark_fixed( $id, $new_url ) {
		global $wpdb;
		$table = self::get_table_name();

		$updated = $wpdb->update(
			$table,
			array(
				'status'        => self::STATUS_FIXED,
				'replaced_with' => $new_url,
				'last_checked'  => current_time( 'mysql' ),
			),
			array( 'id' => absint( $id ) ),
			array( '%s', '%s', '%s' ),
			array( '%d' )
		);

		// $wpdb->update() returns 0 when no rows changed, which is not a success:
		// it means the record did not exist.
		return ( $updated > 0 );
	}

	/**
	 * Delete records by IDs.
	 *
	 * @param array $ids Record IDs.
	 * @return int
	 */
	public static function delete_links( array $ids ) {
		global $wpdb;

		$ids = array_filter( array_map( 'absint', $ids ) );
		if ( empty( $ids ) ) {
			return 0;
		}

		$table        = self::get_table_name();
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) $wpdb->query(
			$wpdb->prepare( "DELETE FROM {$table} WHERE id IN ({$placeholders})", $ids )
		);
	}

	/**
	 * Remove records belonging to deleted posts.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function delete_by_post( $post_id ) {
		global $wpdb;
		$table = self::get_table_name();

		$wpdb->delete( $table, array( 'post_id' => absint( $post_id ) ), array( '%d' ) );
	}

	/**
	 * Remove unresolved broken records for a specific source type when that source is disabled.
	 *
	 * @param string $source_type Source type ('content', 'excerpt', 'menu').
	 */
	public static function prune_broken_by_source_type( $source_type ) {
		global $wpdb;
		$table = self::get_table_name();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$table} WHERE source_type = %s AND status IN (%s, %s)",
				sanitize_key( $source_type ),
				self::STATUS_BROKEN,
				self::STATUS_UNCERTAIN
			)
		);
	}

	/**
	 * Get confirmed-broken links that have failed on enough consecutive scans and have not been emailed yet.
	 *
	 * Only 'broken' (404/410/DNS failure) records qualify; 'uncertain' records never trigger email.
	 *
	 * @param int $limit Maximum rows to return.
	 * @return object[] Rows with post_title joined in.
	 */
	public static function get_pending_notifications( $limit = 500 ) {
		global $wpdb;

		$table     = self::get_table_name();
		$posts     = $wpdb->posts;
		$threshold = max( 1, (int) apply_filters( 'dlc_notify_after_failures', self::NOTIFY_AFTER_FAILURES ) );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT l.id, l.url, l.http_code, l.error_message, l.source_type, l.post_id, p.post_title
				FROM {$table} l
				LEFT JOIN {$posts} p ON l.post_id = p.ID
				WHERE l.status = %s AND l.notified = 0 AND l.fail_count >= %d
				ORDER BY l.id ASC
				LIMIT %d",
				self::STATUS_BROKEN,
				$threshold,
				max( 1, absint( $limit ) )
			)
		);

		return $rows ? $rows : array();
	}

	/**
	 * Flag records as already included in an email alert.
	 *
	 * @param int[] $ids Record IDs.
	 * @return int Rows updated.
	 */
	public static function mark_notified( array $ids ) {
		global $wpdb;

		$ids = array_filter( array_map( 'absint', $ids ) );
		if ( empty( $ids ) ) {
			return 0;
		}

		$table        = self::get_table_name();
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) $wpdb->query(
			$wpdb->prepare( "UPDATE {$table} SET notified = 1 WHERE id IN ({$placeholders})", $ids )
		);
	}
}
