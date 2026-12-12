<?php
/**
 * Store and consume short-lived interactive OAuth return handoffs.
 *
 * Copyright (C) 2026 Wicked Evolutions
 * License: GPL-2.0-or-later
 *
 * @package WickedEvolutions\McpAdapter\Auth\OAuth\Consent
 */

declare( strict_types=1 );

namespace WickedEvolutions\McpAdapter\Auth\OAuth\Consent;

final class ConsentReturn {

	public const SELECTOR_FIELD = 'mcp_oauth_return';
	public const ACTION_FIELD = 'mcp_oauth_return_action';
	public const ACTION_CONTINUE = 'continue';
	public const ACTION_CANCEL = 'cancel';
	public const INTENT = 'intent';
	public const DELIVERY = 'delivery';

	public const TTL_SECONDS = 120;
	public const DELIVERY_TTL_SECONDS = 30;

	private const PREFIX = 'mcp_oauth_return_';
	private const KEY_PURPOSE = 'mycelium-oauth-consent-return-v1';
	private const CIPHER = 'aes-256-gcm';
	private const IV_LENGTH = 12;
	private const TAG_LENGTH = 16;

	/** Require a first-party document navigation and exclude speculative requests. */
	public static function is_first_party_navigation( array $headers, string $method ): bool {
		return $method === ( $headers['REQUEST_METHOD'] ?? null )
			&& 'same-origin' === ( $headers['HTTP_SEC_FETCH_SITE'] ?? null )
			&& 'navigate' === ( $headers['HTTP_SEC_FETCH_MODE'] ?? null )
			&& 'document' === ( $headers['HTTP_SEC_FETCH_DEST'] ?? null )
			&& ! isset( $headers['HTTP_SEC_PURPOSE'] )
			&& ! isset( $headers['HTTP_PURPOSE'] )
			&& ! isset( $headers['HTTP_X_MOZ'] )
			&& ! isset( $headers['HTTP_X_PURPOSE'] );
	}

	/**
	 * Persist an encrypted snapshot and return only its opaque lookup ID.
	 * The ID cannot recover or consume the handoff without the WordPress session.
	 */
	public static function issue( string $phase, array $payload, int $user_id, string $issuer, string $resource ): ?string {
		$selector = bin2hex( random_bytes( 32 ) );
		$key      = self::encryption_key( $phase, $selector, $user_id, $issuer, $resource );
		if ( null === $key || ! function_exists( 'openssl_encrypt' ) ) {
			return null;
		}

		$now = time();
		$ttl = self::DELIVERY === $phase ? self::DELIVERY_TTL_SECONDS : self::TTL_SECONDS;
		$expiry = min( $now + $ttl, $payload['expires_at'] ?? PHP_INT_MAX );
		if ( $expiry <= $now ) {
			return null;
		}

		$payload['expires_at'] = $expiry;
		$plaintext = wp_json_encode( $payload );
		if ( false === $plaintext ) {
			return null;
		}

		$iv  = random_bytes( self::IV_LENGTH );
		$tag = '';
		$ciphertext = openssl_encrypt( $plaintext, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag, '', self::TAG_LENGTH );

		if ( false === $ciphertext || self::TAG_LENGTH !== strlen( $tag ) ) {
			return null;
		}

		return set_transient( self::storage_key( $phase, $selector ), base64_encode( $iv . $tag . $ciphertext ), $expiry - $now )
			? $selector
			: null;
	}

	/**
	 * Recover and atomically consume one pending handoff. A different session,
	 * user or site cannot decrypt the record and does not invalidate it.
	 */
	public static function redeem( string $phase, string $selector, int $user_id, string $issuer, string $resource ): ?array {
		global $wpdb;

		if ( 1 !== preg_match( '/\A[a-f0-9]{64}\z/', $selector ) || ! function_exists( 'openssl_decrypt' ) ) {
			return null;
		}

		$key = self::encryption_key( $phase, $selector, $user_id, $issuer, $resource );
		if ( null === $key || ! isset( $wpdb ) ) {
			return null;
		}

		$storage_key = self::storage_key( $phase, $selector );
		$lock_name   = 'mcp_oauth_return_' . substr( hash( 'sha256', $storage_key ), 0, 40 );

		try {
			$acquire = $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock_name, 1 );
			if ( ! is_string( $acquire ) || '1' !== (string) $wpdb->get_var( $acquire ) ) {
				return null;
			}
		} catch ( \Throwable ) {
			return null;
		}

		try {
			$encoded = get_transient( $storage_key );
			$blob    = is_string( $encoded ) ? base64_decode( $encoded, true ) : false;
			$offset  = self::IV_LENGTH + self::TAG_LENGTH;
			if ( false === $blob || strlen( $blob ) <= $offset ) {
				return null;
			}

			$iv         = substr( $blob, 0, self::IV_LENGTH );
			$tag        = substr( $blob, self::IV_LENGTH, self::TAG_LENGTH );
			$ciphertext = substr( $blob, $offset );
			$plaintext  = openssl_decrypt( $ciphertext, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag );
			$payload    = false === $plaintext ? null : json_decode( $plaintext, true );
			if ( ! is_array( $payload ) || ! is_int( $payload['expires_at'] ?? null ) || $payload['expires_at'] <= time() ) {
				return null;
			}

			// A lock holder must prove that the one-time record was removed.
			return delete_transient( $storage_key ) ? $payload : null;
		} finally {
			try {
				$release = $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name );
				if ( is_string( $release ) ) {
					$wpdb->get_var( $release );
				}
			} catch ( \Throwable ) {
				// Closing the database connection releases any remaining advisory lock.
			}
		}
	}

	private static function storage_key( string $phase, string $selector ): string {
		return self::PREFIX . $phase . '_' . hash( 'sha256', $selector );
	}

	/** Derive separate keys for each WordPress session and site using WP's auth secret. */
	private static function encryption_key( string $phase, string $selector, int $user_id, string $issuer, string $resource ): ?string {
		if ( ! in_array( $phase, array( self::INTENT, self::DELIVERY ), true ) || $user_id <= 0 || ! function_exists( 'wp_get_session_token' )
			|| ! function_exists( 'wp_salt' ) || ! function_exists( 'wp_validate_auth_cookie' )
			|| $user_id !== wp_validate_auth_cookie( '', 'logged_in' ) ) {
			return null;
		}

		$session = wp_get_session_token();
		$salt    = wp_salt( 'auth' );
		if ( ! is_string( $session ) || '' === $session || ! is_string( $salt ) || '' === $salt ) {
			return null;
		}

		$context = wp_json_encode( array( $user_id, get_current_blog_id(), $issuer, $resource, $selector, $session ) );
		return false === $context ? null : hash_hkdf( 'sha256', $salt, 32, self::KEY_PURPOSE . '-' . $phase, $context );
	}
}
