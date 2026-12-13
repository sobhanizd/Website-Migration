<?php
/**
 * Site export (database + wp-content files).
 *
 * @package SiternetWebsiteMigration
 */

defined( 'ABSPATH' ) || exit;

class SITEWEMI_Exporter {

	const FILE_BATCH = 2000;

	/**
	 * Seconds reserved at the end of a zip batch so ZipArchive::close() can finish before the proxy kills the request.
	 */
	const ZIP_CLOSE_RESERVE = 3.5;

	public static function init() {
		add_action( 'wp_ajax_sitewemi_export_start', array( __CLASS__, 'ajax_start' ) );
		add_action( 'wp_ajax_sitewemi_export_step', array( __CLASS__, 'ajax_step' ) );
		// Job secret authenticates mid-export steps if the browser cookie flickers (same as import).
		add_action( 'wp_ajax_nopriv_sitewemi_export_step', array( __CLASS__, 'ajax_step' ) );
		add_action( 'admin_post_sitewemi_download', array( __CLASS__, 'download' ) );
		add_action( 'wp_ajax_sitewemi_delete_backup', array( __CLASS__, 'ajax_delete' ) );
	}

	public static function ajax_start() {
		self::guard();
		SITEWEMI_Plugin::boost();

		if ( is_multisite() ) {
			wp_send_json_error( array( 'message' => __( 'Multisite is not supported in this version.', 'siternet-website-migration' ) ) );
		}

		if ( ! SITEWEMI_Archive::zip_available() && ! self::cli_zip_available() ) {
			wp_send_json_error( array( 'message' => __( 'PHP ZipArchive is required. Ask your host to enable the zip extension.', 'siternet-website-migration' ) ) );
		}

		$free = SITEWEMI_Plugin::free_disk_bytes();
		if ( $free > 0 && $free < 200 * 1024 * 1024 ) {
			wp_send_json_error( array( 'message' => __( 'Not enough free disk space to create a backup (need at least 200 MB free).', 'siternet-website-migration' ) ) );
		}

		$user = wp_get_current_user();
		$job  = SITEWEMI_Job::create(
			'export',
			array(
				'sql_file'           => '',
				'zip_file'           => '',
				'table_index'        => 0,
				'row_offset'         => 0,
				'file_offset'        => 0,
				'file_list'          => '',
				'file_list_pos'      => 0,
				'pace'               => 1.8,
				'operator_user_id'   => $user && $user->ID ? (int) $user->ID : 0,
				'exclude_spam'       => SITEWEMI_Plugin::verified_post_bool( 'exclude_spam' ),
				'exclude_revisions'  => SITEWEMI_Plugin::verified_post_bool( 'exclude_revisions' ),
			)
		);

		if ( is_wp_error( $job ) ) {
			wp_send_json_error( array( 'message' => $job->get_error_message() ) );
		}

		$tmp = SITEWEMI_Job::dir() . '/tmp/' . $job['id'];
		wp_mkdir_p( $tmp );

		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		$host = $host ? sanitize_file_name( $host ) : 'site';
		$name = $host . '-' . gmdate( 'Y-m-d-His' ) . '.zip';

		$job['data']['tmp_dir']   = $tmp;
		$job['data']['sql_file']  = SITEWEMI_Job::private_dbdump_path( $job['id'] );
		$job['data']['zip_file']  = SITEWEMI_Job::dir() . '/backups/' . $name;
		$job['data']['file_name'] = $name;
		$job['data']['file_list'] = $tmp . '/files.txt';
		$job['step']              = 'db';
		$job['message']           = __( 'Preparing database export…', 'siternet-website-migration' );
		$job['progress']          = 2;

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

	public static function ajax_step() {
		SITEWEMI_Plugin::boost();

		while ( ob_get_level() ) {
			ob_end_clean();
		}
		ob_start();

		// Authenticate by job secret (works even if the WP login cookie briefly drops).
		$job = self::job_from_request();
		if ( ! $job || 'export' !== $job['type'] ) {
			while ( ob_get_level() ) {
				ob_end_clean();
			}
			wp_send_json_error( array( 'message' => __( 'Export job not found.', 'siternet-website-migration' ) ) );
		}

		SITEWEMI_Plugin::refresh_operator_session(
			isset( $job['data']['operator_user_id'] ) ? (int) $job['data']['operator_user_id'] : 0
		);

		if ( ! SITEWEMI_Job::acquire_step_lock( $job['id'] ) ) {
			while ( ob_get_level() ) {
				ob_end_clean();
			}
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

		if ( ! empty( $job['error'] ) ) {
			SITEWEMI_Job::release_step_lock( $job['id'] );
			wp_send_json_error( array( 'message' => $job['error'] ) );
		}

		try {
			switch ( $job['step'] ) {
				case 'db':
					$job = SITEWEMI_Database::export_batch( $job );
					break;
				case 'scan':
					$job = self::scan_files( $job );
					break;
				case 'zip':
					$job = self::zip_batch( $job );
					break;
				case 'finish':
					$job = self::finish( $job );
					break;
				case 'done':
					// Already finished (overlapping retry) — return success, do not error.
					break;
				case 'init':
					$job['step'] = 'db';
					$job = SITEWEMI_Database::export_batch( $job );
					break;
				default:
					$job['error'] = __( 'Unknown export step.', 'siternet-website-migration' );
			}
		} catch ( Exception $e ) {
			$job['error'] = $e->getMessage();
		}

		SITEWEMI_Plugin::refresh_operator_session(
			isset( $job['data']['operator_user_id'] ) ? (int) $job['data']['operator_user_id'] : 0
		);

		SITEWEMI_Job::save( $job );
		SITEWEMI_Job::release_step_lock( $job['id'] );

		while ( ob_get_level() ) {
			ob_end_clean();
		}

		if ( ! empty( $job['error'] ) ) {
			self::cleanup_private_dump( $job );
			wp_send_json_error( array( 'message' => $job['error'] ) );
		}

		$response = array(
			'done'     => ( 'done' === $job['step'] ),
			'progress' => (int) $job['progress'],
			'message'  => $job['message'],
			'step'     => $job['step'],
			'batch_ms' => isset( $job['data']['batch_ms'] ) ? (int) $job['data']['batch_ms'] : 0,
			'pace'     => isset( $job['data']['pace'] ) ? (float) $job['data']['pace'] : 1.8,
			'nonce'    => wp_create_nonce( 'sitewemi_admin' ),
		);

		if ( 'done' === $job['step'] ) {
			$response['download']  = $job['data']['download_url'];
			$response['file_name'] = $job['data']['file_name'];
			$response['file_size'] = size_format( (int) $job['data']['file_size'] );
		}

		wp_send_json_success( $response );
	}

	public static function download() {
		if ( ! SITEWEMI_Plugin::current_user_can() ) {
			wp_die( esc_html__( 'You do not have permission to download backups.', 'siternet-website-migration' ) );
		}

		check_admin_referer( 'sitewemi_download' );

		$file = isset( $_GET['file'] ) ? sanitize_file_name( wp_unslash( $_GET['file'] ) ) : '';
		$path = SITEWEMI_Job::dir() . '/backups/' . $file;

		if ( ! $file || ! is_readable( $path ) || 0 !== strpos( realpath( $path ), realpath( SITEWEMI_Job::dir() . '/backups' ) ) ) {
			wp_die( esc_html__( 'Backup not found.', 'siternet-website-migration' ) );
		}

		$download_name = self::download_filename( $file );
		$size          = (int) filesize( $path );

		while ( ob_get_level() ) {
			ob_end_clean();
		}

		if ( function_exists( 'apache_setenv' ) ) {
			@apache_setenv( 'no-gzip', '1' );
		}

		nocache_headers();
		header( 'Content-Type: application/zip' );
		header( 'Content-Disposition: attachment; filename="' . $download_name . '"' );
		header( 'Content-Length: ' . $size );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'X-Download-Options: noopen' );
		header( 'Cache-Control: private, no-transform, no-store, no-cache, must-revalidate' );
		header( 'Pragma: no-cache' );

		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fread, WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Stream large backup downloads.
		$fp = fopen( $path, 'rb' );
		if ( $fp ) {
			while ( ! feof( $fp ) ) {
				echo fread( $fp, 1024 * 1024 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				flush();
			}
			fclose( $fp );
		}
		// phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fread, WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		exit;
	}

	public static function ajax_delete() {
		self::guard();

		$file = sanitize_file_name( SITEWEMI_Plugin::verified_post_string( 'file' ) );
		$path = SITEWEMI_Job::dir() . '/backups/' . $file;
		$base = realpath( SITEWEMI_Job::dir() . '/backups' );

		if ( ! $file || ! is_file( $path ) || ! $base || 0 !== strpos( realpath( $path ), $base ) ) {
			wp_send_json_error( array( 'message' => __( 'Backup not found.', 'siternet-website-migration' ) ) );
		}

		wp_delete_file( $path );
		if ( is_file( $path . '.json' ) ) {
			wp_delete_file( $path . '.json' );
		}
		wp_send_json_success();
	}

	/**
	 * @return array
	 */
	public static function backups() {
		$dir  = self::backups_dir();
		$list = array();

		if ( ! is_dir( $dir ) ) {
			return $list;
		}

		$wpress = glob( $dir . '/*.wpress' );
		$zips   = glob( $dir . '/*.zip' );
		$files  = array_merge(
			is_array( $wpress ) ? $wpress : array(),
			is_array( $zips ) ? $zips : array()
		);
		if ( ! $files ) {
			return $list;
		}

		foreach ( $files as $path ) {
			$mtime = filemtime( $path );
			$meta  = self::read_meta( $path );
			$list[] = array(
				'name'          => basename( $path ),
				'download_name' => self::download_filename( basename( $path ) ),
				'size'          => size_format( (int) filesize( $path ) ),
				'timestamp'     => (int) $mtime,
				'date'          => self::format_datetime( $mtime ),
				'user'          => isset( $meta['user'] ) ? $meta['user'] : '',
				'url'           => self::download_url( basename( $path ) ),
			);
		}

		usort(
			$list,
			function ( $a, $b ) {
				return $b['timestamp'] - $a['timestamp'];
			}
		);

		return $list;
	}

	/**
	 * @return string
	 */
	public static function backups_dir() {
		return SITEWEMI_Job::dir() . '/backups';
	}

	/**
	 * @param string $file
	 * @return string|null Absolute path or null.
	 */
	public static function safe_path( $file ) {
		$file = sanitize_file_name( $file );
		$dir  = realpath( self::backups_dir() );
		$path = self::backups_dir() . '/' . $file;
		$real = is_file( $path ) ? realpath( $path ) : false;

		if ( ! $file || ! $dir || ! $real || 0 !== strpos( $real, $dir ) ) {
			return null;
		}

		return $real;
	}

	/**
	 * @param string $source
	 * @param string $suggested_name
	 * @return string|false
	 */
	public static function keep_backup( $source, $suggested_name ) {
		if ( ! is_readable( $source ) ) {
			return false;
		}

		$name = sanitize_file_name( $suggested_name );
		if ( ! $name ) {
			$name = 'backup.zip';
		}
		if ( preg_match( '/\.wpress$/i', $name ) ) {
			$name = preg_replace( '/\.wpress$/i', '.zip', $name );
		}
		if ( ! preg_match( '/\.zip$/i', $name ) ) {
			$name .= '.zip';
		}

		$dir = self::backups_dir();
		wp_mkdir_p( $dir );

		$dest = $dir . '/' . $name;
		if ( file_exists( $dest ) ) {
			$info = pathinfo( $name );
			$dest = $dir . '/' . $info['filename'] . '-' . gmdate( 'Y-m-d-His' ) . '.' . $info['extension'];
		}

		if ( ! @copy( $source, $dest ) ) {
			return false;
		}

		self::write_meta( $dest );
		return $dest;
	}

	/**
	 * @param string $path
	 * @param array  $extra
	 */
	public static function write_meta( $path, $extra = array() ) {
		$user = wp_get_current_user();
		$meta = array_merge(
			array(
				'user'       => ( $user && $user->exists() ) ? $user->user_login : '',
				'created_at' => time(),
			),
			$extra
		);
		file_put_contents( $path . '.json', wp_json_encode( $meta ) );
	}

	/**
	 * @param string $path
	 * @return array
	 */
	public static function read_meta( $path ) {
		$file = $path . '.json';
		if ( ! is_readable( $file ) ) {
			return array();
		}
		$data = json_decode( (string) file_get_contents( $file ), true );
		return is_array( $data ) ? $data : array();
	}

	/**
	 * @param int $timestamp
	 * @return string
	 */
	public static function format_datetime( $timestamp ) {
		$format = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		if ( function_exists( 'wp_date' ) ) {
			return wp_date( $format, (int) $timestamp );
		}
		return date_i18n( $format, (int) $timestamp );
	}

	/**
	 * @param string $file
	 * @return string
	 */
	public static function download_filename( $file ) {
		$name = sanitize_file_name( $file );
		if ( preg_match( '/\.wpress$/i', $name ) ) {
			return preg_replace( '/\.wpress$/i', '.zip', $name );
		}
		if ( ! preg_match( '/\.zip$/i', $name ) ) {
			return $name . '.zip';
		}
		return $name;
	}

	/**
	 * @param string $file
	 * @return string
	 */
	public static function download_url( $file ) {
		$scheme = SITEWEMI_Plugin::request_is_https() ? 'https' : 'admin';

		return wp_nonce_url(
			admin_url( 'admin-post.php?action=sitewemi_download&file=' . rawurlencode( $file ), $scheme ),
			'sitewemi_download'
		);
	}

	/**
	 * Paths under wp-content that must never enter a new backup.
	 * Nesting old .zip backups inside a new backup doubles size every export.
	 *
	 * @param string $relative Path relative to wp-content.
	 * @return bool
	 */
	public static function should_skip( $relative ) {
		$relative = str_replace( '\\', '/', ltrim( (string) $relative, '/' ) );
		if ( '' === $relative ) {
			return false;
		}

		$lower   = strtolower( $relative );
		$wrapped = '/' . $lower . '/';

		// Live storage directory for this install (uploads/Siternet Backup, etc.).
		if ( class_exists( 'SITEWEMI_Job', false ) && class_exists( 'SITEWEMI_Plugin', false ) ) {
			$storage = wp_normalize_path( (string) SITEWEMI_Job::dir() );
			$content = wp_normalize_path( (string) SITEWEMI_Plugin::content_dir() );
			if ( $storage && $content && 0 === strpos( $storage, trailingslashit( $content ) ) ) {
				$storage_rel = ltrim( substr( $storage, strlen( $content ) ), '/' );
				$storage_rel = str_replace( '\\', '/', $storage_rel );
				if ( $storage_rel && ( $relative === $storage_rel || 0 === strpos( $relative, $storage_rel . '/' ) ) ) {
					return true;
				}
			}
		}

		// Folder names that hold migration archives / temp work (match anywhere in the path).
		$storage_folders = array(
			'siternet backup',
			'siternet-website-migration',
			'easy-site-migrate',
		);
		foreach ( $storage_folders as $folder ) {
			if ( false !== strpos( $wrapped, '/' . $folder . '/' ) || $lower === $folder ) {
				return true;
			}
		}

		$skip = array(
			'plugins/siternet-website-migration/',
			'plugins/easy-site-migrate/',
			'upgrade/',
			'upgrade-temp-backup/',
			'cache/',
			'wflogs/',
			'updraft/',
			'debug.log',
			'mu-plugins/sitewemi-import-keepalive.php',
			'mu-plugins/esm-import-keepalive.php',
		);

		foreach ( $skip as $needle ) {
			$needle_l = strtolower( $needle );
			if ( 0 === strpos( $lower, $needle_l ) || $lower === rtrim( $needle_l, '/' ) ) {
				return true;
			}
		}

		$parts = explode( '/', $relative );
		$deny  = array( 'node_modules', '.git', '.svn', '.DS_Store', 'Thumbs.db' );
		foreach ( $parts as $part ) {
			if ( in_array( $part, $deny, true ) ) {
				return true;
			}
		}

		return false;
	}

	private static function scan_files( $job ) {
		$list_file = $job['data']['file_list'];
		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Write incremental file list for large exports.
		$fh        = fopen( $list_file, 'wb' );

		if ( ! $fh ) {
			$job['error'] = __( 'Could not write the file list.', 'siternet-website-migration' );
			return $job;
		}

		$count = 0;
		$root  = wp_normalize_path( SITEWEMI_Plugin::content_dir() );
		$root  = untrailingslashit( $root );

		$dir_iterator = new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS );
		// Do not descend into skipped folders (old backups) — walking them wastes time and disk I/O.
		$filter = new RecursiveCallbackFilterIterator(
			$dir_iterator,
			static function ( $current ) use ( $root ) {
				$path = wp_normalize_path( $current->getPathname() );
				if ( 0 !== strpos( $path, $root ) ) {
					return false;
				}
				$relative = ltrim( substr( $path, strlen( $root ) ), '/' );
				return ! self::should_skip( $relative );
			}
		);

		$iterator = new RecursiveIteratorIterator( $filter, RecursiveIteratorIterator::SELF_FIRST );

		foreach ( $iterator as $item ) {
			$path = wp_normalize_path( $item->getPathname() );
			if ( 0 !== strpos( $path, $root ) ) {
				continue;
			}

			$relative = ltrim( substr( $path, strlen( $root ) ), '/' );
			if ( self::should_skip( $relative ) ) {
				continue;
			}

			if ( $item->isFile() ) {
				fwrite( $fh, $relative . "\n" );
				$count++;
			}
		}

		// Only wp-content is exported. The root .htaccess and robots.txt belong to the server.

		fclose( $fh );
		// phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite, WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		$job['data']['file_count']  = $count;
		$job['data']['file_offset'] = 0;
		$job['step']                = 'zip';
		$job['progress']            = 38;
		$job['message']             = sprintf(
			/* translators: %s: number of files */
			__( 'Found %s files. Building archive…', 'siternet-website-migration' ),
			number_format_i18n( $count )
		);

		self::write_manifest( $job );

		return $job;
	}

	private static function zip_batch( $job ) {
		$zip_path = $job['data']['zip_file'];
		$list     = $job['data']['file_list'];
		$offset   = (int) $job['data']['file_offset'];
		$count    = (int) $job['data']['file_count'];

		$backup_dir = dirname( $zip_path );
		if ( ! is_dir( $backup_dir ) && ! wp_mkdir_p( $backup_dir ) ) {
			$job['error'] = __( 'Could not create the backup folder. Check disk space and permissions.', 'siternet-website-migration' );
			return $job;
		}

		$free = SITEWEMI_Plugin::free_disk_bytes();
		if ( $free > 0 && is_file( $zip_path ) ) {
			$used = (int) filesize( $zip_path );
			// Need roughly as much free space as the archive has already grown (plus headroom).
			if ( $used > 0 && $free < (int) min( $used * 0.05 + 100 * 1024 * 1024, 2 * 1024 * 1024 * 1024 ) ) {
				$job['error'] = __( 'The server is running out of disk space while creating the backup.', 'siternet-website-migration' );
				return $job;
			}
		}

		// Resume safely if a gateway timeout interrupted the previous batch.
		if ( $offset > 0 && ! is_file( $zip_path ) ) {
			$offset                       = 0;
			$job['data']['file_offset']   = 0;
			$job['data']['file_list_pos'] = 0;
		}

		$start      = microtime( true );
		$file_batch = SITEWEMI_Plugin::paced_batch( $job, self::FILE_BATCH, 400, 4000 );
		$use_cli    = self::cli_zip_available();

		// Prefer system `zip -0 -g` on large archives — appends without a full ZipArchive rewrite.
		if ( $use_cli ) {
			$job = self::zip_batch_cli( $job, $start, $file_batch );
			SITEWEMI_Plugin::adapt_pace( $job, $start, 'export' );
			return $job;
		}

		if ( ! SITEWEMI_Archive::zip_available() ) {
			$job['error'] = __( 'PHP ZipArchive is required. Ask your host to enable the zip extension.', 'siternet-website-migration' );
			return $job;
		}

		$zip  = new ZipArchive();
		$code = $zip->open( $zip_path, ( 0 === $offset ) ? ( ZipArchive::CREATE | ZipArchive::OVERWRITE ) : 0 );

		if ( true !== $code ) {
			$job['error'] = sprintf(
				/* translators: %s: ZipArchive open error code. */
				__( 'Could not write archive (code %s).', 'siternet-website-migration' ),
				$code
			);
			return $job;
		}

		if ( 0 === $offset ) {
			$manifest = $job['data']['tmp_dir'] . '/manifest.json';
			$sql      = $job['data']['sql_file'];
			if ( is_readable( $manifest ) ) {
				self::zip_add_stored( $zip, $manifest, 'manifest.json' );
			}
			if ( is_readable( $sql ) ) {
				self::zip_add_stored( $zip, $sql, 'database.sql' );
			}
			$job['data']['file_list_pos'] = 0;
		}

		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Read incremental file list while building the archive.
		$fh = fopen( $list, 'rb' );
		if ( ! $fh ) {
			$zip->close();
			$job['error'] = __( 'Could not read the file list.', 'siternet-website-migration' );
			return $job;
		}

		$list_pos = isset( $job['data']['file_list_pos'] ) ? (int) $job['data']['file_list_pos'] : 0;
		$line_no  = $offset;
		if ( $list_pos > 0 ) {
			fseek( $fh, $list_pos );
		} elseif ( $offset > 0 ) {
			$skipped = 0;
			while ( $skipped < $offset && false !== fgets( $fh ) ) {
				$skipped++;
			}
			$job['data']['file_list_pos'] = (int) ftell( $fh );
		}

		$batch_files = 0;
		$content_dir = trailingslashit( SITEWEMI_Plugin::content_dir() );
		// Grow close reserve as the archive gets huge (close() gets slower).
		$archive_mb  = is_file( $zip_path ) ? ( (int) filesize( $zip_path ) / 1048576 ) : 0;
		$close_reserve = self::ZIP_CLOSE_RESERVE + min( 8, $archive_mb / 512 );

		while ( false !== ( $line = fgets( $fh ) ) ) {
			$relative = trim( $line );
			$line_no++;
			$batch_files++;

			if ( '' !== $relative ) {
				if ( 0 === strpos( $relative, '__ABSPATH__/' ) ) {
					$src = ABSPATH . substr( $relative, strlen( '__ABSPATH__/' ) );
					$dst = 'site-root/' . substr( $relative, strlen( '__ABSPATH__/' ) );
				} else {
					$src = $content_dir . $relative;
					$dst = 'wp-content/' . $relative;
				}

				if ( is_file( $src ) && is_readable( $src ) ) {
					self::zip_add_stored( $zip, $src, $dst );
				}
			}

			if ( $batch_files >= $file_batch || SITEWEMI_Plugin::should_yield( $start, 'export', $close_reserve ) ) {
				break;
			}
		}

		$job['data']['file_list_pos'] = (int) ftell( $fh );
		fclose( $fh );
		// phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		$closed = $zip->close();
		if ( ! $closed ) {
			$retries = isset( $job['data']['zip_close_retries'] ) ? (int) $job['data']['zip_close_retries'] : 0;
			$retries++;
			$job['data']['zip_close_retries'] = $retries;
			if ( $retries >= 30 ) {
				$job['error'] = __( 'Could not finalize the archive. The server may have run out of disk space or hit a timeout.', 'siternet-website-migration' );
				return $job;
			}
			// Do not advance file_offset — retry the same batch.
			$job['message'] = __( 'Finalizing backup…', 'siternet-website-migration' );
			return $job;
		}

		$job['data']['zip_close_retries'] = 0;
		$job['data']['file_offset']       = $line_no;

		if ( $line_no >= $count ) {
			if ( ! is_file( $zip_path ) || filesize( $zip_path ) <= 0 ) {
				$job['error'] = __( 'Archive was not created. Try again — large sites may need a higher gateway timeout on the host.', 'siternet-website-migration' );
				return $job;
			}
			$job['step']     = 'finish';
			$job['progress'] = 92;
			$job['message']  = __( 'Finalizing backup…', 'siternet-website-migration' );
			return $job;
		}

		$job['progress'] = 38 + ( $count ? (int) floor( ( $line_no / $count ) * 52 ) : 38 );
		$job['message']  = sprintf(
			/* translators: 1: files added, 2: total files */
			__( 'Archiving files (%1$s / %2$s)…', 'siternet-website-migration' ),
			number_format_i18n( $line_no ),
			number_format_i18n( $count )
		);

		SITEWEMI_Plugin::adapt_pace( $job, $start, 'export' );
		return $job;
	}

	/**
	 * @return bool
	 */
	private static function cli_zip_available() {
		static $available = null;
		if ( null !== $available ) {
			return $available;
		}

		$disabled = array_map( 'trim', explode( ',', (string) ini_get( 'disable_functions' ) ) );
		if ( ! function_exists( 'exec' ) || in_array( 'exec', $disabled, true ) || in_array( 'escapeshellarg', $disabled, true ) ) {
			$available = false;
			return false;
		}

		$out  = array();
		$code = 1;
		@exec( 'zip -v 2>&1', $out, $code ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec -- Optional fast path for huge site exports.
		$available = ( 0 === (int) $code );
		return $available;
	}

	/**
	 * Append files with `zip -0 -g` (store, grow) — scales better than ZipArchive::close() on multi‑GB archives.
	 *
	 * @param array $job
	 * @param float $start
	 * @param int   $file_batch
	 * @return array
	 */
	private static function zip_batch_cli( $job, $start, $file_batch ) {
		$zip_path = $job['data']['zip_file'];
		$list     = $job['data']['file_list'];
		$offset   = (int) $job['data']['file_offset'];
		$count    = (int) $job['data']['file_count'];
		$tmp      = $job['data']['tmp_dir'];

		if ( 0 === $offset || ! is_file( $zip_path ) ) {
			if ( is_file( $zip_path ) ) {
				wp_delete_file( $zip_path );
			}
			// Seed archive with manifest + SQL via ZipArchive when available, else zip CLI.
			if ( SITEWEMI_Archive::zip_available() ) {
				$zip  = new ZipArchive();
				$code = $zip->open( $zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE );
				if ( true === $code ) {
					$manifest = $tmp . '/manifest.json';
					$sql      = $job['data']['sql_file'];
					if ( is_readable( $manifest ) ) {
						self::zip_add_stored( $zip, $manifest, 'manifest.json' );
					}
					if ( is_readable( $sql ) ) {
						self::zip_add_stored( $zip, $sql, 'database.sql' );
					}
					$zip->close();
				}
			}
			$job['data']['file_list_pos'] = 0;
			$offset                       = 0;
		}

		$fh = fopen( $list, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( ! $fh ) {
			$job['error'] = __( 'Could not read the file list.', 'siternet-website-migration' );
			return $job;
		}

		$list_pos = isset( $job['data']['file_list_pos'] ) ? (int) $job['data']['file_list_pos'] : 0;
		$line_no  = $offset;
		if ( $list_pos > 0 ) {
			fseek( $fh, $list_pos );
		}

		$content_batch = array();
		$root_batch    = array();
		$batch_files   = 0;
		$content_dir   = trailingslashit( SITEWEMI_Plugin::content_dir() );

		while ( false !== ( $line = fgets( $fh ) ) ) {
			$relative = trim( $line );
			$line_no++;
			$batch_files++;

			if ( '' !== $relative ) {
				if ( 0 === strpos( $relative, '__ABSPATH__/' ) ) {
					$name = substr( $relative, strlen( '__ABSPATH__/' ) );
					$src  = ABSPATH . $name;
					if ( is_file( $src ) && is_readable( $src ) ) {
						$root_batch[] = $name;
					}
				} else {
					$src = $content_dir . $relative;
					if ( is_file( $src ) && is_readable( $src ) ) {
						$content_batch[] = $relative;
					}
				}
			}

			if ( $batch_files >= $file_batch || SITEWEMI_Plugin::should_yield( $start, 'export', 1.5 ) ) {
				break;
			}
		}

		$job['data']['file_list_pos'] = (int) ftell( $fh );
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		if ( $content_batch ) {
			$ok = self::cli_zip_append( $zip_path, $content_dir, $content_batch, 'wp-content' );
			if ( ! $ok ) {
				$job['error'] = __( 'Could not append files to the archive (zip command failed).', 'siternet-website-migration' );
				return $job;
			}
		}
		if ( $root_batch ) {
			$ok = self::cli_zip_append( $zip_path, ABSPATH, $root_batch, 'site-root' );
			if ( ! $ok ) {
				$job['error'] = __( 'Could not append site-root files to the archive (zip command failed).', 'siternet-website-migration' );
				return $job;
			}
		}

		$job['data']['file_offset'] = $line_no;

		if ( $line_no >= $count ) {
			$job['step']     = 'finish';
			$job['progress'] = 92;
			$job['message']  = __( 'Finalizing backup…', 'siternet-website-migration' );
			return $job;
		}

		$job['progress'] = 38 + ( $count ? (int) floor( ( $line_no / $count ) * 52 ) : 38 );
		$job['message']  = sprintf(
			/* translators: 1: files added, 2: total files */
			__( 'Archiving files (%1$s / %2$s)…', 'siternet-website-migration' ),
			number_format_i18n( $line_no ),
			number_format_i18n( $count )
		);
		return $job;
	}

	/**
	 * @param string   $zip_path Absolute archive path.
	 * @param string   $chdir    Directory to run zip from.
	 * @param string[] $relatives Paths relative to $chdir.
	 * @param string   $prefix   Path prefix inside the archive (wp-content|site-root).
	 * @return bool
	 */
	private static function cli_zip_append( $zip_path, $chdir, $relatives, $prefix ) {
		if ( empty( $relatives ) ) {
			return true;
		}

		$list_file = trailingslashit( dirname( $zip_path ) ) . 'sitewemi-ziplist-' . wp_generate_password( 8, false, false ) . '.txt';
		$lines     = array();
		foreach ( $relatives as $rel ) {
			$rel = ltrim( str_replace( '\\', '/', (string) $rel ), '/' );
			if ( '' === $rel || false !== strpos( $rel, '..' ) ) {
				continue;
			}
			// zip stores paths as given; rename into prefix via -j is wrong. Use path prefix in list.
			$lines[] = $rel;
		}
		if ( ! $lines ) {
			return true;
		}

		file_put_contents( $list_file, implode( "\n", $lines ) . "\n" );

		$zip_path = wp_normalize_path( $zip_path );

		// Prefer running from the parent so archive entries are wp-content/...
		if ( 'wp-content' === $prefix ) {
			$parent = dirname( untrailingslashit( $chdir ) );
			$base   = basename( untrailingslashit( $chdir ) );
			$plist  = array();
			foreach ( $lines as $rel ) {
				$plist[] = $base . '/' . $rel;
			}
			file_put_contents( $list_file, implode( "\n", $plist ) . "\n" );
			$cmd = 'cd ' . escapeshellarg( $parent ) . ' && zip -0 -g ' . escapeshellarg( $zip_path ) . ' -@ < ' . escapeshellarg( $list_file ) . ' 2>&1';
		} elseif ( 'site-root' === $prefix ) {
			if ( is_file( $list_file ) ) {
				wp_delete_file( $list_file );
			}
			return self::cli_zip_append_root_via_archive( $zip_path, $relatives );
		} else {
			$cmd = 'cd ' . escapeshellarg( untrailingslashit( $chdir ) ) . ' && zip -0 -g ' . escapeshellarg( $zip_path ) . ' -@ < ' . escapeshellarg( $list_file ) . ' 2>&1';
		}

		$out  = array();
		$code = 1;
		@exec( $cmd, $out, $code ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_exec
		if ( is_file( $list_file ) ) {
			wp_delete_file( $list_file );
		}

		// zip returns 12 when "nothing to do" on some versions; 0/12 often OK enough.
		return ( 0 === (int) $code || 12 === (int) $code );
	}

	/**
	 * Small set of ABSPATH files (.htaccess, robots.txt) via ZipArchive into an existing CLI zip.
	 *
	 * @param string   $zip_path
	 * @param string[] $relatives
	 * @return bool
	 */
	private static function cli_zip_append_root_via_archive( $zip_path, $relatives ) {
		if ( ! SITEWEMI_Archive::zip_available() ) {
			return true;
		}
		$zip  = new ZipArchive();
		$code = $zip->open( $zip_path );
		if ( true !== $code ) {
			return false;
		}
		foreach ( $relatives as $rel ) {
			$rel = ltrim( str_replace( '\\', '/', (string) $rel ), '/' );
			$src = ABSPATH . $rel;
			if ( is_file( $src ) && is_readable( $src ) ) {
				self::zip_add_stored( $zip, $src, 'site-root/' . $rel );
			}
		}
		return (bool) $zip->close();
	}

	/**
	 * Add a file to the archive without Deflate compression (much faster; images/SQL are already dense).
	 *
	 * @param ZipArchive $zip
	 * @param string     $src Absolute path.
	 * @param string     $dst Path inside the archive.
	 */
	private static function zip_add_stored( $zip, $src, $dst ) {
		if ( ! $zip->addFile( $src, $dst ) ) {
			return;
		}
		if ( defined( 'ZipArchive::CM_STORE' ) && method_exists( $zip, 'setCompressionName' ) ) {
			$zip->setCompressionName( $dst, ZipArchive::CM_STORE );
		}
	}

	private static function finish( $job ) {
		$path = $job['data']['zip_file'];

		if ( ! is_file( $path ) || filesize( $path ) <= 0 ) {
			$offset = isset( $job['data']['file_offset'] ) ? (int) $job['data']['file_offset'] : 0;
			$total  = isset( $job['data']['file_count'] ) ? (int) $job['data']['file_count'] : 0;
			if ( $total > 0 && $offset < $total ) {
				$job['step']     = 'zip';
				$job['progress'] = 38 + (int) floor( ( $offset / $total ) * 52 );
				$job['message']  = __( 'Resuming archive after interruption…', 'siternet-website-migration' );
				return $job;
			}

			$job['error'] = __( 'Archive was not created. Try again — large sites may need a higher gateway timeout on the host.', 'siternet-website-migration' );
			return $job;
		}

		self::cleanup_private_dump( $job );

		if ( ! empty( $job['data']['tmp_dir'] ) ) {
			SITEWEMI_Job::rrmdir( $job['data']['tmp_dir'] );
		}

		$job['data']['file_size']    = filesize( $path );
		$job['data']['download_url'] = self::download_url( $job['data']['file_name'] );
		self::write_meta( $path );

		$job['step']     = 'done';
		$job['progress'] = 100;
		$job['message']  = __( 'Backup ready.', 'siternet-website-migration' );
		if ( class_exists( 'SITEWEMI_Admin', false ) ) {
			SITEWEMI_Admin::maybe_ask_for_review();
		}

		return $job;
	}

	/**
	 * Remove the private system-temp database dump after it is packed into the ZIP.
	 *
	 * @param array $job
	 */
	private static function cleanup_private_dump( $job ) {
		if ( ! empty( $job['data']['sql_file'] ) ) {
			SITEWEMI_Job::delete_file( $job['data']['sql_file'] );
		}
		if ( ! empty( $job['id'] ) ) {
			SITEWEMI_Job::rrmdir( SITEWEMI_Job::private_temp_dir( $job['id'] ) );
		}
	}

	private static function write_manifest( $job ) {
		global $wpdb, $wp_version;

		$runtime_siteurl = untrailingslashit( (string) site_url() );
		$runtime_home    = untrailingslashit( (string) home_url() );
		$option_siteurl  = untrailingslashit( (string) get_option( 'siteurl' ) );
		$option_home     = untrailingslashit( (string) get_option( 'home' ) );

		$manifest = array(
			'plugin'              => 'siternet-website-migration',
			'version'             => SITEWEMI_VERSION,
			// Runtime URLs (what site_url()/home_url() return — may follow WP_HOME constants).
			'siteurl'             => $runtime_siteurl ? $runtime_siteurl : $option_siteurl,
			'home'                => $runtime_home ? $runtime_home : $option_home,
			// Raw options when they differ from runtime (constants overriding DB).
			'internal_siteurl'    => ( $option_siteurl && $option_siteurl !== $runtime_siteurl ) ? $option_siteurl : '',
			'internal_home'       => ( $option_home && $option_home !== $runtime_home ) ? $option_home : '',
			// Theme/plugins stored here (excluded from SQL dump).
			// This plugin is not in the export; the destination keeps its own copy active.
			'plugins'             => array_values( array_diff( (array) get_option( 'active_plugins', array() ), array( SITEWEMI_PLUGIN_BASENAME ) ) ),
			'template'            => (string) get_option( 'template', '' ),
			'stylesheet'          => (string) get_option( 'stylesheet', '' ),
			'permalink_structure' => (string) get_option( 'permalink_structure', '' ),
			'category_base'       => (string) get_option( 'category_base', '' ),
			'tag_base'            => (string) get_option( 'tag_base', '' ),
			'prefix'              => $wpdb->prefix,
			'wp_version'          => $wp_version,
			'php_version'         => PHP_VERSION,
			'multisite'           => is_multisite(),
			'charset'             => $wpdb->charset,
			'created_at'          => gmdate( 'c' ),
			'table_count'         => isset( $job['data']['table_count'] ) ? (int) $job['data']['table_count'] : 0,
			'file_count'          => isset( $job['data']['file_count'] ) ? (int) $job['data']['file_count'] : 0,
			'content_dir'         => defined( 'WP_CONTENT_DIR' ) ? (string) WP_CONTENT_DIR : (string) SITEWEMI_Plugin::content_dir(),
			'abspath'             => wp_normalize_path( (string) ABSPATH ),
		);

		file_put_contents(
			$job['data']['tmp_dir'] . '/manifest.json',
			wp_json_encode( $manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES )
		);
	}

	private static function guard() {
		if ( ! SITEWEMI_Plugin::current_user_can() ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'siternet-website-migration' ) ), 403 );
		}
		check_ajax_referer( 'sitewemi_admin', 'nonce' );
	}

	private static function job_from_request() {
		$id     = SITEWEMI_Plugin::job_request_string( 'job_id' );
		$secret = SITEWEMI_Plugin::job_request_string( 'job_secret' );
		return SITEWEMI_Job::authenticate( $id, $secret );
	}
}
