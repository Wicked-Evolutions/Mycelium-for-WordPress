<?php
/**
 * Loop\Chat — ChatSession: the cockpit chat surface (Stage 7c).
 *
 * The admin operator door to the TurnEngine. An admin opens a chat session bound
 * to an agent, types objectives, and the engine runs under THAT ADMIN'S IDENTITY
 * (the ability permission_callbacks fire as the logged-in admin — chat composes
 * the engine, it does not act as a service account) and an INTERACTIVE approval
 * posture: a DEFER is a REAL pause the admin answers, persisted as a remembered
 * grant via the 7b machinery (mycelium/approvals-respond), and the next send-turn resumes.
 *
 * This is the deliberate opposite of the JobRunner's non-interactive posture: a
 * job has no human, so a DEFER becomes a DENY; the cockpit HAS a human, so a DEFER
 * is a pause the human resolves. Same engine, same gates, opposite posture — the
 * posture is chosen by the surface, never by reaching around the gates.
 *
 * ── Storage (doc_type chat-session over kl_documents — no new tables) ─────────
 * One chat-session document binds: the agent slug, a STABLE engine session id
 * (the same id across turns, so the transcript accumulates and a paused run
 * resumes against the same session), the status (open | paused | closed), and the
 * last pending action when paused (so the cockpit knows what to ask the admin to
 * approve). The per-turn conversation + the run trace live on the `transcript`
 * document the engine already persists for that session id — the chat-session is
 * the lightweight handle; the transcript is the record.
 *
 * IA-COMPLETE, NOT VISUALLY DESIGNED. This is the server-side surface + the
 * abilities that drive it. The rich visual chat UI is J + Claude Design later
 * (the brief is explicit). The Stage-4 cockpit shell's Abilities-and-Permissions
 * area is where it mounts.
 *
 * Copyright (C) 2026 Influencentricity | Wicked Evolutions
 * License: GPL-2.0-or-later
 *
 * @package WickedEvolutions\Mycelium\Loop\Chat
 */

namespace WickedEvolutions\Mycelium\Loop\Chat;

use WickedEvolutions\Mycelium\Loop\TurnEngine;
use WickedEvolutions\Mycelium\Loop\TurnContext;
use WickedEvolutions\Mycelium\Loop\TurnResult;
use WickedEvolutions\Mycelium\Loop\ProviderSeam;
use WickedEvolutions\Mycelium\Loop\WpAiClientProvider;
use WickedEvolutions\Mycelium\Loop\PolicyApprovalGate;
use WickedEvolutions\AbilitiesForAI\Knowledge\Document;
use WickedEvolutions\AbilitiesForAI\Knowledge\Agent;

defined( 'ABSPATH' ) || exit;

final class ChatSession {

	const DOC_TYPE = 'chat-session';

	const STATUS_OPEN   = 'open';
	const STATUS_PAUSED = 'paused';
	const STATUS_CLOSED = 'closed';

	/** @var ProviderSeam|null Injected provider (tests pass a FakeProvider). */
	private $provider;

	/** @var ChatSessionLease Per-session turn/close lease. */
	private $lease_guard;

	/**
	 * @param ProviderSeam|null $provider The model provider (default: the live
	 *                                    WpAiClientProvider). Tests inject a fake.
	 */
	public function __construct( $provider = null ) {
		$this->provider    = $provider instanceof ProviderSeam ? $provider : null;
		$this->lease_guard = new ChatSessionLease();
	}

	/**
	 * Whether chat sessions can be stored on this host.
	 *
	 * @return bool
	 */
	public static function available() {
		return class_exists( Document::class )
			&& isset( $GLOBALS['wpdb'] ) && is_object( $GLOBALS['wpdb'] );
	}

	/**
	 * Open a chat session bound to an agent. Returns the session handle (its id +
	 * the stable engine session id the turns run against).
	 *
	 * @param string $agent_slug The agent the session drives.
	 * @return object|\WP_Error The chat-session document, or a typed error.
	 */
	public function start( $agent_slug ) {
		if ( ! self::available() ) {
			return new \WP_Error( 'mycelium_chat_unavailable', 'Chat sessions are unavailable on this site (the Knowledge Layer is not migrated).' );
		}
		$agent_slug = (string) $agent_slug;
		if ( '' === $agent_slug || ! $this->agent_exists( $agent_slug ) ) {
			return new \WP_Error( 'mycelium_chat_agent_not_found', 'No stored agent matches that slug.' );
		}

		$engine_session = $this->new_engine_session_id();
		$slug           = $this->slug_for( $engine_session );

		$metadata = array(
			'agent_slug'     => $agent_slug,
			'engine_session' => $engine_session,
			'status'         => self::STATUS_OPEN,
			'opened_by'      => function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0,
			'pending'        => null,
			'turn_count'     => 0,
		);

		$doc = Document::create( array(
			'doc_type' => self::DOC_TYPE,
			'slug'     => $slug,
			'title'    => 'Chat — ' . $agent_slug,
			'excerpt'  => 'Cockpit chat session with ' . $agent_slug,
			'content'  => "# Chat session\n\n- Agent: " . $agent_slug . "\n- Engine session: " . $engine_session . "\n",
			'status'   => 'active',
			'source'   => 'operator',
			'metadata' => $metadata,
		) );
		return is_object( $doc ) ? $doc : new \WP_Error( 'mycelium_chat_start_failed', 'The chat session could not be created.' );
	}

	/**
	 * Send a turn: run the engine for the session's agent against the objective,
	 * under the interactive approval posture (DEFER pauses for real). When the run
	 * pauses, the session is marked paused with the pending action recorded; the
	 * admin answers via mycelium/approvals-respond, then send-turn again resumes (the
	 * remembered allow short-circuits the DEFER on the re-run).
	 *
	 * @param int    $session_id The chat-session document id.
	 * @param string $objective  The objective/message for this turn.
	 * @return array|\WP_Error { outcome, final_text, pending, transcript_id, session }
	 */
	public function send_turn( $session_id, $objective ) {
		$lease = $this->lease_guard->acquire( (int) $session_id );
		if ( is_wp_error( $lease ) ) {
			return $lease;
		}

		try {
			$result = $this->send_locked_turn( (int) $session_id, (string) $objective, $lease );
		} finally {
			$released = $this->lease_guard->release( $lease );
		}

		return is_wp_error( $released ) ? $released : $result;
	}

	/**
	 * Execute a turn after acquiring the session lease.
	 *
	 * @param int    $session_id
	 * @param string $objective
	 * @return array|\WP_Error
	 */
	private function send_locked_turn( $session_id, $objective, array $lease ) {
		// The session is deliberately loaded under the lease. A pre-lease read can
		// become closed or disappear while acquisition is in flight.
		$session = $this->find( (int) $session_id );
		if ( null === $session ) {
			return new \WP_Error( 'mycelium_chat_session_not_found', 'Chat session not found.' );
		}
		$meta = (array) $session->metadata;
		if ( self::STATUS_CLOSED === ( $meta['status'] ?? '' ) ) {
			return new \WP_Error( 'mycelium_chat_session_closed', 'This chat session is closed.' );
		}

		$agent = $this->load_agent( (string) ( $meta['agent_slug'] ?? '' ) );
		if ( null === $agent ) {
			return new \WP_Error( 'mycelium_chat_agent_not_found', 'The session\'s agent no longer exists.' );
		}

		// The agent contract's declared budget. Forwarded into
		// the run the SAME way JobRunner::run_job forwards a job's budget — so an
		// operator's per-agent budget is enforced on the chat surface, not silently
		// replaced by CostBudgetMeter's default cap (the chat/jobs asymmetry this
		// closes). An agent that declares no budget passes null on both keys and gets
		// the default meter, unchanged. Validity/clamping is the shared meter's job,
		// identical to jobs: null/empty => default turn cap, out-of-range => clamped
		// to [1, CEILING] (never unlimited); max_cost null => turns-only.
		$budget = is_array( $agent['budget'] ?? null ) ? $agent['budget'] : array();

		// Interactive posture: the REAL PolicyApprovalGate — DEFER pauses for real,
		// remembered grants + preconditions apply. The run uses the session's stable
		// engine session id so the transcript accumulates and a paused run resumes.
		$ctx = new TurnContext( $this->provider( $agent ), array(
			'approval_gate'    => new PolicyApprovalGate(),
			'session_id'       => (string) ( $meta['engine_session'] ?? '' ),
			'run_surface'      => 'admin',
			'session_key'      => 'chat:' . (int) $session->id,
			'max_turns'        => $budget['max_turns'] ?? null,
			'max_cost'         => $budget['max_cost'] ?? null,
			'max_tool_calls'   => $budget['max_tool_calls'] ?? null,
				'max_wall_seconds' => $budget['max_wall_seconds'] ?? null,
				'execution_guard'  => function () use ( $lease ) {
					return $this->lease_guard->verify( $lease );
				},
			) );

		$result = ( new TurnEngine() )->run( $agent, (string) $objective, $ctx );

		$recorded = $this->record_outcome( (int) $session->id, (int) $session->version, $meta, $result );
			if ( is_wp_error( $recorded ) ) {
				$data = $recorded->get_error_data();
				$data = is_array( $data ) ? $data : array();
				return new \WP_Error(
					$recorded->get_error_code(),
					$recorded->get_error_message() . ' The operation may have completed; do not retry automatically.',
					array_merge( $data, array(
						'status'                       => 503,
						'operation_may_have_completed' => true,
					) )
				);
		}

		$response = array(
			'session_id'    => (int) $session->id,
			'outcome'       => (string) $result->outcome,
			'final_text'    => (string) $result->final_text,
			'pending'       => $result->pending,
			'transcript_id' => $result->transcript_id,
			'agent_slug'    => (string) ( $meta['agent_slug'] ?? '' ),
		);

		// Surface the typed error (code + message) when the run ended on one — the
		// TurnResult carries the WP_Error the provider (or model resolution) raised,
		// and it was dropped from this response before. Keys are ADDED only on an
		// error; a clean run's response is unchanged.
		if ( $result->is_error() ) {
			$response['error_code']    = $result->error->get_error_code();
			$response['error_message'] = $result->error->get_error_message();
		}

		return $response;
	}

	/**
	 * Read the transcript for a chat session (the engine-persisted record for the
	 * session's stable engine session id).
	 *
	 * @param int $session_id The chat-session document id.
	 * @return array|\WP_Error { session, transcript } — transcript may be null if a
	 *                         run has not persisted one yet (e.g. no DB).
	 */
	public function get_transcript( $session_id ) {
		$session = $this->find( (int) $session_id );
		if ( null === $session ) {
			return new \WP_Error( 'mycelium_chat_session_not_found', 'Chat session not found.' );
		}
		$meta           = (array) $session->metadata;
		$engine_session = (string) ( $meta['engine_session'] ?? '' );
		$agent_slug     = (string) ( $meta['agent_slug'] ?? '' );

		$transcript = null;
		// The transcript slug mirrors TranscriptStore::slug_for($session, $agent).
		$stem = 'transcript-' . ( '' !== $agent_slug ? $agent_slug . '-' : '' ) . $engine_session;
		$tslug = function_exists( 'sanitize_title' ) ? sanitize_title( $stem ) : strtolower( $stem );
		if ( self::available() ) {
			$doc = Document::find_by_slug( 'transcript', $tslug );
			if ( $doc ) {
				$transcript = array(
					'id'       => isset( $doc->id ) ? (int) $doc->id : null,
					'content'  => (string) ( $doc->content ?? '' ),
					'metadata' => is_array( $doc->metadata ?? null ) ? $doc->metadata : array(),
				);
			}
		}

		return array(
			'session'    => array(
				'id'             => (int) $session->id,
				'agent_slug'     => $agent_slug,
				'engine_session' => $engine_session,
				// STATUS_OPEN fallback (J's merge-train item 2): the Slot-15 enriched
				// output_schema enforces the status enum, so a corrupt/legacy session
				// doc with no status must degrade on read, not fail validation.
				'status'         => (string) ( $meta['status'] ?? self::STATUS_OPEN ),
				'pending'        => $meta['pending'] ?? null,
				'turn_count'     => (int) ( $meta['turn_count'] ?? 0 ),
			),
			'transcript' => $transcript,
		);
	}

	/**
	 * Close a chat session (status -> closed; no further turns).
	 *
	 * @param int $session_id
	 * @return array|\WP_Error
	 */
	public function close( $session_id ) {
		$lease = $this->lease_guard->acquire( (int) $session_id );
		if ( is_wp_error( $lease ) ) {
			return $lease;
		}

		try {
			$result = $this->close_locked( (int) $session_id, $lease );
		} finally {
			$released = $this->lease_guard->release( $lease );
		}

		return is_wp_error( $released ) ? $released : $result;
	}

	/**
	 * Close a session after acquiring the same lease used by send_turn().
	 *
	 * @param int $session_id
	 * @return array|\WP_Error
	 */
	private function close_locked( $session_id, array $lease ) {
		$session = $this->find( (int) $session_id );
		if ( null === $session ) {
			return new \WP_Error( 'mycelium_chat_session_not_found', 'Chat session not found.' );
		}
		$meta           = (array) $session->metadata;
		if ( self::STATUS_CLOSED === ( $meta['status'] ?? '' ) ) {
			return new \WP_Error( 'mycelium_chat_session_closed', 'This chat session is closed.' );
		}
		$verified = $this->lease_guard->verify( $lease );
		if ( is_wp_error( $verified ) ) {
			return $verified;
		}
		$meta['status'] = self::STATUS_CLOSED;
		$updated = Document::update(
			(int) $session->id,
			array( 'metadata' => $meta, 'change_summary' => 'Closed chat session.' ),
			false,
			(int) $session->version
		);
		if ( is_wp_error( $updated ) ) {
			return $updated;
		}
		return array( 'session_id' => (int) $session->id, 'status' => self::STATUS_CLOSED );
	}

	// ── helpers ──────────────────────────────────────────────────────────────────

	/**
	 * Persist the run's outcome onto the session: paused records the pending action
	 * so the cockpit can prompt; any other outcome reopens the session for the next
	 * turn (a completed run is not closed — the conversation continues).
	 *
	 * @param int        $id
	 * @param int        $expected_version Version loaded before the turn ran.
	 * @param array      $meta
	 * @param TurnResult $result
	 * @return object|\WP_Error Updated session document or a typed persistence error.
	 */
	private function record_outcome( $id, $expected_version, array $meta, TurnResult $result ) {
		if ( ! self::available() ) {
			return new \WP_Error( 'mycelium_chat_unavailable', 'Chat sessions are unavailable on this site (the Knowledge Layer is not migrated).' );
		}
		$meta['status']     = TurnResult::PAUSED === $result->outcome ? self::STATUS_PAUSED : self::STATUS_OPEN;
		$meta['pending']    = TurnResult::PAUSED === $result->outcome ? $result->pending : null;
		$meta['turn_count'] = (int) ( $meta['turn_count'] ?? 0 ) + count( $result->turns );
		return Document::update(
			(int) $id,
			array( 'metadata' => $meta, 'change_summary' => 'Recorded chat turn outcome.' ),
			false,
			(int) $expected_version
		);
	}

	/**
	 * @param string $agent_slug
	 * @return array|null
	 */
	private function load_agent( $agent_slug ) {
		if ( '' === (string) $agent_slug || ! self::available() ) {
			return null;
		}
		$doc = Document::find_by_slug( Agent::DOC_TYPE, (string) $agent_slug );
		if ( ! $doc || ! isset( $doc->metadata ) || ! is_array( $doc->metadata ) ) {
			return null;
		}
		return $doc->metadata;
	}

	/**
	 * @param string $agent_slug
	 * @return bool
	 */
	private function agent_exists( $agent_slug ) {
		$doc = Document::find_by_slug( Agent::DOC_TYPE, (string) $agent_slug );
		return $doc && Agent::DOC_TYPE === ( $doc->doc_type ?? '' );
	}

	/**
	 * @param int $id
	 * @return object|null
	 */
	private function find( $id ) {
		if ( ! self::available() ) {
			return null;
		}
		$doc = Document::find( (int) $id );
		return ( $doc && self::DOC_TYPE === ( $doc->doc_type ?? '' ) ) ? $doc : null;
	}

	/**
	 * @return ProviderSeam
	 */
	private function provider( $agent = null ) {
		// The live provider carries the site-level #28 fallback policy + catalog
		// plus the agent-level fallback override when present (opt-in, OFF by
		// default — zero behavior when unconfigured).
		return $this->provider instanceof ProviderSeam ? $this->provider : WpAiClientProvider::from_site_settings( 'wp-ai-client', is_array( $agent ) ? $agent : null );
	}

	/**
	 * @param string $engine_session
	 * @return string
	 */
	private function slug_for( $engine_session ) {
		$stem = 'chat-' . $engine_session;
		return function_exists( 'sanitize_title' ) ? sanitize_title( $stem ) : strtolower( $stem );
	}

	/**
	 * @return string
	 */
	private function new_engine_session_id() {
		return 'ses_' . (string) ( function_exists( 'microtime' ) ? (int) ( microtime( true ) * 1000 ) : 0 )
			. '_' . substr( hash( 'xxh128', uniqid( '', true ) ), 0, 8 );
	}
}
