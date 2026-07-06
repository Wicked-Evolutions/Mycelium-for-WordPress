<?php
/**
 * Unit Tests — Loop\TurnEngine: the agent loop end-to-end (Stage 7a, Arc 3).
 *
 * Drives the full loop against the FakeProvider (no network, no WordPress 7.0)
 * with abilities registered through the REAL kernel Registrar (so annotations are
 * genuine and the deny-writes-default approval posture is exercised against real
 * readonly/destructive meta). Covers the brief's verification matrix:
 *   - happy path: a read tool executes through wp_get_ability()->execute() and the
 *     model then completes;
 *   - denial path (out of scope): a requested-but-unscoped ability is recorded as
 *     a typed denial and NEVER executed;
 *   - denial path (approval posture): an in-scope WRITE defers under the 7a gate
 *     and is not executed;
 *   - unknown-ability path: an in-scope slug absent from the registry is denied;
 *   - max_turns cap: a tool-calling-forever model is stopped at the cap;
 *   - transcript persistence + linkage: the run persists a `transcript` doc with
 *     activity_ids (via a $wpdb double);
 *   - skill injection: an assigned skill's body is injected into the system prompt;
 *   - memory-context assembly: caller-supplied lens slices appear in the prompt;
 *   - inside-door observability: the kernel ActivityListener captures the executed
 *     ability because dispatch goes through the registry execute path;
 *   - provider-unavailable degradation: a typed mycelium_ai_client_unavailable
 *     error, no turns, no fatal.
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
use WickedEvolutions\Mycelium\Loop\TurnCapMeter;
use WickedEvolutions\Mycelium\Loop\TranscriptStore;

class TurnEngineTest extends TestCase {

	/** @var MemorySink */
	private $sink;

	protected function setUp(): void {
		global $_wp_registered_abilities, $_wp_test_action_callbacks;
		$_wp_registered_abilities  = array();
		$_wp_test_action_callbacks = array();
		unset( $GLOBALS['wpdb'], $GLOBALS['_test_current_user_id'] );

		// A default model so the loop's model resolution succeeds. Stage A1 hard-errors
		// mycelium_no_model_selected when neither a per-agent nor a global default model
		// is set; here we stand in for an operator having configured a default model.
		\WickedEvolutions\Mycelium\Settings\ModelSettings::set_default_model( 'test/model' );

		$this->sink = new MemorySink();
		// The kernel listener — proves the engine's execute path captures the inside
		// door for free (PRINCIPLES: the registry is the only execution path).
		( new ActivityListener( $this->sink ) )->register();
	}

	// ── helpers ──────────────────────────────────────────────────────────────────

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

	private function register_delete( $name, $category ) {
		( new Registrar( $category, $category ) )->delete( $name, array(
			'label'       => 'T',
			'description' => 'A destructive ability.',
			'callback'    => static function ( $input = null ) {
				return array( 'deleted' => true );
			},
		) );
	}

	private function register_throwing_read( $name, $category, $message = 'tool exploded' ) {
		( new Registrar( $category, $category ) )->read( $name, array(
			'label'       => 'T',
			'description' => 'A read ability that throws.',
			'callback'    => static function ( $input = null ) use ( $message ) {
				throw new \RuntimeException( $message );
			},
		) );
	}

	private function agent( array $overrides = array() ) {
		return array_merge( array(
			'name'              => 'maintainer',
			'role'              => 'You keep the site healthy.',
			'allowed_abilities' => array( 'diagnostic/*' ),
			'denied_abilities'  => array(),
			'assigned_skills'   => array(),
			'approval_policy'   => 'ask-on-write',
		), $overrides );
	}

	private function ctx( FakeProvider $provider, array $opts = array() ) {
		return new TurnContext( $provider, array_merge( array(
			'sink'        => $this->sink,
			'known_slugs' => array_keys( wp_get_abilities() ),
			'session_id'  => 'ses_test_1',
		), $opts ) );
	}

	// ── happy path ────────────────────────────────────────────────────────────────

	public function test_happy_path_read_executes_through_registry_then_completes() {
		$this->register_read( 'diagnostic/site-overview', 'diagnostic', array( 'health' => 'green' ) );

		$provider = new FakeProvider( array(
			new ProviderResult( 'Checking the site.', array( new ToolCall( 'diagnostic/site-overview' ) ) ),
			new ProviderResult( 'The site is healthy.' ), // final
		) );

		$result = ( new TurnEngine() )->run( $this->agent(), 'Check site health', $this->ctx( $provider ) );

		$this->assertSame( TurnResult::COMPLETED, $result->outcome );
		$this->assertSame( 'The site is healthy.', $result->final_text );
		$this->assertSame( array( 'diagnostic/site-overview' ), $result->executed );
		$this->assertSame( array(), $result->denials );
		// Inside door: the kernel listener captured the registry execute.
		$activity = $this->sink->activity();
		$this->assertCount( 1, $activity );
		$this->assertSame( 'diagnostic/site-overview', $activity[0]['ability_name'] );
		$this->assertSame( 'success', $activity[0]['status'] );
	}

	// ── denial: out of scope ───────────────────────────────────────────────────────

	public function test_out_of_scope_call_is_denied_and_never_executed() {
		$this->register_read( 'diagnostic/site-overview', 'diagnostic' );
		$this->register_read( 'users/list', 'users' ); // exists, but NOT in scope.

		$provider = new FakeProvider( array(
			new ProviderResult( 'Listing users.', array( new ToolCall( 'users/list' ) ) ),
			new ProviderResult( 'Done.' ),
		) );

		$result = ( new TurnEngine() )->run( $this->agent(), 'List users', $this->ctx( $provider ) );

		$this->assertSame( array(), $result->executed, 'Out-of-scope call must not execute.' );
		$this->assertCount( 1, $result->denials );
		$this->assertSame( 'users/list', $result->denials[0]['ability'] );
		$this->assertSame( 'out_of_scope', $result->denials[0]['reason'] );
		// And the inside door saw NOTHING — it was never dispatched to the registry.
		$this->assertCount( 0, $this->sink->activity() );
	}

	// ── denial: 7b approval posture (writes defer => resumable pause) ────────────────

	public function test_in_scope_write_defers_and_pauses_under_ask_on_write_policy() {
		$this->register_write( 'content/update', 'content' );

		$agent    = $this->agent( array( 'allowed_abilities' => array( 'content/*' ) ) );
		$provider = new FakeProvider( array(
			new ProviderResult( 'Updating content.', array( new ToolCall( 'content/update', array( 'id' => 5 ) ) ) ),
			new ProviderResult( 'Stopped.' ),
		) );

		$result = ( new TurnEngine() )->run( $agent, 'Edit a post', $this->ctx( $provider ) );

		// A write under ask-on-write DEFERs => the run is a RESUMABLE PAUSE.
		$this->assertSame( TurnResult::PAUSED, $result->outcome );
		$this->assertSame( array(), $result->executed, 'A deferred write must not execute.' );
		$this->assertCount( 1, $result->denials );
		$this->assertSame( 'policy_deferred', $result->denials[0]['reason'] );
		$this->assertCount( 0, $this->sink->activity(), 'Deferred write never reaches the registry.' );

		// The pending action is recorded for resume.
		$this->assertIsArray( $result->pending );
		$this->assertSame( 'content/update', $result->pending['ability'] );
		$this->assertSame( array( 'id' => 5 ), $result->pending['args'] );
		$this->assertSame( 'policy_deferred', $result->pending['reason'] );
	}

	public function test_in_scope_read_passes_the_approval_gate() {
		$this->register_read( 'content/list', 'content' );

		$agent    = $this->agent( array( 'allowed_abilities' => array( 'content/*' ) ) );
		$provider = new FakeProvider( array(
			new ProviderResult( 'Listing.', array( new ToolCall( 'content/list' ) ) ),
			new ProviderResult( 'Listed.' ),
		) );

		$result = ( new TurnEngine() )->run( $agent, 'List posts', $this->ctx( $provider ) );

		$this->assertSame( array( 'content/list' ), $result->executed );
		$this->assertSame( array(), $result->denials );
	}

	// ── unknown ability ──────────────────────────────────────────────────────────

	public function test_in_scope_but_unknown_ability_is_denied() {
		// The agent grants a literal slug; resolve_scope flags it unknown, so it is
		// not in the resolved set at all => out_of_scope (the registry never has it).
		$agent = $this->agent( array( 'allowed_abilities' => array( 'diagnostic/ghost' ) ) );
		// No diagnostic/ghost registered.

		$provider = new FakeProvider( array(
			new ProviderResult( 'Calling ghost.', array( new ToolCall( 'diagnostic/ghost' ) ) ),
			new ProviderResult( 'Done.' ),
		) );

		$result = ( new TurnEngine() )->run( $agent, 'Do the thing', $this->ctx( $provider ) );

		$this->assertSame( array(), $result->executed );
		$this->assertCount( 1, $result->denials );
		$this->assertSame( 'out_of_scope', $result->denials[0]['reason'] );
	}

	public function test_unknown_ability_inside_scope_path_reports_unknown_ability() {
		// Force the rarer branch: a slug IS in the resolved scope (granted via a
		// wildcard that matched it at resolve time) but wp_get_ability returns null.
		// We simulate by granting a wildcard, registering the ability, resolving,
		// THEN unregistering it before the call — the resolved scope still lists it.
		$this->register_read( 'diagnostic/site-overview', 'diagnostic' );
		$agent       = $this->agent( array( 'allowed_abilities' => array( 'diagnostic/site-overview' ) ) );
		$known_slugs = array_keys( wp_get_abilities() );

		// Now remove it from the registry so the live lookup fails mid-run.
		global $_wp_registered_abilities;
		unset( $_wp_registered_abilities['diagnostic/site-overview'] );

		$provider = new FakeProvider( array(
			new ProviderResult( 'Calling.', array( new ToolCall( 'diagnostic/site-overview' ) ) ),
			new ProviderResult( 'Done.' ),
		) );
		$ctx = $this->ctx( $provider, array( 'known_slugs' => $known_slugs ) );

		$result = ( new TurnEngine() )->run( $agent, 'x', $ctx );

		$this->assertSame( array(), $result->executed );
		$this->assertSame( 'unknown_ability', $result->denials[0]['reason'] );
	}

	// ── max_turns cap ────────────────────────────────────────────────────────────

	public function test_max_turns_cap_stops_a_never_completing_model() {
		$this->register_read( 'diagnostic/site-overview', 'diagnostic' );

		// A provider that requests a tool EVERY turn and never gives a final answer.
		$forever = array();
		for ( $i = 0; $i < 20; $i++ ) {
			$forever[] = new ProviderResult( 'again', array( new ToolCall( 'diagnostic/site-overview' ) ) );
		}
		$provider = new FakeProvider( $forever );

		$ctx    = $this->ctx( $provider, array( 'budget' => new TurnCapMeter( 3 ) ) );
		$result = ( new TurnEngine() )->run( $this->agent(), 'loop forever', $ctx );

		$this->assertSame( TurnResult::MAX_TURNS, $result->outcome );
		$this->assertCount( 3, $result->turns, 'Exactly the cap number of turns ran.' );
		$this->assertCount( 3, $result->executed, 'The read executed once per capped turn.' );
	}

	// ── throwing tool (issue #20 F2): recorded, not a silent run-killer ─────────────

	public function test_throwing_tool_is_recorded_and_the_run_persists_trace_and_transcript() {
		$store = $this->fake_transcript_store();
		$this->register_throwing_read( 'diagnostic/site-overview', 'diagnostic', 'boom inside the tool' );

		// The model calls the throwing read, then (told why) gives a final answer.
		$provider = new FakeProvider( array(
			new ProviderResult( 'Checking.', array( new ToolCall( 'diagnostic/site-overview' ) ) ),
			new ProviderResult( 'I could not run the check.' ),
		) );
		$ctx    = $this->ctx( $provider, array( 'transcripts' => $store ) );
		$result = ( new TurnEngine() )->run( $this->agent(), 'Check site health', $ctx );

		// The loop ended cleanly — a thrown tool is NOT a fatal that aborts run().
		$this->assertSame( TurnResult::COMPLETED, $result->outcome );
		$this->assertSame( 'I could not run the check.', $result->final_text );
		$this->assertSame( array(), $result->executed, 'A thrown tool did not execute.' );

		// The failure is recorded as a typed execution_error denial, with the message.
		$this->assertCount( 1, $result->denials );
		$this->assertSame( 'diagnostic/site-overview', $result->denials[0]['ability'] );
		$this->assertSame( 'execution_error', $result->denials[0]['reason'] );
		$this->assertSame( 'boom inside the tool', $result->denials[0]['detail'] );

		// The trace was flushed (turns recorded) and the transcript persisted with
		// the failure — observability survives a throwing tool.
		$this->assertCount( 2, $result->turns );
		$this->assertCount( 1, $store->persisted );
		$persisted_turn = $store->persisted[0]['turns'][0];
		$this->assertSame( 'execution_error', $persisted_turn['denials'][0]['reason'] );
		$this->assertSame( 'boom inside the tool', $persisted_turn['denials'][0]['detail'] );
	}

	// ── provider unavailable ───────────────────────────────────────────────────────

	public function test_provider_unavailable_degrades_to_typed_error_no_turns() {
		$provider = new FakeProvider( array(), false ); // is_available() === false

		$result = ( new TurnEngine() )->run( $this->agent(), 'anything', $this->ctx( $provider ) );

		$this->assertSame( TurnResult::PROVIDER_UNAVAILABLE, $result->outcome );
		$this->assertTrue( $result->is_error() );
		$this->assertSame( 'mycelium_ai_client_unavailable', $result->error->get_error_code() );
		$this->assertCount( 0, $result->turns, 'No turn runs when the provider is unavailable.' );
	}

	public function test_provider_error_mid_run_ends_with_error_outcome() {
		$provider = new FakeProvider( array(
			ProviderResult::from_error( 'mycelium_ai_client_error', 'boom', array( 'status' => 502 ) ),
		) );

		$result = ( new TurnEngine() )->run( $this->agent(), 'x', $this->ctx( $provider ) );

		$this->assertSame( TurnResult::ERROR, $result->outcome );
		$this->assertSame( 'mycelium_ai_client_error', $result->error->get_error_code() );
	}

	// ── skill injection + memory context ────────────────────────────────────────────

	public function test_assigned_skill_body_is_injected_into_system_prompt() {
		$GLOBALS['wpdb'] = $this->wpdb_with_skill( 'health-check', "Run the health check procedure." );
		$this->register_read( 'diagnostic/site-overview', 'diagnostic' );

		$agent    = $this->agent( array( 'assigned_skills' => array( 'health-check' ) ) );
		$provider = new FakeProvider( array( new ProviderResult( 'done' ) ) );

		( new TurnEngine() )->run( $agent, 'Check', $this->ctx( $provider ) );

		$this->assertNotEmpty( $provider->seen );
		$system = $provider->seen[0]->system;
		$this->assertStringContainsString( '# Skills', $system );
		$this->assertStringContainsString( 'Run the health check procedure.', $system );
		$this->assertStringContainsString( '# Role', $system );
	}

	public function test_memory_context_is_assembled_into_system_prompt() {
		$provider = new FakeProvider( array( new ProviderResult( 'done' ) ) );
		$ctx      = $this->ctx( $provider, array(
			'memory_context' => array(
				'observations' => array( array( 'title' => 'cron lagging' ) ),
				'site_state'   => 'WordPress 7.0, theme astra-child.',
			),
		) );

		( new TurnEngine() )->run( $this->agent(), 'Check', $ctx );

		$system = $provider->seen[0]->system;
		$this->assertStringContainsString( '# Memory context', $system );
		$this->assertStringContainsString( 'cron lagging', $system );
		$this->assertStringContainsString( 'astra-child', $system );
	}

	public function test_offered_scope_is_only_the_resolved_scope() {
		$this->register_read( 'diagnostic/site-overview', 'diagnostic' );
		$this->register_read( 'users/list', 'users' );

		$provider = new FakeProvider( array( new ProviderResult( 'done' ) ) );
		( new TurnEngine() )->run( $this->agent(), 'x', $this->ctx( $provider ) );

		$offered = $provider->seen[0]->allowed_abilities;
		$this->assertContains( 'diagnostic/site-overview', $offered );
		$this->assertNotContains( 'users/list', $offered, 'Out-of-scope abilities are never offered.' );
	}

	// ── F1: frontend-surface scope hardening (issue #24) ────────────────────────────

	/**
	 * Positive control (FAILS on pre-fix code): a FRONTEND-surface agent with a
	 * destructive slug AND a write slug wrongly in its authored allow-list — the
	 * engine's OFFERED scope must contain ZERO destructive/write abilities. This
	 * proves the PRODUCTION resolve path strips them (VisitorScope::harden wired
	 * into TurnEngine), not just a test helper. Before the wiring, Agent::resolve_scope
	 * would carry the destructive + write slugs straight into the offered scope.
	 */
	public function test_frontend_agent_offered_scope_is_structurally_stripped_of_destructive_and_write() {
		$this->register_read( 'content/get', 'content' );
		$this->register_read( 'knowledge/list', 'knowledge' );
		$this->register_write( 'content/update', 'content' );          // write: readonly=false, destructive=false
		$this->register_delete( 'content/delete', 'content' );         // destructive=true

		// A frontend agent whose allow-list WRONGLY includes a destructive + a write.
		$agent = $this->agent( array(
			'surfaces'          => array( 'frontend' ),
			'approval_policy'   => 'read-only',
			'allowed_abilities' => array( 'content/get', 'knowledge/list', 'content/update', 'content/delete' ),
		) );

		$provider = new FakeProvider( array( new ProviderResult( 'done' ) ) );
		( new TurnEngine() )->run( $agent, 'x', $this->ctx( $provider ) );

		$offered = $provider->seen[0]->allowed_abilities;
		// Provably-read survives.
		$this->assertContains( 'content/get', $offered );
		$this->assertContains( 'knowledge/list', $offered );
		// Destructive + write are STRUCTURALLY stripped from the OFFERED set — the
		// model is never even shown them (defence-in-depth atop the read-only deny).
		$this->assertNotContains( 'content/delete', $offered, 'A destructive slug must never be offered to a frontend agent.' );
		$this->assertNotContains( 'content/update', $offered, 'A write slug must never be offered to a frontend agent.' );
	}

	/**
	 * The non-frontend path is UNAFFECTED: harden() applies only to frontend agents.
	 * An admin/mcp agent (no `frontend` surface) keeps its full authored scope —
	 * including a write the operator legitimately granted (the approval gate, not the
	 * scope filter, governs writes off the frontend).
	 */
	public function test_non_frontend_agent_scope_is_not_hardened() {
		$this->register_read( 'content/get', 'content' );
		$this->register_write( 'content/update', 'content' );

		$agent = $this->agent( array(
			'surfaces'          => array( 'admin' ),
			'approval_policy'   => 'auto',
			'allowed_abilities' => array( 'content/get', 'content/update' ),
		) );

		$provider = new FakeProvider( array( new ProviderResult( 'done' ) ) );
		( new TurnEngine() )->run( $agent, 'x', $this->ctx( $provider ) );

		$offered = $provider->seen[0]->allowed_abilities;
		$this->assertContains( 'content/get', $offered );
		$this->assertContains( 'content/update', $offered, 'A non-frontend agent keeps its authored write scope (harden is frontend-only).' );
	}

	/**
	 * An agent with NO surfaces key at all is treated as non-frontend (untouched) —
	 * the bundled admin/mcp modes that predate the surfaces field must not regress.
	 */
	public function test_agent_without_surfaces_key_is_not_hardened() {
		$this->register_read( 'content/get', 'content' );
		$this->register_write( 'content/update', 'content' );

		$agent = $this->agent( array(
			'approval_policy'   => 'auto',
			'allowed_abilities' => array( 'content/get', 'content/update' ),
		) );
		unset( $agent['surfaces'] );

		$provider = new FakeProvider( array( new ProviderResult( 'done' ) ) );
		( new TurnEngine() )->run( $agent, 'x', $this->ctx( $provider ) );

		$offered = $provider->seen[0]->allowed_abilities;
		$this->assertContains( 'content/update', $offered, 'No surfaces key => non-frontend => unhardened.' );
	}

	// ── transcript persistence + linkage ─────────────────────────────────────────

	public function test_transcript_is_persisted_with_outcome_and_linkage() {
		$store = $this->fake_transcript_store();
		$this->register_read( 'diagnostic/site-overview', 'diagnostic' );

		$provider = new FakeProvider( array(
			new ProviderResult( 'checking', array( new ToolCall( 'diagnostic/site-overview' ) ) ),
			new ProviderResult( 'healthy' ),
		) );
		$ctx = $this->ctx( $provider, array( 'transcripts' => $store ) );

		$result = ( new TurnEngine() )->run( $this->agent(), 'Check site health', $ctx );

		$this->assertNotNull( $result->transcript_id );
		$this->assertCount( 1, $store->persisted );
		$run = $store->persisted[0];
		$this->assertSame( 'maintainer', $run['agent_slug'] );
		$this->assertSame( 'Check site health', $run['objective'] );
		$this->assertSame( TurnResult::COMPLETED, $run['outcome'] );
		$this->assertSame( 2, count( $run['turns'] ) );
	}

	public function test_transcript_unavailable_does_not_fail_the_run() {
		// No $wpdb, default TranscriptStore => persist is a no-op; run still completes.
		$provider = new FakeProvider( array( new ProviderResult( 'done' ) ) );
		$ctx      = $this->ctx( $provider, array( 'transcripts' => new TranscriptStore() ) );

		$result = ( new TurnEngine() )->run( $this->agent(), 'x', $ctx );

		$this->assertSame( TurnResult::COMPLETED, $result->outcome );
		$this->assertNull( $result->transcript_id );
	}

	// ── doubles ──────────────────────────────────────────────────────────────────

	/** A TranscriptSink double that records the run instead of writing a doc. */
	private function fake_transcript_store() {
		return new class implements \WickedEvolutions\Mycelium\Loop\TranscriptSink {
			public $persisted = array();
			public function available() {
				return true;
			}
			public function persist( array $run ) {
				$this->persisted[] = $run;
				return (object) array( 'id' => 4242 );
			}
		};
	}

	/** A minimal $wpdb double serving one skill document via find_by_slug. */
	private function wpdb_with_skill( $slug, $body ) {
		return new class( $slug, $body ) {
			public $prefix = 'wp_';
			private $slug;
			private $body;
			public function __construct( $slug, $body ) {
				$this->slug = $slug;
				$this->body = $body;
			}
			public function prepare( $query, ...$args ) {
				return $query;
			}
			public function get_row( $query ) {
				// find_by_slug('skill', $slug) — return a full skill row (decode()
				// reads version/locked/author_id/parent_id, so include them).
				return (object) array(
					'id'        => 7,
					'slug'      => $this->slug,
					'doc_type'  => 'skill',
					'title'     => 'Health Check',
					'content'   => $this->body,
					'excerpt'   => '',
					'status'    => 'active',
					'source'    => 'seed',
					'version'   => 1,
					'locked'    => 1,
					'metadata'  => '{}',
					'author_id' => 0,
					'parent_id' => null,
				);
			}
			public function get_var( $query ) {
				return 0;
			}
			public function get_col( $query ) {
				return array();
			}
		};
	}
}
