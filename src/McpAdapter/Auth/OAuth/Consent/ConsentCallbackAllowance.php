<?php
/**
 * Site-local, short-lived CSP allowance for one registered OAuth callback.
 *
 * Copyright (C) 2026 Wicked Evolutions
 * License: GPL-2.0-or-later
 *
 * @package WickedEvolutions\McpAdapter
 */

declare( strict_types=1 );

namespace WickedEvolutions\McpAdapter\Auth\OAuth\Consent;

final class ConsentCallbackAllowance {

	private const WINDOW_SECONDS = 480;
	private const TRANSIENT_PREFIX = 'mycelium_oauth_consent_hop_';

	/** Identify the exact site, client and registered URI without exposing the URI. */
	public static function binding( string $client_id, string $redirect_uri ): ?string {
		if ( '' === $client_id || null === self::eligible_callback_origin( $redirect_uri ) ) {
			return null;
		}

		return hash_hmac( 'sha256', get_current_blog_id() . "\0" . $client_id . "\0" . $redirect_uri, wp_salt( 'nonce' ) );
	}

	/** Display only a short fingerprint. Use the complete digest for all checks. */
	public static function fingerprint( string $binding ): string {
		return substr( $binding, 0, 16 );
	}

	/** Get the allowance for the exact consent user if the site membership still exists. */
	public static function origin_for_user( string $binding, string $callback_origin, int $user_id ): ?string {
		if ( $user_id <= 0 || $user_id !== get_current_user_id() ) {
			return null;
		}

		$allowance = self::active( $binding, $callback_origin );
		return null !== $allowance && $user_id === $allowance['user_id'] && self::is_site_member( $user_id )
			? $allowance['origin']
			: null;
	}

	/** @return array{origin:string,user_id:int,expires_at:int,id:string}|null */
	public static function active( string $binding, string $callback_origin ): ?array {
		$allowance = get_transient( self::TRANSIENT_PREFIX . $binding );
		$now = time();
		if ( ! is_array( $allowance )
			|| ! is_string( $allowance['origin'] ?? null )
			|| ! is_int( $allowance['user_id'] ?? null )
			|| $allowance['user_id'] <= 0
			|| ! is_int( $allowance['expires_at'] ?? null )
			|| ! is_string( $allowance['id'] ?? null )
			|| 1 !== preg_match( '/\A[a-f0-9]{32}\z/', $allowance['id'] )
			|| $allowance['expires_at'] <= $now
			|| $allowance['expires_at'] > $now + self::WINDOW_SECONDS
			|| $allowance['origin'] !== self::validate_extra_origin( $allowance['origin'], $callback_origin )
		) {
			return null;
		}

		return $allowance;
	}

	/** Store one allowance only. Concurrent admins must review the first saved allowance. */
	public static function save( string $binding, string $callback_origin, string $extra_origin, int $user_id ): bool {
		$origin = self::validate_extra_origin( $extra_origin, $callback_origin );
		if ( null === $origin ) {
			return false;
		}

		return self::with_lock( $binding, static function () use ( $binding, $callback_origin, $origin, $user_id ): bool {
			if ( ! self::is_site_member( $user_id ) || null !== self::active( $binding, $callback_origin ) ) {
				return false;
			}

			$allowance = array(
				'origin'     => $origin,
				'user_id'    => $user_id,
				'expires_at' => time() + self::WINDOW_SECONDS,
				'id'         => bin2hex( random_bytes( 16 ) ),
			);
			return set_transient( self::TRANSIENT_PREFIX . $binding, $allowance, self::WINDOW_SECONDS )
				&& $allowance === self::active( $binding, $callback_origin );
		} );
	}

	/** Remove only the allowance that the operator actually reviewed. */
	public static function remove( string $binding, string $callback_origin, string $allowance_id ): bool {
		return self::with_lock( $binding, static function () use ( $binding, $callback_origin, $allowance_id ): bool {
			$allowance = self::active( $binding, $callback_origin );
			$key = self::TRANSIENT_PREFIX . $binding;
			return null !== $allowance && hash_equals( $allowance['id'], $allowance_id )
				&& delete_transient( $key ) && false === get_transient( $key );
		} );
	}

	/** Serialize changes to one binding. Consent renders only read the transient. */
	private static function with_lock( string $binding, callable $update ): bool {
		global $wpdb;

		$lock_name = 'mcp_oauth_callback_' . substr( $binding, 0, 40 );
		try {
			$query = $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $lock_name, 1 );
			if ( ! is_string( $query ) || '1' !== (string) $wpdb->get_var( $query ) ) {
				return false;
			}
		} catch ( \Throwable ) {
			return false;
		}

		try {
			return $update();
		} catch ( \Throwable ) {
			return false;
		} finally {
			try {
				$query = $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock_name );
				if ( is_string( $query ) ) {
					$wpdb->get_var( $query );
				}
			} catch ( \Throwable ) {
				// The connection releases the lock when it closes.
			}
		}
	}

	private static function is_site_member( int $user_id ): bool {
		return $user_id > 0 && get_userdata( $user_id ) && is_user_member_of_blog( $user_id, get_current_blog_id() );
	}

	/** Allow only an unambiguous HTTPS authority on the registered callback. */
	public static function eligible_callback_origin( string $redirect_uri ): ?string {
		if ( 1 !== preg_match( '~\A(https://[^/?#]+)~', $redirect_uri, $matches ) || str_contains( $redirect_uri, "\\" ) ) {
			return null;
		}
		$origin = self::origin_for_csp( $redirect_uri );
		if ( null === $origin || null === self::validate_https_origin( $matches[1] ) ) {
			return null;
		}

		return $origin;
	}

	/** Validate one bare HTTPS origin, independent of the client-controlled URI. */
	private static function validate_extra_origin( string $extra, string $callback_origin ): ?string {
		$origin = self::validate_https_origin( $extra );
		if ( null === $origin || preg_replace( '/:443\z/', '', $origin ) === preg_replace( '/:443\z/', '', $callback_origin ) ) {
			return null;
		}

		return $origin;
	}

	private static function validate_https_origin( string $extra ): ?string {
		if ( 1 !== preg_match( '~\Ahttps://([a-z0-9.-]+)(?::[1-9][0-9]{0,4})?\z~i', $extra, $matches ) ) {
			return null;
		}

		// Reject ambiguous browser interpretations of hostnames and IPv4 literals.
		$host = strtolower( $matches[1] );
		$is_ipv4 = filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 );
		if ( 'localhost' === $host || str_ends_with( $host, '.localhost' ) || str_ends_with( $host, '.' )
			|| ( $is_ipv4 && str_starts_with( $host, '127.' ) ) || '0.0.0.0' === $host
			|| ( ! $is_ipv4 && 1 === preg_match( '~(?:^|\.)(?:[0-9]+|0x[0-9a-f]*)\z~i', $host ) )
		) {
			return null;
		}

		return self::origin_for_csp( $extra );
	}

	/**
	 * Serialize an already validated redirect URI into one exact CSP origin.
	 *
	 * @return string|null Null makes the caller retain the self-only policy.
	 */
	public static function origin_for_csp( string $redirect_uri ): ?string {
		if ( '' === $redirect_uri || 1 === preg_match( '/[\\x00-\\x20\\x7f]/', $redirect_uri ) ) {
			return null;
		}

		$parts = parse_url( $redirect_uri );
		if ( ! is_array( $parts ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['fragment'] ) ) {
			return null;
		}

		$scheme = strtolower( (string) ( $parts['scheme'] ?? '' ) );
		$host   = (string) ( $parts['host'] ?? '' );
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) || '' === $host ) {
			return null;
		}

		$is_bracketed = str_starts_with( $host, '[' ) || str_ends_with( $host, ']' );
		if ( $is_bracketed ) {
			if ( 1 !== preg_match( '/^\[([^\[\]]+)\]$/D', $host, $matches ) || ! filter_var( $matches[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
				return null;
			}

			$host_clean      = $matches[1];
			$serialized_host = '[' . strtolower( $host_clean ) . ']';
		} elseif ( filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			$host_clean      = $host;
			$serialized_host = $host;
		} elseif ( filter_var( $host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME ) ) {
			$host_clean      = $host;
			$serialized_host = strtolower( $host );
		} else {
			return null;
		}

		$is_loopback = in_array( $host_clean, array( '127.0.0.1', '::1' ), true );
		if ( 'http' === $scheme && ! $is_loopback ) {
			return null;
		}

		$port = $parts['port'] ?? null;
		if ( null !== $port && ( ! is_int( $port ) || $port < 1 || $port > 65535 ) ) {
			return null;
		}

		return $scheme . '://' . $serialized_host . ( null !== $port ? ':' . $port : '' );
	}
}
