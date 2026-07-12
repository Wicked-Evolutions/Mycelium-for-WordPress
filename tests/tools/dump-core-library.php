<?php
/**
 * Boot the moved Abilities for AI core library and dump the FULL emitted
 * registry as a contracts-harness candidate snapshot.
 *
 * Unlike dump-registrations.php (a hand-built 4-ability spread that proves the
 * kernel Registrar emits gate-valid shapes), this tool loads the REAL moved
 * library — the compat adapter, the ported support helpers, and the 24
 * byte-faithful ability files — fires the two-phase WordPress Abilities API
 * hooks against the unit stubs, and projects every registered ability into the
 * snapshot shape the contracts harness consumes:
 *
 *   { "_runtime": { "mode": "partial", "guards": { "multisite": true } },
 *     "abilities": [ { slug, category, operation, tier,
 *                      input_schema, output_schema, meta } ] }
 *
 * operation prefers the Registrar's explicit meta.annotations.permission value,
 * then falls back to readonly/destructive hints for inherited registrations.
 * This keeps authorization class separate from a stricter MCP safety hint.
 * Tier comes from meta.tier. The snapshot drives:
 *   - check_abilities.py: scoped slug/category/operation/tier diff vs the
 *     category-scoped subset of afa-abilities.json,
 *   - check_schemas.py: strict draft-2020-12 meta-validation of every emitted
 *     input/output schema, with the runtime schema floor,
 *   - check_meta_shape.py: governed-key placement (compiled/replaces namespaced).
 *
 * Run: php tests/tools/dump-core-library.php > candidate.json
 *
 * @package WickedEvolutions\Mycelium\Tests
 */

// This dump verifies the MOVED core library in a MULTISITE context so the FULL
// in-scope contract (all 177 slugs) registers and is checked — the strongest,
// non-weakening gate: the 9 multisite-conditional slugs are actually emitted and
// diffed, not skipped. The stubs' is_multisite() returns
// ! empty( $GLOBALS['_wp_test_is_multisite'] ) (tests/stubs/wordpress-stubs.php),
// so the network context MUST be declared BEFORE the stubs load — is_multisite()
// is first called at include time of the multisite ability module below.
//
// (This replaces an earlier `if ( ! function_exists( 'is_multisite' ) ) return
// true;` stub that sat AFTER the require and was dead code: wordpress-stubs.php
// already defines is_multisite() by the time it ran, so the guard never fired and
// the emit silently fell back to single-site, dropping those 9 slugs and reddening
// the Stage 2.1 gate since 2026-06-11 — issue #30.)
$GLOBALS['_wp_test_is_multisite'] = true;

require_once __DIR__ . '/../stubs/wordpress-stubs.php';

// Registration-time WP functions the moved ability files call OUTSIDE their
// execute callbacks (i.e. while the file is included or while
// wp_abilities_api_init fires). Only these run during a dump; callback-time WP
// functions never execute here.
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

// Kernel.
require_once MYCELIUM_PATH . 'src/Core/Registrar.php';
require_once MYCELIUM_PATH . 'src/Core/Module.php';
require_once MYCELIUM_PATH . 'src/Core/ModuleRegistry.php';
require_once MYCELIUM_PATH . 'src/Core/SiblingGuard.php';

// Compat adapter + module manifests.
require_once MYCELIUM_PATH . 'includes/compat.php';
require_once MYCELIUM_PATH . 'includes/modules.php';
require_once MYCELIUM_PATH . 'includes/abilities-loader.php';

use WickedEvolutions\Mycelium\Core\ModuleRegistry;
use WickedEvolutions\Mycelium\Core\SiblingGuard;

global $_wp_registered_abilities, $_wp_registered_ability_categories;
$_wp_registered_abilities          = array();
$_wp_registered_ability_categories = array();

// Build the registry + fire mycelium_register_modules (the manifests register).
$registry = new ModuleRegistry();
do_action( 'mycelium_register_modules', $registry );

// Load the moved ability files (no active sibling in a dump context).
$guard = new SiblingGuard();
mycelium_load_core_ability_library( $guard );

// Phase 1 — categories (must precede abilities).
$registry->register_categories();

// Phase 2 — abilities. The moved files added their actions on
// wp_abilities_api_init at include time; fire it now.
do_action( 'wp_abilities_api_init' );

/**
 * Resolve the authorization operation from emitted annotations.
 *
 * Registrar-authored abilities carry an explicit permission value. Prefer it
 * because destructive is also an MCP safety hint: a write may legitimately be
 * marked destructive without becoming a delete permission.
 *
 * @param array $meta The ability's meta block.
 * @return string
 */
function myc_operation_from_meta( array $meta ) {
	$ann = $meta['annotations'] ?? array();
	if ( isset( $ann['permission'] ) && in_array( $ann['permission'], array( 'read', 'write', 'delete' ), true ) ) {
		return $ann['permission'];
	}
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
	$meta  = is_array( $args['meta'] ?? null ) ? $args['meta'] : array();
	$entry = array(
		'slug'      => $slug,
		'category'  => $args['category'] ?? null,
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

// Stable ordering for a deterministic snapshot.
usort(
	$abilities,
	static function ( $a, $b ) {
		return strcmp( $a['slug'], $b['slug'] );
	}
);

$doc = array(
	'_meta'     => array(
		// Pinned known-failures schema allowlist (issue #9 F1). The strict
		// draft-2020-12 schema gate runs BLOCKING over this full emission; the
		// only named, ticketed exception is the inherited Abilities for AI
		// defect patterns/list-categories (stray config keys pasted inside its
		// output-schema item-properties). The ability ships byte-as-is, the gate
		// is correct, and the ticket disposes it forward — never blanket-non-
		// blocked, never adapted. A NEW defect introduced in any other ability
		// is NOT allowlisted and FAILs the gate.
		'schema_allowlist' => array(
			'patterns/list-categories' => 'abilities-for-ai#178',
		),
	),
	'_runtime'  => array(
		'mode'   => 'partial',
		// This emission ran in a MULTISITE context (see $_wp_test_is_multisite
		// above). The harness reads this guard: a fixture slug flagged
		// runtime_conditional=multisite that is ABSENT while this guard is TRUE is
		// a regressed conditional surface and FAILs — so the 9 multisite slugs
		// stay genuinely gated, not merely skipped (issue #30).
		'guards' => array( 'multisite' => true ),
	),
	'abilities' => $abilities,
);

echo json_encode( $doc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . "\n";
