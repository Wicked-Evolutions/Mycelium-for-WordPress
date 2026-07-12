<?php
/**
 * JSON-RPC request ID contracts for system handlers.
 *
 * @package WickedEvolutions\McpAdapter\Tests\Unit\Handlers\System
 */

declare( strict_types=1 );

namespace WickedEvolutions\McpAdapter\Tests\Unit\Handlers\System;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WickedEvolutions\McpAdapter\Handlers\System\SystemHandler;
use WickedEvolutions\McpAdapter\Infrastructure\ErrorHandling\McpErrorFactory;

final class SystemHandlerRequestIdTest extends TestCase {

	#[DataProvider( 'legal_request_id_provider' )]
	public function test_system_handlers_accept_every_legal_json_rpc_request_id_type( string|int|float|null $request_id ): void {
		$handler = new SystemHandler();

		$this->assertSame( array(), $handler->ping( $request_id ) );
		$this->assertSame( array(), $handler->set_logging_level( array( 'level' => 'info' ), $request_id ) );
		$this->assertSame( array(), $handler->complete( $request_id ) );
		$this->assertSame( array( 'roots' => array() ), $handler->list_roots( $request_id ) );
		$this->assertSame(
			McpErrorFactory::METHOD_NOT_FOUND,
			$handler->method_not_found( array( 'method' => 'unknown/method' ), $request_id )['error']['code']
		);
	}

	#[DataProvider( 'legal_request_id_provider' )]
	public function test_set_logging_level_error_accepts_every_legal_json_rpc_request_id_type( string|int|float|null $request_id ): void {
		$result = ( new SystemHandler() )->set_logging_level( array(), $request_id );

		$this->assertSame( McpErrorFactory::INVALID_PARAMS, $result['error']['code'] );
		$this->assertSame( 'Missing required parameter: level', $result['error']['message'] );
	}

	public static function legal_request_id_provider(): array {
		return array(
			'string'          => array( 'system-request' ),
			'integer'         => array( 42 ),
			'floating number' => array( 42.5 ),
			'null'            => array( null ),
		);
	}
}
