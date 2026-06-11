<?php
/**
 * Knowledge Layer module manifest (Stage 5 — Arc 2: the operational-memory move).
 *
 * Registers the ONE `knowledge` Module manifest moved with the Knowledge Layer
 * subsystem from Abilities for AI v1.9.5. The manifest carries DATA only: the
 * owned category slug (`knowledge`), the byte-faithful wp_register_ability_category()
 * args (label + description, lifted verbatim from the alpha
 * includes/knowledge-abilities.php:24-29 — the ONE core category the alpha
 * registered in its ability file rather than the central ability-categories.php),
 * the default WordPress capability, and the tier.
 *
 * Detection is null — the Knowledge Layer is Mycelium's OWN always-active core
 * surface (its operational-memory substrate), not a vendor-guarded suite. Same
 * `product_type => 'core'`, `detection => null` posture as the Stage 2.1 core
 * library manifests (includes/modules.php).
 *
 * Permission posture — preserved from the alpha (verified against the alpha
 * abilities_for_ai_permission_defaults() in includes/helpers.php): knowledge is
 * `{ read: true, write: true, delete: false }`. It is NOT a read-only module — the
 * Knowledge Layer has create/update/delete abilities (documents, sessions,
 * observations, tags). So `knowledge` is deliberately NOT in
 * Core\PermissionStore::READ_ONLY_MODULES; the store's non-read-only default is
 * exactly `{ read, write, delete:false }`, which matches the alpha default byte
 * for byte. Capability `manage_options` mirrors the second argument the moved
 * ability files pass to `new Registrar( 'knowledge', 'manage_options' )`.
 *
 * The category side is owned HERE (Phase 1, on wp_abilities_api_categories_init);
 * the ability side stays byte-faithful in the moved files
 * (includes/abilities/knowledge-*-abilities.php), which register through the
 * namespaced WickedEvolutions\AbilitiesForAI\Core\Registrar compat shim
 * (includes/compat-knowledge.php) on wp_abilities_api_init — Phase 2.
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
				'knowledge',
				array(
					'label'         => 'Knowledge Layer',
					'vendor'        => 'Wicked Evolutions',
					'ecosystem'     => 'wordpress-core',
					'product_type'  => 'core',
					'detection'     => null, // always-active core surface (operational memory).
					'capability'    => 'manage_options',
					'tier'          => 'free',
					'categories'    => array( 'knowledge' ),
					'category_args' => array(
						// Byte-faithful to the alpha knowledge-abilities.php:24-29
						// category args (label + description). The alpha's stray
						// `compiled`/`replaces` keys were never valid
						// wp_register_ability_category() args (the registry passes only
						// label + the args array through), so they are not carried.
						'knowledge' => array(
							'label'       => 'Knowledge',
							'description' => 'Domain knowledge docs that help AI understand WordPress concepts, modules, and best practices. Read-only, free tier.',
						),
					),
				)
			)
		);
	}
);
