<?php
/**
 * Register the 12 Abilities MCP Adapter control-plane abilities through the
 * MOVED subsystem and dump the emitted registry as a contracts-harness candidate
 * snapshot — for the scoped diff vs adapter-abilities.json (zero drift), the
 * strict draft-2020-12 schema gate over the 12 emitted schemas (BLOCKING,
 * allowlisted), and the meta-shape gate.
 *
 * The 12 = the 5 mcp-adapter/* meta-tools (registered by
 * McpAdapter::register_default_abilities() via each Ability class's ::register())
 * + the 7 settings/* redaction/bucket-safety abilities (SettingsAbilities::
 * register_all()). All register under the `mcp-adapter` category
 * (McpAdapter::register_default_category()), in the adapter's own namespace —
 * control plane, not WordPress business-domain abilities (PRINCIPLES.md
 * Principle 3).
 *
 * Unlike the static check_oauth extraction, this tool REGISTERS the abilities by
 * calling the moved subsystem's registration methods directly (the same methods
 * the boot wiring hooks onto wp_abilities_api_init / the default category init),
 * then projects every emitted ability into the contracts snapshot shape, with
 * operation derived from meta.annotations (readonly => read, destructive =>
 * delete, else => write — the same rule dump-suites.php uses) and tier from meta.
 * The schemas are static literals in each registration array, so the emission is
 * the real shipped schema shape.
 *
 * Run: php tests/tools/dump-adapter.php > candidate.json
 *
 * @package WickedEvolutions\Mycelium\Tests
 */

require_once __DIR__ . '/../Adapter/bootstrap.php';

// The Adapter test bootstrap already loads the composer autoloader (so the moved
// WickedEvolutions\McpAdapter\ classes resolve), the rich WordPress stubs, and
// the global OAuth helpers. It also defines wp_register_ability() as a stub that
// stores into $GLOBALS['wp_test_abilities'] — exactly the surface we project.

// The category-registration stub the meta-tools' register path expects.
if ( ! function_exists( 'wp_register_ability_category' ) ) {
	function wp_register_ability_category( $slug, $args = array() ) {
		$GLOBALS['wp_test_ability_categories'][ $slug ] = $args;
		return true;
	}
}

global $wp_test_abilities, $wp_test_ability_categories;
$wp_test_abilities          = array();
$wp_test_ability_categories = array();

use WickedEvolutions\McpAdapter\Abilities\BatchExecuteAbility;
use WickedEvolutions\McpAdapter\Abilities\DiscoverAbilitiesAbility;
use WickedEvolutions\McpAdapter\Abilities\ExecuteAbilityAbility;
use WickedEvolutions\McpAdapter\Abilities\GetAbilityInfoAbility;
use WickedEvolutions\McpAdapter\Abilities\GetStartedAbility;
use WickedEvolutions\McpAdapter\Abilities\Settings\SettingsAbilities;
use WickedEvolutions\McpAdapter\Core\McpAdapter;

// Phase 1 — the `mcp-adapter` category (the meta-tools + settings/* all reference
// it). McpAdapter::register_default_category() is the byte-faithful registration.
// Build the adapter instance via reflection-free instantiation: the public
// register_default_category() method is the category source of truth.
$adapter_reflection = new ReflectionClass( McpAdapter::class );
$adapter_instance   = $adapter_reflection->newInstanceWithoutConstructor();
$adapter_instance->register_default_category();

// Phase 2 — the 5 meta-tools (the same set register_default_abilities() calls)
// and the 7 settings/* abilities (register_all()).
GetStartedAbility::register();
DiscoverAbilitiesAbility::register();
GetAbilityInfoAbility::register();
ExecuteAbilityAbility::register();
BatchExecuteAbility::register();
SettingsAbilities::register_all();

/**
 * Derive the operation type (read/write/delete) from emitted annotations — the
 * same rule the static fixture and dump-suites.php use.
 *
 * @param array $meta The ability's meta block.
 * @return string
 */
function myc_adapter_operation_from_meta( array $meta ) {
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
foreach ( $GLOBALS['wp_test_abilities'] as $slug => $ability ) {
	// The stub wp_register_ability stores a WP_Ability object; read via getters.
	$meta  = is_array( $ability->get_meta() ) ? $ability->get_meta() : array();
	$entry = array(
		'slug'      => $slug,
		'category'  => $ability->get_category(),
		'operation' => myc_adapter_operation_from_meta( $meta ),
		'tier'      => $meta['tier'] ?? null,
	);
	$input  = $ability->get_input_schema();
	$output = $ability->get_output_schema();
	if ( ! empty( $input ) ) {
		$entry['input_schema'] = $input;
	}
	if ( ! empty( $output ) ) {
		$entry['output_schema'] = $output;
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

// Pinned known-failures schema allowlist (issue #9 F1 channel). Two INHERITED
// Abilities MCP Adapter v1.4.9 shipped-source schema defects, confirmed
// byte-identical to source (the move did NOT introduce them) and ticketed on the
// source repo as Wicked-Evolutions/abilities-mcp-adapter#147: both
// settings/exempt-ability-from-bucket3 and settings/remove-default-bucket3-keyword
// declare output_schema.properties.options as type:array without `items`
// (SettingsAbilities.php:475 and :606). The strict draft-2020-12 gate correctly
// rejects an array-typed schema without an element schema. They pass as NOTICEs;
// ANY new or non-allowlisted invalid schema FAILs the build. The abilities ship
// byte-as-is; the gate is correct; never blanket-non-blocked, never adapted in
// the shipped ability.
$myc_adapter_schema_allowlist = (object) array(
	'settings/exempt-ability-from-bucket3'    => 'abilities-mcp-adapter#147',
	'settings/remove-default-bucket3-keyword' => 'abilities-mcp-adapter#147',
);

$doc = array(
	'_meta'     => array(
		'schema_allowlist' => $myc_adapter_schema_allowlist,
		'note'             => 'Abilities MCP Adapter control-plane abilities (5 mcp-adapter/* meta-tools + 7 settings/*) emitted through the MOVED subsystem (src/McpAdapter/). Scoped diff vs adapter-abilities.json + BLOCKING draft-2020-12 schema gate + meta-shape gate.',
	),
	'_runtime'  => array(
		'mode'   => 'partial',
		'guards' => new stdClass(),
	),
	'abilities' => $abilities,
);

echo json_encode( $doc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . "\n";
