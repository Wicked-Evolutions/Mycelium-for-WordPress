<?php
/**
 * OAuth endpoint and bearer-auth boundaries preserve storage failures.
 *
 * @package WickedEvolutions\McpAdapter\Tests\Unit\Auth\OAuth
 */

declare( strict_types=1 );

namespace WickedEvolutions\McpAdapter\Tests\Unit\Auth\OAuth;

use PHPUnit\Framework\TestCase;
use WickedEvolutions\McpAdapter\Auth\OAuth\AuthorizationServer;
use WickedEvolutions\McpAdapter\Auth\OAuth\Endpoints\TokenEndpoint;
use WickedEvolutions\McpAdapter\Tests\TokenResponseSentinel;

if ( ! defined( 'REST_REQUEST' ) ) {
	define( 'REST_REQUEST', true );
}

final class OAuthBoundaryStorageFailureTest extends TestCase {

	private object $original_wpdb;

	protected function setUp(): void {
		$this->original_wpdb = $GLOBALS['wpdb'];
		$GLOBALS['wp_test_filters'] = array();
	}

	protected function tearDown(): void {
		$GLOBALS['wpdb'] = $this->original_wpdb;
		$GLOBALS['wp_test_filters'] = array();
		unset( $_SERVER['REQUEST_URI'], $_SERVER['HTTP_AUTHORIZATION'] );
	}

	public function test_token_endpoint_client_lookup_fault_is_server_error(): void {
		$GLOBALS['wpdb'] = $this->failing_read_wpdb( 1 );
		$request = $this->request( [
			'grant_type'  => 'refresh_token',
			'client_id'   => 'client-1',
			'refresh_token' => 'refresh-token',
		] );

		$this->assert_server_error( static fn() => TokenEndpoint::handle_post( $request ) );
	}

	public function test_token_endpoint_code_consume_fault_is_server_error(): void {
		$GLOBALS['wpdb'] = $this->failing_read_wpdb( 2 );
		$request = $this->request( [
			'grant_type'   => 'authorization_code',
			'client_id'    => 'client-1',
			'code'         => 'code',
			'redirect_uri' => 'https://client.example/cb',
			'code_verifier'=> str_repeat( 'v', 43 ),
		] );

		$this->assert_server_error( static fn() => TokenEndpoint::handle_post( $request ) );
	}

	public function test_token_endpoint_rotation_lookup_fault_is_server_error(): void {
		$GLOBALS['wpdb'] = $this->failing_read_wpdb( 2 );
		$request = $this->request( [
			'grant_type'    => 'refresh_token',
			'client_id'     => 'client-1',
			'refresh_token' => 'refresh-token',
		] );

		$this->assert_server_error( static fn() => TokenEndpoint::handle_post( $request ) );
	}

	public function test_bearer_lookup_fault_uses_rest_authentication_503_path(): void {
		$GLOBALS['wpdb'] = $this->failing_read_wpdb( 1 );
		$_SERVER['REQUEST_URI'] = '/wp-json/mcp/abilities-mcp-adapter-default-server';
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer access-token';

		$this->assertFalse( AuthorizationServer::authenticate_bearer( false ) );
		$error = AuthorizationServer::rest_authentication_error( null );

		$this->assertInstanceOf( \WP_Error::class, $error );
		$this->assertSame( 'oauth_authentication_unavailable', $error->get_error_code() );
		$this->assertSame( 503, $error->get_error_data()['status'] );
		$this->assertNull( AuthorizationServer::rest_authentication_error( null ), 'The stored error is request-local and one-shot.' );
		$this->assertArrayNotHasKey( 'rest_post_dispatch', $GLOBALS['wp_test_filters'], 'A storage outage must not schedule invalid_token.' );
	}

	public function test_bearer_storage_503_takes_precedence_over_an_existing_auth_error(): void {
		$GLOBALS['wpdb'] = $this->failing_read_wpdb( 1 );
		$_SERVER['REQUEST_URI'] = '/wp-json/mcp/abilities-mcp-adapter-default-server';
		$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer access-token';
		AuthorizationServer::authenticate_bearer( false );

		$error = AuthorizationServer::rest_authentication_error(
			new \WP_Error( 'cookie_error', 'Cookie authentication failed.', [ 'status' => 403 ] )
		);

		$this->assertSame( 'oauth_authentication_unavailable', $error->get_error_code() );
		$this->assertSame( 503, $error->get_error_data()['status'] );
	}

	private function request( array $params ): \WP_REST_Request {
		$request = new \WP_REST_Request();
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		return $request;
	}

	private function assert_server_error( callable $callback ): void {
		try {
			$callback();
			$this->fail( 'Expected TokenResponseSentinel.' );
		} catch ( TokenResponseSentinel $e ) {
			$this->assertSame( 500, $e->status );
			$this->assertSame( 'server_error', $e->body['error'] );
		}
	}

	private function failing_read_wpdb( int $failure_call ): object {
		return new class( $failure_call ) {
			public string $prefix = 'wp_';
			public string $last_error = '';
			private int $calls = 0;
			public function __construct( private int $failure_call ) {}
			public function prepare( $query, ...$args ) { return (string) $query; }
			public function get_row( $query ) {
				++$this->calls;
				if ( $this->calls === $this->failure_call ) {
					$this->last_error = 'injected read failure';
					return null;
				}
				$this->last_error = '';
				return (object) [ 'client_id' => 'client-1', 'revoked_at' => null ];
			}
		};
	}
}
