<?php
/**
 * Unit tests for the connection-owned chat-session lock.
 *
 * @package WickedEvolutions\Mycelium\Tests\Unit
 */

use PHPUnit\Framework\TestCase;
use WickedEvolutions\Mycelium\Loop\Chat\ChatSessionLease;

class ChatSessionLeaseTest extends TestCase {

	protected function setUp(): void {
		$GLOBALS['wpdb'] = $this->lock_wpdb();
		$this->reset_process_locks();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		$this->reset_process_locks();
	}

	public function test_connection_owned_lock_rejects_a_concurrent_request_without_expiry() {
		$owner = new ChatSessionLease();
		$lock  = $owner->acquire( 70 );
		$this->assertIsArray( $lock );
		$this->assertArrayNotHasKey( 'expires_at', $lock );

		// Simulate another PHP process: its local map is empty, while the database
		// connection used by the first request still owns the named lock.
		$this->reset_process_locks();
		$GLOBALS['wpdb']->connection_id = 102;
		$result = ( new ChatSessionLease() )->acquire( 70 );

		$this->assertTrue( is_wp_error( $result ) );
		$this->assertSame( 'mycelium_chat_session_busy', $result->get_error_code() );
	}

	public function test_verified_release_permits_later_work() {
		$guard = new ChatSessionLease();
		$lock  = $guard->acquire( 71 );

		$this->assertTrue( $guard->release( $lock ) );
		$this->assertIsArray( $guard->acquire( 71 ) );
	}

	public function test_fluent_thread_scope_serializes_all_session_generations() {
		$guard = new ChatSessionLease();
		$generation_a = $guard->acquire_fluent_thread( 77 );
		$this->assertIsArray( $generation_a );
		$this->assertSame( 'mycelium_chat_session_busy', $guard->acquire_fluent_thread( 77 )->get_error_code() );
		$this->assertIsArray( $guard->acquire_fluent_thread( 78 ), 'A different native thread has an independent lane.' );
		$this->assertIsArray( $guard->acquire( 77 ), 'Document IDs and Fluent thread IDs use distinct lock namespaces.' );
	}

	public function test_lock_identity_is_namespaced_by_wordpress_table_prefix() {
		$guard = new ChatSessionLease();
		$first = $guard->acquire( 71 );
		$this->assertTrue( $guard->release( $first ) );

		$GLOBALS['wpdb']->prefix = 'wp_2_';
		$second = $guard->acquire( 71 );

		$this->assertNotSame( $first['key'], $second['key'] );
	}

	public function test_unverifiable_acquisition_returns_a_typed_storage_error() {
		$GLOBALS['wpdb']->fail_acquire = true;

		$result = ( new ChatSessionLease() )->acquire( 72 );

		$this->assertTrue( is_wp_error( $result ) );
		$this->assertSame( 'mycelium_chat_lease_storage_error', $result->get_error_code() );
		$this->assertSame( 503, $result->get_error_data()['status'] );
	}

	public function test_release_failure_is_explicit_and_keeps_the_process_fail_closed() {
		$guard = new ChatSessionLease();
		$lock  = $guard->acquire( 73 );
		$GLOBALS['wpdb']->fail_release = true;

		$result = $guard->release( $lock );

		$this->assertTrue( is_wp_error( $result ) );
		$this->assertSame( 'mycelium_chat_lease_release_error', $result->get_error_code() );
		$this->assertTrue( $result->get_error_data()['operation_may_have_completed'] );
		$this->assertSame( 'mycelium_chat_session_busy', $guard->acquire( 73 )->get_error_code() );
	}

	private function lock_wpdb() {
		return new class {
			public $prefix = 'wp_';
			public $fail_acquire = false;
			public $fail_release = false;
			public $connection_id = 101;
			private $locks = array();

			public function prepare( $query, ...$args ) {
				$offset = 0;
				return preg_replace_callback( '/%[ds]/', static function ( $match ) use ( &$offset, $args ) {
					$value = $args[ $offset++ ] ?? '';
					return '%d' === $match[0]
						? (string) (int) $value
						: "'" . str_replace( "'", "''", (string) $value ) . "'";
				}, $query );
			}

			public function get_var( $query ) {
				if ( false !== strpos( $query, 'CASE WHEN CONNECTION_ID()' ) ) {
					preg_match( "/IS_USED_LOCK\('([^']+)'\)/", $query, $match );
					$key = (string) ( $match[1] ?? '' );
					return isset( $this->locks[ $key ] ) && $this->locks[ $key ] === $this->connection_id ? '1' : '0';
				}
				if ( 'SELECT CONNECTION_ID()' === trim( $query ) ) {
					return (string) $this->connection_id;
				}
				preg_match( "/(?:GET|RELEASE)_LOCK\('([^']+)'/", $query, $match );
				$key = (string) ( $match[1] ?? '' );
				if ( false !== strpos( $query, 'GET_LOCK' ) ) {
					if ( $this->fail_acquire ) {
						return null;
					}
					if ( isset( $this->locks[ $key ] ) ) {
						return '0';
					}
					$this->locks[ $key ] = $this->connection_id;
					return '1';
				}
				if ( $this->fail_release || ! isset( $this->locks[ $key ] ) || $this->locks[ $key ] !== $this->connection_id ) {
					return null;
				}
				unset( $this->locks[ $key ] );
				return '1';
			}
		};
	}

	private function reset_process_locks() {
		$held = new ReflectionProperty( ChatSessionLease::class, 'held' );
		$held->setValue( null, array() );
	}
}
