<?php
/**
 * ZIP archive helpers.
 *
 * @package SiternetWebsiteMigration
 */

defined( 'ABSPATH' ) || exit;

class SITEWEMI_Archive {

	/**
	 * @return bool
	 */
	public static function zip_available() {
		return class_exists( 'ZipArchive' );
	}

	/**
	 * @param string $path
	 * @return ZipArchive|WP_Error
	 */
	public static function open_write( $path ) {
		if ( ! self::zip_available() ) {
			return new WP_Error( 'sitewemi_no_zip', __( 'The PHP ZipArchive extension is required.', 'siternet-website-migration' ) );
		}

		$zip  = new ZipArchive();
		$code = $zip->open( $path, ZipArchive::CREATE | ZipArchive::OVERWRITE );

		if ( true !== $code ) {
			return new WP_Error(
				'sitewemi_zip_open',
				sprintf(
					/* translators: %s: ZipArchive open error code. */
					__( 'Could not create archive (code %s).', 'siternet-website-migration' ),
					$code
				)
			);
		}

		return $zip;
	}

	/**
	 * @param string $path
	 * @return ZipArchive|WP_Error
	 */
	public static function open_read( $path ) {
		if ( ! self::zip_available() ) {
			return new WP_Error( 'sitewemi_no_zip', __( 'The PHP ZipArchive extension is required.', 'siternet-website-migration' ) );
		}

		if ( ! is_readable( $path ) ) {
			return new WP_Error( 'sitewemi_zip_missing', __( 'Backup file not found.', 'siternet-website-migration' ) );
		}

		$zip  = new ZipArchive();
		$code = $zip->open( $path );

		if ( true !== $code ) {
			return new WP_Error( 'sitewemi_zip_read', __( 'Could not open backup. Use a file created by Siternet Website Migration.', 'siternet-website-migration' ) );
		}

		return $zip;
	}

	/**
	 * @param string $base Target directory (no trailing slash required).
	 * @param string $name Entry name from the zip.
	 * @return string|WP_Error Absolute destination path.
	 */
	public static function safe_target( $base, $name ) {
		$name = str_replace( '\\', '/', $name );

		if ( '' === $name || '/' === substr( $name, 0, 1 ) || false !== strpos( $name, '../' ) ) {
			return new WP_Error( 'sitewemi_zip_slip', __( 'Backup contains an unsafe file path.', 'siternet-website-migration' ) );
		}

		$base   = wp_normalize_path( rtrim( $base, '/\\' ) );
		$target = wp_normalize_path( $base . '/' . $name );

		if ( 0 !== strpos( $target, $base . '/' ) && $target !== $base ) {
			return new WP_Error( 'sitewemi_zip_slip', __( 'Backup contains an unsafe file path.', 'siternet-website-migration' ) );
		}

		return $target;
	}

	/**
	 * @param ZipArchive $zip
	 * @param string     $entry
	 * @return string|false
	 */
	public static function read_entry( $zip, $entry ) {
		return $zip->getFromName( $entry );
	}
}
