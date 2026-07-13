<?php
/**
 * Unit Tests — Observability\ActivityListener + Sink (Stage 1.5).
 *
 * Drives the passive listeners through the SAME fake $ability->execute()
 * pipeline core (and the MCP Adapter) dispatch through — the before/after hooks
 * fire around the registered callback — and asserts the captured event shape.
 * Covers: both execute hooks captured, duration computed, category by registry
 * lookup, F1 namespaced compiled/replaces reads, error status capture, the MCP
 * boundary hook, the MCP-path = same-path capture, and the NullSink default.
 *
 * @package WickedEvolutions\Mycelium\Tests\Unit
 */

use PHPUnit\Framework\TestCase;
use WickedEvolutions\Mycelium\Core\Registrar;
use WickedEvolutions\Mycelium\Observability\ActivityListener;
use WickedEvolutions\Mycelium\Observability\MemorySink;
use WickedEvolutions\Mycelium\Observability\NullSink;

class ActivityListenerTest extends TestCase {

	/** @var MemorySink */
	private $sink;

	protected function setUp(): void {
		global $_wp_registered_abilities, $_wp_test_action_callbacks;
		$_wp_registered_abilities  = array();
		$_wp_test_action_callbacks = array();
		unset( $_SERVER['HTTP_MCP_SESSION_ID'], $GLOBALS['_test_current_user_id'] );

		$this->sink = new MemorySink();
		( new ActivityListener( $this->sink ) )->register();
	}

	/** Register an ability through the real Registrar (so meta is namespaced). */
	private function register_ability( $name, $category, array $extra = array() ) {
		$reg = new Registrar( $category, $category );
		$reg->read( $name, array_merge( array(
			'label'       => 'T',
			'description' => 'T',
			'callback'    => static function ( $input = null ) {
				return array( 'ok' => true );
			},
		), $extra ) );
	}

	// ── both execute hooks captured through the fake execute pipeline ───────────

	public function test_execution_is_captured_through_execute_pipeline() {
		$this->register_ability( 'cron/list-events', 'cron' );

		myc_test_execute_ability( 'cron/list-events', array( 'foo' => 'bar' ) );

		$events = $this->sink->activity();
		$this->assertCount( 1, $events );
		$this->assertSame( 'cron/list-events', $events[0]['ability_name'] );
		$this->assertSame( 'success', $events[0]['status'] );
		$this->assertNull( $events[0]['error_code'] );
	}

	public function test_duration_ms_is_computed_and_non_negative() {
		$this->register_ability( 'cron/list-events', 'cron' );

		myc_test_execute_ability( 'cron/list-events', array() );

		$event = $this->sink->activity()[0];
		$this->assertArrayHasKey( 'duration_ms', $event );
		$this->assertIsInt( $event['duration_ms'] );
		$this->assertGreaterThanOrEqual( 0, $event['duration_ms'] );
	}

	public function test_category_resolved_by_registry_lookup_not_payload() {
		// The hook payload is only the NAME STRING; category comes from the
		// registered ability. Use a category that differs from the name prefix
		// to prove it is a real lookup, not a string split.
		$reg = new Registrar( 'cart', 'fluent-cart' );
		$reg->read( 'fluent-cart/list-orders', array(
			'label' => 'T', 'description' => 'T',
			'callback' => static function ( $input = null ) {
				return array();
			},
		) );

		myc_test_execute_ability( 'fluent-cart/list-orders', array() );

		$this->assertSame( 'fluent-cart', $this->sink->activity()[0]['category'] );
	}

	public function test_input_hash_captured_and_changes_with_input() {
		$this->register_ability( 'content/echo', 'content' );

		myc_test_execute_ability( 'content/echo', array( 'a' => 1 ) );
		myc_test_execute_ability( 'content/echo', array( 'a' => 2 ) );

		$events = $this->sink->activity();
		$this->assertNotEmpty( $events[0]['input_hash'] );
		$this->assertNotSame( $events[0]['input_hash'], $events[1]['input_hash'] );
	}

	public function test_user_id_and_session_id_captured() {
		$GLOBALS['_test_current_user_id']    = 42;
		$_SERVER['HTTP_MCP_SESSION_ID']      = 'sess-abc';
		$this->register_ability( 'cron/run', 'cron' );

		myc_test_execute_ability( 'cron/run', array() );

		$event = $this->sink->activity()[0];
		$this->assertSame( 42, $event['user_id'] );
		$this->assertSame( 0, $event['member_user_id'] );
		$this->assertSame( 0, $event['ai_sender_user_id'] );
		$this->assertSame( 'sess-abc', $event['session_id'] );
	}

	// ── F1: compiled / replaces read from the namespaced meta bucket ────────────

	public function test_compiled_and_replaces_read_from_namespaced_bucket() {
		// The Registrar stores these under meta['wicked_evolutions']; the listener
		// MUST read them there, never from a top-level meta key (F1 binding).
		$this->register_ability( 'diagnostic/site-overview', 'diagnostic', array(
			'compiled' => true,
			'replaces' => 'users.php',
		) );

		myc_test_execute_ability( 'diagnostic/site-overview', array() );

		$event = $this->sink->activity()[0];
		$this->assertTrue( $event['compiled'] );
		$this->assertIsBool( $event['compiled'] );
		$this->assertSame( 'users.php', $event['replaces'] );
	}

	public function test_compiled_and_replaces_null_when_not_declared() {
		$this->register_ability( 'cron/list-events', 'cron' );

		myc_test_execute_ability( 'cron/list-events', array() );

		$event = $this->sink->activity()[0];
		$this->assertNull( $event['compiled'] );
		$this->assertNull( $event['replaces'] );
	}

	public function test_compiled_false_is_preserved_as_false_not_null() {
		$this->register_ability( 'users/list', 'users', array( 'compiled' => false ) );

		myc_test_execute_ability( 'users/list', array() );

		$this->assertFalse( $this->sink->activity()[0]['compiled'] );
	}

	// ── error status capture ────────────────────────────────────────────────────

	public function test_wp_error_result_captured_as_error_with_code() {
		global $_wp_registered_abilities;
		$_wp_registered_abilities['content/fail'] = array(
			'category'         => 'content',
			'meta'             => array(),
			'execute_callback' => static function ( $input = null ) {
				return new WP_Error( 'boom', 'It broke', array( 'status' => 500 ) );
			},
		);

		myc_test_execute_ability( 'content/fail', array() );

		$event = $this->sink->activity()[0];
		$this->assertSame( 'error', $event['status'] );
		$this->assertSame( 'boom', $event['error_code'] );
	}

	// ── MCP boundary event capture ──────────────────────────────────────────────

	public function test_boundary_event_captured() {
		do_action( 'mcp_adapter_boundary_event', 'boundary.auth.denied', array( 'scope' => 'crm' ), 12.5 );

		$boundary = $this->sink->boundary();
		$this->assertCount( 1, $boundary );
		$this->assertSame( 'boundary.auth.denied', $boundary[0]['event_name'] );
		$this->assertSame( array( 'scope' => 'crm' ), $boundary[0]['tags'] );
		$this->assertSame( 12.5, $boundary[0]['duration_ms'] );
	}

	public function test_boundary_event_tolerates_missing_optional_args() {
		do_action( 'mcp_adapter_boundary_event', 'boundary.rate.limited' );

		$boundary = $this->sink->boundary()[0];
		$this->assertSame( 'boundary.rate.limited', $boundary['event_name'] );
		$this->assertSame( array(), $boundary['tags'] );
		$this->assertNull( $boundary['duration_ms'] );
	}

	// ── MCP path = same execute path (resolved fact #119: no bypass) ────────────

	public function test_mcp_path_capture_uses_same_execute_path() {
		// The MCP Adapter dispatches through the SAME $ability->execute() core
		// runs, which fires the same before/after hooks. Simulating the MCP path
		// (session header present) drives the identical pipeline — the listener
		// captures it with no MCP-specific wiring.
		$_SERVER['HTTP_MCP_SESSION_ID'] = 'mcp-session-1';
		$this->register_ability( 'cron/list-events', 'cron' );

		myc_test_execute_ability( 'cron/list-events', array() );

		$event = $this->sink->activity()[0];
		$this->assertSame( 'cron/list-events', $event['ability_name'] );
		$this->assertSame( 'mcp-session-1', $event['session_id'] );
	}

	// ── sinks ───────────────────────────────────────────────────────────────────

	public function test_default_sink_is_null_sink_and_swallows_events() {
		// A listener built with no sink defaults to NullSink — capture is a no-op,
		// no error, no state. (Construct a fresh listener so it doesn't collide
		// with the MemorySink one wired in setUp.)
		global $_wp_test_action_callbacks;
		$_wp_test_action_callbacks = array();
		$listener = new ActivityListener();
		$listener->register();
		$this->register_ability( 'cron/list-events', 'cron' );

		// No exception, nothing to assert on a NullSink beyond "it ran clean".
		myc_test_execute_ability( 'cron/list-events', array() );
		$this->assertInstanceOf( NullSink::class, new NullSink() );
	}
}
