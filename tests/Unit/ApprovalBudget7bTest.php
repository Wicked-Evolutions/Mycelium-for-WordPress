<?php
/**
 * Unit Tests — Stage 7b: approvals-with-memory + budgets (issue #21).
 *
 * The verification matrix the brief mandates, exercised against the REAL gate
 * components and the REAL Document model over an in-memory kl_documents $wpdb
 * double (so the remembered-grant + precondition-rule storage is round-tripped,
 * not faked):
 *
 *   - approval-policy matrix: each policy (auto | ask-on-write | ask-on-destructive
 *     | read-only) x each op (read / write / destructive);
 *   - remembered allow short-circuits the policy DEFER;
 *   - remembered deny is enforced (and wins over a remembered allow);
 *   - precondition rule satisfied / unsatisfied / no-rules-no-gating;
 *   - budget exhaustion: turns AND cost (real usage + the flagged proxy);
 *   - the resumable-pause path: a DEFER pauses with a pending action, and a
 *     remembered allow lets the resumed run proceed.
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
use WickedEvolutions\Mycelium\Loop\ProviderSeam;
use WickedEvolutions\Mycelium\Loop\ProviderResult;
use WickedEvolutions\Mycelium\Loop\ToolCall;
use WickedEvolutions\Mycelium\Loop\PolicyApprovalGate;
use WickedEvolutions\Mycelium\Loop\GrantStore;
use WickedEvolutions\Mycelium\Loop\PreconditionStore;
use WickedEvolutions\Mycelium\Loop\CostBudgetMeter;

class ApprovalBudget7bTest extends TestCase {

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

	// ── helpers ──────────────────────────────────────────────────────────────────

	private function call( $ability, $args = array() ) {
		return new ToolCall( $ability, $args );
	}

	private function annotations( $op ) {
		return array(
			'readonly'    => 'read' === $op,
			'destructive' => 'delete' === $op,
			'idempotent'  => true,
			'permission'  => $op,
		);
	}

	private function agent_with_policy( $policy ) {
		return array(
			'name'              => 'agent-x',
			'role'              => 'r',
			'allowed_abilities' => array( '*' ),
			'denied_abilities'  => array(),
			'assigned_skills'   => array(),
			'approval_policy'   => $policy,
		);
	}

	// ── approval-policy matrix (policy x op) ─────────────────────────────────────

	public function test_policy_matrix_covers_every_policy_times_every_op() {
		// gate without stores (no DB) — pure policy matrix, no memory / preconditions.
		$gate = new PolicyApprovalGate();

		$matrix = array(
			// policy => [ read, write, delete ]
			'auto'               => array( PolicyApprovalGate::ALLOW, PolicyApprovalGate::ALLOW, PolicyApprovalGate::ALLOW ),
			'ask-on-write'       => array( PolicyApprovalGate::ALLOW, PolicyApprovalGate::DEFER, PolicyApprovalGate::DEFER ),
			'ask-on-destructive' => array( PolicyApprovalGate::ALLOW, PolicyApprovalGate::ALLOW, PolicyApprovalGate::DEFER ),
			'read-only'          => array( PolicyApprovalGate::ALLOW, PolicyApprovalGate::DENY,  PolicyApprovalGate::DENY ),
		);

		foreach ( $matrix as $policy => $expected ) {
			$agent = $this->agent_with_policy( $policy );
			$ops   = array( 'read', 'write', 'delete' );
			foreach ( $ops as $i => $op ) {
				$decision = $gate->decide( $this->call( 'cat/' . $op ), $this->annotations( $op ), $agent );
				$this->assertSame(
					$expected[ $i ],
					$decision,
					"policy={$policy} op={$op} expected {$expected[$i]} got {$decision}"
				);
			}
		}
	}

	public function test_unannotated_ability_is_conservative_defer_under_ask_on_destructive() {
		$gate     = new PolicyApprovalGate();
		$agent    = $this->agent_with_policy( 'ask-on-destructive' );
		// No annotations at all (unknown shape) => not-read, not-write => DEFER.
		$decision = $gate->decide( $this->call( 'cat/mystery' ), array(), $agent );
		$this->assertSame( PolicyApprovalGate::DEFER, $decision );
	}

	// ── remembered allow / deny (over the real Document model) ───────────────────

	public function test_remembered_allow_short_circuits_the_policy_defer() {
		$GLOBALS['wpdb'] = $this->kl_wpdb();
		$grants          = new GrantStore();
		$gate            = new PolicyApprovalGate( $grants );

		$agent = $this->agent_with_policy( 'ask-on-write' );

		// Without a grant: a write DEFERs.
		$this->assertSame( PolicyApprovalGate::DEFER, $gate->decide( $this->call( 'content/update' ), $this->annotations( 'write' ), $agent ) );

		// Operator remembers an allow for this agent + ability.
		$grants->grant( 'agent-x', 'content/update', GrantStore::ALLOW );

		// Now the same write ALLOWs (short-circuits the DEFER).
		$session = array( 'agent_slug' => 'agent-x', 'executed' => array() );
		$this->assertSame( PolicyApprovalGate::ALLOW, $gate->decide( $this->call( 'content/update' ), $this->annotations( 'write' ), $agent, $session ) );
	}

	public function test_grant_store_rejects_unknown_decisions_without_persisting_them() {
		$GLOBALS['wpdb'] = $this->kl_wpdb();
		$grants          = new GrantStore();

		foreach ( array( 'block', 'denied', 'ALLOW', '', null, true ) as $invalid ) {
			$result = $grants->grant( 'agent-x', 'content/update', $invalid );

			$this->assertTrue( is_wp_error( $result ) );
			$this->assertSame( 'mycelium_invalid_approval_decision', $result->get_error_code() );
		}

		$this->assertSame( array(), $grants->grants_for_agent( 'agent-x' ) );
		$this->assertNull( $grants->decision_for( 'agent-x', 'content/update' ) );
	}

	public function test_remembered_deny_is_enforced_and_wins_over_an_allow() {
		$GLOBALS['wpdb'] = $this->kl_wpdb();
		$grants          = new GrantStore();
		$gate            = new PolicyApprovalGate( $grants );

		$agent = $this->agent_with_policy( 'auto' ); // auto would otherwise allow everything.

		// A remembered deny on a category wildcard overrides the auto-allow.
		$grants->grant( 'agent-x', 'content/*', GrantStore::DENY );
		$session  = array( 'agent_slug' => 'agent-x', 'executed' => array() );
		$decision = $gate->decide( $this->call( 'content/delete' ), $this->annotations( 'delete' ), $agent, $session );
		$this->assertSame( PolicyApprovalGate::DENY, $decision );
		$this->assertSame( 'remembered_deny', $gate->last_reason()['reason'] );

		// A contradictory allow on the same surface does NOT override the deny.
		$grants->grant( 'agent-x', 'content/delete', GrantStore::ALLOW );
		$decision = $gate->decide( $this->call( 'content/delete' ), $this->annotations( 'delete' ), $agent, $session );
		$this->assertSame( PolicyApprovalGate::DENY, $decision, 'deny wins over allow.' );
	}

	public function test_revoke_removes_a_remembered_decision() {
		$GLOBALS['wpdb'] = $this->kl_wpdb();
		$grants          = new GrantStore();

		$grants->grant( 'agent-x', 'content/update', GrantStore::ALLOW );
		$this->assertSame( GrantStore::ALLOW, $grants->decision_for( 'agent-x', 'content/update' ) );

		$this->assertTrue( $grants->revoke( 'agent-x', 'content/update' ) );
		$this->assertNull( $grants->decision_for( 'agent-x', 'content/update' ), 'revoked grant no longer matches.' );
	}

	// ── precondition rules ───────────────────────────────────────────────────────

	public function test_no_rules_means_no_gating() {
		$GLOBALS['wpdb'] = $this->kl_wpdb();
		$pre             = new PreconditionStore();
		// Empty store => null requirement for any call.
		$this->assertNull( $pre->requirement_for( 'agent-x', 'content/delete', array() ) );
	}

	public function test_failed_grant_store_read_denies_instead_of_falling_back_to_auto_policy() {
		$wpdb              = $this->kl_wpdb();
		$GLOBALS['wpdb']   = $wpdb;
		$grants            = new GrantStore();
		$gate              = new PolicyApprovalGate( $grants, new PreconditionStore() );
		$wpdb->fail_reads  = true;
		$read_error        = $grants->decision_for( 'agent-x', 'filesystem/delete-file' );

		$this->assertTrue( is_wp_error( $read_error ) );
		$this->assertSame( 'mycelium_approval_store_unreadable', $read_error->get_error_code() );

		$decision = $gate->decide(
			$this->call( 'filesystem/delete-file' ),
			$this->annotations( 'delete' ),
			$this->agent_with_policy( 'auto' ),
			array( 'agent_slug' => 'agent-x', 'executed' => array() )
		);

		$this->assertSame( PolicyApprovalGate::DENY, $decision );
		$this->assertSame( 'control_store_unreadable', $gate->last_reason()['reason'] );
		$this->assertSame( 'mycelium_approval_store_unreadable', $gate->last_reason()['detail'] );
	}

	public function test_failed_precondition_store_read_denies_after_legitimate_empty_grant_read() {
		$wpdb                           = $this->kl_wpdb();
		$GLOBALS['wpdb']                = $wpdb;
		$wpdb->fail_doc_type_reads_only = PreconditionStore::DOC_TYPE;
		$preconditions                  = new PreconditionStore();
		$gate                           = new PolicyApprovalGate( new GrantStore(), $preconditions );
		$read_error                     = $preconditions->requirement_for( 'agent-x', 'filesystem/delete-file', array() );

		$this->assertTrue( is_wp_error( $read_error ) );
		$this->assertSame( 'mycelium_precondition_store_unreadable', $read_error->get_error_code() );

		$decision = $gate->decide(
			$this->call( 'filesystem/delete-file' ),
			$this->annotations( 'delete' ),
			$this->agent_with_policy( 'auto' ),
			array( 'agent_slug' => 'agent-x', 'executed' => array() )
		);

		$this->assertSame( PolicyApprovalGate::DENY, $decision );
		$this->assertSame( 'control_store_unreadable', $gate->last_reason()['reason'] );
		$this->assertSame( 'mycelium_precondition_store_unreadable', $gate->last_reason()['detail'] );
	}

	public function test_precondition_unsatisfied_then_satisfied() {
		$GLOBALS['wpdb'] = $this->kl_wpdb();
		$pre             = new PreconditionStore();
		$pre->install_example_delete_after_read_rule( 'content' );

		// Unsatisfied: content/delete attempted with no content/get executed yet.
		$req = $pre->requirement_for( 'agent-x', 'content/delete', array() );
		$this->assertIsArray( $req );
		$this->assertSame( 'content/delete', $req['target'] );
		$this->assertSame( 'content/get', $req['prerequisite'] );

		// Satisfied: content/get ran earlier this session.
		$this->assertNull( $pre->requirement_for( 'agent-x', 'content/delete', array( 'content/get' ) ) );

		// A non-target call is never gated.
		$this->assertNull( $pre->requirement_for( 'agent-x', 'content/update', array() ) );
	}

	public function test_gate_denies_a_call_with_an_unmet_precondition() {
		$GLOBALS['wpdb'] = $this->kl_wpdb();
		$pre             = new PreconditionStore();
		$pre->install_example_delete_after_read_rule( 'content' );
		$gate = new PolicyApprovalGate( new GrantStore(), $pre );

		$agent   = $this->agent_with_policy( 'auto' ); // auto would otherwise allow.
		$session = array( 'agent_slug' => 'agent-x', 'executed' => array() );

		$decision = $gate->decide( $this->call( 'content/delete' ), $this->annotations( 'delete' ), $agent, $session );
		$this->assertSame( PolicyApprovalGate::DENY, $decision );
		$this->assertSame( 'precondition_unmet', $gate->last_reason()['reason'] );

		// Once the prerequisite has run, the call is allowed (auto policy).
		$session['executed'] = array( 'content/get' );
		$this->assertSame( PolicyApprovalGate::ALLOW, $gate->decide( $this->call( 'content/delete' ), $this->annotations( 'delete' ), $agent, $session ) );
	}

	public function test_wp_error_tool_result_does_not_satisfy_a_later_precondition() {
		$GLOBALS['wpdb'] = $this->kl_wpdb();
		$pre             = new PreconditionStore();
		$pre->install_example_delete_after_read_rule( 'content' );
		$this->register_read( 'content/get', 'content', new \WP_Error( 'read_failed', 'Could not read the content.' ) );
		$this->register_write( 'content/delete', 'content' );

		$provider = new FakeProvider( array(
			new ProviderResult( 'Read then delete.', array(
				new ToolCall( 'content/get' ),
				new ToolCall( 'content/delete' ),
			) ),
			new ProviderResult( 'Neither operation completed.' ),
		) );
		$agent = $this->agent_with_policy( 'auto' );

		$result = ( new TurnEngine() )->run( $agent, 'Delete after checking', $this->ctx( $provider ) );

		$this->assertSame( array(), $result->executed );
		$this->assertSame( 'execution_error', $result->denials[0]['reason'] );
		$this->assertSame( 'precondition_unmet', $result->denials[1]['reason'] );
	}

	public function test_grant_and_precondition_queries_read_past_the_first_hundred_documents() {
		$GLOBALS['wpdb'] = $this->kl_wpdb();
		$grants          = new GrantStore();
		$preconditions   = new PreconditionStore();

		for ( $i = 0; $i < 101; $i++ ) {
			$grants->grant( 'agent-x', 'bulk/action-' . $i, GrantStore::ALLOW );
			$preconditions->install_example_delete_after_read_rule( 'bulk-' . $i );
		}

		$this->assertCount( 101, $grants->grants_for_agent( 'agent-x' ) );
		$this->assertCount( 101, $preconditions->all_rules() );
	}

	// ── budget exhaustion: turns + cost ──────────────────────────────────────────

	public function test_cost_budget_exhausts_on_real_token_usage() {
		$this->register_read( 'diagnostic/site-overview', 'diagnostic' );

		// Each turn reports 600 real tokens; max_cost 1000 => the 2nd turn trips it.
		$forever = array();
		for ( $i = 0; $i < 10; $i++ ) {
			$forever[] = new ProviderResult(
				'again',
				array( new ToolCall( 'diagnostic/site-overview' ) ),
				null,
				array( 'prompt_tokens' => 400, 'completion_tokens' => 200, 'total_tokens' => 600 )
			);
		}
		$provider = new FakeProvider( $forever );
		$budget   = new CostBudgetMeter( array( 'max_turns' => 50, 'max_cost' => 1000 ) );

		$ctx    = $this->ctx( $provider, array( 'budget' => $budget ) );
		$result = ( new TurnEngine() )->run( $this->read_agent(), 'spend', $ctx );

		$this->assertSame( TurnResult::MAX_COST, $result->outcome );
		$this->assertFalse( $budget->using_proxy(), 'real usage was surfaced — no proxy.' );
		$this->assertGreaterThanOrEqual( 1000, $budget->tokens_spent() );
	}

	public function test_cost_budget_falls_back_to_flagged_proxy_without_usage() {
		$this->register_read( 'diagnostic/site-overview', 'diagnostic' );

		// No usage on the results => the proxy (1000 tokens/turn) applies.
		$forever = array();
		for ( $i = 0; $i < 10; $i++ ) {
			$forever[] = new ProviderResult( 'again', array( new ToolCall( 'diagnostic/site-overview' ) ) );
		}
		$provider = new FakeProvider( $forever );
		$budget   = new CostBudgetMeter( array( 'max_turns' => 50, 'max_cost' => 1500 ) );

		$ctx    = $this->ctx( $provider, array( 'budget' => $budget ) );
		$result = ( new TurnEngine() )->run( $this->read_agent(), 'spend', $ctx );

		$this->assertSame( TurnResult::MAX_COST, $result->outcome );
		$this->assertTrue( $budget->using_proxy(), 'no usage surfaced — the cost figure is a flagged proxy.' );
	}

	public function test_turn_cap_still_trips_under_the_cost_meter() {
		$this->register_read( 'diagnostic/site-overview', 'diagnostic' );

		$forever = array();
		for ( $i = 0; $i < 10; $i++ ) {
			$forever[] = new ProviderResult( 'again', array( new ToolCall( 'diagnostic/site-overview' ) ) );
		}
		$provider = new FakeProvider( $forever );
		// max_cost high so only the turn cap can trip.
		$budget   = new CostBudgetMeter( array( 'max_turns' => 3, 'max_cost' => 1000000 ) );

		$ctx    = $this->ctx( $provider, array( 'budget' => $budget ) );
		$result = ( new TurnEngine() )->run( $this->read_agent(), 'loop', $ctx );

		$this->assertSame( TurnResult::MAX_TURNS, $result->outcome );
		$this->assertCount( 3, $result->turns );
	}

	public function test_tool_call_budget_stops_after_the_dispatched_call_count() {
		$this->register_read( 'diagnostic/one', 'diagnostic', array( 'one' => true ) );
		$this->register_read( 'diagnostic/two', 'diagnostic', array( 'two' => true ) );
		$this->register_read( 'diagnostic/three', 'diagnostic', array( 'three' => true ) );

		$provider = new FakeProvider( array(
			new ProviderResult( 'do tools', array(
				new ToolCall( 'diagnostic/one' ),
				new ToolCall( 'diagnostic/two' ),
				new ToolCall( 'diagnostic/three' ),
			) ),
			new ProviderResult( 'should not be reached' ),
		) );
		$budget = new CostBudgetMeter( array(
			'max_turns'      => 50,
			'max_cost'       => 1000000,
			'max_tool_calls' => 2,
		) );

		$ctx    = $this->ctx( $provider, array( 'budget' => $budget ) );
		$result = ( new TurnEngine() )->run( $this->read_agent(), 'run two tools only', $ctx );

		$this->assertSame( TurnResult::MAX_TOOL_CALLS, $result->outcome );
		$this->assertSame( 2, $budget->tool_calls() );
		$this->assertSame( array( 'diagnostic/one', 'diagnostic/two' ), $result->executed );
		$this->assertCount( 1, $provider->seen, 'the exhausted tool budget stops before another model turn.' );
	}

	public function test_wall_clock_budget_can_stop_before_the_first_model_turn() {
		$this->register_read( 'diagnostic/site-overview', 'diagnostic' );

		$provider = new FakeProvider( array(
			new ProviderResult( 'should not be reached', array( new ToolCall( 'diagnostic/site-overview' ) ) ),
		) );

		$ctx = $this->ctx( $provider, array(
			'max_turns'        => 50,
			'max_wall_seconds' => 0,
		) );

		$result = ( new TurnEngine() )->run( $this->read_agent(), 'out of wall time', $ctx );

		$this->assertSame( TurnResult::MAX_WALL_TIME, $result->outcome );
		$this->assertCount( 0, $provider->seen, 'the wall-clock cap stops before provider generation.' );
		$this->assertCount( 0, $result->turns );
	}

	public function test_wall_clock_budget_expiring_during_provider_generation_stops_before_tool_dispatch() {
		$executions = 0;
		( new Registrar( 'diagnostic', 'diagnostic' ) )->read( 'diagnostic/slow', array(
			'label'       => 'T',
			'description' => 'A read ability.',
			'callback'    => static function () use ( &$executions ) {
				$executions++;
				return array( 'ok' => true );
			},
		) );

		$provider = $this->sleeping_provider( 80000, new ProviderResult( 'tool after deadline', array( new ToolCall( 'diagnostic/slow' ) ) ) );
		$ctx      = $this->ctx( $provider, array(
			'max_turns'        => 50,
			'max_wall_seconds' => 0.02,
		) );

		$result = ( new TurnEngine() )->run( $this->read_agent(), 'deadline then tool', $ctx );

		$this->assertSame( TurnResult::MAX_WALL_TIME, $result->outcome );
		$this->assertSame( array(), $result->executed );
		$this->assertSame( 0, $executions, 'no ability may dispatch after the wall-clock budget is spent.' );
		$this->assertSame( array( 'diagnostic/slow' ), $result->turns[0]['requested'] );
		$this->assertSame( array(), $result->turns[0]['executed'] );
	}

	public function test_wall_clock_budget_is_not_masked_by_turn_cap_after_provider_generation() {
		$executions = 0;
		( new Registrar( 'diagnostic', 'diagnostic' ) )->read( 'diagnostic/slow', array(
			'label'       => 'T',
			'description' => 'A read ability.',
			'callback'    => static function () use ( &$executions ) {
				$executions++;
				return array( 'ok' => true );
			},
		) );

		$provider = $this->sleeping_provider( 80000, new ProviderResult( 'tool after deadline', array( new ToolCall( 'diagnostic/slow' ) ) ) );
		$budget   = new CostBudgetMeter( array(
			'max_turns'        => 1,
			'max_wall_seconds' => 0.02,
		) );

		$result = ( new TurnEngine() )->run( $this->read_agent(), 'turn and wall together', $this->ctx( $provider, array( 'budget' => $budget ) ) );

		$this->assertSame( TurnResult::MAX_WALL_TIME, $result->outcome );
		$this->assertSame( 0, $executions, 'wall-time exhaustion must not be masked by a simultaneous turn cap.' );
	}

	public function test_wall_clock_budget_expiring_during_provider_generation_beats_final_completion() {
		$provider = $this->sleeping_provider( 80000, new ProviderResult( 'late final answer' ) );
		$ctx      = $this->ctx( $provider, array(
			'max_turns'        => 50,
			'max_wall_seconds' => 0.02,
		) );

		$result = ( new TurnEngine() )->run( $this->read_agent(), 'deadline then final', $ctx );

		$this->assertSame( TurnResult::MAX_WALL_TIME, $result->outcome );
		$this->assertSame( '', $result->final_text, 'a final answer after the wall cap is trace text, not a completed run.' );
		$this->assertSame( 'late final answer', $result->turns[0]['text'] );
	}

	public function test_cost_budget_exhaustion_on_a_final_answer_beats_completion() {
		$provider = new FakeProvider( array(
			new ProviderResult(
				'expensive final answer',
				array(),
				null,
				array( 'prompt_tokens' => 900, 'completion_tokens' => 200, 'total_tokens' => 1100 )
			),
		) );
		$budget = new CostBudgetMeter( array( 'max_turns' => 50, 'max_cost' => 1000 ) );

		$result = ( new TurnEngine() )->run( $this->read_agent(), 'spend on final', $this->ctx( $provider, array( 'budget' => $budget ) ) );

		$this->assertSame( TurnResult::MAX_COST, $result->outcome );
		$this->assertSame( 1100, $budget->tokens_spent() );
		$this->assertSame( 'expensive final answer', $result->turns[0]['text'] );
	}

	public function test_cost_budget_is_not_masked_by_turn_cap_on_a_final_answer() {
		$provider = new FakeProvider( array(
			new ProviderResult(
				'expensive final answer',
				array(),
				null,
				array( 'prompt_tokens' => 900, 'completion_tokens' => 200, 'total_tokens' => 1100 )
			),
		) );
		$budget = new CostBudgetMeter( array( 'max_turns' => 1, 'max_cost' => 1000 ) );

		$result = ( new TurnEngine() )->run( $this->read_agent(), 'turn and cost together', $this->ctx( $provider, array( 'budget' => $budget ) ) );

		$this->assertSame( TurnResult::MAX_COST, $result->outcome );
		$this->assertSame( 1100, $budget->tokens_spent() );
	}

	public function test_tool_call_budget_is_not_masked_by_turn_cap_after_a_tool_dispatch() {
		$this->register_read( 'diagnostic/site-overview', 'diagnostic' );

		$provider = new FakeProvider( array(
			new ProviderResult( 'one tool', array( new ToolCall( 'diagnostic/site-overview' ) ) ),
			new ProviderResult( 'should not be reached' ),
		) );
		$budget = new CostBudgetMeter( array(
			'max_turns'      => 1,
			'max_tool_calls' => 1,
		) );

		$result = ( new TurnEngine() )->run( $this->read_agent(), 'turn and tool together', $this->ctx( $provider, array( 'budget' => $budget ) ) );

		$this->assertSame( TurnResult::MAX_TOOL_CALLS, $result->outcome );
		$this->assertSame( 1, $budget->tool_calls() );
		$this->assertSame( array( 'diagnostic/site-overview' ), $result->executed );
		$this->assertCount( 1, $provider->seen );
	}

	public function test_cost_meter_carries_a_session_key() {
		$budget = new CostBudgetMeter( array(
			'max_turns'        => 5,
			'max_tool_calls'   => 12,
			'max_wall_seconds' => 30,
			'session_key'      => 'ip:203.0.113.7',
		) );
		$this->assertSame( 'ip:203.0.113.7', $budget->session_key() );
		$this->assertSame( 12, $budget->max_tool_calls() );
		$this->assertSame( 30.0, $budget->max_wall_seconds() );
	}

	/**
	 * Issue #22 F2: a provider-error turn must NOT be metered.
	 *
	 * Turn 1 is a real (proxy-counted) turn; turn 2 is a typed provider error that
	 * ends the run. The proxy must tick the turn-1 work only — the error turn never
	 * accrues a phantom proxy estimate (the error check now precedes the meter).
	 */
	public function test_errored_turn_does_not_accrue_a_proxy_cost() {
		$this->register_read( 'diagnostic/site-overview', 'diagnostic' );

		$provider = new FakeProvider( array(
			// Turn 1: a normal tool turn, no usage surfaced => proxy ticks 1000.
			new ProviderResult( 'working', array( new ToolCall( 'diagnostic/site-overview' ) ) ),
			// Turn 2: a typed provider error ends the run BEFORE metering.
			ProviderResult::from_error( 'provider_boom', 'the provider failed mid-run' ),
		) );
		$budget = new CostBudgetMeter( array( 'max_turns' => 50, 'max_cost' => 1000000 ) );

		$ctx    = $this->ctx( $provider, array( 'budget' => $budget ) );
		$result = ( new TurnEngine() )->run( $this->read_agent(), 'run then fail', $ctx );

		$this->assertSame( TurnResult::ERROR, $result->outcome );
		// Exactly ONE turn's proxy was charged (turn 1). The errored turn 2 added
		// nothing — were it metered, tokens_spent would be 2000.
		$this->assertSame(
			CostBudgetMeter::PROXY_TOKENS_PER_TURN,
			$budget->tokens_spent(),
			'the errored turn must not accrue a proxy estimate.'
		);
	}

	// ── resumable pause + resume via a remembered allow ──────────────────────────

	public function test_defer_pauses_then_a_remembered_allow_resumes_the_run() {
		$GLOBALS['wpdb'] = $this->kl_wpdb();
		( new ActivityListener( $this->sink ) )->register(); // listener after wpdb set.
		$this->register_write( 'content/update', 'content' );

		$grants = new GrantStore();
		$agent  = array(
			'name'              => 'editor',
			'role'              => 'r',
			'allowed_abilities' => array( 'content/*' ),
			'denied_abilities'  => array(),
			'assigned_skills'   => array(),
			'approval_policy'   => 'ask-on-write',
		);

		// Run 1: the write DEFERs => the run pauses with a pending action.
		$provider1 = new FakeProvider( array(
			new ProviderResult( 'Updating.', array( new ToolCall( 'content/update', array( 'id' => 9 ) ) ) ),
			new ProviderResult( 'done' ),
		) );
		$ctx1 = new TurnContext( $provider1, array(
			'sink'          => $this->sink,
			'known_slugs'   => array_keys( wp_get_abilities() ),
			'session_id'    => 'ses_resume_1',
			'approval_gate' => new PolicyApprovalGate( $grants ),
			'transcripts'   => $this->null_transcripts(),
		) );
		$r1 = ( new TurnEngine() )->run( $agent, 'Edit post 9', $ctx1 );

		$this->assertSame( TurnResult::PAUSED, $r1->outcome );
		$this->assertSame( 'content/update', $r1->pending['ability'] );
		$this->assertCount( 0, $this->sink->activity(), 'paused write did not execute.' );

		// The operator approves: a remembered allow for this agent + ability.
		$grants->grant( 'editor', 'content/update', GrantStore::ALLOW );

		// Run 2 (resume): the same write now ALLOWs (remembered) and executes; the
		// run completes. The conversation is re-driven from the objective — the
		// MECHANISM (pending recorded + remembered-allow lets the resumed run
		// proceed) is what 7b ships; full message replay is a 7c concern.
		$provider2 = new FakeProvider( array(
			new ProviderResult( 'Updating.', array( new ToolCall( 'content/update', array( 'id' => 9 ) ) ) ),
			new ProviderResult( 'updated' ),
		) );
		$ctx2 = new TurnContext( $provider2, array(
			'sink'          => $this->sink,
			'known_slugs'   => array_keys( wp_get_abilities() ),
			'session_id'    => 'ses_resume_1',
			'approval_gate' => new PolicyApprovalGate( $grants ),
			'transcripts'   => $this->null_transcripts(),
		) );
		$r2 = ( new TurnEngine() )->run( $agent, 'Edit post 9', $ctx2 );

		$this->assertSame( TurnResult::COMPLETED, $r2->outcome );
		$this->assertSame( array( 'content/update' ), $r2->executed, 'the approved write executed on resume.' );
		$this->assertNull( $r2->pending );
	}

	// ── shared helpers ────────────────────────────────────────────────────────────

	private function register_read( $name, $category, $result = array( 'ok' => true ) ) {
		( new Registrar( $category, $category ) )->read( $name, array(
			'label'       => 'T',
			'description' => 'A read ability.',
			'callback'    => static function ( $input = null ) use ( $result ) {
				return $result;
			},
		) );
	}

	private function register_write( $name, $category ) {
		( new Registrar( $category, $category ) )->write( $name, array(
			'label'       => 'T',
			'description' => 'A write ability.',
			'callback'    => static function ( $input = null ) {
				return array( 'written' => true );
			},
		) );
	}

	private function read_agent() {
		return array(
			'name'              => 'reader',
			'role'              => 'r',
			'allowed_abilities' => array( 'diagnostic/*' ),
			'denied_abilities'  => array(),
			'assigned_skills'   => array(),
			'approval_policy'   => 'auto',
		);
	}

	private function ctx( ProviderSeam $provider, array $opts = array() ) {
		return new TurnContext( $provider, array_merge( array(
			'sink'        => $this->sink,
			'known_slugs' => array_keys( wp_get_abilities() ),
			'session_id'  => 'ses_7b',
			'transcripts' => $this->null_transcripts(),
		), $opts ) );
	}

	private function sleeping_provider( $sleep_us, ProviderResult $result ) {
		return new class( $sleep_us, $result ) implements ProviderSeam {
			private $sleep_us;
			private $result;
			public $seen = array();

			public function __construct( $sleep_us, ProviderResult $result ) {
				$this->sleep_us = (int) $sleep_us;
				$this->result   = $result;
			}

			public function is_available() {
				return true;
			}

			public function generate( \WickedEvolutions\Mycelium\Loop\PromptSpec $spec ) {
				$this->seen[] = $spec;
				usleep( $this->sleep_us );
				return $this->result;
			}

			public function model_id() {
				return 'fake/slow';
			}
		};
	}

	/** A TranscriptSink double that records nothing (the pure-loop tests). */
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

	/**
	 * An in-memory kl_documents $wpdb double backing the real Document model — so
	 * the grant/precondition stores round-trip through real create/find/list/update/
	 * archive (the "round-trip-safe" requirement is verified, not assumed).
	 */
	private function kl_wpdb() {
		return new class {
			public $prefix = 'wp_';
			public $insert_id = 0;
			public $last_error = '';
			public $fail_reads = false;
			public $fail_doc_type_reads_only = '';
			private $rows = array(); // id => row (assoc; metadata stored as JSON string).
			private $next_id = 1;

			public function prepare( $query, ...$args ) {
				// Flatten a single array arg (Document passes array_merge(...) sometimes).
				if ( 1 === count( $args ) && is_array( $args[0] ) ) {
					$args = $args[0];
				}
				$i = 0;
				return preg_replace_callback( '/%[dsif]|%i/', function ( $m ) use ( &$i, $args ) {
					$v = $args[ $i ] ?? '';
					$i++;
					if ( '%d' === $m[0] ) {
						return (string) (int) $v;
					}
					// Quote strings/identifiers simply; this double parses its own SQL below.
					return "'" . str_replace( "'", "''", (string) $v ) . "'";
				}, $query );
			}

			public function esc_like( $text ) {
				return $text;
			}

			public function insert( $table, $data ) {
				if ( false !== strpos( $table, 'kl_revisions' ) ) {
					$this->insert_id = $this->next_id++;
					return 1; // revisions are not queried by these tests.
				}
				$id                = $this->next_id++;
				$data['id']        = $id;
				$this->rows[ $id ] = $data;
				$this->insert_id   = $id;
				return 1;
			}

			public function update( $table, $data, $where ) {
				if ( false !== strpos( $table, 'kl_revisions' ) ) {
					return 1;
				}
				$id = (int) ( $where['id'] ?? 0 );
				if ( ! isset( $this->rows[ $id ] ) ) {
					return false;
				}
				foreach ( $data as $k => $v ) {
					$this->rows[ $id ][ $k ] = $v;
				}
				return 1;
			}

			public function get_row( $query ) {
				// find(id) — "WHERE id = N"
				if ( preg_match( "/WHERE id = '?(\d+)'?/", $query, $m ) ) {
					$id = (int) $m[1];
					return isset( $this->rows[ $id ] ) ? (object) $this->rows[ $id ] : null;
				}
				// find_by_slug — "WHERE doc_type = 'X' AND slug = 'Y'"
				if ( preg_match( "/doc_type = '([^']*)' AND slug = '([^']*)'/", $query, $m ) ) {
					foreach ( $this->rows as $row ) {
						if ( ( $row['doc_type'] ?? '' ) === $m[1] && ( $row['slug'] ?? '' ) === $m[2] ) {
							return (object) $row;
						}
					}
				}
				return null;
			}

			public function get_results( $query ) {
				$should_fail = $this->fail_reads
					|| ( '' !== $this->fail_doc_type_reads_only
						&& false !== strpos( $query, "doc_type = '" . $this->fail_doc_type_reads_only . "'" ) );
				if ( $should_fail ) {
					$this->last_error = 'server has gone away';
					return false;
				}
				$this->last_error = '';
				// list_documents page fetch — filter by doc_type + status when present.
				$doc_type = null;
				$status   = null;
				if ( preg_match( "/doc_type = '([^']*)'/", $query, $m ) ) {
					$doc_type = $m[1];
				}
				if ( preg_match( "/status = '([^']*)'/", $query, $m ) ) {
					$status = $m[1];
				}
				$out = array();
				foreach ( $this->rows as $row ) {
					if ( null !== $doc_type && ( $row['doc_type'] ?? '' ) !== $doc_type ) {
						continue;
					}
					if ( null !== $status && ( $row['status'] ?? '' ) !== $status ) {
						continue;
					}
					$out[] = (object) $row;
				}
				if ( preg_match( '/LIMIT\s+(\d+)\s+OFFSET\s+(\d+)/i', $query, $m ) ) {
					$out = array_slice( $out, (int) $m[2], (int) $m[1] );
				}
				return $out;
			}

			public function get_var( $query ) {
				if ( 0 === strpos( ltrim( $query ), 'SELECT COUNT' ) ) {
					return count( $this->get_results( $query ) );
				}
				return 0;
			}

			public function get_col( $query ) {
				return array();
			}

			public function query( $query ) {
				return 1;
			}
		};
	}
}
