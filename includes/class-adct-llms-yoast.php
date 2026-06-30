<?php
defined( 'ABSPATH' ) || exit;

/**
 * Optional Yoast SEO llms.txt integration (read status + user-initiated disable only).
 */
class ADCT_LLMS_Yoast {

	public static function is_active() {
		return defined( 'WPSEO_VERSION' );
	}

	/**
	 * Whether Yoast SEO is generating its own llms.txt file.
	 *
	 * @return bool
	 */
	public static function is_llms_txt_enabled() {
		if ( ! self::is_active() ) {
			return false;
		}

		if ( class_exists( 'WPSEO_Options' ) ) {
			return (bool) WPSEO_Options::get( 'enable_llms_txt', false );
		}

		return false;
	}

	/**
	 * Disable Yoast llms.txt when the site admin explicitly requests it.
	 *
	 * @return bool True when Yoast llms.txt is off after the request.
	 */
	public static function disable_llms_txt() {
		if ( ! self::is_active() || ! self::is_llms_txt_enabled() ) {
			return ! self::is_llms_txt_enabled();
		}

		if ( class_exists( 'WPSEO_Options' ) ) {
			WPSEO_Options::set( 'enable_llms_txt', false );
		}

		return ! self::is_llms_txt_enabled();
	}
}
