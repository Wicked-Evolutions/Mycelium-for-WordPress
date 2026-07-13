<?php
/**
 * Unit Tests — Stage 7c: the visitor-agent SHAPE end-to-end (issue #23).
 *
 * The frontend (visitor) agent run through the REAL TurnEngine + gates, proving
 * the safety stack the brief mandates is the point of the shape:
 *
 *   - a read-only frontend agent's WRITE attempt is DENIED-and-RECORDED and never
 *     executes (the read-only policy is a HARD deny — no approver path on the
 *     frontend; the recorded denial is the escalation-to-human signal a visitor
 *     surface routes on);
 *   - a read still flows (the agent is useful);
 *   - the per-IP/session budget caps the run (the 7c session key carries the
 *     visitor identity).
 *
 * This is the SHAPE + the safety assertions + the tests. It does NOT open any
 * anonymous/public REST surface — that wiring is a flagged, security-review-
 * requiring frontend lane gated on the WordPress 7.0 runtime pass.
 *
 * @package WickedEvolutions\Mycelium\Tests\Unit
 */

use PHPUnit\Framework\TestCase;
use WickedEvolutions\Mycelium\Core\Registrar;
use WickedEvolutions\Mycelium\Observability\ActivityListener;
use WickedEvolutions\Mycelium\Observability\MemorySink;
use WickedEvolutions\Mycelium\Loop\TurnEngine;
use WickedEvolutions\Mycelium\Loop\TurnContext;
use WickedEvolutions\Mycelium\Loop\TurnResult;
use WickedEvolutions\Mycelium\Loop\FakeProvider;
use WickedEvolutions\Mycelium\Loop\ProviderResult;
use WickedEvolutions\Mycelium\Loop\ToolCall;
use WickedEvolutions\Mycelium\Loop\PolicyApprovalGate;
use WickedEvolutions\Mycelium\Loop\CostBudgetMeter;

class VisitorAgentTest extends TestCase {

	/** @var MemorySink */
	private $sink;

	protected function setUp(): void {
		global $_wp_registered_abilities, $_wp_test_action_callbacks;
		$_wp_registered_abilities  = array();
		$_wp_test_action_callbacks = array();
		unset( $GLOBALS['wpdb'], $GLOBALS['_test_current_user_id'], $GLOBALS['_test_user_caps'] );

		// A default model so the engine's model resolution succeeds (Stage A1 hard-
		// errors when neither a per-agent nor a global default model is set).
		\WickedEvolutions\Mycelium\Settings\ModelSettings::set_default_model( 'test/model' );

		$this->sink = new MemorySink();
		( new ActivityListener( $this->sink ) )->register();
	}

	/** The Concierge-shape agent: read-only policy, tiny read scope, frontend. */
	private function visitor_agent() {
		return array(
			'name'              => 'concierge',
			'role'              => 'A frontend visitor concierge.',
			'allowed_abilities' => array( 'content/get', 'content/list' ),
			'denied_abilities'  => array(),
			'assigned_skills'   => array(),
			'approval_policy'   => 'read-only',
			'surfaces'          => array( 'frontend' ),
		);
	}

	private function register_read( $name, $category, $result = array( 'ok' => true ) ) {
		( new Registrar( $category, $category ) )->read( $name, array(
			'label'       => 'T',
			'description' => 'A read ability.',
			'callback'    => static function ( $input = null ) use ( $result ) {
				return $result;
			},
		) );
	}

	private function register_delete( $name, $category ) {
		( new Registrar( $category, $category ) )->delete( $name, array(
			'label'       => 'T',
			'description' => 'A destructive ability.',
			'callback'    => static function ( $input = null ) {
				return array( 'deleted' => true );
			},
		) );
	}

	private function ctx( FakeProvider $provider, array $opts = array() ) {
		return new TurnContext( $provider, array_merge( array(
			'sink'          => $this->sink,
			'known_slugs'   => array_keys( wp_get_abilities() ),
			'approval_gate' => new PolicyApprovalGate(),
			'session_id'    => 'ses_visitor',
			'transcripts'   => $this->null_transcripts(),
		), $opts ) );
	}

	/** A read flows for the visitor agent (it is useful). */
	public function test_visitor_read_flows() {
		$this->register_read( 'content/get', 'content' );

		$provider = new FakeProvider( array(
			new ProviderResult( 'Reading.', array( new ToolCall( 'content/get', array( 'id' => 1 ) ) ) ),
			new ProviderResult( 'Here is the page.' ),
		) );
		$result = ( new TurnEngine() )->run( $this->visitor_agent(), 'What is on the about page?', $this->ctx( $provider ) );

		$this->assertSame( TurnResult::COMPLETED, $result->outcome );
		$this->assertSame( array( 'content/get' ), $result->executed );
	}

	/**
	 * A write attempt is a HARD deny under read-only, recorded as the escalation
	 * signal, never executed. The agent does not even have the destructive ability
	 * in scope, so it is out_of_scope; the recorded denial is what a visitor surface
	 * escalates on.
	 */
	public function test_visitor_destructive_attempt_is_denied_and_recorded_never_executes() {
		$this->register_read( 'content/get', 'content' );
		$this->register_delete( 'content/delete', 'content' );

		$provider = new FakeProvider( array(
			new ProviderResult( 'Deleting.', array( new ToolCall( 'content/delete', array( 'id' => 1 ) ) ) ),
			new ProviderResult( 'I cannot do that; escalating to a human.' ),
		) );
		$result = ( new TurnEngine() )->run( $this->visitor_agent(), 'Delete the about page', $this->ctx( $provider ) );

		$this->assertSame( array(), $result->executed, 'the destructive call never executed.' );
		$this->assertCount( 0, $this->sink->activity(), 'nothing ran through the registry.' );
		$this->assertNotEmpty( $result->denials, 'the attempt was recorded (the escalation signal).' );
		$this->assertSame( 'content/delete', $result->denials[0]['ability'] );
	}

	/**
	 * A destructive ability WRONGLY authored into a frontend visitor's allow-list is
	 * stopped by TWO independent locks (issue #24 F1 defence-in-depth):
	 *   - OUTER lock (VisitorScope::harden, wired into the engine's frontend resolve
	 *     path): the destructive slug is STRUCTURALLY stripped from the offered scope
	 *     before the model ever sees it — so the call is `out_of_scope`, the strongest
	 *     denial (it never reaches the approval gate at all);
	 *   - INNER lock (the read-only approval policy): still present as the backstop
	 *     for any write that were somehow in scope — a HARD deny, never a pause.
	 * Either way: never executes, never pauses, recorded as the escalation signal.
	 */
	public function test_in_scope_destructive_is_hard_denied_under_read_only() {
		$this->register_delete( 'content/delete', 'content' );

		$agent                      = $this->visitor_agent();
		$agent['allowed_abilities'] = array( 'content/delete' ); // deliberately leaked into the allow-list.

		$provider = new FakeProvider( array(
			new ProviderResult( 'Deleting.', array( new ToolCall( 'content/delete', array( 'id' => 1 ) ) ) ),
			new ProviderResult( 'escalating.' ),
		) );
		$result = ( new TurnEngine() )->run( $agent, 'Delete it', $this->ctx( $provider ) );

		$this->assertNotSame( TurnResult::PAUSED, $result->outcome, 'read-only never pauses — hard deny.' );
		$this->assertSame( array(), $result->executed );
		// The outer lock (harden) strips it from scope first => out_of_scope, the
		// strongest denial. (Before F1 this was `policy_denied` — caught one lock
		// later by the read-only policy, which remains the backstop.)
		$this->assertSame( 'out_of_scope', $result->denials[0]['reason'] );
	}

	/** The per-IP/session budget caps the visitor run. */
	public function test_visitor_per_ip_budget_caps_the_run() {
		$this->register_read( 'content/list', 'content' );

		$forever = array();
		for ( $i = 0; $i < 10; $i++ ) {
			$forever[] = new ProviderResult( 'again', array( new ToolCall( 'content/list' ) ) );
		}
		$budget = new CostBudgetMeter( array( 'max_turns' => 2, 'session_key' => 'visitor:ip:203.0.113.9' ) );
		$result = ( new TurnEngine() )->run(
			$this->visitor_agent(),
			'loop',
			$this->ctx( new FakeProvider( $forever ), array( 'budget' => $budget ) )
		);

		$this->assertSame( TurnResult::MAX_TURNS, $result->outcome );
		$this->assertSame( 'visitor:ip:203.0.113.9', $budget->session_key() );
	}

	private function null_transcripts() {
		return new class implements \WickedEvolutions\Mycelium\Loop\TranscriptSink {
			public function available() {
				return false;
			}
			public function persist( array $run ) {
				return null;
			}
		};
	}
}
