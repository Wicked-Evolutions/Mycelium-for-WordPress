<?php
/**
 * Module manifest — a single consolidated capability surface.
 *
 * A Module is the declarative description of one capability area Mycelium can
 * register: where it comes from (vendor + ecosystem — metadata, never the
 * technical unit), how it is detected on the host (a constant or a class — see
 * the detection note below), which ability categories it owns, and the
 * permission / tier / UI / bridge defaults the (later) cockpit and permission
 * store read.
 *
 * The manifest carries DATA only. It does not register anything itself — the
 * Core\ModuleRegistry resolves detection and drives the two-phase WordPress
 * Abilities API registration (categories on wp_abilities_api_categories_init,
 * abilities on wp_abilities_api_init). Keeping the manifest inert keeps the
 * silent-drop class (a category slug guessed by string concatenation) dead:
 * the categories a module owns are exactly the slugs declared here.
 *
 * Detection — constants preferred. The Abilities for Fluent Plugins lesson:
 * plugin load order is not guaranteed and autoloaders vary, so class_exists()
 * is unreliable at detection time. A guarded version constant (e.g.
 * FLUENTCRM_PLUGIN_VERSION) is the stable signal. The manifest supports both
 * via the `detection` shape — `type` is 'constant' (default) or 'class', and
 * `name` is the constant or fully-qualified class name. A null detection means
 * the module is always active (Mycelium's own core surfaces).
 *
 * @package WickedEvolutions\Mycelium\Core
 */

namespace WickedEvolutions\Mycelium\Core;

defined( 'ABSPATH' ) || exit;

class Module {

	/** @var string Module slug — operational identifier (e.g. 'crm', 'content'). */
	private $slug;

	/** @var string Human-readable label. */
	private $label;

	/**
	 * @var array Source metadata. Keys:
	 *   - 'vendor'    string|null  The vendor (e.g. 'WPManageNinja', 'Wicked Evolutions').
	 *   - 'ecosystem' string|null  The ecosystem/family (e.g. 'fluent', 'wordpress-core').
	 * Vendor and ecosystem are METADATA, never the technical unit — a module is
	 * detected by its constant/class, not by who ships it.
	 */
	private $source;

	/** @var string product_type: 'core' | 'plugin' | 'theme' | 'extension' | 'workflow'. */
	private $product_type;

	/**
	 * @var array|null Detection shape, or null for always-active modules. Keys:
	 *   - 'type'     string    'constant' (default, preferred), 'class', or 'callable'.
	 *   - 'name'     string    The constant name or fully-qualified class name
	 *                          (constant/class types).
	 *   - 'callback' callable  A predicate returning bool (callable type) — for
	 *                          detection rules that are not a single constant or
	 *                          class, e.g. the Fluent cross-module "any product
	 *                          active" rule. Constants stay preferred; callable
	 *                          is reserved for genuinely composite rules.
	 */
	private $detection;

	/** @var string[] Ability category slugs this module owns (the real registered slugs). */
	private $categories;

	/**
	 * @var array Per-category registration args, keyed by category slug. Each value
	 * is the array passed to wp_register_ability_category() (label + description).
	 * Optional — a category with no args here registers with just its slug + label.
	 */
	private $category_args;

	/** @var string Default WordPress capability for this module's abilities. */
	private $capability;

	/** @var string Default tier for this module: 'free' or 'pro'. */
	private $tier;

	/** @var array UI metadata for the (later) cockpit — opaque to the kernel. */
	private $ui;

	/** @var array Bridge / MCP exposure metadata — opaque to the kernel. */
	private $bridge;

	/**
	 * @param string $slug   Module slug (operational identifier).
	 * @param array  $args   Manifest fields:
	 *   - 'label'         string       Human-readable label (default: the slug).
	 *   - 'vendor'        string|null  Vendor metadata.
	 *   - 'ecosystem'     string|null  Ecosystem/family metadata.
	 *   - 'product_type'  string       core|plugin|theme|extension|workflow (default 'plugin').
	 *   - 'detection'     array|null   { type: constant|class, name: string }, or null = always active.
	 *   - 'categories'    string[]     Owned category slugs.
	 *   - 'category_args' array        Per-slug wp_register_ability_category() args.
	 *   - 'capability'    string       Default WP capability (default 'manage_options').
	 *   - 'tier'          string       Default tier 'free'|'pro' (default 'free').
	 *   - 'ui'            array        Cockpit UI metadata (opaque).
	 *   - 'bridge'        array        Bridge/MCP exposure metadata (opaque).
	 */
	public function __construct( $slug, $args = array() ) {
		$args = is_array( $args ) ? $args : array();

		$this->slug          = $slug;
		$this->label         = $args['label'] ?? $slug;
		$this->source        = array(
			'vendor'    => $args['vendor'] ?? null,
			'ecosystem' => $args['ecosystem'] ?? null,
		);
		$this->product_type  = $args['product_type'] ?? 'plugin';
		$this->detection     = $this->normalize_detection( $args['detection'] ?? null );
		$this->categories    = array_values( $args['categories'] ?? array() );
		$this->category_args = $args['category_args'] ?? array();
		$this->capability    = $args['capability'] ?? 'manage_options';
		$this->tier          = $args['tier'] ?? 'free';
		$this->ui            = $args['ui'] ?? array();
		$this->bridge        = $args['bridge'] ?? array();
	}

	/**
	 * Normalize the detection arg into { type, name } or null.
	 *
	 * Accepts the array shape directly, or a bare string (treated as a constant
	 * name — the preferred form). Null stays null (always-active module).
	 *
	 * @param array|string|null $detection
	 * @return array|null
	 */
	private function normalize_detection( $detection ) {
		if ( null === $detection ) {
			return null;
		}
		if ( is_string( $detection ) ) {
			return array(
				'type' => 'constant',
				'name' => $detection,
			);
		}
		// Callable detection: a composite predicate (e.g. the Fluent cross-module
		// "any product active" rule). Carried as DATA the registry resolves the
		// same way as constant/class detection.
		if ( is_array( $detection ) && 'callable' === ( $detection['type'] ?? null )
			&& isset( $detection['callback'] ) ) {
			return array(
				'type'     => 'callable',
				'callback' => $detection['callback'],
			);
		}
		if ( is_array( $detection ) && isset( $detection['name'] ) ) {
			$type = $detection['type'] ?? 'constant';
			return array(
				'type' => 'class' === $type ? 'class' : 'constant',
				'name' => $detection['name'],
			);
		}
		return null;
	}

	/** @return string Module slug. */
	public function slug() {
		return $this->slug;
	}

	/** @return string Human-readable label. */
	public function label() {
		return $this->label;
	}

	/** @return array { vendor, ecosystem } source metadata. */
	public function source() {
		return $this->source;
	}

	/** @return string product_type. */
	public function product_type() {
		return $this->product_type;
	}

	/** @return array|null Detection shape, or null for always-active. */
	public function detection() {
		return $this->detection;
	}

	/** @return string[] Owned category slugs. */
	public function categories() {
		return $this->categories;
	}

	/** @return array Per-slug category registration args. */
	public function category_args() {
		return $this->category_args;
	}

	/** @return string Default WP capability. */
	public function capability() {
		return $this->capability;
	}

	/** @return string Default tier. */
	public function tier() {
		return $this->tier;
	}

	/** @return array Cockpit UI metadata (opaque). */
	public function ui() {
		return $this->ui;
	}

	/** @return array Bridge/MCP exposure metadata (opaque). */
	public function bridge() {
		return $this->bridge;
	}

	/**
	 * Resolve detection against the live host.
	 *
	 * Always-active modules (detection === null) are active. Constant detection
	 * uses defined() — the stable signal that survives plugin load order. Class
	 * detection uses class_exists() — supported but discouraged for plugin
	 * presence (the Fluent lesson); reserved for cases where no constant exists.
	 *
	 * @return bool True if the module's dependency is present on this host.
	 */
	public function is_active() {
		if ( null === $this->detection ) {
			return true;
		}
		if ( 'callable' === $this->detection['type'] ) {
			$callback = $this->detection['callback'];
			return is_callable( $callback ) ? (bool) $callback() : false;
		}
		if ( 'class' === $this->detection['type'] ) {
			return class_exists( $this->detection['name'] );
		}
		return defined( $this->detection['name'] );
	}
}
