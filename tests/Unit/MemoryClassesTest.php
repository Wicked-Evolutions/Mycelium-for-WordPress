<?php
/**
 * Unit Tests — MemoryClasses read-only lens (Stage 5 — Arc 2, Part B).
 *
 * The lens is the thin kernel surface Arc 3 consumes to READ the four memory
 * classes the anatomy study mapped onto the existing kl_* tables. These tests
 * pin the read-only-first contract:
 *
 *   - the four classes are declared (episodic, semantic, observations, site_state);
 *   - available() gates every read: when the Knowledge tables are absent, every
 *     class returns an empty result and NO query runs (read-only-first — a host
 *     before migration never errors);
 *   - when available, each class delegates to the moved model read methods and
 *     returns the expected shape (rows unwrapped from the paginated { items });
 *   - the lens NEVER writes: a $wpdb double that fails the test on any
 *     insert/update/delete/query verb proves read-only.
 *
 * @package WickedEvolutions\Mycelium\Tests\Unit
 */

use PHPUnit\Framework\TestCase;
use WickedEvolutions\Mycelium\Memory\MemoryClasses;

final class MemoryClassesTest extends TestCase {

	public static function setUpBeforeClass(): void {
		if ( ! defined( 'MYCELIUM_PATH' ) ) {
			define( 'MYCELIUM_PATH', dirname( __DIR__, 2 ) . '/' );
		}
		// The moved Knowledge model + Schema classes the lens delegates to.
		foreach ( array( 'Schema', 'Document', 'Session', 'Observation', 'Tag' ) as $cls ) {
			require_once MYCELIUM_PATH . 'src/AbilitiesForAI/Knowledge/' . $cls . '.php';
		}
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
	}

	public function test_declares_the_four_memory_classes(): void {
		$this->assertSame(
			array( 'episodic', 'semantic', 'observations', 'site_state' ),
			MemoryClasses::CLASSES
		);
	}

	public function test_discovery_exposes_read_only_authority_and_source_axes(): void {
		$lens      = new MemoryClasses();
		$discovery = $lens->discovery();

		$this->assertTrue( $discovery['read_only'] );
		$this->assertSame( array( 'low', 'medium', 'high', 'canonical' ), $discovery['authority_tiers'] );
		$this->assertContains( 'user_asserted', $discovery['source_types'] );
		$this->assertContains( 'agent_inferred', $discovery['source_types'] );
		$this->assertContains( 'diagnostic', $discovery['source_types'] );

		$classes = array_column( $discovery['classes'], null, 'class' );
		$this->assertSame( 'high', $classes['episodic']['authority_tier'] );
		$this->assertSame( 'medium', $classes['semantic']['authority_tier'] );
		$this->assertSame( 'medium', $classes['observations']['authority_tier'] );
		$this->assertSame( 'canonical', $classes['site_state']['authority_tier'] );
		$this->assertSame( array( 'kl_documents' ), $classes['site_state']['backing'] );
	}

	public function test_item_annotations_are_derived_without_writes(): void {
		$GLOBALS['wpdb'] = $this->wpdb_write_guard( $this );
		$lens            = new MemoryClasses();

		$this->assertSame(
			array(
				'memory_class'   => 'semantic',
				'authority_tier' => 'canonical',
				'source_type'    => 'plugin_seeded',
				'source'         => 'locked',
				'read_only'      => true,
			),
			$lens->annotate_item( 'semantic', (object) array( 'locked' => true ) )
		);
		$this->assertSame( 'user_asserted', $lens->annotate_item( 'semantic', array( 'source' => 'operator' ) )['source_type'] );
		$this->assertSame( 'agent_inferred', $lens->annotate_item( 'semantic', array( 'source' => 'ai' ) )['source_type'] );
		$this->assertSame( 'diagnostic', $lens->annotate_item( 'observations', array( 'source_diagnostic' => 'site-health' ) )['source_type'] );
		$this->assertSame( 'canonical', $lens->annotate_item( 'site_state', array() )['authority_tier'] );
	}

	public function test_conflict_rule_prefers_canonical_plugin_seeded_over_user_source(): void {
		$lens = new MemoryClasses();

		$annotation = $lens->annotate_item( 'semantic', array(
			'locked' => true,
			'source' => 'operator',
		) );

		$this->assertSame( 'canonical', $annotation['authority_tier'] );
		$this->assertSame( 'plugin_seeded', $annotation['source_type'] );
		$this->assertSame( 'operator', $annotation['source'] );
	}

	// ── read-only-first: absent tables degrade to empty, no query ──────────────

	public function test_unavailable_when_tables_absent(): void {
		$GLOBALS['wpdb'] = $this->wpdb_tables_absent();
		$lens            = new MemoryClasses();
		$this->assertFalse( $lens->available(), 'available() must be false when kl_documents is absent.' );
	}

	public function test_all_classes_return_empty_when_unavailable(): void {
		$GLOBALS['wpdb'] = $this->wpdb_tables_absent();
		$lens            = new MemoryClasses();

		$this->assertSame( array( 'sessions' => array(), 'activity' => array() ), $lens->episodic() );
		$this->assertSame( array( 'documents' => array(), 'tags' => array() ), $lens->semantic() );
		$this->assertSame( array( 'observations' => array(), 'open_count' => 0 ), $lens->observations() );
		$this->assertSame( array(), $lens->site_state() );
	}

	// ── available: the four reads return the expected shapes ───────────────────

	public function test_episodic_reads_sessions_and_activity(): void {
		$GLOBALS['wpdb'] = $this->wpdb_reader();
		$lens            = new MemoryClasses();

		$out = $lens->episodic( array( 'sessions' => 5, 'activity' => 7 ) );
		$this->assertArrayHasKey( 'sessions', $out );
		$this->assertArrayHasKey( 'activity', $out );
		$this->assertIsArray( $out['sessions'] );
		$this->assertIsArray( $out['activity'] );
		// The activity reader read the most-recent kl_activity rows (the stub
		// returns one synthetic row for the bounded SELECT).
		$this->assertCount( 1, $out['activity'] );
		$this->assertSame( 'content/list-posts', $out['activity'][0]->ability_name );
		$this->assertSame( 'high', $out['activity'][0]->memory_annotation['authority_tier'] );
		$this->assertSame( 'system_observed', $out['activity'][0]->memory_annotation['source_type'] );
	}

	public function test_semantic_reads_documents_and_tags(): void {
		$GLOBALS['wpdb'] = $this->wpdb_reader();
		$lens            = new MemoryClasses();

		$out = $lens->semantic( array( 'doc_type' => 'knowledge', 'per_page' => 10 ) );
		$this->assertArrayHasKey( 'documents', $out );
		$this->assertArrayHasKey( 'tags', $out );
		$this->assertIsArray( $out['documents'] );
		$this->assertIsArray( $out['tags'] );
	}

	public function test_observations_reads_list_and_open_count(): void {
		$GLOBALS['wpdb'] = $this->wpdb_reader();
		$lens            = new MemoryClasses();

		$out = $lens->observations( array( 'status' => 'open' ) );
		$this->assertArrayHasKey( 'observations', $out );
		$this->assertArrayHasKey( 'open_count', $out );
		$this->assertIsInt( $out['open_count'] );
	}

	public function test_site_state_reads_state_doc_types(): void {
		$GLOBALS['wpdb'] = $this->wpdb_reader();
		$lens            = new MemoryClasses();

		$out = $lens->site_state();
		// Keyed by the two site-state doc_types.
		$this->assertArrayHasKey( 'site-state', $out );
		$this->assertArrayHasKey( 'site-identity', $out );
	}

	// ── the lens never writes ──────────────────────────────────────────────────

	public function test_lens_never_writes(): void {
		$GLOBALS['wpdb'] = $this->wpdb_write_guard( $this );
		$lens            = new MemoryClasses();

		// Exercise every class; the guard $wpdb fails the test on any write verb.
		$lens->episodic();
		$lens->semantic();
		$lens->observations();
		$lens->site_state();

		$this->assertTrue( true, 'No write verb was invoked on $wpdb (the guard would have failed first).' );
	}

	// ── $wpdb doubles ──────────────────────────────────────────────────────────

	/** $wpdb where SHOW TABLES LIKE returns nothing — tables absent. */
	private function wpdb_tables_absent(): object {
		return new class() {
			public $prefix = 'wp_';
			public function prepare( $q, ...$a ) {
				foreach ( $a as $x ) {
					$q = preg_replace( '/%[sd]/', (string) $x, $q, 1 );
				}
				return $q;
			}
			public function get_var( $q ) {
				return null; // no table matches.
			}
			public function get_row( $q ) {
				return null;
			}
			public function get_results( $q ) {
				return array();
			}
		};
	}

	/** $wpdb that reports tables present and returns reader rows. */
	private function wpdb_reader(): object {
		return new class() {
			public $prefix = 'wp_';
			public function prepare( $q, ...$a ) {
				// Support both prepare( $q, ...$scalars ) and prepare( $q, array ).
				if ( count( $a ) === 1 && is_array( $a[0] ) ) {
					$a = $a[0];
				}
				foreach ( $a as $x ) {
					$q = preg_replace( '/%[isd]/', (string) $x, $q, 1 );
				}
				return $q;
			}
			public function get_var( $q ) {
				// tables_exist(): SHOW TABLES LIKE wp_kl_documents -> the name.
				if ( stripos( (string) $q, 'SHOW TABLES LIKE' ) !== false ) {
					return preg_match( '/LIKE\s+(\S+)/', (string) $q, $m ) ? $m[1] : null;
				}
				// COUNT(*) etc.
				return 0;
			}
			public function get_row( $q ) {
				return null;
			}
			public function get_results( $q ) {
				// The lens's bounded kl_activity SELECT returns one synthetic row.
				if ( stripos( (string) $q, 'kl_activity' ) !== false ) {
					return array( (object) array( 'ability_name' => 'content/list-posts', 'status' => 'success' ) );
				}
				return array();
			}
		};
	}

	/** $wpdb that fails the test on any write verb (proves read-only). */
	private function wpdb_write_guard( TestCase $test ): object {
		return new class( $test ) {
			public $prefix = 'wp_';
			private $test;
			public function __construct( $test ) {
				$this->test = $test;
			}
			public function prepare( $q, ...$a ) {
				if ( count( $a ) === 1 && is_array( $a[0] ) ) {
					$a = $a[0];
				}
				foreach ( $a as $x ) {
					$q = preg_replace( '/%[isd]/', (string) $x, $q, 1 );
				}
				return $q;
			}
			public function get_var( $q ) {
				if ( stripos( (string) $q, 'SHOW TABLES LIKE' ) !== false ) {
					return preg_match( '/LIKE\s+(\S+)/', (string) $q, $m ) ? $m[1] : null;
				}
				return 0;
			}
			public function get_row( $q ) {
				return null;
			}
			public function get_results( $q ) {
				return array();
			}
			public function insert( ...$a ) {
				$this->test->fail( 'MemoryClasses must never INSERT (read-only lens).' );
			}
			public function update( ...$a ) {
				$this->test->fail( 'MemoryClasses must never UPDATE (read-only lens).' );
			}
			public function delete( ...$a ) {
				$this->test->fail( 'MemoryClasses must never DELETE (read-only lens).' );
			}
			public function query( ...$a ) {
				$this->test->fail( 'MemoryClasses must never run a raw write query (read-only lens).' );
			}
		};
	}
}
