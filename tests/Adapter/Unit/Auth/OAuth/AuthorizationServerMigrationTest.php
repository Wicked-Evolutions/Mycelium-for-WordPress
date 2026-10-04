<?php
/**
 * Regression tests for verified OAuth schema migrations.
 *
 * @package WickedEvolutions\McpAdapter\Tests\Unit\Auth\OAuth
 */

declare( strict_types=1 );

namespace WickedEvolutions\McpAdapter\Auth\OAuth {
	/** Test seam used before WordPress's upgrade.php is available. */
	function dbDelta( string $query ): array|false {
		$database = $GLOBALS['wpdb'] ?? null;
		return $database instanceof \OAuthMigrationTestDatabase
			? $database->apply_db_delta( $query )
			: false;
	}
}

namespace {
	/** Small schema-aware wpdb fake dedicated to OAuth migration tests. */
	final class OAuthMigrationTestDatabase {
		public string $prefix = 'wp_';
		public string $last_error = '';

		/** @var array<string,array{engine:string,columns:array<string,array<string,mixed>>,indexes:array<string,array{unique:bool,columns:string[]}>}> */
		public array $tables = [];

		/** @var string[] */
		public array $ignored_tables = [];

		/** @var array<string,string[]> */
		public array $ignored_columns = [];

		/** @var array<string,string[]> */
		public array $ignored_indexes = [];

		public ?string $failing_db_delta_table = null;
		public bool $fail_engine_alter = false;
		public int $db_delta_calls = 0;
		public int $engine_alter_calls = 0;
		public array $db_delta_queries = [];

		public function get_charset_collate(): string {
			return 'DEFAULT CHARACTER SET utf8mb4';
		}

		public function prepare( string $query, mixed ...$args ): string {
			foreach ( $args as $arg ) {
				$query = preg_replace( '/%s/', "'" . addslashes( (string) $arg ) . "'", $query, 1 ) ?? $query;
			}

			return $query;
		}

		public function get_row( string $query ): ?object {
			$this->last_error = '';
			if ( ! preg_match( "/SHOW TABLE STATUS WHERE Name = '([^']+)'/", $query, $matches ) ) {
				$this->last_error = 'raw unexpected metadata query';
				return null;
			}

			$table = stripslashes( $matches[1] );
			if ( ! isset( $this->tables[ $table ] ) ) {
				return null;
			}

			return (object) [
				'Name'   => $table,
				'Engine' => $this->tables[ $table ]['engine'],
			];
		}

		/** @return object[] */
		public function get_results( string $query ): array {
			$this->last_error = '';
			if ( preg_match( '/SHOW (?:FULL )?COLUMNS FROM `([^`]+)`/', $query, $matches ) ) {
				return array_map(
					static fn( array $column ): object => (object) $column,
					array_values( $this->tables[ $matches[1] ]['columns'] ?? [] )
				);
			}

			if ( preg_match( '/SHOW INDEX FROM `([^`]+)`/', $query, $matches ) ) {
				$rows = [];
				foreach ( $this->tables[ $matches[1] ]['indexes'] ?? [] as $name => $index ) {
					foreach ( $index['columns'] as $offset => $column ) {
						$rows[] = (object) [
							'Key_name'     => $name,
							'Non_unique'   => $index['unique'] ? 0 : 1,
							'Seq_in_index' => $offset + 1,
							'Column_name'  => $column,
							'Sub_part'     => null,
						];
					}
				}
				return $rows;
			}

			$this->last_error = 'raw unexpected schema query';
			return [];
		}

		public function query( string $query ): int|false {
			$this->last_error = '';
			if ( ! preg_match( '/ALTER TABLE `([^`]+)` ENGINE=InnoDB/', $query, $matches ) ) {
				$this->last_error = 'raw unexpected alter query';
				return false;
			}

			++$this->engine_alter_calls;
			if ( $this->fail_engine_alter ) {
				$this->last_error = 'raw injected engine failure';
				return false;
			}

			$this->tables[ $matches[1] ]['engine'] = 'InnoDB';
			return 0;
		}

		public function apply_db_delta( string $query ): array|false {
			++$this->db_delta_calls;
			$this->db_delta_queries[] = $query;
			$this->last_error = '';
			if ( ! preg_match( '/CREATE TABLE `([^`]+)`/', $query, $table_match ) ) {
				$this->last_error = 'raw malformed dbDelta query';
				return false;
			}

			$table = $table_match[1];
			if ( $this->failing_db_delta_table === $table ) {
				$this->last_error = 'raw injected dbDelta failure';
				return false;
			}
			if ( in_array( $table, $this->ignored_tables, true ) ) {
				return [];
			}

			if ( ! isset( $this->tables[ $table ] ) ) {
				$this->tables[ $table ] = [ 'engine' => 'InnoDB', 'columns' => [], 'indexes' => [] ];
			}

			preg_match_all(
				'/^\s*([a-z][a-z0-9_]*)\s+((?:BIGINT|VARCHAR|TEXT|DATETIME|TINYINT|LONGBLOB)(?:\(\d+\))?(?:\s+UNSIGNED)?)\s+([^,\r\n]+)/im',
				$query,
				$column_matches
			);
			foreach ( $column_matches[1] as $offset => $column ) {
				if ( in_array( $column, $this->ignored_columns[ $table ] ?? [], true ) ) {
					continue;
				}
				$definition = $column_matches[3][ $offset ];
				$default    = null;
				if ( preg_match( "/DEFAULT\s+'([^']*)'/i", $definition, $default_match ) ) {
					$default = $default_match[1];
				} elseif ( preg_match( '/DEFAULT\s+(CURRENT_TIMESTAMP|[0-9]+)/i', $definition, $default_match ) ) {
					$default = $default_match[1];
				}
				$this->tables[ $table ]['columns'][ $column ] = [
					'Field'   => $column,
					'Type'    => strtolower( $column_matches[2][ $offset ] ),
					'Null'    => preg_match( '/\bNOT NULL\b/i', $definition ) ? 'NO' : 'YES',
					'Default' => $default,
					'Extra'   => preg_match( '/\bAUTO_INCREMENT\b/i', $definition ) ? 'auto_increment' : '',
				];
			}

			if ( preg_match( '/PRIMARY KEY\s*\(([^)]+)\)/i', $query, $primary_match )
				&& ! in_array( 'PRIMARY', $this->ignored_indexes[ $table ] ?? [], true ) ) {
				$this->tables[ $table ]['indexes']['PRIMARY'] = [
					'unique'  => true,
					'columns' => $this->parse_index_columns( $primary_match[1] ),
				];
			}
			preg_match_all( '/^\s*(UNIQUE\s+)?KEY\s+([a-z0-9_]+)\s*\(([^)]+)\)/im', $query, $index_matches, PREG_SET_ORDER );
			foreach ( $index_matches as $index_match ) {
				$name = $index_match[2];
				if ( in_array( $name, $this->ignored_indexes[ $table ] ?? [], true ) ) {
					continue;
				}
				$this->tables[ $table ]['indexes'][ $name ] = [
					'unique'  => '' !== trim( $index_match[1] ),
					'columns' => $this->parse_index_columns( $index_match[3] ),
				];
			}

			return [];
		}

		public function seed_complete_schema(): void {
			$this->tables = [];
			if ( ! \WickedEvolutions\McpAdapter\Auth\OAuth\AuthorizationServer::run_migration() ) {
				throw new \RuntimeException( 'Failed to seed the complete OAuth schema.' );
			}
		}

		public function remove_column( string $table, string $column ): void {
			unset( $this->tables[ $table ]['columns'][ $column ] );
		}

		public function remove_index( string $table, string $index ): void {
			unset( $this->tables[ $table ]['indexes'][ $index ] );
		}

		public function set_column_type( string $table, string $column, string $type ): void {
			$this->tables[ $table ]['columns'][ $column ]['Type'] = $type;
		}

		/** @return string[] */
		private function parse_index_columns( string $columns ): array {
			return array_map(
				static fn( string $column ): string => trim( $column, " `\t\n\r\0\x0B" ),
				explode( ',', $columns )
			);
		}
	}
}

namespace WickedEvolutions\McpAdapter\Tests\Unit\Auth\OAuth {
	use OAuthMigrationTestDatabase;
	use PHPUnit\Framework\TestCase;
	use WickedEvolutions\McpAdapter\Auth\OAuth\AuthorizationServer;

	final class AuthorizationServerMigrationTest extends TestCase {
		private object $original_wpdb;

		protected function setUp(): void {
			$this->original_wpdb                        = $GLOBALS['wpdb'];
			$GLOBALS['wp_test_actions_invoked']         = [];
			$GLOBALS['wp_test_options']                 = [];
			$GLOBALS['wp_test_fail_update_option']      = [];
		}

		protected function tearDown(): void {
			$GLOBALS['wpdb']                            = $this->original_wpdb;
			$GLOBALS['wp_test_actions_invoked']         = [];
			$GLOBALS['wp_test_options']                 = [];
			$GLOBALS['wp_test_fail_update_option']      = [];
			unset( $_SERVER['REQUEST_URI'] );
			$ready = new \ReflectionProperty( AuthorizationServer::class, 'schema_ready' );
			$ready->setValue( null, null );
		}

		public function test_complete_fresh_migration_persists_current_version(): void {
			$database        = $this->install_database();
			$migration_result = AuthorizationServer::maybe_run_migration();

			$this->assertTrue( $migration_result );
			$this->assertSame( '1.3.0', get_option( 'abilities_oauth_db_version' ) );
			$this->assertCount( 4, $database->tables );
			$this->assertSame( 4, $database->db_delta_calls );
			$this->assertArrayHasKey( 'selected_role', $database->tables['wp_kl_oauth_codes']['columns'] );
			$this->assertArrayHasKey( 'replay_blob', $database->tables['wp_kl_oauth_refresh_tokens']['columns'] );
			$this->assertArrayHasKey( 'replay_blob_iv', $database->tables['wp_kl_oauth_refresh_tokens']['columns'] );
			$this->assertArrayHasKey( 'authorization_expires_at', $database->tables['wp_kl_oauth_codes']['columns'] );
			$this->assertArrayHasKey( 'authorization_expires_at', $database->tables['wp_kl_oauth_tokens']['columns'] );
			$this->assertArrayHasKey( 'last_successful_renewal_at', $database->tables['wp_kl_oauth_refresh_tokens']['columns'] );
			$this->assertStringNotContainsString( "TEXT            NOT NULL DEFAULT ''", implode( "\n", $database->db_delta_queries ) );
		}

		public function test_partial_migration_with_missing_table_keeps_prior_version(): void {
			$database                 = $this->install_database();
			$database->ignored_tables = [ 'wp_kl_oauth_refresh_tokens' ];
			$GLOBALS['wp_test_options']['abilities_oauth_db_version'] = '1.1.0';

			$this->assertFalse( AuthorizationServer::maybe_run_migration() );
			$this->assertSame( '1.1.0', get_option( 'abilities_oauth_db_version' ) );
			$this->assertArrayNotHasKey( 'wp_kl_oauth_refresh_tokens', $database->tables );
			$this->assertSame( [ 'stage' => 'verification' ], $this->last_failure_tags() );
		}

		public function test_missing_required_column_keeps_prior_version(): void {
			$database = $this->install_database();
			$database->seed_complete_schema();
			$database->remove_column( 'wp_kl_oauth_refresh_tokens', 'replay_blob_iv' );
			$database->ignored_columns['wp_kl_oauth_refresh_tokens'] = [ 'replay_blob_iv' ];
			$GLOBALS['wp_test_options']['abilities_oauth_db_version'] = '1.1.0';

			$this->assertFalse( AuthorizationServer::maybe_run_migration() );
			$this->assertSame( '1.1.0', get_option( 'abilities_oauth_db_version' ) );
			$this->assertArrayNotHasKey( 'replay_blob_iv', $database->tables['wp_kl_oauth_refresh_tokens']['columns'] );
		}

		public function test_wrong_engine_query_failure_keeps_version_then_retries_repair(): void {
			$database = $this->install_database();
			$database->seed_complete_schema();
			$database->tables['wp_kl_oauth_tokens']['engine'] = 'MyISAM';
			$database->fail_engine_alter = true;
			$GLOBALS['wp_test_options']['abilities_oauth_db_version'] = '1.1.0';

			$this->assertFalse( AuthorizationServer::maybe_run_migration() );
			$this->assertSame( '1.1.0', get_option( 'abilities_oauth_db_version' ) );
			$this->assertSame( [ 'stage' => 'migration' ], $this->last_failure_tags() );
			$this->assertStringNotContainsString( 'raw', serialize( $this->last_failure_tags() ) );

			$database->fail_engine_alter = false;
			$this->assertTrue( AuthorizationServer::maybe_run_migration() );
			$this->assertSame( 'InnoDB', $database->tables['wp_kl_oauth_tokens']['engine'] );
			$this->assertSame( '1.3.0', get_option( 'abilities_oauth_db_version' ) );
		}

		public function test_current_version_with_damaged_schema_runs_and_retries_migration(): void {
			$database = $this->install_database();
			$database->seed_complete_schema();
			$database->remove_column( 'wp_kl_oauth_codes', 'selected_role' );
			$database->failing_db_delta_table = 'wp_kl_oauth_codes';
			$GLOBALS['wp_test_options']['abilities_oauth_db_version'] = '1.2.0';

			$this->assertFalse( AuthorizationServer::maybe_run_migration() );
			$this->assertSame( '1.2.0', get_option( 'abilities_oauth_db_version' ) );
			$this->assertArrayNotHasKey( 'selected_role', $database->tables['wp_kl_oauth_codes']['columns'] );
			$this->assertSame( [ 'stage' => 'migration' ], $this->last_failure_tags() );

			$database->failing_db_delta_table = null;
			$this->assertTrue( AuthorizationServer::maybe_run_migration() );
			$this->assertArrayHasKey( 'selected_role', $database->tables['wp_kl_oauth_codes']['columns'] );
			$this->assertGreaterThan( 4, $database->db_delta_calls );
		}

		public function test_missing_unique_index_and_wrong_column_type_do_not_mark_schema_current(): void {
			$database = $this->install_database();
			$database->seed_complete_schema();
			$database->remove_index( 'wp_kl_oauth_tokens', 'token_hash' );
			$database->set_column_type( 'wp_kl_oauth_tokens', 'token_hash', 'varchar(32)' );
			$database->ignored_indexes['wp_kl_oauth_tokens'] = [ 'token_hash' ];
			$database->ignored_columns['wp_kl_oauth_tokens'] = [ 'token_hash' ];
			$GLOBALS['wp_test_options']['abilities_oauth_db_version'] = '1.2.0';

			$this->assertFalse( AuthorizationServer::maybe_run_migration() );
			$this->assertSame( '1.2.0', get_option( 'abilities_oauth_db_version' ) );
			$this->assertArrayNotHasKey( 'token_hash', $database->tables['wp_kl_oauth_tokens']['indexes'] );
			$this->assertSame( 'varchar(32)', $database->tables['wp_kl_oauth_tokens']['columns']['token_hash']['Type'] );
			$this->assertSame( [ 'stage' => 'verification' ], $this->last_failure_tags() );
		}

		public function test_failed_migration_gates_oauth_rest_endpoints_with_503(): void {
			$database = $this->install_database();
			$database->failing_db_delta_table = 'wp_kl_oauth_codes';

			$this->assertFalse( AuthorizationServer::maybe_run_migration() );
			$result = AuthorizationServer::rest_host_allowlist_gate();

			$this->assertInstanceOf( \WP_Error::class, $result );
			$this->assertSame( 'oauth_storage_unavailable', $result->get_error_code() );
			$this->assertSame( 503, $result->get_error_data()['status'] );
		}

		public function test_path_style_multisite_authorize_path_is_classified_for_readiness_gating(): void {
			$_SERVER['REQUEST_URI'] = '/sub2/oauth/authorize?client_id=test';

			$this->assertTrue( AuthorizationServer::is_well_known_or_oauth_path() );
		}

		private function install_database(): OAuthMigrationTestDatabase {
			$database        = new OAuthMigrationTestDatabase();
			$GLOBALS['wpdb'] = $database;
			return $database;
		}

		/** @return array<string,string>|null */
		private function last_failure_tags(): ?array {
			foreach ( array_reverse( $GLOBALS['wp_test_actions_invoked'] ) as $entry ) {
				if (
					'mcp_adapter_boundary_event' === $entry['hook']
					&& 'boundary.oauth_migration_failed' === ( $entry['args'][0] ?? null )
				) {
					return $entry['args'][1] ?? null;
				}
			}

			return null;
		}
	}
}
