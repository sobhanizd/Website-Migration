<?php
/**
 * Core plugin bootstrap.
 *
 * @package SiternetWebsiteMigration
 */

defined( 'ABSPATH' ) || exit;

class SITEWEMI_Plugin {

	/**
	 * @var SITEWEMI_Plugin|null
	 */
	private static $instance = null;

	/**
	 * @return SITEWEMI_Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	private function __construct() {
		SITEWEMI_Job::ensure_storage();
		// Remove the import loader left behind by versions before 1.2.13.
		self::maybe_cleanup_keepalive();
		SITEWEMI_URL_Guard::init();
		add_action( 'admin_init', array( __CLASS__, 'maybe_flush_rewrite_rules' ) );

		SITEWEMI_Importer::init();
		SITEWEMI_Demo::init();
		add_action( 'wp_ajax_sitewemi_heartbeat', array( __CLASS__, 'ajax_heartbeat' ) );
		add_action( 'wp_ajax_nopriv_sitewemi_heartbeat', array( __CLASS__, 'ajax_heartbeat' ) );
		add_action( 'wp_ajax_sitewemi_status', array( __CLASS__, 'ajax_status' ) );
		add_action( 'wp_ajax_nopriv_sitewemi_status', array( __CLASS__, 'ajax_status' ) );

		if ( is_admin() ) {
			SITEWEMI_Admin::init();
			SITEWEMI_Exporter::init();
		}
	}

	/**
	 * Absolute wp-content path.
	 *
	 * @return string
	 */
	public static function content_dir() {
		static $dir = null;
		if ( null !== $dir ) {
			return $dir;
		}

		if ( defined( 'WP_CONTENT_DIR' ) && WP_CONTENT_DIR ) {
			$dir = wp_normalize_path( untrailingslashit( WP_CONTENT_DIR ) );
			return $dir;
		}

		$uploads = function_exists( 'wp_upload_dir' ) ? wp_upload_dir( null, false ) : null;
		if ( is_array( $uploads ) && empty( $uploads['error'] ) && ! empty( $uploads['basedir'] ) ) {
			$basedir = wp_normalize_path( untrailingslashit( $uploads['basedir'] ) );
			if ( preg_match( '#/uploads$#', $basedir ) ) {
				$dir = (string) preg_replace( '#/uploads$#', '', $basedir );
				return $dir;
			}
		}

		$dir = wp_normalize_path( dirname( dirname( untrailingslashit( SITEWEMI_PLUGIN_DIR ) ) ) );
		return $dir;
	}

	/**
	 * Writable uploads basedir for plugin storage.
	 *
	 * @return string
	 */
	public static function uploads_basedir() {
		$uploads = function_exists( 'wp_upload_dir' ) ? wp_upload_dir( null, false ) : null;
		if ( ! is_array( $uploads ) || ! empty( $uploads['error'] ) || empty( $uploads['basedir'] ) ) {
			return '';
		}
		return wp_normalize_path( untrailingslashit( $uploads['basedir'] ) );
	}

	public static function activate() {
		SITEWEMI_Job::ensure_storage();
		flush_rewrite_rules();
	}

	public static function deactivate() {
		flush_rewrite_rules();
	}

	/**
	 * After import, flush rewrite rules once all plugins are loaded so permalinks match the source site.
	 */
	public static function maybe_flush_rewrite_rules() {
		if ( ! get_option( 'sitewemi_needs_flush' ) ) {
			return;
		}
		delete_option( 'sitewemi_needs_flush' );

		if ( class_exists( 'SITEWEMI_Search_Replace', false ) ) {
			SITEWEMI_Search_Replace::restore_percent_placeholders_sitewide();
		}

		flush_rewrite_rules( true );
	}

	/**
	 * Keep the operator logged in during long export/import AJAX runs.
	 *
	 * @param int $user_id
	 */
	public static function refresh_operator_session( $user_id ) {
		$user_id = (int) $user_id;
		if ( $user_id < 1 ) {
			$user_id = get_current_user_id();
		}
		if ( $user_id < 1 || ! user_can( $user_id, 'manage_options' ) ) {
			return;
		}

		if ( ! function_exists( 'wp_set_auth_cookie' ) ) {
			require_once ABSPATH . WPINC . '/pluggable.php';
		}

		delete_user_meta( $user_id, 'use_ssl' );
		wp_set_current_user( $user_id );

		// Extend cookies without clearing first (clearing mid-flight can look like a logout).
		wp_set_auth_cookie( $user_id, true, is_ssl() );

		if ( ! headers_sent() && ! defined( 'DONOTCACHEPAGE' ) ) {
			nocache_headers();
		}
	}

	/**
	 * Request-local tweaks for a single export/import AJAX batch only (not site-wide).
	 */
	public static function boost() {
		if ( function_exists( 'wp_raise_memory_limit' ) ) {
			wp_raise_memory_limit( 'admin' );
		}

		// phpcs:disable Squiz.PHP.DiscouragedFunctions.Discouraged -- Only called from migration AJAX/worker steps.
		@set_time_limit( 0 );
		@ignore_user_abort( true );
		// phpcs:enable Squiz.PHP.DiscouragedFunctions.Discouraged

		if ( function_exists( 'wp_suspend_cache_addition' ) ) {
			wp_suspend_cache_addition( true );
		}

		if ( function_exists( 'wp_defer_term_counting' ) ) {
			wp_defer_term_counting( true );
		}
		if ( function_exists( 'wp_defer_comment_counting' ) ) {
			wp_defer_comment_counting( true );
		}
	}

	/**
	 * Adaptive pace multiplier for the current job (0.5 slow … 2.5 fast).
	 *
	 * @param array $job
	 * @return float
	 */
	public static function pace( $job ) {
		$pace = isset( $job['data']['pace'] ) ? (float) $job['data']['pace'] : 1.8;
		if ( $pace < 0.5 ) {
			$pace = 0.5;
		}
		if ( $pace > 3.0 ) {
			$pace = 3.0;
		}
		return $pace;
	}

	/**
	 * Raise pace when the last batch finished quickly; lower it after timeouts/retries.
	 *
	 * @param array $job
	 * @param float $start
	 * @param string $context
	 */
	public static function adapt_pace( &$job, $start, $context = 'default' ) {
		$elapsed = microtime( true ) - (float) $start;
		$budget  = max( 1, self::time_budget_for( $context ) );
		$pace    = self::pace( $job );

		if ( $elapsed < ( $budget * 0.45 ) ) {
			$pace = min( 3.0, $pace + 0.2 );
		} elseif ( $elapsed > ( $budget * 0.9 ) ) {
			$pace = max( 0.5, $pace - 0.25 );
		}

		$job['data']['pace']       = round( $pace, 2 );
		$job['data']['batch_ms']   = (int) round( $elapsed * 1000 );
		$job['data']['last_budget'] = $budget;
	}

	/**
	 * Scaled batch size for the current pace.
	 *
	 * @param array $job
	 * @param int   $base
	 * @param int   $min
	 * @param int   $max
	 * @return int
	 */
	public static function paced_batch( $job, $base, $min = 20, $max = 2000 ) {
		$size = (int) round( $base * self::pace( $job ) );
		if ( $size < $min ) {
			$size = $min;
		}
		if ( $size > $max ) {
			$size = $max;
		}
		return $size;
	}

	/**
	 * @return int 0 disables yielding (CLI).
	 */
	public static function time_budget() {
		return self::time_budget_for( 'default' );
	}

	/**
	 * @param string $context default|export|import|scan
	 * @return int 0 disables yielding (CLI).
	 */
	public static function time_budget_for( $context = 'default' ) {
		$defaults = array(
			// Short windows finish before host/proxy timeouts; throughput comes from many small steps.
			'export'  => 8,
			'scan'    => 12,
			'import'  => 4,
			'default' => 6,
		);

		$seconds = isset( $defaults[ $context ] ) ? (int) $defaults[ $context ] : 8;
		if ( function_exists( 'apply_filters' ) ) {
			/**
			 * Seconds of work per AJAX batch before yielding.
			 *
			 * @param int    $seconds Request time budget.
			 * @param string $context export, import, scan, or default.
			 */
			$seconds = (int) apply_filters( 'sitewemi_request_time_budget', $seconds, $context );
		}

		$min = ( 'import' === $context ) ? 2 : 3;
		return max( $min, $seconds );
	}

	/**
	 * @param float  $start microtime( true ) when the request started work.
	 * @param string $context export|import|scan|default
	 * @param float  $reserve_seconds Seconds to leave for zip close / response flush.
	 * @return bool
	 */
	public static function should_yield( $start, $context = 'default', $reserve_seconds = 0 ) {
		$budget = self::time_budget_for( $context );
		if ( $budget <= 0 ) {
			return false;
		}

		$limit = max( 1.5, (float) $budget - max( 0, (float) $reserve_seconds ) );
		return ( microtime( true ) - (float) $start ) > $limit;
	}

	/**
	 * Lightweight session touch used during long exports/imports.
	 */
	public static function ajax_heartbeat() {
		$job_id     = self::job_request_string( 'job_id' );
		$job_secret = self::job_request_string( 'job_secret' );
		$job        = $job_id ? SITEWEMI_Job::authenticate( $job_id, $job_secret ) : null;

		if ( ! $job ) {
			if ( ! self::current_user_can() ) {
				wp_send_json_error( array( 'message' => __( 'Permission denied.', 'siternet-website-migration' ) ), 403 );
			}
			check_ajax_referer( 'sitewemi_admin', 'nonce' );
			self::refresh_operator_session( get_current_user_id() );
		} else {
			$uid = isset( $job['data']['operator_user_id'] ) ? (int) $job['data']['operator_user_id'] : get_current_user_id();
			self::refresh_operator_session( $uid );
		}

		wp_send_json_success(
			array(
				'ok'    => 1,
				'nonce' => wp_create_nonce( 'sitewemi_admin' ),
				'time'  => time(),
			)
		);
	}

	/**
	 * Status poll — browser reads progress without driving the work.
	 */
	public static function ajax_status() {
		$job_id     = self::job_request_string( 'job_id' );
		$job_secret = self::job_request_string( 'job_secret' );
		$job        = $job_id ? SITEWEMI_Job::authenticate( $job_id, $job_secret ) : null;

		if ( ! $job ) {
			wp_send_json_error( array( 'message' => __( 'Job not found.', 'siternet-website-migration' ) ), 403 );
		}

		// The job file is always current; the status option can lag while tables are restored.
		$status = array(
			'type'     => ! empty( $job['error'] ) ? 'error' : ( ( isset( $job['step'] ) && 'done' === $job['step'] ) ? 'done' : 'progress' ),
			'job_id'   => (string) $job['id'],
			'step'     => isset( $job['step'] ) ? (string) $job['step'] : '',
			'progress' => isset( $job['progress'] ) ? (int) $job['progress'] : 0,
			'message'  => ! empty( $job['error'] ) ? (string) $job['error'] : ( isset( $job['message'] ) ? (string) $job['message'] : '' ),
			'done'     => ( isset( $job['step'] ) && 'done' === $job['step'] ),
		);
		if ( ! empty( $job['error'] ) ) {
			$status['title'] = __( 'Unable to complete migration', 'siternet-website-migration' );
		}
		if ( $status['done'] && ! empty( $job['data'] ) && is_array( $job['data'] ) ) {
			if ( ! empty( $job['data']['download_url'] ) ) {
				$status['download']  = $job['data']['download_url'];
				$status['file_name'] = isset( $job['data']['file_name'] ) ? $job['data']['file_name'] : '';
				$status['file_size'] = isset( $job['data']['file_size'] ) ? size_format( (int) $job['data']['file_size'] ) : '';
			}
			if ( ! empty( $job['data']['new_url'] ) ) {
				$status['home_url'] = trailingslashit( $job['data']['new_url'] );
			}
			if ( isset( $job['type'] ) && 'import' === $job['type'] ) {
				$status['admin_url']      = wp_login_url( admin_url() );
				$status['permalinks_url'] = admin_url( 'options-permalink.php#submit' );
			}
		}

		$status['nonce'] = wp_create_nonce( 'sitewemi_admin' );
		wp_send_json_success( $status );
	}

	/**
	 * Free disk bytes on the volume that holds migration storage (0 if unknown).
	 *
	 * @return int
	 */
	public static function free_disk_bytes() {
		$dir = SITEWEMI_Job::dir();
		if ( ! is_dir( $dir ) ) {
			$dir = self::uploads_basedir();
		}
		if ( ! $dir || ! function_exists( 'disk_free_space' ) ) {
			return 0;
		}
		$free = @disk_free_space( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		return $free ? (int) $free : 0;
	}

	public static function flush_runtime_cache() {
		if ( function_exists( 'wp_cache_flush' ) ) {
			wp_cache_flush();
		}
		if ( function_exists( 'wp_cache_init' ) ) {
			wp_cache_init();
		}
		if ( function_exists( 'wp_cache_set' ) ) {
			wp_cache_set( 'alloptions', array(), 'options' );
			wp_cache_set( 'notoptions', array(), 'options' );
		}
		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( 'alloptions', 'options' );
			wp_cache_delete( 'notoptions', 'options' );
			wp_cache_delete( 'active_plugins', 'options' );
		}
		if ( function_exists( 'remove_all_filters' ) ) {
			remove_all_filters( 'sanitize_option_siteurl' );
			remove_all_filters( 'sanitize_option_home' );
		}
	}

	/**
	 * @return string
	 */
	public static function storage_dir() {
		return SITEWEMI_Job::dir();
	}

	/**
	 * @param string $value
	 * @param int    $fallback
	 * @return int
	 */
	public static function parse_ini_size( $value, $fallback = 0 ) {
		$value = trim( (string) $value );
		if ( '' === $value || '-1' === $value ) {
			return (int) $fallback;
		}
		if ( is_numeric( $value ) ) {
			return (int) $value;
		}

		$unit  = strtolower( substr( $value, -1 ) );
		$bytes = (float) $value;
		switch ( $unit ) {
			case 'g':
				$bytes *= 1024 * 1024 * 1024;
				break;
			case 'm':
				$bytes *= 1024 * 1024;
				break;
			case 'k':
				$bytes *= 1024;
				break;
		}

		return (int) $bytes;
	}

	/**
	 * @return int
	 */
	public static function max_chunk_size() {
		$limits = array( 512 * 1024 );

		foreach ( array( 'post_max_size', 'upload_max_filesize' ) as $key ) {
			$bytes = self::parse_ini_size( (string) ini_get( $key ), 0 );
			if ( $bytes > 0 ) {
				$limits[] = (int) floor( $bytes * 0.6 );
			}
		}

		$size = min( $limits );
		if ( $size < 64 * 1024 ) {
			$size = 64 * 1024;
		}

		return (int) $size;
	}

	/**
	 * @return bool
	 */
	public static function current_user_can() {
		return current_user_can( 'manage_options' );
	}

	/**
	 * @return bool
	 */
	public static function request_is_https() {
		if ( is_ssl() ) {
			return true;
		}

		$forwarded = isset( $_SERVER['HTTP_X_FORWARDED_PROTO'] )
			? strtolower( sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_FORWARDED_PROTO'] ) ) )
			: '';
		if ( $forwarded && false !== strpos( $forwarded, 'https' ) ) {
			return true;
		}

		if ( isset( $_SERVER['HTTP_X_FORWARDED_SSL'] ) && 'on' === strtolower( sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_FORWARDED_SSL'] ) ) ) ) {
			return true;
		}

		return false;
	}

	/**
	 * @param string $key     POST key.
	 * @param mixed  $default Default when the key is missing.
	 * @return mixed
	 */
	public static function verified_post( $key, $default = null ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Caller must run check_ajax_referer() first.
		if ( ! isset( $_POST[ $key ] ) ) {
			return $default;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Caller applies context-specific sanitization after nonce verification.
		return wp_unslash( $_POST[ $key ] );
	}

	/**
	 * @param string $key     POST key.
	 * @param string $default Default value.
	 * @return string
	 */
	public static function verified_post_string( $key, $default = '' ) {
		$value = self::verified_post( $key, $default );
		return is_scalar( $value ) ? (string) $value : $default;
	}

	/**
	 * @param string $key     POST key.
	 * @param int    $default Default value.
	 * @return int
	 */
	public static function verified_post_int( $key, $default = 0 ) {
		return (int) self::verified_post( $key, $default );
	}

	/**
	 * @param string $key POST key.
	 * @return bool
	 */
	public static function verified_post_bool( $key ) {
		return (bool) self::verified_post( $key, false );
	}

	/**
	 * @param string $key $_FILES key.
	 * @return array|null
	 */
	public static function verified_files( $key ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Caller must run check_ajax_referer() first.
		if ( empty( $_FILES[ $key ] ) || ! is_array( $_FILES[ $key ] ) ) {
			return null;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Upload chunks are validated with is_uploaded_file() before being moved to disk.
		return $_FILES[ $key ];
	}

	/**
	 * @param string $key POST/REQUEST key.
	 * @return string
	 */
	public static function job_request_string( $key ) {
		// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended -- Authenticated with job_id and job_secret.
		if ( isset( $_POST[ $key ] ) ) {
			return sanitize_text_field( wp_unslash( $_POST[ $key ] ) );
		}
		if ( isset( $_REQUEST[ $key ] ) ) {
			return sanitize_text_field( wp_unslash( $_REQUEST[ $key ] ) );
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing, WordPress.Security.NonceVerification.Recommended

		return '';
	}

	public static function keep_self_active() {
		global $wpdb;

		if ( ! isset( $wpdb->options ) ) {
			return;
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Keep this plugin active after the imported options table is restored.
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->options ) ) );
		if ( ! $found ) {
			return;
		}

		$row = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1",
				'active_plugins'
			)
		);

		$active = maybe_unserialize( $row );
		if ( ! is_array( $active ) ) {
			$active = array();
		}

		$plugin = SITEWEMI_PLUGIN_BASENAME;
		if ( in_array( $plugin, $active, true ) ) {
			return;
		}

		$active[] = $plugin;
		sort( $active );

		$wpdb->update(
			$wpdb->options,
			array( 'option_value' => maybe_serialize( $active ) ),
			array( 'option_name' => 'active_plugins' )
		);

		if ( function_exists( 'wp_cache_delete' ) ) {
			wp_cache_delete( 'alloptions', 'options' );
			wp_cache_delete( 'active_plugins', 'options' );
		}
		// phpcs:enable WordPress.DB.DirectDatabaseQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Deactivate plugins that commonly force redirects to the old domain after migration
	 * so login and admin stay on the destination host.
	 */
	public static function deactivate_redirect_prone_plugins() {
		global $wpdb;

		if ( empty( $wpdb->options ) ) {
			return;
		}

		$ssl = array(
			'really-simple-ssl/rlrsssl-really-simple-ssl.php',
			'wordpress-https/wordpress-https.php',
			'wp-force-ssl/wp-force-ssl.php',
		);
		$always = array(
			'invisible-recaptcha/invisible-recaptcha.php',
			'wps-hide-login/wps-hide-login.php',
			'hide-my-wp/index.php',
			'hide-my-wordpress/index.php',
			'mycustomwidget/my_custom_widget.php',
			'lockdown-wp-admin/lockdown-wp-admin.php',
			'rename-wp-login/rename-wp-login.php',
		);

		$remove = $always;
		if ( function_exists( 'is_ssl' ) && ! is_ssl() ) {
			$remove = array_merge( $ssl, $remove );
		}

		$row = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1",
				'active_plugins'
			)
		);
		$active = maybe_unserialize( $row );
		if ( ! is_array( $active ) ) {
			$active = array();
		}

		$changed = false;
		foreach ( $remove as $basename ) {
			$basename = self::discover_plugin_basename( $basename );
			$key      = array_search( $basename, $active, true );
			if ( false !== $key ) {
				unset( $active[ $key ] );
				$changed = true;
			}
		}

		if ( $changed ) {
			$active = array_values( $active );
			sort( $active );
			$wpdb->update(
				$wpdb->options,
				array( 'option_value' => maybe_serialize( $active ) ),
				array( 'option_name' => 'active_plugins' )
			);
			if ( function_exists( 'wp_cache_delete' ) ) {
				wp_cache_delete( 'alloptions', 'options' );
				wp_cache_delete( 'active_plugins', 'options' );
			}
		}

		$jp = get_option( 'jetpack_active_modules' );
		if ( is_array( $jp ) ) {
			foreach ( array( 'photon', 'sso' ) as $module ) {
				$key = array_search( $module, $jp, true );
				if ( false !== $key ) {
					unset( $jp[ $key ] );
				}
			}
			$jp = array_values( $jp );
			sort( $jp );
			update_option( 'jetpack_active_modules', $jp, false );
		}
	}

	/**
	 * Find a plugin file when its folder name still contains the expected directory.
	 *
	 * @param string $basename Plugin basename.
	 * @return string
	 */
	private static function discover_plugin_basename( $basename ) {
		if ( ! function_exists( 'get_plugins' ) ) {
			return $basename;
		}
		$plugins = get_plugins();
		if ( ! is_array( $plugins ) ) {
			return $basename;
		}
		$want_dir  = dirname( $basename );
		$want_file = basename( $basename );
		foreach ( $plugins as $plugin => $info ) {
			unset( $info );
			if ( false !== strpos( dirname( (string) $plugin ), $want_dir ) && basename( (string) $plugin ) === $want_file ) {
				return (string) $plugin;
			}
		}
		return $basename;
	}

	/**
	 * While an import runs, its own step requests load only this plugin and no theme.
	 *
	 * The import writes the exported site's plugin and theme files over the ones installed
	 * here. A step request that loaded a half-copied plugin or theme would fail with an
	 * HTTP 500, so a small must-use loader keeps them out of those requests only.
	 * Normal page views are not affected.
	 *
	 * @param string $job_id
	 * @return bool
	 */
	public static function install_import_isolation( $job_id ) {
		$lock = self::import_lock_file();
		$dir  = self::mu_plugin_dir();
		if ( ! $lock || ! $dir ) {
			return false;
		}
		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return false;
		}

		// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Write the import lock and loader.
		if ( false === file_put_contents( $lock, wp_json_encode( array( 'job' => (string) $job_id, 'started' => time() ) ) ) ) {
			return false;
		}

		$code = '<?php' . "\n"
			. "/**\n * Siternet Website Migration: temporary import loader.\n"
			. " * During an import, its step requests load only the migration plugin and no theme.\n"
			. " * Removed when the import ends, or ignored and deleted after two hours.\n */\n"
			. "defined( 'ABSPATH' ) || exit;\n\n"
			. '$sitewemi_lock = ' . var_export( (string) $lock, true ) . ";\n"
			. "if ( ! is_file( \$sitewemi_lock ) || ( time() - (int) filemtime( \$sitewemi_lock ) ) > 7200 ) {\n"
			. "\t@unlink( __FILE__ );\n\treturn;\n}\n"
			. "\$sitewemi_action = isset( \$_REQUEST['action'] ) ? (string) \$_REQUEST['action'] : ''; // phpcs:ignore WordPress.Security\n"
			. "if ( ! in_array( \$sitewemi_action, array( 'sitewemi_import_step', 'sitewemi_status', 'sitewemi_heartbeat' ), true ) ) {\n\treturn;\n}\n"
			. '$sitewemi_only = array( ' . var_export( (string) SITEWEMI_PLUGIN_BASENAME, true ) . " );\n"
			. "add_filter( 'pre_option_active_plugins', static function () use ( \$sitewemi_only ) { return \$sitewemi_only; }, 0 );\n"
			. "add_filter( 'option_active_plugins', static function () use ( \$sitewemi_only ) { return \$sitewemi_only; }, PHP_INT_MAX );\n"
			. "// No theme: point its folders at a path without functions.php.\n"
			. "add_filter( 'template_directory', static function () { return WP_CONTENT_DIR . '/sitewemi-no-theme'; }, PHP_INT_MAX );\n"
			. "add_filter( 'stylesheet_directory', static function () { return WP_CONTENT_DIR . '/sitewemi-no-theme'; }, PHP_INT_MAX );\n";

		$ok = false !== file_put_contents( trailingslashit( $dir ) . 'sitewemi-import-keepalive.php', $code );
		// phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		return $ok;
	}

	/**
	 * Remove the import lock and the temporary must-use loader.
	 */
	public static function remove_import_keepalive() {
		$lock = self::import_lock_file();
		if ( $lock && is_file( $lock ) ) {
			wp_delete_file( $lock );
		}
		self::delete_mu_keepalive();
	}

	/**
	 * Remove a loader left behind by an import that never finished (or by an older version).
	 */
	public static function maybe_cleanup_keepalive() {
		$lock = self::import_lock_file();
		if ( $lock && is_file( $lock ) && ( time() - (int) filemtime( $lock ) ) <= 2 * HOUR_IN_SECONDS ) {
			return;
		}
		self::remove_import_keepalive();
	}

	/**
	 * @return string
	 */
	public static function mu_plugin_dir() {
		if ( defined( 'WPMU_PLUGIN_DIR' ) ) {
			return untrailingslashit( WPMU_PLUGIN_DIR );
		}
		if ( defined( 'WP_CONTENT_DIR' ) ) {
			return trailingslashit( WP_CONTENT_DIR ) . 'mu-plugins';
		}
		return '';
	}

	/**
	 * Remove the temporary MU keepalive file.
	 */
	public static function delete_mu_keepalive() {
		$dir = self::mu_plugin_dir();
		if ( ! $dir ) {
			return;
		}
		foreach ( array( 'sitewemi-import-keepalive.php', 'esm-import-keepalive.php', 'sitewemi-url-repair.php' ) as $name ) {
			$file = trailingslashit( $dir ) . $name;
			if ( is_file( $file ) ) {
				wp_delete_file( $file );
			}
		}
	}

	/**
	 * @return string
	 */
	public static function import_lock_file() {
		$dir = SITEWEMI_Job::dir();
		if ( ! $dir ) {
			return '';
		}
		return trailingslashit( $dir ) . 'import.lock';
	}
}
