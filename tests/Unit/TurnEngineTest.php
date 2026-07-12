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
use WickedEvolutions\Mycelium\Loop\CostBudgetMeter;
use WickedEvolutions\Mycelium\Loop\TranscriptStore;
use WickedEvolutions\Mycelium\Loop\ConsentGate;
use WickedEvolutions\Mycelium\Loop\RecentWindowConversationCompactor;
use WickedEvolutions\Mycelium\Observability\Sink;

class TurnEngineTest extends TestCase {

	/** @var MemorySink */
	private $sink;

	protected function setUp(): void {
		global $_wp_registered_abilities, $_wp_test_action_callbacks;
		$_wp_registered_abilities  = array();
		$_wp_test_action_callbacks = array();
		unset( $GLOBALS['wpdb'], $GLOBALS['_test_current_user_id'], $GLOBALS['_test_user_caps'] );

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

	private function register_meta_dispatcher( &$outer_calls ) {
		wp_register_ability( 'mcp-adapter/execute-ability', array(
			'label'            => 'Execute Ability',
			'description'      => 'Dispatcher wrapper.',
			'category'         => 'mcp-adapter',
			'input_schema'     => array(
				'type'       => 'object',
				'required'   => array( 'ability_name', 'parameters' ),
				'properties' => array(
					'ability_name' => array( 'type' => 'string' ),
					'parameters'   => array( 'type' => 'object' ),
				),
			),
			'execute_callback' => static function ( $input = null ) use ( &$outer_calls ) {
				++$outer_calls;
				$input   = is_array( $input ) ? $input : array();
				$ability = wp_get_ability( (string) ( $input['ability_name'] ?? '' ) );
				if ( ! $ability ) {
					return array( 'success' => false );
				}
				return array(
					'success' => true,
					'data'    => $ability->execute( isset( $input['parameters'] ) && is_array( $input['parameters'] ) ? $input['parameters'] : array() ),
				);
			},
			'meta'             => array(
				'annotations' => array(
					'readonly'    => false,
					'destructive' => true,
					'idempotent'  => false,
					'permission'  => 'read',
				),
			),
		) );
	}

	private function register_ability_call_dispatcher( &$outer_calls ) {
		wp_register_ability( 'mycelium/abilities-call', array(
			'label'            => 'Call Ability',
			'description'      => 'Dispatcher wrapper.',
			'category'         => 'abilities',
			'input_schema'     => array(
				'type'       => 'object',
				'required'   => array( 'ability_name' ),
				'properties' => array(
					'ability_name' => array( 'type' => 'string' ),
					'parameters'   => array( 'type' => 'object' ),
				),
			),
			'execute_callback' => static function ( $input = null ) use ( &$outer_calls ) {
				++$outer_calls;
				$input   = is_array( $input ) ? $input : array();
				$ability = wp_get_ability( (string) ( $input['ability_name'] ?? '' ) );
				if ( ! $ability ) {
					return array( 'success' => false );
				}
				return array(
					'success' => true,
					'data'    => $ability->execute( isset( $input['parameters'] ) && is_array( $input['parameters'] ) ? $input['parameters'] : array() ),
				);
			},
			'meta'             => array(
				'annotations' => array(
					'readonly'    => false,
					'destructive' => false,
					'idempotent'  => true,
					'permission'  => 'write',
				),
			),
		) );
	}

	private function register_batch_dispatcher( &$outer_calls ) {
		wp_register_ability( 'mcp-adapter/batch-execute', array(
			'label'            => 'Batch Execute Tools',
			'description'      => 'Batch dispatcher wrapper.',
			'category'         => 'mcp-adapter',
			'input_schema'     => array(
				'type'       => 'object',
				'required'   => array( 'requests' ),
				'properties' => array(
					'requests' => array(
						'type'  => 'array',
						'items' => array(
							'type'       => 'object',
							'properties' => array(
								'name'      => array( 'type' => 'string' ),
								'arguments' => array( 'type' => 'object' ),
							),
						),
					),
				),
			),
			'execute_callback' => static function ( $input = null ) use ( &$outer_calls ) {
				++$outer_calls;
				return array( 'results' => array() );
			},
			'meta'             => array(
				'annotations' => array(
					'readonly'    => false,
					'destructive' => true,
					'idempotent'  => false,
					'permission'  => 'read',
				),
			),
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

	private function register_permission_probe( $name, callable $permission_callback, &$execution_count ) {
		wp_register_ability( $name, array(
			'label'               => 'Permission probe',
			'description'         => 'A read ability used to exercise permission failures.',
			'category'            => 'diagnostic',
			'execute_callback'    => static function () use ( &$execution_count ) {
				++$execution_count;
				return array( 'ok' => true );
			},
			'permission_callback' => $permission_callback,
			'meta'                => array(
				'annotations' => array(
					'readonly'    => true,
					'destructive' => false,
					'idempotent'  => true,
					'permission'  => 'read',
				),
			),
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

	public function test_unauthorized_wordpress_user_cannot_execute_registered_ability() {
		$execution_count                    = 0;
		$GLOBALS['_test_current_user_id']   = 0;
		$GLOBALS['_test_user_caps']         = array();
		( new Registrar( 'diagnostic', 'diagnostic' ) )->read( 'diagnostic/site-overview', array(
			'label'       => 'T',
			'description' => 'A capability-protected read ability.',
			'callback'    => static function () use ( &$execution_count ) {
				++$execution_count;
				return array( 'health' => 'green' );
			},
		) );

		$provider = new FakeProvider( array(
			new ProviderResult( 'Checking.', array( new ToolCall( 'diagnostic/site-overview' ) ) ),
			new ProviderResult( 'Permission denied.' ),
		) );

		$result = ( new TurnEngine() )->run( $this->agent(), 'Check site health', $this->ctx( $provider ) );

		$this->assertSame( 0, $execution_count, 'The execute callback must not run when WordPress denies permission.' );
		$this->assertSame( array(), $result->executed );
		$this->assertCount( 1, $result->denials );
		$this->assertSame( 'permission_denied', $result->denials[0]['reason'] );
		$this->assertSame( 'mycelium_ability_permission_denied', $result->denials[0]['error_code'] );
		$this->assertCount( 0, $this->sink->activity(), 'Denied calls must not reach the registry execute path.' );
	}

	public function test_authorized_wordpress_user_executes_registered_ability() {
		$execution_count                  = 0;
		$GLOBALS['_test_current_user_id'] = 7;
		$GLOBALS['_test_user_caps']       = array( 'manage_options' );
		( new Registrar( 'diagnostic', 'diagnostic' ) )->read( 'diagnostic/site-overview', array(
			'label'       => 'T',
			'description' => 'A capability-protected read ability.',
			'callback'    => static function () use ( &$execution_count ) {
				++$execution_count;
				return array( 'health' => 'green' );
			},
		) );

		$provider = new FakeProvider( array(
			new ProviderResult( 'Checking.', array( new ToolCall( 'diagnostic/site-overview' ) ) ),
			new ProviderResult( 'The site is healthy.' ),
		) );

		$result = ( new TurnEngine() )->run( $this->agent(), 'Check site health', $this->ctx( $provider ) );

		$this->assertSame( 1, $execution_count );
		$this->assertSame( array( 'diagnostic/site-overview' ), $result->executed );
		$this->assertSame( array(), $result->denials );
	}

	public function test_permission_wp_error_fails_closed_without_execution() {
		$execution_count = 0;
		$this->register_permission_probe(
			'diagnostic/permission-error',
			static function () {
				return new \WP_Error( 'private_permission_detail', 'Sensitive permission detail.' );
			},
			$execution_count
		);

		$provider = new FakeProvider( array(
			new ProviderResult( 'Checking.', array( new ToolCall( 'diagnostic/permission-error' ) ) ),
			new ProviderResult( 'Denied.' ),
		) );
		$result   = ( new TurnEngine() )->run( $this->agent(), 'Check permission', $this->ctx( $provider ) );

		$this->assertSame( 0, $execution_count );
		$this->assertSame( 'permission_denied', $result->denials[0]['reason'] );
		$this->assertSame( 'mycelium_ability_permission_denied', $result->denials[0]['error_code'] );
		$this->assertStringNotContainsString( 'Sensitive', $result->denials[0]['detail'] );
	}

	public function test_throwing_permission_callback_fails_closed_without_execution() {
		$execution_count = 0;
		$this->register_permission_probe(
			'diagnostic/permission-throws',
			static function () {
				throw new \RuntimeException( 'Sensitive exception detail.' );
			},
			$execution_count
		);

		$provider = new FakeProvider( array(
			new ProviderResult( 'Checking.', array( new ToolCall( 'diagnostic/permission-throws' ) ) ),
			new ProviderResult( 'Denied.' ),
		) );
		$result   = ( new TurnEngine() )->run( $this->agent(), 'Check permission', $this->ctx( $provider ) );

		$this->assertSame( 0, $execution_count );
		$this->assertSame( 'permission_denied', $result->denials[0]['reason'] );
		$this->assertSame( 'mycelium_ability_permission_denied', $result->denials[0]['error_code'] );
		$this->assertStringNotContainsString( 'Sensitive', $result->denials[0]['detail'] );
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

	public function test_meta_dispatcher_inner_target_must_be_in_agent_scope() {
		$outer_calls = 0;
		$this->register_meta_dispatcher( $outer_calls );
		$this->register_read( 'content/list', 'content', array( 'posts' => array() ) );

		$provider = new FakeProvider( array(
			new ProviderResult( 'Dispatching.', array(
				new ToolCall( 'mcp-adapter/execute-ability', array(
					'ability_name' => 'content/list',
					'parameters'   => array(),
				) ),
			) ),
			new ProviderResult( 'Done.' ),
		) );
		$agent = $this->agent( array(
			'allowed_abilities' => array( 'mcp-adapter/execute-ability' ),
			'approval_policy'   => 'auto',
		) );

		$result = ( new TurnEngine() )->run( $agent, 'Use dispatcher', $this->ctx( $provider ) );

		$this->assertSame( 0, $outer_calls, 'The dispatcher wrapper must not execute when its inner target is out of scope.' );
		$this->assertSame( array(), $result->executed );
		$this->assertSame( 'mcp-adapter/execute-ability', $result->denials[0]['ability'] );
		$this->assertSame( 'content/list', $result->denials[0]['target_ability'] );
		$this->assertSame( 'out_of_scope', $result->denials[0]['reason'] );
		$this->assertCount( 0, $this->sink->activity(), 'Neither wrapper nor inner target may hit the registry.' );
	}

	public function test_mycelium_ability_call_inner_target_must_be_in_agent_scope() {
		$outer_calls = 0;
		$this->register_ability_call_dispatcher( $outer_calls );
		$this->register_read( 'content/list', 'content', array( 'posts' => array() ) );

		$provider = new FakeProvider( array(
			new ProviderResult( 'Dispatching.', array(
				new ToolCall( 'mycelium/abilities-call', array(
					'ability_name' => 'content/list',
					'parameters'   => array(),
				) ),
			) ),
			new ProviderResult( 'Done.' ),
		) );
		$agent = $this->agent( array(
			'allowed_abilities' => array( 'mycelium/abilities-call' ),
			'approval_policy'   => 'auto',
		) );

		$result = ( new TurnEngine() )->run( $agent, 'Use ability-call', $this->ctx( $provider ) );

		$this->assertSame( 0, $outer_calls, 'The ability-call wrapper must not execute when its inner target is out of scope.' );
		$this->assertSame( array(), $result->executed );
		$this->assertSame( 'mycelium/abilities-call', $result->denials[0]['ability'] );
		$this->assertSame( 'content/list', $result->denials[0]['target_ability'] );
		$this->assertSame( 'out_of_scope', $result->denials[0]['reason'] );
		$this->assertCount( 0, $this->sink->activity(), 'Neither wrapper nor inner target may hit the registry.' );
	}

	public function test_batch_meta_dispatcher_guards_every_dash_form_inner_target() {
		$outer_calls = 0;
		$this->register_batch_dispatcher( $outer_calls );
		$this->register_read( 'content/list', 'content', array( 'posts' => array() ) );
		$this->register_read( 'users/list', 'users', array( 'users' => array() ) );

		$provider = new FakeProvider( array(
			new ProviderResult( 'Dispatching batch.', array(
				new ToolCall( 'mcp-adapter/batch-execute', array(
					'requests' => array(
						array( 'name' => 'content-list', 'arguments' => array() ),
						array( 'name' => 'users-list', 'arguments' => array() ),
					),
				) ),
			) ),
			new ProviderResult( 'Done.' ),
		) );
		$agent = $this->agent( array(
			'allowed_abilities' => array( 'mcp-adapter/batch-execute', 'content/list' ),
			'approval_policy'   => 'auto',
		) );

		$result = ( new TurnEngine() )->run( $agent, 'Use batch dispatcher', $this->ctx( $provider ) );

		$this->assertSame( 0, $outer_calls, 'The batch wrapper must not execute when any inner target is out of scope.' );
		$this->assertSame( array(), $result->executed );
		$this->assertSame( 'mcp-adapter/batch-execute', $result->denials[0]['ability'] );
		$this->assertSame( 'users/list', $result->denials[0]['target_ability'] );
		$this->assertSame( 'out_of_scope', $result->denials[0]['reason'] );
		$this->assertCount( 0, $this->sink->activity() );
	}

	public function test_batch_meta_dispatcher_cannot_exceed_the_remaining_tool_budget() {
		$outer_calls = 0;
		$this->register_batch_dispatcher( $outer_calls );
		$this->register_read( 'content/list', 'content' );

		$provider = new FakeProvider( array(
			new ProviderResult( 'Dispatching an oversized batch.', array(
				new ToolCall( 'mcp-adapter/batch-execute', array(
					'requests' => array(
						array( 'name' => 'content-list', 'arguments' => array() ),
						array( 'name' => 'content-list', 'arguments' => array() ),
						array( 'name' => 'content-list', 'arguments' => array() ),
					),
				) ),
			) ),
		) );
		$budget = new CostBudgetMeter( array( 'max_turns' => 5, 'max_tool_calls' => 2 ) );
		$agent  = $this->agent( array(
			'allowed_abilities' => array( 'mcp-adapter/batch-execute', 'content/list' ),
			'approval_policy'   => 'auto',
		) );

		$result = ( new TurnEngine() )->run( $agent, 'Use a bounded batch', $this->ctx( $provider, array( 'budget' => $budget ) ) );

		$this->assertSame( TurnResult::MAX_TOOL_CALLS, $result->outcome );
		$this->assertSame( 0, $outer_calls, 'the atomic batch is rejected before its wrapper executes.' );
		$this->assertSame( 0, $budget->tool_calls(), 'a rejected batch does not claim partially executed calls.' );
		$this->assertSame( array(), $result->executed );
	}

	public function test_batch_meta_dispatcher_counts_each_inner_request_against_the_tool_budget() {
		$outer_calls = 0;
		$this->register_batch_dispatcher( $outer_calls );
		$this->register_read( 'content/list', 'content' );

		$provider = new FakeProvider( array(
			new ProviderResult( 'Dispatching a full batch.', array(
				new ToolCall( 'mcp-adapter/batch-execute', array(
					'requests' => array(
						array( 'name' => 'content-list', 'arguments' => array() ),
						array( 'name' => 'content-list', 'arguments' => array() ),
					),
				) ),
			) ),
		) );
		$budget = new CostBudgetMeter( array( 'max_turns' => 5, 'max_tool_calls' => 2 ) );
		$agent  = $this->agent( array(
			'allowed_abilities' => array( 'mcp-adapter/batch-execute', 'content/list' ),
			'approval_policy'   => 'auto',
		) );

		$result = ( new TurnEngine() )->run( $agent, 'Use the whole batch budget', $this->ctx( $provider, array( 'budget' => $budget ) ) );

		$this->assertSame( TurnResult::MAX_TOOL_CALLS, $result->outcome );
		$this->assertSame( 1, $outer_calls );
		$this->assertSame( 2, $budget->tool_calls() );
		$this->assertSame( array( 'mcp-adapter/batch-execute' ), $result->executed );
	}

	public function test_batch_meta_dispatcher_recursively_guards_nested_execute_ability_target() {
		$batch_calls   = 0;
		$execute_calls = 0;
		$this->register_batch_dispatcher( $batch_calls );
		$this->register_meta_dispatcher( $execute_calls );
		$this->register_delete( 'users/delete', 'users' );

		$provider = new FakeProvider( array(
			new ProviderResult( 'Dispatching nested batch.', array(
				new ToolCall( 'mcp-adapter/batch-execute', array(
					'requests' => array(
						array(
							'name'      => 'mcp-adapter-execute-ability',
							'arguments' => array(
								'ability_name' => 'users/delete',
								'parameters'   => array( 'id' => 7 ),
							),
						),
					),
				) ),
			) ),
			new ProviderResult( 'Done.' ),
		) );
		$agent = $this->agent( array(
			'allowed_abilities' => array( 'mcp-adapter/batch-execute', 'mcp-adapter/execute-ability' ),
			'approval_policy'   => 'auto',
		) );

		$result = ( new TurnEngine() )->run( $agent, 'Use nested batch dispatcher', $this->ctx( $provider ) );

		$this->assertSame( 0, $batch_calls );
		$this->assertSame( 0, $execute_calls );
		$this->assertSame( 'users/delete', $result->denials[0]['target_ability'] );
		$this->assertSame( 'out_of_scope', $result->denials[0]['reason'] );
		$this->assertCount( 0, $this->sink->activity() );
	}

	public function test_execute_meta_dispatcher_recursively_guards_nested_batch_target() {
		$execute_calls = 0;
		$batch_calls   = 0;
		$this->register_meta_dispatcher( $execute_calls );
		$this->register_batch_dispatcher( $batch_calls );
		$this->register_read( 'users/list', 'users', array( 'users' => array() ) );

		$provider = new FakeProvider( array(
			new ProviderResult( 'Dispatching nested execute.', array(
				new ToolCall( 'mcp-adapter/execute-ability', array(
					'ability_name' => 'mcp-adapter/batch-execute',
					'parameters'   => array(
						'requests' => array(
							array( 'name' => 'users-list', 'arguments' => array() ),
						),
					),
				) ),
			) ),
			new ProviderResult( 'Done.' ),
		) );
		$agent = $this->agent( array(
			'allowed_abilities' => array( 'mcp-adapter/execute-ability', 'mcp-adapter/batch-execute' ),
			'approval_policy'   => 'auto',
		) );

		$result = ( new TurnEngine() )->run( $agent, 'Use nested execute dispatcher', $this->ctx( $provider ) );

		$this->assertSame( 0, $execute_calls );
		$this->assertSame( 0, $batch_calls );
		$this->assertSame( 'users/list', $result->denials[0]['target_ability'] );
		$this->assertSame( 'out_of_scope', $result->denials[0]['reason'] );
		$this->assertCount( 0, $this->sink->activity() );
	}

	public function test_meta_dispatcher_nesting_depth_cap_fails_closed() {
		$execute_calls = 0;
		$this->register_meta_dispatcher( $execute_calls );
		$this->register_read( 'content/list', 'content', array( 'posts' => array() ) );

		$args = array(
			'ability_name' => 'content/list',
			'parameters'   => array(),
		);
		for ( $i = 0; $i < 6; $i++ ) {
			$args = array(
				'ability_name' => 'mcp-adapter/execute-ability',
				'parameters'   => $args,
			);
		}

		$provider = new FakeProvider( array(
			new ProviderResult( 'Dispatching too deep.', array(
				new ToolCall( 'mcp-adapter/execute-ability', $args ),
			) ),
			new ProviderResult( 'Done.' ),
		) );
		$agent = $this->agent( array(
			'allowed_abilities' => array( 'mcp-adapter/execute-ability', 'content/list' ),
			'approval_policy'   => 'auto',
		) );

		$result = ( new TurnEngine() )->run( $agent, 'Use deeply nested dispatcher', $this->ctx( $provider ) );

		$this->assertSame( 0, $execute_calls );
		$this->assertSame( 'meta_dispatch_depth_exceeded', $result->denials[0]['reason'] );
		$this->assertSame( 'mcp-adapter/execute-ability', $result->denials[0]['target_ability'] );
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

	public function test_meta_dispatcher_inner_write_uses_inner_approval_pause() {
		$outer_calls = 0;
		$this->register_meta_dispatcher( $outer_calls );
		$this->register_write( 'content/update', 'content' );

		$provider = new FakeProvider( array(
			new ProviderResult( 'Dispatching write.', array(
				new ToolCall( 'mcp-adapter/execute-ability', array(
					'ability_name' => 'content/update',
					'parameters'   => array( 'id' => 5 ),
				) ),
			) ),
			new ProviderResult( 'Done.' ),
		) );
		$agent = $this->agent( array(
			'allowed_abilities' => array( 'mcp-adapter/execute-ability', 'content/update' ),
			'approval_policy'   => 'ask-on-write',
		) );

		$result = ( new TurnEngine() )->run( $agent, 'Use dispatcher for write', $this->ctx( $provider ) );

		$this->assertSame( 0, $outer_calls, 'The wrapper must not execute before the inner write is approved.' );
		$this->assertSame( TurnResult::PAUSED, $result->outcome );
		$this->assertSame( 'mcp-adapter/execute-ability', $result->denials[0]['ability'] );
		$this->assertSame( 'content/update', $result->denials[0]['target_ability'] );
		$this->assertSame( 'policy_deferred', $result->denials[0]['reason'] );
		$this->assertSame( 'content/update', $result->pending['ability'], 'The operator approves the inner action, not the dispatcher wrapper.' );
		$this->assertSame( array( 'id' => 5 ), $result->pending['args'] );
		$this->assertCount( 0, $this->sink->activity() );
	}

	public function test_mycelium_ability_call_inner_write_uses_inner_approval_pause() {
		$outer_calls = 0;
		$this->register_ability_call_dispatcher( $outer_calls );
		$this->register_write( 'content/update', 'content' );

		$provider = new FakeProvider( array(
			new ProviderResult( 'Dispatching write.', array(
				new ToolCall( 'mycelium/abilities-call', array(
					'ability_name' => 'content/update',
					'parameters'   => array( 'id' => 5 ),
				) ),
			) ),
			new ProviderResult( 'Done.' ),
		) );
		$agent = $this->agent( array(
			'allowed_abilities' => array( 'mycelium/abilities-call', 'content/update' ),
			'approval_policy'   => 'ask-on-write',
		) );

		$result = ( new TurnEngine() )->run( $agent, 'Use ability-call for write', $this->ctx( $provider ) );

		$this->assertSame( 0, $outer_calls, 'The wrapper must not execute before the inner write is approved.' );
		$this->assertSame( TurnResult::PAUSED, $result->outcome );
		$this->assertSame( 'mycelium/abilities-call', $result->denials[0]['ability'] );
		$this->assertSame( 'content/update', $result->denials[0]['target_ability'] );
		$this->assertSame( 'policy_deferred', $result->denials[0]['reason'] );
		$this->assertSame( 'content/update', $result->pending['ability'], 'The operator approves the inner action, not the dispatcher wrapper.' );
		$this->assertSame( array( 'id' => 5 ), $result->pending['args'] );
		$this->assertCount( 0, $this->sink->activity() );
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

	public function test_frontend_run_without_memory_consent_does_not_inject_memory_context() {
		$provider = new FakeProvider( array( new ProviderResult( 'visitor answer' ) ) );
		$agent    = $this->agent( array(
			'surfaces'        => array( 'frontend' ),
			'approval_policy' => 'read-only',
		) );

		( new TurnEngine() )->run( $agent, 'Help me', $this->ctx( $provider, array(
			'memory_context' => array(
				'semantic' => array( 'SECRET_NO_CONSENT' ),
			),
		) ) );

		$system = $provider->seen[0]->system;
		$this->assertStringNotContainsString( '# Memory context', $system );
		$this->assertStringNotContainsString( 'SECRET_NO_CONSENT', $system );
	}

	public function test_frontend_run_with_explicit_memory_consent_injects_memory_context() {
		$provider = new FakeProvider( array( new ProviderResult( 'visitor answer' ) ) );
		$agent    = $this->agent( array(
			'surfaces'        => array( 'frontend' ),
			'approval_policy' => 'read-only',
		) );

		( new TurnEngine() )->run( $agent, 'Help me', $this->ctx( $provider, array(
			'interactive_consent' => true,
			'consent_operations'  => array( ConsentGate::USE_MEMORY ),
			'memory_context'      => array(
				'semantic' => array( 'CONSENTED_MEMORY' ),
			),
		) ) );

		$system = $provider->seen[0]->system;
		$this->assertStringContainsString( '# Memory context', $system );
		$this->assertStringContainsString( 'CONSENTED_MEMORY', $system );
	}

	public function test_admin_run_uses_memory_context_without_visitor_consent() {
		$provider = new FakeProvider( array( new ProviderResult( 'operator answer' ) ) );

		( new TurnEngine() )->run( $this->agent( array(
			'surfaces' => array( 'admin', 'frontend' ),
		) ), 'Check memory', $this->ctx( $provider, array(
			'run_surface'    => 'admin',
			'memory_context' => array(
				'semantic' => array( 'ADMIN_MEMORY' ),
			),
		) ) );

		$system = $provider->seen[0]->system;
		$this->assertStringContainsString( '# Memory context', $system );
		$this->assertStringContainsString( 'ADMIN_MEMORY', $system );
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

	// ── C3: visitor consent on transcript persistence ────────────────────────────

	public function test_frontend_run_without_transcript_consent_does_not_persist_transcript() {
		$store = $this->fake_transcript_store();
		$this->register_read( 'content/get', 'content' );

		$agent = $this->agent( array(
			'surfaces'          => array( 'frontend' ),
			'approval_policy'   => 'read-only',
			'allowed_abilities' => array( 'content/get' ),
		) );
		$provider = new FakeProvider( array( new ProviderResult( 'visitor answer' ) ) );

		$result = ( new TurnEngine() )->run( $agent, 'Help me', $this->ctx( $provider, array(
			'transcripts' => $store,
		) ) );

		$this->assertSame( TurnResult::COMPLETED, $result->outcome );
		$this->assertNull( $result->transcript_id );
		$this->assertCount( 0, $store->persisted );
	}

	public function test_frontend_run_with_explicit_transcript_consent_persists_transcript() {
		$store = $this->fake_transcript_store();
		$this->register_read( 'content/get', 'content' );

		$agent = $this->agent( array(
			'surfaces'          => array( 'frontend' ),
			'approval_policy'   => 'read-only',
			'allowed_abilities' => array( 'content/get' ),
		) );
		$provider = new FakeProvider( array( new ProviderResult( 'visitor answer' ) ) );

		$result = ( new TurnEngine() )->run( $agent, 'Help me', $this->ctx( $provider, array(
			'transcripts'          => $store,
			'interactive_consent'  => true,
			'consent_operations'   => array( ConsentGate::STORE_TRANSCRIPT ),
		) ) );

		$this->assertSame( TurnResult::COMPLETED, $result->outcome );
		$this->assertSame( 4242, $result->transcript_id );
		$this->assertCount( 1, $store->persisted );
		$this->assertSame( 'maintainer', $store->persisted[0]['agent_slug'] );
	}

	public function test_frontend_transcript_consent_operation_without_interactive_consent_is_denied() {
		$store = $this->fake_transcript_store();
		$this->register_read( 'content/get', 'content' );

		$agent = $this->agent( array(
			'surfaces'          => array( 'frontend' ),
			'approval_policy'   => 'read-only',
			'allowed_abilities' => array( 'content/get' ),
		) );
		$provider = new FakeProvider( array( new ProviderResult( 'visitor answer' ) ) );

		$result = ( new TurnEngine() )->run( $agent, 'Help me', $this->ctx( $provider, array(
			'transcripts'        => $store,
			'consent_operations' => array( ConsentGate::STORE_TRANSCRIPT ),
		) ) );

		$this->assertSame( TurnResult::COMPLETED, $result->outcome );
		$this->assertNull( $result->transcript_id );
		$this->assertCount( 0, $store->persisted );
	}

	public function test_frontend_interactive_consent_without_store_transcript_is_denied() {
		$store = $this->fake_transcript_store();
		$this->register_read( 'content/get', 'content' );

		$agent = $this->agent( array(
			'surfaces'          => array( 'frontend' ),
			'approval_policy'   => 'read-only',
			'allowed_abilities' => array( 'content/get' ),
		) );
		$provider = new FakeProvider( array( new ProviderResult( 'visitor answer' ) ) );

		$result = ( new TurnEngine() )->run( $agent, 'Help me', $this->ctx( $provider, array(
			'transcripts'          => $store,
			'interactive_consent'  => true,
			'consent_operations'   => array( ConsentGate::ESCALATE_TO_HUMAN ),
		) ) );

		$this->assertSame( TurnResult::COMPLETED, $result->outcome );
		$this->assertNull( $result->transcript_id );
		$this->assertCount( 0, $store->persisted );
	}

	public function test_admin_run_of_multi_surface_agent_persists_without_visitor_consent() {
		$store = $this->fake_transcript_store();
		$this->register_read( 'content/get', 'content' );

		$agent = $this->agent( array(
			'surfaces'          => array( 'admin', 'frontend' ),
			'approval_policy'   => 'auto',
			'allowed_abilities' => array( 'content/get' ),
		) );
		$provider = new FakeProvider( array( new ProviderResult( 'operator answer' ) ) );

		$result = ( new TurnEngine() )->run( $agent, 'Help me', $this->ctx( $provider, array(
			'transcripts'  => $store,
			'run_surface'  => 'admin',
		) ) );

		$this->assertSame( TurnResult::COMPLETED, $result->outcome );
		$this->assertSame( 4242, $result->transcript_id );
		$this->assertCount( 1, $store->persisted );
	}

	public function test_non_frontend_run_persists_transcript_without_visitor_consent() {
		$store = $this->fake_transcript_store();
		$this->register_read( 'diagnostic/site-overview', 'diagnostic' );

		$provider = new FakeProvider( array( new ProviderResult( 'operator answer' ) ) );

		$result = ( new TurnEngine() )->run( $this->agent( array(
			'surfaces' => array( 'admin' ),
		) ), 'Check site health', $this->ctx( $provider, array(
			'transcripts' => $store,
		) ) );

		$this->assertSame( TurnResult::COMPLETED, $result->outcome );
		$this->assertSame( 4242, $result->transcript_id );
		$this->assertCount( 1, $store->persisted );
	}

	// ── C4: tool-result truncation + lifecycle events ────────────────────────────

	public function test_tool_result_feedback_is_truncated_and_marks_metadata() {
		$this->register_read( 'content/get', 'content', array(
			'body' => str_repeat( 'x', TurnEngine::TOOL_MESSAGE_MAX_BYTES * 2 ),
		) );

		$provider = new FakeProvider( array(
			new ProviderResult( 'fetching', array( new ToolCall( 'content/get' ) ) ),
			new ProviderResult( 'done' ),
		) );

		( new TurnEngine() )->run( $this->agent( array(
			'allowed_abilities' => array( 'content/get' ),
		) ), 'Fetch content', $this->ctx( $provider ) );

		$this->assertCount( 2, $provider->seen );
		$messages = $provider->seen[1]->messages;
		$tool     = $messages[ count( $messages ) - 1 ];
		$this->assertSame( 'tool', $tool['role'] );
		$this->assertLessThanOrEqual( TurnEngine::TOOL_MESSAGE_MAX_BYTES, strlen( $tool['content'] ) );
		$decoded = json_decode( $tool['content'], true );
		$this->assertTrue( $decoded['truncation']['truncated'] );
		$this->assertSame( TurnEngine::TOOL_MESSAGE_MAX_BYTES, $decoded['truncation']['max_bytes'] );
		$this->assertStringContainsString( '[truncated]', $decoded['result']['body'] );
	}

	public function test_wp_error_tool_result_truncation_preserves_error_shape() {
		$this->register_read( 'content/get', 'content', new \WP_Error( 'tool_bad', str_repeat( 'e', TurnEngine::TOOL_MESSAGE_MAX_BYTES * 2 ) ) );

		$provider = new FakeProvider( array(
			new ProviderResult( 'fetching', array( new ToolCall( 'content/get' ) ) ),
			new ProviderResult( 'done' ),
		) );

		$result = ( new TurnEngine() )->run( $this->agent( array(
			'allowed_abilities' => array( 'content/get' ),
		) ), 'Fetch content', $this->ctx( $provider ) );

		$messages = $provider->seen[1]->messages;
		$decoded  = json_decode( $messages[ count( $messages ) - 1 ]['content'], true );
		$this->assertSame( array(), $result->executed );
		$this->assertSame( 'execution_error', $result->denials[0]['reason'] );
		$this->assertTrue( $decoded['denied'] );
		$this->assertSame( 'tool_bad', $decoded['result']['error'] );
		$this->assertStringContainsString( '[truncated]', $decoded['result']['message'] );
		$this->assertTrue( $decoded['truncation']['truncated'] );
	}

	public function test_multibyte_tool_result_truncation_preserves_valid_json_feedback() {
		$this->register_read( 'content/get', 'content', array(
			'body' => str_repeat( '€', TurnEngine::TOOL_MESSAGE_MAX_BYTES ),
		) );

		$provider = new FakeProvider( array(
			new ProviderResult( 'fetching', array( new ToolCall( 'content/get' ) ) ),
			new ProviderResult( 'done' ),
		) );

		( new TurnEngine() )->run( $this->agent( array(
			'allowed_abilities' => array( 'content/get' ),
		) ), 'Fetch content', $this->ctx( $provider ) );

		$messages = $provider->seen[1]->messages;
		$content  = $messages[ count( $messages ) - 1 ]['content'];
		$this->assertLessThanOrEqual( TurnEngine::TOOL_MESSAGE_MAX_BYTES, strlen( $content ) );
		$decoded = json_decode( $content, true );
		$this->assertIsArray( $decoded );
		$this->assertSame( 'content/get', $decoded['ability'] );
		$this->assertTrue( $decoded['truncation']['truncated'] );
	}

	public function test_wp_error_fallback_preserves_error_shape_under_strict_cap() {
		$this->register_read( 'content/get', 'content', new \WP_Error( 'tool_bad', str_repeat( 'e', TurnEngine::TOOL_MESSAGE_MAX_BYTES * 20 ) ) );

		$provider = new FakeProvider( array(
			new ProviderResult( 'fetching', array( new ToolCall( 'content/get' ) ) ),
			new ProviderResult( 'done' ),
		) );

		( new TurnEngine() )->run( $this->agent( array(
			'allowed_abilities' => array( 'content/get' ),
		) ), 'Fetch content', $this->ctx( $provider ) );

		$messages = $provider->seen[1]->messages;
		$content  = $messages[ count( $messages ) - 1 ]['content'];
		$this->assertLessThanOrEqual( TurnEngine::TOOL_MESSAGE_MAX_BYTES, strlen( $content ) );
		$decoded = json_decode( $content, true );
		$this->assertSame( 'tool_bad', $decoded['result']['error'] );
		$this->assertArrayHasKey( 'message', $decoded['result'] );
		$this->assertTrue( $decoded['truncation']['truncated'] );
	}

	public function test_wp_error_with_malformed_utf8_code_still_returns_json_feedback() {
		$this->register_read( 'content/get', 'content', new \WP_Error( "bad\xC3", 'message' ) );

		$provider = new FakeProvider( array(
			new ProviderResult( 'fetching', array( new ToolCall( 'content/get' ) ) ),
			new ProviderResult( 'done' ),
		) );

		( new TurnEngine() )->run( $this->agent( array(
			'allowed_abilities' => array( 'content/get' ),
		) ), 'Fetch content', $this->ctx( $provider ) );

		$messages = $provider->seen[1]->messages;
		$content  = $messages[ count( $messages ) - 1 ]['content'];
		$this->assertNotSame( '', $content );
		$this->assertLessThanOrEqual( TurnEngine::TOOL_MESSAGE_MAX_BYTES, strlen( $content ) );
		$decoded = json_decode( $content, true );
		$this->assertIsArray( $decoded );
		$this->assertSame( 'bad', $decoded['result']['error'] );
		$this->assertSame( 'message', $decoded['result']['message'] );
	}

	public function test_lifecycle_events_are_emitted_for_run_turn_tool_and_completion() {
		$this->register_read( 'diagnostic/site-overview', 'diagnostic', array( 'health' => 'green' ) );

		$provider = new FakeProvider( array(
			new ProviderResult( 'checking', array( new ToolCall( 'diagnostic/site-overview' ) ) ),
			new ProviderResult( 'healthy' ),
		) );

		( new TurnEngine() )->run( $this->agent(), 'Check site health', $this->ctx( $provider ) );

		$events = array_column( $this->sink->boundary(), 'event_name' );
		$this->assertContains( 'boundary.loop.started', $events );
		$this->assertContains( 'boundary.loop.tool_call', $events );
		$this->assertContains( 'boundary.loop.tool_result', $events );
		$this->assertContains( 'boundary.loop.turn', $events );
		$this->assertContains( 'boundary.loop.completed', $events );
	}

	public function test_lifecycle_events_sanitize_untrusted_tool_call_tags() {
		$provider = new FakeProvider( array(
			new ProviderResult( 'checking', array( new ToolCall( "content/get SECRET\n<script>" ) ) ),
			new ProviderResult( 'done' ),
		) );

		( new TurnEngine() )->run( $this->agent( array(
			'allowed_abilities' => array( 'content/*' ),
		) ), 'Check site health', $this->ctx( $provider, array( 'known_slugs' => array( 'content/get' ) ) ) );

		$tool_call = null;
		foreach ( $this->sink->boundary() as $event ) {
			if ( 'boundary.loop.tool_call' === $event['event_name'] ) {
				$tool_call = $event;
				break;
			}
		}
		$this->assertIsArray( $tool_call );
		$this->assertSame( 'invalid', $tool_call['tags']['ability'] );
		$this->assertStringNotContainsString( 'SECRET', wp_json_encode( $tool_call['tags'] ) );
	}

	public function test_lifecycle_event_observer_failure_does_not_fail_run() {
		$provider = new FakeProvider( array( new ProviderResult( 'done' ) ) );
		$result   = ( new TurnEngine() )->run( $this->agent(), 'x', new TurnContext( $provider, array(
			'sink'        => new class implements Sink {
				public function record_activity( array $event ) {
				}
				public function record_boundary( array $event ) {
					throw new \RuntimeException( 'observer down' );
				}
			},
			'known_slugs' => array_keys( wp_get_abilities() ),
			'session_id'  => 'ses_test_1',
		) ) );

		$this->assertSame( TurnResult::COMPLETED, $result->outcome );
	}

	// ── C5: conversation compaction ──────────────────────────────────────────────

	public function test_long_run_prompt_window_stays_bounded_without_orphaning_tool_messages() {
		$this->register_read( 'diagnostic/site-overview', 'diagnostic', array( 'ok' => true ) );

		$script = array();
		for ( $i = 0; $i < 50; $i++ ) {
			$script[] = new ProviderResult( 'checking ' . $i, array( new ToolCall( 'diagnostic/site-overview' ) ) );
		}
		$script[]  = new ProviderResult( 'done' );
		$provider  = new FakeProvider( $script );
		$compactor = new RecentWindowConversationCompactor( 12 );

		( new TurnEngine() )->run( $this->agent(), 'Check repeatedly', $this->ctx( $provider, array(
			'max_turns' => 60,
			'compactor' => $compactor,
		) ) );

		foreach ( $provider->seen as $seen ) {
			$this->assertLessThanOrEqual( 12, count( $seen->messages ) );
			$this->assertNotSame( 'tool', $seen->messages[0]['role'] );
			$this->assertSame( 'Check repeatedly', $seen->messages[0]['content'] );
			$this->assertToolMessagesHaveAssistantAncestor( $seen->messages );
		}
	}

	public function test_denial_feedback_survives_compacted_prompt_window_after_later_successes() {
		$this->register_read( 'diagnostic/site-overview', 'diagnostic', array( 'ok' => true ) );

		$script = array();
		$script[] = new ProviderResult( 'trying forbidden', array( new ToolCall( 'users/delete' ) ) );
		for ( $i = 0; $i < 12; $i++ ) {
			$script[] = new ProviderResult( 'checking ' . $i, array( new ToolCall( 'diagnostic/site-overview' ) ) );
		}
		$script[]  = new ProviderResult( 'done' );
		$provider  = new FakeProvider( $script );
		$compactor = new RecentWindowConversationCompactor( 8 );

		( new TurnEngine() )->run( $this->agent( array(
			'allowed_abilities' => array( 'diagnostic/*' ),
		) ), 'Try a forbidden tool', $this->ctx( $provider, array(
			'max_turns' => 20,
			'compactor' => $compactor,
		) ) );

		$last_prompt = $provider->seen[ count( $provider->seen ) - 1 ]->messages;
		$found       = false;
		foreach ( $last_prompt as $message ) {
			if ( 'tool' !== (string) ( $message['role'] ?? '' ) ) {
				continue;
			}
			$payload = json_decode( (string) $message['content'], true );
			if ( is_array( $payload ) && true === ( $payload['denied'] ?? false ) && 'out_of_scope' === ( $payload['reason'] ?? '' ) ) {
				$found = true;
				break;
			}
		}
		$this->assertTrue( $found, 'denial feedback must survive the compacted prompt window.' );
	}

	public function test_denial_feedback_survives_when_denied_tool_is_later_in_multi_tool_turn() {
		$this->register_read( 'diagnostic/site-overview', 'diagnostic', array( 'ok' => true ) );

		$script   = array();
		$script[] = new ProviderResult( 'doing several things', array(
			new ToolCall( 'diagnostic/site-overview' ),
			new ToolCall( 'users/delete' ),
		) );
		for ( $i = 0; $i < 12; $i++ ) {
			$script[] = new ProviderResult( 'checking ' . $i, array( new ToolCall( 'diagnostic/site-overview' ) ) );
		}
		$script[]  = new ProviderResult( 'done' );
		$provider  = new FakeProvider( $script );
		$compactor = new RecentWindowConversationCompactor( 10 );

		( new TurnEngine() )->run( $this->agent( array(
			'allowed_abilities' => array( 'diagnostic/*' ),
		) ), 'Try mixed tools', $this->ctx( $provider, array(
			'max_turns' => 20,
			'compactor' => $compactor,
		) ) );

		$last_prompt = $provider->seen[ count( $provider->seen ) - 1 ]->messages;
		$found       = false;
		foreach ( $last_prompt as $message ) {
			if ( 'tool' !== (string) ( $message['role'] ?? '' ) ) {
				continue;
			}
			$payload = json_decode( (string) $message['content'], true );
			if ( is_array( $payload ) && 'users/delete' === ( $payload['ability'] ?? '' ) && true === ( $payload['denied'] ?? false ) ) {
				$found = true;
				break;
			}
		}
		$this->assertTrue( $found, 'multi-tool denial feedback must survive compaction.' );
		$this->assertToolMessagesHaveAssistantAncestor( $last_prompt );
	}

	public function test_denial_feedback_survives_when_multi_tool_cluster_exceeds_prompt_cap() {
		$this->register_read( 'diagnostic/site-overview', 'diagnostic', array( 'ok' => true ) );

		$script = array(
			new ProviderResult( 'doing many things', array(
				new ToolCall( 'diagnostic/site-overview' ),
				new ToolCall( 'diagnostic/site-overview' ),
				new ToolCall( 'diagnostic/site-overview' ),
				new ToolCall( 'diagnostic/site-overview' ),
				new ToolCall( 'users/delete' ),
			) ),
			new ProviderResult( 'checking later', array( new ToolCall( 'diagnostic/site-overview' ) ) ),
			new ProviderResult( 'done' ),
		);
		$provider  = new FakeProvider( $script );
		$compactor = new RecentWindowConversationCompactor( 4 );

		( new TurnEngine() )->run( $this->agent( array(
			'allowed_abilities' => array( 'diagnostic/*' ),
		) ), 'Try mixed tools', $this->ctx( $provider, array(
			'max_turns' => 10,
			'compactor' => $compactor,
		) ) );

		$last_prompt = $provider->seen[ count( $provider->seen ) - 1 ]->messages;
		$found       = false;
		foreach ( $last_prompt as $message ) {
			if ( 'tool' !== (string) ( $message['role'] ?? '' ) ) {
				continue;
			}
			$payload = json_decode( (string) $message['content'], true );
			if ( is_array( $payload ) && 'users/delete' === ( $payload['ability'] ?? '' ) && true === ( $payload['denied'] ?? false ) ) {
				$found = true;
				break;
			}
		}
		$this->assertLessThanOrEqual( 4, count( $last_prompt ) );
		$this->assertTrue( $found, 'cap pressure must not pop the denied tool out of the preserved cluster.' );
		$this->assertToolMessagesHaveAssistantAncestor( $last_prompt );
	}

	public function test_compactor_preserves_newest_prompt_when_prepending_denial_cluster() {
		$messages = array(
			array( 'role' => 'user', 'content' => 'old objective' ),
			array( 'role' => 'assistant', 'content' => 'calls many tools' ),
		);

		for ( $i = 0; $i < 4; $i++ ) {
			$payload = array(
				'ability' => 'tool/' . $i,
				'call_id' => 'c' . $i,
				'result'  => array( 'ok' => true ),
			);
			if ( 3 === $i ) {
				$payload = array(
					'ability' => 'tool/denied',
					'call_id' => 'c3',
					'denied'  => true,
					'reason'  => 'out_of_scope',
				);
			}
			$messages[] = array( 'role' => 'tool', 'content' => wp_json_encode( $payload ) );
		}

		$messages[] = array( 'role' => 'user', 'content' => 'NEW USER REQUEST MUST STAY' );
		$messages[] = array( 'role' => 'assistant', 'content' => 'NEW ASSISTANT CONTEXT MUST STAY' );

		$compact = ( new RecentWindowConversationCompactor( 4 ) )->compact( $messages );

		$this->assertLessThanOrEqual( 4, count( $compact ) );
		$this->assertSame( 'old objective', $compact[0]['content'] );
		$this->assertSame( 'NEW USER REQUEST MUST STAY', $compact[2]['content'] );
		$this->assertSame( 'NEW ASSISTANT CONTEXT MUST STAY', $compact[3]['content'] );
		$this->assertStringContainsString( '"ability":"tool\/denied"', (string) $compact[1]['content'] );
		$this->assertToolMessagesHaveAssistantAncestor( $compact );
	}

	public function test_summarizer_failure_keeps_transcript_complete_and_run_continues() {
		$this->register_read( 'diagnostic/site-overview', 'diagnostic', array( 'ok' => true ) );

		$store     = $this->fake_transcript_store();
		$provider  = new FakeProvider( array(
			new ProviderResult( 'checking', array( new ToolCall( 'diagnostic/site-overview' ) ) ),
			new ProviderResult( 'checking again', array( new ToolCall( 'diagnostic/site-overview' ) ) ),
			new ProviderResult( 'done' ),
		) );
		$compactor = new RecentWindowConversationCompactor( 4, static function () {
			throw new \RuntimeException( 'summary unavailable' );
		} );

		$result = ( new TurnEngine() )->run( $this->agent(), 'Check repeatedly', $this->ctx( $provider, array(
			'max_turns'   => 5,
			'compactor'   => $compactor,
			'transcripts' => $store,
		) ) );

		$this->assertSame( TurnResult::COMPLETED, $result->outcome );
		$this->assertLessThanOrEqual( 4, count( $provider->seen[2]->messages ), 'summarizer failure still returns a bounded prompt window.' );
		$this->assertNotSame( 'tool', $provider->seen[2]->messages[0]['role'] );
		$this->assertToolMessagesHaveAssistantAncestor( $provider->seen[2]->messages );
		$this->assertCount( 1, $store->persisted );
		$this->assertSame( $result->turns, $store->persisted[0]['turns'], 'Compaction affects provider prompts, not the persisted transcript.' );
		$this->assertCount( 3, $store->persisted[0]['turns'] );
	}

	// ── doubles ──────────────────────────────────────────────────────────────────

	private function assertToolMessagesHaveAssistantAncestor( array $messages ) {
		$seen_assistant = false;
		foreach ( $messages as $message ) {
			$role = (string) ( $message['role'] ?? '' );
			if ( 'assistant' === $role ) {
				$seen_assistant = true;
			}
			if ( 'user' === $role ) {
				$seen_assistant = false;
			}
			if ( 'tool' === $role ) {
				$this->assertTrue( $seen_assistant, 'tool messages must not be orphaned from their assistant request.' );
			}
		}
	}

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
