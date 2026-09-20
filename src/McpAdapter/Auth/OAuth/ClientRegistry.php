<?php
/**
 * OAuth client registry — Dynamic Client Registration (RFC 7591).
 *
 * Manages kl_oauth_clients table: registration, lookup, revocation.
 *
 * Copyright (C) 2026 Wicked Evolutions
 * License: GPL-2.0-or-later
 *
 * @package WickedEvolutions\McpAdapter\Auth\OAuth
 */

declare( strict_types=1 );

namespace WickedEvolutions\McpAdapter\Auth\OAuth;

/**
 * CRUD operations for registered OAuth clients.
 */
final class ClientRegistry {
	private const SITE_CAP = 1000;

	/** @return string */
	private static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'kl_oauth_clients';
	}

	/**
	 * Register a new client via DCR.
	 *
	 * @param string $client_name     Human-readable name.
	 * @param array  $redirect_uris   Validated redirect URIs.
	 * @param string $scope           Space-separated requested scopes.
	 * @param string $software_id     Stable software product identifier.
	 * @param string $software_version Bridge version string.
	 * @param string $registered_ip   IP address of the registering agent.
	 * @return string Opaque client_id (UUID).
	 * @throws OAuthStorageException When the client row cannot be persisted.
	 */
	public static function register(
		string $client_name,
		array  $redirect_uris,
		string $scope,
		string $software_id,
		string $software_version,
		string $registered_ip
	): string {
		global $wpdb;

		$client_id = wp_generate_uuid4();

		$redirect_uris_json = wp_json_encode( $redirect_uris );
		if ( false === $redirect_uris_json ) {
			throw new OAuthStorageException( 'client_register_encode' );
		}

		$inserted = $wpdb->insert(
			self::table(),
			[
				'client_id'        => $client_id,
				'client_name'      => mb_substr( $client_name, 0, 255 ),
				'redirect_uris'    => $redirect_uris_json,
				'software_id'      => mb_substr( $software_id, 0, 128 ),
				'software_version' => mb_substr( $software_version, 0, 32 ),
				'scopes'           => $scope,
				'registered_ip'    => mb_substr( $registered_ip, 0, 45 ),
				'registered_at'    => gmdate( 'Y-m-d H:i:s' ),
			],
			[ '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' ]
		);
		if ( false === $inserted ) {
			throw self::storage_error( 'client_register' );
		}

		return $client_id;
	}

	/**
	 * Register a client only when capacity remains, serialized across requests.
	 *
	 * The advisory lock covers the active-row count and insert. Unlike a separate
	 * endpoint pre-check, concurrent requests cannot all observe the same final
	 * slot. A null result means the configured site cap has been reached.
	 *
	 * @param string $client_name      Human-readable name.
	 * @param array  $redirect_uris    Validated redirect URIs.
	 * @param string $scope            Space-separated requested scopes.
	 * @param string $software_id      Stable software product identifier.
	 * @param string $software_version Bridge version string.
	 * @param string $registered_ip    IP address of the registering agent.
	 * @return string|null Opaque client_id, or null when the site cap is reached.
	 * @throws OAuthStorageException When locking, counting, or persistence fails.
	 */
	public static function register_with_site_cap(
		string $client_name,
		array  $redirect_uris,
		string $scope,
		string $software_id,
		string $software_version,
		string $registered_ip
	): ?string {
		global $wpdb;

		$lock_name = 'mycelium_oauth_clients_' . substr( hash( 'sha256', self::table() ), 0, 40 );
		try {
			$acquire_query = $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock_name, 2 );
			if ( ! is_string( $acquire_query ) || '1' !== (string) $wpdb->get_var( $acquire_query ) ) {
				throw self::storage_error( 'client_register_cap_lock_acquire' );
			}
		} catch ( OAuthStorageException $e ) {
			throw $e;
		} catch ( \Throwable $e ) {
			throw new OAuthStorageException( 'client_register_cap_lock_acquire', self::last_error(), $e );
		}

		$client_id = null;
		$failure   = null;
		try {
			$active_count = $wpdb->get_var( 'SELECT COUNT(*) FROM `' . self::table() . '` WHERE revoked_at IS NULL' );
			if ( ! is_numeric( $active_count ) ) {
				throw self::storage_error( 'client_register_cap_count' );
			}

			if ( (int) $active_count < self::SITE_CAP ) {
				$client_id = self::register(
					$client_name,
					$redirect_uris,
					$scope,
					$software_id,
					$software_version,
					$registered_ip
				);
			}
		} catch ( \Throwable $e ) {
			$failure = $e;
		}

		try {
			$release_query = $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name );
			$released      = is_string( $release_query ) && '1' === (string) $wpdb->get_var( $release_query );
		} catch ( \Throwable $e ) {
			if ( null === $failure ) {
				$failure = new OAuthStorageException( 'client_register_cap_lock_release', self::last_error(), $e );
			}
			$released = false;
		}

		if ( ! $released && null === $failure ) {
			$failure = self::storage_error( 'client_register_cap_lock_release' );
		}
		if ( ! $released && null !== $client_id ) {
			if ( ! self::compensate_unreturned_registration( $client_id ) ) {
				if ( function_exists( 'oauth_log_boundary' ) ) {
					\oauth_log_boundary( 'boundary.oauth_client_registration_compensation_failed', [
						'client_id' => $client_id,
						'operation' => 'client_register_cap_lock_release',
					] );
				}

				// The row may still be active. Returning its identifier discloses usable
				// credentials instead of orphaning an unknown live client.
				return $client_id;
			}
			$client_id = null;
		}
		if ( $failure instanceof OAuthStorageException ) {
			throw $failure;
		}
		if ( $failure instanceof \Throwable ) {
			throw new OAuthStorageException( 'client_register_cap', self::last_error(), $failure );
		}

		return $client_id;
	}

	/**
	 * Remove a row whose client_id cannot be returned after lock-release failure.
	 *
	 * False means the row may still be active, so the caller must return its ID.
	 */
	private static function compensate_unreturned_registration( string $client_id ): bool {
		global $wpdb;

		try {
			$deleted = $wpdb->delete( self::table(), [ 'client_id' => $client_id ], [ '%s' ] );
		} catch ( \Throwable $e ) {
			return false;
		}

		return false !== $deleted;
	}

	/**
	 * Look up a client by client_id. Returns null if not found or revoked.
	 *
	 * @param string $client_id
	 * @return object|null Row from kl_oauth_clients.
	 * @throws OAuthStorageException When the lookup query fails.
	 */
	public static function find( string $client_id ): ?object {
		global $wpdb;

		try {
			$row = $wpdb->get_row(
				$wpdb->prepare(
					'SELECT * FROM `' . self::table() . '` WHERE client_id = %s AND revoked_at IS NULL',
					$client_id
				)
			);
		} catch ( \Throwable $e ) {
			throw new OAuthStorageException( 'client_find', self::last_error(), $e );
		}
		if ( '' !== self::last_error() ) {
			throw self::storage_error( 'client_find' );
		}

		return $row ?: null;
	}

	/**
	 * Validate that a redirect_uri was registered for this client.
	 *
	 * Loopback URIs match ignoring port (OAuth 2.1 §10.3.3 / RFC 8252 §7.3).
	 * Loopback query strings are compared *normalized* (H-9): same key/value
	 * pairs in any order, with consistent percent-encoding, are treated as
	 * equivalent. Path is still compared strictly — `/callback` and
	 * `/callback/` are distinct because most native HTTP servers route them
	 * to different handlers, and normalising would mask client misconfig.
	 *
	 * Non-loopback URIs require exact string match (H.1.2 — exact-match is
	 * the safer rule for redirect URIs that may carry tokens/codes through
	 * proxies/CDNs/browser cache layers).
	 *
	 * Fragments are rejected on the candidate side (RFC 6749 §3.1.2: "The
	 * endpoint URI MUST NOT include a fragment component."). A registered
	 * URI that itself contains a fragment is also rejected as a non-match,
	 * but the storage side already treats fragments as invalid input via
	 * the registration validator — this is belt-and-suspenders.
	 *
	 * @param object $client   Row from find().
	 * @param string $uri      URI to validate.
	 * @return bool
	 */
	public static function redirect_uri_valid( object $client, string $uri ): bool {
		$registered = json_decode( $client->redirect_uris, true ) ?: [];

		if ( ! $uri ) {
			return false;
		}

		$parsed_candidate = parse_url( $uri );
		if ( ! is_array( $parsed_candidate ) ) {
			return false;
		}

		// RFC 6749 §3.1.2: redirect_uri MUST NOT include a fragment (H-9).
		if ( isset( $parsed_candidate['fragment'] ) ) {
			return false;
		}

		$candidate_host   = $parsed_candidate['host'] ?? '';
		$candidate_scheme = $parsed_candidate['scheme'] ?? '';
		$candidate_path   = $parsed_candidate['path'] ?? '/';
		$candidate_query  = $parsed_candidate['query'] ?? '';
		// parse_url wraps IPv6 literals in brackets: '[::1]' not '::1'.
		$candidate_host_clean = trim( $candidate_host, '[]' );
		$is_loopback          = in_array( $candidate_host_clean, [ '127.0.0.1', '::1' ], true );

		// Non-loopback URIs must use HTTPS (RFC 8252 §8.3).
		// Loopback URIs must use http (not https) with 127.0.0.1 or ::1 (RFC 8252 §7.3).
		if ( ! $is_loopback && $candidate_scheme !== 'https' ) {
			return false;
		}

		foreach ( $registered as $registered_uri ) {
			if ( $is_loopback && $candidate_scheme === 'http' ) {
				// Loopback: match scheme + host + path; ignore port; normalize query (H-9).
				$parsed_reg = parse_url( $registered_uri );
				if ( ! is_array( $parsed_reg ) ) {
					continue;
				}
				if ( isset( $parsed_reg['fragment'] ) ) {
					continue;
				}
				if (
					( $parsed_reg['scheme'] ?? '' ) === $candidate_scheme &&
					( $parsed_reg['host'] ?? '' ) === $candidate_host &&
					( $parsed_reg['path'] ?? '/' ) === $candidate_path &&
					self::query_normalize( $parsed_reg['query'] ?? '' ) === self::query_normalize( $candidate_query )
				) {
					return true;
				}
			} else {
				// Non-loopback: exact match required (H.1.2).
				if ( hash_equals( $registered_uri, $uri ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Normalize a query string for loopback redirect_uri comparison (H-9).
	 *
	 * - parse_str canonicalizes percent-encoding (%20 ↔ + → space) into the
	 *   key/value pairs.
	 * - ksort orders keys deterministically so ?foo=1&bar=2 ≡ ?bar=2&foo=1.
	 * - http_build_query re-encodes with PHP_QUERY_RFC3986 so the canonical
	 *   form is always %20 (never +) for spaces.
	 * - Empty query and missing query both collapse to '' via the upstream
	 *   `?? ''` default.
	 */
	private static function query_normalize( string $query ): string {
		if ( $query === '' ) {
			return '';
		}
		$parts = [];
		parse_str( $query, $parts );
		if ( ! is_array( $parts ) || $parts === [] ) {
			return '';
		}
		ksort( $parts );
		return http_build_query( $parts, '', '&', PHP_QUERY_RFC3986 );
	}

	/**
	 * Revoke a client and cascade-revoke all its tokens.
	 * All four writes happen in a single DB transaction.
	 *
	 * @param string $client_id
	 * @throws OAuthStorageException When any cascade write or transaction boundary fails.
	 */
	public static function revoke( string $client_id ): void {
		global $wpdb;

		if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
			throw self::storage_error( 'client_revoke_begin' );
		}
		try {
			self::require_write( $wpdb->update( $wpdb->prefix . 'kl_oauth_tokens', [ 'revoked' => 1 ], [ 'client_id' => $client_id ], [ '%d' ], [ '%s' ] ), 'client_revoke_access_tokens' );
			self::require_write( $wpdb->update( $wpdb->prefix . 'kl_oauth_refresh_tokens', [ 'revoked' => 1 ], [ 'client_id' => $client_id ], [ '%d' ], [ '%s' ] ), 'client_revoke_refresh_tokens' );
			self::require_write( $wpdb->update( $wpdb->prefix . 'kl_oauth_codes', [ 'used' => 1 ], [ 'client_id' => $client_id ], [ '%d' ], [ '%s' ] ), 'client_revoke_codes' );
			self::require_write( $wpdb->update( self::table(), [ 'revoked_at' => gmdate( 'Y-m-d H:i:s' ) ], [ 'client_id' => $client_id ], [ '%s' ], [ '%s' ] ), 'client_revoke_client' );
			if ( false === $wpdb->query( 'COMMIT' ) ) {
				throw self::storage_error( 'client_revoke_commit' );
			}
		} catch ( \Throwable $e ) {
			if ( false === $wpdb->query( 'ROLLBACK' ) ) {
				throw new OAuthStorageException( 'client_revoke_rollback', self::last_error(), $e );
			}
			if ( $e instanceof OAuthStorageException ) {
				throw $e;
			}
			throw new OAuthStorageException( 'client_revoke', self::last_error(), $e );
		}
	}

	/** Accept zero affected rows as an idempotent success; only false is a DB failure. */
	private static function require_write( int|false $result, string $operation ): void {
		if ( false === $result ) {
			throw self::storage_error( $operation );
		}
	}

	private static function storage_error( string $operation ): OAuthStorageException {
		return new OAuthStorageException( $operation, self::last_error() );
	}

	private static function last_error(): string {
		global $wpdb;
		return isset( $wpdb->last_error ) ? (string) $wpdb->last_error : '';
	}

	/** Count active (non-revoked) clients for a given site. Used for site-level abuse cap. */
	public static function count_active(): int {
		global $wpdb;
		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM `' . self::table() . '` WHERE revoked_at IS NULL' );
	}

	/** Return list of active clients for the Connected Bridges UI. */
	public static function list_active( int $limit = 100, int $offset = 0 ): array {
		global $wpdb;
		return $wpdb->get_results(
			$wpdb->prepare(
				'SELECT client_id, client_name, software_id, software_version, scopes, registered_ip, registered_at, redirect_uris
				 FROM `' . self::table() . '`
				 WHERE revoked_at IS NULL
				 ORDER BY registered_at DESC
				 LIMIT %d OFFSET %d',
				$limit,
				$offset
			)
		) ?: [];
	}
}
