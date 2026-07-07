<?php
/**
 * Loop — ApprovalGate interface + 7a default posture (Stage 7a).
 *
 * The seam 7b ("approvals-with-memory") plugs into. In 7a it ships ONE
 * conservative implementation and nothing more — no approvals UI, no stored
 * decisions, no remembered grants. That is deliberately 7b's surface.
 *
 * The gate is consulted AFTER the engine has confirmed a requested ability is in
 * the agent's resolved scope, and BEFORE it executes. It answers one question:
 * may this in-scope call proceed without a human in the loop right now?
 *
 *   Decision::ALLOW   — execute now.
 *   Decision::DENY    — do not execute; record a typed denial in the trace.
 *   Decision::DEFER   — a human must approve first; 7a has no approval surface, so
 *                       the engine treats a DEFER as a recorded denial-for-now
 *                       (conservative: when in doubt, do not act). 7b turns this
 *                       into a real pause/resume.
 *
 * 7a default — DefaultApprovalGate (deny-writes-default):
 *   - readonly abilities (annotation readonly=true)         -> ALLOW
 *   - everything else (write, destructive, unannotated)     -> DEFER
 * i.e. reads flow; anything that could change state waits for an approver that
 * 7a does not yet provide, so in 7a it does not execute. This is the conservative
 * posture the brief mandates.
 *
 * ── Canonical vocabulary (agents-api, Stage C2) — a recorded COLLISION ─────────
 * ALLOW | DENY | DEFER are the mediation DECISION (an output). They are NOT the
 * canonical action policy `direct | preview | forbidden`, which classifies an ACTION
 * (an input rule). These are two distinct agents-api concepts, so the names are NOT
 * forced onto each other (PLAN constraint 5) — recorded unresolved-by-design. The
 * values are also stored in approval-grant documents (GrantStore), a second reason to
 * hold them. See NOTE — C2 Vocabulary Symbol Map (Mycelium → agents-api).
 *
 * Copyright (C) 2026 Influencentricity | Wicked Evolutions
 * License: GPL-2.0-or-later
 *
 * @package WickedEvolutions\Mycelium\Loop
 */

namespace WickedEvolutions\Mycelium\Loop;

defined( 'ABSPATH' ) || exit;

interface ApprovalGate {

	const ALLOW = 'allow';
	const DENY  = 'deny';
	const DEFER = 'defer';

	/**
	 * Decide whether an in-scope tool call may proceed now.
	 *
	 * @param ToolCall $call        The requested call (already confirmed in scope).
	 * @param array    $annotations The ability's runtime annotations
	 *                              (meta['annotations']: readonly, destructive,
	 *                              permission). Empty when unavailable.
	 * @param array    $agent       The agent metadata (approval_policy etc.) —
	 *                              7b reads policy from here; 7a's default uses
	 *                              annotations only.
	 * @param array    $session     OPTIONAL session context for memory + ordering
	 *                              gates (7b): { session_id, agent_slug, executed }.
	 *                              `executed` is the ability slugs already run THIS
	 *                              session, which the precondition gate evaluates
	 *                              against. Backward-compatible: the 7a default
	 *                              ignores it (annotations-only).
	 * @return string One of ALLOW | DENY | DEFER.
	 */
	public function decide( ToolCall $call, array $annotations, array $agent, array $session = array() );
}
