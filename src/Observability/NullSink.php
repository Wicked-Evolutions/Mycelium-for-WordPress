<?php
/**
 * Null sink — the default observability destination: discard everything.
 *
 * Keeps the passive listeners always-on and side-effect-free until a real sink
 * (the kl_activity table sink, Arc 2) is wired in. No tables, no I/O, no state.
 *
 * @package WickedEvolutions\Mycelium\Observability
 */

namespace WickedEvolutions\Mycelium\Observability;

defined( 'ABSPATH' ) || exit;

final class NullSink implements Sink {

	/**
	 * @param array $event
	 * @return void
	 */
	public function record_activity( array $event ) {
		// Intentionally empty — events are discarded.
	}

	/**
	 * @param array $event
	 * @return void
	 */
	public function record_boundary( array $event ) {
		// Intentionally empty — events are discarded.
	}
}
