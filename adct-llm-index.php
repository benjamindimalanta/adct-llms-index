<?php
/**
 * Generate llms.txt and llms-full.txt for AI assistants.
 *
 * @package ADCT_LLM_Index
 *
 * @wordpress-plugin
 * Plugin Name:       ADCT LLM Index
 * Plugin URI:        https://wordpress.org/plugins/adct-llm-index/
 * Description:       Generate llms.txt and llms-full.txt for AI assistants with flexible shop and sold-product rules.
 * Version:           1.2.23
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Author:            Benjamin Clar
 * Author URI:        https://profiles.wordpress.org/benjamindimalanta/
 * License:           GPL v2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       adct-llm-index
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'ADCT_LLMS_VERSION', '1.2.23' );
define( 'ADCT_LLMS_FILE', __FILE__ );
define( 'ADCT_LLMS_DIR', plugin_dir_path( __FILE__ ) );
define( 'ADCT_LLMS_URL', plugin_dir_url( __FILE__ ) );
define( 'ADCT_LLMS_BASENAME', plugin_basename( __FILE__ ) );
define( 'ADCT_LLMS_GITHUB_USER', 'https://github.com/benjamindimalanta' );
define( 'ADCT_LLMS_GITHUB_REPO', 'https://github.com/benjamindimalanta/adct-llms-index' );

/**
 * Expected WordPress.org plugin basename (folder/main-file.php).
 *
 * @return string
 */
function adct_llms_expected_basename() {
	$main_file = basename( __FILE__ );

	if ( 'adct-llms-index.php' === $main_file ) {
		return 'adct-llms-index/adct-llms-index.php';
	}

	return 'adct-llm-index/adct-llm-index.php';
}

/**
 * Returns an install-path error message when the plugin folder layout is wrong.
 *
 * @return string Empty string when the install path is correct.
 */
function adct_llms_get_install_path_error() {
	$is_nested = false;

	if ( preg_match( '#^(adct-llm-index/){2,}adct-llm-index\.php$#', ADCT_LLMS_BASENAME ) ) {
		$is_nested = true;
	}

	if ( preg_match( '#^(adct-llms-index/){2,}adct-llms-index\.php$#', ADCT_LLMS_BASENAME ) ) {
		$is_nested = true;
	}

	if ( ! $is_nested ) {
		return '';
	}

	return sprintf(
		/* translators: 1: correct plugin basename, 2: actual plugin basename */
		__( 'ADCT LLM Index is installed in the wrong folder. WordPress expects %1$s but this copy is %2$s. Deactivate the plugin, delete the entire folder under wp-content/plugins/ (including any nested adct-llms-index folders), then install again from Plugins → Add New → Upload Plugin. Do not unzip into an existing plugin folder.', 'adct-llm-index' ),
		adct_llms_expected_basename(),
		ADCT_LLMS_BASENAME
	);
}

/**
 * Warn admins when the plugin was unzipped into a nested folder.
 */
function adct_llms_install_path_admin_notice() {
	if ( ! is_admin() || ! current_user_can( 'activate_plugins' ) ) {
		return;
	}

	$error = adct_llms_get_install_path_error();
	if ( '' === $error ) {
		return;
	}

	echo '<div class="notice notice-error"><p>' . esc_html( $error ) . '</p></div>';
}
add_action( 'admin_notices', 'adct_llms_install_path_admin_notice' );

/**
 * Return active ADCT plugin basenames (including duplicates/nested copies).
 *
 * @return string[]
 */
function adct_llms_get_active_copies() {
	$active = (array) get_option( 'active_plugins', array() );
	$copies = array();

	foreach ( $active as $basename ) {
		$basename = (string) $basename;
		if ( preg_match( '#/(adct-llm-index|adct-llms-index)\.php$#', $basename ) ) {
			$copies[] = $basename;
		}
	}

	return array_values( array_unique( $copies ) );
}

/**
 * Determine which active copy should be the only bootstrapped instance.
 *
 * @param string[] $copies Active plugin basenames.
 * @return string
 */
function adct_llms_primary_active_copy( array $copies ) {
	$priority = array(
		'adct-llm-index/adct-llm-index.php',
		'adct-llms-index/adct-llms-index.php',
	);

	foreach ( $priority as $preferred ) {
		if ( in_array( $preferred, $copies, true ) ) {
			return $preferred;
		}
	}

	sort( $copies );
	return (string) reset( $copies );
}

/**
 * Whether the current file should bootstrap plugin internals.
 *
 * @return bool
 */
function adct_llms_should_bootstrap_this_copy() {
	$copies = adct_llms_get_active_copies();
	if ( count( $copies ) <= 1 ) {
		return true;
	}

	return ADCT_LLMS_BASENAME === adct_llms_primary_active_copy( $copies );
}

/**
 * Warn admins when duplicate active copies are detected.
 */
function adct_llms_duplicate_copy_admin_notice() {
	if ( ! is_admin() || ! current_user_can( 'activate_plugins' ) ) {
		return;
	}

	$copies = adct_llms_get_active_copies();
	if ( count( $copies ) <= 1 ) {
		return;
	}

	$primary = adct_llms_primary_active_copy( $copies );
	echo '<div class="notice notice-error"><p>';
	echo esc_html__( 'Multiple active copies of ADCT LLM Index were detected. Keep only one active copy and delete the others.', 'adct-llm-index' );
	echo '</p><p>';
	echo esc_html__( 'Keep active:', 'adct-llm-index' ) . ' <code>' . esc_html( $primary ) . '</code><br />';
	echo esc_html__( 'Detected active copies:', 'adct-llm-index' ) . ' <code>' . esc_html( implode( '</code>, <code>', $copies ) ) . '</code>';
	echo '</p></div>';
}
add_action( 'admin_notices', 'adct_llms_duplicate_copy_admin_notice' );

require_once ADCT_LLMS_DIR . 'includes/class-adct-llms-install-repair.php';
ADCT_LLMS_Install_Repair::init();
register_activation_hook( __FILE__, array( 'ADCT_LLMS_Install_Repair', 'on_activate' ) );

if ( ! adct_llms_should_bootstrap_this_copy() ) {
	return;
}

if ( file_exists( ADCT_LLMS_DIR . 'commercial/bootstrap.php' ) ) {
	require_once ADCT_LLMS_DIR . 'commercial/bootstrap.php';
} else {
	if ( ! defined( 'ADCT_LLMS_COMMERCIAL' ) ) {
		define( 'ADCT_LLMS_COMMERCIAL', false );
	}
	require_once ADCT_LLMS_DIR . 'includes/class-adct-llms-license.php';
}

require_once ADCT_LLMS_DIR . 'includes/class-adct-llms-yoast.php';
require_once ADCT_LLMS_DIR . 'includes/class-adct-llms-activator.php';
require_once ADCT_LLMS_DIR . 'includes/class-adct-llms-settings.php';
require_once ADCT_LLMS_DIR . 'includes/class-adct-llms-sold-detector.php';
require_once ADCT_LLMS_DIR . 'includes/class-adct-llms-scanner.php';
require_once ADCT_LLMS_DIR . 'includes/class-adct-llms-generator.php';
require_once ADCT_LLMS_DIR . 'includes/class-adct-llms-file-writer.php';
require_once ADCT_LLMS_DIR . 'includes/class-adct-llms-cron.php';
require_once ADCT_LLMS_DIR . 'includes/class-adct-llms-admin.php';

/**
 * Bootstrap plugin.
 */
function adct_llms_index_init() {
	ADCT_LLMS_License::init();

	if ( class_exists( 'ADCT_LLMS_Updater' ) ) {
		ADCT_LLMS_Updater::init();
	}

	ADCT_LLMS_Settings::init();
	ADCT_LLMS_Cron::init();
	ADCT_LLMS_Admin::init();
}
add_action( 'plugins_loaded', 'adct_llms_index_init' );

register_activation_hook( __FILE__, array( 'ADCT_LLMS_Activator', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'ADCT_LLMS_Cron', 'deactivate' ) );
