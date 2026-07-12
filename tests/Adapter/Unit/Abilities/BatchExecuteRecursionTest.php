<?php
/**
 * Nested meta-dispatch rejection for batch execution.
 *
 * @package WickedEvolutions\McpAdapter\Tests\Unit\Abilities
 */

declare( strict_types=1 );

namespace WickedEvolutions\McpAdapter\Tests\Unit\Abilities;

use PHPUnit\Framework\TestCase;
use WickedEvolutions\McpAdapter\Abilities\BatchExecuteAbility;

final class BatchExecuteRecursionTest extends TestCase {
	protected function tearDown(): void {
		unset( $GLOBALS['wp_test_current_user'], $GLOBALS['wp_test_caps'] );
	}

	public function test_batch_remains_callable_as_a_top_level_ability(): void {
		$GLOBALS['wp_test_current_user'] = 7;
		$GLOBALS['wp_test_caps']         = array( 'manage_options' => true );

		$this->assertTrue( BatchExecuteAbility::check_permission() );
	}

	/**
	 * @dataProvider nested_batch_target_provider
	 */
	public function test_batch_rejects_nested_meta_tools_without_dispatching( string $target ): void {
		$result = BatchExecuteAbility::execute( array(
			'requests' => array(
				array(
					'name'      => $target,
					'arguments' => array(),
				),
			),
		) );

		$this->assertTrue( $result['results'][0]['isError'] );
		$this->assertSame(
			'nested_meta_dispatch',
			$result['results'][0]['structuredContent']['error']['code']
		);
	}

	public static function nested_batch_target_provider(): array {
		return array(
			'self slash form'     => array( 'mcp-adapter/batch-execute' ),
			'self dash form'      => array( 'mcp-adapter-batch-execute' ),
			'execute slash form'  => array( 'mcp-adapter/execute-ability' ),
			'execute dash form'   => array( 'mcp-adapter-execute-ability' ),
			'mycelium slash form' => array( 'mycelium/abilities-call' ),
			'mycelium dash form'  => array( 'mycelium-abilities-call' ),
		);
	}
}
