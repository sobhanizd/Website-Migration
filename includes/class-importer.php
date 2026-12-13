<?php
/**
 * Chunked upload and site import.
 *
 * @package SiternetWebsiteMigration
 */

defined( 'ABSPATH' ) || exit;

class SITEWEMI_Importer {

	const EXTRACT_BATCH = 60;

	private static $ajax_ready = false;

	public static function init() {
		if ( self::$ajax_ready ) {
			return;
		}
		self::$ajax_ready = true;

		add_action( 'wp_ajax_sitewemi_upload_chunk', array( __CLASS__, 'ajax_upload_chunk' ) );
		add_action( 'wp_ajax_sitewemi_import_start', array( __CLASS__, 'ajax_start' ) );
		add_action( 'wp_ajax_sitewemi_restore_backup', array( __CLASS__, 'ajax_restore' ) );
		add_action( 'wp_ajax_sitewemi_import_step', array( __CLASS__, 'ajax_step' ) );
		add_action( 'wp_ajax_nopriv_sitewemi_import_step', array( __CLASS__, 'ajax_step' ) );
	}

	public static function ajax_upload_chunk() {
		self::guard_user();
		SITEWEMI_Plugin::boost();

		$upload_id = preg_replace( '/[^A-Za-z0-9_-]/', '', SITEWEMI_Plugin::verified_post_string( 'upload_id' ) );
		$index     = SITEWEMI_Plugin::verified_post_int( 'chunk_index', -1 );
		$total     = SITEWEMI_Plugin::verified_post_int( 'total_chunks', 0 );
		$name      = sanitize_file_name( SITEWEMI_Plugin::verified_post_string( 'file_name', 'backup.zip' ) );

		if ( ! $upload_id || $index < 0 || $total < 1 ) {
			wp_send_json_error( array( 'message' => __( 'Invalid upload request.', 'siternet-website-migration' ) ) );
		}

		$ext = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );
		if ( 'zip' !== $ext ) {
			wp_send_json_error( array( 'message' => __( 'Please upload a .zip backup created by this plugin.', 'siternet-website-migration' ) ) );
		}

		SITEWEMI_Job::ensure_storage();
		$dir = SITEWEMI_Job::dir() . '/tmp/upload-' . $upload_id;
		if ( ! wp_mkdir_p( $dir ) || ! wp_is_writable( $dir ) ) {
			wp_send_json_error( array( 'message' => __( 'Could not create a writable upload folder. Check folder permissions.', 'siternet-website-migration' ) ) );
		}

		$chunk_path = $dir . '/chunk-' . str_pad( (string) $index, 8, '0', STR_PAD_LEFT );
		$saved      = self::save_uploaded_chunk( $chunk_path );
		if ( is_wp_error( $saved ) ) {
			$status = 'sitewemi_chunk_size' === $saved->get_error_code() ? 413 : 400;
			wp_send_json_error(
				array(
					'message'    => $saved->get_error_message(),
					'chunk_size' => SITEWEMI_Plugin::max_chunk_size(),
				),
				$status
			);
		}

		$have  = glob( $dir . '/chunk-*' );
		$ready = is_array( $have ) && count( $have ) >= $total;
		$path  = $dir . '/backup.zip';

		if ( $ready && ! is_file( $path ) ) {
			// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Assemble uploaded chunks into one backup file.
			$out = fopen( $path, 'wb' );
			if ( ! $out ) {
				wp_send_json_error( array( 'message' => __( 'Could not assemble the uploaded backup.', 'siternet-website-migration' ) ) );
			}
			for ( $i = 0; $i < $total; $i++ ) {
				$part = $dir . '/chunk-' . str_pad( (string) $i, 8, '0', STR_PAD_LEFT );
				if ( ! is_readable( $part ) ) {
					fclose( $out );
					wp_delete_file( $path );
					wp_send_json_error( array( 'message' => __( 'Upload is incomplete. Please try again.', 'siternet-website-migration' ) ) );
				}
				$in = fopen( $part, 'rb' );
				stream_copy_to_stream( $in, $out );
				fclose( $in );
			}
			fclose( $out );
			// phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose

			foreach ( glob( $dir . '/chunk-*' ) as $part ) {
				wp_delete_file( $part );
			}
		}

		wp_send_json_success(
			array(
				'done'      => is_file( $path ),
				'upload_id' => $upload_id,
				'received'  => is_array( $have ) ? count( $have ) : 0,
				'total'     => $total,
			)
		);
	}

	/**
	 * @param string $chunk_path
	 * @return true|WP_Error
	 */
	private static function save_uploaded_chunk( $chunk_path ) {
		$file = null;
		foreach ( array( 'upload-file', 'chunk', 'file', 'async-upload' ) as $key ) {
			$upload = SITEWEMI_Plugin::verified_files( $key );
			if ( $upload ) {
				$file = $upload;
				break;
			}
		}

		if ( $file ) {
			$code = isset( $file['error'] ) ? (int) $file['error'] : UPLOAD_ERR_NO_FILE;
			if ( UPLOAD_ERR_OK !== $code ) {
				return new WP_Error( self::upload_error_code( $code ), self::upload_error_message( $code ) );
			}

			$dest_dir = dirname( $chunk_path );
			wp_mkdir_p( $dest_dir );

			$filter = static function ( $dirs ) use ( $dest_dir ) {
				return array(
					'path'    => $dest_dir,
					'url'     => '',
					'subdir'  => '',
					'basedir' => $dest_dir,
					'baseurl' => '',
					'error'   => false,
				);
			};
			add_filter( 'upload_dir', $filter, 999 );

			$overrides = array(
				'test_form'                => false,
				'test_type'                => false,
				'unique_filename_callback' => static function () use ( $chunk_path ) {
					return basename( $chunk_path );
				},
			);

			$result = wp_handle_upload( $file, $overrides );
			remove_filter( 'upload_dir', $filter, 999 );

			if ( ! empty( $result['error'] ) ) {
				return new WP_Error( 'sitewemi_chunk', (string) $result['error'] );
			}

			if ( ! empty( $result['file'] ) && is_readable( $result['file'] ) ) {
				if ( wp_normalize_path( $result['file'] ) !== wp_normalize_path( $chunk_path ) ) {
					// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Move handled upload into the deterministic chunk path.
					@rename( $result['file'], $chunk_path );
				}
				if ( is_file( $chunk_path ) ) {
					return true;
				}
			}
		}

		if ( SITEWEMI_Plugin::verified_post( 'chunk_b64' ) ) {
			$raw = base64_decode( (string) SITEWEMI_Plugin::verified_post_string( 'chunk_b64' ), true );
			if ( false !== $raw && '' !== $raw && false !== file_put_contents( $chunk_path, $raw, LOCK_EX ) ) {
				return true;
			}
		}

		$length = isset( $_SERVER['CONTENT_LENGTH'] ) ? (int) $_SERVER['CONTENT_LENGTH'] : 0;
		$post   = SITEWEMI_Plugin::parse_ini_size( (string) ini_get( 'post_max_size' ), 0 );
		if ( $post > 0 && $length > $post ) {
			return new WP_Error(
				'sitewemi_chunk_size',
				__( 'Chunk was larger than this server’s post_max_size. The plugin will retry with a smaller chunk.', 'siternet-website-migration' )
			);
		}

		return new WP_Error(
			'sitewemi_chunk',
			__( 'Chunk was not received. Try a smaller chunk or check server limits.', 'siternet-website-migration' )
		);
	}

	/**
	 * @param int $code
	 * @return string
	 */
	private static function upload_error_message( $code ) {
		switch ( $code ) {
			case UPLOAD_ERR_INI_SIZE:
			case UPLOAD_ERR_FORM_SIZE:
				return __( 'Chunk was larger than this server’s upload limit. The plugin will retry with a smaller chunk.', 'siternet-website-migration' );
			case UPLOAD_ERR_PARTIAL:
				return __( 'Chunk upload was interrupted. Retrying…', 'siternet-website-migration' );
			case UPLOAD_ERR_NO_TMP_DIR:
				return __( 'PHP has no temporary upload folder. Ask the host to fix upload_tmp_dir.', 'siternet-website-migration' );
			case UPLOAD_ERR_CANT_WRITE:
				return __( 'PHP could not write the uploaded chunk to disk.', 'siternet-website-migration' );
			case UPLOAD_ERR_EXTENSION:
				return __( 'A PHP extension blocked the uploaded chunk.', 'siternet-website-migration' );
			default:
				return __( 'Chunk was not received. Try a smaller chunk or check server limits.', 'siternet-website-migration' );
		}
	}

	/**
	 * @param int $code
	 * @return string
	 */
	private static function upload_error_code( $code ) {
		switch ( $code ) {
			case UPLOAD_ERR_INI_SIZE:
			case UPLOAD_ERR_FORM_SIZE:
			case UPLOAD_ERR_PARTIAL:
				return 'sitewemi_chunk_size';
			default:
				return 'sitewemi_chunk';
		}
	}

	public static function ajax_start() {
		self::guard_user();
		SITEWEMI_Plugin::boost();

		if ( is_multisite() ) {
			wp_send_json_error( array( 'message' => __( 'Multisite is not supported in this version.', 'siternet-website-migration' ) ) );
		}

		$upload_id = preg_replace( '/[^A-Za-z0-9_-]/', '', SITEWEMI_Plugin::verified_post_string( 'upload_id' ) );
		$path      = SITEWEMI_Job::dir() . '/tmp/upload-' . $upload_id . '/backup.zip';

		if ( ! $upload_id || ! is_readable( $path ) ) {
			wp_send_json_error( array( 'message' => __( 'Uploaded backup not found.', 'siternet-website-migration' ) ) );
		}

		$file_name = sanitize_file_name( SITEWEMI_Plugin::verified_post_string( 'file_name', 'import.zip' ) );
		SITEWEMI_Exporter::keep_backup( $path, $file_name );

		self::begin_import( $path, $upload_id, false );
	}

	public static function ajax_restore() {
		self::guard_user();
		SITEWEMI_Plugin::boost();

		if ( is_multisite() ) {
			wp_send_json_error( array( 'message' => __( 'Multisite is not supported in this version.', 'siternet-website-migration' ) ) );
		}

		$file = sanitize_file_name( SITEWEMI_Plugin::verified_post_string( 'file' ) );
		$path = SITEWEMI_Exporter::safe_path( $file );

		if ( ! $path ) {
			wp_send_json_error( array( 'message' => __( 'Backup not found on this host.', 'siternet-website-migration' ) ) );
		}

		self::begin_import( $path, '', true );
	}

	/**
	 * @param string $path
	 * @param string $upload_id
	 * @param bool   $keep_archive Do not delete the .zip after restore.
	 */
	private static function begin_import( $path, $upload_id, $keep_archive ) {
		$zip = SITEWEMI_Archive::open_read( $path );
		if ( is_wp_error( $zip ) ) {
			wp_send_json_error( array( 'message' => $zip->get_error_message() ) );
		}

		$raw = SITEWEMI_Archive::read_entry( $zip, 'manifest.json' );
		$zip->close();

		$manifest = json_decode( (string) $raw, true );
		$allowed  = array( 'siternet-website-migration', 'easy-site-migrate' );
		if ( ! is_array( $manifest ) || empty( $manifest['plugin'] ) || ! in_array( $manifest['plugin'], $allowed, true ) ) {
			wp_send_json_error( array( 'message' => __( 'This file is not a Siternet Website Migration backup. Please export a new .zip with this plugin.', 'siternet-website-migration' ) ) );
		}

		if ( ! empty( $manifest['multisite'] ) ) {
			wp_send_json_error( array( 'message' => __( 'This backup is from a multisite install, which is not supported.', 'siternet-website-migration' ) ) );
		}

		// The restored site keeps this site's own URLs, exactly as WordPress reports them.
		// Read this site's own URLs from the database, not through other plugins' URL filters.
		$dest_home    = untrailingslashit( (string) self::raw_option( 'home' ) );
		$dest_siteurl = untrailingslashit( (string) self::raw_option( 'siteurl' ) );
		if ( ! preg_match( '#^https?://#i', $dest_home ) ) {
			$dest_home = untrailingslashit( (string) home_url() );
		}
		if ( ! preg_match( '#^https?://#i', $dest_siteurl ) ) {
			$dest_siteurl = $dest_home;
		}
		if ( defined( 'WP_HOME' ) && WP_HOME ) {
			$dest_home = untrailingslashit( (string) WP_HOME );
		}
		if ( defined( 'WP_SITEURL' ) && WP_SITEURL ) {
			$dest_siteurl = untrailingslashit( (string) WP_SITEURL );
		}

		$job = SITEWEMI_Job::create(
			'import',
			array(
				'upload_id'        => $upload_id,
				'archive'          => $path,
				'keep_archive'     => $keep_archive,
				'extract_index'    => 0,
				'sql_file'         => '',
				'sql_pos'          => 0,
				'old_url'          => untrailingslashit( isset( $manifest['home'] ) ? $manifest['home'] : $manifest['siteurl'] ),
				'old_home'         => untrailingslashit( isset( $manifest['home'] ) ? $manifest['home'] : '' ),
				'old_siteurl'      => untrailingslashit( isset( $manifest['siteurl'] ) ? $manifest['siteurl'] : '' ),
				'internal_home'    => untrailingslashit( ! empty( $manifest['internal_home'] ) ? $manifest['internal_home'] : '' ),
				'internal_siteurl' => untrailingslashit( ! empty( $manifest['internal_siteurl'] ) ? $manifest['internal_siteurl'] : '' ),
				'old_content_dir'  => ! empty( $manifest['content_dir'] ) ? (string) $manifest['content_dir'] : '',
				'old_prefix'       => isset( $manifest['prefix'] ) ? (string) $manifest['prefix'] : '',
				'new_url'          => $dest_home,
				'dest_home'        => $dest_home,
				'dest_siteurl'     => $dest_siteurl,
				'manifest'         => $manifest,
			)
		);

		if ( is_wp_error( $job ) ) {
			wp_send_json_error( array( 'message' => $job->get_error_message() ) );
		}

		// Keep this import's step requests away from plugin and theme files being replaced.
		SITEWEMI_Plugin::remove_import_keepalive();
		SITEWEMI_Plugin::install_import_isolation( $job['id'] );

		$job['data']['sql_file'] = SITEWEMI_Job::private_dbdump_path( $job['id'] );
		$job['step']             = 'extract';
		$job['progress']         = 2;
		$job['message']          = __( 'Backup received. Restoring files…', 'siternet-website-migration' );
		SITEWEMI_Job::save( $job );

		wp_send_json_success(
			array(
				'job_id'     => $job['id'],
				'job_secret' => $job['secret'],
				'old_url'    => $job['data']['old_url'],
				'new_url'    => $job['data']['new_url'],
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

		$job = self::job_from_request();
		if ( ! $job ) {
			self::flush_output_buffers();
			wp_send_json_error( array( 'message' => __( 'Import job not found or expired. Please upload again.', 'siternet-website-migration' ) ) );
		}

		if ( ! empty( $job['error'] ) ) {
			self::flush_output_buffers();
			wp_send_json_error( array( 'message' => $job['error'] ) );
		}

		// Keep the import loader alive while steps are running.
		$import_lock = SITEWEMI_Plugin::import_lock_file();
		if ( $import_lock && is_file( $import_lock ) ) {
			@touch( $import_lock ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}

		if ( ! SITEWEMI_Job::acquire_step_lock( $job['id'] ) ) {
			self::flush_output_buffers();
			wp_send_json_success(
				array(
					'done'     => false,
					'progress' => (int) $job['progress'],
					'message'  => __( 'Previous step still running, waiting…', 'siternet-website-migration' ),
					'step'     => $job['step'],
					'batch_ms' => 0,
				)
			);
		}

		try {
			switch ( $job['step'] ) {
				case 'extract':
					$job = self::extract_batch( $job );
					break;
				case 'mu_plugins':
					$job = self::extract_mu_plugins( $job );
					break;
				case 'db':
					$job = SITEWEMI_Database::import_batch( $job );
					break;
				case 'replace':
				case 'finish':
					$job = self::finish( $job );
					break;
				case 'done':
					// Already finished (overlapping retry) — return success, do not error.
					break;
				case 'prepare_copy':
				case 'copy':
					$job['error'] = __( 'This import was started by an older version of the plugin. Please upload the backup again.', 'siternet-website-migration' );
					break;
				default:
					$job['error'] = __( 'Unknown import step.', 'siternet-website-migration' );
			}
		} catch ( Exception $e ) {
			$job['error'] = $e->getMessage();
		} catch ( Throwable $e ) {
			$job['error'] = $e->getMessage();
		}

		SITEWEMI_Job::save( $job );
		SITEWEMI_Job::release_step_lock( $job['id'] );

		self::flush_output_buffers();

		if ( ! empty( $job['error'] ) ) {
			self::cleanup_private_dump( $job );
			SITEWEMI_Plugin::remove_import_keepalive();
			wp_send_json_error( array( 'message' => $job['error'] ) );
		}

		$home = untrailingslashit( ! empty( $job['data']['dest_home'] ) ? $job['data']['dest_home'] : home_url() );

		$payload = array(
			'done'     => ( 'done' === $job['step'] ),
			'progress' => (int) $job['progress'],
			'message'  => $job['message'],
			'step'     => $job['step'],
			'home_url' => trailingslashit( $home ),
			'batch_ms' => isset( $job['data']['batch_ms'] ) ? (int) $job['data']['batch_ms'] : 0,
			'pace'     => isset( $job['data']['pace'] ) ? (float) $job['data']['pace'] : 1.4,
		);

		if ( $payload['done'] ) {
			// The imported users table is live now: sign in with an account from the exported site.
			$payload['admin_url']      = wp_login_url( admin_url() );
			$payload['permalinks_url'] = admin_url( 'options-permalink.php#submit' );
		}

		wp_send_json_success( $payload );
	}

	private static function flush_output_buffers() {
		while ( ob_get_level() ) {
			ob_end_clean();
		}
	}

	/**
	 * Restore archive entries straight into wp-content, a batch of entries per request.
	 * This plugin's own folder, drop-ins and mu-plugins are skipped here; mu-plugins get their own step.
	 *
	 * @param array $job
	 * @return array
	 */
	private static function extract_batch( $job ) {
		$zip = SITEWEMI_Archive::open_read( $job['data']['archive'] );
		if ( is_wp_error( $zip ) ) {
			$job['error'] = $zip->get_error_message();
			return $job;
		}

		$total   = $zip->numFiles;
		$index   = (int) $job['data']['extract_index'];
		$end     = $index;
		$start   = microtime( true );
		$batch   = SITEWEMI_Plugin::paced_batch( $job, self::EXTRACT_BATCH, 30, 150 );
		$done_n  = 0;
		$dropins = self::dropin_names();

		for ( $i = $index; $i < $total; $i++ ) {
			$stat = @$zip->statIndex( $i );
			$size = ( is_array( $stat ) && isset( $stat['size'] ) ) ? (int) $stat['size'] : 0;
			if ( $done_n > 0 && $size > 3 * 1024 * 1024 && SITEWEMI_Plugin::should_yield( $start, 'import', 1.25 ) ) {
				break;
			}

			$name = $zip->getNameIndex( $i );
			$end  = $i + 1;
			if ( false === $name || '' === $name ) {
				continue;
			}

			$name   = ltrim( str_replace( '\\', '/', (string) $name ), '/' );
			$target = self::extract_target( $name, $job, $dropins );
			if ( is_wp_error( $target ) ) {
				$zip->close();
				$job['error'] = $target->get_error_message();
				return $job;
			}
			if ( '' === $target ) {
				continue;
			}

			if ( '/' === substr( $name, -1 ) ) {
				wp_mkdir_p( $target );
				continue;
			}

			if ( ! self::extract_entry( $zip, $name, $target ) ) {
				$zip->close();
				$job['error'] = sprintf(
					/* translators: %s: file path inside the backup */
					__( 'Could not write %s. Check folder permissions and free disk space.', 'siternet-website-migration' ),
					$name
				);
				return $job;
			}

			$done_n++;
			if ( $done_n >= $batch || SITEWEMI_Plugin::should_yield( $start, 'import' ) ) {
				break;
			}
		}

		$zip->close();
		$job['data']['extract_index'] = $end;

		if ( $end >= $total ) {
			if ( ! is_readable( $job['data']['sql_file'] ) ) {
				$job['error'] = __( 'database.sql is missing from the backup.', 'siternet-website-migration' );
				return $job;
			}

			$job['step']     = 'mu_plugins';
			$job['progress'] = 50;
			$job['message']  = __( 'Activating mu-plugins…', 'siternet-website-migration' );
			SITEWEMI_Plugin::adapt_pace( $job, $start, 'import' );
			return $job;
		}

		$job['progress'] = 2 + ( $total ? (int) floor( ( $end / $total ) * 48 ) : 0 );
		$job['message']  = sprintf(
			/* translators: 1: restored entries, 2: total entries */
			__( 'Restoring files (%1$s / %2$s)…', 'siternet-website-migration' ),
			number_format_i18n( $end ),
			number_format_i18n( $total )
		);
		SITEWEMI_Plugin::adapt_pace( $job, $start, 'import' );
		return $job;
	}

	/**
	 * Restore wp-content/mu-plugins after the other files, in one request.
	 *
	 * @param array $job
	 * @return array
	 */
	private static function extract_mu_plugins( $job ) {
		$zip = SITEWEMI_Archive::open_read( $job['data']['archive'] );
		if ( is_wp_error( $zip ) ) {
			$job['error'] = $zip->get_error_message();
			return $job;
		}

		// Host-specific loaders that must not move to another server.
		$exclude = array(
			'endurance-page-cache.php',
			'endurance-php-edge.php',
			'endurance-browser-cache.php',
			'gd-system-plugin.php',
			'sitewemi-import-keepalive.php',
			'esm-import-keepalive.php',
		);
		$prefix  = 'wp-content/mu-plugins/';
		$base    = trailingslashit( SITEWEMI_Plugin::content_dir() ) . 'mu-plugins';

		for ( $i = 0; $i < $zip->numFiles; $i++ ) {
			$name = ltrim( str_replace( '\\', '/', (string) $zip->getNameIndex( $i ) ), '/' );
			if ( 0 !== strpos( $name, $prefix ) ) {
				continue;
			}
			$rel = substr( $name, strlen( $prefix ) );
			if ( '' === $rel || in_array( $rel, $exclude, true ) ) {
				continue;
			}
			$target = SITEWEMI_Archive::safe_target( $base, $rel );
			if ( is_wp_error( $target ) ) {
				$zip->close();
				$job['error'] = $target->get_error_message();
				return $job;
			}
			if ( '/' === substr( $rel, -1 ) ) {
				wp_mkdir_p( $target );
				continue;
			}
			self::extract_entry( $zip, $name, $target );
		}
		$zip->close();

		$job['step']     = 'db';
		$job['progress'] = 52;
		$job['message']  = __( 'Restoring database…', 'siternet-website-migration' );
		return $job;
	}

	/**
	 * Where an archive entry is restored ('' to skip).
	 *
	 * @param string $name    Entry name.
	 * @param array  $job
	 * @param array  $dropins Drop-in file names relative to wp-content.
	 * @return string|WP_Error
	 */
	private static function extract_target( $name, $job, $dropins ) {
		if ( 'database.sql' === $name ) {
			return $job['data']['sql_file'];
		}
		if ( 0 !== strpos( $name, 'wp-content/' ) ) {
			// manifest.json was read at the start; site-root files from older exports are not restored.
			return '';
		}

		$rel = ltrim( substr( $name, strlen( 'wp-content/' ) ), '/' );
		if ( '' === $rel || 0 === strpos( $rel . '/', 'mu-plugins/' ) ) {
			return '';
		}
		if ( in_array( rtrim( $rel, '/' ), $dropins, true ) ) {
			return '';
		}
		if ( 0 === strpos( $rel, 'plugins/' . dirname( SITEWEMI_PLUGIN_BASENAME ) . '/' ) ) {
			return '';
		}
		if ( class_exists( 'SITEWEMI_Exporter', false ) && SITEWEMI_Exporter::should_skip( $rel ) ) {
			return '';
		}

		return SITEWEMI_Archive::safe_target( SITEWEMI_Plugin::content_dir(), $rel );
	}

	/**
	 * @param ZipArchive $zip
	 * @param string     $name
	 * @param string     $target
	 * @return bool
	 */
	private static function extract_entry( $zip, $name, $target ) {
		wp_mkdir_p( dirname( $target ) );
		$stream = $zip->getStream( $name );
		if ( ! $stream ) {
			return false;
		}
		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Stream zip entries to disk.
		$out = @fopen( $target, 'wb' );
		if ( ! $out ) {
			fclose( $stream );
			return false;
		}
		$ok = false !== stream_copy_to_stream( $stream, $out );
		fclose( $out );
		fclose( $stream );
		// phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		return $ok;
	}

	/**
	 * Drop-in file names (advanced-cache.php, db.php, object-cache.php, …) belong to this server.
	 *
	 * @return string[]
	 */
	private static function dropin_names() {
		if ( ! function_exists( '_get_dropins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		return function_exists( '_get_dropins' ) ? array_keys( _get_dropins() ) : array();
	}

	/**
	 * Final step: activate the exported site's plugins and theme, turn off plugins that
	 * break login or force SSL on the new host, then remove temporary files.
	 *
	 * @param array $job
	 * @return array
	 */
	private static function finish( $job ) {
		SITEWEMI_Plugin::flush_runtime_cache();
		SITEWEMI_Database::delete_transients();

		$manifest = ! empty( $job['data']['manifest'] ) && is_array( $job['data']['manifest'] ) ? $job['data']['manifest'] : array();
		SITEWEMI_Database::apply_manifest_plugins_theme( $manifest );
		SITEWEMI_Database::migrate_prefix_keys( $job );
		SITEWEMI_Plugin::deactivate_redirect_prone_plugins();
		SITEWEMI_URL_Guard::remember( $job );
		SITEWEMI_URL_Guard::clear_builder_cache();
		update_option( SITEWEMI_URL_Guard::PURGE, 1, false );
		SITEWEMI_Plugin::keep_self_active();

		SITEWEMI_Admin::maybe_ask_for_review();

		if ( ! empty( $job['data']['upload_id'] ) ) {
			SITEWEMI_Job::rrmdir( SITEWEMI_Job::dir() . '/tmp/upload-' . $job['data']['upload_id'] );
		}
		self::cleanup_private_dump( $job );
		SITEWEMI_Plugin::remove_import_keepalive();
		SITEWEMI_Plugin::flush_runtime_cache();

		$job['step']     = 'done';
		$job['progress'] = 100;
		$job['message']  = __( 'Migration complete.', 'siternet-website-migration' );

		return $job;
	}

	/**
	 * Remove the private system-temp database file after restore.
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

	/**
	 * @param string $name
	 * @return string
	 */
	private static function raw_option( $name ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Bypass option filters on purpose.
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", $name ) );
	}

	private static function guard_user() {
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
