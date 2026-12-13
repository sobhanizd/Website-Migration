<?php


/**
 * Plugin Name: Siternet Website Migration
 * Plugin URI: https://www.siternet.com/themes-plugins/
 * Description: Backup, migrate, and clone WordPress sites with unlimited .zip export, drag-and-drop import, automatic URL updates, and selective theme demo packs.
 * Version: 1.2.23
 * Author: Siternet
 * Author URI: https://www.siternet.com/
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: siternet-website-migration
 * Domain Path: /languages
 * Requires at least: 5.8
 * Requires PHP: 7.4
 *
 * @package SiternetWebsiteMigration
 */

defined( 'ABSPATH' ) || exit;

if ( ! defined( 'SITEWEMI_VERSION' ) ) {
	define( 'SITEWEMI_VERSION', '1.2.23' );
}
if ( ! defined( 'SITEWEMI_PLUGIN_FILE' ) ) {
	define( 'SITEWEMI_PLUGIN_FILE', __FILE__ );
}
if ( ! defined( 'SITEWEMI_PLUGIN_DIR' ) ) {
	define( 'SITEWEMI_PLUGIN_DIR', trailingslashit( plugin_dir_path( __FILE__ ) ) );
}
if ( ! defined( 'SITEWEMI_PLUGIN_URL' ) ) {
	define( 'SITEWEMI_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
}
if ( ! defined( 'SITEWEMI_PLUGIN_BASENAME' ) ) {
	define( 'SITEWEMI_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );
}

if ( ! function_exists( 'sitewemi_clear_stale_import_lock' ) ) {
	/**
	 * Remove MU keepalive only when there is no active import.lock (broken bootstrap).
	 */
	function sitewemi_clear_stale_import_lock() {
		$lock_dirs = array();
		if ( defined( 'WP_CONTENT_DIR' ) ) {
			$lock_dirs[] = trailingslashit( WP_CONTENT_DIR ) . 'uploads/Siternet Backup/import.lock';
			$lock_dirs[] = trailingslashit( WP_CONTENT_DIR ) . 'uploads/siternet-website-migration/import.lock';
		}
		foreach ( $lock_dirs as $lock ) {
			if ( is_readable( $lock ) ) {
				return;
			}
		}

		$dirs = array();
		if ( defined( 'WPMU_PLUGIN_DIR' ) ) {
			$dirs[] = untrailingslashit( WPMU_PLUGIN_DIR );
		} elseif ( defined( 'WP_CONTENT_DIR' ) ) {
			$dirs[] = trailingslashit( WP_CONTENT_DIR ) . 'mu-plugins';
		}

		foreach ( array_unique( $dirs ) as $dir ) {
			foreach ( array( 'sitewemi-import-keepalive.php', 'esm-import-keepalive.php' ) as $name ) {
				$mu = trailingslashit( $dir ) . $name;
				if ( is_file( $mu ) ) {
					if ( function_exists( 'wp_delete_file' ) ) {
						wp_delete_file( $mu );
					} else {
						@unlink( $mu ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink
					}
				}
			}
		}
	}
}

if ( ! class_exists( 'SITEWEMI_Plugin', false ) ) {
	$sitewemi_includes = array(
		'class-job.php',
		'class-archive.php',
		'class-database.php',
		'class-search-replace.php',
		'class-url-guard.php',
		'class-logo.php',
		'class-exporter.php',
		'class-importer.php',
		'class-demo.php',
		'class-admin.php',
		'class-i18n.php',
		'class-plugin.php',
	);

	foreach ( $sitewemi_includes as $sitewemi_include ) {
		$sitewemi_path = SITEWEMI_PLUGIN_DIR . 'includes/' . $sitewemi_include;
		if ( ! is_readable( $sitewemi_path ) ) {
			sitewemi_clear_stale_import_lock();
			return;
		}
		require_once $sitewemi_path;
	}
}

if ( ! class_exists( 'SITEWEMI_Plugin', false ) ) {
	sitewemi_clear_stale_import_lock();
	return;
}

if ( ! function_exists( 'sitewemi' ) ) {
	/**
	 * Main plugin instance.
	 *
	 * @return SITEWEMI_Plugin|null
	 */
	function sitewemi() {
		if ( ! class_exists( 'SITEWEMI_Plugin', false ) ) {
			return null;
		}

		return SITEWEMI_Plugin::instance();
	}
}

if ( function_exists( 'has_action' ) && ! has_action( 'plugins_loaded', 'sitewemi' ) ) {
	add_action( 'plugins_loaded', 'sitewemi', 0 );
}

register_activation_hook( __FILE__, array( 'SITEWEMI_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'SITEWEMI_Plugin', 'deactivate' ) );
