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

class CockpitShellTest extends TestCase {

	protected function setUp(): void {
		$_GET                                 = array();
		$GLOBALS['wp_test_menu_pages']        = array();
		$GLOBALS['wp_test_submenu_pages']     = array();
		$GLOBALS['wp_test_redirect']          = null;
		$GLOBALS['wp_test_is_network_admin']  = false;
		$GLOBALS['wp_test_admin_url']         = 'https://example.com/wp-admin/';
		$GLOBALS['wp_test_network_admin_url'] = 'https://example.com/wp-admin/network/';
		unset( $GLOBALS['_test_user_caps'] );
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

	public function test_every_submenu_parents_to_the_cockpit_root(): void {
		CockpitShell::add_menu();
		foreach ( $GLOBALS['wp_test_submenu_pages'] as $entry ) {
			$this->assertSame(
				CockpitShell::PAGE_SLUG,
				$entry['parent_slug'],
				sprintf( 'Submenu `%s` is not parented to the cockpit root.', $entry['menu_slug'] )
			);
		}
	}

	public function test_abilities_surface_is_the_default_submenu(): void {
		// The default submenu shares the parent slug so the top-level click
		// lands on Abilities & Permissions.
		$this->assertSame( CockpitShell::PAGE_SLUG, CockpitShell::SUBPAGE_ABILITIES );
	}

	public function test_knowledge_surface_renders_only_an_spa_mount_point(): void {
		// IA only: a single mount div, zero product UI.
		ob_start();
		CockpitShell::render_knowledge_mount();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'id="mycelium-knowledge-app"', $html );
		$this->assertStringContainsString( 'data-surface="knowledge-layer"', $html );
	}

	public function test_abilities_surface_renders_only_a_dashboard_mount_point(): void {
		ob_start();
		CockpitShell::render_abilities_dashboard();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'id="mycelium-abilities-app"', $html );
		$this->assertStringContainsString( 'data-surface="abilities-permissions"', $html );
		// Stage 7c — the cockpit chat door's IA mount slot lives in this area.
		$this->assertStringContainsString( 'id="mycelium-chat-app"', $html );
		$this->assertStringContainsString( 'data-surface="cockpit-chat"', $html );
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
			array( '\WickedEvolutions\McpAdapter\Admin\AdapterAdminPage', 'render_page' ),
			$adapter_entry['callback'],
			'The re-parented submenu must render through the adapter page, not a kernel re-implementation.'
		);
	}

	public function test_subpage_slugs_lists_the_three_surfaces_in_order(): void {
		$this->assertSame(
			array( 'mycelium', 'mycelium-knowledge', 'mcp-adapter' ),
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
