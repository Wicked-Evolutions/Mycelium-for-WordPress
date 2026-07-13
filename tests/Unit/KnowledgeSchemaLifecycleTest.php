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
		unset( $GLOBALS['_wp_test_track_update_option_calls'], $GLOBALS['_wp_test_update_option_calls'], $GLOBALS['_wp_test_track_option_queries'], $GLOBALS['_wp_test_autoloaded_options'], $GLOBALS['_wp_test_alloptions_loaded'], $GLOBALS['_wp_test_option_query_count'] );
		unset( $GLOBALS['wpdb'] );
	}

	protected function tearDown(): void {
		$GLOBALS['_mycelium_schema_dbdelta'] = null;
		unset( $GLOBALS['_wp_test_track_update_option_calls'], $GLOBALS['_wp_test_update_option_calls'], $GLOBALS['_wp_test_track_option_queries'], $GLOBALS['_wp_test_autoloaded_options'], $GLOBALS['_wp_test_alloptions_loaded'], $GLOBALS['_wp_test_option_query_count'] );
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
		$this->assertStringContainsString( 'member_user_id bigint(20) unsigned NOT NULL DEFAULT 0', $dbdelta_event['sql'] );
		$this->assertStringContainsString( 'ai_sender_user_id bigint(20) unsigned NOT NULL DEFAULT 0', $dbdelta_event['sql'] );
		$this->assertStringContainsString( 'KEY idx_member_user (member_user_id)', $dbdelta_event['sql'] );
		$this->assertStringContainsString( 'KEY idx_ai_sender_user (ai_sender_user_id)', $dbdelta_event['sql'] );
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

	public function test_health_checkpoint_is_autoloaded_with_the_schema_version(): void {
		$this->install_database();
		$GLOBALS['_wp_test_track_update_option_calls'] = true;

		$this->assertTrue( Schema::up() );

		$health_write = array_values( array_filter(
			$GLOBALS['_wp_test_update_option_calls'],
			static fn( $call ) => 'kl_schema_health' === $call[0]
		) );
		$this->assertCount( 1, $health_write );
		$this->assertTrue( $health_write[0][2] );
	}

	public function test_autoloaded_health_checkpoint_has_zero_incremental_option_queries_and_bounded_due_check(): void {
		$db = $this->install_database();
		$this->assertTrue( Schema::up() );

		$GLOBALS['_wp_test_track_option_queries'] = true;
		$GLOBALS['_wp_test_autoloaded_options'] = array(
			Schema::VERSION_KEY     => true,
			'kl_schema_health'      => true,
		);
		$GLOBALS['_wp_test_alloptions_loaded'] = true;
		$GLOBALS['_wp_test_option_query_count'] = 0;
		$db->events = array();

		$this->assertTrue( Schema::maybe_migrate() );
		$this->assertSame( 0, $GLOBALS['_wp_test_option_query_count'], 'A healthy ordinary request reuses WordPress alloptions.' );
		$this->assertCount( 0, $db->events, 'A not-due request performs no live schema probes: ' . wp_json_encode( $db->events ) );

		update_option( 'kl_schema_health', array( 'version' => Schema::VERSION, 'checked_at' => time() - 90000 ), true );
		$GLOBALS['_wp_test_option_query_count'] = 0;
		$db->events = array();
		$this->assertTrue( Schema::maybe_migrate() );
		$this->assertSame( 0, $GLOBALS['_wp_test_option_query_count'], 'The due path also reads its checkpoint from alloptions.' );
		$integrity_checks = array_filter( $db->events, static function ( $event ) {
			return in_array( $event['type'], array( 'table_check', 'engine_check', 'index_check', 'revision_index_check' ), true );
		} );
		$principal_checks = array_filter( $db->events, static function ( $event ) {
			return in_array( $event['type'], array( 'principal_column_check', 'principal_index_check' ), true );
		} );
		$this->assertCount( 21, $integrity_checks, 'The due path keeps the existing table, engine, search, revision, and seed probes bounded.' );
		$this->assertCount( 2, $principal_checks, 'The due path additionally verifies both principal audit columns and indexes.' );
	}

	public function test_recent_legacy_health_checkpoint_is_upgraded_to_autoload_immediately(): void {
		update_option( Schema::VERSION_KEY, Schema::VERSION, true );
		update_option( 'kl_schema_health', array( 'version' => Schema::VERSION, 'checked_at' => time() ), false );
		$db = $this->install_database();
		$GLOBALS['_wp_test_autoloaded_options'] = array(
			Schema::VERSION_KEY => true,
			'kl_schema_health'  => false,
		);
		$GLOBALS['_wp_test_track_option_queries'] = true;
		$GLOBALS['_wp_test_alloptions_loaded'] = true;
		$GLOBALS['_wp_test_option_query_count'] = 0;
		$db->events = array();

		$this->assertTrue( Schema::maybe_migrate() );
		$this->assertSame( 1, $GLOBALS['_wp_test_option_query_count'], 'The legacy checkpoint incurs one final direct option read.' );
		$this->assertTrue( $GLOBALS['_wp_test_autoloaded_options']['kl_schema_health'] );
		$this->assertSame( 1, get_option( 'kl_schema_health' )['autoloaded'] );

		$GLOBALS['_wp_test_option_query_count'] = 0;
		$this->assertTrue( Schema::maybe_migrate() );
		$this->assertSame( 0, $GLOBALS['_wp_test_option_query_count'], 'Subsequent requests reuse alloptions immediately.' );
	}

	public function test_failed_tag_seed_does_not_mark_health_and_retries_next_request(): void {
		update_option( Schema::VERSION_KEY, Schema::VERSION, true );
		$old_health = array( 'version' => Schema::VERSION, 'checked_at' => time() - 90000, 'autoloaded' => 1 );
		update_option( 'kl_schema_health', $old_health, true );
		$db = $this->install_database();
		$db->tag_count = 0;
		$db->fail_tag_insert = true;

		$this->assertFalse( Schema::maybe_migrate() );
		$this->assertSame( $old_health, get_option( 'kl_schema_health' ) );
		$this->assertSame( array( 'START TRANSACTION', 'ROLLBACK' ), $db->transaction_events );

		$db->fail_tag_insert = false;
		$this->assertTrue( Schema::maybe_migrate() );
		$this->assertSame( 14, $db->tag_count );
		$this->assertGreaterThan( $old_health['checked_at'], get_option( 'kl_schema_health' )['checked_at'] );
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

	public function test_dbdelta_success_without_principal_columns_or_indexes_does_not_mark_schema_current(): void {
		update_option( Schema::VERSION_KEY, '0.7.2' );
		$db                                  = $this->install_database();
		$db->dbdelta_publishes_principals    = false;

		$this->assertFalse( Schema::maybe_migrate() );
		$this->assertSame( 1, $db->dbdelta_count, 'dbDelta returned normally in this negative migration case.' );
		$this->assertSame( '0.7.2', get_option( Schema::VERSION_KEY ) );
		$this->assertSame( 'absent', get_option( 'kl_schema_health', 'absent' ) );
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
		$this->assertSame( Schema::VERSION, get_option( Schema::VERSION_KEY ) );
		$this->assertSame( Schema::VERSION, get_option( 'kl_schema_health' )['version'] ?? null );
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
			public array $principal_column_rows = array();
			public array $principal_index_rows = array();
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
			public bool $dbdelta_publishes_principals = true;
			public $dbdelta_result = array( 'created' );
			public $version_during_alter = null;
			public int $tag_count = 1;
			public bool $fail_tag_insert = false;
			public array $transaction_events = array();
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
				if ( false !== stripos( (string) $query, 'SHOW COLUMNS' ) && false !== strpos( (string) $query, 'kl_activity' ) ) {
					$this->events[] = array(
						'type'           => 'principal_column_check',
						'stored_version' => get_option( Schema::VERSION_KEY, null ),
					);
					return $this->principal_column_rows;
				}
				if ( false !== strpos( (string) $query, 'idx_member_user' ) || false !== strpos( (string) $query, 'idx_ai_sender_user' ) ) {
					$this->events[] = array(
						'type'           => 'principal_index_check',
						'stored_version' => get_option( Schema::VERSION_KEY, null ),
					);
					return $this->principal_index_rows;
				}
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

			public function insert( $table, $data ) {
				if ( $this->fail_tag_insert ) {
					$this->last_error = 'tag insert failed';
					return false;
				}
				++$this->tag_count;
				return 1;
			}

			public function query( $query ) {
				if ( in_array( $query, array( 'START TRANSACTION', 'COMMIT', 'ROLLBACK' ), true ) ) {
					$this->transaction_events[] = $query;
					return 1;
				}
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
			if ( $db->dbdelta_publishes_principals
				&& false !== strpos( $sql, 'member_user_id bigint(20) unsigned' )
				&& false !== strpos( $sql, 'ai_sender_user_id bigint(20) unsigned' ) ) {
				$db->principal_column_rows = array(
					(object) array( 'Field' => 'member_user_id' ),
					(object) array( 'Field' => 'ai_sender_user_id' ),
				);
				$db->principal_index_rows = array(
					(object) array( 'Key_name' => 'idx_member_user', 'Seq_in_index' => 1, 'Column_name' => 'member_user_id' ),
					(object) array( 'Key_name' => 'idx_ai_sender_user', 'Seq_in_index' => 1, 'Column_name' => 'ai_sender_user_id' ),
				);
			}
			return $db->dbdelta_result;
		};

		return $db;
	}
}
