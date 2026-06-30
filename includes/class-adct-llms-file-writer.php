<?php
defined( 'ABSPATH' ) || exit;

class ADCT_LLMS_File_Writer {

	const META_LLMS  = 'adct_llms_txt_generated_at';
	const META_FULL  = 'adct_llms_full_generated_at';
	const META_HASH  = 'adct_llms_content_hash';

	public static function regenerate_all() {
		$settings = ADCT_LLMS_Settings::get();

		if ( empty( $settings['enabled'] ) ) {
			return new WP_Error( 'adct_llms_disabled', __( 'LLM index generation is disabled.', 'adct-llm-index' ) );
		}

		if ( ! ADCT_LLMS_License::is_active() ) {
			return new WP_Error(
				'adct_llms_unlicensed',
				__( 'A valid license is required. Go to Settings → LLM Index → License.', 'adct-llm-index' )
			);
		}

		$llms  = ADCT_LLMS_Generator::build( 'llms' );
		$full  = ADCT_LLMS_Generator::build( 'full' );
		$paths = array();

		$write_llms = self::write_file( 'llms.txt', $llms );
		if ( is_wp_error( $write_llms ) ) {
			return $write_llms;
		}
		$paths['llms'] = $write_llms;

		$write_full = self::write_file( 'llms-full.txt', $full );
		if ( is_wp_error( $write_full ) ) {
			return $write_full;
		}
		$paths['full'] = $write_full;

		update_option( self::META_LLMS, current_time( 'mysql' ) );
		update_option( self::META_FULL, current_time( 'mysql' ) );
		update_option( self::META_HASH, md5( $llms . '|' . $full ) );

		if ( ! empty( $settings['add_robots_comment'] ) ) {
			self::maybe_patch_robots_comment();
		}

		return array(
			'paths'    => $paths,
			'llms'     => $llms,
			'full'     => $full,
			'message'  => __( 'LLM index files generated successfully.', 'adct-llm-index' ),
		);
	}

	private static function init_filesystem() {
		global $wp_filesystem;

		if ( ! empty( $wp_filesystem ) ) {
			return true;
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';

		return (bool) WP_Filesystem();
	}

	private static function write_file( $filename, $content ) {
		$filename = sanitize_file_name( $filename );
		$path     = trailingslashit( ABSPATH ) . $filename;

		if ( ! self::init_filesystem() ) {
			return new WP_Error(
				'adct_llms_filesystem_unavailable',
				__( 'Unable to access the filesystem.', 'adct-llm-index' )
			);
		}

		global $wp_filesystem;

		if ( ! $wp_filesystem->is_writable( ABSPATH ) && ! $wp_filesystem->exists( $path ) ) {
			return new WP_Error(
				'adct_llms_not_writable',
				sprintf(
					/* translators: %s: file path */
					__( 'Cannot write %s. Check filesystem permissions.', 'adct-llm-index' ),
					$path
				)
			);
		}

		if ( ! $wp_filesystem->put_contents( $path, $content, FS_CHMOD_FILE ) ) {
			return new WP_Error(
				'adct_llms_write_failed',
				sprintf(
					/* translators: %s: file path */
					__( 'Failed to write %s.', 'adct-llm-index' ),
					$path
				)
			);
		}

		return $path;
	}

	private static function maybe_patch_robots_comment() {
		$robots = trailingslashit( ABSPATH ) . 'robots.txt';
		$line   = '# LLM index: ' . home_url( '/llms.txt' );

		if ( ! self::init_filesystem() ) {
			return;
		}

		global $wp_filesystem;

		if ( ! $wp_filesystem->exists( $robots ) || ! $wp_filesystem->is_writable( $robots ) ) {
			return;
		}

		$contents = (string) $wp_filesystem->get_contents( $robots );
		if ( false !== strpos( $contents, 'llms.txt' ) ) {
			return;
		}

		$wp_filesystem->put_contents( $robots, rtrim( $contents ) . "\n" . $line . "\n", FS_CHMOD_FILE );
	}

	public static function get_last_generated() {
		return array(
			'llms' => get_option( self::META_LLMS, '' ),
			'full' => get_option( self::META_FULL, '' ),
		);
	}
}
