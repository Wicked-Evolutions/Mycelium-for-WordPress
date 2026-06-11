<?php
/**
 * Boot the moved Knowledge Layer ability files and dump the FULL emitted registry
 * as a contracts-harness candidate snapshot (Stage 5 — Arc 2).
 *
 * Mirrors dump-core-library.php / dump-suites.php: loads the REAL moved knowledge
 * surface — the kernel, the namespaced Registrar compat shim
 * (includes/compat-knowledge.php), the knowledge module manifest, and the moved
 * knowledge ability files — fires the two-phase WordPress Abilities API hooks
 * against the unit stubs, and projects every registered ability into the snapshot
 * shape the contracts harness consumes:
 *
 *   { "_meta": { schema_allowlist },
 *     "_runtime": { "mode": "partial", "guards": {} },
 *     "abilities": [ { slug, category, operation, tier, input_schema,
 *                      output_schema, meta } ] }
 *
 * The knowledge CRUD + tag ability files gate registration on
 * Schema::tables_exist() === true (the post-migration steady state the contract
 * fixture afa-abilities.json's 27 knowledge slugs capture). A minimal $wpdb stub
 * (get_var returns the requested table name) makes tables_exist() true so the CRUD
 * + tag abilities register and their real shipped schemas emit. The .md filesystem
 * fallback (knowledge-abilities.php) is therefore a no-op (its tables_exist() gate
 * returns early) — matching the steady-state contract.
 *
 * Run: php tests/tools/dump-knowledge.php > candidate.json
 *
 * @package WickedEvolutions\Mycelium\Tests
 */

require_once __DIR__ . '/../stubs/wordpress-stubs.php';

// The composer PSR-4 autoloader resolves the moved Knowledge classes
// (WickedEvolutions\AbilitiesForAI\Knowledge\* — Document::TYPES etc. are
// referenced at REGISTRATION time inside input_schema args, so the classes must
// be loadable during the dump). The new AbilitiesForAI PSR-4 prefix is in
// composer.json; `composer dump-autoload` regenerates vendor/.
$mycelium_dump_autoload = dirname( __DIR__, 2 ) . '/vendor/autoload.php';
if ( file_exists( $mycelium_dump_autoload ) ) {
	require_once $mycelium_dump_autoload;
}

// Registration-time WP/translation functions the moved files call outside their
// execute callbacks. Mirrors dump-core-library.php's minimal set.
if ( ! function_exists( 'is_multisite' ) ) {
	function is_multisite() {
		return false;
	}
}
if ( ! function_exists( '__' ) ) {
	function __( $text, $domain = 'default' ) {
		return $text;
	}
}
if ( ! function_exists( 'esc_html__' ) ) {
	function esc_html__( $text, $domain = 'default' ) {
		return $text;
	}
}

if ( ! defined( 'MYCELIUM_PATH' ) ) {
	define( 'MYCELIUM_PATH', dirname( __DIR__, 2 ) . '/' );
}
if ( ! defined( 'MYCELIUM_VERSION' ) ) {
	define( 'MYCELIUM_VERSION', 'dump' );
}

// ── Minimal $wpdb stub so Schema::tables_exist() returns true ────────────────
// tables_exist() runs `$wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s',
// $wpdb->prefix . 'kl_documents' ) ) === ($wpdb->prefix . 'kl_documents')`. The
// stub's prepare() substitutes %s and get_var() returns the LIKE pattern's table
// name, so the comparison is true — the CRUD + tag abilities register.
if ( ! isset( $GLOBALS['wpdb'] ) ) {
	$GLOBALS['wpdb'] = new class() {
		public $prefix = 'wp_';
		public function prepare( $query, ...$args ) {
			foreach ( $args as $a ) {
				$query = preg_replace( '/%s/', (string) $a, $query, 1 );
			}
			return $query;
		}
		public function get_var( $query ) {
			// 'SHOW TABLES LIKE wp_kl_documents' -> 'wp_kl_documents'.
			if ( preg_match( '/LIKE\s+(\S+)$/', (string) $query, $m ) ) {
				return $m[1];
			}
			return null;
		}
	};
}

// Kernel.
require_once MYCELIUM_PATH . 'src/Core/Registrar.php';
require_once MYCELIUM_PATH . 'src/Core/Module.php';
require_once MYCELIUM_PATH . 'src/Core/ModuleRegistry.php';
require_once MYCELIUM_PATH . 'src/Core/SiblingGuard.php';

// Compat adapters: the global Abilities_For_AI_Registrar + the namespaced
// WickedEvolutions\AbilitiesForAI\Core\Registrar shim (compat.php requires the
// latter). The knowledge ability files use the namespaced one.
require_once MYCELIUM_PATH . 'includes/compat.php';

// The moved Knowledge Layer Schema (for tables_exist() the ability files gate on)
// + the knowledge module manifest (the `knowledge` category as Phase-1 data).
require_once MYCELIUM_PATH . 'src/AbilitiesForAI/Knowledge/Schema.php';
require_once MYCELIUM_PATH . 'includes/modules-knowledge.php';
require_once MYCELIUM_PATH . 'includes/abilities/knowledge-loader.php';

use WickedEvolutions\Mycelium\Core\ModuleRegistry;
use WickedEvolutions\Mycelium\Core\SiblingGuard;

global $_wp_registered_abilities, $_wp_registered_ability_categories;
$_wp_registered_abilities          = array();
$_wp_registered_ability_categories = array();

// Build the registry + fire mycelium_register_modules (the knowledge manifest
// registers the `knowledge` category as Phase-1 data).
$registry = new ModuleRegistry();
do_action( 'mycelium_register_modules', $registry );

// Load the moved knowledge ability files (no active sibling in a dump context).
$guard = new SiblingGuard();
mycelium_load_knowledge_abilities( $guard );

// Phase 1 — categories (must precede abilities).
$registry->register_categories();

// Phase 2 — abilities. The moved files added their actions on
// wp_abilities_api_init at include time; fire it now.
do_action( 'wp_abilities_api_init' );

/**
 * Derive the operation type (read/write/delete) from the emitted annotations,
 * exactly as the static extractor and the fixtures encode it.
 *
 * @param array $meta The ability's meta block.
 * @return string
 */
function myc_operation_from_meta( array $meta ) {
	$ann = $meta['annotations'] ?? array();
	if ( ! empty( $ann['readonly'] ) ) {
		return 'read';
	}
	if ( ! empty( $ann['destructive'] ) ) {
		return 'delete';
	}
	return 'write';
}

$abilities = array();
foreach ( wp_get_abilities() as $slug => $args ) {
	// Knowledge-scoped snapshot: only the `knowledge` category (the in-scope set).
	$category = $args['category'] ?? null;
	if ( 'knowledge' !== $category ) {
		continue;
	}
	$meta  = is_array( $args['meta'] ?? null ) ? $args['meta'] : array();
	$entry = array(
		'slug'      => $slug,
		'category'  => $category,
		'operation' => myc_operation_from_meta( $meta ),
		'tier'      => $meta['tier'] ?? null,
	);
	if ( isset( $args['input_schema'] ) ) {
		$entry['input_schema'] = $args['input_schema'];
	}
	if ( isset( $args['output_schema'] ) ) {
		$entry['output_schema'] = $args['output_schema'];
	}
	$entry['meta'] = $meta;
	$abilities[]   = $entry;
}

usort(
	$abilities,
	static function ( $a, $b ) {
		return strcmp( $a['slug'], $b['slug'] );
	}
);

$doc = array(
	'_meta'     => array(
		// No knowledge-category schema is allowlisted: the strict draft-2020-12
		// gate runs BLOCKING over the full knowledge emission. A NEW inherited
		// defect is flagged + ticketed per process, never blanket-non-blocked.
		'schema_allowlist' => new stdClass(),
	),
	'_runtime'  => array(
		'mode'   => 'partial',
		'guards' => new stdClass(),
	),
	'abilities' => $abilities,
);

echo json_encode( $doc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . "\n";
