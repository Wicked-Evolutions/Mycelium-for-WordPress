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
		$this->assertStringContainsString( 'Abilities MCP Adapter', $guard->notice_text() );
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
}
