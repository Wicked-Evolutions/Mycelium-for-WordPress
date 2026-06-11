<?php
/**
 * Loop — TurnResult: the outcome of a TurnEngine run (Stage 7a).
 *
 * What TurnEngine::run() returns. Carries the final outcome, the assistant's final
 * text, the full per-turn trace, the executed/denied ability records, the
 * persisted transcript id (or null), and a typed error when the run ended on one
 * (provider unavailable, etc.). Immutable snapshot — the caller (cockpit / job
 * runner) reads it; the engine fills it.
 *
 * Outcomes:
 *   completed             the model produced a final answer.
 *   max_turns             the turn cap was reached before a final answer.
 *   provider_unavailable  the provider could not run (typed error in $error).
 *   error                 the provider returned a typed error mid-run.
 *
 * Copyright (C) 2026 Influencentricity | Wicked Evolutions
 * License: GPL-2.0-or-later
 *
 * @package WickedEvolutions\Mycelium\Loop
 */

namespace WickedEvolutions\Mycelium\Loop;

defined( 'ABSPATH' ) || exit;

final class TurnResult {

	const COMPLETED            = 'completed';
	const MAX_TURNS            = 'max_turns';
	const PROVIDER_UNAVAILABLE = 'provider_unavailable';
	const ERROR                = 'error';

	/** @var string One of the outcome constants. */
	public $outcome;

	/** @var string The final assistant text. */
	public $final_text;

	/** @var array[] Per-turn records (TurnTrace::turns()). */
	public $turns;

	/** @var string[] Ability slugs executed across the run (in order). */
	public $executed;

	/** @var array[] [{ability, reason, turn}] denials recorded across the run. */
	public $denials;

	/** @var int|null The persisted transcript document id, or null. */
	public $transcript_id;

	/** @var \WP_Error|null A typed error when the run ended on one. */
	public $error;

	/** @var string The run's session id. */
	public $session_id;

	/**
	 * @param array $data Field map (outcome, final_text, turns, executed, denials,
	 *                    transcript_id, error, session_id).
	 */
	public function __construct( array $data ) {
		$this->outcome       = (string) ( $data['outcome'] ?? self::COMPLETED );
		$this->final_text    = (string) ( $data['final_text'] ?? '' );
		$this->turns         = array_values( $data['turns'] ?? array() );
		$this->executed      = array_values( $data['executed'] ?? array() );
		$this->denials       = array_values( $data['denials'] ?? array() );
		$this->transcript_id = isset( $data['transcript_id'] ) ? (int) $data['transcript_id'] : null;
		$this->error         = ( $data['error'] ?? null ) instanceof \WP_Error ? $data['error'] : null;
		$this->session_id    = (string) ( $data['session_id'] ?? '' );
	}

	/** @return bool Whether the run ended on a typed error. */
	public function is_error() {
		return null !== $this->error;
	}
}
