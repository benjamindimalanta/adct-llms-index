<?php
defined( 'ABSPATH' ) || exit;

/**
 * Repairs nested adct-llms-index/adct-llms-index/... install layouts after uploads or updates.
 */
class ADCT_LLMS_Install_Repair {

	/**
	 * @return array<int, array{slug:string,main:string,basename:string}>
	 */
	public static function get_profiles() {
		return array(
			array(
				'slug'     => 'adct-llms-index',
				'main'     => 'adct-llms-index.php',
				'basename' => 'adct-llms-index/adct-llms-index.php',
			),
			array(
				'slug'     => 'adct-llm-index',
				'main'     => 'adct-llm-index.php',
				'basename' => 'adct-llm-index/adct-llm-index.php',
			),
		);
	}

	public static function init() {
		add_action( 'plugins_loaded', array( __CLASS__, 'maybe_repair' ), 0 );
		add_action( 'activated_plugin', array( __CLASS__, 'maybe_repair' ), 0 );
	}

	public static function on_activate() {
		self::repair_layout();
	}

	public static function maybe_repair() {
		self::repair_layout();
	}

	/**
	 * @param array{slug:string,main:string,basename:string} $profile Profile definition.
	 * @return string
	 */
	public static function get_plugin_root( array $profile ) {
		return wp_normalize_path( trailingslashit( WP_PLUGIN_DIR ) . $profile['slug'] );
	}

	/**
	 * Flatten nested folders and fix active_plugins basename for all known layouts.
	 *
	 * @return bool True when layout or registration was repaired.
	 */
	public static function repair_layout() {
		$repaired = false;

		foreach ( self::get_profiles() as $profile ) {
			$repaired = self::repair_profile( $profile ) || $repaired;
		}

		return $repaired;
	}

	/**
	 * @param array{slug:string,main:string,basename:string} $profile Profile definition.
	 * @return bool
	 */
	public static function repair_profile( array $profile ) {
		$root = self::get_plugin_root( $profile );

		if ( ! is_dir( $root ) ) {
			return self::sync_active_plugin_basename( $profile );
		}

		$repaired = self::flatten_nested_install( $root, $profile );
		$repaired = self::repair_path_prefixed_entries( $root, $profile ) || $repaired;

		if ( self::sync_active_plugin_basename( $profile ) ) {
			$repaired = true;
		}

		return $repaired;
	}

	/**
	 * Find the folder WordPress should install (contains the plugin main file).
	 *
	 * @param string                                         $source  Extracted source path.
	 * @param array{slug:string,main:string,basename:string} $profile Profile definition.
	 * @return string|false
	 */
	public static function resolve_source_directory( $source, array $profile ) {
		$source = wp_normalize_path( untrailingslashit( (string) $source ) );

		if ( self::is_valid_plugin_root( $source, $profile ) ) {
			return $source;
		}

		$nested = $source . '/' . $profile['slug'];
		$depth  = 0;

		while ( is_dir( $nested ) && $depth < 6 ) {
			if ( self::is_valid_plugin_root( $nested, $profile ) ) {
				return $nested;
			}

			$nested .= '/' . $profile['slug'];
			++$depth;
		}

		return false;
	}

	/**
	 * @param string                                         $dir     Directory path.
	 * @param array{slug:string,main:string,basename:string} $profile Profile definition.
	 * @return bool
	 */
	private static function is_valid_plugin_root( $dir, array $profile ) {
		return is_file( wp_normalize_path( trailingslashit( $dir ) . $profile['main'] ) );
	}

	/**
	 * @param string                                         $root    Plugin root under wp-content/plugins.
	 * @param array{slug:string,main:string,basename:string} $profile Profile definition.
	 * @return bool
	 */
	private static function repair_path_prefixed_entries( $root, array $profile ) {
		$nested = $root . '/' . $profile['slug'];

		if ( ! is_dir( $nested ) ) {
			return false;
		}

		if ( self::is_valid_plugin_root( $root, $profile ) ) {
			return false;
		}

		return self::hoist_directory_contents( $nested, $root );
	}

	/**
	 * @param string                                         $root    Plugin root under wp-content/plugins.
	 * @param array{slug:string,main:string,basename:string} $profile Profile definition.
	 * @return bool
	 */
	private static function flatten_nested_install( $root, array $profile ) {
		$root     = wp_normalize_path( $root );
		$repaired = false;
		$attempts = 0;

		while ( $attempts < 6 ) {
			++$attempts;

			if ( self::is_valid_plugin_root( $root, $profile ) ) {
				break;
			}

			$nested = $root . '/' . $profile['slug'];
			if ( ! is_dir( $nested ) ) {
				break;
			}

			if ( ! self::hoist_directory_contents( $nested, $root ) ) {
				break;
			}

			$repaired = true;
		}

		return $repaired;
	}

	/**
	 * @param string $from_dir Source directory.
	 * @param string $to_dir   Destination directory.
	 * @return bool
	 */
	private static function hoist_directory_contents( $from_dir, $to_dir ) {
		$from_dir = wp_normalize_path( $from_dir );
		$to_dir   = wp_normalize_path( $to_dir );

		if ( ! is_dir( $from_dir ) || ! is_dir( $to_dir ) ) {
			return false;
		}

		$items = scandir( $from_dir );
		if ( ! is_array( $items ) ) {
			return false;
		}

		foreach ( $items as $item ) {
			if ( '.' === $item || '..' === $item ) {
				continue;
			}

			$from = $from_dir . '/' . $item;
			$to   = $to_dir . '/' . $item;

			if ( file_exists( $to ) ) {
				self::delete_path( $to );
			}

			if ( ! @rename( $from, $to ) ) {
				if ( is_dir( $from ) ) {
					if ( ! self::copy_directory( $from, $to ) ) {
						return false;
					}
					self::delete_path( $from );
				} else {
					return false;
				}
			}
		}

		@rmdir( $from_dir );

		return true;
	}

	/**
	 * @param string $from Source directory.
	 * @param string $to   Destination directory.
	 * @return bool
	 */
	private static function copy_directory( $from, $to ) {
		if ( ! is_dir( $from ) ) {
			return false;
		}

		if ( ! is_dir( $to ) && ! wp_mkdir_p( $to ) ) {
			return false;
		}

		$items = scandir( $from );
		if ( ! is_array( $items ) ) {
			return false;
		}

		foreach ( $items as $item ) {
			if ( '.' === $item || '..' === $item ) {
				continue;
			}

			$src = $from . '/' . $item;
			$dst = $to . '/' . $item;

			if ( is_dir( $src ) ) {
				if ( ! self::copy_directory( $src, $dst ) ) {
					return false;
				}
			} elseif ( ! copy( $src, $dst ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * @param string $path File or directory path.
	 */
	private static function delete_path( $path ) {
		$path = wp_normalize_path( $path );

		if ( is_dir( $path ) ) {
			$items = scandir( $path );
			if ( is_array( $items ) ) {
				foreach ( $items as $item ) {
					if ( '.' === $item || '..' === $item ) {
						continue;
					}
					self::delete_path( $path . '/' . $item );
				}
			}
			@rmdir( $path );
			return;
		}

		if ( is_file( $path ) ) {
			@unlink( $path );
		}
	}

	/**
	 * @param array{slug:string,main:string,basename:string} $profile Profile definition.
	 * @return bool
	 */
	private static function sync_active_plugin_basename( array $profile ) {
		$changed = false;
		$correct = $profile['basename'];
		$slug    = $profile['slug'];

		$active = get_option( 'active_plugins', array() );
		if ( is_array( $active ) ) {
			foreach ( $active as $index => $plugin ) {
				if ( 0 === strpos( (string) $plugin, $slug . '/' ) && $plugin !== $correct ) {
					$active[ $index ] = $correct;
					$changed          = true;
				}
			}

			if ( $changed ) {
				update_option( 'active_plugins', array_values( array_unique( $active ) ) );
			}
		}

		if ( is_multisite() ) {
			$network = get_site_option( 'active_sitewide_plugins', array() );
			if ( is_array( $network ) ) {
				$network_changed = false;
				$new_network     = array();

				foreach ( $network as $plugin => $timestamp ) {
					if ( 0 === strpos( (string) $plugin, $slug . '/' ) && $plugin !== $correct ) {
						$new_network[ $correct ] = $timestamp;
						$network_changed         = true;
						continue;
					}
					$new_network[ $plugin ] = $timestamp;
				}

				if ( $network_changed ) {
					update_site_option( 'active_sitewide_plugins', $new_network );
					$changed = true;
				}
			}
		}

		return $changed;
	}
}
