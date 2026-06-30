<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ADCT_LLMS_Updater {

	const PLUGIN_SLUG = 'adct-llms-index';

	const DEFAULT_UPDATE_URL = 'https://plugin.cubescenter.org/api/update.json?slug=adct-llms-index';

	const CACHE_KEY = 'adct_llms_plugin_update_v2';
	const CACHE_TTL = 43200;

	public static function init() {
		add_filter( 'pre_set_site_transient_update_plugins', array( __CLASS__, 'inject_update' ) );
		add_filter( 'plugins_api', array( __CLASS__, 'plugin_info' ), 20, 3 );
		add_filter( 'upgrader_source_selection', array( __CLASS__, 'fix_source_directory' ), 10, 4 );
		add_action( 'upgrader_process_complete', array( __CLASS__, 'after_plugin_process' ), 10, 2 );
	}

	public static function get_plugin_basename() {
		return plugin_basename( ADCT_LLMS_FILE );
	}

	public static function get_update_api_url() {
		$url = self::DEFAULT_UPDATE_URL;
		if ( defined( 'ADCT_LLMS_UPDATE_API_URL' ) && ADCT_LLMS_UPDATE_API_URL ) {
			$url = ADCT_LLMS_UPDATE_API_URL;
		}
		return apply_filters( 'adct_llms_update_api_url', $url );
	}

	public static function normalize_version( $version ) {
		return ltrim( (string) $version, 'vV' );
	}

	private static function append_query_args( $url, array $args ) {
		$parts = wp_parse_url( $url );
		if ( empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return '';
		}

		$base = $parts['scheme'] . '://' . $parts['host'];
		if ( ! empty( $parts['port'] ) ) {
			$base .= ':' . $parts['port'];
		}
		$base .= $parts['path'] ?? '';

		$existing = array();
		if ( ! empty( $parts['query'] ) ) {
			parse_str( $parts['query'], $existing );
		}

		return add_query_arg( array_merge( $existing, $args ), $base );
	}

	private static function get_gated_download_url( $download_url ) {
		$download_url = (string) $download_url;
		$key          = ADCT_LLMS_License::get_key();
		$site         = ADCT_LLMS_License::get_site_host();

		if ( '' === $download_url || '' === $key || '' === $site ) {
			return '';
		}

		return self::append_query_args(
			$download_url,
			array(
				'license' => ADCT_LLMS_License::normalize_license_key( $key ),
				'site'    => $site,
			)
		);
	}

	public static function fetch_latest_release( $force = false ) {
		if ( ! $force ) {
			$cached = get_transient( self::CACHE_KEY );
			if ( is_array( $cached ) && ! empty( $cached['version'] ) ) {
				return $cached;
			}
		}

		$response = wp_remote_get(
			self::get_update_api_url(),
			array(
				'timeout' => 15,
				'headers' => array(
					'Accept'     => 'application/json',
					'User-Agent' => 'ADCT-LLM-Index-WordPress-Plugin',
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return array(
				'version'      => ADCT_LLMS_VERSION,
				'download_url' => '',
				'html_url'     => 'https://plugin.cubescenter.org',
				'error'        => $response->get_error_message(),
			);
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $code ) {
			return array(
				'version'      => ADCT_LLMS_VERSION,
				'download_url' => '',
				'html_url'     => 'https://plugin.cubescenter.org',
				'error'        => 'Update server returned HTTP ' . $code,
			);
		}

		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $data ) || empty( $data['version'] ) ) {
			return array(
				'version'      => ADCT_LLMS_VERSION,
				'download_url' => '',
				'html_url'     => 'https://plugin.cubescenter.org',
				'error'        => 'Update server returned invalid JSON.',
			);
		}

		$slug = isset( $data['slug'] ) ? sanitize_key( $data['slug'] ) : '';
		if ( self::PLUGIN_SLUG !== $slug ) {
			return array(
				'version'      => ADCT_LLMS_VERSION,
				'download_url' => '',
				'html_url'     => 'https://plugin.cubescenter.org',
				'error'        => 'Update manifest slug mismatch (got ' . $slug . ').',
			);
		}

		$release = array(
			'version'      => self::normalize_version( $data['version'] ),
			'download_url' => self::get_gated_download_url( $data['download_url'] ?? '' ),
			'html_url'     => isset( $data['homepage'] ) ? (string) $data['homepage'] : 'https://plugin.cubescenter.org',
			'name'         => isset( $data['name'] ) ? (string) $data['name'] : 'ADCT LLM Index',
			'body'         => isset( $data['changelog'] ) ? (string) $data['changelog'] : '',
			'tested'       => isset( $data['tested'] ) ? (string) $data['tested'] : '',
			'requires'     => isset( $data['requires'] ) ? (string) $data['requires'] : '5.8',
			'requires_php' => isset( $data['requires_php'] ) ? (string) $data['requires_php'] : '7.4',
		);

		set_transient( self::CACHE_KEY, $release, self::CACHE_TTL );
		return $release;
	}

	public static function get_version_info( $force = false ) {
		$release = self::fetch_latest_release( $force );
		$latest  = isset( $release['version'] ) ? self::normalize_version( $release['version'] ) : ADCT_LLMS_VERSION;
		$current = self::normalize_version( ADCT_LLMS_VERSION );
		$has     = version_compare( $current, $latest, '<' );

		$info = array(
			'current'      => $current,
			'latest'       => $latest,
			'has_update'   => $has,
			'download_url' => $release['download_url'] ?? '',
			'release_url'  => $release['html_url'] ?? 'https://plugin.cubescenter.org',
			'error'        => $release['error'] ?? '',
			'up_to_date'   => ! $has,
		);

		if ( $has && current_user_can( 'manage_options' ) ) {
			$plugin_file        = self::get_update_plugin_basename();
			$info['update_url'] = wp_nonce_url(
				self_admin_url( 'update.php?action=upgrade-plugin&plugin=' . rawurlencode( $plugin_file ) ),
				'upgrade-plugin_' . $plugin_file
			);
		}

		return $info;
	}

	public static function inject_update( $transient ) {
		if ( ! is_object( $transient ) ) {
			return $transient;
		}

		$info = self::get_version_info();
		if ( empty( $info['has_update'] ) || empty( $info['download_url'] ) ) {
			return $transient;
		}

		$plugin_file = self::get_update_plugin_basename();
		$release     = self::fetch_latest_release();

		$transient->response[ $plugin_file ] = (object) array(
			'slug'         => self::PLUGIN_SLUG,
			'plugin'       => $plugin_file,
			'new_version'  => $info['latest'],
			'url'          => $info['release_url'],
			'package'      => $info['download_url'],
			'icons'        => array(),
			'banners'      => array(),
			'banners_rtl'  => array(),
			'tested'       => ! empty( $release['tested'] ) ? $release['tested'] : get_bloginfo( 'version' ),
			'requires_php' => $release['requires_php'] ?? '7.4',
		);

		return $transient;
	}

	public static function plugin_info( $result, $action, $args ) {
		if ( 'plugin_information' !== $action ) {
			return $result;
		}

		if ( empty( $args->slug ) || self::PLUGIN_SLUG !== $args->slug ) {
			return $result;
		}

		$info    = self::get_version_info( true );
		$release = self::fetch_latest_release();

		$result                = new stdClass();
		$result->name          = 'ADCT LLM Index';
		$result->slug          = self::PLUGIN_SLUG;
		$result->version       = $info['latest'];
		$result->author        = '<a href="https://plugin.cubescenter.org">Benjamin Clar</a>';
		$result->homepage      = $info['release_url'];
		$result->requires      = $release['requires'] ?? '5.8';
		$result->requires_php  = $release['requires_php'] ?? '7.4';
		$result->download_link = $info['download_url'];
		$result->sections      = array(
			'description' => 'Generate and maintain llms.txt and llms-full.txt for AI assistants.',
			'changelog'   => ! empty( $release['body'] ) ? wp_kses_post( wpautop( $release['body'] ) ) : '',
		);

		return $result;
	}

	public static function fix_source_directory( $source, $remote_source, $upgrader, $hook_extra ) {
		unset( $upgrader, $remote_source );

		if ( ! class_exists( 'ADCT_LLMS_Install_Repair' ) ) {
			return $source;
		}

		$plugin = isset( $hook_extra['plugin'] ) ? (string) $hook_extra['plugin'] : '';

		foreach ( ADCT_LLMS_Install_Repair::get_profiles() as $profile ) {
			if ( '' !== $plugin && 0 !== strpos( $plugin, $profile['slug'] . '/' ) ) {
				continue;
			}

			if ( '' === $plugin && ! empty( $hook_extra['type'] ) && 'plugin' !== $hook_extra['type'] ) {
				continue;
			}

			$resolved = ADCT_LLMS_Install_Repair::resolve_source_directory( $source, $profile );
			if ( $resolved ) {
				return $resolved;
			}
		}

		return $source;
	}

	/**
	 * After install or update, repair known nested install layouts.
	 *
	 * @param WP_Upgrader $upgrader Upgrader instance.
	 * @param array       $options  Upgrade context.
	 */
	public static function after_plugin_process( $upgrader, $options ) {
		unset( $upgrader );

		if ( empty( $options['type'] ) || 'plugin' !== $options['type'] ) {
			return;
		}

		if ( empty( $options['action'] ) || ! in_array( $options['action'], array( 'install', 'update' ), true ) ) {
			return;
		}

		if ( ! class_exists( 'ADCT_LLMS_Install_Repair' ) ) {
			return;
		}

		if ( 'update' === $options['action'] ) {
			$plugins = isset( $options['plugins'] ) ? (array) $options['plugins'] : array();
			$matched = false;

			foreach ( $plugins as $plugin ) {
				foreach ( ADCT_LLMS_Install_Repair::get_profiles() as $profile ) {
					if ( 0 === strpos( (string) $plugin, $profile['slug'] . '/' ) ) {
						$matched = true;
						break 2;
					}
				}
			}

			if ( ! $matched ) {
				return;
			}
		}

		ADCT_LLMS_Install_Repair::repair_layout();
	}

	private static function get_update_plugin_basename() {
		if ( ! class_exists( 'ADCT_LLMS_Install_Repair' ) ) {
			return self::get_plugin_basename();
		}

		foreach ( ADCT_LLMS_Install_Repair::get_profiles() as $profile ) {
			$main_file = ADCT_LLMS_Install_Repair::get_plugin_root( $profile ) . '/' . $profile['main'];
			if ( file_exists( $main_file ) ) {
				return $profile['basename'];
			}
		}

		return self::get_plugin_basename();
	}
}
