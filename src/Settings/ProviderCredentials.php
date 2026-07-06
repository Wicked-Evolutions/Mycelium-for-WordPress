<?php
/**
 * Settings — ProviderCredentials: read/write the shared AI Client credential store
 * (Stage A1, B2 slice).
 *
 * A THIN service over the SAME option the WordPress AI Client's
 * API_Credentials_Manager and the provider adapter plugins read/write:
 * `wp_ai_client_provider_credentials` — a map of { provider_id => api_key_string }
 * (verified against the cloned wp-ai-client: API_Credentials_Manager
 * OPTION_PROVIDER_CREDENTIALS, an object option defaulting to array(), sanitized
 * per provider with sanitize_text_field). Writing here is exactly what the AI
 * Client reads before it makes a provider call — so a key set through this service
 * is the key the live model call authenticates with.
 *
 * ── Read is presence/shape only — NEVER echoes a full key ──────────────────────
 * The read helpers report WHETHER a provider is configured and a masked preview;
 * they never return a stored key verbatim. An operator screen (Stage B2 proper,
 * built on top of this) shows "configured / not configured" and a masked tail, not
 * the secret. get_all() is deliberately absent — there is no bulk secret reader.
 *
 * Backend only in this stage: no screen, no settings ability. Stage B2 proper
 * builds the abilities + screen on top of this store.
 *
 * Copyright (C) 2026 Influencentricity | Wicked Evolutions
 * License: GPL-2.0-or-later
 *
 * @package WickedEvolutions\Mycelium\Settings
 */

namespace WickedEvolutions\Mycelium\Settings;

defined( 'ABSPATH' ) || exit;

final class ProviderCredentials {

	/**
	 * The shared AI Client credential option — the SAME key the WordPress AI
	 * Client's API_Credentials_Manager reads before every provider call.
	 */
	const OPTION_PROVIDER_CREDENTIALS = 'wp_ai_client_provider_credentials';

	/**
	 * The raw stored credential map { provider_id => api_key }. PRIVATE on purpose
	 * — nothing outside this class reads secrets in the clear; the public surface
	 * is presence/shape only.
	 *
	 * @return array<string,string>
	 */
	private static function credentials() {
		if ( ! function_exists( 'get_option' ) ) {
			return array();
		}
		$stored = get_option( self::OPTION_PROVIDER_CREDENTIALS, array() );
		return is_array( $stored ) ? $stored : array();
	}

	/**
	 * Whether a non-empty API key is stored for a provider.
	 *
	 * @param string $provider_id Provider id (e.g. openai, anthropic, google).
	 * @return bool
	 */
	public static function has_credential( $provider_id ) {
		$provider_id = (string) $provider_id;
		$creds       = self::credentials();
		return isset( $creds[ $provider_id ] )
			&& is_string( $creds[ $provider_id ] )
			&& '' !== trim( $creds[ $provider_id ] );
	}

	/**
	 * The provider ids that have a non-empty key configured. Ids only — no keys.
	 *
	 * @return string[]
	 */
	public static function configured_providers() {
		$out = array();
		foreach ( self::credentials() as $provider_id => $api_key ) {
			if ( is_string( $api_key ) && '' !== trim( $api_key ) ) {
				$out[] = (string) $provider_id;
			}
		}
		sort( $out );
		return $out;
	}

	/**
	 * Whether any provider credential is configured at all.
	 *
	 * @return bool
	 */
	public static function any_configured() {
		return array() !== self::configured_providers();
	}

	/**
	 * A masked preview for one provider: presence + a short masked tail, never the
	 * full key. Safe to render on a screen or return from a (future) read ability.
	 *
	 * @param string $provider_id Provider id.
	 * @return array { configured: bool, masked: string } — masked is '' when unset.
	 */
	public static function preview( $provider_id ) {
		$provider_id = (string) $provider_id;
		if ( ! self::has_credential( $provider_id ) ) {
			return array( 'configured' => false, 'masked' => '' );
		}
		$creds = self::credentials();
		return array( 'configured' => true, 'masked' => self::mask( (string) $creds[ $provider_id ] ) );
	}

	/**
	 * Set (or clear, with an empty string) a provider's API key. Merges into the
	 * shared map — other providers' keys are preserved byte-identically; an empty
	 * value removes just that provider's key.
	 *
	 * @param string $provider_id Provider id.
	 * @param string $api_key     The API key, or '' to remove this provider's key.
	 * @return bool Whether the option write succeeded.
	 */
	public static function set_credential( $provider_id, $api_key ) {
		if ( ! function_exists( 'update_option' ) ) {
			return false;
		}
		$provider_id = (string) $provider_id;
		if ( '' === $provider_id ) {
			return false;
		}
		$api_key = function_exists( 'sanitize_text_field' )
			? sanitize_text_field( (string) $api_key )
			: trim( (string) $api_key );

		$creds = self::credentials();
		if ( '' === $api_key ) {
			unset( $creds[ $provider_id ] );
		} else {
			$creds[ $provider_id ] = $api_key;
		}
		return (bool) update_option( self::OPTION_PROVIDER_CREDENTIALS, $creds );
	}

	/**
	 * Mask a secret to a short, non-reversible preview (last 4 chars only).
	 *
	 * @param string $secret
	 * @return string
	 */
	private static function mask( $secret ) {
		$secret = (string) $secret;
		$len    = strlen( $secret );
		if ( $len <= 4 ) {
			return str_repeat( '*', $len );
		}
		return str_repeat( '*', 4 ) . substr( $secret, -4 );
	}
}
