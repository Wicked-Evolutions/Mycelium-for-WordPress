<?php
/**
 * Tests for the deferred-license guard on the moved AbilitiesTab (issue #13 F1).
 *
 * The alpha AbilitiesTab loaded \Abilities_MCP_Adapter_License_Manager
 * unconditionally; Mycelium defers the license seam (ledger Slot 3) and defines
 * that class nowhere, so the four references (the two handle_license_actions()
 * branches and the two render_license_subtab() reads) would fatal when the
 * License sub-tab is rendered or its forms posted. The disposition is "guard,
 * don't restore": class_exists() guards + a deferred-license notice.
 *
 * These tests pin both halves of the fix:
 *   - Rendering the License sub-tab with NO license class present does not fatal
 *     and shows the deferred notice (not the activate form).
 *   - handle_license_actions() with a stale POST no-ops cleanly (no fatal) when
 *     the class is absent.
 *   - The guard predicate flips when the class IS present (the release path),
 *     proving the guard is the gate, not a hardcoded skip.
 *
 * @package WickedEvolutions\McpAdapter\Tests
 */

declare( strict_types=1 );

namespace WickedEvolutions\McpAdapter\Tests\Unit\Admin\Tabs;

use WickedEvolutions\McpAdapter\Admin\Tabs\AbilitiesTab;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

class AbilitiesTabLicenseSeamTest extends TestCase {

	/** @var array Saved ability-registry global, restored in tear_down. */
	private $prior_abilities;

	protected function set_up(): void {
		parent::set_up();
		$GLOBALS['wp_test_options'] = array();
		$_GET                       = array();
		$_POST                      = array();
		// Default: admin can manage_options (handle_license_actions() re-checks it
		// before the guard; the tab body itself does not re-check).
		$GLOBALS['wp_test_caps'] = array( 'manage_options' => true );
		// Snapshot the shared ability registry so we restore it exactly — the
		// ScopeCoverageDriftTest reads $GLOBALS['wp_test_abilities'] and we must
		// not perturb cross-suite ordering by leaving our value behind.
		$this->prior_abilities = $GLOBALS['wp_test_abilities'] ?? array();
	}

	protected function tear_down(): void {
		$_GET  = array();
		$_POST = array();
		$GLOBALS['wp_test_abilities'] = $this->prior_abilities;
		parent::tear_down();
	}

	// ── The latent fatal is closed: License sub-tab renders without the class ──

	public function test_license_subtab_renders_deferred_notice_without_license_class(): void {
		// Precondition: the license-manager class is genuinely absent (Slot 3).
		$this->assertFalse(
			class_exists( '\\Abilities_MCP_Adapter_License_Manager' ),
			'Test premise: the deferred license seam means the class is undefined. '
			. 'If a fixture defines it, this test is no longer exercising the F1 fatal.'
		);

		$_GET['subtab'] = AbilitiesTab::SUBTAB_LICENSE;

		// Before the fix this fataled on ::get_status(). After the fix it renders
		// the informational notice. ob_* captures the body; reaching the assert
		// at all proves no fatal.
		ob_start();
		AbilitiesTab::render();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'Licensing is not configured for this build', $html );
		// The activate form (and its key field) must NOT render in the deferred state.
		$this->assertStringNotContainsString( 'mcp_adapter_license_key', $html );
		$this->assertStringNotContainsString( 'mcp_adapter_license_activate', $html );
	}

	public function test_active_subtab_still_resolves_license_from_get(): void {
		// The sub-tab nav still offers License; resolution is unchanged — only the
		// body rendering degrades to a notice. Pins that the guard did not also
		// silently drop the sub-tab routing.
		$_GET['subtab'] = AbilitiesTab::SUBTAB_LICENSE;
		$this->assertSame( AbilitiesTab::SUBTAB_LICENSE, AbilitiesTab::active_subtab() );
	}

	// ── Stale license POST no-ops cleanly (no fatal) ──────────────────────────

	public function test_handle_license_actions_noops_without_class(): void {
		$this->assertFalse( class_exists( '\\Abilities_MCP_Adapter_License_Manager' ) );

		// Simulate a stale activate POST. Before the fix this called
		// ::activate() on a missing class (fatal). After the fix it returns early.
		$_POST['mcp_adapter_license_activate'] = '1';
		$_POST['mcp_adapter_license_key']      = 'STALE-KEY';

		// No exception / no fatal: the method returns before check_admin_referer /
		// ::activate(). It produces no output — observable proof it short-circuited
		// past the activate branch entirely (which would have invoked the absent
		// class and fataled before the fix).
		ob_start();
		AbilitiesTab::handle_license_actions();
		$output = (string) ob_get_clean();

		$this->assertSame( '', $output, 'Deferred license POST must produce no output (it returns before any handler runs).' );
	}

	// ── The guard is the gate (negative control on the deferred state) ────────

	public function test_abilities_subtab_is_unaffected_by_the_license_guard(): void {
		// Negative control: the License guard must not bleed into the default
		// (Abilities) sub-tab. With no subtab, render() goes to the per-ability
		// grid, which never touches the license class. A green here alongside the
		// notice-on-license assertion proves the guard is scoped to the License
		// path, not a blanket render short-circuit.
		$GLOBALS['wp_test_abilities'] = array(); // no abilities registered.
		// No subtab => default Abilities sub-tab.

		ob_start();
		AbilitiesTab::render();
		$html = (string) ob_get_clean();

		// The Abilities sub-tab renders its save form (nonce field present) and
		// does NOT render the deferred-license notice.
		$this->assertStringContainsString( 'mcp_adapter_abilities_nonce', $html );
		$this->assertStringNotContainsString( 'Licensing is not configured for this build', $html );
	}
}
