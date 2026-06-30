<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ADCT_LLMS_License {

	const PRODUCT = 'adct-llms-index';

	const OPTION_KEY            = 'adct_llms_license_key';
	const OPTION_STATUS         = 'adct_llms_license_status';
	const OPTION_PLAN           = 'adct_llms_license_plan';
	const OPTION_EXPIRES        = 'adct_llms_license_expires';
	const OPTION_CHECKED_AT       = 'adct_llms_license_checked_at';
	const OPTION_LAST_VALID_AT  = 'adct_llms_license_last_valid_at';
	const OPTION_MESSAGE        = 'adct_llms_license_message';
	const OPTION_GRACE_UNTIL    = 'adct_llms_license_grace_until';
	const OPTION_PLUGIN_VERSION = 'adct_llms_license_plugin_version';

	const TRANSIENT_VALID = 'adct_llms_license_valid';
	const CRON_HOOK       = 'adct_llms_license_daily_check';
	const CACHE_TTL       = 43200;
	const GRACE_DAYS      = 3;
	const REMOTE_GRACE_DAYS = 7;

	const DEFAULT_API_URL = 'https://plugin.cubescenter.org/api/licenses';

	const PURCHASE_URL = 'https://plugin.cubescenter.org';

	public static function init() {
		add_action( 'admin_init', array( __CLASS__, 'maybe_activate_license' ) );
		add_action( 'admin_init', array( __CLASS__, 'maybe_deactivate_license' ) );
		add_action( 'admin_notices', array( __CLASS__, 'admin_notices' ) );
		add_action( self::CRON_HOOK, array( __CLASS__, 'cron_validate' ) );
		add_action( 'init', array( __CLASS__, 'maybe_schedule_cron' ) );
		add_action( 'update_option_' . self::OPTION_KEY, array( __CLASS__, 'clear_cache' ), 10, 0 );
	}

	public static function is_commercial() {
		return true;
	}

	public static function maybe_schedule_cron() {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK );
		}

		self::bootstrap_licensing();
	}

	public static function bootstrap_licensing() {
		$previous = (string) get_option( self::OPTION_PLUGIN_VERSION, '' );

		if ( '' === $previous ) {
			self::maybe_start_grace_period();
		}

		if ( $previous !== ADCT_LLMS_VERSION ) {
			update_option( self::OPTION_PLUGIN_VERSION, ADCT_LLMS_VERSION );
		}
	}

	public static function maybe_start_grace_period() {
		if ( get_option( self::OPTION_GRACE_UNTIL ) || self::get_key() ) {
			return;
		}

		update_option(
			self::OPTION_GRACE_UNTIL,
			gmdate( 'Y-m-d H:i:s', time() + ( self::GRACE_DAYS * DAY_IN_SECONDS ) )
		);
	}

	public static function is_bypassed() {
		if ( defined( 'ADCT_LLMS_LICENSE_BYPASS' ) && ADCT_LLMS_LICENSE_BYPASS && self::can_use_bypass() ) {
			return true;
		}

		return (bool) apply_filters( 'adct_llms_license_bypass', false );
	}

	private static function can_use_bypass() {
		if ( ! defined( 'WP_DEBUG' ) || ! WP_DEBUG ) {
			return false;
		}

		$env_type = function_exists( 'wp_get_environment_type' ) ? wp_get_environment_type() : '';
		$site     = self::get_site_host();

		if ( in_array( $env_type, array( 'local', 'development' ), true ) ) {
			return true;
		}

		if ( in_array( $site, array( 'localhost', '127.0.0.1', '::1' ), true ) ) {
			return true;
		}

		return is_string( $site ) && (bool) preg_match( '/\.(local|test|invalid)$/', $site );
	}

	public static function is_active() {
		if ( self::has_valid_license() ) {
			return true;
		}

		return self::in_install_grace_period() && '' === self::get_key();
	}

	public static function has_valid_license() {
		if ( self::is_bypassed() ) {
			return true;
		}

		$key = self::get_key();
		if ( '' === $key ) {
			return false;
		}

		$cached = get_transient( self::TRANSIENT_VALID );
		if ( is_array( $cached ) && ! empty( $cached['active'] ) ) {
			return true;
		}

		$result = self::validate( $key, false );
		return ! empty( $result['active'] );
	}

	public static function in_install_grace_period() {
		$until = get_option( self::OPTION_GRACE_UNTIL );
		if ( ! $until ) {
			return false;
		}

		$timestamp = strtotime( (string) $until );
		if ( ! $timestamp ) {
			return false;
		}

		if ( '' !== self::get_key() && 'active' === get_option( self::OPTION_STATUS ) ) {
			return false;
		}

		return time() <= $timestamp;
	}

	public static function get_grace_days_remaining() {
		$until = get_option( self::OPTION_GRACE_UNTIL );
		if ( ! $until ) {
			return 0;
		}

		$timestamp = strtotime( (string) $until );
		if ( ! $timestamp ) {
			return 0;
		}

		return max( 0, (int) ceil( ( $timestamp - time() ) / DAY_IN_SECONDS ) );
	}

	public static function get_key() {
		return sanitize_text_field( (string) get_option( self::OPTION_KEY, '' ) );
	}

	public static function mask_key( $key ) {
		$key = self::normalize_license_key( (string) $key );
		if ( '' === $key ) {
			return '';
		}

		$parts = explode( '-', $key );
		if ( count( $parts ) >= 4 ) {
			return $parts[0] . '-****-****-' . $parts[ count( $parts ) - 1 ];
		}

		return substr( $key, 0, 4 ) . str_repeat( '*', max( 4, strlen( $key ) - 8 ) ) . substr( $key, -4 );
	}

	public static function get_api_url() {
		$url = self::DEFAULT_API_URL;
		if ( defined( 'ADCT_LLMS_LICENSE_API_URL' ) && ADCT_LLMS_LICENSE_API_URL ) {
			$url = ADCT_LLMS_LICENSE_API_URL;
		}
		return apply_filters( 'adct_llms_license_api_url', $url );
	}

	public static function get_site_host() {
		$host = wp_parse_url( home_url( '/' ), PHP_URL_HOST );
		return is_string( $host ) && '' !== $host ? strtolower( $host ) : '';
	}

	public static function normalize_license_key( $key ) {
		$key = strtoupper( trim( (string) $key ) );
		return preg_replace( '/\s+/', '', $key );
	}

	public static function clear_cache() {
		delete_transient( self::TRANSIENT_VALID );
	}

	public static function cron_validate() {
		$key = self::get_key();
		if ( '' === $key ) {
			return;
		}
		self::validate( $key, true );
	}

	public static function validate( $key, $force_remote = false ) {
		$key = self::normalize_license_key( $key );

		if ( '' === $key ) {
			return self::store_result(
				array(
					'active'  => false,
					'status'  => 'invalid',
					'message' => __( 'License key is required.', 'adct-llm-index' ),
				)
			);
		}

		if ( ! $force_remote ) {
			$cached = get_transient( self::TRANSIENT_VALID );
			if ( is_array( $cached ) && isset( $cached['key'] ) && $cached['key'] === $key ) {
				return $cached;
			}
		}

		$remote = self::fetch_remote_licenses( $force_remote );
		if ( is_wp_error( $remote ) ) {
			return self::handle_remote_failure( $remote );
		}

		$site_host = self::get_site_host();

		if ( '' === $site_host ) {
			return self::store_result(
				array(
					'active'  => false,
					'status'  => 'invalid',
					'message' => __( 'Could not determine this site hostname for license validation.', 'adct-llm-index' ),
					'key'     => $key,
				)
			);
		}

		if ( in_array( $site_host, $remote['revoked_sites'], true ) ) {
			return self::store_result(
				array(
					'active'  => false,
					'status'  => 'revoked',
					'message' => __( 'This site has been revoked. Contact the plugin author.', 'adct-llm-index' ),
					'key'     => $key,
				)
			);
		}

		if ( in_array( $key, $remote['revoked_keys'], true ) ) {
			return self::store_result(
				array(
					'active'  => false,
					'status'  => 'revoked',
					'message' => __( 'This license key has been revoked.', 'adct-llm-index' ),
					'key'     => $key,
				)
			);
		}

		if ( empty( $remote['licenses'][ $key ] ) ) {
			$message = __( 'License key not found for ADCT LLM Index.', 'adct-llm-index' );
			if ( 0 === strpos( $key, 'ADCT-' ) ) {
				$message = __( 'This is a Tracking Template key (ADCT-…). Create an LLIDX-… key under + ADCT LLM Index in the license hub.', 'adct-llm-index' );
			} elseif ( 0 === strpos( $key, 'LLIDX-' ) ) {
				$message = __( 'License key not recognized. Contact the plugin author or create a new key in the license hub with this site in Sites.', 'adct-llm-index' );
			}

			return self::store_result(
				array(
					'active'  => false,
					'status'  => 'invalid',
					'message' => $message,
					'key'     => $key,
				)
			);
		}

		$license = $remote['licenses'][ $key ];

		if ( 0 !== strpos( $key, 'LLIDX-' ) ) {
			return self::store_result(
				array(
					'active'  => false,
					'status'  => 'invalid',
					'message' => __( 'This is not an ADCT LLM Index key. Use an LLIDX-… key from + ADCT LLM Index in the license hub.', 'adct-llm-index' ),
					'key'     => $key,
				)
			);
		}

		if ( empty( $license['active'] ) ) {
			return self::store_result(
				array(
					'active'  => false,
					'status'  => 'inactive',
					'message' => ! empty( $license['reason'] ) ? (string) $license['reason'] : __( 'License is inactive.', 'adct-llm-index' ),
					'key'     => $key,
				)
			);
		}

		if ( ! self::site_allowed_for_license( $license, $site_host ) ) {
			return self::store_result(
				array(
					'active'  => false,
					'status'  => 'invalid',
					'message' => sprintf(
						/* translators: %s: site hostname */
						__( 'This license key is not valid for %s.', 'adct-llm-index' ),
						$site_host
					),
					'key'     => $key,
				)
			);
		}

		$expires = isset( $license['expires'] ) ? (string) $license['expires'] : '';
		if ( $expires && strtotime( $expires ) < time() ) {
			return self::store_result(
				array(
					'active'  => false,
					'status'  => 'expired',
					'message' => sprintf(
						/* translators: %s: expiry date */
						__( 'License expired on %s.', 'adct-llm-index' ),
						$expires
					),
					'expires' => $expires,
					'key'     => $key,
				)
			);
		}

		return self::store_result(
			array(
				'active'  => true,
				'status'  => 'active',
				'message' => __( 'License is active.', 'adct-llm-index' ),
				'expires' => $expires,
				'plan'    => isset( $license['plan'] ) ? (string) $license['plan'] : '',
				'key'     => $key,
			),
			true
		);
	}

	private static function site_allowed_for_license( array $license, $site_host ) {
		$sites = isset( $license['sites'] ) && is_array( $license['sites'] ) ? $license['sites'] : array();

		$normalized = array();
		foreach ( $sites as $site ) {
			$site = strtolower( trim( (string) $site ) );
			$site = preg_replace( '#^www\.#', '', $site );
			if ( $site ) {
				$normalized[] = $site;
			}
		}

		if ( empty( $normalized ) || '' === $site_host ) {
			return false;
		}

		$host = preg_replace( '#^www\.#', '', $site_host );
		return in_array( $host, $normalized, true );
	}

	private static function fetch_remote_licenses( $force_remote = false ) {
		$url = self::get_api_url();

		if ( $force_remote ) {
			$url = add_query_arg( '_cb', time(), $url );
		}

		$response = wp_remote_get(
			$url,
			array(
				'timeout' => 15,
				'headers' => array(
					'Accept'          => 'application/json',
					'Cache-Control'   => 'no-cache',
					'Pragma'          => 'no-cache',
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( 200 !== $code ) {
			return new WP_Error(
				'adct_llms_license_http',
				sprintf(
					/* translators: %d: HTTP status code */
					__( 'License server returned HTTP %d.', 'adct-llm-index' ),
					$code
				)
			);
		}

		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( ! is_array( $body ) ) {
			return new WP_Error( 'adct_llms_license_json', __( 'License server returned invalid JSON.', 'adct-llm-index' ) );
		}

		return array(
			'licenses'      => isset( $body['licenses'] ) && is_array( $body['licenses'] ) ? $body['licenses'] : array(),
			'revoked_keys'  => isset( $body['revoked_keys'] ) && is_array( $body['revoked_keys'] ) ? array_map( array( __CLASS__, 'normalize_license_key' ), $body['revoked_keys'] ) : array(),
			'revoked_sites' => isset( $body['revoked_sites'] ) && is_array( $body['revoked_sites'] ) ? array_map( 'strtolower', $body['revoked_sites'] ) : array(),
		);
	}

	private static function handle_remote_failure( WP_Error $error ) {
		$last_valid = get_option( self::OPTION_LAST_VALID_AT );
		if ( $last_valid ) {
			$elapsed = time() - (int) strtotime( (string) $last_valid );
			if ( $elapsed <= ( self::REMOTE_GRACE_DAYS * DAY_IN_SECONDS ) ) {
				return self::store_result(
					array(
						'active'  => true,
						'status'  => 'grace_remote',
						'message' => __( 'License server unreachable. Running on grace period.', 'adct-llm-index' ),
						'key'     => self::get_key(),
					),
					false
				);
			}
		}

		return self::store_result(
			array(
				'active'  => false,
				'status'  => 'unreachable',
				'message' => __( 'Could not reach license server:', 'adct-llm-index' ) . ' ' . $error->get_error_message(),
				'key'     => self::get_key(),
			)
		);
	}

	private static function store_result( array $result, $mark_valid = false ) {
		$status = isset( $result['status'] ) ? sanitize_key( $result['status'] ) : 'invalid';

		update_option( self::OPTION_STATUS, $status );
		update_option( self::OPTION_MESSAGE, isset( $result['message'] ) ? sanitize_text_field( $result['message'] ) : '' );
		update_option( self::OPTION_EXPIRES, isset( $result['expires'] ) ? sanitize_text_field( $result['expires'] ) : '' );
		update_option( self::OPTION_PLAN, isset( $result['plan'] ) ? sanitize_text_field( $result['plan'] ) : '' );
		update_option( self::OPTION_CHECKED_AT, gmdate( 'Y-m-d H:i:s' ) );

		if ( ! empty( $result['active'] ) ) {
			update_option( self::OPTION_LAST_VALID_AT, gmdate( 'Y-m-d H:i:s' ) );
			delete_option( self::OPTION_GRACE_UNTIL );
			set_transient( self::TRANSIENT_VALID, $result, self::CACHE_TTL );
		} else {
			delete_transient( self::TRANSIENT_VALID );
		}

		return $result;
	}

	public static function get_status_summary() {
		if ( self::is_bypassed() ) {
			return array(
				'active'   => true,
				'licensed' => true,
				'status'   => 'bypass',
				'label'    => __( 'Bypassed', 'adct-llm-index' ),
				'message'  => __( 'License checks are bypassed on this site.', 'adct-llm-index' ),
				'expires'  => '',
				'plan'     => '',
			);
		}

		if ( self::in_install_grace_period() && '' === self::get_key() ) {
			return array(
				'active'   => true,
				'licensed' => false,
				'status'   => 'grace_install',
				'label'    => __( 'Trial', 'adct-llm-index' ),
				'message'  => sprintf(
					/* translators: %d: number of days */
					__( 'Enter your license key within %d day(s) to keep generation active.', 'adct-llm-index' ),
					self::get_grace_days_remaining()
				),
				'expires'  => '',
				'plan'     => '',
			);
		}

		$status  = sanitize_key( (string) get_option( self::OPTION_STATUS, 'inactive' ) );
		$message = (string) get_option( self::OPTION_MESSAGE, '' );
		$expires = (string) get_option( self::OPTION_EXPIRES, '' );
		$plan    = (string) get_option( self::OPTION_PLAN, '' );
		$labels  = array(
			'active'        => __( 'Active', 'adct-llm-index' ),
			'inactive'      => __( 'Inactive', 'adct-llm-index' ),
			'invalid'       => __( 'Invalid', 'adct-llm-index' ),
			'expired'       => __( 'Expired', 'adct-llm-index' ),
			'revoked'       => __( 'Revoked', 'adct-llm-index' ),
			'unreachable'   => __( 'Unreachable', 'adct-llm-index' ),
			'grace_remote'  => __( 'Active (grace)', 'adct-llm-index' ),
			'grace_install' => __( 'Trial', 'adct-llm-index' ),
		);

		return array(
			'active'   => self::is_active(),
			'licensed' => self::has_valid_license(),
			'status'   => $status,
			'label'    => $labels[ $status ] ?? ucfirst( $status ),
			'message'  => $message,
			'expires'  => $expires,
			'plan'     => $plan,
		);
	}

	public static function get_version_info() {
		if ( ! class_exists( 'ADCT_LLMS_Updater' ) ) {
			return array();
		}
		return ADCT_LLMS_Updater::get_version_info();
	}

	public static function maybe_activate_license() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		if ( empty( $_POST['adct_llms_activate_license'] ) ) {
			return;
		}

		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		if ( 'adct-llm-index' !== $page ) {
			return;
		}

		check_admin_referer( 'adct_llms_activate_license' );

		$key    = isset( $_POST['adct_llms_license_key'] ) ? self::normalize_license_key( wp_unslash( $_POST['adct_llms_license_key'] ) ) : '';
		$result = self::validate( $key, true );
		$tab    = isset( $_POST['adct_llms_return_tab'] ) ? sanitize_key( wp_unslash( $_POST['adct_llms_return_tab'] ) ) : 'license';

		if ( ! empty( $result['active'] ) ) {
			update_option( self::OPTION_KEY, $key );
		} else {
			delete_option( self::OPTION_KEY );
		}

		wp_safe_redirect(
			add_query_arg(
				array(
					'page' => 'adct-llm-index',
					'tab'              => $tab,
					'adct_llms_license' => ! empty( $result['active'] ) ? 'activated' : 'failed',
				),
				admin_url( 'options-general.php' )
			)
		);
		exit;
	}

	public static function maybe_deactivate_license() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		if ( empty( $_POST['adct_llms_deactivate_license'] ) ) {
			return;
		}

		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		if ( 'adct-llm-index' !== $page ) {
			return;
		}

		check_admin_referer( 'adct_llms_deactivate_license' );
		self::deactivate_license();

		wp_safe_redirect(
			add_query_arg(
				array(
					'page' => 'adct-llm-index',
					'tab'               => 'license',
					'adct_llms_license' => 'deactivated',
				),
				admin_url( 'options-general.php' )
			)
		);
		exit;
	}

	public static function admin_notices() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$on_page = $screen && 'settings_page_adct-llm-index' === $screen->id;

		if ( isset( $_GET['adct_llms_license'] ) && $on_page ) {
			$flag = sanitize_key( wp_unslash( $_GET['adct_llms_license'] ) );
			if ( 'activated' === $flag ) {
				echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'License activated successfully.', 'adct-llm-index' ) . '</p></div>';
			} elseif ( 'deactivated' === $flag ) {
				echo '<div class="notice notice-info is-dismissible"><p>' . esc_html__( 'License deactivated on this site.', 'adct-llm-index' ) . '</p></div>';
			}
			return;
		}

		if ( $on_page ) {
			return;
		}

		if ( self::in_install_grace_period() && '' === self::get_key() ) {
			$url = admin_url( 'options-general.php?page=adct-llm-index&tab=license' );
			echo '<div class="notice notice-warning"><p><strong>ADCT LLM Index:</strong> ';
			echo esc_html(
				sprintf(
					/* translators: %d: days remaining */
					__( 'Enter your license key within %d day(s).', 'adct-llm-index' ),
					self::get_grace_days_remaining()
				)
			);
			echo ' <a href="' . esc_url( $url ) . '">' . esc_html__( 'Activate license', 'adct-llm-index' ) . '</a></p></div>';
		} elseif ( ! self::has_valid_license() ) {
			$url = admin_url( 'options-general.php?page=adct-llm-index&tab=license' );
			echo '<div class="notice notice-error"><p><strong>ADCT LLM Index:</strong> ';
			echo esc_html__( 'A valid license is required to generate llms.txt files.', 'adct-llm-index' );
			echo ' <a href="' . esc_url( $url ) . '">' . esc_html__( 'Activate license', 'adct-llm-index' ) . '</a></p></div>';
		}
	}

	public static function deactivate_license() {
		delete_option( self::OPTION_KEY );
		delete_option( self::OPTION_STATUS );
		delete_option( self::OPTION_PLAN );
		delete_option( self::OPTION_EXPIRES );
		delete_option( self::OPTION_MESSAGE );
		self::clear_cache();
	}
}
