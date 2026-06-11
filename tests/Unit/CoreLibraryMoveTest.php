<?php
/**
 * Unit Tests — WordPress core ability library move (Stage 2.1).
 *
 * Boots the moved Abilities for AI core library through the kernel — the
 * Abilities_For_AI_Registrar compat adapter, the module manifests, and the 24
 * byte-faithful ability files — and asserts the move invariants in PHP:
 *
 *   - the full library registers 177 abilities across 22 in-scope categories,
 *   - the two-phase discipline holds (every ability's category is registered),
 *   - the compat adapter maps ( module, capability ) -> kernel Registrar with
 *     category = module, and per-ability `category` overrides still flow,
 *   - compiled/replaces meta is namespaced under meta['wicked_evolutions']
 *     (never top-level — issue #7 F1),
 *   - the permission gate emits mycelium_ability_disabled (issue #7 F2) when
 *     denied via an injected gate.
 *
 * @package WickedEvolutions\Mycelium\Tests
 */

use PHPUnit\Framework\TestCase;
use WickedEvolutions\Mycelium\Core\ModuleRegistry;
use WickedEvolutions\Mycelium\Core\Registrar;
use WickedEvolutions\Mycelium\Core\SiblingGuard;

// Registration-time WP functions the moved files call outside their callbacks.
// is_multisite() must be true so the multisite module's top-level guard does not
// skip its six abilities. The shared wordpress-stubs.php now owns the is_multisite()
// stub (it reads $GLOBALS['_wp_test_is_multisite']); set the flag at file-parse
// time, before the abilities-loader includes the multisite module file.
$GLOBALS['_wp_test_is_multisite'] = true;
if ( ! function_exists( 'is_multisite' ) ) {
	// Fallback only when this file is parsed without the shared stubs loaded.
	function is_multisite() {
		return true;
	}
}
if ( ! function_exists( '__' ) ) {
	function __( $text, $domain = 'default' ) {
		return $text;
	}
}

require_once dirname( __DIR__, 2 ) . '/includes/compat.php';
require_once dirname( __DIR__, 2 ) . '/includes/abilities-loader.php';
// NOTE: includes/modules.php is required inside setUpBeforeClass() on a clean
// action queue, so its add_action('mycelium_register_modules') side effect is
// captured before any sibling test can wipe the shared queue. It is NOT
// required here at file-parse time (a require_once there would no-op when the
// capture runs, losing the handler).

final class CoreLibraryMoveTest extends TestCase {

	/** Categories that move in Stage 2.1 (everything except vendor suites + KL). */
	private const IN_SCOPE_CATEGORIES = array(
		'content', 'taxonomies', 'plugins', 'media', 'users', 'comments', 'menus',
		'blocks', 'patterns', 'meta', 'settings', 'site-health', 'cache', 'cron',
		'themes', 'rest', 'rewrite', 'filesystem', 'revisions', 'multisite',
		'diagnostic', 'editorial',
	);

	/**
	 * Boot the full library against fresh registries and return the registered
	 * abilities array (slug => args), plus the registered category slugs.
	 *
	 * @return array{abilities: array, categories: array}
	 */
	/**
	 * The moved-file `wp_abilities_api_init` closures, captured once after the
	 * first library load. The ability files use require_once, so their
	 * add_action() side effect fires only on first include — and a SIBLING test
	 * (ActivityListenerTest / SiblingGuardTest) may have wiped the shared action
	 * queue ($_wp_test_action_callbacks) in its setUp. Capturing the closures
	 * once lets this test re-establish them on a clean queue every boot,
	 * independent of sibling-test execution order.
	 *
	 * @var callable[]
	 */
	private static $captured_ability_actions = array();

	/**
	 * The mycelium_register_modules handler (from includes/modules.php), captured
	 * once. Same require_once / queue-wipe hazard as the ability actions.
	 *
	 * @var callable[]
	 */
	private static $captured_module_actions = array();

	/**
	 * Capture the manifest + ability registration closures ONCE, on a clean
	 * action queue, before any test in this class runs. The moved files
	 * (modules.php and the 24 ability files) add their handlers via add_action()
	 * at include time, and require_once fires that side effect exactly once. A
	 * SIBLING test file (ActivityListenerTest / SiblingGuardTest) wipes the
	 * shared $_wp_test_action_callbacks in its setUp; capturing here, in
	 * setUpBeforeClass, snapshots the handlers before that can happen and lets
	 * boot_library re-establish a clean queue every call.
	 */
	public static function setUpBeforeClass(): void {
		global $_wp_test_action_callbacks;

		if ( ! defined( 'MYCELIUM_PATH' ) ) {
			define( 'MYCELIUM_PATH', dirname( __DIR__, 2 ) . '/' );
		}

		// is_multisite() (shared stub) must report true BEFORE the multisite module
		// file is first required below — its top-level `if ( ! is_multisite() )`
		// guard runs at include time. Set here so the result is order-independent of
		// any sibling test that toggles the flag (e.g. PermissionStoreTest).
		$GLOBALS['_wp_test_is_multisite'] = true;

		$_wp_test_action_callbacks = array();
		// Bare `require` (re-includable; modules.php only adds the manifest closure
		// and has function_exists-guarded defs) so this capture is independent of
		// whether an earlier-alphabetical test class loaded modules.php first — a
		// require_once would no-op and leave the capture empty.
		require MYCELIUM_PATH . 'includes/modules.php'; // adds the register-modules handler.

		$permissive_guard = new class() extends SiblingGuard {
			public function should_register() {
				return true;
			}
		};
		mycelium_load_core_ability_library( $permissive_guard ); // first load -> adds handlers.

		self::$captured_module_actions  = $_wp_test_action_callbacks['mycelium_register_modules'] ?? array();
		self::$captured_ability_actions = $_wp_test_action_callbacks['wp_abilities_api_init'] ?? array();
	}

	private function boot_library(): array {
		global $_wp_registered_abilities, $_wp_registered_ability_categories,
			$_wp_options_store, $_wp_test_action_callbacks;

		// Clean slate for every boot — re-establish the captured handlers on a
		// fresh queue, independent of any sibling-test wipe or leaked state.
		$_wp_registered_abilities          = array();
		$_wp_registered_ability_categories = array();
		$_wp_options_store                 = array();
		$_wp_test_action_callbacks         = array(
			'mycelium_register_modules' => self::$captured_module_actions,
			'wp_abilities_api_init'     => self::$captured_ability_actions,
		);

		$registry = new ModuleRegistry();
		do_action( 'mycelium_register_modules', $registry ); // Phase 0: manifests.
		$registry->register_categories();                    // Phase 1: categories.
		do_action( 'wp_abilities_api_init' );                // Phase 2: abilities.

		return array(
			'abilities'  => $_wp_registered_abilities,
			'categories' => array_keys( $_wp_registered_ability_categories ),
		);
	}

	public function test_full_library_registers_177_abilities(): void {
		$booted = $this->boot_library();
		$this->assertCount( 177, $booted['abilities'],
			'The moved core library must register exactly 177 in-scope abilities.' );
	}

	public function test_only_in_scope_categories_are_present(): void {
		$booted = $this->boot_library();
		$cats   = array();
		foreach ( $booted['abilities'] as $args ) {
			$cats[ $args['category'] ] = true;
		}
		$present = array_keys( $cats );
		sort( $present );
		$expected = self::IN_SCOPE_CATEGORIES;
		sort( $expected );
		$this->assertSame( $expected, $present );
	}

	public function test_two_phase_every_ability_category_registered(): void {
		$booted = $this->boot_library();
		$registered_cats = $booted['categories'];
		foreach ( $booted['abilities'] as $slug => $args ) {
			$this->assertContains(
				$args['category'],
				$registered_cats,
				"Ability {$slug} references category '{$args['category']}' which was not "
				. 'registered in Phase 1 — WordPress would silently drop it.'
			);
		}
	}

	public function test_compiled_replaces_meta_is_namespaced_never_top_level(): void {
		$booted = $this->boot_library();
		foreach ( $booted['abilities'] as $slug => $args ) {
			$meta = $args['meta'] ?? array();
			$this->assertArrayNotHasKey( 'compiled', $meta,
				"Ability {$slug} has top-level meta['compiled'] — must be namespaced (issue #7 F1)." );
			$this->assertArrayNotHasKey( 'replaces', $meta,
				"Ability {$slug} has top-level meta['replaces'] — must be namespaced (issue #7 F1)." );
		}
	}

	public function test_a_known_compiled_ability_carries_namespaced_bucket(): void {
		$booted = $this->boot_library();
		// multisite/list-sites carries compiled=false + replaces='network/sites.php'.
		$this->assertArrayHasKey( 'multisite/list-sites', $booted['abilities'] );
		$meta = $booted['abilities']['multisite/list-sites']['meta'];
		$this->assertArrayHasKey( 'wicked_evolutions', $meta );
		$this->assertArrayHasKey( 'replaces', $meta['wicked_evolutions'] );
		$this->assertSame( 'network/sites.php', $meta['wicked_evolutions']['replaces'] );
	}

	public function test_compat_adapter_defaults_category_to_module(): void {
		// The adapter maps ( 'cron', 'manage_options' ) -> kernel Registrar with
		// category = module. A cron ability with no explicit category lands in
		// the 'cron' category.
		$booted = $this->boot_library();
		$this->assertArrayHasKey( 'cron/list-events', $booted['abilities'] );
		$this->assertSame( 'cron', $booted['abilities']['cron/list-events']['category'] );
	}

	public function test_divergent_suite_get_status_category_is_settings(): void {
		// The one slug whose name prefix != category: suite/get-status is a direct
		// wp_register_ability call carrying an explicit category 'settings'.
		$booted = $this->boot_library();
		$this->assertArrayHasKey( 'suite/get-status', $booted['abilities'] );
		$this->assertSame( 'settings', $booted['abilities']['suite/get-status']['category'] );
	}

	public function test_permission_gate_emits_mycelium_ability_disabled(): void {
		// Issue #7 F2: the kernel Registrar's injected permission gate emits the
		// renamed error code when it denies. Drive a denying gate directly.
		global $_wp_registered_abilities;
		$_wp_registered_abilities = array();
		$reg = new Registrar( 'cron', 'cron', array(
			'permission_gate' => static function () {
				return false; // deny.
			},
		) );
		$reg->write( 'cron/run-event', array(
			'label'        => 'Run Cron Event',
			'description'  => 'Fires a cron hook.',
			'input_schema' => array( 'type' => 'object' ),
			'callback'     => static function () {
				return array( 'ran' => true );
			},
		) );
		$result = $_wp_registered_abilities['cron/run-event']['execute_callback']( array() );
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'mycelium_ability_disabled', $result->get_error_code() );
	}
}
