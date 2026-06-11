<?php
/**
 * Loop — BudgetMeter interface + 7a turn-cap implementation (Stage 7a).
 *
 * The seam 7b (budgets beyond turn caps — cost/token ceilings, time windows)
 * plugs into. 7a ships ONE meter: a hard turn-count cap and nothing else. No
 * cost accounting, no token metering — those are 7b's surface.
 *
 * The engine consults the meter before each turn. When the meter reports the
 * budget is exhausted, the loop stops with a recorded `max_turns` (or future
 * budget) reason — it never silently runs past the cap.
 *
 * Copyright (C) 2026 Influencentricity | Wicked Evolutions
 * License: GPL-2.0-or-later
 *
 * @package WickedEvolutions\Mycelium\Loop
 */

namespace WickedEvolutions\Mycelium\Loop;

defined( 'ABSPATH' ) || exit;

interface BudgetMeter {

	/**
	 * Whether another turn is within budget.
	 *
	 * @param int $turns_taken Turns already completed.
	 * @return bool True if another turn may run; false when the budget is spent.
	 */
	public function can_continue( $turns_taken );

	/**
	 * The reason the budget is spent (recorded when can_continue() is false).
	 *
	 * @return string e.g. `max_turns`.
	 */
	public function exhausted_reason();
}
