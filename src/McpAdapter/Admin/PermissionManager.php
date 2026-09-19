<?php
/**
 * Permission Manager for MCP Adapter abilities.
 *
 * Manages per-ability permission levels and enabled/disabled state.
 * Permission levels are derived from ability annotations or explicit metadata.
 * Enabled state is stored in WordPress options for admin control.
 *
 * Copyright (C) 2026 Influencentricity | Wicked Evolutions
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 *
 * @package WickedEvolutions\McpAdapter
 */

declare( strict_types=1 );

namespace WickedEvolutions\McpAdapter\Admin;

/**
 * Manages ability permissions and enabled state for the MCP Adapter.
 */
class PermissionManager {

	/**
	 * WordPress option name for ability settings.
	 */
	public const OPTION_NAME = 'mcp_adapter_ability_settings';

	/**
	 * Valid permission levels.
	 */
	public const PERMISSION_READ   = 'read';
	public const PERMISSION_WRITE  = 'write';
	public const PERMISSION_DELETE = 'delete';

	/**
	 * All valid permission values.
	 *
	 * @var string[]
	 */
	public const VALID_PERMISSIONS = array(
		self::PERMISSION_READ,
		self::PERMISSION_WRITE,
		self::PERMISSION_DELETE,
	);

	/**
	 * Cached settings from the database.
	 *
	 * @var array|null
	 */
	private static ?array $cached_settings = null;

	/** Whether the cached settings were verified from persistent storage. */
	private static bool $storage_trusted = false;

	/**
	 * Get the permission level for an ability.
	 *
	 * Priority:
	 * 1. Explicit `permission` in ability meta.annotations
	 * 2. Derived from annotations: readonly=true → read, destructive=true → delete, else → write
	 * 3. Default: read
	 *
	 * @param \WP_Ability $ability The ability object.
	 *
	 * @return string Permission level: 'read', 'write', or 'delete'.
	 */
	public static function get_permission( \WP_Ability $ability ): string {
		$meta        = $ability->get_meta();
		$annotations = $meta['annotations'] ?? array();

		// 1. Explicit permission in annotations.
		if ( isset( $annotations['permission'] ) && in_array( $annotations['permission'], self::VALID_PERMISSIONS, true ) ) {
			return $annotations['permission'];
		}

		// 2. Derive from readonly/destructive annotations.
		if ( ! empty( $annotations['readonly'] ) ) {
			return self::PERMISSION_READ;
		}
		if ( ! empty( $annotations['destructive'] ) ) {
			return self::PERMISSION_DELETE;
		}

		// If neither readonly nor destructive, it's a write operation.
		// But only if annotations exist — otherwise default to read.
		if ( isset( $annotations['readonly'] ) || isset( $annotations['destructive'] ) ) {
			return self::PERMISSION_WRITE;
		}

		// 3. Default.
		return self::PERMISSION_READ;
	}

	/**
	 * Check if an ability is enabled for MCP exposure.
	 *
	 * Abilities default to enabled. Admin can disable specific abilities
	 * via the Settings → Abilities page.
	 *
	 * @param string $ability_name The ability name.
	 *
	 * @return bool True if enabled, false if disabled.
	 */
	public static function is_enabled( string $ability_name ): bool {
		$settings = self::get_settings();
		if ( ! self::$storage_trusted ) {
			return false;
		}

		// Default to enabled if no setting exists.
		if ( ! isset( $settings[ $ability_name ] ) ) {
			return true;
		}

		return ! empty( $settings[ $ability_name ]['enabled'] );
	}

	/**
	 * Set the enabled state for an ability.
	 *
	 * @param string $ability_name The ability name.
	 * @param bool   $enabled      Whether the ability is enabled.
	 *
	 * @return bool True on success, false on failure.
	 */
	public static function set_enabled( string $ability_name, bool $enabled ): bool {
		$settings = self::get_settings();
		if ( ! self::$storage_trusted ) {
			return false;
		}

		if ( ! isset( $settings[ $ability_name ] ) ) {
			$settings[ $ability_name ] = array();
		}

		$settings[ $ability_name ]['enabled'] = $enabled;
		return self::persist_verified( $settings );
	}

	/**
	 * Get all stored ability settings.
	 *
	 * @return array Associative array of ability_name => settings.
	 */
	public static function get_settings(): array {
		if ( null !== self::$cached_settings ) {
			return self::$cached_settings;
		}

		$missing = new \stdClass();
		try {
			$settings = get_option( self::OPTION_NAME, $missing );
		} catch ( \Throwable $exception ) {
			$settings = $missing;
		}
		if ( $missing === $settings ) {
			// add_option() distinguishes an actual first install from an ambiguous
			// failed update. A race is safe only when the winner's value rereads valid.
			try {
				add_option( self::OPTION_NAME, array(), '', false );
				$settings = get_option( self::OPTION_NAME, $missing );
			} catch ( \Throwable $exception ) {
				$settings = $missing;
			}
		}

		self::$storage_trusted = self::valid_settings( $settings );
		if ( ! self::$storage_trusted ) {
			self::$cached_settings = array();
			return self::$cached_settings;
		}

		self::$cached_settings = $settings;

		return $settings;
	}

	/**
	 * Save bulk ability settings (used by admin page).
	 *
	 * @param array $settings Associative array of ability_name => settings.
	 *
	 * @return bool True on success.
	 */
	public static function save_settings( array $settings ): bool {
		if ( ! self::valid_settings( $settings ) ) {
			return false;
		}
		return self::persist_verified( $settings );
	}

	/**
	 * Apply an explicit MCP-access patch without replacing unseen settings.
	 *
	 * The legacy whole-catalog form intentionally treats omitted entries as
	 * blocked. New filtered and paginated controls must never use it: an
	 * omission there means "not on this page", not "disable this ability".
	 *
	 * @param array<string,bool> $changes Ability name => desired enabled state.
	 */
	public static function patch_enabled( array $changes ): bool {
		if ( empty( $changes ) ) {
			return false;
		}
		foreach ( $changes as $name => $enabled ) {
			if ( ! is_string( $name ) || '' === $name || ! is_bool( $enabled ) ) {
				return false;
			}
		}

		// A filtered editor may have been open while another request changed this
		// option. Never merge its patch into an in-process snapshot. In WordPress,
		// the database row (not get_option()'s alloptions cache) is authoritative.
		$cached = self::get_settings();
		if ( ! self::$storage_trusted ) {
			return false;
		}
		$atomic = self::atomic_option_patch( $changes );
		if ( null !== $atomic ) {
			return $atomic;
		}

		// The lightweight adapter unit bootstrap deliberately has no wpdb. It is
		// not a production persistence backend, so retain its verified option
		// implementation only under the explicit test constant. A live WordPress
		// request without direct atomic storage fails closed.
		if ( ! defined( 'MYCELIUM_TESTS' ) || ! MYCELIUM_TESTS ) {
			return false;
		}
		$missing = new \stdClass();
		try { $current = get_option( self::OPTION_NAME, $missing ); } catch ( \Throwable $exception ) { return false; }
		if ( $missing === $current || ! self::valid_settings( $current ) || $current !== $cached ) { self::mark_storage_untrusted(); return false; }
		foreach ( $changes as $name => $enabled ) {
			$current[ $name ] = array( 'enabled' => $enabled );
		}
		return self::persist_verified( $current );
	}

	/**
	 * Compare-and-swap the option where WordPress exposes its normal database
	 * table. The fallback keeps the standalone/test option implementation
	 * functional; production requests get a narrow atomic write.
	 */
	private static function atomic_option_patch( array $changes ): ?bool {
		global $wpdb;
		if ( ! is_object( $wpdb ) || ! isset( $wpdb->options ) || ! is_string( $wpdb->options ) || ! method_exists( $wpdb, 'prepare' ) || ! method_exists( $wpdb, 'query' ) || ! method_exists( $wpdb, 'get_row' ) || ! method_exists( $wpdb, 'get_var' ) ) {
			return null;
		}
		try {
			$row = $wpdb->get_row( $wpdb->prepare(
				"SELECT option_id, option_value, autoload FROM {$wpdb->options} WHERE option_name = %s LIMIT 1",
				self::OPTION_NAME
			) );
			if ( ! is_object( $row ) || ! isset( $row->option_id, $row->option_value ) || ! is_string( $row->option_value ) ) {
				self::mark_storage_untrusted();
				return false;
			}
			$before_raw = $row->option_value;
			$before = maybe_unserialize( $before_raw );
			if ( ! self::valid_settings( $before ) ) {
				self::mark_storage_untrusted();
				return false;
			}
			$after = $before;
			foreach ( $changes as $name => $enabled ) {
				$after[ $name ] = array( 'enabled' => $enabled );
			}
			$after_raw = maybe_serialize( $after );
			$sql = $wpdb->prepare(
				"UPDATE {$wpdb->options} SET option_value = %s WHERE option_id = %d AND option_name = %s AND BINARY option_value = BINARY %s",
				$after_raw,
				(int) $row->option_id,
				self::OPTION_NAME,
				$before_raw
			);
			$result = $wpdb->query( $sql );
			// MySQL may report zero changed rows for an identical assignment. It is
			// successful only when the authoritative row still has this exact id and
			// serialized bytes; a CAS conflict or write failure remains a rejection.
			if ( 1 !== $result && 0 !== $result ) {
				self::mark_storage_untrusted();
				return false;
			}
			self::flush_option_caches();
			$readback_row = $wpdb->get_row( $wpdb->prepare(
				"SELECT option_id, option_value FROM {$wpdb->options} WHERE option_id = %d AND option_name = %s LIMIT 1",
				(int) $row->option_id,
				self::OPTION_NAME
			) );
			if ( ! is_object( $readback_row ) || ! isset( $readback_row->option_id, $readback_row->option_value ) || (int) $readback_row->option_id !== (int) $row->option_id || ! is_string( $readback_row->option_value ) || ! hash_equals( $after_raw, $readback_row->option_value ) ) {
				self::mark_storage_untrusted();
				return false;
			}
			$readback = get_option( self::OPTION_NAME, new \stdClass() );
			if ( $readback !== $after || ! self::valid_settings( $readback ) ) {
				self::mark_storage_untrusted();
				return false;
			}
			self::$cached_settings = $readback;
			self::$storage_trusted = true;
			return true;
		} catch ( \Throwable $exception ) {
			self::mark_storage_untrusted();
			return false;
		}
	}

	/** Invalidate individual, autoloaded, and negative option cache paths. */
	private static function flush_option_caches(): void {
		wp_cache_delete( self::OPTION_NAME, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}

	private static function mark_storage_untrusted(): void {
		self::$cached_settings = null;
		self::$storage_trusted = false;
	}

	/**
	 * Clear the settings cache (useful for testing).
	 *
	 * @return void
	 */
	public static function clear_cache(): void {
		self::$cached_settings = null;
		self::$storage_trusted = false;
	}

	/** @param mixed $settings Raw or submitted settings. */
	private static function valid_settings( $settings ): bool {
		if ( ! is_array( $settings ) ) {
			return false;
		}
		foreach ( $settings as $ability_name => $ability_settings ) {
			if ( ! is_string( $ability_name ) || '' === $ability_name || ! is_array( $ability_settings ) ) {
				return false;
			}
			if ( array_key_exists( 'enabled', $ability_settings ) && ! is_bool( $ability_settings['enabled'] ) ) {
				return false;
			}
		}
		return true;
	}

	/** Persist and reread, treating WordPress's false-on-no-change as success. */
	private static function persist_verified( array $settings ): bool {
		$missing = new \stdClass();
		try {
			update_option( self::OPTION_NAME, $settings, false );
			$stored = get_option( self::OPTION_NAME, $missing );
		} catch ( \Throwable $exception ) {
			$stored = $missing;
		}
		if ( $stored !== $settings || ! self::valid_settings( $stored ) ) {
			self::$cached_settings = array();
			self::$storage_trusted = false;
			return false;
		}

		self::$cached_settings = $stored;
		self::$storage_trusted = true;
		return true;
	}

	/**
	 * Validate a permission value.
	 *
	 * @param string $permission The permission value to validate.
	 *
	 * @return bool True if valid.
	 */
	public static function is_valid_permission( string $permission ): bool {
		return in_array( $permission, self::VALID_PERMISSIONS, true );
	}
}
