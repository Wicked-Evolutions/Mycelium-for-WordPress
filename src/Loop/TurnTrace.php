<?php
/**
 * Loop — TurnTrace: per-turn records through the existing observability sink.
 *
 * The engine's own observability, layered ON TOP of the kernel ActivityListener
 * (which already captures every $ability->execute() at the inside door). The
 * trace records the LOOP-level signal the listener cannot see: which model was
 * called, which abilities the model REQUESTED, which were denied (out of scope or
 * by the approval gate) and never executed, and per-turn timing.
 *
 * No new tables. Each turn record is handed to the same Observability\Sink the
 * listener uses, as a boundary event (`boundary.loop.turn`) — the sink the host
 * wires (NullSink, MemorySink in tests, the kl_activity TableSink in production)
 * receives it without any change to the sink contract.
 *
 * Copyright (C) 2026 Influencentricity | Wicked Evolutions
 * License: GPL-2.0-or-later
 *
 * @package WickedEvolutions\Mycelium\Loop
 */

namespace WickedEvolutions\Mycelium\Loop;

use WickedEvolutions\Mycelium\Observability\Sink;
use WickedEvolutions\Mycelium\Observability\NullSink;

defined( 'ABSPATH' ) || exit;

final class TurnTrace {

	/** @var Sink Where turn records go. */
	private $sink;

	/** @var string The session id this trace belongs to. */
	private $session_id;

	/** @var array[] The accumulated per-turn records (also returned to the caller). */
	private $turns = array();

	/**
	 * @param Sink|null $sink       Injected sink (defaults to NullSink).
	 * @param string    $session_id The loop session id.
	 */
	public function __construct( $sink = null, $session_id = '' ) {
		$this->sink       = $sink instanceof Sink ? $sink : new NullSink();
		$this->session_id = (string) $session_id;
	}

	/**
	 * Record one turn.
	 *
	 * @param array $record {
	 *     @type int      turn       1-based turn number.
	 *     @type string   model      Model/provider id.
	 *     @type string[] requested  Ability slugs the model requested this turn.
	 *     @type string[] executed   Ability slugs actually executed (in scope, allowed).
	 *     @type array    denials    [{ability, reason}] requested but not executed.
	 *     @type int      duration_ms Wall time for the turn.
	 *     @type string   text        The assistant text for the turn (may be '').
	 *     @type string   error_code    OPTIONAL — the typed error code, on an errored turn.
	 *     @type string   error_message OPTIONAL — the typed error message, on an errored turn.
	 *     @type mixed    status        OPTIONAL — HTTP-ish status from the error data, when present.
	 * }
	 * @return void
	 */
	public function record_turn( array $record ) {
		$record['session_id'] = $this->session_id;
		$this->turns[]        = $record;

		$this->record_event(
			'turn',
			array(
				'turn'      => $record['turn'] ?? 0,
				'model'     => $record['model'] ?? '',
				'requested' => $record['requested'] ?? array(),
				'executed'  => $record['executed'] ?? array(),
				'denials'   => $record['denials'] ?? array(),
			),
			isset( $record['duration_ms'] ) ? (float) $record['duration_ms'] : null
		);
	}

	/**
	 * Emit a lifecycle event. Observer failures are non-fatal by design.
	 *
	 * @param string     $name        The boundary.loop.* suffix.
	 * @param array      $tags        Metadata-only tags.
	 * @param float|null $duration_ms Optional duration in milliseconds.
	 * @return void
	 */
	public function record_event( $name, array $tags = array(), $duration_ms = null ) {
		$tags               = $this->sanitize_tags( $tags );
		$tags['session_id'] = $this->sanitize_tag_value( $this->session_id );
		try {
			$this->sink->record_boundary(
				array(
					'event_name'  => 'boundary.loop.' . sanitize_key( (string) $name ),
					'tags'        => $tags,
					'duration_ms' => is_numeric( $duration_ms ) ? (float) $duration_ms : null,
				)
			);
		} catch ( \Throwable $e ) {
			return;
		}
	}

	/**
	 * Keep lifecycle metadata compact and non-sensitive before persistence sinks see it.
	 *
	 * @param array $tags
	 * @return array
	 */
	private function sanitize_tags( array $tags ) {
		$clean = array();
		foreach ( $tags as $key => $value ) {
			$key = sanitize_key( (string) $key );
			if ( '' === $key ) {
				continue;
			}
			$clean[ $key ] = $this->sanitize_tag_value( $value, $key );
		}
		return $clean;
	}

	/**
	 * @param mixed $value
	 * @return mixed
	 */
	private function sanitize_tag_value( $value, $key = '' ) {
		if ( is_bool( $value ) || is_int( $value ) || is_float( $value ) ) {
			return $value;
		}
		if ( is_array( $value ) ) {
			$out = array();
			foreach ( array_values( $value ) as $item ) {
				if ( count( $out ) >= 20 ) {
					break;
				}
				if ( is_scalar( $item ) || null === $item ) {
					$out[] = $this->sanitize_tag_value( $item, $key );
				}
			}
			return $out;
		}
		$value = substr( (string) $value, 0, 128 );
		if ( in_array( $key, array( 'ability', 'requested', 'executed' ), true ) ) {
			$clean = preg_replace( '/[^A-Za-z0-9_\\.\\/:\\-]/', '', $value );
			return $clean === $value ? $clean : 'invalid';
		}
		return preg_replace( '/[^A-Za-z0-9_\\.\\/:\\- ]/', '', $value );
	}

	/** @return array[] All recorded turns. */
	public function turns() {
		return $this->turns;
	}
}
