<?php
/**
 * Atomic site-cap enforcement for OAuth dynamic client registration.
 *
 * @package WickedEvolutions\McpAdapter\Tests\Unit\Auth\OAuth
 */

declare( strict_types=1 );

namespace WickedEvolutions\McpAdapter\Tests\Unit\Auth\OAuth;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WickedEvolutions\McpAdapter\Auth\OAuth\ClientRegistry;
use WickedEvolutions\McpAdapter\Auth\OAuth\OAuthStorageException;

final class ClientRegistrySiteCapTest extends TestCase {
	private object $original_wpdb;

	protected function setUp(): void {
		$this->original_wpdb = $GLOBALS['wpdb'];
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->original_wpdb;
	}

	public function test_count_and_insert_are_serialized_under_one_site_lock(): void {
		$db = $this->registry_wpdb( 999 );
		$GLOBALS['wpdb'] = $db;

		$client_id = ClientRegistry::register_with_site_cap(
			'Bridge',
			array( 'http://127.0.0.1/cb' ),
			'abilities:read',
			'bridge',
			'1.0',
			'127.0.0.1'
		);

		$this->assertMatchesRegularExpression(
			'/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
			(string) $client_id
		);
		$this->assertSame( array( 'acquire', 'count', 'insert', 'release' ), $db->events );
		$this->assertSame( 1, $db->insert_count );
	}

	public function test_registration_at_site_cap_returns_null_without_inserting(): void {
		$db = $this->registry_wpdb( 1000 );
		$GLOBALS['wpdb'] = $db;

		$result = ClientRegistry::register_with_site_cap(
			'Bridge',
			array( 'http://127.0.0.1/cb' ),
			'abilities:read',
			'bridge',
			'1.0',
			'127.0.0.1'
		);

		$this->assertNull( $result );
		$this->assertSame( array( 'acquire', 'count', 'release' ), $db->events );
		$this->assertSame( 0, $db->insert_count );
	}

	public function test_two_requests_competing_for_final_slot_only_insert_once(): void {
		$db = $this->registry_wpdb( 999 );
		$GLOBALS['wpdb'] = $db;
		$arguments = array(
			'Bridge',
			array( 'http://127.0.0.1/cb' ),
			'abilities:read',
			'bridge',
			'1.0',
			'127.0.0.1',
		);

		$first  = ClientRegistry::register_with_site_cap( ...$arguments );
		$second = ClientRegistry::register_with_site_cap( ...$arguments );

		$this->assertNotNull( $first );
		$this->assertNull( $second );
		$this->assertSame( 1, $db->insert_count );
		$this->assertSame(
			array( 'acquire', 'count', 'insert', 'release', 'acquire', 'count', 'release' ),
			$db->events
		);
	}

	#[DataProvider( 'storage_failure_provider' )]
	public function test_storage_failures_are_typed_and_release_the_lock_when_acquired(
		string $failure,
		string $expected_operation,
		array $expected_events,
		int $expected_active_count
	): void {
		$db = $this->registry_wpdb( 999, $failure );
		$GLOBALS['wpdb'] = $db;

		try {
			ClientRegistry::register_with_site_cap(
				'Bridge',
				array( 'http://127.0.0.1/cb' ),
				'abilities:read',
				'bridge',
				'1.0',
				'127.0.0.1'
			);
			$this->fail( 'Expected OAuthStorageException.' );
		} catch ( OAuthStorageException $e ) {
			$this->assertSame( $expected_operation, $e->operation );
		}

		$this->assertSame( $expected_events, $db->events );
		$this->assertSame( $expected_active_count, $db->active_count );
		if ( in_array( 'delete', $expected_events, true ) ) {
			$this->assertSame( $db->inserted_client_id, $db->deleted_client_id );
		}
	}

	public static function storage_failure_provider(): array {
		return array(
			'lock acquisition' => array(
				'acquire',
				'client_register_cap_lock_acquire',
				array( 'acquire' ),
				999,
			),
			'count'            => array(
				'count',
				'client_register_cap_count',
				array( 'acquire', 'count', 'release' ),
				999,
			),
			'insert'           => array(
				'insert',
				'client_register',
				array( 'acquire', 'count', 'insert', 'release' ),
				999,
			),
			'lock release'     => array(
				'release',
				'client_register_cap_lock_release',
				array( 'acquire', 'count', 'insert', 'release', 'delete' ),
				999,
			),
			'lock release after row already disappeared' => array(
				'compensation_absent',
				'client_register_cap_lock_release',
				array( 'acquire', 'count', 'insert', 'release', 'delete' ),
				999,
			),
		);
	}

	public function test_failed_compensation_returns_the_still_active_client_id(): void {
		$db = $this->registry_wpdb( 999, 'compensation' );
		$GLOBALS['wpdb'] = $db;

		$client_id = ClientRegistry::register_with_site_cap(
			'Bridge',
			array( 'http://127.0.0.1/cb' ),
			'abilities:read',
			'bridge',
			'1.0',
			'127.0.0.1'
		);

		$this->assertSame( $db->inserted_client_id, $client_id );
		$this->assertSame( 1000, $db->active_count );
		$this->assertSame( array( 'acquire', 'count', 'insert', 'release', 'delete' ), $db->events );
	}

	private function registry_wpdb( int $active_count, string $failure = '' ): object {
		return new class( $active_count, $failure ) {
			public string $prefix = 'wp_';
			public string $last_error = 'injected failure';
			public array $events = array();
			public int $insert_count = 0;
			public int $delete_count = 0;
			public int $active_count;
			public string $inserted_client_id = '';
			public string $deleted_client_id = '';
			private string $failure;

			public function __construct( int $active_count, string $failure ) {
				$this->active_count = $active_count;
				$this->failure      = $failure;
			}

			public function prepare( $query, ...$args ) {
				return (string) $query;
			}

			public function get_var( $query ) {
				$query = (string) $query;
				if ( str_contains( $query, 'GET_LOCK' ) ) {
					$this->events[] = 'acquire';
					return 'acquire' === $this->failure ? '0' : '1';
				}
				if ( str_contains( $query, 'RELEASE_LOCK' ) ) {
					$this->events[] = 'release';
					return in_array( $this->failure, array( 'release', 'compensation', 'compensation_absent' ), true ) ? '0' : '1';
				}
				$this->events[] = 'count';
				return 'count' === $this->failure ? null : (string) $this->active_count;
			}

			public function insert( $table, $data, $format = null ) {
				$this->events[] = 'insert';
				++$this->insert_count;
				$this->inserted_client_id = (string) $data['client_id'];
				if ( 'insert' === $this->failure ) {
					return false;
				}
				++$this->active_count;
				return 1;
			}

			public function delete( $table, $where, $where_format = null ) {
				$this->events[] = 'delete';
				++$this->delete_count;
				$this->deleted_client_id = (string) $where['client_id'];
					if ( 'compensation' === $this->failure ) {
						return false;
					}
					--$this->active_count;
					if ( 'compensation_absent' === $this->failure ) {
						return 0;
					}
					return 1;
			}
		};
	}
}
