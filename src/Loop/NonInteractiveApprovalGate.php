<?php
/**
 * Loop — NonInteractiveApprovalGate: the scheduled/anonymous posture (Stage 7c).
 *
 * The Hermes governance lesson, made a gate: a run with NO HUMAN to answer a pause
 * must NEVER pause indefinitely. This gate WRAPS an inner ApprovalGate (the real
 * PolicyApprovalGate by default — remembered grants + precondition rules + the
 * policy matrix all still apply) and converts any DEFER it would return into a
 * DENY. A scheduled job (or any non-interactive surface) therefore gets a STRICTER
 * posture than an interactive cockpit run: where the cockpit would pause and wait
 * for an admin to approve, the job simply does not perform that action and records
 * why (deny-and-record).
 *
 * What it does NOT change:
 *   - A remembered ALLOW still allows (an operator pre-approved the action OUT of
 *     band — that is not a runtime pause, so it is honoured). This is how a job CAN
 *     be granted a write: the operator records the allow first, via mycelium/approvals-grant.
 *   - A remembered DENY still denies (deny wins, unchanged).
 *   - A precondition-unmet DENY still denies (unchanged).
 *   - An ALLOW from the policy matrix (e.g. a read under read-only, or any op under
 *     auto) still allows (unchanged).
 * ONLY the inner gate's DEFER becomes DENY. Reads still flow; an unapproved write
 * is denied-and-recorded instead of pausing the run forever.
 *
 * Seam discipline: this is a pure decorator over the ApprovalGate interface. The
 * engine's scope -> approval -> execute ordering is untouched; the engine cannot
 * tell a wrapped gate from any other (it composes the same surface). `last_reason()`
 * is forwarded from the inner gate when present, and a converted DEFER reports a
 * `non_interactive_denied` reason so the transcript shows WHY a write that would
 * have paused interactively did not run in a job.
 *
 * Copyright (C) 2026 Influencentricity | Wicked Evolutions
 * License: GPL-2.0-or-later
 *
 * @package WickedEvolutions\Mycelium\Loop
 */

namespace WickedEvolutions\Mycelium\Loop;

defined( 'ABSPATH' ) || exit;

final class NonInteractiveApprovalGate implements ApprovalGate {

	/** @var ApprovalGate The inner gate whose decision this one constrains. */
	private $inner;

	/** @var array Reason + detail for the most recent converted DEFER -> DENY. */
	private $last = array( 'reason' => '', 'detail' => '' );

	/**
	 * @param ApprovalGate|null $inner The wrapped gate (default: PolicyApprovalGate
	 *                                 with its own stores — remembered grants and
	 *                                 precondition rules apply as for interactive runs).
	 */
	public function __construct( $inner = null ) {
		$this->inner = $inner instanceof ApprovalGate ? $inner : new PolicyApprovalGate();
	}

	/**
	 * {@inheritDoc}
	 *
	 * Defers from the inner gate become DENY (the non-interactive constraint); every
	 * other decision passes through unchanged.
	 *
	 * @param ToolCall $call
	 * @param array    $annotations
	 * @param array    $agent
	 * @param array    $session
	 * @return string ALLOW | DENY (never DEFER).
	 */
	public function decide( ToolCall $call, array $annotations, array $agent, array $session = array() ) {
		$this->last = array( 'reason' => '', 'detail' => '' );
		$decision   = $this->inner->decide( $call, $annotations, $agent, $session );

		if ( self::DEFER === $decision ) {
			// No human to answer the pause — deny and record (never pause forever).
			$inner_reason = $this->inner_reason();
			$this->last   = array(
				'reason' => 'non_interactive_denied',
				'detail' => 'a scheduled/non-interactive run cannot pause for approval; '
					. ( '' !== $inner_reason['detail'] ? $inner_reason['detail'] : $call->ability )
					. ' was denied-and-recorded instead of pausing',
			);
			return self::DENY;
		}

		// Pass through ALLOW / DENY; forward the inner reason for a DENY.
		if ( self::DENY === $decision ) {
			$this->last = $this->inner_reason();
		}
		return $decision;
	}

	/**
	 * The specific reason + detail for the most recent non-ALLOW decision.
	 *
	 * @return array { reason: string, detail: string }
	 */
	public function last_reason() {
		return $this->last;
	}

	/**
	 * Read the inner gate's last_reason() when it exposes one, else an empty pair.
	 *
	 * @return array { reason: string, detail: string }
	 */
	private function inner_reason() {
		if ( method_exists( $this->inner, 'last_reason' ) ) {
			$last = $this->inner->last_reason();
			if ( is_array( $last ) ) {
				return array(
					'reason' => (string) ( $last['reason'] ?? '' ),
					'detail' => (string) ( $last['detail'] ?? '' ),
				);
			}
		}
		return array( 'reason' => '', 'detail' => '' );
	}
}
