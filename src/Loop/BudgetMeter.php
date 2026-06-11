<?php
/**
 * Loop — BudgetMeter interface + 7a turn-cap implementation (Stage 7a).
 *
 * The seam 7b (budgets beyond turn caps — cost/token ceilings, time windows)
 * plugs into. 7a ships ONE meter: a hard turn-count cap and nothing else. No
 * cost accounting, no token metering — those are 7b's surface.
 *
 * The engine consults the meter before each turn. When the meter reports the
 * budget is exhausted, the loop stops with a recorded `max_turns` (or `max_cost`)
 * reason — it never silently runs past the cap.
 *
 * OPTIONAL cost seam (7b): a meter MAY also implement
 *   record_usage( ProviderResult $result, int $turn ): void
 * which the engine calls after each model call. The engine detects it via
 * method_exists, so a turns-only meter (TurnCapMeter) does NOT implement it and is
 * never burdened with cost. CostBudgetMeter implements it to accumulate real token
 * usage (when the provider surfaces it) or a counted turns proxy (flagged).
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
	 * @return string `max_turns` or `max_cost`.
	 */
	public function exhausted_reason();
}
