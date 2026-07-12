<?php
/**
 * MCP Streamable HTTP session interoperability regressions.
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

final class HttpSessionContractTest extends TestCase {
	private ?object $original_wpdb = null;

	protected function setUp(): void {
		$this->original_wpdb            = isset( $GLOBALS['wpdb'] ) && is_object( $GLOBALS['wpdb'] ) ? $GLOBALS['wpdb'] : null;
		$GLOBALS['wp_test_current_user'] = 7;
		$GLOBALS['wp_test_users'][7]      = array( 'ID' => 7 );
		$GLOBALS['wp_test_user_meta']    = array();
		$GLOBALS['wpdb'] = new class {
			public function prepare( $query, ...$args ): string {
				return vsprintf( str_replace( array( '%s', '%d' ), array( "'%s'", '%d' ), $query ), $args );
			}
			public function get_var( $query ) { return '1'; }
		};
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wp_test_current_user'], $GLOBALS['wp_test_users'][7], $GLOBALS['wp_test_user_meta'], $GLOBALS['wp_test_update_user_meta_result'] );
		if ( null !== $this->original_wpdb ) {
			$GLOBALS['wpdb'] = $this->original_wpdb;
		} else {
			unset( $GLOBALS['wpdb'] );
		}
	}

	public function test_standard_client_needs_only_mcp_session_id(): void {
		$session = SessionManager::create_session( 7 );
		$this->assertIsArray( $session );

		$request = new \WP_REST_Request();
		$request->set_method( 'POST' );
		$request->set_header( 'Mcp-Session-Id', $session['session_id'] );

		$this->assertTrue( HttpSessionValidator::validate_session( new HttpRequestContext( $request ) ) );
	}

	public function test_supplied_extension_token_is_still_verified(): void {
		$session = SessionManager::create_session( 7 );
		$request = new \WP_REST_Request();
		$request->set_method( 'POST' );
		$request->set_header( 'Mcp-Session-Id', $session['session_id'] );
		$request->set_header( 'Mcp-Session-Token', 'wrong-token' );

		$result = HttpSessionValidator::validate_session( new HttpRequestContext( $request ) );
		$this->assertSame( McpErrorFactory::UNAUTHORIZED, $result['error']['code'] );
	}

	public function test_invalid_session_maps_to_http_not_found(): void {
		$request = new \WP_REST_Request();
		$request->set_method( 'POST' );
		$request->set_header( 'Mcp-Session-Id', 'expired-session' );

		$result = HttpSessionValidator::validate_session( new HttpRequestContext( $request ) );
		$this->assertSame( McpErrorFactory::RESOURCE_NOT_FOUND, $result['error']['code'] );
		$this->assertSame( 404, McpErrorFactory::get_http_status_for_error( $result ) );
	}

	public function test_session_creation_fails_when_user_meta_write_fails(): void {
		$GLOBALS['wp_test_update_user_meta_result'] = false;

		$this->assertFalse( SessionManager::create_session( 7 ) );
	}
}
