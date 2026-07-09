<?php
/**
 * Skills + Agents module manifests (Stage 6 — issue #17).
 *
 * Registers the two NEW Mycelium-native modules whose abilities manage Skills
 * and Agents as first-class stored assets: `skills` and `agents`. These are the
 * FIRST genuinely-new product surface (Arc 2's final stage authors new contracts
 * rather than preserving inherited ones).
 *
 * The manifests carry DATA only (the same inert-manifest discipline as
 * includes/modules.php and includes/modules-knowledge.php): each owns one
 * category slug (`skills` / `agents`), declares its byte-stable
 * wp_register_ability_category() args, the default WordPress capability, and the
 * tier. Detection is null — Skills and Agents are Mycelium's OWN always-active
 * surfaces (they manage documents in the kl_documents table the Knowledge Layer
 * owns), not vendor-guarded suites. Same `product_type => 'core'`, `detection =>
 * null` posture as the core library + Knowledge Layer manifests.
 *
 * ── Why these two modules matter to the Slot 5/6 machinery ────────────────────
 * Core\PermissionStore derives its known-module set (and therefore its
 * permission defaults) from the live ModuleRegistry — NOT from a hardcoded table
 * (the $source_map fix). Registering these two manifests is therefore the ONLY
 * step needed for the store to gate the new abilities: `skills` and `agents`
 * become known modules automatically, picking up the non-read-only default
 * `{ read:true, write:true, delete:false }` (the abilities are read=free,
 * write=pro per the Registrar's op-type tier defaults, with create/update being
 * writes and archive being a delete). This is the Slot 6 machinery proving
 * itself on new surface: a new module cannot ship ungated, because it cannot
 * ship without a manifest. PermissionStoreNewModulesTest verifies the
 * derivation includes both, and the runtime scope catalog + drift test pick them
 * up with no edit to either.
 *
 * Capability `manage_options` mirrors the second argument the Stage 6 ability
 * files pass to `new Registrar( 'skills'|'agents', 'manage_options' )`.
 *
 * The category side is owned HERE (Phase 1, on wp_abilities_api_categories_init);
 * the ability side lives in the Stage 6 ability files
 * (includes/abilities/skills-abilities.php + agents-abilities.php), which
 * register through the kernel Core\Registrar on wp_abilities_api_init — Phase 2.
 *
 * @package WickedEvolutions\Mycelium
 */

defined( 'ABSPATH' ) || exit;

use WickedEvolutions\Mycelium\Core\Module;
use WickedEvolutions\Mycelium\Core\ModuleRegistry;

add_action(
	'mycelium_register_modules',
	/**
	 * @param ModuleRegistry $registry
	 */
	static function ( ModuleRegistry $registry ) {
		$registry->register(
			new Module(
				'skills',
				array(
					'label'         => 'Skills',
					'vendor'        => 'Wicked Evolutions',
					'ecosystem'     => 'wordpress-core',
					'product_type'  => 'core',
					'detection'     => null, // always-active Mycelium-native surface.
					'capability'    => 'manage_options',
					'tier'          => 'free',
					'categories'    => array( 'skills' ),
					'category_args' => array(
						'skills' => array(
							'label'       => 'Skills',
							'description' => 'Manage Skills as first-class stored assets — stored procedures in the convergent SKILL.md format (frontmatter + prose), with required-ability resolution and curation metadata.',
						),
					),
				)
			)
		);

		$registry->register(
			new Module(
				'agents',
				array(
					'label'         => 'Agents',
					'vendor'        => 'Wicked Evolutions',
					'ecosystem'     => 'wordpress-core',
					'product_type'  => 'core',
					'detection'     => null, // always-active Mycelium-native surface.
					'capability'    => 'manage_options',
					'tier'          => 'free',
					'categories'    => array( 'agents' ),
					'category_args' => array(
						'agents' => array(
							'label'       => 'Agents',
							'description' => 'Manage Agents as first-class stored assets — definitions binding role, ability scope (allowed minus denied, with category wildcards), assigned skills, and approval policy. Scope resolves against the live registry.',
						),
					),
				)
			)
		);

		// Abilities — the Stage C7 ability-layer discovery/call pair. The search
		// ability is read-only discovery over the live registry; the call ability
		// is a governed wrapper recognized by TurnEngine as a meta-dispatcher, so
		// agents still pass through scope + approval before execution.
		$registry->register(
			new Module(
				'abilities',
				array(
					'label'         => 'Abilities',
					'vendor'        => 'Wicked Evolutions',
					'ecosystem'     => 'wordpress-core',
					'product_type'  => 'core',
					'detection'     => null,
					'capability'    => 'manage_options',
					'tier'          => 'free',
					'categories'    => array( 'abilities' ),
					'category_args' => array(
						'abilities' => array(
							'label'       => 'Abilities',
							'description' => 'Discover and call registered WordPress abilities through Mycelium-native control-plane tools. Calls made by agents are governed by TurnEngine scope and approval gates before execution.',
						),
					),
				)
			)
		);

		// Approvals — the operator surface for the approvals-with-memory gate
		// (Stage 7b — issue #21). Remembered allow/deny decisions stored as
		// approval-grant documents over kl_documents (no new tables). Same
		// always-active core posture as skills + agents.
		$registry->register(
			new Module(
				'approvals',
				array(
					'label'         => 'Approvals',
					'vendor'        => 'Wicked Evolutions',
					'ecosystem'     => 'wordpress-core',
					'product_type'  => 'core',
					'detection'     => null, // always-active Mycelium-native surface.
					'capability'    => 'manage_options',
					'tier'          => 'free',
					'categories'    => array( 'approvals' ),
					'category_args' => array(
						'approvals' => array(
							'label'       => 'Approvals',
							'description' => 'Manage remembered approval decisions (allow/deny) for agents — the operator surface for the approvals-with-memory gate. Decisions compose atop scope + capabilities; they never widen scope or bypass an ability\'s permission check.',
						),
					),
				)
			)
		);

		// Jobs + Chat — the Stage 7c TurnEngine surfaces (issue #23). agent-job
		// definitions (scheduled autonomous runs) and chat sessions (the admin
		// operator door) are stored over kl_documents (no new tables); a JobRunner
		// runs jobs on WP-Cron under a non-interactive approval posture. Same
		// always-active core posture as skills + agents + approvals.
		$registry->register(
			new Module(
				'jobs',
				array(
					'label'         => 'Jobs',
					'vendor'        => 'Wicked Evolutions',
					'ecosystem'     => 'wordpress-core',
					'product_type'  => 'core',
					'detection'     => null, // always-active Mycelium-native surface.
					'capability'    => 'manage_options',
					'tier'          => 'free',
					'categories'    => array( 'jobs' ),
					'category_args' => array(
						'jobs' => array(
							'label'       => 'Jobs',
							'description' => 'Manage agent jobs — scheduled autonomous runs that bind an agent to an objective and a schedule. A job runs on WP-Cron under a non-interactive approval posture (a deferred write is denied-and-recorded, never an indefinite pause) and delivers its result to a configured destination.',
						),
					),
				)
			)
		);

		$registry->register(
			new Module(
				'chat',
				array(
					'label'         => 'Chat',
					'vendor'        => 'Wicked Evolutions',
					'ecosystem'     => 'wordpress-core',
					'product_type'  => 'core',
					'detection'     => null, // always-active Mycelium-native surface.
					'capability'    => 'manage_options',
					'tier'          => 'free',
					'categories'    => array( 'chat' ),
					'category_args' => array(
						'chat' => array(
							'label'       => 'Chat',
							'description' => 'The cockpit chat surface — an admin runs an agent under their own identity and an interactive approval posture (a deferred write is a real pause the admin answers, persisted as a remembered grant). Sessions + turns are stored over kl_documents.',
						),
					),
				)
			)
		);
	}
);
