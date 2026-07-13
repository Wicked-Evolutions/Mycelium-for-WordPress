<?php
/** Unit security gates for the authenticated Fluent Messaging bridge. */

use PHPUnit\Framework\TestCase;
use WickedEvolutions\AbilitiesForAI\Knowledge\Agent;
use WickedEvolutions\AbilitiesForAI\Knowledge\Document;
use WickedEvolutions\Mycelium\Core\Registrar;
use WickedEvolutions\Mycelium\Loop\FakeProvider;
use WickedEvolutions\Mycelium\Loop\Chat\FluentMessagingBridge;
use WickedEvolutions\Mycelium\Loop\Chat\ChatSession;
use WickedEvolutions\Mycelium\Loop\Chat\ChatSessionLease;
use WickedEvolutions\Mycelium\Loop\PrincipalRuntime;
use WickedEvolutions\Mycelium\Loop\ProviderResult;
use WickedEvolutions\Mycelium\Loop\SelfDataPolicy;
use WickedEvolutions\Mycelium\Observability\ActivityListener;
use WickedEvolutions\Mycelium\Observability\MemorySink;
use WickedEvolutions\Mycelium\Settings\FluentMessagingAiSettings;

final class FluentMessagingBridgeTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['_wp_options_store'] = array();
		$GLOBALS['wp_test_cron']      = array();
		$GLOBALS['_wp_registered_abilities'] = array();
		$GLOBALS['_wp_test_action_callbacks'] = array();
		$GLOBALS['_test_set_current_users'] = array();
		PrincipalRuntime::reset();
		$held = new ReflectionProperty( ChatSessionLease::class, 'held' );
		$held->setValue( null, array() );
	}

	public function test_bridge_is_disabled_and_unconfigured_by_default(): void {
		$this->assertSame(
			array( 'enabled' => false, 'ai_sender_user_id' => 0, 'agent_slug' => '' ),
			FluentMessagingAiSettings::get()
		);
	}

	public function test_member_is_a_first_class_stored_agent_surface(): void {
		$this->assertContains( 'member', Agent::SURFACES );
	}

	public function test_configuration_rejects_coercible_or_noncanonical_identities(): void {
		foreach ( array( true, 4.0, '04', '4e0', '-4', array( 4 ) ) as $forged ) {
			$result = FluentMessagingAiSettings::candidate( array( 'ai_sender_user_id' => $forged ) );
			$this->assertTrue( is_wp_error( $result ), 'Forged sender ID must fail closed: ' . json_encode( $forged ) );
		}
	}

	public function test_capture_claims_once_and_schedules_only_the_message_id(): void {
		FluentMessagingAiSettings::set( array(
			'enabled' => true, 'ai_sender_user_id' => 91, 'agent_slug' => 'helena-willow-ai',
		) );
		$message = (object) array( 'id' => 1001, 'thread_id' => 77, 'user_id' => 42, 'text' => 'secret body' );
		$bridge  = new FluentMessagingBridge();
		$bridge->capture( $message );
		$bridge->capture( $message );

		$state = FluentMessagingBridge::state( 1001 );
		$this->assertSame( 'queued', $state['state'] );
		$this->assertSame( 1001, $state['inbound_message_id'] );
		$this->assertArrayNotHasKey( 'text', $state );
		$this->assertCount( 1, $GLOBALS['wp_test_cron'] );
		$event = reset( $GLOBALS['wp_test_cron'] );
		$this->assertSame( FluentMessagingBridge::CRON_HOOK, $event['hook'] );
		$this->assertSame( array( 1001 ), $event['args'] );
	}

	public function test_ai_authored_outbound_hook_cannot_recurse(): void {
		FluentMessagingAiSettings::set( array(
			'enabled' => true, 'ai_sender_user_id' => 91, 'agent_slug' => 'helena-willow-ai',
		) );
		( new FluentMessagingBridge() )->capture( (object) array( 'id' => 1002, 'thread_id' => 77, 'user_id' => 91 ) );
		$this->assertNull( FluentMessagingBridge::state( 1002 ) );
		$this->assertSame( array(), $GLOBALS['wp_test_cron'] );
	}

	public function test_only_explicit_safe_failure_can_be_manually_requeued(): void {
		FluentMessagingAiSettings::set( array(
			'enabled' => true, 'ai_sender_user_id' => 91, 'agent_slug' => 'helena-willow-ai',
		) );
		$bridge = new FluentMessagingBridge();
		$bridge->capture( (object) array( 'id' => 1003, 'thread_id' => 77, 'user_id' => 42 ) );
		$state_key = FluentMessagingAiSettings::STATE_PREFIX . hash( 'sha256', 'message:1003' );
		$state = get_option( $state_key );
		$state['state'] = 'reconciliation-required';
		update_option( $state_key, $state, false );
		$this->assertSame( 'mycelium_member_messaging_not_retryable', $bridge->retry( 1003 )->get_error_code() );

		$state['state'] = 'failed-retryable';
		update_option( $state_key, $state, false );
		$GLOBALS['wp_test_cron'] = array();
		$this->assertSame( 'queued', $bridge->retry( 1003 )['state'] );
	}

	public function test_bridge_options_are_hidden_from_generic_settings_abilities(): void {
		$source = file_get_contents( dirname( __DIR__, 2 ) . '/includes/abilities/settings-abilities.php' );
		$this->assertStringContainsString( "'mycelium_fm_ai_config'", $source );
		$this->assertStringContainsString( "'mycelium_fm_ai_'", $source );
		if ( function_exists( 'wp_abilities_settings_option_access_policy' ) ) {
			$this->assertFalse( wp_abilities_settings_option_access_policy( FluentMessagingAiSettings::OPTION )['read'] );
			$this->assertFalse( wp_abilities_settings_option_access_policy( FluentMessagingAiSettings::STATE_PREFIX . 'anything' )['delete'] );
		}
	}

	public function test_three_admin_settings_abilities_are_registered(): void {
		require dirname( __DIR__, 2 ) . '/includes/abilities/member-messaging-settings-abilities.php';
		do_action( 'wp_abilities_api_init' );
		$abilities = wp_get_abilities();
		foreach ( array(
			'mycelium/settings-get-member-messaging',
			'mycelium/settings-set-member-messaging',
			'mycelium/settings-retry-member-message',
		) as $slug ) {
			$this->assertArrayHasKey( $slug, $abilities );
			$this->assertSame( 'settings', $abilities[ $slug ]['category'] );
		}
	}

	public function test_configuration_ability_stores_disabled_partial_config_but_fails_closed_on_enable(): void {
		require dirname( __DIR__, 2 ) . '/includes/abilities/member-messaging-settings-abilities.php';
		do_action( 'wp_abilities_api_init' );
		$stored = myc_test_execute_ability( 'mycelium/settings-set-member-messaging', array(
			'enabled' => false, 'ai_sender_user_id' => 91, 'agent_slug' => 'helena-willow-ai',
		) );
		$this->assertFalse( is_wp_error( $stored ) );
		$this->assertFalse( $stored['enabled'] );
		$this->assertFalse( $stored['ready'] );

		$enable = myc_test_execute_ability( 'mycelium/settings-set-member-messaging', array( 'enabled' => true ) );
		$this->assertTrue( is_wp_error( $enable ) );
		$this->assertSame( 'mycelium_member_messaging_not_ready', $enable->get_error_code() );
		$this->assertFalse( FluentMessagingAiSettings::get()['enabled'], 'failed readiness must not persist enabled=true' );
	}

	public function test_full_worker_runs_as_member_sends_once_as_ai_and_restores_identity(): void {
		$fixture = $this->worker_fixture();
		$bridge  = $fixture['bridge'];
		$bridge->capture( $fixture['message'] );

		$result = $bridge->process( 1001 );
		$this->assertSame( 'sent', $result['state'] );
		$this->assertSame( 1, $fixture['outbound']->count );
		$this->assertSame( 99, $fixture['outbound']->current_user_id );
		$this->assertSame( 10, $fixture['outbound']->member_user_id );
		$this->assertSame( 99, $fixture['outbound']->ai_sender_user_id );
		$activity = $fixture['sink']->activity();
		$this->assertCount( 1, $activity );
		$this->assertSame( 99, $activity[0]['user_id'] );
		$this->assertSame( 10, $activity[0]['member_user_id'] );
		$this->assertSame( 99, $activity[0]['ai_sender_user_id'] );
		$this->assertSame( 7, get_current_user_id(), 'ambient identity must be restored after both switches' );
		$this->assertNull( PrincipalRuntime::current() );
		$this->assertSame( '', $result['answer'] );

		$session = Document::find_by_slug( ChatSession::DOC_TYPE, 'fluent-messaging-thread-77' );
		$this->assertNotNull( $session );
		$this->assertLessThanOrEqual( 64, strlen( $session->metadata['engine_session'] ) );
		$this->assertSame( 1001, $session->metadata['last_inbound_message_id'] );
		$this->assertSame( 2001, $session->metadata['last_outbound_message_id'] );

		$replay = $bridge->process( 1001 );
		$this->assertSame( 'sent', $replay['state'] );
		$this->assertSame( 1, $fixture['outbound']->count, 'duplicate cron delivery must not call outbound twice' );
		$this->assertSame( 7, get_current_user_id() );
	}

	public function test_invalid_group_is_rejected_before_session_model_or_send(): void {
		$fixture = $this->worker_fixture();
		$GLOBALS['wp_test_users'][11] = (object) array( 'ID' => 11, 'display_name' => 'Other' );
		$GLOBALS['myc_messaging_profiles'][] = array( 'user_id' => 11, 'status' => 'active' );
		$GLOBALS['myc_messaging_tables']['fcom_chat_thread_users'][] = array( 'thread_id' => 77, 'user_id' => 11, 'status' => 'active' );
		$fixture['bridge']->capture( $fixture['message'] );

		$result = $fixture['bridge']->process( 1001 );
		$this->assertSame( 'rejected', $result['state'] );
		$this->assertSame( 'thread_participants_invalid', $result['error_code'] );
		$this->assertNull( Document::find_by_slug( ChatSession::DOC_TYPE, 'fluent-messaging-thread-77' ) );
		$this->assertSame( 0, $fixture['outbound']->count );
		$this->assertSame( 7, get_current_user_id() );
	}

	public function test_participant_added_during_sender_switch_is_caught_by_final_check(): void {
		$fixture = $this->worker_fixture();
		$GLOBALS['wp_test_users'][11] = (object) array( 'ID' => 11, 'display_name' => 'Other' );
		$GLOBALS['myc_messaging_profiles'][] = array( 'user_id' => 11, 'status' => 'active' );
		add_action( 'set_current_user', static function () {
			if ( 99 === get_current_user_id() ) {
				$GLOBALS['myc_messaging_tables']['fcom_chat_thread_users'][] = array( 'thread_id' => 77, 'user_id' => 11, 'status' => 'active' );
			}
		} );
		$fixture['bridge']->capture( $fixture['message'] );
		$result = $fixture['bridge']->process( 1001 );

		$this->assertSame( 'rejected', $result['state'] );
		$this->assertSame( 'final_thread_participants_invalid', $result['error_code'] );
		$this->assertSame( 0, $fixture['outbound']->count );
		$this->assertSame( 7, get_current_user_id() );
	}

	public function test_message_reassignment_to_another_exact_dm_cannot_leak_generated_answer(): void {
		$fixture = $this->worker_fixture();
		$GLOBALS['wp_test_users'][11] = (object) array( 'ID' => 11, 'display_name' => 'Member B' );
		$GLOBALS['myc_messaging_profiles'][] = array( 'user_id' => 11, 'status' => 'active' );
		add_action( 'set_current_user', static function () {
			if ( 99 !== get_current_user_id() ) { return; }
			$GLOBALS['myc_messaging_tables']['fcom_chat_messages'][0]['thread_id'] = 88;
			$GLOBALS['myc_messaging_tables']['fcom_chat_messages'][0]['user_id']   = 11;
			$GLOBALS['myc_messaging_tables']['fcom_chat_threads'][] = array( 'id' => 88, 'space_id' => null, 'status' => 'active' );
			$GLOBALS['myc_messaging_tables']['fcom_chat_thread_users'][] = array( 'thread_id' => 88, 'user_id' => 11, 'status' => 'active' );
			$GLOBALS['myc_messaging_tables']['fcom_chat_thread_users'][] = array( 'thread_id' => 88, 'user_id' => 99, 'status' => 'active' );
		} );
		$fixture['bridge']->capture( $fixture['message'] );
		$result = $fixture['bridge']->process( 1001 );

		$this->assertSame( 'rejected', $result['state'] );
		$this->assertSame( 'final_message_binding_changed', $result['error_code'] );
		$this->assertSame( 0, $fixture['outbound']->count );
		$this->assertSame( 7, get_current_user_id() );
	}

	public function test_unknown_outbound_state_is_quarantined_and_never_reexecuted(): void {
		$fixture = $this->worker_fixture();
		$fixture['outbound']->result = new WP_Error( 'message_state_unknown', 'unknown' );
		$fixture['bridge']->capture( $fixture['message'] );
		$result = $fixture['bridge']->process( 1001 );

		$this->assertSame( 'reconciliation-required', $result['state'] );
		$this->assertSame( 1, $fixture['outbound']->count );
		$fixture['bridge']->process( 1001 );
		$this->assertSame( 1, $fixture['outbound']->count );
		$this->assertSame( 7, get_current_user_id() );
	}

	public function test_saved_generated_reply_is_recovered_without_regeneration(): void {
		$fixture = $this->worker_fixture();
		$fixture['bridge']->capture( $fixture['message'] );
		$session = Document::create( array(
			'doc_type' => ChatSession::DOC_TYPE, 'slug' => 'recovery-session', 'title' => 'Recovery',
			'status' => 'active', 'source' => 'system', 'content' => '', 'metadata' => array(),
		) );
		$key = FluentMessagingAiSettings::STATE_PREFIX . hash( 'sha256', 'message:1001' );
		$state = get_option( $key );
		$state['state'] = 'generated';
		$state['chat_session_id'] = (int) $session->id;
		$state['answer'] = 'Persisted exact answer.';
		$state['outbound_request_key'] = 'mycelium-ai-reply:1001';
		$state['attempts'] = FluentMessagingBridge::MAX_ATTEMPTS;
		$state['updated_at'] = time() - FluentMessagingBridge::RECOVERY_AGE - 1;
		update_option( $key, $state, false );
		$GLOBALS['wp_test_cron'] = array();

		$recovered = $fixture['bridge']->recover_message( 1001 );
		$this->assertSame( 'generated', $recovered['state'] );
		$this->assertSame( 'Persisted exact answer.', $recovered['answer'] );
		$this->assertCount( 1, $GLOBALS['wp_test_cron'] );
		$this->assertSame( 0, $fixture['outbound']->count, 'recovery schedules deterministic delivery; it does not send inline' );

		$delivered = $fixture['bridge']->process( 1001 );
		$this->assertSame( 'sent', $delivered['state'] );
		$this->assertSame( 1, $fixture['outbound']->count );
		$this->assertCount( 0, $fixture['provider']->seen, 'saved answer delivery must not regenerate even at the model-attempt limit' );
	}

	public function test_retention_prunes_sent_state_and_only_its_complete_outbound_claim(): void {
		$fixture = $this->worker_fixture();
		$fixture['bridge']->capture( $fixture['message'] );
		$sent = $fixture['bridge']->process( 1001 );
		$state_key = FluentMessagingAiSettings::STATE_PREFIX . hash( 'sha256', 'message:1001' );
		$sent['updated_at'] = time() - FluentMessagingBridge::RETENTION_AGE - 1;
		update_option( $state_key, $sent, false );
		update_option( $sent['outbound_claim_option'], array( 'state' => 'pending' ), false );
		$this->assertNotEmpty( $GLOBALS['wpdb']->get_results( 'SELECT option_name, option_value FROM wp_options' ) );

		$fixture['bridge']->recover_and_cleanup();
		$this->assertNotNull( FluentMessagingBridge::state( 1001 ), 'ambiguous outbound claim must retain its bridge pointer' );
		update_option( $sent['outbound_claim_option'], array( 'state' => 'complete', 'result' => array( 'message_id' => 2001 ) ), false );
		$fixture['bridge']->recover_and_cleanup();
		$this->assertNull( FluentMessagingBridge::state( 1001 ) );
		$this->assertFalse( get_option( $sent['outbound_claim_option'], false ) );
	}

	public function test_provider_throw_restores_ambient_identity_and_never_sends(): void {
		$provider = new class implements \WickedEvolutions\Mycelium\Loop\ProviderSeam {
			public function is_available() { return true; }
			public function generate( \WickedEvolutions\Mycelium\Loop\PromptSpec $spec ) { throw new RuntimeException( 'provider exploded' ); }
			public function model_id() { return 'fake/throw'; }
		};
		$fixture = $this->worker_fixture( $provider );
		$fixture['bridge']->capture( $fixture['message'] );
		$GLOBALS['wp_test_cron'] = array(); // WP-Cron removes the event before invoking the callback.
		$result = $fixture['bridge']->process( 1001 );

		$this->assertSame( 'failed-retryable', $result['state'] );
		$this->assertSame( 0, $fixture['outbound']->count );
		$this->assertSame( 7, get_current_user_id() );
		$this->assertNull( PrincipalRuntime::current() );
	}

	public function test_capture_time_config_drift_rejects_before_session_or_model(): void {
		$fixture = $this->worker_fixture();
		$fixture['bridge']->capture( $fixture['message'] );
		FluentMessagingAiSettings::set( array( 'enabled' => true, 'ai_sender_user_id' => 99, 'agent_slug' => 'different-agent' ) );
		$result = $fixture['bridge']->process( 1001 );

		$this->assertSame( 'rejected', $result['state'] );
		$this->assertSame( 'capture_config_changed', $result['error_code'] );
		$this->assertNull( Document::find_by_slug( ChatSession::DOC_TYPE, 'fluent-messaging-thread-77' ) );
		$this->assertSame( 0, $fixture['outbound']->count );
	}

	public function test_busy_duplicate_never_mutates_owner_state_even_when_retry_event_is_duplicate(): void {
		$fixture = $this->worker_fixture();
		$session = Document::create( array(
			'doc_type' => ChatSession::DOC_TYPE, 'slug' => 'fluent-messaging-thread-77',
			'title' => 'Member session', 'status' => 'active', 'source' => 'system', 'content' => '',
			'metadata' => array(
				'surface' => 'member', 'thread_id' => 77, 'member_user_id' => 10,
				'ai_sender_user_id' => 99, 'agent_slug' => 'helena-course-guide',
				'engine_session' => 'fm_' . str_repeat( 'a', 60 ), 'status' => ChatSession::STATUS_OPEN, 'turn_count' => 0,
			),
		) );
		$owner = new ChatSessionLease();
		$lease = $owner->acquire( (int) $session->id );
		$this->assertFalse( is_wp_error( $lease ) );
		$fixture['bridge']->capture( $fixture['message'] ); // already schedules the same event/args.

		$busy = $fixture['bridge']->process( 1001 );
		$this->assertSame( 'queued', $busy['state'] );
		$this->assertSame( 'queued', FluentMessagingBridge::state( 1001 )['state'] );
		$this->assertSame( 0, $fixture['outbound']->count );
		$this->assertTrue( $owner->release( $lease ) );

		$completed = $fixture['bridge']->process( 1001 );
		$this->assertSame( 'sent', $completed['state'] );
		$this->assertSame( 1, $fixture['outbound']->count );
	}

	/** Build a real TurnEngine/session/lease worker fixture with fake model + outbound registry door. */
	private function worker_fixture( $provider = null ): array {
		$this->assertTrue( function_exists( 'wpFluent' ), 'Fluent messaging DB test seam must be loaded.' );
		$reflection = new ReflectionClass( CockpitChatTest::class );
		$helper = $reflection->newInstanceWithoutConstructor();
		$method = $reflection->getMethod( 'kl_wpdb' );
		$GLOBALS['wpdb'] = $method->invoke( $helper );
		$GLOBALS['_test_current_user_id'] = 7;
		$GLOBALS['_test_user_caps'] = array( 'read', 'manage_options' );
		$GLOBALS['wp_test_users'] = array(
			7  => (object) array( 'ID' => 7, 'display_name' => 'Ambient' ),
			10 => (object) array( 'ID' => 10, 'display_name' => 'Member A' ),
			99 => (object) array( 'ID' => 99, 'display_name' => 'Helena Willow AI' ),
		);
		$GLOBALS['myc_messaging_profiles'] = array(
			array( 'user_id' => 10, 'status' => 'active' ),
			array( 'user_id' => 99, 'status' => 'active' ),
		);
		$GLOBALS['myc_messaging_tables'] = array(
			'fcom_chat_threads' => array( array( 'id' => 77, 'space_id' => null, 'status' => 'active' ) ),
			'fcom_chat_thread_users' => array(
				array( 'thread_id' => 77, 'user_id' => 10, 'status' => 'active' ),
				array( 'thread_id' => 77, 'user_id' => 99, 'status' => 'active' ),
			),
			'fcom_chat_messages' => array( array( 'id' => 1001, 'thread_id' => 77, 'user_id' => 10, 'text' => 'How am I doing?' ) ),
		);

		foreach ( array_keys( SelfDataPolicy::ABILITIES ) as $slug ) {
			( new Registrar( 'community', 'fluent-community', array( 'capability' => 'read' ) ) )->read( $slug, array(
				'label' => 'Member self data', 'description' => 'Read member self data.',
				'callback' => static function () { return array( 'ok' => true ); },
			) );
		}
		$outbound = new class {
			public $count = 0;
			public $current_user_id = 0;
			public $member_user_id = 0;
			public $ai_sender_user_id = 0;
			public $result = null;
		};
		( new Registrar( 'messaging', 'fluent-messaging', array( 'capability' => 'read' ) ) )->write( 'fluent-messaging/send-message', array(
			'label' => 'Send', 'description' => 'Native outbound seam.',
			'callback' => static function () use ( $outbound ) {
				++$outbound->count;
				$outbound->current_user_id = get_current_user_id();
				$principals = PrincipalRuntime::current();
				$outbound->member_user_id = $principals ? $principals->member_user_id() : 0;
				$outbound->ai_sender_user_id = $principals ? $principals->ai_sender_user_id() : 0;
				return null !== $outbound->result ? $outbound->result : array(
					'message_id' => 2001, 'delivery_state' => 'dispatched', 'warnings' => array(),
				);
			},
		) );

		$expected = array_keys( SelfDataPolicy::ABILITIES );
		Document::create( array(
			'doc_type' => Agent::DOC_TYPE, 'slug' => 'helena-course-guide', 'title' => 'Helena course guide',
			'status' => 'active', 'source' => 'operator', 'content' => 'Member course guide.',
			'metadata' => array(
				'name' => 'helena-course-guide', 'role' => 'Answer member course questions.',
				'allowed_abilities' => $expected, 'denied_abilities' => array(), 'resolved_scope' => $expected,
				'unknown_abilities' => array(), 'assigned_skills' => array(), 'approval_policy' => 'read-only',
				'surfaces' => array( 'member' ), 'budget' => array( 'max_turns' => 3, 'max_cost' => null, 'max_tool_calls' => 7, 'max_wall_seconds' => 30 ),
			),
		) );
		FluentMessagingAiSettings::set( array( 'enabled' => true, 'ai_sender_user_id' => 99, 'agent_slug' => 'helena-course-guide' ) );
		\WickedEvolutions\Mycelium\Settings\ModelSettings::set_default_model( 'test/model' );
		$sink = new MemorySink();
		( new ActivityListener( $sink ) )->register();
		$provider = $provider instanceof \WickedEvolutions\Mycelium\Loop\ProviderSeam
			? $provider
			: new FakeProvider( array( new ProviderResult( 'You are on track.' ) ) );
		$bridge = new FluentMessagingBridge( $provider );
		$bridge->register();

		return array(
			'bridge' => $bridge, 'outbound' => $outbound, 'provider' => $provider,
			'message' => (object) array( 'id' => 1001, 'thread_id' => 77, 'user_id' => 10, 'text' => 'How am I doing?' ),
			'sink' => $sink,
		);
	}
}
