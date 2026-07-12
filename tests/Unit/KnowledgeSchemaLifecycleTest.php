<?php
/**
 * Unit Tests — Knowledge schema activation and DDL verification.
 *
 * @package WickedEvolutions\Mycelium\Tests\Unit
 */

use PHPUnit\Framework\TestCase;
use WickedEvolutions\AbilitiesForAI\Knowledge\Schema;

if ( ! function_exists( 'dbDelta' ) ) {
	/**
	 * Test seam for WordPress dbDelta().
	 *
	 * @param string $sql Schema SQL.
	 * @return mixed
	 */
	function dbDelta( $sql ) {
		$callback = $GLOBALS['_mycelium_schema_dbdelta'] ?? null;
		return is_callable( $callback ) ? $callback( $sql ) : false;
	}
}

require_once dirname( __DIR__, 2 ) . '/src/AbilitiesForAI/Knowledge/Schema.php';

final class KnowledgeSchemaLifecycleTest extends TestCase {

	private const TABLE_SUFFIXES = array(
		'kl_documents',
		'kl_sessions',
		'kl_observations',
		'kl_meta',
		'kl_revisions',
		'kl_tags',
		'kl_activity',
		'kl_boundary',
		'kl_taggables',
	);

	protected function setUp(): void {
		$GLOBALS['_wp_options_store']          = array();
		$GLOBALS['_mycelium_schema_dbdelta'] = null;
		unset( $GLOBALS['wpdb'] );
	}

	protected function tearDown(): void {
		$GLOBALS['_mycelium_schema_dbdelta'] = null;
		unset( $GLOBALS['wpdb'] );
	}

	public function test_fresh_up_creates_and_verifies_fulltext_before_persisting_version(): void {
		$db = $this->install_database();

		$this->assertTrue( Schema::up() );
		$this->assertSame( Schema::VERSION, get_option( Schema::VERSION_KEY ) );
		$this->assertSame( 1, $db->alter_count );
		$this->assertSame( 0, $db->engine_alter_count );

		$dbdelta_event = current( array_filter(
			$db->events,
			static fn( $event ) => 'dbdelta' === $event['type']
		) );
		$this->assertIsArray( $dbdelta_event );
		$this->assertSame( 9, substr_count( $dbdelta_event['sql'], 'ENGINE=InnoDB' ) );
		foreach ( self::TABLE_SUFFIXES as $suffix ) {
			$this->assertMatchesRegularExpression(
				'/CREATE TABLE wp_' . preg_quote( $suffix, '/' ) . ' \(.+?\) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4;/s',
				$dbdelta_event['sql']
			);
			$this->assertSame( 'InnoDB', $db->engines[ $db->prefix . $suffix ] );
		}

		$index_events = array_values( array_filter(
			$db->events,
			static fn( $event ) => 'index_check' === $event['type']
		) );
		$this->assertCount( 2, $index_events, 'The new index must be re-read after ALTER TABLE.' );
		$this->assertNull( $db->version_during_alter );
		$this->assertNull( $index_events[0]['stored_version'] );
		$this->assertNull( $index_events[1]['stored_version'] );
	}

	public function test_repeated_up_is_idempotent_and_treats_unchanged_version_as_success(): void {
		$db = $this->install_database();

		$this->assertTrue( Schema::up() );
		$this->assertTrue( Schema::up() );
		$this->assertSame( 2, $db->dbdelta_count );
		$this->assertSame( 1, $db->alter_count, 'An existing verified FULLTEXT index must not be added twice.' );
		$this->assertSame( Schema::VERSION, get_option( Schema::VERSION_KEY ) );
	}

	public function test_current_version_repairs_missing_tables_once_and_caches_the_health_check(): void {
		update_option( Schema::VERSION_KEY, Schema::VERSION );
		$db = $this->install_database();

		$this->assertTrue( Schema::maybe_migrate() );
		$this->assertSame( 1, $db->dbdelta_count );
		$this->assertSame( 1, $db->alter_count );

		$this->assertTrue( Schema::maybe_migrate() );
		$this->assertSame( 1, $db->dbdelta_count, 'A fresh health checkpoint must avoid repeated dbDelta calls.' );
		$this->assertSame( 1, $db->alter_count );
	}

	public function test_current_version_repairs_a_missing_fulltext_index(): void {
		update_option( Schema::VERSION_KEY, Schema::VERSION );
		$db = $this->install_database();
		foreach ( self::TABLE_SUFFIXES as $suffix ) {
			$db->tables[ $db->prefix . $suffix ] = true;
		}

		$this->assertTrue( Schema::maybe_migrate() );
		$this->assertSame( 1, $db->dbdelta_count );
		$this->assertSame( 1, $db->alter_count );
		$this->assertSame( Schema::VERSION, get_option( Schema::VERSION_KEY ) );
	}

	public function test_current_version_repairs_a_missing_revision_unique_index(): void {
		update_option( Schema::VERSION_KEY, Schema::VERSION );
		$db                               = $this->install_database();
		$db->dbdelta_publishes_unique     = false;
		foreach ( self::TABLE_SUFFIXES as $suffix ) {
			$db->tables[ $db->prefix . $suffix ] = true;
		}
		$db->index_rows = array(
			(object) array( 'Key_name' => 'idx_fulltext', 'Seq_in_index' => 1, 'Column_name' => 'title', 'Index_type' => 'FULLTEXT' ),
			(object) array( 'Key_name' => 'idx_fulltext', 'Seq_in_index' => 2, 'Column_name' => 'content', 'Index_type' => 'FULLTEXT' ),
			(object) array( 'Key_name' => 'idx_fulltext', 'Seq_in_index' => 3, 'Column_name' => 'excerpt', 'Index_type' => 'FULLTEXT' ),
		);

		$this->assertTrue( Schema::maybe_migrate() );
		$this->assertSame( 1, $db->deduplicate_count );
		$this->assertSame( 1, $db->unique_alter_count );
		$this->assertSame( Schema::VERSION, get_option( Schema::VERSION_KEY ) );
	}

	public function test_current_version_does_not_cache_a_failed_schema_repair(): void {
		update_option( Schema::VERSION_KEY, Schema::VERSION );
		$db = $this->install_database( array( 'kl_boundary' ) );

		$this->assertFalse( Schema::maybe_migrate() );
		$this->assertSame( 1, $db->dbdelta_count );
		$this->assertSame( 'absent', get_option( 'kl_schema_health', 'absent' ) );
	}

	public function test_failed_fulltext_ddl_does_not_mark_schema_current(): void {
		$db = $this->install_database( array(), false );

		$this->assertFalse( Schema::up() );
		$this->assertSame( 1, $db->alter_count );
		$this->assertSame( 'absent', get_option( Schema::VERSION_KEY, 'absent' ) );
	}

	public function test_unverifiable_fulltext_ddl_does_not_mark_schema_current(): void {
		$db = $this->install_database( array(), true, false );

		$this->assertFalse( Schema::up() );
		$this->assertSame( 1, $db->alter_count );
		$this->assertSame( 'absent', get_option( Schema::VERSION_KEY, 'absent' ) );
	}

	public function test_partial_dbdelta_failure_preserves_previous_schema_version(): void {
		update_option( Schema::VERSION_KEY, '0.6.0' );
		$db = $this->install_database( array( 'kl_boundary' ) );

		$this->assertFalse( Schema::up() );
		$this->assertSame( '0.6.0', get_option( Schema::VERSION_KEY ) );
		$this->assertSame( 0, $db->alter_count, 'Index DDL must not run against a partial table set.' );
	}

	public function test_dbdelta_false_result_does_not_mark_schema_current(): void {
		$db                 = $this->install_database();
		$db->dbdelta_result = false;

		$this->assertFalse( Schema::up() );
		$this->assertSame( 'absent', get_option( Schema::VERSION_KEY, 'absent' ) );
		$this->assertSame( 0, $db->alter_count );
	}

	public function test_migration_converts_an_existing_myisam_table_and_verifies_it(): void {
		update_option( Schema::VERSION_KEY, '0.7.1' );
		$db = $this->install_database();
		foreach ( self::TABLE_SUFFIXES as $suffix ) {
			$table                 = $db->prefix . $suffix;
			$db->tables[ $table ]  = true;
			$db->engines[ $table ] = 'InnoDB';
		}
		$myisam_table                 = $db->prefix . 'kl_sessions';
		$db->engines[ $myisam_table ] = 'MyISAM';

		$this->assertTrue( Schema::maybe_migrate() );
		$this->assertSame( array( $myisam_table ), $db->engine_alter_tables );
		$this->assertSame( 'InnoDB', $db->engines[ $myisam_table ] );
		$this->assertSame( '0.7.2', get_option( Schema::VERSION_KEY ) );
		$this->assertSame( '0.7.2', get_option( 'kl_schema_health' )['version'] ?? null );
	}

	public function test_engine_conversion_failure_does_not_persist_version_or_health(): void {
		update_option( Schema::VERSION_KEY, '0.7.1' );
		$db = $this->install_database();
		foreach ( self::TABLE_SUFFIXES as $suffix ) {
			$table                 = $db->prefix . $suffix;
			$db->tables[ $table ]  = true;
			$db->engines[ $table ] = 'InnoDB';
		}
		$db->engines[ $db->prefix . 'kl_sessions' ] = 'MyISAM';
		$db->engine_alter_succeeds                   = false;

		$this->assertFalse( Schema::maybe_migrate() );
		$this->assertSame( 1, $db->engine_alter_count );
		$this->assertSame( '0.7.1', get_option( Schema::VERSION_KEY ) );
		$this->assertSame( 'absent', get_option( 'kl_schema_health', 'absent' ) );
	}

	public function test_engine_conversion_verification_failure_does_not_persist_version_or_health(): void {
		update_option( Schema::VERSION_KEY, '0.7.1' );
		$db = $this->install_database();
		foreach ( self::TABLE_SUFFIXES as $suffix ) {
			$table                 = $db->prefix . $suffix;
			$db->tables[ $table ]  = true;
			$db->engines[ $table ] = 'InnoDB';
		}
		$db->engines[ $db->prefix . 'kl_sessions' ] = 'MyISAM';
		$db->engine_alter_publishes                 = false;

		$this->assertFalse( Schema::maybe_migrate() );
		$this->assertSame( 1, $db->engine_alter_count );
		$this->assertSame( 'MyISAM', $db->engines[ $db->prefix . 'kl_sessions' ] );
		$this->assertSame( '0.7.1', get_option( Schema::VERSION_KEY ) );
		$this->assertSame( 'absent', get_option( 'kl_schema_health', 'absent' ) );
	}

	/**
	 * Install an in-memory wpdb/dbDelta model.
	 *
	 * @param string[] $missing_tables       Table suffixes dbDelta should omit.
	 * @param bool     $alter_succeeds       Whether ALTER TABLE returns success.
	 * @param bool     $publish_index        Whether a successful ALTER is visible to SHOW INDEX.
	 * @return object
	 */
	private function install_database( array $missing_tables = array(), bool $alter_succeeds = true, bool $publish_index = true ): object {
		$db = new class( $alter_succeeds, $publish_index ) {
			public string $prefix = 'wp_';
			public string $last_error = '';
			public array $tables = array();
			public array $engines = array();
			public array $index_rows = array();
			public array $unique_index_rows = array();
			public array $events = array();
			public int $dbdelta_count = 0;
			public int $alter_count = 0;
			public int $deduplicate_count = 0;
			public int $unique_alter_count = 0;
			public int $engine_alter_count = 0;
			public array $engine_alter_tables = array();
			public bool $engine_alter_succeeds = true;
			public bool $engine_alter_publishes = true;
			public bool $dbdelta_publishes_unique = true;
			public $dbdelta_result = array( 'created' );
			public $version_during_alter = null;
			public int $tag_count = 1;
			private bool $alter_succeeds;
			private bool $publish_index;
			private string $prepared_table = '';

			public function __construct( bool $alter_succeeds, bool $publish_index ) {
				$this->alter_succeeds = $alter_succeeds;
				$this->publish_index  = $publish_index;
			}

			public function get_charset_collate(): string {
				return 'DEFAULT CHARACTER SET utf8mb4';
			}

			public function prepare( $query, ...$args ) {
				$this->prepared_table = (string) ( $args[0] ?? '' );
				return $query;
			}

			public function get_var( $query ) {
				if ( 0 === stripos( ltrim( (string) $query ), 'SELECT COUNT(*)' ) ) {
					return $this->tag_count;
				}

				$table = $this->prepared_table;
				if ( false !== stripos( (string) $query, 'information_schema.TABLES' ) ) {
					$this->events[] = array(
						'type'           => 'engine_check',
						'table'          => $table,
						'stored_version' => get_option( Schema::VERSION_KEY, null ),
					);
					return $this->engines[ $table ] ?? null;
				}

				$this->events[] = array( 'type' => 'table_check', 'table' => $table );
				return isset( $this->tables[ $table ] ) ? $table : null;
			}

			public function get_results( $query ): array {
				$is_revision_index = false !== strpos( (string) $query, 'idx_document_version_unique' );
				$this->events[] = array(
					'type'           => $is_revision_index ? 'revision_index_check' : 'index_check',
					'stored_version' => get_option( Schema::VERSION_KEY, null ),
				);
				if ( $is_revision_index ) {
					return $this->unique_index_rows;
				}
				return $this->index_rows;
			}

			public function query( $query ) {
				if ( preg_match( '/ALTER TABLE `([^`]+)` ENGINE=InnoDB/i', (string) $query, $matches ) ) {
					++$this->engine_alter_count;
					$table                        = $matches[1];
					$this->engine_alter_tables[] = $table;
					if ( ! $this->engine_alter_succeeds ) {
						$this->last_error = 'ENGINE conversion failed';
						return false;
					}
					if ( $this->engine_alter_publishes ) {
						$this->engines[ $table ] = 'InnoDB';
					}
					return 0;
				}
				if ( false !== strpos( (string) $query, 'DELETE duplicate_revision' ) ) {
					++$this->deduplicate_count;
					return 0;
				}
				if ( false !== strpos( (string) $query, 'ADD UNIQUE INDEX idx_document_version_unique' ) ) {
					++$this->unique_alter_count;
					$this->unique_index_rows = array(
						(object) array( 'Key_name' => 'idx_document_version_unique', 'Seq_in_index' => 1, 'Column_name' => 'document_id', 'Non_unique' => 0 ),
						(object) array( 'Key_name' => 'idx_document_version_unique', 'Seq_in_index' => 2, 'Column_name' => 'version', 'Non_unique' => 0 ),
					);
					return 0;
				}
				++$this->alter_count;
				$this->version_during_alter = get_option( Schema::VERSION_KEY, null );
				$this->events[]             = array(
					'type'           => 'alter',
					'stored_version' => $this->version_during_alter,
				);
				if ( ! $this->alter_succeeds ) {
					$this->last_error = 'ALTER TABLE failed';
					return false;
				}
				if ( $this->publish_index ) {
					$this->index_rows = array(
						(object) array( 'Key_name' => 'idx_fulltext', 'Seq_in_index' => 1, 'Column_name' => 'title', 'Index_type' => 'FULLTEXT' ),
						(object) array( 'Key_name' => 'idx_fulltext', 'Seq_in_index' => 2, 'Column_name' => 'content', 'Index_type' => 'FULLTEXT' ),
						(object) array( 'Key_name' => 'idx_fulltext', 'Seq_in_index' => 3, 'Column_name' => 'excerpt', 'Index_type' => 'FULLTEXT' ),
					);
				}
				return 0;
			}
		};

		$GLOBALS['wpdb'] = $db;
		$GLOBALS['_mycelium_schema_dbdelta'] = static function ( $sql ) use ( $db, $missing_tables ) {
			++$db->dbdelta_count;
			$db->events[] = array( 'type' => 'dbdelta', 'sql' => $sql );
			foreach ( self::TABLE_SUFFIXES as $suffix ) {
				if ( ! in_array( $suffix, $missing_tables, true ) ) {
					$table                = $db->prefix . $suffix;
					$db->tables[ $table ] = true;
					if ( ! isset( $db->engines[ $table ] ) ) {
						$db->engines[ $table ] = 'InnoDB';
					}
				}
			}
			if ( $db->dbdelta_publishes_unique && false !== strpos( $sql, 'UNIQUE KEY idx_document_version_unique' ) ) {
				$db->unique_index_rows = array(
					(object) array( 'Key_name' => 'idx_document_version_unique', 'Seq_in_index' => 1, 'Column_name' => 'document_id', 'Non_unique' => 0 ),
					(object) array( 'Key_name' => 'idx_document_version_unique', 'Seq_in_index' => 2, 'Column_name' => 'version', 'Non_unique' => 0 ),
				);
			}
			return $db->dbdelta_result;
		};

		return $db;
	}
}
