<?php
/**
 * Unit Tests — Admin\CockpitShell + Admin\LegacyMenuRedirector (cockpit shell v1).
 *
 * Stage 4 (issue #14), information-architecture only:
 *   - ONE top-level "Mycelium" menu houses the three moved surfaces.
 *   - The Abilities & Permissions surface is the default submenu (shares the
 *     parent slug); the Knowledge Layer is an SPA mount point; the MCP Adapter
 *     page is re-parented as a submenu under its PRESERVED `mcp-adapter` slug.
 *   - The re-parent removes the adapter's standalone top-level entry so there is
 *     no duplicate top-level icon.
 *   - Legacy standalone slugs 301-redirect to the cockpit.
 *
 * @package WickedEvolutions\Mycelium\Tests\Unit
 */

use PHPUnit\Framework\TestCase;
use WickedEvolutions\Mycelium\Admin\CockpitShell;
use WickedEvolutions\Mycelium\Admin\LegacyMenuRedirector;
use WickedEvolutions\Mycelium\Admin\NoticeIsolation;
use WickedEvolutions\Mycelium\Core\SiblingGuard;

if ( ! function_exists( 'mycelium_mcp_adapter_enabled' ) ) {
	/** Test seam for the subsystem boot predicate used by CockpitShell. */
	function mycelium_mcp_adapter_enabled(): bool {
		return $GLOBALS['wp_test_mcp_adapter_enabled'] ?? true;
	}
}

class CockpitShellTest extends TestCase {

	protected function setUp(): void {
		$_GET                                 = array();
		$GLOBALS['_wp_options_store']          = array();
		$GLOBALS['wp_test_menu_pages']        = array();
		$GLOBALS['wp_test_submenu_pages']     = array();
		$GLOBALS['wp_test_redirect']          = null;
		$GLOBALS['wp_test_is_network_admin']  = false;
		$GLOBALS['wp_test_admin_url']         = 'https://example.com/wp-admin/';
		$GLOBALS['wp_test_network_admin_url'] = 'https://example.com/wp-admin/network/';
		$GLOBALS['wp_test_current_screen']    = null;
		$GLOBALS['wp_test_mcp_adapter_enabled'] = true;
		$GLOBALS['_wp_test_action_callbacks'] = array();
		unset( $GLOBALS['_test_user_caps'] );
	}

	// ── Notice isolation (#77) ───────────────────────────────────────────

	/** @dataProvider owned_screen_slugs */
	public function test_owned_screen_predicate_accepts_registered_cockpit_screens( string $slug ): void {
		CockpitShell::add_menu();
		$_GET = array( 'page' => $slug );
		$this->set_current_screen_for_slug( $slug );
		$this->assertTrue( NoticeIsolation::is_owned_screen() );
	}

	/** @return array<string,array{string}> */
	public static function owned_screen_slugs(): array {
		return array(
			'abilities' => array( 'mycelium' ),
			'knowledge' => array( 'mycelium-knowledge' ),
			'adapter'   => array( 'mcp-adapter' ),
		);
	}

	/** @dataProvider unrelated_screen_requests */
	public function test_owned_screen_predicate_rejects_unrelated_or_malformed_requests( array $request ): void {
		CockpitShell::add_menu();
		$_GET = $request;
		$this->set_current_screen_for_slug( CockpitShell::PAGE_SLUG );
		$this->assertFalse( NoticeIsolation::is_owned_screen() );
	}

	/** @return array<string,array{array<string,mixed>}> */
	public static function unrelated_screen_requests(): array {
		return array(
			'other-admin-page' => array( array( 'page' => 'plugins' ) ),
			'prefix-lookalike' => array( array( 'page' => 'mycelium-tools' ) ),
			'punctuated-lookalike' => array( array( 'page' => 'mycelium!' ) ),
			'case-lookalike' => array( array( 'page' => 'MYCELIUM' ) ),
			'knowledge-lookalike' => array( array( 'page' => 'mycelium-knowledge!' ) ),
			'no-page'          => array( array() ),
			'array-page'       => array( array( 'page' => array( 'mycelium' ) ) ),
		);
	}

	public function test_owned_screen_predicate_rejects_registered_lookalike_page(): void {
		CockpitShell::add_menu();
		$lookalike_hook = add_menu_page( 'Lookalike', 'Lookalike', 'manage_options', 'my.celium' );
		$_GET           = array( 'page' => 'my.celium' );
		$GLOBALS['wp_test_current_screen'] = (object) array( 'id' => $lookalike_hook );

		$this->assertFalse( NoticeIsolation::is_owned_screen() );
	}

	public function test_owned_screen_predicate_rejects_missing_or_mismatched_resolved_screen(): void {
		CockpitShell::add_menu();
		$_GET = array( 'page' => CockpitShell::PAGE_SLUG );

		$this->assertFalse( NoticeIsolation::is_owned_screen(), 'A page query alone is not ownership.' );

		$GLOBALS['wp_test_current_screen'] = (object) array( 'id' => $this->registered_hook_for_slug( CockpitShell::SUBPAGE_ADAPTER ) );
		$this->assertFalse( NoticeIsolation::is_owned_screen(), 'The resolved screen must match the requested registered page.' );
	}

	public function test_owned_screen_predicate_accepts_all_registered_pages_in_site_and_network_admin(): void {
		foreach ( array( false, true ) as $network_admin ) {
			$GLOBALS['wp_test_is_network_admin'] = $network_admin;
			$GLOBALS['wp_test_menu_pages']       = array();
			$GLOBALS['wp_test_submenu_pages']    = array();
			CockpitShell::add_menu();

			foreach ( CockpitShell::subpage_slugs() as $slug ) {
				$_GET = array( 'page' => $slug );
				$this->set_current_screen_for_slug( $slug );
				$this->assertTrue( NoticeIsolation::is_owned_screen(), sprintf( '%s should be owned in %s admin.', $slug, $network_admin ? 'network' : 'site' ) );
			}
		}
	}

	public function test_regular_admin_suppresses_all_and_regular_notices_before_output(): void {
		$_GET = array( 'page' => CockpitShell::PAGE_SLUG );
		$hostile = '<script>external-notice</script>' . str_repeat( 'x', 20000 );
		add_action( 'all_admin_notices', static function () use ( $hostile ): void { echo $hostile; } );
		add_action( 'admin_notices', static function () use ( $hostile ): void { echo $hostile; } );
		add_action( 'network_admin_notices', static function (): void { echo 'network-hook-remains-contextual'; } );

		CockpitShell::register();
		CockpitShell::add_menu();
		$this->set_current_screen_for_slug( CockpitShell::PAGE_SLUG );
		do_action( 'in_admin_header' );
		ob_start();
		do_action( 'all_admin_notices' );
		do_action( 'admin_notices' );
		$output = (string) ob_get_clean();

		$this->assertSame( '', $output );
		ob_start();
		do_action( 'network_admin_notices' );
		$this->assertSame( 'network-hook-remains-contextual', (string) ob_get_clean() );
	}

	public function test_network_admin_suppresses_all_and_network_notices_before_output(): void {
		$GLOBALS['wp_test_is_network_admin'] = true;
		$_GET = array( 'page' => CockpitShell::SUBPAGE_ADAPTER );
		$hostile = '<img src=x onerror=alert(1)>' . str_repeat( 'x', 20000 );
		add_action( 'all_admin_notices', static function () use ( $hostile ): void { echo $hostile; } );
		add_action( 'network_admin_notices', static function () use ( $hostile ): void { echo $hostile; } );
		add_action( 'admin_notices', static function (): void { echo 'admin-hook-remains-contextual'; } );

		CockpitShell::register();
		CockpitShell::add_menu();
		$this->set_current_screen_for_slug( CockpitShell::SUBPAGE_ADAPTER );
		do_action( 'in_admin_header' );
		ob_start();
		do_action( 'all_admin_notices' );
		do_action( 'network_admin_notices' );
		$output = (string) ob_get_clean();

		$this->assertSame( '', $output );
		ob_start();
		do_action( 'admin_notices' );
		$this->assertSame( 'admin-hook-remains-contextual', (string) ob_get_clean() );
	}

	public function test_unrelated_admin_page_keeps_existing_notices(): void {
		$_GET = array( 'page' => 'plugins' );
		add_action( 'all_admin_notices', static function (): void { echo 'external-all-notice'; } );
		add_action( 'admin_notices', static function (): void { echo 'external-admin-notice'; } );

		CockpitShell::register();
		do_action( 'in_admin_header' );
		ob_start();
		do_action( 'all_admin_notices' );
		do_action( 'admin_notices' );
		$output = (string) ob_get_clean();

		$this->assertStringContainsString( 'external-all-notice', $output );
		$this->assertStringContainsString( 'external-admin-notice', $output );
	}

	public function test_owned_feedback_is_escaped_in_an_accessible_in_shell_region(): void {
		NoticeIsolation::add_notice( 'Validation failed: <hostile-markup>', 'error' );

		ob_start();
		NoticeIsolation::render_owned_notice_region();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'class="mycelium-admin-notices"', $html );
		$this->assertStringContainsString( 'role="status"', $html );
		$this->assertStringContainsString( 'aria-live="polite"', $html );
		$this->assertStringContainsString( 'notice-error inline', $html );
		$this->assertStringContainsString( 'Validation failed: &lt;hostile-markup&gt;', $html );
		$this->assertStringNotContainsString( '<hostile-markup>', $html );
	}

	public function test_existing_owned_settings_feedback_is_retained_in_the_controlled_region(): void {
		ob_start();
		NoticeIsolation::render_owned_notice_region(
			static function (): void {
				echo '<div class="notice notice-success"><p>License activated.</p></div>';
			}
		);
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'class="mycelium-admin-notices"', $html );
		$this->assertStringContainsString( 'notice notice-success inline', $html );
		$this->assertStringContainsString( 'License activated.', $html );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_booted_sibling_guard_notice_is_preserved_inside_owned_region_and_outside_it(): void {
		require_once dirname( __DIR__ ) . '/stubs/wordpress-stubs.php';
		define( 'ABILITIES_FOR_AI_VERSION', '1.9.5' );

		$guard = new SiblingGuard();
		$guard->boot();
		$this->assertFalse( $guard->should_register() );

		// Simulate a Mycelium compatibility constant loaded after the real guard
		// booted. The existing guard snapshot must remain the source of truth.
		define( 'FLUENT_ABILITIES_VERSION', '1.2.0' );
		$this->assertSame( array( 'Abilities for AI' ), $guard->active_siblings() );

		CockpitShell::register( $guard );
		CockpitShell::add_menu();
		$this->assertNotContains( CockpitShell::SUBPAGE_ADAPTER, $this->submenu_slugs(), 'The sibling boot gate must also hide inactive adapter forms.' );
		$_GET = array( 'page' => CockpitShell::PAGE_SLUG );
		do_action( 'load-toplevel_page_' . CockpitShell::PAGE_SLUG );
		$this->assertNull( $GLOBALS['wp_test_redirect'], 'Do not redirect into a Knowledge application that stood down.' );
		ob_start();
		CockpitShell::render_default_landing();
		$landing = (string) ob_get_clean();
		$this->assertStringContainsString( 'id="mycelium-abilities-app"', $landing );
		ob_start();
		CockpitShell::render_shell_start();
		$shell = (string) ob_get_clean();
		$this->assertStringNotContainsString( 'data-mycelium-area="connections"', $shell );
		$this->assertStringContainsString( 'data-mycelium-area="settings" href="https://example.com/wp-admin/admin.php?page=mycelium-knowledge&mycelium_area=settings#/settings"', $shell );

		$_GET = array( 'page' => 'plugins' );
		$GLOBALS['wp_test_current_screen'] = (object) array( 'id' => 'plugins' );
		do_action( 'in_admin_header' );
		ob_start();
		do_action( 'admin_notices' );
		$this->assertStringContainsString( 'Abilities for AI', (string) ob_get_clean() );

		$_GET = array( 'page' => CockpitShell::PAGE_SLUG );
		$this->set_current_screen_for_slug( CockpitShell::PAGE_SLUG );
		do_action( 'in_admin_header' );
		ob_start();
		do_action( 'admin_notices' );
		$this->assertSame( '', (string) ob_get_clean() );

		ob_start();
		NoticeIsolation::render_owned_notice_region();
		$owned_html = (string) ob_get_clean();
		$this->assertStringContainsString( 'Abilities for AI', $owned_html );
		$this->assertStringNotContainsString( 'Abilities for Fluent Plugins', $owned_html );
		$this->assertStringContainsString( 'notice-warning inline', $owned_html );
		$this->assertFalse( $guard->should_register() );
	}

	private function set_current_screen_for_slug( string $slug ): void {
		$context_suffix = is_network_admin() ? '-network' : '';
		$GLOBALS['wp_test_current_screen'] = (object) array( 'id' => $this->registered_hook_for_slug( $slug ) . $context_suffix );
	}

	private function registered_hook_for_slug( string $slug ): string {
		foreach ( array_merge( $GLOBALS['wp_test_menu_pages'], $GLOBALS['wp_test_submenu_pages'] ) as $entry ) {
			if ( $slug === $entry['menu_slug'] ) {
				return $entry['hook_suffix'];
			}
		}

		$this->fail( sprintf( 'No registered hook for %s.', $slug ) );
	}

	private function invoke_private_shell_method( string $method, string $argument ): string {
		$reflection = new \ReflectionMethod( CockpitShell::class, $method );
		return $reflection->invoke( null, $argument );
	}

	/** @return string[] submenu slugs currently registered. */
	private function submenu_slugs(): array {
		return array_map(
			static fn( $e ) => $e['menu_slug'],
			$GLOBALS['wp_test_submenu_pages']
		);
	}

	/** @return string[] top-level menu slugs currently registered. */
	private function menu_slugs(): array {
		return array_map(
			static fn( $e ) => $e['menu_slug'],
			$GLOBALS['wp_test_menu_pages']
		);
	}

	// ── One top-level menu ────────────────────────────────────────────────

	public function test_registers_exactly_one_top_level_menu(): void {
		CockpitShell::add_menu();
		$tops = $this->menu_slugs();
		$this->assertCount( 1, $tops, 'The cockpit must own exactly one top-level menu.' );
		$this->assertSame( CockpitShell::PAGE_SLUG, $tops[0] );
		$this->assertSame( 'mycelium', $tops[0] );
	}

	public function test_top_level_menu_uses_site_capability(): void {
		CockpitShell::add_menu();
		$this->assertSame( 'manage_options', $GLOBALS['wp_test_menu_pages'][0]['capability'] );
	}

	public function test_top_level_menu_uses_network_capability_in_network_admin(): void {
		$GLOBALS['wp_test_is_network_admin'] = true;
		CockpitShell::add_menu();
		$this->assertSame( 'manage_network_options', $GLOBALS['wp_test_menu_pages'][0]['capability'] );
	}

	// ── The three surfaces ────────────────────────────────────────────────

	public function test_houses_the_three_surfaces_as_submenus(): void {
		CockpitShell::add_menu();
		$slugs = $this->submenu_slugs();

		$this->assertContains( CockpitShell::SUBPAGE_ABILITIES, $slugs, 'Abilities & Permissions surface missing.' );
		$this->assertContains( CockpitShell::SUBPAGE_KNOWLEDGE, $slugs, 'Knowledge Layer surface missing.' );
		$this->assertContains( CockpitShell::SUBPAGE_ADAPTER,   $slugs, 'MCP Adapter surface missing.' );
	}

	public function test_visible_shortcuts_parent_to_mycelium_and_knowledge_uses_a_hidden_registration(): void {
		CockpitShell::add_menu();
		foreach ( $GLOBALS['wp_test_submenu_pages'] as $entry ) {
			$this->assertSame(
				CockpitShell::SUBPAGE_KNOWLEDGE === $entry['menu_slug'] ? '' : CockpitShell::PAGE_SLUG,
				$entry['parent_slug'],
				sprintf( 'Submenu `%s` is not parented to the cockpit root.', $entry['menu_slug'] )
			);
		}
	}

	public function test_hidden_knowledge_screen_keeps_mycelium_parent_and_dashboard_shortcut_without_affecting_other_screens(): void {
		CockpitShell::add_menu();
		$_GET = array( 'page' => CockpitShell::SUBPAGE_KNOWLEDGE, 'mycelium_area' => 'overview' );
		$this->set_current_screen_for_slug( CockpitShell::SUBPAGE_KNOWLEDGE );
		$this->assertSame( CockpitShell::PAGE_SLUG, CockpitShell::knowledge_menu_parent( '' ) );
		$this->assertSame( CockpitShell::SUBPAGE_DASHBOARD, CockpitShell::knowledge_menu_shortcut( '' ) );
		$this->assertSame( 'test mycelium-admin-screen', CockpitShell::admin_body_class( 'test' ) );
		$_GET['mycelium_area'] = 'knowledge';
		$this->assertSame( CockpitShell::SUBPAGE_KNOWLEDGE, CockpitShell::knowledge_menu_shortcut( '' ) );
		$_GET = array( 'page' => 'other-plugin' );
		$this->assertSame( 'other-plugin', CockpitShell::knowledge_menu_parent( 'other-plugin' ) );
		$this->assertSame( 'test', CockpitShell::admin_body_class( 'test' ) );
	}

	public function test_dashboard_is_the_default_submenu_and_abilities_keep_a_distinct_shortcut(): void {
		$this->assertSame( CockpitShell::PAGE_SLUG, CockpitShell::SUBPAGE_DASHBOARD );
		$this->assertNotSame( CockpitShell::SUBPAGE_DASHBOARD, CockpitShell::SUBPAGE_ABILITIES );
	}

	public function test_dashboard_landing_uses_the_existing_knowledge_mount_and_primary_labels(): void {
		$_GET = array( 'page' => CockpitShell::PAGE_SLUG );

		ob_start();
		CockpitShell::render_default_landing();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'data-mycelium-default-dashboard="true"', $html );
		$this->assertStringContainsString( '>Dashboard<', $html );
		$this->assertStringContainsString( '>AI Connections<', $html );
		$this->assertStringNotContainsString( '>Overview<', $html );
		$this->assertStringNotContainsString( '>Connections<', $html );
	}

	public function test_default_dashboard_load_redirects_to_the_existing_knowledge_bundle_route_before_rendering(): void {
		$_GET = array( 'page' => CockpitShell::PAGE_SLUG );
		CockpitShell::add_menu();

		$this->assertContains(
			array( CockpitShell::class, 'maybe_redirect_default_dashboard' ),
			$GLOBALS['_wp_test_action_callbacks']['load-toplevel_page_' . CockpitShell::PAGE_SLUG] ?? array()
		);
		$this->assertSame(
			'https://example.com/wp-admin/admin.php?page=mycelium-knowledge&mycelium_area=overview#/dashboard',
			$this->invoke_private_shell_method( 'area_url', 'overview' )
		);
	}

	public function test_legacy_root_permissions_bookmark_remains_an_ability_surface(): void {
		$_GET = array( 'page' => CockpitShell::PAGE_SLUG, 'abilities_view' => 'permissions' );

		ob_start();
		CockpitShell::render_default_landing();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'id="mycelium-abilities-app"', $html );
		$this->assertStringNotContainsString( 'data-mycelium-default-dashboard="true"', $html );
	}

	public function test_explicit_root_ability_bookmark_does_not_redirect_to_dashboard(): void {
		$_GET = array( 'page' => CockpitShell::PAGE_SLUG, 'abilities_view' => 'permissions' );
		CockpitShell::add_menu();
		do_action( 'load-toplevel_page_' . CockpitShell::PAGE_SLUG );

		$this->assertNull( $GLOBALS['wp_test_redirect'] );
	}

	public function test_explicit_explorer_bookmark_reuses_explorer_and_its_wordpress_shortcut(): void {
		$_GET = array( 'page' => CockpitShell::PAGE_SLUG, 'abilities_view' => 'explorer' );
		CockpitShell::add_menu();
		$this->set_current_screen_for_slug( CockpitShell::PAGE_SLUG );
		ob_start();
		CockpitShell::render_default_landing();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'id="mycelium-abilities-app"', $html );
		$this->assertStringNotContainsString( 'id="abilities-kl-app"', $html );
		$this->assertSame( CockpitShell::SUBPAGE_ABILITIES, CockpitShell::knowledge_menu_shortcut( '' ) );
	}

	public function test_new_shortcuts_reuse_existing_ability_and_adapter_surfaces(): void {
		CockpitShell::add_menu();
		$entries = array_column( $GLOBALS['wp_test_submenu_pages'], null, 'menu_slug' );

		$this->assertSame( array( CockpitShell::class, 'render_abilities_dashboard' ), $entries[ CockpitShell::SUBPAGE_ABILITIES ]['callback'] );
		$this->assertSame( array( CockpitShell::class, 'render_permissions_dashboard' ), $entries[ CockpitShell::SUBPAGE_PERMISSIONS ]['callback'] );
		$this->assertSame( array( CockpitShell::class, 'render_mcp_data_protection' ), $entries[ CockpitShell::SUBPAGE_MCP_DATA_PROTECTION ]['callback'] );
		$this->assertSame( 'AI Connections', $entries[ CockpitShell::SUBPAGE_ADAPTER ]['menu_title'] );
	}

	public function test_knowledge_surface_renders_only_an_spa_mount_point(): void {
		// IA only: a single mount div, zero product UI.
		ob_start();
		CockpitShell::render_knowledge_mount();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'id="mycelium-knowledge-app"', $html );
		$this->assertStringContainsString( 'data-surface="knowledge-layer"', $html );
		$this->assertStringContainsString( 'data-mycelium-area="knowledge"', $html );
		$this->assertStringContainsString( 'data-theme="dark"', $html );
	}

	public function test_abilities_surface_preserves_legacy_mounts_while_delegating_to_the_scoped_renderer(): void {
		ob_start();
		CockpitShell::render_abilities_dashboard();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'Ability services are unavailable in this request.', $html );
		$this->assertStringContainsString( 'id="mycelium-abilities-app"', $html );
		$this->assertStringContainsString( 'data-surface="abilities-permissions"', $html );
		$this->assertStringContainsString( 'id="mycelium-chat-app"', $html );
		$this->assertStringContainsString( 'data-surface="cockpit-chat" hidden', $html );
		$this->assertStringNotContainsString( '<textarea', $html );
	}

	// ── Adapter re-parenting ──────────────────────────────────────────────

	public function test_adapter_top_level_entry_is_removed_after_reparent(): void {
		// Simulate the adapter's own top-level registration (priority 10),
		// then run the cockpit (priority 11).
		$GLOBALS['wp_test_menu_pages'][] = array(
			'page_title' => 'Abilities MCP Adapter',
			'menu_title' => 'MCP Adapter',
			'capability' => 'manage_options',
			'menu_slug'  => 'mcp-adapter',
			'callback'   => '',
			'icon'       => 'dashicons-rest-api',
			'position'   => 81,
		);

		CockpitShell::add_menu();

		$this->assertNotContains(
			'mcp-adapter',
			$this->menu_slugs(),
			'The adapter must not keep a standalone top-level menu once re-parented.'
		);
		// Cockpit is the only top-level entry left.
		$this->assertSame( array( CockpitShell::PAGE_SLUG ), $this->menu_slugs() );
	}

	public function test_adapter_submenu_preserves_the_legacy_slug(): void {
		// Bookmarks to ?page=mcp-adapter must keep resolving — the submenu
		// slug is the same literal.
		CockpitShell::add_menu();
		$this->assertContains( 'mcp-adapter', $this->submenu_slugs() );
	}

	public function test_bare_adapter_shortcut_loads_the_existing_bridges_tab(): void {
		$_GET = array( 'page' => CockpitShell::SUBPAGE_ADAPTER );
		CockpitShell::add_menu();

		$this->assertContains(
			array( CockpitShell::class, 'maybe_redirect_adapter_default' ),
			$GLOBALS['_wp_test_action_callbacks']['load-' . CockpitShell::PAGE_SLUG . '_page_' . CockpitShell::SUBPAGE_ADAPTER] ?? array()
		);
		$this->assertSame(
			'https://example.com/wp-admin/admin.php?page=mcp-adapter&tab=bridges&mycelium_area=connections',
			$this->invoke_private_shell_method( 'area_url', 'connections' )
		);
	}

	public function test_adapter_submenu_renders_through_the_adapter_page(): void {
		CockpitShell::add_menu();
		$adapter_entry = null;
		foreach ( $GLOBALS['wp_test_submenu_pages'] as $entry ) {
			if ( CockpitShell::SUBPAGE_ADAPTER === $entry['menu_slug'] ) {
				$adapter_entry = $entry;
			}
		}
		$this->assertNotNull( $adapter_entry );
		$this->assertSame(
			array( 'WickedEvolutions\McpAdapter\Admin\AdapterAdminPage', 'render_page' ),
			$adapter_entry['callback'],
			'The re-parented submenu must render through the adapter page, not a kernel re-implementation.'
		);
	}

	public function test_direct_adapter_safety_tab_remains_in_the_abilities_primary_area(): void {
		$_GET = array( 'page' => CockpitShell::SUBPAGE_ADAPTER, 'tab' => 'safety' );

		ob_start();
		CockpitShell::render_shell_start();
		$html = (string) ob_get_clean();

		$this->assertMatchesRegularExpression(
			'/data-mycelium-area="abilities"[^>]*aria-current="page"/',
			$html
		);
		$this->assertDoesNotMatchRegularExpression(
			'/data-mycelium-area="settings"[^>]*aria-current="page"/',
			$html
		);
	}

	public function test_inactive_mcp_subsystem_does_not_expose_autoloadable_adapter_forms(): void {
		$GLOBALS['wp_test_mcp_adapter_enabled'] = false;
		CockpitShell::add_menu();

		$this->assertNotContains( CockpitShell::SUBPAGE_ADAPTER, $this->submenu_slugs() );

		ob_start();
		CockpitShell::render_shell_start();
		$html = (string) ob_get_clean();
		$this->assertStringNotContainsString( 'data-mycelium-area="connections"', $html );
		$this->assertStringContainsString( 'data-mycelium-area="settings" href="https://example.com/wp-admin/admin.php?page=mycelium-knowledge&mycelium_area=settings#/settings"', $html );
	}

	public function test_settings_has_its_own_landing_route_and_marks_the_shared_primary_area(): void {
		$_GET = array( 'page' => CockpitShell::SUBPAGE_KNOWLEDGE, 'mycelium_area' => 'settings' );

		ob_start();
		CockpitShell::render_shell_start();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'data-mycelium-area="settings" href="https://example.com/wp-admin/admin.php?page=mycelium-knowledge&mycelium_area=settings#/settings" title="Settings" aria-label="Settings" aria-current="page"', $html );
	}

	public function test_knowledge_mount_provides_server_authoritative_settings_destinations_only_when_mcp_is_available(): void {
		ob_start();
		CockpitShell::render_knowledge_mount();
		$available = (string) ob_get_clean();
		$this->assertStringContainsString( 'data-mycelium-settings-network-url="https://example.com/wp-admin/admin.php?page=mcp-adapter&amp;tab=safety&amp;mcp_section=network&amp;mycelium_area=settings"', $available );
		$this->assertStringContainsString( 'data-mycelium-settings-license-url="https://example.com/wp-admin/admin.php?page=mcp-adapter&amp;tab=abilities&amp;subtab=license&amp;mycelium_area=settings"', $available );

		$GLOBALS['wp_test_mcp_adapter_enabled'] = false;
		ob_start();
		CockpitShell::render_knowledge_mount();
		$unavailable = (string) ob_get_clean();
		$this->assertStringContainsString( 'id="abilities-kl-app"', $unavailable );
		$this->assertStringNotContainsString( 'data-mycelium-settings-network-url=', $unavailable );
		$this->assertStringNotContainsString( 'data-mycelium-settings-license-url=', $unavailable );
	}

	public function test_settings_destinations_use_the_network_admin_base_when_rendered_in_network_admin(): void {
		$GLOBALS['wp_test_is_network_admin'] = true;

		ob_start();
		CockpitShell::render_knowledge_mount();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'data-mycelium-settings-network-url="https://example.com/wp-admin/network/admin.php?page=mcp-adapter&amp;tab=safety&amp;mcp_section=network&amp;mycelium_area=settings"', $html );
		$this->assertStringContainsString( 'data-mycelium-settings-license-url="https://example.com/wp-admin/network/admin.php?page=mcp-adapter&amp;tab=abilities&amp;subtab=license&amp;mycelium_area=settings"', $html );
	}

	public function test_reparent_removes_the_old_top_level_render_callback_before_registering_the_submenu(): void {
		$callback = array( 'WickedEvolutions\\McpAdapter\\Admin\\AdapterAdminPage', 'render_page' );
		add_action( 'toplevel_page_' . CockpitShell::SUBPAGE_ADAPTER, $callback );

		CockpitShell::add_menu();

		$this->assertNotContains(
			$callback,
			$GLOBALS['_wp_test_action_callbacks']['toplevel_page_' . CockpitShell::SUBPAGE_ADAPTER] ?? array(),
			'The retired top-level hook must not retain a second adapter renderer.'
		);
	}

	public function test_subpage_slugs_list_shortcuts_and_preserved_legacy_screens_in_order(): void {
		$this->assertSame(
			array( 'mycelium', 'mycelium-abilities', 'mycelium-permissions', 'mycelium-mcp-data-protection', 'mycelium-knowledge', 'mcp-adapter' ),
			CockpitShell::subpage_slugs()
		);
	}

	// ── Legacy slug redirects ─────────────────────────────────────────────

	public function test_legacy_redirector_ignores_unrelated_pages(): void {
		$_GET = array( 'page' => 'something-else' );
		LegacyMenuRedirector::maybe_redirect();
		$this->assertNull( $GLOBALS['wp_test_redirect'] );
	}

	public function test_legacy_redirector_ignores_absent_page(): void {
		LegacyMenuRedirector::maybe_redirect();
		$this->assertNull( $GLOBALS['wp_test_redirect'] );
	}

	public function test_legacy_abilities_for_ai_slug_301s_to_cockpit_abilities(): void {
		$_GET = array( 'page' => 'abilities-for-ai' );
		try {
			LegacyMenuRedirector::maybe_redirect();
			$this->fail( 'Expected RedirectException.' );
		} catch ( \WickedEvolutions\Mycelium\Tests\RedirectException $e ) {
			// Expected.
		}

		$this->assertNotNull( $GLOBALS['wp_test_redirect'] );
		$this->assertSame( 301, $GLOBALS['wp_test_redirect']['status'] );
		$this->assertStringContainsString( 'page=mycelium', $GLOBALS['wp_test_redirect']['location'] );
		$this->assertStringContainsString( 'wp-admin/admin.php', $GLOBALS['wp_test_redirect']['location'] );
	}

	public function test_legacy_redirect_uses_network_admin_in_network_context(): void {
		$GLOBALS['wp_test_is_network_admin'] = true;
		$_GET                                = array( 'page' => 'abilities-for-ai' );
		try {
			LegacyMenuRedirector::maybe_redirect();
			$this->fail( 'Expected RedirectException.' );
		} catch ( \WickedEvolutions\Mycelium\Tests\RedirectException $e ) {
			// Expected.
		}
		$this->assertStringContainsString( 'wp-admin/network/admin.php', $GLOBALS['wp_test_redirect']['location'] );
	}

	public function test_legacy_map_does_not_redirect_the_preserved_adapter_slug(): void {
		// `mcp-adapter` is preserved as a submenu — it must NOT be in the
		// redirect map (it resolves natively).
		$this->assertArrayNotHasKey( 'mcp-adapter', LegacyMenuRedirector::map() );
	}
}
