<?php
/**
 * Registration and preflight tests for Fluent Boards subtask promotion.
 *
 * @package WickedEvolutions\Mycelium\Tests\Unit
 */

use FluentBoards\App\Services\PermissionManager;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class FluentBoardsPromotionSafetyTest extends TestCase {
	protected function setUp(): void {
		$root = dirname( __DIR__, 2 );
		require_once __DIR__ . '/../fixtures/fluent-boards-safety-stubs.php';
		require_once $root . '/includes/compat.php';
		require_once $root . '/includes/abilities/fluent/_shared/helpers.php';
		require_once $root . '/includes/abilities/fluent/_shared/schemas.php';

		$GLOBALS['_wp_registered_abilities'] = array();
		$GLOBALS['_test_current_user_id']     = 17;
		$GLOBALS['wpdb']                      = null;
		$reg = new Fluent_Abilities_Registrar( 'boards' );
		require $root . '/includes/abilities/fluent/includes/boards/abilities-subtasks.php';
	}

	public function test_promotion_keeps_the_destructive_write_and_requires_literal_confirmation(): void {
		$ability = self::ability();
		$this->assertFalse( $ability['meta']['annotations']['readonly'] );
		$this->assertTrue( $ability['meta']['annotations']['destructive'] );
		$this->assertSame( 'write', $ability['meta']['annotations']['permission'] );
		$this->assertContains( 'confirm_move', $ability['input_schema']['required'] );
		$callback = $ability['execute_callback'];
		foreach ( array( array(), array( 'confirm_move' => false ), array( 'confirm_move' => 'true' ), array( 'confirm_move' => 1 ) ) as $confirmation ) {
			$this->assertSame(
				'fluent_boards_move_unconfirmed',
				$callback( self::identifiers() + $confirmation )->get_error_code()
			);
		}
		$this->assertSame( array(), PermissionManager::$calls );
	}

	public function test_promotion_rejects_noncanonical_ids_before_vendor_authorization(): void {
		$callback = self::ability()['execute_callback'];
		foreach ( array( 0, -1, 1.5, 'bad', (string) PHP_INT_MAX . '0' ) as $value ) {
			$this->assertSame(
				'ability_invalid_input',
				$callback( array( 'subtask_id' => $value, 'confirm_move' => true ) + self::identifiers() )->get_error_code()
			);
		}
		$this->assertSame( array(), PermissionManager::$calls );
	}

	public function test_promotion_checks_the_current_user_and_fails_closed_without_a_database(): void {
		$callback = self::ability()['execute_callback'];
		$input    = self::identifiers() + array( 'confirm_move' => true );
		PermissionManager::$may_write = false;
		$this->assertSame( 'forbidden', $callback( $input )->get_error_code() );
		$this->assertSame(
			array( array( 'admin', 17, false ), array( 'membership', 17 ), array( 'board', 5, 'PUT', 17 ) ),
			PermissionManager::$calls
		);
		PermissionManager::$may_write = true;
		$this->assertSame( 'fluent_boards_move_unavailable', $callback( $input )->get_error_code() );
	}

	public function test_rest_pre_coercion_uses_the_same_ability_validation(): void {
		$slug = 'fluent-boards/move-subtask-to-board';
		$input = self::identifiers() + array( 'confirm_move' => true );
		$this->assertTrue( apply_filters( 'wp_ability_validate_input', true, $input, $slug ) );
		$this->assertSame(
			'fluent_boards_move_unconfirmed',
			apply_filters( 'wp_ability_validate_input', true, array_replace( $input, array( 'confirm_move' => 'true' ) ), $slug )->get_error_code()
		);
		$this->assertSame(
			'ability_invalid_input',
			apply_filters( 'wp_ability_validate_input', true, array_replace( $input, array( 'stage_id' => '22.0' ) ), $slug )->get_error_code()
		);
		$this->assertTrue( apply_filters( 'wp_ability_validate_input', true, array(), 'fluent-boards/update-task' ) );
	}

	private static function ability(): array {
		return $GLOBALS['_wp_registered_abilities']['fluent-boards/move-subtask-to-board'];
	}

	private static function identifiers(): array {
		return array( 'board_id' => 5, 'subtask_id' => 13, 'stage_id' => 22 );
	}
}
