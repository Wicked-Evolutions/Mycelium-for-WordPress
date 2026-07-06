<?php
/**
 * Mycelium — provider capability overlay bootstrap (Slot-23 seam, B2 backend).
 *
 * Registers Mycelium's tool-capable OpenRouter provider ahead of the vendor
 * adapter's own registration (the adapter registers on init priority 5 and
 * skips when the provider id is already present). Every step is guarded: when
 * the AI Client or the vendor adapter is absent, this does nothing at all —
 * Mycelium never becomes the transport (D-B: the adapter plugins remain the
 * transport; this only corrects their model-capability *metadata*).
 *
 * Overlay principle (ledger Slot 23, working default): overlay fills gaps,
 * metadata wins. Models the catalog does not mark tool-capable are reported
 * exactly as the vendor adapter reports them.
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
