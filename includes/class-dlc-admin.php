<?php
/**
 * WordPress Admin UI and AJAX handlers for Dead Link Checker & Replacer.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class DLC_Admin {

	/**
	 * Admin page slug.
	 */
	const PAGE_SLUG = 'dead-link-checker';

	/**
	 * Initialize admin hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
		add_action( 'admin_init', array( __CLASS__, 'handle_post_actions' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( DLC_PLUGIN_FILE ), array( __CLASS__, 'add_plugin_action_links' ) );

		// AJAX endpoints.
		add_action( 'wp_ajax_dlc_run_scan_batch', array( __CLASS__, 'ajax_run_scan_batch' ) );
		add_action( 'wp_ajax_dlc_replace_url', array( __CLASS__, 'ajax_replace_url' ) );
		add_action( 'wp_ajax_dlc_recheck_link', array( __CLASS__, 'ajax_recheck_link' ) );
	}

	/**
	 * Add quick action links on the WordPress Plugins page.
	 *
	 * @param array $links Existing action links.
	 * @return array
	 */
	public static function add_plugin_action_links( array $links ) {
		$custom = array(
			'<a href="' . esc_url( admin_url( 'admin.php?page=' . self::PAGE_SLUG . '&tab=links' ) ) . '">' . esc_html__( 'View Links', 'dead-link-checker' ) . '</a>',
			'<a href="' . esc_url( admin_url( 'admin.php?page=' . self::PAGE_SLUG . '&tab=links&dlc_autostart=1' ) ) . '">' . esc_html__( 'Scan Now', 'dead-link-checker' ) . '</a>',
		);

		return array_merge( $custom, $links );
	}

	/**
	 * Register top-level admin menu with live broken count badge.
	 */
	public static function register_menu() {
		$counts     = DLC_Database::get_status_counts();
		$broken_cnt = (int) $counts[ DLC_Database::STATUS_BROKEN ];

		$menu_title = __( 'Dead Links', 'dead-link-checker' );
		if ( $broken_cnt > 0 ) {
			$menu_title .= sprintf(
				' <span class="awaiting-mod count-%1$d"><span class="pending-count">%2$s</span></span>',
				$broken_cnt,
				number_format_i18n( $broken_cnt )
			);
		}

		add_menu_page(
			__( 'Dead Link Checker', 'dead-link-checker' ),
			$menu_title,
			'manage_options',
			self::PAGE_SLUG,
			array( __CLASS__, 'render_page' ),
			'dashicons-editor-unlink',
			80
		);

		/*
		 * Register the links page as its own first submenu item explicitly.
		 * WordPress only copies the parent page into the submenu when some
		 * other add_submenu_page() call runs first (see add_submenu_page()
		 * in wp-admin/includes/plugin.php) — and only when that call's slug
		 * differs from the parent slug. Until now the submenu existed solely
		 * because the Pro add-on's Redirects submenu triggered that copy, so
		 * with Pro inactive there was no submenu at all and the whole
		 * structure depended on Pro's call running. Registering it here makes
		 * the submenu exist with or without Pro, independent of plugin load
		 * order: because menu_slug === parent_slug here, the auto-add is
		 * skipped and this call adds exactly one "Dead Links" entry; Pro's
		 * Redirects submenu then appends second, giving
		 * [Dead Links, Redirects]. The top-level link keeps pointing at the
		 * links page, since it is the first submenu item.
		 */
		add_submenu_page(
			self::PAGE_SLUG,
			__( 'Dead Link Checker', 'dead-link-checker' ),
			__( 'Dead Links', 'dead-link-checker' ),
			'manage_options',
			self::PAGE_SLUG,
			array( __CLASS__, 'render_page' )
		);
	}

	/**
	 * Enqueue admin CSS and JS on plugin page only.
	 *
	 * @param string $hook_suffix Current admin page hook.
	 */
	public static function enqueue_assets( $hook_suffix ) {
		if ( 'toplevel_page_' . self::PAGE_SLUG !== $hook_suffix ) {
			return;
		}

		wp_enqueue_style(
			'dlc-admin',
			DLC_PLUGIN_URL . 'assets/css/admin.css',
			array(),
			DLC_VERSION
		);

		wp_enqueue_script(
			'dlc-admin',
			DLC_PLUGIN_URL . 'assets/js/admin.js',
			array( 'jquery' ),
			DLC_VERSION,
			true
		);

		wp_localize_script(
			'dlc-admin',
			'dlcAdmin',
			array(
				'ajaxUrl'     => admin_url( 'admin-ajax.php' ),
				'nonce'       => wp_create_nonce( 'dlc_ajax_nonce' ),
				'linksTabUrl' => admin_url( 'admin.php?page=' . self::PAGE_SLUG . '&tab=links' ),
				'i18n'        => array(
					'scanning'        => __( 'Scanning content & menus...', 'dead-link-checker' ),
					'scanComplete'    => __( 'Scan complete! Reloading results...', 'dead-link-checker' ),
					'scanError'       => __( 'Scan failed. Please try again.', 'dead-link-checker' ),
					'saving'          => __( 'Updating...', 'dead-link-checker' ),
					'rechecking'      => __( 'Checking...', 'dead-link-checker' ),
					'emptyUrl'        => __( 'Please enter a replacement URL.', 'dead-link-checker' ),
					'replacedSuccess' => __( 'URL updated successfully.', 'dead-link-checker' ),
					'fixedBadge'      => __( 'Fixed', 'dead-link-checker' ),
					'linkWorking'     => __( 'Link is now working! Removed from broken list.', 'dead-link-checker' ),
				),
			)
		);
	}

	/**
	 * Handle non-AJAX POST form submissions (settings & bulk/row actions).
	 */
	public static function handle_post_actions() {
		if ( ! is_admin() || ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// Save settings.
		if ( isset( $_POST['dlc_save_settings'] ) ) {
			check_admin_referer( 'dlc_settings_nonce' );

			$raw_post_types = isset( $_POST['dlc_post_types'] ) ? (array) wp_unslash( $_POST['dlc_post_types'] ) : array();
			$post_types     = array_values( array_filter( array_map( 'sanitize_key', $raw_post_types ) ) );
			if ( empty( $post_types ) ) {
				$post_types = array( 'post' );
			}

			$timeout = isset( $_POST['dlc_timeout'] ) ? absint( $_POST['dlc_timeout'] ) : 10;
			$timeout = max( 3, min( 30, $timeout ) );

			$email = isset( $_POST['dlc_notify_email'] ) ? sanitize_email( wp_unslash( $_POST['dlc_notify_email'] ) ) : '';
			if ( empty( $email ) ) {
				$email = get_option( 'admin_email' );
			}

			$raw_ignored     = isset( $_POST['dlc_ignored_domains'] ) ? wp_unslash( $_POST['dlc_ignored_domains'] ) : '';
			$ignored_domains = DLC_Plugin::parse_ignored_domains( $raw_ignored );

			update_option(
				'dlc_settings',
				array(
					'post_types'      => $post_types,
					'scan_excerpts'   => ! empty( $_POST['dlc_scan_excerpts'] ) ? 1 : 0,
					'scan_menus'      => ! empty( $_POST['dlc_scan_menus'] ) ? 1 : 0,
					'timeout'         => $timeout,
					'check_internal'  => ! empty( $_POST['dlc_check_internal'] ) ? 1 : 0,
					'check_external'  => ! empty( $_POST['dlc_check_external'] ) ? 1 : 0,
					'ignored_domains' => $ignored_domains,
					'email_notify'    => ! empty( $_POST['dlc_email_notify'] ) ? 1 : 0,
					'notify_email'    => $email,
				)
			);

			DLC_Database::apply_ignored_domains( $ignored_domains );

			wp_safe_redirect(
				add_query_arg(
					array(
						'page'       => self::PAGE_SLUG,
						'tab'        => 'settings',
						'dlc_notice' => 'settings_saved',
					),
					admin_url( 'admin.php' )
				)
			);
			exit;
		}

		// Single row status/delete GET actions.
		if ( isset( $_GET['page'], $_GET['dlc_action'], $_GET['link_id'] ) && self::PAGE_SLUG === $_GET['page'] ) {
			$link_id = absint( $_GET['link_id'] );
			$action  = sanitize_key( wp_unslash( $_GET['dlc_action'] ) );

			check_admin_referer( 'dlc_row_action_' . $link_id );

			$redirect_args = array();

			if ( 'ignore' === $action ) {
				DLC_Database::update_status( array( $link_id ), DLC_Database::STATUS_IGNORED );
			} elseif ( 'restore' === $action ) {
				// "Restore" only un-ignores a link. A Fixed record must never be
				// resurrected as Broken by this action.
				$record = DLC_Database::get_link( $link_id );
				if ( $record && DLC_Database::STATUS_IGNORED === $record->status ) {
					DLC_Database::update_status( array( $link_id ), DLC_Database::STATUS_BROKEN );
				}
			} elseif ( 'delete' === $action ) {
				DLC_Database::delete_links( array( $link_id ) );
			} elseif ( 'ignore_domain' === $action ) {
				$record = DLC_Database::get_link( $link_id );
				if ( $record ) {
					$host = strtolower( (string) wp_parse_url( $record->url, PHP_URL_HOST ) );
					if ( '' !== $host ) {
						$settings                    = DLC_Plugin::get_settings();
						$domains                     = (array) $settings['ignored_domains'];
						$domains[]                   = $host;
						$settings['ignored_domains'] = DLC_Plugin::parse_ignored_domains( $domains );
						update_option( 'dlc_settings', $settings );
						DLC_Database::apply_ignored_domains( $settings['ignored_domains'] );
						$redirect_args['dlc_notice'] = 'domain_ignored';
					}
				}
			}

			$redirect_url = remove_query_arg( array( 'dlc_action', 'link_id', '_wpnonce' ) );
			if ( ! empty( $redirect_args ) ) {
				$redirect_url = add_query_arg( $redirect_args, $redirect_url );
			}

			wp_safe_redirect( $redirect_url );
			exit;
		}

		// Bulk actions.
		if ( isset( $_POST['dlc_bulk_submit'], $_POST['dlc_bulk_action'] ) ) {
			check_admin_referer( 'dlc_bulk_nonce' );

			$bulk_action = sanitize_key( wp_unslash( $_POST['dlc_bulk_action'] ) );
			$ids         = isset( $_POST['link_ids'] ) ? array_map( 'absint', (array) $_POST['link_ids'] ) : array();

			// Only a recognised action counts as done; anything else redirects
			// without a success notice.
			$allowed_bulk_actions = array( 'ignore', 'restore', 'delete', 'recheck' );
			$bulk_applied         = false;

			if ( ! empty( $ids ) && in_array( $bulk_action, $allowed_bulk_actions, true ) ) {
				if ( 'ignore' === $bulk_action ) {
					DLC_Database::update_status( $ids, DLC_Database::STATUS_IGNORED );
					$bulk_applied = true;
				} elseif ( 'restore' === $bulk_action ) {
					// Only Ignored records can be marked Broken again.
					$ignored_ids = array();
					foreach ( $ids as $id ) {
						$record = DLC_Database::get_link( $id );
						if ( $record && DLC_Database::STATUS_IGNORED === $record->status ) {
							$ignored_ids[] = $id;
						}
					}
					if ( ! empty( $ignored_ids ) ) {
						DLC_Database::update_status( $ignored_ids, DLC_Database::STATUS_BROKEN );
					}
					$bulk_applied = true;
				} elseif ( 'delete' === $bulk_action ) {
					DLC_Database::delete_links( $ids );
					$bulk_applied = true;
				} elseif ( 'recheck' === $bulk_action ) {
					foreach ( $ids as $id ) {
						self::recheck_single_record( $id );
					}
					$bulk_applied = true;
				}
			}

			$redirect_args = array( 'page' => self::PAGE_SLUG );
			if ( $bulk_applied ) {
				$redirect_args['dlc_notice'] = 'bulk_done';
			}

			wp_safe_redirect(
				add_query_arg(
					$redirect_args,
					wp_get_referer() ? wp_get_referer() : admin_url( 'admin.php?page=' . self::PAGE_SLUG )
				)
			);
			exit;
		}
	}

	/**
	 * Render main admin page.
	 */
	public static function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'dead-link-checker' ) );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$active_tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'links';
		if ( ! in_array( $active_tab, array( 'links', 'settings' ), true ) ) {
			$active_tab = 'links';
		}
		?>
		<div class="wrap dlc-wrap">
			<h1 class="wp-heading-inline">
				<span class="dashicons dashicons-editor-unlink dlc-title-icon"></span>
				<?php esc_html_e( 'Dead Link Checker & Replacer', 'dead-link-checker' ); ?>
			</h1>
			<button type="button" id="dlc-header-scan-btn" class="page-title-action dlc-scan-now-trigger">
				<span class="dashicons dashicons-update"></span>
				<?php esc_html_e( 'Scan Now', 'dead-link-checker' ); ?>
			</button>
			<hr class="wp-header-end">

			<nav class="nav-tab-wrapper dlc-nav-tabs">
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::PAGE_SLUG . '&tab=links' ) ); ?>"
					class="nav-tab <?php echo ( 'links' === $active_tab ) ? 'nav-tab-active' : ''; ?>">
					<?php esc_html_e( 'Detected Links', 'dead-link-checker' ); ?>
				</a>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . self::PAGE_SLUG . '&tab=settings' ) ); ?>"
					class="nav-tab <?php echo ( 'settings' === $active_tab ) ? 'nav-tab-active' : ''; ?>">
					<?php esc_html_e( 'Settings', 'dead-link-checker' ); ?>
				</a>
			</nav>

			<div id="dlc-scan-progress-wrap" class="dlc-progress-wrap" style="display:none;">
				<div class="dlc-progress-bar-outer">
					<div id="dlc-scan-progress-bar" class="dlc-progress-bar-inner" style="width: 0%;"></div>
				</div>
				<p id="dlc-scan-progress-text" class="dlc-progress-text"></p>
			</div>

			<?php
			self::render_admin_notices();

			if ( 'settings' === $active_tab ) {
				self::render_settings_tab();
			} else {
				self::render_links_tab();
			}

			self::render_plugin_footer();
			?>
		</div>
		<?php
	}

	/**
	 * Render the quiet footer credit shown at the bottom of both tabs.
	 *
	 * A single muted line, on this plugin's own pages only: the version (so
	 * support requests can state it), the author, and where to download it.
	 * Nothing is shown on the public site and nothing nags the user.
	 */
	private static function render_plugin_footer() {
		?>
		<p class="dlc-footer">
			<?php
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Link HTML is built from esc_url()/esc_html__() below.
			printf(
				/* translators: 1: Plugin version, 2: Author link, 3: Download link */
				esc_html__( 'Dead Link Checker & Replacer %1$s — developed by %2$s · %3$s', 'dead-link-checker' ),
				esc_html( DLC_VERSION ),
				'<a href="' . esc_url( 'https://mm0zif.radio' ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Marcus Hazel-McGown (MM0ZIF)', 'dead-link-checker' ) . '</a>',
				'<a href="' . esc_url( 'https://github.com/MM0ZIF-WX/Dead-Link-Checker' ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Free download on GitHub', 'dead-link-checker' ) . '</a>'
			);
			?>
		</p>
		<?php
	}

	/**
	 * Render feedback notices after redirects.
	 */
	private static function render_admin_notices() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( empty( $_GET['dlc_notice'] ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$notice = sanitize_key( wp_unslash( $_GET['dlc_notice'] ) );

		if ( 'settings_saved' === $notice ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Settings saved.', 'dead-link-checker' ) . '</p></div>';
		} elseif ( 'bulk_done' === $notice ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Bulk action completed.', 'dead-link-checker' ) . '</p></div>';
		} elseif ( 'domain_ignored' === $notice ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Domain added to the ignore list and matching broken links marked as ignored.', 'dead-link-checker' ) . '</p></div>';
		}
	}

	/**
	 * Render the Links dashboard tab.
	 */
	private static function render_links_tab() {
		$counts     = DLC_Database::get_status_counts();
		$last_stats = get_option( 'dlc_last_scan_stats', array() );
		$next_cron  = wp_next_scheduled( DLC_Cron::DAILY_HOOK );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$status = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : DLC_Database::STATUS_BROKEN;
		if ( ! in_array( $status, array( DLC_Database::STATUS_BROKEN, DLC_Database::STATUS_UNCERTAIN, DLC_Database::STATUS_FIXED, DLC_Database::STATUS_IGNORED, 'all' ), true ) ) {
			$status = DLC_Database::STATUS_BROKEN;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$search = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$paged = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;

		// Kind filter for the All / Links / Images tabs: 'link' for anchor
		// links, 'image' for broken images of any kind, 'all' for both.
		// Anything else falls back to 'all'.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$kind = isset( $_GET['kind'] ) ? sanitize_key( wp_unslash( $_GET['kind'] ) ) : 'all';
		if ( ! in_array( $kind, array( 'all', 'link', 'image' ), true ) ) {
			$kind = 'all';
		}

		$per_page = 20;
		$result   = DLC_Database::query_links(
			array(
				'status'   => ( 'all' === $status ) ? '' : $status,
				'search'   => $search,
				'kind'     => ( 'all' === $kind ) ? '' : $kind,
				'per_page' => $per_page,
				'paged'    => $paged,
			)
		);

		// Kind-tab counts are per-kind totals within the currently selected
		// status view, so they always match the rows the tabs would show.
		$kind_counts = DLC_Database::get_kind_counts( ( 'all' === $status ) ? '' : $status );

		$items       = $result['items'];
		$total_items = $result['total'];
		$total_pages = max( 1, (int) ceil( $total_items / $per_page ) );
		?>
		<div class="dlc-summary-card">
			<div class="dlc-summary-stats">
				<div class="dlc-stat">
					<span class="dlc-stat-label"><?php esc_html_e( 'Broken Links', 'dead-link-checker' ); ?></span>
					<strong class="dlc-stat-value <?php echo $counts['broken'] > 0 ? 'dlc-text-danger' : 'dlc-text-ok'; ?>">
						<?php echo esc_html( number_format_i18n( $counts['broken'] ) ); ?>
					</strong>
				</div>
				<div class="dlc-stat">
					<span class="dlc-stat-label"><?php esc_html_e( 'Needs Review', 'dead-link-checker' ); ?></span>
					<strong class="dlc-stat-value">
						<?php echo esc_html( number_format_i18n( $counts[ DLC_Database::STATUS_UNCERTAIN ] ) ); ?>
					</strong>
				</div>
				<?php if ( ( $counts['images_broken'] + $counts['images_uncertain'] ) > 0 ) : ?>
					<div class="dlc-stat">
						<span class="dlc-stat-label"><?php esc_html_e( 'Broken Images', 'dead-link-checker' ); ?></span>
						<strong class="dlc-stat-value">
							<?php echo esc_html( number_format_i18n( $counts['images_broken'] + $counts['images_uncertain'] ) ); ?>
						</strong>
					</div>
				<?php endif; ?>
				<div class="dlc-stat">
					<span class="dlc-stat-label"><?php esc_html_e( 'Last Scan', 'dead-link-checker' ); ?></span>
					<strong class="dlc-stat-value">
						<?php
						if ( ! empty( $last_stats['last_scan_at'] ) ) {
							echo esc_html(
								mysql2date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $last_stats['last_scan_at'] )
							);
						} else {
							esc_html_e( 'Never', 'dead-link-checker' );
						}
						?>
					</strong>
				</div>
				<div class="dlc-stat">
					<span class="dlc-stat-label"><?php esc_html_e( 'Next 24h Auto-Scan', 'dead-link-checker' ); ?></span>
					<strong class="dlc-stat-value">
						<?php
						if ( $next_cron ) {
							echo esc_html(
								wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $next_cron )
							);
						} else {
							esc_html_e( 'Pending', 'dead-link-checker' );
						}
						?>
					</strong>
				</div>
			</div>

			<div class="dlc-summary-actions">
				<button type="button" id="dlc-scan-now-btn" class="button button-primary button-large dlc-scan-now-trigger">
					<span class="dashicons dashicons-update"></span>
					<?php esc_html_e( 'Scan Now', 'dead-link-checker' ); ?>
				</button>
			</div>
		</div>

		<div class="dlc-kind-filter">
			<ul class="subsubsub">
				<?php
				$kind_tabs = array(
					'all'   => __( 'All', 'dead-link-checker' ),
					'link'  => __( 'Links', 'dead-link-checker' ),
					'image' => __( 'Images', 'dead-link-checker' ),
				);
				$kind_tab_links = array();
				foreach ( $kind_tabs as $kind_key => $kind_label ) {
					$kind_url_args = array(
						'page'   => self::PAGE_SLUG,
						'tab'    => 'links',
						'status' => $status,
						'kind'   => $kind_key,
					);
					if ( '' !== $search ) {
						$kind_url_args['s'] = $search;
					}
					$kind_url   = add_query_arg( $kind_url_args, admin_url( 'admin.php' ) );
					$kind_class = ( $kind === $kind_key ) ? ' class="current"' : '';
					$kind_tab_links[] = sprintf(
						'<a href="%1$s"%2$s>%3$s <span class="count">(%4$s)</span></a>',
						esc_url( $kind_url ),
						$kind_class,
						esc_html( $kind_label ),
						esc_html( number_format_i18n( $kind_counts[ $kind_key ] ?? 0 ) )
					);
				}
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo implode( ' | ', $kind_tab_links );
				?>
			</ul>
		</div>

		<div class="dlc-toolbar">
			<ul class="subsubsub">
				<?php
				$tabs = array(
					DLC_Database::STATUS_BROKEN    => __( 'Broken', 'dead-link-checker' ),
					DLC_Database::STATUS_UNCERTAIN => __( 'Needs review', 'dead-link-checker' ),
					DLC_Database::STATUS_FIXED     => __( 'Fixed', 'dead-link-checker' ),
					DLC_Database::STATUS_IGNORED   => __( 'Ignored', 'dead-link-checker' ),
					'all'                          => __( 'All', 'dead-link-checker' ),
				);
				$tab_links = array();
				foreach ( $tabs as $tab_key => $tab_label ) {
					$tab_url_args = array(
						'page'   => self::PAGE_SLUG,
						'tab'    => 'links',
						'status' => $tab_key,
						'kind'   => $kind,
					);
					if ( '' !== $search ) {
						$tab_url_args['s'] = $search;
					}
					$url   = add_query_arg( $tab_url_args, admin_url( 'admin.php' ) );
					$class = ( $status === $tab_key ) ? ' class="current"' : '';
					$tab_links[] = sprintf(
						'<a href="%1$s"%2$s>%3$s <span class="count">(%4$s)</span></a>',
						esc_url( $url ),
						$class,
						esc_html( $tab_label ),
						esc_html( number_format_i18n( $counts[ $tab_key ] ?? 0 ) )
					);
				}
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo implode( ' | ', $tab_links );
				?>
			</ul>

			<form method="get" class="search-box dlc-search-box">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::PAGE_SLUG ); ?>" />
				<input type="hidden" name="tab" value="links" />
				<input type="hidden" name="status" value="<?php echo esc_attr( $status ); ?>" />
				<input type="hidden" name="kind" value="<?php echo esc_attr( $kind ); ?>" />
				<input type="search" name="s" value="<?php echo esc_attr( $search ); ?>" placeholder="<?php esc_attr_e( 'Search URL, text, or post...', 'dead-link-checker' ); ?>" />
				<input type="submit" class="button" value="<?php esc_attr_e( 'Search', 'dead-link-checker' ); ?>" />
			</form>
		</div>

		<form method="post" id="dlc-bulk-form">
			<?php wp_nonce_field( 'dlc_bulk_nonce' ); ?>
			<div class="tablenav top">
				<div class="alignleft actions bulkactions">
					<select name="dlc_bulk_action">
						<option value=""><?php esc_html_e( 'Bulk actions', 'dead-link-checker' ); ?></option>
						<option value="recheck"><?php esc_html_e( 'Recheck selected', 'dead-link-checker' ); ?></option>
						<option value="ignore"><?php esc_html_e( 'Ignore selected', 'dead-link-checker' ); ?></option>
						<option value="restore"><?php esc_html_e( 'Mark as broken', 'dead-link-checker' ); ?></option>
						<option value="delete"><?php esc_html_e( 'Delete record', 'dead-link-checker' ); ?></option>
					</select>
					<input type="submit" name="dlc_bulk_submit" class="button action" value="<?php esc_attr_e( 'Apply', 'dead-link-checker' ); ?>" />
				</div>

				<?php self::render_pagination( $total_items, $total_pages, $paged ); ?>
			</div>

			<table class="wp-list-table widefat fixed striped dlc-table">
				<thead>
					<tr>
						<td class="manage-column column-cb check-column">
							<input type="checkbox" id="dlc-select-all" />
						</td>
						<th class="manage-column column-url"><?php esc_html_e( 'Dead Link & Status', 'dead-link-checker' ); ?></th>
						<th class="manage-column column-anchor"><?php esc_html_e( 'Link Text', 'dead-link-checker' ); ?></th>
						<th class="manage-column column-post"><?php esc_html_e( 'Found In', 'dead-link-checker' ); ?></th>
						<th class="manage-column column-checked"><?php esc_html_e( 'Last Checked', 'dead-link-checker' ); ?></th>
						<th class="manage-column column-actions"><?php esc_html_e( 'Actions', 'dead-link-checker' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php if ( empty( $items ) ) : ?>
						<tr>
							<td colspan="6" class="dlc-empty-cell">
								<?php
								if ( 'image' === $kind ) {
									esc_html_e( 'No images found in this view. Click "Scan Now" to check your site.', 'dead-link-checker' );
								} else {
									esc_html_e( 'No links found in this view. Click "Scan Now" to check your site.', 'dead-link-checker' );
								}
								?>
							</td>
						</tr>
					<?php else : ?>
						<?php foreach ( $items as $item ) : ?>
							<?php self::render_link_row( $item ); ?>
						<?php endforeach; ?>
					<?php endif; ?>
				</tbody>
			</table>

			<div class="tablenav bottom">
				<?php self::render_pagination( $total_items, $total_pages, $paged ); ?>
			</div>
		</form>
		<?php
	}

	/**
	 * Render a single table row plus hidden inline URL replacement form.
	 *
	 * @param object $item Database row object.
	 */
	private static function render_link_row( $item ) {
		$row_id      = (int) $item->id;
		$post_id     = (int) $item->post_id;
		$source_type = $item->source_type ?? DLC_Database::SOURCE_CONTENT;
		$kind        = $item->kind ?? DLC_Database::KIND_LINK;
		$is_image    = DLC_Database::is_image_kind( $kind );
		$kind_label  = $is_image ? DLC_Database::kind_label( $kind ) : '';
		$edit_url    = get_edit_post_link( $post_id );
		$view_url    = get_permalink( $post_id );
		$badge_class = 'dlc-badge-error';
		$badge_label = $item->http_code ? sprintf( 'HTTP %d', (int) $item->http_code ) : __( 'Unreachable', 'dead-link-checker' );

		if ( DLC_Database::STATUS_UNCERTAIN === $item->status ) {
			$badge_class = 'dlc-badge-uncertain';
		}

		if ( DLC_Database::STATUS_FIXED === $item->status ) {
			$badge_class = 'dlc-badge-fixed';
			$badge_label = __( 'Fixed', 'dead-link-checker' );
		} elseif ( DLC_Database::STATUS_IGNORED === $item->status ) {
			$badge_class = 'dlc-badge-ignored';
			$badge_label = __( 'Ignored', 'dead-link-checker' );
		}

		$toggle_action = ( DLC_Database::STATUS_IGNORED === $item->status ) ? 'restore' : 'ignore';
		$toggle_label  = ( DLC_Database::STATUS_IGNORED === $item->status )
			? __( 'Unignore', 'dead-link-checker' )
			: __( 'Ignore', 'dead-link-checker' );

		$toggle_href = wp_nonce_url(
			add_query_arg(
				array(
					'page'       => self::PAGE_SLUG,
					'dlc_action' => $toggle_action,
					'link_id'    => $row_id,
				)
			),
			'dlc_row_action_' . $row_id
		);

		$url_host           = strtolower( (string) wp_parse_url( $item->url, PHP_URL_HOST ) );
		$ignore_domain_href = '';
		if ( '' !== $url_host && DLC_Database::STATUS_FIXED !== $item->status && ! DLC_Scanner::is_domain_ignored( $item->url ) ) {
			$ignore_domain_href = wp_nonce_url(
				add_query_arg(
					array(
						'page'       => self::PAGE_SLUG,
						'dlc_action' => 'ignore_domain',
						'link_id'    => $row_id,
					)
				),
				'dlc_row_action_' . $row_id
			);
		}
		?>
		<tr id="dlc-row-<?php echo esc_attr( $row_id ); ?>" data-link-id="<?php echo esc_attr( $row_id ); ?>" data-kind="<?php echo esc_attr( $kind ); ?>">
			<th scope="row" class="check-column">
				<input type="checkbox" name="link_ids[]" value="<?php echo esc_attr( $row_id ); ?>" class="dlc-row-checkbox" />
			</th>
			<td class="column-url">
				<div class="dlc-url-cell">
					<?php if ( $is_image ) : ?>
						<img src="<?php echo esc_url( $item->url ); ?>" alt="" loading="lazy" class="dlc-image-thumb" />
					<?php endif; ?>
					<a href="<?php echo esc_url( $item->url ); ?>" target="_blank" rel="noopener noreferrer" class="dlc-broken-url">
						<?php echo esc_html( $item->url ); ?>
					</a>
					<div class="dlc-meta-line">
						<?php
						// Type pill: every row carries one, so links and images are
						// obvious at a glance. NOTE: this deliberately has no
						// dlc-badge class — admin.js uses .dlc-badge to find and
						// restyle the status badge after a replace/recheck, and
						// must not touch the type pill.
						if ( $is_image ) :
							?>
							<span class="dlc-type-pill dlc-type-image">
								<span class="dashicons dashicons-format-image" aria-hidden="true"></span>
								<?php echo esc_html( $kind_label ); ?>
							</span>
						<?php else : ?>
							<span class="dlc-type-pill dlc-type-link">
								<span class="dashicons dashicons-admin-links" aria-hidden="true"></span>
								<?php esc_html_e( 'Link', 'dead-link-checker' ); ?>
							</span>
						<?php endif; ?>
						<span class="dlc-badge <?php echo esc_attr( $badge_class ); ?>">
							<?php echo esc_html( $badge_label ); ?>
						</span>
						<?php if ( ! empty( $item->error_message ) && DLC_Database::STATUS_FIXED !== $item->status ) : ?>
							<span class="dlc-error-detail"><?php echo esc_html( $item->error_message ); ?></span>
						<?php endif; ?>
						<?php if ( DLC_Database::STATUS_UNCERTAIN === $item->status ) : ?>
							<span class="dlc-error-detail dlc-uncertain-hint">
								<?php esc_html_e( 'Could not be confirmed. The site may be blocking automated checks, so open the link to verify.', 'dead-link-checker' ); ?>
							</span>
						<?php endif; ?>
					</div>
					<?php if ( DLC_Database::STATUS_FIXED === $item->status && ! empty( $item->replaced_with ) ) : ?>
						<div class="dlc-replaced-note">
							<?php esc_html_e( 'Replaced with:', 'dead-link-checker' ); ?>
							<a href="<?php echo esc_url( $item->replaced_with ); ?>" target="_blank" rel="noopener noreferrer">
								<?php echo esc_html( $item->replaced_with ); ?>
							</a>
						</div>
					<?php endif; ?>
				</div>

				<!-- Inline Change URL editor -->
				<div class="dlc-inline-editor" id="dlc-editor-<?php echo esc_attr( $row_id ); ?>" style="display:none;">
					<label for="dlc-new-url-<?php echo esc_attr( $row_id ); ?>" class="screen-reader-text">
						<?php esc_html_e( 'New URL', 'dead-link-checker' ); ?>
					</label>
					<input type="url"
						id="dlc-new-url-<?php echo esc_attr( $row_id ); ?>"
						class="regular-text dlc-new-url-input"
						placeholder="https://example.com/new-page"
						value="<?php echo esc_attr( $item->url ); ?>" />
					<div class="dlc-editor-options">
						<label>
							<input type="checkbox" class="dlc-replace-all-cb" />
							<?php
							if ( $is_image ) {
								esc_html_e( 'Replace across all posts with this image URL', 'dead-link-checker' );
							} else {
								esc_html_e( 'Replace across all posts & menus with this dead URL', 'dead-link-checker' );
							}
							?>
						</label>
						<label>
							<input type="checkbox" class="dlc-verify-url-cb" checked="checked" />
							<?php esc_html_e( 'Verify new URL works before saving', 'dead-link-checker' ); ?>
						</label>
					</div>
					<div class="dlc-editor-buttons">
						<button type="button" class="button button-primary dlc-save-url-btn" data-link-id="<?php echo esc_attr( $row_id ); ?>">
							<?php esc_html_e( 'Save New URL', 'dead-link-checker' ); ?>
						</button>
						<button type="button" class="button dlc-cancel-edit-btn" data-link-id="<?php echo esc_attr( $row_id ); ?>">
							<?php esc_html_e( 'Cancel', 'dead-link-checker' ); ?>
						</button>
						<span class="dlc-inline-feedback"></span>
					</div>
				</div>
			</td>
			<td class="column-anchor">
				<?php if ( $item->anchor_text ) : ?>
					<?php echo esc_html( $item->anchor_text ); ?>
				<?php elseif ( $is_image ) : ?>
					<em><?php esc_html_e( '(No alt text)', 'dead-link-checker' ); ?></em>
				<?php else : ?>
					<em><?php esc_html_e( '(No text / image link)', 'dead-link-checker' ); ?></em>
				<?php endif; ?>
			</td>
			<td class="column-post">
				<?php if ( DLC_Database::SOURCE_MENU === $source_type ) : ?>
					<?php
					$menu_terms    = wp_get_object_terms( $post_id, 'nav_menu' );
					$menu_term     = ( ! is_wp_error( $menu_terms ) && ! empty( $menu_terms ) ) ? $menu_terms[0] : null;
					$menu_edit_url = $menu_term
						? admin_url( 'nav-menus.php?action=edit&menu=' . absint( $menu_term->term_id ) )
						: admin_url( 'nav-menus.php' );
					?>
					<span class="dlc-source-badge dlc-source-menu"><?php esc_html_e( 'Menu', 'dead-link-checker' ); ?></span>
					<strong><?php echo esc_html( $menu_term ? $menu_term->name : __( 'Navigation Menu', 'dead-link-checker' ) ); ?></strong>
					<div class="row-actions visible">
						<a href="<?php echo esc_url( $menu_edit_url ); ?>"><?php esc_html_e( 'Edit Menu', 'dead-link-checker' ); ?></a>
					</div>
				<?php elseif ( $item->post_title ) : ?>
					<?php if ( DLC_Database::SOURCE_EXCERPT === $source_type ) : ?>
						<span class="dlc-source-badge dlc-source-excerpt"><?php esc_html_e( 'Excerpt', 'dead-link-checker' ); ?></span>
					<?php else : ?>
						<span class="dlc-source-badge dlc-source-content"><?php esc_html_e( 'Content', 'dead-link-checker' ); ?></span>
					<?php endif; ?>
					<strong><?php echo esc_html( $item->post_title ); ?></strong>
					<div class="row-actions visible">
						<?php if ( $edit_url ) : ?>
							<a href="<?php echo esc_url( $edit_url ); ?>"><?php esc_html_e( 'Edit Post', 'dead-link-checker' ); ?></a>
						<?php endif; ?>
						<?php if ( $view_url ) : ?>
							| <a href="<?php echo esc_url( $view_url ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'View', 'dead-link-checker' ); ?></a>
						<?php endif; ?>
					</div>
				<?php else : ?>
					<em><?php esc_html_e( '(Post deleted)', 'dead-link-checker' ); ?></em>
				<?php endif; ?>
			</td>
			<td class="column-checked">
				<?php
				echo esc_html(
					mysql2date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $item->last_checked )
				);
				?>
			</td>
			<td class="column-actions">
				<div class="dlc-row-buttons">
					<?php if ( DLC_Database::STATUS_FIXED !== $item->status ) : ?>
						<button type="button" class="button button-small button-primary dlc-open-editor-btn" data-link-id="<?php echo esc_attr( $row_id ); ?>">
							<?php esc_html_e( 'Change URL', 'dead-link-checker' ); ?>
						</button>
					<?php endif; ?>
					<button type="button" class="button button-small dlc-recheck-btn" data-link-id="<?php echo esc_attr( $row_id ); ?>">
						<?php esc_html_e( 'Recheck', 'dead-link-checker' ); ?>
					</button>
					<a href="<?php echo esc_url( $toggle_href ); ?>" class="button button-small">
						<?php echo esc_html( $toggle_label ); ?>
					</a>
					<?php if ( $ignore_domain_href ) : ?>
						<a href="<?php echo esc_url( $ignore_domain_href ); ?>"
							class="button button-small"
							title="<?php echo esc_attr( sprintf( __( 'Ignore all links from %s', 'dead-link-checker' ), $url_host ) ); ?>">
							<?php esc_html_e( 'Ignore Domain', 'dead-link-checker' ); ?>
						</a>
					<?php endif; ?>
				</div>
			</td>
		</tr>
		<?php
	}

	/**
	 * Render WordPress pagination controls.
	 *
	 * @param int $total_items Total matching rows.
	 * @param int $total_pages Total pages.
	 * @param int $paged       Current page.
	 */
	private static function render_pagination( $total_items, $total_pages, $paged ) {
		if ( $total_pages <= 1 ) {
			return;
		}
		?>
		<div class="tablenav-pages">
			<span class="displaying-num">
				<?php
				echo esc_html(
					sprintf(
						/* translators: %s: item count */
						_n( '%s item', '%s items', $total_items, 'dead-link-checker' ),
						number_format_i18n( $total_items )
					)
				);
				?>
			</span>
			<span class="pagination-links">
				<?php
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo paginate_links(
					array(
						'base'      => add_query_arg( 'paged', '%#%' ),
						'format'    => '',
						'prev_text' => '&laquo;',
						'next_text' => '&raquo;',
						'total'     => $total_pages,
						'current'   => $paged,
					)
				);
				?>
			</span>
		</div>
		<?php
	}

	/**
	 * Render the Settings tab.
	 */
	private static function render_settings_tab() {
		$settings   = DLC_Plugin::get_settings();
		$post_types = get_post_types( array( 'public' => true ), 'objects' );
		unset( $post_types['attachment'] );
		?>
		<form method="post" class="dlc-settings-form">
			<?php wp_nonce_field( 'dlc_settings_nonce' ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Scan Schedule', 'dead-link-checker' ); ?></th>
					<td>
						<p class="description">
							<?php esc_html_e( 'Automatic scans run every 24 hours via WP-Cron.', 'dead-link-checker' ); ?>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Post Types to Scan', 'dead-link-checker' ); ?></th>
					<td>
						<fieldset>
							<?php foreach ( $post_types as $pt_key => $pt_obj ) : ?>
								<label style="display:block; margin-bottom:6px;">
									<input type="checkbox"
										name="dlc_post_types[]"
										value="<?php echo esc_attr( $pt_key ); ?>"
										<?php checked( in_array( $pt_key, (array) $settings['post_types'], true ) ); ?> />
									<?php echo esc_html( $pt_obj->labels->name ); ?>
									<code>(<?php echo esc_html( $pt_key ); ?>)</code>
								</label>
							<?php endforeach; ?>
						</fieldset>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Scan Sources', 'dead-link-checker' ); ?></th>
					<td>
						<label style="display:block; margin-bottom:6px;">
							<input type="checkbox" name="dlc_scan_excerpts" value="1" <?php checked( ! empty( $settings['scan_excerpts'] ) ); ?> />
							<?php esc_html_e( 'Scan post excerpts', 'dead-link-checker' ); ?>
						</label>
						<label style="display:block;">
							<input type="checkbox" name="dlc_scan_menus" value="1" <?php checked( ! empty( $settings['scan_menus'] ) ); ?> />
							<?php esc_html_e( 'Scan WordPress navigation menus', 'dead-link-checker' ); ?>
						</label>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Link Types', 'dead-link-checker' ); ?></th>
					<td>
						<label style="display:block; margin-bottom:6px;">
							<input type="checkbox" name="dlc_check_external" value="1" <?php checked( ! empty( $settings['check_external'] ) ); ?> />
							<?php esc_html_e( 'Check external links (other websites)', 'dead-link-checker' ); ?>
						</label>
						<label style="display:block;">
							<input type="checkbox" name="dlc_check_internal" value="1" <?php checked( ! empty( $settings['check_internal'] ) ); ?> />
							<?php esc_html_e( 'Check internal links (links within this site)', 'dead-link-checker' ); ?>
						</label>
					</td>
				</tr>
				<tr>
					<th scope="row">
						<label for="dlc_ignored_domains"><?php esc_html_e( 'Domain Ignore List', 'dead-link-checker' ); ?></label>
					</th>
					<td>
						<textarea id="dlc_ignored_domains"
							name="dlc_ignored_domains"
							rows="6"
							class="large-text code"
							placeholder="linkedin.com&#10;*.example.com"><?php echo esc_textarea( implode( "\n", (array) $settings['ignored_domains'] ) ); ?></textarea>
						<p class="description">
							<?php esc_html_e( 'Enter one domain per line (e.g. linkedin.com or *.example.com). Links on these domains are skipped during scans; subdomains are matched automatically.', 'dead-link-checker' ); ?>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row">
						<label for="dlc_timeout"><?php esc_html_e( 'Request Timeout (seconds)', 'dead-link-checker' ); ?></label>
					</th>
					<td>
						<input type="number" id="dlc_timeout" name="dlc_timeout" min="3" max="30"
							value="<?php echo esc_attr( $settings['timeout'] ); ?>" class="small-text" />
						<p class="description">
							<?php esc_html_e( 'How long to wait for a server response before marking a link as timed out (3–30 seconds).', 'dead-link-checker' ); ?>
						</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Email Notifications', 'dead-link-checker' ); ?></th>
					<td>
						<label style="display:block; margin-bottom:8px;">
							<input type="checkbox" name="dlc_email_notify" value="1" <?php checked( ! empty( $settings['email_notify'] ) ); ?> />
							<?php esc_html_e( 'Send an email summary after the 24-hour scan when broken links are found', 'dead-link-checker' ); ?>
						</label>
						<input type="email" name="dlc_notify_email" value="<?php echo esc_attr( $settings['notify_email'] ); ?>" class="regular-text" />
					</td>
				</tr>
			</table>

			<?php submit_button( __( 'Save Settings', 'dead-link-checker' ), 'primary', 'dlc_save_settings' ); ?>
		</form>
		<?php
	}

	/**
	 * AJAX handler: Run one batch of posts during a manual "Scan Now".
	 *
	 * Scan progress (offset and counters) is kept server-side in dlc_scan_state,
	 * so the values the browser sends are ignored: a tampered request cannot
	 * skip batches or inflate the stored scan stats.
	 */
	public static function ajax_run_scan_batch() {
		check_ajax_referer( 'dlc_ajax_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Unauthorized.', 'dead-link-checker' ) ), 403 );
		}

		$state = get_option( 'dlc_scan_state', array() );
		if ( ! is_array( $state ) ) {
			$state = array();
		}

		$offset = absint( $state['offset'] ?? 0 );
		if ( 0 !== $offset && ! get_transient( 'dlc_scan_lock' ) ) {
			// Leftover state from a scan that died before finishing (lock
			// expired): start over instead of resuming stale progress.
			$offset = 0;
		}
		if ( 0 === $offset ) {
			if ( ! DLC_Cron::acquire_scan_lock() ) {
				wp_send_json_error(
					array( 'message' => __( 'Another scan is already running. Please wait for it to finish and try again.', 'dead-link-checker' ) ),
					409
				);
			}
			$state = array(
				'offset'        => 0,
				'links_checked' => 0,
				'broken_found'  => 0,
			);
		} else {
			DLC_Cron::refresh_scan_lock();
		}

		$result = DLC_Scanner::run_batch(
			$offset,
			5,
			$state
		);

		if ( $result['completed'] ) {
			delete_option( 'dlc_scan_state' );
			DLC_Cron::release_scan_lock();
		} else {
			update_option(
				'dlc_scan_state',
				array(
					'offset'        => $result['next_offset'],
					'links_checked' => $result['links_checked'],
					'broken_found'  => $result['broken_found'],
				),
				false
			);
		}

		wp_send_json_success( $result );
	}

	/**
	 * AJAX handler: Replace a broken link URL with a new URL.
	 */
	public static function ajax_replace_url() {
		check_ajax_referer( 'dlc_ajax_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Unauthorized.', 'dead-link-checker' ) ), 403 );
		}

		$link_id     = isset( $_POST['link_id'] ) ? absint( $_POST['link_id'] ) : 0;
		$new_url     = isset( $_POST['new_url'] ) ? wp_unslash( $_POST['new_url'] ) : '';
		$replace_all = ! empty( $_POST['replace_all'] );
		$verify_url  = ! empty( $_POST['verify_url'] );

		// Optional link attributes (sent by Dead Link Checker Pro). Absent
		// values mean "leave as-is"; anything invalid is dropped, never
		// fatal, by DLC_Replacer::sanitize_link_attributes(). 'create_redirect'
		// asks Pro to add a 301 redirect from the old URL to the new one.
		$link_target     = isset( $_POST['link_target'] ) ? sanitize_key( wp_unslash( $_POST['link_target'] ) ) : '';
		$link_rel        = isset( $_POST['link_rel'] ) ? (array) wp_unslash( $_POST['link_rel'] ) : array();
		$create_redirect = ! empty( $_POST['create_redirect'] );

		$result = DLC_Replacer::replace_link(
			$link_id,
			$new_url,
			$replace_all,
			$verify_url,
			array(
				'target'          => $link_target,
				'rel'             => $link_rel,
				'create_redirect' => $create_redirect,
			)
		);

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		wp_send_json_success( $result );
	}

	/**
	 * AJAX handler: Recheck a single broken link.
	 */
	public static function ajax_recheck_link() {
		check_ajax_referer( 'dlc_ajax_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Unauthorized.', 'dead-link-checker' ) ), 403 );
		}

		$link_id = isset( $_POST['link_id'] ) ? absint( $_POST['link_id'] ) : 0;
		$result  = self::recheck_single_record( $link_id );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		wp_send_json_success( $result );
	}

	/**
	 * Recheck a single database link record and update/remove it accordingly.
	 *
	 * @param int $link_id Record ID.
	 * @return array|WP_Error
	 */
	private static function recheck_single_record( $link_id ) {
		$record = DLC_Database::get_link( $link_id );
		if ( ! $record ) {
			return new WP_Error( 'not_found', __( 'Record not found.', 'dead-link-checker' ) );
		}

		$settings = DLC_Plugin::get_settings();

		// A manual recheck is always a live request and never counts as another "consecutive failing scan".
		$status = DLC_Scanner::check_url( $record->url, (int) $settings['timeout'], true );

		if ( DLC_Scanner::STATE_OK === $status['state'] ) {
			DLC_Database::delete_links( array( $link_id ) );
			return array(
				'is_broken' => false,
				'state'     => DLC_Scanner::STATE_OK,
				'http_code' => $status['http_code'],
			);
		}

		DLC_Database::upsert_broken_link(
			array(
				'post_id'       => $record->post_id,
				'source_type'   => $record->source_type ?? DLC_Database::SOURCE_CONTENT,
				'kind'          => $record->kind ?? DLC_Database::KIND_LINK,
				'url'           => $record->url,
				'raw_url'       => $record->raw_url,
				'anchor_text'   => $record->anchor_text,
				'http_code'     => $status['http_code'],
				'error_message' => $status['error_message'],
				'status'        => $status['state'],
				'count_failure' => false,
			)
		);

		return array(
			'is_broken'     => true,
			'state'         => $status['state'],
			'http_code'     => $status['http_code'],
			'error_message' => $status['error_message'],
		);
	}
}
