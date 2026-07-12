<?php
/**
 * Session lock and persistence failure regressions.
 *
 * @package WickedEvolutions\McpAdapter\Tests\Unit\Transport\Infrastructure
 */

declare( strict_types=1 );

namespace WickedEvolutions\McpAdapter\Tests\Unit\Transport\Infrastructure;

use PHPUnit\Framework\TestCase;
use WickedEvolutions\McpAdapter\Infrastructure\ErrorHandling\McpErrorFactory;
use WickedEvolutions\McpAdapter\Transport\Infrastructure\HttpRequestContext;
use WickedEvolutions\McpAdapter\Transport\Infrastructure\HttpSessionValidator;
use WickedEvolutions\McpAdapter\Transport\Infrastructure\SessionManager;

final class SessionManagerTest extends TestCase {

	private ?object $original_wpdb = null;

	protected function setUp(): void {
		parent::setUp();

		$this->original_wpdb                  = isset( $GLOBALS['wpdb'] ) && is_object( $GLOBALS['wpdb'] ) ? $GLOBALS['wpdb'] : null;
		$GLOBALS['wp_test_users']             = array( 7 => array( 'user_login' => 'session-user' ) );
		$GLOBALS['wp_test_user_meta']         = array();
		$GLOBALS['wp_test_current_user']      = 7;
		$GLOBALS['wp_test_transients']        = array();
		$GLOBALS['wp_test_filters']           = array();
		unset( $GLOBALS['wp_test_update_user_meta_result'], $GLOBALS['wp_test_delete_user_meta_result'] );
	}

	protected function tearDown(): void {
		if ( null !== $this->original_wpdb ) {
			$GLOBALS['wpdb'] = $this->original_wpdb;
		} else {
			unset( $GLOBALS['wpdb'] );
		}
		$GLOBALS['wp_test_users']     = array();
		$GLOBALS['wp_test_user_meta'] = array();
		unset(
			$GLOBALS['wp_test_current_user'],
			$GLOBALS['wp_test_update_user_meta_result'],
			$GLOBALS['wp_test_delete_user_meta_result']
		);

		parent::tearDown();
	}

	/**
	 * Build a wpdb-shaped object whose protected connection handle records any
	 * attempted external access while its public query methods remain callable.
	 *
	 * @param mixed $lock_result    GET_LOCK result.
	 * @param mixed $prepare_result False to simulate a prepare failure.
	 */
	private function install_lock_database( $lock_result = '1', $prepare_result = true ): object {
		$wpdb = new class( $lock_result, $prepare_result ) {
			protected object $dbh;

			public int $protected_accesses = 0;
			public array $queries = array();
			private $lock_result;
			private $prepare_result;

			public function __construct( $lock_result, $prepare_result ) {
				$this->dbh            = new \stdClass();
				$this->lock_result    = $lock_result;
				$this->prepare_result = $prepare_result;
			}

			public function __get( string $name ) {
				if ( 'dbh' === $name ) {
					++$this->protected_accesses;
					throw new \LogicException( 'Protected wpdb connection handle was accessed.' );
				}

				return null;
			}

			public function prepare( string $query, ...$args ) {
				if ( false === $this->prepare_result ) {
					return false;
				}

				return vsprintf( $query, $args );
			}

			public function get_var( string $query ) {
				$this->queries[] = $query;

				return str_contains( $query, 'GET_LOCK' ) ? $this->lock_result : '1';
			}
		};

		$GLOBALS['wpdb'] = $wpdb;

		return $wpdb;
	}

	private function store_session( string $session_id, int $last_activity ): void {
		$GLOBALS['wp_test_user_meta'][7]['mcp_adapter_sessions'] = array(
			$session_id => array(
				'created_at'     => $last_activity,
				'last_activity'  => $last_activity,
				'client_params'  => array(),
				'session_secret' => str_repeat( 'a', 64 ),
			),
		);
	}

	public function test_create_session_uses_public_wpdb_api_without_reading_protected_dbh(): void {
		$wpdb   = $this->install_lock_database();
		$result = SessionManager::create_session( 7, array( 'client' => 'regression' ) );

		$this->assertIsArray( $result );
		$this->assertSame( 0, $wpdb->protected_accesses );
		$this->assertCount( 2, $wpdb->queries );
		$this->assertStringContainsString( 'GET_LOCK', $wpdb->queries[0] );
		$this->assertStringContainsString( 'RELEASE_LOCK', $wpdb->queries[1] );
		$this->assertArrayHasKey( $result['session_id'], $GLOBALS['wp_test_user_meta'][7]['mcp_adapter_sessions'] );
	}

	public function test_create_session_fails_closed_without_public_wpdb_lock_api(): void {
		$GLOBALS['wpdb'] = new \stdClass();

		$this->assertFalse( SessionManager::create_session( 7 ) );
		$this->assertSame( array(), $GLOBALS['wp_test_user_meta'] );
		$this->assertSame( array(), $GLOBALS['wp_test_transients'] );
	}

	public function test_create_session_fails_closed_when_get_lock_fails(): void {
		$wpdb = $this->install_lock_database( null );

		$this->assertFalse( SessionManager::create_session( 7 ) );
		$this->assertCount( 1, $wpdb->queries, 'A lock that was not acquired must not be released.' );
		$this->assertSame( array(), $GLOBALS['wp_test_user_meta'] );
	}

	public function test_create_session_fails_closed_when_lock_query_prepare_fails(): void {
		$wpdb = $this->install_lock_database( '1', false );

		$this->assertFalse( SessionManager::create_session( 7 ) );
		$this->assertSame( array(), $wpdb->queries, 'A failed prepare must not reuse a previous wpdb result.' );
		$this->assertSame( array(), $GLOBALS['wp_test_user_meta'] );
	}

	public function test_create_session_returns_false_when_user_meta_write_fails(): void {
		$wpdb = $this->install_lock_database();
		$GLOBALS['wp_test_update_user_meta_result'] = false;

		$this->assertFalse( SessionManager::create_session( 7 ) );
		$this->assertCount( 2, $wpdb->queries, 'The acquired lock must be released after a write failure.' );
		$this->assertSame( array(), $GLOBALS['wp_test_user_meta'] );
	}

	public function test_validate_session_returns_false_when_activity_write_fails(): void {
		$this->install_lock_database();
		$this->store_session( 'session-1', time() - 10 );
		$GLOBALS['wp_test_update_user_meta_result'] = false;

		$this->assertFalse( SessionManager::validate_session( 7, 'session-1' ) );
	}

	public function test_delete_session_returns_false_when_user_meta_delete_fails(): void {
		$this->install_lock_database();
		$this->store_session( 'session-1', time() );
		$GLOBALS['wp_test_delete_user_meta_result'] = false;

		$this->assertFalse( SessionManager::delete_session( 7, 'session-1' ) );
		$this->assertArrayHasKey( 'session-1', $GLOBALS['wp_test_user_meta'][7]['mcp_adapter_sessions'] );
	}

	public function test_cleanup_returns_false_when_expired_session_delete_fails(): void {
		$this->install_lock_database();
		$this->store_session( 'expired-session', time() - DAY_IN_SECONDS - 1 );
		$GLOBALS['wp_test_delete_user_meta_result'] = false;

		$this->assertFalse( SessionManager::cleanup_expired_sessions( 7 ) );
	}

	public function test_http_termination_surfaces_session_delete_failure(): void {
		$this->install_lock_database();
		$this->store_session( 'session-1', time() );
		$GLOBALS['wp_test_delete_user_meta_result'] = false;

		$context             = ( new \ReflectionClass( HttpRequestContext::class ) )->newInstanceWithoutConstructor();
		$context->session_id = 'session-1';

		$result = HttpSessionValidator::terminate_session( $context );

		$this->assertSame( McpErrorFactory::INTERNAL_ERROR, $result['error']['code'] );
		$this->assertSame( 'Internal error: Failed to terminate session', $result['error']['message'] );
	}
}
