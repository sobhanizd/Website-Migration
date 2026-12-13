<?php

/**
 * Translations, RTL layout, and locale fonts.
 *
 * @package SiternetWebsiteMigration
 */

defined( 'ABSPATH' ) || exit;

class SITEWEMI_I18n {

	const TEXT_DOMAIN = 'siternet-website-migration';

	/**
	 * @param string|null $locale
	 * @return string
	 */
	public static function locale( $locale = null ) {
		if ( null === $locale || '' === $locale ) {
			$locale = is_admin() && function_exists( 'get_user_locale' )
				? get_user_locale()
				: ( function_exists( 'determine_locale' ) ? determine_locale() : get_locale() );
		}

		return (string) $locale;
	}

	/**
	 * @param string|null $locale
	 * @return bool
	 */
	public static function is_rtl_locale( $locale = null ) {
		$locale = self::locale( $locale );
		if ( function_exists( 'is_rtl' ) && self::locale() === $locale ) {
			return is_rtl();
		}

		$lang = strtolower( strtok( $locale, '_' ) );
		return in_array( $lang, array( 'ar', 'fa', 'he', 'ur', 'ps', 'ug', 'azb', 'ckb' ), true );
	}

	/**
	 * @param string|null $locale
	 * @return bool
	 */
	public static function is_persian( $locale = null ) {
		$locale = strtolower( self::locale( $locale ) );
		return 0 === strpos( $locale, 'fa' );
	}

	/**
	 * @param string|null $locale
	 * @return bool
	 */
	public static function is_arabic( $locale = null ) {
		$locale = strtolower( self::locale( $locale ) );
		return 0 === strpos( $locale, 'ar' );
	}

	/**
	 * @return void
	 */
	public static function enqueue_admin_assets() {
		if ( self::is_rtl_locale() ) {
			wp_enqueue_style(
				'sitewemi-admin-rtl',
				SITEWEMI_PLUGIN_URL . 'assets/admin-rtl.css',
				array( 'sitewemi-admin' ),
				SITEWEMI_VERSION
			);
		}

		if ( self::is_persian() ) {
			wp_enqueue_style(
				'sitewemi-vazirmatn',
				'https://fonts.googleapis.com/css2?family=Vazirmatn:wght@400;500;600;700&display=swap',
				array(),
				SITEWEMI_VERSION
			);
		} elseif ( self::is_arabic() ) {
			wp_enqueue_style(
				'sitewemi-cairo',
				'https://fonts.googleapis.com/css2?family=Cairo:wght@400;600;700&display=swap',
				array(),
				SITEWEMI_VERSION
			);
		}
	}
}
