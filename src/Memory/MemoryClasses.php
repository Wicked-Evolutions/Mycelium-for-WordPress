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

	/** Canonical authority-tier vocabulary from the Stage C7 memory annotation axis. */
	const AUTHORITY_TIERS = array( 'low', 'medium', 'high', 'canonical' );

	/** Source-type vocabulary the read-only annotation layer can derive today. */
	const SOURCE_TYPES = array( 'system_observed', 'user_asserted', 'agent_inferred', 'diagnostic', 'site_state', 'plugin_seeded', 'unknown' );

	/**
	 * Discover the read-only memory surface and its authority/source annotations.
	 *
	 * @return array
	 */
	public function discovery() {
		$classes = array();
		foreach ( self::CLASSES as $class ) {
			$classes[] = $this->describe_class( $class );
		}
		return array(
			'read_only'       => true,
			'authority_tiers' => self::AUTHORITY_TIERS,
			'source_types'    => self::SOURCE_TYPES,
			'classes'         => $classes,
		);
	}

	/**
	 * Describe one memory class without reading memory rows.
	 *
	 * @param string $class Memory class name.
	 * @return array
	 */
	public function describe_class( $class ) {
		$class = (string) $class;
		$map   = array(
			'episodic'     => array(
				'authority_tier' => 'high',
				'source_types'   => array( 'system_observed' ),
				'backing'        => array( 'kl_sessions', 'kl_activity' ),
			),
			'semantic'     => array(
				'authority_tier' => 'medium',
				'source_types'   => array( 'user_asserted', 'agent_inferred', 'plugin_seeded', 'unknown' ),
				'backing'        => array( 'kl_documents', 'kl_tags' ),
			),
			'observations' => array(
				'authority_tier' => 'medium',
				'source_types'   => array( 'diagnostic', 'agent_inferred' ),
				'backing'        => array( 'kl_observations' ),
			),
			'site_state'   => array(
				'authority_tier' => 'canonical',
				'source_types'   => array( 'site_state' ),
				'backing'        => array( 'kl_documents' ),
			),
		);
		$shape = $map[ $class ] ?? array(
			'authority_tier' => 'low',
			'source_types'   => array( 'unknown' ),
			'backing'        => array(),
		);
		return array_merge(
			array(
				'class'     => $class,
				'read_only' => true,
			),
			$shape
		);
	}

	/**
	 * Derive a read-only authority/source annotation for a memory row.
	 *
	 * @param string       $class Memory class name.
	 * @param array|object $row   Memory row.
	 * @return array
	 */
	public function annotate_item( $class, $row ) {
		$class = (string) $class;
		$row   = is_object( $row ) ? get_object_vars( $row ) : ( is_array( $row ) ? $row : array() );

		if ( 'site_state' === $class ) {
			return $this->annotation( $class, 'canonical', 'site_state', 'site-state' );
		}
		if ( 'episodic' === $class ) {
			return $this->annotation( $class, 'high', 'system_observed', (string) ( $row['source'] ?? $row['caller_origin'] ?? 'system' ) );
		}
		if ( 'observations' === $class ) {
			$source = (string) ( $row['source_diagnostic'] ?? '' );
			return $this->annotation( $class, 'medium', '' !== $source ? 'diagnostic' : 'agent_inferred', '' !== $source ? $source : 'observation' );
		}
		if ( 'semantic' === $class ) {
			$source = strtolower( (string) ( $row['source'] ?? '' ) );
			if ( ! empty( $row['locked'] ) || in_array( $source, array( 'plugin', 'bundled', 'seed', 'seeded' ), true ) ) {
				return $this->annotation( $class, 'canonical', 'plugin_seeded', '' !== $source ? $source : 'locked' );
			}
			if ( in_array( $source, array( 'operator', 'user', 'human' ), true ) ) {
				return $this->annotation( $class, 'high', 'user_asserted', $source );
			}
			if ( in_array( $source, array( 'ai', 'agent', 'assistant' ), true ) ) {
				return $this->annotation( $class, 'medium', 'agent_inferred', $source );
			}
			return $this->annotation( $class, 'low', 'unknown', '' !== $source ? $source : 'unknown' );
		}

		return $this->annotation( $class, 'low', 'unknown', 'unknown' );
	}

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
			'sessions' => $this->annotated_rows( 'episodic', $this->rows_of( $sessions ) ),
			'activity' => $this->annotated_rows( 'episodic', $this->recent_activity( $activity_limit ) ),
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
			'documents' => $this->annotated_rows( 'semantic', $this->rows_of( $documents ) ),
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
			'observations' => $this->annotated_rows( 'observations', $this->rows_of( $list ) ),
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
			$out[ $doc_type ] = $this->annotated_rows( 'site_state', $this->rows_of( $docs ) );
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
	 * Attach the read-only C7 annotation to each returned memory row.
	 *
	 * @param string $class Memory class name.
	 * @param array  $rows  Rows as arrays or objects.
	 * @return array
	 */
	private function annotated_rows( $class, array $rows ) {
		$out = array();
		foreach ( $rows as $row ) {
			$annotation = $this->annotate_item( $class, $row );
			if ( is_object( $row ) ) {
				$item                    = clone $row;
				$item->memory_annotation = $annotation;
				$out[]                   = $item;
				continue;
			}
			if ( is_array( $row ) ) {
				$row['memory_annotation'] = $annotation;
				$out[]                    = $row;
			}
		}
		return $out;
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

	/**
	 * @param string $class
	 * @param string $authority_tier
	 * @param string $source_type
	 * @param string $source
	 * @return array
	 */
	private function annotation( $class, $authority_tier, $source_type, $source ) {
		return array(
			'memory_class'   => (string) $class,
			'authority_tier' => in_array( $authority_tier, self::AUTHORITY_TIERS, true ) ? $authority_tier : 'low',
			'source_type'    => in_array( $source_type, self::SOURCE_TYPES, true ) ? $source_type : 'unknown',
			'source'         => (string) $source,
			'read_only'      => true,
		);
	}
}
