<?php
/**
 * MemoryClasses — a read-only lens over the Knowledge Layer's existing tables
 * (Stage 5 — Arc 2: the operational-memory formalization, read-only-first).
 *
 * The Wayland/Hermes anatomy study mapped four memory classes onto the kl_* tables
 * Mycelium already has. This lens is the thin kernel surface the Agentic Operations
 * Layer (Arc 3) consumes to READ those classes. It is EVOLUTION, not replacement:
 *
 *   - episodic     — what happened: recent sessions (kl_sessions) + the recent
 *                    ability-execution log (kl_activity).
 *   - semantic     — what is known: knowledge documents (kl_documents) + their tags
 *                    (kl_tags).
 *   - observations — runtime findings: open/all observations (kl_observations).
 *   - site_state   — the site's current-state documents (kl_documents where
 *                    doc_type is site-state / site-identity).
 *
 * Read-only-first (binding for this lane): NO new tables, NO schema changes, NO
 * FTS, NO transcripts — those are Stage 5 follow-ons gated on runtime validation.
 * Every method delegates to the moved model classes' existing read methods
 * (add-to-existing-primitive, never a parallel store); the ONLY direct query is the
 * kl_activity read, because the alpha never gave kl_activity a model (its
 * ActivityController queries the table directly) — that read is tightly scoped,
 * parameterized, and SELECT-only.
 *
 * Thin on purpose: this exposes exactly what the four classes need for READS and
 * nothing speculative. Arc 3 defines its own consumption APIs on top; this lens
 * does not anticipate them. Each method degrades safely to an empty result when
 * the Knowledge tables/classes are absent (a host before migration, or a sibling
 * owning the surface) — reading never errors and never writes.
 *
 * Canonical vocabulary (agents-api, Stage C2): this is the WP_Agent_Memory_Store read
 * surface. The memory-CLASS axis (episodic | semantic | observations | site_state) is
 * ORTHOGONAL to the canonical authority-tier (low | medium | high | canonical) and
 * source-type (user_asserted | agent_inferred | …) axes — those are a read-only
 * ranking annotation added ON TOP in Stage C7, not a C2 rename. Recorded divergence:
 * NOTE — C2 Vocabulary Symbol Map (Mycelium → agents-api).
 *
 * @package WickedEvolutions\Mycelium\Memory
 */

namespace WickedEvolutions\Mycelium\Memory;

defined( 'ABSPATH' ) || exit;

use WickedEvolutions\AbilitiesForAI\Knowledge\Schema;
use WickedEvolutions\AbilitiesForAI\Knowledge\Document;
use WickedEvolutions\AbilitiesForAI\Knowledge\Session;
use WickedEvolutions\AbilitiesForAI\Knowledge\Observation;
use WickedEvolutions\AbilitiesForAI\Knowledge\Tag;

final class MemoryClasses {

	/** The four read-only memory classes this lens exposes (for Arc 3 discovery). */
	const CLASSES = array( 'episodic', 'semantic', 'observations', 'site_state' );

	/** doc_type values that constitute "site state" (the alpha's state docs). */
	const SITE_STATE_DOC_TYPES = array( 'site-state', 'site-identity' );

	/**
	 * Whether the Knowledge Layer tables are present on this host.
	 *
	 * The read-only gate: when false (a host before migration, or a sibling owning
	 * the surface), every lens read returns an empty result rather than querying a
	 * table that does not exist. Delegates to the moved Schema::tables_exist().
	 *
	 * @return bool
	 */
	public function available() {
		return class_exists( Schema::class ) && Schema::tables_exist();
	}

	/**
	 * Episodic memory — what happened.
	 *
	 * Recent sessions (the session log) + the recent ability-execution activity
	 * log. Read-only; the caller passes simple limits.
	 *
	 * @param array $args {
	 *     @type int $sessions  Max sessions to return (default 10, clamped 1-100).
	 *     @type int $activity  Max activity rows to return (default 20, clamped 1-100).
	 * }
	 * @return array { sessions: object[], activity: object[] }
	 */
	public function episodic( array $args = array() ) {
		if ( ! $this->available() ) {
			return array( 'sessions' => array(), 'activity' => array() );
		}

		$session_limit  = $this->clamp( $args['sessions'] ?? 10, 1, 100 );
		$activity_limit = $this->clamp( $args['activity'] ?? 20, 1, 100 );

		$sessions = class_exists( Session::class )
			? Session::list_sessions( array( 'per_page' => $session_limit, 'page' => 1 ) )
			: array();

		return array(
			'sessions' => $this->rows_of( $sessions ),
			'activity' => $this->recent_activity( $activity_limit ),
		);
	}

	/**
	 * Semantic memory — what is known.
	 *
	 * Knowledge documents (optionally filtered by doc_type) + the tag vocabulary.
	 *
	 * @param array $args {
	 *     @type string $doc_type Optional doc_type filter (one of Document::TYPES).
	 *     @type string $status   Document status filter (default 'active').
	 *     @type int    $per_page Max documents (default 20, clamped 1-100).
	 * }
	 * @return array { documents: object[], tags: object[] }
	 */
	public function semantic( array $args = array() ) {
		if ( ! $this->available() ) {
			return array( 'documents' => array(), 'tags' => array() );
		}

		$doc_args = array(
			'status'   => $args['status'] ?? 'active',
			'per_page' => $this->clamp( $args['per_page'] ?? 20, 1, 100 ),
			'page'     => 1,
		);
		if ( ! empty( $args['doc_type'] ) ) {
			$doc_args['doc_type'] = (string) $args['doc_type'];
		}

		$documents = class_exists( Document::class ) ? Document::list_documents( $doc_args ) : array();
		$tags      = class_exists( Tag::class ) ? Tag::all() : array();

		return array(
			'documents' => $this->rows_of( $documents ),
			'tags'      => is_array( $tags ) ? $tags : array(),
		);
	}

	/**
	 * Observation memory — runtime findings.
	 *
	 * @param array $args {
	 *     @type string $status   Filter ('open' default, or 'all'/'resolved'/…).
	 *     @type int    $per_page Max observations (default 50, clamped 1-100).
	 * }
	 * @return array { observations: object[], open_count: int }
	 */
	public function observations( array $args = array() ) {
		if ( ! $this->available() || ! class_exists( Observation::class ) ) {
			return array( 'observations' => array(), 'open_count' => 0 );
		}

		$list = Observation::list_observations( array(
			'status'   => $args['status'] ?? 'open',
			'per_page' => $this->clamp( $args['per_page'] ?? 50, 1, 100 ),
			'page'     => 1,
		) );

		return array(
			'observations' => $this->rows_of( $list ),
			'open_count'   => (int) Observation::count_open(),
		);
	}

	/**
	 * Site-state memory — the site's current-state documents.
	 *
	 * Returns the documents whose doc_type is a site-state type (site-state +
	 * site-identity), keyed by doc_type for the caller's convenience.
	 *
	 * @return array<string,object[]> doc_type => document rows.
	 */
	public function site_state() {
		if ( ! $this->available() || ! class_exists( Document::class ) ) {
			return array();
		}

		$out = array();
		foreach ( self::SITE_STATE_DOC_TYPES as $doc_type ) {
			$docs            = Document::list_documents( array(
				'doc_type' => $doc_type,
				'status'   => 'all',
				'per_page' => 100,
				'page'     => 1,
			) );
			$out[ $doc_type ] = $this->rows_of( $docs );
		}
		return $out;
	}

	// ── internals ──────────────────────────────────────────────────────────────

	/**
	 * Read the most recent kl_activity rows (SELECT-only, parameterized).
	 *
	 * The one direct query: kl_activity has no model in the moved source (the alpha
	 * ActivityController queries it directly), so the lens reads it directly too —
	 * scoped to a bounded, ordered SELECT.
	 *
	 * @param int $limit Already-clamped row limit.
	 * @return object[]
	 */
	private function recent_activity( $limit ) {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! is_object( $wpdb ) ) {
			return array();
		}
		$table = $wpdb->prefix . 'kl_activity';
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} ORDER BY created_at DESC, id DESC LIMIT %d",
				$limit
			)
		);
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Normalize a list_*() return into a plain row array.
	 *
	 * The model list methods return either a plain array of rows or a paginated
	 * shape { items, total, ... }; this unwraps to the rows in both cases.
	 *
	 * @param mixed $result
	 * @return array
	 */
	private function rows_of( $result ) {
		if ( is_array( $result ) && isset( $result['items'] ) && is_array( $result['items'] ) ) {
			return $result['items'];
		}
		return is_array( $result ) ? $result : array();
	}

	/**
	 * Clamp an integer into [$min, $max].
	 *
	 * @param mixed $value
	 * @param int   $min
	 * @param int   $max
	 * @return int
	 */
	private function clamp( $value, $min, $max ) {
		$value = (int) $value;
		return max( $min, min( $max, $value ) );
	}
}
