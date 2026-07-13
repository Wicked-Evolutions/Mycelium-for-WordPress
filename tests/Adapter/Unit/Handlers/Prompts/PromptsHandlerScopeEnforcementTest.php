<?php
/**
 * Scope enforcement at the prompts/get dispatch path (#40, #45).
 *
 * Pre-fix: `PromptsHandler::get_prompt` had no reference to
 * `OAuthRequestContext` or `OAuthScopeEnforcer`. Both the ability-based
 * and builder-based execution paths called `execute()` / `execute_direct()`
 * without consulting the granted scope set.
 *
 * @package WickedEvolutions\McpAdapter\Tests\Unit\Handlers\Prompts
 */

declare( strict_types=1 );

namespace WickedEvolutions\McpAdapter\Tests\Unit\Handlers\Prompts;

use PHPUnit\Framework\TestCase;
use WickedEvolutions\McpAdapter\Auth\OAuth\OAuthRequestContext;
use WickedEvolutions\McpAdapter\Admin\PermissionManager;
use WickedEvolutions\McpAdapter\Core\McpServer;
use WickedEvolutions\McpAdapter\Domain\Prompts\McpPrompt;
use WickedEvolutions\McpAdapter\Handlers\Prompts\PromptsHandler;

final class PromptsHandlerScopeEnforcementTest extends TestCase {

	protected function setUp(): void {
		OAuthRequestContext::reset();
		PermissionManager::clear_cache();
		$GLOBALS['wp_test_abilities'] = array();
		$GLOBALS['wp_test_options'][ PermissionManager::OPTION_NAME ] = array();
	}

	protected function tearDown(): void {
		OAuthRequestContext::reset();
		PermissionManager::clear_cache();
		$GLOBALS['wp_test_abilities'] = array();
		unset( $GLOBALS['wp_test_options'][ PermissionManager::OPTION_NAME ] );
	}

	private function register_writeable_ability( string $name = 'content/draft-prompt' ): object {
		$ability = new class( $name, array(
			'category' => 'content',
			'meta'     => array( 'annotations' => array( 'permission' => 'write' ) ),
		) ) extends \WP_Ability {
			public int $execute_calls = 0;
			public function check_permissions( $args = null ) { return true; }
			public function execute( $args = null ) {
				++$this->execute_calls;
				return array( 'messages' => array( array( 'role' => 'user', 'content' => 'ok' ) ) );
			}
		};
		$GLOBALS['wp_test_abilities'][ $name ] = $ability;
		return $ability;
	}

	private function handler_with_prompt( McpPrompt $prompt ): PromptsHandler {
		$server = new class( $prompt ) extends McpServer {
			private McpPrompt $stub;
			public function __construct( McpPrompt $stub ) {
				$this->stub = $stub;
				$this->error_handler = new class implements \WickedEvolutions\McpAdapter\Infrastructure\ErrorHandling\Contracts\McpErrorHandlerInterface {
					public function log( string $message, array $context = array(), string $type = 'error' ): void {}
				};
			}
			public function get_prompt( string $prompt_name ): ?McpPrompt {
				return $this->stub;
			}
		};
		return new PromptsHandler( $server );
	}

	private function set_oauth_request( array $scopes ): void {
		OAuthRequestContext::set( 7, $scopes, 'https://example.com/wp-json/mcp/abilities-mcp-adapter-default-server', 'cl_test', 1 );
	}

	// ---------------------------------------------------------------------
	// Ability-based path
	// ---------------------------------------------------------------------

	public function test_ability_based_oauth_without_scope_denies(): void {
		$ability = $this->register_writeable_ability( 'content/draft-prompt' );
		$prompt  = new McpPrompt( 'content/draft-prompt', 'draft' );

		$this->set_oauth_request( array( 'abilities:content:read' ) );

		$result = $this->handler_with_prompt( $prompt )->get_prompt( array( 'name' => 'draft' ) );

		$this->assertSame( 0, $ability->execute_calls );
		$this->assertSame( 'insufficient_scope', $result['_metadata']['failure_reason'] );
		$this->assertSame( 'abilities:content:write', $result['_metadata']['error_code'] );
		$this->assertFalse( $result['_metadata']['is_builder'] );
	}

	public function test_ability_based_oauth_with_required_scope_runs_execute(): void {
		$ability = $this->register_writeable_ability( 'content/draft-prompt' );
		$prompt  = new McpPrompt( 'content/draft-prompt', 'draft' );

		$this->set_oauth_request( array( 'abilities:content:write' ) );

		$result = $this->handler_with_prompt( $prompt )->get_prompt( array( 'name' => 'draft' ) );

		$this->assertSame( 1, $ability->execute_calls );
		$this->assertArrayNotHasKey( 'error', $result );
	}

	public function test_ability_based_non_oauth_runs_execute(): void {
		$ability = $this->register_writeable_ability( 'content/draft-prompt' );
		$prompt  = new McpPrompt( 'content/draft-prompt', 'draft' );

		$result = $this->handler_with_prompt( $prompt )->get_prompt( array( 'name' => 'draft' ) );

		$this->assertSame( 1, $ability->execute_calls );
		$this->assertArrayNotHasKey( 'error', $result );
	}

	public function test_disabled_ability_based_prompt_never_executes(): void {
		$ability = $this->register_writeable_ability( 'content/draft-prompt' );
		$prompt  = new McpPrompt( 'content/draft-prompt', 'draft' );
		$GLOBALS['wp_test_options'][ PermissionManager::OPTION_NAME ]['content/draft-prompt'] = array( 'enabled' => false );
		PermissionManager::clear_cache();

		$result = $this->handler_with_prompt( $prompt )->get_prompt( array( 'name' => 'draft' ) );

		$this->assertSame( 0, $ability->execute_calls );
		$this->assertSame( 'ability_disabled', $result['_metadata']['failure_reason'] );
		$this->assertSame( 'permission_required', $result['error']['data']['error'] );
	}

	public function test_meta_dispatch_prompt_is_rejected_before_execution(): void {
		$ability = $this->register_writeable_ability( 'mycelium/abilities-call' );
		$prompt  = new McpPrompt( 'mycelium/abilities-call', 'dispatch' );

		$result = $this->handler_with_prompt( $prompt )->get_prompt( array( 'name' => 'dispatch' ) );

		$this->assertSame( 0, $ability->execute_calls );
		$this->assertSame( 'nested_meta_dispatch', $result['_metadata']['failure_reason'] );
	}

	// ---------------------------------------------------------------------
	// Builder-based path
	// ---------------------------------------------------------------------

	private function builder_prompt(): McpPrompt {
		// Anonymous subclass: is_builder_based() => true, with permission/execute stubs
		// that record their invocation count.
		return new class( 'unused', 'help-prompt' ) extends McpPrompt {
			public int $execute_direct_calls = 0;
			public function is_builder_based(): bool { return true; }
			public function check_permission_direct( array $arguments ): bool { return true; }
			public function execute_direct( array $arguments ): array {
				++$this->execute_direct_calls;
				return array( 'messages' => array( array( 'role' => 'user', 'content' => 'help' ) ) );
			}
		};
	}

	public function test_builder_oauth_without_baseline_scope_denies(): void {
		$prompt = $this->builder_prompt();

		// Token grants a different scope; the builder requires `abilities:mcp-adapter:read`.
		$this->set_oauth_request( array( 'abilities:content:read' ) );

		$result = $this->handler_with_prompt( $prompt )->get_prompt( array( 'name' => 'help-prompt' ) );

		$this->assertSame( 0, $prompt->execute_direct_calls );
		$this->assertSame( 'insufficient_scope', $result['_metadata']['failure_reason'] );
		$this->assertSame( 'abilities:mcp-adapter:read', $result['_metadata']['error_code'] );
		$this->assertTrue( $result['_metadata']['is_builder'] );
	}

	public function test_builder_oauth_with_baseline_scope_runs(): void {
		$prompt = $this->builder_prompt();
		$this->set_oauth_request( array( 'abilities:mcp-adapter:read' ) );

		$result = $this->handler_with_prompt( $prompt )->get_prompt( array( 'name' => 'help-prompt' ) );

		$this->assertSame( 1, $prompt->execute_direct_calls );
		$this->assertArrayNotHasKey( 'error', $result );
	}

	public function test_builder_non_oauth_runs(): void {
		$prompt = $this->builder_prompt();

		$result = $this->handler_with_prompt( $prompt )->get_prompt( array( 'name' => 'help-prompt' ) );

		$this->assertSame( 1, $prompt->execute_direct_calls );
		$this->assertArrayNotHasKey( 'error', $result );
	}

	public function test_prompt_exception_does_not_log_argument_values_or_expose_exception_text(): void {
		$GLOBALS['prompt_test_logs'] = array();
		$prompt = new class( 'unused', 'failing-prompt' ) extends McpPrompt {
			public function is_builder_based(): bool { return true; }
			public function check_permission_direct( array $arguments ): bool { return true; }
			public function execute_direct( array $arguments ): array {
				throw new \RuntimeException( 'exception contains secret-value' );
			}
		};
		$server = new class( $prompt ) extends McpServer {
			private McpPrompt $stub;
			public function __construct( McpPrompt $stub ) {
				$this->stub = $stub;
				$this->error_handler = new class implements \WickedEvolutions\McpAdapter\Infrastructure\ErrorHandling\Contracts\McpErrorHandlerInterface {
					public function log( string $message, array $context = array(), string $type = 'error' ): void {
						$GLOBALS['prompt_test_logs'][] = array( 'message' => $message, 'context' => $context );
					}
				};
			}
			public function get_prompt( string $prompt_name ): ?McpPrompt { return $this->stub; }
		};

		$result = ( new PromptsHandler( $server ) )->get_prompt( array(
			'name'      => 'failing-prompt',
			'arguments' => array( 'api_key' => 'secret-value' ),
		) );

		$this->assertSame( array( 'api_key' ), $GLOBALS['prompt_test_logs'][0]['context']['argument_keys'] );
		$this->assertStringNotContainsString( 'secret-value', serialize( $GLOBALS['prompt_test_logs'] ) );
		$this->assertStringNotContainsString( 'secret-value', $result['error']['message'] );
	}
}
