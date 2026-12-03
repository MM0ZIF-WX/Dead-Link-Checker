<?php
/**
 * Safe URL replacement engine for Dead Link Checker & Replacer.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DLC_Replacer {

	/**
	 * Allowed values for a link's target attribute (Pro link attributes).
	 *
	 * An empty target means "leave as-is" and is never stored here.
	 */
	const ALLOWED_LINK_TARGETS = array( '_self', '_blank', '_parent', '_top' );

	/**
	 * Allowed tokens for a link's rel attribute (Pro link attributes).
	 */
	const ALLOWED_REL_TOKENS = array( 'noopener', 'noreferrer', 'nofollow', 'sponsored', 'ugc' );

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
	 * Sanitize Pro link attributes (target / rel) for a replacement.
	 *
	 * This is the server-side re-validation for the optional attributes the
	 * Pro add-on sends with a replacement. Anything not on the allowlists
	 * is dropped, never fatal: an invalid target becomes "leave as-is" and
	 * invalid rel tokens are removed. Idempotent, so it is safe to call on
	 * values that were already sanitized.
	 *
	 * The same array also carries the Pro "create a 301 redirect" request
	 * ('create_redirect' => bool). It is not an anchor attribute — it is
	 * normalized here so it travels with the replacement through to the
	 * 'dlc_after_replace_link' action — and is ignored by the anchor-tag
	 * filter and menu-item handling.
	 *
	 * @param array|string $attributes Raw attributes, e.g. array( 'target' => '_blank', 'rel' => array( 'nofollow' ), 'create_redirect' => true ).
	 * @return array Normalized attributes: array( 'target' => string, 'rel' => string[], 'create_redirect' => bool ).
	 */
	public static function sanitize_link_attributes( $attributes ) {
		$clean = array(
			'target'          => '',
			'rel'             => array(),
			'create_redirect' => false,
		);

		if ( ! is_array( $attributes ) ) {
			return $clean;
		}

		if ( isset( $attributes['target'] ) ) {
			$target = strtolower( trim( (string) $attributes['target'] ) );
			if ( in_array( $target, self::ALLOWED_LINK_TARGETS, true ) ) {
				$clean['target'] = $target;
			}
		}

		if ( isset( $attributes['rel'] ) ) {
			$rel = $attributes['rel'];
			if ( is_string( $rel ) ) {
				$rel = preg_split( '/[\s,]+/', $rel );
			}
			if ( is_array( $rel ) ) {
				foreach ( $rel as $token ) {
					$token = strtolower( trim( (string) $token ) );
					if ( '' !== $token && in_array( $token, self::ALLOWED_REL_TOKENS, true ) && ! in_array( $token, $clean['rel'], true ) ) {
						$clean['rel'][] = $token;
					}
				}
			}
		}

		$clean['create_redirect'] = ! empty( $attributes['create_redirect'] );

		return $clean;
	}

	/**
	 * Replace a broken link record with a new URL (in one post or all matching posts).
	 *
	 * @param int    $link_id     Broken link record ID.
	 * @param string $new_url     Replacement URL.
	 * @param bool   $replace_all Whether to replace across all posts containing this broken URL.
	 * @param bool   $verify_url  Whether to verify the new URL returns a healthy HTTP status before saving.
	 * @param array  $attributes  Optional link attributes (Pro): array( 'target' => string, 'rel' => string[], 'create_redirect' => bool ).
	 *                            Sanitized here; an empty target and no rel tokens mean "leave as-is".
	 *                            On a successful replacement the 'dlc_after_replace_link' action fires
	 *                            once (not once per anchor), and the result passes through the
	 *                            'dlc_replace_result' filter, so add-ons can react — e.g. Pro creates
	 *                            a 301 redirect from the old URL when 'create_redirect' is set.
	 * @return array|WP_Error Summary of replacement or WP_Error.
	 */
	public static function replace_link( $link_id, $new_url, $replace_all = false, $verify_url = false, $attributes = array() ) {
		$record = DLC_Database::get_link( $link_id );
		if ( ! $record ) {
			return new WP_Error( 'not_found', __( 'Broken link record not found.', 'dead-link-checker' ) );
		}

		$attributes = self::sanitize_link_attributes( $attributes );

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
			// Same-kind targets only: a link and an image sharing one URL
			// are separate records and are never replaced together.
			$targets = DLC_Database::get_links_by_hash( $record->url_hash, $record->kind ?? DLC_Database::KIND_LINK );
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
			$target_kind = $target->kind ?? DLC_Database::KIND_LINK;
			$is_image    = DLC_Database::is_image_kind( $target_kind );

			if ( $is_image && DLC_Database::SOURCE_MENU === $source_type ) {
				// Images never live in menus; refuse rather than guess.
				$errors[] = sprintf(
					/* translators: %d: Menu item ID */
					__( 'Image record #%d is attached to a menu item and cannot be replaced.', 'dead-link-checker' ),
					$target->post_id
				);
				continue;
			}

			if ( DLC_Database::SOURCE_MENU === $source_type ) {
				if ( ! current_user_can( 'edit_theme_options' ) && ! current_user_can( 'edit_post', $target->post_id ) ) {
					$errors[] = sprintf(
						/* translators: %d: Menu item ID */
						__( 'Permission denied to edit menu item #%d.', 'dead-link-checker' ),
						$target->post_id
					);
					continue;
				}

				$replaced = self::replace_in_menu_item( (int) $target->post_id, $clean_new_url, $attributes );
			} elseif ( $is_image ) {
				if ( ! current_user_can( 'edit_post', $target->post_id ) ) {
					$errors[] = sprintf(
						/* translators: %d: Post ID */
						__( 'Permission denied to edit post #%d.', 'dead-link-checker' ),
						$target->post_id
					);
					continue;
				}

				$replaced = self::replace_image_in_post(
					(int) $target->post_id,
					$target->url,
					$target->raw_url,
					$clean_new_url,
					$source_type,
					$target_kind
				);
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
					$source_type,
					$attributes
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

		$result = array(
			'posts_updated' => $posts_updated,
			'links_updated' => $links_updated,
			'new_url'       => $clean_new_url,
			'warnings'      => $errors,
		);

		/**
		 * Fires after a link has been successfully replaced.
		 *
		 * Fires once per replace operation, not once per anchor or per post,
		 * so "replace everywhere" still triggers a single reaction — e.g.
		 * Pro creates one 301 redirect from the old URL to the new one.
		 * Only fires when at least one post or menu item was actually
		 * updated; it does not fire when nothing matched (the record was
		 * only rescanned) or when the replacement failed.
		 *
		 * @param object $record      The broken-link record that was replaced.
		 * @param string $clean_new_url Sanitized replacement URL.
		 * @param array  $attributes  Sanitized link attributes: array( 'target' => string, 'rel' => string[], 'create_redirect' => bool ).
		 * @param array  $result      Replacement summary: array( 'posts_updated' => int, 'links_updated' => int, 'new_url' => string, 'warnings' => string[] ).
		 */
		do_action( 'dlc_after_replace_link', $record, $clean_new_url, $attributes, $result );

		/**
		 * Filters the replacement result before it is returned.
		 *
		 * Lets add-ons append notes to the result — e.g. Pro adds whether a
		 * 301 redirect was created, or why one was refused. Callbacks must
		 * return the (possibly extended) result array.
		 *
		 * @param array  $result      Replacement summary (see 'dlc_after_replace_link').
		 * @param object $record      The broken-link record that was replaced.
		 * @param string $clean_new_url Sanitized replacement URL.
		 * @param array  $attributes  Sanitized link attributes (see 'dlc_after_replace_link').
		 */
		$result = apply_filters( 'dlc_replace_result', $result, $record, $clean_new_url, $attributes );

		return $result;
	}

	/**
	 * Replace matching href attributes inside a single post's content or excerpt.
	 *
	 * @param int    $post_id     Post ID.
	 * @param string $target_url  Resolved broken URL.
	 * @param string $raw_url     Original raw href attribute found during scan.
	 * @param string $new_url     Sanitized replacement URL.
	 * @param string $source_type Source type ('content' or 'excerpt').
	 * @param array  $attributes  Optional link attributes (Pro); sanitized here, see sanitize_link_attributes().
	 * @return int|WP_Error Number of anchor hrefs updated, or WP_Error.
	 */
	public static function replace_in_post( $post_id, $target_url, $raw_url, $new_url, $source_type = DLC_Database::SOURCE_CONTENT, $attributes = array() ) {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return new WP_Error( 'post_not_found', __( 'Source post no longer exists.', 'dead-link-checker' ) );
		}

		$attributes = self::sanitize_link_attributes( $attributes );

		$field     = ( DLC_Database::SOURCE_EXCERPT === $source_type ) ? 'post_excerpt' : 'post_content';
		$html      = (string) $post->$field;
		$permalink = get_permalink( $post );
		$count     = 0;

		$updated_html = self::replace_hrefs_in_html( $html, $target_url, $raw_url, $new_url, $permalink, $count, $post_id, $source_type, $attributes );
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
	 * Replace a broken image URL inside a single post's content or excerpt.
	 *
	 * The actual tag surgery lives in an add-on (Dead Link Checker Pro):
	 * the free plugin knows where an image URL lives, but only Pro finds
	 * broken images, so only Pro replaces them. The filter receives the
	 * full HTML and returns array( 'html' => updated HTML, 'count' => number
	 * of image URLs replaced ), or null when no add-on handles it — in
	 * which case nothing is replaced and the caller rescans the post.
	 * Target/rel attributes and 301 redirects never apply to images.
	 *
	 * @param int    $post_id     Post ID.
	 * @param string $target_url  Resolved broken image URL.
	 * @param string $raw_url     Original raw image URL as found during scan.
	 * @param string $new_url     Sanitized replacement URL.
	 * @param string $source_type Source type ('content' or 'excerpt').
	 * @param string $image_kind  Image kind ('image-src', 'image-srcset', 'image-background').
	 * @return int|WP_Error Number of image URLs updated, or WP_Error.
	 */
	public static function replace_image_in_post( $post_id, $target_url, $raw_url, $new_url, $source_type = DLC_Database::SOURCE_CONTENT, $image_kind = DLC_Database::KIND_IMAGE_SRC ) {
		$post = get_post( $post_id );
		if ( ! $post ) {
			return new WP_Error( 'post_not_found', __( 'Source post no longer exists.', 'dead-link-checker' ) );
		}

		$field     = ( DLC_Database::SOURCE_EXCERPT === $source_type ) ? 'post_excerpt' : 'post_content';
		$html      = (string) $post->$field;
		$permalink = get_permalink( $post );

		/**
		 * Filter a post's HTML to replace one broken image URL.
		 *
		 * Callbacks must return array( 'html' => string, 'count' => int )
		 * with the updated HTML and how many image URLs were replaced, or
		 * return the input unchanged (null) when they cannot handle it.
		 * The replacement must be per-occurrence and quote-aware — swap
		 * only the matching URL (the src value, the one srcset entry, or
		 * the one background-image url()) and leave the rest of the tag
		 * or style attribute untouched. Never a blind global string
		 * replace: the same URL may appear elsewhere in the post as a
		 * link or plain text.
		 *
		 * @param null|array $replaced    Null by default; callbacks return array( 'html' => string, 'count' => int ).
		 * @param string $html        Source HTML.
		 * @param string $target_url  Resolved broken image URL.
		 * @param string $raw_url     Original raw image URL as found during scan.
		 * @param string $new_url     Sanitized replacement URL.
		 * @param string $permalink   Base permalink for resolving relative URLs.
		 * @param string $image_kind  Image kind ('image-src', 'image-srcset', 'image-background').
		 * @param int    $post_id     Post the HTML belongs to.
		 * @param string $source_type Source type ('content' or 'excerpt').
		 */
		$replaced = apply_filters( 'dlc_replace_image_urls', null, $html, $target_url, $raw_url, $new_url, $permalink, $image_kind, $post_id, $source_type );

		if ( ! is_array( $replaced ) || ! isset( $replaced['html'], $replaced['count'] ) ) {
			return 0;
		}

		$count = (int) $replaced['count'];
		if ( 0 === $count ) {
			return 0;
		}

		$result = wp_update_post(
			wp_slash(
				array(
					'ID'   => $post_id,
					$field => (string) $replaced['html'],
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
	 * The regex captures the FULL opening <a ...> tag, not just the href:
	 * group 1 is everything up to the href value, group 2 the quote, group 3
	 * the href value, and group 4 the rest of the tag up to and including
	 * ">". Group 4 is quote-aware — a ">" inside a quoted attribute value
	 * (e.g. title="a > b") does not end the tag early. Group 4 is optional
	 * so a truncated tag without ">" still matches, exactly as before.
	 *
	 * For every anchor whose href is replaced, the rebuilt tag is passed
	 * through the 'dlc_replace_anchor_tag' filter so an add-on (e.g. Dead
	 * Link Checker Pro) can adjust the tag's other attributes, such as
	 * target and rel. With no callbacks on that filter the output is
	 * byte-identical to swapping the href alone. Callbacks MUST return a
	 * complete opening <a ...> tag, and MUST return the tag unchanged when
	 * they cannot parse it safely.
	 *
	 * @param string $html        Source HTML.
	 * @param string $target_url  Resolved broken URL.
	 * @param string $raw_url     Original raw href attribute.
	 * @param string $new_url     Sanitized replacement URL.
	 * @param string $permalink   Base permalink for resolving relative URLs.
	 * @param int    $count       Output replacement count.
	 * @param int    $post_id     Post the HTML belongs to (filter context, 0 if unknown).
	 * @param string $source_type Source type ('content' or 'excerpt'; filter context).
	 * @param array  $attributes  Sanitized link attributes for the filter context (Pro).
	 * @return string|WP_Error Updated HTML or WP_Error on regex failure.
	 */
	private static function replace_hrefs_in_html( $html, $target_url, $raw_url, $new_url, $permalink, &$count, $post_id = 0, $source_type = '', $attributes = array() ) {
		$count   = 0;
		$updated = preg_replace_callback(
			'/(<a\b[^>]*?\bhref\s*=\s*)(["\'])(.*?)\2((?:[^>"\']|"[^"]*"|\'[^\']*\')*>)?/is',
			static function ( $matches ) use ( $target_url, $raw_url, $new_url, $permalink, $post_id, $source_type, $attributes, &$count ) {
				$prefix        = $matches[1];
				$quote         = $matches[2];
				$found_raw     = $matches[3];
				$rest_of_tag   = $matches[4] ?? '';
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

				// Rebuild the whole opening tag with the new href, then let
				// add-ons adjust its other attributes. With no callbacks on
				// the filter this is exactly the old output: prefix + new
				// href + the untouched rest of the tag.
				$tag = $prefix . $quote . esc_attr( $new_url ) . $quote . $rest_of_tag;

				/**
				 * Filter the rebuilt opening anchor tag for a replaced link.
				 *
				 * @param string $tag         Full opening <a ...> tag, href already swapped to the new URL.
				 * @param string $target_url  Old (broken) URL, resolved.
				 * @param string $new_url     Replacement URL.
				 * @param int    $post_id     Post the anchor lives in (0 if unknown).
				 * @param string $source_type Source type ('content' or 'excerpt').
				 * @param array  $attributes  Sanitized link attributes: array( 'target' => string, 'rel' => string[] ).
				 */
				return apply_filters( 'dlc_replace_anchor_tag', $tag, $target_url, $new_url, $post_id, $source_type, $attributes );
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
	 * @param array  $attributes  Optional link attributes (Pro); sanitized here, see sanitize_link_attributes().
	 * @return int|WP_Error 1 on success or WP_Error.
	 */
	public static function replace_in_menu_item( $menu_item_id, $new_url, $attributes = array() ) {
		$post = get_post( $menu_item_id );
		if ( ! $post || 'nav_menu_item' !== $post->post_type ) {
			return new WP_Error( 'menu_item_not_found', __( 'Navigation menu item no longer exists.', 'dead-link-checker' ) );
		}

		$attributes = self::sanitize_link_attributes( $attributes );

		update_post_meta( $menu_item_id, '_menu_item_type', 'custom' );
		update_post_meta( $menu_item_id, '_menu_item_object', 'custom' );
		update_post_meta( $menu_item_id, '_menu_item_object_id', $menu_item_id );
		update_post_meta( $menu_item_id, '_menu_item_url', $new_url );

		/**
		 * Fires after a menu item's URL has been replaced.
		 *
		 * Menu items have no HTML tag to filter, so add-ons (e.g. Dead Link
		 * Checker Pro) use this action to set the item's other link fields,
		 * such as _menu_item_target and _menu_item_xfn, from $attributes.
		 * An empty target and no rel tokens mean "leave as-is".
		 *
		 * @param int    $menu_item_id Menu item post ID.
		 * @param string $new_url      Replacement URL.
		 * @param array  $attributes   Sanitized link attributes: array( 'target' => string, 'rel' => string[] ).
		 */
		do_action( 'dlc_after_replace_menu_item', $menu_item_id, $new_url, $attributes );

		clean_post_cache( $menu_item_id );

		return 1;
	}
}
