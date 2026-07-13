<?php
/**
 * Skills + Agents management ability-file loader (Stage 6 — issue #17).
 *
 * Loads the two NEW Mycelium-native ability files (skills-abilities.php +
 * agents-abilities.php). Each adds its own add_action( 'wp_abilities_api_init',
 * ... ) at include time, so the abilities register in Phase 2, after the module
 * registry has registered the `skills` and `agents` categories in Phase 1
 * (includes/modules-skills-agents.php).
 *
 * Sibling-guard gating: identical to the Stage 2.1 core library + Stage 5
 * Knowledge Layer loaders. The files self-register on wp_abilities_api_init; to
 * keep the active-sibling guard authoritative, the loader REQUIRES them only
 * when should_register() is true. When a consolidated sibling is active, the
 * files are never included and never add their actions — a clean no-op, never a
 * partial registration.
 *
 * UNLIKE the Knowledge Layer CRUD abilities, these do NOT gate on
 * Schema::tables_exist(): the management abilities register unconditionally so
 * they are visible in the registry (and the contract fixture) even before
 * migration. Their CALLBACKS operate on the kl_documents table through the
 * Document model, which is the same existing-data-safe table the Knowledge Layer
 * owns — a call before tables exist returns a WP_Error from the model, never a
 * fatal. Registering them unconditionally keeps the Mycelium-native contract
 * surface stable (the fixture is the contract).
 *
 * Load order: required from mycelium.php at the step-7 seam, after the namespaced
 * Knowledge models are autoloadable and the sibling guard has booted.
 *
 * @package WickedEvolutions\Mycelium
 */

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'mycelium_load_skills_agents_abilities' ) ) {
	/**
	 * Load the Skills + Agents management ability files (guard permitting).
	 *
	 * @param \WickedEvolutions\Mycelium\Core\SiblingGuard $guard The active-sibling guard.
	 * @return void
	 */
	function mycelium_load_skills_agents_abilities( $guard ) {
		// Skip entirely when a consolidated sibling is active (clean short-circuit).
		if ( ! $guard->should_register() ) {
			return;
		}

		$dir = MYCELIUM_PATH . 'includes/abilities/';
		require_once $dir . 'skills-abilities.php';
		require_once $dir . 'agents-abilities.php';
		// Stage C7 — ability-layer discovery + governed call wrapper.
		require_once $dir . 'ability-discovery-abilities.php';
		// Stage 7b — the operator surface for the approvals-with-memory gate.
		require_once $dir . 'approvals-abilities.php';
		// Stage 7c — the TurnEngine surfaces: scheduled jobs + the cockpit chat door.
		require_once $dir . 'jobs-abilities.php';
		require_once $dir . 'chat-abilities.php';
		// Stage B1 — the provider CREDENTIALS surface (get/set provider key over
		// the core-Connectors store). Registers into the existing always-active
		// `settings` module/category (includes/modules.php); no new manifest.
		require_once $dir . 'provider-settings-abilities.php';
		// Stage B2 stitch — the MODEL PICKER + DEFAULT + per-agent-model surface
		// (get-models / set-default-model / set-agent-model) over the B2 model
		// services (ModelCatalog, ModelSettings, FallbackPolicy). Same reused
		// `settings` module/category; requires agents-abilities.php's
		// mycelium_agent_find() to already be defined (required above).
		require_once $dir . 'model-settings-abilities.php';
		// Issue #62 — disabled-by-default authenticated Fluent Messaging bridge
		// configuration and safe manual retry, in the existing settings category.
		require_once $dir . 'member-messaging-settings-abilities.php';
	}
}
