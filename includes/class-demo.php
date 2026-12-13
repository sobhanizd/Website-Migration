<?php
/**
 * Selective theme demo export / import (content packs, not full-site wipe).
 *
 * @package SiternetWebsiteMigration
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery -- Demo pack export/import needs direct queries on validated content.

class SITEWEMI_Demo {

	const MANIFEST_PLUGIN = 'siternet-website-migration';
	const MANIFEST_TYPE   = 'demo';
	const CONTENT_FILE    = 'demo-content.json';
	const MEDIA_DIR       = 'media';
	const THEME_DEMOS_DIR = 'theme-demos';

	/**
	 * Available demo packages.
	 *
	 * @return array<string,array{label:string,desc:string}>
	 */
	public static function packages() {
		$packs = array(
			'images'   => array(
				'label' => __( 'Images', 'siternet-website-migration' ),
				'desc'  => __( 'Media Library uploads only.', 'siternet-website-migration' ),
			),
			'menus'    => array(
				'label' => __( 'Menus', 'siternet-website-migration' ),
				'desc'  => __( 'WordPress navigation menus and locations.', 'siternet-website-migration' ),
			),
			'pages'    => array(
				'label' => __( 'Pages', 'siternet-website-migration' ),
				'desc'  => __( 'All pages (featured images included).', 'siternet-website-migration' ),
			),
			'posts'    => array(
				'label' => __( 'Posts + images', 'siternet-website-migration' ),
				'desc'  => __( 'Blog posts with featured and attached images.', 'siternet-website-migration' ),
			),
			'products' => array(
				'label' => __( 'WooCommerce', 'siternet-website-migration' ),
				'desc'  => __( 'Products, images, store settings, and order history.', 'siternet-website-migration' ),
			),
			'users'    => array(
				'label' => __( 'Users', 'siternet-website-migration' ),
				'desc'  => __( 'User accounts (passwords preserved as hashes).', 'siternet-website-migration' ),
			),
			'full'     => array(
				'label' => __( 'Full theme demo', 'siternet-website-migration' ),
				'desc'  => __( 'Everything above plus Customizer, widgets, and front-page settings.', 'siternet-website-migration' ),
			),
		);

		return $packs;
	}

	public static function init() {
		add_action( 'wp_ajax_sitewemi_demo_export_start', array( __CLASS__, 'ajax_export_start' ) );
		add_action( 'wp_ajax_sitewemi_demo_export_step', array( __CLASS__, 'ajax_export_step' ) );
		add_action( 'wp_ajax_nopriv_sitewemi_demo_export_step', array( __CLASS__, 'ajax_export_step' ) );
		add_action( 'wp_ajax_sitewemi_demo_import_start', array( __CLASS__, 'ajax_import_start' ) );
		add_action( 'wp_ajax_sitewemi_theme_demo_import_start', array( __CLASS__, 'ajax_theme_import_start' ) );
		add_action( 'wp_ajax_sitewemi_demo_import_step', array( __CLASS__, 'ajax_import_step' ) );
		add_action( 'wp_ajax_nopriv_sitewemi_demo_import_step', array( __CLASS__, 'ajax_import_step' ) );
		add_action( 'wp_ajax_sitewemi_demo_delete', array( __CLASS__, 'ajax_delete' ) );
		add_action( 'admin_post_sitewemi_demo_download', array( __CLASS__, 'download' ) );
	}

	/**
	 * @param array $raw
	 * @return string[]
	 */
	public static function normalize_packages( $raw ) {
		$allowed = array_keys( self::packages() );
		$out     = array();
		if ( ! is_array( $raw ) ) {
			$raw = array_filter( array_map( 'trim', explode( ',', (string) $raw ) ) );
		}
		foreach ( $raw as $pack ) {
			$pack = sanitize_key( (string) $pack );
			if ( in_array( $pack, $allowed, true ) ) {
				$out[] = $pack;
			}
		}
		$out = array_values( array_unique( $out ) );
		if ( in_array( 'full', $out, true ) ) {
			return array( 'full' );
		}
		return $out;
	}

	/**
	 * Expand "full" into concrete packages used by collectors.
	 *
	 * @param string[] $packages
	 * @return string[]
	 */
	public static function expand_packages( $packages ) {
		if ( in_array( 'full', $packages, true ) ) {
			return array( 'images', 'menus', 'pages', 'posts', 'products', 'users', 'theme' );
		}
		return $packages;
	}

	public static function demos_dir() {
		$dir = trailingslashit( SITEWEMI_Job::dir() ) . 'demos';
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}
		return $dir;
	}

	/**
	 * @return array<int,array<string,mixed>>
	 */
	public static function demos() {
		$dir  = self::demos_dir();
		$list = array();
		$files = glob( $dir . '/*.zip' );
		if ( ! is_array( $files ) ) {
			return $list;
		}
		rsort( $files );
		foreach ( $files as $path ) {
			$meta = self::read_meta( $path );
			$list[] = array(
				'name'          => basename( $path ),
				'download_name' => basename( $path ),
				'size'          => size_format( (int) filesize( $path ) ),
				'timestamp'     => (int) filemtime( $path ),
				'date'          => gmdate( 'Y-m-d H:i', (int) filemtime( $path ) ) . ' UTC',
				'url'           => admin_url( 'admin-post.php?action=sitewemi_demo_download&file=' . rawurlencode( basename( $path ) ) . '&_wpnonce=' . wp_create_nonce( 'sitewemi_demo_download' ) ),
				'packages'      => isset( $meta['packages'] ) ? (array) $meta['packages'] : array(),
				'user'          => isset( $meta['user'] ) ? (string) $meta['user'] : '',
			);
		}
		return $list;
	}

	/**
	 * Ready-made demo packs shipped by the active theme (and its parent theme).
	 *
	 * A theme adds a "theme-demos" folder with demo pack .zip files exported from the
	 * Demos tab. An optional theme-demos/demos.json lists them with extra details:
	 * [{"file":"agency.zip","title":"Agency","description":"…","screenshot":"agency.jpg","preview":"https://…"}]
	 * Without demos.json every .zip in the folder is listed.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public static function theme_demos() {
		if ( ! function_exists( 'wp_get_theme' ) ) {
			return array();
		}

		$themes = array( wp_get_theme() );
		$parent = $themes[0]->parent();
		if ( $parent ) {
			$themes[] = $parent;
		}

		$list = array();
		foreach ( $themes as $theme ) {
			$slug = $theme->get_stylesheet();
			$dir  = wp_normalize_path( trailingslashit( $theme->get_stylesheet_directory() ) . self::THEME_DEMOS_DIR );
			$base = is_dir( $dir ) ? realpath( $dir ) : false;
			if ( ! $base ) {
				continue;
			}
			$base = wp_normalize_path( $base );
			$url  = trailingslashit( $theme->get_stylesheet_directory_uri() ) . self::THEME_DEMOS_DIR . '/';

			$entries = array();
			$index   = $dir . '/demos.json';
			if ( is_readable( $index ) ) {
				$decoded = json_decode( (string) file_get_contents( $index ), true );
				if ( is_array( $decoded ) ) {
					$entries = isset( $decoded['demos'] ) && is_array( $decoded['demos'] ) ? $decoded['demos'] : $decoded;
				}
			} else {
				foreach ( (array) glob( $dir . '/*.zip' ) as $zip_path ) {
					$entries[] = array( 'file' => basename( $zip_path ) );
				}
			}

			foreach ( $entries as $entry ) {
				if ( ! is_array( $entry ) || empty( $entry['file'] ) || ! is_string( $entry['file'] ) ) {
					continue;
				}
				$file = self::theme_demo_file( $base, $entry['file'] );
				if ( ! $file ) {
					continue;
				}
				$manifest = self::read_pack_manifest( $file );
				if ( ! $manifest ) {
					continue;
				}

				$name       = pathinfo( $file, PATHINFO_FILENAME );
				$screenshot = '';
				$candidates = ! empty( $entry['screenshot'] ) && is_string( $entry['screenshot'] )
					? array( $entry['screenshot'] )
					: array( $name . '.jpg', $name . '.png', $name . '.webp' );
				foreach ( $candidates as $candidate ) {
					if ( self::theme_demo_file( $base, $candidate, array( 'jpg', 'jpeg', 'png', 'webp', 'gif' ) ) ) {
						$screenshot = $url . rawurlencode( basename( $candidate ) );
						break;
					}
				}

				$list[] = array(
					'id'          => $slug . '/' . basename( $file ),
					'theme'       => $theme->get( 'Name' ),
					'title'       => ! empty( $entry['title'] ) ? (string) $entry['title'] : ucwords( str_replace( array( '-', '_' ), ' ', $name ) ),
					'description' => ! empty( $entry['description'] ) ? (string) $entry['description'] : '',
					'screenshot'  => $screenshot,
					'preview'     => ! empty( $entry['preview'] ) ? esc_url_raw( (string) $entry['preview'] ) : '',
					'packages'    => isset( $manifest['packages'] ) ? self::normalize_packages( $manifest['packages'] ) : array(),
					'path'        => $file,
				);
			}
		}

		return $list;
	}

	/**
	 * A file inside a theme's demo folder (never outside it).
	 *
	 * @param string   $base       Real path of the theme-demos folder.
	 * @param string   $file       File name from demos.json.
	 * @param string[] $extensions Allowed extensions.
	 * @return string Real path, or '' when missing or outside the folder.
	 */
	private static function theme_demo_file( $base, $file, $extensions = array( 'zip' ) ) {
		$file = basename( str_replace( '\\', '/', $file ) );
		if ( '' === $file || ! in_array( strtolower( pathinfo( $file, PATHINFO_EXTENSION ) ), $extensions, true ) ) {
			return '';
		}
		$real = realpath( $base . '/' . $file );
		if ( ! $real || ! is_file( $real ) ) {
			return '';
		}
		$real = wp_normalize_path( $real );
		return 0 === strpos( $real, trailingslashit( $base ) ) ? $real : '';
	}

	/**
	 * Manifest of a demo pack, or null when the zip is not one.
	 *
	 * @param string $path
	 * @return array|null
	 */
	private static function read_pack_manifest( $path ) {
		$zip = SITEWEMI_Archive::open_read( $path );
		if ( is_wp_error( $zip ) ) {
			return null;
		}
		$raw = SITEWEMI_Archive::read_entry( $zip, 'manifest.json' );
		$zip->close();

		$manifest = json_decode( (string) $raw, true );
		if ( ! is_array( $manifest ) || empty( $manifest['type'] ) || self::MANIFEST_TYPE !== $manifest['type'] ) {
			return null;
		}
		return $manifest;
	}

	/**
	 * @param string $path
	 * @return array
	 */
	private static function read_meta( $path ) {
		$meta_file = $path . '.json';
		if ( ! is_readable( $meta_file ) ) {
			return array();
		}
		$data = json_decode( (string) file_get_contents( $meta_file ), true );
		return is_array( $data ) ? $data : array();
	}

	private static function guard() {
		if ( ! SITEWEMI_Plugin::current_user_can() ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'siternet-website-migration' ) ), 403 );
		}
		check_ajax_referer( 'sitewemi_admin', 'nonce' );
	}

	public static function ajax_export_start() {
		self::guard();
		SITEWEMI_Plugin::boost();

		if ( is_multisite() ) {
			wp_send_json_error( array( 'message' => __( 'Multisite is not supported in this version.', 'siternet-website-migration' ) ) );
		}
		if ( ! SITEWEMI_Archive::zip_available() ) {
			wp_send_json_error( array( 'message' => __( 'PHP ZipArchive is required. Ask your host to enable the zip extension.', 'siternet-website-migration' ) ) );
		}

		$packages = self::normalize_packages( isset( $_POST['packages'] ) ? wp_unslash( $_POST['packages'] ) : array() ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		if ( empty( $packages ) ) {
			wp_send_json_error( array( 'message' => __( 'Select at least one demo package to export.', 'siternet-website-migration' ) ) );
		}

		$user = wp_get_current_user();
		$job  = SITEWEMI_Job::create(
			'demo_export',
			array(
				'packages'         => $packages,
				'expanded'         => self::expand_packages( $packages ),
				'attachment_ids'   => array(),
				'post_ids'         => array(),
				'user_ids'         => array(),
				'media_list'       => '',
				'media_offset'     => 0,
				'operator_user_id' => $user && $user->ID ? (int) $user->ID : 0,
			)
		);
		if ( is_wp_error( $job ) ) {
			wp_send_json_error( array( 'message' => $job->get_error_message() ) );
		}

		$tmp = SITEWEMI_Job::dir() . '/tmp/demo-' . $job['id'];
		wp_mkdir_p( $tmp );
		wp_mkdir_p( $tmp . '/' . self::MEDIA_DIR );

		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		$host = $host ? sanitize_file_name( $host ) : 'site';
		$name = 'demo-' . $host . '-' . implode( '-', $packages ) . '-' . gmdate( 'Y-m-d-His' ) . '.zip';
		$name = sanitize_file_name( $name );

		$job['data']['tmp_dir']    = $tmp;
		$job['data']['zip_file']   = self::demos_dir() . '/' . $name;
		$job['data']['file_name']  = $name;
		$job['data']['media_list'] = $tmp . '/media.txt';
		$job['step']               = 'collect';
		$job['progress']           = 2;
		$job['message']            = __( 'Collecting demo content…', 'siternet-website-migration' );
		SITEWEMI_Job::save( $job );

		wp_send_json_success(
			array(
				'job_id'     => $job['id'],
				'job_secret' => $job['secret'],
				'message'    => $job['message'],
				'progress'   => $job['progress'],
			)
		);
	}

	public static function ajax_export_step() {
		SITEWEMI_Plugin::boost();

		$job = self::job_from_request();
		if ( ! $job || 'demo_export' !== $job['type'] ) {
			wp_send_json_error( array( 'message' => __( 'Demo export job not found.', 'siternet-website-migration' ) ) );
		}

		SITEWEMI_Plugin::refresh_operator_session(
			isset( $job['data']['operator_user_id'] ) ? (int) $job['data']['operator_user_id'] : 0
		);

		try {
			switch ( $job['step'] ) {
				case 'collect':
					$job = self::export_collect( $job );
					break;
				case 'write':
					$job = self::export_write( $job );
					break;
				case 'media':
					$job = self::export_media_batch( $job );
					break;
				case 'pack':
					$job = self::export_pack( $job );
					break;
				default:
					$job['error'] = __( 'Unknown demo export step.', 'siternet-website-migration' );
			}
		} catch ( Exception $e ) {
			$job['error'] = $e->getMessage();
		}

		SITEWEMI_Plugin::refresh_operator_session(
			isset( $job['data']['operator_user_id'] ) ? (int) $job['data']['operator_user_id'] : 0
		);
		SITEWEMI_Job::save( $job );

		if ( ! empty( $job['error'] ) ) {
			wp_send_json_error( array( 'message' => $job['error'] ) );
		}

		wp_send_json_success(
			array(
				'done'     => ( 'done' === $job['step'] ),
				'progress' => (int) $job['progress'],
				'message'  => $job['message'],
				'step'     => $job['step'],
				'download' => ! empty( $job['data']['file_name'] ) ? $job['data']['file_name'] : '',
				'nonce'    => wp_create_nonce( 'sitewemi_admin' ),
			)
		);
	}

	public static function ajax_import_start() {
		self::guard();
		SITEWEMI_Plugin::boost();

		$upload_id = SITEWEMI_Plugin::job_request_string( 'upload_id' );
		$path      = SITEWEMI_Job::dir() . '/tmp/upload-' . sanitize_file_name( $upload_id ) . '/backup.zip';
		if ( ! is_readable( $path ) ) {
			wp_send_json_error( array( 'message' => __( 'Uploaded demo file not found. Please try again.', 'siternet-website-migration' ) ) );
		}

		self::begin_import_job( $path, $upload_id );
	}

	/**
	 * Import one of the active theme's ready-made demos. The theme's zip is read in place and never deleted.
	 */
	public static function ajax_theme_import_start() {
		self::guard();
		SITEWEMI_Plugin::boost();

		$id   = SITEWEMI_Plugin::job_request_string( 'demo' );
		$path = '';
		foreach ( self::theme_demos() as $demo ) {
			if ( $demo['id'] === $id ) {
				$path = $demo['path'];
				break;
			}
		}
		if ( '' === $path ) {
			wp_send_json_error( array( 'message' => __( 'This theme demo is no longer available. Reload the page and try again.', 'siternet-website-migration' ) ) );
		}

		self::begin_import_job( $path, '' );
	}

	/**
	 * Create a demo import job for a demo pack and send its id to the browser.
	 *
	 * @param string $path      Demo pack .zip.
	 * @param string $upload_id Upload folder to remove afterwards ('' keeps the file).
	 */
	private static function begin_import_job( $path, $upload_id ) {
		$zip = SITEWEMI_Archive::open_read( $path );
		if ( is_wp_error( $zip ) ) {
			wp_send_json_error( array( 'message' => $zip->get_error_message() ) );
		}
		$zip->close();

		$manifest = self::read_pack_manifest( $path );
		if ( ! $manifest ) {
			wp_send_json_error( array( 'message' => __( 'This file is not a Siternet demo pack. Export a demo from the Demos tab first.', 'siternet-website-migration' ) ) );
		}

		$user = wp_get_current_user();
		$job  = SITEWEMI_Job::create(
			'demo_import',
			array(
				'archive'          => $path,
				'upload_id'        => $upload_id,
				'extract_dir'      => SITEWEMI_Job::dir() . '/tmp/demo-extract-' . wp_generate_password( 8, false, false ),
				'manifest'         => $manifest,
				'packages'         => isset( $manifest['packages'] ) ? self::normalize_packages( $manifest['packages'] ) : array(),
				'id_map'           => array(
					'posts' => array(),
					'terms' => array(),
					'users' => array(),
				),
				'old_url'          => untrailingslashit( isset( $manifest['home'] ) ? $manifest['home'] : '' ),
				'new_url'          => untrailingslashit( home_url() ),
				'operator_user_id' => $user && $user->ID ? (int) $user->ID : 0,
			)
		);
		if ( is_wp_error( $job ) ) {
			wp_send_json_error( array( 'message' => $job->get_error_message() ) );
		}

		wp_mkdir_p( $job['data']['extract_dir'] );
		$job['step']     = 'extract';
		$job['progress'] = 2;
		$job['message']  = __( 'Extracting demo pack…', 'siternet-website-migration' );
		SITEWEMI_Job::save( $job );

		wp_send_json_success(
			array(
				'job_id'     => $job['id'],
				'job_secret' => $job['secret'],
				'message'    => $job['message'],
				'progress'   => $job['progress'],
			)
		);
	}

	public static function ajax_import_step() {
		SITEWEMI_Plugin::boost();

		$job = self::job_from_request();
		if ( ! $job || 'demo_import' !== $job['type'] ) {
			wp_send_json_error( array( 'message' => __( 'Demo import job not found.', 'siternet-website-migration' ) ) );
		}

		SITEWEMI_Plugin::refresh_operator_session(
			isset( $job['data']['operator_user_id'] ) ? (int) $job['data']['operator_user_id'] : 0
		);

		if ( ! SITEWEMI_Job::acquire_step_lock( $job['id'] ) ) {
			wp_send_json_success(
				array(
					'done'     => false,
					'progress' => (int) $job['progress'],
					'message'  => __( 'Previous step still running, waiting…', 'siternet-website-migration' ),
					'step'     => $job['step'],
					'nonce'    => wp_create_nonce( 'sitewemi_admin' ),
				)
			);
		}

		try {
			switch ( $job['step'] ) {
				case 'extract':
					$job = self::import_extract( $job );
					break;
				case 'media':
					$job = self::import_media( $job );
					break;
				case 'content':
					$job = self::import_content( $job );
					break;
				case 'finish':
					$job = self::import_finish( $job );
					break;
				default:
					$job['error'] = __( 'Unknown demo import step.', 'siternet-website-migration' );
			}
		} catch ( Exception $e ) {
			$job['error'] = $e->getMessage();
		}

		SITEWEMI_Plugin::refresh_operator_session(
			isset( $job['data']['operator_user_id'] ) ? (int) $job['data']['operator_user_id'] : 0
		);
		SITEWEMI_Job::save( $job );
		SITEWEMI_Job::release_step_lock( $job['id'] );

		if ( ! empty( $job['error'] ) ) {
			wp_send_json_error( array( 'message' => $job['error'] ) );
		}

		wp_send_json_success(
			array(
				'done'     => ( 'done' === $job['step'] ),
				'progress' => (int) $job['progress'],
				'message'  => $job['message'],
				'step'     => $job['step'],
				'nonce'    => wp_create_nonce( 'sitewemi_admin' ),
			)
		);
	}

	public static function ajax_delete() {
		self::guard();
		$file = basename( SITEWEMI_Plugin::job_request_string( 'file' ) );
		$path = self::demos_dir() . '/' . $file;
		$base = realpath( self::demos_dir() );
		$real = is_file( $path ) ? realpath( $path ) : false;
		if ( ! $file || ! $real || ! $base || 0 !== strpos( $real, $base ) ) {
			wp_send_json_error( array( 'message' => __( 'Demo file not found.', 'siternet-website-migration' ) ) );
		}
		wp_delete_file( $path );
		if ( is_file( $path . '.json' ) ) {
			wp_delete_file( $path . '.json' );
		}
		wp_send_json_success();
	}

	public static function download() {
		if ( ! SITEWEMI_Plugin::current_user_can() ) {
			wp_die( esc_html__( 'Permission denied.', 'siternet-website-migration' ) );
		}
		check_admin_referer( 'sitewemi_demo_download' );
		$file = isset( $_GET['file'] ) ? basename( sanitize_text_field( wp_unslash( $_GET['file'] ) ) ) : '';
		$path = self::demos_dir() . '/' . $file;
		$base = realpath( self::demos_dir() );
		$real = is_file( $path ) ? realpath( $path ) : false;
		if ( ! $file || ! $real || ! $base || 0 !== strpos( $real, $base ) ) {
			wp_die( esc_html__( 'Demo file not found.', 'siternet-website-migration' ) );
		}
		nocache_headers();
		header( 'Content-Type: application/zip' );
		header( 'Content-Disposition: attachment; filename="' . $file . '"' );
		header( 'Content-Length: ' . (string) filesize( $path ) );
		readfile( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile
		exit;
	}

	/**
	 * @return array|null
	 */
	private static function job_from_request() {
		$id     = SITEWEMI_Plugin::job_request_string( 'job_id' );
		$secret = SITEWEMI_Plugin::job_request_string( 'job_secret' );
		return SITEWEMI_Job::authenticate( $id, $secret );
	}

	/**
	 * @param array $job
	 * @return array
	 */
	private static function export_collect( $job ) {
		$expanded = isset( $job['data']['expanded'] ) ? (array) $job['data']['expanded'] : array();
		$post_ids = array();
		$att_ids  = array();
		$user_ids = array();

		if ( in_array( 'pages', $expanded, true ) ) {
			$post_ids = array_merge( $post_ids, self::ids_for_post_type( 'page' ) );
		}
		if ( in_array( 'posts', $expanded, true ) ) {
			$post_ids = array_merge( $post_ids, self::ids_for_post_type( 'post' ) );
		}
		if ( in_array( 'products', $expanded, true ) ) {
			$post_ids = array_merge(
				$post_ids,
				self::ids_for_post_type( 'product' ),
				self::ids_for_post_type( 'product_variation' ),
				self::ids_for_post_type( 'shop_order' ),
				self::ids_for_post_type( 'shop_order_refund' ),
				self::ids_for_post_type( 'shop_coupon' )
			);
			// HPOS orders are handled via content payload options/meta later.
		}
		if ( in_array( 'menus', $expanded, true ) ) {
			$post_ids = array_merge( $post_ids, self::ids_for_post_type( 'nav_menu_item' ) );
		}
		if ( in_array( 'images', $expanded, true ) || in_array( 'pages', $expanded, true ) || in_array( 'posts', $expanded, true ) || in_array( 'products', $expanded, true ) ) {
			$att_ids = array_merge( $att_ids, self::ids_for_post_type( 'attachment' ) );
		}

		$post_ids = array_values( array_unique( array_map( 'intval', $post_ids ) ) );
		$att_ids  = array_values( array_unique( array_map( 'intval', $att_ids ) ) );

		// Always pull featured / gallery / content images for selected posts.
		foreach ( $post_ids as $pid ) {
			$att_ids = array_merge( $att_ids, self::attachment_ids_for_post( $pid ) );
		}
		$att_ids = array_values( array_unique( array_filter( array_map( 'intval', $att_ids ) ) ) );

		if ( in_array( 'users', $expanded, true ) || in_array( 'posts', $expanded, true ) || in_array( 'pages', $expanded, true ) || in_array( 'products', $expanded, true ) ) {
			$user_ids = self::collect_user_ids( $post_ids, in_array( 'users', $expanded, true ) );
		}

		$job['data']['post_ids']       = $post_ids;
		$job['data']['attachment_ids'] = $att_ids;
		$job['data']['user_ids']       = $user_ids;
		$job['step']                   = 'write';
		$job['progress']               = 15;
		$job['message']                = __( 'Writing demo content…', 'siternet-website-migration' );
		return $job;
	}

	/**
	 * @param array $job
	 * @return array
	 */
	private static function export_write( $job ) {
		$expanded = (array) $job['data']['expanded'];
		$payload  = array(
			'version'     => SITEWEMI_VERSION,
			'packages'    => $job['data']['packages'],
			'generated'   => gmdate( 'c' ),
			'users'       => array(),
			'terms'       => array(),
			'term_meta'   => array(),
			'term_relationships' => array(),
			'posts'       => array(),
			'postmeta'    => array(),
			'comments'    => array(),
			'menus'       => array(),
			'menu_locations' => array(),
			'options'     => array(),
			'attachments' => array(),
		);

		if ( ! empty( $job['data']['user_ids'] ) ) {
			$payload['users'] = self::export_users( $job['data']['user_ids'] );
		}

		$taxonomies = array( 'category', 'post_tag', 'nav_menu' );
		if ( in_array( 'products', $expanded, true ) ) {
			$taxonomies = array_merge(
				$taxonomies,
				array( 'product_cat', 'product_tag', 'product_shipping_class', 'pa_color', 'pa_size' )
			);
			// Include all product attribute taxonomies.
			$taxonomies = array_merge( $taxonomies, self::product_attribute_taxonomies() );
		}
		$taxonomies = array_values( array_unique( $taxonomies ) );

		$need_terms = array_intersect( $expanded, array( 'menus', 'pages', 'posts', 'products', 'theme' ) );
		if ( $need_terms ) {
			$payload['terms']     = self::export_terms( $taxonomies );
			$payload['term_meta'] = self::export_term_meta( wp_list_pluck( $payload['terms'], 'term_id' ) );
		}

		$all_post_ids = array_values(
			array_unique(
				array_merge(
					(array) $job['data']['post_ids'],
					(array) $job['data']['attachment_ids']
				)
			)
		);
		$payload['posts']    = self::export_posts( $all_post_ids );
		$payload['postmeta'] = self::export_postmeta( $all_post_ids );
		$payload['term_relationships'] = self::export_term_relationships( $all_post_ids );

		if ( in_array( 'products', $expanded, true ) ) {
			$payload['comments'] = self::export_comments_for_posts( $all_post_ids );
			$payload['options']  = array_merge( $payload['options'], self::export_woo_options() );
		}

		if ( in_array( 'menus', $expanded, true ) || in_array( 'theme', $expanded, true ) ) {
			$payload['menu_locations'] = get_theme_mod( 'nav_menu_locations', array() );
			if ( ! is_array( $payload['menu_locations'] ) ) {
				$payload['menu_locations'] = array();
			}
		}

		if ( in_array( 'theme', $expanded, true ) ) {
			$payload['options'] = array_merge( $payload['options'], self::export_theme_options() );
		}

		// Attachment file map for media step.
		$media_lines = array();
		foreach ( (array) $job['data']['attachment_ids'] as $aid ) {
			$file = get_post_meta( $aid, '_wp_attached_file', true );
			if ( ! is_string( $file ) || '' === $file ) {
				continue;
			}
			$abs = self::uploads_path( $file );
			if ( $abs && is_readable( $abs ) ) {
				$media_lines[] = $file;
				$payload['attachments'][] = array(
					'ID'   => (int) $aid,
					'file' => $file,
				);
			}
		}
		file_put_contents( $job['data']['media_list'], implode( "\n", $media_lines ) );

		$content_path = $job['data']['tmp_dir'] . '/' . self::CONTENT_FILE;
		$json         = wp_json_encode( $payload );
		if ( false === $json ) {
			$job['error'] = __( 'Could not encode demo content.', 'siternet-website-migration' );
			return $job;
		}
		file_put_contents( $content_path, $json );

		$job['step']     = 'media';
		$job['progress'] = 45;
		$job['message']  = __( 'Copying media files…', 'siternet-website-migration' );
		$job['data']['media_offset'] = 0;
		return $job;
	}

	/**
	 * @param array $job
	 * @return array
	 */
	private static function export_media_batch( $job ) {
		$list = is_readable( $job['data']['media_list'] ) ? file( $job['data']['media_list'], FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES ) : array();
		if ( ! is_array( $list ) ) {
			$list = array();
		}
		$offset = (int) $job['data']['media_offset'];
		$total  = count( $list );
		$start  = microtime( true );
		$dest_root = $job['data']['tmp_dir'] . '/' . self::MEDIA_DIR;

		while ( $offset < $total && ! SITEWEMI_Plugin::should_yield( $start, 'export' ) ) {
			$rel = ltrim( str_replace( '\\', '/', (string) $list[ $offset ] ), '/' );
			$src = self::uploads_path( $rel );
			if ( $src && is_readable( $src ) ) {
				$dest = $dest_root . '/' . $rel;
				wp_mkdir_p( dirname( $dest ) );
				if ( ! is_file( $dest ) ) {
					copy( $src, $dest );
				}
				// Also copy resized variants in the same folder matching basename-* .
				self::copy_attachment_sizes( $src, dirname( $dest ) );
			}
			$offset++;
		}

		$job['data']['media_offset'] = $offset;
		if ( $offset >= $total ) {
			$job['step']     = 'pack';
			$job['progress'] = 80;
			$job['message']  = __( 'Packing demo zip…', 'siternet-website-migration' );
			return $job;
		}

		$job['progress'] = 45 + (int) floor( ( $offset / max( 1, $total ) ) * 30 );
		$job['message']  = sprintf(
			/* translators: 1: current file, 2: total files */
			__( 'Copying media (%1$d/%2$d)…', 'siternet-website-migration' ),
			min( $offset, $total ),
			$total
		);
		return $job;
	}

	/**
	 * @param array $job
	 * @return array
	 */
	private static function export_pack( $job ) {
		$zip = SITEWEMI_Archive::open_write( $job['data']['zip_file'] );
		if ( is_wp_error( $zip ) ) {
			$job['error'] = $zip->get_error_message();
			return $job;
		}

		$manifest = array(
			'plugin'   => self::MANIFEST_PLUGIN,
			'type'     => self::MANIFEST_TYPE,
			'version'  => SITEWEMI_VERSION,
			'packages' => $job['data']['packages'],
			'home'     => untrailingslashit( home_url() ),
			'siteurl'  => untrailingslashit( site_url() ),
			'created'  => gmdate( 'c' ),
		);
		$manifest_path = $job['data']['tmp_dir'] . '/manifest.json';
		file_put_contents( $manifest_path, wp_json_encode( $manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
		$zip->addFile( $manifest_path, 'manifest.json' );

		$content = $job['data']['tmp_dir'] . '/' . self::CONTENT_FILE;
		if ( is_readable( $content ) ) {
			$zip->addFile( $content, self::CONTENT_FILE );
		}

		$media_root = $job['data']['tmp_dir'] . '/' . self::MEDIA_DIR;
		self::zip_add_dir( $zip, $media_root, self::MEDIA_DIR );
		$zip->close();

		$user = wp_get_current_user();
		file_put_contents(
			$job['data']['zip_file'] . '.json',
			wp_json_encode(
				array(
					'packages' => $job['data']['packages'],
					'user'     => $user ? $user->user_login : '',
					'created'  => gmdate( 'c' ),
				)
			)
		);

		SITEWEMI_Job::rrmdir( $job['data']['tmp_dir'] );
		SITEWEMI_Admin::maybe_ask_for_review();

		$job['step']     = 'done';
		$job['progress'] = 100;
		$job['message']  = __( 'Demo pack ready.', 'siternet-website-migration' );
		return $job;
	}

	/**
	 * @param array $job
	 * @return array
	 */
	private static function import_extract( $job ) {
		$path = $job['data']['archive'];
		$dest = $job['data']['extract_dir'];
		$zip  = SITEWEMI_Archive::open_read( $path );
		if ( is_wp_error( $zip ) ) {
			$job['error'] = $zip->get_error_message();
			return $job;
		}
		$ok = $zip->extractTo( $dest );
		$zip->close();
		if ( ! $ok ) {
			$job['error'] = __( 'Could not extract the demo pack.', 'siternet-website-migration' );
			return $job;
		}
		$job['step']     = 'media';
		$job['progress'] = 25;
		$job['message']  = __( 'Importing media…', 'siternet-website-migration' );
		return $job;
	}

	/**
	 * @param array $job
	 * @return array
	 */
	private static function import_media( $job ) {
		$src_root = trailingslashit( $job['data']['extract_dir'] ) . self::MEDIA_DIR;
		if ( is_dir( $src_root ) ) {
			$uploads = wp_upload_dir( null, false );
			$basedir = ! empty( $uploads['basedir'] ) ? wp_normalize_path( $uploads['basedir'] ) : '';
			if ( $basedir ) {
				self::copy_dir_recursive( $src_root, $basedir );
			}
		}
		$job['step']     = 'content';
		$job['progress'] = 55;
		$job['message']  = __( 'Importing demo content…', 'siternet-website-migration' );
		return $job;
	}

	/**
	 * @param array $job
	 * @return array
	 */
	private static function import_content( $job ) {
		$file = trailingslashit( $job['data']['extract_dir'] ) . self::CONTENT_FILE;
		if ( ! is_readable( $file ) ) {
			$job['error'] = __( 'Demo content file is missing.', 'siternet-website-migration' );
			return $job;
		}
		$data = json_decode( (string) file_get_contents( $file ), true );
		if ( ! is_array( $data ) ) {
			$job['error'] = __( 'Demo content is invalid.', 'siternet-website-migration' );
			return $job;
		}

		$old = untrailingslashit( (string) $job['data']['old_url'] );
		$new = untrailingslashit( (string) $job['data']['new_url'] );

		$id_map = array(
			'users' => array(),
			'terms' => array(),
			'posts' => array(),
		);

		if ( ! empty( $data['users'] ) && is_array( $data['users'] ) ) {
			$id_map['users'] = self::import_users( $data['users'] );
		}
		if ( ! empty( $data['terms'] ) && is_array( $data['terms'] ) ) {
			$id_map['terms'] = self::import_terms( $data['terms'], isset( $data['term_meta'] ) ? $data['term_meta'] : array() );
		}
		if ( ! empty( $data['posts'] ) && is_array( $data['posts'] ) ) {
			$id_map['posts'] = self::import_posts( $data['posts'], isset( $data['postmeta'] ) ? $data['postmeta'] : array(), $id_map, $old, $new );
		}
		if ( ! empty( $data['term_relationships'] ) && is_array( $data['term_relationships'] ) ) {
			self::import_term_relationships( $data['term_relationships'], $id_map );
		}
		if ( ! empty( $data['comments'] ) && is_array( $data['comments'] ) ) {
			self::import_comments( $data['comments'], $id_map );
		}
		if ( ! empty( $data['options'] ) && is_array( $data['options'] ) ) {
			self::import_options( $data['options'], $id_map, $old, $new );
		}
		if ( ! empty( $data['menu_locations'] ) && is_array( $data['menu_locations'] ) ) {
			self::import_menu_locations( $data['menu_locations'], $id_map );
		}

		$job['data']['id_map'] = $id_map;
		$job['step']           = 'finish';
		$job['progress']       = 90;
		$job['message']        = __( 'Finishing demo import…', 'siternet-website-migration' );
		return $job;
	}

	/**
	 * @param array $job
	 * @return array
	 */
	private static function import_finish( $job ) {
		if ( function_exists( 'wp_cache_flush' ) ) {
			wp_cache_flush();
		}
		if ( function_exists( 'flush_rewrite_rules' ) ) {
			flush_rewrite_rules( false );
		}
		SITEWEMI_Job::rrmdir( $job['data']['extract_dir'] );
		if ( ! empty( $job['data']['upload_id'] ) ) {
			SITEWEMI_Job::rrmdir( SITEWEMI_Job::dir() . '/tmp/upload-' . $job['data']['upload_id'] );
		}
		SITEWEMI_Admin::maybe_ask_for_review();

		$job['step']     = 'done';
		$job['progress'] = 100;
		$job['message']  = __( 'Demo import complete.', 'siternet-website-migration' );
		return $job;
	}

	/* ——— collectors / exporters ——— */

	/**
	 * @param string $post_type
	 * @return int[]
	 */
	private static function ids_for_post_type( $post_type ) {
		$ids = get_posts(
			array(
				'post_type'              => $post_type,
				'post_status'            => 'any',
				'posts_per_page'         => -1,
				'fields'                 => 'ids',
				'orderby'                => 'ID',
				'order'                  => 'ASC',
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);
		return is_array( $ids ) ? array_map( 'intval', $ids ) : array();
	}

	/**
	 * @param int $post_id
	 * @return int[]
	 */
	private static function attachment_ids_for_post( $post_id ) {
		$ids = array();
		$thumb = (int) get_post_thumbnail_id( $post_id );
		if ( $thumb ) {
			$ids[] = $thumb;
		}
		$gallery = get_post_meta( $post_id, '_product_image_gallery', true );
		if ( is_string( $gallery ) && '' !== $gallery ) {
			foreach ( explode( ',', $gallery ) as $gid ) {
				$gid = (int) $gid;
				if ( $gid ) {
					$ids[] = $gid;
				}
			}
		}
		$children = get_children(
			array(
				'post_parent' => $post_id,
				'post_type'   => 'attachment',
				'numberposts' => -1,
				'fields'      => 'ids',
			)
		);
		if ( is_array( $children ) ) {
			$ids = array_merge( $ids, array_map( 'intval', $children ) );
		}
		return $ids;
	}

	/**
	 * @param int[] $post_ids
	 * @param bool  $all_users
	 * @return int[]
	 */
	private static function collect_user_ids( $post_ids, $all_users ) {
		if ( $all_users ) {
			$users = get_users( array( 'fields' => array( 'ID' ) ) );
			$ids   = array();
			foreach ( $users as $u ) {
				$ids[] = (int) $u->ID;
			}
			return $ids;
		}
		$ids = array();
		foreach ( $post_ids as $pid ) {
			$post = get_post( $pid );
			if ( $post && $post->post_author ) {
				$ids[] = (int) $post->post_author;
			}
		}
		return array_values( array_unique( $ids ) );
	}

	/**
	 * @param int[] $user_ids
	 * @return array
	 */
	private static function export_users( $user_ids ) {
		global $wpdb;
		$out = array();
		foreach ( $user_ids as $uid ) {
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->users} WHERE ID = %d", $uid ), ARRAY_A );
			if ( ! $row ) {
				continue;
			}
			$meta = $wpdb->get_results( $wpdb->prepare( "SELECT meta_key, meta_value FROM {$wpdb->usermeta} WHERE user_id = %d", $uid ), ARRAY_A );
			$out[] = array(
				'user' => $row,
				'meta' => is_array( $meta ) ? $meta : array(),
			);
		}
		return $out;
	}

	/**
	 * @param string[] $taxonomies
	 * @return array
	 */
	private static function export_terms( $taxonomies ) {
		$out = array();
		foreach ( $taxonomies as $tax ) {
			if ( ! taxonomy_exists( $tax ) ) {
				continue;
			}
			$terms = get_terms(
				array(
					'taxonomy'   => $tax,
					'hide_empty' => false,
				)
			);
			if ( is_wp_error( $terms ) || ! $terms ) {
				continue;
			}
			foreach ( $terms as $term ) {
				$out[] = array(
					'term_id'     => (int) $term->term_id,
					'name'        => $term->name,
					'slug'        => $term->slug,
					'term_group'  => (int) $term->term_group,
					'taxonomy'    => $tax,
					'description' => $term->description,
					'parent'      => (int) $term->parent,
				);
			}
		}
		return $out;
	}

	/**
	 * @param int[] $term_ids
	 * @return array
	 */
	private static function export_term_meta( $term_ids ) {
		global $wpdb;
		$out = array();
		foreach ( array_unique( array_map( 'intval', $term_ids ) ) as $tid ) {
			if ( $tid < 1 ) {
				continue;
			}
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT meta_key, meta_value FROM {$wpdb->termmeta} WHERE term_id = %d", $tid ), ARRAY_A );
			if ( $rows ) {
				$out[ (string) $tid ] = $rows;
			}
		}
		return $out;
	}

	/**
	 * @param int[] $post_ids
	 * @return array
	 */
	private static function export_posts( $post_ids ) {
		global $wpdb;
		$out = array();
		foreach ( $post_ids as $pid ) {
			$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->posts} WHERE ID = %d", $pid ), ARRAY_A );
			if ( $row ) {
				$out[] = $row;
			}
		}
		return $out;
	}

	/**
	 * @param int[] $post_ids
	 * @return array
	 */
	private static function export_postmeta( $post_ids ) {
		global $wpdb;
		$out = array();
		foreach ( $post_ids as $pid ) {
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d", $pid ), ARRAY_A );
			if ( $rows ) {
				$out[ (string) $pid ] = $rows;
			}
		}
		return $out;
	}

	/**
	 * @param int[] $post_ids
	 * @return array
	 */
	private static function export_comments_for_posts( $post_ids ) {
		global $wpdb;
		if ( empty( $post_ids ) ) {
			return array();
		}
		$placeholders = implode( ',', array_fill( 0, count( $post_ids ), '%d' ) );
		$sql          = "SELECT * FROM {$wpdb->comments} WHERE comment_post_ID IN ($placeholders)";
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $post_ids ), ARRAY_A );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * @return array
	 */
	private static function export_woo_options() {
		$keys = array(
			'woocommerce_currency',
			'woocommerce_currency_pos',
			'woocommerce_price_thousand_sep',
			'woocommerce_price_decimal_sep',
			'woocommerce_price_num_decimals',
			'woocommerce_weight_unit',
			'woocommerce_dimension_unit',
			'woocommerce_shop_page_id',
			'woocommerce_cart_page_id',
			'woocommerce_checkout_page_id',
			'woocommerce_myaccount_page_id',
			'woocommerce_terms_page_id',
			'woocommerce_default_country',
			'woocommerce_allowed_countries',
			'woocommerce_ship_to_countries',
			'woocommerce_specific_allowed_countries',
			'woocommerce_specific_ship_to_countries',
			'woocommerce_enable_coupons',
			'woocommerce_calc_taxes',
			'woocommerce_prices_include_tax',
			'woocommerce_tax_based_on',
			'woocommerce_shipping_tax_class',
			'woocommerce_tax_display_shop',
			'woocommerce_tax_display_cart',
			'woocommerce_permalinks',
			'woocommerce_email_from_name',
			'woocommerce_email_from_address',
		);
		$out = array();
		foreach ( $keys as $key ) {
			$val = get_option( $key, null );
			if ( null !== $val ) {
				$out[ $key ] = $val;
			}
		}
		return $out;
	}

	/**
	 * @return array
	 */
	private static function export_theme_options() {
		$out = array();
		$keys = array(
			'show_on_front',
			'page_on_front',
			'page_for_posts',
			'sidebars_widgets',
			'custom_css_post_id',
		);
		foreach ( $keys as $key ) {
			$val = get_option( $key, null );
			if ( null !== $val ) {
				$out[ $key ] = $val;
			}
		}
		global $wpdb;
		$like_rows = $wpdb->get_results(
			"SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE 'theme_mods_%' OR option_name LIKE 'widget_%'",
			ARRAY_A
		);
		if ( is_array( $like_rows ) ) {
			foreach ( $like_rows as $row ) {
				$out[ $row['option_name'] ] = maybe_unserialize( $row['option_value'] );
			}
		}
		return $out;
	}

	/**
	 * @return string[]
	 */
	private static function product_attribute_taxonomies() {
		$out = array();
		if ( ! function_exists( 'wc_get_attribute_taxonomies' ) ) {
			return $out;
		}
		$attrs = wc_get_attribute_taxonomies();
		if ( ! is_array( $attrs ) ) {
			return $out;
		}
		foreach ( $attrs as $attr ) {
			if ( ! empty( $attr->attribute_name ) ) {
				$out[] = 'pa_' . $attr->attribute_name;
			}
		}
		return $out;
	}

	/* ——— importers ——— */

	/**
	 * @param array $users
	 * @return array<int,int> old=>new
	 */
	private static function import_users( $users ) {
		global $wpdb;
		$map = array();
		foreach ( $users as $item ) {
			if ( empty( $item['user']['user_login'] ) ) {
				continue;
			}
			$user = $item['user'];
			$old  = (int) $user['ID'];
			$existing = get_user_by( 'login', $user['user_login'] );
			if ( $existing ) {
				$map[ $old ] = (int) $existing->ID;
				continue;
			}
			$insert = $user;
			unset( $insert['ID'] );
			$ok = $wpdb->insert( $wpdb->users, $insert );
			if ( ! $ok ) {
				continue;
			}
			$new = (int) $wpdb->insert_id;
			$map[ $old ] = $new;
			if ( ! empty( $item['meta'] ) && is_array( $item['meta'] ) ) {
				foreach ( $item['meta'] as $meta ) {
					if ( empty( $meta['meta_key'] ) ) {
						continue;
					}
					$wpdb->insert(
						$wpdb->usermeta,
						array(
							'user_id'    => $new,
							'meta_key'   => $meta['meta_key'],
							'meta_value' => $meta['meta_value'],
						)
					);
				}
			}
		}
		return $map;
	}

	/**
	 * @param array $terms
	 * @param array $term_meta
	 * @return array<int,int>
	 */
	private static function import_terms( $terms, $term_meta ) {
		$map = array();
		// Parents first: sort by parent ascending then process twice.
		usort(
			$terms,
			static function ( $a, $b ) {
				return (int) $a['parent'] - (int) $b['parent'];
			}
		);
		foreach ( array( 1, 2 ) as $_pass ) {
			foreach ( $terms as $term ) {
				$old = (int) $term['term_id'];
				if ( isset( $map[ $old ] ) ) {
					continue;
				}
				$tax = $term['taxonomy'];
				if ( ! taxonomy_exists( $tax ) ) {
					continue;
				}
				$parent = 0;
				if ( ! empty( $term['parent'] ) && isset( $map[ (int) $term['parent'] ] ) ) {
					$parent = $map[ (int) $term['parent'] ];
				} elseif ( ! empty( $term['parent'] ) && 2 === $_pass ) {
					$parent = 0;
				} elseif ( ! empty( $term['parent'] ) && 1 === $_pass ) {
					continue;
				}
				$existing = term_exists( $term['slug'], $tax );
				if ( $existing && ! is_wp_error( $existing ) ) {
					$map[ $old ] = (int) ( is_array( $existing ) ? $existing['term_id'] : $existing );
					continue;
				}
				$result = wp_insert_term(
					$term['name'],
					$tax,
					array(
						'slug'        => $term['slug'],
						'description' => $term['description'],
						'parent'      => $parent,
					)
				);
				if ( is_wp_error( $result ) ) {
					continue;
				}
				$map[ $old ] = (int) $result['term_id'];
			}
		}
		foreach ( $term_meta as $old_tid => $rows ) {
			$old_tid = (int) $old_tid;
			if ( empty( $map[ $old_tid ] ) || ! is_array( $rows ) ) {
				continue;
			}
			foreach ( $rows as $row ) {
				if ( empty( $row['meta_key'] ) ) {
					continue;
				}
				update_term_meta( $map[ $old_tid ], $row['meta_key'], maybe_unserialize( $row['meta_value'] ) );
			}
		}
		return $map;
	}

	/**
	 * @param array  $posts
	 * @param array  $postmeta
	 * @param array  $id_map
	 * @param string $old_url
	 * @param string $new_url
	 * @return array<int,int>
	 */
	private static function import_posts( $posts, $postmeta, $id_map, $old_url, $new_url ) {
		global $wpdb;
		$map = array();

		// Attachments first, then others, then menu items.
		usort(
			$posts,
			static function ( $a, $b ) {
				$rank = static function ( $p ) {
					if ( 'attachment' === $p['post_type'] ) {
						return 0;
					}
					if ( 'nav_menu_item' === $p['post_type'] ) {
						return 2;
					}
					return 1;
				};
				return $rank( $a ) - $rank( $b );
			}
		);

		foreach ( $posts as $post ) {
			$old = (int) $post['ID'];
			$row = $post;
			unset( $row['ID'] );

			if ( $old_url && $new_url && $old_url !== $new_url ) {
				foreach ( array( 'post_content', 'post_excerpt', 'guid' ) as $field ) {
					if ( ! empty( $row[ $field ] ) && is_string( $row[ $field ] ) ) {
						$row[ $field ] = str_replace( $old_url, $new_url, $row[ $field ] );
					}
				}
			}

			if ( ! empty( $row['post_author'] ) && isset( $id_map['users'][ (int) $row['post_author'] ] ) ) {
				$row['post_author'] = $id_map['users'][ (int) $row['post_author'] ];
			} else {
				$row['post_author'] = get_current_user_id() ? get_current_user_id() : 1;
			}

			if ( ! empty( $row['post_parent'] ) && isset( $map[ (int) $row['post_parent'] ] ) ) {
				$row['post_parent'] = $map[ (int) $row['post_parent'] ];
			} elseif ( 'attachment' !== $row['post_type'] ) {
				// Parent may come later; second pass below.
			}

			// Skip duplicate attachment by file path.
			if ( 'attachment' === $row['post_type'] && ! empty( $postmeta[ (string) $old ] ) ) {
				$file = '';
				foreach ( $postmeta[ (string) $old ] as $m ) {
					if ( '_wp_attached_file' === $m['meta_key'] ) {
						$file = $m['meta_value'];
						break;
					}
				}
				if ( $file ) {
					$existing = $wpdb->get_var(
						$wpdb->prepare(
							"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value = %s LIMIT 1",
							$file
						)
					);
					if ( $existing ) {
						$map[ $old ] = (int) $existing;
						continue;
					}
				}
			}

			$ok = $wpdb->insert( $wpdb->posts, $row );
			if ( ! $ok ) {
				continue;
			}
			$new         = (int) $wpdb->insert_id;
			$map[ $old ] = $new;

			if ( ! empty( $postmeta[ (string) $old ] ) && is_array( $postmeta[ (string) $old ] ) ) {
				foreach ( $postmeta[ (string) $old ] as $m ) {
					if ( empty( $m['meta_key'] ) ) {
						continue;
					}
					$val = $m['meta_value'];
					if ( $old_url && $new_url && $old_url !== $new_url && is_string( $val ) ) {
						$val = str_replace( $old_url, $new_url, $val );
					}
					$val = self::remap_meta_value( $m['meta_key'], $val, $map, $id_map );
					$wpdb->insert(
						$wpdb->postmeta,
						array(
							'post_id'    => $new,
							'meta_key'   => $m['meta_key'],
							'meta_value' => is_string( $val ) ? $val : maybe_serialize( $val ),
						)
					);
				}
			}

			// Restore term relationships from post — use exported term map via object terms stored in postmeta? We need term relationships.
		}

		// Second pass: fix parents + menu object ids + term relationships from _demo terms stored earlier.
		foreach ( $posts as $post ) {
			$old = (int) $post['ID'];
			if ( empty( $map[ $old ] ) ) {
				continue;
			}
			$new = $map[ $old ];
			if ( ! empty( $post['post_parent'] ) && isset( $map[ (int) $post['post_parent'] ] ) ) {
				$wpdb->update( $wpdb->posts, array( 'post_parent' => $map[ (int) $post['post_parent'] ] ), array( 'ID' => $new ) );
			}
		}

		clean_post_cache( 0 );
		return $map;
	}

	/**
	 * @param int[] $post_ids
	 * @return array
	 */
	private static function export_term_relationships( $post_ids ) {
		global $wpdb;
		if ( empty( $post_ids ) ) {
			return array();
		}
		$placeholders = implode( ',', array_fill( 0, count( $post_ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT tr.object_id, tr.term_taxonomy_id, tr.term_order, tt.term_id, tt.taxonomy
				FROM {$wpdb->term_relationships} tr
				INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
				WHERE tr.object_id IN ($placeholders)",
				$post_ids
			),
			ARRAY_A
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * @param array $rows
	 * @param array $id_map
	 */
	private static function import_term_relationships( $rows, $id_map ) {
		foreach ( $rows as $row ) {
			$old_post = (int) $row['object_id'];
			$old_term = (int) $row['term_id'];
			$tax      = isset( $row['taxonomy'] ) ? $row['taxonomy'] : '';
			if ( empty( $id_map['posts'][ $old_post ] ) || empty( $id_map['terms'][ $old_term ] ) || ! $tax ) {
				continue;
			}
			wp_set_object_terms( $id_map['posts'][ $old_post ], array( (int) $id_map['terms'][ $old_term ] ), $tax, true );
		}
	}

	/**
	 * @param string $key
	 * @param mixed  $val
	 * @param array  $post_map
	 * @param array  $id_map
	 * @return mixed
	 */
	private static function remap_meta_value( $key, $val, $post_map, $id_map ) {
		unset( $id_map );
		$int_keys = array( '_thumbnail_id', '_menu_item_object_id', '_menu_item_menu_item_parent' );
		if ( in_array( $key, $int_keys, true ) ) {
			$old = (int) $val;
			if ( isset( $post_map[ $old ] ) ) {
				return (string) $post_map[ $old ];
			}
		}
		if ( '_product_image_gallery' === $key && is_string( $val ) ) {
			$parts = array();
			foreach ( explode( ',', $val ) as $id ) {
				$id = (int) $id;
				$parts[] = isset( $post_map[ $id ] ) ? $post_map[ $id ] : $id;
			}
			return implode( ',', $parts );
		}
		return $val;
	}

	/**
	 * @param array $comments
	 * @param array $id_map
	 */
	private static function import_comments( $comments, $id_map ) {
		global $wpdb;
		foreach ( $comments as $comment ) {
			$row = $comment;
			unset( $row['comment_ID'] );
			$old_post = (int) $row['comment_post_ID'];
			if ( empty( $id_map['posts'][ $old_post ] ) ) {
				continue;
			}
			$row['comment_post_ID'] = $id_map['posts'][ $old_post ];
			$wpdb->insert( $wpdb->comments, $row );
		}
	}

	/**
	 * @param array  $options
	 * @param array  $id_map
	 * @param string $old_url
	 * @param string $new_url
	 */
	private static function import_options( $options, $id_map, $old_url, $new_url ) {
		$page_keys = array(
			'page_on_front',
			'page_for_posts',
			'woocommerce_shop_page_id',
			'woocommerce_cart_page_id',
			'woocommerce_checkout_page_id',
			'woocommerce_myaccount_page_id',
			'woocommerce_terms_page_id',
			'custom_css_post_id',
		);
		foreach ( $options as $key => $value ) {
			if ( ! is_string( $key ) || '' === $key ) {
				continue;
			}
			if ( 0 === strpos( $key, 'sitewemi_' ) ) {
				continue;
			}
			if ( in_array( $key, $page_keys, true ) ) {
				$old = (int) $value;
				$value = isset( $id_map['posts'][ $old ] ) ? $id_map['posts'][ $old ] : $value;
			}
			if ( $old_url && $new_url && $old_url !== $new_url ) {
				$value = self::replace_urls_deep( $value, $old_url, $new_url );
			}
			update_option( $key, $value, false );
		}
	}

	/**
	 * @param array $locations
	 * @param array $id_map
	 */
	private static function import_menu_locations( $locations, $id_map ) {
		$mapped = array();
		foreach ( $locations as $loc => $term_id ) {
			$term_id = (int) $term_id;
			$mapped[ $loc ] = isset( $id_map['terms'][ $term_id ] ) ? $id_map['terms'][ $term_id ] : $term_id;
		}
		set_theme_mod( 'nav_menu_locations', $mapped );
	}

	/**
	 * @param mixed  $value
	 * @param string $old
	 * @param string $new
	 * @return mixed
	 */
	private static function replace_urls_deep( $value, $old, $new ) {
		if ( is_string( $value ) ) {
			return str_replace( $old, $new, $value );
		}
		if ( is_array( $value ) ) {
			foreach ( $value as $k => $v ) {
				$value[ $k ] = self::replace_urls_deep( $v, $old, $new );
			}
		}
		return $value;
	}

	/* ——— filesystem helpers ——— */

	/**
	 * @param string $relative
	 * @return string
	 */
	private static function uploads_path( $relative ) {
		$uploads = wp_upload_dir( null, false );
		if ( empty( $uploads['basedir'] ) ) {
			return '';
		}
		return trailingslashit( wp_normalize_path( $uploads['basedir'] ) ) . ltrim( str_replace( '\\', '/', $relative ), '/' );
	}

	/**
	 * @param string $src_file Absolute original.
	 * @param string $dest_dir Destination directory.
	 */
	private static function copy_attachment_sizes( $src_file, $dest_dir ) {
		$dir  = dirname( $src_file );
		$base = pathinfo( $src_file, PATHINFO_FILENAME );
		$ext  = pathinfo( $src_file, PATHINFO_EXTENSION );
		$pattern = $dir . '/' . $base . '-*.' . $ext;
		$matches = glob( $pattern );
		if ( ! is_array( $matches ) ) {
			return;
		}
		foreach ( $matches as $match ) {
			$dest = trailingslashit( $dest_dir ) . basename( $match );
			if ( ! is_file( $dest ) ) {
				copy( $match, $dest );
			}
		}
	}

	/**
	 * @param ZipArchive $zip
	 * @param string     $dir
	 * @param string     $zip_prefix
	 */
	private static function zip_add_dir( $zip, $dir, $zip_prefix ) {
		if ( ! is_dir( $dir ) ) {
			return;
		}
		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS )
		);
		foreach ( $iterator as $file ) {
			if ( ! $file->isFile() ) {
				continue;
			}
			$full = $file->getPathname();
			$rel  = ltrim( str_replace( '\\', '/', substr( $full, strlen( $dir ) ) ), '/' );
			$zip->addFile( $full, $zip_prefix . '/' . $rel );
		}
	}

	/**
	 * @param string $src
	 * @param string $dest
	 */
	private static function copy_dir_recursive( $src, $dest ) {
		$src  = untrailingslashit( wp_normalize_path( $src ) );
		$dest = untrailingslashit( wp_normalize_path( $dest ) );
		if ( ! is_dir( $src ) ) {
			return;
		}
		wp_mkdir_p( $dest );
		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $src, FilesystemIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::SELF_FIRST
		);
		foreach ( $iterator as $item ) {
			$target = $dest . substr( wp_normalize_path( $item->getPathname() ), strlen( $src ) );
			if ( $item->isDir() ) {
				wp_mkdir_p( $target );
			} else {
				wp_mkdir_p( dirname( $target ) );
				if ( ! is_file( $target ) ) {
					copy( $item->getPathname(), $target );
				}
			}
		}
	}
}

// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.SlowDBQuery
