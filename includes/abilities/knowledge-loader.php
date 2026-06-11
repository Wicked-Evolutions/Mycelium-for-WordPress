<?php
/**
 * Knowledge Layer ability-file loader (Stage 5 — Arc 2).
 *
 * Loads the moved Knowledge Layer ability files: the .md filesystem-fallback
 * loader (knowledge-abilities.php), the 19 CRUD/session/observation/revision
 * abilities (knowledge-layer-abilities.php), and the 7 tag abilities
 * (knowledge-tag-abilities.php). Each file adds its own
 * add_action( 'wp_abilities_api_init', … ) at include time — exactly as in the
 * alpha — so the abilities register in Phase 2, after the module registry has
 * registered the `knowledge` category in Phase 1 (includes/modules-knowledge.php).
 *
 * Sibling-guard gating: identical to the Stage 2.1 core library loader. The moved
 * files self-register on wp_abilities_api_init; to keep the active-sibling guard
 * authoritative over them, the loader REQUIRES the ability files only when
 * should_register() is true. When a consolidated sibling (Abilities for AI / for
 * Fluent Plugins / MCP Adapter) is active, the files are never included and never
 * add their actions — a clean no-op, never a partial registration.
 *
 * Schema gating (byte-faithful to the alpha): knowledge-layer-abilities.php and
 * knowledge-tag-abilities.php register their CRUD abilities only when the
 * Knowledge Layer tables exist (Schema::tables_exist()); knowledge-abilities.php's
 * filesystem fallback registers only when the tables DON'T exist. That existing-
 * data gate is internal to the moved files and is preserved unchanged — so on a
 * fresh install before migration the .md fallback runs, and after migration the
 * CRUD abilities take over. The contract fixture (afa-abilities.json, 27 knowledge
 * slugs) captures the CRUD/tag set, which the dump tool produces by stubbing
 * tables_exist() true (the post-migration steady state).
 *
 * Load order: required from includes/knowledge.php (the subsystem glue) at the
 * step-7 Knowledge Layer seam, after the namespaced Registrar compat shim is
 * available (includes/compat-knowledge.php, required by includes/compat.php at
 * boot step 3).
 *
 * @package WickedEvolutions\Mycelium
 */

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'mycelium_load_knowledge_abilities' ) ) {
	/**
	 * Load the moved Knowledge Layer ability files (guard permitting).
	 *
	 * @param \WickedEvolutions\Mycelium\Core\SiblingGuard $guard The active-sibling guard.
	 * @return void
	 */
	function mycelium_load_knowledge_abilities( $guard ) {
		// Skip entirely when a consolidated sibling is active (clean short-circuit).
		if ( ! $guard->should_register() ) {
			return;
		}

		$dir = MYCELIUM_PATH . 'includes/abilities/';

		// Order mirrors the alpha main plugin file's knowledge-load order: the
		// legacy .md loader first (its own tables_exist() guard makes it a no-op
		// once tables exist), then the CRUD abilities, then the tag abilities. Each
		// file hooks wp_abilities_api_init; order is not load-bearing for
		// correctness but is kept faithful.
		require_once $dir . 'knowledge-abilities.php';
		require_once $dir . 'knowledge-layer-abilities.php';
		require_once $dir . 'knowledge-tag-abilities.php';
	}
}
