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
 * ── Canonical vocabulary (agents-api, Slot 16 / Stage C2) ─────────────────────
 * TurnEngine is Mycelium's WP_Agent_Conversation_Loop. MAP §4 says "conform to its
 * SEMANTICS," not rename — a class rename forks by the Slot-22 conform-vs-consume
 * depth, so the name is held and the mapping is recorded instead. The model-call
 * seam (ProviderSeam) is the canonical "turn runner"; the wp_get_ability() execute
 * path is the "tool executor"; "ability" is Mycelium's deliberate name for the
 * canonical "tool" (the WordPress Abilities API is the execution substrate). Full
 * table: NOTE — C2 Vocabulary Symbol Map (Mycelium → agents-api).
 *
 * Copyright (C) 2026 Influencentricity | Wicked Evolutions
 * License: GPL-2.0-or-later
 *
 * @package WickedEvolutions\Mycelium\Loop
 */

namespace WickedEvolutions\Mycelium\Loop;

use WickedEvolutions\AbilitiesForAI\Knowledge\Agent;
use WickedEvolutions\AbilitiesForAI\Knowledge\Document;
use WickedEvolutions\McpAdapter\Abilities\MetaDispatchGuard;
use WickedEvolutions\Mycelium\Settings\ModelSettings;

defined( 'ABSPATH' ) || exit;

final class TurnEngine {

	const TOOL_MESSAGE_MAX_BYTES    = 12000;
	const TOOL_MESSAGE_STRING_BYTES = 4096;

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
		$run_started = microtime( true );

		// Resolved scope: deny-wins, wildcards expanded against the live registry.
		// The live category resolver (issue #35) lets `category/*` wildcards resolve
		// by REGISTERED category, so namespaced natives (`mycelium/agents-*`)
		// are reachable from an `agents/*` grant — not just by slug prefix.
		$scope = Agent::resolve_scope(
			$this->as_list( $agent['allowed_abilities'] ?? array() ),
			$this->as_list( $agent['denied_abilities'] ?? array() ),
			$ctx->known_slugs,
			ScopeMatcher::live_category_resolver()
		);
		$resolved_scope = $scope['resolved'];

		// Frontend (visitor) surface: defence-in-depth scope hardening. The read-only
		// approval policy already hard-DENYs writes at decision time; this STRIPS
		// every non-provably-read ability from the OFFERED set entirely, regardless
		// of the authored allow-list — so a destructive/write slug wrongly granted to
		// a frontend agent never even reaches the model. The non-frontend path is
		// untouched. This narrows scope COMPUTATION only; the engine's
		// scope -> approval -> execute ordering is unchanged.
		$is_frontend_surface = $this->is_frontend_run( $agent, $ctx );
		$trace->record_event( 'started', array(
			'agent_slug'  => $agent_slug,
			'run_surface' => '' !== (string) $ctx->run_surface ? (string) $ctx->run_surface : ( $is_frontend_surface ? 'frontend' : 'inferred' ),
		) );
		if ( $is_frontend_surface ) {
			$resolved_scope = VisitorScope::harden(
				$resolved_scope,
				$this->annotations_for_slugs( $resolved_scope )
			);
		}
		if ( $ctx->principals instanceof RunPrincipals && $ctx->principals->self_data_only() ) {
			$resolved_scope = ( new SelfDataPolicy() )->harden_scope( $resolved_scope );
		}

		$scope_index = array_fill_keys( $resolved_scope, true );

		// A member-facing run is valid only when both immutable principals exist,
		// differ, still resolve to WordPress users, and the member is the active WP
		// execution identity. The AI sender never authorizes a data read.
		$principal_error = $this->principal_guard_error( $ctx );
		if ( null !== $principal_error ) {
			$trace->record_event( 'error', array(
				'agent_slug' => $agent_slug,
				'error_code' => $principal_error->get_error_code(),
			), $this->ms_since( $run_started ) );
			return $this->finish( $ctx, $trace, $agent_slug, $objective, TurnResult::ERROR, '', array(), array(), $principal_error, array(), null, $is_frontend_surface );
		}

		// Provider availability is the first gate — typed error, no turns, no fatal.
		if ( ! $ctx->provider->is_available() ) {
			$error = new \WP_Error(
				'mycelium_ai_client_unavailable',
				'The configured AI provider is not available in this environment.',
				array( 'status' => 503 )
			);
			$trace->record_event( 'error', array(
				'agent_slug'  => $agent_slug,
				'error_code'  => $error->get_error_code(),
				'run_surface' => (string) $ctx->run_surface,
			), $this->ms_since( $run_started ) );
			return $this->finish( $ctx, $trace, $agent_slug, $objective, TurnResult::PROVIDER_UNAVAILABLE, '', array(), array(), $error, array(), null, $is_frontend_surface );
		}

		$system   = $this->assemble_system( $agent, $ctx, $is_frontend_surface );
		$messages = array( array( 'role' => 'user', 'content' => $objective ) );

		$executed    = array();
		$denials     = array();
		$activity_lo = $this->activity_high_water_mark();
		$final_text  = '';
		$outcome     = TurnResult::MAX_TURNS;
		$run_error   = null;
		$pending     = null;

		// Model resolution (never a silent auto-select): the per-agent `model`, else
		// the global default-model setting. A run with NEITHER is a typed
		// mycelium_no_model_selected error surfaced through the turn trace + response
		// exactly like a provider error — and NO model call is attempted (below the
		// error short-circuits generate()). The resolved model rides each PromptSpec
		// to the provider, which expresses it via using_model_preference().
		$resolved_model = $this->resolve_model( $agent );
		$model_error    = ( '' === $resolved_model )
			? new \WP_Error(
				'mycelium_no_model_selected',
				'No model is configured for this run. Set a model on the agent, or configure the Mycelium default model.',
				array( 'status' => 409 )
			)
			: null;

		$turns_taken = 0;
		while ( $ctx->budget->can_continue( $turns_taken ) ) {
			$turns_taken++;
			$turn_start = microtime( true );

			$execution_error = $this->principal_guard_error( $ctx );
			if ( null === $execution_error ) {
				$execution_error = $this->execution_guard_error( $ctx );
			}
			// A run with no resolved model errors BEFORE any model call (never a silent
			// auto-select) — the same typed-error path a provider error takes, so it
			// records the turn + returns the error. Otherwise call the model as before.
			if ( null !== $execution_error ) {
				$result = new ProviderResult( '', array(), $execution_error );
			} elseif ( null !== $model_error ) {
				$result = new ProviderResult( '', array(), $model_error );
			} else {
				$spec   = new PromptSpec( $system, $ctx->compactor->compact( $messages ), $resolved_scope, $resolved_model );
				$result = $ctx->provider->generate( $spec );
			}

			// A typed provider error ends the run (recorded), never fatals. The
			// error check comes FIRST, before cost metering (issue #22 F2): an
			// errored turn produced no usable work, so the proxy must not tick it as
			// a spent turn — a provider-error result carries no real token usage, and
			// the blunt per-turn proxy would otherwise charge a phantom turn into the
			// cost figure. A real (non-errored) turn is metered just below.
			if ( $result->is_error() ) {
				$run_error = $result->error;
				$outcome   = TurnResult::ERROR;
				// ADDITIVE trace metadata: the typed error's code + message (and its
				// status from the error data, when present) — the data existed on the
				// WP_Error and was dropped here before. Nothing else about this branch
				// (the error-BEFORE-metering order, the break) changes.
				$error_record = array(
					'turn'          => $turns_taken,
					'model'         => $ctx->provider->model_id(),
					'requested'     => array(),
					'executed'       => array(),
					'denials'        => array(),
					'duration_ms'    => $this->ms_since( $turn_start ),
					'text'           => '',
					'resolved_model' => $resolved_model,
					'error_code'     => $result->error->get_error_code(),
					'error_message'  => $result->error->get_error_message(),
				);
				$error_data = $result->error->get_error_data();
				if ( is_array( $error_data ) && isset( $error_data['status'] ) ) {
					$error_record['status'] = $error_data['status'];
				}
				$trace->record_turn( $error_record );
				$trace->record_event( 'error', array(
					'turn'       => $turns_taken,
					'error_code' => $result->error->get_error_code(),
				), $this->ms_since( $turn_start ) );
				break;
			}

			// Cost metering (7b): hand the turn's usage to the budget AFTER the error
			// check, so only a real turn is metered. A meter that surfaces usage from
			// the provider result (real tokens, when the SDK exposes them) or a turns
			// proxy accumulates here; can_continue() then sees it on the next
			// iteration, and an over-cost turn is caught right after recording the
			// turn (below).
			$this->meter_cost( $ctx->budget, $result, $turns_taken );

			$messages[]    = array( 'role' => 'assistant', 'content' => $result->text );
			$turn_requested = array();
			$turn_executed  = array();
			$turn_denials   = array();
			foreach ( $result->tool_calls as $call ) {
				$turn_requested[] = $call->ability;
			}

			$budget_exhausted_before_tools = false;
			if ( ! $ctx->budget->can_continue( $turns_taken ) ) {
				$reason = (string) $ctx->budget->exhausted_reason();
				if ( TurnResult::MAX_TURNS !== $reason ) {
					$outcome                       = $this->budget_outcome( $ctx->budget );
					$budget_exhausted_before_tools = true;
				}
			}

			if ( ! $budget_exhausted_before_tools ) {
				foreach ( $result->tool_calls as $call ) {
					$execution_error = $this->execution_guard_error( $ctx );
					if ( null !== $execution_error ) {
						$run_error                     = $execution_error;
						$outcome                       = TurnResult::ERROR;
						$budget_exhausted_before_tools = true;
						break;
					}
					$metered_calls = $this->metered_tool_calls( $call );
					if ( ! $this->can_dispatch_tool_calls( $ctx->budget, count( $metered_calls ) ) ) {
						$outcome                       = $this->budget_outcome( $ctx->budget );
						$budget_exhausted_before_tools = true;
						break;
					}
					$session = array(
						'session_id' => $ctx->session_id,
						'agent_slug' => $agent_slug,
						'executed'   => $executed, // executed-so-far, for precondition rules.
					);
					$trace->record_event( 'tool_call', array(
						'turn'    => $turns_taken,
						'ability' => $call->ability,
					) );
					$dispatch_started = microtime( true );
					$dispatch         = $this->dispatch( $call, $scope_index, $ctx, $agent, $session );
					$dispatch_ms      = $this->ms_since( $dispatch_started );

					if ( ! $dispatch['executed'] ) {
						$denial_record = array( 'ability' => $call->ability, 'reason' => $dispatch['reason'] );
						if ( isset( $dispatch['target_ability'] ) && '' !== (string) $dispatch['target_ability'] ) {
							$denial_record['target_ability'] = (string) $dispatch['target_ability'];
						}
						// An execution error / gate detail carries WHY into the trace and
						// transcript record, and the model is told.
						if ( isset( $dispatch['detail'] ) && '' !== (string) $dispatch['detail'] ) {
							$denial_record['detail'] = (string) $dispatch['detail'];
						}
						if ( isset( $dispatch['result'] ) && $dispatch['result'] instanceof \WP_Error ) {
							$denial_record['error_code'] = (string) $dispatch['result']->get_error_code();
						}
						$turn_denials[] = $denial_record;
						$denials[]      = array_merge( $denial_record, array( 'turn' => $turns_taken ) );
						// Feed the denial back so the model can adapt (it is told why).
						$feedback = array( 'denied' => true, 'reason' => $dispatch['reason'] );
						if ( isset( $denial_record['detail'] ) ) {
							$feedback['detail'] = $denial_record['detail'];
						}
						if ( isset( $dispatch['result'] ) && $dispatch['result'] instanceof \WP_Error ) {
							$feedback['result'] = $dispatch['result'];
						}
						$messages[] = array(
							'role'    => 'tool',
							'content' => $this->tool_message( $call, $feedback ),
						);

						// A DEFER is a RESUMABLE PAUSE: record the pending action and
						// suspend the run. The conversation up to here is preserved in the
						// transcript; once an operator records an allow grant, re-running
						// the engine for this session lets the remembered allow short-
						// circuit the DEFER (the resume path). A DENY (remembered or
						// policy/precondition) is NOT a pause — the loop continues past it.
						if ( ! empty( $dispatch['deferred'] ) ) {
							$trace->record_event( 'approval_required', array(
								'turn'    => $turns_taken,
								'ability' => $call->ability,
								'reason'  => $dispatch['reason'],
							), $dispatch_ms );
							$pending = array(
								'ability' => (string) ( $dispatch['target_ability'] ?? $call->ability ),
								'args'    => isset( $dispatch['target_args'] ) && is_array( $dispatch['target_args'] ) ? $dispatch['target_args'] : $call->args,
								'call_id' => $call->call_id,
								'turn'    => $turns_taken,
								'reason'  => $dispatch['reason'],
							);
							$outcome = TurnResult::PAUSED;
						}
						$trace->record_event( 'tool_result', array(
							'turn'    => $turns_taken,
							'ability' => $call->ability,
							'status'  => 'denied',
							'reason'  => $dispatch['reason'],
						), $dispatch_ms );
						$this->meter_tool_calls( $ctx->budget, $metered_calls, $dispatch, $dispatch_ms, $turns_taken );
						if ( TurnResult::PAUSED === $outcome ) {
							break;
						}
						if ( ! $ctx->budget->can_continue( $turns_taken ) ) {
							$outcome = $this->budget_outcome( $ctx->budget );
							break;
						}
						continue;
					}

					$turn_executed[] = $call->ability;
					$executed[]      = $call->ability;
					$messages[]      = array(
						'role'    => 'tool',
						'content' => $this->tool_message( $call, array( 'result' => $dispatch['result'] ) ),
					);
					$trace->record_event( 'tool_result', array(
						'turn'    => $turns_taken,
						'ability' => $call->ability,
						'status'  => 'executed',
					), $dispatch_ms );
					$this->meter_tool_calls( $ctx->budget, $metered_calls, $dispatch, $dispatch_ms, $turns_taken );
					if ( ! $ctx->budget->can_continue( $turns_taken ) ) {
						$outcome = $this->budget_outcome( $ctx->budget );
						break;
					}
				}
			}

			// ADDITIVE trace metadata (A2): the engine-resolved model — model_id() is
			// an informational placeholder ("wp-ai-client"), and the transcript must
			// show the model that actually served the turn — plus the provider's
			// token usage when surfaced (the A2 acceptance requires real token usage
			// in the live transcript). Original keys unchanged.
			$turn_record = array(
				'turn'           => $turns_taken,
				'model'          => $ctx->provider->model_id(),
				'resolved_model' => $resolved_model,
				'requested'      => $turn_requested,
				'executed'       => $turn_executed,
				'denials'        => $turn_denials,
				'duration_ms'    => $this->ms_since( $turn_start ),
				'text'           => $result->text,
			);
			if ( is_array( $result->usage ) && ! empty( $result->usage ) ) {
				$turn_record['usage'] = $result->usage;
			}
			// ADDITIVE trace metadata (B2 / #28): the model that ACTUALLY served this
			// turn, when the provider reports it. Under #28 fallback the served model
			// can differ from resolved_model (the requested one) — the #28 guardrail
			// requires the transcript to show what actually served. Recorded ONLY when
			// the provider surfaces it (non-empty); resolved_model stays the requested
			// model, unchanged. STRICTLY ADDITIVE — no existing key or branch changes.
			if ( '' !== (string) $result->served_model ) {
				$turn_record['served_model'] = (string) $result->served_model;
			}
			$trace->record_turn( $turn_record );

			// A pause suspends the run after the turn is recorded (resumable).
			if ( TurnResult::PAUSED === $outcome ) {
				break;
			}

			if ( $budget_exhausted_before_tools ) {
				break;
			}

			// A final result (text, no tool calls) completes the run.
			if ( $result->is_final() ) {
				$final_text = $result->text;
				$outcome    = TurnResult::COMPLETED;
				break;
			}

			// Budget exhausted by cost AFTER this turn (turns are checked by the
			// while-condition; cost is checked here so the just-recorded turn counts).
			if ( ! $ctx->budget->can_continue( $turns_taken ) ) {
				$outcome = $this->budget_outcome( $ctx->budget );
				break;
			}
		}

		// If the while-condition stopped the loop (turns/cost), record the meter's
		// reason — max_turns stays the template; a cost meter reports max_cost.
		if ( TurnResult::MAX_TURNS === $outcome ) {
			$outcome = $this->budget_outcome( $ctx->budget );
		}

		$activity_ids = $this->activity_ids_since( $activity_lo );
		$trace->record_event( $this->terminal_event_name( $outcome ), array(
			'agent_slug' => $agent_slug,
			'outcome'    => $outcome,
		), $this->ms_since( $run_started ) );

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
			$activity_ids,
			$pending,
			$is_frontend_surface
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
	 * @param array       $session     Session context for the memory + ordering
	 *                                 gates: { session_id, agent_slug, executed }.
	 * @return array { executed: bool, reason: string, result: mixed, deferred?: bool, detail?: string }
	 */
	private function dispatch( ToolCall $call, array $scope_index, TurnContext $ctx, array $agent, array $session = array() ) {
		$principal_error = $this->principal_guard_error( $ctx );
		if ( null !== $principal_error ) {
			return array(
				'executed' => false,
				'reason'   => 'principal_invalid',
				'result'   => $principal_error,
				'detail'   => $principal_error->get_error_message(),
			);
		}

		if ( $ctx->principals instanceof RunPrincipals && $ctx->principals->self_data_only() ) {
			$bound_call = ( new SelfDataPolicy() )->bind( $call, $ctx->principals );
			if ( $bound_call instanceof \WP_Error ) {
				return array(
					'executed' => false,
					'reason'   => 'self_data_policy_denied',
					'result'   => $bound_call,
					'detail'   => $bound_call->get_error_message(),
				);
			}
			$call = $bound_call;
		}

		// 1. Scope. Out-of-scope is a typed denial — never executed.
		if ( ! isset( $scope_index[ $call->ability ] ) ) {
			return array( 'executed' => false, 'reason' => 'out_of_scope', 'result' => null );
		}

		// 2. The ability must exist in the live registry.
		$ability = function_exists( 'wp_get_ability' ) ? wp_get_ability( $call->ability ) : null;
		if ( ! $ability || ! method_exists( $ability, 'execute' ) ) {
			return array( 'executed' => false, 'reason' => 'unknown_ability', 'result' => null );
		}

		// 3. Meta-dispatchers are transport wrappers. Preflight their inner target
		// through the SAME scope + approval gates before the wrapper can execute, so
		// granting a dispatcher never widens the agent's real ability scope.
		$inner_calls = $this->meta_dispatch_inner_calls( $call );
		if ( ! empty( $inner_calls ) ) {
			$chain_guard = $this->guard_meta_dispatch_chain( $call, $scope_index, $ctx, $agent, $session );
			if ( null !== $chain_guard ) {
				return $chain_guard;
			}
		}

		// 4. Approval gate. The gate composes (7b): remembered grants, precondition
		// rules, then the agent's approval_policy vs the ability's annotations. The
		// ENGINE'S ORDERING is unchanged (scope -> approval -> execute) — the gate
		// fills only the decision. A DEFER is a resumable PAUSE (the caller suspends
		// the run with the pending action recorded); a DENY is a recorded denial the
		// loop continues past.
		if ( empty( $inner_calls ) ) {
			$annotations = $this->annotations_of( $ability );
			$decision    = $ctx->approval_gate->decide( $call, $annotations, $agent, $session );
			if ( ApprovalGate::ALLOW !== $decision ) {
				// A gate that reports a specific reason (PolicyApprovalGate::last_reason)
				// gives a precise typed denial; the base interface only returns the enum,
				// so fall back to the generic reason for any other ApprovalGate.
				$specific = $this->gate_reason( $ctx->approval_gate, $decision );
				return array(
					'executed' => false,
					'reason'   => $specific['reason'],
					'detail'   => $specific['detail'],
					'deferred' => ( ApprovalGate::DEFER === $decision ),
					'result'   => null,
				);
			}
		}

		// 5. Enforce the WordPress capability boundary immediately before execution.
		// Approval governs whether the agent may attempt the action; the registered
		// ability's permission callback governs whether the current WordPress user may
		// perform it. Both must allow the call.
		$permission_guard = $this->ability_permission_guard( $ability, $call->args );
		if ( null !== $permission_guard ) {
			return $permission_guard;
		}

		$execution_error = $this->execution_guard_error( $ctx );
		if ( null !== $execution_error ) {
			return array(
				'executed' => false,
				'reason'   => 'execution_guard_failed',
				'result'   => $execution_error,
				'detail'   => $execution_error->get_error_message(),
			);
		}

		// Permission and approval callbacks are application code and can change the
		// active WordPress user. Revalidate after every preflight callback and at the
		// last possible point before the registry execution to close that TOCTOU gap.
		$principal_error = $this->principal_guard_error( $ctx );
		if ( null !== $principal_error ) {
			return array(
				'executed' => false,
				'reason'   => 'principal_invalid',
				'result'   => $principal_error,
				'detail'   => $principal_error->get_error_message(),
			);
		}

		// 6. Execute THROUGH the registry — the only execution path. The kernel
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
		$principal_runtime = $ctx->principals instanceof RunPrincipals ? $ctx->principals : null;
		try {
			if ( null !== $principal_runtime ) {
				PrincipalRuntime::enter( $principal_runtime );
			}
			$result = $ability->execute( $call->args );
		} catch ( \Throwable $e ) {
			return array(
				'executed' => false,
				'reason'   => 'execution_error',
				'result'   => null,
				'detail'   => $e->getMessage(),
			);
		} finally {
			if ( null !== $principal_runtime ) {
				PrincipalRuntime::leave();
			}
		}
		if ( $result instanceof \WP_Error ) {
			return array(
				'executed' => false,
				'reason'   => 'execution_error',
				'result'   => $result,
				'detail'   => $result->get_error_message(),
			);
		}
		return array( 'executed' => true, 'reason' => 'executed', 'result' => $result );
	}

	/** Return a typed error when an optional run-ownership guard no longer holds. */
	private function execution_guard_error( TurnContext $ctx ): ?\WP_Error {
		if ( ! is_callable( $ctx->execution_guard ) ) {
			return null;
		}

		try {
			$result = call_user_func( $ctx->execution_guard );
		} catch ( \Throwable $error ) {
			$result = null;
		}
		if ( true === $result ) {
			return null;
		}
		if ( $result instanceof \WP_Error ) {
			return $result;
		}

		return new \WP_Error(
			'mycelium_execution_guard_failed',
			'The run lost its execution guard and was stopped before further effects.',
			array( 'status' => 503 )
		);
	}

	/** Return a typed error when a member-facing principal pair is not valid now. */
	private function principal_guard_error( TurnContext $ctx ): ?\WP_Error {
		if ( ! ( $ctx->principals instanceof RunPrincipals ) ) {
			return 'member' === $ctx->run_surface
				? new \WP_Error(
					'mycelium_member_principal_invalid',
					'The member-facing run identity could not be validated.',
					array( 'status' => 403, 'reason' => 'missing' )
				)
				: null;
		}

		$result = $ctx->principals->validate_runtime();
		return $result instanceof \WP_Error ? $result : null;
	}

	/**
	 * Enforce a registered ability's WordPress permission callback.
	 *
	 * Only an explicit true permits execution. Missing callbacks, false values,
	 * WP_Error results, and thrown exceptions all fail closed behind one stable
	 * runtime error so provider feedback does not expose authorization internals.
	 *
	 * @param object $ability Registered WP_Ability instance.
	 * @param array  $args    Ability input.
	 * @return array|null Dispatch denial, or null when permission is granted.
	 */
	private function ability_permission_guard( $ability, array $args ) {
		$allowed = false;
		if ( method_exists( $ability, 'check_permissions' ) ) {
			try {
				$allowed = $ability->check_permissions( $args );
			} catch ( \Throwable $e ) {
				$allowed = false;
			}
		}

		if ( true === $allowed ) {
			return null;
		}

		$error = new \WP_Error(
			'mycelium_ability_permission_denied',
			'The registered ability denied permission for this execution.',
			array( 'status' => 403 )
		);

		return array(
			'executed' => false,
			'reason'   => 'permission_denied',
			'result'   => $error,
			'detail'   => $error->get_error_message(),
		);
	}

	/**
	 * Extract the inner ability target for known adapter meta-dispatchers.
	 *
	 * @param ToolCall $call Outer tool call.
	 * @return ToolCall[]
	 */
	private function meta_dispatch_inner_calls( ToolCall $call ) {
		$dispatcher = MetaDispatchGuard::canonical_name( $call->ability );

		if ( 'mcp-adapter/execute-ability' === $dispatcher ) {
			$target = $this->ability_name_from_tool_name( (string) ( $call->args['ability_name'] ?? '' ) );
			if ( '' === $target ) {
				return array();
			}
			$params = isset( $call->args['parameters'] ) && is_array( $call->args['parameters'] )
				? $call->args['parameters']
				: array();
			return array( new ToolCall( $target, $params, $call->call_id . ':inner' ) );
		}

		if ( 'mycelium/abilities-call' === $dispatcher ) {
			$target = $this->ability_name_from_tool_name( (string) ( $call->args['ability_name'] ?? '' ) );
			if ( '' === $target ) {
				return array();
			}
			$params = isset( $call->args['parameters'] ) && is_array( $call->args['parameters'] )
				? $call->args['parameters']
				: array();
			return array( new ToolCall( $target, $params, $call->call_id . ':inner' ) );
		}

		if ( 'mcp-adapter/batch-execute' === $dispatcher ) {
			$out      = array();
			$requests = isset( $call->args['requests'] ) && is_array( $call->args['requests'] ) ? $call->args['requests'] : array();
			foreach ( $requests as $i => $request ) {
				if ( ! is_array( $request ) ) {
					continue;
				}
				$target = $this->ability_name_from_tool_name( (string) ( $request['name'] ?? '' ) );
				if ( '' === $target ) {
					continue;
				}
				$args  = isset( $request['arguments'] ) && is_array( $request['arguments'] ) ? $request['arguments'] : array();
				$out[] = new ToolCall( $target, $args, $call->call_id . ':inner:' . (string) $i );
			}
			return $out;
		}

		return array();
	}

	/**
	 * Recursively preflight a meta-dispatcher chain before any wrapper executes.
	 *
	 * @param ToolCall    $call
	 * @param array       $scope_index
	 * @param TurnContext $ctx
	 * @param array       $agent
	 * @param array       $session
	 * @param int         $depth
	 * @return array|null Dispatch denial, or null when the inner target may proceed.
	 */
	private function guard_meta_dispatch_chain( ToolCall $call, array $scope_index, TurnContext $ctx, array $agent, array $session, $depth = 0 ) {
		if ( $depth > 4 ) {
			return array(
				'executed'       => false,
				'reason'         => 'meta_dispatch_depth_exceeded',
				'detail'         => 'meta-dispatch nesting is too deep: ' . $call->ability,
				'target_ability' => $call->ability,
				'target_args'    => $call->args,
				'result'         => null,
			);
		}

		foreach ( $this->meta_dispatch_inner_calls( $call ) as $inner_call ) {
			$guard = $this->guard_meta_dispatch_target( $inner_call, $scope_index, $ctx, $agent, $session, $depth );
			if ( null !== $guard ) {
				return $guard;
			}
		}

		return null;
	}

	/**
	 * Scope + approval + permission preflight for one meta-dispatch inner target.
	 *
	 * @param ToolCall    $inner_call
	 * @param array       $scope_index
	 * @param TurnContext $ctx
	 * @param array       $agent
	 * @param array       $session
	 * @param int         $depth
	 * @return array|null Dispatch denial, or null when the target may proceed.
	 */
	private function guard_meta_dispatch_target( ToolCall $inner_call, array $scope_index, TurnContext $ctx, array $agent, array $session, $depth = 0 ) {
		if ( ! isset( $scope_index[ $inner_call->ability ] ) ) {
			return array(
				'executed'       => false,
				'reason'         => 'out_of_scope',
				'detail'         => 'meta-dispatch target out of scope: ' . $inner_call->ability,
				'target_ability' => $inner_call->ability,
				'target_args'    => $inner_call->args,
				'result'         => null,
			);
		}

		$inner_ability = function_exists( 'wp_get_ability' ) ? wp_get_ability( $inner_call->ability ) : null;
		if ( ! $inner_ability || ! method_exists( $inner_ability, 'execute' ) ) {
			return array(
				'executed'       => false,
				'reason'         => 'unknown_ability',
				'detail'         => 'meta-dispatch target is not registered: ' . $inner_call->ability,
				'target_ability' => $inner_call->ability,
				'target_args'    => $inner_call->args,
				'result'         => null,
			);
		}

		$nested = $this->meta_dispatch_inner_calls( $inner_call );
		if ( ! empty( $nested ) ) {
			$nested_guard = $this->guard_meta_dispatch_chain( $inner_call, $scope_index, $ctx, $agent, $session, $depth + 1 );
			if ( null !== $nested_guard ) {
				return $nested_guard;
			}

			$permission_guard = $this->ability_permission_guard( $inner_ability, $inner_call->args );
			if ( null !== $permission_guard ) {
				$permission_guard['target_ability'] = $inner_call->ability;
				$permission_guard['target_args']    = $inner_call->args;
			}
			return $permission_guard;
		}

		$decision = $ctx->approval_gate->decide(
			$inner_call,
			$this->annotations_of( $inner_ability ),
			$agent,
			$session
		);
		if ( ApprovalGate::ALLOW === $decision ) {
			$permission_guard = $this->ability_permission_guard( $inner_ability, $inner_call->args );
			if ( null !== $permission_guard ) {
				$permission_guard['target_ability'] = $inner_call->ability;
				$permission_guard['target_args']    = $inner_call->args;
			}
			return $permission_guard;
		}

		$specific = $this->gate_reason( $ctx->approval_gate, $decision );
		return array(
			'executed'       => false,
			'reason'         => $specific['reason'],
			'detail'         => '' !== (string) $specific['detail'] ? $specific['detail'] : 'meta-dispatch target: ' . $inner_call->ability,
			'deferred'       => ( ApprovalGate::DEFER === $decision ),
			'target_ability' => $inner_call->ability,
			'target_args'    => $inner_call->args,
			'result'         => null,
		);
	}

	/**
	 * Normalize an MCP dash-form tool name to the canonical slash-form ability name.
	 *
	 * @param string $tool_name
	 * @return string
	 */
	private function ability_name_from_tool_name( $tool_name ) {
		$tool_name = (string) $tool_name;
		if ( '' === $tool_name || false !== strpos( $tool_name, '/' ) ) {
			return $tool_name;
		}
		if ( ! function_exists( 'wp_get_abilities' ) ) {
			return $tool_name;
		}
		$abilities = wp_get_abilities();
		if ( ! is_array( $abilities ) && ! ( $abilities instanceof \Traversable ) ) {
			return $tool_name;
		}
		foreach ( $abilities as $slug => $ability ) {
			if ( is_object( $ability ) && method_exists( $ability, 'get_name' ) ) {
				$slug = (string) $ability->get_name();
			} else {
				$slug = (string) $slug;
			}
			if ( '' !== $slug && str_replace( '/', '-', $slug ) === $tool_name ) {
				return $slug;
			}
		}
		return $tool_name;
	}

	// ── Prompt assembly ──────────────────────────────────────────────────────────

	/**
	 * Assemble the system instruction: agent role + assigned skill bodies +
	 * memory context. Each section is plain text, joined with separators.
	 *
	 * @param array       $agent
	 * @param TurnContext $ctx
	 * @param bool        $is_frontend_surface
	 * @return string
	 */
	private function assemble_system( array $agent, TurnContext $ctx, $is_frontend_surface = false ) {
		$blocks = array();

		$role = trim( (string) ( $agent['role'] ?? '' ) );
		if ( '' !== $role ) {
			$blocks[] = "# Role\n" . $role;
		}

		$skills = $this->inject_skills( $this->as_list( $agent['assigned_skills'] ?? array() ) );
		if ( '' !== $skills ) {
			$blocks[] = "# Skills\n" . $skills;
		}

		$memory = $this->can_use_memory_context( $ctx, (string) ( $agent['name'] ?? '' ), (bool) $is_frontend_surface )
			? $this->render_memory_context( $ctx->memory_context )
			: '';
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

	/**
	 * Visitor memory context is denied unless the run carries explicit consent.
	 *
	 * @param TurnContext $ctx
	 * @param string      $agent_slug
	 * @param bool        $is_frontend_surface
	 * @return bool
	 */
	private function can_use_memory_context( TurnContext $ctx, $agent_slug, $is_frontend_surface ) {
		if ( ! $is_frontend_surface ) {
			return true;
		}
		return $ctx->consent_gate->permits( ConsentGate::USE_MEMORY, array(
			'session_id' => $ctx->session_id,
			'agent_slug' => (string) $agent_slug,
		) );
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
	 * @param array|null  $pending      The action awaiting approval (paused runs).
	 * @param bool        $is_frontend_surface Whether this run is on the visitor surface.
	 * @return TurnResult
	 */
	private function finish( TurnContext $ctx, TurnTrace $trace, $agent_slug, $objective, $outcome, $final_text, array $executed, array $denials, $error = null, array $activity_ids = array(), $pending = null, $is_frontend_surface = false ) {
		$turns = $trace->turns();

		$transcript_id = null;
		if ( $this->can_persist_transcript( $ctx, $agent_slug, $outcome, (bool) $is_frontend_surface ) ) {
			$run = array(
				'session_id'   => $ctx->session_id,
				'agent_slug'   => $agent_slug,
				'objective'    => $objective,
				'outcome'      => $outcome,
				'turns'        => $turns,
				'final_text'   => $final_text,
				'activity_ids' => $activity_ids,
				'pending'      => $pending,
			);
			if ( $ctx->principals instanceof RunPrincipals ) {
				$run['principals'] = $ctx->principals->audit_data();
			}
			$doc = $ctx->transcripts->persist( $run );
			if ( is_object( $doc ) && isset( $doc->id ) ) {
				$transcript_id = (int) $doc->id;
			}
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
			'pending'       => $pending,
		) );
	}

	/**
	 * Visitor transcript storage is denied unless the run carries explicit consent.
	 *
	 * @param TurnContext $ctx
	 * @param string      $agent_slug
	 * @param string      $outcome
	 * @param bool        $is_frontend_surface
	 * @return bool
	 */
	private function can_persist_transcript( TurnContext $ctx, $agent_slug, $outcome, $is_frontend_surface ) {
		if ( ! $is_frontend_surface ) {
			return true;
		}
		return $ctx->consent_gate->permits( ConsentGate::STORE_TRANSCRIPT, array(
			'session_id' => $ctx->session_id,
			'agent_slug' => (string) $agent_slug,
			'outcome'    => (string) $outcome,
		) );
	}

	/**
	 * @param string $outcome
	 * @return string
	 */
	private function terminal_event_name( $outcome ) {
		if ( TurnResult::COMPLETED === $outcome ) {
			return 'completed';
		}
		if ( TurnResult::PAUSED === $outcome ) {
			return 'paused';
		}
		if ( in_array( $outcome, array( TurnResult::MAX_TURNS, TurnResult::MAX_COST, TurnResult::MAX_TOOL_CALLS, TurnResult::MAX_WALL_TIME ), true ) ) {
			return 'budget_exceeded';
		}
		return 'error';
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
	 * Resolve the model for this run: the per-agent `model`, else the global
	 * default-model setting. NEVER a silent auto-select — an empty return means
	 * neither is configured, and the caller raises mycelium_no_model_selected.
	 *
	 * @param array $agent The agent metadata.
	 * @return string The resolved model identifier, or '' when none is configured.
	 */
	private function resolve_model( array $agent ) {
		$per_agent = trim( (string) ( $agent['model'] ?? '' ) );
		if ( '' !== $per_agent ) {
			return $per_agent;
		}
		return ModelSettings::get_default_model();
	}

	/**
	 * Hand a turn's cost signal to the budget meter (7b).
	 *
	 * A meter that meters cost (BudgetMeter::record_usage) is given the provider
	 * result so it can read real token usage from it (when the SDK surfaces it) or
	 * fall back to its own turns/tool-call proxy. A meter that does not meter cost
	 * (TurnCapMeter — turns only) has no such method and is left untouched. The
	 * engine never depends on a cost meter existing; it only feeds one when present.
	 *
	 * @param BudgetMeter    $budget
	 * @param ProviderResult $result
	 * @param int            $turn
	 * @return void
	 */
	private function meter_cost( $budget, ProviderResult $result, $turn ) {
		if ( method_exists( $budget, 'record_usage' ) ) {
			$budget->record_usage( $result, (int) $turn );
		}
	}

	/**
	 * Whether the configured meter has room for an atomic group of tool calls.
	 *
	 * Meta-dispatch batches execute all of their inner calls behind one outer ability.
	 * A meter that supports the optional preflight seam can reject the whole wrapper
	 * before execution when those calls would cross its configured cap.
	 *
	 * @param BudgetMeter $budget
	 * @param int         $count
	 * @return bool
	 */
	private function can_dispatch_tool_calls( $budget, $count ) {
		if ( method_exists( $budget, 'can_dispatch_tool_calls' ) ) {
			return (bool) $budget->can_dispatch_tool_calls( max( 1, (int) $count ) );
		}
		return true;
	}

	/**
	 * Expand a meta-dispatch call to the leaf calls that consume tool-call budget.
	 *
	 * A normal call and a single-target dispatcher each consume one slot. A batch
	 * consumes one slot per recursively resolved leaf, so wrapping calls cannot turn a
	 * configured per-run cap into an unbounded execution channel.
	 *
	 * @param ToolCall $call
	 * @param int      $depth
	 * @return ToolCall[]
	 */
	private function metered_tool_calls( ToolCall $call, $depth = 0 ) {
		if ( $depth > 4 ) {
			return array( $call );
		}
		$inner_calls = $this->meta_dispatch_inner_calls( $call );
		if ( empty( $inner_calls ) ) {
			return array( $call );
		}

		$out = array();
		foreach ( $inner_calls as $inner_call ) {
			$out = array_merge( $out, $this->metered_tool_calls( $inner_call, $depth + 1 ) );
		}
		return empty( $out ) ? array( $call ) : $out;
	}

	/**
	 * Hand dispatched tool calls to the budget meter (C6).
	 *
	 * A meter that meters per-tool budgets receives the call after the dispatch result
	 * has been recorded. Meters without record_tool_call() remain valid.
	 *
	 * @param BudgetMeter $budget
	 * @param ToolCall[]  $calls
	 * @param array       $dispatch
	 * @param int         $duration_ms
	 * @param int         $turn
	 * @return void
	 */
	private function meter_tool_calls( $budget, array $calls, array $dispatch, $duration_ms, $turn ) {
		if ( method_exists( $budget, 'record_tool_call' ) ) {
			foreach ( $calls as $call ) {
				if ( $call instanceof ToolCall ) {
					$budget->record_tool_call( $call, $dispatch, (int) $duration_ms, (int) $turn );
				}
			}
		}
	}

	/**
	 * Map a spent budget to its TurnResult outcome.
	 *
	 * The meter names WHY it is spent. max_turns stays the existing template; newer
	 * meters can report cost, tool-call, or wall-time caps.
	 *
	 * @param BudgetMeter $budget
	 * @return string
	 */
	private function budget_outcome( $budget ) {
		$reason = (string) $budget->exhausted_reason();
		if ( TurnResult::MAX_COST === $reason ) {
			return TurnResult::MAX_COST;
		}
		if ( TurnResult::MAX_TOOL_CALLS === $reason ) {
			return TurnResult::MAX_TOOL_CALLS;
		}
		if ( TurnResult::MAX_WALL_TIME === $reason ) {
			return TurnResult::MAX_WALL_TIME;
		}
		return TurnResult::MAX_TURNS;
	}

	/**
	 * The typed reason + detail for a non-ALLOW gate decision.
	 *
	 * A gate exposing last_reason() (PolicyApprovalGate) gives a precise reason
	 * (remembered_deny, precondition_unmet, policy_denied, policy_deferred). Any
	 * other ApprovalGate only returns the enum, so map it to the generic reason
	 * the 7a engine used (approval_deferred / approval_denied).
	 *
	 * @param ApprovalGate $gate
	 * @param string       $decision DEFER | DENY.
	 * @return array { reason: string, detail: string }
	 */
	private function gate_reason( $gate, $decision ) {
		if ( method_exists( $gate, 'last_reason' ) ) {
			$last = $gate->last_reason();
			if ( is_array( $last ) && ! empty( $last['reason'] ) ) {
				return array(
					'reason' => (string) $last['reason'],
					'detail' => (string) ( $last['detail'] ?? '' ),
				);
			}
		}
		return array(
			'reason' => ( ApprovalGate::DEFER === $decision ) ? 'approval_deferred' : 'approval_denied',
			'detail' => '',
		);
	}

	/**
	 * Whether the current run is on the frontend (visitor) surface.
	 *
	 * TurnContext::run_surface is authoritative when present: multi-surface agents
	 * can run in the admin cockpit without being treated as anonymous visitors. The
	 * fallback preserves the older pure-engine test shape where a frontend-only agent
	 * implies the visitor surface. Visitor runs harden the offered scope to
	 * provably-read abilities and require explicit transcript consent.
	 *
	 * @param array $agent The agent metadata.
	 * @param TurnContext $ctx
	 * @return bool
	 */
	private function is_frontend_run( array $agent, TurnContext $ctx ) {
		if ( '' !== (string) $ctx->run_surface ) {
			return 'frontend' === (string) $ctx->run_surface;
		}
		return in_array( 'frontend', $this->as_list( $agent['surfaces'] ?? array() ), true );
	}

	/**
	 * Build the slug => annotations map for a set of resolved slugs, read from the
	 * live registry — the SAME source dispatch() reads at decision time, so the
	 * hardening filter and the approval gate agree on what is a read. A slug whose
	 * ability is absent from the registry (or exposes no annotations) maps to an
	 * empty bucket: VisitorScope treats an unannotated slug as unknown-shape and
	 * strips it (deny-when-unsure).
	 *
	 * @param string[] $slugs
	 * @return array slug => annotations bucket.
	 */
	private function annotations_for_slugs( array $slugs ) {
		$map = array();
		foreach ( $slugs as $slug ) {
			$ability      = function_exists( 'wp_get_ability' ) ? wp_get_ability( $slug ) : null;
			$map[ $slug ] = $ability ? $this->annotations_of( $ability ) : array();
		}
		return $map;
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
	 * Canonical vocabulary (agents-api, Stage C2): the run's messages use the
	 * normalized message envelope — {role, content} with the canonical role set
	 * (user | assistant | tool). Those roles are already aligned and are fed verbatim
	 * to the provider (behavior-bearing → never renamed). This tool-result envelope
	 * embeds {ability, call_id} INSIDE the content JSON rather than as top-level
	 * tool_call_id/name fields; the model READS that text, so normalizing the inner
	 * shape is a behavior change deferred to a conform-depth stage, NOT a C2 rename.
	 * See NOTE — C2 Vocabulary Symbol Map (Mycelium → agents-api).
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
		$envelope = $this->truncate_tool_envelope( $envelope );
		$encoded = wp_json_encode( $envelope );
		return is_string( $encoded ) ? $encoded : '';
	}

	/**
	 * Bound tool feedback before it re-enters the model prompt.
	 *
	 * @param array $envelope
	 * @return array
	 */
	private function truncate_tool_envelope( array $envelope ) {
		$truncated = false;
		$removed   = 0;
		$envelope  = $this->truncate_tool_value( $envelope, $truncated, $removed );
		$encoded   = wp_json_encode( $envelope );
		if ( is_string( $encoded ) && strlen( $encoded ) <= self::TOOL_MESSAGE_MAX_BYTES ) {
			if ( $truncated ) {
				$envelope['truncation'] = array(
					'truncated'     => true,
					'max_bytes'     => self::TOOL_MESSAGE_MAX_BYTES,
					'removed_bytes' => $removed,
				);
				$encoded = wp_json_encode( $envelope );
				if ( ! is_string( $encoded ) || strlen( $encoded ) > self::TOOL_MESSAGE_MAX_BYTES ) {
					return $this->fallback_tool_envelope( $envelope );
				}
			}
			return $envelope;
		}

		return $this->fallback_tool_envelope( $envelope );
	}

	/**
	 * @param array $envelope
	 * @return array
	 */
	private function fallback_tool_envelope( array $envelope ) {
		$result = array( 'summary' => 'Tool result exceeded the feedback size limit.' );
		if ( isset( $envelope['result'] ) && is_array( $envelope['result'] ) && isset( $envelope['result']['error'] ) ) {
			$result = array(
				'error'   => $this->json_safe_string( (string) $envelope['result']['error'], 128 ),
				'message' => 'Tool error message exceeded the feedback size limit.',
			);
		}
		return array(
			'ability'    => $this->utf8_prefix( (string) ( $envelope['ability'] ?? '' ), 128 ),
			'call_id'    => $this->utf8_prefix( (string) ( $envelope['call_id'] ?? '' ), 128 ),
			'result'     => $result,
			'truncation' => array(
				'truncated' => true,
				'max_bytes' => self::TOOL_MESSAGE_MAX_BYTES,
				'fallback'  => 'summary',
			),
		);
	}

	/**
	 * @param mixed $value
	 * @param bool  $truncated
	 * @param int   $removed
	 * @return mixed
	 */
	private function truncate_tool_value( $value, &$truncated, &$removed ) {
		if ( is_string( $value ) ) {
			$length = strlen( $value );
			if ( $length > self::TOOL_MESSAGE_STRING_BYTES ) {
				$truncated = true;
				$suffix    = '... [truncated]';
				$limit     = max( 0, self::TOOL_MESSAGE_STRING_BYTES - strlen( $suffix ) );
				$removed  += $length - $limit;
				return $this->utf8_prefix( $value, $limit ) . $suffix;
			}
			$safe = $this->json_safe_string( $value, self::TOOL_MESSAGE_STRING_BYTES );
			if ( $safe !== $value ) {
				$truncated = true;
				$removed  += max( 0, strlen( $value ) - strlen( $safe ) );
			}
			return $safe;
		}
		if ( is_array( $value ) ) {
			$out   = array();
			$count = 0;
			foreach ( $value as $key => $item ) {
				if ( $count >= 50 ) {
					$truncated = true;
					$removed++;
					continue;
				}
				$out[ $key ] = $this->truncate_tool_value( $item, $truncated, $removed );
				$count++;
			}
			return $out;
		}
		return $value;
	}

	/**
	 * @param string $value
	 * @param int    $limit
	 * @return string
	 */
	private function utf8_prefix( $value, $limit ) {
		$limit = max( 0, (int) $limit );
		if ( function_exists( 'mb_strcut' ) ) {
			return mb_strcut( $value, 0, $limit, 'UTF-8' );
		}
		$slice = substr( $value, 0, $limit );
		while ( '' !== $slice && false !== function_exists( 'preg_match' ) && 1 !== preg_match( '//u', $slice ) ) {
			$slice = substr( $slice, 0, -1 );
		}
		return $slice;
	}

	/**
	 * @param string $value
	 * @param int    $limit
	 * @return string
	 */
	private function json_safe_string( $value, $limit ) {
		$value = $this->utf8_prefix( (string) $value, (int) $limit );
		if ( 1 === preg_match( '//u', $value ) ) {
			return $value;
		}
		return preg_replace( '/[^\x20-\x7E]/', '', $value );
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
