<?php
/**
 * Client registration and cascade revocation fail closed on wpdb errors.
 *
 * @package WickedEvolutions\McpAdapter\Tests\Unit\Auth\OAuth
 */

declare( strict_types=1 );

namespace WickedEvolutions\McpAdapter\Tests\Unit\Auth\OAuth;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WickedEvolutions\McpAdapter\Auth\OAuth\ClientRegistry;
use WickedEvolutions\McpAdapter\Auth\OAuth\OAuthStorageException;

final class ClientRegistryStorageFailureTest extends TestCase {

	private object $original_wpdb;

	protected function setUp(): void {
		$this->original_wpdb = $GLOBALS['wpdb'];
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->original_wpdb;
	}

	public function test_register_throws_typed_error_when_insert_fails(): void {
		$GLOBALS['wpdb'] = new class {
			public string $prefix = 'wp_';
			public string $last_error = 'read only';
			public function insert( $table, $data, $format = null ) { return false; }
		};

		try {
			ClientRegistry::register( 'Bridge', array( 'http://127.0.0.1/cb' ), 'abilities:read', 'bridge', '1.0', '127.0.0.1' );
			$this->fail( 'Expected OAuthStorageException.' );
		} catch ( OAuthStorageException $e ) {
			$this->assertSame( 'client_register', $e->operation );
			$this->assertSame( 'read only', $e->database_error );
			$this->assertStringNotContainsString( 'read only', $e->getMessage() );
		}
	}

	public function test_find_distinguishes_a_database_fault_from_no_match(): void {
		$GLOBALS['wpdb'] = new class {
			public string $prefix = 'wp_';
			public string $last_error = 'connection lost';
			public function prepare( $query, ...$args ) { return (string) $query; }
			public function get_row( $query ) { return null; }
		};

		try {
			ClientRegistry::find( 'client-1' );
			$this->fail( 'Expected OAuthStorageException.' );
		} catch ( OAuthStorageException $e ) {
			$this->assertSame( 'client_find', $e->operation );
			$this->assertSame( 'connection lost', $e->database_error );
		}
	}

	#[DataProvider( 'revoke_failure_provider' )]
	public function test_revoke_rolls_back_and_surfaces_exact_failed_stage( string $failure, string $operation ): void {
		$db = $this->failing_revoke_wpdb( $failure );
		$GLOBALS['wpdb'] = $db;

		try {
			ClientRegistry::revoke( 'client-1' );
			$this->fail( 'Expected OAuthStorageException.' );
		} catch ( OAuthStorageException $e ) {
			$this->assertSame( $operation, $e->operation );
		}

		if ( 'begin' === $failure ) {
			$this->assertNotContains( 'ROLLBACK', $db->queries );
		} else {
			$this->assertContains( 'ROLLBACK', $db->queries );
			$this->assertNotContains( 'COMMIT_OK', $db->queries );
		}
	}

	public static function revoke_failure_provider(): array {
		return array(
			'begin'          => array( 'begin', 'client_revoke_begin' ),
			'access tokens'  => array( 'update_1', 'client_revoke_access_tokens' ),
			'refresh tokens' => array( 'update_2', 'client_revoke_refresh_tokens' ),
			'codes'          => array( 'update_3', 'client_revoke_codes' ),
			'client'         => array( 'update_4', 'client_revoke_client' ),
			'commit'         => array( 'commit', 'client_revoke_commit' ),
			'rollback'       => array( 'rollback', 'client_revoke_rollback' ),
		);
	}

	public function test_revoke_commits_when_zero_rows_are_affected(): void {
		$db = $this->failing_revoke_wpdb( 'none', 0 );
		$GLOBALS['wpdb'] = $db;

		ClientRegistry::revoke( 'already-revoked-client' );

		$this->assertContains( 'COMMIT_OK', $db->queries );
		$this->assertNotContains( 'ROLLBACK', $db->queries );
	}

	private function failing_revoke_wpdb( string $failure, int $success_result = 1 ): object {
		return new class( $failure, $success_result ) {
			public string $prefix = 'wp_';
			public string $last_error = 'injected failure';
			public array $queries = array();
			private int $updates = 0;
			public function __construct( private string $failure, private int $success_result ) {}
			public function query( $sql ) {
				if ( 'START TRANSACTION' === $sql ) {
					$this->queries[] = $sql;
					return 'begin' === $this->failure ? false : true;
				}
				if ( 'COMMIT' === $sql ) {
					if ( 'commit' === $this->failure ) {
						$this->queries[] = 'COMMIT_FAILED';
						return false;
					}
					$this->queries[] = 'COMMIT_OK';
					return true;
				}
				if ( 'ROLLBACK' === $sql && 'rollback' === $this->failure ) {
					$this->queries[] = 'ROLLBACK';
					return false;
				}
				$this->queries[] = (string) $sql;
				return true;
			}
			public function update( $table, $data, $where, $format = null, $where_format = null ) {
				++$this->updates;
				if ( 'rollback' === $this->failure && 1 === $this->updates ) {
					return false;
				}
				return 'update_' . $this->updates === $this->failure ? false : $this->success_result;
			}
		};
	}
}
