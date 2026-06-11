<?php
/**
 * Ability Registrar — the one registration engine.
 *
 * Mycelium's single registration engine, merging the near-identical Registrars
 * of Abilities for AI and Abilities for Fluent Plugins. Eliminates boilerplate
 * from ability module files: auto-injects annotations, the permission gate, the
 * tier gate, REST visibility, and the MCP projection metadata from a compact
 * per-ability config.
 *
 * The two gates the alpha engines hard-wired to product-specific globals
 * (abilities_for_ai_pro_gate / abilities_for_ai_ability_enabled and
 * fluent_abilities_pro_gate / fluent_abilities_user_can) are INJECTED here as
 * callables. The permission store (Slot 5) and the license manager arrive in
 * later stages and plug in through the constructor; unit tests inject fakes.
 *
 * Usage:
 *   use WickedEvolutions\Mycelium\Core\Registrar;
 *   $reg = new Registrar( 'cron', 'cron', array(
 *       'capability'     => 'manage_options',
 *       'permission_gate'=> $permission_store_callable, // injected (Slot 5)
 *       'pro_gate'       => $license_manager_callable,   // injected (license)
 *   ) );
 *   $reg->read( 'cron/list-events', array(
 *       'label'        => 'List Cron Events',
 *       'description'  => 'Returns all scheduled cron events.',
 *       'input_schema' => array( ... ),
 *       'callback'     => function( $params ) { ... },
 *   ) );
 *
 * @package WickedEvolutions\Mycelium
 */

namespace WickedEvolutions\Mycelium\Core;

defined( 'ABSPATH' ) || exit;

class Registrar {

	/** @var string Module slug (e.g. 'cron', 'crm'). Operational identifier. */
	private $module;

	/**
	 * Category slug for abilities registered through this Registrar.
	 *
	 * Carried as DATA (declared by the caller), never derived from the module
	 * slug by string manipulation. This retires the `cart` -> `fluent-cart`
	 * silent-drop class: the category is whatever the manifest says it is, and
	 * WordPress drops abilities whose category was never registered, so the slug
	 * must be the real registered slug, not a guess produced by concatenation.
	 *
	 * @var string
	 */
	private $category;

	/** @var string Default WordPress capability for this module. */
	private $capability;

	/**
	 * @var callable Permission gate. Signature:
	 *   ( string $ability_name, string $module, string $op_type ): bool|\WP_Error
	 * Return true to allow; false or a \WP_Error to deny. Checked at execute
	 * time (the ability is always registered; denial happens in the callback).
	 */
	private $permission_gate;

	/**
	 * @var callable Pro / tier gate. Signature:
	 *   ( string $ability_name, callable $callback ): callable
	 * Returns the callback wrapped with a license check (or the callback
	 * unchanged for free abilities / when licensed).
	 */
	private $pro_gate;

	/**
	 * @param string     $module  Module slug (operational identifier).
	 * @param string     $category Category slug (manifest data — the real
	 *                             registered category slug for these abilities).
	 * @param array|null $args    Optional injected services and defaults:
	 *   - 'capability'      string   Default WP capability (default 'manage_options').
	 *   - 'permission_gate' callable Permission store (default: allow-all fake).
	 *   - 'pro_gate'        callable License gate (default: passthrough fake).
	 */
	public function __construct( $module, $category, $args = null ) {
		$args = is_array( $args ) ? $args : array();

		$this->module     = $module;
		$this->category   = $category;
		$this->capability = $args['capability'] ?? 'manage_options';

		// Injected permission gate. Default fake allows everything — the real
		// Slot 5 permission store plugs in at Stage 4.
		$this->permission_gate = $args['permission_gate'] ?? static function ( $ability_name, $module, $op_type ) {
			return true;
		};

		// Injected pro/tier gate. Default fake is a passthrough — the real
		// license manager plugs in later. Same shape as abilities_for_ai_pro_gate.
		$this->pro_gate = $args['pro_gate'] ?? static function ( $ability_name, $callback ) {
			return $callback;
		};
	}

	/**
	 * Register a read-only ability.
	 *
	 * readonly=true, destructive=false, idempotent=true, tier=free (overridable).
	 *
	 * @param string $name   Ability name.
	 * @param array  $config Compact config array.
	 */
	public function read( $name, $config ) {
		return $this->register( $name, $config, 'read' );
	}

	/**
	 * Register a write ability.
	 *
	 * readonly=false, destructive=false, idempotent=true, tier=pro (overridable).
	 *
	 * @param string $name   Ability name.
	 * @param array  $config Compact config array.
	 */
	public function write( $name, $config ) {
		$config = array_merge( array( 'tier' => 'pro' ), $config );
		return $this->register( $name, $config, 'write' );
	}

	/**
	 * Register a delete ability.
	 *
	 * readonly=false, destructive=true, idempotent=true, tier=pro (overridable).
	 *
	 * @param string $name   Ability name.
	 * @param array  $config Compact config array.
	 */
	public function delete( $name, $config ) {
		$config = array_merge( array( 'tier' => 'pro' ), $config );
		return $this->register( $name, $config, 'delete' );
	}

	/**
	 * Internal: build the full wp_register_ability() args from compact config.
	 *
	 * Supported $config keys:
	 *   label, description (required for prose),
	 *   callback        (required) — the execute_callback,
	 *   category        string   — override the Registrar's category (manifest data),
	 *   input_schema    array    — omit for no-arg abilities (Class A: no properties key),
	 *   output_schema   array    — included only when provided,
	 *   tier            string   — 'free' or 'pro' (default: free for read, pro for write/delete),
	 *   capability      string   — override the module's default WP capability,
	 *   annotations     array    — partial override of the auto-generated annotations,
	 *   meta            array    — merged into the top-level meta block,
	 *   ability_class   string   — custom ability class (must extend WP_Ability),
	 *   compiled        bool     — namespaced under meta.wicked_evolutions,
	 *   replaces        mixed    — namespaced under meta.wicked_evolutions.
	 *
	 * @param string $name    Ability name.
	 * @param array  $config  Compact config array.
	 * @param string $op_type Operation type: 'read', 'write', or 'delete'.
	 */
	private function register( $name, $config, $op_type ) {
		$tier       = $config['tier'] ?? ( 'read' === $op_type ? 'free' : 'pro' );
		$capability = $config['capability'] ?? $this->capability;
		$category   = $config['category'] ?? $this->category;

		// ── Callback guard (issue #9 F2) ─────────────────────────────────────
		// Reading $config['callback'] unconditionally would emit a Warning and
		// yield a null callable for a registration that omits it — no current
		// ability triggers this, but a future metadata-only / deferred-callback
		// module would, and a null execute_callback is a silent runtime fault
		// (WordPress would fatal at execute time, not register time). Guard with
		// ?? null and reject a non-callable callback explicitly with a typed
		// error so the fault surfaces at registration, named, instead of later.
		$callback = $config['callback'] ?? null;
		if ( ! is_callable( $callback ) ) {
			return new \WP_Error(
				'mycelium_missing_callback',
				sprintf(
					/* translators: 1: ability name, 2: module slug. */
					'Ability "%1$s" in the %2$s module was registered without a callable callback.',
					$name,
					$this->module
				),
				array(
					'status'  => 500,
					'ability' => $name,
					'module'  => $this->module,
				)
			);
		}

		// ── Annotations (auto-derived from operation type) ───────────────────
		$annotations = array(
			'readonly'    => 'read' === $op_type,
			'destructive' => 'delete' === $op_type,
			'idempotent'  => true,
			'permission'  => $op_type,
		);
		if ( isset( $config['annotations'] ) ) {
			$annotations = array_merge( $annotations, $config['annotations'] );
		}

		// ── Permission gate (injected; checked at execute time) ──────────────
		// Always register; deny inside the callback. The injected gate returns
		// true to allow, or false / a typed \WP_Error to deny.
		$ability_name    = $name;
		$module          = $this->module;
		$permission_gate = $this->permission_gate;
		$original_cb     = $callback;
		$callback        = static function ( $input = null ) use ( $original_cb, $permission_gate, $ability_name, $module, $op_type ) {
			$gate = $permission_gate( $ability_name, $module, $op_type );
			if ( true !== $gate ) {
				if ( $gate instanceof \WP_Error ) {
					return $gate;
				}
				return new \WP_Error(
					'mycelium_ability_disabled',
					sprintf(
						/* translators: 1: operation type, 2: module slug. */
						'%1$s permission is disabled for the %2$s module.',
						ucfirst( $op_type ),
						$module
					),
					array(
						'status'    => 403,
						'ability'   => $ability_name,
						'module'    => $module,
						'operation' => $op_type,
					)
				);
			}
			return $original_cb( $input );
		};

		// ── Pro / tier gate (injected) ───────────────────────────────────────
		if ( 'pro' === $tier ) {
			$pro_gate = $this->pro_gate;
			$callback = $pro_gate( $name, $callback );
		}

		// ── Input casting (accept-and-cast, never reject) ────────────────────
		// WordPress core passes $input as stdClass; our callbacks expect arrays.
		// When no input_schema is declared, core invokes the callback with zero
		// arguments — wrap so the callback accepts an optional $input without
		// requiring one, preventing "Too few arguments" fatals.
		$has_input_schema = ! empty( $config['input_schema'] );
		$callback         = static function ( $input = null ) use ( $callback, $has_input_schema ) {
			if ( null !== $input ) {
				$input = (array) $input;
			} elseif ( $has_input_schema ) {
				$input = array();
			}
			return $callback( $input );
		};

		// ── Meta block (Principle 7: namespaced extension keys only) ─────────
		$meta = array(
			'show_in_rest' => true,
			'mcp'          => array(
				'public' => true,
				'type'   => 'tool',
			),
			'annotations'  => $annotations,
			'tier'         => $tier,
		);

		// Mycelium-specific extension keys live under a namespaced bucket — we
		// never redefine official top-level fields (Principle 7). The alpha
		// Abilities for AI engine stored these at the top of meta; here they are
		// namespaced.
		$we = array();
		if ( array_key_exists( 'compiled', $config ) ) {
			$we['compiled'] = (bool) $config['compiled'];
		}
		if ( array_key_exists( 'replaces', $config ) ) {
			$we['replaces'] = $config['replaces'];
		}
		if ( ! empty( $we ) ) {
			$meta['wicked_evolutions'] = $we;
		}

		// Per-ability meta override merges last (still namespaced by the caller).
		if ( isset( $config['meta'] ) ) {
			$meta = array_merge( $meta, $config['meta'] );
		}

		// ── Class A retired here, once ───────────────────────────────────────
		// No-arg abilities OMIT the `properties` key entirely. The default
		// schema is { "type": "object" } — never an empty `properties` array,
		// never an object-cast-to-array. This is the single highest-leverage
		// kernel decision: WordPress core tolerates an empty properties map then
		// misbehaves silently; omitting the key is the correct shape.
		$args = array(
			'label'               => $config['label'],
			'description'         => $config['description'],
			'category'            => $category,
			'input_schema'        => $config['input_schema'] ?? array( 'type' => 'object' ),
			'execute_callback'    => $callback,
			'permission_callback' => static function () use ( $capability ) {
				return current_user_can( $capability );
			},
			'meta'                => $meta,
		);

		// Include output_schema only when provided.
		if ( isset( $config['output_schema'] ) ) {
			$args['output_schema'] = $config['output_schema'];
		}

		// ability_class passthrough (the proven WE_Multisite_Ability pattern —
		// kernel feature). Must extend WP_Ability.
		if ( isset( $config['ability_class'] ) ) {
			$args['ability_class'] = $config['ability_class'];
		}

		wp_register_ability( $name, $args );
	}
}
