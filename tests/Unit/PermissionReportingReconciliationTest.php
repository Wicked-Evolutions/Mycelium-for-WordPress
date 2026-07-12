<?php
/**
 * Unit Tests — F1 reconciliation: status/diagnostic reporting reads the one store
 * (issue #15 F1, the Stage 5 pre-step).
 *
 * The moved Abilities for AI status/diagnostic tree REPORTS permission state. In
 * the alpha those reads came from the legacy `abilities_for_ai_permissions`
 * option; in Mycelium the sole EXECUTION gate is Core\PermissionStore
 * (`mycelium_permissions`). After any store save the legacy option diverges from
 * enforced state, so the reporting reads were reconciled to delegate to the one
 * store when it is wired (FLAGGED DIVERGENCE headers on the byte-faithful files:
 * support/helpers.php, status-abilities.php, diagnostic-abilities.php).
 *
 * This proves: store save -> the AFA reporting helpers (and the diagnostic
 * enabled-modules enumeration) report the SAVED (enforced) state, NOT the stale
 * legacy option — with a separate-process positive control proving the same
 * helpers still read the legacy option when the store function is absent (the
 * unit-stub fallback that keeps the byte-faithful HelpersTest green).
 *
 * The `mycelium_permission_store()` helper is declared by the test bootstrap-time
 * helper file below ONLY in this suite's process; the production plugin declares
 * it in mycelium.php. It returns the registry-backed store this test installs.
 *
 * @package WickedEvolutions\Mycelium\Tests\Unit
 */

use PHPUnit\Framework\TestCase;
use WickedEvolutions\Mycelium\Core\ModuleRegistry;
use WickedEvolutions\Mycelium\Core\PermissionStore;

require_once dirname( __DIR__, 2 ) . '/includes/abilities/support/helpers.php';

final class PermissionReportingReconciliationTest extends TestCase {

	protected function setUp(): void {
		global $_wp_options_store;
		$_wp_options_store               = array();
		$GLOBALS['_wp_test_is_multisite'] = false;
		$GLOBALS['__myc_test_store']      = null;
	}

	/** Build a registry with the core manifests, return a store, and install it. */
	private function install_store(): PermissionStore {
		global $_wp_test_action_callbacks;
		$_wp_test_action_callbacks = array();
		require dirname( __DIR__, 2 ) . '/includes/modules.php';
		$registry = new ModuleRegistry();
		do_action( 'mycelium_register_modules', $registry );
		$store = new PermissionStore( $registry );

		// Declare the production helper name once, backed by the test global. The
		// helper's body reads $GLOBALS['__myc_test_store']; setting it null makes
		// every reconciled read fall through to the legacy path (the absent case is
		// covered by a separate-process test where the function is truly undeclared).
		if ( ! function_exists( 'mycelium_permission_store' ) ) {
			eval( 'function mycelium_permission_store() { return $GLOBALS["__myc_test_store"]; }' );
		}
		$GLOBALS['__myc_test_store'] = $store;
		return $store;
	}

	// ── helpers reconciliation (the reporting reads) ─────────────────────────

	public function test_get_permissions_reports_store_state_after_save(): void {
		$store = $this->install_store();

		$patched = $store->patch_permissions(
			$store->resolved(),
			array( 'content' => array( 'read' => '1' /* write absent => off */ ) )
		);
		$store->update_option( $patched );
		$store->flush_cache();

		$perms = abilities_for_ai_get_permissions( 'content' );
		$this->assertTrue( (bool) $perms['read'], 'content read must stay on (saved state).' );
		$this->assertFalse( (bool) $perms['write'], 'content write must report OFF — the SAVED, enforced state.' );
	}

	public function test_get_permissions_does_not_report_stale_legacy_option(): void {
		$store = $this->install_store();

		// Plant a CONTRADICTORY legacy option (content write+delete ON).
		update_option( 'abilities_for_ai_permissions', array(
			'content' => array( 'read' => true, 'write' => true, 'delete' => true ),
		), true );

		$patched = $store->patch_permissions(
			$store->resolved(),
			array( 'content' => array( 'read' => '1' ) )
		);
		$store->update_option( $patched );
		$store->flush_cache();

		$perms = abilities_for_ai_get_permissions( 'content' );
		$this->assertFalse( (bool) $perms['write'], 'Stale legacy write ON must NOT leak into the report.' );
		$this->assertFalse( (bool) ( $perms['delete'] ?? false ), 'Stale legacy delete ON must NOT leak in.' );
	}

	public function test_ability_enabled_reports_store_override(): void {
		$store = $this->install_store();

		$patched = $store->patch_permissions(
			$store->resolved(),
			array(
				'content'    => array( 'read' => '1', 'write' => '1' ),
				'_overrides' => array( 'content/update-post' => '' /* off */ ),
			)
		);
		$store->update_option( $patched );
		$store->flush_cache();

		$this->assertTrue(
			abilities_for_ai_ability_enabled( 'content/create-post', 'content', 'write' ),
			'A non-overridden write ability follows the module-level write (ON).'
		);
		$this->assertFalse(
			abilities_for_ai_ability_enabled( 'content/update-post', 'content', 'write' ),
			'The OFF per-ability override in the store must be reported (enforced state).'
		);
	}

	/**
	 * Runs in a SEPARATE PROCESS so the unconfigured license seam stays absent
	 * until the callback is given its Mycelium-owned status provider.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_diagnostic_enabled_modules_reports_store_state(): void {
		require_once dirname( __DIR__, 2 ) . '/tests/stubs/wordpress-stubs.php';
		require_once dirname( __DIR__, 2 ) . '/includes/abilities/support/helpers.php';
		$store = $this->install_store();

		$patched = $store->patch_permissions(
			$store->resolved(),
			array(
				'content' => array( 'read' => '1', 'write' => '1' ),
				'meta'    => array( /* all off */ ),
			)
		);
		$store->update_option( $patched );
		$store->flush_cache();

		require_once dirname( __DIR__, 2 ) . '/includes/abilities/diagnostic-abilities.php';
		if ( ! function_exists( 'mycelium_license_is_active' ) ) {
			eval( 'function mycelium_license_is_active() { return false; }' );
		}

		$section = abilities_for_ai_diagnostic_abilities();
		$enabled = $section['enabled_modules'];

		$this->assertContains( 'content', $enabled, 'content (read on) must be in the enforced enabled list.' );
		$this->assertNotContains( 'meta', $enabled, 'meta (read off in the store) must NOT be reported enabled.' );
		$this->assertFalse( $section['pro_active'] );
	}

	/**
	 * suite/get-status must report the consolidated plugin version without
	 * defining the retired-plugin detection constant used by SiblingGuard.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_status_reports_mycelium_version_without_legacy_constant(): void {
		require_once dirname( __DIR__, 2 ) . '/tests/stubs/wordpress-stubs.php';
		require_once dirname( __DIR__, 2 ) . '/includes/abilities/support/helpers.php';
		$this->install_store();

		if ( ! function_exists( 'mycelium_license_is_active' ) ) {
			eval( 'function mycelium_license_is_active() { return false; }' );
		}
		if ( ! function_exists( 'get_bloginfo' ) ) {
			eval( 'function get_bloginfo( $show = "" ) { return "test"; }' );
		}

		require_once dirname( __DIR__, 2 ) . '/includes/abilities/status-abilities.php';
		$status = abilities_for_ai_get_status();

		$this->assertFalse( defined( 'ABILITIES_FOR_AI_VERSION' ) );
		$this->assertSame( MYCELIUM_VERSION, $status['core']['version'] );
		$this->assertFalse( $status['core']['pro_active'] );
	}

	// ── positive control: byte-faithful fallback when the store fn is ABSENT ──

	/**
	 * Runs in a SEPARATE PROCESS so mycelium_permission_store() is genuinely
	 * undeclared — the reconciled reads then fall through to the legacy-option
	 * path (the unit-stub fallback). Proves the divergence is gated on the store
	 * actually being wired, not unconditional.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_fallback_reads_legacy_option_when_store_absent(): void {
		require_once dirname( __DIR__, 2 ) . '/tests/stubs/wordpress-stubs.php';
		require_once dirname( __DIR__, 2 ) . '/includes/abilities/support/helpers.php';

		global $_wp_options_store;
		$_wp_options_store                = array();
		$GLOBALS['_wp_test_is_multisite'] = false;

		$this->assertFalse(
			function_exists( 'mycelium_permission_store' ),
			'Precondition: the store helper must be undeclared in this isolated process.'
		);

		update_option( 'abilities_for_ai_permissions', array(
			'content' => array( 'read' => true, 'write' => false, 'delete' => false ),
		), true );

		$perms = abilities_for_ai_get_permissions( 'content' );
		$this->assertTrue( (bool) $perms['read'], 'Fallback must read the legacy option (read on).' );
		$this->assertFalse( (bool) $perms['write'], 'Fallback must read the legacy option (write off).' );
	}
}
