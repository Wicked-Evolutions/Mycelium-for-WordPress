<?php
/**
 * MCP Session Manager using User Meta
 *
 *
 * Copyright (C) 2026 Influencentricity | Wicked Evolutions
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 *
 * @package WickedEvolutions\McpAdapter
 */

declare( strict_types=1 );

namespace WickedEvolutions\McpAdapter\Transport\Infrastructure;

/**
 * MCP Session Manager
 *
 * Handles session creation, validation, and cleanup using user meta storage.
 * Sessions are tied to authenticated users to prevent anonymous session flooding.
 */
final class SessionManager {

	/**
	 * User meta key for storing sessions
	 *
	 * @var string
	 */
	private const SESSION_META_KEY = 'mcp_adapter_sessions';

	/**
	 * Lock name prefix for MySQL GET_LOCK.
	 *
	 * @var string
	 */
	private const LOCK_KEY_PREFIX = 'mcp_session_lock_';

	/**
	 * Maximum number of seconds to wait for the database lock.
	 *
	 * @var int
	 */
	private const LOCK_TTL = 5;

	/**
	 * Acquire a per-user write lock.
	 *
	 * Uses MySQL GET_LOCK() for true atomicity. If WordPress does not expose
	 * the public database methods needed for advisory locks, acquisition fails
	 * closed rather than falling back to a racy check-before-set lock.
	 *
	 * @param int $user_id The user ID to lock for.
	 *
	 * @return bool True if lock acquired, false on timeout.
	 */
	private static function acquire_lock( int $user_id ): bool {
		$lock_name = self::LOCK_KEY_PREFIX . $user_id;

		$wpdb = self::get_lock_database();
		if ( null === $wpdb ) {
			return false;
		}

		try {
			$query = $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock_name, self::LOCK_TTL );
			if ( ! is_string( $query ) || '' === $query ) {
				return false;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$result = $wpdb->get_var( $query );
		} catch ( \Throwable ) {
			return false;
		}

		return '1' === (string) $result;
	}

	/**
	 * Release the per-user write lock.
	 *
	 * @param int $user_id The user ID to unlock.
	 *
	 * @return void
	 */
	private static function release_lock( int $user_id ): void {
		$lock_name = self::LOCK_KEY_PREFIX . $user_id;

		$wpdb = self::get_lock_database();
		if ( null === $wpdb ) {
			return;
		}

		try {
			$query = $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name );
			if ( ! is_string( $query ) || '' === $query ) {
				return;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->get_var( $query );
		} catch ( \Throwable ) {
			// The connection closing also releases its advisory locks.
		}
	}

	/**
	 * Get a WordPress database object that exposes the public advisory-lock API.
	 *
	 * Real wpdb implementations keep their connection handle protected. Checking
	 * the public methods also keeps this compatible with wpdb drop-ins.
	 *
	 * @return object|null Database object, or null when locking is unavailable.
	 */
	private static function get_lock_database(): ?object {
		global $wpdb;

		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return null;
		}

		if ( ! is_callable( array( $wpdb, 'prepare' ) ) || ! is_callable( array( $wpdb, 'get_var' ) ) ) {
			return null;
		}

		return $wpdb;
	}

	/**
	 * Maximum sessions per user.
	 *
	 * @var int
	 */
	private const DEFAULT_MAX_SESSIONS = 32;

	/**
	 * Session inactivity timeout in seconds (24 hours).
	 *
	 * @var int
	 */
	private const DEFAULT_INACTIVITY_TIMEOUT = DAY_IN_SECONDS;

	/**
	 * Get configuration values.
	 *
	 * @return array<string, int> Configuration array.
	 */
	private static function get_config(): array {
		return array(
			'max_sessions'       => (int) apply_filters( 'mcp_adapter_session_max_per_user', self::DEFAULT_MAX_SESSIONS ),
			'inactivity_timeout' => (int) apply_filters( 'mcp_adapter_session_inactivity_timeout', self::DEFAULT_INACTIVITY_TIMEOUT ),
		);
	}

	/**
	 * Create a new session for a user.
	 *
	 * Returns an array with 'session_id' and 'session_token'. The token is a
	 * per-session HMAC secret the client must echo back on every subsequent
	 * request via the Mcp-Session-Token header, binding the session to the
	 * initiating client and preventing session fixation via a stolen session ID.
	 *
	 * @param int   $user_id The user ID.
	 * @param array $params  Client parameters from initialize request.
	 *
	 * @return array{session_id:string,session_token:string}|false Session data on success, false on failure.
	 */
	public static function create_session( int $user_id, array $params = array() ) {
		if ( ! $user_id || ! get_user_by( 'id', $user_id ) ) {
			return false;
		}

		if ( ! self::acquire_lock( $user_id ) ) {
			return false; // Could not acquire write lock — fail safe.
		}

		try {
			// Cleanup + create stays atomic under the same per-user lock.
			if ( false === self::cleanup_expired_sessions_unlocked( $user_id ) ) {
				return false;
			}

			$sessions = self::get_all_user_sessions( $user_id );

			// Check session limit - remove oldest if over limit.
			$config       = self::get_config();
			$max_sessions = $config['max_sessions'];
			if ( count( $sessions ) >= $max_sessions ) {
				// Remove oldest session (FIFO) - sort by created_at and remove first.
				uasort(
					$sessions,
					static function ( $a, $b ) {
						return $a['created_at'] <=> $b['created_at'];
					}
				);

				array_shift( $sessions );
			}

			// Create a new session with a cryptographic secret for HMAC token binding.
			// The session_secret never leaves the server - only the derived token is sent to the client.
			$session_id     = wp_generate_uuid4();
			$session_secret = bin2hex( random_bytes( 32 ) ); // 256-bit secret.
			$now            = time();

			$sessions[ $session_id ] = array(
				'created_at'     => $now,
				'last_activity'  => $now,
				'client_params'  => $params,
				'session_secret' => $session_secret,
			);

			if ( ! self::persist_sessions( $user_id, $sessions ) ) {
				return false;
			}

			// Derive the client token: HMAC-SHA256(secret, session_id).
			// The client must return this in Mcp-Session-Token on every request.
			$session_token = hash_hmac( 'sha256', $session_id, $session_secret );

			return array(
				'session_id'    => $session_id,
				'session_token' => $session_token,
			);
		} finally {
			self::release_lock( $user_id );
		}
	}

	/**
	 * Verify the session token supplied by the client.
	 *
	 * Computes the expected HMAC from the stored secret and compares it
	 * in constant time to prevent timing attacks.
	 *
	 * @param int    $user_id       The user ID.
	 * @param string $session_id    The session ID.
	 * @param string $client_token  The token the client sent in Mcp-Session-Token.
	 *
	 * @return bool True if the token is valid, false otherwise.
	 */
	public static function verify_session_token( int $user_id, string $session_id, string $client_token ): bool {
		$sessions = self::get_all_user_sessions( $user_id );

		if ( ! isset( $sessions[ $session_id ]['session_secret'] ) ) {
			// Legacy session without a secret — fail closed.
			return false;
		}

		$expected = hash_hmac( 'sha256', $session_id, $sessions[ $session_id ]['session_secret'] );

		return hash_equals( $expected, $client_token );
	}

	/**
	 * Get a specific session for a user
	 *
	 * @param int $user_id The user ID.
	 * @param string $session_id The session ID.
	 *
	 * @return array|\WP_Error|false Session data on success, WP_Error on invalid input, false if not found or inactive.
	 */
	public static function get_session( int $user_id, string $session_id ) {
		if ( ! $user_id || ! $session_id ) {
			return new \WP_Error( 403, 'Invalid user ID or session ID.' );
		}

		$sessions = self::get_all_user_sessions( $user_id );

		if ( ! isset( $sessions[ $session_id ] ) ) {
			return false;
		}

		$session = $sessions[ $session_id ];

		// Check inactivity timeout
		$config             = self::get_config();
		$inactivity_timeout = $config['inactivity_timeout'];
		if ( $session['last_activity'] + $inactivity_timeout < time() ) {
			self::delete_session( $user_id, $session_id );

			return false;
		}

		return $session;
	}

	/**
	 * Validate a session and update last activity
	 *
	 * @param int $user_id The user ID.
	 * @param string $session_id The session ID.
	 *
	 * @return bool True if valid, false otherwise.
	 */
	public static function validate_session( int $user_id, string $session_id ): bool {
		if ( ! $user_id || ! $session_id ) {
			return false;
		}

		if ( ! self::acquire_lock( $user_id ) ) {
			return false;
		}

		try {
			// Opportunistic cleanup (inside lock).
			if ( false === self::cleanup_expired_sessions_unlocked( $user_id ) ) {
				return false;
			}

			$sessions = self::get_all_user_sessions( $user_id );

			if ( ! isset( $sessions[ $session_id ] ) ) {
				return false;
			}

			$session = $sessions[ $session_id ];

			// Check inactivity timeout
			$config             = self::get_config();
			$inactivity_timeout = $config['inactivity_timeout'];
			if ( $session['last_activity'] + $inactivity_timeout < time() ) {
				unset( $sessions[ $session_id ] );
				self::persist_sessions( $user_id, $sessions );

				return false;
			}

			// Update last activity atomically within the lock.
			$now = time();
			if ( $sessions[ $session_id ]['last_activity'] === $now ) {
				return true;
			}

			$sessions[ $session_id ]['last_activity'] = $now;

			return self::persist_sessions( $user_id, $sessions );
		} finally {
			self::release_lock( $user_id );
		}
	}

	/**
	 * Delete a specific session
	 *
	 * @param int $user_id The user ID.
	 * @param string $session_id The session ID.
	 *
	 * @return bool True on success, false on failure.
	 */
	public static function delete_session( int $user_id, string $session_id ): bool {
		if ( ! $user_id || ! $session_id ) {
			return false;
		}

		if ( ! self::acquire_lock( $user_id ) ) {
			return false;
		}

		try {
			$sessions = self::get_all_user_sessions( $user_id );

			if ( ! isset( $sessions[ $session_id ] ) ) {
				return false;
			}

			unset( $sessions[ $session_id ] );

			return self::persist_sessions( $user_id, $sessions );
		} finally {
			self::release_lock( $user_id );
		}
	}

	/**
	 * Cleanup expired sessions — acquires lock. For external callers.
	 *
	 * @param int $user_id The user ID.
	 *
	 * @return int|false Number of sessions removed, or false on lock/database failure.
	 */
	public static function cleanup_expired_sessions( int $user_id ): int|false {
		if ( ! $user_id ) {
			return 0;
		}

		if ( ! self::acquire_lock( $user_id ) ) {
			return false;
		}

		try {
			return self::cleanup_expired_sessions_unlocked( $user_id );
		} finally {
			self::release_lock( $user_id );
		}
	}

	/**
	 * Cleanup expired sessions — must be called while lock is already held.
	 *
	 * @param int $user_id The user ID.
	 *
	 * @return int|false Number of sessions removed, or false on database failure.
	 */
	private static function cleanup_expired_sessions_unlocked( int $user_id ): int|false {
		$sessions = self::get_all_user_sessions( $user_id );
		$now      = time();
		$removed  = 0;

		$config             = self::get_config();
		$inactivity_timeout = $config['inactivity_timeout'];

		foreach ( $sessions as $session_id => $session ) {
			// Check if still active - skip if valid
			if ( $session['last_activity'] + $inactivity_timeout >= $now ) {
				continue;
			}

			// Session is inactive - remove it
			unset( $sessions[ $session_id ] );
			++$removed;
		}

		if ( $removed > 0 && ! self::persist_sessions( $user_id, $sessions ) ) {
			return false;
		}

		return $removed;
	}

	/**
	 * Persist the complete session set while the caller holds the user lock.
	 *
	 * @param int   $user_id  The user ID.
	 * @param array $sessions Complete session set.
	 *
	 * @return bool True when the database mutation succeeds.
	 */
	private static function persist_sessions( int $user_id, array $sessions ): bool {
		if ( empty( $sessions ) ) {
			return delete_user_meta( $user_id, self::SESSION_META_KEY );
		}

		return false !== update_user_meta( $user_id, self::SESSION_META_KEY, $sessions );
	}

	/**
	 * Get all sessions for a user
	 *
	 * @param int $user_id The user ID.
	 *
	 * @return array Array of sessions.
	 */
	public static function get_all_user_sessions( int $user_id ): array {
		if ( ! $user_id ) {
			return array();
		}

		$sessions = get_user_meta( $user_id, self::SESSION_META_KEY, true );

		if ( ! is_array( $sessions ) ) {
			return array();
		}

		return $sessions;
	}
}
