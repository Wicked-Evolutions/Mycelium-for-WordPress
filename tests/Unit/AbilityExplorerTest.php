<?php
/** @package WickedEvolutions\Mycelium\Tests\Unit */

use PHPUnit\Framework\TestCase;
use WickedEvolutions\Mycelium\Admin\AbilityExplorer;
use WickedEvolutions\Mycelium\Admin\CockpitShell;
use WickedEvolutions\Mycelium\Core\Module;
use WickedEvolutions\Mycelium\Core\ModuleRegistry;
use WickedEvolutions\Mycelium\Core\PermissionStore;
use WickedEvolutions\Mycelium\Core\SiblingGuard;

if ( ! function_exists( 'mycelium_mcp_adapter_enabled' ) ) {
	/** Test seam for the shell's MCP availability predicate. */
	function mycelium_mcp_adapter_enabled(): bool {
		return $GLOBALS['wp_test_mcp_adapter_enabled'] ?? true;
	}
}

if ( ! function_exists( 'network_home_url' ) ) {
	function network_home_url( $path = '' ): string {
		return rtrim( $GLOBALS['wp_test_network_home_url'] ?? 'https://network.example.test', '/' ) . '/' . ltrim( (string) $path, '/' );
	}
}

if ( ! function_exists( 'get_current_network_id' ) ) {
	function get_current_network_id(): int {
		return (int) ( $GLOBALS['wp_test_current_network_id'] ?? 1 );
	}
}

/** Minimal exact-state database seam for the AbilityExplorer save caller. */
class AbilityExplorerConditionalWpdb {
	public $options = 'wp_options';
	public $sitemeta = 'wp_sitemeta';
	public $before_write;
	public $fail_reads = false;
	public $fail_writes = false;
	public $last_error = '';
	public $query_calls = array();
	private $last_args = array();

	public function prepare( $query, ...$args ) {
		$this->last_args = $args;
		return $query;
	}

	public function get_results( $query, $output = null ) {
		if ( $this->fail_reads ) {
			$this->last_error = 'SELECT command denied';
			return false;
		}
		$this->last_error = '';
		$key = false !== strpos( $query, $this->sitemeta ) ? 'site:' . PermissionStore::OPTION : PermissionStore::OPTION;
		if ( ! array_key_exists( $key, $GLOBALS['_wp_options_store'] ) ) {
			return array();
		}
		$raw = maybe_serialize( $GLOBALS['_wp_options_store'][ $key ] );
		if ( false !== strpos( $query, $this->sitemeta ) ) {
			return array( array( 'meta_id' => 31, 'site_id' => (string) ( $GLOBALS['wp_test_current_network_id'] ?? 1 ), 'meta_value' => $raw ) );
		}
		return array( array( 'option_id' => 11, 'option_value' => $raw, 'autoload' => 'yes' ) );
	}

	public function query( $query ) {
		$this->query_calls[] = $query;
		$this->last_error = '';
		if ( $this->fail_writes ) {
			$this->last_error = 'UPDATE command denied';
			return false;
		}
		if ( 0 === strpos( $query, 'INSERT INTO ' ) ) {
			if ( array_key_exists( PermissionStore::OPTION, $GLOBALS['_wp_options_store'] ) ) {
				$this->last_error = "Duplicate entry 'mycelium_permissions' for key 'option_name'";
				return false;
			}
			$GLOBALS['_wp_options_store'][ PermissionStore::OPTION ] = maybe_unserialize( $this->last_args[1] );
			return 1;
		}
		if ( is_callable( $this->before_write ) ) {
			$callback = $this->before_write;
			$this->before_write = null;
			$callback();
		}
		$is_network = false !== strpos( $query, $this->sitemeta );
		$key = $is_network ? 'site:' . PermissionStore::OPTION : PermissionStore::OPTION;
		$expected = $this->last_args[ $is_network ? 4 : 3 ] ?? null;
		if ( ! array_key_exists( $key, $GLOBALS['_wp_options_store'] ) || $expected !== maybe_serialize( $GLOBALS['_wp_options_store'][ $key ] ) ) {
			return 0;
		}
		$GLOBALS['_wp_options_store'][ $key ] = maybe_unserialize( $this->last_args[0] );
		return 1;
	}

	public function get_var( $query ) {
		$this->last_error = '';
		$is_network = false !== strpos( $query, $this->sitemeta );
		$key = $is_network ? 'site:' . PermissionStore::OPTION : PermissionStore::OPTION;
		$expected = $this->last_args[ $is_network ? 3 : 2 ] ?? null;
		return array_key_exists( $key, $GLOBALS['_wp_options_store'] ) && $expected === maybe_serialize( $GLOBALS['_wp_options_store'][ $key ] ) ? '1' : null;
	}
}

class AbilityExplorerTest extends TestCase {

	protected function setUp(): void {
		global $_wp_options_store, $_wp_registered_abilities;
		$_wp_options_store = array();
		$_wp_registered_abilities = array();
		$GLOBALS['_wp_test_action_callbacks'] = array();
		$GLOBALS['_wp_test_filter_callbacks'] = array();
		$GLOBALS['wpdb'] = new AbilityExplorerConditionalWpdb();
		if ( class_exists( '\\WickedEvolutions\\McpAdapter\\Admin\\PermissionManager' ) ) {
			\WickedEvolutions\McpAdapter\Admin\PermissionManager::clear_cache();
		}
		$_GET = array();
		unset( $GLOBALS['_wp_test_is_multisite'], $GLOBALS['wp_test_is_network_admin'], $GLOBALS['_test_user_caps'], $GLOBALS['_wp_test_fail_update_option'], $GLOBALS['wp_test_home_url'], $GLOBALS['wp_test_network_home_url'], $GLOBALS['wp_test_current_network_id'], $GLOBALS['wp_test_current_blog_id'], $GLOBALS['_test_current_user_id'] );
		$GLOBALS['wp_test_mcp_adapter_enabled'] = true;
		$this->register_ability( 'content/get-post', 'content', 'read' );
		$this->register_ability( 'content/update-post', 'content', 'write' );
		$this->register_ability( 'content/create-post', 'content', 'write' );
		$this->register_ability( 'crm/send-mail', 'fluent-crm', 'write' );
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'], $GLOBALS['_wp_test_filter_callbacks'], $GLOBALS['_wp_test_action_callbacks'] );
		parent::tearDown();
	}

	private function register_ability( string $name, string $category, string $operation ): void {
		wp_register_ability( $name, array(
			'label' => $name,
			'description' => 'Test ability ' . $name,
			'category' => $category,
			'input_schema' => array( 'type' => 'object' ),
			'execute_callback' => static function () {},
			'permission_callback' => static function () { return true; },
			'meta' => array( 'annotations' => array( 'permission' => $operation ) ),
		) );
	}

	private function explorer(): AbilityExplorer {
		$registry = new ModuleRegistry();
		$registry->register( new Module( 'content', array( 'label' => 'Content', 'categories' => array( 'content' ), 'detection' => null ) ) );
		$registry->register( new Module( 'crm', array( 'label' => 'CRM', 'categories' => array( 'fluent-crm' ), 'detection' => null ) ) );
		$registry->register( new Module( 'missing-vendor', array( 'categories' => array( 'missing-vendor' ), 'detection' => 'MYCELIUM_TEST_MISSING_VENDOR' ) ) );
		return new AbilityExplorer( $registry, new PermissionStore( $registry ) );
	}

	private function changes( array $modules = array(), array $overrides = array() ): string {
		return wp_json_encode( array( 'modules' => $modules, 'overrides' => $overrides ) );
	}

	public function test_catalog_projects_only_published_detected_registry_abilities(): void {
		$catalog = $this->explorer()->catalog();
		$this->assertCount( 4, $catalog );
		$this->assertSame( 'content', $catalog[0]['module'] );
		$this->assertNotContains( 'missing-vendor', array_column( $catalog, 'module' ) );
	}

	public function test_catalog_honors_every_page_size_and_keeps_permission_filters(): void {
		for ( $i = 0; $i < 251; $i++ ) { $this->register_ability( sprintf( 'content/paged-%03d', $i ), 'content', 'read' ); }
		$explorer = $this->explorer();
		$catalog = new ReflectionMethod( $explorer, 'filtered_catalog' );
		foreach ( array( 10, 20, 50, 100, 150, 300 ) as $size ) {
			$_GET = array( 'abilities_view' => 'permissions', 'permission_panel' => 'abilities', 'ability_query' => 'paged-', 'per_page' => (string) $size );
			$result = $catalog->invoke( $explorer );
			$this->assertCount( min( $size, 251 ), $result['items'] );
			$this->assertSame( 251, $result['total'] );
			$this->assertSame( $size, $result['per_page'] );
		}
		$_GET['per_page'] = '150';
		$_GET['ability_page'] = '2';
		$result = $catalog->invoke( $explorer );
		$this->assertCount( 101, $result['items'] );
		$this->assertSame( 'content/paged-150', $result['items'][0]['name'] );
		ob_start(); $explorer->render(); $html = html_entity_decode( (string) ob_get_clean(), ENT_QUOTES );
		$this->assertStringContainsString( '151–251 of 251', $html );
		$this->assertStringContainsString( 'name="per_page" value="150"', $html );
		$this->assertStringContainsString( 'permission_panel=abilities&ability_query=paged-', $html );
	}

	public function test_renderer_projects_compact_governance_states_and_a_detailed_inspector(): void {
		ob_start();
		$this->explorer()->render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( '<h1>Abilities</h1>', $html );
		$this->assertStringContainsString( '<th>Site policy</th><th>MCP access</th>', $html );
		$this->assertStringContainsString( '>All <span class="mycelium-ability-view-count">4</span>', $html );
		$this->assertStringContainsString( 'Site blocked', $html );
		$this->assertStringContainsString( 'MCP blocked', $html );
		$this->assertStringContainsString( 'MCP Data Protection', $html );
		$this->assertStringContainsString( 'button button-primary', $html );
		$this->assertStringContainsString( 'mycelium-ability-name', $html );
		$this->assertStringContainsString( 'href="https://example.com/wp-admin/admin.php?page=mcp-adapter&tab=abilities&subtab=mcp-access&mycelium_area=abilities"', $html );
		$this->assertStringContainsString( 'data-mycelium-inspector hidden', $html );
		$this->assertStringContainsString( 'Input schema', $html );
		$this->assertStringContainsString( 'OAuth / agent scope', $html );
		$this->assertStringNotContainsString( '<details>', $html );
	}

	public function test_view_tabs_use_stable_filter_keys_preserve_common_filters_and_reset_pagination(): void {
		update_option( PermissionStore::OPTION, array( 'content' => array( 'read' => true, 'write' => false, 'delete' => false ) ) );
		$_GET = array(
			'ability_query'    => 'UPDATE',
			'ability_module'   => 'content',
			'ability_category' => 'content',
			'ability_operation' => 'write',
			'ability_state'    => 'site-blocked',
			'ability_page'     => '9',
		);
		ob_start();
		$this->explorer()->render();
		$html = html_entity_decode( (string) ob_get_clean(), ENT_QUOTES );

		$this->assertStringContainsString( 'ability_state=site-blocked" aria-current="page">Site blocked <span class="mycelium-ability-view-count">1</span>', $html );
		$this->assertStringContainsString( 'ability_query=UPDATE&ability_module=content&ability_category=content&ability_operation=write&ability_state=mcp-blocked', $html );
		$this->assertStringNotContainsString( 'ability_page=9', $html );
		$this->assertStringContainsString( 'content/update-post', $html );
		$this->assertStringNotContainsString( 'content/create-post</button>', $html );
	}

	public function test_mcp_blocked_view_uses_the_adapter_boolean_gate_not_a_display_label(): void {
		require_once dirname( __DIR__, 2 ) . '/src/McpAdapter/Admin/PermissionManager.php';
		\WickedEvolutions\McpAdapter\Admin\PermissionManager::clear_cache();
		update_option( \WickedEvolutions\McpAdapter\Admin\PermissionManager::OPTION_NAME, array(
			'content/update-post' => array( 'enabled' => false ),
		) );
		$_GET = array( 'ability_state' => 'mcp-blocked' );
		ob_start();
		$this->explorer()->render();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'MCP blocked <span class="mycelium-ability-view-count">1</span>', $html );
		$this->assertStringContainsString( 'content/update-post</button>', $html );
		$this->assertStringNotContainsString( 'content/create-post</button>', $html );
	}

	public function test_permissions_start_with_module_defaults_and_open_refinements_for_searches(): void {
		$_GET = array( 'abilities_view' => 'permissions' );
		ob_start();
		$this->explorer()->render();
		$collapsed = (string) ob_get_clean();
		$this->assertStringContainsString( 'permission_panel=abilities', $collapsed );
		$this->assertStringNotContainsString( 'data-mycelium-ability=', $collapsed );
		$this->assertStringContainsString( 'mycelium-ability-switch-track', $collapsed );

		$_GET['ability_query'] = 'content';
		ob_start();
		$this->explorer()->render();
		$open = (string) ob_get_clean();
		$this->assertStringContainsString( '<details class="mycelium-ability-refinements" open>', $open );
	}

	public function test_context_navigation_exposes_actual_mcp_destinations_when_adapter_is_available(): void {
		foreach ( array( 'explorer' => array(), 'permissions' => array( 'abilities_view' => 'permissions' ) ) as $view => $request ) {
			$_GET = $request;
			ob_start();
			$this->explorer()->render();
			$html = (string) ob_get_clean();
			$this->assertStringContainsString( 'href="https://example.com/wp-admin/admin.php?page=mycelium&mycelium_area=abilities&abilities_view=explorer"', $html, $view );
			$this->assertStringContainsString( 'href="https://example.com/wp-admin/admin.php?page=mycelium&mycelium_area=abilities&abilities_view=permissions"', $html, $view );
			$this->assertStringContainsString( 'href="https://example.com/wp-admin/admin.php?page=mcp-adapter&tab=abilities&subtab=mcp-access&mycelium_area=abilities"', $html, $view );
			$this->assertStringContainsString( 'href="https://example.com/wp-admin/admin.php?page=mcp-adapter&tab=safety&mycelium_area=abilities"', $html, $view );
			$this->assertStringNotContainsString( '>MCP access</a>', $html, $view );
			$this->assertStringContainsString( 'MCP Data Protection', $html, $view );
		}
	}

	public function test_legacy_mcp_access_context_selects_explorer_in_the_three_item_abilities_navigation(): void {
		ob_start();
		AbilityExplorer::render_context_navigation( 'mcp-access' );
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'aria-current="page">Explorer</a>', $html );
		$this->assertStringContainsString( '>Permissions</a>', $html );
		$this->assertStringContainsString( '>MCP Data Protection</a>', $html );
		$this->assertStringNotContainsString( '>MCP access</a>', $html );
	}

	public function test_native_settings_navigation_preserves_destinations_and_admin_context(): void {
		foreach ( array( false, true ) as $network_admin ) {
			$GLOBALS['wp_test_is_network_admin'] = $network_admin;
			$base = $network_admin ? network_admin_url( 'admin.php' ) : admin_url( 'admin.php' );
			foreach ( array( false, true ) as $adapter_enabled ) {
				$GLOBALS['wp_test_mcp_adapter_enabled'] = $adapter_enabled;
				foreach ( array( 'settings-general' => 'General', 'settings-network' => 'Network', 'settings-agent-resources' => 'Agent resources', 'settings-diagnostics' => 'Diagnostics', 'settings-all-records' => 'All records', 'settings-license' => 'License' ) as $current => $label ) {
					ob_start();
					AbilityExplorer::render_context_navigation( $current );
					$html = html_entity_decode( (string) ob_get_clean(), ENT_QUOTES );
					$this->assertStringContainsString( 'href="' . $base . '?page=mycelium-knowledge&mycelium_area=settings#/settings"', $html );
					$this->assertStringContainsString( 'href="' . $base . '?page=mycelium-knowledge&mycelium_area=settings#/agent-resources"', $html );
					$this->assertStringContainsString( 'href="' . $base . '?page=mycelium-knowledge&mycelium_area=settings#/diagnostics"', $html );
					$this->assertStringContainsString( 'href="' . $base . '?page=mycelium-knowledge&mycelium_area=settings#/documents?record_scope=all"', $html );
					if ( $adapter_enabled ) {
						$this->assertStringContainsString( 'href="' . $base . '?page=mcp-adapter&tab=safety&mcp_section=network&mycelium_area=settings"', $html );
						$this->assertStringContainsString( 'href="' . $base . '?page=mcp-adapter&tab=abilities&subtab=license&mycelium_area=settings"', $html );
						$this->assertStringContainsString( 'aria-current="page">' . $label . '</a>', $html );
					} else {
						$this->assertStringNotContainsString( 'page=mcp-adapter', $html );
					}
				}
			}
		}
	}

	public function test_same_module_hidden_blocked_sibling_is_preserved_when_flag_changes(): void {
		$explorer = $this->explorer();
		update_option( PermissionStore::OPTION, array(
			'content' => array( 'read' => true, 'write' => true, 'delete' => false ),
			'_overrides' => array( 'content/update-post' => false, 'content/create-post' => false ),
		) );
		$result = $explorer->save( $this->changes( array( 'content' => array( 'read' => '0' ) ) ), true, true );
		$this->assertTrue( $result['ok'] );
		$this->assertFalse( get_option( PermissionStore::OPTION )['_overrides']['content/update-post'] );
		$this->assertFalse( get_option( PermissionStore::OPTION )['_overrides']['content/create-post'] );
	}

	public function test_legacy_and_unregistered_blocks_survive_an_unrelated_explicit_change(): void {
		$explorer = $this->explorer();
		update_option( PermissionStore::OPTION, array(
			'content' => array( 'read' => true, 'write' => true, 'delete' => false ),
			'_overrides' => array(
				'mycelium/skills/create' => '0',
				'unregistered/hidden-operation' => '0',
			),
		) );

		$result = $explorer->save( $this->changes( array( 'content' => array( 'read' => '0' ) ) ), true, true );
		$this->assertTrue( $result['ok'] );
		$saved = get_option( PermissionStore::OPTION );
		$this->assertFalse( $saved['_overrides']['mycelium/skills-create'] );
		$this->assertFalse( $saved['_overrides']['unregistered/hidden-operation'] );
	}

	public function test_blocks_survive_turning_the_last_module_flag_off_then_back_on(): void {
		$explorer = $this->explorer();
		update_option( PermissionStore::OPTION, array(
			'content' => array( 'read' => false, 'write' => true, 'delete' => false ),
			'_overrides' => array( 'content/create-post' => false ),
		) );

		$this->assertTrue( $explorer->save( $this->changes( array( 'content' => array( 'write' => '0' ) ) ), true, true )['ok'] );
		$this->assertFalse( get_option( PermissionStore::OPTION )['_overrides']['content/create-post'] );
		$this->assertTrue( $explorer->save( $this->changes( array( 'content' => array( 'write' => '1' ) ) ), true, true )['ok'] );
		$this->assertFalse( get_option( PermissionStore::OPTION )['_overrides']['content/create-post'] );
	}

	public function test_explicit_change_preserves_other_operations_and_untouched_modules(): void {
		$explorer = $this->explorer();
		update_option( PermissionStore::OPTION, array(
			'content' => array( 'read' => true, 'write' => false, 'delete' => true ),
			'crm' => array( 'read' => true, 'write' => false, 'delete' => false ),
		) );
		$result = $explorer->save( $this->changes( array( 'content' => array( 'read' => '0' ) ) ), true, true );
		$this->assertTrue( $result['ok'] );
		$saved = get_option( PermissionStore::OPTION );
		$this->assertSame( array( 'read' => false, 'write' => false, 'delete' => true ), $saved['content'] );
		$this->assertSame( array( 'read' => true, 'write' => false, 'delete' => false ), $saved['crm'] );
	}

	public function test_block_and_inherit_transition_affect_only_the_named_ability(): void {
		$explorer = $this->explorer();
		$blocked = $explorer->save( $this->changes( array(), array( 'content/update-post' => 'block' ) ), true, true );
		$this->assertTrue( $blocked['ok'] );
		$this->assertFalse( get_option( PermissionStore::OPTION )['_overrides']['content/update-post'] );
		$inherited = $explorer->save( $this->changes( array(), array( 'content/update-post' => 'inherit' ) ), true, true );
		$this->assertTrue( $inherited['ok'] );
		$this->assertArrayNotHasKey( 'content/update-post', get_option( PermissionStore::OPTION )['_overrides'] ?? array() );
	}

	public function test_paged_or_filtered_change_is_explicit_and_preserves_unseen_settings(): void {
		$explorer = $this->explorer();
		for ( $i = 0; $i < 21; $i++ ) {
			$this->register_ability( sprintf( 'content/paged-%02d', $i ), 'content', 'write' );
		}
		$this->register_ability( 'content/zz-target', 'content', 'write' );
		update_option( PermissionStore::OPTION, array(
			'content' => array( 'read' => true, 'write' => true, 'delete' => false ),
			'crm' => array( 'read' => false, 'write' => false, 'delete' => false ),
			'_overrides' => array( 'content/create-post' => false ),
		) );
		$_GET = array( 'abilities_view' => 'permissions', 'ability_page' => '2' );
		ob_start();
		$explorer->render();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'Page 2 of 2', $html );
		$this->assertStringContainsString( 'content/zz-target', $html );
		$result = $explorer->save( $this->changes( array(), array( 'content/zz-target' => 'block' ) ), true, true );
		$this->assertTrue( $result['ok'] );
		$saved = get_option( PermissionStore::OPTION );
		$this->assertFalse( $saved['_overrides']['content/create-post'] );
		$this->assertFalse( $saved['_overrides']['content/zz-target'] );
		$this->assertSame( array( 'read' => false, 'write' => false, 'delete' => false ), $saved['crm'] );
	}

	public function test_nonce_and_capability_denials_do_not_write(): void {
		$explorer = $this->explorer();
		$change = $this->changes( array( 'content' => array( 'read' => '0' ) ) );
		$this->assertSame( 'invalid_nonce', $explorer->save( $change, false, true )['code'] );
		$this->assertSame( 'forbidden', $explorer->save( $change, true, false )['code'] );
		$this->assertFalse( get_option( PermissionStore::OPTION, false ) );
	}

	public function test_invalid_or_forged_payload_is_rejected_without_force_allow(): void {
		$explorer = $this->explorer();
		$this->assertSame( 'invalid_payload', $explorer->save( $this->changes( array( 'unknown' => array( 'read' => '1' ) ) ), true, true )['code'] );
		$this->assertSame( 'invalid_payload', $explorer->save( $this->changes( array(), array( 'unknown/not-registered' => 'block' ) ), true, true )['code'] );
		$this->assertSame( 'invalid_payload', $explorer->save( $this->changes( array(), array( 'content/update-post' => 'allow' ) ), true, true )['code'] );
		$this->assertFalse( get_option( PermissionStore::OPTION, false ) );
	}

	public function test_catalog_includes_published_abilities_outside_the_managed_site_policy(): void {
		wp_register_ability( 'external/no-annotation', array(
			'label' => 'External no annotation',
			'category' => 'external',
			'execute_callback' => static function () {},
			'permission_callback' => static function () { return true; },
		) );
		$catalog = array_column( $this->explorer()->catalog(), null, 'name' );
		$this->assertArrayHasKey( 'external/no-annotation', $catalog );
		$this->assertFalse( $catalog['external/no-annotation']['managed'] );
		$this->assertNull( $catalog['external/no-annotation']['module'] );
		$this->assertNull( $catalog['external/no-annotation']['operation'] );

		$this->assertSame(
			'invalid_payload',
			$this->explorer()->save( $this->changes( array(), array( 'external/no-annotation' => 'block' ) ), true, true )['code']
		);
	}

	public function test_network_form_uses_network_edit_endpoint_and_registers_network_hook(): void {
		$GLOBALS['_wp_test_is_multisite'] = true;
		$GLOBALS['wp_test_is_network_admin'] = true;
		$GLOBALS['_test_user_caps'] = array( 'manage_network_options' );
		$_GET = array( 'abilities_view' => 'permissions' );
		AbilityExplorer::register();
		ob_start();
		$this->explorer()->render();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'action="https://example.com/wp-admin/network/edit.php?action=mycelium_save_permission_changes"', $html );
		$this->assertContains(
			array( AbilityExplorer::class, 'handle_save' ),
			$GLOBALS['_wp_test_action_callbacks']['network_admin_edit_' . AbilityExplorer::SAVE_ACTION] ?? array()
		);
	}

	public function test_draft_scope_isolated_by_installation_network_and_user(): void {
		$_GET = array( 'abilities_view' => 'permissions' );
		$GLOBALS['wp_test_home_url'] = 'https://example.test/installation-a';
		$GLOBALS['_test_current_user_id'] = 7;
		ob_start();
		$this->explorer()->render();
		$html_a = (string) ob_get_clean();
		preg_match( '/data-mycelium-draft-scope="([^"]+)"/', $html_a, $match_a );

		$GLOBALS['wp_test_home_url'] = 'https://example.test/installation-b';
		ob_start();
		$this->explorer()->render();
		$html_b = (string) ob_get_clean();
		preg_match( '/data-mycelium-draft-scope="([^"]+)"/', $html_b, $match_b );

		$GLOBALS['_test_current_user_id'] = 8;
		ob_start();
		$this->explorer()->render();
		$html_other_user = (string) ob_get_clean();
		preg_match( '/data-mycelium-draft-scope="([^"]+)"/', $html_other_user, $match_other_user );

		$GLOBALS['_wp_test_is_multisite'] = true;
		$GLOBALS['wp_test_network_home_url'] = 'https://example.test/network-a';
		$GLOBALS['wp_test_current_network_id'] = 1;
		$GLOBALS['_test_current_user_id'] = 7;
		ob_start();
		$this->explorer()->render();
		$html_network_a = (string) ob_get_clean();
		preg_match( '/data-mycelium-draft-scope="([^"]+)"/', $html_network_a, $match_network_a );

		$GLOBALS['wp_test_current_network_id'] = 2;
		ob_start();
		$this->explorer()->render();
		$html_network_b = (string) ob_get_clean();
		preg_match( '/data-mycelium-draft-scope="([^"]+)"/', $html_network_b, $match_network_b );

		$this->assertMatchesRegularExpression( '/^[a-f0-9]{64}$/', $match_a[1] ?? '' );
		$this->assertNotSame( $match_a[1] ?? '', $match_b[1] ?? '' );
		$this->assertNotSame( $match_b[1] ?? '', $match_other_user[1] ?? '' );
		$this->assertNotSame( $match_network_a[1] ?? '', $match_network_b[1] ?? '' );
	}

	public function test_context_navigation_hides_mcp_links_when_adapter_is_disabled_and_preserves_native_destinations(): void {
		$GLOBALS['wp_test_mcp_adapter_enabled'] = false;
		foreach ( array( 'explorer' => array(), 'permissions' => array( 'abilities_view' => 'permissions' ) ) as $view => $request ) {
			$_GET = $request;
			ob_start();
			$this->explorer()->render();
			$html = (string) ob_get_clean();
			$this->assertStringContainsString( 'href="https://example.com/wp-admin/admin.php?page=mycelium&mycelium_area=abilities&abilities_view=explorer"', $html, $view );
			$this->assertStringContainsString( 'href="https://example.com/wp-admin/admin.php?page=mycelium&mycelium_area=abilities&abilities_view=permissions"', $html, $view );
			$this->assertStringNotContainsString( 'Manage MCP access', $html, $view );
			$this->assertStringNotContainsString( 'page=mcp-adapter', $html, $view );
			$this->assertStringNotContainsString( 'Data protection', $html, $view );
		}
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_context_navigation_hides_mcp_links_when_the_sibling_guard_blocks_adapter_registration(): void {
		require_once dirname( __DIR__ ) . '/stubs/wordpress-stubs.php';
		define( 'ABILITIES_FOR_AI_VERSION', '1.9.5' );
		$guard = new SiblingGuard();
		CockpitShell::register( $guard );

		foreach ( array( 'explorer' => array(), 'permissions' => array( 'abilities_view' => 'permissions' ) ) as $view => $request ) {
			$_GET = $request;
			ob_start();
			$this->explorer()->render();
			$html = (string) ob_get_clean();
			$this->assertStringContainsString( 'href="https://example.com/wp-admin/admin.php?page=mycelium&mycelium_area=abilities&abilities_view=explorer"', $html, $view );
			$this->assertStringContainsString( 'href="https://example.com/wp-admin/admin.php?page=mycelium&mycelium_area=abilities&abilities_view=permissions"', $html, $view );
			$this->assertStringNotContainsString( 'Manage MCP access', $html, $view );
			$this->assertStringNotContainsString( 'page=mcp-adapter', $html, $view );
			$this->assertStringNotContainsString( 'Data protection', $html, $view );
		}
	}

	public function test_save_failure_is_reported_without_claiming_persistence(): void {
		$explorer = $this->explorer();
		$explorer->save( $this->changes( array( 'content' => array( 'read' => '1' ) ) ), true, true );
		$before = get_option( PermissionStore::OPTION );
		$GLOBALS['wpdb']->fail_writes = true;
		$result = $explorer->save( $this->changes( array( 'content' => array( 'read' => '0' ) ) ), true, true );
		$this->assertSame( 'save_failed', $result['code'] );
		$this->assertSame( $before, get_option( PermissionStore::OPTION ) );
	}

	public function test_interleaved_ui_save_conflicts_without_losing_a_denial(): void {
		update_option( PermissionStore::OPTION, array(
			'content' => array( 'read' => true, 'write' => true, 'delete' => false ),
			'crm' => array( 'read' => true, 'write' => true, 'delete' => false ),
		) );
		$GLOBALS['wpdb']->before_write = static function (): void {
			update_option( PermissionStore::OPTION, array(
				'content' => array( 'read' => true, 'write' => true, 'delete' => false ),
				'crm' => array( 'read' => true, 'write' => false, 'delete' => false ),
				'_overrides' => array( 'content/update-post' => false ),
			) );
		};

		$result = $this->explorer()->save( $this->changes( array( 'content' => array( 'read' => '0' ) ) ), true, true );

		$this->assertSame( 'conflict', $result['code'] );
		$this->assertStringContainsString( 'changed elsewhere', $result['message'] );
		$this->assertFalse( get_option( PermissionStore::OPTION )['_overrides']['content/update-post'] );
	}

	public function test_conflict_redirect_renders_actionable_feedback_and_the_browser_draft_form(): void {
		$_GET = array(
			'abilities_view'    => 'permissions',
			'permission_result' => 'conflict',
		);

		ob_start();
		$this->explorer()->render();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'Permission settings changed elsewhere before your draft could be saved.', $html );
		$this->assertStringContainsString( 'data-mycelium-permission-form', $html );
		$this->assertStringContainsString( 'data-mycelium-draft-scope=', $html );
	}

	public function test_network_sanitizer_can_deny_a_requested_grant_and_caller_does_not_claim_it_was_saved(): void {
		$GLOBALS['_wp_test_is_multisite'] = true;
		update_site_option( PermissionStore::OPTION, array( 'content' => array( 'read' => true, 'write' => false, 'delete' => false ) ) );
		$calls = 0;
		add_filter( 'sanitize_option_' . PermissionStore::OPTION, static function ( $value ) use ( &$calls ) {
			$calls++;
			$value['content']['write'] = false;
			return $value;
		} );

		$result = $this->explorer()->save( $this->changes( array( 'content' => array( 'write' => '1' ) ) ), true, true );

		$this->assertSame( 1, $calls );
		$this->assertSame( 'readback_failed', $result['code'] );
		$this->assertFalse( get_site_option( PermissionStore::OPTION )['content']['write'] );
	}

	public function test_post_save_replacement_is_detected_by_the_actual_caller(): void {
		update_option( PermissionStore::OPTION, array( 'content' => array( 'read' => true, 'write' => true, 'delete' => false ) ) );
		add_action( 'updated_option', static function ( $option ): void {
			if ( PermissionStore::OPTION === $option ) {
				$GLOBALS['_wp_options_store'][ $option ]['content']['write'] = false;
			}
		} );

		$result = $this->explorer()->save( $this->changes( array( 'content' => array( 'read' => '0' ) ) ), true, true );

		$this->assertSame( 'readback_failed', $result['code'] );
		$this->assertFalse( get_option( PermissionStore::OPTION )['content']['write'] );
	}

	public function test_readback_compares_normalized_legacy_boolean_values(): void {
		$explorer = $this->explorer();
		update_option( PermissionStore::OPTION, array(
			'content' => array( 'read' => '1', 'write' => '1', 'delete' => '0' ),
			'crm'     => array( 'read' => 1, 'write' => '0', 'delete' => 0 ),
		) );

		$result = $explorer->save( $this->changes( array( 'content' => array( 'read' => '0' ) ) ), true, true );

		$this->assertTrue( $result['ok'] );
		$this->assertSame( array( 'read' => true, 'write' => false, 'delete' => false ), get_option( PermissionStore::OPTION )['crm'] );
	}

	public function test_same_state_ui_save_verifies_the_database_revision_without_an_update(): void {
		update_option( PermissionStore::OPTION, array(
			'content' => array( 'read' => true, 'write' => true, 'delete' => false ),
			'crm'     => array( 'read' => true, 'write' => true, 'delete' => false ),
		) );
		$before_queries = count( $GLOBALS['wpdb']->query_calls );

		$result = $this->explorer()->save( $this->changes( array( 'content' => array( 'read' => '1' ) ) ), true, true );

		$this->assertTrue( $result['ok'] );
		$this->assertSame( $before_queries, count( $GLOBALS['wpdb']->query_calls ) );
	}

	public function test_ui_save_uses_exact_storage_in_site_and_network_contexts(): void {
		update_option( PermissionStore::OPTION, array(
			'content' => array( 'read' => true, 'write' => true, 'delete' => false ),
			'crm'     => array( 'read' => true, 'write' => true, 'delete' => false ),
		) );
		$this->assertTrue( $this->explorer()->save( $this->changes( array( 'content' => array( 'read' => '0' ) ) ), true, true )['ok'] );
		$this->assertFalse( get_option( PermissionStore::OPTION )['content']['read'] );

		$GLOBALS['_wp_test_is_multisite'] = true;
		$GLOBALS['wp_test_is_network_admin'] = true;
		$GLOBALS['wp_test_current_network_id'] = 2;
		update_site_option( PermissionStore::OPTION, array(
			'content' => array( 'read' => true, 'write' => true, 'delete' => false ),
			'crm'     => array( 'read' => true, 'write' => true, 'delete' => false ),
		) );
		$this->assertTrue( $this->explorer()->save( $this->changes( array( 'crm' => array( 'write' => '0' ) ) ), true, true )['ok'] );
		$this->assertFalse( get_site_option( PermissionStore::OPTION )['crm']['write'] );
		$this->assertFalse( get_option( PermissionStore::OPTION )['content']['read'] );
	}

	public function test_ui_save_reports_database_read_errors_without_a_write(): void {
		$GLOBALS['wpdb']->fail_reads = true;

		$result = $this->explorer()->save( $this->changes( array( 'content' => array( 'read' => '0' ) ) ), true, true );

		$this->assertSame( 'read_failed', $result['code'] );
		$this->assertFalse( get_option( PermissionStore::OPTION, false ) );
	}

	public function test_site_and_network_contexts_do_not_widen_each_other(): void {
		$GLOBALS['_test_user_caps'] = array( 'manage_options' );
		$this->assertTrue( AbilityExplorer::can_mutate_context() );
		$GLOBALS['_wp_test_is_multisite'] = true;
		$this->assertFalse( AbilityExplorer::can_mutate_context() );
		$GLOBALS['wp_test_is_network_admin'] = true;
		$this->assertFalse( AbilityExplorer::can_mutate_context() );
		$GLOBALS['_test_user_caps'] = array( 'manage_network_options' );
		$this->assertTrue( AbilityExplorer::can_mutate_context() );
	}

	public function test_inherit_cannot_force_allow_when_module_is_disabled(): void {
		$explorer = $this->explorer();
		update_option( PermissionStore::OPTION, array(
			'content' => array( 'read' => true, 'write' => false, 'delete' => false ),
			'_overrides' => array( 'content/update-post' => false ),
		) );
		$result = $explorer->save( $this->changes( array(), array( 'content/update-post' => 'inherit' ) ), true, true );
		$this->assertTrue( $result['ok'] );
		$store = new PermissionStore( ( function (): ModuleRegistry { $r = new ModuleRegistry(); $r->register( new Module( 'content', array( 'categories' => array( 'content' ), 'detection' => null ) ) ); return $r; } )() );
		$this->assertFalse( $store->is_ability_enabled( 'content/update-post', 'content', 'write' ) );
	}
}
