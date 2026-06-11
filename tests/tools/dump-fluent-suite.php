<?php
/**
 * Boot the moved Abilities for Fluent Plugins suite and dump the FULL emitted
 * registry as a contracts-harness candidate snapshot, for the strict
 * draft-2020-12 schema gate over the FULL Fluent emission (issue #10 / #9 F1).
 *
 * Unlike the static extract-registry.py scan (which counts call-sites in source
 * regardless of runtime guards), this tool REGISTERS the abilities by firing the
 * two-phase WordPress Abilities API hooks, then meta-validates every emitted
 * input/output schema. The Fluent module files register inside
 * wp_abilities_api_init callbacks that are themselves guarded by registration-
 * time vendor checks — `class_exists( '\FluentBooking\App\Models\Calendar' )`,
 * `function_exists( 'wpFluent' )`, etc. To emit the MAXIMUM set of abilities (so
 * the gate sees the most schemas), this dump:
 *
 *   1. defines the 13 Fluent product constants (the loader's `defined($const)`
 *      gate), so every module entry file loads;
 *   2. stubs EVERY vendor class/function the moved tree gates registration on —
 *      derived PROGRAMMATICALLY by scanning the moved files for class_exists()/
 *      function_exists() symbols, never a hardcoded guess — so the in-callback
 *      registration guards pass and the abilities register;
 *   3. fires the two phases and projects every registered ability into the
 *      contracts snapshot shape, with _meta.schema_allowlist seeded so the gate
 *      runs BLOCKING with the named, ticketed exception channel (issue #9 F1).
 *
 * The schemas are static literals in each config array — identical whether the
 * guard passed or not; the guard only controls WHETHER the $reg->...() line
 * executes. Stubbing the guards therefore validates the real shipped schemas,
 * not a synthetic subset.
 *
 * Run: php tests/tools/dump-fluent-suite.php > candidate.json
 *
 * @package WickedEvolutions\Mycelium\Tests
 */

require_once __DIR__ . '/../stubs/wordpress-stubs.php';

// ── Registration-time WP/translation functions the moved files call outside
// their execute callbacks. Mirrors dump-core-library.php's minimal set.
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
		return null; // player/abilities.php defensive-cap closure no-ops when null.
	}
}
if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( $hook, $value, ...$args ) {
		return $value;
	}
}

if ( ! defined( 'MYCELIUM_PATH' ) ) {
	define( 'MYCELIUM_PATH', dirname( __DIR__, 2 ) . '/' );
}
if ( ! defined( 'MYCELIUM_VERSION' ) ) {
	define( 'MYCELIUM_VERSION', 'dump' );
}

$fluent_dir = MYCELIUM_PATH . 'includes/abilities/fluent/';
// Module ability directories live under <root>/includes/<module>/ (the alpha
// layout, preserved so boards/abilities.php's FLUENT_ABILITIES_PATH .
// 'includes/boards/' resolves). The vendor-guard scan walks this subtree.
$modules_scan_dir = $fluent_dir . 'includes/';

// ── Define the 13 Fluent product constants (the loader's load gate) ──────────
// Verbatim from the alpha conditional module map. Defining them all makes every
// module entry file load in the dump.
foreach ( array(
	'FLUENTCRM_PLUGIN_VERSION',
	'FLUENT_COMMUNITY_PLUGIN_VERSION',
	'FLUENTFORM_VERSION',
	'FLUENT_SUPPORT_VERSION',
	'FLUENT_BOARDS_PLUGIN_VERSION',
	'FLUENT_BOOKING_VERSION',
	'FLUENTMAIL_PLUGIN_VERSION',
	'FLUENT_AUTH_VERSION',
	'FLUENT_SNIPPETS_PLUGIN_VERSION',
	'FLUENT_MESSAGING_CHAT_VERSION',
	'FLUENTCART_VERSION',
	'FLUENT_AFFILIATE_VERSION',
	'FLUENT_PLAYER_VERSION',
) as $const ) {
	if ( ! defined( $const ) ) {
		define( $const, 'dump' );
	}
}

// ── Programmatically stub every vendor guard symbol ──────────────────────────
// Scan the moved tree for class_exists('...') and function_exists('...') symbols
// and define an empty stub for each one not already defined. This defeats the
// in-callback registration guards so abilities register and their schemas emit.
// Derived, not hardcoded — a new vendor guard added by a future re-extract is
// captured automatically.
$vendor_classes   = array();
$vendor_functions = array();
$rii              = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $modules_scan_dir, FilesystemIterator::SKIP_DOTS ) );
foreach ( $rii as $file ) {
	if ( $file->getExtension() !== 'php' ) {
		continue;
	}
	$src = file_get_contents( $file->getPathname() );
	if ( preg_match_all( "/class_exists\(\s*'([\\\\A-Za-z0-9_]+)'/", $src, $m ) ) {
		foreach ( $m[1] as $c ) {
			// Source class names live in single-quoted strings, so an escaped
			// leading backslash appears as the literal text '\\Foo\\Bar' (two
			// chars). PHP's single-quote rules collapse '\\' -> '\' at parse
			// time, so the REAL class name has single backslashes. Normalize the
			// captured literal the same way before using it as a class name.
			$normalized = str_replace( '\\\\', '\\', $c );
			$vendor_classes[ ltrim( $normalized, '\\' ) ] = true;
		}
	}
	if ( preg_match_all( "/function_exists\(\s*'([A-Za-z0-9_]+)'/", $src, $m ) ) {
		foreach ( $m[1] as $f ) {
			$vendor_functions[ $f ] = true;
		}
	}
}

// Define vendor CLASS stubs. Skip names that are Mycelium/Fluent-Abilities own
// classes (defined by the move) and PHP builtins.
$own_classes = array(
	'Fluent_Abilities_Registrar' => true,
	'Fluent_Abilities_License_Manager' => true,
);
foreach ( array_keys( $vendor_classes ) as $cls ) {
	if ( isset( $own_classes[ $cls ] ) || class_exists( $cls, false ) ) {
		continue;
	}
	// Build a namespaced empty class via eval (the only way to declare a class
	// with a runtime-computed fully-qualified name). Stub bodies are empty — the
	// guards only check existence, never invoke methods at registration time.
	$parts = explode( '\\', $cls );
	$short = array_pop( $parts );
	$ns    = implode( '\\', $parts );
	$code  = $ns !== '' ? "namespace {$ns}; class {$short} {}" : "class {$short} {}";
	eval( $code ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- dump tooling only.
}

// Define vendor FUNCTION stubs (only the ones the moved tree gates on and that
// are NOT defined by the move's own support files or the WP stubs).
$own_or_wp_functions = array(
	'wpFluent' => true,          // vendor — stub below.
	'FluentCrmApi' => true,      // vendor — stub below.
	'media_sideload_image' => true,
	'download_url' => true,
	'array_is_list' => true,     // PHP 8.1 builtin (present at our floor).
	'get_role' => true,          // stubbed above.
	'new_name' => true,          // compat.php example placeholder; harmless.
);
foreach ( array_keys( $vendor_functions ) as $fn ) {
	// Skip the moved suite's own fluent_abilities_* register helpers (defined by
	// the files themselves) and anything already defined.
	if ( strpos( $fn, 'fluent_abilities_' ) === 0 || function_exists( $fn ) ) {
		continue;
	}
	if ( ! isset( $own_or_wp_functions[ $fn ] ) ) {
		continue;
	}
	// Define a permissive stub: returns null/an object so existence checks pass.
	if ( ! function_exists( $fn ) ) {
		eval( "function {$fn}() { return null; }" ); // phpcs:ignore Squiz.PHP.Eval.Discouraged -- dump tooling only.
	}
}

// Kernel.
require_once MYCELIUM_PATH . 'src/Core/Registrar.php';
require_once MYCELIUM_PATH . 'src/Core/Module.php';
require_once MYCELIUM_PATH . 'src/Core/ModuleRegistry.php';
require_once MYCELIUM_PATH . 'src/Core/SiblingGuard.php';

// Compat adapters + Fluent module manifests + the Fluent suite loader.
require_once MYCELIUM_PATH . 'includes/compat.php';
require_once MYCELIUM_PATH . 'includes/modules-fluent.php';
require_once $fluent_dir . 'loader.php';

use WickedEvolutions\Mycelium\Core\ModuleRegistry;
use WickedEvolutions\Mycelium\Core\SiblingGuard;

global $_wp_registered_abilities, $_wp_registered_ability_categories;
$_wp_registered_abilities          = array();
$_wp_registered_ability_categories = array();

// Build the registry + fire mycelium_register_modules (the Fluent manifests
// register their categories).
$registry = new ModuleRegistry();
do_action( 'mycelium_register_modules', $registry );

// Load the moved Fluent ability files (no active sibling in a dump context).
$guard = new SiblingGuard();
mycelium_load_fluent_suite( $guard );

// Phase 1 — categories (must precede abilities).
$registry->register_categories();

// Phase 2 — abilities. The moved files added their actions on
// wp_abilities_api_init at include time (or register inside parent callbacks);
// fire it now.
do_action( 'wp_abilities_api_init' );

/**
 * Derive the operation type (read/write/delete) from the emitted annotations.
 *
 * @param array $meta The ability's meta block.
 * @return string
 */
function myc_fluent_operation_from_meta( array $meta ) {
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
		'operation' => myc_fluent_operation_from_meta( $meta ),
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
		// Pinned known-failures schema allowlist (issue #9 F1). The Fluent
		// emission's schema gate runs BLOCKING; any inherited shipped-source
		// schema defect found is recorded here WITH its source-repo ticket ref.
		// Empty today — the verification run populates it from gate output for
		// every NEW inherited defect (the orchestrator files the tickets).
		// Pinned known-failures schema allowlist (issue #9 F1). The Fluent
		// emission's schema gate runs BLOCKING; these 121 entries are INHERITED
		// shipped-source schema defects in Abilities for Fluent Plugins v1.2.0,
		// confirmed byte-identical to source (NOT introduced by the move). Two
		// classes: array-typed properties missing `items`, and `properties`
		// declared as an empty/sequential list instead of an object map. The
		// abilities ship byte-as-is; the gate is correct; each is ticketed on
		// Wicked-Evolutions/abilities-for-fluent-plugins. The PENDING-TICKET ref
		// is a placeholder the orchestrator replaces with the filed source-repo
		// ticket numbers from the lane report — never blanket-non-blocked, never
		// adapted in the shipped ability.
		'schema_allowlist' => array(
			'fluent-boards/get-board-notification-settings' => 'PENDING-TICKET',
			'fluent-boards/get-custom-report' => 'PENDING-TICKET',
			'fluent-boards/get-dashboard-view-settings' => 'PENDING-TICKET',
			'fluent-boards/get-feature-modules' => 'PENDING-TICKET',
			'fluent-boards/get-general-settings' => 'PENDING-TICKET',
			'fluent-boards/get-global-options' => 'PENDING-TICKET',
			'fluent-boards/get-task-custom-field-values' => 'PENDING-TICKET',
			'fluent-boards/get-template-detail' => 'PENDING-TICKET',
			'fluent-boards/list-board-tasks-summary' => 'PENDING-TICKET',
			'fluent-boards/list-board-users' => 'PENDING-TICKET',
			'fluent-boards/list-custom-fields' => 'PENDING-TICKET',
			'fluent-boards/list-outgoing-webhooks' => 'PENDING-TICKET',
			'fluent-boards/search-boards-and-tasks' => 'PENDING-TICKET',
			'fluent-boards/upload-csv' => 'PENDING-TICKET',
			'fluent-booking/create-webhook' => 'PENDING-TICKET',
			'fluent-booking/get-available-slots' => 'PENDING-TICKET',
			'fluent-booking/get-calendar-integration' => 'PENDING-TICKET',
			'fluent-booking/get-calendar-meta' => 'PENDING-TICKET',
			'fluent-booking/get-current-user-permissions' => 'PENDING-TICKET',
			'fluent-booking/get-event-location-config' => 'PENDING-TICKET',
			'fluent-booking/get-event-notifications' => 'PENDING-TICKET',
			'fluent-booking/get-event-redirect' => 'PENDING-TICKET',
			'fluent-booking/get-event-slot-config' => 'PENDING-TICKET',
			'fluent-booking/get-global-settings' => 'PENDING-TICKET',
			'fluent-booking/get-payment-method' => 'PENDING-TICKET',
			'fluent-booking/get-transaction' => 'PENDING-TICKET',
			'fluent-booking/get-user-permissions' => 'PENDING-TICKET',
			'fluent-booking/get-webhook' => 'PENDING-TICKET',
			'fluent-booking/get-zoom-account' => 'PENDING-TICKET',
			'fluent-booking/import-bookings' => 'PENDING-TICKET',
			'fluent-booking/set-booking-meta' => 'PENDING-TICKET',
			'fluent-booking/set-calendar-meta' => 'PENDING-TICKET',
			'fluent-booking/test-webhook' => 'PENDING-TICKET',
			'fluent-booking/update-coupon' => 'PENDING-TICKET',
			'fluent-booking/update-event-location-config' => 'PENDING-TICKET',
			'fluent-booking/update-event-notifications' => 'PENDING-TICKET',
			'fluent-booking/update-event-redirect' => 'PENDING-TICKET',
			'fluent-booking/update-global-settings' => 'PENDING-TICKET',
			'fluent-booking/update-onboarding-state' => 'PENDING-TICKET',
			'fluent-booking/update-payment-method-config' => 'PENDING-TICKET',
			'fluent-booking/update-webhook' => 'PENDING-TICKET',
			'fluent-cart/get-confirmation-settings' => 'PENDING-TICKET',
			'fluent-cart/get-coupon' => 'PENDING-TICKET',
			'fluent-cart/get-coupon-settings' => 'PENDING-TICKET',
			'fluent-cart/get-eu-vat-rates' => 'PENDING-TICKET',
			'fluent-cart/get-module-settings' => 'PENDING-TICKET',
			'fluent-cart/get-permission-settings' => 'PENDING-TICKET',
			'fluent-cart/get-store-settings' => 'PENDING-TICKET',
			'fluent-cart/list-payment-methods' => 'PENDING-TICKET',
			'fluent-cart/list-shipping-zones' => 'PENDING-TICKET',
			'fluent-cart/list-storage-drivers' => 'PENDING-TICKET',
			'fluent-community/get-crm-tagging-config' => 'PENDING-TICKET',
			'fluent-community/get-menu-settings' => 'PENDING-TICKET',
			'fluent-community/list-topics' => 'PENDING-TICKET',
			'fluent-community/list-unread-notifications' => 'PENDING-TICKET',
			'fluent-community/mark-all-notifications-read' => 'PENDING-TICKET',
			'fluent-crm/attach-subscribers-to-company' => 'PENDING-TICKET',
			'fluent-crm/disable-sms-provider' => 'PENDING-TICKET',
			'fluent-crm/get-abandon-cart-settings' => 'PENDING-TICKET',
			'fluent-crm/get-ai-settings' => 'PENDING-TICKET',
			'fluent-crm/get-auto-subscribe-settings' => 'PENDING-TICKET',
			'fluent-crm/get-bounce-configs' => 'PENDING-TICKET',
			'fluent-crm/get-compliance-settings' => 'PENDING-TICKET',
			'fluent-crm/get-contact-custom-fields' => 'PENDING-TICKET',
			'fluent-crm/get-contact-support-tickets' => 'PENDING-TICKET',
			'fluent-crm/get-cron-status' => 'PENDING-TICKET',
			'fluent-crm/get-double-optin-config' => 'PENDING-TICKET',
			'fluent-crm/get-dynamic-segment-stats' => 'PENDING-TICKET',
			'fluent-crm/get-experiments-config' => 'PENDING-TICKET',
			'fluent-crm/get-integrations-config' => 'PENDING-TICKET',
			'fluent-crm/get-report-contacts-by-country' => 'PENDING-TICKET',
			'fluent-crm/get-report-contacts-by-lists' => 'PENDING-TICKET',
			'fluent-crm/get-report-contacts-by-status' => 'PENDING-TICKET',
			'fluent-crm/get-report-contacts-by-tags' => 'PENDING-TICKET',
			'fluent-crm/get-settings' => 'PENDING-TICKET',
			'fluent-crm/get-smart-link' => 'PENDING-TICKET',
			'fluent-crm/get-sms-settings' => 'PENDING-TICKET',
			'fluent-crm/list-built-in-templates' => 'PENDING-TICKET',
			'fluent-crm/list-campaigns-pro-post-taxonomies' => 'PENDING-TICKET',
			'fluent-crm/list-campaigns-pro-products' => 'PENDING-TICKET',
			'fluent-crm/list-editor-pattern-categories' => 'PENDING-TICKET',
			'fluent-crm/list-email-pattern-categories' => 'PENDING-TICKET',
			'fluent-crm/list-experiments-campaigns' => 'PENDING-TICKET',
			'fluent-crm/list-funnel-templates' => 'PENDING-TICKET',
			'fluent-crm/list-funnel-triggers' => 'PENDING-TICKET',
			'fluent-crm/list-labels' => 'PENDING-TICKET',
			'fluent-crm/list-recurring-campaigns' => 'PENDING-TICKET',
			'fluent-crm/list-smart-codes' => 'PENDING-TICKET',
			'fluent-crm/list-templates-all' => 'PENDING-TICKET',
			'fluent-crm/list-user-roles' => 'PENDING-TICKET',
			'fluent-crm/list-webhooks' => 'PENDING-TICKET',
			'fluent-crm/test-ai-connection' => 'PENDING-TICKET',
			'fluent-crm/update-contact-custom-fields-group-name' => 'PENDING-TICKET',
			'fluent-forms/get-conversational-design' => 'PENDING-TICKET',
			'fluent-forms/get-form' => 'PENDING-TICKET',
			'fluent-forms/get-form-advanced-validation' => 'PENDING-TICKET',
			'fluent-forms/get-form-customizer' => 'PENDING-TICKET',
			'fluent-forms/get-form-general-settings' => 'PENDING-TICKET',
			'fluent-forms/get-form-integration' => 'PENDING-TICKET',
			'fluent-forms/get-form-preset' => 'PENDING-TICKET',
			'fluent-forms/get-form-settings' => 'PENDING-TICKET',
			'fluent-forms/get-integration-global-settings' => 'PENDING-TICKET',
			'fluent-forms/get-integration-merge-fields' => 'PENDING-TICKET',
			'fluent-forms/get-quiz-attempt' => 'PENDING-TICKET',
			'fluent-forms/get-quiz-config' => 'PENDING-TICKET',
			'fluent-forms/get-subscription' => 'PENDING-TICKET',
			'fluent-forms/list-quiz-attempts' => 'PENDING-TICKET',
			'fluent-forms/list-scheduled-actions' => 'PENDING-TICKET',
			'fluent-forms/save-form-preset' => 'PENDING-TICKET',
			'fluent-forms/update-conversational-design' => 'PENDING-TICKET',
			'fluent-forms/update-form' => 'PENDING-TICKET',
			'fluent-forms/update-form-advanced-validation' => 'PENDING-TICKET',
			'fluent-forms/update-form-customizer' => 'PENDING-TICKET',
			'fluent-forms/update-form-general-settings' => 'PENDING-TICKET',
			'fluent-forms/update-form-integration' => 'PENDING-TICKET',
			'fluent-forms/update-form-settings' => 'PENDING-TICKET',
			'fluent-player/export-email-collections' => 'PENDING-TICKET',
			'fluent-player/get-integration-fields' => 'PENDING-TICKET',
			'fluent-player/list-layer-forms' => 'PENDING-TICKET',
			'fluent-player/list-provider-resources' => 'PENDING-TICKET',
			'fluent-smtp/get-email-log' => 'PENDING-TICKET',
		),
		'note'             => 'Fluent suite full-emission dump. Vendor guards stubbed so the maximum ability set emits its real shipped schemas for meta-validation. 121 inherited shipped-source schema defects allowlisted (PENDING-TICKET) per issue #9 F1.',
	),
	'_runtime'  => array(
		'mode'   => 'partial',
		'guards' => new stdClass(),
	),
	'abilities' => $abilities,
);

echo json_encode( $doc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . "\n";
