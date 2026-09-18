<?php
/**
 * Knowledge Layer subsystem boot wiring (Stage 5 — Arc 2: operational memory).
 *
 * The DELIBERATELY-DIVERGED glue file of the Knowledge Layer move — the analogue
 * of includes/mcp-adapter.php for the adapter. The 19 moved src/AbilitiesForAI/
 * Knowledge/** classes are BYTE-IDENTICAL to the alpha v1.9.5 source (only their
 * PSR-4 base dir changed: src/ -> src/AbilitiesForAI/, namespace
 * WickedEvolutions\AbilitiesForAI\ preserved). The moved ability files
 * (includes/abilities/knowledge-*-abilities.php) and the REST registrar
 * (knowledge-rest.php) are byte-identical too. This file replaces the alpha main
 * plugin's inline Knowledge boot block with subsystem boot wiring inside
 * Mycelium's kernel. It must diverge — it is bootstrap glue, not a registered
 * ability or a moved class. Each divergence from the alpha boot is flagged inline.
 *
 * What it wires (byte-faithful to the alpha abilities-for-ai.php boot block):
 *   - Schema migration on plugins_loaded:5 (Schema::maybe_migrate()) — the
 *     existing-data-safe path: dbDelta is idempotent and version-gated, so an
 *     existing site's kl_* data reads back unchanged and no destructive migration
 *     runs. Schema::up() + Seeder::seed() also run on the activation seam and on
 *     wp_initialize_site:200 (new multisite subsite), exactly as the alpha.
 *   - The moved knowledge ability files (Phase 2 registration through the
 *     namespaced Registrar compat shim) via includes/abilities/knowledge-loader.php.
 *   - The REST controllers (abilities-kl/v1, 21 routes) via knowledge-rest.php
 *     on rest_api_init, gated on Schema::tables_exist() — byte-faithful.
 *   - The kl_activity / kl_boundary table sink (Observability\TableSink) swapped
 *     in for the Stage 1 NullSink via the mycelium_observability_sink filter. This
 *     is the issue #6 seam closing: the Stage 1 ActivityListener stays the ONE
 *     listener; the sink is the new write destination. NO second set of listeners.
 *   - The Knowledge Layer SPA assets enqueued on the cockpit Knowledge submenu
 *     page (assets only — no UI redesign).
 *
 * Boot gating (light coexistence): the SiblingGuard short-circuit FIRST — when a
 * standalone Abilities for AI is still active it owns the Knowledge surface this
 * request (its own Schema migration + loggers + REST run), so Mycelium stands down
 * cleanly (no double migration over the kl_* tables, no double REST registration,
 * no double sink). Invoked from mycelium.php's step-7 Knowledge Layer seam, after
 * the SiblingGuard boots (step 4b) so should_register() is authoritative.
 *
 * @package WickedEvolutions\Mycelium
 */

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'mycelium_boot_knowledge_layer' ) ) {
	/**
	 * Boot the Knowledge Layer subsystem (guard permitting).
	 *
	 * @param \WickedEvolutions\Mycelium\Core\SiblingGuard $guard The active-sibling guard.
	 * @return void
	 */
	function mycelium_boot_knowledge_layer( $guard ) {
		// ── 1. Sibling-guard short-circuit FIRST ─────────────────────────────
		// A still-active standalone Abilities for AI owns the Knowledge surface
		// this request. Standing down avoids a double Schema migration over the
		// kl_* tables, a double REST registration, and a double sink. Clean no-op.
		if ( ! $guard->should_register() ) {
			return;
		}

		$inc = MYCELIUM_PATH . 'includes/';

		// ── 2. Schema migration — existing-data-safe ─────────────────────────
		// plugins_loaded:5, byte-faithful to the alpha. version_compare-gated +
		// dbDelta-idempotent: an existing site's kl_schema_version (e.g. '0.7.0')
		// equals Schema::VERSION, so maybe_migrate() is a no-op and existing rows
		// read back unchanged. A site below VERSION migrates additively (the alpha
		// migration chain is preserved EXACTLY in the moved Schema.php — no
		// destructive change). Guarded on the moved class existing.
		if ( class_exists( \WickedEvolutions\AbilitiesForAI\Knowledge\Schema::class ) ) {
			add_action(
				'plugins_loaded',
				static function () {
					\WickedEvolutions\AbilitiesForAI\Knowledge\Schema::maybe_migrate();
				},
				5
			);

			// New multisite subsite: create tables + seed (byte-faithful to the
			// alpha wp_initialize_site:200 handler, minus the legacy
			// abilities_for_ai_permissions default-set — Mycelium's one permission
			// store owns per-site defaults, ledger Slot 5).
			add_action(
				'wp_initialize_site',
				static function ( $new_site ) {
					if ( ! is_object( $new_site ) || ! isset( $new_site->blog_id ) ) {
						return;
					}
					switch_to_blog( (int) $new_site->blog_id );
					try {
						$schema_ready = \WickedEvolutions\AbilitiesForAI\Knowledge\Schema::up();
						if ( $schema_ready && class_exists( \WickedEvolutions\AbilitiesForAI\Knowledge\Seeder::class ) ) {
							\WickedEvolutions\AbilitiesForAI\Knowledge\Seeder::seed();
						}
					} finally {
						restore_current_blog();
					}
				},
				200
			);
		}

		// ── 3. The kl_activity / kl_boundary table sink (issue #6 seam) ──────
		// Swap the Stage 1 NullSink for the real TableSink. The ActivityListener
		// (booted at mycelium.php step 4a on plugins_loaded:5) reads this filter,
		// so the table sink must be wired BEFORE that listener constructs. This
		// file is required at step 7, but the filter is registered now and the
		// listener reads it inside its own plugins_loaded:5 closure — same hook,
		// and add_filter here (at include time, before plugins_loaded fires)
		// is in place when the listener resolves the sink. DIVERGENCE: the alpha
		// had the loggers self-subscribe to the hooks; Mycelium routes through the
		// ONE kernel listener + this sink (no double-capture). The byte-faithful
		// standalone activity-logger.php / boundary-logger.php are MOVED into the
		// repo (includes/abilities/) as the preserved table-write contract +
		// v0.6.0 detection helpers, but are NOT required here — wiring them would
		// add a second listener set. BoundaryEventLogger (a moved class) IS used by
		// the sink for the byte-faithful kl_boundary mapping.
		add_filter(
			'mycelium_observability_sink',
			static function ( $sink ) {
				return new \WickedEvolutions\Mycelium\Observability\TableSink();
			}
		);

		// ── 4. Knowledge ability files (Phase 2) ─────────────────────────────
		// Loaded through the guarded loader; each file self-hooks
		// wp_abilities_api_init. Categories are registered in Phase 1 by the
		// knowledge module manifest (includes/modules-knowledge.php).
		require_once $inc . 'abilities/knowledge-loader.php';
		if ( function_exists( 'mycelium_load_knowledge_abilities' ) ) {
			mycelium_load_knowledge_abilities( $guard );
		}

		// ── 5. REST controllers (abilities-kl/v1) ────────────────────────────
		// knowledge-rest.php self-hooks rest_api_init, gated on tables_exist().
		// Byte-faithful — the 7 controllers + 21 routes register unchanged.
		require_once $inc . 'abilities/knowledge-rest.php';

		// ── 6. SPA assets on the cockpit Knowledge page (assets only) ────────
		if ( is_admin() ) {
			add_action( 'admin_enqueue_scripts', 'mycelium_enqueue_knowledge_spa' );
		}
	}
}

if ( ! function_exists( 'mycelium_enqueue_knowledge_spa' ) ) {
	/**
	 * Enqueue the Knowledge Layer Vue SPA on the cockpit Knowledge submenu page.
	 *
	 * Assets only — no UI redesign (the cockpit IA from Stage 4 is unchanged). The
	 * built bundle (admin/kl/js/app.js + css/style.css) is byte-identical to the
	 * alpha. DIVERGENCE from the alpha admin/knowledge-layer.php: the alpha
	 * registered its OWN submenu (abilities-for-ai-knowledge) and rendered its own
	 * #abilities-kl-app div; Mycelium's cockpit (Stage 4) already owns the
	 * Knowledge submenu (slug mycelium-knowledge), so this only ENQUEUES on that
	 * page — the standalone admin page class is NOT moved. The asset URLs use
	 * MYCELIUM_URL / MYCELIUM_VERSION (not ABILITIES_FOR_AI_* — those are
	 * SiblingGuard detection signals). The localized `abilitiesKL` object name +
	 * its REST url/nonce/auth shape are byte-faithful so the unchanged bundle
	 * reads its config. The cockpit Knowledge mount div carries the
	 * `#abilities-kl-app` id the built bundle mounts to (CockpitShell renders it).
	 *
	 * @param string $hook The current admin page hook suffix.
	 * @return void
	 */
	function mycelium_enqueue_knowledge_spa( $hook ) {
		// Only on the cockpit Knowledge submenu page. The hook suffix for a
		// submenu of the `mycelium` top-level is
		// "mycelium_page_mycelium-knowledge" (and the network-admin variant).
		if ( false === strpos( (string) $hook, \WickedEvolutions\Mycelium\Admin\CockpitShell::SUBPAGE_KNOWLEDGE ) ) {
			return;
		}

		$kl_url = MYCELIUM_URL . 'admin/kl/';

		wp_enqueue_style(
			'mycelium-kl-app',
			$kl_url . 'css/style.css',
			array(),
			MYCELIUM_VERSION
		);

		wp_register_script(
			'mycelium-kl-app',
			$kl_url . 'js/app.js',
			array(),
			MYCELIUM_VERSION,
			true
		);

		// Byte-faithful `abilitiesKL` localized object (the unchanged bundle reads it).
		wp_localize_script(
			'mycelium-kl-app',
			'abilitiesKL',
			array(
				'rest'      => array(
					'url'   => rest_url( 'abilities-kl/v1' ),
					'nonce' => wp_create_nonce( 'wp_rest' ),
				),
				// Keep the PHP shell's primary state on Knowledge when a future
				// Knowledge view uses this canonical hash-route base.
				'admin_url' => admin_url( 'admin.php?page=' . \WickedEvolutions\Mycelium\Admin\CockpitShell::SUBPAGE_KNOWLEDGE . '&mycelium_area=knowledge#/' ),
				'auth'      => array(
					'user_id'  => get_current_user_id(),
					'can_edit' => current_user_can( 'manage_options' ),
				),
				'version'   => MYCELIUM_VERSION,
			)
		);

		wp_enqueue_script( 'mycelium-kl-app' );
	}
}
