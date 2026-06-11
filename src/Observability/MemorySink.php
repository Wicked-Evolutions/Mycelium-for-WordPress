<?php
/**
 * Memory sink — an in-memory observability recorder for tests.
 *
 * Captures events in plain arrays so a test can assert exactly what the
 * listeners emitted (and in what order) without a database. Also useful for
 * ad-hoc inspection. Not for production: it grows unbounded.
 *
 * @package WickedEvolutions\Mycelium\Observability
 */

namespace WickedEvolutions\Mycelium\Observability;

defined( 'ABSPATH' ) || exit;

final class MemorySink implements Sink {

	/** @var array[] Recorded ability-execution events, in arrival order. */
	private $activity = array();

	/** @var array[] Recorded MCP boundary events, in arrival order. */
	private $boundary = array();

	/**
	 * @param array $event
	 * @return void
	 */
	public function record_activity( array $event ) {
		$this->activity[] = $event;
	}

	/**
	 * @param array $event
	 * @return void
	 */
	public function record_boundary( array $event ) {
		$this->boundary[] = $event;
	}

	/** @return array[] All recorded ability-execution events. */
	public function activity() {
		return $this->activity;
	}

	/** @return array[] All recorded MCP boundary events. */
	public function boundary() {
		return $this->boundary;
	}

	/** Reset both buffers (handy between test cases). */
	public function clear() {
		$this->activity = array();
		$this->boundary = array();
	}
}
