<?php
/**
 * Tests for PermissionManager.
 *
 * @package WickedEvolutions\McpAdapter\Tests
 */

namespace WickedEvolutions\McpAdapter\Tests\Unit\Admin;

use WickedEvolutions\McpAdapter\Admin\PermissionManager;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

class PermissionManagerTest extends TestCase {

	protected function set_up(): void {
		parent::set_up();
		PermissionManager::clear_cache();
		// Reset the in-memory options store.
		$GLOBALS['wp_test_options'] = array();
		unset( $GLOBALS['wp_test_fail_add_option'], $GLOBALS['wp_test_fail_update_option'] );
		unset( $GLOBALS['wp_test_filters'][ 'pre_option_' . PermissionManager::OPTION_NAME ] );
		unset( $GLOBALS['wpdb'] );
	}

	protected function tear_down(): void {
		unset( $GLOBALS['wp_test_fail_add_option'], $GLOBALS['wp_test_fail_update_option'] );
		unset( $GLOBALS['wp_test_filters'][ 'pre_option_' . PermissionManager::OPTION_NAME ] );
		PermissionManager::clear_cache();
		unset( $GLOBALS['wpdb'] );
		parent::tear_down();
	}

	// --- Permission derivation tests ---

	public function test_explicit_permission_read(): void {
		$ability = $this->make_ability( array( 'permission' => 'read' ) );
		$this->assertSame( 'read', PermissionManager::get_permission( $ability ) );
	}

	public function test_explicit_permission_write(): void {
		$ability = $this->make_ability( array( 'permission' => 'write' ) );
		$this->assertSame( 'write', PermissionManager::get_permission( $ability ) );
	}

	public function test_explicit_permission_delete(): void {
		$ability = $this->make_ability( array( 'permission' => 'delete' ) );
		$this->assertSame( 'delete', PermissionManager::get_permission( $ability ) );
	}

	public function test_explicit_permission_overrides_annotations(): void {
		$ability = $this->make_ability( array(
			'permission'  => 'write',
			'readonly'    => true,
			'destructive' => true,
		) );
		$this->assertSame( 'write', PermissionManager::get_permission( $ability ) );
	}

	public function test_readonly_derives_read(): void {
		$ability = $this->make_ability( array( 'readonly' => true ) );
		$this->assertSame( 'read', PermissionManager::get_permission( $ability ) );
	}

	public function test_destructive_derives_delete(): void {
		$ability = $this->make_ability( array( 'destructive' => true ) );
		$this->assertSame( 'delete', PermissionManager::get_permission( $ability ) );
	}

	public function test_not_readonly_not_destructive_derives_write(): void {
		$ability = $this->make_ability( array(
			'readonly'    => false,
			'destructive' => false,
		) );
		$this->assertSame( 'write', PermissionManager::get_permission( $ability ) );
	}

	public function test_readonly_false_destructive_false_derives_write(): void {
		$ability = $this->make_ability( array(
			'readonly'    => false,
			'destructive' => false,
			'idempotent'  => true,
		) );
		$this->assertSame( 'write', PermissionManager::get_permission( $ability ) );
	}

	public function test_no_annotations_defaults_to_read(): void {
		$ability = $this->make_ability( array() );
		$this->assertSame( 'read', PermissionManager::get_permission( $ability ) );
	}

	public function test_empty_meta_defaults_to_read(): void {
		$ability = new \WP_Ability( 'test/empty' );
		$this->assertSame( 'read', PermissionManager::get_permission( $ability ) );
	}

	public function test_invalid_explicit_permission_falls_through(): void {
		$ability = $this->make_ability( array( 'permission' => 'admin' ) );
		// 'admin' is not valid, so falls through to default.
		$this->assertSame( 'read', PermissionManager::get_permission( $ability ) );
	}

	// --- Enabled state tests ---

	public function test_default_enabled_when_no_settings(): void {
		$this->assertTrue( PermissionManager::is_enabled( 'test/ability' ) );
	}

	public function test_set_enabled_true(): void {
		PermissionManager::set_enabled( 'test/ability', true );
		$this->assertTrue( PermissionManager::is_enabled( 'test/ability' ) );
	}

	public function test_set_enabled_false(): void {
		PermissionManager::set_enabled( 'test/ability', false );
		$this->assertFalse( PermissionManager::is_enabled( 'test/ability' ) );
	}

	public function test_different_abilities_independent(): void {
		PermissionManager::set_enabled( 'test/one', true );
		PermissionManager::set_enabled( 'test/two', false );
		$this->assertTrue( PermissionManager::is_enabled( 'test/one' ) );
		$this->assertFalse( PermissionManager::is_enabled( 'test/two' ) );
	}

	public function test_explicit_patch_preserves_unseen_blocked_siblings(): void {
		$GLOBALS['wp_test_options'][ PermissionManager::OPTION_NAME ] = array(
			'test/visible' => array( 'enabled' => true ),
			'test/unseen'  => array( 'enabled' => false ),
		);
		PermissionManager::clear_cache();

		$this->assertTrue( PermissionManager::patch_enabled( array( 'test/visible' => false ) ) );
		$this->assertFalse( PermissionManager::is_enabled( 'test/visible' ) );
		$this->assertFalse( PermissionManager::is_enabled( 'test/unseen' ) );
	}

	public function test_explicit_patch_rejects_a_stale_cached_snapshot_without_overwriting_an_unseen_block(): void {
		$GLOBALS['wp_test_options'][ PermissionManager::OPTION_NAME ] = array(
			'test/a' => array( 'enabled' => true ),
			'test/b' => array( 'enabled' => true ),
		);
		PermissionManager::clear_cache();
		PermissionManager::get_settings(); // Request A's read.
		$GLOBALS['wp_test_options'][ PermissionManager::OPTION_NAME ]['test/b']['enabled'] = false; // Request B.

		$this->assertFalse( PermissionManager::patch_enabled( array( 'test/a' => false ) ) );
		$this->assertFalse( $GLOBALS['wp_test_options'][ PermissionManager::OPTION_NAME ]['test/b']['enabled'] );
	}

	public function test_sql_cas_uses_direct_raw_row_identity_invalidates_autoload_caches_and_reads_back(): void {
		$before = array( 'test/a' => array( 'enabled' => true ), 'test/b' => array( 'enabled' => false ) );
		$database = new class( maybe_serialize( $before ) ) {
			public string $options = 'wp_options'; public string $raw; public bool $interleave = false; public int $id = 42;
			public function __construct( string $raw ) { $this->raw = $raw; }
			public function prepare( $sql, ...$args ) { return array( $sql, $args ); }
			public function get_row( $prepared ) { return (object) array( 'option_id' => $this->id, 'option_value' => $this->raw, 'autoload' => 'yes' ); }
			public function query( $prepared ) { $args = $prepared[1]; if ( $this->interleave ) { $this->raw = maybe_serialize( array( 'test/a' => array( 'enabled' => true ), 'test/b' => array( 'enabled' => true ) ) ); $GLOBALS['wp_test_options'][ PermissionManager::OPTION_NAME ] = maybe_unserialize( $this->raw ); } if ( (int) $args[1] !== $this->id || $args[3] !== $this->raw ) { return 0; } $this->raw = $args[0]; $GLOBALS['wp_test_options'][ PermissionManager::OPTION_NAME ] = maybe_unserialize( $this->raw ); return 1; }
			public function get_var( $prepared ) { return $this->raw; }
		};
		$GLOBALS['wpdb'] = $database;
		$GLOBALS['wp_test_options'][ PermissionManager::OPTION_NAME ] = $before;
		$GLOBALS['wp_test_object_cache']['options'] = array( PermissionManager::OPTION_NAME => $before, 'alloptions' => array( PermissionManager::OPTION_NAME => $before ), 'notoptions' => array( PermissionManager::OPTION_NAME => true ) );

		$this->assertTrue( PermissionManager::patch_enabled( array( 'test/a' => false ) ) );
		$this->assertFalse( PermissionManager::is_enabled( 'test/a' ) );
		$this->assertFalse( PermissionManager::is_enabled( 'test/b' ) );
		$this->assertArrayNotHasKey( PermissionManager::OPTION_NAME, $GLOBALS['wp_test_object_cache']['options'] );
		$this->assertArrayNotHasKey( 'alloptions', $GLOBALS['wp_test_object_cache']['options'] );
		$this->assertArrayNotHasKey( 'notoptions', $GLOBALS['wp_test_object_cache']['options'] );

		PermissionManager::clear_cache(); $database->interleave = true;
		$this->assertFalse( PermissionManager::patch_enabled( array( 'test/a' => false ) ) );
		$this->assertTrue( $GLOBALS['wp_test_options'][ PermissionManager::OPTION_NAME ]['test/b']['enabled'] );
	}

	public function test_sql_cas_accepts_an_exactly_verified_noop_with_changed_row_semantics(): void {
		$already_saved = array( 'test/a' => array( 'enabled' => false ) );
		$database = new class( maybe_serialize( $already_saved ) ) {
			public string $options = 'wp_options'; public string $raw; public int $id = 42;
			public function __construct( string $raw ) { $this->raw = $raw; }
			public function prepare( $sql, ...$args ) { return array( $sql, $args ); }
			public function get_row( $prepared ) { return (object) array( 'option_id' => $this->id, 'option_value' => $this->raw ); }
			public function get_var( $prepared ) { return $this->raw; }
			public function query( $prepared ) { return 0; }
		};
		$GLOBALS['wpdb'] = $database;
		$GLOBALS['wp_test_options'][ PermissionManager::OPTION_NAME ] = $already_saved;

		$this->assertTrue( PermissionManager::patch_enabled( array( 'test/a' => false ) ) );
		$this->assertFalse( PermissionManager::is_enabled( 'test/a' ) );
	}

	// --- Validation tests ---

	public function test_valid_permissions(): void {
		$this->assertTrue( PermissionManager::is_valid_permission( 'read' ) );
		$this->assertTrue( PermissionManager::is_valid_permission( 'write' ) );
		$this->assertTrue( PermissionManager::is_valid_permission( 'delete' ) );
	}

	public function test_invalid_permissions(): void {
		$this->assertFalse( PermissionManager::is_valid_permission( '' ) );
		$this->assertFalse( PermissionManager::is_valid_permission( 'admin' ) );
		$this->assertFalse( PermissionManager::is_valid_permission( 'execute' ) );
	}

	// --- Constants tests ---

	public function test_option_name_constant(): void {
		$this->assertSame( 'mcp_adapter_ability_settings', PermissionManager::OPTION_NAME );
	}

	public function test_valid_permissions_array(): void {
		$this->assertSame( array( 'read', 'write', 'delete' ), PermissionManager::VALID_PERMISSIONS );
	}

	// --- Save settings tests ---

	public function test_save_settings_updates_cache(): void {
		$settings = array(
			'test/one' => array( 'enabled' => true ),
			'test/two' => array( 'enabled' => false ),
		);
		PermissionManager::save_settings( $settings );
		$this->assertTrue( PermissionManager::is_enabled( 'test/one' ) );
		$this->assertFalse( PermissionManager::is_enabled( 'test/two' ) );
	}

	public function test_clear_cache_reads_from_option_store(): void {
		// Set via option store directly to simulate persistent state.
		PermissionManager::set_enabled( 'test/cached', false );
		$this->assertFalse( PermissionManager::is_enabled( 'test/cached' ) );

		// Clear cache — forces re-read from get_option.
		PermissionManager::clear_cache();

		// The option store still has the value, so it should still be disabled.
		$this->assertFalse( PermissionManager::is_enabled( 'test/cached' ) );
	}

	public function test_clear_cache_with_empty_store_initializes_verified_defaults(): void {
		// Clear options store entirely.
		$GLOBALS['wp_test_options'] = array();
		PermissionManager::clear_cache();

		// No settings → default enabled.
		$this->assertTrue( PermissionManager::is_enabled( 'test/nonexistent' ) );
		$this->assertArrayHasKey( PermissionManager::OPTION_NAME, $GLOBALS['wp_test_options'] );
	}

	public function test_failed_first_install_initialization_fails_closed(): void {
		$GLOBALS['wp_test_fail_add_option'][ PermissionManager::OPTION_NAME ] = true;

		$this->assertFalse( PermissionManager::is_enabled( 'test/ability' ) );
		$this->assertFalse( PermissionManager::set_enabled( 'test/ability', true ) );
	}

	public function test_malformed_storage_fails_closed(): void {
		$GLOBALS['wp_test_options'][ PermissionManager::OPTION_NAME ] = array(
			'test/ability' => array( 'enabled' => 'yes' ),
		);

		$this->assertFalse( PermissionManager::is_enabled( 'test/ability' ) );
		$this->assertFalse( PermissionManager::is_enabled( 'test/unconfigured' ) );
	}

	public function test_unreadable_storage_fails_closed_without_propagating_backend_error(): void {
		$GLOBALS['wp_test_filters'][ 'pre_option_' . PermissionManager::OPTION_NAME ] = static function () {
			throw new \RuntimeException( 'Simulated unreadable option storage.' );
		};

		$this->assertFalse( PermissionManager::is_enabled( 'test/ability' ) );
	}

	public function test_failed_save_does_not_publish_unpersisted_cache(): void {
		$GLOBALS['wp_test_options'][ PermissionManager::OPTION_NAME ] = array(
			'test/ability' => array( 'enabled' => false ),
		);
		$GLOBALS['wp_test_fail_update_option'][ PermissionManager::OPTION_NAME ] = true;

		$this->assertFalse( PermissionManager::save_settings( array( 'test/ability' => array( 'enabled' => true ) ) ) );
		$this->assertFalse( PermissionManager::is_enabled( 'test/ability' ) );
	}

	public function test_operator_disabled_setting_remains_disabled(): void {
		$GLOBALS['wp_test_options'][ PermissionManager::OPTION_NAME ] = array(
			'test/ability' => array( 'enabled' => false ),
		);

		$this->assertFalse( PermissionManager::is_enabled( 'test/ability' ) );
		$this->assertTrue( PermissionManager::is_enabled( 'test/other' ) );
	}

	// --- Helper ---

	private function make_ability( array $annotations ): \WP_Ability {
		return new \WP_Ability( 'test/ability', array(
			'meta' => array( 'annotations' => $annotations ),
		) );
	}
}
