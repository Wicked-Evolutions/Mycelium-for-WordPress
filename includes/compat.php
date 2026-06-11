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
			$args = array( 'capability' => $capability );
			// Inject the ONE permission store (Slot 5) as the kernel gate. Guarded:
			// in a unit context without the host-service functions the key is
			// omitted and the Registrar's default allow-all fake applies (the prior
			// behaviour), so isolated Registrar tests are unaffected.
			if ( function_exists( 'mycelium_permission_gate' ) ) {
				$args['permission_gate'] = mycelium_permission_gate();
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

/*
 * ─────────────────────────────────────────────────────────────────────────────
 * Stage 5 — Knowledge Layer subsystem move: the alpha NAMESPACED Registrar shim.
 *
 * The moved Knowledge Layer ability files register through the alpha's namespaced
 * canonical Registrar (`use WickedEvolutions\AbilitiesForAI\Core\Registrar;` then
 * `new Registrar( 'knowledge', 'manage_options' )`), NOT the global
 * Abilities_For_AI_Registrar above. PHP forbids mixing a namespaced class
 * declaration into this global-namespace (braceless) file, so the namespaced
 * compat shim lives in its own file, required here. It is the exact analogue of
 * the global adapter above — same ( $module, $capability ) constructor, category
 * defaults to the module slug, the one Slot 5 permission gate injected — so the
 * moved knowledge ability files stay BYTE-IDENTICAL.
 * ─────────────────────────────────────────────────────────────────────────────
 */
require_once __DIR__ . '/compat-knowledge.php';

/*
 * ─────────────────────────────────────────────────────────────────────────────
 * Stage 2.2 — Abilities for Fluent Plugins suite move.
 *
 * The moved Fluent ability files construct `new Fluent_Abilities_Registrar(
 * $module )` (ONE argument — the module slug) and call ->read/->write/->delete
 * with the alpha's compact config shape. This is a DIFFERENT constructor
 * signature from the Abilities for AI adapter above (which takes ( $module,
 * $capability )): the Fluent alpha Registrar took only the module and derived
 * EVERYTHING else — category, capability, tier — internally.
 *
 * So, exactly as Stage 2.1 did for Abilities for AI, this is an ADAPTER, not a
 * class_alias. A bare alias to the kernel Core\Registrar (whose signature is
 * ( $module, $category, $args )) would map the Fluent alpha's single module
 * argument onto the kernel's module slot and leave category undefined — every
 * Fluent ability would land in the wrong (or a missing) category and be
 * silently dropped by WordPress.
 *
 * Category defaulting — preserved VERBATIM from the alpha Registrar
 * (`includes/class-registrar.php:110`):
 *   category = $config['category'] ?? ( strpos( $module, 'fluent' ) === 0
 *                                       ? $module : 'fluent-' . $module )
 * i.e. module 'crm' -> category 'fluent-crm', module 'cart' -> 'fluent-cart',
 * and the cross-module module 'fluent' -> category 'fluent' (already prefixed).
 * A per-ability `category` in the config still overrides, flowing through the
 * kernel Registrar unchanged (the boards/crm-extended/support/player files set
 * explicit `category` on most abilities — those pass straight through).
 *
 * Tier — the Fluent alpha hardcoded meta tier 'pro' for EVERY ability (the
 * all-pro policy). The kernel injects tier from the manifest; the Fluent
 * manifests declare tier 'pro' and the adapter forces tier 'pro' on every
 * config so the byte-faithful files (which carry no tier key) emit pro, exactly
 * as the alpha did. This is the manifest-injected tier, not ported tier-gate
 * code (the alpha's fluent_abilities_pro_gate is not on the kernel path).
 *
 * Capability / permission — the alpha used per-module
 * fluent_abilities_user_can( $module, $level ) checks (or a raw `capability`).
 * Mycelium's permission gate is the INJECTED kernel callable (default
 * passthrough until the Slot 5 permission store lands), and the WP capability
 * layer uses the module default. The adapter passes the module's default
 * capability through; a per-ability `capability` override in the config still
 * flows through the kernel Registrar.
 * ─────────────────────────────────────────────────────────────────────────────
 */
if ( ! class_exists( 'Fluent_Abilities_Registrar' ) ) {
	/**
	 * Compat adapter: the alpha Abilities for Fluent Plugins Registrar surface,
	 * backed by the Mycelium kernel Core\Registrar.
	 *
	 * Preserves the alpha 1-argument constructor ( $module ) and the
	 * read/write/delete config shape so the moved ability files register
	 * byte-faithfully. Category defaults per the alpha rule (fluent-{module},
	 * or {module} when already fluent-prefixed); tier is forced to 'pro' (the
	 * alpha all-pro policy); a per-ability `category`/`capability` override
	 * still flows through the kernel Registrar.
	 */
	class Fluent_Abilities_Registrar {

		/** @var \WickedEvolutions\Mycelium\Core\Registrar */
		private $registrar;

		/**
		 * @param string $module Module slug (e.g. 'crm', 'cart', 'fluent').
		 */
		public function __construct( $module ) {
			// Alpha default category rule (class-registrar.php:110), preserved.
			$category = ( strpos( $module, 'fluent' ) === 0 ) ? $module : 'fluent-' . $module;

			$args = array(
				// The Fluent alpha permission_callback defaulted to
				// fluent_abilities_user_can( module, level ); Mycelium's WP
				// capability layer uses manage_options as the module default
				// (the kernel Registrar default). Per-ability `capability`
				// overrides in the config still flow through.
				'capability' => 'manage_options',
			);
			// Inject the ONE permission store (Slot 5) as the kernel gate — the
			// SAME store the Fluent compat fluent_abilities_user_can() /
			// fluent_abilities_module_enabled() wrappers now consult, so the kernel
			// gate and the in-callback Fluent checks agree on one source. Guarded
			// for the unit context (see the Abilities for AI adapter above).
			if ( function_exists( 'mycelium_permission_gate' ) ) {
				$args['permission_gate'] = mycelium_permission_gate();
			}
			$this->registrar = new \WickedEvolutions\Mycelium\Core\Registrar(
				$module,
				$category,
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
			$this->registrar->read( $name, $this->force_pro( $config ) );
		}

		/**
		 * Register a write ability.
		 *
		 * @param string $name   Ability name.
		 * @param array  $config Compact config array (alpha shape).
		 */
		public function write( $name, $config ) {
			$this->registrar->write( $name, $this->force_pro( $config ) );
		}

		/**
		 * Register a delete ability.
		 *
		 * @param string $name   Ability name.
		 * @param array  $config Compact config array (alpha shape).
		 */
		public function delete( $name, $config ) {
			$this->registrar->delete( $name, $this->force_pro( $config ) );
		}

		/**
		 * Force tier 'pro' on every Fluent ability (the alpha all-pro policy:
		 * the alpha Registrar hardcoded meta tier 'pro' for read/write/delete
		 * alike). The byte-faithful files carry no `tier` key, so without this
		 * a read ability would default to the kernel's 'free' — drift from the
		 * shipped contract. An explicit `tier` in the config (none exist in the
		 * moved files) would still win.
		 *
		 * @param array $config
		 * @return array
		 */
		private function force_pro( $config ) {
			return array_merge( array( 'tier' => 'pro' ), $config );
		}
	}
}
