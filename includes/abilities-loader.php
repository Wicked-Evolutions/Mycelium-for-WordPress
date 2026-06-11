<?php
/**
 * Core ability-library loader (Stage 2.1).
 *
 * Loads the moved Abilities for AI core library: first the ported support
 * helpers (the compat globals the moved ability files call), then the 24
 * byte-faithful ability module files. Each ability file adds its own
 * add_action( 'wp_abilities_api_init', ... ) at include time — exactly as in
 * the alpha — so the abilities register in Phase 2, after the module registry
 * has registered their categories in Phase 1.
 *
 * Sibling-guard gating: the moved files self-register on wp_abilities_api_init.
 * To keep the active-sibling guard authoritative over them too (a still-active
 * Abilities for AI / Fluent Plugins / MCP Adapter sibling owns the registry
 * this request), the loader REQUIRES the ability files only when should_register()
 * is true. When a sibling is active, the files are never included and never add
 * their actions — a clean no-op, never a partial registration, matching the
 * kernel's own guarded Phase 1 / Phase 2 callbacks. The support helpers load
 * unconditionally: they define functions only, register nothing, and other
 * subsystems may read them.
 *
 * Load order: required from mycelium.php at boot step 3 (compat seam), after
 * includes/compat.php (the Abilities_For_AI_Registrar adapter) and before the
 * two registration-phase hooks fire on init.
 *
 * @package WickedEvolutions\Mycelium
 */

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'mycelium_load_core_ability_library' ) ) {
	/**
	 * Load the support helpers and (guard permitting) the moved ability files.
	 *
	 * @param \WickedEvolutions\Mycelium\Core\SiblingGuard $guard The active-sibling guard.
	 * @return void
	 */
	function mycelium_load_core_ability_library( $guard ) {
		$dir = MYCELIUM_PATH . 'includes/abilities/';

		// ── Support helpers (compat globals) — always loaded ─────────────────
		// Pure function libraries the moved ability callbacks call: schema
		// builders (abilities_for_ai_schema_*), block helpers
		// (abilities_for_ai_*_block*), and shared utilities (wp_abilities_*,
		// abilities_for_ai_safe_value / require_editable_post / get_permissions /
		// module_labels, …). They register nothing on their own.
		require_once $dir . 'support/helpers.php';
		require_once $dir . 'support/schemas.php';
		require_once $dir . 'support/block-helpers.php';

		// WE_Multisite_Ability — custom WP_Ability subclass the content + multisite
		// modules pass as their `ability_class` (kernel feature; the Registrar
		// passes it through to wp_register_ability). Guarded on WP_Ability so a
		// stub/unit context without WordPress core does not fatal — the moved files
		// only reference the class name as a string at registration time.
		if ( class_exists( 'WP_Ability' ) ) {
			require_once $dir . 'support/class-multisite-ability.php';
		}

		// ── Moved ability modules — guarded ──────────────────────────────────
		// Each file adds its own wp_abilities_api_init action. Skip entirely when
		// a consolidated sibling is active (the guard's clean short-circuit).
		if ( ! $guard->should_register() ) {
			return;
		}

		// Load order mirrors the alpha main plugin file's core-library order
		// (status first, then the rest). Order is not load-bearing for
		// correctness — every file hooks the same wp_abilities_api_init — but is
		// kept faithful. Suite + Knowledge Layer files are excluded from Stage 2.1.
		$files = array(
			'status-abilities.php',
			'content-abilities.php',
			'taxonomy-abilities.php',
			'plugin-abilities.php',
			'media-abilities.php',
			'user-abilities.php',
			'comment-abilities.php',
			'menu-abilities.php',
			'blocks-abilities.php',
			'patterns-abilities.php',
			'meta-abilities.php',
			'settings-abilities.php',
			'site-health-abilities.php',
			'transients-abilities.php',
			'cron-abilities.php',
			'themes-abilities.php',
			'theme-enqueue-abilities.php',
			'rest-discovery-abilities.php',
			'rewrite-abilities.php',
			'filesystem-abilities.php',
			'revision-abilities.php',
			'multisite-abilities.php',
			'diagnostic-abilities.php',
			'editorial-abilities.php',
		);

		foreach ( $files as $file ) {
			require_once $dir . $file;
		}
	}
}
