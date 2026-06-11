<?php
/**
 * Observability sink — the pluggable destination for captured events.
 *
 * The passive listeners (Observability\ActivityListener) capture every ability
 * execution and every MCP boundary event and hand a plain associative array to
 * a Sink. The Sink decides where the event goes. Stage 1 ships two sinks:
 *
 *   - NullSink   — the default. Discards events (no tables, no I/O). Keeps the
 *                  listeners always-on and harmless until a real sink is wired.
 *   - MemorySink — an in-memory recorder for tests (and ad-hoc inspection).
 *
 * The kl_activity table sink arrives with the Knowledge Layer move (Arc 2) and
 * plugs in here WITHOUT touching the listeners — the whole point of the
 * interface. Scope discipline for Stage 1: no tables, no REST, no UI.
 *
 * @package WickedEvolutions\Mycelium\Observability
 */

namespace WickedEvolutions\Mycelium\Observability;

defined( 'ABSPATH' ) || exit;

interface Sink {

	/**
	 * Record one ability-execution event.
	 *
	 * The event array carries the captured signal (the keys the listener emits):
	 *   ability_name, category, input_hash, status, error_code, duration_ms,
	 *   user_id, session_id, compiled, replaces.
	 *
	 * `compiled` and `replaces` are read from the ability's namespaced meta
	 * bucket — meta['wicked_evolutions']['compiled'|'replaces'] — never from any
	 * top-level meta key (the Mycelium Registrar emits them namespaced).
	 *
	 * @param array $event
	 * @return void
	 */
	public function record_activity( array $event );

	/**
	 * Record one MCP boundary event.
	 *
	 * The event array carries: event_name, tags (sanitized metadata-only),
	 * duration_ms.
	 *
	 * @param array $event
	 * @return void
	 */
	public function record_boundary( array $event );
}
