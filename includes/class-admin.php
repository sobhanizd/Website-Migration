<?php

/**
 * Admin screens: Import, Export, Backups.
 *
 * @package SiternetWebsiteMigration
 */

defined( 'ABSPATH' ) || exit;

class SITEWEMI_Admin {

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_filter( 'admin_body_class', array( __CLASS__, 'admin_body_class' ) );
		add_action( 'wp_ajax_sitewemi_dismiss_review', array( __CLASS__, 'ajax_dismiss_review' ) );
	}

	/**
	 * WordPress.org review form (users must be logged in to wordpress.org).
	 *
	 * @return string
	 */
	public static function review_url() {
		return 'https://wordpress.org/support/plugin/siternet-website-migration/reviews/#new-post';
	}

	/**
	 * @return string
	 */
	public static function plugin_directory_url() {
		return 'https://wordpress.org/plugins/siternet-website-migration/';
	}

	/**
	 * Ask for a review after a successful migration (dismissible).
	 */
	public static function maybe_ask_for_review() {
		if ( get_option( 'sitewemi_review_dismissed' ) ) {
			return;
		}
		update_option( 'sitewemi_ask_review', 1, false );
	}

	/**
	 * @return bool
	 */
	public static function should_show_review_prompt() {
		if ( ! SITEWEMI_Plugin::current_user_can() ) {
			return false;
		}
		if ( get_option( 'sitewemi_review_dismissed' ) ) {
			return false;
		}
		return (bool) get_option( 'sitewemi_ask_review' );
	}

	public static function ajax_dismiss_review() {
		if ( ! SITEWEMI_Plugin::current_user_can() ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'siternet-website-migration' ) ), 403 );
		}
		check_ajax_referer( 'sitewemi_admin', 'nonce' );
		update_option( 'sitewemi_review_dismissed', 1, false );
		delete_option( 'sitewemi_ask_review' );
		wp_send_json_success();
	}

	public static function menu() {
		add_menu_page(
			__( 'Siternet Website Migration', 'siternet-website-migration' ),
			__( 'Website Backup', 'siternet-website-migration' ),
			'manage_options',
			'siternet-website-migration',
			array( __CLASS__, 'render_import' ),
			'dashicons-migrate',
			80
		);
		add_submenu_page(
			'siternet-website-migration',
			__( 'Import', 'siternet-website-migration' ),
			__( 'Import', 'siternet-website-migration' ),
			'manage_options',
			'siternet-website-migration',
			array( __CLASS__, 'render_import' )
		);
		add_submenu_page(
			'siternet-website-migration',
			__( 'Export', 'siternet-website-migration' ),
			__( 'Export', 'siternet-website-migration' ),
			'manage_options',
			'siternet-website-migration-export',
			array( __CLASS__, 'render_export' )
		);
		add_submenu_page(
			'siternet-website-migration',
			__( 'Demos', 'siternet-website-migration' ),
			__( 'Demos', 'siternet-website-migration' ),
			'manage_options',
			'siternet-website-migration-demos',
			array( __CLASS__, 'render_demos' )
		);
		add_submenu_page(
			'siternet-website-migration',
			__( 'Backups', 'siternet-website-migration' ),
			__( 'Backups', 'siternet-website-migration' ),
			'manage_options',
			'siternet-website-migration-backups',
			array( __CLASS__, 'render_backups' )
		);
		add_submenu_page(
			'siternet-website-migration',
			__( 'Document', 'siternet-website-migration' ),
			__( 'Document', 'siternet-website-migration' ),
			'manage_options',
			'siternet-website-migration-docs',
			array( __CLASS__, 'render_docs' )
		);
		
	}

	public static function render_import() {
		self::render( 'import' );
	}

	public static function render_export() {
		self::render( 'export' );
	}

	public static function render_demos() {
		self::render( 'demos' );
	}

	public static function render_backups() {
		self::render( 'backups' );
	}

	public static function render_docs() {
		self::render( 'docs' );
	}

	

	/**
	 * @param string $classes
	 * @return string
	 */
	public static function admin_body_class( $classes ) {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || false === strpos( (string) $screen->id, 'siternet-website-migration' ) ) {
			return $classes;
		}

		if ( SITEWEMI_I18n::is_persian() ) {
			$classes .= ' sitewemi-admin-fa';
		}
		if ( SITEWEMI_I18n::is_arabic() ) {
			$classes .= ' sitewemi-admin-ar';
		}
		if ( SITEWEMI_I18n::is_rtl_locale() ) {
			$classes .= ' sitewemi-admin-rtl';
		}

		return $classes;
	}

	/**
	 * A backup time that admin.js rewrites in the viewer's own time zone.
	 * The server-formatted text stays as the fallback when scripts are off.
	 *
	 * @param int    $timestamp Unix time.
	 * @param string $fallback  Server-formatted date.
	 */
	private static function local_time_markup( $timestamp, $fallback ) {
		if ( $timestamp < 1 ) {
			echo esc_html( $fallback );
			return;
		}
		printf(
			'<time class="esm-local-time" datetime="%1$s" data-ts="%2$d">%3$s</time>',
			esc_attr( gmdate( 'c', $timestamp ) ),
			(int) $timestamp,
			esc_html( $fallback )
		);
	}

	private static function progress_markup() {
		?>
		<div class="esm-progress" hidden>
			<div class="esm-progress-container">
				<div class="esm-progress-bar" aria-hidden="true">
					<span class="esm-progress-bar__fill"></span>
				</div>
				<div class="esm-progress-particles" aria-hidden="true">
					<span class="esm-progress-particle"></span>
					<span class="esm-progress-particle"></span>
					<span class="esm-progress-particle"></span>
					<span class="esm-progress-particle"></span>
					<span class="esm-progress-particle"></span>
				</div>
				<span class="esm-progress-label">0%</span>
			</div>
			<p class="esm-progress-text"></p>
		</div>
		<?php
	}

	/**
	 * Critical review-banner styles (also inlined so they still apply if CSS cache is stale).
	 *
	 * @return string
	 */
	public static function review_banner_css() {
		return '
.esm-wrap .esm-review-banner,
#esm-review-banner.esm-review-banner {
	display: flex !important;
	flex-wrap: wrap !important;
	align-items: center !important;
	justify-content: space-between !important;
	gap: 16px !important;
	margin: 0 0 20px !important;
	padding: 16px 18px !important;
	border: 1px solid #f6c453 !important;
	border-radius: 12px !important;
	background: #fff6e8 !important;
	background-image: linear-gradient(180deg, #fffdf8 0%, #fff6e8 100%) !important;
	box-shadow: 0 8px 20px rgba(245, 166, 35, 0.08) !important;
	box-sizing: border-box !important;
}
.esm-wrap .esm-review-banner__stars,
#esm-review-banner .esm-review-banner__stars {
	display: inline-block !important;
	margin-right: 8px !important;
	color: #f5a623 !important;
	letter-spacing: 1px !important;
	font-size: 18px !important;
	line-height: 1 !important;
}
.esm-wrap .esm-review-banner__copy,
#esm-review-banner .esm-review-banner__copy {
	flex: 1 1 280px !important;
	min-width: 0 !important;
}
.esm-wrap .esm-review-banner__copy strong,
#esm-review-banner .esm-review-banner__copy strong {
	color: #1d2327 !important;
}
.esm-wrap .esm-review-banner__copy p,
#esm-review-banner .esm-review-banner__copy p {
	margin: 6px 0 0 !important;
	color: #50575e !important;
}
.esm-wrap .esm-review-banner__actions,
#esm-review-banner .esm-review-banner__actions {
	display: flex !important;
	flex-wrap: wrap !important;
	align-items: center !important;
	gap: 12px !important;
}
.esm-wrap .esm-review-dismiss,
#esm-review-banner .esm-review-dismiss {
	color: #646970 !important;
	text-decoration: none !important;
	box-shadow: none !important;
}
';
	}

	public static function assets( $hook ) {
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		$on_plugin_page = ( 0 === strpos( $page, 'siternet-website-migration' ) )
			|| ( false !== strpos( (string) $hook, 'siternet-website-migration' ) );
		if ( ! $on_plugin_page ) {
			return;
		}

		$css_url = plugins_url( 'assets/admin.css', SITEWEMI_PLUGIN_FILE );
		$js_url  = plugins_url( 'assets/admin.js', SITEWEMI_PLUGIN_FILE );

		wp_enqueue_style(
			'sitewemi-admin',
			$css_url,
			array(),
			SITEWEMI_VERSION
		);
		wp_add_inline_style( 'sitewemi-admin', self::review_banner_css() );

		SITEWEMI_I18n::enqueue_admin_assets();

		wp_enqueue_script(
			'sitewemi-admin',
			$js_url,
			array(),
			SITEWEMI_VERSION,
			true
		);

		wp_localize_script(
			'sitewemi-admin',
			'sitewemiAdmin',
			array(
				'ajaxUrl'   => admin_url( 'admin-ajax.php' ),
				'nonce'     => wp_create_nonce( 'sitewemi_admin' ),
				'chunkSize' => SITEWEMI_Plugin::max_chunk_size(),
				'pages'     => array(
					'import'     => admin_url( 'admin.php?page=siternet-website-migration' ),
					'export'     => admin_url( 'admin.php?page=siternet-website-migration-export' ),
					'demos'      => admin_url( 'admin.php?page=siternet-website-migration-demos' ),
					'backups'    => admin_url( 'admin.php?page=siternet-website-migration-backups' ),
					'docs'       => admin_url( 'admin.php?page=siternet-website-migration-docs' ),
					'permalinks' => admin_url( 'options-permalink.php' ),
				),
				'i18n'      => array(
					'retrying'       => __( 'Connection dropped, retrying…', 'siternet-website-migration' ),
					'dbUnavailable'  => __( 'Database unavailable during restore', 'siternet-website-migration' ),
					'uploading'      => __( 'Uploading…', 'siternet-website-migration' ),
					'exporting'      => __( 'Creating backup…', 'siternet-website-migration' ),
					'importing'      => __( 'Importing…', 'siternet-website-migration' ),
					'restoring'      => __( 'Restoring backup…', 'siternet-website-migration' ),
					'demoExporting'  => __( 'Creating demo pack…', 'siternet-website-migration' ),
					'demoImporting'  => __( 'Importing demo…', 'siternet-website-migration' ),
					'doneDemoExport' => __( 'Demo pack saved. Refreshing…', 'siternet-website-migration' ),
					'doneDemoImport' => __( 'Demo import complete.', 'siternet-website-migration' ),
					'doneDemoImportTitle' => __( 'Demo imported!', 'siternet-website-migration' ),
					'doneDemoImportNote'  => __( 'Selected content was added to this site. Refresh if the admin area looks outdated.', 'siternet-website-migration' ),
					'selectDemoPack' => __( 'Select at least one demo package.', 'siternet-website-migration' ),
					'confirmDemoImport' => __( 'Import this demo pack into the current site? Existing content is kept; demo items are added.', 'siternet-website-migration' ),
					'confirmDemoImportTitle' => __( 'Import demo', 'siternet-website-migration' ),
					'confirmDemoDelete' => __( 'Delete this demo pack from the host?', 'siternet-website-migration' ),
					'confirmDemoDeleteTitle' => __( 'Delete demo', 'siternet-website-migration' ),
					'doneExport'     => __( 'Backup saved on this host. Opening history…', 'siternet-website-migration' ),
					'doneImport'     => __( 'Import complete.', 'siternet-website-migration' ),
					'doneRestore'    => __( 'Restore complete.', 'siternet-website-migration' ),
					'doneImportTitle' => __( 'Migration finished!', 'siternet-website-migration' ),
					'doneImportNote'  => __( 'Your site was restored successfully. Log in with a username and password from the exported site, then open Permalinks and click Save Changes twice.', 'siternet-website-migration' ),
					'doneRestoreTitle' => __( 'Restore finished!', 'siternet-website-migration' ),
					'doneRestoreNote'  => __( 'Your site was restored successfully. Log in with a username and password from the exported site, then open Permalinks and click Save Changes twice.', 'siternet-website-migration' ),
					'donePermalinkTip' => __( 'Tip: Open Permalinks and click Save Changes — this often fixes broken links or 404s after a migration.', 'siternet-website-migration' ),
					'migrationFinished' => __( 'Migration finished!', 'siternet-website-migration' ),
					'openDashboard'  => __( 'Log in', 'siternet-website-migration' ),
					'openPermalinks' => __( 'Open Permalinks', 'siternet-website-migration' ),
					'refreshPage'    => __( 'Refresh this page', 'siternet-website-migration' ),
					'invalidFile'    => __( 'Please choose a .zip backup from this plugin.', 'siternet-website-migration' ),
					'invalidDemoFile'=> __( 'Please choose a .zip demo pack from this plugin.', 'siternet-website-migration' ),
					'confirmImport'  => __( 'This replaces the files and database on this website. Continue?', 'siternet-website-migration' ),
					'confirmRestore' => __( 'Restore this backup? The current website will be replaced.', 'siternet-website-migration' ),
					'confirmDelete'  => __( 'Delete this backup from the host?', 'siternet-website-migration' ),
					'confirmDeleteTitle' => __( 'Delete backup', 'siternet-website-migration' ),
					'confirmRestoreTitle' => __( 'Restore backup', 'siternet-website-migration' ),
					'confirmImportTitle' => __( 'Import backup', 'siternet-website-migration' ),
					'cancel'         => __( 'Cancel', 'siternet-website-migration' ),
					'confirm'        => __( 'Continue', 'siternet-website-migration' ),
					'delete'         => __( 'Delete', 'siternet-website-migration' ),
					'restore'        => __( 'Restore', 'siternet-website-migration' ),
					'ok'             => __( 'OK', 'siternet-website-migration' ),
					'visitSite'      => __( 'View site', 'siternet-website-migration' ),
					'errorTitle'     => __( 'Something went wrong', 'siternet-website-migration' ),
					'reviewDismissed' => __( 'Thanks! Review reminder hidden.', 'siternet-website-migration' ),
				),
				'reviewUrl' => self::review_url(),
			)
		);
	}

	public static function render( $tab = 'import' ) {
		if ( ! SITEWEMI_Plugin::current_user_can() ) {
			wp_die( esc_html__( 'Permission denied.', 'siternet-website-migration' ) );
		}

		SITEWEMI_Job::ensure_storage();

		$allowed = array( 'import', 'export', 'demos', 'backups', 'docs' );
		
		$tab = in_array( $tab, $allowed, true ) ? $tab : 'import';
		
		$zip_ok   = SITEWEMI_Archive::zip_available();
		$backups  = SITEWEMI_Exporter::backups();
		$demos    = SITEWEMI_Demo::demos();
		$packages = SITEWEMI_Demo::packages();
		$theme_demos = ( 'demos' === $tab ) ? SITEWEMI_Demo::theme_demos() : array();
		$uploads  = SITEWEMI_Plugin::uploads_basedir();
		$writable = $uploads ? wp_is_writable( $uploads ) : false;
		$busy     = ! $zip_ok || is_multisite();
		$import_u = admin_url( 'admin.php?page=siternet-website-migration' );
		$export_u = admin_url( 'admin.php?page=siternet-website-migration-export' );
		$demos_u  = admin_url( 'admin.php?page=siternet-website-migration-demos' );
		$backup_u = admin_url( 'admin.php?page=siternet-website-migration-backups' );
		$docs_u   = admin_url( 'admin.php?page=siternet-website-migration-docs' );
		
		$rtl      = SITEWEMI_I18n::is_rtl_locale();
		$wrap_cls = 'wrap esm-wrap';
		if ( $rtl ) {
			$wrap_cls .= ' esm-wrap--rtl';
			if ( SITEWEMI_I18n::is_persian() ) {
				$wrap_cls .= ' esm-wrap--fa';
			} elseif ( SITEWEMI_I18n::is_arabic() ) {
				$wrap_cls .= ' esm-wrap--ar';
			}
		}
		?>
		<div class="<?php echo esc_attr( $wrap_cls ); ?>"<?php echo $rtl ? ' dir="rtl"' : ''; ?>>
			<div id="esm-alarm" class="esm-alarm" role="alert" aria-live="assertive" hidden></div>
			<div id="esm-modal" class="esm-modal" hidden aria-hidden="true">
				<div class="esm-modal__backdrop"></div>
				<div class="esm-modal__dialog" role="dialog" aria-modal="true" aria-labelledby="esm-modal-title">
					<div class="esm-modal__header">
						<?php
						SITEWEMI_Logo::render(
							array(
								'class'     => 'esm-logo-stage esm-modal__logo',
								'svg_class' => 'esm-logo esm-logo--modal',
								'size'      => 36,
								'animate'   => false,
								'title'     => '',
							)
						);
						?>
						<h2 id="esm-modal-title" class="esm-modal__title"></h2>
					</div>
					<p class="esm-modal__message"></p>
					<div class="esm-modal__actions">
						<button type="button" class="esm-modal__btn esm-modal__btn--cancel"></button>
						<button type="button" class="esm-modal__btn esm-modal__btn--confirm"></button>
					</div>
				</div>
			</div>

			<?php if ( self::should_show_review_prompt() ) : ?>
				<style id="sitewemi-review-banner-css"><?php echo self::review_banner_css(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static CSS only. ?></style>
				<div class="esm-review-banner" id="esm-review-banner" role="status">
					<div class="esm-review-banner__copy">
						<span class="esm-review-banner__stars" aria-hidden="true">★★★★★</span>
						<strong><?php esc_html_e( 'Enjoying Siternet Website Migration?', 'siternet-website-migration' ); ?></strong>
						<p><?php esc_html_e( 'Please leave a 5-star review on WordPress.org. Your rating helps others find the plugin and supports future updates.', 'siternet-website-migration' ); ?></p>
					</div>
					<div class="esm-review-banner__actions">
						<a class="button button-primary" href="<?php echo esc_url( self::review_url() ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Rate on WordPress.org', 'siternet-website-migration' ); ?></a>
						<button type="button" class="button-link esm-review-dismiss" id="esm-review-dismiss"><?php esc_html_e( 'Maybe later', 'siternet-website-migration' ); ?></button>
					</div>
				</div>
			<?php endif; ?>

			<section class="esm-hero">
				<div class="esm-hero-main">
					<?php
					SITEWEMI_Logo::render(
						array(
							'svg_class' => 'esm-logo',
							'size'      => 52,
							'animate'   => true,
						)
					);
					?>
					<div class="esm-hero-copy">
						<h1><?php esc_html_e( 'Siternet Website Migration', 'siternet-website-migration' ); ?></h1>
						<p class="esm-lead"><?php esc_html_e( 'Move full WordPress websites between hosts with export, drag-and-drop import, and one-click backup restore.', 'siternet-website-migration' ); ?></p>
					</div>
				</div>
				<span class="esm-badge"><?php esc_html_e( 'Unlimited', 'siternet-website-migration' ); ?></span>
			</section>

			<div class="esm-stats">
				<div class="esm-stat">
					<strong><?php echo esc_html( count( $backups ) ); ?></strong>
					<span><?php esc_html_e( 'Backups on this host', 'siternet-website-migration' ); ?></span>
				</div>
				<div class="esm-stat">
					<strong><?php echo $zip_ok ? esc_html__( 'Ready', 'siternet-website-migration' ) : esc_html__( 'Missing Zip', 'siternet-website-migration' ); ?></strong>
					<span><?php esc_html_e( 'Archive engine', 'siternet-website-migration' ); ?></span>
				</div>
				<div class="esm-stat">
					<strong><?php echo $writable ? esc_html__( 'Writable', 'siternet-website-migration' ) : esc_html__( 'Blocked', 'siternet-website-migration' ); ?></strong>
					<span><?php esc_html_e( 'WordPress content storage', 'siternet-website-migration' ); ?></span>
				</div>
			</div>

			<?php if ( ! $zip_ok ) : ?>
				<div class="notice notice-error"><p><?php esc_html_e( 'The PHP zip extension (ZipArchive) is required.', 'siternet-website-migration' ); ?></p></div>
			<?php endif; ?>
			<?php if ( ! $writable ) : ?>
				<div class="notice notice-error"><p><?php esc_html_e( 'wp-content is not writable, so import cannot copy files.', 'siternet-website-migration' ); ?></p></div>
			<?php endif; ?>
			<?php if ( is_multisite() ) : ?>
				<div class="notice notice-warning"><p><?php esc_html_e( 'Multisite is not supported.', 'siternet-website-migration' ); ?></p></div>
			<?php endif; ?>

			<nav class="esm-tabs" role="tablist">
				<a class="esm-tab<?php echo 'import' === $tab ? ' is-active' : ''; ?>" href="<?php echo esc_url( $import_u ); ?>"><?php esc_html_e( 'Import', 'siternet-website-migration' ); ?></a>
				<a class="esm-tab<?php echo 'export' === $tab ? ' is-active' : ''; ?>" href="<?php echo esc_url( $export_u ); ?>"><?php esc_html_e( 'Export', 'siternet-website-migration' ); ?></a>
				<a class="esm-tab<?php echo 'demos' === $tab ? ' is-active' : ''; ?>" href="<?php echo esc_url( $demos_u ); ?>"><?php esc_html_e( 'Demos', 'siternet-website-migration' ); ?></a>
				<a class="esm-tab<?php echo 'backups' === $tab ? ' is-active' : ''; ?>" href="<?php echo esc_url( $backup_u ); ?>"><?php esc_html_e( 'Backups', 'siternet-website-migration' ); ?></a>
				<a class="esm-tab<?php echo 'docs' === $tab ? ' is-active' : ''; ?>" href="<?php echo esc_url( $docs_u ); ?>"><?php esc_html_e( 'Document', 'siternet-website-migration' ); ?></a>
			</nav>

			<?php if ( 'import' === $tab ) : ?>
			<section class="esm-panel is-active" id="esm-import-card">
				<div class="esm-panel-inner">
					<p class="esm-kicker"><?php esc_html_e( 'Drag and drop import', 'siternet-website-migration' ); ?></p>
					<h2><?php esc_html_e( 'Import', 'siternet-website-migration' ); ?></h2>
					<p><?php esc_html_e( 'Drop a .zip backup here, the same way you upload a theme or plugin. There is no upload size limit. Links, buttons, and images are rewritten to this domain.', 'siternet-website-migration' ); ?></p>
					<div class="esm-drop" id="esm-drop" tabindex="0">
						<input type="file" id="esm-file" accept=".zip,application/zip" hidden>
						<span class="dashicons dashicons-upload"></span>
						<strong><?php esc_html_e( 'Drop a .zip file here', 'siternet-website-migration' ); ?></strong>
						<span><?php esc_html_e( 'or click to choose a file', 'siternet-website-migration' ); ?></span>
					</div>
					<?php self::progress_markup(); ?>
					<p class="esm-status" id="esm-import-status"></p>
				</div>
			</section>
			<?php endif; ?>

			<?php if ( 'export' === $tab ) : ?>
			<section class="esm-panel is-active" id="esm-export-card">
				<div class="esm-panel-inner">
					<p class="esm-kicker"><?php esc_html_e( 'Create a fresh backup', 'siternet-website-migration' ); ?></p>
					<h2><?php esc_html_e( 'Export', 'siternet-website-migration' ); ?></h2>
					<p><?php esc_html_e( 'Save this website (files + database) as a .zip file on the host. Restore it on another domain and URLs will update automatically.', 'siternet-website-migration' ); ?></p>
					<details class="esm-advanced">
						<summary><?php esc_html_e( 'Options', 'siternet-website-migration' ); ?></summary>
						<label class="esm-checkbox-container" for="esm-exclude-spam">
							<input type="checkbox" class="esm-custom-checkbox" id="esm-exclude-spam" checked>
							<span class="esm-checkmark" aria-hidden="true"></span>
							<?php esc_html_e( 'Skip spam comments', 'siternet-website-migration' ); ?>
						</label>
						<label class="esm-checkbox-container" for="esm-exclude-revisions">
							<input type="checkbox" class="esm-custom-checkbox" id="esm-exclude-revisions" checked>
							<span class="esm-checkmark" aria-hidden="true"></span>
							<?php esc_html_e( 'Skip post revisions', 'siternet-website-migration' ); ?>
						</label>
					</details>
					<?php self::progress_markup(); ?>
					<button type="button" class="esm-big-btn" id="esm-export-btn" <?php disabled( $busy ); ?>>
						<?php esc_html_e( 'Export', 'siternet-website-migration' ); ?>
					</button>
					<p class="esm-status" id="esm-export-status"></p>
				</div>
			</section>
			<?php endif; ?>

			<?php if ( 'demos' === $tab ) : ?>
			<section class="esm-panel is-active" id="esm-demos-card">
				<div class="esm-panel-inner">
					<p class="esm-kicker"><?php esc_html_e( 'Theme demo packs', 'siternet-website-migration' ); ?></p>
					<h2><?php esc_html_e( 'Demos', 'siternet-website-migration' ); ?></h2>
					<p><?php esc_html_e( 'Export or import selected content for theme demos — images, menus, pages, posts, WooCommerce, users, or a full demo pack. Demo import adds content; it does not wipe the whole site.', 'siternet-website-migration' ); ?></p>

					<?php if ( ! empty( $theme_demos ) ) : ?>
						<div class="esm-theme-demos" id="esm-theme-demos">
							<p class="esm-kicker">
								<?php
								/* translators: %s: theme name */
								echo esc_html( sprintf( __( 'Ready-made demos from %s', 'siternet-website-migration' ), $theme_demos[0]['theme'] ) );
								?>
							</p>
							<div class="esm-theme-demos__grid">
								<?php foreach ( $theme_demos as $theme_demo ) : ?>
									<div class="esm-theme-demo">
										<div class="esm-theme-demo__shot">
											<?php if ( $theme_demo['screenshot'] ) : ?>
												<img src="<?php echo esc_url( $theme_demo['screenshot'] ); ?>" alt="" loading="lazy">
											<?php else : ?>
												<span class="dashicons dashicons-admin-appearance" aria-hidden="true"></span>
											<?php endif; ?>
										</div>
										<div class="esm-theme-demo__body">
											<strong class="esm-theme-demo__title"><?php echo esc_html( $theme_demo['title'] ); ?></strong>
											<?php if ( $theme_demo['description'] ) : ?>
												<span class="esm-theme-demo__desc"><?php echo esc_html( $theme_demo['description'] ); ?></span>
											<?php endif; ?>
											<?php if ( $theme_demo['packages'] ) : ?>
												<span class="esm-theme-demo__packs">
													<?php
													$pack_labels = array();
													foreach ( $theme_demo['packages'] as $pack_key ) {
														$pack_labels[] = isset( $packages[ $pack_key ] ) ? $packages[ $pack_key ]['label'] : $pack_key;
													}
													echo esc_html( implode( ', ', $pack_labels ) );
													?>
												</span>
											<?php endif; ?>
											<span class="esm-theme-demo__actions">
												<button type="button" class="button button-primary esm-theme-demo-import" data-demo="<?php echo esc_attr( $theme_demo['id'] ); ?>" data-title="<?php echo esc_attr( $theme_demo['title'] ); ?>" <?php disabled( $busy ); ?>>
													<?php esc_html_e( 'Import', 'siternet-website-migration' ); ?>
												</button>
												<?php if ( $theme_demo['preview'] ) : ?>
													<a class="button esm-theme-demo-preview" href="<?php echo esc_url( $theme_demo['preview'] ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Preview', 'siternet-website-migration' ); ?></a>
												<?php endif; ?>
											</span>
										</div>
									</div>
								<?php endforeach; ?>
							</div>
							<p class="esm-status" id="esm-theme-demo-status"></p>
						</div>
						<hr class="esm-demo-divider">
					<?php endif; ?>

					<div class="esm-demo-grid" id="esm-demo-packages">
						<?php foreach ( $packages as $pack_key => $pack ) : ?>
							<label class="esm-demo-pack<?php echo 'full' === $pack_key ? ' esm-demo-pack--full' : ''; ?>" for="esm-demo-<?php echo esc_attr( $pack_key ); ?>">
								<input type="checkbox" class="esm-demo-pack__input" id="esm-demo-<?php echo esc_attr( $pack_key ); ?>" name="demo_packages[]" value="<?php echo esc_attr( $pack_key ); ?>" <?php checked( 'full' === $pack_key ); ?>>
								<span class="esm-demo-pack__body">
									<strong class="esm-demo-pack__title"><?php echo esc_html( $pack['label'] ); ?></strong>
									<span class="esm-demo-pack__desc"><?php echo esc_html( $pack['desc'] ); ?></span>
								</span>
							</label>
						<?php endforeach; ?>
					</div>

					<div class="esm-demo-actions">
						<button type="button" class="esm-big-btn" id="esm-demo-export-btn" <?php disabled( $busy ); ?>>
							<?php esc_html_e( 'Export demo', 'siternet-website-migration' ); ?>
						</button>
					</div>
					<?php self::progress_markup(); ?>
					<p class="esm-status" id="esm-demo-export-status"></p>

					<hr class="esm-demo-divider">

					<p class="esm-kicker"><?php esc_html_e( 'Import a demo pack', 'siternet-website-migration' ); ?></p>
					<div class="esm-drop" id="esm-demo-drop" tabindex="0">
						<input type="file" id="esm-demo-file" accept=".zip,application/zip" hidden>
						<span class="dashicons dashicons-upload"></span>
						<strong><?php esc_html_e( 'Drop a demo .zip here', 'siternet-website-migration' ); ?></strong>
						<span><?php esc_html_e( 'or click to choose a file', 'siternet-website-migration' ); ?></span>
					</div>
					<p class="esm-status" id="esm-demo-import-status"></p>

					<?php if ( ! empty( $demos ) ) : ?>
						<hr class="esm-demo-divider">
						<p class="esm-kicker"><?php esc_html_e( 'Demo packs on this host', 'siternet-website-migration' ); ?></p>
						<table class="widefat striped esm-history">
							<thead>
								<tr>
									<th><?php esc_html_e( 'Date & time', 'siternet-website-migration' ); ?></th>
									<th><?php esc_html_e( 'File', 'siternet-website-migration' ); ?></th>
									<th><?php esc_html_e( 'Packages', 'siternet-website-migration' ); ?></th>
									<th><?php esc_html_e( 'Size', 'siternet-website-migration' ); ?></th>
									<th><?php esc_html_e( 'Created by', 'siternet-website-migration' ); ?></th>
									<th><?php esc_html_e( 'Actions', 'siternet-website-migration' ); ?></th>
								</tr>
							</thead>
							<tbody>
								<?php foreach ( $demos as $demo ) : ?>
									<tr>
										<td><strong><?php self::local_time_markup( isset( $demo['timestamp'] ) ? (int) $demo['timestamp'] : 0, $demo['date'] ); ?></strong></td>
										<td><code><?php echo esc_html( $demo['name'] ); ?></code></td>
										<td><?php echo esc_html( implode( ', ', (array) $demo['packages'] ) ); ?></td>
										<td><?php echo esc_html( $demo['size'] ); ?></td>
										<td><?php echo ! empty( $demo['user'] ) ? esc_html( $demo['user'] ) : '—'; ?></td>
										<td class="esm-actions">
											<a class="esm-action-btn esm-download-btn" href="<?php echo esc_url( $demo['url'] ); ?>" download="<?php echo esc_attr( $demo['download_name'] ); ?>">
												<span class="esm-action-btn__text"><?php esc_html_e( 'Download', 'siternet-website-migration' ); ?></span>
												<span class="esm-action-btn__icon" aria-hidden="true">
													<svg class="esm-action-btn__svg" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24">
														<path d="M12 16l-4-4h3V4h2v8h3l-4 4zm-4 4h8v2H8v-2z"></path>
													</svg>
												</span>
											</a>
											<button type="button" class="esm-action-btn esm-delete-btn esm-demo-delete" data-file="<?php echo esc_attr( $demo['name'] ); ?>">
												<span class="esm-action-btn__text"><?php esc_html_e( 'Delete', 'siternet-website-migration' ); ?></span>
												<span class="esm-action-btn__icon" aria-hidden="true">
													<svg class="esm-action-btn__svg" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
														<path d="M3 6h18"></path>
														<path d="M19 6v14c0 1-1 2-2 2H7c-1 0-2-1-2-2V6"></path>
														<path d="M8 6V4c0-1 1-2 2-2h4c1 0 2 1 2 2v2"></path>
														<line x1="10" y1="11" x2="10" y2="17"></line>
														<line x1="14" y1="11" x2="14" y2="17"></line>
													</svg>
												</span>
											</button>
										</td>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
					<?php endif; ?>
				</div>
			</section>
			<?php endif; ?>

			<?php if ( 'backups' === $tab ) : ?>
			<section class="esm-panel is-active" id="esm-restore-card">
				<div class="esm-panel-inner esm-backups">
					<p class="esm-kicker"><?php esc_html_e( 'Host-side restore history', 'siternet-website-migration' ); ?></p>
					<h2><?php esc_html_e( 'Backups', 'siternet-website-migration' ); ?></h2>
					<p><?php esc_html_e( 'Backups are stored as .zip files on this host. Restore replaces the current site. You can also download or delete a file.', 'siternet-website-migration' ); ?></p>
					<p class="description"><?php esc_html_e( 'If the browser blocks a download, copy the file from wp-content/Siternet Backup/backups/ via FTP or file manager.', 'siternet-website-migration' ); ?></p>
					<?php self::progress_markup(); ?>
					<p class="esm-status" id="esm-restore-status"></p>
					<?php if ( empty( $backups ) ) : ?>
						<p class="esm-empty"><?php esc_html_e( 'No backups yet. Use Export, or Import a .zip file.', 'siternet-website-migration' ); ?></p>
					<?php else : ?>
						<table class="widefat striped esm-history">
							<thead>
								<tr>
									<th><?php esc_html_e( 'Date & time', 'siternet-website-migration' ); ?></th>
									<th><?php esc_html_e( 'File', 'siternet-website-migration' ); ?></th>
									<th><?php esc_html_e( 'Size', 'siternet-website-migration' ); ?></th>
									<th><?php esc_html_e( 'Created by', 'siternet-website-migration' ); ?></th>
									<th><?php esc_html_e( 'Actions', 'siternet-website-migration' ); ?></th>
								</tr>
							</thead>
							<tbody>
								<?php foreach ( $backups as $backup ) : ?>
									<tr>
										<td>
											<strong><?php self::local_time_markup( isset( $backup['timestamp'] ) ? (int) $backup['timestamp'] : 0, $backup['date'] ); ?></strong>
										</td>
										<td><code><?php echo esc_html( $backup['name'] ); ?></code></td>
										<td><?php echo esc_html( $backup['size'] ); ?></td>
										<td><?php echo $backup['user'] ? esc_html( $backup['user'] ) : '—'; ?></td>
										<td class="esm-actions">
											<button type="button" class="esm-action-btn esm-restore-btn esm-restore" data-file="<?php echo esc_attr( $backup['name'] ); ?>">
												<span class="esm-action-btn__text"><?php esc_html_e( 'Restore', 'siternet-website-migration' ); ?></span>
												<span class="esm-action-btn__icon" aria-hidden="true">
													<svg class="esm-action-btn__svg" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24">
														<path d="M12 5V2L8 6l4 4V7c3.31 0 6 2.69 6 6 0 1.01-.25 1.97-.7 2.8l1.46 1.46A7.93 7.93 0 0 0 20 13c0-4.42-3.58-8-8-8zm-6 6c0-1.01.25-1.97.7-2.8L5.24 6.74A7.93 7.93 0 0 0 4 13c0 4.42 3.58 8 8 8v3l4-4-4-4v3c-3.31 0-6-2.69-6-6z"></path>
													</svg>
												</span>
											</button>
											<a class="esm-action-btn esm-download-btn" href="<?php echo esc_url( $backup['url'] ); ?>" download="<?php echo esc_attr( $backup['download_name'] ); ?>">
												<span class="esm-action-btn__text"><?php esc_html_e( 'Download', 'siternet-website-migration' ); ?></span>
												<span class="esm-action-btn__icon" aria-hidden="true">
													<svg class="esm-action-btn__svg" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24">
														<path d="M12 16l-4-4h3V4h2v8h3l-4 4zm-4 4h8v2H8v-2z"></path>
													</svg>
												</span>
											</a>
											<button type="button" class="esm-action-btn esm-delete-btn esm-delete" data-file="<?php echo esc_attr( $backup['name'] ); ?>">
												<span class="esm-action-btn__text"><?php esc_html_e( 'Delete', 'siternet-website-migration' ); ?></span>
												<span class="esm-action-btn__icon" aria-hidden="true">
													<svg class="esm-action-btn__svg" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
														<path d="M3 6h18"></path>
														<path d="M19 6v14c0 1-1 2-2 2H7c-1 0-2-1-2-2V6"></path>
														<path d="M8 6V4c0-1 1-2 2-2h4c1 0 2 1 2 2v2"></path>
														<line x1="10" y1="11" x2="10" y2="17"></line>
														<line x1="14" y1="11" x2="14" y2="17"></line>
													</svg>
												</span>
											</button>
										</td>
									</tr>
								<?php endforeach; ?>
							</tbody>
						</table>
					<?php endif; ?>
				</div>
			</section>
			<?php endif; ?>

			<?php if ( 'docs' === $tab ) : ?>
			<section class="esm-panel is-active" id="esm-docs-card">
				<div class="esm-panel-inner esm-docs">
					<p class="esm-kicker"><?php esc_html_e( 'Plugin guide', 'siternet-website-migration' ); ?></p>
					<h2><?php esc_html_e( 'Document', 'siternet-website-migration' ); ?></h2>
					<p><?php esc_html_e( 'This plugin is made to back up, import, and restore full WordPress websites with a simple admin workflow.', 'siternet-website-migration' ); ?></p>

					<div class="esm-doc-grid">
						<div class="esm-doc-card">
							<h3><?php esc_html_e( 'How to use', 'siternet-website-migration' ); ?></h3>
							<ol class="esm-doc-list">
								<li><?php esc_html_e( 'Open the Export tab to create a full backup of the current website.', 'siternet-website-migration' ); ?></li>
								<li><?php esc_html_e( 'Open the Import tab to upload a backup .zip file from your computer.', 'siternet-website-migration' ); ?></li>
								<li><?php esc_html_e( 'Open the Demos tab to export or import selected theme content (images, menus, pages, posts, WooCommerce, users, or a full demo).', 'siternet-website-migration' ); ?></li>
								<li><?php esc_html_e( 'Open the Backups tab to restore, download, or delete backups stored on this host.', 'siternet-website-migration' ); ?></li>
								<li><?php esc_html_e( 'After import or restore is complete, use the View site button if you want to open the website immediately.', 'siternet-website-migration' ); ?></li>
							</ol>
						</div>

						<div class="esm-doc-card">
							<h3><?php esc_html_e( 'Important notes', 'siternet-website-migration' ); ?></h3>
							<ul class="esm-doc-list">
								<li><?php esc_html_e( 'Restore and import will replace the current files and database of this website.', 'siternet-website-migration' ); ?></li>
								<li><?php esc_html_e( 'The PHP ZipArchive extension must be available on the server.', 'siternet-website-migration' ); ?></li>
								<li><?php esc_html_e( 'If plugin upload is blocked by hosting limits, install the plugin through FTP or file manager.', 'siternet-website-migration' ); ?></li>
								<li><?php esc_html_e( 'After restore, stay on this page until it finishes — your login is kept active during import.', 'siternet-website-migration' ); ?></li>
							</ul>
						</div>

						<div class="esm-doc-card">
							<h3><?php esc_html_e( 'Ready-made demos for themes', 'siternet-website-migration' ); ?></h3>
							<p><?php esc_html_e( 'A theme can ship demos that users import with one click from the Demos tab.', 'siternet-website-migration' ); ?></p>
							<ol>
								<li><?php esc_html_e( 'Export a demo pack from the Demos tab.', 'siternet-website-migration' ); ?></li>
								<li><?php esc_html_e( 'Put the .zip in a theme-demos folder inside the theme (or its parent theme).', 'siternet-website-migration' ); ?></li>
								<li><?php esc_html_e( 'Optional: add a screenshot with the same name (demo.jpg for demo.zip), or a demos.json with file, title, description, screenshot, and preview for each demo.', 'siternet-website-migration' ); ?></li>
							</ol>
						</div>

						<div class="esm-doc-card">
							<h3><?php esc_html_e( 'Developer', 'siternet-website-migration' ); ?></h3>
							<p><strong><?php esc_html_e( 'Siternet', 'siternet-website-migration' ); ?></strong></p>
							<p><?php esc_html_e( 'Developer and publisher of this website backup and migration plugin.', 'siternet-website-migration' ); ?></p>
							<p><a href="https://www.siternet.com" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'www.siternet.com', 'siternet-website-migration' ); ?></a></p>
						</div>

						<div class="esm-doc-card esm-doc-card--review">
							<h3><?php esc_html_e( 'Rate this plugin', 'siternet-website-migration' ); ?></h3>
							<p class="esm-review-stars" aria-label="<?php esc_attr_e( 'Five stars', 'siternet-website-migration' ); ?>">★★★★★</p>
							<p><?php esc_html_e( 'If this plugin helped you migrate a site, please leave a star rating and short review on WordPress.org. Reviews are the only way plugins get ranked and discovered in the directory.', 'siternet-website-migration' ); ?></p>
							<p>
								<a class="button button-primary" href="<?php echo esc_url( self::review_url() ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Write a review', 'siternet-website-migration' ); ?></a>
								<a class="button" href="<?php echo esc_url( self::plugin_directory_url() ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'View on WordPress.org', 'siternet-website-migration' ); ?></a>
							</p>
						</div>
					</div>
				</div>
			</section>
			<?php endif; ?>

			<p class="esm-credit">
				<a href="https://www.siternet.com" target="_blank" rel="noopener noreferrer">Siternet</a>
				· www.siternet.com
				· <a href="<?php echo esc_url( self::review_url() ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( '★★★★★ Rate us', 'siternet-website-migration' ); ?></a>
			</p>
		</div>
		<?php
	}
}
