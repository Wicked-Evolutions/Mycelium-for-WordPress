<?php
/**
 * Unit Tests — Skills + Agents modules in the registry + permission store (Stage 6).
 *
 * Verifies the Slot 6 machinery proving itself on genuinely-new surface (issue
 * #17): registering the two new manifests (skills + agents) is the ONLY step
 * needed for the registry-derived PermissionStore to gate them. The store derives
 * its known-module set from the live registry (the $source_map fix), so:
 *   - both new modules appear in the registry,
 *   - both appear in the store's default_permissions() automatically,
 *   - both new categories register in Phase 1,
 *   - and the scope-drift safeguard (the registry-derived category enumeration)
 *     picks them up with no edit.
 *
 * Loads the REAL manifest files (the full module set) rather than synthetic
 * modules, so the 41 -> 43 module derivation is verified against shipped code.
 *
 * @package WickedEvolutions\Mycelium\Tests\Unit
 */

use PHPUnit\Framework\TestCase;
use WickedEvolutions\Mycelium\Core\ModuleRegistry;
use WickedEvolutions\Mycelium\Core\PermissionStore;

class SkillsAgentsModulesTest extends TestCase {

	private function repo_root(): string {
		return dirname( __DIR__, 2 );
	}

	/**
	 * Build a fresh registry with EVERY real manifest registered.
	 *
	 * Resets the shared action queue then BARE-requires each manifest (re-firing
	 * its add_action into the clean queue every call). This is the
	 * PermissionReportingReconciliationTest isolation pattern — bare `require`, not
	 * `require_once`, so it neither steals a sibling test's first-`require_once`
	 * load nor reads accumulated sibling state. (The move tests use the
	 * require_once-then-capture variant because each owns a single manifest file's
	 * first load; this test spans all five, so the re-includable form is correct.)
	 */
	private function full_registry(): ModuleRegistry {
		global $_wp_test_action_callbacks;
		$_wp_test_action_callbacks = array();

		$inc = $this->repo_root() . '/includes/';
		require $inc . 'modules.php';
		require $inc . 'modules-fluent.php';
		require $inc . 'modules-suites.php';
		require $inc . 'modules-knowledge.php';
		require $inc . 'modules-skills-agents.php';

		$registry = new ModuleRegistry();
		do_action( 'mycelium_register_modules', $registry );
		return $registry;
	}

	public function test_both_new_modules_register_in_the_registry() {
		$registry = $this->full_registry();
		$all      = $registry->all();
		$this->assertArrayHasKey( 'skills', $all );
		$this->assertArrayHasKey( 'agents', $all );
		// Stage 7b adds the approvals module to the same Mycelium-native manifest.
		$this->assertArrayHasKey( 'approvals', $all );
		// Stage 7c adds jobs + chat to the same manifest.
		$this->assertArrayHasKey( 'jobs', $all );
		$this->assertArrayHasKey( 'chat', $all );
		// Stage C7 adds the ability-layer discovery/call module.
		$this->assertArrayHasKey( 'abilities', $all );
	}

	public function test_module_count_grows_for_the_native_surfaces() {
		$registry = $this->full_registry();
		$slugs    = array_keys( $registry->all() );

		// 22 core + 13 fluent + 1 fluent-cross + 4 suites + 1 knowledge = 41 baseline,
		// + skills + agents (Stage 6) + approvals (Stage 7b) + jobs + chat (Stage 7c)
		// + abilities (Stage C7) = 47.
		$this->assertContains( 'abilities', $slugs );
		$this->assertContains( 'skills', $slugs );
		$this->assertContains( 'agents', $slugs );
		$this->assertContains( 'approvals', $slugs );
		$this->assertContains( 'jobs', $slugs );
		$this->assertContains( 'chat', $slugs );
		$this->assertSame( 47, count( $slugs ), 'Real module count is 41 + skills + agents + approvals + jobs + chat + abilities = 47.' );
	}

	public function test_both_new_categories_register_in_phase_one() {
		$registry = $this->full_registry();
		$cats     = $registry->active_category_slugs();
		$this->assertContains( 'skills', $cats );
		$this->assertContains( 'agents', $cats );
		$this->assertContains( 'approvals', $cats );
		$this->assertContains( 'jobs', $cats );
		$this->assertContains( 'chat', $cats );
		$this->assertContains( 'abilities', $cats );
	}

	public function test_permission_store_derives_defaults_for_both_new_modules() {
		global $_wp_options_store;
		$_wp_options_store = array();

		$store    = new PermissionStore( $this->full_registry() );
		$defaults = $store->default_permissions();

		// The Slot 6 machinery: a new manifest is automatically a known + gated
		// module. No READ_ONLY_MODULES entry, so they get the non-read-only default.
		$this->assertArrayHasKey( 'skills', $defaults );
		$this->assertArrayHasKey( 'agents', $defaults );
		$this->assertArrayHasKey( 'abilities', $defaults );
		$this->assertArrayHasKey( 'approvals', $defaults );
		$this->assertSame( array( 'read' => true, 'write' => true, 'delete' => false ), $defaults['skills'] );
		$this->assertSame( array( 'read' => true, 'write' => true, 'delete' => false ), $defaults['agents'] );
		$this->assertSame( array( 'read' => true, 'write' => true, 'delete' => false ), $defaults['abilities'] );
		$this->assertSame( array( 'read' => true, 'write' => true, 'delete' => false ), $defaults['approvals'] );

		$this->assertContains( 'skills', $store->known_modules() );
		$this->assertContains( 'agents', $store->known_modules() );
		$this->assertContains( 'abilities', $store->known_modules() );
		$this->assertContains( 'approvals', $store->known_modules() );
	}

	public function test_store_gates_the_new_abilities_by_operation() {
		global $_wp_options_store;
		$_wp_options_store = array();

		$store = new PermissionStore( $this->full_registry() );

		// read default ON, write default ON, delete default OFF — the gate the
		// kernel Registrar's injected permission_gate calls for these abilities.
		$this->assertTrue( $store->is_ability_enabled( 'mycelium/skills-list', 'skills', 'read' ) );
		$this->assertTrue( $store->is_ability_enabled( 'mycelium/skills-create', 'skills', 'write' ) );
		$this->assertFalse( $store->is_ability_enabled( 'mycelium/skills-archive', 'skills', 'delete' ) );
		$this->assertTrue( $store->is_ability_enabled( 'mycelium/agents-get', 'agents', 'read' ) );
		$this->assertTrue( $store->is_ability_enabled( 'mycelium/agents-create', 'agents', 'write' ) );
		$this->assertFalse( $store->is_ability_enabled( 'mycelium/agents-archive', 'agents', 'delete' ) );
		$this->assertTrue( $store->is_ability_enabled( 'mycelium/abilities-search', 'abilities', 'read' ) );
		$this->assertTrue( $store->is_ability_enabled( 'mycelium/abilities-call', 'abilities', 'write' ) );
	}

	public function test_category_to_module_map_includes_new_categories() {
		$store = new PermissionStore( $this->full_registry() );
		$map   = $store->category_to_module_map();
		// skills + agents + abilities + approvals: category slug == module slug (Mycelium-native).
		$this->assertSame( 'skills', $map['skills'] );
		$this->assertSame( 'agents', $map['agents'] );
		$this->assertSame( 'abilities', $map['abilities'] );
		$this->assertSame( 'approvals', $map['approvals'] );
	}
}
