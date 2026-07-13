<?php
/**
 * #51 parity for every canonical and MCP wire meta-dispatch spelling.
 *
 * @package WickedEvolutions\McpAdapter\Tests
 */

declare( strict_types=1 );

namespace WickedEvolutions\McpAdapter\Tests\Unit\Security;

defined( 'ABSPATH' ) || define( 'ABSPATH', dirname( __DIR__, 4 ) . '/' );

use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use WickedEvolutions\McpAdapter\Abilities\MetaDispatchGuard;
use WickedEvolutions\McpAdapter\Handlers\Tools\ToolsHandler;
use WickedEvolutions\McpAdapter\Infrastructure\Redaction\ResponseRedactionGate;
use WickedEvolutions\Mycelium\Loop\ToolCall;
use WickedEvolutions\Mycelium\Loop\TurnEngine;

final class MetaDispatchInventoryParityTest extends TestCase {

	public function test_every_inventory_spelling_is_recursion_guarded_and_redaction_scoped(): void {
		$extract = new ReflectionMethod( ResponseRedactionGate::class, 'extract_ability_name' );

		foreach ( MetaDispatchGuard::inventory() as $canonical => $policy ) {
			foreach ( array( $canonical, $policy['wire'] ) as $spelling ) {
				$guard = MetaDispatchGuard::check_target( $spelling );
				$this->assertTrue( is_wp_error( $guard ), $spelling );
				$this->assertSame( 'nested_meta_dispatch', $guard->get_error_code(), $spelling );

				$params = array(
					'name'      => $spelling,
					'arguments' => array( 'ability_name' => 'content/list-posts' ),
				);
				$effective = $extract->invoke( null, 'tools/call', $params );
				if ( MetaDispatchGuard::KIND_SINGLE === $policy['kind'] ) {
					$this->assertSame( 'content/list-posts', $effective, $spelling );
				} else {
					$this->assertNull( $effective, $spelling );
				}
			}
		}
	}

	public function test_engine_expands_every_inventory_spelling_with_the_same_shape(): void {
		$method = new ReflectionMethod( TurnEngine::class, 'meta_dispatch_inner_calls' );
		$engine = new TurnEngine();

		foreach ( MetaDispatchGuard::inventory() as $canonical => $policy ) {
			$args = MetaDispatchGuard::KIND_BATCH === $policy['kind']
				? array( 'requests' => array( array( 'name' => 'content/list-posts', 'arguments' => array( 'page' => 2 ) ) ) )
				: array( 'ability_name' => 'content/list-posts', 'parameters' => array( 'page' => 2 ) );

			$canonical_calls = $method->invoke( $engine, new ToolCall( $canonical, $args, 'canonical' ) );
			$wire_calls      = $method->invoke( $engine, new ToolCall( $policy['wire'], $args, 'wire' ) );

			$this->assertCount( 1, $canonical_calls, $canonical );
			$this->assertCount( 1, $wire_calls, $policy['wire'] );
			$this->assertSame( $canonical_calls[0]->ability, $wire_calls[0]->ability );
			$this->assertSame( $canonical_calls[0]->args, $wire_calls[0]->args );
		}
	}

	public function test_tools_preflight_recognizes_both_spellings_without_stealing_other_dispatcher_contracts(): void {
		foreach ( MetaDispatchGuard::inventory() as $canonical => $policy ) {
			foreach ( array( $canonical, $policy['wire'] ) as $spelling ) {
				$result = MetaDispatchToolsProbe::check(
					$spelling,
					array( 'ability_name' => 'mcp-adapter/batch-execute' )
				);
				if ( 'mycelium/abilities-call' === $canonical ) {
					$this->assertTrue( is_wp_error( $result ), $spelling );
					$this->assertSame( 'nested_meta_dispatch', $result->get_error_code(), $spelling );
				} else {
					$this->assertTrue( $result, $spelling . ' keeps its ability-owned target gate' );
				}
			}
		}
	}
}

final class MetaDispatchToolsProbe extends ToolsHandler {
	public static function check( string $outer, array $args ) {
		return parent::check_meta_dispatch_target( $outer, $args );
	}
}
