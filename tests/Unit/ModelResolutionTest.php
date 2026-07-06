<?php
/**
 * Unit Tests — Loop model resolution + provider-error surfacing (Stage A1).
 *
 * The A1 acceptance gate, driven against the FakeProvider + the REAL kernel
 * Registrar (so the loop is exercised end-to-end, no network, no WordPress 7.0):
 *
 *   - Model resolution order (never a silent auto-select):
 *       · a per-agent `model` reaches the provider on the PromptSpec (the value the
 *         WpAiClientProvider forwards to using_model_preference());
 *       · with no per-agent model, the GLOBAL default-model setting reaches it;
 *       · a per-agent model OVERRIDES the global default;
 *       · with NEITHER, the run errors with mycelium_no_model_selected and NO model
 *         call is attempted (the provider's generate() is never reached).
 *   - A provider error round-trips its code + message (and status) into the turn
 *     trace — the metadata the engine dropped before A1.
 *   - The no-model error surfaces through the trace exactly like a provider error.
 *
 * @package WickedEvolutions\Mycelium\Tests\Unit
 */

use PHPUnit\Framework\TestCase;
use WickedEvolutions\Mycelium\Core\Registrar;
use WickedEvolutions\Mycelium\Observability\MemorySink;
use WickedEvolutions\Mycelium\Loop\TurnEngine;
use WickedEvolutions\Mycelium\Loop\TurnContext;
use WickedEvolutions\Mycelium\Loop\TurnResult;
use WickedEvolutions\Mycelium\Loop\FakeProvider;
use WickedEvolutions\Mycelium\Loop\ProviderResult;
use WickedEvolutions\Mycelium\Loop\ToolCall;
use WickedEvolutions\Mycelium\Settings\ModelSettings;

class ModelResolutionTest extends TestCase {

	/** @var MemorySink */
	private $sink;

	protected function setUp(): void {
		global $_wp_registered_abilities, $_wp_test_action_callbacks, $_wp_options_store;
		$_wp_registered_abilities  = array();
		$_wp_test_action_callbacks = array();
		$_wp_options_store         = array(); // start with NO global default model.
		unset( $GLOBALS['wpdb'], $GLOBALS['_test_current_user_id'] );

		$this->sink = new MemorySink();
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
			'session_id'  => 'ses_model_1',
		), $opts ) );
	}

	// ── A2 trace additions: usage + resolved_model on the turn record ─────────────

	public function test_turn_record_carries_usage_and_resolved_model_when_provider_surfaces_them() {
		$this->register_read( 'diagnostic/site-overview', 'diagnostic' );
		ModelSettings::set_default_model( 'global/default-model' );

		$usage    = array( 'prompt_tokens' => 10, 'completion_tokens' => 5, 'total_tokens' => 15 );
		$provider = new FakeProvider( array( new ProviderResult( 'done', array(), null, $usage ) ) );

		$result = ( new TurnEngine() )->run( $this->agent(), 'Check', $this->ctx( $provider ) );

		$this->assertSame( TurnResult::COMPLETED, $result->outcome );
		$this->assertCount( 1, $result->turns );
		$turn = $result->turns[0];
		$this->assertSame( $usage, $turn['usage'], 'provider-surfaced token usage lands in the trace record (A2 acceptance: real usage in the transcript).' );
		$this->assertSame( 'global/default-model', $turn['resolved_model'], 'the engine-resolved model is recorded — the transcript shows the model that served the turn.' );
	}

	public function test_turn_record_omits_usage_when_provider_surfaces_none() {
		$this->register_read( 'diagnostic/site-overview', 'diagnostic' );
		ModelSettings::set_default_model( 'global/default-model' );

		$provider = new FakeProvider( array( new ProviderResult( 'done' ) ) );
		$result   = ( new TurnEngine() )->run( $this->agent(), 'Check', $this->ctx( $provider ) );

		$this->assertCount( 1, $result->turns );
		$this->assertArrayNotHasKey( 'usage', $result->turns[0], 'no fabricated usage: the key is absent when the provider surfaced none.' );
	}

	// ── resolution order ───────────────────────────────────────────────────────────

	public function test_per_agent_model_reaches_the_provider_on_the_prompt_spec() {
		$this->register_read( 'diagnostic/site-overview', 'diagnostic' );
		ModelSettings::set_default_model( 'global/default-model' );

		$agent    = $this->agent( array( 'model' => 'agent/preferred-model' ) );
		$provider = new FakeProvider( array( new ProviderResult( 'done' ) ) );

		$result = ( new TurnEngine() )->run( $agent, 'Check', $this->ctx( $provider ) );

		$this->assertSame( TurnResult::COMPLETED, $result->outcome );
		$this->assertNotEmpty( $provider->seen );
		// The per-agent model OVERRIDES the global default — this is the exact string
		// the WpAiClientProvider forwards to using_model_preference().
		$this->assertSame( 'agent/preferred-model', $provider->seen[0]->model );
	}

	public function test_global_default_model_reaches_the_provider_when_agent_has_none() {
		$this->register_read( 'diagnostic/site-overview', 'diagnostic' );
		ModelSettings::set_default_model( 'global/default-model' );

		$provider = new FakeProvider( array( new ProviderResult( 'done' ) ) );

		$result = ( new TurnEngine() )->run( $this->agent(), 'Check', $this->ctx( $provider ) );

		$this->assertSame( TurnResult::COMPLETED, $result->outcome );
		$this->assertSame( 'global/default-model', $provider->seen[0]->model );
	}

	public function test_empty_per_agent_model_falls_through_to_the_global_default() {
		$this->register_read( 'diagnostic/site-overview', 'diagnostic' );
		ModelSettings::set_default_model( 'global/default-model' );

		// A present-but-empty per-agent model is treated as absent (falls through).
		$agent    = $this->agent( array( 'model' => '' ) );
		$provider = new FakeProvider( array( new ProviderResult( 'done' ) ) );

		( new TurnEngine() )->run( $agent, 'Check', $this->ctx( $provider ) );

		$this->assertSame( 'global/default-model', $provider->seen[0]->model );
	}

	// ── no model configured: hard error, NO model call ──────────────────────────────

	public function test_no_model_anywhere_errors_and_no_model_call_is_attempted() {
		$this->register_read( 'diagnostic/site-overview', 'diagnostic' );
		// No per-agent model, and the option store has NO global default (setUp).

		$provider = new FakeProvider( array( new ProviderResult( 'should never be reached' ) ) );

		$result = ( new TurnEngine() )->run( $this->agent(), 'Check', $this->ctx( $provider ) );

		$this->assertSame( TurnResult::ERROR, $result->outcome );
		$this->assertTrue( $result->is_error() );
		$this->assertSame( 'mycelium_no_model_selected', $result->error->get_error_code() );
		// NO model call was attempted — the provider's generate() was never reached.
		$this->assertCount( 0, $provider->seen, 'No model call may be attempted when no model is configured.' );
	}

	public function test_no_model_error_surfaces_through_the_turn_trace() {
		$provider = new FakeProvider( array( new ProviderResult( 'unreached' ) ) );

		$result = ( new TurnEngine() )->run( $this->agent(), 'x', $this->ctx( $provider ) );

		// The error is recorded as a turn (like any provider error), carrying its
		// code + message (and status from the error data).
		$this->assertCount( 1, $result->turns );
		$turn = $result->turns[0];
		$this->assertSame( 'mycelium_no_model_selected', $turn['error_code'] );
		$this->assertStringContainsString( 'model', strtolower( $turn['error_message'] ) );
		$this->assertSame( 409, $turn['status'] );
	}

	// ── provider error round-trips code + message into the trace ────────────────────

	public function test_provider_error_round_trips_code_and_message_into_the_turn_trace() {
		ModelSettings::set_default_model( 'global/default-model' );

		$provider = new FakeProvider( array(
			ProviderResult::from_error(
				'mycelium_ai_client_error',
				'the upstream model call failed',
				array( 'status' => 502 )
			),
		) );

		$result = ( new TurnEngine() )->run( $this->agent(), 'x', $this->ctx( $provider ) );

		$this->assertSame( TurnResult::ERROR, $result->outcome );
		// The engine dropped these before A1; now they ride the trace.
		$this->assertCount( 1, $result->turns );
		$turn = $result->turns[0];
		$this->assertSame( 'mycelium_ai_client_error', $turn['error_code'] );
		$this->assertSame( 'the upstream model call failed', $turn['error_message'] );
		$this->assertSame( 502, $turn['status'] );
		// The turn text stays '' — only ADDITIVE keys were added to the record.
		$this->assertSame( '', $turn['text'] );
	}

	public function test_provider_error_without_status_omits_the_status_key() {
		ModelSettings::set_default_model( 'global/default-model' );

		$provider = new FakeProvider( array(
			ProviderResult::from_error( 'mycelium_ai_client_empty', 'no readable result', array() ),
		) );

		$result = ( new TurnEngine() )->run( $this->agent(), 'x', $this->ctx( $provider ) );

		$turn = $result->turns[0];
		$this->assertSame( 'mycelium_ai_client_empty', $turn['error_code'] );
		$this->assertArrayNotHasKey( 'status', $turn, 'status is only recorded when the error data carries it.' );
	}

	// ── a resolved model does not disturb a tool-calling run ────────────────────────

	public function test_resolved_model_is_carried_on_every_turn_of_a_multi_turn_run() {
		$this->register_read( 'diagnostic/site-overview', 'diagnostic', array( 'health' => 'green' ) );
		ModelSettings::set_default_model( 'global/default-model' );

		$agent    = $this->agent( array( 'model' => 'agent/preferred-model' ) );
		$provider = new FakeProvider( array(
			new ProviderResult( 'checking', array( new ToolCall( 'diagnostic/site-overview' ) ) ),
			new ProviderResult( 'healthy' ),
		) );

		( new TurnEngine() )->run( $agent, 'Check', $this->ctx( $provider ) );

		$this->assertCount( 2, $provider->seen );
		$this->assertSame( 'agent/preferred-model', $provider->seen[0]->model );
		$this->assertSame( 'agent/preferred-model', $provider->seen[1]->model );
	}
}
