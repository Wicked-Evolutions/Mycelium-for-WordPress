<?php
/**
 * Third-party vendor suites loader (Stage 2.3).
 *
 * Loads the four moved Abilities for AI vendor suites — Astra, Spectra, Presto
 * Player, and SureCart — through the kernel. Each suite's byte-faithful ability
 * files are required behind the suite's own vendor-detection guard (the symbol
 * the alpha loader actually checks, per suite), then the files self-register on
 * wp_abilities_api_init exactly as they shipped.
 *
 * Detection per suite — VERBATIM from the alpha suite loaders (read against
 * abilities-for-ai/includes/suites/<suite>/loader.php), and declared as manifest
 * DATA in includes/modules-suites.php for Phase 1 category registration:
 *   - astra         -> defined( 'ASTRA_THEME_VERSION' )      (constant)
 *   - spectra       -> class_exists( 'UAGB_Loader' )         (class)
 *   - presto-player -> class_exists( 'PrestoPlayer\Plugin' ) (class)
 *   - surecart      -> defined( 'SURECART_PLUGIN_FILE' )     (constant)
 * Two suites detect by CONSTANT, two by CLASS — the per-suite shape is preserved
 * (the kernel Module supports both). The detection guard here in the loader is
 * the dependency load-gate; the same signal drives the manifest's Phase 1
 * category registration, so an undetected suite is guard_skipped end to end (no
 * category, no ability files loaded — abilities referencing the category are
 * never silently dropped because they never load either).
 *
 * Per-suite registration model — preserved from each alpha loader:
 *   - astra:   ability files each add their OWN wp_abilities_api_init action;
 *              helpers.php travels with the suite (suite-local helpers).
 *   - spectra: ability files each add their OWN wp_abilities_api_init action;
 *              helpers.php travels with the suite.
 *   - surecart: ability files each add their OWN wp_abilities_api_init action;
 *              helpers.php travels with the suite.
 *   - presto-player: ability files register DIRECTLY at include time (NO internal
 *              add_action) — the alpha loader requires them from inside the
 *              wp_abilities_api_init callback. So this loader requires the Presto
 *              files inside an add_action('wp_abilities_api_init') callback,
 *              byte-faithful to the alpha. Presto has NO helpers.php (defines no
 *              functions). The two Pro ability files (analytics, bunny) load only
 *              when class_exists( 'PrestoPlayer\Pro\Plugin' ), preserved verbatim.
 *
 * The suite-local helpers (astra/helpers.php, spectra/helpers.php,
 * surecart/helpers.php) are required before their suite's ability files. The one
 * cross-suite global the moved files call — abilities_for_ai_safe_value() (3
 * call-sites in SureCart) — is ALREADY ported in the Stage 2.1 core support
 * library (includes/abilities/support/helpers.php), so no additional helper port
 * is needed for this suite move.
 *
 * Sibling-guard gating: the moved files self-register on wp_abilities_api_init.
 * To keep the active-sibling guard authoritative, the loader REQUIRES the suite
 * ability files only when should_register() is true — a clean no-op when a
 * consolidated sibling owns the registry this request, never a partial
 * registration.
 *
 * @package WickedEvolutions\Mycelium
 */

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'mycelium_load_vendor_suites' ) ) {
	/**
	 * Load the moved third-party vendor suites (guard permitting), each behind
	 * its own vendor-detection symbol.
	 *
	 * @param \WickedEvolutions\Mycelium\Core\SiblingGuard $guard The active-sibling guard.
	 * @return void
	 */
	function mycelium_load_vendor_suites( $guard ) {
		// ── Sibling-guard short-circuit FIRST ─────────────────────────────────
		// Consult the guard before requiring any suite file. When a real
		// consolidated sibling is active this is a clean no-op — nothing loads,
		// never a partial registration. (Unlike the Fluent suite, none of these
		// suites defines a compat constant that aliases the sibling-detection
		// signal, so there is no self-detection hazard here; the guard call is
		// still made first to keep the gating uniform with the Fluent loader.)
		if ( ! $guard->should_register() ) {
			return;
		}

		$suites_root = MYCELIUM_PATH . 'includes/abilities/suites/';

		// ── Astra — defined( 'ASTRA_THEME_VERSION' ) ──────────────────────────
		// Verbatim from astra/loader.php: helpers.php + 9 ability files, each of
		// which adds its own wp_abilities_api_init action.
		if ( defined( 'ASTRA_THEME_VERSION' ) ) {
			$astra_dir = $suites_root . 'astra/';
			require_once $astra_dir . 'helpers.php';
			require_once $astra_dir . 'settings-abilities.php';
			require_once $astra_dir . 'layout-abilities.php';
			require_once $astra_dir . 'header-footer-abilities.php';
			require_once $astra_dir . 'custom-layout-abilities.php';
			require_once $astra_dir . 'pro-abilities.php';
			require_once $astra_dir . 'global-styles-abilities.php';
			require_once $astra_dir . 'blog-archive-abilities.php';
			require_once $astra_dir . 'breadcrumb-scroll-perf-abilities.php';
			require_once $astra_dir . 'page-header-abilities.php';
		}

		// ── Spectra — class_exists( 'UAGB_Loader' ) ───────────────────────────
		// Verbatim from spectra/loader.php: helpers.php + 8 ability files, each of
		// which adds its own wp_abilities_api_init action.
		if ( class_exists( 'UAGB_Loader' ) ) {
			$spectra_dir = $suites_root . 'spectra/';
			require_once $spectra_dir . 'helpers.php';
			require_once $spectra_dir . 'block-parser-abilities.php';
			require_once $spectra_dir . 'image-abilities.php';
			require_once $spectra_dir . 'asset-abilities.php';
			require_once $spectra_dir . 'inspection-abilities.php';
			require_once $spectra_dir . 'validation-abilities.php';
			require_once $spectra_dir . 'reusable-block-abilities.php';
			require_once $spectra_dir . 'block-operations-abilities.php';
			require_once $spectra_dir . 'settings-abilities.php';
		}

		// ── SureCart — defined( 'SURECART_PLUGIN_FILE' ) ──────────────────────
		// Verbatim from surecart/loader.php: helpers.php + 12 ability files, each
		// of which adds its own wp_abilities_api_init action. (The alpha loader
		// gates on plugins_loaded; in the kernel the load gate is the same
		// constant — the suite files still self-register on wp_abilities_api_init.)
		if ( defined( 'SURECART_PLUGIN_FILE' ) ) {
			$surecart_dir = $suites_root . 'surecart/';
			require_once $surecart_dir . 'helpers.php';
			require_once $surecart_dir . 'product-abilities.php';
			require_once $surecart_dir . 'order-abilities.php';
			require_once $surecart_dir . 'customer-abilities.php';
			require_once $surecart_dir . 'subscription-abilities.php';
			require_once $surecart_dir . 'coupon-abilities.php';
			require_once $surecart_dir . 'payment-abilities.php';
			require_once $surecart_dir . 'fulfillment-abilities.php';
			require_once $surecart_dir . 'license-abilities.php';
			require_once $surecart_dir . 'settings-abilities.php';
			require_once $surecart_dir . 'shipping-abilities.php';
			require_once $surecart_dir . 'webhook-abilities.php';
			require_once $surecart_dir . 'extras-abilities.php';
		}

		// ── Presto Player — class_exists( 'PrestoPlayer\Plugin' ) ─────────────
		// Verbatim from presto-player/loader.php. The Presto ability files do NOT
		// add their own wp_abilities_api_init action — they register DIRECTLY at
		// include time, so the alpha loader requires them from inside a
		// wp_abilities_api_init callback. Preserve that exactly: defer the require
		// to the hook (priority 5, as the alpha), and re-check detection at hook
		// time (class_exists is unreliable until init/plugins fully load — the
		// alpha defers for that reason). Presto has NO helpers.php. The two Pro
		// ability files load only when PrestoPlayer\Pro\Plugin exists.
		add_action(
			'wp_abilities_api_init',
			static function () use ( $suites_root ) {
				if ( ! class_exists( 'PrestoPlayer\Plugin' ) ) {
					return;
				}
				$presto_dir = $suites_root . 'presto-player/';
				require_once $presto_dir . 'video-abilities.php';
				require_once $presto_dir . 'preset-abilities.php';
				require_once $presto_dir . 'audio-preset-abilities.php';
				require_once $presto_dir . 'settings-abilities.php';
				require_once $presto_dir . 'email-collection-abilities.php';
				require_once $presto_dir . 'webhook-abilities.php';

				// Pro plugin abilities (only when Presto Player Pro is active).
				if ( class_exists( 'PrestoPlayer\Pro\Plugin' ) ) {
					require_once $presto_dir . 'analytics-abilities.php';
					require_once $presto_dir . 'bunny-abilities.php';
				}
			},
			5
		);
	}
}
