<?php
/**
 * Initialization must advertise only implemented server capabilities.
 *
 * @package WickedEvolutions\McpAdapter\Tests\Unit\Handlers\Initialize
 */

declare( strict_types=1 );

namespace WickedEvolutions\McpAdapter\Tests\Unit\Handlers\Initialize;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WickedEvolutions\McpAdapter\Core\McpServer;
use WickedEvolutions\McpAdapter\Handlers\Initialize\InitializeHandler;

final class InitializeCapabilitiesTest extends TestCase {
	#[DataProvider( 'legal_request_id_provider' )]
	public function test_accepts_every_legal_json_rpc_request_id_type( string|int|float|null $request_id ): void {
		$server = new class extends McpServer {
			public function __construct() {}
			public function get_server_name(): string { return 'Test'; }
			public function get_server_version(): string { return '1.0.0'; }
			public function get_server_description(): string { return 'Test server'; }
		};

		$result = ( new InitializeHandler( $server ) )->handle(
			array( 'protocolVersion' => '2025-11-25' ),
			$request_id
		);

		$this->assertSame( '2025-11-25', $result['protocolVersion'] );
	}

	public static function legal_request_id_provider(): array {
		return array(
			'string'          => array( 'init-1' ),
			'integer'         => array( 42 ),
			'floating number' => array( 42.5 ),
			'null'            => array( null ),
		);
	}

	public function test_only_implemented_capabilities_are_advertised(): void {
		$server = new class extends McpServer {
			public function __construct() {}
			public function get_server_name(): string { return 'Test'; }
			public function get_server_version(): string { return '1.0.0'; }
			public function get_server_description(): string { return 'Test server'; }
		};

		$result = ( new InitializeHandler( $server ) )->handle( array( 'protocolVersion' => '2025-06-18' ), 1 );
		$capabilities = (array) $result['capabilities'];

		$this->assertSame( array( 'tools', 'resources', 'prompts' ), array_keys( $capabilities ) );
		$this->assertArrayNotHasKey( 'logging', $capabilities );
		$this->assertArrayNotHasKey( 'completions', $capabilities );
	}
}
