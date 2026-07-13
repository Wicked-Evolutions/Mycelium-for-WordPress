<?php
/**
 * Shared classification policy for compound credential field names.
 *
 * @package WickedEvolutions\McpAdapter
 */

declare( strict_types=1 );

namespace WickedEvolutions\McpAdapter\Infrastructure\Redaction;

/** Pure field-name policy shared by adapter and Fluent response boundaries. */
final class CompoundSecretPolicy {

	/** Whether a field name denotes credential material rather than metadata. */
	public static function is_secret_field( $field ): bool {
		$field = (string) $field;
		// WordPress/API field identifiers are ASCII. Treat lookalike or otherwise
		// non-ASCII keys as sensitive because reliable confusable folding is not
		// available in every supported PHP runtime.
		if ( preg_match( '/[^\x20-\x7E]/', $field ) ) {
			return true;
		}
		$normalized = preg_replace( '/([A-Z]+)([A-Z][a-z])/', '$1_$2', $field );
		$normalized = preg_replace( '/([a-z0-9])([A-Z])/', '$1_$2', (string) $normalized );
		$normalized = strtolower( (string) preg_replace( '/[^a-zA-Z0-9]+/', '_', (string) $normalized ) );
		$normalized = trim( $normalized, '_' );
		$compact    = str_replace( '_', '', $normalized );
		$tokens     = array_values( array_filter( explode( '_', $normalized ), 'strlen' ) );

		if ( array() === $tokens ) {
			return false;
		}

		$has = static function ( string $token ) use ( $tokens ): bool {
			return in_array( $token, $tokens, true );
		};

		// Explicit secret markers and values win even when a suffix resembles metadata.
		if ( array_intersect( $tokens, array( 'secret', 'bearer', 'passphrase', 'pwd' ) ) ) {
			return true;
		}
		$compact_secret_patterns = array(
			'authorizationheader',
			'clientsecretkey',
			'credentialvalue',
			'accesstoken',
			'refreshtoken',
			'clientsecret',
			'consumerkey',
			'bearertoken',
			'accesskey',
			'basicauth',
			'apikey',
		);
		foreach ( $compact_secret_patterns as $pattern ) {
			if ( str_contains( $compact, $pattern ) ) {
				return true;
			}
		}

		$metadata_phrases = array(
			'auth_provider',
			'auth_enabled',
			'authentication_required',
			'credentials_configured',
			'token_present',
			'password_enabled',
		);
		foreach ( $metadata_phrases as $phrase ) {
			if ( $normalized === $phrase || str_ends_with( $normalized, '_' . $phrase ) ) {
				return false;
			}
		}

		if ( $has( 'public' ) && $has( 'key' ) ) {
			return false;
		}
		if ( array_intersect( $tokens, array( 'auth', 'authentication', 'authorization' ) )
			&& array_intersect( $tokens, array( 'endpoint', 'url', 'uri', 'status', 'type', 'scheme', 'method' ) ) ) {
			return false;
		}
		if ( array_intersect( $tokens, array( 'credential', 'credentials' ) )
			&& array_intersect( $tokens, array( 'endpoint', 'url', 'uri', 'status', 'type', 'id', 'identifier', 'name', 'label', 'description' ) ) ) {
			return false;
		}
		if ( $has( 'token' )
			&& array_intersect( $tokens, array( 'endpoint', 'url', 'uri', 'type', 'status', 'expires', 'expiry', 'lifetime', 'scope', 'id', 'identifier', 'label', 'name', 'description' ) ) ) {
			return false;
		}
		if ( array_intersect( $tokens, array( 'password', 'passwd' ) )
			&& array_intersect( $tokens, array( 'policy', 'requirements', 'minimum', 'length' ) ) ) {
			return false;
		}

		if ( array_intersect( $tokens, array( 'password', 'passwd', 'auth', 'authentication', 'authorization', 'credential', 'credentials' ) ) ) {
			return true;
		}

		if ( $has( 'token' ) ) {
			return true;
		}

		return $has( 'key' ) && (bool) array_intersect(
			$tokens,
			array( 'api', 'access', 'consumer', 'client', 'private', 'signing', 'webhook', 'license', 'credential' )
		);
	}
}
