<?php
/**
 * Failure-injection tests for OAuth database mutations.
 *
 * @package WickedEvolutions\McpAdapter\Tests\Unit\Auth\OAuth
 */

declare( strict_types=1 );

namespace WickedEvolutions\McpAdapter\Tests\Unit\Auth\OAuth;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WickedEvolutions\McpAdapter\Auth\OAuth\ClientRegistry;
use WickedEvolutions\McpAdapter\Auth\OAuth\OAuthStorageException;
use WickedEvolutions\McpAdapter\Auth\OAuth\TokenStore;

final class OAuthStorageFailureTest extends TestCase {

	private object $original_wpdb;

	protected function setUp(): void {
		$this->original_wpdb = $GLOBALS['wpdb'];
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->original_wpdb;
	}

	public function test_client_registration_insert_failure_throws_typed_error(): void {
		$db = new OAuthFailureWpdbStub();
		$db->fail_insert_at = 1;
		$GLOBALS['wpdb'] = $db;

		try {
			ClientRegistry::register( 'Bridge', array( 'http://127.0.0.1/cb' ), 'abilities:read', 'bridge', '1.0', '127.0.0.1' );
			$this->fail( 'A failed insert must not return a phantom client ID.' );
		} catch ( OAuthStorageException $e ) {
			$this->assertSame( 'client_register', $e->operation );
			$this->assertSame( 'injected insert failure', $e->database_error );
		}
	}

	/** @return array<string,array{int,string}> */
	public static function client_revoke_failures(): array {
		return array(
			'access token write'  => array( 1, 'client_revoke_access_tokens' ),
			'refresh token write' => array( 2, 'client_revoke_refresh_tokens' ),
			'code write'          => array( 3, 'client_revoke_codes' ),
			'client write'        => array( 4, 'client_revoke_client' ),
		);
	}

	#[DataProvider( 'client_revoke_failures' )]
	public function test_client_revoke_rolls_back_each_failed_mutation( int $failure_index, string $operation ): void {
		$db = new OAuthFailureWpdbStub();
		$db->fail_update_at = $failure_index;
		$GLOBALS['wpdb'] = $db;

		try {
			ClientRegistry::revoke( 'client-1' );
			$this->fail( 'A partial client revocation must not report success.' );
		} catch ( OAuthStorageException $e ) {
			$this->assertSame( $operation, $e->operation );
			$this->assertSame( $failure_index, $db->update_calls );
			$this->assertContains( 'ROLLBACK', $db->queries );
			$this->assertNotContains( 'COMMIT', $db->queries );
		}
	}

	public function test_client_revoke_begin_failure_is_typed_without_false_rollback_claim(): void {
		$db = new OAuthFailureWpdbStub();
		$db->fail_query_contains = 'START TRANSACTION';
		$GLOBALS['wpdb'] = $db;

		try {
			ClientRegistry::revoke( 'client-1' );
			$this->fail( 'A failed transaction start must not run revocation writes.' );
		} catch ( OAuthStorageException $e ) {
			$this->assertSame( 'client_revoke_begin', $e->operation );
			$this->assertSame( 0, $db->update_calls );
			$this->assertNotContains( 'ROLLBACK', $db->queries );
		}
	}

	public function test_client_revoke_commit_failure_attempts_rollback(): void {
		$db = new OAuthFailureWpdbStub();
		$db->fail_query_contains = 'COMMIT';
		$GLOBALS['wpdb'] = $db;

		try {
			ClientRegistry::revoke( 'client-1' );
			$this->fail( 'A failed commit must not report client revocation success.' );
		} catch ( OAuthStorageException $e ) {
			$this->assertSame( 'client_revoke_commit', $e->operation );
			$this->assertContains( 'ROLLBACK', $db->queries );
		}
	}

	/** @return array<string,array{int,string}> */
	public static function token_issue_failures(): array {
		return array(
			'access insert'  => array( 1, 'token_issue_access_insert' ),
			'refresh insert' => array( 2, 'token_issue_refresh_insert' ),
		);
	}

	#[DataProvider( 'token_issue_failures' )]
	public function test_token_issue_rolls_back_insert_failure( int $failure_index, string $operation ): void {
		$db = new OAuthFailureWpdbStub();
		$db->fail_insert_at = $failure_index;
		$GLOBALS['wpdb'] = $db;

		try {
			TokenStore::issue( 'client-1', 7, 'abilities:read', 'https://example.com/mcp' );
			$this->fail( 'A partial token pair must not be returned.' );
		} catch ( OAuthStorageException $e ) {
			$this->assertSame( $operation, $e->operation );
			$this->assertContains( 'ROLLBACK', $db->queries );
			$this->assertNotContains( 'COMMIT', $db->queries );
		}
	}

	public function test_token_issue_commit_failure_is_typed_and_rolled_back(): void {
		$db = new OAuthFailureWpdbStub();
		$db->fail_query_contains = 'COMMIT';
		$GLOBALS['wpdb'] = $db;

		try {
			TokenStore::issue( 'client-1', 7, 'abilities:read', 'https://example.com/mcp' );
			$this->fail( 'A failed commit must not return plaintext tokens.' );
		} catch ( OAuthStorageException $e ) {
			$this->assertSame( 'token_issue_commit', $e->operation );
			$this->assertContains( 'ROLLBACK', $db->queries );
		}
	}

	public function test_token_issue_begin_failure_does_not_generate_or_insert_tokens(): void {
		$db = new OAuthFailureWpdbStub();
		$db->fail_query_contains = 'START TRANSACTION';
		$GLOBALS['wpdb'] = $db;

		try {
			TokenStore::issue( 'client-1', 7, 'abilities:read', 'https://example.com/mcp' );
			$this->fail( 'A failed transaction start must not issue tokens.' );
		} catch ( OAuthStorageException $e ) {
			$this->assertSame( 'token_issue_begin', $e->operation );
			$this->assertSame( 0, $db->insert_calls );
			$this->assertNotContains( 'ROLLBACK', $db->queries );
		}
	}

	public function test_rotation_rolls_back_new_pair_when_old_token_update_fails(): void {
		$db = new OAuthFailureWpdbStub();
		$db->rows[] = $this->valid_refresh_row();
		$db->fail_update_at = 1;
		$GLOBALS['wpdb'] = $db;

		try {
			TokenStore::rotate( 'old-refresh-token', 'client-1' );
			$this->fail( 'Rotation must not expose a new pair unless the old token is atomically revoked.' );
		} catch ( OAuthStorageException $e ) {
			$this->assertSame( 'token_rotation_mark_old', $e->operation );
			$this->assertSame( 2, $db->insert_calls );
			$this->assertContains( 'ROLLBACK', $db->queries );
			$this->assertNotContains( 'COMMIT', $db->queries );
		}
	}

	public function test_rotation_initial_lookup_failure_is_not_invalid_grant(): void {
		$db = new OAuthFailureWpdbStub();
		$db->fail_get_row_at = 1;
		$GLOBALS['wpdb'] = $db;

		try {
			TokenStore::rotate( 'old-refresh-token', 'client-1' );
			$this->fail( 'A failed initial refresh lookup must not be reported as invalid_grant.' );
		} catch ( OAuthStorageException $e ) {
			$this->assertSame( 'token_rotation_lookup', $e->operation );
			$this->assertSame( 0, $db->insert_calls );
		}
	}

	public function test_access_token_lookup_failure_is_not_invalid_token(): void {
		$db = new OAuthFailureWpdbStub();
		$db->fail_get_row_at = 1;
		$GLOBALS['wpdb'] = $db;

		try {
			TokenStore::lookup_access_token( 'access-token' );
			$this->fail( 'A failed bearer lookup must not be reported as invalid_token.' );
		} catch ( OAuthStorageException $e ) {
			$this->assertSame( 'token_access_lookup', $e->operation );
		}
	}

	public function test_rotation_race_rolls_back_uncommitted_new_pair(): void {
		$db = new OAuthFailureWpdbStub();
		$db->rows[] = $this->valid_refresh_row();
		$db->zero_update_at = 1;
		$GLOBALS['wpdb'] = $db;

		$result = TokenStore::rotate( 'old-refresh-token', 'client-1' );

		$this->assertNull( $result );
		$this->assertSame( 2, $db->insert_calls );
		$this->assertContains( 'ROLLBACK', $db->queries );
		$this->assertNotContains( 'COMMIT', $db->queries );
	}

	public function test_rotation_race_reread_failure_is_typed_after_rollback(): void {
		$db = new OAuthFailureWpdbStub();
		$db->rows[] = $this->valid_refresh_row();
		$db->zero_update_at = 1;
		$db->fail_get_row_at = 2;
		$GLOBALS['wpdb'] = $db;

		try {
			TokenStore::rotate( 'old-refresh-token', 'client-1' );
			$this->fail( 'A failed winner re-read must not be reported as invalid_grant.' );
		} catch ( OAuthStorageException $e ) {
			$this->assertSame( 'token_rotation_race_lookup', $e->operation );
			$this->assertSame( [ 'START TRANSACTION', 'ROLLBACK' ], $db->queries );
			$this->assertSame( 2, $db->insert_calls );
		}
	}

	public function test_replay_delivery_fails_closed_when_atomic_claim_fails(): void {
		$db = new OAuthFailureWpdbStub();
		$old_refresh = 'synthetic-claim-failure-token';
		$pair = array( 'access_token' => 'synthetic-access', 'token_type' => 'Bearer', 'refresh_token' => 'synthetic-refresh', 'expires_in' => 3600, 'scope' => 'abilities:content:read' );
		$method = new \ReflectionMethod( TokenStore::class, 'encrypt_replay_blob' );
		$blob = $method->invoke( null, $pair, $old_refresh );
		$row = $this->valid_refresh_row();
		$row->revoked         = 1;
		$row->rotated_at      = gmdate( 'Y-m-d H:i:s', time() - 5 );
		$row->rotated_to_hash = 'next-refresh-hash';
		$row->replay_blob     = $blob['ciphertext'];
		$row->replay_blob_iv  = $blob['iv'];
		$db->rows[]           = $row;
		$db->rows[] = (object) array(
			'client_id' => 'client-1',
			'family_id' => (string) $row->family_id,
			'refresh_revoked' => 0,
			'access_revoked' => 0,
			'refresh_expires_at' => gmdate( 'Y-m-d H:i:s', time() + 3600 ),
			'access_expires_at' => gmdate( 'Y-m-d H:i:s', time() + 3600 ),
			'refresh_authorization_expires_at' => null,
			'access_authorization_expires_at' => null,
		);
		$db->fail_update_at   = 1;
		$GLOBALS['wpdb']      = $db;

		try {
			TokenStore::rotate( $old_refresh, 'client-1' );
			$this->fail( 'A failed replay claim must not deliver the stored plaintext pair.' );
		} catch ( OAuthStorageException $e ) {
			$this->assertSame( 'token_rotation_replay_claim', $e->operation );
			$this->assertSame( 1, $db->update_calls );
		}
	}

	public function test_token_metadata_access_lookup_failure_is_not_not_found(): void {
		$db = new OAuthFailureWpdbStub();
		$db->fail_get_row_at = 1;
		$GLOBALS['wpdb'] = $db;

		try {
			TokenStore::find_token_meta( 'access-token' );
			$this->fail( 'A failed metadata read must not be reported as an unknown token.' );
		} catch ( OAuthStorageException $e ) {
			$this->assertSame( 'token_meta_access_lookup', $e->operation );
			$this->assertSame( 'injected read failure', $e->database_error );
		}
	}

	public function test_token_metadata_refresh_lookup_failure_is_not_not_found(): void {
		$db = new OAuthFailureWpdbStub();
		$db->rows[] = null;
		$db->fail_get_row_at = 2;
		$GLOBALS['wpdb'] = $db;

		try {
			TokenStore::find_token_meta( 'refresh-token' );
			$this->fail( 'A failed fallback metadata read must not be reported as an unknown token.' );
		} catch ( OAuthStorageException $e ) {
			$this->assertSame( 'token_meta_refresh_lookup', $e->operation );
			$this->assertSame( 2, $db->get_row_calls );
		}
	}

	public function test_refresh_family_lookup_failure_aborts_revocation_before_writes(): void {
		$db = new OAuthFailureWpdbStub();
		$db->fail_get_row_at = 1;
		$GLOBALS['wpdb'] = $db;

		try {
			TokenStore::revoke_by_plaintext( 'refresh-token' );
			$this->fail( 'An unverified refresh-family lookup must not report revocation success.' );
		} catch ( OAuthStorageException $e ) {
			$this->assertSame( 'token_revoke_refresh_lookup', $e->operation );
			$this->assertSame( 0, $db->update_calls );
			$this->assertSame( array(), $db->queries );
		}
	}

	public function test_access_id_lookup_failure_cannot_skip_paired_refresh_revocation(): void {
		$db = new OAuthFailureWpdbStub();
		$db->rows[] = null;
		$db->fail_get_row_at = 2;
		$GLOBALS['wpdb'] = $db;

		try {
			TokenStore::revoke_by_plaintext( 'access-token' );
			$this->fail( 'Access revocation must stop when its paired-refresh lookup is unverified.' );
		} catch ( OAuthStorageException $e ) {
			$this->assertSame( 'token_revoke_access_lookup', $e->operation );
			$this->assertSame( 0, $db->update_calls, 'The access token must not be partially revoked.' );
			$this->assertSame( array(), $db->queries, 'No transaction may start after an unverified lookup.' );
		}
	}

	public function test_access_token_revocation_rolls_back_when_paired_refresh_update_fails(): void {
		$db = new OAuthFailureWpdbStub();
		$db->rows = array( null, (object) array( 'id' => 42 ) );
		$db->fail_update_at = 2;
		$GLOBALS['wpdb'] = $db;

		try {
			TokenStore::revoke_by_plaintext( 'access-token' );
			$this->fail( 'A partial access/refresh revocation must not report success.' );
		} catch ( OAuthStorageException $e ) {
			$this->assertSame( 'token_revoke_paired_refresh', $e->operation );
			$this->assertContains( 'ROLLBACK', $db->queries );
			$this->assertNotContains( 'COMMIT', $db->queries );
		}
	}

	public function test_family_revocation_rolls_back_when_access_cascade_fails(): void {
		$db = new OAuthFailureWpdbStub();
		$db->fail_query_contains = 'JOIN `wp_kl_oauth_refresh_tokens`';
		$GLOBALS['wpdb'] = $db;

		try {
			TokenStore::revoke_family( 'family-1' );
			$this->fail( 'A partial family revocation must not report success.' );
		} catch ( OAuthStorageException $e ) {
			$this->assertSame( 'token_family_revoke_access', $e->operation );
			$this->assertContains( 'ROLLBACK', $db->queries );
			$this->assertNotContains( 'COMMIT', $db->queries );
		}
	}

	public function test_family_revocation_rolls_back_when_refresh_cascade_fails(): void {
		$db = new OAuthFailureWpdbStub();
		$db->fail_query_contains = 'SET revoked = 1 WHERE family_id';
		$GLOBALS['wpdb'] = $db;

		try {
			TokenStore::revoke_family( 'family-1' );
			$this->fail( 'A failed refresh-family update must not report success.' );
		} catch ( OAuthStorageException $e ) {
			$this->assertSame( 'token_family_revoke_refresh', $e->operation );
			$this->assertContains( 'ROLLBACK', $db->queries );
			$this->assertNotContains( 'COMMIT', $db->queries );
		}
	}

	public function test_rollback_failure_is_itself_surfaced_as_typed_error(): void {
		$db = new OAuthFailureWpdbStub();
		$db->fail_insert_at = 2;
		$db->fail_query_contains = 'ROLLBACK';
		$GLOBALS['wpdb'] = $db;

		try {
			TokenStore::issue( 'client-1', 7, 'abilities:read', 'https://example.com/mcp' );
			$this->fail( 'A rollback failure must not be hidden by the original insert failure.' );
		} catch ( OAuthStorageException $e ) {
			$this->assertSame( 'token_issue_rollback', $e->operation );
			$this->assertInstanceOf( OAuthStorageException::class, $e->getPrevious() );
		}
	}

	private function valid_refresh_row(): object {
		return (object) array(
			'client_id'       => 'client-1',
			'user_id'         => 7,
			'scope'           => 'abilities:read',
			'resource'        => 'https://example.com/mcp',
			'family_id'       => 'family-1',
			'selected_role'   => 'editor',
			'expires_at'      => gmdate( 'Y-m-d H:i:s', time() + 3600 ),
			'revoked'         => 0,
			'rotated_at'      => null,
			'rotated_to_hash' => null,
		);
	}
}

final class OAuthFailureWpdbStub {

	public string $prefix = 'wp_';
	public int $insert_id = 101;
	public string $last_error = '';
	public int $insert_calls = 0;
	public int $update_calls = 0;
	public int $get_row_calls = 0;
	public int $fail_insert_at = 0;
	public int $fail_update_at = 0;
	public int $fail_get_row_at = 0;
	public int $zero_update_at = 0;
	public string $fail_query_contains = '';
	/** @var string[] */
	public array $queries = array();
	/** @var array<int,object|null> */
	public array $rows = array();

	public function prepare( string $query, mixed ...$args ): string {
		return $query;
	}

	public function insert( string $table, array $data, ?array $format = null ): int|false {
		++$this->insert_calls;
		if ( $this->insert_calls === $this->fail_insert_at ) {
			$this->last_error = 'injected insert failure';
			return false;
		}
		$this->insert_id = 100 + $this->insert_calls;
		return 1;
	}

	public function update( string $table, array $data, array $where, ?array $format = null, ?array $where_format = null ): int|false {
		++$this->update_calls;
		if ( $this->update_calls === $this->fail_update_at ) {
			$this->last_error = 'injected update failure';
			return false;
		}
		if ( $this->update_calls === $this->zero_update_at ) {
			return 0;
		}
		return 1;
	}

	public function query( string $query ): int|false {
		$this->queries[] = $query;
		if ( '' !== $this->fail_query_contains && str_contains( $query, $this->fail_query_contains ) ) {
			$this->last_error = 'injected query failure';
			return false;
		}
		return 1;
	}

	public function get_row( string $query ): ?object {
		++$this->get_row_calls;
		if ( $this->get_row_calls === $this->fail_get_row_at ) {
			$this->last_error = 'injected read failure';
			return null;
		}
		$this->last_error = '';
		return array_shift( $this->rows );
	}
}
