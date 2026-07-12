<?php
/**
 * Server-bound nonce that ties the consent POST to the consent GET render
 * (Appendix H.4.5 — browser-extension threat).
 *
 * The consent screen is rendered with a hidden input containing this nonce.
 * The POST handler MUST verify (a) the nonce was issued by the server, (b)
 * it has not been used already, (c) the submitted scope set is a subset of
 * the rendered scope set the nonce was issued for.
 *
 * Stored as a transient — short-lived (15 minutes) and single-use. The
 * server-side store is the only source of truth; a malicious browser
 * extension can change the visible checkboxes but cannot fabricate an
 * issued-by-server scope set behind them.
 *
 * Copyright (C) 2026 Wicked Evolutions
 * License: GPL-2.0-or-later
 *
 * @package WickedEvolutions\McpAdapter\Auth\OAuth\Consent
 */

declare( strict_types=1 );

namespace WickedEvolutions\McpAdapter\Auth\OAuth\Consent;

/**
 * Issue, redeem, and verify nonces binding the consent GET to the consent POST.
 */
final class RenderedScopeNonce {

	/** Lifetime of an unused nonce (seconds). 15 minutes matches the operator's expected attention window. */
	public const TTL_SECONDS = 900;

	/** Transient key prefix. */
	private const PREFIX = 'mcp_oauth_consent_nonce_';

	/** Advisory-lock key prefix. */
	private const LOCK_PREFIX = 'mcp_oauth_nonce_';

	/** Maximum seconds to wait for another redemption to finish. */
	private const LOCK_TIMEOUT_SECONDS = 1;

	/**
	 * Issue a nonce binding every authorization-relevant value rendered into the form.
	 *
	 * @param string[] $rendered_scopes The exact scope set rendered to the operator.
	 * @param int      $user_id         The currently logged-in user.
	 * @param string   $client_id       The OAuth client_id.
	 * @param string   $redirect_uri    The validated redirect_uri.
	 * @param string   $state           The OAuth state parameter.
	 * @param string   $code_challenge  The PKCE S256 challenge.
	 * @param string   $code_method     The PKCE challenge method.
	 * @param string   $resource        The OAuth resource indicator.
	 * @param string   $response_type   The OAuth response type.
	 * @param string|null $selected_role Final role bound for authorization; null means role-selection stage.
	 * @return string The opaque nonce to embed in the consent form.
	 */
	public static function issue(
		array  $rendered_scopes,
		int    $user_id,
		string $client_id,
		string $redirect_uri,
		string $state,
		string $code_challenge = '',
		string $code_method = 'S256',
		string $resource = '',
		string $response_type = 'code',
		?string $selected_role = null
	): string {
		$nonce = bin2hex( random_bytes( 16 ) );
		$payload = array(
			'rendered_scopes' => array_values( array_unique( array_filter( $rendered_scopes, 'is_string' ) ) ),
			'user_id'         => $user_id,
			'client_id'       => $client_id,
			'redirect_uri'    => $redirect_uri,
			'state_hash'      => hash( 'sha256', $state ),
			'challenge_hash'  => hash( 'sha256', $code_challenge ),
			'code_method'     => $code_method,
			'resource_hash'   => hash( 'sha256', $resource ),
			'response_type'   => $response_type,
			'selected_role'   => $selected_role,
		);
		set_transient( self::PREFIX . $nonce, $payload, self::TTL_SECONDS );
		return $nonce;
	}

	/**
	 * Look up + atomically delete the nonce.
	 *
	 * Returns null if not found, expired, or already redeemed.
	 *
	 * @return array{rendered_scopes:string[],user_id:int,client_id:string,redirect_uri:string,state_hash:string,challenge_hash:string,code_method:string,resource_hash:string,response_type:string,selected_role:?string}|null
	 */
	public static function redeem( string $nonce ): ?array {
		if ( '' === $nonce ) {
			return null;
		}

		$database = self::lock_database();
		if ( null === $database ) {
			return null;
		}

		$lock_name = self::LOCK_PREFIX . substr( hash( 'sha256', $nonce ), 0, 40 );
		if ( ! self::acquire_lock( $database, $lock_name ) ) {
			return null;
		}

		try {
			$key     = self::PREFIX . $nonce;
			$payload = get_transient( $key );
			if ( ! is_array( $payload ) ) {
				return null;
			}

			// Never return a redeemable payload unless its one-time record was removed.
			if ( ! delete_transient( $key ) ) {
				return null;
			}

			return $payload;
		} finally {
			self::release_lock( $database, $lock_name );
		}
	}

	/** Acquire the database advisory lock that serializes redemption. */
	private static function acquire_lock( object $database, string $lock_name ): bool {
		try {
			$query = $database->prepare(
				'SELECT GET_LOCK(%s, %d)',
				$lock_name,
				self::LOCK_TIMEOUT_SECONDS
			);
			if ( ! is_string( $query ) || '' === $query ) {
				return false;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			return '1' === (string) $database->get_var( $query );
		} catch ( \Throwable ) {
			return false;
		}
	}

	/** Release a redemption lock; MySQL also releases it when the connection closes. */
	private static function release_lock( object $database, string $lock_name ): void {
		try {
			$query = $database->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name );
			if ( is_string( $query ) && '' !== $query ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				$database->get_var( $query );
			}
		} catch ( \Throwable ) {
			// The connection closing releases any advisory lock still held.
		}
	}

	/** Return the public wpdb surface needed for advisory locks. */
	private static function lock_database(): ?object {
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
	 * Verify that a redemption matches the request and submitted scopes are a subset of rendered.
	 *
	 * @param array  $payload          Output of {@see redeem()}.
	 * @param int    $user_id          Current request user_id.
	 * @param string $client_id        Current request client_id.
	 * @param string $redirect_uri     Current request redirect_uri.
	 * @param string $state            Current request state.
	 * @param string[] $submitted_scopes Scopes the operator checked on the form.
	 * @param string $code_challenge   Submitted PKCE challenge.
	 * @param string $code_method      Submitted PKCE challenge method.
	 * @param string $resource         Submitted OAuth resource indicator.
	 * @param string $response_type    Submitted OAuth response type.
	 */
	public static function submitted_subset_is_valid(
		array $payload,
		int $user_id,
		string $client_id,
		string $redirect_uri,
		string $state,
		array $submitted_scopes,
		string $code_challenge = '',
		string $code_method = 'S256',
		string $resource = '',
		string $response_type = 'code'
	): bool {
		if ( (int) ( $payload['user_id'] ?? 0 ) !== $user_id ) {
			return false;
		}
		if ( ! hash_equals( (string) ( $payload['client_id'] ?? '' ), $client_id ) ) {
			return false;
		}
		if ( ! hash_equals( (string) ( $payload['redirect_uri'] ?? '' ), $redirect_uri ) ) {
			return false;
		}
		if ( ! hash_equals( (string) ( $payload['state_hash'] ?? '' ), hash( 'sha256', $state ) ) ) {
			return false;
		}
		if ( ! hash_equals( (string) ( $payload['challenge_hash'] ?? '' ), hash( 'sha256', $code_challenge ) ) ) {
			return false;
		}
		if ( ! hash_equals( (string) ( $payload['code_method'] ?? '' ), $code_method ) ) {
			return false;
		}
		if ( ! hash_equals( (string) ( $payload['resource_hash'] ?? '' ), hash( 'sha256', $resource ) ) ) {
			return false;
		}
		if ( ! hash_equals( (string) ( $payload['response_type'] ?? '' ), $response_type ) ) {
			return false;
		}
		$rendered = is_array( $payload['rendered_scopes'] ?? null ) ? $payload['rendered_scopes'] : array();
		foreach ( $submitted_scopes as $scope ) {
			if ( ! in_array( $scope, $rendered, true ) ) {
				return false;
			}
		}
		return true;
	}

	/** True only when the final submitted role exactly matches the server-bound role. */
	public static function submitted_role_is_valid( array $payload, string $submitted_role ): bool {
		$bound_role = $payload['selected_role'] ?? null;
		return is_string( $bound_role )
			&& '' !== $bound_role
			&& hash_equals( $bound_role, $submitted_role );
	}

	/** A null role marks the non-authorizing role-selection stage. */
	public static function requires_role_confirmation( array $payload ): bool {
		return null === ( $payload['selected_role'] ?? null );
	}
}
