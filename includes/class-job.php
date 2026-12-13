<?php

/**
 * File-based job state.
 *
 * @package SiternetWebsiteMigration
 */

defined( 'ABSPATH' ) || exit;

class SITEWEMI_Job {

	const PREFIX_TOKEN = '__SITEWEMI_TBL_PREFIX__';

	/**
	 * @var string|null
	 */
	private static $dir = null;

	/**
	 * @return bool
	 */
	public static function ensure_storage() {
		$dir = self::dir();
		if ( ! $dir ) {
			return false;
		}

		$dirs = array(
			$dir,
			$dir . '/jobs',
			$dir . '/backups',
			$dir . '/tmp',
		);

		foreach ( $dirs as $path ) {
			if ( ! is_dir( $path ) && ! wp_mkdir_p( $path ) ) {
				return false;
			}
			if ( ! wp_is_writable( $path ) ) {
				return false;
			}
		}

		self::write_if_missing( $dir . '/index.php', "<?php\n// Silence is golden.\n" );
		self::write_if_missing(
			$dir . '/.htaccess',
			"<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n"
		);
		self::write_if_missing(
			$dir . '/web.config',
			"<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>\n"
		);

		return true;
	}

	/**
	 * @return string
	 */
	public static function dir() {
		if ( null !== self::$dir && '' !== self::$dir ) {
			return self::$dir;
		}

		foreach ( self::candidate_dirs() as $candidate ) {
			if ( self::prepare_dir( $candidate ) ) {
				self::$dir = $candidate;
				self::remember_dir( $candidate );
				return self::$dir;
			}
		}

		$uploads = SITEWEMI_Plugin::uploads_basedir();
		self::$dir = $uploads ? trailingslashit( $uploads ) . 'siternet-website-migration' : '';
		return self::$dir;
	}

	/**
	 * @param string $type export|import
	 * @param array  $data
	 * @return array|WP_Error
	 */
	public static function create( $type, $data = array() ) {
		if ( ! self::ensure_storage() ) {
			return new WP_Error(
				'sitewemi_storage',
				__( 'This site cannot save migration files. Make the uploads folder writable and try again.', 'siternet-website-migration' )
			);
		}

		$job = array(
			'id'         => wp_generate_password( 20, false, false ),
			'secret'     => wp_generate_password( 32, false, false ),
			'type'       => $type,
			'step'       => 'init',
			'progress'   => 0,
			'message'    => '',
			'error'      => '',
			'created_at' => time(),
			'data'       => $data,
		);

		if ( ! self::save( $job ) ) {
			return new WP_Error(
				'sitewemi_storage',
				__( 'Could not write the migration job file. Check folder permissions and free disk space.', 'siternet-website-migration' )
			);
		}

		$loaded = self::load( $job['id'] );
		if ( ! $loaded || empty( $loaded['secret'] ) || ! hash_equals( $loaded['secret'], $job['secret'] ) ) {
			return new WP_Error(
				'sitewemi_storage',
				__( 'The migration job was written but could not be read back. Check folder permissions.', 'siternet-website-migration' )
			);
		}

		return $job;
	}

	/**
	 * @param string $id
	 * @return array|null
	 */
	public static function load( $id ) {
		$id = self::sanitize_id( $id );
		if ( ! $id ) {
			return null;
		}

		foreach ( self::job_search_paths( $id ) as $file ) {
			if ( ! is_readable( $file ) ) {
				continue;
			}
			$json = file_get_contents( $file );
			$job  = json_decode( (string) $json, true );
			if ( is_array( $job ) && ! empty( $job['id'] ) ) {
				return $job;
			}
		}

		return null;
	}

	/**
	 * @param array $job
	 * @return bool
	 */
	public static function save( $job ) {
		if ( empty( $job['id'] ) ) {
			return false;
		}
		if ( ! self::ensure_storage() ) {
			return false;
		}

		$file = self::path( $job['id'] );
		$json = self::encode( $job );
		if ( false === $json ) {
			return false;
		}

		$ok = false !== file_put_contents( $file, $json, LOCK_EX );
		if ( $ok && function_exists( 'clearstatcache' ) ) {
			clearstatcache( true, $file );
		}

		if ( $ok ) {
			self::publish_status( $job );
		}

		return $ok && is_readable( $file );
	}

	/**
	 * Publish status option for the browser poller.
	 *
	 * @param array $job
	 */
	public static function publish_status( $job ) {
		if ( empty( $job['id'] ) ) {
			return;
		}
		// The options table is being replaced during the database step; the job file is the status source.
		if ( isset( $job['type'], $job['step'] ) && 'import' === $job['type'] && 'db' === $job['step'] ) {
			return;
		}

		$type = ! empty( $job['error'] ) ? 'error' : ( ( isset( $job['step'] ) && 'done' === $job['step'] ) ? 'done' : 'progress' );
		$data = array(
			'type'     => $type,
			'job_id'   => (string) $job['id'],
			'step'     => isset( $job['step'] ) ? (string) $job['step'] : '',
			'progress' => isset( $job['progress'] ) ? (int) $job['progress'] : 0,
			'message'  => isset( $job['message'] ) ? (string) $job['message'] : '',
			'done'     => ( isset( $job['step'] ) && 'done' === $job['step'] ),
		);
		if ( ! empty( $job['error'] ) ) {
			$data['message'] = (string) $job['error'];
			$data['title']   = __( 'Unable to complete migration', 'siternet-website-migration' );
		}
		if ( ! empty( $data['done'] ) && ! empty( $job['data'] ) && is_array( $job['data'] ) ) {
			if ( ! empty( $job['data']['download_url'] ) ) {
				$data['download']  = $job['data']['download_url'];
				$data['file_name'] = isset( $job['data']['file_name'] ) ? $job['data']['file_name'] : '';
				$data['file_size'] = isset( $job['data']['file_size'] ) ? size_format( (int) $job['data']['file_size'] ) : '';
			}
			if ( ! empty( $job['data']['new_url'] ) ) {
				$data['home_url'] = trailingslashit( $job['data']['new_url'] );
			}
		}

		update_option( 'sitewemi_status', $data, false );
	}

	/**
	 * @return array
	 */
	public static function read_status() {
		$status = get_option( 'sitewemi_status', array() );
		return is_array( $status ) ? $status : array();
	}

	/**
	 * Clear the status option when a job finishes or is deleted.
	 */
	public static function clear_status() {
		delete_option( 'sitewemi_status' );
	}

	/**
	 * @param string $id
	 */
	public static function delete( $id ) {
		$id = self::sanitize_id( $id );
		self::release_step_lock( $id );
		foreach ( self::job_search_paths( $id ) as $file ) {
			if ( is_file( $file ) ) {
				wp_delete_file( $file );
			}
		}
		$lock = self::lock_path( $id );
		if ( $lock && is_file( $lock ) ) {
			wp_delete_file( $lock );
		}
	}

	/**
	 * @param string $id
	 * @param string $secret
	 * @return array|null
	 */
	public static function authenticate( $id, $secret ) {
		$job = self::load( $id );

		if ( ! $job || empty( $job['secret'] ) || ! hash_equals( (string) $job['secret'], (string) $secret ) ) {
			return null;
		}

		return $job;
	}

	/**
	 * Open step-lock file handles, keyed by job id.
	 *
	 * @var array<string,resource>
	 */
	private static $lock_handles = array();

	/**
	 * Prevent overlapping AJAX steps for the same job (e.g. after a 504 retry).
	 *
	 * Uses an flock() on a file next to the job, not a transient: the import replaces
	 * the options table, and the OS drops the lock as soon as the request ends or dies.
	 *
	 * @param string $id Job id.
	 * @return bool True when the lock was acquired.
	 */
	public static function acquire_step_lock( $id ) {
		$id = self::sanitize_id( $id );
		if ( ! $id ) {
			return true;
		}
		if ( isset( self::$lock_handles[ $id ] ) ) {
			return true;
		}

		$file = self::lock_path( $id );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Step lock needs a held file handle.
		$fh = $file ? @fopen( $file, 'c' ) : false;
		if ( ! $fh ) {
			return true;
		}

		$would_block = 0;
		if ( flock( $fh, LOCK_EX | LOCK_NB, $would_block ) ) {
			self::$lock_handles[ $id ] = $fh;
			return true;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $fh );

		// Filesystems without flock support must not block the job forever.
		return ! $would_block;
	}

	/**
	 * Kept for callers from earlier versions. The file lock needs no refresh.
	 *
	 * @param string $id Job id.
	 */
	public static function touch_step_lock( $id ) {
	}

	/**
	 * @param string $id Job id.
	 */
	public static function release_step_lock( $id ) {
		$id = self::sanitize_id( $id );
		if ( ! $id || ! isset( self::$lock_handles[ $id ] ) ) {
			return;
		}
		$fh = self::$lock_handles[ $id ];
		unset( self::$lock_handles[ $id ] );
		flock( $fh, LOCK_UN );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		fclose( $fh );
	}

	/**
	 * @param string $id Job id.
	 * @return string
	 */
	private static function lock_path( $id ) {
		$dir = self::dir();
		if ( ! $dir || ! is_dir( $dir . '/jobs' ) ) {
			return '';
		}
		return $dir . '/jobs/' . self::sanitize_id( $id ) . '.lock';
	}

	/**
	 * @param string $dir
	 */
	public static function rrmdir( $dir ) {
		if ( ! is_dir( $dir ) ) {
			return;
		}

		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove temporary migration directories recursively.
		$items = scandir( $dir );
		if ( ! $items ) {
			return;
		}

		foreach ( $items as $item ) {
			if ( '.' === $item || '..' === $item ) {
				continue;
			}

			$path = $dir . DIRECTORY_SEPARATOR . $item;
			if ( is_dir( $path ) ) {
				self::rrmdir( $path );
			} else {
				wp_delete_file( $path );
			}
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Remove empty temporary migration directory.
		rmdir( $dir );
		// phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
	}

	/**
	 * @return string[]
	 */
	private static function candidate_dirs() {
		$dirs = array();

		$remembered = self::remembered_dir();
		if ( $remembered ) {
			$dirs[] = $remembered;
		}

		$uploads = SITEWEMI_Plugin::uploads_basedir();
		if ( $uploads ) {
			$dirs[] = trailingslashit( $uploads ) . 'Siternet Backup';
			$dirs[] = trailingslashit( $uploads ) . 'siternet-website-migration';
			$dirs[] = trailingslashit( $uploads ) . 'easy-site-migrate';
		}

		return array_values( array_unique( array_filter( $dirs ) ) );
	}

	/**
	 * @param string $id
	 * @return string[]
	 */
	private static function job_search_paths( $id ) {
		$paths = array( self::path( $id ) );
		foreach ( self::candidate_dirs() as $dir ) {
			$paths[] = $dir . '/jobs/' . $id . '.json';
		}
		return array_values( array_unique( $paths ) );
	}

	/**
	 * @param string $dir
	 * @return bool
	 */
	private static function prepare_dir( $dir ) {
		if ( ! $dir ) {
			return false;
		}
		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return false;
		}
		if ( ! wp_is_writable( $dir ) ) {
			return false;
		}

		$payload = 'ok';
		$probe   = $dir . '/sitewemi-write-test-' . uniqid( '', true ) . '.tmp';
		$written = file_put_contents( $probe, $payload, LOCK_EX );
		if ( false === $written || strlen( $payload ) !== (int) $written ) {
			wp_delete_file( $probe );
			return false;
		}

		$ok = false;
		if ( is_readable( $probe ) && file_exists( $probe ) ) {
			$contents = file_get_contents( $probe );
			$ok       = ( false !== $contents && $payload === $contents );
		}
		wp_delete_file( $probe );

		return $ok;
	}

	/**
	 * @return string
	 */
	private static function remember_file() {
		$uploads = SITEWEMI_Plugin::uploads_basedir();
		if ( ! $uploads ) {
			return '';
		}
		return trailingslashit( $uploads ) . 'siternet-website-migration/sitewemi-storage-path.txt';
	}

	/**
	 * @param string $dir
	 */
	private static function remember_dir( $dir ) {
		$file = self::remember_file();
		if ( ! $file ) {
			return;
		}
		$parent = dirname( $file );
		if ( ! is_dir( $parent ) && ! wp_mkdir_p( $parent ) ) {
			return;
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Persist chosen storage path outside the plugin folder.
		@file_put_contents( $file, $dir );
	}

	/**
	 * @return string
	 */
	private static function remembered_dir() {
		$file = self::remember_file();
		if ( ! $file || ! is_readable( $file ) ) {
			return '';
		}
		$dir = trim( (string) file_get_contents( $file ) );
		if ( ! $dir || false !== strpos( $dir, "\n" ) ) {
			return '';
		}
		return $dir;
	}

	/**
	 * @param array $job
	 * @return string|false
	 */
	private static function encode( $job ) {
		$json = wp_json_encode( $job );
		if ( false !== $json && null !== $json ) {
			return $json;
		}

		if ( isset( $job['data']['manifest'] ) ) {
			$job['data']['manifest'] = array( 'plugin' => 'siternet-website-migration' );
			$json = wp_json_encode( $job );
			if ( false !== $json && null !== $json ) {
				return $json;
			}
		}

		return false;
	}

	/**
	 * @param string $id
	 * @return string
	 */
	private static function path( $id ) {
		return self::dir() . '/jobs/' . self::sanitize_id( $id ) . '.json';
	}

	/**
	 * @param string $id
	 * @return string
	 */
	private static function sanitize_id( $id ) {
		return preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $id );
	}

	/**
	 * Private system temp directory (outside the web root / uploads).
	 *
	 * @param string $job_id
	 * @return string
	 */
	public static function private_temp_dir( $job_id = '' ) {
		$base = trailingslashit( get_temp_dir() ) . 'siternet-website-migration';
		$id   = self::sanitize_id( $job_id );
		if ( $id ) {
			$base .= '/' . $id;
		}
		if ( ! is_dir( $base ) ) {
			wp_mkdir_p( $base );
		}
		return wp_normalize_path( $base );
	}

	/**
	 * Path for a non-public database dump scratch file.
	 *
	 * @param string $job_id
	 * @return string
	 */
	public static function private_dbdump_path( $job_id ) {
		return trailingslashit( self::private_temp_dir( $job_id ) ) . 'database.dbdump';
	}

	/**
	 * @param string $path
	 */
	public static function delete_file( $path ) {
		$path = (string) $path;
		if ( $path && is_file( $path ) ) {
			wp_delete_file( $path );
		}
	}

	/**
	 * @param string $path
	 * @param string $contents
	 */
	private static function write_if_missing( $path, $contents ) {
		if ( ! file_exists( $path ) ) {
			file_put_contents( $path, $contents );
		}
	}
}
