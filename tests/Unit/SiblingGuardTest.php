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
}
