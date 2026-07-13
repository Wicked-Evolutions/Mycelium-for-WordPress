<?php
/**
 * Loop — TurnContext: the collaborators and limits for one engine run.
 *
 * Bundles what a run needs that is not the agent or the objective: the provider
 * seam (the model call), the observability sink (where the trace goes), the
 * approval gate and budget meter (the 7a seams), the known-slug set the agent's
 * scope resolves against, the session id, and the memory-context inputs. Passed
 * once into TurnEngine::run(); the engine reads it, never mutates it.
 *
 * Sensible conservative defaults are filled in when a collaborator is omitted:
 * NullSink, PolicyApprovalGate (the 7b approvals-with-memory gate, policy-driven
 * from the agent's approval_policy, consulting remembered grants + precondition
 * rules), CostBudgetMeter (turns + token cost). The known-slug set defaults to the
 * live registry (array_keys(wp_get_abilities())) when WordPress is present, or
 * empty in a pure-unit context where the caller supplies it explicitly.
 *
 * Copyright (C) 2026 Influencentricity | Wicked Evolutions
 * License: GPL-2.0-or-later
 *
 * @package WickedEvolutions\Mycelium\Loop
 */

namespace WickedEvolutions\Mycelium\Loop;

use WickedEvolutions\Mycelium\Observability\Sink;
use WickedEvolutions\Mycelium\Observability\NullSink;

defined( 'ABSPATH' ) || exit;

final class TurnContext {

	/** @var ProviderSeam The model-call seam. */
	public $provider;

	/** @var Sink Observability sink for the trace. */
	public $sink;

	/** @var ApprovalGate The approval posture (7b default: PolicyApprovalGate). */
	public $approval_gate;

	/** @var BudgetMeter The budget (7b default: CostBudgetMeter — turns + cost). */
	public $budget;

	/** @var string[] The known ability slugs the agent scope resolves against. */
	public $known_slugs;

	/** @var string The run's session id. */
	public $session_id;

	/** @var string The current run surface: admin | frontend | member | mcp, or empty when inferred. */
	public $run_surface;

	/** @var TranscriptSink Persists the run transcript (no-op when unavailable). */
	public $transcripts;

	/** @var ConsentGate Visitor consent posture for privacy-sensitive operations. */
	public $consent_gate;

	/** @var ConversationCompactor Bounds provider prompt history. */
	public $compactor;

	/**
	 * @var array Memory context already assembled by the caller (the cockpit /
	 * job runner reads the MemoryClasses lens and passes the slices it wants in
	 * the prompt). The engine treats this as opaque text-bearing data — it does
	 * NOT query memory itself (the lens is the read surface; the engine composes
	 * what it is given). Shape: { episodic?, semantic?, observations?, site_state? }.
	 */
	public $memory_context;

	/** @var callable|null Optional run-ownership guard checked before model/tool effects. */
	public $execution_guard;

	/** @var RunPrincipals|null Immutable member and AI-sender identities. */
	public $principals;

	/**
	 * @param ProviderSeam        $provider       Required — the model call.
	 * @param array               $opts           Optional collaborators/limits:
	 *   sink, approval_gate, budget, known_slugs, session_id, run_surface,
	 *   transcripts, consent_gate, consent_operations, interactive_consent,
	 *   compactor, max_prompt_messages, memory_context, max_turns, max_cost,
	 *   max_tool_calls, max_wall_seconds, session_key, principals, or the
	 *   member_user_id / ai_sender_user_id / self_data_only identity fields.
	 */
	public function __construct( ProviderSeam $provider, array $opts = array() ) {
		$this->provider       = $provider;
		$this->sink           = ( $opts['sink'] ?? null ) instanceof Sink ? $opts['sink'] : new NullSink();
		// The 7b default gate: policy-driven, consulting remembered grants +
		// precondition rules. A caller may inject any ApprovalGate (e.g. the 7a
		// DefaultApprovalGate, or a test double).
		$this->approval_gate  = ( $opts['approval_gate'] ?? null ) instanceof ApprovalGate
			? $opts['approval_gate']
			: new PolicyApprovalGate();
		// The 7b default budget: turns + token cost, with the 7c session key. A
		// caller may inject any BudgetMeter (e.g. the turns-only TurnCapMeter).
		$this->budget         = ( $opts['budget'] ?? null ) instanceof BudgetMeter
			? $opts['budget']
			: new CostBudgetMeter( array(
				'max_turns'        => $opts['max_turns'] ?? null,
				'max_cost'         => $opts['max_cost'] ?? null,
				'max_tool_calls'   => $opts['max_tool_calls'] ?? null,
				'max_wall_seconds' => $opts['max_wall_seconds'] ?? null,
				'session_key'      => $opts['session_key'] ?? '',
			) );
		$this->known_slugs    = isset( $opts['known_slugs'] ) && is_array( $opts['known_slugs'] )
			? array_values( array_map( 'strval', $opts['known_slugs'] ) )
			: $this->default_known_slugs();
		$this->session_id     = (string) ( $opts['session_id'] ?? $this->new_session_id() );
		$this->run_surface    = $this->normalize_run_surface( (string) ( $opts['run_surface'] ?? $opts['surface'] ?? '' ) );
		$this->transcripts    = ( $opts['transcripts'] ?? null ) instanceof TranscriptSink
			? $opts['transcripts']
			: new TranscriptStore();
		$this->consent_gate   = ( $opts['consent_gate'] ?? null ) instanceof ConsentGate
			? $opts['consent_gate']
			: new ExplicitConsentGate(
				isset( $opts['consent_operations'] ) && is_array( $opts['consent_operations'] ) ? $opts['consent_operations'] : array(),
				(bool) ( $opts['interactive_consent'] ?? false )
			);
		$this->compactor      = ( $opts['compactor'] ?? null ) instanceof ConversationCompactor
			? $opts['compactor']
			: new RecentWindowConversationCompactor( $opts['max_prompt_messages'] ?? RecentWindowConversationCompactor::DEFAULT_MAX_MESSAGES );
		$this->memory_context = isset( $opts['memory_context'] ) && is_array( $opts['memory_context'] )
			? $opts['memory_context']
			: array();
		$this->execution_guard = is_callable( $opts['execution_guard'] ?? null ) ? $opts['execution_guard'] : null;
		$this->principals = ( $opts['principals'] ?? null ) instanceof RunPrincipals
			? $opts['principals']
			: $this->principals_from_options( $opts );
	}

	/** Build the immutable principal pair only when a member-facing caller opts in. */
	private function principals_from_options( array $opts ) {
		$requested = array_key_exists( 'member_user_id', $opts )
			|| array_key_exists( 'ai_sender_user_id', $opts )
			|| ! empty( $opts['self_data_only'] );
		if ( ! $requested ) {
			return null;
		}

		return new RunPrincipals(
			$opts['member_user_id'] ?? 0,
			$opts['ai_sender_user_id'] ?? 0,
			array_key_exists( 'self_data_only', $opts ) ? (bool) $opts['self_data_only'] : true
		);
	}

	/**
	 * The live registry's known slugs, or empty when WordPress is absent.
	 *
	 * @return string[]
	 */
	private function default_known_slugs() {
		if ( function_exists( 'wp_get_abilities' ) ) {
			$abilities = wp_get_abilities();
			if ( is_array( $abilities ) ) {
				return array_values( array_map( 'strval', array_keys( $abilities ) ) );
			}
		}
		return array();
	}

	/**
	 * @param string $surface
	 * @return string
	 */
	private function normalize_run_surface( $surface ) {
		$surface = strtolower( trim( (string) $surface ) );
		return in_array( $surface, array( 'admin', 'frontend', 'member', 'mcp' ), true ) ? $surface : '';
	}

	/**
	 * Generate a session id (numeric-stem, sortable).
	 *
	 * @return string
	 */
	private function new_session_id() {
		return 'ses_' . (string) ( function_exists( 'microtime' ) ? (int) ( microtime( true ) * 1000 ) : 0 )
			. '_' . substr( hash( 'xxh128', uniqid( '', true ) ), 0, 8 );
	}
}
