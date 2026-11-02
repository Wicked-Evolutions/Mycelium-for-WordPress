<?php
/**
 * Unit Tests — Core\SiblingGuard (Stage 1.4).
 *
 * The active-sibling guard is the one technical necessity of light coexistence:
 * if a consolidated standalone plugin is still active, Mycelium must NOT
 * register (clean no-op) and must queue a persistent admin notice naming the
 * plugin(s) to deactivate.
 *
 * Detection is by guarded version constant. Because `define()` is irreversible
 * within a process, every test that simulates an ACTIVE sibling runs in a
 * separate process (so the define does not leak into the no-sibling tests).
 * The no-sibling test runs in-process — on a clean unit run none of the three
 * sibling constants are defined.
 *
 * @package WickedEvolutions\Mycelium\Tests\Unit
 */

use PHPUnit\Framework\TestCase;
use WickedEvolutions\Mycelium\Core\SiblingGuard;

class SiblingGuardTest extends TestCase {

	protected function setUp(): void {
		global $_wp_test_action_callbacks;
		$_wp_test_action_callbacks = array();
	}

	// ── No sibling: normal boot ─────────────────────────────────────────────────

	public function test_no_sibling_allows_registration_and_queues_no_notice() {
		$guard = new SiblingGuard();

		$this->assertFalse( $guard->has_active_sibling() );
		$this->assertSame( array(), $guard->active_siblings() );
		$this->assertTrue( $guard->should_register() );
		$this->assertNull( $guard->notice_text() );

		$guard->boot();
		global $_wp_test_action_callbacks;
		$this->assertArrayNotHasKey( 'admin_notices', $_wp_test_action_callbacks );
	}

	// ── Each sibling simulated → short-circuit + notice queued ──────────────────

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_abilities_for_ai_sibling_short_circuits_and_names_plugin() {
		require_once dirname( __DIR__ ) . '/stubs/wordpress-stubs.php';
		define( 'ABILITIES_FOR_AI_VERSION', '1.9.5' );

		$guard = new SiblingGuard();

		$this->assertTrue( $guard->has_active_sibling() );
		$this->assertFalse( $guard->should_register() );
		$this->assertSame( array( 'Abilities for AI' ), $guard->active_siblings() );
		$this->assertStringContainsString( 'Abilities for AI', $guard->notice_text() );

		$guard->boot();
		global $_wp_test_action_callbacks;
		$this->assertArrayHasKey( 'admin_notices', $_wp_test_action_callbacks );
		$this->assertNotEmpty( $_wp_test_action_callbacks['admin_notices'] );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_fluent_plugins_sibling_short_circuits_and_names_plugin() {
		require_once dirname( __DIR__ ) . '/stubs/wordpress-stubs.php';
		define( 'FLUENT_ABILITIES_VERSION', '1.2.0' );

		$guard = new SiblingGuard();

		$this->assertTrue( $guard->has_active_sibling() );
		$this->assertFalse( $guard->should_register() );
		$this->assertSame( array( 'Abilities for Fluent Plugins' ), $guard->active_siblings() );
		$this->assertStringContainsString( 'Abilities for Fluent Plugins', $guard->notice_text() );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_mcp_adapter_sibling_short_circuits_and_names_plugin() {
		require_once dirname( __DIR__ ) . '/stubs/wordpress-stubs.php';
		define( 'ABILITIES_MCP_ADAPTER_VERSION', '1.4.9' );

		$guard = new SiblingGuard();

		$this->assertTrue( $guard->has_active_sibling() );
		$this->assertFalse( $guard->should_register() );
		$this->assertSame( array( 'Abilities MCP Adapter' ), $guard->active_siblings() );

		$text = $guard->notice_text();
		$this->assertStringContainsString( 'Abilities MCP Adapter', $text );
		$this->assertStringContainsString( 'Back up your site', $text );
		$this->assertStringContainsString( 'deactivate the listed plugins', $text );
		$this->assertStringContainsString( "verify Mycelium's abilities and connections", $text );
		$this->assertStringContainsString( 'uninstall the listed plugins', $text );
		$this->assertStringContainsString( 'restore your previous setup or backup and investigate', $text );
		$this->assertStringNotContainsString( 'connections and tokens keep working', $text );
	}

	/**
	 * Multiple active siblings: every active plugin is named, joined with
	 * Oxford-style "and", and registration still short-circuits.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_multiple_siblings_all_named_in_notice() {
		require_once dirname( __DIR__ ) . '/stubs/wordpress-stubs.php';
		define( 'ABILITIES_FOR_AI_VERSION', '1.9.5' );
		define( 'FLUENT_ABILITIES_VERSION', '1.2.0' );
		define( 'ABILITIES_MCP_ADAPTER_VERSION', '1.4.9' );

		$guard = new SiblingGuard();

		$this->assertFalse( $guard->should_register() );
		$this->assertSame(
			array( 'Abilities for AI', 'Abilities for Fluent Plugins', 'Abilities MCP Adapter' ),
			$guard->active_siblings()
		);

		$text = $guard->notice_text();
		$this->assertStringContainsString( 'Abilities for AI', $text );
		$this->assertStringContainsString( 'Abilities for Fluent Plugins', $text );
		$this->assertStringContainsString( 'Abilities MCP Adapter', $text );
		// Oxford-style join for three names.
		$this->assertStringContainsString( ', and Abilities MCP Adapter', $text );
	}

	// ── decision snapshot (issue #10 — Fluent compat-constant self-deadlock) ────

	/**
	 * The sibling decision is snapshotted on first evaluation and does NOT flip
	 * mid-request. This is load-bearing for the Fluent suite move: the moved
	 * Fluent suite defines a FLUENT_ABILITIES_VERSION COMPAT constant (the
	 * byte-faithful boards + security files need it), and that name is ALSO the
	 * standalone-sibling detection signal. The guard is consulted at boot BEFORE
	 * the compat constant is defined; a define() AFTER that snapshot must not
	 * retroactively make Mycelium detect itself as a sibling and refuse to
	 * register its own abilities.
	 *
	 * Runs in a separate process so the define() does not leak.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_decision_snapshotted_before_compat_constant_defined() {
		require_once dirname( __DIR__ ) . '/stubs/wordpress-stubs.php';

		$guard = new SiblingGuard();

		// No sibling at boot — snapshot taken here.
		$this->assertTrue( $guard->should_register() );
		$this->assertSame( array(), $guard->active_siblings() );

		// Mycelium's own Fluent suite now defines the compat constant (same name
		// as the sibling signal). The frozen decision must NOT flip.
		define( 'FLUENT_ABILITIES_VERSION', '1.2.0' );

		$this->assertTrue(
			$guard->should_register(),
			'A constant Mycelium defines AFTER the snapshot must not flip the decision '
			. '(would self-deadlock the Fluent suite registration).'
		);
		$this->assertSame( array(), $guard->active_siblings() );
		$this->assertFalse( $guard->has_active_sibling() );
	}

	/**
	 * Conversely, a FRESH guard created AFTER the constant exists DOES detect the
	 * sibling — the snapshot is per-instance, taken at that instance's first
	 * evaluation. A real standalone sibling (which defines the constant at its
	 * own boot, before Mycelium's guard is constructed) is still caught.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_fresh_guard_after_constant_detects_real_sibling() {
		require_once dirname( __DIR__ ) . '/stubs/wordpress-stubs.php';
		define( 'FLUENT_ABILITIES_VERSION', '1.2.0' );

		$guard = new SiblingGuard(); // constructed AFTER the constant exists.

		$this->assertTrue( $guard->has_active_sibling() );
		$this->assertFalse( $guard->should_register() );
		$this->assertSame( array( 'Abilities for Fluent Plugins' ), $guard->active_siblings() );
	}

	// ── Adapter boot-invariant regression (issue #12 pre-step — the SAME ────────
	// self-deadlock class the Fluent move hit (#10), now proven for the MCP
	// Adapter subsystem move BEFORE any adapter code moves. The external review
	// (F4/D) made this a BINDING pre-condition: the adapter move defines
	// ABILITIES_MCP_ADAPTER_VERSION as a compat constant (the byte-faithful
	// ConsentScreenRenderer + AdapterAdminPage asset-URL builders reference it),
	// and that name is ALSO the standalone-adapter sibling-detection signal in
	// SiblingGuard::SIBLINGS. Two orders must both be proven:
	//
	//   ORDER A — Mycelium's own compat constant AFTER the guard snapshot: must
	//             NOT flip the decision (no self-deadlock); the adapter subsystem
	//             still boots, OAuth still registers.
	//   ORDER B — a REAL standalone Abilities MCP Adapter active (constant defined
	//             BEFORE Mycelium's guard snapshots): should_register() is false,
	//             so BOTH ability phases short-circuit AND the adapter boot wiring
	//             (which gates on the same guard) must NOT boot — preventing the
	//             merge-seams collision-matrix dangers: double OAuth route
	//             interception (init priority 0) + double kl_oauth_* DB migration.

	/**
	 * ORDER A — no self-deadlock. The guard is consulted at boot (no sibling, so
	 * the decision snapshots as should_register=true). Mycelium's own adapter
	 * subsystem then defines its ABILITIES_MCP_ADAPTER_VERSION compat constant
	 * (so the asset-URL builders resolve). The frozen decision must NOT flip —
	 * a constant Mycelium itself defines after the snapshot cannot retroactively
	 * make the guard detect Mycelium as its own sibling and refuse to register /
	 * boot the adapter subsystem.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_adapter_compat_constant_after_snapshot_does_not_self_deadlock() {
		require_once dirname( __DIR__ ) . '/stubs/wordpress-stubs.php';

		$guard = new SiblingGuard();

		// No sibling at boot — snapshot taken here (this is the call the adapter
		// boot wiring makes BEFORE defining its compat constant, exactly as the
		// Fluent loader does).
		$this->assertTrue( $guard->should_register() );
		$this->assertSame( array(), $guard->active_siblings() );

		// Mycelium's adapter subsystem now defines its compat constant (same name
		// as the standalone-adapter sibling signal).
		define( 'ABILITIES_MCP_ADAPTER_VERSION', '1.4.9' );

		$this->assertTrue(
			$guard->should_register(),
			'A compat ABILITIES_MCP_ADAPTER_VERSION Mycelium defines AFTER the '
			. 'snapshot must not flip the decision (would self-deadlock the adapter '
			. 'subsystem boot + ability registration).'
		);
		$this->assertSame( array(), $guard->active_siblings() );
		$this->assertFalse( $guard->has_active_sibling() );
	}

	/**
	 * ORDER B — a REAL standalone Abilities MCP Adapter is active: it defined
	 * ABILITIES_MCP_ADAPTER_VERSION at its own boot, BEFORE Mycelium's guard is
	 * constructed. The snapshot therefore freezes should_register=false, which is
	 * the SINGLE authority both registration phases AND the adapter boot wiring
	 * gate on. Proving it false here is the contract guarantee that the adapter
	 * subsystem will NOT double-boot alongside the standalone plugin:
	 *   - no second AuthorizationServer::boot() → no double OAuth route
	 *     interception at init priority 0, no second determine_current_user
	 *     bearer filter;
	 *   - no second maybe_run_migration() → no second dbDelta over the four
	 *     kl_oauth_* tables.
	 * The standalone plugin owns the OAuth surface + tables this request; Mycelium
	 * cleanly stands down (no-op, never partial).
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_real_standalone_adapter_short_circuits_both_phases_and_boot() {
		require_once dirname( __DIR__ ) . '/stubs/wordpress-stubs.php';
		// Real standalone adapter defined the constant at its boot, before
		// Mycelium constructs its guard.
		define( 'ABILITIES_MCP_ADAPTER_VERSION', '1.4.9' );

		$guard = new SiblingGuard(); // constructed AFTER the standalone constant exists.

		// has_active_sibling true → should_register false is the frozen decision.
		$this->assertTrue( $guard->has_active_sibling() );
		$this->assertSame( array( 'Abilities MCP Adapter' ), $guard->active_siblings() );

		// The decision is stable across repeated reads (both ability phases AND
		// the adapter boot wiring consult it; it must give the same answer every
		// time within the request).
		$this->assertFalse( $guard->should_register(), 'Phase 1 (categories) gate.' );
		$this->assertFalse( $guard->should_register(), 'Phase 2 (abilities) gate.' );
		$this->assertFalse( $guard->should_register(), 'Adapter subsystem boot gate.' );
	}

	/**
	 * Snapshot stability under the standalone-adapter order: once frozen as
	 * "sibling active", a later define of an UNRELATED Mycelium compat constant
	 * (e.g. the Fluent suite's) must not change the adapter decision, and a
	 * repeated active_siblings() read returns the identical frozen list. Guards
	 * against any mid-request flip on the boot path that builds the OAuth server
	 * strictly after registry population.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_adapter_decision_frozen_against_later_unrelated_constant() {
		require_once dirname( __DIR__ ) . '/stubs/wordpress-stubs.php';
		define( 'ABILITIES_MCP_ADAPTER_VERSION', '1.4.9' );

		$guard = new SiblingGuard();
		$first = $guard->active_siblings();
		$this->assertSame( array( 'Abilities MCP Adapter' ), $first );

		// A later, unrelated Mycelium compat constant must not perturb the frozen
		// adapter decision.
		define( 'FLUENT_ABILITIES_VERSION', '1.2.0' );

		$this->assertSame(
			$first,
			$guard->active_siblings(),
			'The frozen sibling snapshot must be stable across the request once taken.'
		);
		$this->assertFalse( $guard->should_register() );
	}
}
