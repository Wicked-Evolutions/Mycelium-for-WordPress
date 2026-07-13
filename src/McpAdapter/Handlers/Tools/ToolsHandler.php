<?php
/**
 * Tools method handlers for MCP requests.
 *
 * Copyright (C) 2026 Influencentricity | Wicked Evolutions
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 *
 * @package WickedEvolutions\McpAdapter
 */

declare( strict_types=1 );

namespace WickedEvolutions\McpAdapter\Handlers\Tools;

use WickedEvolutions\McpAdapter\Abilities\ExecuteAbilityAbility;
use WickedEvolutions\McpAdapter\Abilities\MetaDispatchGuard;
use WickedEvolutions\McpAdapter\Admin\PermissionManager;
use WickedEvolutions\McpAdapter\Auth\OAuth\OAuthScopeEnforcer;
use WickedEvolutions\McpAdapter\Core\McpServer;
use WickedEvolutions\McpAdapter\Domain\Tools\McpTool;
use WickedEvolutions\McpAdapter\Handlers\HandlerHelperTrait;
use WickedEvolutions\McpAdapter\Infrastructure\ErrorHandling\McpErrorFactory;
use WickedEvolutions\McpAdapter\Infrastructure\ErrorHandling\McpErrorMapper;

/**
 * Handles tools-related MCP methods.
 */
class ToolsHandler {
	use HandlerHelperTrait;

	/**
	 * The WordPress MCP instance.
	 *
	 * @var \WickedEvolutions\McpAdapter\Core\McpServer
	 */
	private McpServer $mcp;

	/**
	 * Constructor.
	 *
	 * @param \WickedEvolutions\McpAdapter\Core\McpServer $mcp The WordPress MCP instance.
	 */
	public function __construct( McpServer $mcp ) {
		$this->mcp = $mcp;
	}

	/**
	 * Handles the tools/list request.
	 *
	 * @param string|int|float|null $request_id Optional. The request ID for JSON-RPC. Default 0.
	 *
	 * @return array Response with tools list and metadata.
	 */
	public function list_tools( string|int|float|null $request_id = 0 ): array {
		$tools      = $this->mcp->get_tools();
		$safe_tools = array();

		foreach ( $tools as $tool ) {
			$safe_tools[] = $this->sanitize_tool_data( $tool );
		}

		return array(
			'tools'     => $safe_tools,
			'_metadata' => array(
				'component_type' => 'tools',
				'tools_count'    => count( $safe_tools ),
			),
		);
	}

	/**
	 * Handles the tools/list/all request.
	 *
	 * @param string|int|float|null $request_id Optional. The request ID for JSON-RPC. Default 0.
	 *
	 * @return array Response with all tools including availability status and metadata.
	 */
	public function list_all_tools( string|int|float|null $request_id = 0 ): array {
		// Return all tools with additional details.
		$tools      = $this->mcp->get_tools();
		$safe_tools = array();

		foreach ( $tools as $tool ) {
			$safe_tool              = $this->sanitize_tool_data( $tool );
			$safe_tool['available'] = true;
			$safe_tools[]           = $safe_tool;
		}

		return array(
			'tools'     => $safe_tools,
			'_metadata' => array(
				'component_type' => 'tools',
				'tools_count'    => count( $safe_tools ),
			),
		);
	}

	/**
	 * Handles the tools/call request.
	 *
	 * @param array                 $message    Request message.
	 * @param string|int|float|null $request_id Optional. The request ID for JSON-RPC. Default 0.
	 *
	 * @return array Response with tool execution results or error.
	 */
	public function call_tool( array $message, string|int|float|null $request_id = 0 ): array {
		// Extract parameters using helper method.
		$request_params = $this->extract_params( $message );

		if ( ! isset( $request_params['name'] ) ) {
			return array(
				'error'     => McpErrorFactory::missing_parameter( $request_id, 'tool name' )['error'],
				'_metadata' => array(
					'component_type' => 'tool',
					'failure_reason' => 'missing_parameter',
				),
			);
		}

		try {
			// Implement a tool calling logic here.
			$result = $this->handle_tool_call( $request_params, $request_id );

			// Check if the result contains an error.
			// Distinguish between protocol errors (JSON-RPC format) and tool execution errors (isError format).
			if ( isset( $result['error'] ) ) {
				$failure_reason = $result['_metadata']['failure_reason'] ?? '';

				// Protocol errors (keep JSON-RPC error format):
				// - not_found (tool doesn't exist)
				// - ability_retrieval_failed (internal error getting ability)
				$protocol_errors = array( 'not_found', 'ability_retrieval_failed' );

				if ( in_array( $failure_reason, $protocol_errors, true ) ) {
					// Return as JSON-RPC error
					return $result;
				}

				// Tool execution errors (convert to isError: true format):
				// - permission_denied, permission_check_failed
				// - wp_error, execution_failed
				$error_message = is_array( $result['error'] )
					? ( $result['error']['message'] ?? 'An error occurred while executing the tool.' )
					: (string) $result['error'];
				$error_code    = $result['_metadata']['error_code'] ?? ( is_array( $result['error'] ) ? ( $result['error']['code'] ?? null ) : null );
				$error_data    = is_array( $result['error'] ) ? ( $result['error']['data'] ?? null ) : null;

				// Build structured error text so AI clients can distinguish error types.
				$error_parts = array();
				if ( $error_code ) {
					$error_parts[] = '[' . $error_code . ']';
				}
				$error_parts[] = $error_message;
				$error_text = implode( ' ', $error_parts );

				$response = array(
					'content' => array(
						array(
							'type' => 'text',
							'text' => $error_text,
						),
					),
					'isError' => true,
				);
				if ( is_array( $error_data ) ) {
					$response['structuredContent'] = array(
						'error' => array(
							'code'    => $error_code,
							'message' => $error_message,
							'data'    => $error_data,
						),
					);
				}

				// Preserve metadata if present.
				if ( isset( $result['_metadata'] ) ) {
					$response['_metadata'] = $result['_metadata'];
				}

				return $response;
			}

			// Successful tool execution - format the response.
			$response = array(
				'content' => array(
					array(
						'type' => 'text',
					),
				),
			);

			// Extract and store metadata before adding result to response content.
			$response['_metadata'] = $result['_metadata'] ?? array(
				'component_type' => 'tool',
				'tool_name'      => $request_params['name'],
			);

			// Remove metadata from result so it doesn't appear in content or structuredContent.
			unset( $result['_metadata'] );

			// @todo: add support for EmbeddedResource schema.ts:619.
			if ( isset( $result['type'] ) && 'image' === $result['type'] ) {
				$response['content'][0]['type'] = 'image';
				$response['content'][0]['data'] = base64_encode( $result['results'] ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode

				// @todo: improve this ?!.
				$response['content'][0]['mimeType'] = $result['mimeType'] ?? 'image/png';
			} else {
				$response['content'][0]['text'] = wp_json_encode( $result );
				$response['structuredContent']  = $result;
			}

			return $response;
		} catch ( \Throwable $exception ) {
			$this->mcp->error_handler->log(
				'Error calling tool',
				array(
					'tool'      => $request_params['name'],
					'exception' => $exception->getMessage(),
				)
			);

			return array(
				'error'     => McpErrorFactory::internal_error( $request_id, 'Failed to execute tool' )['error'],
				'_metadata' => array(
					'component_type' => 'tool',
					'tool_name'      => $request_params['name'],
					'failure_reason' => 'exception',
					'error_type'     => get_class( $exception ),
				),
			);
		}
	}

	/**
	 * Sanitizes tool data for JSON encoding by removing callback functions and other problematic data.
	 *
	 * @param \WickedEvolutions\McpAdapter\Domain\Tools\McpTool $tool Raw tool data.
	 *
	 * @return array Sanitized tool data safe for JSON encoding.
	 */
	private function sanitize_tool_data( McpTool $tool ): array {
		// Convert the tool to an array representation.
		$tool = $tool->to_array();
		// Create a safe copy with only JSON-serializable data.
		$safe_tool = array(
			'name'        => $tool['name'] ?? '',
			'description' => $tool['description'] ?? '',
			'type'        => $tool['type'] ?? 'action',
		);

		// Include input schema if present (should be JSON-safe).
		if ( isset( $tool['inputSchema'] ) && is_array( $tool['inputSchema'] ) ) {
			$safe_tool['inputSchema'] = $tool['inputSchema'];
		}

		// Include output schema if present (should be JSON-safe).
		if ( isset( $tool['outputSchema'] ) && is_array( $tool['outputSchema'] ) ) {
			$safe_tool['outputSchema'] = $tool['outputSchema'];
		}

		// Include annotations if present.
		if ( isset( $tool['annotations'] ) && is_array( $tool['annotations'] ) ) {
			$safe_tool['annotations'] = $tool['annotations'];
		}

		// Note: We deliberately exclude 'callback' and 'permission_callback'
		// as these are PHP callables that can cause circular references during JSON encoding.

		return $safe_tool;
	}

	/**
	 * Handles tool call request.
	 *
	 * @param array                 $params     The request parameters.
	 * @param string|int|float|null $request_id Optional. The request ID for JSON-RPC. Default 0.
	 *
	 * @return array Response with tool execution results or error.
	 */
	public function handle_tool_call( array $params, string|int|float|null $request_id = 0 ): array {
		$tool_name = $params['name'];
		$args      = $params['arguments'] ?? array();

		// Get the tool callbacks.
		$tool = $this->mcp->get_tool( $params['name'] );

		// Check if the tool exists.
		if ( ! $tool ) {
			$this->mcp->error_handler->log(
				'Tool not found',
				array(
					'tool' => $tool_name,
				)
			);

			return array(
				'error'     => McpErrorFactory::tool_not_found( $request_id, $tool_name )['error'],
				'_metadata' => array(
					'component_type' => 'tool',
					'tool_name'      => $tool_name,
					'failure_reason' => 'not_found',
				),
			);
		}

		/**
		 * Get the ability
		 *
		 * @var \WP_Ability|\WP_Error $ability
		 */
		$ability = $tool->get_ability();

		// Check if getting the ability returned an error
		if ( is_wp_error( $ability ) ) {
			$this->mcp->error_handler->log(
				'Failed to get ability for tool',
				array(
					'tool'          => $tool_name,
					'error_message' => $ability->get_error_message(),
				)
			);

			return array(
				'error'     => McpErrorFactory::internal_error( $request_id, $ability->get_error_message() )['error'],
				'_metadata' => array(
					'component_type' => 'tool',
					'tool_name'      => $tool_name,
					'failure_reason' => 'ability_retrieval_failed',
					'error_code'     => $ability->get_error_code(),
				),
			);
		}

		// Check if the ability is disabled by admin settings.
		if ( ! PermissionManager::is_enabled( $ability->get_name() ) ) {
			$disabled   = ExecuteAbilityAbility::disabled_ability_error( $ability );
			$data       = $disabled->get_error_data();
			$permission = is_array( $data ) ? (string) ( $data['permission'] ?? '' ) : '';

			return array(
				'error'     => array(
					'message' => $disabled->get_error_message(),
					'data'    => $data,
				),
				'_metadata' => array(
					'component_type' => 'tool',
					'tool_name'      => $tool_name,
					'ability_name'   => $ability->get_name(),
					'failure_reason' => 'ability_disabled',
					'permission'     => $permission,
					'input_schema'   => $ability->get_input_schema(),
				),
			);
		}

		// Unwrap arguments if schema was transformed from flattened to object format
		$tool_metadata = $tool->get_metadata();
		$input_wrapped = ! empty( $tool_metadata['_input_schema_transformed'] );
		if ( $input_wrapped ) {
			// Unwrap: {input: "value"} → "value"
			$input_wrapper = $tool_metadata['_input_schema_wrapper'] ?? 'input';
			$args          = is_array( $args ) ? ( $args[ $input_wrapper ] ?? null ) : null;
		}

		// If ability has no input schema and args is empty, pass null instead
		$ability_input_schema = $ability->get_input_schema();
		if ( empty( $ability_input_schema ) && empty( $args ) ) {
			$args = null;
		}

		// Run ability Permission Callback.
		try {
			$has_permission = $ability->check_permissions( $args );
			if ( true !== $has_permission ) {
				$failure_reason  = 'permission_denied';
				$failure_message = '';

				if ( is_wp_error( $has_permission ) ) {
					$failure_reason  = $has_permission->get_error_code();
					$failure_message = $has_permission->get_error_message();
					$this->mcp->error_handler->log(
						'Permission denied for tool: ' . $failure_message,
						array(
							'tool'    => $tool_name,
							'ability' => $ability->get_name(),
						)
					);
				}

				// Route a permission-phase WP_Error through the same mapper the
				// execution path uses (line ~466), so a name-resolution failure
				// surfaced from a permission_callback (e.g. `ability_not_found`
				// from ExecuteAbilityAbility::check_permission) renders as the
				// correct code (-32003) instead of being conflated under -32008
				// (issue #140). The default code stays PERMISSION_DENIED so any
				// genuine permission/auth WP_Error without an explicit mapping
				// keeps -32008. Non-WP_Error denials (a bare `false`) fall back
				// to the generic permission_denied envelope.
				if ( is_wp_error( $has_permission ) ) {
					$error_block = McpErrorMapper::from_wp_error(
						$request_id,
						$has_permission,
						McpErrorFactory::PERMISSION_DENIED
					)['error'];
				} else {
					$error_block = McpErrorFactory::permission_denied( $request_id, $failure_message )['error'];
				}

				return array(
					'error'     => $error_block,
					'_metadata' => array(
						'component_type' => 'tool',
						'tool_name'      => $tool_name,
						'ability_name'   => $ability->get_name(),
						'failure_reason' => $failure_reason,
						'input_schema'   => $ability->get_input_schema(),
					),
				);
			}
		} catch ( \Throwable $e ) {
			$this->mcp->error_handler->log(
				'Error running ability permission callback',
				array(
					'ability'   => $ability->get_name(),
					'exception' => $e->getMessage(),
				)
			);

			return array(
				'error'     => McpErrorFactory::internal_error( $request_id, $e->getMessage() )['error'],
				'_metadata' => array(
					'component_type' => 'tool',
					'tool_name'      => $tool_name,
					'ability_name'   => $ability->get_name(),
					'failure_reason' => 'permission_check_failed',
					'error_type'     => get_class( $e ),
					'input_schema'   => $ability->get_input_schema(),
				),
			);
		}

		// OAuth scope gate (H.1.3 / issue #38). Sole call site for scope enforcement.
		// Returns null on non-OAuth requests (WP caps govern) or when the granted
		// scope set covers the ability; otherwise returns a structured deny payload
		// and the boundary event has already been emitted.
		$scope_denial = OAuthScopeEnforcer::check( $ability );
		if ( null !== $scope_denial ) {
			return array(
				'error'     => array(
					'code'    => McpErrorFactory::PERMISSION_DENIED,
					'message' => $scope_denial['message'],
					'data'    => array(
						'error'          => $scope_denial['error_code'],
						'required_scope' => $scope_denial['required_scope'],
						'reason'         => 'insufficient_scope',
					),
				),
				'_metadata' => array(
					'component_type' => 'tool',
					'tool_name'      => $tool_name,
					'ability_name'   => $ability->get_name(),
					'failure_reason' => 'insufficient_scope',
					'error_code'     => $scope_denial['required_scope'],
					'input_schema'   => $ability->get_input_schema(),
				),
			);
		}

		// mycelium/abilities-call is also a meta-dispatcher. Because this handler
		// is the MCP boundary, govern its inner target here while leaving direct
		// PHP and TurnEngine calls to the wrapper's established contract.
		$target_permission = self::check_meta_dispatch_target( $ability->get_name(), $args );
		if ( true !== $target_permission ) {
			if ( is_wp_error( $target_permission ) ) {
				$error_block    = McpErrorMapper::from_wp_error(
					$request_id,
					$target_permission,
					McpErrorFactory::PERMISSION_DENIED
				)['error'];
				$failure_reason = $target_permission->get_error_code();
			} else {
				$error_block    = McpErrorFactory::permission_denied( $request_id )['error'];
				$failure_reason = 'permission_denied';
			}

			return array(
				'error'     => $error_block,
				'_metadata' => array(
					'component_type' => 'tool',
					'tool_name'      => $tool_name,
					'ability_name'   => $ability->get_name(),
					'target_ability' => is_array( $args ) ? (string) ( $args['ability_name'] ?? '' ) : '',
					'failure_reason' => $failure_reason,
					'input_schema'   => $ability->get_input_schema(),
				),
			);
		}

		// Execute the tool callback.
		try {
			$result = $ability->execute( $args );

			// Handle WP_Error objects that weren't converted by the ability.
			if ( is_wp_error( $result ) ) {
				$this->mcp->error_handler->log(
					'Ability returned WP_Error object',
					array(
						'ability'       => $ability->get_name(),
						'error_code'    => $result->get_error_code(),
						'error_message' => $result->get_error_message(),
					)
				);

				// Return mapped error for conversion to isError format by call_tool().
				$error_response = McpErrorMapper::from_wp_error( $request_id, $result );
				return array(
					'error'     => $error_response['error'],
					'_metadata' => array(
						'component_type' => 'tool',
						'tool_name'      => $tool_name,
						'ability_name'   => $ability->get_name(),
						'failure_reason' => 'wp_error',
						'error_code'     => $result->get_error_code(),
						'input_schema'   => $ability->get_input_schema(),
					),
				);
			}

			// Wrap result if output schema was transformed from flattened to object format
			$output_wrapped = ! empty( $tool_metadata['_output_schema_transformed'] );
			if ( $output_wrapped ) {
				// Wrap: "value" → {result: "value"}
				$output_wrapper = $tool_metadata['_output_schema_wrapper'] ?? 'result';
				$result         = array( $output_wrapper => $result );
			}

			// Ensure $result is always an array before adding metadata.
			if ( ! is_array( $result ) ) {
				$result = array( 'result' => $result );
			}

			// Successful execution - add metadata.
			$result['_metadata'] = array(
				'component_type' => 'tool',
				'tool_name'      => $tool_name,
				'ability_name'   => $ability->get_name(),
			);

			return $result;
		} catch ( \Throwable $e ) {
			$this->mcp->error_handler->log(
				'Tool execution failed',
				array(
					'tool'      => $tool_name,
					'exception' => $e->getMessage(),
				)
			);

			// Return error for conversion to isError format by call_tool().
			return array(
				'error'     => array(
					'message' => $e->getMessage(),
				),
				'_metadata' => array(
					'component_type' => 'tool',
					'tool_name'      => $tool_name,
					'ability_name'   => $ability->get_name(),
					'failure_reason' => 'execution_failed',
					'error_type'     => get_class( $e ),
					'input_schema'   => $ability->get_input_schema(),
				),
			);
		}
	}

	/**
	 * Preflight the inner target of MCP meta-dispatchers governed by the adapter.
	 *
	 * @param string $outer_ability Outer ability slug.
	 * @param mixed  $args          Outer ability arguments.
	 * @return bool|\WP_Error
	 */
	protected static function check_meta_dispatch_target( string $outer_ability, $args ) {
		$dispatcher = MetaDispatchGuard::canonical_name( $outer_ability );
		if ( 'mycelium/abilities-call' !== $dispatcher ) {
			// execute-ability and batch-execute retain their own established target
			// gates and response shaping. This boundary owns only abilities-call.
			return true;
		}

		$input = is_array( $args ) ? $args : array();
		$dispatch_check = MetaDispatchGuard::check_target( $input['ability_name'] ?? '' );
		if ( is_wp_error( $dispatch_check ) ) {
			return $dispatch_check;
		}

		return ExecuteAbilityAbility::check_target_access( $input, true, false );
	}
}
