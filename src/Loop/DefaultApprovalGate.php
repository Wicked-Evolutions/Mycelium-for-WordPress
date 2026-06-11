<?php
/**
 * Loop — DefaultApprovalGate: the conservative 7a approval posture (Stage 7a).
 *
 * Deny-writes-default. Reads flow automatically; anything that could change state
 * is DEFERred to an approver. 7a ships no approver, so the engine records a DEFER
 * as a denial-for-now and does not execute the call (conservative: when in doubt,
 * deny and record). 7b replaces this with a real approvals-with-memory gate; the
 * engine does not change.
 *
 * Read/write is decided from the ability's runtime annotations (the Mycelium
 * Registrar auto-derives them: readonly=true for read operations, destructive=true
 * for delete, neither for write). An unannotated ability is treated as not-read =>
 * DEFER (safe default).
 *
 * Copyright (C) 2026 Influencentricity | Wicked Evolutions
 * License: GPL-2.0-or-later
 *
 * @package WickedEvolutions\Mycelium\Loop
 */

namespace WickedEvolutions\Mycelium\Loop;

defined( 'ABSPATH' ) || exit;

final class DefaultApprovalGate implements ApprovalGate {

	/**
	 * {@inheritDoc}
	 *
	 * @param ToolCall $call
	 * @param array    $annotations
	 * @param array    $agent
	 * @param array    $session
	 * @return string
	 */
	public function decide( ToolCall $call, array $annotations, array $agent, array $session = array() ) {
		// Reads flow. A read is annotated readonly=true by the Registrar.
		if ( ! empty( $annotations['readonly'] ) ) {
			return self::ALLOW;
		}

		// Everything else — writes, destructive, or unannotated (unknown shape) —
		// waits for an approver. 7a has none, so the engine records this as a
		// denial-for-now and does not execute. Conservative by construction.
		return self::DEFER;
	}
}
