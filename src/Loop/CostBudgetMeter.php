<?php
/**
 * Loop — CostBudgetMeter: the real budget (turns + cost + tools + wall time).
 *
 * Enforces Agent-contract budget fields behind the same BudgetMeter seam:
 *   - max_turns  the hard turn cap (TurnCapMeter's job, kept here so one meter
 *                enforces the whole budget; same default 8, ceiling 50 clamp).
 *   - max_cost   the 7a-deferred field, now enforced as a TOKEN budget.
 *   - max_tool_calls the per-run dispatched tool-call cap.
 *   - max_wall_seconds the per-run elapsed wall-clock cap.
 *
 * ── The cost signal (the brief's flagged finding) ─────────────────────────────
 * The WordPress AI Client DOES surface token usage: GenerativeAiResult::
 * getTokenUsage() returns a TokenUsage with getPromptTokens()/getCompletionTokens()/
 * getTotalTokens() (VERIFIED-STATIC against the cloned php-ai-client —
 * src/Results/DTO/GenerativeAiResult.php:138, TokenUsage.php:80/92/104). So REAL
 * token metering is possible the moment a usage-bearing provider runs.
 *
 * What the SDK does NOT surface is a CURRENCY cost — there is no cost/price field
 * anywhere in the SDK (grep across both clones, positive control passed). Turning
 * tokens into dollars would need a Mycelium-maintained per-model price table.
 * Therefore `max_cost` is metered in TOKENS (the real, SDK-surfaced unit), not
 * currency. A currency interpretation is a later layer (a price table) — flagged.
 *
 * ── Proxy fallback (flagged) ──────────────────────────────────────────────────
 * When a turn's provider result carries no usage (WordPress 6.9 where the AI
 * Client is absent and the run never starts; the FakeProvider unless scripted; a
 * provider returning TokenUsage(0,0,0)), the meter falls back to a PROXY: it
 * counts a fixed per-turn token estimate. `using_proxy()` is true whenever any
 * turn was proxy-counted, so the caller can FLAG that the cost figure is an
 * estimate, not measured — real cost awaits a usage-bearing provider.
 *
 * ── Session key (the 7c frontend primitive) ──────────────────────────────────
 * The meter carries an optional session key (a per-session or per-IP identifier).
 * 7a/7b run one meter per run; the key is the hook 7c's visitor surface needs to
 * aggregate spend across runs that share a session/IP (per-IP rate-of-spend caps).
 * The meter stores + exposes it now (session_key()); cross-run aggregation is the
 * 7c store's job, not the meter's.
 *
 * Exhaustion is a clean typed termination: can_continue() returns false and
 * exhausted_reason() names max_turns, max_cost, max_tool_calls, or max_wall_time —
 * the engine maps it to the matching TurnResult outcome.
 *
 * Copyright (C) 2026 Influencentricity | Wicked Evolutions
 * License: GPL-2.0-or-later
 *
 * @package WickedEvolutions\Mycelium\Loop
 */

namespace WickedEvolutions\Mycelium\Loop;

defined( 'ABSPATH' ) || exit;

final class CostBudgetMeter implements BudgetMeter {

	/** Conservative default turn cap when an agent declares none. */
	const DEFAULT_MAX_TURNS = 8;

	/** Hard ceiling — an agent cannot raise the turn cap above this. */
	const CEILING_MAX_TURNS = 50;

	/**
	 * Per-turn token estimate used by the PROXY when a turn surfaces no real usage.
	 * A deliberately blunt constant — the proxy only exists to keep a runaway loop
	 * bounded by cost when usage is unavailable; it is NOT a measurement.
	 */
	const PROXY_TOKENS_PER_TURN = 1000;

	/** @var int The effective turn cap. */
	private $max_turns;

	/** @var int|null The token budget (null = no cost cap, turns-only). */
	private $max_cost;

	/** @var int|null The dispatched tool-call budget (null = no tool cap). */
	private $max_tool_calls;

	/** @var float|null The wall-clock budget in seconds (null = no wall cap). */
	private $max_wall_seconds;

	/** @var string Optional session/IP key (the 7c aggregation hook). */
	private $session_key;

	/** @var int Tokens spent so far this run. */
	private $tokens_spent = 0;

	/** @var bool Whether any turn was proxy-counted (no real usage surfaced). */
	private $used_proxy = false;

	/** @var int Tool calls dispatched so far this run. */
	private $tool_calls = 0;

	/** @var float Monotonic-ish start timestamp for this run-local meter. */
	private $started_at;

	/** @var string The reason the budget is spent, set when a cap trips. */
	private $reason = 'max_turns';

	/**
	 * @param array $opts {
	 *   @type int|null    max_turns   Turn cap; default DEFAULT_MAX_TURNS, clamped [1, CEILING].
	 *   @type int|float|null max_cost The token budget; null = no cost cap.
	 *   @type int|null    max_tool_calls Tool-call cap; null = no tool cap. 0 trips immediately.
	 *   @type int|float|null max_wall_seconds Wall-clock cap; null = no wall cap. 0 trips immediately.
	 *   @type string      session_key Optional per-session / per-IP key.
	 * }
	 */
	public function __construct( array $opts = array() ) {
		$requested = ( ! isset( $opts['max_turns'] ) || '' === (string) $opts['max_turns'] || null === $opts['max_turns'] )
			? self::DEFAULT_MAX_TURNS
			: (int) $opts['max_turns'];
		$this->max_turns = max( 1, min( self::CEILING_MAX_TURNS, $requested ) );

		$this->max_cost = ( ! isset( $opts['max_cost'] ) || '' === (string) $opts['max_cost'] || null === $opts['max_cost'] )
			? null
			: max( 0, (int) round( (float) $opts['max_cost'] ) );

		$this->max_tool_calls = ( ! isset( $opts['max_tool_calls'] ) || '' === (string) $opts['max_tool_calls'] || null === $opts['max_tool_calls'] )
			? null
			: max( 0, (int) $opts['max_tool_calls'] );

		$this->max_wall_seconds = ( ! isset( $opts['max_wall_seconds'] ) || '' === (string) $opts['max_wall_seconds'] || null === $opts['max_wall_seconds'] )
			? null
			: max( 0.0, (float) $opts['max_wall_seconds'] );

		$this->session_key = (string) ( $opts['session_key'] ?? '' );
		$this->started_at  = microtime( true );
	}

	/**
	 * Whether another turn is within BOTH the turn cap and the cost cap.
	 *
	 * @param int $turns_taken Turns already completed.
	 * @return bool
	 */
	public function can_continue( $turns_taken ) {
		if ( null !== $this->max_cost && $this->tokens_spent >= $this->max_cost ) {
			$this->reason = 'max_cost';
			return false;
		}
		if ( null !== $this->max_tool_calls && $this->tool_calls >= $this->max_tool_calls ) {
			$this->reason = 'max_tool_calls';
			return false;
		}
		if ( null !== $this->max_wall_seconds && $this->elapsed_seconds() >= $this->max_wall_seconds ) {
			$this->reason = 'max_wall_time';
			return false;
		}
		if ( (int) $turns_taken >= $this->max_turns ) {
			$this->reason = 'max_turns';
			return false;
		}
		return true;
	}

	/**
	 * The reason the budget is spent (recorded when can_continue() is false).
	 *
	 * @return string `max_turns`, `max_cost`, `max_tool_calls`, or `max_wall_time`.
	 */
	public function exhausted_reason() {
		return $this->reason;
	}

	/**
	 * Accumulate a turn's cost (the optional cost seam the engine calls).
	 *
	 * Reads REAL token usage off the provider result when present; otherwise counts
	 * the PROXY estimate and records that the figure is now an estimate.
	 *
	 * @param ProviderResult $result The turn's result.
	 * @param int            $turn   1-based turn number (unused; kept for the seam).
	 * @return void
	 */
	public function record_usage( ProviderResult $result, $turn = 0 ) {
		if ( is_array( $result->usage ) && (int) ( $result->usage['total_tokens'] ?? 0 ) > 0 ) {
			$this->tokens_spent += (int) $result->usage['total_tokens'];
			return;
		}
		// No real usage surfaced — apply the flagged proxy.
		$this->tokens_spent += self::PROXY_TOKENS_PER_TURN;
		$this->used_proxy    = true;
	}

	/**
	 * Accumulate one dispatched tool call.
	 *
	 * The dispatch payload and timing are accepted for the seam; this meter only
	 * counts calls. Future meters can price tools differently without changing the
	 * engine loop.
	 *
	 * @param ToolCall $call The dispatched call.
	 * @param array    $dispatch Dispatch result metadata.
	 * @param int      $duration_ms Dispatch duration.
	 * @param int      $turn 1-based turn number.
	 * @return void
	 */
	public function record_tool_call( ToolCall $call, array $dispatch = array(), $duration_ms = 0, $turn = 0 ) {
		$this->tool_calls++;
	}

	/**
	 * Whether an atomic tool group fits without crossing the configured call cap.
	 *
	 * TurnEngine uses this optional preflight seam for meta-dispatch batches. Rejecting
	 * before the wrapper executes is essential because a partial batch cannot be rolled
	 * back after its inner abilities have run.
	 *
	 * @param int $count Number of effective leaf calls in the group.
	 * @return bool
	 */
	public function can_dispatch_tool_calls( $count = 1 ) {
		$count = max( 1, (int) $count );
		if ( null !== $this->max_tool_calls && ( $this->tool_calls + $count ) > $this->max_tool_calls ) {
			$this->reason = 'max_tool_calls';
			return false;
		}
		return true;
	}

	/** @return int The effective turn cap. */
	public function max_turns() {
		return $this->max_turns;
	}

	/** @return int|null The token budget, or null when no cost cap is set. */
	public function max_cost() {
		return $this->max_cost;
	}

	/** @return int|null The tool-call cap, or null when no tool cap is set. */
	public function max_tool_calls() {
		return $this->max_tool_calls;
	}

	/** @return float|null The wall-clock cap in seconds, or null when no wall cap is set. */
	public function max_wall_seconds() {
		return $this->max_wall_seconds;
	}

	/** @return int Tokens spent so far this run. */
	public function tokens_spent() {
		return $this->tokens_spent;
	}

	/**
	 * @return bool Whether the cost figure is a proxy estimate (no real usage on
	 *              at least one turn) rather than measured tokens. The caller should
	 *              FLAG a proxy-derived cost as an estimate.
	 */
	public function using_proxy() {
		return $this->used_proxy;
	}

	/** @return int Tool calls dispatched so far this run. */
	public function tool_calls() {
		return $this->tool_calls;
	}

	/** @return float Elapsed wall-clock seconds for this run-local meter. */
	public function elapsed_seconds() {
		return max( 0.0, microtime( true ) - $this->started_at );
	}

	/** @return string The session/IP key (the 7c aggregation hook), or ''. */
	public function session_key() {
		return $this->session_key;
	}
}
