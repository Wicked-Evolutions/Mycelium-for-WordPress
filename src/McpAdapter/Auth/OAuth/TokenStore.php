<?php
/**
 * OAuth token storage — access tokens, refresh tokens with family revocation.
 *
 * All tokens stored as SHA-256 hashes. Plaintext only in transit.
 * Refresh token family revocation + 30-second idempotent retry grace (H.2.1).
 *
 * Copyright (C) 2026 Wicked Evolutions
 * License: GPL-2.0-or-later
 *
 * @package WickedEvolutions\McpAdapter\Auth\OAuth
 */

declare( strict_types=1 );

namespace WickedEvolutions\McpAdapter\Auth\OAuth;

use WickedEvolutions\McpAdapter\Auth\OAuth\Consent\PolicyStore;

/**
 * Manages kl_oauth_tokens and kl_oauth_refresh_tokens tables.
 */
final class TokenStore {

	/** Grace window for idempotent refresh retry (seconds). */
	private const ROTATION_GRACE_SECONDS = 30;

	/** Access token TTL default (seconds). */
	public const ACCESS_TTL = 86400;

	/** Refresh token TTL default (seconds, rolling). */
	public const REFRESH_TTL = 7776000;

	/** Largest finite duration that can be represented by the shared JSON/UTC contract. */
	public const MAX_DURATION_SECONDS = 253402300799;

	private static function access_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'kl_oauth_tokens';
	}

	private static function refresh_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'kl_oauth_refresh_tokens';
	}

	/**
	 * Issue a new access + refresh token pair.
	 *
	 * The response always includes `token_type: Bearer` (RFC 6749 §5.1 REQUIRED)
	 * and the granted `scope` as stored (the expanded set, per RFC 6749 §3.3).
	 * Scope is always returned — the stored set is umbrella-expanded so it
	 * always differs from the umbrella strings the client originally requested.
	 *
	 * @param string      $client_id
	 * @param int         $user_id
	 * @param string      $scope         Space-separated scope string (umbrella-expanded).
	 * @param string      $resource      Resource indicator URL.
	 * @param int         $access_ttl    Override access TTL (seconds).
	 * @param int         $refresh_ttl   Override refresh TTL (seconds).
	 * @param string|null $family_id     Existing family ID to inherit (rotation path).
	 *                                   Null generates a fresh family ID (initial issuance).
	 * @param string      $selected_role Role slug the operator chose at consent
	 *                                   (#88). Empty string is retained only for
	 *                                   legacy/internal callers. Persisted on
	 *                                   both access + refresh rows so rotation
	 *                                   inherits it without re-consulting the code.
	 * @return array{access_token: string, token_type: string, refresh_token: string, expires_in: int, scope: string, refresh_token_timeout: int, authorization_expires_in?: int}
	 */
	public static function issue(
		string  $client_id,
		int     $user_id,
		string  $scope,
		string  $resource,
		int     $access_ttl    = self::ACCESS_TTL,
		int     $refresh_ttl   = self::REFRESH_TTL,
		?string $family_id     = null,
		string  $selected_role = '',
		?string $authorization_expires_at = null,
		?string $last_successful_renewal_at = null
	): array {
		self::begin_transaction( 'token_issue_begin' );
		try {
			$pair = self::insert_pair(
				$client_id,
				$user_id,
				$scope,
				$resource,
				$access_ttl,
				$refresh_ttl,
				$family_id,
				$selected_role,
				$authorization_expires_at,
				$last_successful_renewal_at
			);
			self::commit_transaction( 'token_issue_commit' );
		} catch ( \Throwable $e ) {
			self::rollback_and_throw( 'token_issue', $e );
		}

		return self::response_from_persisted_expiries( $pair );
	}

	/**
	 * Insert one access/refresh pair inside an already-open transaction.
	 *
	 * @return array{access_token:string,token_type:string,refresh_token:string,expires_in:int,scope:string,refresh_token_timeout:int,authorization_expires_in?:int}
	 */
	private static function insert_pair(
		string $client_id,
		int $user_id,
		string $scope,
		string $resource,
		int $access_ttl,
		int $refresh_ttl,
		?string $family_id,
		string $selected_role,
		?string $authorization_expires_at,
		?string $last_successful_renewal_at
	): array {
		global $wpdb;

		$access_token  = bin2hex( random_bytes( 32 ) );
		$refresh_token = bin2hex( random_bytes( 32 ) );
		$access_hash   = hash( 'sha256', $access_token );
		$refresh_hash  = hash( 'sha256', $refresh_token );
		$family_id     = $family_id ?? bin2hex( random_bytes( 16 ) );
		$now           = gmdate( 'Y-m-d H:i:s' );

		// Apply operator TTL filters.
		$context = compact( 'client_id', 'user_id', 'resource' ) + [ 'scope' => explode( ' ', $scope ) ];
		$access_ttl  = self::finite_duration( apply_filters( 'abilities_oauth_access_ttl', $access_ttl, $context ), 'access_ttl' );
		$refresh_ttl = self::finite_duration( apply_filters( 'abilities_oauth_refresh_ttl', $refresh_ttl, $context ), 'refresh_ttl' );
		$min_ttl     = self::finite_duration( apply_filters( 'abilities_oauth_min_grant_ttl', 300 ), 'min_grant_ttl' );
		$max_ttl     = self::finite_duration( apply_filters( 'abilities_oauth_max_grant_ttl', 7776000 ), 'max_grant_ttl' );
		if ( $min_ttl > $max_ttl ) {
			throw new \InvalidArgumentException( 'OAuth access token filter bounds are invalid.' );
		}
		$access_ttl = max( $min_ttl, min( $max_ttl, $access_ttl ) );

		$now_unix        = time();
		$access_expires  = self::utc_timestamp_for_duration( $now_unix, $access_ttl );
		$refresh_expires = self::utc_timestamp_for_duration( $now_unix, $refresh_ttl );
		if ( null !== $authorization_expires_at ) {
			$deadline = self::parse_utc_timestamp( $authorization_expires_at );
			if ( null === $deadline || $deadline <= $now_unix ) {
				throw new \InvalidArgumentException( 'Authorization deadline is invalid or expired.' );
			}
			$access_expires  = min( $access_expires, $deadline );
			$refresh_expires = min( $refresh_expires, $deadline );
		}
		$access_expires_at  = gmdate( 'Y-m-d H:i:s', $access_expires );
		$refresh_expires_at = gmdate( 'Y-m-d H:i:s', $refresh_expires );

		$access_inserted = $wpdb->insert(
			self::access_table(),
			[
				'token_hash'    => $access_hash,
				'client_id'     => $client_id,
				'user_id'       => $user_id,
				'scope'         => $scope,
				'resource'      => $resource,
				'selected_role' => $selected_role,
				'authorization_expires_at' => $authorization_expires_at,
				'expires_at'    => $access_expires_at,
				'revoked'       => 0,
				'created_at'    => $now,
			],
			[ '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%d', '%s' ]
		);
		if ( false === $access_inserted ) {
			throw OAuthStorageException::from_wpdb( 'token_issue_access_insert', $wpdb );
		}
		$access_id = (int) $wpdb->insert_id;

		$refresh_inserted = $wpdb->insert(
			self::refresh_table(),
			[
				'token_hash'      => $refresh_hash,
				'access_token_id' => $access_id,
				'client_id'       => $client_id,
				'user_id'         => $user_id,
				'scope'           => $scope,
				'resource'        => $resource,
				'family_id'       => $family_id,
				'selected_role'   => $selected_role,
				'authorization_expires_at' => $authorization_expires_at,
				'last_successful_renewal_at' => $last_successful_renewal_at,
				'expires_at'      => $refresh_expires_at,
				'revoked'         => 0,
				'created_at'      => $now,
			],
			[ '%s', '%d', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s' ]
		);
		if ( false === $refresh_inserted ) {
			throw OAuthStorageException::from_wpdb( 'token_issue_refresh_insert', $wpdb );
		}

		$refresh_seconds = $refresh_expires - $now_unix;
		$access_seconds  = $access_expires - $now_unix;
		$pair = [
			'access_token'  => $access_token,
			'token_type'    => 'Bearer',
			'refresh_token' => $refresh_token,
			'expires_in'    => $access_seconds,
			'scope'         => $scope,
			'refresh_token_timeout' => $refresh_seconds,
		];
		if ( null !== $authorization_expires_at ) {
			$pair['authorization_expires_in'] = self::parse_utc_timestamp( $authorization_expires_at ) - $now_unix;
		}
		$pair['__access_expires_at'] = $access_expires_at;
		$pair['__refresh_expires_at'] = $refresh_expires_at;
		$pair['__authorization_expires_at'] = $authorization_expires_at;
		return $pair;
	}

	/**
	 * Rotate a refresh token. Returns a new access+refresh pair.
	 *
	 * Implements family revocation and idempotent retry grace (H.2.1, C-2):
	 *
	 *   - Within ROTATION_GRACE_SECONDS of a successful rotation, a retry with
	 *     the same old refresh token returns the *same* plaintext pair issued
	 *     at rotation time. The pair is stored encrypted-at-rest under a key
	 *     derived from the old plaintext token (HKDF over AUTH_KEY); only a
	 *     client presenting the original token can decrypt. An atomic conditional
	 *     clear claims the blob before decryption (one-shot delivery).
	 *
	 *   - Outside the grace window, a retry is treated as replay: the entire
	 *     token family is revoked and the blob is wiped.
	 *
	 * @param string $refresh_token Plaintext refresh token.
	 * @param string $client_id     Must match stored client_id.
	 * @return array|null Token pair on success; null triggers invalid_grant.
	 * @throws OAuthStorageException When a rotation read or mutation fails.
	 */
	public static function rotate( string $refresh_token, string $client_id ): ?array {
		global $wpdb;

		$refresh_hash = hash( 'sha256', $refresh_token );

		$row = self::read_row(
			$wpdb->prepare(
				'SELECT * FROM `' . self::refresh_table() . '` WHERE token_hash = %s AND client_id = %s',
				$refresh_hash,
				$client_id
			),
			'token_rotation_lookup'
		);

		if ( ! $row ) {
			return null; // invalid_grant
		}

		if ( $row->revoked && is_null( $row->rotated_to_hash ) ) {
			// Explicitly revoked (not via rotation) — hard invalid_grant.
			return null;
		}

		if ( ! is_null( $row->rotated_at ) ) {
			return self::claim_rotated_replay( $row, $refresh_hash, $refresh_token );
		}

		// Normal rotation path: token is valid, not yet rotated.
		if ( $row->revoked ) {
			return null;
		}

		// Check expiry.
		$now = time();
		$expires = self::parse_utc_timestamp( (string) $row->expires_at );
		$deadline = isset( $row->authorization_expires_at ) && null !== $row->authorization_expires_at
			? self::parse_utc_timestamp( (string) $row->authorization_expires_at )
			: null;
		if ( null === $expires || $expires <= $now || ( isset( $row->authorization_expires_at ) && null === $deadline ) || ( null !== $deadline && $deadline <= $now ) ) {
			return null;
		}

		// Issue new pair — inherit family_id so replay detection covers the full chain (H.2.1),
		// and inherit selected_role so an operator-chosen role downgrade survives token rotation (#88).
		$inherited_role = isset( $row->selected_role ) ? (string) $row->selected_role : '';
		$completed_pair = null;
		self::begin_transaction( 'token_rotation_begin' );
		try {
			$new_pair = self::insert_pair(
				$row->client_id,
				(int) $row->user_id,
				$row->scope,
				$row->resource,
				( $policy = PolicyStore::renewal_policy() )['access_ttl_seconds'],
				$policy['refresh_token_timeout_seconds'],
				$row->family_id,
				$inherited_role,
				isset( $row->authorization_expires_at ) ? $row->authorization_expires_at : null,
				gmdate( 'Y-m-d H:i:s' )
			);
			$new_refresh_hash = hash( 'sha256', $new_pair['refresh_token'] );

			// Encrypt the plaintext pair under a key derived from the *old* refresh
			// token. Stored on the old row so a retry with the same old token can
			// decrypt it within the grace window.
			$encrypted = self::encrypt_replay_blob( $new_pair, $refresh_token );

			// Mark old refresh as rotated (atomic update with condition).
			$updated = $wpdb->update(
				self::refresh_table(),
				[
					'revoked'         => 1,
					'rotated_at'      => gmdate( 'Y-m-d H:i:s' ),
					'rotated_to_hash' => $new_refresh_hash,
					'replay_blob'     => $encrypted['ciphertext'],
					'replay_blob_iv'  => $encrypted['iv'],
				],
				[ 'token_hash' => $refresh_hash, 'revoked' => 0 ],
				[ '%d', '%s', '%s', '%s', '%s' ],
				[ '%s', '%d' ]
			);

			if ( false === $updated ) {
				throw OAuthStorageException::from_wpdb( 'token_rotation_mark_old', $wpdb );
			}
			if ( 1 === $updated ) {
				self::commit_transaction( 'token_rotation_commit' );
				$completed_pair = $new_pair;
			}
		} catch ( \Throwable $e ) {
			self::rollback_and_throw( 'token_rotation', $e );
		}
		if ( null !== $completed_pair ) {
			try {
				return self::response_from_persisted_expiries( $completed_pair );
			} catch ( OAuthGrantExpiredException ) {
				return null;
			}
		}

		// Another request rotated this same row after both requests read it as
		// current. Discard this request's speculative pair, then leave the old
		// transaction snapshot before reading and claiming the winner's blob.
		self::rollback_transaction( 'token_rotation_race_rollback' );
		$winner_row = self::read_row(
			$wpdb->prepare(
				'SELECT * FROM `' . self::refresh_table() . '` WHERE token_hash = %s AND client_id = %s',
				$refresh_hash,
				$client_id
			),
			'token_rotation_race_lookup'
		);

		if ( ! $winner_row || is_null( $winner_row->rotated_at ) ) {
			return null;
		}

		return self::claim_rotated_replay( $winner_row, $refresh_hash, $refresh_token );
	}

	/** Atomically claim and deliver a rotated row's one-shot replay blob. */
	private static function claim_rotated_replay( object $row, string $refresh_hash, string $refresh_token ): ?array {
		global $wpdb;

		$rotated_at_ts = strtotime( (string) $row->rotated_at . ' UTC' );
		if ( false === $rotated_at_ts || time() - $rotated_at_ts > self::ROTATION_GRACE_SECONDS ) {
			self::revoke_family( (string) $row->family_id );
			return null;
		}

		if ( empty( $row->replay_blob ) || empty( $row->replay_blob_iv ) ) {
			return null;
		}

		$pair = self::decrypt_replay_blob( $row, $refresh_token );
		if ( null === $pair ) {
			return null;
		}

		// Validate the persisted replacement before consuming the one-shot blob.
		// A transient metadata read failure must leave the retry recoverable.
		$response = self::replay_response_from_persisted_target( $row, $pair );
		if ( null === $response ) {
			return null;
		}

		$claimed = $wpdb->update(
			self::refresh_table(),
			[ 'replay_blob' => null, 'replay_blob_iv' => null ],
			[
				'token_hash'     => $refresh_hash,
				'replay_blob'    => (string) $row->replay_blob,
				'replay_blob_iv' => (string) $row->replay_blob_iv,
			],
			[ '%s', '%s' ],
			[ '%s', '%s', '%s' ]
		);
		if ( false === $claimed ) {
			throw OAuthStorageException::from_wpdb( 'token_rotation_replay_claim', $wpdb );
		}
		if ( 1 !== $claimed ) {
			return null;
		}

		try {
			return self::response_from_persisted_expiries( $response );
		} catch ( OAuthGrantExpiredException ) {
			return null;
		}
	}

	/**
	 * Serialize a just-committed pair from its persisted UTC expiry snapshot.
	 *
	 * @throws OAuthGrantExpiredException When the fixed deadline passed during
	 *                                    storage and no successful response is safe.
	 */
	private static function response_from_persisted_expiries( array $pair ): array {
		$access = self::parse_utc_timestamp( (string) ( $pair['__access_expires_at'] ?? '' ) );
		$refresh = self::parse_utc_timestamp( (string) ( $pair['__refresh_expires_at'] ?? '' ) );
		$deadline_raw = $pair['__authorization_expires_at'] ?? null;
		$deadline = null === $deadline_raw ? null : self::parse_utc_timestamp( (string) $deadline_raw );
		$now = time();
		if ( null === $access || null === $refresh || $access <= $now || $refresh <= $now || ( null !== $deadline_raw && ( null === $deadline || $deadline <= $now ) ) ) {
			throw new OAuthGrantExpiredException( 'OAuth grant expired while token issuance completed.' );
		}
		$pair['expires_in'] = $access - $now;
		$pair['refresh_token_timeout'] = $refresh - $now;
		if ( null === $deadline ) {
			unset( $pair['authorization_expires_in'] );
		} else {
			$pair['authorization_expires_in'] = $deadline - $now;
		}
		unset( $pair['__access_expires_at'], $pair['__refresh_expires_at'], $pair['__authorization_expires_at'] );
		return $pair;
	}

	/** Recompute replay response expiry metadata from the persisted replacement pair. */
	private static function replay_response_from_persisted_target( object $old_row, array $pair ): ?array {
		global $wpdb;

		if ( empty( $old_row->rotated_to_hash ) || empty( $old_row->client_id ) || empty( $old_row->family_id ) ) {
			return null;
		}
		$target = self::read_row(
			$wpdb->prepare(
				'SELECT r.client_id, r.family_id, r.revoked AS refresh_revoked, r.expires_at AS refresh_expires_at, r.authorization_expires_at AS refresh_authorization_expires_at, a.revoked AS access_revoked, a.expires_at AS access_expires_at, a.authorization_expires_at AS access_authorization_expires_at FROM `' . self::refresh_table() . '` r INNER JOIN `' . self::access_table() . '` a ON a.id = r.access_token_id WHERE r.token_hash = %s AND r.client_id = %s AND r.family_id = %s',
				(string) $old_row->rotated_to_hash,
				(string) $old_row->client_id,
				(string) $old_row->family_id
			),
			'token_rotation_replay_target'
		);
		if ( ! $target || ! empty( $target->refresh_revoked ) || ! empty( $target->access_revoked ) ) {
			return null;
		}
		$now = time();
		$access_expires = self::parse_utc_timestamp( (string) ( $target->access_expires_at ?? '' ) );
		$refresh_expires = self::parse_utc_timestamp( (string) ( $target->refresh_expires_at ?? '' ) );
		if ( null === $access_expires || null === $refresh_expires || $access_expires <= $now || $refresh_expires <= $now ) {
			return null;
		}
		$access_deadline = $target->access_authorization_expires_at ?? null;
		$refresh_deadline = $target->refresh_authorization_expires_at ?? null;
		if ( $access_deadline !== $refresh_deadline ) {
			return null;
		}
		$deadline = null;
		if ( null !== $access_deadline ) {
			$deadline = self::parse_utc_timestamp( (string) $access_deadline );
			if ( null === $deadline || $deadline <= $now || $access_expires > $deadline || $refresh_expires > $deadline ) {
				return null;
			}
		}

		$pair['expires_in'] = $access_expires - $now;
		$pair['refresh_token_timeout'] = $refresh_expires - $now;
		if ( null === $deadline ) {
			unset( $pair['authorization_expires_in'] );
		} else {
			$pair['authorization_expires_in'] = $deadline - $now;
		}
		$pair['__access_expires_at'] = (string) $target->access_expires_at;
		$pair['__refresh_expires_at'] = (string) $target->refresh_expires_at;
		$pair['__authorization_expires_at'] = null === $access_deadline ? null : (string) $access_deadline;
		return $pair;
	}

	/** Validate a filtered duration before it can affect persisted expiry. */
	private static function finite_duration( mixed $value, string $name ): int {
		if ( ! is_int( $value ) && ! ( is_string( $value ) && preg_match( '/^[1-9][0-9]*$/', $value ) ) ) {
			throw new \InvalidArgumentException( sprintf( 'OAuth %s must be a positive finite integer.', $name ) );
		}
		$value = (int) $value;
		if ( $value < 1 || $value > self::MAX_DURATION_SECONDS ) {
			throw new \InvalidArgumentException( sprintf( 'OAuth %s is outside the supported duration range.', $name ) );
		}
		return $value;
	}

	/** Return a checked UTC timestamp; PHP must never emit a value beyond year 9999. */
	private static function utc_timestamp_for_duration( int $now, int $duration ): int {
		if ( $now < 0 || $duration > self::MAX_DURATION_SECONDS - $now ) {
			throw new \InvalidArgumentException( 'OAuth expiry cannot be represented safely.' );
		}
		return $now + $duration;
	}

	/** Strictly parse a persisted UTC DATETIME or return null. */
	private static function parse_utc_timestamp( string $value ): ?int {
		$date = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $value, new \DateTimeZone( 'UTC' ) );
		$errors = \DateTimeImmutable::getLastErrors();
		if ( false === $date || ( is_array( $errors ) && ( 0 !== $errors['warning_count'] || 0 !== $errors['error_count'] ) ) || $date->format( 'Y-m-d H:i:s' ) !== $value ) {
			return null;
		}
		$timestamp = $date->getTimestamp();
		return $timestamp >= 0 && $timestamp <= self::MAX_DURATION_SECONDS ? $timestamp : null;
	}

	/**
	 * Derive a 32-byte AES-256-GCM key from the old refresh token's plaintext.
	 *
	 * HKDF-SHA256 binds the key to (a) the plaintext of the old refresh token
	 * — supplied by the retrying client — and (b) AUTH_KEY, which is private to
	 * the WP installation. A DB exfiltrator without the original plaintext
	 * cannot decrypt the blob; the original plaintext is never persisted.
	 *
	 * If AUTH_KEY is not defined (e.g. test environment), an empty salt is used.
	 * The token plaintext alone still provides 256 bits of secret input.
	 */
	private static function replay_blob_key( string $old_refresh_plaintext ): string {
		$salt = defined( 'AUTH_KEY' ) ? (string) AUTH_KEY : '';
		return hash_hkdf( 'sha256', $old_refresh_plaintext, 32, 'oauth-replay-blob', $salt );
	}

	/**
	 * Encrypt the new token pair for grace-window replay.
	 *
	 * @param array  $pair                  The pair returned by issue().
	 * @param string $old_refresh_plaintext Used to derive the encryption key.
	 * @return array{ciphertext: string, iv: string}
	 */
	private static function encrypt_replay_blob( array $pair, string $old_refresh_plaintext ): array {
		$plaintext = json_encode( [
			'access_token'  => $pair['access_token'],
			'token_type'    => $pair['token_type'],
			'refresh_token' => $pair['refresh_token'],
			'expires_in'    => $pair['expires_in'],
			'scope'         => $pair['scope'],
		] );
		$key = self::replay_blob_key( $old_refresh_plaintext );
		$iv  = random_bytes( 12 );
		$tag = '';
		$ct  = openssl_encrypt( $plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag );
		// ciphertext is stored as ciphertext || tag; iv stored as hex.
		return [
			'ciphertext' => $ct . $tag,
			'iv'         => bin2hex( $iv ),
		];
	}

	/**
	 * Decrypt a stored replay blob using the supplied old refresh token plaintext.
	 *
	 * Returns the original token-pair array shape, or null if the blob is missing,
	 * malformed, or the supplied plaintext does not derive the correct key.
	 */
	private static function decrypt_replay_blob( object $row, string $old_refresh_plaintext ): ?array {
		if ( empty( $row->replay_blob ) || empty( $row->replay_blob_iv ) ) {
			return null;
		}
		$blob = (string) $row->replay_blob;
		if ( strlen( $blob ) < 16 ) {
			return null;
		}
		$tag = substr( $blob, -16 );
		$ct  = substr( $blob, 0, -16 );
		$iv  = @hex2bin( (string) $row->replay_blob_iv );
		if ( $iv === false || strlen( $iv ) !== 12 ) {
			return null;
		}
		$key = self::replay_blob_key( $old_refresh_plaintext );
		$pt  = openssl_decrypt( $ct, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag );
		if ( $pt === false ) {
			return null;
		}
		$decoded = json_decode( $pt, true );
		if ( ! is_array( $decoded ) || ! isset( $decoded['access_token'], $decoded['refresh_token'] ) ) {
			return null;
		}
		return $decoded;
	}

	/**
	 * Look up a bearer access token. Returns the DB row or null.
	 * MUST NOT be object-cached (H.1.2, H.2.7) — revocation is zero-latency.
	 *
	 * @param string $bearer_token Plaintext bearer token from Authorization header.
	 * @return object|null
	 * @throws OAuthStorageException When the direct lookup query fails.
	 */
	public static function lookup_access_token( string $bearer_token ): ?object {
		global $wpdb;

		$hash = hash( 'sha256', $bearer_token );

		// Direct DB query — intentionally bypasses object cache.
		// Cached stale "token is valid" answers are a security issue.
		$row = self::read_row(
			$wpdb->prepare(
				'SELECT * FROM `' . self::access_table() . '` WHERE token_hash = %s',
				$hash
			),
			'token_access_lookup'
		);

		return $row;
	}

	/**
	 * Read a live grant binding for an already authenticated user. This does
	 * not authenticate a browser or expose any bearer token or token hash.
	 * The caller must enforce the resource, scope and selected role.
	 */
	public static function lookup_active_access_grant( int $token_id, int $user_id ): ?object {
		global $wpdb;

		if ( $token_id < 1 || $user_id < 1 ) {
			return null;
		}
		$suppressed = $wpdb->suppress_errors( true );
		try {
			return self::read_row(
				$wpdb->prepare(
					'SELECT client_id, resource, selected_role, scope, created_at FROM %i WHERE id = %d AND user_id = %d AND revoked = 0 AND expires_at > UTC_TIMESTAMP() AND ( authorization_expires_at IS NULL OR authorization_expires_at > UTC_TIMESTAMP() )',
					self::access_table(),
					$token_id,
					$user_id
				),
				'token_access_grant_lookup'
			);
		} finally {
			$wpdb->suppress_errors( $suppressed );
		}
	}

	/**
	 * Look up basic metadata (client_id, family_id, type) for a plaintext token.
	 *
	 * Returns an object with:
	 *   - client_id  string
	 *   - family_id  string|null  (null for access tokens)
	 *   - type       'access'|'refresh'
	 *
	 * Returns null when the token is not found in either table. Used by
	 * RevokeEndpoint to verify client ownership before revoking (H-2, RFC 7009 §2.1).
	 */
	public static function find_token_meta( string $token ): ?object {
		global $wpdb;
		$hash = hash( 'sha256', $token );

		$row = self::read_row(
			$wpdb->prepare(
				'SELECT client_id, NULL AS family_id, \'access\' AS type FROM `' . self::access_table() . '` WHERE token_hash = %s',
				$hash
			),
			'token_meta_access_lookup'
		);
		if ( $row ) {
			return $row;
		}

		$row = self::read_row(
			$wpdb->prepare(
				'SELECT client_id, family_id, \'refresh\' AS type FROM `' . self::refresh_table() . '` WHERE token_hash = %s',
				$hash
			),
			'token_meta_refresh_lookup'
		);
		return $row ?: null;
	}

	/**
	 * Revoke an access or refresh token by plaintext value.
	 *
	 * For refresh tokens, also cascades to revoke the entire family (H-2):
	 * revoking a refresh token must invalidate all access tokens in the family
	 * so the client cannot obtain new access tokens by replaying sibling refreshes.
	 *
	 * Idempotent — always returns true per RFC 7009.
	 */
	public static function revoke_by_plaintext( string $token ): void {
		global $wpdb;
		$hash = hash( 'sha256', $token );

		// Cascade: if this is a refresh token, revoke the whole family.
		$refresh_row = self::read_row(
			$wpdb->prepare(
				'SELECT family_id FROM `' . self::refresh_table() . '` WHERE token_hash = %s',
				$hash
			),
			'token_revoke_refresh_lookup'
		);
		if ( $refresh_row && isset( $refresh_row->family_id ) ) {
			self::revoke_family( (string) $refresh_row->family_id );
			return;
		}

		// For access tokens: revoke the access token and its paired refresh token(s).
		$access_row = self::read_row(
			$wpdb->prepare(
				'SELECT id FROM `' . self::access_table() . '` WHERE token_hash = %s',
				$hash
			),
			'token_revoke_access_lookup'
		);
		self::begin_transaction( 'token_revoke_begin' );
		try {
			$access_updated = $wpdb->update( self::access_table(), [ 'revoked' => 1 ], [ 'token_hash' => $hash ], [ '%d' ], [ '%s' ] );
			if ( false === $access_updated ) {
				throw OAuthStorageException::from_wpdb( 'token_revoke_access', $wpdb );
			}
			if ( $access_row && isset( $access_row->id ) ) {
				$refresh_updated = $wpdb->update( self::refresh_table(), [ 'revoked' => 1 ], [ 'access_token_id' => (int) $access_row->id ], [ '%d' ], [ '%d' ] );
				if ( false === $refresh_updated ) {
					throw OAuthStorageException::from_wpdb( 'token_revoke_paired_refresh', $wpdb );
				}
			}
			self::commit_transaction( 'token_revoke_commit' );
		} catch ( \Throwable $e ) {
			self::rollback_and_throw( 'token_revoke', $e );
		}
	}

	/**
	 * Revoke all tokens in a refresh token family (H.2.1 — replay detection).
	 */
	public static function revoke_family( string $family_id ): void {
		global $wpdb;

		self::begin_transaction( 'token_family_revoke_begin' );
		try {
			$refresh_updated = $wpdb->query(
				$wpdb->prepare(
					'UPDATE `' . self::refresh_table() . '` SET revoked = 1 WHERE family_id = %s',
					$family_id
				)
			);
			if ( false === $refresh_updated ) {
				throw OAuthStorageException::from_wpdb( 'token_family_revoke_refresh', $wpdb );
			}
			// Revoke access tokens linked to this family's refresh tokens.
			$access_updated = $wpdb->query(
				$wpdb->prepare(
					'UPDATE `' . self::access_table() . '` t
					 JOIN `' . self::refresh_table() . '` r ON r.access_token_id = t.id
					 SET t.revoked = 1
					 WHERE r.family_id = %s',
					$family_id
				)
			);
			if ( false === $access_updated ) {
				throw OAuthStorageException::from_wpdb( 'token_family_revoke_access', $wpdb );
			}
			self::commit_transaction( 'token_family_revoke_commit' );
		} catch ( \Throwable $e ) {
			self::rollback_and_throw( 'token_family_revoke', $e );
		}
	}

	/** Read one row while preserving the distinction between no match and query failure. */
	private static function read_row( string $query, string $operation ): ?object {
		global $wpdb;

		try {
			$row = $wpdb->get_row( $query );
		} catch ( \Throwable $e ) {
			throw OAuthStorageException::from_wpdb( $operation, $wpdb, $e );
		}

		if ( isset( $wpdb->last_error ) && '' !== (string) $wpdb->last_error ) {
			throw OAuthStorageException::from_wpdb( $operation, $wpdb );
		}

		return $row ?: null;
	}

	/** Begin a transaction and reject WordPress's `false` DB failure sentinel. */
	private static function begin_transaction( string $operation ): void {
		global $wpdb;
		if ( false === $wpdb->query( 'START TRANSACTION' ) ) {
			throw OAuthStorageException::from_wpdb( $operation, $wpdb );
		}
	}

	/** Commit a transaction and reject WordPress's `false` DB failure sentinel. */
	private static function commit_transaction( string $operation ): void {
		global $wpdb;
		if ( false === $wpdb->query( 'COMMIT' ) ) {
			throw OAuthStorageException::from_wpdb( $operation, $wpdb );
		}
	}

	/** Roll back a transaction and reject WordPress's `false` DB failure sentinel. */
	private static function rollback_transaction( string $operation ): void {
		global $wpdb;
		if ( false === $wpdb->query( 'ROLLBACK' ) ) {
			throw OAuthStorageException::from_wpdb( $operation, $wpdb );
		}
	}

	/** Roll back and normalize any throwable to the OAuth storage error type. */
	private static function rollback_and_throw( string $operation, \Throwable $cause ): never {
		global $wpdb;
		if ( false === $wpdb->query( 'ROLLBACK' ) ) {
			throw OAuthStorageException::from_wpdb( $operation . '_rollback', $wpdb, $cause );
		}
		throw $cause instanceof OAuthStorageException
			? $cause
			: OAuthStorageException::from_wpdb( $operation, $wpdb, $cause );
	}

	// ─── L-2: deferred last_used_at write ────────────────────────────────────────
	//
	// Per-request buffer of token_hash → last_used_at timestamp. `touch()` no
	// longer issues a synchronous UPDATE; it stamps the buffer and registers a
	// shutdown flush on first use. At request shutdown, distinct token_hashes
	// are flushed with one UPDATE each. Effects:
	//   - N `touch()` calls for the same token in one request → 1 UPDATE.
	//   - Write happens after the response is sent (off the critical path).
	//   - PHP's shared-nothing per-request lifecycle resets the buffer between
	//     requests, so cross-request batching is not attempted here. Operator
	//     scale that justifies cross-request batching (transient + cron flush,
	//     issue body's Option A) can be added later without changing the
	//     `touch()` API.

	/** @var array<string, string> token_hash => Y-m-d H:i:s */
	private static array $pending_touches = array();

	/** Whether shutdown flush has been registered for this request. */
	private static bool $touch_flush_registered = false;

	/**
	 * Mark a token as used. Fire-and-forget — no error handling needed.
	 *
	 * Coalesces multiple calls for the same token within one request into a
	 * single UPDATE deferred to request shutdown (L-2 audit, 2026-04-27).
	 * Cuts the redundant-write multiplier and moves the write off the
	 * response critical path. Empty token_hash is a no-op.
	 */
	public static function touch( string $token_hash ): void {
		if ( '' === $token_hash ) {
			return;
		}

		self::$pending_touches[ $token_hash ] = gmdate( 'Y-m-d H:i:s' );

		if ( ! self::$touch_flush_registered && function_exists( 'register_shutdown_function' ) ) {
			register_shutdown_function( array( self::class, 'flush_pending_touches' ) );
			self::$touch_flush_registered = true;
		}
	}

	/**
	 * Flush buffered last_used_at writes to the DB.
	 *
	 * Invoked by `register_shutdown_function` at request shutdown. Public so
	 * tests can drive flushes deterministically; production callers should
	 * not invoke it directly.
	 */
	public static function flush_pending_touches(): void {
		if ( empty( self::$pending_touches ) ) {
			return;
		}
		global $wpdb;

		$pending               = self::$pending_touches;
		self::$pending_touches = array();

		foreach ( $pending as $token_hash => $stamp ) {
			$wpdb->update(
				self::access_table(),
				array( 'last_used_at' => $stamp ),
				array( 'token_hash' => $token_hash ),
				array( '%s' ),
				array( '%s' )
			);
		}
	}

	/**
	 * Reset the per-request touch buffer + shutdown registration flag.
	 *
	 * Test hook only — phpunit runs many tests in one process and statics
	 * persist across tests. Production code must not call this.
	 */
	public static function reset_pending_touches_for_tests(): void {
		self::$pending_touches        = array();
		self::$touch_flush_registered = false;
	}
}
