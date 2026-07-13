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
use WickedEvolutions\Mycelium\Loop\ToolCall;
use WickedEvolutions\Mycelium\Observability\ActivityListener;
use WickedEvolutions\Mycelium\Observability\MemorySink;
use WickedEvolutions\Mycelium\Settings\FluentMessagingAiSettings;

require_once __DIR__ . '/FluentMessagingAbilitiesTest.php';
require_once __DIR__ . '/CockpitChatTest.php';

final class FluentMessagingBridgeTest extends TestCase {

	protected function setUp(): void {
		if ( ! function_exists( 'fluent_abilities_messaging_cleanup_completed_requests' ) ) {
			require_once dirname( __DIR__, 2 ) . '/includes/abilities/fluent/includes/messaging/support.php';
		}
		$GLOBALS['_wp_options_store'] = array();
		$GLOBALS['wp_test_cron']      = array();
		$GLOBALS['_wp_registered_abilities'] = array();
		$GLOBALS['_wp_test_action_callbacks'] = array();
		$GLOBALS['_test_set_current_users'] = array();
		$GLOBALS['_wp_test_fail_delete_option'] = array();
		$GLOBALS['myc_messaging_claim_query_throw'] = false;
		$GLOBALS['myc_messaging_before_claim_cas'] = null;
		$GLOBALS['myc_messaging_before_config_cas'] = null;
		$GLOBALS['myc_messaging_fail_config_cas'] = false;
		$GLOBALS['_wp_test_stale_option_cache'] = array();
		$reflection = new ReflectionClass( CockpitChatTest::class );
		$helper = $reflection->newInstanceWithoutConstructor();
		$GLOBALS['wpdb'] = $reflection->getMethod( 'kl_wpdb' )->invoke( $helper );
		PrincipalRuntime::reset();
		$held = new ReflectionProperty( ChatSessionLease::class, 'held' );
		$held->setValue( null, array() );
	}

	public function test_bridge_is_disabled_and_unconfigured_by_default(): void {
		$this->assertSame(
			array( 'schema_version' => 1, 'revision' => 0, 'enabled' => false, 'ai_sender_user_id' => 0, 'agent_slug' => '' ),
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
		$this->store_config( array(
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
		$this->store_config( array(
			'enabled' => true, 'ai_sender_user_id' => 91, 'agent_slug' => 'helena-willow-ai',
		) );
		( new FluentMessagingBridge() )->capture( (object) array( 'id' => 1002, 'thread_id' => 77, 'user_id' => 91 ) );
		$this->assertNull( FluentMessagingBridge::state( 1002 ) );
		$this->assertSame( array(), $GLOBALS['wp_test_cron'] );
	}

	public function test_only_explicit_safe_failure_can_be_manually_requeued(): void {
		$this->store_config( array(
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
		$this->assertStringContainsString( "'mycelium_fm_'", $source );
		if ( function_exists( 'wp_abilities_settings_option_access_policy' ) ) {
			$this->assertFalse( wp_abilities_settings_option_access_policy( FluentMessagingAiSettings::OPTION )['read'] );
			$this->assertFalse( wp_abilities_settings_option_access_policy( FluentMessagingAiSettings::STATE_PREFIX . 'anything' )['delete'] );
			$this->assertFalse( wp_abilities_settings_option_access_policy( 'mycelium_fm_request_' . str_repeat( 'a', 64 ) )['read'] );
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

	public function test_configuration_revision_is_monotonic_and_noop_is_stable(): void {
		$a1 = $this->store_config( array( 'enabled' => false, 'ai_sender_user_id' => 91, 'agent_slug' => 'agent-a' ) );
		$this->assertSame( 1, $a1['revision'] );
		$this->assertSame( $a1, $this->store_config( array( 'agent_slug' => 'agent-a' ) ) );
		$b = $this->store_config( array( 'agent_slug' => 'agent-b' ) );
		$a2 = $this->store_config( array( 'agent_slug' => 'agent-a' ) );
		$this->assertSame( 2, $b['revision'] );
		$this->assertSame( 3, $a2['revision'], 'A -> B -> A must not revive the first A generation.' );
	}

	public function test_configuration_cas_rebases_partial_input_and_rejects_malformed_or_exhausted_records(): void {
		$this->store_config( array( 'enabled' => false, 'ai_sender_user_id' => 91, 'agent_slug' => 'agent-a' ) );
		$GLOBALS['myc_messaging_before_config_cas'] = static function () {
			update_option( FluentMessagingAiSettings::OPTION, array(
				'schema_version' => 1, 'revision' => 2, 'enabled' => false,
				'ai_sender_user_id' => 92, 'agent_slug' => 'concurrent-agent',
			), false );
		};
		$rebased = $this->store_config( array( 'enabled' => true ) );
		$this->assertSame( 3, $rebased['revision'] );
		$this->assertSame( 92, $rebased['ai_sender_user_id'] );
		$this->assertSame( 'concurrent-agent', $rebased['agent_slug'] );

		update_option( FluentMessagingAiSettings::OPTION, 'forged-record', false );
		$malformed = FluentMessagingAiSettings::set( array( 'enabled' => false ) );
		$this->assertTrue( is_wp_error( $malformed ) );
		$this->assertSame( 'mycelium_member_messaging_record_invalid', $malformed->get_error_code() );
		$malformed_generation = array(
			'schema_version' => 1, 'revision' => '2', 'enabled' => false,
			'ai_sender_user_id' => 92, 'agent_slug' => 'concurrent-agent',
		);
		update_option( FluentMessagingAiSettings::OPTION, $malformed_generation, false );
		$modern = FluentMessagingAiSettings::set( array( 'agent_slug' => 'agent-a' ) );
		$this->assertTrue( is_wp_error( $modern ) );
		$this->assertSame( 'mycelium_member_messaging_record_invalid', $modern->get_error_code() );
		$this->assertSame( $malformed_generation, get_option( FluentMessagingAiSettings::OPTION ) );

		update_option( FluentMessagingAiSettings::OPTION, array(
			'schema_version' => 1, 'revision' => PHP_INT_MAX, 'enabled' => false,
			'ai_sender_user_id' => 92, 'agent_slug' => 'concurrent-agent',
		), false );
		$overflow = FluentMessagingAiSettings::set( array( 'agent_slug' => 'new-agent' ) );
		$this->assertTrue( is_wp_error( $overflow ) );
		$this->assertSame( 'mycelium_member_messaging_revision_exhausted', $overflow->get_error_code() );
	}

	public function test_enabled_configuration_rechecks_readiness_after_cas_rebase_and_bounds_conflicts(): void {
		$this->store_config( array( 'enabled' => true, 'ai_sender_user_id' => 91, 'agent_slug' => 'agent-a' ) );
		$GLOBALS['myc_messaging_before_config_cas'] = static function () {
			update_option( FluentMessagingAiSettings::OPTION, array(
				'schema_version' => 1, 'revision' => 2, 'enabled' => true,
				'ai_sender_user_id' => 92, 'agent_slug' => 'concurrent-agent',
			), false );
		};
		$checks = 0;
		$result = FluentMessagingAiSettings::set( array( 'ai_sender_user_id' => 93 ), static function () use ( &$checks ) {
			++$checks;
			return array( 'ready' => true, 'issues' => array() );
		} );
		$this->assertFalse( is_wp_error( $result ) );
		$this->assertSame( 2, $checks );
		$this->assertSame( 3, $result['revision'] );
		$this->assertSame( 'concurrent-agent', $result['agent_slug'] );

		$GLOBALS['myc_messaging_fail_config_cas'] = true;
		$conflict = FluentMessagingAiSettings::set( array( 'ai_sender_user_id' => 94 ), static function () {
			return array( 'ready' => true, 'issues' => array() );
		} );
		$this->assertTrue( is_wp_error( $conflict ) );
		$this->assertSame( 'mycelium_member_messaging_write_conflict', $conflict->get_error_code() );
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

		$session = Document::find( (int) $result['chat_session_id'] );
		$this->assertNotNull( $session );
		$this->assertStringStartsWith( 'fluent-messaging-thread-77-', $session->slug );
		$this->assertLessThanOrEqual( 64, strlen( $session->metadata['engine_session'] ) );
		$this->assertSame( 1001, $session->metadata['last_inbound_message_id'] );
		$this->assertSame( 2001, $session->metadata['last_outbound_message_id'] );

		$replay = $bridge->process( 1001 );
		$this->assertSame( 'sent', $replay['state'] );
		$this->assertSame( 1, $fixture['outbound']->count, 'duplicate cron delivery must not call outbound twice' );
		$this->assertSame( 7, get_current_user_id() );
	}

	public function test_overlength_input_uses_fixed_provider_free_reply_and_5000_uses_model(): void {
		$fixture = $this->worker_fixture();
		$GLOBALS['myc_messaging_tables']['fcom_chat_messages'][0]['text'] = str_repeat( 'a', 5001 );
		$fixture['bridge']->capture( $fixture['message'] );
		$result = $fixture['bridge']->process( 1001 );
		$this->assertSame( 'sent', $result['state'] );
		$this->assertSame( 'input_too_long', $result['response_kind'] );
		$this->assertSame( FluentMessagingBridge::INPUT_TOO_LONG_REPLY, $fixture['outbound']->text );
		$this->assertCount( 0, $fixture['provider']->seen );
		$this->assertSame( hash( 'sha256', str_repeat( 'a', 5001 ) ), $result['inbound_sha256'] );
		$this->assertArrayNotHasKey( 'text', $result );
		$fixture['bridge']->process( 1001 );
		$this->assertSame( 1, $fixture['outbound']->count );

		delete_option( FluentMessagingAiSettings::STATE_PREFIX . hash( 'sha256', 'message:1001' ) );
		$fixture = $this->worker_fixture();
		$GLOBALS['myc_messaging_tables']['fcom_chat_messages'][0]['text'] = str_repeat( 'b', 5000 );
		$fixture['bridge']->capture( $fixture['message'] );
		$this->assertSame( 'sent', $fixture['bridge']->process( 1001 )['state'] );
		$this->assertCount( 1, $fixture['provider']->seen );
	}

	public function test_empty_nonstring_and_unicode_whitespace_input_are_silent(): void {
		foreach ( array( '', null, " \t\n", "\u{2003}\u{00A0}" ) as $text ) {
			$fixture = $this->worker_fixture();
			$GLOBALS['myc_messaging_tables']['fcom_chat_messages'][0]['text'] = $text;
			$fixture['bridge']->capture( $fixture['message'] );
			$result = $fixture['bridge']->process( 1001 );
			$this->assertSame( 'rejected', $result['state'] );
			$this->assertSame( 'message_text_invalid', $result['error_code'] );
			$this->assertSame( 0, $fixture['outbound']->count );
			$this->assertCount( 0, $fixture['provider']->seen );
		}
	}

	public function test_overlength_input_mutated_before_send_is_silently_rejected(): void {
		$fixture = $this->worker_fixture();
		$GLOBALS['myc_messaging_tables']['fcom_chat_messages'][0]['text'] = str_repeat( 'x', 5001 );
		add_action( 'set_current_user', static function () {
			if ( 99 === get_current_user_id() ) {
				$GLOBALS['myc_messaging_tables']['fcom_chat_messages'][0]['text'] = 'now valid';
			}
		} );
		$fixture['bridge']->capture( $fixture['message'] );
		$result = $fixture['bridge']->process( 1001 );
		$this->assertSame( 'rejected', $result['state'] );
		$this->assertSame( 'final_message_text_changed', $result['error_code'] );
		$this->assertSame( 0, $fixture['outbound']->count );
		$this->assertCount( 0, $fixture['provider']->seen );
	}

	public function test_oversized_model_output_falls_back_once_without_regeneration(): void {
		$provider = new FakeProvider( array( new ProviderResult( str_repeat( 'z', 5001 ) ) ) );
		$fixture = $this->worker_fixture( $provider );
		$fixture['bridge']->capture( $fixture['message'] );
		$result = $fixture['bridge']->process( 1001 );
		$this->assertSame( 'sent', $result['state'] );
		$this->assertSame( 'output_too_long', $result['response_kind'] );
		$this->assertSame( FluentMessagingBridge::OUTPUT_TOO_LONG_REPLY, $fixture['outbound']->text );
		$this->assertCount( 1, $provider->seen );
		$transcript = Document::find( (int) $result['transcript_id'] );
		$this->assertNotNull( $transcript );
		$this->assertStringNotContainsString( str_repeat( 'z', 5001 ), $transcript->content );
		$this->assertSame( FluentMessagingBridge::OUTPUT_TOO_LONG_REPLY, $transcript->metadata['turns'][0]['text'] );
		$fixture['bridge']->process( 1001 );
		$this->assertCount( 1, $provider->seen );
		$this->assertSame( 1, $fixture['outbound']->count );
	}

	public function test_budget_exhaustion_is_terminal_and_does_not_rebill(): void {
		$provider = new FakeProvider( array( new ProviderResult(
			'costly', array(), null, array( 'prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2 )
		) ) );
		$fixture = $this->worker_fixture( $provider, 1 );
		$fixture['bridge']->capture( $fixture['message'] );
		$result = $fixture['bridge']->process( 1001 );
		$this->assertSame( 'rejected', $result['state'] );
		$this->assertSame( 'max_cost', $result['error_code'] );
		$this->assertCount( 1, $provider->seen );
		$fixture['bridge']->process( 1001 );
		$this->assertCount( 1, $provider->seen );
		$this->assertSame( 0, $fixture['outbound']->count );
	}

	public function test_turn_budget_exhaustion_is_terminal_and_does_not_rebill(): void {
		$ability = array_key_first( SelfDataPolicy::ABILITIES );
		$provider = new FakeProvider( array(
			new ProviderResult( 'working', array( new ToolCall( $ability ) ) ),
			new ProviderResult( 'working', array( new ToolCall( $ability ) ) ),
			new ProviderResult( 'working', array( new ToolCall( $ability ) ) ),
		) );
		$fixture = $this->worker_fixture( $provider );
		$fixture['bridge']->capture( $fixture['message'] );
		$result = $fixture['bridge']->process( 1001 );
		$this->assertSame( 'rejected', $result['state'] );
		$this->assertSame( 'max_turns', $result['error_code'] );
		$this->assertCount( 3, $provider->seen );
		$fixture['bridge']->process( 1001 );
		$this->assertCount( 3, $provider->seen );
		$this->assertSame( 0, $fixture['outbound']->count );
	}

	public function test_member_agent_requires_strict_bounded_integer_max_cost(): void {
		foreach ( array( null, 0, 1.5, '4000', FluentMessagingBridge::MEMBER_MAX_COST_TOKENS + 1 ) as $cost ) {
			$fixture = $this->worker_fixture();
			$agent = Document::find_by_slug( Agent::DOC_TYPE, 'helena-course-guide' );
			$meta = $agent->metadata;
			$meta['budget']['max_cost'] = $cost;
			Document::update( (int) $agent->id, array( 'metadata' => $meta ), false, (int) $agent->version );
			$readiness = $fixture['bridge']->readiness();
			$this->assertFalse( $readiness['ready'] );
			$this->assertContains( 'agent_contract_invalid', $readiness['issues'] );
		}
	}

	public function test_config_generation_rotation_creates_distinct_same_thread_session(): void {
		$fixture = $this->worker_fixture();
		$fixture['bridge']->capture( $fixture['message'] );
		$a = $fixture['bridge']->process( 1001 );
		$session_a = Document::find( (int) $a['chat_session_id'] );

		$GLOBALS['wp_test_users'][98] = (object) array( 'ID' => 98, 'display_name' => 'Rotated AI' );
		$GLOBALS['myc_messaging_profiles'][] = array( 'user_id' => 98, 'status' => 'active' );
		$GLOBALS['myc_messaging_tables']['fcom_chat_thread_users'][1]['user_id'] = 98;
		$this->store_config( array( 'enabled' => true, 'ai_sender_user_id' => 98, 'agent_slug' => 'helena-course-guide' ) );
		$GLOBALS['myc_messaging_tables']['fcom_chat_messages'][] = array( 'id' => 1002, 'thread_id' => 77, 'user_id' => 10, 'text' => 'Second turn' );
		$fixture['bridge']->capture( (object) array( 'id' => 1002, 'thread_id' => 77, 'user_id' => 10 ) );
		$b = $fixture['bridge']->process( 1002 );
		$session_b = Document::find( (int) $b['chat_session_id'] );

		$this->assertSame( 'sent', $b['state'] );
		$this->assertNotSame( $session_a->id, $session_b->id );
		$this->assertNotSame( $session_a->slug, $session_b->slug );
		$this->assertNotSame( $session_a->metadata['engine_session'], $session_b->metadata['engine_session'] );
		$this->assertNotSame( $a['transcript_id'], $b['transcript_id'] );
	}

	public function test_agent_only_rotation_creates_a_distinct_same_thread_generation(): void {
		$fixture = $this->worker_fixture();
		$fixture['bridge']->capture( $fixture['message'] );
		$a = $fixture['bridge']->process( 1001 );
		$session_a = Document::find( (int) $a['chat_session_id'] );

		$expected = array_keys( SelfDataPolicy::ABILITIES );
		Document::create( array(
			'doc_type' => Agent::DOC_TYPE, 'slug' => 'rotated-course-guide', 'title' => 'Rotated course guide',
			'status' => 'active', 'source' => 'operator', 'content' => 'Rotated member course guide.',
			'metadata' => array(
				'name' => 'rotated-course-guide', 'role' => 'Answer member course questions.',
				'allowed_abilities' => $expected, 'denied_abilities' => array(), 'resolved_scope' => $expected,
				'unknown_abilities' => array(), 'assigned_skills' => array(), 'approval_policy' => 'read-only',
				'surfaces' => array( 'member' ), 'budget' => array( 'max_turns' => 3, 'max_cost' => 4000, 'max_tool_calls' => 7, 'max_wall_seconds' => 30 ),
			),
		) );
		$this->store_config( array( 'agent_slug' => 'rotated-course-guide' ) );
		$GLOBALS['myc_messaging_tables']['fcom_chat_messages'][] = array( 'id' => 1002, 'thread_id' => 77, 'user_id' => 10, 'text' => 'Second turn' );
		$fixture['bridge']->capture( (object) array( 'id' => 1002, 'thread_id' => 77, 'user_id' => 10 ) );
		$b = $fixture['bridge']->process( 1002 );
		$session_b = Document::find( (int) $b['chat_session_id'] );

		$this->assertSame( 'sent', $b['state'] );
		$this->assertNotSame( $session_a->id, $session_b->id );
		$this->assertNotSame( $session_a->metadata['engine_session'], $session_b->metadata['engine_session'] );
		$this->assertNotSame( $a['transcript_id'], $b['transcript_id'] );
	}

	public function test_agent_document_version_drift_before_send_yields_zero_outbound(): void {
		$fixture = $this->worker_fixture();
		$agent = Document::find_by_slug( Agent::DOC_TYPE, 'helena-course-guide' );
		$id = (int) $agent->id;
		$version = (int) $agent->version;
		$meta = $agent->metadata;
		add_action( 'set_current_user', static function () use ( $id, $version, $meta ) {
			if ( 99 === get_current_user_id() ) {
				Document::update( $id, array( 'metadata' => $meta, 'change_summary' => 'Concurrent agent edit.' ), false, $version );
			}
		} );
		$fixture['bridge']->capture( $fixture['message'] );
		$result = $fixture['bridge']->process( 1001 );
		$this->assertSame( 'rejected', $result['state'] );
		$this->assertSame( 'final_config_or_agent_changed', $result['error_code'] );
		$this->assertSame( 0, $fixture['outbound']->count );
		$this->assertCount( 1, $fixture['provider']->seen );
	}

	public function test_numeric_string_session_metadata_is_not_accepted_as_exact_identity(): void {
		$fixture = $this->worker_fixture();
		$fixture['bridge']->capture( $fixture['message'] );
		$first = $fixture['bridge']->process( 1001 );
		$session = Document::find( (int) $first['chat_session_id'] );
		$meta = $session->metadata;
		$meta['thread_id'] = '77';
		Document::update( (int) $session->id, array( 'metadata' => $meta ), false, (int) $session->version );

		$GLOBALS['myc_messaging_tables']['fcom_chat_messages'][] = array( 'id' => 1002, 'thread_id' => 77, 'user_id' => 10, 'text' => 'Second turn' );
		$fixture['bridge']->capture( (object) array( 'id' => 1002, 'thread_id' => 77, 'user_id' => 10 ) );
		$GLOBALS['wp_test_cron'] = array();
		$second = $fixture['bridge']->process( 1002 );
		$this->assertSame( 'failed-retryable', $second['state'] );
		$this->assertSame( 'bridge_session_mismatch', $second['error_code'] );
		$this->assertSame( 1, $fixture['outbound']->count );
		$this->assertCount( 1, $fixture['provider']->seen );
	}

	public function test_numeric_string_generated_state_identity_is_rejected_before_send(): void {
		$fixture = $this->worker_fixture();
		$fixture['outbound']->result = new WP_Error( 'temporary_send_failure', 'retry later' );
		$fixture['bridge']->capture( $fixture['message'] );
		$GLOBALS['wp_test_cron'] = array();
		$this->assertSame( 'failed-retryable', $fixture['bridge']->process( 1001 )['state'] );
		$key = FluentMessagingAiSettings::STATE_PREFIX . hash( 'sha256', 'message:1001' );
		$forged = get_option( $key );
		$forged['state'] = 'generated';
		$forged['thread_id'] = '77';
		update_option( $key, $forged, false );
		$fixture['outbound']->result = null;
		$fixture['outbound']->count = 0;

		$result = $fixture['bridge']->process( 1001 );
		$this->assertSame( 'rejected', $result['state'] );
		$this->assertSame( 'message_binding_changed', $result['error_code'] );
		$this->assertSame( 0, $fixture['outbound']->count );
		$this->assertCount( 1, $fixture['provider']->seen );
	}

	public function test_a_to_b_to_a_revision_rejects_stale_captured_work(): void {
		$fixture = $this->worker_fixture();
		$captured = FluentMessagingAiSettings::get();
		$fixture['bridge']->capture( $fixture['message'] );
		$b = $this->store_config( array( 'agent_slug' => 'agent-b' ) );
		$a2 = $this->store_config( array( 'agent_slug' => 'helena-course-guide' ) );
		$this->assertSame( $captured['revision'] + 1, $b['revision'] );
		$this->assertSame( $captured['revision'] + 2, $a2['revision'] );
		$result = $fixture['bridge']->process( 1001 );
		$this->assertSame( 'rejected', $result['state'] );
		$this->assertSame( 'capture_config_changed', $result['error_code'] );
		$this->assertCount( 0, $fixture['provider']->seen );
	}

	public function test_authoritative_config_read_ignores_stale_local_option_cache(): void {
		$provider = new class implements \WickedEvolutions\Mycelium\Loop\ProviderSeam {
			public $count = 0;
			public function is_available() { return true; }
			public function generate( \WickedEvolutions\Mycelium\Loop\PromptSpec $spec ) {
				++$this->count;
				$old = $GLOBALS['_wp_options_store'][ FluentMessagingAiSettings::OPTION ];
				$GLOBALS['_wp_test_stale_option_cache'][ FluentMessagingAiSettings::OPTION ] = $old;
				$next = $old;
				$next['revision']++;
				$next['agent_slug'] = 'rotated-agent';
				$GLOBALS['_wp_options_store'][ FluentMessagingAiSettings::OPTION ] = $next;
				return new ProviderResult( 'stale generation must not send' );
			}
			public function model_id() { return 'fake/config-rotation'; }
		};
		$fixture = $this->worker_fixture( $provider );
		$old = FluentMessagingAiSettings::get();
		$fixture['bridge']->capture( $fixture['message'] );
		$result = $fixture['bridge']->process( 1001 );
		$this->assertSame( 'rejected', $result['state'] );
		$this->assertSame( 'pre_send_config_changed', $result['error_code'] );
		$this->assertSame( 1, $provider->count );
		$this->assertSame( $old, FluentMessagingAiSettings::get(), 'The simulated local option cache remains stale after the concurrent rotation.' );
		$this->assertSame( 0, $fixture['outbound']->count );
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
		$GLOBALS['wp_test_cron'] = array(); // WP-Cron removes the event before invoking the callback.
		$fixture['outbound']->result = new WP_Error( 'temporary_send_failure', 'retry later' );
		$generated = $fixture['bridge']->process( 1001 );
		$this->assertSame( 'failed-retryable', $generated['state'] );
		$fixture['outbound']->result = null;
		$key = FluentMessagingAiSettings::STATE_PREFIX . hash( 'sha256', 'message:1001' );
		$state = get_option( $key );
		$state['state'] = 'generated';
		$state['attempts'] = FluentMessagingBridge::MAX_ATTEMPTS;
		$state['updated_at'] = time() - FluentMessagingBridge::RECOVERY_AGE - 1;
		update_option( $key, $state, false );
		$GLOBALS['wp_test_cron'] = array();

		$recovered = $fixture['bridge']->recover_message( 1001 );
		$this->assertSame( 'generated', $recovered['state'] );
		$this->assertSame( 'You are on track.', $recovered['answer'] );
		$this->assertCount( 1, $GLOBALS['wp_test_cron'] );
		$this->assertSame( 1, $fixture['outbound']->count, 'recovery schedules deterministic delivery; it does not send inline' );

		$delivered = $fixture['bridge']->process( 1001 );
		$this->assertSame( 'sent', $delivered['state'] );
		$this->assertSame( 2, $fixture['outbound']->count );
		$this->assertCount( 1, $fixture['provider']->seen, 'saved answer delivery must not regenerate even at the model-attempt limit' );
	}

	public function test_stale_incomplete_generated_state_is_quarantined(): void {
		$fixture = $this->worker_fixture();
		$fixture['bridge']->capture( $fixture['message'] );
		$key = FluentMessagingAiSettings::STATE_PREFIX . hash( 'sha256', 'message:1001' );
		$state = get_option( $key );
		$state['state'] = 'generated';
		$state['answer'] = 'partial without a request key';
		$state['updated_at'] = time() - FluentMessagingBridge::RECOVERY_AGE - 1;
		update_option( $key, $state, false );

		$result = $fixture['bridge']->recover_message( 1001 );
		$this->assertSame( 'reconciliation-required', $result['state'] );
		$this->assertSame( 'stale_generated_state_incomplete', $result['error_code'] );
		$this->assertSame( 0, $fixture['outbound']->count );
		$this->assertCount( 0, $fixture['provider']->seen );
	}

	public function test_stale_fully_bound_pre_provider_input_fallback_is_recoverable(): void {
		$fixture = $this->worker_fixture();
		$GLOBALS['myc_messaging_tables']['fcom_chat_messages'][0]['text'] = str_repeat( 'r', 5001 );
		$fixture['bridge']->capture( $fixture['message'] );
		$sent = $fixture['bridge']->process( 1001 );
		$this->assertSame( 'sent', $sent['state'] );

		$key = FluentMessagingAiSettings::STATE_PREFIX . hash( 'sha256', 'message:1001' );
		$running = $sent;
		$running['state'] = 'running';
		$running['provider_attempted'] = false;
		$running['answer'] = '';
		$running['updated_at'] = time() - FluentMessagingBridge::RECOVERY_AGE - 1;
		foreach ( array( 'response_kind', 'outbound_request_key', 'outbound_claim_option', 'outbound_message_id', 'delivery_state', 'completed_at' ) as $field ) {
			unset( $running[ $field ] );
		}
		update_option( $key, $running, false );
		$GLOBALS['wp_test_cron'] = array();
		$fixture['outbound']->count = 0;

		$recovered = $fixture['bridge']->recover_message( 1001 );
		$this->assertSame( 'running', $recovered['state'] );
		$this->assertCount( 1, $GLOBALS['wp_test_cron'] );
		$delivered = $fixture['bridge']->process( 1001 );
		$this->assertSame( 'sent', $delivered['state'] );
		$this->assertSame( 'input_too_long', $delivered['response_kind'] );
		$this->assertCount( 0, $fixture['provider']->seen );
		$this->assertSame( 1, $fixture['outbound']->count );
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
		$malformed = array( 'state' => 'complete', 'result' => array( 'message_id' => 2001 ) );
		update_option( $sent['outbound_claim_option'], $malformed, false );
		$fixture['bridge']->recover_and_cleanup();
		$this->assertNotNull( FluentMessagingBridge::state( 1001 ), 'malformed complete claim must retain its bridge pointer' );
		$young = $this->completed_claim( 'send-message', 77, time() - 60, time() - 30 );
		update_option( $sent['outbound_claim_option'], $young, false );
		$fixture['bridge']->recover_and_cleanup();
		$this->assertNotNull( FluentMessagingBridge::state( 1001 ), 'young complete claim must retain its bridge pointer' );
		$old = time() - FluentMessagingBridge::RETENTION_AGE - 1;
		update_option( $sent['outbound_claim_option'], $this->completed_claim( 'send-message', 77, $old - 1, $old ), false );
		$fixture['bridge']->recover_and_cleanup();
		$this->assertNull( FluentMessagingBridge::state( 1001 ) );
		$this->assertFalse( get_option( $sent['outbound_claim_option'], false ) );
	}

	public function test_generic_claim_cleanup_deletes_only_expired_canonical_complete_records(): void {
		$fixture = $this->worker_fixture();
		$now     = 2000000000;
		$old     = $now - FluentMessagingBridge::RETENTION_AGE - 1;
		$young   = $now - FluentMessagingBridge::RETENTION_AGE + 1;
		$names   = array(
			'send_old'    => 'mycelium_fm_request_' . str_repeat( '1', 64 ),
			'create_old'  => 'mycelium_fm_request_' . str_repeat( '2', 64 ),
			'young'       => 'mycelium_fm_request_' . str_repeat( '3', 64 ),
			'pending'     => 'mycelium_fm_request_' . str_repeat( '4', 64 ),
			'missing_time'=> 'mycelium_fm_request_' . str_repeat( '5', 64 ),
			'future'      => 'mycelium_fm_request_' . str_repeat( '6', 64 ),
			'malformed'   => 'mycelium_fm_request_' . str_repeat( '7', 64 ),
			'delete_fail' => 'mycelium_fm_request_' . str_repeat( '8', 64 ),
			'forged'      => 'mycelium_fm_request_' . str_repeat( '9', 64 ),
		);
		update_option( $names['send_old'], $this->completed_claim( 'send-message', 77, $old - 1, $old ), false );
		update_option( $names['create_old'], $this->completed_claim( 'create-thread', 0, $old - 1, $old ), false );
		update_option( $names['young'], $this->completed_claim( 'send-message', 77, $young - 1, $young ), false );
		$pending = $this->completed_claim( 'send-message', 77, $old - 1, $old );
		$pending['state'] = 'pending';
		update_option( $names['pending'], $pending, false );
		$missing = $this->completed_claim( 'send-message', 77, $old - 1, $old );
		unset( $missing['updated_at'] );
		update_option( $names['missing_time'], $missing, false );
		update_option( $names['future'], $this->completed_claim( 'send-message', 77, $now, $now + 60 ), false );
		update_option( $names['malformed'], array( 'state' => 'complete', 'updated_at' => $old ), false );
		update_option( $names['delete_fail'], $this->completed_claim( 'send-message', 77, $old - 1, $old ), false );
		$forged = $this->completed_claim( 'send-message', 77, $old - 1, $old );
		$forged['result'] = array( 'success' => false, 'forged' => true );
		update_option( $names['forged'], $forged, false );
		$GLOBALS['_wp_test_fail_delete_option'][ $names['delete_fail'] ] = true;

		$result = fluent_abilities_messaging_cleanup_completed_requests( FluentMessagingBridge::RETENTION_AGE, 50, $now );
		$this->assertSame( array( 'scanned' => 9, 'deleted' => 2, 'retained' => 7 ), $result );
		$this->assertNull( get_option( $names['send_old'], null ) );
		$this->assertNull( get_option( $names['create_old'], null ) );
		foreach ( array( 'young', 'pending', 'missing_time', 'future', 'malformed', 'delete_fail', 'forged' ) as $key ) {
			$this->assertNotNull( get_option( $names[ $key ], null ), $key . ' must be retained.' );
		}
	}

	public function test_claim_cleanup_is_bounded_continues_and_fails_closed_on_scan_error(): void {
		$fixture = $this->worker_fixture();
		$now     = 2000000000;
		$old     = $now - FluentMessagingBridge::RETENTION_AGE - 1;
		for ( $i = 1; $i <= 3; $i++ ) {
			update_option(
				'mycelium_fm_request_' . str_repeat( dechex( $i ), 64 ),
				$this->completed_claim( 'send-message', 77, $old - 1, $old ),
				false
			);
		}

		$first = fluent_abilities_messaging_cleanup_completed_requests( FluentMessagingBridge::RETENTION_AGE, 2, $now );
		$this->assertSame( array( 'scanned' => 2, 'deleted' => 2, 'retained' => 0 ), $first );
		$this->assertMatchesRegularExpression( '/\Amycelium_fm_request_[a-f0-9]{64}\z/', get_option( 'mycelium_fm_claim_cleanup_cursor', '' ) );
		$second = fluent_abilities_messaging_cleanup_completed_requests( FluentMessagingBridge::RETENTION_AGE, 2, $now );
		$this->assertSame( array( 'scanned' => 1, 'deleted' => 1, 'retained' => 0 ), $second );
		$this->assertSame( '', get_option( 'mycelium_fm_claim_cleanup_cursor', '' ) );

		$name = 'mycelium_fm_request_' . str_repeat( 'f', 64 );
		update_option( $name, $this->completed_claim( 'send-message', 77, $old - 1, $old ), false );
		$GLOBALS['myc_messaging_claim_query_throw'] = true;
		$this->assertSame(
			array( 'scanned' => 0, 'deleted' => 0, 'retained' => 0 ),
			fluent_abilities_messaging_cleanup_completed_requests( FluentMessagingBridge::RETENTION_AGE, 2, $now )
		);
		$this->assertNotNull( get_option( $name, null ) );
	}

	public function test_malformed_prefixed_rows_cannot_starve_later_canonical_claims(): void {
		$fixture = $this->worker_fixture();
		$now     = 2000000000;
		$old     = $now - FluentMessagingBridge::RETENTION_AGE - 1;
		$first   = 'mycelium_fm_request_1bad';
		$second  = 'mycelium_fm_request_2bad';
		$valid   = 'mycelium_fm_request_' . str_repeat( 'f', 64 );
		update_option( $first, array( 'state' => 'complete' ), false );
		update_option( $second, array( 'state' => 'pending' ), false );
		update_option( $valid, $this->completed_claim( 'send-message', 77, $old - 1, $old ), false );

		$this->assertSame(
			array( 'scanned' => 2, 'deleted' => 0, 'retained' => 2 ),
			fluent_abilities_messaging_cleanup_completed_requests( FluentMessagingBridge::RETENTION_AGE, 2, $now )
		);
		$this->assertSame( $second, get_option( 'mycelium_fm_claim_cleanup_cursor', '' ) );
		$this->assertSame(
			array( 'scanned' => 2, 'deleted' => 1, 'retained' => 1 ),
			fluent_abilities_messaging_cleanup_completed_requests( FluentMessagingBridge::RETENTION_AGE, 2, $now )
		);
		$this->assertNotNull( get_option( $first, null ) );
		$this->assertNotNull( get_option( $second, null ) );
		$this->assertNull( get_option( $valid, null ) );
	}

	public function test_failed_cursor_reset_wraps_and_nonterminal_bridge_pointer_protects_claim(): void {
		$fixture = $this->worker_fixture();
		$now     = 2000000000;
		$old     = $now - FluentMessagingBridge::RETENTION_AGE - 1;
		$cursor  = 'mycelium_fm_request_' . str_repeat( 'e', 64 );
		$higher  = 'mycelium_fm_request_' . str_repeat( 'f', 64 );
		$lower   = 'mycelium_fm_request_' . str_repeat( 'a', 64 );
		update_option( 'mycelium_fm_claim_cleanup_cursor', $cursor, false );
		$pending = $this->completed_claim( 'send-message', 77, $old - 1, $old );
		$pending['state'] = 'pending';
		update_option( $higher, $pending, false );
		$GLOBALS['_wp_test_fail_delete_option']['mycelium_fm_claim_cleanup_cursor'] = true;
		$this->assertSame(
			array( 'scanned' => 1, 'deleted' => 0, 'retained' => 1 ),
			fluent_abilities_messaging_cleanup_completed_requests( FluentMessagingBridge::RETENTION_AGE, 2, $now )
		);
		update_option( $lower, $this->completed_claim( 'send-message', 77, $old - 1, $old ), false );
		$this->assertSame(
			array( 'scanned' => 2, 'deleted' => 1, 'retained' => 1 ),
			fluent_abilities_messaging_cleanup_completed_requests( FluentMessagingBridge::RETENTION_AGE, 2, $now )
		);
		$this->assertNull( get_option( $lower, null ), 'A partial retained tail after a stale cursor must wrap to lower keys.' );
		$this->assertNotNull( get_option( $higher, null ) );

		$protected = 'mycelium_fm_request_' . str_repeat( 'b', 64 );
		$bridge_old = time() - FluentMessagingBridge::RETENTION_AGE - 1;
		update_option( $protected, $this->completed_claim( 'send-message', 77, $bridge_old - 1, $bridge_old ), false );
		$state_key = FluentMessagingAiSettings::STATE_PREFIX . hash( 'sha256', 'message:9090' );
		update_option( $state_key, array(
			'state' => 'reconciliation-required', 'inbound_message_id' => 9090,
			'outbound_claim_option' => $protected, 'created_at' => $bridge_old, 'updated_at' => $bridge_old,
		), false );
		$fixture['bridge']->recover_and_cleanup();
		$this->assertNotNull( get_option( $protected, null ), 'A nonterminal/reconciliation pointer must retain its replay claim.' );
	}

	public function test_claim_cleanup_uses_binary_namespace_membership(): void {
		$fixture = $this->worker_fixture();
		$now     = 2000000000;
		$old     = $now - FluentMessagingBridge::RETENTION_AGE - 1;
		update_option( 'MYCELIUM_FM_REQUEST_1BAD', array( 'state' => 'complete' ), false );
		update_option( 'Mycelium_Fm_Request_2bad', array( 'state' => 'pending' ), false );
		$valid = 'mycelium_fm_request_' . str_repeat( 'f', 64 );
		update_option( $valid, $this->completed_claim( 'send-message', 77, $old - 1, $old ), false );

		$this->assertSame(
			array( 'scanned' => 1, 'deleted' => 1, 'retained' => 0 ),
			fluent_abilities_messaging_cleanup_completed_requests( FluentMessagingBridge::RETENTION_AGE, 2, $now )
		);
		$this->assertNull( get_option( $valid, null ) );
		$this->assertNotNull( get_option( 'MYCELIUM_FM_REQUEST_1BAD', null ) );
		$this->assertNotNull( get_option( 'Mycelium_Fm_Request_2bad', null ) );
	}

	public function test_claim_cleanup_compare_and_delete_preserves_aba_replacement(): void {
		$fixture = $this->worker_fixture();
		$now     = 2000000000;
		$old     = $now - FluentMessagingBridge::RETENTION_AGE - 1;
		$name    = 'mycelium_fm_request_' . str_repeat( 'c', 64 );
		update_option( $name, $this->completed_claim( 'send-message', 77, $old - 1, $old ), false );
		$pending = $this->completed_claim( 'send-message', 77, $now, $now );
		$pending['state'] = 'pending';
		$GLOBALS['myc_messaging_before_claim_cas'] = static function ( $candidate ) use ( $name, $pending ) {
			if ( $name === $candidate ) {
				update_option( $name, $pending, false );
			}
		};

		$this->assertSame(
			array( 'scanned' => 1, 'deleted' => 0, 'retained' => 1 ),
			fluent_abilities_messaging_cleanup_completed_requests( FluentMessagingBridge::RETENTION_AGE, 2, $now )
		);
		$this->assertSame( $pending, get_option( $name, null ) );
	}

	public function test_bridge_pointer_cleanup_compare_and_delete_preserves_aba_replacement(): void {
		$fixture = $this->worker_fixture();
		$old     = time() - FluentMessagingBridge::RETENTION_AGE - 1;
		$name    = 'mycelium_fm_request_' . str_repeat( 'd', 64 );
		$pending = $this->completed_claim( 'send-message', 77, time(), time() );
		$pending['state'] = 'pending';
		update_option( $name, $this->completed_claim( 'send-message', 77, $old - 1, $old ), false );
		$state_key = FluentMessagingAiSettings::STATE_PREFIX . hash( 'sha256', 'message:9191' );
		update_option( $state_key, array(
			'state' => 'sent', 'inbound_message_id' => 9191, 'outbound_claim_option' => $name,
			'created_at' => $old, 'updated_at' => $old,
		), false );
		$GLOBALS['myc_messaging_before_claim_cas'] = static function ( $candidate ) use ( $name, $pending ) {
			if ( $name === $candidate ) {
				update_option( $name, $pending, false );
			}
		};

		$fixture['bridge']->recover_and_cleanup();
		$this->assertNotNull( get_option( $state_key, null ) );
		$this->assertSame( $pending, get_option( $name, null ) );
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
		$this->assertSame( 'mycelium_member_messaging_provider_exception', $result['error_code'] );
		$this->assertSame( 0, $fixture['outbound']->count );
		$this->assertSame( 7, get_current_user_id() );
		$this->assertNull( PrincipalRuntime::current() );
	}

	public function test_capture_time_config_drift_rejects_before_session_or_model(): void {
		$fixture = $this->worker_fixture();
		$fixture['bridge']->capture( $fixture['message'] );
		$this->store_config( array( 'enabled' => true, 'ai_sender_user_id' => 99, 'agent_slug' => 'different-agent' ) );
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
		$lease = $owner->acquire_fluent_thread( 77 );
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
	private function worker_fixture( $provider = null, int $max_cost = 4000 ): array {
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
			public $text = '';
			public $request_key = '';
			public $result = null;
		};
		( new Registrar( 'messaging', 'fluent-messaging', array( 'capability' => 'read' ) ) )->write( 'fluent-messaging/send-message', array(
			'label' => 'Send', 'description' => 'Native outbound seam.',
			'callback' => static function ( $input = null ) use ( $outbound ) {
				++$outbound->count;
				$outbound->current_user_id = get_current_user_id();
				$principals = PrincipalRuntime::current();
				$outbound->member_user_id = $principals ? $principals->member_user_id() : 0;
				$outbound->ai_sender_user_id = $principals ? $principals->ai_sender_user_id() : 0;
				$outbound->text = is_array( $input ) ? (string) ( $input['text'] ?? '' ) : '';
				$outbound->request_key = is_array( $input ) ? (string) ( $input['request_key'] ?? '' ) : '';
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
				'surfaces' => array( 'member' ), 'budget' => array( 'max_turns' => 3, 'max_cost' => $max_cost, 'max_tool_calls' => 7, 'max_wall_seconds' => 30 ),
			),
		) );
		$this->store_config( array( 'enabled' => true, 'ai_sender_user_id' => 99, 'agent_slug' => 'helena-course-guide' ) );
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

	private function store_config( array $input ): array {
		$result = FluentMessagingAiSettings::set( $input, static function () {
			return array( 'ready' => true, 'issues' => array() );
		} );
		$this->assertFalse( is_wp_error( $result ) );
		return $result;
	}

	private function completed_claim( string $operation, int $scope_id, int $created_at, int $updated_at ): array {
		$result = 'send-message' === $operation
			? array( 'success' => true, 'id' => 2001, 'message_id' => 2001, 'thread_id' => $scope_id, 'user_id' => 99 )
			: array( 'success' => true, 'thread_id' => 88 );
		return array(
			'state'        => 'complete',
			'operation'    => $operation,
			'user_id'      => 99,
			'scope_id'     => $scope_id,
			'payload_hash' => str_repeat( 'a', 64 ),
			'created_at'   => $created_at,
			'updated_at'   => $updated_at,
			'result'       => $result,
		);
	}
}
