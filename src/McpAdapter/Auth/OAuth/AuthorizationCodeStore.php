<?php
/**
 * Authorization code storage — short-lived, single-use codes with PKCE.
 *
 * Copyright (C) 2026 Wicked Evolutions
 * License: GPL-2.0-or-later
 *
 * @package WickedEvolutions\McpAdapter\Auth\OAuth
 */

declare( strict_types=1 );

namespace WickedEvolutions\McpAdapter\Auth\OAuth;

/**
 * Manages kl_oauth_codes table.
 */
final class AuthorizationCodeStore {

	private static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'kl_oauth_codes';
	}

	/**
	 * Store a new authorization code.
	 *
	 * Returns true on successful insert, false on failure. Failures include
	 * the (vanishingly improbable) code_hash UNIQUE-key collision and any
	 * other DB-side error reported by `wpdb->insert`. On failure a
	 * `boundary.oauth_code_insert_failed` event is emitted with the
	 * client_id and `wpdb->last_error` so operators have a log signal
	 * instead of a silent invalid_grant downstream (M-9).
	 *
	 * Callers MUST check the return value and abort the authorize flow
	 * before redirecting with a code the bridge can't redeem.
	 *
	 * @param string $code_hash          SHA-256 hash of the plaintext code.
	 * @param string $client_id
	 * @param int    $user_id
	 * @param string $redirect_uri       Exact URI to bind for token exchange.
	 * @param string $scope              Space-separated scope string.
	 * @param string $resource           Resource indicator URL.
	 * @param string $code_challenge     PKCE S256 challenge.
	 * @param int    $ttl_seconds        Default 600 (10 minutes).
	 * @param string $selected_role      Role slug the operator chose at consent
	 *                                   (#88). Empty string = no downgrade
	 *                                   (single-role op or auto-approve path).
	 * @return bool True on success, false if the insert was rejected by the DB.
	 */
	public static function store(
		string $code_hash,
		string $client_id,
		int    $user_id,
		string $redirect_uri,
		string $scope,
		string $resource,
		string $code_challenge,
		int    $ttl_seconds = 600,
		string $selected_role = '',
		?string $authorization_expires_at = null
	): bool {
		global $wpdb;

		$inserted = $wpdb->insert(
			self::table(),
			[
				'code_hash'            => $code_hash,
				'client_id'            => $client_id,
				'user_id'              => $user_id,
				'redirect_uri'         => $redirect_uri,
				'scope'                => $scope,
				'resource'             => $resource,
				'code_challenge'       => $code_challenge,
				'code_challenge_method'=> 'S256',
				'selected_role'        => $selected_role,
				'authorization_expires_at' => $authorization_expires_at,
				'expires_at'           => gmdate( 'Y-m-d H:i:s', time() + $ttl_seconds ),
				'used'                 => 0,
				'created_at'           => gmdate( 'Y-m-d H:i:s' ),
			],
			[ '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s' ]
		);

		if ( false === $inserted ) {
			\oauth_log_boundary( 'boundary.oauth_code_insert_failed', [
				'client_id'  => $client_id,
				'wpdb_error' => isset( $wpdb->last_error ) ? (string) $wpdb->last_error : '',
			] );
			return false;
		}

		return true;
	}

	/**
	 * Consume an authorization code atomically.
	 *
	 * Verifies: not expired, not used, client_id matches, redirect_uri matches, PKCE S256.
	 * Uses UPDATE...WHERE used=0 for atomic single-use enforcement.
	 *
	 * @param string $code          Plaintext authorization code.
	 * @param string $client_id     Must match stored client_id.
	 * @param string $redirect_uri  Must match stored redirect_uri exactly.
	 * @param string $code_verifier PKCE verifier.
	 * @return object|null Code row on success, null on any verification failure.
	 * @throws OAuthStorageException When the lookup or consume update fails.
	 */
	public static function consume(
		string $code,
		string $client_id,
		string $redirect_uri,
		string $code_verifier
	): ?object {
		global $wpdb;

		$code_hash = hash( 'sha256', $code );

		// Fetch the code row first (read; no write yet).
		try {
			$row = $wpdb->get_row(
				$wpdb->prepare(
					'SELECT * FROM `' . self::table() . '`
					 WHERE code_hash = %s
					   AND used = 0
					   AND expires_at > UTC_TIMESTAMP()',
					$code_hash
				)
			);
		} catch ( \Throwable $e ) {
			throw OAuthStorageException::from_wpdb( 'authorization_code_consume_lookup', $wpdb, $e );
		}
		if ( isset( $wpdb->last_error ) && '' !== (string) $wpdb->last_error ) {
			throw OAuthStorageException::from_wpdb( 'authorization_code_consume_lookup', $wpdb );
		}

		if ( ! $row ) {
			return null; // Not found, expired, or already used.
		}

		// client_id binding (H.1.1) — timing-safe.
		if ( ! hash_equals( $row->client_id, $client_id ) ) {
			return null;
		}

		// redirect_uri binding (H.1.1) — timing-safe.
		if ( ! hash_equals( $row->redirect_uri, $redirect_uri ) ) {
			return null;
		}

		// PKCE S256 verification (Appendix D.1 — lifted verbatim from StifLi).
		$computed_challenge = rtrim( strtr( base64_encode( hash( 'sha256', $code_verifier, true ) ), '+/', '-_' ), '=' );
		if ( ! hash_equals( $row->code_challenge, $computed_challenge ) ) {
			return null;
		}

		// Atomic mark-as-used: UPDATE...WHERE used=0. rows_affected = 0 means a race lost.
		$rows_affected = $wpdb->update(
			self::table(),
			[ 'used' => 1 ],
			[ 'code_hash' => $code_hash, 'used' => 0 ],
			[ '%d' ],
			[ '%s', '%d' ]
		);

		if ( false === $rows_affected ) {
			throw OAuthStorageException::from_wpdb( 'authorization_code_consume_update', $wpdb );
		}
		if ( 0 === $rows_affected ) {
			return null; // Race lost.
		}

		return $row;
	}

	/**
	 * Compute a PKCE S256 challenge from a plaintext verifier.
	 * Used by tests; production bridge does this client-side.
	 */
	public static function compute_challenge( string $verifier ): string {
		return rtrim( strtr( base64_encode( hash( 'sha256', $verifier, true ) ), '+/', '-_' ), '=' );
	}
}
