<?php
/**
 * Mycelium — provider capability overlay bootstrap (ledger Slot 23, RATIFIED
 * 2026-07-06: Option C — overlay fills gaps, metadata wins).
 *
 * Design: registers AFTER the vendor adapter (init priority 6; the vendor
 * registers at 5) and REPLACES the provider id — the AI Client registry keys
 * providers by id and the later registration wins, so registering first just
 * gets overwritten (observed live, dev.3→dev.4). The replacement is
 * class-guarded: it happens ONLY when the id currently resolves to the exact
 * vendor class being corrected; any other registrant (a future adapter
 * version, a site-specific override) is respected and left alone. Core
 * Connectors attach the API key by id at init 20 — after this — so
 * authentication lands on the corrected provider. Every step is guarded:
 * when the AI Client or the vendor adapter is absent, this does nothing at
 * all — Mycelium never becomes the transport (D-B: the adapter plugins
 * remain the transport; this only corrects their model-capability metadata).
 *
 * Retirement path (Slot-23 guardrail): when upstream ships the
 * functionDeclarations metadata itself, the directory subclass's
 * duplicate-option skip makes this overlay a no-op change-wise, and the
 * overlay is removed outright once the corrected vendor class no longer
 * matches the guard.
 *
 * @package WickedEvolutions\Mycelium
 */

defined( 'ABSPATH' ) || exit;

add_action(
	'init',
	static function () {
		if ( ! class_exists( '\WordPress\AiClient\AiClient' )
			|| ! class_exists( '\WordPress\OpenRouterAiProvider\Provider\OpenRouterProvider' ) ) {
			return;
		}

		try {
			$registry = \WordPress\AiClient\AiClient::defaultRegistry();

			// Priority 6: AFTER the vendor adapter's init-5 registration (a later
			// registration for the same provider id replaces the earlier one — the
			// registry keys by id, so registering first just gets overwritten).
			// Replace ONLY when the id currently resolves to the vendor class we
			// are correcting; a different registrant (a future adapter version, a
			// site-specific override) is respected and left alone. Core Connectors
			// attach the API key by id at init 20 — after this — so authentication
			// lands on the corrected provider.
			$ours   = \WickedEvolutions\Mycelium\Providers\ToolCapableOpenRouterProvider::class;
			$vendor = \WordPress\OpenRouterAiProvider\Provider\OpenRouterProvider::class;

			if ( ! $registry->hasProvider( 'openrouter' ) ) {
				return; // Vendor adapter present but did not register — do not become the registrant.
			}
			if ( ltrim( $registry->getProviderClassName( 'openrouter' ), '\\' ) !== ltrim( $vendor, '\\' ) ) {
				return; // Someone other than the 1.0.0 vendor class owns the id — respect it.
			}

			$registry->registerProvider( $ours );
		} catch ( \Throwable $e ) {
			// The overlay must never break a site: on any registry surprise the
			// vendor adapter's registration stands as if we were not here.
			if ( function_exists( 'error_log' ) ) {
				error_log( 'Mycelium provider overlay skipped: ' . $e->getMessage() );
			}
		}
	},
	6
);
