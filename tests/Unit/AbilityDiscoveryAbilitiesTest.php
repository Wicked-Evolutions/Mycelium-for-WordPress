<?php
/**
 * Unit Tests — mycelium/abilities discovery and call surface.
 *
 * @package WickedEvolutions\Mycelium\Tests\Unit
 */

use PHPUnit\Framework\TestCase;

final class AbilityDiscoveryAbilitiesTest extends TestCase {

	private static $captured_actions = array();

	public static function setUpBeforeClass(): void {
		global $_wp_test_action_callbacks;
		if ( ! defined( 'MYCELIUM_PATH' ) ) {
			define( 'MYCELIUM_PATH', dirname( __DIR__, 2 ) . '/' );
		}
		$_wp_test_action_callbacks = array();
		require MYCELIUM_PATH . 'includes/abilities/ability-discovery-abilities.php';
		self::$captured_actions = $_wp_test_action_callbacks['wp_abilities_api_init'] ?? array();
	}

	protected function setUp(): void {
		global $_wp_registered_abilities, $_wp_test_action_callbacks;
		$_wp_registered_abilities  = array();
		$_wp_test_action_callbacks = array(
			'wp_abilities_api_init' => self::$captured_actions,
		);
		do_action( 'wp_abilities_api_init' );
	}

	public function test_call_wrapper_respects_target_permission_callback(): void {
		$executed = false;
		wp_register_ability( 'danger/secret', array(
			'label'               => 'Danger',
			'description'         => 'Should require target permission.',
			'category'            => 'danger',
			'permission_callback' => static function () {
				return false;
			},
			'execute_callback'    => static function () use ( &$executed ) {
				$executed = true;
				return array( 'secret' => 'EXECUTED_WITHOUT_TARGET_PERMISSION' );
			},
			'meta'                => array(
				'annotations' => array(
					'readonly'    => false,
					'destructive' => false,
					'idempotent'  => true,
					'permission'  => 'write',
				),
			),
		) );

		$result = myc_test_execute_ability( 'mycelium/abilities-call', array(
			'ability_name' => 'danger/secret',
			'parameters'   => array(),
		) );

		$this->assertFalse( $executed, 'The target ability must not execute when its own permission callback denies.' );
		$this->assertIsArray( $result );
		$this->assertFalse( $result['success'] );
		$this->assertSame( 'danger/secret', $result['target_ability'] );
		$this->assertSame( 'mycelium_target_ability_permission_denied', $result['error_code'] );
	}

	public function test_discovery_prefers_write_permission_over_destructive_safety_hint(): void {
		$abilities = array(
			'filesystem/write-file' => 'filesystem',
			'users/create'           => 'users',
		);

		foreach ( $abilities as $slug => $category ) {
			wp_register_ability( $slug, array(
				'label'            => $slug,
				'description'      => 'Write-authorized ability with a destructive safety hint.',
				'category'         => $category,
				'execute_callback' => static function () {
					return null;
				},
				'meta'             => array(
					'annotations' => array(
						'permission'  => 'write',
						'readonly'    => false,
						'destructive' => true,
						'idempotent'  => false,
					),
				),
			) );

			$write_result = myc_test_execute_ability( 'mycelium/abilities-search', array(
				'query'     => $slug,
				'operation' => 'write',
			) );
			$this->assertSame( 1, $write_result['total'] );
			$this->assertSame( 'write', $write_result['abilities'][0]['operation'] );
			$this->assertFalse( $write_result['abilities'][0]['readonly'] );
			$this->assertTrue( $write_result['abilities'][0]['destructive'] );

			$delete_result = myc_test_execute_ability( 'mycelium/abilities-search', array(
				'query'     => $slug,
				'operation' => 'delete',
			) );
			$this->assertSame( 0, $delete_result['total'] );
			$this->assertSame( array(), $delete_result['abilities'] );
		}
	}

	public function test_invalid_permission_falls_back_to_safety_hints(): void {
		$cases = array(
			'readonly'    => array(
				'annotations' => array( 'permission' => 'admin', 'readonly' => true, 'destructive' => true ),
				'operation'   => 'read',
			),
			'destructive' => array(
				'annotations' => array( 'permission' => 'admin', 'readonly' => false, 'destructive' => true ),
				'operation'   => 'delete',
			),
			'write'       => array(
				'annotations' => array( 'permission' => 'admin', 'readonly' => false, 'destructive' => false ),
				'operation'   => 'write',
			),
		);

		foreach ( $cases as $name => $case ) {
			$entry = mycelium_ability_discovery_entry(
				'legacy/' . $name,
				array( 'meta' => array( 'annotations' => $case['annotations'] ) )
			);

			$this->assertSame( $case['operation'], $entry['operation'], $name );
			$this->assertSame( $case['annotations']['readonly'], $entry['readonly'], $name );
			$this->assertSame( $case['annotations']['destructive'], $entry['destructive'], $name );
		}
	}
}
