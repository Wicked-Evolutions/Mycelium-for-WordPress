<?php
/**
 * Loop — TurnCapMeter: the 7a budget (a hard turn-count cap) (Stage 7a).
 *
 * The only budget 7a enforces. A conservative default cap (8) applies when none
 * is supplied; an agent may set its own via the budget.max_turns field, clamped
 * to a sane ceiling so a runaway value cannot disable the cap. 7b adds richer
 * budgets behind the same BudgetMeter seam.
 *
 * Copyright (C) 2026 Influencentricity | Wicked Evolutions
 * License: GPL-2.0-or-later
 *
 * @package WickedEvolutions\Mycelium\Loop
 */

namespace WickedEvolutions\Mycelium\Loop;

defined( 'ABSPATH' ) || exit;

final class TurnCapMeter implements BudgetMeter {

	/** Conservative default cap when an agent declares none. */
	const DEFAULT_MAX_TURNS = 8;

	/** Hard ceiling — an agent cannot raise the cap above this in 7a. */
	const CEILING_MAX_TURNS = 50;

	/** @var int The effective cap. */
	private $max_turns;

	/**
	 * @param int|null $max_turns Requested cap; defaults to DEFAULT_MAX_TURNS,
	 *                            clamped to [1, CEILING_MAX_TURNS].
	 */
	public function __construct( $max_turns = null ) {
		$requested = ( null === $max_turns || '' === (string) $max_turns )
			? self::DEFAULT_MAX_TURNS
			: (int) $max_turns;
		$this->max_turns = max( 1, min( self::CEILING_MAX_TURNS, $requested ) );
	}

	/** @return int The effective turn cap. */
	public function max_turns() {
		return $this->max_turns;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int $turns_taken
	 * @return bool
	 */
	public function can_continue( $turns_taken ) {
		return (int) $turns_taken < $this->max_turns;
	}

	/** @return string */
	public function exhausted_reason() {
		return 'max_turns';
	}
}
