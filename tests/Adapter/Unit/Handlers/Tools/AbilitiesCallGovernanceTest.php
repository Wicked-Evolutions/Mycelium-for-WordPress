<?php
/**
 * MCP target governance for mycelium/abilities-call.
 *
 * @package WickedEvolutions\McpAdapter\Tests\Unit\Handlers\Tools
 */

declare( strict_types=1 );

namespace WickedEvolutions\McpAdapter\Tests\Unit\Handlers\Tools;

use PHPUnit\Framework\TestCase;
use WickedEvolutions\McpAdapter\Admin\PermissionManager;
use WickedEvolutions\McpAdapter\Auth\OAuth\OAuthRequestContext;
use WickedEvolutions\McpAdapter\Handlers\Tools\ToolsHandler;

final class AbilitiesCallGovernanceTest extends TestCase {

	protected function setUp(): void {
		OAuthRequestContext::reset();
		PermissionManager::clear_cache();
		$GLOBALS['wp_test_options']      = array( PermissionManager::OPTION_NAME => array() );
		$GLOBALS['wp_test_abilities']    = array();
		$GLOBALS['wp_test_current_user'] = 7;
		$GLOBALS['wp_test_caps']         = array( 'read' => true );
	}

	protected function tearDown(): void {
		OAuthRequestContext::reset();
		PermissionManager::clear_cache();
		$GLOBALS['wp_test_options']   = array();
		$GLOBALS['wp_test_abilities'] = array();
		unset( $GLOBALS['wp_test_current_user'], $GLOBALS['wp_test_caps'] );
	}

	public function test_missing_inner_oauth_scope_denies_target(): void {
		$target = $this->register_target();
		OAuthRequestContext::set(
			7,
			array( 'abilities:abilities:write' ),
			'https://example.com/wp-json/mcp/abilities-mcp-adapter-default-server',
			'cl_test',
			1
		);

		$result = TestableToolsHandler::check_target( 'mycelium/abilities-call', array(
			'ability_name' => 'users/create',
			'parameters'   => array(),
		) );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'insufficient_scope', $result->get_error_code() );
		$this->assertSame( 'abilities:users:write', $result->get_error_data()['required_scope'] );
		$this->assertSame( 0, $target->execute_calls );
	}

	public function test_disabled_inner_target_is_denied_without_oauth_context(): void {
		$target = $this->register_target();
		$GLOBALS['wp_test_options'][ PermissionManager::OPTION_NAME ]['users/create'] = array( 'enabled' => false );
		PermissionManager::clear_cache();

		$result = TestableToolsHandler::check_target( 'mycelium/abilities-call', array(
			'ability_name' => 'users/create',
			'parameters'   => array(),
		) );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'ability_disabled', $result->get_error_code() );
		$this->assertSame( 0, $target->permission_calls );
		$this->assertSame( 0, $target->execute_calls );
	}

	public function test_wrapper_cannot_target_dispatcher_carrying_non_public_disabled_leaf(): void {
		$leaf = $this->register_target( false );
		$GLOBALS['wp_test_options'][ PermissionManager::OPTION_NAME ]['users/create'] = array( 'enabled' => false );
		PermissionManager::clear_cache();

		$result = TestableToolsHandler::check_target( 'mycelium/abilities-call', array(
			'ability_name' => 'mcp-adapter/execute-ability',
			'parameters'   => array(
				'ability_name' => 'users/create',
				'parameters'   => array(),
			),
		) );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'nested_meta_dispatch', $result->get_error_code() );
		$this->assertSame( 0, $leaf->permission_calls );
		$this->assertSame( 0, $leaf->execute_calls );
	}

	public function test_wrapper_rejects_dash_form_cross_dispatch_target(): void {
		$result = TestableToolsHandler::check_target( 'mycelium/abilities-call', array(
			'ability_name' => 'mcp-adapter-batch-execute',
			'parameters'   => array(),
		) );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'nested_meta_dispatch', $result->get_error_code() );
	}

	private function register_target( bool $public = true ): object {
		$target = new class( 'users/create', array(
			'category' => 'users',
			'meta'     => array(
				'annotations' => array( 'permission' => 'write' ),
				'mcp'         => array( 'public' => $public ),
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
		$GLOBALS['wp_test_abilities']['users/create'] = $target;
		return $target;
	}
}

final class TestableToolsHandler extends ToolsHandler {
	public static function check_target( string $outer_ability, $args ) {
		return parent::check_meta_dispatch_target( $outer_ability, $args );
	}
}
