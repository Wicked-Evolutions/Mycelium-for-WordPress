<?php
/**
 * Backward-Compatible Aliases — compat seam.
 *
 * This is the single migration point for the three consolidated plugins
 * (Abilities for AI, Abilities for Fluent Plugins, Abilities MCP Adapter).
 * Legacy class and function aliases land here so the existing ability module
 * files re-register through Mycelium without modification.
 *
 * Stage 2.1 — Abilities for AI core library move:
 *   The moved ability files construct `new Abilities_For_AI_Registrar( $module,
 *   $capability )` and call ->read/->write/->delete with the alpha's compact
 *   config shape. The kernel's Core\Registrar is the one registration engine,
 *   but its constructor signature is ( $module, $category, $args ) — category
 *   is manifest DATA, not the second positional. A bare class_alias would map
 *   the alpha's second positional (a WP capability) onto the kernel's category
 *   slot and silently corrupt every category. So the compat layer is a thin
 *   ADAPTER class, not an alias: it preserves the alpha's ( $module,
 *   $capability ) constructor and forwards read/write/delete to a kernel
 *   Core\Registrar driving the same module + category.
 *
 *   The alpha defaulted category to the module slug; the kernel takes it
 *   explicitly. The in-scope core library has category === module for every
 *   Registrar-constructed module (the one divergent slug, `suite/get-status`,
 *   is a direct wp_register_ability call carrying its own explicit category),
 *   so the adapter passes category = module and per-ability `category`
 *   overrides still flow through unchanged.
 *
 *   Behaviour the kernel now owns (wrappers over kernel services):
 *     - compiled/replaces meta is namespaced under meta['wicked_evolutions']
 *       by the kernel (#7 F1) instead of the alpha's top-level placement.
 *     - the permission gate and the tier/pro gate are INJECTED kernel callables
 *       (default passthrough until the permission store / license manager land);
 *       the alpha's product-specific globals are not reintroduced here.
 *     - the ability_disabled error code is emitted by the kernel as
 *       mycelium_ability_disabled (#7 F2).
 *
 * Load order: after the autoloader and the ported support helpers, before any
 * moved ability file (which constructs the adapter at include time).
 *
 * @package WickedEvolutions\Mycelium
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'Abilities_For_AI_Registrar' ) ) {
	/**
	 * Compat adapter: the alpha Abilities for AI Registrar surface, backed by
	 * the Mycelium kernel Core\Registrar.
	 *
	 * Preserves the alpha 2-argument constructor ( $module, $capability ) and
	 * the read/write/delete config shape so the moved ability files register
	 * byte-faithfully. Category defaults to the module slug (the alpha default);
	 * a per-ability `category` in the config still overrides it through the
	 * kernel Registrar.
	 */
	class Abilities_For_AI_Registrar {

		/** @var \WickedEvolutions\Mycelium\Core\Registrar */
		private $registrar;

		/**
		 * @param string $module     Module slug (operational identifier).
		 * @param string $capability Default WordPress capability for the module.
		 */
		public function __construct( $module, $capability ) {
			$this->registrar = new \WickedEvolutions\Mycelium\Core\Registrar(
				$module,
				$module, // category defaults to the module slug (alpha behaviour).
				array( 'capability' => $capability )
			);
		}

		/**
		 * Register a read-only ability.
		 *
		 * @param string $name   Ability name.
		 * @param array  $config Compact config array (alpha shape).
		 */
		public function read( $name, $config ) {
			$this->registrar->read( $name, $config );
		}

		/**
		 * Register a write ability.
		 *
		 * @param string $name   Ability name.
		 * @param array  $config Compact config array (alpha shape).
		 */
		public function write( $name, $config ) {
			$this->registrar->write( $name, $config );
		}

		/**
		 * Register a delete ability.
		 *
		 * @param string $name   Ability name.
		 * @param array  $config Compact config array (alpha shape).
		 */
		public function delete( $name, $config ) {
			$this->registrar->delete( $name, $config );
		}
	}
}
