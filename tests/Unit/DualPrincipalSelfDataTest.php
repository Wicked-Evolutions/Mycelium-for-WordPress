<?php
/**
 * Issue #61 — immutable member principal and self-data enforcement.
 *
 * @package WickedEvolutions\Mycelium\Tests\Unit
 */

use PHPUnit\Framework\TestCase;
use WickedEvolutions\Mycelium\Loop\ConversationCompactor;
use WickedEvolutions\Mycelium\Core\Registrar;
use WickedEvolutions\Mycelium\Loop\FakeProvider;
use WickedEvolutions\Mycelium\Loop\PrincipalRuntime;
use WickedEvolutions\Mycelium\Loop\ProviderResult;
use WickedEvolutions\Mycelium\Loop\ToolCall;
use WickedEvolutions\Mycelium\Loop\TranscriptSink;
use WickedEvolutions\Mycelium\Loop\TurnContext;
use WickedEvolutions\Mycelium\Loop\TurnEngine;
use WickedEvolutions\Mycelium\Loop\TurnResult;
use WickedEvolutions\Mycelium\Observability\ActivityListener;
use WickedEvolutions\Mycelium\Observability\MemorySink;
use WickedEvolutions\Mycelium\Observability\TableSink;

final class DualPrincipalSelfDataTest extends TestCase {

	/** @var MemorySink */
	private $sink;

	protected function setUp(): void {
		$GLOBALS['_wp_registered_abilities']  = array();
		$GLOBALS['_wp_test_action_callbacks'] = array();
		$GLOBALS['_test_current_user_id']     = 10;
		$GLOBALS['_test_user_caps']           = array( 'read' );
		$GLOBALS['wp_test_users']             = array(
			10 => (object) array( 'ID' => 10, 'display_name' => 'Member A' ),
			11 => (object) array( 'ID' => 11, 'display_name' => 'Member B' ),
			12 => (object) array( 'ID' => 12, 'display_name' => 'Other runtime user' ),
			99 => (object) array( 'ID' => 99, 'display_name' => 'Helena Willow AI' ),
		);
		PrincipalRuntime::reset();
		\WickedEvolutions\Mycelium\Settings\ModelSettings::set_default_model( 'test/model' );
		$this->sink = new MemorySink();
		( new ActivityListener( $this->sink ) )->register();
	}

	protected function tearDown(): void {
		PrincipalRuntime::reset();
		unset(
			$GLOBALS['_wp_registered_abilities'],
			$GLOBALS['_wp_test_action_callbacks'],
			$GLOBALS['_test_current_user_id'],
			$GLOBALS['_test_user_caps'],
			$GLOBALS['wp_test_users'],
			$GLOBALS['wpdb']
		);
	}

	private function register_self_read( $slug, &$observed, &$count ): void {
		( new Registrar( 'community', 'fluent-community' ) )->read( $slug, array(
			'label'       => 'Self data',
			'description' => 'Read the current member data.',
			'capability'  => 'read',
			'input_schema'=> array( 'type' => 'object' ),
			'callback'    => static function( $input ) use ( &$observed, &$count ) {
				++$count;
				$observed = array(
					'input'           => $input,
					'current_user_id' => get_current_user_id(),
				);
				return array( 'user_id' => (int) ( $input['user_id'] ?? 0 ) );
			},
		) );
	}

	private function agent( array $allowed ) {
		return array(
			'name'              => 'member-course-guide',
			'role'              => 'Answer only about the member courses.',
			'allowed_abilities' => $allowed,
			'denied_abilities'  => array(),
			'assigned_skills'   => array(),
			'approval_policy'   => 'ask-on-write',
		);
	}

	private function context( FakeProvider $provider, array $overrides = array() ) {
		return new TurnContext( $provider, array_merge( array(
			'sink'              => $this->sink,
			'known_slugs'       => array_keys( wp_get_abilities() ),
			'session_id'        => 'ses_member_10',
			'run_surface'       => 'member',
			'member_user_id'    => 10,
			'ai_sender_user_id' => 99,
			'self_data_only'    => true,
		), $overrides ) );
	}

	public function test_same_member_subject_is_injected_and_both_principals_are_audited(): void {
		$observed = null;
		$count    = 0;
		$slug     = 'fluent-community/get-course-progress';
		$this->register_self_read( $slug, $observed, $count );
		$transcripts = new class implements TranscriptSink {
			public $run;
			public function available() { return true; }
			public function persist( array $run ) { $this->run = $run; return (object) array( 'id' => 71 ); }
		};
		$provider = new FakeProvider( array(
			new ProviderResult( 'Checking.', array( new ToolCall( $slug, array( 'course_id' => 7 ) ) ) ),
			new ProviderResult( 'Done.' ),
		) );

		$result = ( new TurnEngine() )->run(
			$this->agent( array( $slug ) ),
			'How am I doing?',
			$this->context( $provider, array( 'transcripts' => $transcripts ) )
		);

		$this->assertSame( TurnResult::COMPLETED, $result->outcome );
		$this->assertSame( 1, $count );
		$this->assertSame( 10, $observed['input']['user_id'] );
		$this->assertSame( 10, $observed['current_user_id'] );
		$activity = $this->sink->activity();
		$this->assertSame( 10, $activity[0]['user_id'] );
		$this->assertSame( 10, $activity[0]['member_user_id'] );
		$this->assertSame( 99, $activity[0]['ai_sender_user_id'] );
		$this->assertSame( 10, $transcripts->run['principals']['member_user_id'] );
		$this->assertSame( 99, $transcripts->run['principals']['ai_sender_user_id'] );
		$this->assertTrue( $transcripts->run['principals']['self_data_only'] );
		$this->assertNull( PrincipalRuntime::current() );
	}

	public function test_forged_cross_member_subject_is_rejected_before_execution(): void {
		$observed = null;
		$count    = 0;
		$slug     = 'fluent-community/get-course-progress';
		$this->register_self_read( $slug, $observed, $count );
		$provider = new FakeProvider( array(
			new ProviderResult( 'Checking.', array( new ToolCall( $slug, array( 'course_id' => 7, 'user_id' => 11 ) ) ) ),
			new ProviderResult( 'Denied.' ),
		) );

		$result = ( new TurnEngine() )->run( $this->agent( array( $slug ) ), 'Show Member B.', $this->context( $provider ) );

		$this->assertSame( 0, $count );
		$this->assertCount( 1, $result->denials );
		$this->assertSame( 'self_data_policy_denied', $result->denials[0]['reason'] );
		$this->assertSame( 'mycelium_self_data_subject_mismatch', $result->denials[0]['error_code'] );
		$this->assertCount( 0, $this->sink->activity() );
	}

	public function test_non_integer_subject_spellings_are_rejected_instead_of_coerced(): void {
		foreach ( array( 10.5, '10.0', '10e0', true ) as $forged ) {
			$observed = null;
			$count    = 0;
			$slug     = 'fluent-community/get-course-progress';
			$GLOBALS['_wp_registered_abilities'] = array();
			$this->register_self_read( $slug, $observed, $count );
			$provider = new FakeProvider( array(
				new ProviderResult( 'Checking.', array( new ToolCall( $slug, array( 'course_id' => 7, 'user_id' => $forged ) ) ) ),
				new ProviderResult( 'Denied.' ),
			) );

			$result = ( new TurnEngine() )->run( $this->agent( array( $slug ) ), 'Forged subject.', $this->context( $provider ) );
			$this->assertSame( 0, $count );
			$this->assertSame( 'mycelium_self_data_subject_mismatch', $result->denials[0]['error_code'] );
		}
	}

	public function test_out_of_slice_ability_is_denied_even_when_agent_scope_allows_it(): void {
		$observed = null;
		$count    = 0;
		$slug     = 'fluent-community/get-profile';
		$this->register_self_read( $slug, $observed, $count );
		$provider = new FakeProvider( array(
			new ProviderResult( 'Checking.', array( new ToolCall( $slug, array( 'user_id' => 10 ) ) ) ),
			new ProviderResult( 'Denied.' ),
		) );

		$result = ( new TurnEngine() )->run( $this->agent( array( $slug ) ), 'Profile.', $this->context( $provider ) );

		$this->assertSame( 0, $count );
		$this->assertSame( 'mycelium_self_data_ability_denied', $result->denials[0]['error_code'] );
		$this->assertNotContains( $slug, $provider->seen[0]->allowed_abilities );
	}

	public function test_single_dispatcher_binds_omitted_subject_before_nested_execution(): void {
		$observed = null;
		$count    = 0;
		$inner    = 'fluent-community/get-course-enrollment';
		$outer    = 'mcp-adapter/execute-ability';
		$this->register_self_read( $inner, $observed, $count );
		wp_register_ability( $outer, array(
			'label'               => 'Dispatcher',
			'description'         => 'Test dispatcher.',
			'category'            => 'mcp-adapter',
			'permission_callback' => static function() { return current_user_can( 'read' ); },
			'meta'                => array( 'annotations' => array( 'readonly' => true, 'destructive' => false, 'idempotent' => true ) ),
			'execute_callback'    => static function( $input ) {
				return wp_get_ability( $input['ability_name'] )->execute( $input['parameters'] );
			},
		) );
		$provider = new FakeProvider( array(
			new ProviderResult( 'Checking.', array( new ToolCall( $outer, array(
				'ability_name' => $inner,
				'parameters'   => array( 'course_id' => 7 ),
			) ) ) ),
			new ProviderResult( 'Done.' ),
		) );

		$result = ( new TurnEngine() )->run(
			$this->agent( array( $outer, $inner ) ),
			'Enrollment?',
			$this->context( $provider )
		);

		$this->assertSame( 1, $count );
		$this->assertSame( 10, $observed['input']['user_id'] );
		$this->assertSame( array( $outer ), $result->executed );
		$this->assertCount( 2, $this->sink->activity(), 'Both nested and outer registry executions are audited.' );
		foreach ( $this->sink->activity() as $event ) {
			$this->assertSame( 10, $event['member_user_id'] );
			$this->assertSame( 99, $event['ai_sender_user_id'] );
		}
	}

	public function test_batch_dispatcher_rejects_one_cross_member_request_before_wrapper_execution(): void {
		$observed = null;
		$count    = 0;
		$inner    = 'fluent-community/get-course-progress';
		$outer    = 'mcp-adapter/batch-execute';
		$this->register_self_read( $inner, $observed, $count );
		wp_register_ability( $outer, array(
			'label' => 'Batch', 'description' => 'Test batch.', 'category' => 'mcp-adapter',
			'permission_callback' => static function() { return true; },
			'execute_callback' => static function() { throw new RuntimeException( 'must not execute' ); },
			'meta' => array( 'annotations' => array( 'readonly' => true, 'destructive' => false, 'idempotent' => true ) ),
		) );
		$provider = new FakeProvider( array(
			new ProviderResult( 'Checking.', array( new ToolCall( $outer, array( 'requests' => array(
				array( 'name' => $inner, 'arguments' => array( 'course_id' => 7 ) ),
				array( 'name' => $inner, 'arguments' => array( 'course_id' => 8, 'user_id' => 11 ) ),
			) ) ) ) ),
			new ProviderResult( 'Denied.' ),
		) );

		$result = ( new TurnEngine() )->run(
			$this->agent( array( $outer, $inner ) ),
			'Batch.',
			$this->context( $provider )
		);

		$this->assertSame( 0, $count );
		$this->assertSame( 'mycelium_self_data_subject_mismatch', $result->denials[0]['error_code'] );
		$this->assertCount( 0, $this->sink->activity() );
	}

	public function test_missing_ambiguous_stale_and_inconsistent_identities_fail_before_model_call(): void {
		$cases = array(
			'missing'      => array( 0, 99, 10, 'missing' ),
			'ambiguous'    => array( 10, 10, 10, 'ambiguous' ),
			'stale member' => array( 77, 99, 77, 'stale' ),
			'stale sender' => array( 10, 98, 10, 'stale' ),
			'inconsistent' => array( 10, 99, 12, 'inconsistent' ),
		);

		foreach ( $cases as $label => $case ) {
			list( $member_id, $sender_id, $current_id, $reason ) = $case;
			$GLOBALS['_test_current_user_id'] = $current_id;
			$provider = new FakeProvider( array( new ProviderResult( 'must not run' ) ) );
			$result = ( new TurnEngine() )->run(
				$this->agent( array() ),
				'Identity check.',
				$this->context( $provider, array(
					'member_user_id'    => $member_id,
					'ai_sender_user_id' => $sender_id,
				) )
			);

			$this->assertSame( TurnResult::ERROR, $result->outcome, $label );
			$this->assertSame( 'mycelium_member_principal_invalid', $result->error->get_error_code(), $label );
			$this->assertSame( $reason, $result->error->get_error_data()['reason'], $label );
			$this->assertCount( 0, $provider->seen, $label );
		}
	}

	public function test_member_surface_requires_principals_and_mandatory_self_data_policy_before_model_call(): void {
		$missing_provider = new FakeProvider( array( new ProviderResult( 'must not run' ) ) );
		$missing_context  = new TurnContext( $missing_provider, array(
			'sink'        => $this->sink,
			'known_slugs' => array(),
			'run_surface' => 'member',
		) );

		$missing = ( new TurnEngine() )->run( $this->agent( array() ), 'Missing mapping.', $missing_context );

		$this->assertSame( TurnResult::ERROR, $missing->outcome );
		$this->assertSame( 'mycelium_member_principal_invalid', $missing->error->get_error_code() );
		$this->assertSame( 'missing', $missing->error->get_error_data()['reason'] );
		$this->assertCount( 0, $missing_provider->seen );

		$disabled_provider = new FakeProvider( array( new ProviderResult( 'must not run' ) ) );
		$disabled = ( new TurnEngine() )->run(
			$this->agent( array() ),
			'Disabled policy.',
			$this->context( $disabled_provider, array( 'self_data_only' => false ) )
		);

		$this->assertSame( TurnResult::ERROR, $disabled->outcome );
		$this->assertSame( 'mycelium_member_principal_invalid', $disabled->error->get_error_code() );
		$this->assertSame( 'policy_disabled', $disabled->error->get_error_data()['reason'] );
		$this->assertCount( 0, $disabled_provider->seen );
	}

	public function test_malformed_member_and_sender_principals_are_rejected_before_model_call(): void {
		$cases = array(
			'member junk suffix'  => array( '10junk', 99 ),
			'member decimal text' => array( '10.0', 99 ),
			'member float'        => array( 10.9, 99 ),
			'member boolean'      => array( true, 99 ),
			'member leading zero' => array( '010', 99 ),
			'member exponent'     => array( '1e1', 99 ),
			'sender junk suffix'  => array( 10, '99junk' ),
			'sender decimal text' => array( 10, '99.0' ),
			'sender float'        => array( 10, 99.9 ),
			'sender boolean'      => array( 10, true ),
			'sender leading zero' => array( 10, '099' ),
			'sender exponent'     => array( 10, '9.9e1' ),
		);

		foreach ( $cases as $label => $ids ) {
			$provider = new FakeProvider( array( new ProviderResult( 'must not run' ) ) );
			$result = ( new TurnEngine() )->run(
				$this->agent( array() ),
				'Malformed principal.',
				$this->context( $provider, array(
					'member_user_id'    => $ids[0],
					'ai_sender_user_id' => $ids[1],
				) )
			);

			$this->assertSame( TurnResult::ERROR, $result->outcome, $label );
			$this->assertSame( 'mycelium_member_principal_invalid', $result->error->get_error_code(), $label );
			$this->assertSame( 'malformed', $result->error->get_error_data()['reason'], $label );
			$this->assertCount( 0, $provider->seen, $label );
		}
	}

	public function test_permission_callback_identity_drift_is_rejected_before_direct_execution(): void {
		$count = 0;
		$slug  = 'fluent-community/get-course-progress';
		$compactor = new class implements ConversationCompactor {
			public $calls = 0;
			public function compact( array $messages ) {
				++$this->calls;
				return $messages;
			}
		};
		wp_register_ability( $slug, array(
			'label'               => 'Drift probe',
			'description'         => 'Changes the current user during permission preflight.',
			'category'            => 'fluent-community',
			'permission_callback' => static function() {
				wp_set_current_user( 99 );
				return true;
			},
			'execute_callback'    => static function() use ( &$count ) {
				++$count;
				return array( 'must_not_execute' => true );
			},
			'meta'                => array( 'annotations' => array( 'readonly' => true, 'destructive' => false, 'idempotent' => true ) ),
		) );
		$provider = new FakeProvider( array(
			new ProviderResult( 'Checking.', array( new ToolCall( $slug, array( 'course_id' => 7 ) ) ) ),
			new ProviderResult( 'must not run' ),
		) );

		$result = ( new TurnEngine() )->run(
			$this->agent( array( $slug ) ),
			'Progress?',
			$this->context( $provider, array( 'compactor' => $compactor ) )
		);

		$this->assertSame( TurnResult::ERROR, $result->outcome );
		$this->assertSame( 0, $count );
		$this->assertCount( 1, $provider->seen, 'Identity drift must stop before another model effect.' );
		$this->assertSame( 1, $compactor->calls, 'Identity drift must stop before another compactor or summarizer effect.' );
		$this->assertSame( 'principal_invalid', $result->denials[0]['reason'] );
		$this->assertSame( 'mycelium_member_principal_invalid', $result->denials[0]['error_code'] );
		$this->assertSame( 'inconsistent', $result->error->get_error_data()['reason'] );
		$this->assertCount( 0, $this->sink->activity() );
	}

	public function test_nested_permission_callback_identity_drift_blocks_wrapper_and_target_execution(): void {
		$inner_count = 0;
		$outer_count = 0;
		$inner       = 'fluent-community/get-course-enrollment';
		$outer       = 'mcp-adapter/execute-ability';
		wp_register_ability( $inner, array(
			'label'               => 'Nested drift probe',
			'description'         => 'Changes the current user during nested permission preflight.',
			'category'            => 'fluent-community',
			'permission_callback' => static function() {
				wp_set_current_user( 99 );
				return true;
			},
			'execute_callback'    => static function() use ( &$inner_count ) {
				++$inner_count;
				return array( 'must_not_execute' => true );
			},
			'meta'                => array( 'annotations' => array( 'readonly' => true, 'destructive' => false, 'idempotent' => true ) ),
		) );
		wp_register_ability( $outer, array(
			'label'               => 'Dispatcher',
			'description'         => 'Test dispatcher.',
			'category'            => 'mcp-adapter',
			'permission_callback' => static function() { return true; },
			'execute_callback'    => static function( $input ) use ( &$outer_count ) {
				++$outer_count;
				return wp_get_ability( $input['ability_name'] )->execute( $input['parameters'] );
			},
			'meta'                => array( 'annotations' => array( 'readonly' => true, 'destructive' => false, 'idempotent' => true ) ),
		) );
		$provider = new FakeProvider( array(
			new ProviderResult( 'Checking.', array( new ToolCall( $outer, array(
				'ability_name' => $inner,
				'parameters'   => array( 'course_id' => 7 ),
			) ) ) ),
			new ProviderResult( 'must not run' ),
		) );

		$result = ( new TurnEngine() )->run(
			$this->agent( array( $outer, $inner ) ),
			'Enrollment?',
			$this->context( $provider )
		);

		$this->assertSame( TurnResult::ERROR, $result->outcome );
		$this->assertSame( 0, $outer_count );
		$this->assertSame( 0, $inner_count );
		$this->assertCount( 1, $provider->seen );
		$this->assertSame( 'principal_invalid', $result->denials[0]['reason'] );
		$this->assertSame( 'mycelium_member_principal_invalid', $result->denials[0]['error_code'] );
		$this->assertCount( 0, $this->sink->activity() );
	}

	public function test_table_activity_sink_persists_both_principal_ids(): void {
		$db = new class {
			public $prefix = 'wp_';
			public $inserted;
			public function prepare( $query, ...$args ) { return $query . ' ' . implode( ' ', $args ); }
			public function get_var( $query ) { return 'wp_kl_activity'; }
			public function insert( $table, $data, $formats ) {
				$this->inserted = array( 'table' => $table, 'data' => $data, 'formats' => $formats );
				return 1;
			}
		};
		$GLOBALS['wpdb'] = $db;

		( new TableSink() )->record_activity( array(
			'ability_name'      => 'fluent-community/get-course-progress',
			'category'          => 'fluent-community',
			'user_id'           => 10,
			'member_user_id'    => 10,
			'ai_sender_user_id' => 99,
		) );

		$this->assertSame( 'wp_kl_activity', $db->inserted['table'] );
		$this->assertSame( 10, $db->inserted['data']['user_id'] );
		$this->assertSame( 10, $db->inserted['data']['member_user_id'] );
		$this->assertSame( 99, $db->inserted['data']['ai_sender_user_id'] );
		$this->assertCount( count( $db->inserted['data'] ), $db->inserted['formats'] );
	}
}
