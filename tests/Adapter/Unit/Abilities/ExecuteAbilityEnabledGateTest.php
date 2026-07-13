<?php
/**
 * Enabled-state enforcement for the execute-ability meta-dispatcher.
 *
 * @package WickedEvolutions\McpAdapter\Tests\Unit\Abilities
 */

declare( strict_types=1 );

namespace WickedEvolutions\McpAdapter\Tests\Unit\Abilities;

use PHPUnit\Framework\TestCase;
use WickedEvolutions\McpAdapter\Abilities\ExecuteAbilityAbility;
use WickedEvolutions\McpAdapter\Admin\PermissionManager;
use WickedEvolutions\McpAdapter\Auth\OAuth\OAuthRequestContext;

final class ExecuteAbilityEnabledGateTest extends TestCase {

	protected function setUp(): void {
		OAuthRequestContext::reset();
		PermissionManager::clear_cache();
		$GLOBALS['wp_test_abilities']    = array();
		$GLOBALS['wp_test_current_user'] = 7;
		$GLOBALS['wp_test_caps']         = array( 'read' => true );
		$GLOBALS['wp_test_options'][ PermissionManager::OPTION_NAME ] = array();
	}

	protected function tearDown(): void {
		OAuthRequestContext::reset();
		PermissionManager::clear_cache();
		$GLOBALS['wp_test_abilities'] = array();
		unset( $GLOBALS['wp_test_current_user'], $GLOBALS['wp_test_caps'] );
		unset( $GLOBALS['wp_test_options'][ PermissionManager::OPTION_NAME ] );
	}

	public function test_disabled_inner_ability_is_denied_before_permission_or_execution(): void {
		$name    = 'users/create';
		$ability = new class( $name, array(
			'category' => 'users',
			'meta'     => array(
				'annotations' => array( 'permission' => 'write' ),
				'mcp'         => array( 'public' => true ),
			),
		) ) extends \WP_Ability {
			public int $permission_calls = 0;
			public int $execute_calls    = 0;

			public function check_permissions( $args = null ) {
				++$this->permission_calls;
				return true;
			}

			public function execute( $args = null ) {
				++$this->execute_calls;
				return array( 'created' => true );
			}
		};

		$GLOBALS['wp_test_abilities'][ $name ] = $ability;
		$GLOBALS['wp_test_options'][ PermissionManager::OPTION_NAME ][ $name ] = array( 'enabled' => false );
		PermissionManager::clear_cache();

		$permission = ExecuteAbilityAbility::check_permission( array(
			'ability_name' => $name,
			'parameters'   => array(),
		) );
		$result = ExecuteAbilityAbility::execute( array(
			'ability_name' => $name,
			'parameters'   => array(),
		) );

		$this->assertInstanceOf( \WP_Error::class, $permission );
		$this->assertSame( 'ability_disabled', $permission->get_error_code() );
		$shared = ExecuteAbilityAbility::disabled_ability_error( $ability );
		$this->assertSame( $shared->get_error_message(), $permission->get_error_message() );
		$this->assertSame( $shared->get_error_data(), $permission->get_error_data() );
		$this->assertSame(
			array(
				'error'      => 'permission_required',
				'permission' => 'write',
				'ability'    => 'users/create',
				'enabled'    => false,
			),
			$permission->get_error_data()
		);
		$this->assertFalse( $result['success'] );
		$this->assertStringContainsString( 'Ability "users/create" is disabled.', $result['error'] );
		$this->assertSame( 'ability_disabled', $result['error_code'] );
		$this->assertSame( $permission->get_error_data(), $result['error_data'] );
		$this->assertSame( 0, $ability->permission_calls );
		$this->assertSame( 0, $ability->execute_calls );
	}
}
