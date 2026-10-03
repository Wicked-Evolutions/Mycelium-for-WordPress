<?php
/**
 * OAuth token endpoint — authorization_code and refresh_token grants.
 *
 * All responses via TokenEndpointResponse helper (H.3.7):
 * Cache-Control: no-store, correct RFC 6749 §5.2 status codes, no CORS.
 *
 * Copyright (C) 2026 Wicked Evolutions
 * License: GPL-2.0-or-later
 *
 * @package WickedEvolutions\McpAdapter\Auth\OAuth\Endpoints
 */

declare( strict_types=1 );

namespace WickedEvolutions\McpAdapter\Auth\OAuth\Endpoints;

use WickedEvolutions\McpAdapter\Auth\OAuth\AuthorizationCodeStore;
use WickedEvolutions\McpAdapter\Auth\OAuth\ClientRegistry;
use WickedEvolutions\McpAdapter\Auth\OAuth\OAuthGrantExpiredException;
use WickedEvolutions\McpAdapter\Auth\OAuth\OAuthStorageException;
use WickedEvolutions\McpAdapter\Auth\OAuth\TokenStore;
use WickedEvolutions\McpAdapter\Auth\OAuth\Consent\PolicyStore;

/**
 * Handles GET and POST /oauth/token.
 */
final class TokenEndpoint {

	/** GET probe — L2 (H.2.6 lesson). */
	public static function handle_get( \WP_REST_Request $request ): \WP_REST_Response {
		return new \WP_REST_Response( [
			'endpoint'    => 'oauth/token',
			'methods'     => [ 'POST' ],
			'grant_types' => [ 'authorization_code', 'refresh_token' ],
		], 200 );
	}

	/** POST — dispatch by grant_type. */
	public static function handle_post( \WP_REST_Request $request ): never {
		$params     = $request->get_params();
		$grant_type = sanitize_text_field( $params['grant_type'] ?? '' );

		match ( $grant_type ) {
			'authorization_code' => self::handle_auth_code( $params ),
			'refresh_token'      => self::handle_refresh( $params ),
			default              => \token_error( 'unsupported_grant_type', 'Only authorization_code and refresh_token are supported.', 400 ),
		};
	}

	/** authorization_code grant. */
	private static function handle_auth_code( array $params ): never {
		$code         = sanitize_text_field( $params['code'] ?? '' );
		$client_id    = sanitize_text_field( $params['client_id'] ?? '' );
		// M-4: do NOT esc_url_raw() the redirect_uri here. The storage path in
		// AuthorizeRequestValidator only trim()s the raw value, so any mutation
		// applied here breaks AuthorizationCodeStore::consume()'s timing-safe
		// hash_equals() compare. Match the storage-side normalisation exactly.
		$raw_redirect = $params['redirect_uri'] ?? '';
		$redirect_uri = is_string( $raw_redirect ) ? trim( $raw_redirect ) : '';
		$code_verifier = $params['code_verifier'] ?? '';

		if ( ! $code || ! $client_id || ! $redirect_uri || ! $code_verifier ) {
			\token_error( 'invalid_request', 'code, client_id, redirect_uri, and code_verifier are required.', 400 );
		}

		// Verify client exists (invalid_client → 401).
		try {
			$client = ClientRegistry::find( $client_id );
		} catch ( OAuthGrantExpiredException ) {
			\token_error( 'invalid_grant', 'Authorization code is invalid, expired, or already used.', 400 );
		} catch ( OAuthStorageException $e ) {
			self::storage_error( $e, $client_id, 'boundary.oauth_token_client_lookup_failed' );
		}
		if ( ! $client ) {
			\token_error( 'invalid_client', 'Client not found or revoked.', 401 );
		}

		// Consume code: verifies PKCE + client_id + redirect_uri bindings (H.1.1).
		try {
			$code_row = AuthorizationCodeStore::consume( $code, $client_id, $redirect_uri, $code_verifier );
		} catch ( OAuthStorageException $e ) {
			self::storage_error( $e, $client_id, 'boundary.oauth_token_code_consume_failed' );
		}
		if ( ! $code_row ) {
			\token_error( 'invalid_grant', 'Authorization code is invalid, expired, or already used.', 400 );
		}
		if ( isset( $code_row->authorization_expires_at ) && null !== $code_row->authorization_expires_at ) {
			$deadline = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', (string) $code_row->authorization_expires_at, new \DateTimeZone( 'UTC' ) );
			$errors = \DateTimeImmutable::getLastErrors();
			if ( false === $deadline || ( is_array( $errors ) && ( 0 !== $errors['warning_count'] || 0 !== $errors['error_count'] ) ) || $deadline->format( 'Y-m-d H:i:s' ) !== (string) $code_row->authorization_expires_at || $deadline->getTimestamp() <= time() ) {
				\token_error( 'invalid_grant', 'Authorization code is invalid, expired, or already used.', 400 );
			}
		}

		// Issue token pair. Carry through any operator-selected role from
		// consent (#88). Silent consent preserves the role from the prior grant.
		$selected_role = isset( $code_row->selected_role ) ? (string) $code_row->selected_role : '';
		$policy = PolicyStore::renewal_policy();
		try {
			$token = TokenStore::issue(
				$client_id,
				(int) $code_row->user_id,
				$code_row->scope,
				$code_row->resource,
				$policy['access_ttl_seconds'],
				$policy['refresh_token_timeout_seconds'],
				null,
				$selected_role,
				isset( $code_row->authorization_expires_at ) ? $code_row->authorization_expires_at : null
			);
		} catch ( OAuthStorageException $e ) {
			\oauth_log_boundary( 'boundary.oauth_token_issue_failed', [
				'client_id' => $client_id,
				'operation' => $e->operation,
			] );
			\token_error( 'server_error', 'The authorization server could not issue the token.', 500 );
		}

		\oauth_log_boundary( 'boundary.oauth_token_issued', [
			'client_id' => $client_id,
			'user_id'   => (int) $code_row->user_id,
		] );

		\token_success( $token );
	}

	/** refresh_token grant. */
	private static function handle_refresh( array $params ): never {
		$refresh_token = $params['refresh_token'] ?? '';
		$client_id     = sanitize_text_field( $params['client_id'] ?? '' );

		if ( ! $refresh_token || ! $client_id ) {
			\token_error( 'invalid_request', 'refresh_token and client_id are required.', 400 );
		}

		try {
			$client = ClientRegistry::find( $client_id );
		} catch ( OAuthStorageException $e ) {
			self::storage_error( $e, $client_id, 'boundary.oauth_token_client_lookup_failed' );
		}
		if ( ! $client ) {
			\token_error( 'invalid_client', 'Client not found or revoked.', 401 );
		}

		try {
			$result = TokenStore::rotate( $refresh_token, $client_id );
		} catch ( OAuthStorageException $e ) {
			\oauth_log_boundary( 'boundary.oauth_token_refresh_failed', [
				'client_id' => $client_id,
				'operation' => $e->operation,
			] );
			\token_error( 'server_error', 'The authorization server could not refresh the token.', 500 );
		}

		if ( $result === null ) {
			\oauth_log_boundary( 'boundary.oauth_token_revoked', [ 'client_id' => $client_id, 'reason' => 'refresh_replay_or_invalid' ] );
			\token_error( 'invalid_grant', 'Refresh token is invalid, expired, or has been revoked.', 400 );
		}

		// Both initial rotation and idempotent retry-within-grace return the
		// same shape — the retry path returns the original plaintext pair from
		// the encrypted replay blob (C-2). No special-case handling needed.
		\oauth_log_boundary( 'boundary.oauth_token_refreshed', [ 'client_id' => $client_id ] );

		\token_success( $result );
	}

	/** Convert persistence failures into an OAuth server error without leaking DB details. */
	private static function storage_error( OAuthStorageException $error, string $client_id, string $event ): never {
		\oauth_log_boundary( $event, [
			'client_id' => $client_id,
			'operation' => $error->operation,
		] );
		\token_error( 'server_error', 'The authorization server is temporarily unavailable.', 500 );
	}
}
