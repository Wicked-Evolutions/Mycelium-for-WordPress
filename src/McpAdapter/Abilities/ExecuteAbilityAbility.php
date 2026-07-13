<?php
/**
 * Ability for executing WordPress abilities.
 *
 * Copyright (C) 2026 Influencentricity | Wicked Evolutions
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 *
 * @package WickedEvolutions\McpAdapter
 */

declare( strict_types=1 );

namespace WickedEvolutions\McpAdapter\Abilities;

use WickedEvolutions\McpAdapter\Admin\PermissionManager;
use WickedEvolutions\McpAdapter\Auth\OAuth\OAuthScopeEnforcer;

/**
 * Execute Ability - Executes a WordPress ability with provided parameters.
 *
 * This ability provides the primary execution layer for running any registered
 * WordPress ability through the MCP protocol.
 *
 * SECURITY CONSIDERATIONS:
 * - This ability has openWorldHint=true, allowing execution of any registered ability
 * - Only abilities with mcp.public=true metadata can be executed via default MCP server.
 * - Requires proper WordPress capability checks for secure operation
 * - Caller identity verification is enforced through WordPress authentication
 *
 * @see https://github.com/Wicked-Evolutions/abilities-mcp-adapter for detailed security configuration
 */
final class ExecuteAbilityAbility {
	use McpAbilityHelperTrait;

	/**
	 * Register the ability.
	 */
	public static function register(): void {
		wp_register_ability(
			'mcp-adapter/execute-ability',
			array(
				'label'               => 'Execute Ability',
				'description'         => 'Execute a WordPress ability with the provided parameters. This is the primary execution layer that can run any registered ability.',
				'category'            => 'mcp-adapter',
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'ability_name' => array(
							'type'        => 'string',
							'description' => 'The full name of the ability to execute',
						),
						'parameters'   => array(
							'type'        => 'object',
							'description' => 'Parameters to pass to the ability',
						),
					),
					'required'             => array( 'ability_name', 'parameters' ),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'success' => array( 'type' => 'boolean' ),
						'data'    => array(
							'type'        => 'object',
							'description' => 'The result data from the ability execution',
						),
						'error'   => array(
							'type'        => 'string',
							'description' => 'Error message if execution failed',
						),
					),
					'required'   => array( 'success' ),
				),
				'permission_callback' => array( self::class, 'check_permission' ),
				'execute_callback'    => array( self::class, 'execute' ),
				'meta'                => array(
					'mcp'          => array( 'public' => true ),
					'show_in_rest' => true,
					'annotations'  => array(
						// MCP-level destructive annotation kept for client safety: this
						// dispatcher CAN run destructive abilities via its `ability_name`
						// argument. Authorization weight lives on the inner per-underlying
						// scope check (#39, #42, #45), not the dispatcher itself, so the
						// OAuth scope mapping for *this* tool is `read`.
						'readonly'    => false,
						'destructive' => true,
						'idempotent'  => false,
						'permission'  => 'read',
					),
				),
			)
		);
	}

	/**
	 * Check permissions for executing abilities.
	 *
	 * Validates user capabilities, caller identity, and MCP exposure restrictions.
	 *
	 * @param array $input Input parameters containing ability_name and parameters.
	 *
	 * @return bool|\WP_Error True if the user has permission to execute the specified ability.
	 * @phpstan-return bool|\WP_Error
	 */
	public static function check_permission( $input = array() ) {
		// Validate user authentication and capabilities
		$user_check = self::validate_user_access();
		if ( is_wp_error( $user_check ) ) {
			return $user_check;
		}

		return self::check_target_access( $input );
	}

	/**
	 * Apply the MCP gates for an underlying meta-dispatch target.
	 *
	 * Shared with ToolsHandler so other MCP meta-dispatchers cannot bypass the
	 * target's exposure, enabled-state, permission, or OAuth scope checks.
	 *
	 * @param array $input                   Target ability name and parameters.
	 * @param bool  $enforce_oauth_scope     Whether to enforce the target scope now.
	 * @param bool  $check_target_permission Whether to run the target's native permission callback.
	 * @return bool|\WP_Error
	 */
	public static function check_target_access( $input = array(), bool $enforce_oauth_scope = false, bool $check_target_permission = true ) {
		$ability_name = $input['ability_name'] ?? '';

		if ( empty( $ability_name ) ) {
			return new \WP_Error( 'missing_ability_name', 'Ability name is required' );
		}

		$dispatch_check = MetaDispatchGuard::check_target( $ability_name );
		if ( is_wp_error( $dispatch_check ) ) {
			return $dispatch_check;
		}

		// Check MCP exposure restrictions
		$exposure_check = self::check_ability_mcp_exposure( $ability_name );
		if ( is_wp_error( $exposure_check ) ) {
			return $exposure_check;
		}

		// Get the target ability
		$ability = wp_get_ability( $ability_name );
		if ( ! $ability ) {
			return new \WP_Error(
				'ability_not_found',
				"Ability '{$ability_name}' not found",
				array(
					'reason' => 'not_found',
					'hint'   => self::MCP_NOT_FOUND_HINT,
				)
			);
		}

		// Mirror ToolsHandler's admin gate for the underlying ability. The outer
		// tools/call gate only checks mcp-adapter/execute-ability itself.
		if ( ! PermissionManager::is_enabled( $ability->get_name() ) ) {
			return self::disabled_ability_error( $ability );
		}

		if ( $check_target_permission ) {
			$parameters        = $input['parameters'] ?? array();
			$permission_result = $ability->check_permissions( $parameters );

			if ( is_wp_error( $permission_result ) ) {
				return $permission_result;
			}
			if ( ! $permission_result ) {
				return false;
			}
		}

		if ( $enforce_oauth_scope ) {
			$scope_denial = OAuthScopeEnforcer::check( $ability );
			if ( null !== $scope_denial ) {
				return new \WP_Error(
					'insufficient_scope',
					$scope_denial['message'],
					array(
						'error'          => $scope_denial['error_code'],
						'required_scope' => $scope_denial['required_scope'],
						'reason'         => 'insufficient_scope',
					)
				);
			}
		}

		return true;
	}

	/**
	 * Build the shared disabled-ability policy error.
	 *
	 * Transport callers may reshape this WP_Error into their established MCP
	 * envelope, but the human message and machine data remain authoritative here.
	 *
	 * @param object $ability Registered WordPress ability.
	 */
	public static function disabled_ability_error( $ability ): \WP_Error {
		$permission = PermissionManager::get_permission( $ability );
		$name       = $ability->get_name();

		return new \WP_Error(
			'ability_disabled',
			sprintf(
				'Ability "%s" is disabled. It requires "%s" permission. Enable it in Settings → MCP Abilities.',
				$name,
				$permission
			),
			array(
				'error'      => 'permission_required',
				'permission' => $permission,
				'ability'    => $name,
				'enabled'    => false,
			)
		);
	}

	/**
	 * Validate user authentication and basic capabilities for execute ability.
	 *
	 * @return bool|\WP_Error True if valid, WP_Error if validation fails.
	 */
	private static function validate_user_access() {
		// Verify caller identity - ensure user is authenticated
		if ( ! is_user_logged_in() ) {
			return new \WP_Error( 'authentication_required', 'User must be authenticated to access this ability' );
		}

		// Check basic capability requirement - allow customization via filter
		$required_capability = apply_filters( 'mcp_adapter_execute_ability_capability', 'read' );
		// phpcs:ignore WordPress.WP.Capabilities.Undetermined -- Capability is determined dynamically via filter
		if ( ! current_user_can( $required_capability ) ) {
			return new \WP_Error(
				'insufficient_capability',
				sprintf( 'User lacks required capability: %s', $required_capability )
			);
		}

		return true;
	}

	/**
	 * Execute the ability execution functionality.
	 *
	 * Enforces security checks before executing any ability.
	 *
	 * @param array $input Input parameters containing ability_name and parameters.
	 *
	 * @return array Array containing execution results.
	 */
	public static function execute( $input = array() ): array {
		$ability_name = $input['ability_name'] ?? '';
		$parameters   = $input['parameters'] ?? array();

		if ( empty( $ability_name ) ) {
			return array(
				'success' => false,
				'error'   => 'Ability name is required',
			);
		}

		// Enforce security checks before execution
		// Note: WordPress will have already called check_permission, but we double-check
		// as an additional security layer for direct method calls
		$permission_check = self::check_permission( $input );
		if ( is_wp_error( $permission_check ) ) {
			$response = array(
				'success' => false,
				'error'   => $permission_check->get_error_message(),
				'error_code' => $permission_check->get_error_code(),
			);
			$data = $permission_check->get_error_data();
			if ( null !== $data ) {
				$response['error_data'] = $data;
			}
			return $response;
		}

		if ( ! $permission_check ) {
			return array(
				'success' => false,
				'error'   => 'Permission denied for ability execution',
			);
		}

		$ability = wp_get_ability( $ability_name );

		if ( ! $ability ) {
			return array(
				'success' => false,
				'error'   => "Ability '{$ability_name}' not found",
			);
		}

		// OAuth scope gate at the per-underlying dispatch (#39, #45). The outer
		// tools/call gate only sees `mcp-adapter/execute-ability`; without this
		// inner check, a token with `abilities:mcp-adapter:read` could dispatch
		// any underlying ability the WP user has caps for, bypassing scope.
		$scope_denial = OAuthScopeEnforcer::check( $ability );
		if ( null !== $scope_denial ) {
			return array(
				'success'        => false,
				'error'          => $scope_denial['message'],
				'error_code'     => $scope_denial['error_code'],
				'required_scope' => $scope_denial['required_scope'],
				'reason'         => 'insufficient_scope',
			);
		}

		try {
			// If the target ability has no input schema, pass null to avoid
			// WP core's ability_missing_input_schema validation error.
			$execute_input = empty( $ability->get_input_schema() ) ? null : $parameters;

			// Execute the ability
			$result = $ability->execute( $execute_input );

			// Check if the result is a WP_Error
			if ( is_wp_error( $result ) ) {
				$error_response = array(
					'success'    => false,
					'error'      => $result->get_error_message(),
					'error_code' => $result->get_error_code(),
				);

				$error_data = $result->get_error_data();
				if ( ! empty( $error_data ) ) {
					$error_response['error_data'] = $error_data;
				}

				return $error_response;
			}

			return array(
				'success' => true,
				'data'    => $result,
			);
		} catch ( \Throwable $e ) {
			return array(
				'success' => false,
				'error'   => $e->getMessage(),
			);
		}
	}
}
