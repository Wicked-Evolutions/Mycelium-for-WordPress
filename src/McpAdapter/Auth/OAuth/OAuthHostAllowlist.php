<?php
/**
 * HTTP_HOST allowlist for OAuth pre-WP route interception.
 *
 * An attacker can set any Host header they like. Before serving discovery
 * documents or consent pages, we validate HTTP_HOST against the known set
 * of WordPress site domains. Unknown hosts get a 404 + boundary log entry.
 *
 * Built at plugins_loaded from $wpdb->blogs (multisite) or home_url() (single).
 *
 * Copyright (C) 2026 Wicked Evolutions
 * License: GPL-2.0-or-later
 *
 * @package WickedEvolutions\McpAdapter\Auth\OAuth
 */

declare( strict_types=1 );

namespace WickedEvolutions\McpAdapter\Auth\OAuth;

/**
 * Allowlist of valid HTTP_HOST values for this WordPress installation.
 */
final class OAuthHostAllowlist {

	private static ?array $hosts = null;

	/**
	 * Build the allowlist. Called once at plugins_loaded.
	 * Idempotent — safe to call multiple times.
	 */
	public static function build(): void {
		if ( self::$hosts !== null ) {
			return;
		}

		global $wpdb;

		if ( function_exists( 'is_multisite' ) && is_multisite() && isset( $wpdb->blogs ) ) {
			$rows = $wpdb->get_results(
				"SELECT domain FROM {$wpdb->blogs} WHERE deleted = 0 AND archived = 0 AND spam = 0",
				ARRAY_A
			);
			self::$hosts = array_map( [ self::class, 'normalize_configured_host' ], array_column( $rows ?: [], 'domain' ) );
		}

		// Always include the single-site home domain as a fallback.
		if ( function_exists( 'home_url' ) ) {
			$parsed = function_exists( 'wp_parse_url' )
				? wp_parse_url( home_url(), PHP_URL_HOST )
				: parse_url( home_url(), PHP_URL_HOST );
			if ( $parsed ) {
				self::$hosts[] = self::normalize_configured_host( (string) $parsed );
			}
		}

		self::$hosts = array_values( array_unique( self::$hosts ?? [] ) );
	}

	/**
	 * Inject a custom allowlist (for tests or WP-less environments).
	 *
	 * @param array $hosts Lowercase domain strings.
	 */
	public static function override( array $hosts ): void {
		self::$hosts = array_map( [ self::class, 'normalize_configured_host' ], $hosts );
	}

	/** Reset (for tests). */
	public static function reset(): void {
		self::$hosts = null;
	}

	/**
	 * Whether a Host value is in the allowlist.
	 *
	 * @param string $host Raw HTTP_HOST value (may include port).
	 */
	public static function is_allowed( string $host ): bool {
		if ( self::$hosts === null ) {
			self::build();
		}
		$components = self::parse_authority( $host );
		return $components !== null && in_array( $components['host'], self::$hosts, true );
	}

	/**
	 * Return a canonical, allowlisted HTTP authority suitable for an OAuth URL.
	 *
	 * Retains a non-default port because it identifies a distinct local or
	 * development origin. Default ports are omitted to keep existing issuer URLs
	 * canonical. The caller supplies the already-resolved scheme; this method
	 * never consults forwarded headers.
	 *
	 * @param string $host Raw HTTP_HOST value.
	 * @param bool   $is_https Whether the request scheme is HTTPS.
	 * @return string|null Canonical authority, or null when it is malformed or untrusted.
	 */
	public static function canonical_authority( string $host, bool $is_https ): ?string {
		if ( self::$hosts === null ) {
			self::build();
		}

		$components = self::parse_authority( $host );
		if ( $components === null || ! in_array( $components['host'], self::$hosts, true ) ) {
			return null;
		}

		$authority = $components['display_host'];
		$port      = $components['port'];
		if ( $port !== null && ! ( ( $is_https && $port === 443 ) || ( ! $is_https && $port === 80 ) ) ) {
			$authority .= ':' . $port;
		}

		return $authority;
	}

	/**
	 * Parse one HTTP Host header authority without accepting URL components.
	 *
	 * @return array{host: string, display_host: string, port: int|null}|null
	 */
	private static function parse_authority( string $authority ): ?array {
		if ( $authority === '' || preg_match( '/[\x00-\x20\x7f\/\\\\?#@]/', $authority ) ) {
			return null;
		}

		if ( $authority[0] === '[' ) {
			if ( ! preg_match( '/^\[([0-9A-Fa-f:.]+)\](?::([0-9]+))?$/D', $authority, $matches ) ) {
				return null;
			}

			$host = strtolower( $matches[1] );
			if ( false === filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
				return null;
			}

			$port = self::parse_port( $matches[2] ?? null );
			if ( ( $matches[2] ?? null ) !== null && $port === null ) {
				return null;
			}

			return [
				'host'         => $host,
				'display_host' => '[' . $host . ']',
				'port'         => $port,
			];
		}

		if ( ! preg_match( '/^([^:]+)(?::([0-9]+))?$/D', $authority, $matches ) ) {
			return null;
		}

		$host = strtolower( $matches[1] );
		if ( ! self::is_valid_dns_or_ipv4_host( $host ) ) {
			return null;
		}

		$port = self::parse_port( $matches[2] ?? null );
		if ( ( $matches[2] ?? null ) !== null && $port === null ) {
			return null;
		}

		return [
			'host'         => $host,
			'display_host' => $host,
			'port'         => $port,
		];
	}

	/** @param string|null $port */
	private static function parse_port( ?string $port ): ?int {
		if ( $port === null ) {
			return null;
		}

		$number = (int) $port;
		return $number >= 1 && $number <= 65535 ? $number : null;
	}

	private static function is_valid_dns_or_ipv4_host( string $host ): bool {
		if ( false !== filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) ) {
			return true;
		}

		return (bool) preg_match(
			'/^(?=.{1,254}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.?$/D',
			$host
		);
	}

	private static function normalize_configured_host( string $host ): string {
		$host = strtolower( $host );
		if ( strlen( $host ) > 2 && $host[0] === '[' && substr( $host, -1 ) === ']' ) {
			return substr( $host, 1, -1 );
		}

		return $host;
	}
}
