<?php
/**
 * Streamable HTTP status and malformed-message regressions.
 *
 * @package WickedEvolutions\McpAdapter\Tests\Unit\Transport\Infrastructure
 */

declare( strict_types=1 );

namespace WickedEvolutions\McpAdapter\Tests\Unit\Transport\Infrastructure;

use PHPUnit\Framework\TestCase;
use ReflectionClass;
use WickedEvolutions\McpAdapter\Infrastructure\ErrorHandling\McpErrorFactory;
use WickedEvolutions\McpAdapter\Transport\Infrastructure\HttpRequestContext;
use WickedEvolutions\McpAdapter\Transport\Infrastructure\HttpRequestHandler;

final class HttpRequestProtocolTest extends TestCase {

	private function handler_without_transport(): HttpRequestHandler {
		return ( new ReflectionClass( HttpRequestHandler::class ) )->newInstanceWithoutConstructor();
	}

	private function post_context( $json_value ): HttpRequestContext {
		$request = new \WP_REST_Request();
		$request->set_method( 'POST' );
		$request->set_json_params( is_array( $json_value ) ? $json_value : array() );
		$request->set_body( (string) json_encode( $json_value ) );
		$context = new HttpRequestContext( $request );
		$context->body = $json_value;
		return $context;
	}

	public function test_notification_only_post_returns_empty_202(): void {
		$context = $this->post_context( array(
			'jsonrpc' => '2.0',
			'method'  => 'notifications/initialized',
		) );

		$response = $this->handler_without_transport()->handle_request( $context );

		$this->assertSame( 202, $response->get_status() );
		$this->assertNull( $response->get_data() );
	}

	public function test_scalar_json_body_returns_invalid_request_not_type_error(): void {
		$response = $this->handler_without_transport()->handle_request( $this->post_context( 'scalar' ) );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( McpErrorFactory::INVALID_REQUEST, $response->get_data()['error']['code'] );
	}

	public function test_unimplemented_get_stream_fails_fast_instead_of_holding_worker(): void {
		$request = new \WP_REST_Request();
		$request->set_method( 'GET' );
		$response = $this->handler_without_transport()->handle_request( new HttpRequestContext( $request ) );

		$this->assertSame( 405, $response->get_status() );
		$this->assertNull( $response->get_data() );
	}
}
