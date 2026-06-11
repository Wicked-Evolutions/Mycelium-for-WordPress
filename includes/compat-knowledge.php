<?php
/**
 * Backward-Compatible Alias — the Abilities for AI NAMESPACED Registrar (Stage 5).
 *
 * The moved Knowledge Layer ability files (includes/abilities/knowledge-layer-
 * abilities.php + knowledge-tag-abilities.php) register through the alpha's
 * namespaced canonical Registrar:
 *
 *   use WickedEvolutions\AbilitiesForAI\Core\Registrar;
 *   $reg = new Registrar( 'knowledge', 'manage_options' );
 *   $reg->read( 'knowledge/list', array( ... ) );
 *
 * That is a DIFFERENT class from the global `Abilities_For_AI_Registrar` the core
 * library uses (includes/compat.php), but the SAME constructor shape and config
 * shape. This file is the namespaced analogue of that global adapter — it lives
 * in its OWN file (not inside compat.php) because compat.php is a braceless
 * global-namespace file and PHP forbids declaring a namespaced class in it.
 *
 * It is a thin ADAPTER, never a port of the alpha registration engine: it
 * preserves the alpha ( $module, $capability ) constructor and forwards
 * read/write/delete to the kernel Core\Registrar driving the same module +
 * category. Category defaults to the module slug ('knowledge'), matching the
 * alpha namespaced Registrar's own `$config['category'] ?? $this->module` default
 * (so the knowledge category — owned as manifest DATA by
 * includes/modules-knowledge.php — is the one every knowledge ability lands in);
 * a per-ability `category` override still flows through unchanged. The injected
 * permission gate is the one Slot 5 store, so the knowledge abilities are gated
 * by the same store as the rest of the registry, and compiled/replaces meta is
 * namespaced by the kernel exactly as for the core library (#7 F1). This keeps
 * the moved knowledge ability files BYTE-IDENTICAL.
 *
 * @package WickedEvolutions\Mycelium
 */

namespace WickedEvolutions\AbilitiesForAI\Core;

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( __NAMESPACE__ . '\\Registrar' ) ) {
	/**
	 * Compat adapter: the alpha Abilities for AI namespaced Registrar surface,
	 * backed by the Mycelium kernel Core\Registrar.
	 */
	class Registrar {

		/** @var \WickedEvolutions\Mycelium\Core\Registrar */
		private $registrar;

		/**
		 * @param string $module     Module slug (operational identifier).
		 * @param string $capability Default WordPress capability for the module.
		 */
		public function __construct( $module, $capability ) {
			$args = array( 'capability' => $capability );
			// Inject the ONE permission store (Slot 5) as the kernel gate. Guarded:
			// in a unit context without the host-service functions the key is
			// omitted and the Registrar's default allow-all fake applies (the prior
			// behaviour) — the SAME seam as the global Abilities_For_AI_Registrar.
			if ( \function_exists( 'mycelium_permission_gate' ) ) {
				$args['permission_gate'] = \mycelium_permission_gate();
			}
			$this->registrar = new \WickedEvolutions\Mycelium\Core\Registrar(
				$module,
				$module, // category defaults to the module slug (alpha behaviour).
				$args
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
