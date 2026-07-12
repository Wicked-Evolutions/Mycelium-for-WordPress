<?php
/**
 * Boot the moved third-party vendor suites (Astra, Spectra, Presto Player,
 * SureCart) and dump the FULL emitted registry as a contracts-harness candidate
 * snapshot, for the strict draft-2020-12 schema gate over the FULL suite
 * emission (issue #11, the Stage 2.2 dump-fluent-suite.php pattern).
 *
 * Unlike the static extract-registry.py scan (which counts call-sites in source
 * regardless of runtime guards), this tool REGISTERS the abilities by firing the
 * two-phase WordPress Abilities API hooks, then meta-validates every emitted
 * input/output schema. The suite files register on wp_abilities_api_init; the
 * suite LOADER gates each suite's file requires behind the vendor detection
 * symbol the alpha loader checks. To emit the MAXIMUM set of abilities (so the
 * gate sees the most schemas), this dump:
 *
 *   1. defines the suite detection symbols the loader gates on — the two
 *      CONSTANTS (ASTRA_THEME_VERSION, SURECART_PLUGIN_FILE) and the two CLASSES
 *      (UAGB_Loader, PrestoPlayer\Plugin), plus PrestoPlayer\Pro\Plugin so the
 *      two Presto Pro ability files (analytics, bunny) also load;
 *   2. stubs EVERY OTHER vendor class/function/constant the moved tree gates on —
 *      derived PROGRAMMATICALLY by scanning the moved files for class_exists()/
 *      function_exists()/defined() symbols, never a hardcoded guess — so any
 *      in-callback registration guards pass and the abilities register;
 *   3. fires the two phases and projects every registered ability into the
 *      contracts snapshot shape, with _meta.schema_allowlist seeded so the gate
 *      runs BLOCKING with the named, ticketed exception channel.
 *
 * The schemas are static literals in each config array — identical whether a
 * guard passed or not; the guards only control WHETHER the $reg->...() line
 * executes (the vendor checks in the suite ability files are inside execute
 * callbacks, not gating registration). Stubbing the loader's suite-detection
 * symbols therefore validates the real shipped schemas, not a synthetic subset.
 *
 * Run: php tests/tools/dump-suites.php > candidate.json
 *
 * @package WickedEvolutions\Mycelium\Tests
 */

require_once __DIR__ . '/../stubs/wordpress-stubs.php';

// ── Registration-time WP/translation functions the moved files call outside
// their execute callbacks. Mirrors dump-fluent-suite.php's minimal set.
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
if ( ! function_exists( 'esc_attr__' ) ) {
	function esc_attr__( $text, $domain = 'default' ) {
		return $text;
	}
}
if ( ! function_exists( 'get_role' ) ) {
	function get_role( $role ) {
		return null;
	}
}
if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( $hook, $value, ...$args ) {
		return $value;
	}
}
// astra/page-header-abilities.php gates registration of its abilities on
// post_type_exists( 'astra_adv_header' ) (a registration-time guard, line 31).
// Return true so those abilities register and their real shipped schemas emit.
if ( ! function_exists( 'post_type_exists' ) ) {
	function post_type_exists( $post_type ) {
		return true;
	}
}

if ( ! defined( 'MYCELIUM_PATH' ) ) {
	define( 'MYCELIUM_PATH', dirname( __DIR__, 2 ) . '/' );
}
if ( ! defined( 'MYCELIUM_VERSION' ) ) {
	define( 'MYCELIUM_VERSION', 'dump' );
}

$suites_dir       = MYCELIUM_PATH . 'includes/abilities/suites/';
$modules_scan_dir = $suites_dir; // the four suite subtrees live directly under here.

// ── Define the suite detection symbols the loader gates on ───────────────────
// Two CONSTANTS (astra, surecart) and two CLASSES (spectra, presto-player), plus
// PrestoPlayer\Pro\Plugin so the Presto Pro files load. Defining them makes every
// suite's ability files load in the dump.
foreach ( array( 'ASTRA_THEME_VERSION', 'SURECART_PLUGIN_FILE' ) as $const ) {
	if ( ! defined( $const ) ) {
		define( $const, 'dump' );
	}
}
foreach ( array( 'UAGB_Loader', 'PrestoPlayer\\Plugin', 'PrestoPlayer\\Pro\\Plugin' ) as $cls ) {
	if ( ! class_exists( $cls, false ) ) {
		$parts = explode( '\\', $cls );
		$short = array_pop( $parts );
		$ns    = implode( '\\', $parts );
		$code  = $ns !== '' ? "namespace {$ns}; class {$short} {}" : "class {$short} {}";
		eval( $code ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- dump tooling only.
	}
}

// ── Programmatically stub every OTHER vendor guard symbol ────────────────────
// Scan the moved tree for class_exists('...'), function_exists('...'), and
// defined('...') symbols and define an empty stub for each not already defined.
// This defeats any in-callback registration guard so abilities register and their
// schemas emit. Derived, not hardcoded — a new vendor guard added by a future
// re-extract is captured automatically.
$vendor_classes   = array();
$vendor_functions = array();
$vendor_constants = array();
$rii              = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $modules_scan_dir, FilesystemIterator::SKIP_DOTS ) );
foreach ( $rii as $file ) {
	if ( $file->getExtension() !== 'php' ) {
		continue;
	}
	// The kernel loader.php is not a byte-faithful vendor ability file; skip it
	// (its guards are the suite-detection symbols already defined above).
	if ( $file->getFilename() === 'loader.php' && dirname( $file->getPathname() ) === rtrim( $suites_dir, '/' ) ) {
		continue;
	}
	$src = file_get_contents( $file->getPathname() );
	if ( preg_match_all( "/class_exists\(\s*'([\\\\A-Za-z0-9_]+)'/", $src, $m ) ) {
		foreach ( $m[1] as $c ) {
			// Single-quoted '\\Foo\\Bar' collapses '\\' -> '\' at PHP parse time;
			// normalize the captured literal the same way before using it.
			$normalized = str_replace( '\\\\', '\\', $c );
			$vendor_classes[ ltrim( $normalized, '\\' ) ] = true;
		}
	}
	if ( preg_match_all( "/function_exists\(\s*'([A-Za-z0-9_]+)'/", $src, $m ) ) {
		foreach ( $m[1] as $f ) {
			$vendor_functions[ $f ] = true;
		}
	}
	if ( preg_match_all( "/defined\(\s*'([A-Z_][A-Z0-9_]*)'/", $src, $m ) ) {
		foreach ( $m[1] as $d ) {
			$vendor_constants[ $d ] = true;
		}
	}
}

// Define vendor CLASS stubs. Skip the suite-detection classes already defined,
// Mycelium's own classes, and PHP builtins.
$own_classes = array(
	'Abilities_For_AI_Registrar' => true,
	'Fluent_Abilities_Registrar' => true,
);
foreach ( array_keys( $vendor_classes ) as $cls ) {
	if ( isset( $own_classes[ $cls ] ) || class_exists( $cls, false ) ) {
		continue;
	}
	$parts = explode( '\\', $cls );
	$short = array_pop( $parts );
	$ns    = implode( '\\', $parts );
	$code  = $ns !== '' ? "namespace {$ns}; class {$short} {}" : "class {$short} {}";
	eval( $code ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- dump tooling only.
}

// Define vendor CONSTANT stubs (e.g. ASTRA_EXT_VER, UAGB_VER, SPECTRA_PRO_VER).
// Skip ABSPATH (defined by the WP stubs) and anything already defined above.
foreach ( array_keys( $vendor_constants ) as $const ) {
	if ( $const === 'ABSPATH' || defined( $const ) ) {
		continue;
	}
	define( $const, 'dump' );
}

// Define vendor FUNCTION stubs (only the ones the moved tree gates on that are
// NOT defined by a suite's own helpers.php or the WP stubs). The suite-local
// helpers (astra_abilities_*, spectra_abilities_*, abilities_for_ai_surecart_*)
// are defined by the moved helpers files themselves and must NOT be stubbed —
// skip every prefix the suites define so the real helper is used.
foreach ( array_keys( $vendor_functions ) as $fn ) {
	if (
		strpos( $fn, 'astra_abilities_' ) === 0
		|| strpos( $fn, 'spectra_abilities_' ) === 0
		|| strpos( $fn, 'abilities_for_ai_' ) === 0
		|| function_exists( $fn )
	) {
		continue;
	}
	// Permissive stub: returns null so existence checks pass.
	eval( "function {$fn}() { return null; }" ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- dump tooling only.
}

// Kernel.
require_once MYCELIUM_PATH . 'src/Core/Registrar.php';
require_once MYCELIUM_PATH . 'src/Core/Module.php';
require_once MYCELIUM_PATH . 'src/Core/ModuleRegistry.php';
require_once MYCELIUM_PATH . 'src/Core/SiblingGuard.php';

// Compat adapters (Abilities_For_AI_Registrar) + the core support helpers (the
// abilities_for_ai_safe_value() global the SureCart files call) + the suite
// module manifests + the suite loader.
require_once MYCELIUM_PATH . 'includes/compat.php';
require_once MYCELIUM_PATH . 'includes/abilities/support/helpers.php';
require_once MYCELIUM_PATH . 'includes/modules-suites.php';
require_once $suites_dir . 'loader.php';

use WickedEvolutions\Mycelium\Core\ModuleRegistry;
use WickedEvolutions\Mycelium\Core\SiblingGuard;

global $_wp_registered_abilities, $_wp_registered_ability_categories;
$_wp_registered_abilities          = array();
$_wp_registered_ability_categories = array();

// Build the registry + fire mycelium_register_modules (the suite manifests
// register their categories).
$registry = new ModuleRegistry();
do_action( 'mycelium_register_modules', $registry );

// Load the moved suite ability files (no active sibling in a dump context).
$guard = new SiblingGuard();
mycelium_load_vendor_suites( $guard );

// Reproduce WordPress dependency timing: plugin integrations become available
// after all plugins load, while Astra is loaded after the active theme setup.
do_action( 'plugins_loaded' );
do_action( 'after_setup_theme' );

// Phase 1 — categories (must precede abilities).
$registry->register_categories();

// Phase 2 — abilities. The Astra/Spectra/SureCart files added their actions on
// wp_abilities_api_init at include time; the Presto loader added a callback that
// requires the Presto files (which register directly). Fire it now.
do_action( 'wp_abilities_api_init' );

/**
 * Derive the operation type (read/write/delete) from the emitted annotations.
 *
 * @param array $meta The ability's meta block.
 * @return string
 */
function myc_suites_operation_from_meta( array $meta ) {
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
	$meta  = is_array( $args['meta'] ?? null ) ? $args['meta'] : array();
	$entry = array(
		'slug'      => $slug,
		'category'  => $args['category'] ?? null,
		'operation' => myc_suites_operation_from_meta( $meta ),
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

// Pinned known-failures schema allowlist (issue #9 F1). Each entry maps an
// ability slug -> a source-repo ticket reference for an INHERITED Abilities for
// AI v1.9.5 shipped-source schema defect (byte-identical to source, NOT
// introduced by the move). Cast to an object so an EMPTY allowlist serializes as
// {} (the gate requires an object map, not a JSON array []). The orchestrator
// replaces the abilities-for-ai#179 placeholder with the filed ticket
// number — never blanket-non-blocked, never adapted in the shipped ability.
$myc_suites_schema_allowlist = (object) array(
	// presto-player/update-setting.input_schema.properties.value.oneOf[4] is
	// `array( 'type' => 'array' )` with NO `items` — the strict draft-2020-12
	// gate correctly rejects an array-typed schema without `items`. Byte-identical
	// to the Abilities for AI v1.9.5 source (suites/presto-player/
	// settings-abilities.php:100) — INHERITED, NOT introduced by the move. The
	// `value` field is intentionally heterogeneous (oneOf of string/number/
	// boolean/object/array); the array alternative just omits `items`. The
	// ability ships byte-as-is; the gate is correct. abilities-for-ai#179
	// is the placeholder the orchestrator replaces with the filed source-repo
	// ticket number — never blanket-non-blocked, never adapted in the shipped
	// ability.
	'presto-player/update-setting' => 'abilities-for-ai#179',
);

$doc = array(
	'_meta'     => array(
		// Pinned known-failures schema allowlist (issue #9 F1). The suite
		// emission's schema gate runs BLOCKING; any inherited shipped-source
		// schema defect found is recorded here WITH its source-repo ticket ref.
		// Each entry is an INHERITED Abilities for AI v1.9.5 shipped-source schema
		// defect (NOT introduced by the move), confirmed byte-identical to source;
		// ticketed on Wicked-Evolutions/abilities-for-ai. The abilities-for-ai#179
		// ref is a placeholder the orchestrator replaces with the filed source-repo
		// ticket number — never blanket-non-blocked, never adapted in the shipped
		// ability. Populated by the verification run from gate output.
		'schema_allowlist' => $myc_suites_schema_allowlist,
		'note'             => 'Third-party vendor suites (Astra, Spectra, Presto Player, SureCart) full-emission dump. Vendor detection symbols stubbed so the maximum ability set emits its real shipped schemas for meta-validation. Inherited shipped-source schema defects allowlisted (abilities-for-ai#179) per issue #9 F1.',
	),
	'_runtime'  => array(
		'mode'   => 'partial',
		'guards' => new stdClass(),
	),
	'abilities' => $abilities,
);

echo json_encode( $doc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . "\n";
