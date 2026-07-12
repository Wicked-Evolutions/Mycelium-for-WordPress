<?php
/**
 * Session advisory-lock regressions.
 *
 * @package WickedEvolutions\McpAdapter\Tests\Unit\Transport\Infrastructure
 */

declare( strict_types=1 );

namespace WickedEvolutions\McpAdapter\Tests\Unit\Transport\Infrastructure;

use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use WickedEvolutions\McpAdapter\Transport\Infrastructure\SessionManager;

final class SessionManagerLockTest extends TestCase {

	/** @var mixed */
	private $original_wpdb;

	protected function setUp(): void {
		$this->original_wpdb = $GLOBALS['wpdb'] ?? null;
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->original_wpdb;
	}

	public function test_acquires_and_releases_lock_without_accessing_protected_dbh(): void {
		$wpdb = new class {
			protected object $dbh;
			public array $queries = array();

			public function __construct() {
				$this->dbh = new \stdClass();
			}

			public function prepare( $query, ...$args ): string {
				return vsprintf( str_replace( array( '%s', '%d' ), array( "'%s'", '%d' ), $query ), $args );
			}

			public function get_var( $query ) {
				$this->queries[] = $query;
				return str_contains( $query, 'GET_LOCK' ) ? '1' : '1';
			}
		};
		$GLOBALS['wpdb'] = $wpdb;

		$this->assertTrue( $this->invoke_lock_method( 'acquire_lock', 42 ) );
		$this->invoke_lock_method( 'release_lock', 42 );

		$this->assertCount( 2, $wpdb->queries );
		$this->assertStringContainsString( 'GET_LOCK', $wpdb->queries[0] );
		$this->assertStringContainsString( 'RELEASE_LOCK', $wpdb->queries[1] );
	}

	public function test_lock_acquisition_fails_closed_when_prepare_fails(): void {
		$GLOBALS['wpdb'] = new class {
			protected object $dbh;
			public int $get_var_calls = 0;

			public function __construct() {
				$this->dbh = new \stdClass();
			}

			public function prepare( $query, ...$args ) {
				return false;
			}

			public function get_var( $query ) {
				++$this->get_var_calls;
				return '1';
			}
		};

		$this->assertFalse( $this->invoke_lock_method( 'acquire_lock', 42 ) );
		$this->assertSame( 0, $GLOBALS['wpdb']->get_var_calls );
	}

	public function test_lock_acquisition_fails_closed_on_database_failure_return(): void {
		$GLOBALS['wpdb'] = new class {
			protected object $dbh;

			public function __construct() {
				$this->dbh = new \stdClass();
			}

			public function prepare( $query, ...$args ): string {
				return $query;
			}

			public function get_var( $query ) {
				return null;
			}
		};

		$this->assertFalse( $this->invoke_lock_method( 'acquire_lock', 42 ) );
	}

	private function invoke_lock_method( string $method, int $user_id ) {
		$reflection = new ReflectionMethod( SessionManager::class, $method );

		return $reflection->invoke( null, $user_id );
	}
}
