<?php
/**
 * Authenticated Fluent Messaging -> member self-data TurnEngine bridge.
 *
 * The native Fluent hook only claims and schedules an inbound message ID. The
 * worker performs every authoritative reload, runs under the member identity,
 * and sends only through the registered Fluent Messaging ability under the
 * configured AI identity.
 *
 * @package WickedEvolutions\Mycelium\Loop\Chat
 */

namespace WickedEvolutions\Mycelium\Loop\Chat;

use WickedEvolutions\AbilitiesForAI\Knowledge\Agent;
use WickedEvolutions\AbilitiesForAI\Knowledge\Document;
use WickedEvolutions\Mycelium\Loop\NonInteractiveApprovalGate;
use WickedEvolutions\Mycelium\Loop\PolicyApprovalGate;
use WickedEvolutions\Mycelium\Loop\PrincipalRuntime;
use WickedEvolutions\Mycelium\Loop\ProviderSeam;
use WickedEvolutions\Mycelium\Loop\RunPrincipals;
use WickedEvolutions\Mycelium\Loop\SelfDataPolicy;
use WickedEvolutions\Mycelium\Loop\TurnContext;
use WickedEvolutions\Mycelium\Loop\TurnEngine;
use WickedEvolutions\Mycelium\Loop\TurnResult;
use WickedEvolutions\Mycelium\Loop\WpAiClientProvider;
use WickedEvolutions\Mycelium\Settings\FluentMessagingAiSettings;

defined( 'ABSPATH' ) || exit;

final class FluentMessagingBridge {

	const CRON_HOOK = 'mycelium_fm_ai_process_message';
	const CLEANUP_HOOK = 'mycelium_fm_ai_recover_and_cleanup';
	const MAX_ATTEMPTS = 3;
	const RETRY_DELAY = 60;
	const RECOVERY_AGE = 600;
	const RETENTION_AGE = 7776000; // 90 days; reconciliation records are retained.
	const TEXT_LIMIT = 5000;
	const MEMBER_MAX_COST_TOKENS = 10000;
	const INPUT_TOO_LONG_REPLY = 'Your message is too long for this AI chat. Please shorten it to 5,000 characters or fewer and send it again.';
	const OUTPUT_TOO_LONG_REPLY = 'I could not provide that answer because it exceeded this chat response limit. Please ask a narrower question and try again.';

	/** @var ProviderSeam|null */
	private $provider;

	/** @var ChatSessionLease */
	private $leases;

	public function __construct( $provider = null, $leases = null ) {
		$this->provider = $provider instanceof ProviderSeam ? $provider : null;
		$this->leases   = $leases instanceof ChatSessionLease ? $leases : new ChatSessionLease();
	}

	/** Register the public vendor hook and the ID-only worker. */
	public function register() {
		if ( function_exists( 'add_action' ) ) {
			add_action( 'fluent_messaging/after_add_message', array( $this, 'capture' ), 20, 1 );
			add_action( self::CRON_HOOK, array( $this, 'process' ), 10, 1 );
			add_action( self::CLEANUP_HOOK, array( $this, 'recover_and_cleanup' ) );
			add_action( 'init', array( $this, 'schedule_maintenance' ) );
		}
	}

	/** Keep one daily recovery/retention event. */
	public function schedule_maintenance() {
		if ( function_exists( 'wp_next_scheduled' ) && function_exists( 'wp_schedule_event' )
			&& ! wp_next_scheduled( self::CLEANUP_HOOK ) ) {
			wp_schedule_event( time() + 300, 'daily', self::CLEANUP_HOOK );
		}
	}

	/** Clear queued bridge events on plugin deactivation. */
	public static function unschedule() {
		if ( function_exists( 'wp_clear_scheduled_hook' ) ) {
			wp_clear_scheduled_hook( self::CRON_HOOK );
			wp_clear_scheduled_hook( self::CLEANUP_HOOK );
		}
	}

	/**
	 * Recover stale proven-safe work and bound completed option retention.
	 * Generated text/key states are replay-safe. Ambiguous running states are
	 * quarantined only while holding the same connection-owned session lease.
	 */
	public function recover_and_cleanup() {
		global $wpdb;
		if ( ! is_object( $wpdb ) || ! isset( $wpdb->options ) || ! is_callable( array( $wpdb, 'get_results' ) ) ) {
			return;
		}
		try {
			$like = is_callable( array( $wpdb, 'esc_like' ) ) ? $wpdb->esc_like( FluentMessagingAiSettings::STATE_PREFIX ) . '%' : FluentMessagingAiSettings::STATE_PREFIX . '%';
			$sql  = $wpdb->prepare( 'SELECT option_name, option_value FROM %i WHERE option_name LIKE %s', $wpdb->options, $like );
			$rows = $wpdb->get_results( $sql );
		} catch ( \Throwable $throwable ) {
			return;
		}
		if ( ! is_array( $rows ) ) { return; }
		$now              = time();
		$protected_claims = array();
		foreach ( $rows as $row ) {
			$name  = is_object( $row ) ? (string) ( $row->option_name ?? '' ) : '';
			$value = is_object( $row ) ? ( $row->option_value ?? null ) : null;
			$state = function_exists( 'maybe_unserialize' ) ? maybe_unserialize( $value ) : $value;
			if ( '' === $name || ! is_array( $state ) ) { continue; }
			$age   = $now - (int) ( $state['updated_at'] ?? $state['created_at'] ?? $now );
			$phase = (string) ( $state['state'] ?? '' );
			$claim = (string) ( $state['outbound_claim_option'] ?? '' );
			if ( 'sent' !== $phase && preg_match( '/\Amycelium_fm_request_[a-f0-9]{64}\z/', $claim ) ) {
				$protected_claims[] = $claim;
			}
			if ( $age >= self::RETENTION_AGE && in_array( $phase, array( 'sent', 'ignored', 'rejected' ), true ) ) {
				if ( 'sent' === $phase && ! $this->cleanup_outbound_claim( $state ) ) { continue; }
				delete_option( $name );
				continue;
			}
			if ( $age < self::RECOVERY_AGE ) { continue; }
			$message_id = self::raw_id( $state['inbound_message_id'] ?? 0 );
			if ( $message_id < 1 ) { continue; }
			if ( in_array( $phase, array( 'generated', 'running' ), true ) ) {
				$this->recover_message( $message_id );
			} elseif ( in_array( $phase, array( 'queued', 'failed-retryable' ), true ) && (int) ( $state['retry_count'] ?? 0 ) < self::MAX_ATTEMPTS ) {
				$this->schedule( $message_id, 1 );
			}
		}
		if ( function_exists( 'fluent_abilities_messaging_cleanup_completed_requests' ) ) {
			fluent_abilities_messaging_cleanup_completed_requests( self::RETENTION_AGE, 200, null, $protected_claims );
		}
	}

	/** Recover one stale generated/running record while owning its session lease. */
	public function recover_message( $message_id ) {
		$message_id = self::raw_id( $message_id );
		$state = $message_id > 0 ? self::state( $message_id ) : null;
		if ( ! is_array( $state ) || ! in_array( (string) ( $state['state'] ?? '' ), array( 'generated', 'running' ), true ) ) {
			return new \WP_Error( 'mycelium_member_messaging_not_recoverable', 'Message is not in a recoverable generated/running state.' );
		}
		$thread_id = self::raw_id( $state['thread_id'] ?? 0 );
		if ( $thread_id < 1 ) {
			return new \WP_Error( 'mycelium_member_messaging_thread_missing', 'Recoverable state has no immutable thread identity.' );
		}
		$lease = $this->leases->acquire_fluent_thread( $thread_id );
		if ( is_wp_error( $lease ) ) { return $lease; }
		$result = null;
		$schedule_after_release = false;
		try {
			$current = self::state( $message_id );
			if ( ! is_array( $current ) ) {
				$result = new \WP_Error( 'mycelium_member_messaging_unclaimed', 'Inbound message is not claimed.' );
			} else {
				$phase = (string) ( $current['state'] ?? '' );
				$saved = '' !== (string) ( $current['answer'] ?? '' ) && '' !== (string) ( $current['outbound_request_key'] ?? '' );
				if ( in_array( $phase, array( 'generated', 'running' ), true ) && $saved ) {
					$result = $current;
					$schedule_after_release = true;
				} elseif ( 'running' === $phase && $this->recoverable_pre_provider_state( $current ) ) {
					$result = $current;
					$schedule_after_release = true;
				} elseif ( in_array( $phase, array( 'generated', 'running' ), true ) ) {
					$reason = 'generated' === $phase ? 'stale_generated_state_incomplete' : 'stale_running_state';
					$result = $this->transition( $message_id, $current, 'reconciliation-required', array( 'error_code' => $reason ) );
				} else {
					$result = $current;
				}
			}
		} finally {
			$released = $this->leases->release( $lease );
		}
		if ( is_wp_error( $released ) ) {
			return $this->terminal( $message_id, is_array( $result ) ? $result : $state, 'reconciliation-required', 'recovery_lease_release_unknown' );
		}
		if ( $schedule_after_release ) {
			$scheduled = $this->schedule( $message_id, 1 );
			if ( is_wp_error( $scheduled ) ) {
				return $this->transition( $message_id, is_array( $result ) ? $result : $state, 'failed-retryable', array( 'error_code' => 'recovery_schedule_failed' ) );
			}
		}
		return $result;
	}

	/** Prove that a stale running record stopped before any provider/outbound effect. */
	private function recoverable_pre_provider_state( array $state ) {
		return false === ( $state['provider_attempted'] ?? null )
			&& is_int( $state['inbound_message_id'] ?? null ) && $state['inbound_message_id'] > 0
			&& is_int( $state['thread_id'] ?? null ) && $state['thread_id'] > 0
			&& is_int( $state['captured_author_id'] ?? null ) && $state['captured_author_id'] > 0
			&& is_int( $state['member_user_id'] ?? null ) && $state['member_user_id'] === $state['captured_author_id']
			&& is_int( $state['ai_sender_user_id'] ?? null ) && $state['ai_sender_user_id'] > 0
			&& is_int( $state['agent_document_id'] ?? null ) && $state['agent_document_id'] > 0
			&& is_int( $state['agent_document_version'] ?? null ) && $state['agent_document_version'] > 0
			&& is_int( $state['chat_session_id'] ?? null ) && $state['chat_session_id'] > 0
			&& is_string( $state['engine_session'] ?? null ) && preg_match( '/\Afm_[A-Za-z0-9_-]{43}\z/', $state['engine_session'] )
			&& in_array( $state['inbound_kind'] ?? null, array( 'normal', 'input_too_long' ), true )
			&& is_string( $state['inbound_sha256'] ?? null ) && preg_match( '/\A[a-f0-9]{64}\z/', $state['inbound_sha256'] )
			&& is_int( $state['config_schema_version'] ?? null )
			&& is_int( $state['config_revision'] ?? null ) && $state['config_revision'] > 0
			&& true === ( $state['captured_enabled'] ?? null )
			&& is_string( $state['agent_slug'] ?? null ) && '' !== $state['agent_slug']
			&& is_string( $state['config_fingerprint'] ?? null ) && preg_match( '/\A[a-f0-9]{64}\z/', $state['config_fingerprint'] );
	}

	/** Delete only the known-complete #60 outbound idempotency claim. */
	private function cleanup_outbound_claim( array $state ) {
		$name = (string) ( $state['outbound_claim_option'] ?? '' );
		if ( ! function_exists( 'fluent_abilities_messaging_cleanup_completed_request' )
			|| ! preg_match( '/\Amycelium_fm_request_[a-f0-9]{64}\z/', $name ) ) { return false; }
		return fluent_abilities_messaging_cleanup_completed_request( $name, self::RETENTION_AGE, time() );
	}

	/** Report current fail-closed readiness without changing live state. */
	public function readiness( $config = null ) {
		$config = is_array( $config ) ? $config : FluentMessagingAiSettings::get_authoritative();
		if ( is_wp_error( $config ) ) {
			return array( 'configured' => false, 'ready' => false, 'issues' => array( 'config_read_failed' ) );
		}
		$issues = array();
		if ( FluentMessagingAiSettings::SCHEMA_VERSION !== (int) ( $config['schema_version'] ?? 0 )
			|| ( ! empty( $config['enabled'] ) && (int) ( $config['revision'] ?? 0 ) < 1 )
			|| '' === self::config_fingerprint( $config ) ) {
			$issues[] = 'config_revision_invalid';
		}
		$sender = self::raw_id( $config['ai_sender_user_id'] ?? 0 );
		if ( $sender < 1 || ! $this->active_member( $sender ) ) {
			$issues[] = 'ai_sender_inactive';
		}
		$agent = $this->agent( (string) ( $config['agent_slug'] ?? '' ) );
		if ( is_wp_error( $agent ) ) {
			$issues[] = $agent->get_error_code();
		}
		$send = function_exists( 'wp_get_ability' ) ? wp_get_ability( 'fluent-messaging/send-message' ) : null;
		if ( ! is_object( $send ) || ! is_callable( array( $send, 'execute' ) ) ) {
			$issues[] = 'send_ability_unavailable';
		}
		return array(
			'configured' => $sender > 0 && '' !== (string) ( $config['agent_slug'] ?? '' ),
			'ready'      => empty( $issues ),
			'issues'     => array_values( array_unique( $issues ) ),
		);
	}

	/** Manually requeue only a state explicitly proven safe to retry. */
	public function retry( $message_id ) {
		$message_id = self::raw_id( $message_id );
		$state      = $message_id > 0 ? self::state( $message_id ) : null;
		$phase      = is_array( $state ) ? (string) ( $state['state'] ?? '' ) : '';
		$saved      = is_array( $state ) && '' !== (string) ( $state['answer'] ?? '' ) && '' !== (string) ( $state['outbound_request_key'] ?? '' );
		if ( ! is_array( $state ) || ( 'failed-retryable' !== $phase && 'generated' !== $phase && ! ( 'running' === $phase && $saved ) )
			|| ( ! $saved && ( (int) ( $state['retry_count'] ?? 0 ) >= self::MAX_ATTEMPTS || (int) ( $state['attempts'] ?? 0 ) >= self::MAX_ATTEMPTS ) ) ) {
			return new \WP_Error( 'mycelium_member_messaging_not_retryable', 'Only a failed-retryable inbound state can be requeued.', array( 'status' => 409 ) );
		}
		$queued = $this->transition( $message_id, $state, 'queued', array( 'error_code' => '' ) );
		if ( is_wp_error( $queued ) ) {
			return $queued;
		}
		$scheduled = $this->schedule( $message_id, 1 );
		return is_wp_error( $scheduled )
			? $this->transition( $message_id, $queued, 'failed-retryable', array( 'error_code' => 'cron_schedule_failed' ) )
			: $queued;
	}

	/**
	 * Fast, non-throwing capture callback. No model work and no message lookup.
	 *
	 * @param mixed $message Native Fluent Message object.
	 */
	public function capture( $message ) {
		try {
			$config = FluentMessagingAiSettings::get_authoritative();
			if ( is_wp_error( $config ) ) {
				return;
			}
			if ( ! $config['enabled'] || $config['ai_sender_user_id'] < 1 || '' === $config['agent_slug'] || ! is_object( $message ) ) {
				return;
			}
			$message_id = self::raw_id( $message->id ?? null );
			$thread_id  = self::raw_id( $message->thread_id ?? null );
			$author_id  = self::raw_id( $message->user_id ?? null );
			if ( $message_id < 1 || $thread_id < 1 || $author_id < 1 || $author_id === $config['ai_sender_user_id'] ) {
				return;
			}

			$record = array(
				'state'              => 'queued',
				'inbound_message_id' => $message_id,
				'thread_id'          => $thread_id,
				'captured_author_id' => $author_id,
				'config_schema_version' => (int) $config['schema_version'],
				'config_revision'    => (int) $config['revision'],
				'captured_enabled'   => true,
				'ai_sender_user_id'  => (int) $config['ai_sender_user_id'],
				'agent_slug'         => (string) $config['agent_slug'],
				'config_fingerprint' => self::config_fingerprint( $config ),
				'attempts'           => 0,
				'created_at'         => time(),
				'updated_at'         => time(),
			);
			$option = self::state_option( $message_id );
			if ( ! function_exists( 'add_option' ) || ! add_option( $option, $record, '', false ) ) {
				return;
			}

			$scheduled = $this->schedule( $message_id, 1 );
			if ( is_wp_error( $scheduled ) ) {
				$this->transition( $message_id, $record, 'failed-retryable', array(
					'error_code' => 'cron_schedule_failed',
				) );
			}
		} catch ( \Throwable $throwable ) {
			// Fluent has already persisted the customer's message. Never make its
			// lifecycle fail because the optional AI bridge could not enqueue it.
			return;
		}
	}

	/** Process one claimed inbound message. Safe for duplicate cron delivery. */
	public function process( $message_id ) {
		$message_id = self::raw_id( $message_id );
		if ( $message_id < 1 ) {
			return new \WP_Error( 'mycelium_member_messaging_invalid_message', 'Inbound message ID is invalid.' );
		}
		$state = self::state( $message_id );
		if ( ! is_array( $state ) ) {
			return new \WP_Error( 'mycelium_member_messaging_unclaimed', 'Inbound message is not claimed.' );
		}
		if ( in_array( (string) ( $state['state'] ?? '' ), array( 'sent', 'ignored', 'rejected', 'reconciliation-required' ), true ) ) {
			return $state;
		}

		$config = FluentMessagingAiSettings::get_authoritative();
		if ( is_wp_error( $config ) ) {
			return $this->terminal( $message_id, $state, 'rejected', 'configuration_read_failed' );
		}
		if ( ! $config['enabled'] ) {
			return $this->terminal( $message_id, $state, 'ignored', 'feature_disabled' );
		}
		if ( $config['ai_sender_user_id'] < 1 || '' === $config['agent_slug'] ) {
			return $this->terminal( $message_id, $state, 'rejected', 'configuration_invalid' );
		}
		if ( ! $this->config_matches_state( $config, $state ) ) {
			return $this->terminal( $message_id, $state, 'rejected', 'capture_config_changed' );
		}
		$preflight = $this->validate_structure( $message_id, $config, $state );
		if ( is_wp_error( $preflight ) ) {
			return $this->terminal( $message_id, $state, 'rejected', $preflight->get_error_code() );
		}
		$agent_doc = $this->agent( $config['agent_slug'] );
		if ( is_wp_error( $agent_doc ) ) {
			return $this->terminal( $message_id, $state, 'rejected', 'agent_contract_invalid' );
		}
		$thread_id = (int) $preflight['thread_id'];
		$lease = $this->leases->acquire_fluent_thread( $thread_id );
		if ( is_wp_error( $lease ) ) {
			if ( 'mycelium_chat_session_busy' === $lease->get_error_code() ) {
				// A contender never owns authority to mutate the lease owner's state.
				// duplicate_event means a retry already exists; any other schedule
				// failure is left for lease-owning maintenance to reconcile safely.
				$this->schedule( $message_id, self::RETRY_DELAY );
				return self::state( $message_id ) ?: $state;
			}
			return $this->retry_or_reconcile( $message_id, $state, $lease );
		}

		try {
			$result = $this->process_locked( $message_id, $state, $lease, $config );
		} catch ( \Throwable $throwable ) {
			$current = self::state( $message_id ) ?: $state;
			$result = ! empty( $current['provider_attempted'] )
				? $this->terminal( $message_id, $current, 'reconciliation-required', 'provider_attempt_state_unknown' )
				: $this->retry_or_reconcile( $message_id, $current, new \WP_Error( 'mycelium_member_messaging_worker_exception', 'The bridge worker failed before persistence was confirmed.' ) );
		} finally {
			$released = $this->leases->release( $lease );
		}

		if ( is_wp_error( $released ) ) {
			$current = self::state( $message_id ) ?: $state;
			return $this->terminal( $message_id, $current, 'reconciliation-required', 'session_lease_release_unknown' );
		}
		return $result;
	}

	/** Run/generate/deliver while the deterministic Fluent thread is leased. */
	private function process_locked( $message_id, array $state, array $lease, array $config ) {
		$state = self::state( $message_id ) ?: $state;
		if ( in_array( (string) ( $state['state'] ?? '' ), array( 'sent', 'ignored', 'rejected', 'reconciliation-required' ), true ) ) {
			return $state;
		}
		$current_config = FluentMessagingAiSettings::get_authoritative();
		if ( is_wp_error( $current_config ) ) {
			return $this->terminal( $message_id, $state, 'rejected', 'locked_configuration_read_failed' );
		}
		if ( ! $this->config_matches_state( $current_config, $state ) || $current_config !== $config ) {
			return $this->terminal( $message_id, $state, 'rejected', 'locked_config_changed' );
		}
		$validated = $this->validate_structure( $message_id, $config, $state );
		if ( is_wp_error( $validated ) ) {
			return $this->terminal( $message_id, $state, 'rejected', $validated->get_error_code() );
		}
		$classification = $this->classify_text( $validated['message']->text ?? null );
		if ( is_wp_error( $classification ) ) {
			return $this->terminal( $message_id, $state, 'rejected', $classification->get_error_code() );
		}
		$agent_doc = $this->agent( $config['agent_slug'] );
		if ( is_wp_error( $agent_doc ) ) {
			return $this->terminal( $message_id, $state, 'rejected', $agent_doc->get_error_code() );
		}
		$agent_binding = self::agent_binding( $agent_doc );
		if ( is_wp_error( $agent_binding ) ) {
			return $this->terminal( $message_id, $state, 'rejected', $agent_binding->get_error_code() );
		}
		$member_id = (int) $validated['member_user_id'];
		$session = $this->session( $validated['thread_id'], $member_id, $config );
		if ( is_wp_error( $session ) ) {
			return $this->retry_or_reconcile( $message_id, $state, $session );
		}

		$saved_answer = '' !== (string) ( $state['answer'] ?? '' ) || '' !== (string) ( $state['outbound_request_key'] ?? '' );
		if ( $saved_answer ) {
			if ( 'generated' !== (string) ( $state['state'] ?? '' ) ) {
				$state = $this->transition( $message_id, $state, 'generated' );
				if ( is_wp_error( $state ) ) {
					return $this->terminal( $message_id, self::state( $message_id ) ?: array(), 'reconciliation-required', 'generated_state_persistence_unknown' );
				}
			}
			$generated = $this->validate_generated_state( $message_id, $state, $validated, $classification, $config, $agent_binding, $session );
			if ( is_wp_error( $generated ) ) {
				return $this->terminal( $message_id, $state, 'reconciliation-required', $generated->get_error_code() );
			}
		} else {
			if ( ! empty( $state['provider_attempted'] ) ) {
				return $this->terminal( $message_id, $state, 'reconciliation-required', 'provider_attempt_state_unknown' );
			}
			$attempts = (int) ( $state['attempts'] ?? 0 ) + 1;
			if ( $attempts > self::MAX_ATTEMPTS ) {
				return $this->terminal( $message_id, $state, 'reconciliation-required', 'retry_limit_reached' );
			}
			$state = $this->transition( $message_id, $state, 'running', array(
				'attempts'             => $attempts,
				'thread_id'            => (int) $validated['thread_id'],
				'member_user_id'       => $member_id,
				'ai_sender_user_id'    => (int) $config['ai_sender_user_id'],
				'agent_slug'           => (string) $config['agent_slug'],
				'agent_document_id'    => $agent_binding['id'],
				'agent_document_version' => $agent_binding['version'],
				'chat_session_id'      => (int) $session->id,
				'engine_session'       => (string) ( $session->metadata['engine_session'] ?? '' ),
				'inbound_kind'         => (string) $classification['kind'],
				'inbound_sha256'       => (string) $classification['sha256'],
				'provider_attempted'   => false,
			) );
			if ( is_wp_error( $state ) ) {
				return $state;
			}

			$answer = self::INPUT_TOO_LONG_REPLY;
			$response_kind = 'input_too_long';
			$transcript_id = null;
			if ( 'normal' === $classification['kind'] ) {
				$agent = $agent_doc->metadata;
				$principals = new RunPrincipals( $member_id, $config['ai_sender_user_id'], true );
				$budget = is_array( $agent['budget'] ?? null ) ? $agent['budget'] : array();
				$meta   = (array) $session->metadata;
				$bounded_provider = new BoundedFluentMessagingProvider(
					$this->provider( $agent ),
					self::TEXT_LIMIT,
					self::OUTPUT_TOO_LONG_REPLY
				);
				$ctx    = new TurnContext( $bounded_provider, array(
					'approval_gate'    => new NonInteractiveApprovalGate( new PolicyApprovalGate() ),
					'session_id'       => (string) ( $meta['engine_session'] ?? '' ),
					'run_surface'      => 'member',
					'session_key'      => 'fluent-messaging:' . (int) $session->id,
					'memory_context'   => array(),
					'principals'       => $principals,
					'max_turns'        => $budget['max_turns'] ?? null,
					'max_cost'         => $budget['max_cost'] ?? null,
					'max_tool_calls'   => $budget['max_tool_calls'] ?? null,
					'max_wall_seconds' => $budget['max_wall_seconds'] ?? null,
					'execution_guard'  => function () use ( $lease ) {
						return $this->leases->verify( $lease );
					},
				) );

				$previous = (int) get_current_user_id();
				try {
					wp_set_current_user( $member_id );
					if ( $member_id !== (int) get_current_user_id() ) {
						return $this->terminal( $message_id, $state, 'rejected', 'member_switch_failed' );
					}
					$marked = $this->transition( $message_id, $state, 'running', array( 'provider_attempted' => true ) );
					if ( is_wp_error( $marked ) ) {
						return $this->terminal( $message_id, $state, 'reconciliation-required', 'provider_attempt_marker_unknown' );
					}
					$state = $marked;
					$run = ( new TurnEngine() )->run( $agent, (string) $classification['text'], $ctx );
				} finally {
					wp_set_current_user( $previous );
				}

				if ( in_array( $run->outcome, array( TurnResult::MAX_TURNS, TurnResult::MAX_COST, TurnResult::MAX_TOOL_CALLS, TurnResult::MAX_WALL_TIME ), true ) ) {
					return $this->terminal( $message_id, $state, 'rejected', (string) $run->outcome );
				}
				if ( TurnResult::COMPLETED !== $run->outcome || '' === trim( (string) $run->final_text ) ) {
					$code = $run->is_error() ? $run->error->get_error_code() : 'turn_' . $run->outcome;
					$cleared = $this->transition( $message_id, $state, 'running', array( 'provider_attempted' => false ) );
					if ( is_wp_error( $cleared ) ) {
						return $this->terminal( $message_id, $state, 'reconciliation-required', 'provider_result_persistence_unknown' );
					}
					return $this->retry_or_reconcile( $message_id, $cleared, new \WP_Error( $code, 'The member turn did not produce a deliverable answer.' ) );
				}
				$answer = (string) $run->final_text;
				$response_kind = 'model';
				$transcript_id = $run->transcript_id;
				if ( $bounded_provider->oversized_final() ) {
					$answer = self::OUTPUT_TOO_LONG_REPLY;
					$response_kind = 'output_too_long';
				}
			}

			$request_key = self::outbound_request_key( $message_id, $config );
			$state = $this->transition( $message_id, $state, 'generated', array(
				'provider_attempted'    => false,
				'response_kind'         => $response_kind,
				'transcript_id'         => $transcript_id,
				'answer'                => $answer,
				'outbound_request_key'  => $request_key,
				'outbound_claim_option' => self::outbound_claim_option( $config['ai_sender_user_id'], $validated['thread_id'], $request_key ),
			) );
			if ( is_wp_error( $state ) ) {
				return $this->terminal( $message_id, self::state( $message_id ) ?: $state, 'reconciliation-required', 'generated_state_persistence_unknown' );
			}
		}

		// Fluent membership can change during the model call; close that TOCTOU
		// immediately before posting into the native thread.
		$current_config = FluentMessagingAiSettings::get_authoritative();
		if ( is_wp_error( $current_config ) ) {
			return $this->terminal( $message_id, $state, 'rejected', 'pre_send_configuration_read_failed' );
		}
		if ( ! $this->config_matches_state( $current_config, $state ) || $current_config !== $config ) {
			return $this->terminal( $message_id, $state, 'rejected', 'pre_send_config_changed' );
		}
		$current_agent = $this->agent( $config['agent_slug'] );
		if ( is_wp_error( $current_agent ) || ! self::agent_matches( $current_agent, $agent_binding ) ) {
			return $this->terminal( $message_id, $state, 'rejected', 'pre_send_agent_changed' );
		}
		$validated = $this->validate_structure( $message_id, $config, $state );
		if ( is_wp_error( $validated ) ) {
			return $this->terminal( $message_id, $state, 'rejected', 'pre_send_' . $validated->get_error_code() );
		}
		$classification = $this->classify_text( $validated['message']->text ?? null );
		if ( is_wp_error( $classification ) ) {
			return $this->terminal( $message_id, $state, 'rejected', 'pre_send_' . $classification->get_error_code() );
		}
		$generated = $this->validate_generated_state( $message_id, $state, $validated, $classification, $config, $agent_binding, $session );
		if ( is_wp_error( $generated ) ) {
			return $this->terminal( $message_id, $state, 'reconciliation-required', 'pre_send_' . $generated->get_error_code() );
		}
		return $this->deliver( $message_id, $state, $validated, $classification, $config, $agent_binding, $session );
	}

	/** Execute the one registered outbound write under the AI principal. */
	private function deliver( $message_id, array $state, array $validated, array $classification, array $config, array $agent_binding, $session ) {
		$ability = function_exists( 'wp_get_ability' ) ? wp_get_ability( 'fluent-messaging/send-message' ) : null;
		if ( ! is_object( $ability ) || ! is_callable( array( $ability, 'execute' ) ) ) {
			return $this->terminal( $message_id, $state, 'reconciliation-required', 'send_ability_unavailable' );
		}
		$principals = new RunPrincipals( $validated['member_user_id'], $config['ai_sender_user_id'], true );
		$previous   = (int) get_current_user_id();
		try {
			wp_set_current_user( $config['ai_sender_user_id'] );
			if ( $config['ai_sender_user_id'] !== (int) get_current_user_id() ) {
				return $this->terminal( $message_id, $state, 'rejected', 'sender_switch_failed' );
			}
			$current_config = FluentMessagingAiSettings::get_authoritative();
			$current_agent = $this->agent( $config['agent_slug'] );
			if ( is_wp_error( $current_config )
				|| ! $this->config_matches_state( $current_config, $state ) || $current_config !== $config
				|| is_wp_error( $current_agent ) || ! self::agent_matches( $current_agent, $agent_binding ) ) {
				return $this->terminal( $message_id, $state, 'rejected', 'final_config_or_agent_changed' );
			}
			$final_invariant = $this->validate_structure( $message_id, $config, $state );
			if ( is_wp_error( $final_invariant ) ) {
				return $this->terminal( $message_id, $state, 'rejected', 'final_' . $final_invariant->get_error_code() );
			}
			$final_classification = $this->classify_text( $final_invariant['message']->text ?? null );
			if ( is_wp_error( $final_classification )
				|| $final_classification['kind'] !== $classification['kind']
				|| ! hash_equals( $classification['sha256'], $final_classification['sha256'] ) ) {
				return $this->terminal( $message_id, $state, 'rejected', 'final_message_text_changed' );
			}
			$generated = $this->validate_generated_state( $message_id, $state, $final_invariant, $final_classification, $config, $agent_binding, $session );
			if ( is_wp_error( $generated ) ) {
				return $this->terminal( $message_id, $state, 'reconciliation-required', 'final_' . $generated->get_error_code() );
			}
			$validated = $final_invariant;
			PrincipalRuntime::enter( $principals );
			try {
				$sent = $ability->execute( array(
					'thread_id'  => $validated['thread_id'],
					'text'       => (string) $state['answer'],
					'request_key'=> (string) $state['outbound_request_key'],
				) );
			} finally {
				PrincipalRuntime::leave();
			}
		} finally {
			wp_set_current_user( $previous );
		}

		if ( is_wp_error( $sent ) ) {
			$unsafe = in_array( $sent->get_error_code(), array( 'message_state_unknown', 'request_in_progress', 'idempotency_conflict' ), true );
			return $unsafe
				? $this->terminal( $message_id, $state, 'reconciliation-required', $sent->get_error_code() )
				: $this->retry_or_reconcile( $message_id, $state, $sent );
		}
		if ( ! is_array( $sent ) || self::raw_id( $sent['message_id'] ?? 0 ) < 1 ) {
			return $this->terminal( $message_id, $state, 'reconciliation-required', 'outbound_result_unknown' );
		}

		$completed = $this->transition( $message_id, $state, 'sent', array(
			'answer'              => '',
			'outbound_message_id' => (int) $sent['message_id'],
			'delivery_state'      => (string) ( $sent['delivery_state'] ?? '' ),
			'warnings'            => array_values( array_map( 'strval', is_array( $sent['warnings'] ?? null ) ? $sent['warnings'] : array() ) ),
			'completed_at'        => time(),
		) );
		if ( is_wp_error( $completed ) ) {
			return $completed;
		}
		$this->record_session_result( $completed );
		return $completed;
	}

	/** Keep the deterministic session handle correlated without storing message text. */
	private function record_session_result( array $state ) {
		$session_id = self::raw_id( $state['chat_session_id'] ?? 0 );
		if ( $session_id < 1 ) {
			return;
		}
		$session = Document::find( $session_id );
		if ( ! is_object( $session ) || ChatSession::DOC_TYPE !== (string) ( $session->doc_type ?? '' ) ) {
			return;
		}
		$meta = (array) ( $session->metadata ?? array() );
		$meta['last_inbound_message_id']  = (int) ( $state['inbound_message_id'] ?? 0 );
		$meta['last_outbound_message_id'] = (int) ( $state['outbound_message_id'] ?? 0 );
		$meta['last_transcript_id']       = isset( $state['transcript_id'] ) ? (int) $state['transcript_id'] : null;
		$meta['turn_count']               = (int) ( $meta['turn_count'] ?? 0 ) + 1;
		Document::update(
			$session_id,
			array( 'metadata' => $meta, 'change_summary' => 'Recorded authenticated Fluent Messaging turn.' ),
			false,
			(int) $session->version
		);
	}

	/** Reload and prove the exact private 1:1 member/AI structural invariant. */
	private function validate_structure( $message_id, array $config, array $expected = array() ) {
		$message = $this->message( $message_id );
		if ( ! is_object( $message ) ) {
			return new \WP_Error( 'message_not_found', 'Message not found.' );
		}
		$thread_id = self::raw_id( $message->thread_id ?? null );
		$member_id = self::raw_id( $message->user_id ?? null );
		if ( $thread_id < 1 || $member_id < 1 || $member_id === $config['ai_sender_user_id'] ) {
			return new \WP_Error( 'invalid_inbound_identity', 'Inbound identity is invalid.' );
		}
		$expected_thread = $expected['thread_id'] ?? null;
		$expected_member = $expected['captured_author_id'] ?? $expected['member_user_id'] ?? null;
		if ( ! empty( $expected ) && ( ! is_int( $expected_thread ) || ! is_int( $expected_member )
			|| $thread_id !== $expected_thread || $member_id !== $expected_member ) ) {
			return new \WP_Error( 'message_binding_changed', 'Inbound message no longer matches its immutable captured member/thread binding.' );
		}
		try {
			$thread = wpFluent()->table( 'fcom_chat_threads' )->where( 'id', $thread_id )->first();
			$pivots = wpFluent()->table( 'fcom_chat_thread_users' )->where( 'thread_id', $thread_id )->where( 'status', 'active' )->get();
		} catch ( \Throwable $throwable ) {
			return new \WP_Error( 'messaging_lookup_failed', 'Fluent Messaging lookup failed.' );
		}
		if ( ! is_object( $thread ) || $thread_id !== self::raw_id( $thread->id ?? null )
			|| 'active' !== (string) ( $thread->status ?? '' ) || null !== ( $thread->space_id ?? null ) ) {
			return new \WP_Error( 'thread_not_private', 'Thread is not an active private thread.' );
		}
		$pivots = is_array( $pivots ) ? $pivots : ( $pivots instanceof \Traversable ? iterator_to_array( $pivots ) : array() );
		$ids = array_map( static function ( $pivot ) { return self::raw_id( is_object( $pivot ) ? ( $pivot->user_id ?? null ) : null ); }, $pivots );
		$unique = array_values( array_unique( $ids ) );
		sort( $unique );
		$expected = array( $member_id, $config['ai_sender_user_id'] );
		sort( $expected );
		if ( 2 !== count( $pivots ) || $ids !== array_filter( $ids ) || $unique !== $expected ) {
			return new \WP_Error( 'thread_participants_invalid', 'Thread participants are not the exact configured member and AI sender.' );
		}
		if ( ! $this->active_member( $member_id ) || ! $this->active_member( $config['ai_sender_user_id'] ) ) {
			return new \WP_Error( 'participant_inactive', 'A thread participant is inactive.' );
		}
		return array( 'message' => $message, 'thread_id' => $thread_id, 'member_user_id' => $member_id );
	}

	/** Classify member text without persisting or echoing it. */
	private function classify_text( $text ) {
		if ( ! is_string( $text ) || '' === $text ) {
			return new \WP_Error( 'message_text_invalid', 'Inbound message text is empty or invalid.' );
		}
		$whitespace = preg_match( '/\A\s*\z/u', $text );
		if ( 1 === $whitespace || false === $whitespace ) {
			return new \WP_Error( 'message_text_invalid', 'Inbound message text is empty or invalid.' );
		}
		$length = self::text_length( $text );
		return array(
			'kind'   => $length > self::TEXT_LIMIT ? 'input_too_long' : 'normal',
			'sha256' => hash( 'sha256', $text ),
			'text'   => $length > self::TEXT_LIMIT ? '' : $text,
		);
	}

	/** Load and strictly validate the dedicated active member agent. */
	private function agent( $slug ) {
		if ( '' === (string) $slug || ! isset( $GLOBALS['wpdb'] ) || ! is_object( $GLOBALS['wpdb'] ) ) {
			return new \WP_Error( 'agent_not_active', 'Configured member agent is not active.' );
		}
		try {
			$doc = Document::find_by_slug( Agent::DOC_TYPE, (string) $slug );
		} catch ( \Throwable $throwable ) {
			return new \WP_Error( 'agent_not_active', 'Configured member agent is not active.' );
		}
		if ( ! is_object( $doc ) || 'active' !== (string) ( $doc->status ?? '' ) || ! is_array( $doc->metadata ?? null ) ) {
			return new \WP_Error( 'agent_not_active', 'Configured member agent is not active.' );
		}
		$meta = $doc->metadata;
		$expected = array_keys( SelfDataPolicy::ABILITIES );
		$allowed  = is_array( $meta['allowed_abilities'] ?? null ) ? array_values( array_map( 'strval', $meta['allowed_abilities'] ) ) : array();
		$resolved = is_array( $meta['resolved_scope'] ?? null ) ? array_values( array_map( 'strval', $meta['resolved_scope'] ) ) : array();
		sort( $expected ); sort( $allowed ); sort( $resolved );
		$valid = (string) ( $meta['name'] ?? '' ) === (string) $slug
			&& array( 'member' ) === array_values( $meta['surfaces'] ?? array() )
			&& 'read-only' === (string) ( $meta['approval_policy'] ?? '' )
			&& empty( $meta['denied_abilities'] ?? array() )
			&& empty( $meta['unknown_abilities'] ?? array() )
			&& $this->member_agent_budget_valid( $meta['budget'] ?? null )
			&& $allowed === $expected && $resolved === $expected;
		return $valid ? $doc : new \WP_Error( 'agent_contract_invalid', 'Configured member agent does not have the exact member/read-only/self-data contract.' );
	}

	/** Require an explicit, proportionate non-interactive member-run budget. */
	private function member_agent_budget_valid( $budget ) {
		if ( ! is_array( $budget ) ) { return false; }
		$turns = $budget['max_turns'] ?? null;
		$cost  = $budget['max_cost'] ?? null;
		$tools = $budget['max_tool_calls'] ?? null;
		$wall  = $budget['max_wall_seconds'] ?? null;
		return is_int( $turns ) && $turns >= 1 && $turns <= 10
			&& is_int( $cost ) && $cost >= 1 && $cost <= self::MEMBER_MAX_COST_TOKENS
			&& is_int( $tools ) && $tools >= 0 && $tools <= 20
			&& ( is_int( $wall ) || is_float( $wall ) ) && $wall >= 1 && $wall <= 300;
	}

	/** Create or resume one deterministic bridge session for the Fluent thread. */
	private function session( $thread_id, $member_id, array $config ) {
		$generation = self::generation( $thread_id, $config );
		if ( is_wp_error( $generation ) ) {
			return $generation;
		}
		$slug = $generation['slug'];
		$doc  = Document::find_by_slug( ChatSession::DOC_TYPE, $slug );
		if ( ! $doc ) {
			$doc = Document::create( array(
				'doc_type' => ChatSession::DOC_TYPE,
				'slug'     => $slug,
				'title'    => 'Fluent Messaging member session ' . (int) $thread_id,
				'excerpt'  => 'Authenticated member-to-AI Fluent Messaging session.',
				'content'  => "# Fluent Messaging member session\n",
				'status'   => 'active',
				'source'   => 'system',
				'metadata' => array(
					'surface'           => 'member',
					'thread_id'         => (int) $thread_id,
					'member_user_id'    => (int) $member_id,
					'ai_sender_user_id' => (int) $config['ai_sender_user_id'],
					'agent_slug'        => (string) $config['agent_slug'],
					'config_schema_version' => (int) $config['schema_version'],
					'config_revision'   => (int) $config['revision'],
					'config_fingerprint'=> self::config_fingerprint( $config ),
					'generation_digest' => $generation['digest'],
					'engine_session'    => $generation['engine_session'],
					'status'            => ChatSession::STATUS_OPEN,
					'turn_count'        => 0,
				),
			) );
			if ( is_wp_error( $doc ) ) {
				$winner = Document::find_by_slug( ChatSession::DOC_TYPE, $slug );
				if ( ! $winner ) {
					return $doc;
				}
				$doc = $winner;
			}
		}
		$meta = (array) ( $doc->metadata ?? array() );
		$valid = 'active' === ( $doc->status ?? null )
			&& 'member' === ( $meta['surface'] ?? null )
			&& is_int( $meta['thread_id'] ?? null ) && (int) $thread_id === $meta['thread_id']
			&& is_int( $meta['member_user_id'] ?? null ) && (int) $member_id === $meta['member_user_id']
			&& is_int( $meta['ai_sender_user_id'] ?? null ) && $config['ai_sender_user_id'] === $meta['ai_sender_user_id']
			&& is_string( $meta['agent_slug'] ?? null ) && $config['agent_slug'] === $meta['agent_slug']
			&& is_int( $meta['config_schema_version'] ?? null ) && $config['schema_version'] === $meta['config_schema_version']
			&& is_int( $meta['config_revision'] ?? null ) && $config['revision'] === $meta['config_revision']
			&& is_string( $meta['config_fingerprint'] ?? null ) && hash_equals( self::config_fingerprint( $config ), $meta['config_fingerprint'] )
			&& is_string( $meta['generation_digest'] ?? null ) && hash_equals( $generation['digest'], $meta['generation_digest'] )
			&& is_string( $meta['engine_session'] ?? null ) && $generation['engine_session'] === $meta['engine_session'];
		return $valid ? $doc : new \WP_Error( 'bridge_session_mismatch', 'Existing bridge session does not match the current principals and agent.' );
	}

	/** Validate every persisted generated-reply binding before native delivery. */
	private function validate_generated_state( $message_id, array $state, array $validated, array $classification, array $config, array $agent_binding, $session ) {
		$kind = $state['response_kind'] ?? null;
		$answer = $state['answer'] ?? null;
		$request_key = self::outbound_request_key( $message_id, $config );
		$claim = self::outbound_claim_option( $config['ai_sender_user_id'], $validated['thread_id'], $request_key );
		$meta = is_object( $session ) && is_array( $session->metadata ?? null ) ? $session->metadata : array();
		$valid_kind = in_array( $kind, array( 'model', 'input_too_long', 'output_too_long' ), true );
		$valid_answer = is_string( $answer ) && '' !== trim( $answer ) && self::text_length( $answer ) <= self::TEXT_LIMIT;
		if ( 'input_too_long' === $kind ) {
			$valid_answer = $valid_answer && self::INPUT_TOO_LONG_REPLY === $answer && 'input_too_long' === $classification['kind'];
		} elseif ( 'output_too_long' === $kind ) {
			$valid_answer = $valid_answer && self::OUTPUT_TOO_LONG_REPLY === $answer && 'normal' === $classification['kind'];
		} elseif ( 'model' === $kind ) {
			$valid_answer = $valid_answer && 'normal' === $classification['kind'];
		}
		$valid = $valid_kind && $valid_answer
			&& 'generated' === ( $state['state'] ?? null )
			&& false === ( $state['provider_attempted'] ?? null )
			&& is_int( $state['inbound_message_id'] ?? null ) && (int) $message_id === $state['inbound_message_id']
			&& is_int( $state['thread_id'] ?? null ) && $validated['thread_id'] === $state['thread_id']
			&& is_int( $state['member_user_id'] ?? null ) && $validated['member_user_id'] === $state['member_user_id']
			&& is_int( $state['ai_sender_user_id'] ?? null ) && $config['ai_sender_user_id'] === $state['ai_sender_user_id']
			&& is_string( $state['agent_slug'] ?? null ) && $config['agent_slug'] === $state['agent_slug']
			&& is_int( $state['agent_document_id'] ?? null ) && $agent_binding['id'] === $state['agent_document_id']
			&& is_int( $state['agent_document_version'] ?? null ) && $agent_binding['version'] === $state['agent_document_version']
			&& is_int( $state['chat_session_id'] ?? null ) && (int) $session->id === $state['chat_session_id']
			&& is_string( $meta['engine_session'] ?? null ) && is_string( $state['engine_session'] ?? null ) && $meta['engine_session'] === $state['engine_session']
			&& is_string( $state['inbound_kind'] ?? null ) && $classification['kind'] === $state['inbound_kind']
			&& is_string( $state['inbound_sha256'] ?? null ) && preg_match( '/\A[a-f0-9]{64}\z/', $state['inbound_sha256'] )
			&& hash_equals( $classification['sha256'], $state['inbound_sha256'] )
			&& is_string( $state['outbound_request_key'] ?? null ) && $request_key === $state['outbound_request_key']
			&& is_string( $state['outbound_claim_option'] ?? null ) && $claim === $state['outbound_claim_option']
			&& $this->config_matches_state( $config, $state );
		return $valid ? true : new \WP_Error( 'generated_state_invalid', 'Persisted generated reply does not match the immutable bridge binding.' );
	}

	/** Exact current-generation match for captured and generated work. */
	private function config_matches_state( array $config, array $state ) {
		$fingerprint = self::config_fingerprint( $config );
		$captured = $state['config_fingerprint'] ?? null;
		return true === ( $config['enabled'] ?? false )
			&& true === ( $state['captured_enabled'] ?? false )
			&& is_int( $config['schema_version'] ?? null ) && FluentMessagingAiSettings::SCHEMA_VERSION === $config['schema_version']
			&& is_int( $config['revision'] ?? null ) && $config['revision'] > 0
			&& is_int( $state['config_schema_version'] ?? null ) && $config['schema_version'] === $state['config_schema_version']
			&& is_int( $state['config_revision'] ?? null ) && $config['revision'] === $state['config_revision']
			&& is_int( $state['ai_sender_user_id'] ?? null ) && $config['ai_sender_user_id'] === $state['ai_sender_user_id']
			&& is_string( $state['agent_slug'] ?? null ) && $config['agent_slug'] === $state['agent_slug']
			&& is_string( $captured ) && '' !== $fingerprint && strlen( $captured ) === 64 && hash_equals( $fingerprint, $captured );
	}

	/** Capture immutable Agent document identity without trusting metadata. */
	private static function agent_binding( $doc ) {
		$id = is_object( $doc ) ? self::raw_id( $doc->id ?? 0 ) : 0;
		$version = is_object( $doc ) ? self::raw_id( $doc->version ?? 0 ) : 0;
		return $id > 0 && $version > 0
			? array( 'id' => $id, 'version' => $version )
			: new \WP_Error( 'agent_document_identity_invalid', 'Configured member agent has no immutable document identity.' );
	}

	/** Compare a reloaded Agent to the exact pre-run identity. */
	private static function agent_matches( $doc, array $binding ) {
		$current = self::agent_binding( $doc );
		return ! is_wp_error( $current )
			&& (int) $binding['id'] === (int) $current['id']
			&& (int) $binding['version'] === (int) $current['version'];
	}

	/** Derive bounded document and engine identifiers for one config generation. */
	private static function generation( $thread_id, array $config ) {
		$fingerprint = self::config_fingerprint( $config );
		$payload = self::canonical_json( array(
			'domain'             => 'mycelium-fm-generation-v1',
			'thread_id'          => (int) $thread_id,
			'config_revision'    => (int) ( $config['revision'] ?? 0 ),
			'config_fingerprint' => $fingerprint,
		) );
		if ( '' === $fingerprint || '' === $payload ) {
			return new \WP_Error( 'bridge_generation_invalid', 'Bridge generation identity could not be encoded.' );
		}
		$digest = hash( 'sha256', $payload );
		$binary = hex2bin( $digest );
		$token = false === $binary ? '' : rtrim( strtr( base64_encode( $binary ), '+/', '-_' ), '=' );
		$engine = 'fm_' . $token;
		if ( '' === $token || strlen( $engine ) > 64 ) {
			return new \WP_Error( 'bridge_generation_invalid', 'Bridge generation identity is outside supported bounds.' );
		}
		return array(
			'digest'         => $digest,
			'slug'           => 'fluent-messaging-thread-' . (int) $thread_id . '-' . $digest,
			'engine_session' => $engine,
		);
	}

	/** @return object|null */
	private function message( $message_id ) {
		try {
			$message = function_exists( 'wpFluent' ) ? wpFluent()->table( 'fcom_chat_messages' )->where( 'id', (int) $message_id )->first() : null;
			return is_object( $message ) && (int) $message_id === self::raw_id( $message->id ?? null ) ? $message : null;
		} catch ( \Throwable $throwable ) {
			return null;
		}
	}

	/** @return bool */
	private function active_member( $user_id ) {
		$user = function_exists( 'get_userdata' ) ? get_userdata( $user_id ) : null;
		if ( ! is_object( $user ) || (int) $user_id !== self::raw_id( $user->ID ?? null ) || ! class_exists( '\\FluentCommunity\\App\\Models\\XProfile' ) ) {
			return false;
		}
		try {
			$profile = \FluentCommunity\App\Models\XProfile::where( 'user_id', (int) $user_id )->first();
			return is_object( $profile )
				&& (int) $user_id === self::raw_id( $profile->user_id ?? null )
				&& 'active' === (string) ( $profile->status ?? '' );
		} catch ( \Throwable $throwable ) {
			return false;
		}
	}

	/** Persist a safe failure and schedule the same message ID again when bounded. */
	private function retry_or_reconcile( $message_id, array $state, \WP_Error $error ) {
		$current = self::state( $message_id );
		if ( is_array( $current ) ) {
			if ( in_array( (string) ( $current['state'] ?? '' ), array( 'sent', 'ignored', 'rejected', 'reconciliation-required' ), true ) ) {
				return $current;
			}
			$state = $current;
		}
		$state['retry_count'] = (int) ( $state['retry_count'] ?? 0 ) + 1;
		$unsafe = in_array( $error->get_error_code(), array(
			'message_state_unknown', 'request_in_progress', 'idempotency_conflict',
			'mycelium_chat_lease_release_error', 'document_transaction_commit_failed',
		), true );
		if ( $unsafe || $state['retry_count'] >= self::MAX_ATTEMPTS ) {
			return $this->terminal( $message_id, $state, 'reconciliation-required', $error->get_error_code() );
		}
		$next = $this->transition( $message_id, $state, 'failed-retryable', array( 'error_code' => $error->get_error_code() ) );
		if ( is_wp_error( $next ) ) {
			return $next;
		}
		$scheduled = $this->schedule( $message_id, self::RETRY_DELAY );
		return is_wp_error( $scheduled )
			? $this->terminal( $message_id, $next, 'reconciliation-required', 'retry_schedule_failed' )
			: $next;
	}

	private function terminal( $message_id, array $state, $target, $reason ) {
		return $this->transition( $message_id, $state, $target, array( 'error_code' => (string) $reason, 'answer' => '' ) );
	}

	/** Durable transition with read-back verification. */
	private function transition( $message_id, array $state, $target, array $extra = array() ) {
		$current  = self::state( $message_id );
		$terminal = array( 'sent', 'ignored', 'rejected', 'reconciliation-required' );
		if ( is_array( $current ) && in_array( (string) ( $current['state'] ?? '' ), $terminal, true )
			&& (string) ( $current['state'] ?? '' ) !== (string) $target ) {
			return $current;
		}
		$base = is_array( $current ) ? array_merge( $state, $current ) : $state;
		$next = array_merge( $base, $extra, array( 'state' => (string) $target, 'updated_at' => time() ) );
		$option = self::state_option( $message_id );
		if ( ! function_exists( 'update_option' ) || ! update_option( $option, $next, false ) ) {
			$stored = self::state( $message_id );
			if ( $stored !== $next ) {
				return new \WP_Error( 'mycelium_member_messaging_state_unknown', 'Bridge state persistence could not be confirmed.', array( 'operation_may_have_completed' => true ) );
			}
		}
		return $next;
	}

	/** @return true|\WP_Error */
	private function schedule( $message_id, $delay ) {
		if ( ! function_exists( 'wp_schedule_single_event' ) ) {
			return new \WP_Error( 'cron_unavailable', 'Single-event scheduling is unavailable.' );
		}
		$result = wp_schedule_single_event( time() + max( 1, (int) $delay ), self::CRON_HOOK, array( (int) $message_id ), true );
		return is_wp_error( $result ) || false === $result ? ( is_wp_error( $result ) ? $result : new \WP_Error( 'cron_schedule_failed', 'Bridge event could not be scheduled.' ) ) : true;
	}

	/** @return ProviderSeam */
	private function provider( array $agent ) {
		return $this->provider instanceof ProviderSeam ? $this->provider : WpAiClientProvider::from_site_settings( 'wp-ai-client', $agent );
	}

	/** @param mixed $value @return int */
	private static function raw_id( $value ) {
		if ( is_int( $value ) ) { return $value > 0 ? $value : 0; }
		if ( is_string( $value ) && preg_match( '/\A[1-9][0-9]*\z/', $value ) ) {
			$id = (int) $value;
			return $id > 0 && (string) $id === $value ? $id : 0;
		}
		return 0;
	}

	/** Count UTF-8 characters; invalid UTF-8 is treated as outside the bound. */
	private static function text_length( $text ) {
		if ( function_exists( 'mb_strlen' ) ) {
			$length = mb_strlen( (string) $text, 'UTF-8' );
			return false === $length ? PHP_INT_MAX : $length;
		}
		return strlen( (string) $text );
	}

	/** @return string */
	private static function state_option( $message_id ) {
		return FluentMessagingAiSettings::STATE_PREFIX . hash( 'sha256', 'message:' . (int) $message_id );
	}

	/** Config identity captured with the inbound event; no secrets are present. */
	private static function config_fingerprint( array $config ) {
		$payload = self::canonical_json( array(
			'domain'            => 'mycelium-fm-config-v1',
			'schema_version'    => (int) ( $config['schema_version'] ?? 0 ),
			'revision'          => (int) ( $config['revision'] ?? 0 ),
			'enabled'           => true === ( $config['enabled'] ?? false ),
			'ai_sender_user_id' => (int) ( $config['ai_sender_user_id'] ?? 0 ),
			'agent_slug'        => (string) ( $config['agent_slug'] ?? '' ),
		) );
		return '' === $payload ? '' : hash( 'sha256', $payload );
	}

	/** Fixed-order JSON encoding used only for versioned identity derivation. */
	private static function canonical_json( array $value ) {
		$options = defined( 'JSON_UNESCAPED_SLASHES' ) ? JSON_UNESCAPED_SLASHES : 0;
		$options |= defined( 'JSON_UNESCAPED_UNICODE' ) ? JSON_UNESCAPED_UNICODE : 0;
		$json = function_exists( 'wp_json_encode' ) ? wp_json_encode( $value, $options ) : json_encode( $value, $options );
		return is_string( $json ) ? $json : '';
	}

	/** Deterministic outbound key is namespaced by the exact config generation. */
	private static function outbound_request_key( $message_id, array $config ) {
		return 'mycelium-ai-reply:r' . (int) ( $config['revision'] ?? 0 ) . ':' . (int) $message_id;
	}

	/** Mirror #60's documented request-claim naming so completed claims can age out. */
	private static function outbound_claim_option( $sender_id, $thread_id, $request_key ) {
		$fingerprint = hash( 'sha256', 'send-message|' . (int) $sender_id . '|' . (int) $thread_id . '|' . (string) $request_key );
		return 'mycelium_fm_request_' . $fingerprint;
	}

	/** @return array|null */
	public static function state( $message_id ) {
		$value = function_exists( 'get_option' ) ? get_option( self::state_option( $message_id ), null ) : null;
		return is_array( $value ) ? $value : null;
	}
}
