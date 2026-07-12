<?php
/**
 * Unit Tests — Core\PermissionStore (the ONE permission store, ledger Slot 5).
 *
 * Covers the permission matrix (every module class × read/write/delete ×
 * default/override), the $source_map closure (Fluent + suite + adapter-adjacent
 * modules ARE in the defaults because they are in the registry), the hardened
 * intentional-patch sanitizer (Class G retired — a filtered save never disables
 * unsubmitted modules), per-ability override resolution, and the multisite option
 * path. The module SET is always derived from the registry, never a hardcoded
 * permission_defaults table.
 *
 * @package WickedEvolutions\Mycelium\Tests\Unit
 */

use PHPUnit\Framework\TestCase;
use WickedEvolutions\Mycelium\Core\Module;
use WickedEvolutions\Mycelium\Core\ModuleRegistry;
use WickedEvolutions\Mycelium\Core\PermissionStore;

class PermissionStoreTest extends TestCase {

	protected function setUp(): void {
		global $_wp_options_store, $_wp_registered_abilities;
		$_wp_options_store       = array();
		$_wp_registered_abilities = array();
		unset( $GLOBALS['_wp_test_is_multisite'] );
		unset( $GLOBALS['_wp_test_fail_add_option'], $GLOBALS['_wp_test_fail_update_option'], $GLOBALS['_wp_test_fail_add_site_option'], $GLOBALS['_wp_test_throw_get_option'] );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['_wp_test_fail_add_option'], $GLOBALS['_wp_test_fail_update_option'], $GLOBALS['_wp_test_fail_add_site_option'], $GLOBALS['_wp_test_throw_get_option'] );
		parent::tearDown();
	}

	/**
	 * Build a registry with one module per class:
	 *   - content      : core RWD (category == module)
	 *   - site-health  : core READ-ONLY
	 *   - surecart     : vendor suite RWD (category == module)
	 *   - crm          : Fluent RWD (category 'fluent-crm' != module 'crm')
	 *   - fluent-cross : Fluent cross-module (operational slug != category 'fluent')
	 */
	private function build_registry(): ModuleRegistry {
		$r = new ModuleRegistry();
		$r->register( new Module( 'content', array( 'categories' => array( 'content' ), 'detection' => null ) ) );
		$r->register( new Module( 'site-health', array( 'categories' => array( 'site-health' ), 'detection' => null ) ) );
		$r->register( new Module( 'surecart', array( 'categories' => array( 'surecart' ), 'detection' => null ) ) );
		$r->register( new Module( 'crm', array( 'categories' => array( 'fluent-crm' ), 'detection' => null ) ) );
		$r->register( new Module( 'fluent-cross', array( 'categories' => array( 'fluent' ), 'detection' => null ) ) );
		return $r;
	}

	private function store(): PermissionStore {
		return new PermissionStore( $this->build_registry() );
	}

	// ── Defaults derived from the registry (the $source_map closure) ──────────

	public function test_defaults_cover_every_registry_module() {
		$store    = $this->store();
		$defaults = $store->default_permissions();

		// Every registered module — including the Fluent and suite modules that the
		// alpha Abilities for AI permission_defaults NEVER carried — is present.
		$this->assertSame(
			array( 'content', 'site-health', 'surecart', 'crm', 'fluent-cross' ),
			array_keys( $defaults )
		);
	}

	public function test_default_rwd_module_is_read_write_on_delete_off() {
		$d = $this->store()->default_permissions();
		$this->assertSame( array( 'read' => true, 'write' => true, 'delete' => false ), $d['content'] );
		$this->assertSame( array( 'read' => true, 'write' => true, 'delete' => false ), $d['surecart'] );
		$this->assertSame( array( 'read' => true, 'write' => true, 'delete' => false ), $d['crm'] );
	}

	public function test_read_only_module_default_is_read_only() {
		$d = $this->store()->default_permissions();
		$this->assertSame( array( 'read' => true ), $d['site-health'] );
	}

	// ── The permission matrix: module class × op × default ────────────────────

	public function test_matrix_default_state_per_module_class() {
		$store = $this->store();

		// read defaults ON for every class; write ON for RWD classes; delete OFF.
		foreach ( array( 'content', 'surecart', 'crm', 'fluent-cross' ) as $m ) {
			$this->assertTrue( $store->can( $m, 'read' ),  "$m read default ON" );
			$this->assertTrue( $store->can( $m, 'write' ), "$m write default ON" );
			$this->assertFalse( $store->can( $m, 'delete' ), "$m delete default OFF" );
		}

		// read-only module: read ON, write/delete absent => deny.
		$this->assertTrue( $store->can( 'site-health', 'read' ) );
		$this->assertFalse( $store->can( 'site-health', 'write' ) );
		$this->assertFalse( $store->can( 'site-health', 'delete' ) );
	}

	public function test_gate_signature_matches_registrar_injection() {
		// is_ability_enabled( $ability_name, $module, $op ) — the exact shape the
		// kernel Registrar's permission_gate calls.
		$store = $this->store();
		$this->assertTrue( $store->is_ability_enabled( 'content/get-post', 'content', 'read' ) );
		$this->assertTrue( $store->is_ability_enabled( 'content/update-post', 'content', 'write' ) );
		$this->assertFalse( $store->is_ability_enabled( 'content/delete-post', 'content', 'delete' ) );
		// Fluent: ability name carries the fluent-crm category, module is 'crm'.
		$this->assertTrue( $store->is_ability_enabled( 'fluent-crm/get-contact', 'crm', 'read' ) );
	}

	// ── Stored overrides of the module-level state ────────────────────────────

	public function test_stored_module_permission_overrides_default() {
		$store = $this->store();
		// Operator turns delete ON for content and read OFF for surecart.
		update_option( PermissionStore::OPTION, array(
			'content'  => array( 'read' => true, 'write' => true, 'delete' => true ),
			'surecart' => array( 'read' => false, 'write' => false, 'delete' => false ),
		) );

		$this->assertTrue( $store->can( 'content', 'delete' ) );
		$this->assertFalse( $store->can( 'surecart', 'read' ) );
		// A module not in the stored option keeps its defaults.
		$this->assertTrue( $store->can( 'crm', 'write' ) );
	}

	// ── Per-ability overrides win over the module level ───────────────────────

	public function test_per_ability_override_wins_over_module() {
		$store = $this->store();
		update_option( PermissionStore::OPTION, array(
			'content'    => array( 'read' => true, 'write' => true, 'delete' => false ),
			'_overrides' => array(
				'content/update-post' => false, // disabled despite module write ON.
			),
		) );

		// Module-level write is ON, but the per-ability override forces this one OFF.
		$this->assertFalse( $store->is_ability_enabled( 'content/update-post', 'content', 'write' ) );
		// A sibling write ability with no override follows the module level (ON).
		$this->assertTrue( $store->is_ability_enabled( 'content/create-post', 'content', 'write' ) );
	}

	// ── The hardened sanitizer (Class G retired) ──────────────────────────────

	public function test_patch_preserves_unsubmitted_modules() {
		$store = $this->store();
		$existing = array(
			'content'  => array( 'read' => true, 'write' => true, 'delete' => true ),
			'surecart' => array( 'read' => true, 'write' => false, 'delete' => false ),
			'crm'      => array( 'read' => true, 'write' => true, 'delete' => false ),
		);

		// A FILTERED save: the operator only submitted the `content` module.
		$input = array( 'content' => array( 'read' => '1' ) ); // write/delete unchecked.

		$patched = $store->patch_permissions( $existing, $input );

		// content rebuilt from the submission: read ON, write/delete unchecked.
		$this->assertSame( array( 'read' => true, 'write' => false, 'delete' => false ), $patched['content'] );
		// surecart + crm were NOT submitted — preserved byte-identically (the #153
		// bug class: a filtered save must not silently disable them).
		$this->assertSame( $existing['surecart'], $patched['surecart'] );
		$this->assertSame( $existing['crm'], $patched['crm'] );
	}

	public function test_patch_scopes_overrides_to_submitted_modules() {
		$store = $this->store();
		$existing = array(
			'content'    => array( 'read' => true, 'write' => true, 'delete' => false ),
			'crm'        => array( 'read' => true, 'write' => true, 'delete' => false ),
			'_overrides' => array(
				'content/update-post'  => false, // belongs to the submitted module.
				'fluent-crm/send-mail' => false, // belongs to the UNsubmitted module.
			),
		);

		// Submit only `content`, with no override field => content's override drops.
		$input = array( 'content' => array( 'read' => '1', 'write' => '1' ) );

		$patched = $store->patch_permissions( $existing, $input );

		// The content override was dropped (operator made an authoritative module
		// decision); the crm override (unsubmitted module) is preserved.
		$this->assertArrayHasKey( '_overrides', $patched );
		$this->assertArrayNotHasKey( 'content/update-post', $patched['_overrides'] );
		$this->assertArrayHasKey( 'fluent-crm/send-mail', $patched['_overrides'] );
	}

	public function test_patch_stores_only_off_overrides_that_deviate() {
		$store = $this->store();
		$existing = $store->default_permissions();

		// Submit content (module write ON) with a per-ability OFF override that
		// genuinely deviates, and an ON override (dead weight — not stored).
		$input = array(
			'content'    => array( 'read' => '1', 'write' => '1' ),
			'_overrides' => array(
				'content/update-post' => '0', // OFF deviation — stored.
				'content/get-post'    => '1', // ON agrees with module — dropped.
			),
		);

		$patched = $store->patch_permissions( $existing, $input );

		$this->assertSame( false, $patched['_overrides']['content/update-post'] );
		$this->assertArrayNotHasKey( 'content/get-post', $patched['_overrides'] ?? array() );
	}

	public function test_patch_maps_fluent_category_override_to_module() {
		$store = $this->store();
		$existing = $store->default_permissions();

		// The override key carries the fluent-crm CATEGORY; it must map back to the
		// `crm` MODULE so it is scoped to a `crm` submission.
		$input = array(
			'crm'        => array( 'read' => '1', 'write' => '1' ),
			'_overrides' => array( 'fluent-crm/send-mail' => '0' ),
		);

		$patched = $store->patch_permissions( $existing, $input );
		$this->assertSame( false, $patched['_overrides']['fluent-crm/send-mail'] );
	}

	public function test_patch_maps_native_mycelium_slug_by_registered_category() {
		$r = $this->build_registry();
		$r->register( new Module( 'skills', array( 'categories' => array( 'skills' ), 'detection' => null ) ) );
		$store    = new PermissionStore( $r );
		$existing = $store->default_permissions();

		wp_register_ability(
			'mycelium/skills-create',
			array(
				'category'            => 'skills',
				'execute_callback'    => static function () {},
				'permission_callback' => static function () {
					return true;
				},
				'meta'                => array(),
			)
		);

		$input = array(
			'skills'     => array( 'read' => '1', 'write' => '1' ),
			'_overrides' => array( 'mycelium/skills-create' => '0' ),
		);

		$patched = $store->patch_permissions( $existing, $input );
		$this->assertSame( false, $patched['_overrides']['mycelium/skills-create'] );

		update_option( PermissionStore::OPTION, $patched );
		$this->assertFalse( $store->is_ability_enabled( 'mycelium/skills-create', 'skills', 'write' ) );
	}

	public function test_patch_drops_existing_native_override_when_live_ability_map_is_absent() {
		$r = $this->build_registry();
		$r->register( new Module( 'skills', array( 'categories' => array( 'skills' ), 'detection' => null ) ) );
		$store = new PermissionStore( $r );

		$existing = $store->default_permissions();
		$existing['_overrides'] = array(
			'mycelium/skills-create' => false,
			'content/update-post'    => false,
		);

		$patched = $store->patch_permissions(
			$existing,
			array( 'skills' => array( 'read' => '1', 'write' => '1' ) )
		);

		$this->assertArrayNotHasKey( 'mycelium/skills-create', $patched['_overrides'] ?? array() );
		$this->assertSame( false, $patched['_overrides']['content/update-post'] );
	}

	public function test_pre_release_native_override_applies_to_canonical_ability_name() {
		$r = $this->build_registry();
		$r->register( new Module( 'skills', array( 'categories' => array( 'skills' ), 'detection' => null ) ) );
		$store = new PermissionStore( $r );

		$stored = $store->default_permissions();
		$stored['_overrides'] = array( 'mycelium/skills/create' => false );
		update_option( PermissionStore::OPTION, $stored );

		$this->assertFalse( $store->is_ability_enabled( 'mycelium/skills-create', 'skills', 'write' ) );
	}

	public function test_patch_rewrites_pre_release_native_override_to_canonical_name() {
		$r = $this->build_registry();
		$r->register( new Module( 'skills', array( 'categories' => array( 'skills' ), 'detection' => null ) ) );
		$store = new PermissionStore( $r );

		$patched = $store->patch_permissions(
			$store->default_permissions(),
			array(
				'skills'     => array( 'read' => '1', 'write' => '1' ),
				'_overrides' => array( 'mycelium/skills/create' => '0' ),
			)
		);

		$this->assertArrayNotHasKey( 'mycelium/skills/create', $patched['_overrides'] );
		$this->assertFalse( $patched['_overrides']['mycelium/skills-create'] );
	}

	// ── Unknown module is never silently write-enabled ────────────────────────

	public function test_unknown_module_denies_write_and_delete() {
		$store = $this->store();
		// A module with no manifest: read defaults true (the safe-read fallback),
		// write/delete deny — a surface the store doesn't recognise cannot write.
		$this->assertFalse( $store->can( 'totally-unknown', 'write' ) );
		$this->assertFalse( $store->can( 'totally-unknown', 'delete' ) );
	}

	// ── Category → module map is derived, not hardcoded ───────────────────────

	public function test_category_to_module_map_is_registry_derived() {
		$map = $this->store()->category_to_module_map();
		$this->assertSame( 'content', $map['content'] );
		$this->assertSame( 'surecart', $map['surecart'] );
		$this->assertSame( 'crm', $map['fluent-crm'] );      // category -> module.
		$this->assertSame( 'fluent-cross', $map['fluent'] ); // cross-module slug.
	}

	// ── First read persists defaults; multisite path uses network option ──────

	public function test_first_read_persists_defaults_single_site() {
		$store = $this->store();
		$this->assertFalse( get_option( PermissionStore::OPTION, false ) );
		$store->resolved();
		$this->assertIsArray( get_option( PermissionStore::OPTION, false ) );
	}

	public function test_multisite_uses_network_option() {
		$GLOBALS['_wp_test_is_multisite'] = true;
		$store = $this->store();
		$store->resolved();

		// The network option store is populated; the single-site option is not.
		$this->assertIsArray( get_site_option( PermissionStore::OPTION, false ) );
		$this->assertFalse( get_option( PermissionStore::OPTION, false ) );
	}

	public function test_failed_first_install_initialization_denies_every_operation() {
		$GLOBALS['_wp_test_fail_add_option'][ PermissionStore::OPTION ] = true;
		$store = $this->store();

		$this->assertFalse( $store->can( 'content', 'read' ) );
		$this->assertFalse( $store->can( 'content', 'write' ) );
		$this->assertFalse( $store->is_ability_enabled( 'content/update-post', 'content', 'write' ) );
	}

	public function test_malformed_storage_fails_closed() {
		global $_wp_options_store;
		$_wp_options_store[ PermissionStore::OPTION ] = array( 'content' => 'enabled' );
		$store = $this->store();

		$this->assertFalse( $store->can( 'content', 'read' ) );
		$this->assertFalse( $store->can( 'content', 'write' ) );
	}

	public function test_unreadable_storage_fails_closed_without_propagating_backend_error() {
		$GLOBALS['_wp_test_throw_get_option'][ PermissionStore::OPTION ] = true;
		$store = $this->store();

		$this->assertFalse( $store->can( 'content', 'read' ) );
		$this->assertFalse( $store->can( 'content', 'write' ) );
	}

	public function test_operator_disabled_permissions_remain_disabled() {
		update_option( PermissionStore::OPTION, array( 'content' => array( 'read' => false, 'write' => false, 'delete' => false ) ) );
		$store = $this->store();

		$this->assertFalse( $store->can( 'content', 'read' ) );
		$this->assertFalse( $store->can( 'content', 'write' ) );
	}

	public function test_failed_update_is_reported_and_not_cached_as_trusted() {
		$store = $this->store();
		$store->resolved();
		$GLOBALS['_wp_test_fail_update_option'][ PermissionStore::OPTION ] = true;

		$this->assertFalse( $store->update_option( array( 'content' => array( 'read' => false ) ) ) );
		$this->assertFalse( $store->can( 'content', 'write' ) );
	}
}
