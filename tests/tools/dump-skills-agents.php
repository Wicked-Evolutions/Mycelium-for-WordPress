<?php
/**
 * Dump the emitted Mycelium-native ability registrations to a snapshot.
 *
 * Boots the Mycelium-native ability files (skills, agents, abilities, approvals,
 * jobs, chat, provider settings, model settings, and member messaging settings)
 * through the kernel
 * Core\Registrar (no sibling guard, no permission store — the Registrar's
 * allow-all fake applies), then projects the registered abilities into the
 * contracts-harness snapshot shape:
 *
 *   { "_runtime": {...}, "abilities": [ { "slug", "category", "operation",
 *     "tier", "input_schema", "output_schema", "meta" } ] }
 *
 * The output is the candidate for:
 *   - check_abilities.py vs contracts/fixtures/mycelium-abilities.json (zero-drift
 *     scoped diff over the Mycelium-native slugs), and
 *   - check_schemas.py (strict draft-2020-12 meta-validation — ZERO allowlist
 *     entries: these are OUR first authored schemas; every one must pass clean),
 *   - check_meta_shape.py (compiled/replaces, if any, only under the namespaced
 *     bucket — none here, so it skips cleanly).
 *
 * Run: php tests/tools/dump-skills-agents.php > /tmp/skills-agents-emit.json
 *
 * @package WickedEvolutions\Mycelium\Tests
 */

require_once __DIR__ . '/../stubs/wordpress-stubs.php';

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', sys_get_temp_dir() . '/' );
}
if ( ! defined( 'MYCELIUM_PATH' ) ) {
	define( 'MYCELIUM_PATH', dirname( __DIR__, 2 ) . '/' );
}

// The kernel Registrar + the Knowledge services the ability callbacks reference.
require_once MYCELIUM_PATH . 'src/Core/Registrar.php';
require_once MYCELIUM_PATH . 'src/AbilitiesForAI/Knowledge/Document.php';
require_once MYCELIUM_PATH . 'src/AbilitiesForAI/Knowledge/Frontmatter.php';
require_once MYCELIUM_PATH . 'src/AbilitiesForAI/Knowledge/SkillDocument.php';
require_once MYCELIUM_PATH . 'src/AbilitiesForAI/Knowledge/Agent.php';
// Stage B1 — the provider credentials service the settings abilities reference.
require_once MYCELIUM_PATH . 'src/Settings/ProviderCredentials.php';
// Stage B2 stitch — the model services the get-models/set-default-model/
// set-agent-model abilities reference.
require_once MYCELIUM_PATH . 'src/Providers/ModelCatalogResult.php';
require_once MYCELIUM_PATH . 'src/Providers/ModelCatalog.php';
require_once MYCELIUM_PATH . 'src/Settings/FallbackPolicy.php';
require_once MYCELIUM_PATH . 'src/Settings/ModelSettings.php';

global $_wp_registered_abilities;
$_wp_registered_abilities = array();

// Reset the registry, then include the ability files — each adds its own
// wp_abilities_api_init action; fire the hook to register them.
require_once MYCELIUM_PATH . 'includes/abilities/skills-abilities.php';
require_once MYCELIUM_PATH . 'includes/abilities/agents-abilities.php';
// Stage C7 — ability-layer discovery + governed call wrapper.
require_once MYCELIUM_PATH . 'includes/abilities/ability-discovery-abilities.php';
// Stage 7b — the operator approvals surface (issue #21).
require_once MYCELIUM_PATH . 'src/Loop/GrantStore.php';
require_once MYCELIUM_PATH . 'includes/abilities/approvals-abilities.php';
// Stage 7c — the TurnEngine surfaces: scheduled jobs + the cockpit chat door
// (issue #23). The callbacks reference the Loop\Jobs + Loop\Chat services, but
// only at execute time (closures); registration touches neither, so the ability
// files register cleanly with just their own require here.
require_once MYCELIUM_PATH . 'includes/abilities/jobs-abilities.php';
require_once MYCELIUM_PATH . 'includes/abilities/chat-abilities.php';
// Stage B1 — the provider CREDENTIALS surface (2 slugs in the `settings`
// category). Registers into the existing always-active `settings` module
// (includes/modules.php); the dump projects its emission into the fixture.
require_once MYCELIUM_PATH . 'includes/abilities/provider-settings-abilities.php';
// Stage B2 stitch — the MODEL PICKER + DEFAULT + per-agent-model surface (3
// more slugs in the `settings` category): get-models, set-default-model,
// set-agent-model. Requires agents-abilities.php's mycelium_agent_find() to
// already be defined (required above).
require_once MYCELIUM_PATH . 'includes/abilities/model-settings-abilities.php';
// Issue #62 — the authenticated member messaging configuration/retry surface.
require_once MYCELIUM_PATH . 'includes/abilities/member-messaging-settings-abilities.php';

do_action( 'wp_abilities_api_init' );

// Map each registered ability's op-type from its annotations so the fixture
// carries operation + tier (matching the alpha fixture shape).
$abilities = array();
foreach ( wp_get_abilities() as $slug => $args ) {
	$annotations = $args['meta']['annotations'] ?? array();
	$operation   = 'read';
	if ( ! empty( $annotations['destructive'] ) ) {
		$operation = 'delete';
	} elseif ( empty( $annotations['readonly'] ) ) {
		$operation = 'write';
	}

	$entry = array(
		'slug'      => $slug,
		'category'  => $args['category'] ?? '',
		'operation' => $operation,
		'tier'      => $args['meta']['tier'] ?? 'free',
	);
	if ( isset( $args['input_schema'] ) ) {
		$entry['input_schema'] = $args['input_schema'];
	}
	if ( isset( $args['output_schema'] ) ) {
		$entry['output_schema'] = $args['output_schema'];
	}
	if ( isset( $args['meta'] ) ) {
		$entry['meta'] = $args['meta'];
	}
	$abilities[] = $entry;
}

// Stable order for a deterministic diff.
usort(
	$abilities,
	static function ( $a, $b ) {
		return strcmp( $a['slug'], $b['slug'] );
	}
);

$doc = array(
	// Runtime snapshot: mode=partial (the kernel's own emission, no vendor guards).
	// check_schemas then enforces the >=1 schema floor against this dump.
	'_runtime'  => array(
		'mode'   => 'partial',
		'guards' => new stdClass(),
	),
	'abilities' => $abilities,
);

echo json_encode( $doc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . "\n";
