<?php
/**
 * Table sink — the real kl_activity / kl_boundary destination (Stage 5, Arc 2).
 *
 * Closes the observability seam issue #6 flagged: "The kl_activity table sink
 * arrives with the Knowledge Layer move (Arc 2) and plugs in WITHOUT touching the
 * listeners." This is that sink. The Stage 1 Observability\ActivityListener stays
 * the ONE listener on wp_before/after_execute_ability + mcp_adapter_boundary_event;
 * this sink is swapped in for the NullSink via the `mycelium_observability_sink`
 * filter (in includes/knowledge.php), so there is exactly one hook subscriber and
 * NO double-capture — the alpha standalone activity-logger.php / boundary-logger.php
 * are NOT registered as a second set of listeners.
 *
 * Activity rows: written here from the kernel listener's basic event (the issue #6
 * signal set: ability_name, category, input_hash, status, error_code, duration_ms,
 * user_id, session_id, compiled, replaces). The alpha v0.6.0 EXTENDED columns
 * (response_size_bytes, response_hash, input_size_bytes, memory_delta_bytes,
 * sql_query_count, caller_origin, is_compiled, replaced_surface) exist in the moved
 * Schema and are written with safe defaults here — capturing them needs the
 * before/after resource baselines the alpha logger measured in the hook, which is
 * a deliberate Stage 5 follow-on (the brief's "extended-signal columns MAY land
 * here"), gated on runtime validation. `compiled` maps to is_compiled and
 * `replaces` to replaced_surface so those two signal fields the kernel listener
 * already reads from namespaced meta are not lost.
 *
 * Boundary rows: delegated VERBATIM to the moved
 * AbilitiesForAI\Knowledge\BoundaryEventLogger::record_event(), which carries the
 * byte-faithful kl_boundary mapping (severity table, IP truncation, the
 * allowlisted detail_json, the boundary.* event gate) and its own table-exists
 * bail. The kernel listener hands it the same (event, tags, duration_ms) the alpha
 * adapter-side observability hook handed it.
 *
 * Existing-site safety (read-only-first posture): every write bails when its table
 * is absent (pre-migration) — existing kl_* data reads back unchanged, and a fresh
 * site before Schema::up() never errors.
 *
 * @package WickedEvolutions\Mycelium\Observability
 */

namespace WickedEvolutions\Mycelium\Observability;

defined( 'ABSPATH' ) || exit;

use WickedEvolutions\AbilitiesForAI\Knowledge\BoundaryEventLogger;

final class TableSink implements Sink {

	/** @var BoundaryEventLogger|null Lazy boundary writer (the moved byte-faithful mapper). */
	private $boundary_logger = null;

	/**
	 * Record one ability-execution event into kl_activity.
	 *
	 * @param array $event The kernel listener's basic event.
	 * @return void
	 */
	public function record_activity( array $event ) {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return;
		}

		$table = $wpdb->prefix . 'kl_activity';

		// Bail when the table is absent (pre-migration). dbDelta is idempotent —
		// the table appears on a later request; existing rows are never touched.
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
			return;
		}

		// `compiled` / `replaces` are read by the kernel listener from the
		// namespaced meta bucket (meta['wicked_evolutions']) — map them onto the
		// table's is_compiled / replaced_surface signal columns so they survive.
		$is_compiled      = ! empty( $event['compiled'] ) ? 1 : 0;
		$replaced_surface = isset( $event['replaces'] ) ? (string) $event['replaces'] : '';

		$wpdb->insert(
			$table,
			array(
				'ability_name'        => (string) ( $event['ability_name'] ?? '' ),
				'category'            => (string) ( $event['category'] ?? '' ),
				'input_hash'          => (string) ( $event['input_hash'] ?? '' ),
				'status'              => (string) ( $event['status'] ?? 'success' ),
				'error_code'          => isset( $event['error_code'] ) ? (string) $event['error_code'] : null,
				'duration_ms'         => (int) ( $event['duration_ms'] ?? 0 ),
				'user_id'             => (int) ( $event['user_id'] ?? 0 ),
				'member_user_id'      => (int) ( $event['member_user_id'] ?? 0 ),
				'ai_sender_user_id'   => (int) ( $event['ai_sender_user_id'] ?? 0 ),
				'session_id'          => (string) ( $event['session_id'] ?? '' ),
				// v0.6.0 extended columns — schema-present; populated with safe
				// defaults until the resource-baseline capture follow-on lands.
				'response_size_bytes' => 0,
				'response_hash'       => '',
				'input_size_bytes'    => 0,
				'memory_delta_bytes'  => 0,
				'sql_query_count'     => 0,
				'caller_origin'       => '',
				'is_compiled'         => $is_compiled,
				'replaced_surface'    => $replaced_surface,
				'created_at'          => current_time( 'mysql', true ),
			),
			array( '%s', '%s', '%s', '%s', '%s', '%d', '%d', '%d', '%d', '%s', '%d', '%s', '%d', '%d', '%d', '%s', '%d', '%s', '%s' )
		);
	}

	/**
	 * Record one MCP boundary event into kl_boundary (delegated to the moved
	 * byte-faithful BoundaryEventLogger).
	 *
	 * @param array $event The kernel listener's boundary event { event_name, tags, duration_ms }.
	 * @return void
	 */
	public function record_boundary( array $event ) {
		if ( ! class_exists( BoundaryEventLogger::class ) ) {
			return;
		}
		if ( null === $this->boundary_logger ) {
			$this->boundary_logger = new BoundaryEventLogger();
		}
		$this->boundary_logger->record_event(
			(string) ( $event['event_name'] ?? '' ),
			is_array( $event['tags'] ?? null ) ? $event['tags'] : array(),
			isset( $event['duration_ms'] ) && is_numeric( $event['duration_ms'] ) ? (float) $event['duration_ms'] : null
		);
	}
}
