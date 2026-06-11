<?php
/**
 * Abilities MCP Adapter subsystem boot wiring (Stage 3 — the security boundary).
 *
 * This is the ONE deliberately-diverged file of the Abilities MCP Adapter move.
 * The 108 moved `src/McpAdapter/**` classes are byte-identical to the alpha
 * v1.4.9 source (only their PSR-4 base dir changed: `src/` -> `src/McpAdapter/`,
 * namespace `WickedEvolutions\McpAdapter\` preserved). This file replaces the
 * standalone plugin-root `abilities-mcp-adapter.php` boot with subsystem boot
 * wiring inside Mycelium's kernel. It must diverge — it is bootstrap glue, not a
 * registered ability or a transport/auth class. Each divergence from the
 * byte-faithful standalone boot is flagged inline with its exact reason.
 *
 * The hard boundary is preserved exactly (merge-seams plan Stage 3; PRINCIPLES.md
 * Principle 3 — the adapter projects the WordPress registry, never redefines it):
 *   - AuthorizationServer::boot() runs early and independently exactly as the
 *     standalone does (DB migration at plugins_loaded:10, OAuth route
 *     interception at init priority 0, bearer auth at determine_current_user:20),
 *     so the four kl_oauth_* tables, the /.well-known/* + /wp-json/mcp/oauth/*
 *     surface, and the resource-bound bearer narrowing are unchanged. Live tokens
 *     keep validating.
 *   - The MCP server is built strictly AFTER ability-registry population — the
 *     standalone's `McpAdapter::instance()` on plugins_loaded defers server
 *     construction to the synthetic `mcp_adapter_init` action fired from
 *     rest_api_init:15 (see McpAdapter::init -> maybe_create_default_server ->
 *     create on mcp_adapter_init). That ordering is reproduced verbatim by
 *     calling McpAdapter::instance() on plugins_loaded, untouched.
 *   - The default server route `/wp-json/mcp/abilities-mcp-adapter-default-server`
 *     (the resource the bearer token's `resource` is hash_equals-bound to) is
 *     produced by the same DefaultServerFactory config the standalone applies.
 *
 * Boot gating (light coexistence + the connection-layer setting seam):
 *   1. SiblingGuard FIRST — when a real standalone Abilities MCP Adapter is still
 *      active (it defined ABILITIES_MCP_ADAPTER_VERSION at its own boot, before
 *      Mycelium's guard snapshotted), should_register() is false and this whole
 *      function is a clean no-op. That is the single guarantee against the
 *      merge-seams collision-matrix dangers: NO second AuthorizationServer::boot()
 *      (no double OAuth route interception, no double bearer filter) and NO second
 *      maybe_run_migration() (no double dbDelta over the kl_oauth_* tables). The
 *      standalone owns the OAuth surface + tables this request; Mycelium stands
 *      down. Proven by tests/Unit/SiblingGuardTest.php (issue #12 pre-step).
 *   2. The connection-layer setting — default ON, matching standalone behavior.
 *      An operator may disable the MCP connection layer; the option is read AFTER
 *      the guard so the guard snapshot is always taken first.
 *
 * @package WickedEvolutions\Mycelium
 */

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'mycelium_mcp_adapter_enabled' ) ) {
	/**
	 * Whether the MCP connection layer (the Abilities MCP Adapter subsystem) is
	 * enabled on this host. Default ON — the standalone plugin booted the adapter
	 * unconditionally on activation, so the consolidated default matches that.
	 *
	 * The setting seam: an operator may turn the connection layer off via the
	 * `mycelium_mcp_connection_enabled` option (or the same-named filter for
	 * programmatic control). Default-ON means a fresh install behaves exactly like
	 * the standalone adapter; a `false` option stands the subsystem down without
	 * uninstalling it.
	 *
	 * @return bool
	 */
	function mycelium_mcp_adapter_enabled() {
		$enabled = (bool) get_option( 'mycelium_mcp_connection_enabled', true );

		/**
		 * Filter whether the Abilities MCP Adapter subsystem boots.
		 *
		 * @param bool $enabled Default from the mycelium_mcp_connection_enabled
		 *                      option (default true).
		 */
		return (bool) apply_filters( 'mycelium_mcp_connection_enabled', $enabled );
	}
}

if ( ! function_exists( 'mycelium_boot_mcp_adapter_subsystem' ) ) {
	/**
	 * Boot the Abilities MCP Adapter subsystem (guard + setting permitting).
	 *
	 * Invoked from mycelium.php's subsystem seam (step 7), AFTER the SiblingGuard
	 * has booted (step 4b) so should_register() is the authoritative, already-
	 * snapshotted decision. The standalone's load-time boot semantics are
	 * reproduced: AuthorizationServer::boot() runs synchronously here (the
	 * standalone called it at plugin-file load), and the server-construction and
	 * cron wiring are registered on the same hooks at the same priorities.
	 *
	 * @param \WickedEvolutions\Mycelium\Core\SiblingGuard $guard The active-sibling guard.
	 * @return void
	 */
	function mycelium_boot_mcp_adapter_subsystem( $guard ) {
		// ── 1. Sibling-guard short-circuit FIRST ─────────────────────────────
		// Consult the guard BEFORE defining any adapter compat constant. The
		// ABILITIES_MCP_ADAPTER_VERSION compat constant defined below shares its
		// name with the standalone Abilities MCP Adapter sibling-detection signal,
		// so the guard MUST have snapshotted its decision (it does, on first call
		// at step 4b boot) before Mycelium defines that constant — or Mycelium
		// would detect itself as a sibling and refuse to boot. When a REAL sibling
		// is active this is a clean no-op: no AuthorizationServer::boot() (no double
		// OAuth interception, no double migration), no compat constant defined,
		// never a partial boot. (Issue #12 pre-step proves both orders.)
		if ( ! $guard->should_register() ) {
			return;
		}

		// ── 2. Connection-layer setting gate (default ON) ────────────────────
		if ( ! mycelium_mcp_adapter_enabled() ) {
			return;
		}

		// ── Adapter compat constants (FLAGGED compat shim — divergence #1) ───
		// Two moved files reference the alpha plugin constants for asset URLs:
		//   - Auth/OAuth/Consent/ConsentScreenRenderer.php -> ABILITIES_MCP_ADAPTER_PATH
		//       + ABILITIES_MCP_ADAPTER_VERSION (consent.css URL + cache-bust)
		//   - Admin/AdapterAdminPage.php -> the same two (admin.css URL + version)
		// They are byte-faithful and guard on `defined()` (returning '' when
		// absent — no fatal), so the constants are defined here (guarded), AFTER
		// the guard snapshot above. ABILITIES_MCP_ADAPTER_PATH points at the
		// subsystem dir that holds `assets/` so the byte-faithful
		// `plugins_url( 'assets/<file>.css', ABILITIES_MCP_ADAPTER_PATH .
		// 'abilities-mcp-adapter.php' )` resolves (plugins_url() derives the asset
		// base from dirname() of the second argument — the `abilities-mcp-adapter.php`
		// suffix need not exist as a file). ABILITIES_MCP_ADAPTER_VERSION mirrors
		// the alpha v1.4.9 the subsystem moved from.
		if ( ! defined( 'ABILITIES_MCP_ADAPTER_VERSION' ) ) {
			define( 'ABILITIES_MCP_ADAPTER_VERSION', '1.4.9' );
		}
		if ( ! defined( 'ABILITIES_MCP_ADAPTER_PATH' ) ) {
			define( 'ABILITIES_MCP_ADAPTER_PATH', MYCELIUM_PATH . 'includes/mcp-adapter/' );
		}

		// ── 3. OAuth 2.1 authorization server — early + independent ──────────
		// DB migration (plugins_loaded:10), pre-WP discovery/authorize route
		// interception (init priority 0), REST routes for register/token/revoke
		// (rest_api_init), bearer auth narrowed to the MCP resource endpoint
		// (determine_current_user:20), host allowlist build (plugins_loaded:5),
		// selected-role cap downgrade (#88), request-context reset, and the
		// Connected Bridges boundary/auth-header probes. AuthorizationServer::boot()
		// is idempotent (its own static $booted guard) — byte-identical to the
		// standalone call. This runs synchronously, exactly as the standalone
		// invoked it at plugin-file load, so the OAuth surface is up before any
		// REST request is routed.
		\WickedEvolutions\McpAdapter\Auth\OAuth\AuthorizationServer::boot();

		// ── 4. Admin pages + legacy redirectors (under is_admin) ─────────────
		// Byte-faithful to the standalone: the consolidated Settings → Abilities
		// MCP Adapter page, the per-ability settings page, the safety-settings
		// page, and the legacy 301 redirectors that keep old bookmarks working.
		if ( is_admin() ) {
			\WickedEvolutions\McpAdapter\Admin\AdapterAdminPage::register();
			\WickedEvolutions\McpAdapter\Admin\AbilitySettingsPage::register();
			\WickedEvolutions\McpAdapter\Admin\SafetySettingsPage::register();
		}

		// ── 5. Adapter-control abilities (the 7 settings/* of the 12) ────────
		// Registered inside wp_abilities_api_init — Phase 2 of the two-phase
		// discipline. The 5 mcp-adapter/* meta-tools register via the default
		// server's register_default_abilities() (wired by McpAdapter below). Both
		// register under the `mcp-adapter` category (registered by McpAdapter's
		// register_default_category on wp_abilities_api_categories_init). These are
		// control-plane abilities in the adapter's own namespace (PRINCIPLES.md
		// Principle 3) — not WordPress business-domain abilities.
		add_action( 'wp_abilities_api_init', array( \WickedEvolutions\McpAdapter\Abilities\Settings\SettingsAbilities::class, 'register_all' ) );

		// ── 6. MCP tool validation — silently drops invalid tools ────────────
		add_filter( 'mcp_adapter_validation_enabled', '__return_true' );

		// ── 7. Default MCP server config — discovery gate (XP5) ──────────────
		// Byte-faithful to the standalone closure: the 4 meta-tool slugs plus
		// every public ability (show_in_rest with mcp.public fallback) typed
		// 'tool'. get-started is added by DefaultServerFactory's own allowlist.
		add_filter(
			'mcp_adapter_default_server_config',
			function ( $config ) {
				$tools = array(
					'mcp-adapter/discover-abilities',
					'mcp-adapter/get-ability-info',
					'mcp-adapter/execute-ability',
					'mcp-adapter/batch-execute',
				);
				foreach ( wp_get_abilities() as $name => $ability ) {
					// Discovery gate (XP5): show_in_rest with mcp.public fallback.
					$is_public = false;
					if ( method_exists( $ability, 'get_show_in_rest' ) ) {
						$show_in_rest = $ability->get_show_in_rest();
						if ( null !== $show_in_rest ) {
							$is_public = (bool) $show_in_rest;
						}
					}
					if ( ! $is_public ) {
						$meta      = $ability->get_meta();
						$is_public = (bool) ( $meta['mcp']['public'] ?? false );
					}
					if ( ! $is_public ) {
						continue;
					}
					// Default type is 'tool'; skip resources/prompts.
					$meta = $ability->get_meta();
					$type = $meta['mcp']['type'] ?? 'tool';
					if ( 'tool' !== $type ) {
						continue;
					}
					$tools[] = $name;
				}
				$config['tools'] = $tools;
				return $config;
			},
			10
		);

		// ── 8. Initialize the MCP Adapter (server built AFTER registry) ──────
		// McpAdapter::instance() defers server construction to the synthetic
		// `mcp_adapter_init` action it fires from rest_api_init:15 — strictly after
		// ability registration. Byte-faithful to the standalone plugins_loaded
		// closure.
		add_action(
			'plugins_loaded',
			function () {
				if ( ! class_exists( \WickedEvolutions\McpAdapter\Core\McpAdapter::class ) ) {
					return;
				}
				\WickedEvolutions\McpAdapter\Core\McpAdapter::instance();
			}
		);

		// ── 9. Cron intervals + OAuth cleanup + trusted-proxy refresh ────────
		// Byte-faithful to the standalone cron wiring.
		add_filter(
			'cron_schedules',
			static function ( $schedules ) {
				if ( ! isset( $schedules['abilities_mcp_weekly'] ) ) {
					$schedules['abilities_mcp_weekly'] = array(
						'interval' => 7 * DAY_IN_SECONDS,
						'display'  => __( 'Once Weekly (Abilities MCP)', 'mcp-adapter' ),
					);
				}
				if ( ! isset( $schedules[ \WickedEvolutions\McpAdapter\Auth\OAuth\OAuthCleanup::SCHEDULE ] ) ) {
					$schedules[ \WickedEvolutions\McpAdapter\Auth\OAuth\OAuthCleanup::SCHEDULE ] = array(
						'interval' => DAY_IN_SECONDS,
						'display'  => __( 'Once Daily (Abilities MCP OAuth Cleanup)', 'mcp-adapter' ),
					);
				}
				return $schedules;
			}
		);

		// Rate-limiter trusted-proxy support: weekly Cloudflare IP refresh.
		add_action(
			\WickedEvolutions\McpAdapter\RateLimit\TrustedProxyResolver::CRON_HOOK,
			array( \WickedEvolutions\McpAdapter\RateLimit\TrustedProxyResolver::class, 'refresh_cloudflare_ips' )
		);
		add_action(
			'init',
			static function () {
				if ( function_exists( 'wp_next_scheduled' ) && function_exists( 'wp_schedule_event' )
					&& ! wp_next_scheduled( \WickedEvolutions\McpAdapter\RateLimit\TrustedProxyResolver::CRON_HOOK )
				) {
					wp_schedule_event( time() + HOUR_IN_SECONDS, 'abilities_mcp_weekly', \WickedEvolutions\McpAdapter\RateLimit\TrustedProxyResolver::CRON_HOOK );
				}
			},
			20
		);

		// H-3: Daily OAuth table cleanup cron.
		add_action(
			\WickedEvolutions\McpAdapter\Auth\OAuth\OAuthCleanup::CRON_HOOK,
			array( \WickedEvolutions\McpAdapter\Auth\OAuth\OAuthCleanup::class, 'run' )
		);
		// Ensure the schedule survives plugin updates. DIVERGENCE #2: the standalone
		// ALSO called register_activation_hook( __FILE__, [ OAuthCleanup, 'schedule' ] )
		// keyed on its plugin-root file. In the consolidated plugin the activation
		// hook must key on the Mycelium plugin root (mycelium.php), not this glue
		// file — so the activation-hook scheduling is owned by mycelium.php's
		// activation seam. This init:25 handler (which the standalone added
		// PRECISELY because "activation hook only fires on first activate") schedules
		// the cleanup on every request, so the activation-hook redundancy is not
		// load-bearing here; the cron is scheduled regardless.
		add_action( 'init', array( \WickedEvolutions\McpAdapter\Auth\OAuth\OAuthCleanup::class, 'schedule' ), 25 );
	}
}
