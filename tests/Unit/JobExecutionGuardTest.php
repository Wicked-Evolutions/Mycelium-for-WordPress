<?php
/**
 * Unit tests for the scheduled-job execution lease.
 *
 * @package WickedEvolutions\Mycelium\Tests\Unit
 */

use PHPUnit\Framework\TestCase;
use WickedEvolutions\Mycelium\Loop\Jobs\JobExecutionGuard;

if ( ! function_exists( 'maybe_serialize' ) ) {
	function maybe_serialize( $value ) {
		return is_array( $value ) || is_object( $value ) ? serialize( $value ) : $value;
	}
}

if ( ! function_exists( 'wp_cache_delete' ) ) {
	function wp_cache_delete( $key, $group = '' ) {
		$GLOBALS['_job_guard_cache_deletes'][] = array( $key, $group );
		return true;
	}
}

class JobExecutionGuardTest extends TestCase {

	protected function setUp(): void {
		global $_wp_options_store;
		$_wp_options_store                    = array();
		$GLOBALS['_job_guard_cache_deletes'] = array();
		unset( $GLOBALS['wpdb'] );
		$this->reset_process_locks();
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		$this->reset_process_locks();
	}

	public function test_expired_owner_cannot_delete_a_successor_lease_interleaved_before_delete() {
		global $_wp_options_store;

		$guard   = new JobExecutionGuard();
		$job     = array( 'id' => 41 );
		$lease_a = $guard->acquire( $job );
		$this->assertIsArray( $lease_a );

		$key                   = $lease_a['key'];
		$lease_a['expires_at'] = time() - 1;
		$_wp_options_store[ $key ] = $lease_a;
		$lease_b = array(
			'key'        => $key,
			'token'      => str_repeat( 'b', 64 ),
			'expires_at' => time() + 3600,
		);

		$GLOBALS['wpdb'] = $this->options_wpdb(
			static function () use ( &$lease_b, &$key, &$_wp_options_store ) {
				// B replaces expired A immediately before A's qualified delete is evaluated.
				$_wp_options_store[ $key ] = $lease_b;
			}
		);

		$guard->release( $lease_a );

		$this->assertSame( $lease_b, $_wp_options_store[ $key ], 'A must not remove B\'s replacement lease.' );
		$this->assertSame( maybe_serialize( $lease_a ), $GLOBALS['wpdb']->delete_calls[0]['where']['option_value'] );
		$this->assertSame( array(), $GLOBALS['_job_guard_cache_deletes'], 'A value mismatch did not delete or invalidate B.' );
	}

	public function test_owner_release_deletes_the_exact_lease_and_clears_process_local_state() {
		global $_wp_options_store;

		$guard            = new JobExecutionGuard();
		$GLOBALS['wpdb'] = $this->options_wpdb();
		$job              = array( 'id' => 42 );
		$lease            = $guard->acquire( $job );
		$this->assertIsArray( $lease );

		$guard->release( $lease );

		$this->assertArrayNotHasKey( $lease['key'], $_wp_options_store );
		$this->assertSame(
			array( array( $lease['key'], 'options' ) ),
			$GLOBALS['_job_guard_cache_deletes']
		);

		$next = $guard->acquire( $job );
		$this->assertIsArray( $next, 'Reacquisition proves the process-local owner was cleared.' );
		$this->assertNotSame( $lease['token'], $next['token'] );
		$guard->release( $next );
	}

	public function test_release_without_atomic_database_support_leaves_the_persistent_lease_untouched() {
		global $_wp_options_store;

		$guard = new JobExecutionGuard();
		$job   = array( 'id' => 43 );
		$lease = $guard->acquire( $job );
		$this->assertIsArray( $lease );

		$guard->release( $lease );

		$this->assertSame( $lease, $_wp_options_store[ $lease['key'] ], 'Degraded release must fail closed.' );
		unset( $_wp_options_store[ $lease['key'] ] );
		$this->assertIsArray( $guard->acquire( $job ), 'Process-local ownership is still released.' );
	}

	private function options_wpdb( $before_delete = null ) {
		return new class( $before_delete ) {
			public $options = 'wp_options';
			public $delete_calls = array();
			private $before_delete;

			public function __construct( $before_delete ) {
				$this->before_delete = $before_delete;
			}

			public function delete( $table, $where, $where_format = null ) {
				global $_wp_options_store;
				$this->delete_calls[] = array(
					'table'        => $table,
					'where'        => $where,
					'where_format' => $where_format,
				);
				if ( is_callable( $this->before_delete ) ) {
					call_user_func( $this->before_delete );
				}

				$key = (string) ( $where['option_name'] ?? '' );
				if ( ! array_key_exists( $key, $_wp_options_store )
					|| maybe_serialize( $_wp_options_store[ $key ] ) !== ( $where['option_value'] ?? null ) ) {
					return 0;
				}

				unset( $_wp_options_store[ $key ] );
				return 1;
			}
		};
	}

	private function reset_process_locks() {
		$held = new ReflectionProperty( JobExecutionGuard::class, 'held' );
		$held->setValue( null, array() );
	}
}
