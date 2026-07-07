<?php
/**
 * Settings — ProviderCredentials: read/write the provider API-key store the
 * live AI Client authenticates from (Stage B1 — Connectors-first).
 *
 * ── The store moved (A2 live finding, binding correction to ledger Slot 18) ────
 * On WordPress 7.0 + the AI plugin ≥ 1.1 the LIVE credential store is core
 * Connectors: a per-provider option `connectors_ai_{provider_id}_api_key`
 * (wp-includes/connectors.php; `_wp_connectors_pass_default_keys_to_ai_client`
 * feeds the keys into the AI Client registry on init prio 20). The A1 slice of
 * this service targeted the OLD array option `wp_ai_client_provider_credentials`
 * (API_Credentials_Manager, pre-0.5) — which does NOT exist on current sites
 * (verified on dev: the only populated store was `connectors_ai_openrouter_api_key`).
 *
 * This service is therefore CONNECTORS-FIRST:
 *   - WRITE  goes to `connectors_ai_{provider_id}_api_key` — exactly the option
 *     the provider adapters read before a model call, so a key set here is the
 *     key the live call authenticates with (ledger Slot 18: Mycelium owns
 *     provider setup, writing to the SAME store the adapters read).
 *   - READ  resolves connectors option first; the legacy array option is a
 *     DOCUMENTED read-compat fallback consulted ONLY when the connectors option
 *     is absent for a provider AND the legacy array still exists (a pre-0.5 site).
 *     The legacy option is never CREATED here.
 *
 * ── Read is presence/shape only — NEVER echoes a full key ──────────────────────
 * Every public reader reports WHETHER a provider is configured, a masked tail
 * (****last4), the store the key came from, and the connector's credentials_url —
 * never a stored key verbatim. There is deliberately no bulk secret reader.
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
	 * The LEGACY shared AI Client credential option (pre-0.5 array store). Kept
	 * as a read-compat fallback only — this service never writes or creates it.
	 * A map of { provider_id => api_key_string }.
	 */
	const OPTION_PROVIDER_CREDENTIALS = 'wp_ai_client_provider_credentials';

	/**
	 * The canonical provider registry Mycelium ships — the well-known AI Client
	 * provider ids, their display names, and the connector's credentials_url
	 * (where an operator obtains a key). This is the bundled floor of "known"
	 * providers; on a live site it is augmented by the AI Client registry
	 * (see is_known_provider(), which also consults the live registry by id).
	 *
	 * @var array<string, array{display_name:string, credentials_url:string}>
	 */
	const PROVIDERS = array(
		'openai'     => array(
			'display_name'    => 'OpenAI',
			'credentials_url' => 'https://platform.openai.com/api-keys',
		),
		'anthropic'  => array(
			'display_name'    => 'Anthropic',
			'credentials_url' => 'https://console.anthropic.com/settings/keys',
		),
		'google'     => array(
			'display_name'    => 'Google',
			'credentials_url' => 'https://aistudio.google.com/app/apikey',
		),
		'openrouter' => array(
			'display_name'    => 'OpenRouter',
			'credentials_url' => 'https://openrouter.ai/keys',
		),
	);

	// ── Store names ────────────────────────────────────────────────────────────

	/**
	 * The core-Connectors per-provider option name for a provider id — the LIVE
	 * store the AI Client authenticates from.
	 *
	 * @param string $provider_id Provider id (e.g. openai, anthropic, openrouter).
	 * @return string Option name, e.g. `connectors_ai_openrouter_api_key`.
	 */
	public static function connectors_option_name( $provider_id ) {
		return 'connectors_ai_' . (string) $provider_id . '_api_key';
	}

	// ── Known-provider resolution ────────────────────────────────────────────────

	/**
	 * The provider ids Mycelium ships as known (the bundled canonical floor).
	 *
	 * @return string[]
	 */
	public static function known_providers() {
		return array_keys( self::PROVIDERS );
	}

	/**
	 * Whether a provider id is known to the AI Client — bundled canonical OR the
	 * live AI Client registry (by id). The live check is fully guarded: absent
	 * the AI Client class it is a clean no-op and only the bundled set applies.
	 *
	 * @param string $provider_id Provider id.
	 * @return bool
	 */
	public static function is_known_provider( $provider_id ) {
		$provider_id = (string) $provider_id;
		if ( '' === $provider_id ) {
			return false;
		}
		if ( isset( self::PROVIDERS[ $provider_id ] ) ) {
			return true;
		}
		return self::registry_has_provider( $provider_id );
	}

	/**
	 * A provider's display name — bundled canonical, else a prettified id.
	 *
	 * @param string $provider_id Provider id.
	 * @return string
	 */
	public static function display_name( $provider_id ) {
		$provider_id = (string) $provider_id;
		if ( isset( self::PROVIDERS[ $provider_id ]['display_name'] ) ) {
			return self::PROVIDERS[ $provider_id ]['display_name'];
		}
		return ucwords( str_replace( array( '-', '_' ), ' ', $provider_id ) );
	}

	/**
	 * The connector's credentials_url for a provider (where to get a key), or ''.
	 *
	 * @param string $provider_id Provider id.
	 * @return string
	 */
	public static function credentials_url( $provider_id ) {
		$provider_id = (string) $provider_id;
		return isset( self::PROVIDERS[ $provider_id ]['credentials_url'] )
			? self::PROVIDERS[ $provider_id ]['credentials_url']
			: '';
	}

	// ── Presence / shape reads (never a full key) ────────────────────────────────

	/**
	 * Whether a non-empty API key is stored for a provider (connectors first,
	 * legacy read-compat fallback).
	 *
	 * @param string $provider_id Provider id.
	 * @return bool
	 */
	public static function has_credential( $provider_id ) {
		return 'none' !== self::key_source( $provider_id );
	}

	/**
	 * The store a provider's configured key resolves from:
	 *   'connectors' — the live `connectors_ai_{id}_api_key` option (preferred);
	 *   'legacy'     — the pre-0.5 `wp_ai_client_provider_credentials` array;
	 *   'none'       — no key stored in either managed store.
	 *
	 * The output contract additionally reserves 'env' and 'constant' for a future
	 * slice that reads the connector's own default-key resolution (a connector may
	 * declare a default key from an environment variable or a PHP constant). This
	 * backend slice reads only the two option stores it manages, so it returns one
	 * of connectors|legacy|none — deterministically, independent of ambient env.
	 *
	 * @param string $provider_id Provider id.
	 * @return string One of 'connectors', 'legacy', 'none'.
	 */
	public static function key_source( $provider_id ) {
		$provider_id = (string) $provider_id;
		if ( '' === $provider_id ) {
			return 'none';
		}
		if ( '' !== self::connectors_key( $provider_id ) ) {
			return 'connectors';
		}
		if ( '' !== self::legacy_key( $provider_id ) ) {
			return 'legacy';
		}
		return 'none';
	}

	/**
	 * The provider ids that have a non-empty key configured. Ids only — no keys.
	 *
	 * Scans the bundled canonical providers plus any provider still present in the
	 * legacy array (so a pre-0.5 site's providers are surfaced too).
	 *
	 * @return string[]
	 */
	public static function configured_providers() {
		$out = array();
		foreach ( self::known_providers() as $provider_id ) {
			if ( self::has_credential( $provider_id ) ) {
				$out[ $provider_id ] = true;
			}
		}
		foreach ( array_keys( self::legacy_map() ) as $provider_id ) {
			if ( self::has_credential( (string) $provider_id ) ) {
				$out[ (string) $provider_id ] = true;
			}
		}
		$ids = array_keys( $out );
		sort( $ids );
		return $ids;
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
	 * full key. Safe to render on a screen or return from a read ability.
	 *
	 * @param string $provider_id Provider id.
	 * @return array { configured: bool, masked: string } — masked is '' when unset.
	 */
	public static function preview( $provider_id ) {
		$provider_id = (string) $provider_id;
		$secret      = self::resolve_key( $provider_id );
		if ( '' === $secret ) {
			return array( 'configured' => false, 'masked' => '' );
		}
		return array( 'configured' => true, 'masked' => self::mask( $secret ) );
	}

	/**
	 * The full per-provider config object — presence/shape only, never a key.
	 * This is the shape the read ability returns per provider.
	 *
	 * @param string $provider_id Provider id.
	 * @return array {
	 *   provider_id:string, display_name:string, configured:bool,
	 *   masked_preview:string, key_source:string, credentials_url:string
	 * }
	 */
	public static function provider_config( $provider_id ) {
		$provider_id = (string) $provider_id;
		$preview     = self::preview( $provider_id );
		return array(
			'provider_id'     => $provider_id,
			'display_name'    => self::display_name( $provider_id ),
			'configured'      => (bool) $preview['configured'],
			'masked_preview'  => (string) $preview['masked'],
			'key_source'      => self::key_source( $provider_id ),
			'credentials_url' => self::credentials_url( $provider_id ),
		);
	}

	/**
	 * The config objects for every known provider (bundled canonical plus any
	 * legacy-only provider), sorted by id. Never a key.
	 *
	 * @return array[] List of provider_config() shapes.
	 */
	public static function all_provider_configs() {
		$ids = self::known_providers();
		foreach ( array_keys( self::legacy_map() ) as $provider_id ) {
			$ids[] = (string) $provider_id;
		}
		$ids = array_values( array_unique( $ids ) );
		sort( $ids );

		$out = array();
		foreach ( $ids as $provider_id ) {
			$out[] = self::provider_config( $provider_id );
		}
		return $out;
	}

	// ── Write / clear (connectors-first) ─────────────────────────────────────────

	/**
	 * Set (or clear, with an empty string) a provider's API key.
	 *
	 * A non-empty value writes the LIVE `connectors_ai_{provider_id}_api_key`
	 * option (the store the adapters read). An empty value CLEARS the key: it
	 * deletes the connectors option AND removes the provider's entry from the
	 * legacy array (if that array still exists) so the provider is genuinely
	 * unconfigured across both managed stores — never a phantom key resurfacing
	 * from the legacy fallback. The legacy option is never CREATED.
	 *
	 * ── Success is "the store matches intent," not "update_option() said true" ───
	 * Real WordPress returns FALSE from `update_option()` when the submitted value
	 * is byte-identical to what is already stored (a no-op, not a failure) and
	 * from `delete_option()` when the option is already absent (nothing to clear,
	 * not a failure). Both are reported here as success, because the store already
	 * matches what was asked of it. Only a genuine mismatch between the store and
	 * the submitted intent is reported as failure.
	 *
	 * @param string $provider_id Provider id.
	 * @param string $api_key     The API key, or '' to clear this provider's key.
	 * @return bool Whether the write/clear succeeded (the store now matches intent).
	 */
	public static function set_credential( $provider_id, $api_key ) {
		if ( ! function_exists( 'update_option' ) ) {
			return false;
		}
		$provider_id = (string) $provider_id;
		if ( '' === $provider_id || ! self::is_known_provider( $provider_id ) ) {
			return false;
		}
		$api_key = function_exists( 'sanitize_text_field' )
			? sanitize_text_field( (string) $api_key )
			: trim( (string) $api_key );

		if ( '' === $api_key ) {
			return self::clear_credential( $provider_id );
		}

		if ( update_option( self::connectors_option_name( $provider_id ), $api_key ) ) {
			return true;
		}

		// update_option() returned false. Real WP does this both when the write
		// failed AND when the submitted value already equalled the stored value
		// (a no-op). Distinguish by re-reading the store: success is whatever the
		// store now actually holds matching what was asked — never a report of
		// success when the store does NOT match intent.
		return self::connectors_key( $provider_id ) === $api_key;
	}

	/**
	 * Clear a provider's key from BOTH managed stores (connectors + legacy entry).
	 *
	 * @param string $provider_id Provider id.
	 * @return bool Whether the store now matches intent — no key in either managed
	 *              store for this provider — regardless of whether delete_option()
	 *              reported true (removed something) or false (real WP semantics:
	 *              the option was already absent, which is not a failure).
	 */
	private static function clear_credential( $provider_id ) {
		if ( function_exists( 'delete_option' ) ) {
			delete_option( self::connectors_option_name( $provider_id ) );
		}

		// Remove the provider from the legacy array ONLY if the array exists and
		// carries it — never create the legacy option.
		$legacy = self::legacy_map();
		if ( array_key_exists( $provider_id, $legacy ) ) {
			unset( $legacy[ $provider_id ] );
			if ( function_exists( 'update_option' ) ) {
				update_option( self::OPTION_PROVIDER_CREDENTIALS, $legacy );
			}
		}

		return 'none' === self::key_source( $provider_id );
	}

	// ── Internals (private — read secrets in the clear ONLY here) ─────────────────

	/**
	 * The connectors option value for a provider (raw), or '' when unset/empty.
	 *
	 * @param string $provider_id Provider id.
	 * @return string
	 */
	private static function connectors_key( $provider_id ) {
		if ( ! function_exists( 'get_option' ) ) {
			return '';
		}
		$value = get_option( self::connectors_option_name( $provider_id ), '' );
		return is_string( $value ) ? trim( $value ) : '';
	}

	/**
	 * The legacy array's key for a provider (raw), or '' when unset/empty.
	 *
	 * @param string $provider_id Provider id.
	 * @return string
	 */
	private static function legacy_key( $provider_id ) {
		$map = self::legacy_map();
		if ( ! isset( $map[ $provider_id ] ) || ! is_string( $map[ $provider_id ] ) ) {
			return '';
		}
		return trim( $map[ $provider_id ] );
	}

	/**
	 * Resolve a provider's key value connectors-first, legacy fallback. Raw — used
	 * ONLY to compute a masked preview; never returned outside this class.
	 *
	 * @param string $provider_id Provider id.
	 * @return string
	 */
	private static function resolve_key( $provider_id ) {
		$connectors = self::connectors_key( $provider_id );
		if ( '' !== $connectors ) {
			return $connectors;
		}
		return self::legacy_key( $provider_id );
	}

	/**
	 * The legacy array option (read-compat). Never written/created by reads.
	 *
	 * @return array<string,string>
	 */
	private static function legacy_map() {
		if ( ! function_exists( 'get_option' ) ) {
			return array();
		}
		$stored = get_option( self::OPTION_PROVIDER_CREDENTIALS, array() );
		return is_array( $stored ) ? $stored : array();
	}

	/**
	 * The live AI Client registry, or null when the AI Client is absent. Fully
	 * guarded — mirrors includes/provider-overlay.php's defensive posture.
	 *
	 * @return object|null
	 */
	private static function ai_client_registry() {
		if ( ! class_exists( '\WordPress\AiClient\AiClient' ) ) {
			return null;
		}
		try {
			return \WordPress\AiClient\AiClient::defaultRegistry();
		} catch ( \Throwable $e ) {
			return null;
		}
	}

	/**
	 * Whether the live AI Client registry knows a provider id. Guarded.
	 *
	 * @param string $provider_id Provider id.
	 * @return bool
	 */
	private static function registry_has_provider( $provider_id ) {
		$registry = self::ai_client_registry();
		if ( null === $registry || ! method_exists( $registry, 'hasProvider' ) ) {
			return false;
		}
		try {
			return (bool) $registry->hasProvider( (string) $provider_id );
		} catch ( \Throwable $e ) {
			return false;
		}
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
