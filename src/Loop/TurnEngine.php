<?php
/**
 * Loop — TurnEngine: the agent loop (Stage 7a, Arc 3 opens).
 *
 * The engine that makes Mycelium an operator rather than a registry. It COMPOSES
 * the surfaces Arcs 1+2 already built — it adds no storage, no abilities, no
 * second observability path. Its power is in what it wires together:
 *
 *   1. ASSEMBLE  the prompt from the agent's role (system instruction), the bodies
 *      of the agent's assigned skills (injected verbatim — the skill IS the
 *      procedure), and the caller-supplied memory context (the MemoryClasses lens
 *      slices). The model is offered ONLY the agent's resolved scope.
 *   2. CALL      the model through the ProviderSeam (FakeProvider in tests; the
 *      gated WpAiClientProvider in production). An unavailable provider ends the
 *      run with a typed error before any turn — never a fatal.
 *   3. DISPATCH  each requested tool call: it MUST be in the agent's resolved scope
 *      (out-of-scope = a typed denial recorded in the trace, NEVER executed); it
 *      then passes the ApprovalGate (7a: reads flow, writes defer => denial-for-
 *      now); only then is it executed THROUGH wp_get_ability()->execute() — the
 *      registry path, the ONLY execution path (PRINCIPLES 1/3). The kernel
 *      ActivityListener fires inside that call, so the execution is captured at
 *      the inside door for free.
 *   4. FEED BACK the result to the model and LOOP, until the model produces a final
 *      answer or the BudgetMeter (7a: a hard turn cap) stops the run.
 *   5. RECORD    a TurnTrace through the existing Sink, and persist a `transcript`
 *      document (same kl_documents pattern as skill/agent — no new tables) with
 *      linkage ids into kl_activity.
 *
 * The engine is small on purpose. The seams (ProviderSeam, ApprovalGate,
 * BudgetMeter) are where 7b/7c plug in — this lane builds the seams, not their
 * features (no approvals UI, no cost budgets, no jobs, no chat surface).
 *
 * Copyright (C) 2026 Influencentricity | Wicked Evolutions
 * License: GPL-2.0-or-later
 *
 * @package WickedEvolutions\Mycelium\Loop
 */

namespace WickedEvolutions\Mycelium\Loop;

use WickedEvolutions\AbilitiesForAI\Knowledge\Agent;
use WickedEvolutions\AbilitiesForAI\Knowledge\Document;

defined( 'ABSPATH' ) || exit;

final class TurnEngine {

	/**
	 * Run the agent loop for an objective.
	 *
	 * @param array  $agent     The agent metadata (the stored agent's `metadata`
	 *                          array — role, allowed_abilities, denied_abilities,
	 *                          assigned_skills, approval_policy, budget). Resolved
	 *                          scope is recomputed here against ctx->known_slugs so
	 *                          it always matches the live registry.
	 * @param string $objective The objective the agent is to pursue.
	 * @param TurnContext $ctx   Collaborators and limits.
	 * @return TurnResult
	 */
	public function run( array $agent, $objective, TurnContext $ctx ) {
		$objective  = (string) $objective;
		$agent_slug = (string) ( $agent['name'] ?? '' );
		$trace      = new TurnTrace( $ctx->sink, $ctx->session_id );

		// Resolved scope: deny-wins, wildcards expanded against the live registry.
		$scope = Agent::resolve_scope(
			$this->as_list( $agent['allowed_abilities'] ?? array() ),
			$this->as_list( $agent['denied_abilities'] ?? array() ),
			$ctx->known_slugs
		);
		$resolved_scope = $scope['resolved'];
		$scope_index    = array_fill_keys( $resolved_scope, true );

		// Provider availability is the first gate — typed error, no turns, no fatal.
		if ( ! $ctx->provider->is_available() ) {
			$error = new \WP_Error(
				'mycelium_ai_client_unavailable',
				'The configured AI provider is not available in this environment.',
				array( 'status' => 503 )
			);
			return $this->finish( $ctx, $trace, $agent_slug, $objective, TurnResult::PROVIDER_UNAVAILABLE, '', array(), array(), $error );
		}

		$system   = $this->assemble_system( $agent, $ctx );
		$messages = array( array( 'role' => 'user', 'content' => $objective ) );

		$executed    = array();
		$denials     = array();
		$activity_lo = $this->activity_high_water_mark();
		$final_text  = '';
		$outcome     = TurnResult::MAX_TURNS;
		$run_error   = null;

		$turns_taken = 0;
		while ( $ctx->budget->can_continue( $turns_taken ) ) {
			$turns_taken++;
			$turn_start = microtime( true );

			$spec   = new PromptSpec( $system, $messages, $resolved_scope );
			$result = $ctx->provider->generate( $spec );

			// A typed provider error ends the run (recorded), never fatals.
			if ( $result->is_error() ) {
				$run_error = $result->error;
				$outcome   = TurnResult::ERROR;
				$trace->record_turn( array(
					'turn'        => $turns_taken,
					'model'       => $ctx->provider->model_id(),
					'requested'   => array(),
					'executed'    => array(),
					'denials'     => array(),
					'duration_ms' => $this->ms_since( $turn_start ),
					'text'        => '',
				) );
				break;
			}

			$messages[]    = array( 'role' => 'assistant', 'content' => $result->text );
			$turn_requested = array();
			$turn_executed  = array();
			$turn_denials   = array();

			foreach ( $result->tool_calls as $call ) {
				$turn_requested[] = $call->ability;
				$dispatch         = $this->dispatch( $call, $scope_index, $ctx, $agent );

				if ( ! $dispatch['executed'] ) {
					$denial_record = array( 'ability' => $call->ability, 'reason' => $dispatch['reason'] );
					// An execution error carries the thrown message so the trace and
					// transcript record WHY the tool failed, and the model is told.
					if ( isset( $dispatch['detail'] ) && '' !== (string) $dispatch['detail'] ) {
						$denial_record['detail'] = (string) $dispatch['detail'];
					}
					$turn_denials[] = $denial_record;
					$denials[]      = array_merge( $denial_record, array( 'turn' => $turns_taken ) );
					// Feed the denial back so the model can adapt (it is told why).
					$feedback = array( 'denied' => true, 'reason' => $dispatch['reason'] );
					if ( isset( $denial_record['detail'] ) ) {
						$feedback['detail'] = $denial_record['detail'];
					}
					$messages[] = array(
						'role'    => 'tool',
						'content' => $this->tool_message( $call, $feedback ),
					);
					continue;
				}

				$turn_executed[] = $call->ability;
				$executed[]      = $call->ability;
				$messages[]      = array(
					'role'    => 'tool',
					'content' => $this->tool_message( $call, array( 'result' => $dispatch['result'] ) ),
				);
			}

			$trace->record_turn( array(
				'turn'        => $turns_taken,
				'model'       => $ctx->provider->model_id(),
				'requested'   => $turn_requested,
				'executed'    => $turn_executed,
				'denials'     => $turn_denials,
				'duration_ms' => $this->ms_since( $turn_start ),
				'text'        => $result->text,
			) );

			// A final result (text, no tool calls) completes the run.
			if ( $result->is_final() ) {
				$final_text = $result->text;
				$outcome    = TurnResult::COMPLETED;
				break;
			}
		}

		$activity_ids = $this->activity_ids_since( $activity_lo );

		return $this->finish(
			$ctx,
			$trace,
			$agent_slug,
			$objective,
			$outcome,
			$final_text,
			$executed,
			$denials,
			$run_error,
			$activity_ids
		);
	}

	// ── Dispatch (the only execution path) ───────────────────────────────────────

	/**
	 * Scope-check, approval-gate, and execute one tool call through the registry.
	 *
	 * @param ToolCall    $call
	 * @param array       $scope_index slug => true (the resolved scope).
	 * @param TurnContext $ctx
	 * @param array       $agent
	 * @return array { executed: bool, reason: string, result: mixed }
	 */
	private function dispatch( ToolCall $call, array $scope_index, TurnContext $ctx, array $agent ) {
		// 1. Scope. Out-of-scope is a typed denial — never executed.
		if ( ! isset( $scope_index[ $call->ability ] ) ) {
			return array( 'executed' => false, 'reason' => 'out_of_scope', 'result' => null );
		}

		// 2. The ability must exist in the live registry.
		$ability = function_exists( 'wp_get_ability' ) ? wp_get_ability( $call->ability ) : null;
		if ( ! $ability || ! method_exists( $ability, 'execute' ) ) {
			return array( 'executed' => false, 'reason' => 'unknown_ability', 'result' => null );
		}

		// 3. Approval gate (7a: reads flow; writes/destructive/unknown defer).
		$annotations = $this->annotations_of( $ability );
		$decision    = $ctx->approval_gate->decide( $call, $annotations, $agent );
		if ( ApprovalGate::ALLOW !== $decision ) {
			// DEFER and DENY both mean "do not execute now"; 7a has no approver, so a
			// DEFER is a denial-for-now (conservative: when in doubt, deny + record).
			$reason = ( ApprovalGate::DEFER === $decision ) ? 'approval_deferred' : 'approval_denied';
			return array( 'executed' => false, 'reason' => $reason, 'result' => null );
		}

		// 4. Execute THROUGH the registry — the only execution path. The kernel
		// ActivityListener fires inside execute(), capturing the inside door.
		//
		// A throwing tool (RuntimeException, TypeError, any \Throwable) is caught
		// here so it never unwinds out of run() — which would abort the loop with
		// the trace unflushed and the transcript unpersisted (issue #20 F2). A throw
		// is recorded as a typed `execution_error` denial: the failure is data the
		// model reads next turn (the conservative posture matches how a WP_Error
		// RESULT is already fed back — a tool fault is recorded, not a silent
		// run-killer). The loop continues; it still ends naturally on a final answer
		// or the budget. The error message is carried back so the model can adapt.
		try {
			$result = $ability->execute( $call->args );
		} catch ( \Throwable $e ) {
			return array(
				'executed' => false,
				'reason'   => 'execution_error',
				'result'   => null,
				'detail'   => $e->getMessage(),
			);
		}
		return array( 'executed' => true, 'reason' => 'executed', 'result' => $result );
	}

	// ── Prompt assembly ──────────────────────────────────────────────────────────

	/**
	 * Assemble the system instruction: agent role + assigned skill bodies +
	 * memory context. Each section is plain text, joined with separators.
	 *
	 * @param array       $agent
	 * @param TurnContext $ctx
	 * @return string
	 */
	private function assemble_system( array $agent, TurnContext $ctx ) {
		$blocks = array();

		$role = trim( (string) ( $agent['role'] ?? '' ) );
		if ( '' !== $role ) {
			$blocks[] = "# Role\n" . $role;
		}

		$skills = $this->inject_skills( $this->as_list( $agent['assigned_skills'] ?? array() ) );
		if ( '' !== $skills ) {
			$blocks[] = "# Skills\n" . $skills;
		}

		$memory = $this->render_memory_context( $ctx->memory_context );
		if ( '' !== $memory ) {
			$blocks[] = "# Memory context\n" . $memory;
		}

		return implode( "\n\n", $blocks );
	}

	/**
	 * Inject the bodies of the agent's assigned skills, fetched by slug from the
	 * Knowledge Layer. A skill that is absent (not stored, or no Document service)
	 * is silently skipped — the engine does not fail a run over a missing skill.
	 *
	 * @param string[] $skill_slugs
	 * @return string
	 */
	private function inject_skills( array $skill_slugs ) {
		if ( empty( $skill_slugs ) || ! class_exists( Document::class ) || ! $this->has_db() ) {
			return '';
		}
		$bodies = array();
		foreach ( $skill_slugs as $slug ) {
			$doc = Document::find_by_slug( 'skill', (string) $slug );
			if ( $doc && isset( $doc->content ) && '' !== (string) $doc->content ) {
				$bodies[] = "## " . $slug . "\n" . (string) $doc->content;
			}
		}
		return implode( "\n\n", $bodies );
	}

	/**
	 * Render the caller-supplied memory context (the MemoryClasses lens slices)
	 * into compact prompt text. The engine treats the slices as opaque; it does
	 * not query memory itself.
	 *
	 * @param array $memory
	 * @return string
	 */
	private function render_memory_context( array $memory ) {
		if ( empty( $memory ) ) {
			return '';
		}
		$parts = array();
		foreach ( $memory as $class => $slice ) {
			$encoded = is_string( $slice ) ? $slice : wp_json_encode( $slice );
			if ( is_string( $encoded ) && '' !== $encoded && '[]' !== $encoded && 'null' !== $encoded ) {
				$parts[] = '- ' . (string) $class . ': ' . $encoded;
			}
		}
		return implode( "\n", $parts );
	}

	// ── Finish (trace flush + transcript) ─────────────────────────────────────────

	/**
	 * Flush the trace, persist the transcript, build the TurnResult.
	 *
	 * @param TurnContext $ctx
	 * @param TurnTrace   $trace
	 * @param string      $agent_slug
	 * @param string      $objective
	 * @param string      $outcome
	 * @param string      $final_text
	 * @param string[]    $executed
	 * @param array[]     $denials
	 * @param \WP_Error|null $error
	 * @param int[]       $activity_ids
	 * @return TurnResult
	 */
	private function finish( TurnContext $ctx, TurnTrace $trace, $agent_slug, $objective, $outcome, $final_text, array $executed, array $denials, $error = null, array $activity_ids = array() ) {
		$turns = $trace->turns();

		$transcript_id = null;
		$doc = $ctx->transcripts->persist( array(
			'session_id'   => $ctx->session_id,
			'agent_slug'   => $agent_slug,
			'objective'    => $objective,
			'outcome'      => $outcome,
			'turns'        => $turns,
			'final_text'   => $final_text,
			'activity_ids' => $activity_ids,
		) );
		if ( is_object( $doc ) && isset( $doc->id ) ) {
			$transcript_id = (int) $doc->id;
		}

		return new TurnResult( array(
			'outcome'       => $outcome,
			'final_text'    => $final_text,
			'turns'         => $turns,
			'executed'      => $executed,
			'denials'       => $denials,
			'transcript_id' => $transcript_id,
			'error'         => $error,
			'session_id'    => $ctx->session_id,
		) );
	}

	// ── kl_activity linkage (read-only, optional) ─────────────────────────────────

	/**
	 * The current max kl_activity id, so post-run we can link the rows THIS run
	 * wrote (the inside-door executions the kernel listener captured). Read-only;
	 * returns 0 when the table/db is unavailable.
	 *
	 * @return int
	 */
	private function activity_high_water_mark() {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_var' ) ) {
			return 0;
		}
		$table = $wpdb->prefix . 'kl_activity';
		$max   = $wpdb->get_var( "SELECT MAX(id) FROM {$table}" );
		return null === $max ? 0 : (int) $max;
	}

	/**
	 * kl_activity ids written after the high-water mark (this run's executions).
	 *
	 * @param int $since_id
	 * @return int[]
	 */
	private function activity_ids_since( $since_id ) {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_col' ) ) {
			return array();
		}
		$table = $wpdb->prefix . 'kl_activity';
		$ids   = $wpdb->get_col(
			$wpdb->prepare( "SELECT id FROM {$table} WHERE id > %d ORDER BY id ASC", (int) $since_id )
		);
		return is_array( $ids ) ? array_map( 'intval', $ids ) : array();
	}

	// ── helpers ────────────────────────────────────────────────────────────────────

	/**
	 * Whether a usable $wpdb is present (DB-backed reads are possible).
	 *
	 * @return bool
	 */
	private function has_db() {
		return isset( $GLOBALS['wpdb'] ) && is_object( $GLOBALS['wpdb'] );
	}

	/**
	 * The ability's runtime annotations bucket (meta['annotations']).
	 *
	 * @param object $ability
	 * @return array
	 */
	private function annotations_of( $ability ) {
		if ( ! method_exists( $ability, 'get_meta' ) ) {
			return array();
		}
		$meta = $ability->get_meta();
		if ( is_array( $meta ) && isset( $meta['annotations'] ) && is_array( $meta['annotations'] ) ) {
			return $meta['annotations'];
		}
		return array();
	}

	/**
	 * Render a tool result/denial back into a message the model reads next turn.
	 *
	 * @param ToolCall $call
	 * @param array    $payload
	 * @return string
	 */
	private function tool_message( ToolCall $call, array $payload ) {
		$envelope = array_merge( array( 'ability' => $call->ability, 'call_id' => $call->call_id ), $payload );
		// WP_Error results are summarized (a tool error is data the model can use).
		if ( isset( $envelope['result'] ) && $envelope['result'] instanceof \WP_Error ) {
			$envelope['result'] = array(
				'error'   => $envelope['result']->get_error_code(),
				'message' => $envelope['result']->get_error_message(),
			);
		}
		$encoded = wp_json_encode( $envelope );
		return is_string( $encoded ) ? $encoded : '';
	}

	/**
	 * Milliseconds since a microtime(true) start.
	 *
	 * @param float $start
	 * @return int
	 */
	private function ms_since( $start ) {
		return (int) round( ( microtime( true ) - $start ) * 1000 );
	}

	/**
	 * Normalize a value to a list of strings.
	 *
	 * @param mixed $value
	 * @return string[]
	 */
	private function as_list( $value ) {
		if ( is_array( $value ) ) {
			return array_values( array_map( 'strval', $value ) );
		}
		if ( '' === (string) $value || null === $value ) {
			return array();
		}
		return array( (string) $value );
	}
}
