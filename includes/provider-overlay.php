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

			// First registration wins for a provider id; the vendor adapter's own
			// init-5 registration checks hasProvider and skips. If something else
			// registered 'openrouter' already, leave it alone.
			if ( $registry->hasProvider( \WickedEvolutions\Mycelium\Providers\ToolCapableOpenRouterProvider::class )
				|| $registry->hasProvider( 'openrouter' ) ) {
				return;
			}

			$registry->registerProvider( \WickedEvolutions\Mycelium\Providers\ToolCapableOpenRouterProvider::class );
		} catch ( \Throwable $e ) {
			// The overlay must never break a site: on any registry surprise the
			// vendor adapter's own registration proceeds as if we were not here.
			if ( function_exists( 'error_log' ) ) {
				error_log( 'Mycelium provider overlay skipped: ' . $e->getMessage() );
			}
		}
	},
	4
);
