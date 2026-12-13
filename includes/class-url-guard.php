<?php
/**
 * Keep links and redirects on this site after an import.
 *
 * The database is rewritten during the restore, but a theme or plugin can still build
 * URLs for the exported site's domain in code (login and admin hosts, language domain
 * maps, cached values). After an import this class rewrites any URL that points at the
 * exported site's host to this site's host, as late as possible: in URL filters, in the
 * finished page output, and in redirect headers.
 *
 * @package SiternetWebsiteMigration
 */

defined( 'ABSPATH' ) || exit;

class SITEWEMI_URL_Guard {

	const OPTION = 'sitewemi_url_guard';
	const PURGE  = 'sitewemi_purge_caches';

	/**
	 * @var array{hosts:string[],base:string,host:string}|null
	 */
	private static $map = null;

	/**
	 * URL filters that return a single URL string.
	 *
	 * @var string[]
	 */
	private static $url_filters = array(
		'home_url',
		'site_url',
		'admin_url',
		'network_admin_url',
		'includes_url',
		'content_url',
		'plugins_url',
		'rest_url',
		'login_url',
		'logout_url',
		'lostpassword_url',
		'register_url',
		'login_redirect',
		'logout_redirect',
		'page_link',
		'post_link',
		'post_type_link',
		'term_link',
		'attachment_link',
		'post_type_archive_link',
		'author_link',
		'get_pagenum_link',
		'wp_get_attachment_url',
		'stylesheet_directory_uri',
		'template_directory_uri',
		'theme_file_uri',
		'script_loader_src',
		'style_loader_src',
	);

	public static function init() {
		// Clear page caches once, on the first normal request after an import or an update.
		add_action( 'init', array( __CLASS__, 'maybe_purge_caches' ), 99 );
		if ( defined( 'SITEWEMI_VERSION' ) && get_option( 'sitewemi_version' ) !== SITEWEMI_VERSION ) {
			update_option( 'sitewemi_version', SITEWEMI_VERSION, true );
			update_option( self::PURGE, 1, false );
		}

		if ( ! self::load() ) {
			return;
		}

		foreach ( self::$url_filters as $hook ) {
			add_filter( $hook, array( __CLASS__, 'filter_url' ), PHP_INT_MAX );
		}
		add_filter( 'wp_redirect', array( __CLASS__, 'filter_redirect' ), PHP_INT_MAX );
		add_filter( 'allowed_redirect_hosts', array( __CLASS__, 'allowed_hosts' ), PHP_INT_MAX );
		add_filter( 'nav_menu_link_attributes', array( __CLASS__, 'filter_menu_link' ), PHP_INT_MAX );
		add_filter( 'wp_calculate_image_srcset', array( __CLASS__, 'filter_srcset' ), PHP_INT_MAX );
		add_filter( 'rest_pre_echo_response', array( __CLASS__, 'filter_rest_response' ), PHP_INT_MAX );

		// Redirects sent with header() directly, without wp_redirect().
		if ( function_exists( 'header_register_callback' ) && ! self::is_cli() ) {
			header_register_callback( array( __CLASS__, 'fix_location_header' ) );
		}

		// Links that code prints as fixed text: rewrite the finished page before it is sent.
		if ( self::should_buffer() ) {
			ob_start( array( __CLASS__, 'filter_output' ) );
		}
	}

	/**
	 * @return bool
	 */
	private static function is_cli() {
		return ( defined( 'WP_CLI' ) && WP_CLI ) || 'cli' === PHP_SAPI;
	}

	/**
	 * Buffer normal page views only (front end, wp-admin, login), not file downloads or cron.
	 *
	 * @return bool
	 */
	private static function should_buffer() {
		if ( self::is_cli() || ( defined( 'DOING_CRON' ) && DOING_CRON ) ) {
			return false;
		}
		// This plugin's own import/export steps and downloads.
		$action = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( 0 === strpos( $action, 'sitewemi_' ) ) {
			return false;
		}
		return true;
	}

	/**
	 * Output buffer callback. Only text responses (HTML, JSON, XML, JS, CSS) are changed.
	 *
	 * @param string $html
	 * @return string
	 */
	public static function filter_output( $html ) {
		if ( ! is_string( $html ) || '' === $html ) {
			return $html;
		}
		foreach ( headers_list() as $header ) {
			if ( 0 === stripos( $header, 'content-type:' ) && ! preg_match( '#(text/|json|xml|javascript)#i', $header ) ) {
				return $html;
			}
		}
		return self::swap( $html, true );
	}

	/**
	 * @param mixed $result
	 * @return mixed
	 */
	public static function filter_rest_response( $result ) {
		if ( is_string( $result ) ) {
			return self::swap( $result );
		}
		if ( is_array( $result ) || is_object( $result ) ) {
			$json = wp_json_encode( $result );
			if ( is_string( $json ) ) {
				$fixed = self::swap( $json );
				if ( $fixed !== $json ) {
					$decoded = json_decode( $fixed, is_array( $result ) );
					if ( null !== $decoded ) {
						return $decoded;
					}
				}
			}
		}
		return $result;
	}

	/**
	 * Rewrite a Location header that points at the exported site, just before headers are sent.
	 */
	public static function fix_location_header() {
		foreach ( headers_list() as $header ) {
			if ( 0 !== stripos( $header, 'location:' ) ) {
				continue;
			}
			$location = trim( substr( $header, 9 ) );
			$fixed    = self::filter_redirect( $location );
			if ( $fixed !== $location ) {
				header( 'Location: ' . $fixed, true );
			}
			header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0', true );
		}
	}

	/**
	 * Ask installed cache plugins to clear their page cache, once.
	 */
	public static function maybe_purge_caches() {
		if ( ! get_option( self::PURGE ) || wp_doing_ajax() || ( defined( 'DOING_CRON' ) && DOING_CRON ) ) {
			return;
		}
		$action = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( 0 === strpos( $action, 'sitewemi_' ) ) {
			return;
		}
		delete_option( self::PURGE );

		if ( function_exists( 'wp_cache_flush' ) ) {
			wp_cache_flush();
		}
		// Public purge hooks and functions of common cache plugins; each runs only if present.
		do_action( 'litespeed_purge_all' );
		do_action( 'breeze_clear_all_cache' );
		do_action( 'cachify_flush_cache' );
		do_action( 'wpo_cache_flush' );
		$calls = array( 'rocket_clean_domain', 'w3tc_flush_all', 'wp_cache_clear_cache', 'sg_cachepress_purge_cache' );
		foreach ( $calls as $fn ) {
			if ( function_exists( $fn ) ) {
				call_user_func( $fn );
			}
		}
		if ( function_exists( 'wpfc_clear_all_cache' ) ) {
			wpfc_clear_all_cache( true );
		}
		if ( class_exists( 'autoptimizeCache' ) && method_exists( 'autoptimizeCache', 'clearall' ) ) {
			autoptimizeCache::clearall();
		}
		if ( class_exists( '\\Elementor\\Plugin' ) && isset( \Elementor\Plugin::$instance->files_manager ) ) {
			\Elementor\Plugin::$instance->files_manager->clear_cache();
		}
	}

	/**
	 * Remove Elementor's generated CSS and element caches copied from the exported site.
	 * Elementor rebuilds them with this site's URLs on the next page view.
	 */
	public static function clear_builder_cache() {
		global $wpdb;

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query( "DELETE FROM {$wpdb->postmeta} WHERE meta_key IN ('_elementor_css','_elementor_element_cache','_elementor_page_assets')" );
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name IN ('_elementor_global_css','_elementor_assets_data')" );
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$uploads = function_exists( 'wp_upload_dir' ) ? wp_upload_dir( null, false ) : array();
		if ( empty( $uploads['basedir'] ) ) {
			return;
		}
		$dir = trailingslashit( $uploads['basedir'] ) . 'elementor/css';
		foreach ( (array) glob( $dir . '/*.css' ) as $file ) {
			if ( is_string( $file ) && is_file( $file ) ) {
				wp_delete_file( $file );
			}
		}
	}

	/**
	 * Remember the exported site's hosts after an import onto a different domain.
	 *
	 * @param array $job Import job.
	 */
	public static function remember( $job ) {
		$base = untrailingslashit( ! empty( $job['data']['dest_home'] ) ? (string) $job['data']['dest_home'] : '' );
		$host = self::host( $base );

		$hosts = array();
		foreach ( array( 'old_home', 'old_siteurl', 'old_url', 'internal_home', 'internal_siteurl' ) as $key ) {
			$old = ! empty( $job['data'][ $key ] ) ? self::host( (string) $job['data'][ $key ] ) : '';
			if ( '' === $old ) {
				continue;
			}
			$bare    = preg_replace( '/^www\./', '', $old );
			$hosts[] = $bare;
			$hosts[] = 'www.' . $bare;
		}

		// This site's own host is handled in load() (its www / non-www twin follows the site's form).
		$bare_host = preg_replace( '/^www\./', '', $host );
		$hosts     = array_values( array_diff( array_unique( $hosts ), array( $bare_host, 'www.' . $bare_host ) ) );

		if ( '' === $host ) {
			delete_option( self::OPTION );
			return;
		}

		update_option(
			self::OPTION,
			array(
				'hosts' => $hosts,
				'base'  => (string) preg_replace( '#^(https?://[^/]+).*$#i', '$1', $base ),
				'host'  => $host,
			),
			true
		);
		self::$map = null;
	}

	/**
	 * @param mixed $url
	 * @return mixed
	 */
	public static function filter_url( $url ) {
		return is_string( $url ) ? self::swap( $url ) : $url;
	}

	/**
	 * Redirects: also rewrite encoded URLs such as redirect_to=… .
	 *
	 * @param mixed $location
	 * @return mixed
	 */
	public static function filter_redirect( $location ) {
		if ( ! is_string( $location ) || '' === $location ) {
			return $location;
		}

		// Browsers and caches keep 301 redirects forever. On a moved site a stored redirect can
		// replay an old loop (ERR_TOO_MANY_REDIRECTS), so redirects are sent as not cacheable.
		if ( ! headers_sent() ) {
			header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0' );
			header( 'Expires: Wed, 11 Jan 1984 05:00:00 GMT' );
		}

		$fixed = self::swap( $location );
		if ( $fixed === $location ) {
			return $location;
		}

		// Do not turn a redirect into one that points at the page being requested.
		// The scheme is ignored: behind a proxy an HTTPS request can look like http here.
		$current = strtolower( ( isset( $_SERVER['HTTP_HOST'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) ) : '' ) . ( isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '' ) );
		$target  = strtolower( (string) preg_replace( '#^(?:https?:)?//#i', '', $fixed ) );
		if ( untrailingslashit( $target ) === untrailingslashit( $current ) ) {
			return $location;
		}

		return $fixed;
	}

	/**
	 * @param array $hosts
	 * @return array
	 */
	public static function allowed_hosts( $hosts ) {
		$map     = self::load();
		$hosts   = (array) $hosts;
		$hosts[] = $map['host'];
		return array_values( array_unique( $hosts ) );
	}

	/**
	 * @param array $atts
	 * @return array
	 */
	public static function filter_menu_link( $atts ) {
		if ( is_array( $atts ) && ! empty( $atts['href'] ) && is_string( $atts['href'] ) ) {
			$atts['href'] = self::swap( $atts['href'] );
		}
		return $atts;
	}

	/**
	 * @param mixed $sources
	 * @return mixed
	 */
	public static function filter_srcset( $sources ) {
		if ( ! is_array( $sources ) ) {
			return $sources;
		}
		foreach ( $sources as $width => $source ) {
			if ( is_array( $source ) && isset( $source['url'] ) && is_string( $source['url'] ) ) {
				$sources[ $width ]['url'] = self::swap( $source['url'] );
			}
		}
		return $sources;
	}

	/**
	 * Replace the exported site's scheme and host with this site's, in plain and URL-encoded form.
	 *
	 * @param string $value
	 * @param bool   $with_twin Also change this site's www / non-www twin (page output only).
	 * @return string
	 */
	public static function swap( $value, $with_twin = false ) {
		$map = self::load();
		if ( ! $map || '' === $value ) {
			return $value;
		}

		$hosts = $map['hosts'];
		if ( $with_twin ) {
			$hosts[] = $map['twin'];
		}
		if ( ! $hosts ) {
			return $value;
		}

		$lower = strtolower( $value );
		$hit   = false;
		foreach ( $hosts as $old ) {
			if ( false !== strpos( $lower, $old ) ) {
				$hit = true;
				break;
			}
		}
		if ( ! $hit ) {
			return $value;
		}

		$base    = $map['base'];
		$encoded = rawurlencode( $base );
		$escaped = str_replace( '/', '\\/', $base );
		foreach ( $hosts as $old ) {
			$quoted = preg_quote( $old, '#' );
			$next   = preg_replace(
				array(
					'#(?:https?:)?//' . $quoted . '(?![a-z0-9.-])#i',
					'#(?:https?:)?\\\\/\\\\/' . $quoted . '(?![a-z0-9.-])#i',
					'#(?:https?%3A)?%2F%2F' . $quoted . '(?![a-z0-9.-])#i',
				),
				array( $base, $escaped, $encoded ),
				$value
			);
			if ( is_string( $next ) ) {
				$value = $next;
			}
		}

		return $value;
	}

	/**
	 * @return array|null
	 */
	private static function load() {
		if ( null === self::$map ) {
			$map = get_option( self::OPTION );
			if ( is_array( $map ) && ! empty( $map['base'] ) && ! empty( $map['host'] ) ) {
				// This site's host with www added or removed. Only links in the finished page are
				// changed for it: URL filters and redirects decide which host WordPress redirects
				// to, and changing them there can fight another plugin's www redirect (a loop).
				$host         = (string) $map['host'];
				$map['twin']  = 0 === strpos( $host, 'www.' ) ? substr( $host, 4 ) : 'www.' . $host;
				$map['hosts'] = array_values( array_unique( array_filter( isset( $map['hosts'] ) ? (array) $map['hosts'] : array() ) ) );
				self::$map    = $map;
			} else {
				self::$map = array();
			}
		}
		return self::$map ? self::$map : null;
	}

	/**
	 * @param string $url
	 * @return string
	 */
	private static function host( $url ) {
		$host = wp_parse_url( (string) $url, PHP_URL_HOST );
		return $host ? strtolower( (string) $host ) : '';
	}
}
