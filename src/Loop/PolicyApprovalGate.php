<?php
/**
 * Loop — PolicyApprovalGate: the real approvals-with-memory gate (Stage 7b).
 *
 * Replaces DefaultApprovalGate as the wired-in default. It COMPOSES four layers
 * on top of the engine's scope gate (PRINCIPLES 5: approvals compose atop scope +
 * WP caps, never replace) — the engine's gate ordering (scope -> approval ->
 * execute) is unchanged; this fills the approval DECISION only. The decision is
 * conservative: when unsure, deny or pause.
 *
 * Decision order (first match wins):
 *
 *   1. REMEMBERED DENY — a stored approval-grant denying this ability for this
 *      agent (the Wayland learned-permissions pattern). DENY WINS, checked first,
 *      so a remembered deny is always enforced regardless of policy.
 *   2. PRECONDITION — an operator precondition-rule ("X requires Y earlier in this
 *      session") that is UNSATISFIED for this call => DENY (look before you act).
 *      No rules / no applicable rule = no gating (conservative default).
 *   3. REMEMBERED ALLOW — a stored grant allowing this ability => ALLOW, short-
 *      circuiting the policy DEFER (the operator already approved it once).
 *   4. POLICY MATRIX — the agent's approval_policy against the ability's
 *      annotations:
 *        auto                 every op ALLOW (operator delegated fully).
 *        read-only            read ALLOW; write/destructive/unannotated DENY (hard
 *                             — read-only never escalates to a pause).
 *        ask-on-write         read ALLOW; write/destructive/unannotated DEFER.
 *        ask-on-destructive   read + write ALLOW; destructive/unannotated DEFER.
 *      An unannotated ability (unknown shape) is treated as not-read => the
 *      conservative branch (DEFER under the ask-* policies, DENY under read-only).
 *
 * A DEFER is the engine's resumable pause: the engine records the pending action
 * and suspends the run (resumable when an operator approves — a remembered ALLOW
 * grant lets the resumed run proceed). This gate does not itself pause; it reports
 * DEFER and the engine owns the pause/resume mechanics.
 *
 * `last_reason()` exposes a specific reason string for the most recent non-ALLOW
 * decision (remembered_deny, precondition_unmet, policy_denied, policy_deferred)
 * so the engine can record a precise typed denial in the trace + transcript. It is
 * NOT on the ApprovalGate interface (that stays minimal/frozen); the engine reads
 * it defensively via method_exists.
 *
 * Copyright (C) 2026 Influencentricity | Wicked Evolutions
 * License: GPL-2.0-or-later
 *
 * @package WickedEvolutions\Mycelium\Loop
 */

namespace WickedEvolutions\Mycelium\Loop;

defined( 'ABSPATH' ) || exit;

final class PolicyApprovalGate implements ApprovalGate {

	/** Valid policies (mirrors Agent::APPROVAL_POLICIES — the frozen contract). */
	const POLICIES = array( 'auto', 'ask-on-write', 'ask-on-destructive', 'read-only' );

	/** @var GrantStore Remembered approvals. */
	private $grants;

	/** @var PreconditionStore Session-ordering rules. */
	private $preconditions;

	/** @var array Specific reason + detail for the most recent non-ALLOW decision. */
	private $last = array( 'reason' => '', 'detail' => '' );

	/**
	 * @param GrantStore|null        $grants        Remembered-approvals store.
	 * @param PreconditionStore|null $preconditions Precondition-rule store.
	 */
	public function __construct( $grants = null, $preconditions = null ) {
		$this->grants        = $grants instanceof GrantStore ? $grants : new GrantStore();
		$this->preconditions = $preconditions instanceof PreconditionStore ? $preconditions : new PreconditionStore();
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param ToolCall $call
	 * @param array    $annotations
	 * @param array    $agent
	 * @param array    $session { session_id?, agent_slug?, executed? }
	 * @return string
	 */
	public function decide( ToolCall $call, array $annotations, array $agent, array $session = array() ) {
		$this->last = array( 'reason' => '', 'detail' => '' );

		$agent_slug = (string) ( $session['agent_slug'] ?? ( $agent['name'] ?? '' ) );
		$executed   = isset( $session['executed'] ) && is_array( $session['executed'] ) ? $session['executed'] : array();

		// 1. Remembered DENY wins, always — checked before everything.
		$remembered = $this->grants->decision_for( $agent_slug, $call->ability );
		if ( is_wp_error( $remembered ) ) {
			$this->last = array( 'reason' => 'control_store_unreadable', 'detail' => $remembered->get_error_code() );
			return self::DENY;
		}
		if ( GrantStore::DENY === $remembered ) {
			$this->last = array( 'reason' => 'remembered_deny', 'detail' => $call->ability );
			return self::DENY;
		}

		// 2. Precondition: an unsatisfied "X requires Y earlier" rule => DENY.
		$requirement = $this->preconditions->requirement_for( $agent_slug, $call->ability, $executed );
		if ( is_wp_error( $requirement ) ) {
			$this->last = array( 'reason' => 'control_store_unreadable', 'detail' => $requirement->get_error_code() );
			return self::DENY;
		}
		if ( null !== $requirement ) {
			$this->last = array(
				'reason' => 'precondition_unmet',
				'detail' => $requirement['target'] . ' requires ' . $requirement['prerequisite'] . ' earlier this session',
			);
			return self::DENY;
		}

		// 3. Remembered ALLOW short-circuits the policy DEFER.
		if ( GrantStore::ALLOW === $remembered ) {
			return self::ALLOW;
		}

		// 4. Policy matrix against the annotations.
		return $this->policy_decision( $agent, $annotations, $call );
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
	 * Apply the agent's approval_policy to the ability's annotations.
	 *
	 * @param array    $agent
	 * @param array    $annotations
	 * @param ToolCall $call
	 * @return string ALLOW | DENY | DEFER.
	 */
	private function policy_decision( array $agent, array $annotations, ToolCall $call ) {
		$policy = (string) ( $agent['approval_policy'] ?? 'ask-on-write' );
		if ( ! in_array( $policy, self::POLICIES, true ) ) {
			$policy = 'ask-on-write'; // unknown policy => the safe default.
		}

		// An ability is "annotated" when the Registrar's annotation bucket is present
		// (it always carries readonly/destructive booleans + a permission key). An
		// EMPTY bucket means the ability did not expose its shape — unknown, treated
		// conservatively (never as a known write).
		$annotated      = ! empty( $annotations );
		$is_read        = ! empty( $annotations['readonly'] );
		$is_destructive = ! empty( $annotations['destructive'] );
		// A WRITE is annotated, not-read, not-destructive. An unannotated ability is
		// NOT a write — it is the unknown shape, routed to the conservative branch.
		$is_write = $annotated && ! $is_read && ! $is_destructive;

		switch ( $policy ) {
			case 'auto':
				// Operator delegated fully — every in-scope op proceeds.
				return self::ALLOW;

			case 'read-only':
				if ( $is_read ) {
					return self::ALLOW;
				}
				// read-only NEVER escalates to a pause: anything that could change
				// state (and any unknown shape) is a hard deny (no approver path).
				$this->last = array( 'reason' => 'policy_denied', 'detail' => 'read-only: ' . $call->ability );
				return self::DENY;

			case 'ask-on-destructive':
				if ( $is_read || $is_write ) {
					return self::ALLOW;
				}
				// destructive OR unannotated (unknown shape) => pause for approval.
				$this->last = array( 'reason' => 'policy_deferred', 'detail' => 'ask-on-destructive: ' . $call->ability );
				return self::DEFER;

			case 'ask-on-write':
			default:
				if ( $is_read ) {
					return self::ALLOW;
				}
				// write/destructive/unannotated => pause for approval.
				$this->last = array( 'reason' => 'policy_deferred', 'detail' => 'ask-on-write: ' . $call->ability );
				return self::DEFER;
		}
	}
}
