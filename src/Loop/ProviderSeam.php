<?php
/**
 * Loop — ProviderSeam interface (Stage 7a).
 *
 * The ONE model-call seam. The TurnEngine speaks only this interface; it never
 * references any AI SDK directly. 7a ships two implementations:
 *
 *   - FakeProvider        — scripted turns for tests (no network, no WordPress).
 *   - WpAiClientProvider  — a thin adapter over the WordPress AI Client's
 *                           wp_ai_client_prompt() fluent API, gated on
 *                           function_exists() so it degrades to a typed error on
 *                           WP 6.9 (where the AI Client is absent) rather than
 *                           fatalling.
 *
 * A provider takes a PromptSpec and returns a ProviderResult — the engine's
 * provider-agnostic shape (assistant text + requested tool calls, or a typed
 * error). A provider MUST NOT execute abilities itself; tool dispatch is the
 * engine's responsibility (it owns the scope check and the registry execute
 * path). The provider only reports what the model REQUESTED.
 *
 * Canonical vocabulary (agents-api, Stage C2): this seam is the "turn runner" /
 * provider — one turn maps to text + requested tool calls. The name ProviderSeam is
 * held (a class rename forks by the Slot-22 depth); the mapping is recorded in
 * NOTE — C2 Vocabulary Symbol Map (Mycelium → agents-api).
 *
 * Copyright (C) 2026 Influencentricity | Wicked Evolutions
 * License: GPL-2.0-or-later
 *
 * @package WickedEvolutions\Mycelium\Loop
 */

namespace WickedEvolutions\Mycelium\Loop;

defined( 'ABSPATH' ) || exit;

interface ProviderSeam {

	/**
	 * Whether this provider can produce a result in the current environment.
	 *
	 * The engine calls this once before the loop; an unavailable provider ends the
	 * run with a typed error before any turn — never a fatal.
	 *
	 * @return bool
	 */
	public function is_available();

	/**
	 * Run one model call.
	 *
	 * @param PromptSpec $spec The assembled prompt for this turn.
	 * @return ProviderResult Assistant text + requested tool calls, or a typed error.
	 */
	public function generate( PromptSpec $spec );

	/**
	 * A short identifier for the model/provider used (recorded in the trace).
	 *
	 * @return string
	 */
	public function model_id();
}
