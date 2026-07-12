<?php
/**
 * Loop — ToolCall value object (Stage 7a).
 *
 * One tool call the model requested in a turn: the ability slug it wants run, the
 * arguments, and a call id used for transcript/trace linkage and for matching the
 * result back to the request when it is fed to the model. Immutable; carries no
 * behaviour — the engine decides whether the call is in scope and whether it
 * executes.
 *
 * Canonical vocabulary (agents-api, Stage C2): a "tool call" (call_id is canonical).
 * `$ability` keeps Mycelium's deliberate "ability" naming (the WordPress Abilities
 * API is the execution substrate) rather than the canonical "tool" — a recorded
 * divergence (NOTE — C2 Vocabulary Symbol Map).
 *
 * Copyright (C) 2026 Influencentricity | Wicked Evolutions
 * License: GPL-2.0-or-later
 *
 * @package WickedEvolutions\Mycelium\Loop
 */

namespace WickedEvolutions\Mycelium\Loop;

defined( 'ABSPATH' ) || exit;

final class ToolCall {

	/** @var string The requested ability slug (e.g. `content/list`). */
	public $ability;

	/** @var array Arguments for the ability (associative). */
	public $args;

	/** @var string Call id — links the request to its result across the loop. */
	public $call_id;

	/**
	 * @param string $ability The ability slug the model requested.
	 * @param array  $args    Arguments (associative array).
	 * @param string $call_id Optional call id; one is derived when omitted.
	 */
	public function __construct( $ability, array $args = array(), $call_id = '' ) {
		$this->ability = AbilityName::canonical( $ability );
		$this->args    = $args;
		$this->call_id = '' !== (string) $call_id
			? (string) $call_id
			: 'call_' . substr( hash( 'xxh128', $this->ability . wp_json_encode( $args ) ), 0, 12 );
	}
}
