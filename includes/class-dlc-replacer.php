<?php
/**
 * Safe URL replacement engine for Dead Link Checker & Replacer.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DLC_Replacer {

	/**
	 * Validate and sanitize a replacement URL.
	 *
	 * @param string $url Raw user-supplied URL.
	 * @return string|WP_Error Sanitized URL or error.
	 */
	public static function validate_new_url( $url ) {
		$url = trim( (string) $url );
		if ( '' === $url ) {
			return new WP_Error( 'empty_url', __( 'Please enter a new URL.', 'dead-link-checker' ) );
		}

		// Allow root-relative URLs or full HTTP(S) URLs.
		if ( 0 === strpos( $url, '/' ) && 0 !== strpos( $url, '//' ) ) {
			$sanitized = esc_url_raw( $url );
			if ( '' === $sanitized ) {
				return new WP_Error( 'invalid_url', __( 'The provided relative URL is not valid.', 'dead-link-checker' ) );
			}
			return $sanitized;
		}

		if ( ! preg_match( '/^https?:\/\//i', $url ) ) {
			return new WP_Error( 'invalid_scheme', __( 'Please enter a valid URL starting with http://, https://, or /.', 'dead-link-checker' ) );
		}

		$sanitized = esc_url_raw( $url, array( 'http', 'https' ) );
		if ( '' === $sanitized || ! wp_http_validate_url( $sanitized ) ) {
			return new WP_Error( 'invalid_url', __( 'The entered URL does not appear to be valid.', 'dead-link-checker' ) );
		}

		return $sanitized;
	}

	/**
	 * Replace a broken link record with a new URL (in one post or all matching posts).
	 *
	 * @param int    $link_id     Broken link record ID.
	 * @param string $new_url     Replacement URL.
	 * @param bool   $replace_all Whether to replace across all posts containing this broken URL.
	 * @param bool   $verify_url  Whether to verify the new URL returns a healthy HTTP status before saving.
	 * @return array|WP_Error Summary of replacement or WP_Error.
	 */
	public static function replace_link( $link_id, $new_url, $replace_all = false, $verify_url = false ) {
		$record = DLC_Database::get_link( $link_id );
		if ( ! $record ) {
			return new WP_Error( 'not_found', __( 'Broken link record not found.', 'dead-link-checker' ) );
		}

		$clean_new_url = self::validate_new_url( $new_url );
		if ( is_wp_error( $clean_new_url ) ) {
			return $clean_new_url;
		}

		if ( $verify_url ) {
			$resolved_check = DLC_Scanner::normalize_and_resolve_url( $clean_new_url, home_url( '/' ) );
			if ( $resolved_check ) {
				$settings = DLC_Plugin::get_settings();

				// Always a live request: a cached result must never approve a replacement URL.
				$check = DLC_Scanner::check_url( $resolved_check, (int) $settings['timeout'], true );

				// Only block on a confirmed-dead URL. A 403/429/timeout is inconclusive (the site may just
				// be blocking automated checks), so the replacement is allowed.
				if ( DLC_Scanner::STATE_BROKEN === $check['state'] ) {
					return new WP_Error(
						'new_url_broken',
						sprintf(
							/* translators: 1: HTTP code or error message */
							__( 'The new URL appears unreachable (%s). Uncheck "Verify new URL" to force saving anyway.', 'dead-link-checker' ),
							$check['http_code'] ? 'HTTP ' . $check['http_code'] : $check['error_message']
						)
					);
				}
			}
		}

		if ( $replace_all ) {
			$targets = DLC_Database::get_links_by_hash( $record->url_hash );
			// "Replace everywhere" only rewrites confirmed-broken links. Links the
			// user deliberately ignored, or that are only "needs review", are left alone.
			$targets = array_values(
				array_filter(
					$targets,
					static function ( $target ) {
						return DLC_Database::STATUS_BROKEN === ( $target->status ?? '' );
					}
				)
			);
			if ( empty( $targets ) ) {
				$targets = array( $record );
			}
		} else {
			$targets = array( $record );
		}

		$posts_updated = 0;
		$links_updated = 0;
		$errors        = array();

		foreach ( $targets as $target ) {
			$source_type = $target->source_type ?? DLC_Database::SOURCE_CONTENT;

			if ( DLC_Database::SOURCE_MENU === $source_type ) {
				if ( ! current_user_can( 'edit_theme_options' ) && ! current_user_can( 'edit_post', $target->post_id ) ) {
					$errors[] = sprintf(
						/* translators: %d: Menu item ID */
						__( 'Permission denied to edit menu item #%d.', 'dead-link-checker' ),
						$target->post_id
					);
					continue;
				}

				$replaced = self::replace_in_menu_item( (int) $target->post_id, $clean_new_url );
			} else {
				if ( ! current_user_can( 'edit_post', $target->post_id ) ) {
					$errors[] = sprintf(
						/* translators: %d: Post ID */
						__( 'Permission denied to edit post #%d.', 'dead-link-checker' ),
						$target->post_id
					);
					continue;
				}

				$replaced = self::replace_in_post(
					(int) $target->post_id,
					$target->url,
					$target->raw_url,
					$clean_new_url,
					$source_type
				);
			}

			if ( is_wp_error( $replaced ) ) {
				$errors[] = $replaced->get_error_message();
				continue;
			}

			if ( $replaced > 0 ) {
				++$posts_updated;
				$links_updated += $replaced;
				DLC_Database::mark_fixed( $target->id, $clean_new_url );
			} else {
				// Link may have already been manually changed in source.
				if ( DLC_Database::SOURCE_MENU === $source_type ) {
					DLC_Scanner::scan_menu_item( $target->post_id );
				} else {
					DLC_Scanner::scan_post( $target->post_id );
				}
			}
		}

		if ( 0 === $posts_updated && ! empty( $errors ) ) {
			return new WP_Error( 'replace_failed', implode( ' ', $errors ) );
		}

		if ( 0 === $posts_updated ) {
			// Nothing matched in the post content (the link may already have been
			// changed by hand). Say so plainly instead of reporting a silent success:
			// the record was rescanned above, so the list is still accurate.
			return array(
				'posts_updated' => 0,
				'links_updated' => 0,
				'new_url'       => $clean_new_url,
				'warnings'      => array(
					__( 'No matching link was found in the post content — it may already have been changed manually. The record was rechecked instead.', 'dead-link-checker' ),
				),
			);
		}

		return array(
			'posts_updated' => $posts_updated,
			'links_updated' => $links_updated,
			'new_url'       => $clean_new_url,
			'warnings'      => $errors,
		);
	}

	/**
	 * Replace matching href attributes inside a single post's content or excerpt.
	 *
	 * @param int    $post_id     Post ID.
	 * @param string $target_url  Resolved broken URL.
	 * @param string $raw_url     Original raw href attribute found during scan.
	 * @param string $new_url     Sanitized replacement URL.
	 * @param string $source_type Source type ('content' or 'excerpt').
	 * @return int|WP_Error Number of anchor hrefs updated, or WP_Error.
	 */
	public static function replace_in_post( $post_id, $target_url, $raw_url, $new_url, $source_type = DLC_Database::SOURCE_CONTENT ) {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return new WP_Error( 'post_not_found', __( 'Source post no longer exists.', 'dead-link-checker' ) );
		}

		$field     = ( DLC_Database::SOURCE_EXCERPT === $source_type ) ? 'post_excerpt' : 'post_content';
		$html      = (string) $post->$field;
		$permalink = get_permalink( $post );
		$count     = 0;

		$updated_html = self::replace_hrefs_in_html( $html, $target_url, $raw_url, $new_url, $permalink, $count );
		if ( is_wp_error( $updated_html ) ) {
			return $updated_html;
		}

		if ( 0 === $count ) {
			return 0;
		}

		$result = wp_update_post(
			wp_slash(
				array(
					'ID'   => $post_id,
					$field => $updated_html,
				)
			),
			true
		);

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return $count;
	}

	/**
	 * Replace matching href attributes inside an HTML string.
	 *
	 * @param string $html       Source HTML.
	 * @param string $target_url Resolved broken URL.
	 * @param string $raw_url    Original raw href attribute.
	 * @param string $new_url    Sanitized replacement URL.
	 * @param string $permalink  Base permalink for resolving relative URLs.
	 * @param int    $count      Output replacement count.
	 * @return string|WP_Error Updated HTML or WP_Error on regex failure.
	 */
	private static function replace_hrefs_in_html( $html, $target_url, $raw_url, $new_url, $permalink, &$count ) {
		$count   = 0;
		$updated = preg_replace_callback(
			'/(<a\b[^>]*?\bhref\s*=\s*)(["\'])(.*?)\2/is',
			static function ( $matches ) use ( $target_url, $raw_url, $new_url, $permalink, &$count ) {
				$prefix        = $matches[1];
				$quote         = $matches[2];
				$found_raw     = $matches[3];
				$decoded_found = html_entity_decode( trim( $found_raw ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
				$decoded_raw   = html_entity_decode( trim( $raw_url ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );

				$is_match = ( $decoded_found === $decoded_raw );
				if ( ! $is_match ) {
					$resolved_found = DLC_Scanner::normalize_and_resolve_url( $decoded_found, $permalink );
					if ( $resolved_found && $resolved_found === $target_url ) {
						$is_match = true;
					}
				}

				if ( ! $is_match ) {
					return $matches[0];
				}

				++$count;
				return $prefix . $quote . esc_attr( $new_url ) . $quote;
			},
			$html
		);

		if ( null === $updated ) {
			return new WP_Error( 'regex_error', __( 'Failed to parse post content for replacement.', 'dead-link-checker' ) );
		}

		return $updated;
	}

	/**
	 * Replace the URL on a WordPress navigation menu item.
	 *
	 * @param int    $menu_item_id Menu item post ID.
	 * @param string $new_url      Sanitized replacement URL.
	 * @return int|WP_Error 1 on success or WP_Error.
	 */
	public static function replace_in_menu_item( $menu_item_id, $new_url ) {
		$post = get_post( $menu_item_id );
		if ( ! $post || 'nav_menu_item' !== $post->post_type ) {
			return new WP_Error( 'menu_item_not_found', __( 'Navigation menu item no longer exists.', 'dead-link-checker' ) );
		}

		update_post_meta( $menu_item_id, '_menu_item_type', 'custom' );
		update_post_meta( $menu_item_id, '_menu_item_object', 'custom' );
		update_post_meta( $menu_item_id, '_menu_item_object_id', $menu_item_id );
		update_post_meta( $menu_item_id, '_menu_item_url', $new_url );

		clean_post_cache( $menu_item_id );

		return 1;
	}
}
