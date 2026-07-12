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
