<?php
/**
 * Link extraction and HTTP status checking for Dead Link Checker & Replacer.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DLC_Scanner {

	/**
	 * In-memory URL check cache for the current request/batch.
	 *
	 * @var array<string, array>
	 */
	private static $url_cache = array();

	/**
	 * Get all published post IDs matching configured post types.
	 *
	 * @return int[]
	 */
	public static function get_scannable_post_ids() {
		$settings   = DLC_Plugin::get_settings();
		$post_types = ! empty( $settings['post_types'] ) ? (array) $settings['post_types'] : array( 'post', 'page' );
		$post_types = array_values( array_filter( array_map( 'sanitize_key', $post_types ) ) );

		if ( empty( $post_types ) ) {
			return array();
		}

		$query = new WP_Query(
			array(
				'post_type'              => $post_types,
				'post_status'            => 'publish',
				'posts_per_page'         => -1,
				'fields'                 => 'ids',
				'orderby'                => 'ID',
				'order'                  => 'ASC',
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);

		return array_map( 'absint', $query->posts );
	}

	/**
	 * Get all published menu item IDs across all registered WordPress navigation menus.
	 *
	 * @return int[]
	 */
	public static function get_scannable_menu_item_ids() {
		$settings = DLC_Plugin::get_settings();
		if ( empty( $settings['scan_menus'] ) ) {
			return array();
		}

		$menus = wp_get_nav_menus();
		if ( empty( $menus ) || is_wp_error( $menus ) ) {
			return array();
		}

		$ids = array();
		foreach ( $menus as $menu ) {
			$items = wp_get_nav_menu_items( $menu->term_id, array( 'post_status' => 'publish' ) );
			if ( empty( $items ) || is_wp_error( $items ) ) {
				continue;
			}

			foreach ( $items as $item ) {
				$item_id         = absint( $item->ID );
				$ids[ $item_id ] = $item_id;
			}
		}

		return array_values( $ids );
	}

	/**
	 * Get combined list of scannable targets (posts + navigation menu items).
	 *
	 * @return array<int, array{type: string, id: int}>
	 */
	public static function get_scannable_targets() {
		$targets = array();

		foreach ( self::get_scannable_post_ids() as $post_id ) {
			$targets[] = array(
				'type' => 'post',
				'id'   => $post_id,
			);
		}

		foreach ( self::get_scannable_menu_item_ids() as $menu_item_id ) {
			$targets[] = array(
				'type' => 'menu_item',
				'id'   => $menu_item_id,
			);
		}

		return $targets;
	}

	/**
	 * Run a batch of targets starting at $offset.
	 *
	 * @param int   $offset     Zero-based target offset.
	 * @param int   $batch_size Number of targets to scan in this batch.
	 * @param array $state      Optional cumulative scan state.
	 * @return array Updated scan state and progress info.
	 */
	public static function run_batch( $offset = 0, $batch_size = 10, array $state = array() ) {
		$targets = self::get_scannable_targets();
		$total   = count( $targets );
		$offset  = max( 0, absint( $offset ) );
		$batch   = array_slice( $targets, $offset, max( 1, absint( $batch_size ) ) );

		$links_checked = absint( $state['links_checked'] ?? 0 );
		$broken_found  = absint( $state['broken_found'] ?? 0 );

		foreach ( $batch as $target ) {
			if ( 'menu_item' === $target['type'] ) {
				$result = self::scan_menu_item( $target['id'] );
			} else {
				$result = self::scan_post( $target['id'] );
			}

			$links_checked += $result['checked'];
			$broken_found  += $result['broken'];
		}

		$next_offset = $offset + count( $batch );
		$completed   = ( $next_offset >= $total );

		if ( $completed ) {
			$settings = DLC_Plugin::get_settings();
			if ( empty( $settings['scan_excerpts'] ) ) {
				DLC_Database::prune_broken_by_source_type( DLC_Database::SOURCE_EXCERPT );
			}
			if ( empty( $settings['scan_menus'] ) ) {
				DLC_Database::prune_broken_by_source_type( DLC_Database::SOURCE_MENU );
			}

			$counts = DLC_Database::get_status_counts();
			update_option(
				'dlc_last_scan_stats',
				array(
					'last_scan_at'  => current_time( 'mysql' ),
					'posts_scanned' => $total,
					'links_checked' => $links_checked,
					'broken_found'  => $counts[ DLC_Database::STATUS_BROKEN ],
				)
			);
		}

		return array(
			'total_posts'   => $total,
			'processed'     => $next_offset,
			'next_offset'   => $next_offset,
			'completed'     => $completed,
			'links_checked' => $links_checked,
			'broken_found'  => $broken_found,
		);
	}

	/**
	 * Scan a single post (content and optionally excerpt) for dead links.
	 *
	 * @param int $post_id Post ID.
	 * @return array{checked: int, broken: int}
	 */
	public static function scan_post( $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post || 'publish' !== $post->post_status ) {
			return array(
				'checked' => 0,
				'broken'  => 0,
			);
		}

		$settings  = DLC_Plugin::get_settings();
		$permalink = get_permalink( $post );

		$content_result = self::scan_html_fragment(
			$post_id,
			$post->post_content,
			$permalink,
			DLC_Database::SOURCE_CONTENT,
			$settings
		);

		$checked = $content_result['checked'];
		$broken  = $content_result['broken'];

		if ( ! empty( $settings['scan_excerpts'] ) ) {
			$excerpt_result = self::scan_html_fragment(
				$post_id,
				$post->post_excerpt,
				$permalink,
				DLC_Database::SOURCE_EXCERPT,
				$settings
			);
			$checked       += $excerpt_result['checked'];
			$broken        += $excerpt_result['broken'];
		} else {
			DLC_Database::prune_resolved_for_post( $post_id, array(), DLC_Database::SOURCE_EXCERPT );
		}

		return array(
			'checked' => $checked,
			'broken'  => $broken,
		);
	}

	/**
	 * Scan an HTML fragment (post content or excerpt) and record broken links.
	 *
	 * @param int    $post_id     Post ID.
	 * @param string $html        HTML fragment.
	 * @param string $base_url    Permalink for resolving relative links.
	 * @param string $source_type Source type constant.
	 * @param array  $settings    Plugin settings.
	 * @return array{checked: int, broken: int}
	 */
	private static function scan_html_fragment( $post_id, $html, $base_url, $source_type, array $settings ) {
		$check_internal  = ! empty( $settings['check_internal'] );
		$check_external  = ! empty( $settings['check_external'] );
		$ignored_domains = $settings['ignored_domains'] ?? array();
		$site_host       = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );

		$links               = self::extract_links( $html, $base_url );
		$checked             = 0;
		$broken              = 0;
		$still_broken_hashes = array();

		foreach ( $links as $link ) {
			$resolved_url = $link['url'];
			if ( self::is_domain_ignored( $resolved_url, $ignored_domains ) ) {
				continue;
			}

			$link_host   = strtolower( (string) wp_parse_url( $resolved_url, PHP_URL_HOST ) );
			$is_internal = ( $link_host === $site_host );

			if ( $is_internal && ! $check_internal ) {
				continue;
			}
			if ( ! $is_internal && ! $check_external ) {
				continue;
			}

			++$checked;
			$status = self::check_url( $resolved_url, (int) $settings['timeout'] );

			if ( $status['is_broken'] ) {
				++$broken;
				$still_broken_hashes[] = md5( $resolved_url );

				DLC_Database::upsert_broken_link(
					array(
						'post_id'       => $post_id,
						'source_type'   => $source_type,
						'url'           => $resolved_url,
						'raw_url'       => $link['raw_url'],
						'anchor_text'   => $link['anchor_text'],
						'http_code'     => $status['http_code'],
						'error_message' => $status['error_message'],
					)
				);
			}
		}

		DLC_Database::prune_resolved_for_post( $post_id, array_unique( $still_broken_hashes ), $source_type );

		return array(
			'checked' => $checked,
			'broken'  => $broken,
		);
	}

	/**
	 * Scan a single WordPress navigation menu item for dead links.
	 *
	 * @param int $menu_item_id Menu item post ID.
	 * @return array{checked: int, broken: int}
	 */
	public static function scan_menu_item( $menu_item_id ) {
		$post = get_post( $menu_item_id );
		if ( ! $post || 'nav_menu_item' !== $post->post_type || 'publish' !== $post->post_status ) {
			return array(
				'checked' => 0,
				'broken'  => 0,
			);
		}

		$item     = wp_setup_nav_menu_item( $post );
		$raw_url  = trim( (string) ( $item->url ?? '' ) );
		$resolved = self::normalize_and_resolve_url( $raw_url, home_url( '/' ) );

		if ( ! $resolved ) {
			DLC_Database::prune_resolved_for_post( $menu_item_id, array(), DLC_Database::SOURCE_MENU );
			return array(
				'checked' => 0,
				'broken'  => 0,
			);
		}

		$settings        = DLC_Plugin::get_settings();
		$ignored_domains = $settings['ignored_domains'] ?? array();
		if ( self::is_domain_ignored( $resolved, $ignored_domains ) ) {
			DLC_Database::prune_resolved_for_post( $menu_item_id, array(), DLC_Database::SOURCE_MENU );
			return array(
				'checked' => 0,
				'broken'  => 0,
			);
		}

		$site_host   = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$link_host   = strtolower( (string) wp_parse_url( $resolved, PHP_URL_HOST ) );
		$is_internal = ( $link_host === $site_host );

		if ( ( $is_internal && empty( $settings['check_internal'] ) ) || ( ! $is_internal && empty( $settings['check_external'] ) ) ) {
			DLC_Database::prune_resolved_for_post( $menu_item_id, array(), DLC_Database::SOURCE_MENU );
			return array(
				'checked' => 0,
				'broken'  => 0,
			);
		}

		$status              = self::check_url( $resolved, (int) $settings['timeout'] );
		$still_broken_hashes = array();
		$broken              = 0;

		if ( $status['is_broken'] ) {
			$broken                = 1;
			$still_broken_hashes[] = md5( $resolved );

			DLC_Database::upsert_broken_link(
				array(
					'post_id'       => $menu_item_id,
					'source_type'   => DLC_Database::SOURCE_MENU,
					'url'           => $resolved,
					'raw_url'       => $raw_url,
					'anchor_text'   => wp_strip_all_tags( (string) ( $item->title ?? '' ) ),
					'http_code'     => $status['http_code'],
					'error_message' => $status['error_message'],
				)
			);
		}

		DLC_Database::prune_resolved_for_post( $menu_item_id, $still_broken_hashes, DLC_Database::SOURCE_MENU );

		return array(
			'checked' => 1,
			'broken'  => $broken,
		);
	}

	/**
	 * Check whether a URL's host matches the Domain Ignore List.
	 *
	 * @param string $url             URL to test.
	 * @param array  $ignored_domains Optional list of domain patterns; defaults to saved settings.
	 * @return bool
	 */
	public static function is_domain_ignored( $url, array $ignored_domains = array() ) {
		if ( empty( $ignored_domains ) ) {
			$settings        = DLC_Plugin::get_settings();
			$ignored_domains = $settings['ignored_domains'] ?? array();
		}

		if ( empty( $ignored_domains ) ) {
			return false;
		}

		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		if ( '' === $host ) {
			return false;
		}

		foreach ( $ignored_domains as $pattern ) {
			$pattern = strtolower( trim( (string) $pattern ) );
			if ( '' === $pattern ) {
				continue;
			}

			$base = ( 0 === strpos( $pattern, '*.' ) ) ? substr( $pattern, 2 ) : $pattern;
			if ( $host === $base || substr( $host, -strlen( '.' . $base ) ) === '.' . $base ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Extract HTTP/HTTPS anchor links from post HTML content.
	 *
	 * @param string $content  Post HTML content.
	 * @param string $base_url Base permalink for resolving relative URLs.
	 * @return array<int, array{url: string, raw_url: string, anchor_text: string}>
	 */
	public static function extract_links( $content, $base_url = '' ) {
		if ( empty( $content ) || false === stripos( $content, '<a' ) ) {
			return array();
		}

		$found = array();
		$seen  = array();

		if ( class_exists( 'DOMDocument' ) ) {
			$prev_errors = libxml_use_internal_errors( true );
			$dom         = new DOMDocument();
			$wrapped     = '<!DOCTYPE html><html><head><meta http-equiv="Content-Type" content="text/html; charset=utf-8"></head><body>' . $content . '</body></html>';

			$dom->loadHTML( $wrapped, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD );
			libxml_clear_errors();
			libxml_use_internal_errors( $prev_errors );

			$anchors = $dom->getElementsByTagName( 'a' );
			foreach ( $anchors as $anchor ) {
				$raw_href = trim( (string) $anchor->getAttribute( 'href' ) );
				$resolved = self::normalize_and_resolve_url( $raw_href, $base_url );
				if ( ! $resolved ) {
					continue;
				}

				$hash = md5( $resolved );
				if ( isset( $seen[ $hash ] ) ) {
					continue;
				}
				$seen[ $hash ] = true;

				$found[] = array(
					'url'         => $resolved,
					'raw_url'     => $raw_href,
					'anchor_text' => trim( preg_replace( '/\s+/', ' ', (string) $anchor->textContent ) ),
				);
			}

			return $found;
		}

		// Regex fallback if ext-dom is unavailable.
		if ( preg_match_all( '/<a\b[^>]*\bhref\s*=\s*(["\'])(.*?)\1[^>]*>(.*?)<\/a>/is', $content, $matches, PREG_SET_ORDER ) ) {
			foreach ( $matches as $match ) {
				$raw_href = html_entity_decode( trim( $match[2] ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
				$resolved = self::normalize_and_resolve_url( $raw_href, $base_url );
				if ( ! $resolved ) {
					continue;
				}

				$hash = md5( $resolved );
				if ( isset( $seen[ $hash ] ) ) {
					continue;
				}
				$seen[ $hash ] = true;

				$found[] = array(
					'url'         => $resolved,
					'raw_url'     => $raw_href,
					'anchor_text' => trim( wp_strip_all_tags( $match[3] ) ),
				);
			}
		}

		return $found;
	}

	/**
	 * Normalize a raw href attribute and resolve relative URLs to absolute HTTP(S) URLs.
	 *
	 * @param string $raw_href Raw href string.
	 * @param string $base_url Base post URL.
	 * @return string|false Resolved URL or false if non-checkable (mailto, tel, fragment, etc.).
	 */
	public static function normalize_and_resolve_url( $raw_href, $base_url = '' ) {
		$raw_href = trim( (string) $raw_href );
		if ( '' === $raw_href || 0 === strpos( $raw_href, '#' ) ) {
			return false;
		}

		// Skip non-HTTP schemes.
		if ( preg_match( '/^(mailto|tel|sms|javascript|data|skype|ftp):/i', $raw_href ) ) {
			return false;
		}

		$raw_href = str_replace( ' ', '%20', $raw_href );

		// Protocol-relative URLs.
		if ( 0 === strpos( $raw_href, '//' ) ) {
			$scheme   = is_ssl() ? 'https:' : 'http:';
			$raw_href = $scheme . $raw_href;
		} elseif ( ! preg_match( '/^https?:\/\//i', $raw_href ) ) {
			$home_parts = wp_parse_url( home_url( '/' ) );
			$home_origin = ( $home_parts['scheme'] ?? 'http' ) . '://' . ( $home_parts['host'] ?? '' );
			if ( ! empty( $home_parts['port'] ) ) {
				$home_origin .= ':' . $home_parts['port'];
			}

			if ( 0 === strpos( $raw_href, '/' ) ) {
				// Root-relative URLs resolve against origin (scheme://host[:port]), not subdirectory home_url().
				$raw_href = $home_origin . $raw_href;
			} elseif ( 0 === strpos( $raw_href, '?' ) ) {
				$base     = $base_url ? $base_url : home_url( '/' );
				$base     = explode( '#', explode( '?', $base, 2 )[0], 2 )[0];
				$raw_href = $base . explode( '#', $raw_href, 2 )[0];
			} else {
				$base       = $base_url ? $base_url : home_url( '/' );
				$base_parts = wp_parse_url( $base );
				$origin     = ( $base_parts['scheme'] ?? ( $home_parts['scheme'] ?? 'http' ) ) . '://' . ( $base_parts['host'] ?? ( $home_parts['host'] ?? '' ) );
				if ( ! empty( $base_parts['port'] ) ) {
					$origin .= ':' . $base_parts['port'];
				}

				$base_path = $base_parts['path'] ?? '/';
				if ( '/' !== substr( $base_path, -1 ) ) {
					$last_slash = strrpos( $base_path, '/' );
					$base_path  = ( false !== $last_slash ) ? substr( $base_path, 0, $last_slash + 1 ) : '/';
				}

				$without_fragment = explode( '#', $raw_href, 2 )[0];
				$rel_parts        = explode( '?', $without_fragment, 2 );
				$rel_path         = $rel_parts[0];
				$rel_query        = isset( $rel_parts[1] ) ? '?' . $rel_parts[1] : '';

				$resolved_path = self::resolve_dot_segments( $base_path . $rel_path );
				$raw_href      = $origin . $resolved_path . $rel_query;
			}
		}

		// Strip fragment for HTTP checking.
		$parts = wp_parse_url( $raw_href );
		if ( empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return false;
		}

		$scheme = strtolower( $parts['scheme'] );
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
			return false;
		}

		$clean = $scheme . '://' . $parts['host'];
		if ( ! empty( $parts['port'] ) ) {
			$clean .= ':' . $parts['port'];
		}
		$clean .= $parts['path'] ?? '';
		if ( isset( $parts['query'] ) && '' !== $parts['query'] ) {
			$clean .= '?' . $parts['query'];
		}

		return esc_url_raw( $clean );
	}

	/**
	 * Resolve '.' and '..' path segments per RFC 3986.
	 *
	 * @param string $path Raw combined path.
	 * @return string Normalized path starting with '/'.
	 */
	private static function resolve_dot_segments( $path ) {
		$trailing_slash = ( '/' === substr( $path, -1 ) );
		$segments       = explode( '/', $path );
		$output         = array();

		foreach ( $segments as $segment ) {
			if ( '' === $segment || '.' === $segment ) {
				continue;
			}
			if ( '..' === $segment ) {
				array_pop( $output );
				continue;
			}
			$output[] = $segment;
		}

		$resolved = '/' . implode( '/', $output );
		if ( $trailing_slash && '/' !== $resolved ) {
			$resolved .= '/';
		}

		return $resolved;
	}

	/**
	 * Check whether a URL is reachable or broken.
	 *
	 * @param string $url     Absolute HTTP(S) URL.
	 * @param int    $timeout Request timeout in seconds.
	 * @return array{is_broken: bool, http_code: int, error_message: string}
	 */
	public static function check_url( $url, $timeout = 10 ) {
		if ( isset( self::$url_cache[ $url ] ) ) {
			return self::$url_cache[ $url ];
		}

		$timeout = max( 3, min( 30, absint( $timeout ) ) );

		$request_args = apply_filters(
			'dlc_request_args',
			array(
				'timeout'     => $timeout,
				'redirection' => 10,
				'sslverify'   => apply_filters( 'dlc_sslverify', true, $url ),
				'user-agent'  => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
				'headers'     => array(
					'Accept'          => 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
					'Accept-Language' => 'en-US,en;q=0.9',
				),
			),
			$url
		);

		$response = wp_remote_head( $url, $request_args );
		$code     = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );

		// Many servers/CDNs/routers return 404, 403, or 405 to HEAD requests; always confirm any error/4xx/5xx with GET.
		if ( is_wp_error( $response ) || $code >= 400 || $code < 100 ) {
			$get_args                        = $request_args;
			$get_args['limit_response_size'] = 65536;
			$response                        = wp_remote_get( $url, $get_args );
			$code                            = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
		}

		// Fallback for internal WordPress URLs when loopback HTTP fails or hits a proxy/vhost 404.
		if ( is_wp_error( $response ) || 404 === $code ) {
			$site_host = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
			$link_host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );

			if ( $site_host && $link_host === $site_host ) {
				$matched_post_id = url_to_postid( $url );
				if ( $matched_post_id > 0 && 'publish' === get_post_status( $matched_post_id ) ) {
					$result                  = array(
						'is_broken'     => false,
						'http_code'     => 200,
						'error_message' => '',
					);
					self::$url_cache[ $url ] = $result;
					return $result;
				}
			}
		}

		if ( is_wp_error( $response ) ) {
			$result = array(
				'is_broken'     => true,
				'http_code'     => 0,
				'error_message' => $response->get_error_message(),
			);
		} elseif ( $code >= 400 || $code < 100 ) {
			$message = wp_remote_retrieve_response_message( $response );
			$result  = array(
				'is_broken'     => true,
				'http_code'     => $code,
				'error_message' => $message ? $message : sprintf( 'HTTP %d', $code ),
			);
		} else {
			$result = array(
				'is_broken'     => false,
				'http_code'     => $code,
				'error_message' => '',
			);
		}

		self::$url_cache[ $url ] = $result;
		return $result;
	}
}
