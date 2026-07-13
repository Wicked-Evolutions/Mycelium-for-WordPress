<?php
/**
 * Tests for CounterStore.
 *
 * @package WickedEvolutions\McpAdapter\Tests
 */

namespace WickedEvolutions\McpAdapter\Tests\Unit\RateLimit;

use WickedEvolutions\McpAdapter\RateLimit\CounterStore;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

class CounterStoreTest extends TestCase {
	private bool $had_original_wpdb;
	private $original_wpdb;

	protected function set_up(): void {
		parent::set_up();
		$this->had_original_wpdb = array_key_exists( 'wpdb', $GLOBALS );
		$this->original_wpdb     = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wp_test_transients']      = array();
		$GLOBALS['wp_test_object_cache']    = array();
		$GLOBALS['wp_test_using_ext_cache'] = false;
		$GLOBALS['wpdb']                    = $this->locking_database();
		unset(
			$GLOBALS['wp_test_set_transient_result'],
			$GLOBALS['wp_test_cache_add_result'],
			$GLOBALS['wp_test_cache_incr_result']
		);
	}

	protected function tear_down(): void {
		unset(
			$GLOBALS['wp_test_set_transient_result'],
			$GLOBALS['wp_test_cache_add_result'],
			$GLOBALS['wp_test_cache_incr_result']
		);
		if ( $this->had_original_wpdb ) {
			$GLOBALS['wpdb'] = $this->original_wpdb;
		} else {
			unset( $GLOBALS['wpdb'] );
		}
		parent::tear_down();
	}

	public function test_transient_backend_increments(): void {
		$store = new CounterStore( CounterStore::BACKEND_TRANSIENT );
		$this->assertSame( CounterStore::BACKEND_TRANSIENT, $store->backend() );
		$this->assertSame( 1, $store->increment( 'k', 120 ) );
		$this->assertSame( 2, $store->increment( 'k', 120 ) );
		$this->assertSame( 2, $store->get( 'k' ) );
	}

	public function test_object_cache_backend_used_when_external_cache_present(): void {
		wp_using_ext_object_cache( true );
		$store = new CounterStore();
		$this->assertSame( CounterStore::BACKEND_OBJECT_CACHE, $store->backend() );
		$this->assertSame( 1, $store->increment( 'k', 120 ) );
		$this->assertSame( 2, $store->increment( 'k', 120 ) );
		$this->assertSame( 2, $store->get( 'k' ) );
	}

	public function test_object_cache_falls_back_when_no_external_cache(): void {
		$store = new CounterStore();
		$this->assertSame( CounterStore::BACKEND_TRANSIENT, $store->backend() );
	}

	public function test_transient_backend_serializes_increment_with_database_lock(): void {
		$GLOBALS['wpdb'] = new class {
			public array $queries = array();
			public function prepare( $query, ...$args ): string { return $query . ' ' . implode( ' ', $args ); }
			public function get_var( $query ) {
				$this->queries[] = $query;
				return '1';
			}
		};
		$store = new CounterStore( CounterStore::BACKEND_TRANSIENT );

		$this->assertSame( 1, $store->increment( 'locked-key', 120 ) );
		$this->assertCount( 2, $GLOBALS['wpdb']->queries );
		$this->assertStringContainsString( 'GET_LOCK', $GLOBALS['wpdb']->queries[0] );
		$this->assertStringContainsString( 'RELEASE_LOCK', $GLOBALS['wpdb']->queries[1] );
	}

	public function test_transient_backend_fails_closed_when_lock_is_unavailable(): void {
		$GLOBALS['wpdb'] = new class {
			public function prepare( $query, ...$args ): string { return $query; }
			public function get_var( $query ) { return '0'; }
		};
		$store = new CounterStore( CounterStore::BACKEND_TRANSIENT );

		$this->assertSame( PHP_INT_MAX, $store->increment( 'contended-key', 120 ) );
		$this->assertSame( 0, $store->get( 'contended-key' ) );
	}

	public function test_transient_backend_fails_closed_without_lock_api(): void {
		$GLOBALS['wpdb'] = new \stdClass();
		$store = new CounterStore( CounterStore::BACKEND_TRANSIENT );

		$this->assertSame( PHP_INT_MAX, $store->increment( 'unlocked-key', 120 ) );
		$this->assertSame( 0, $store->get( 'unlocked-key' ) );
	}

	public function test_transient_backend_fails_closed_when_write_fails(): void {
		$database = $this->locking_database();
		$GLOBALS['wpdb'] = $database;
		$GLOBALS['wp_test_set_transient_result'] = false;
		$store = new CounterStore( CounterStore::BACKEND_TRANSIENT );

		$this->assertSame( PHP_INT_MAX, $store->increment( 'failed-write', 120 ) );
		$this->assertSame( 0, $store->get( 'failed-write' ) );
		$this->assertStringContainsString( 'RELEASE_LOCK', $database->queries[1] );
	}

	public function test_release_uncertainty_preserves_the_persisted_counter_value(): void {
		$GLOBALS['wpdb'] = new class {
			public function prepare( $query, ...$args ): string { return (string) $query; }
			public function get_var( $query ) {
				return str_contains( (string) $query, 'RELEASE_LOCK' ) ? '0' : '1';
			}
		};
		$store = new CounterStore( CounterStore::BACKEND_TRANSIENT );

		// Unlike OAuth's dual-window admission decision, this method returns the
		// count already persisted while the lock was held. It cannot roll it back.
		$this->assertSame( 1, $store->increment( 'release-uncertain', 120 ) );
		$this->assertSame( 1, $store->get( 'release-uncertain' ) );
	}

	public function test_object_cache_backend_fails_closed_when_init_and_increment_fail(): void {
		$GLOBALS['wp_test_cache_add_result']  = false;
		$GLOBALS['wp_test_cache_incr_result'] = false;
		$store = new CounterStore( CounterStore::BACKEND_OBJECT_CACHE );

		$this->assertSame( PHP_INT_MAX, $store->increment( 'failed-cache', 120 ) );
		$this->assertSame( 0, $store->get( 'failed-cache' ) );
	}

	private function locking_database(): object {
		return new class {
			public array $queries = array();
			public function prepare( $query, ...$args ): string { return (string) $query; }
			public function get_var( $query ) {
				$this->queries[] = (string) $query;
				return '1';
			}
		};
	}
}
