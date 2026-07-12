<?php
/**
 * Factory for creating the default WordPress MCP server.
 *
 * Copyright (C) 2026 Influencentricity | Wicked Evolutions
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 *
 * @package WickedEvolutions\McpAdapter
 */

declare( strict_types=1 );

namespace WickedEvolutions\McpAdapter\Servers;

use WickedEvolutions\McpAdapter\Core\McpAdapter;
use WickedEvolutions\McpAdapter\Core\McpServerConfig;
use WickedEvolutions\McpAdapter\Infrastructure\ErrorHandling\ErrorLogMcpErrorHandler;
use WickedEvolutions\McpAdapter\Infrastructure\Observability\NullMcpObservabilityHandler;
use WickedEvolutions\McpAdapter\Transport\HttpTransport;

/**
 * Factory for creating the default WordPress MCP server.
 *
 * This server automatically discovers and exposes abilities with mcp.public=true metadata:
 * - discover-abilities: Lists all publicly available WordPress abilities
 * - get-ability-info: Gets detailed information about specific abilities
 * - execute-ability: Executes WordPress abilities with provided parameters
 */
class DefaultServerFactory {

	/**
	 * Merge public ability tools into a server config without duplicate names.
	 *
	 * The default meta-tools are themselves public abilities, so a simple append
	 * registers each twice and emits startup errors. Keying by ability name keeps
	 * filter-supplied order while making discovery idempotent.
	 *
	 * @param mixed $config Default server configuration.
	 * @return array
	 */
	public static function configure_public_tools( $config ): array {
		$config = is_array( $config ) ? $config : array();
		$tools  = array();

		foreach ( (array) ( $config['tools'] ?? array() ) as $name ) {
			if ( is_string( $name ) && '' !== $name ) {
				$tools[ $name ] = true;
			}
		}

		$abilities = wp_get_abilities();
		if ( is_array( $abilities ) || $abilities instanceof \Traversable ) {
			foreach ( $abilities as $name => $ability ) {
				if ( ! $ability instanceof \WP_Ability || ! self::is_ability_mcp_public( $ability ) ) {
					continue;
				}
				$meta = $ability->get_meta();
				if ( 'tool' !== ( $meta['mcp']['type'] ?? 'tool' ) ) {
					continue;
				}
				$tools[ (string) $name ] = true;
			}
		}

		$config['tools'] = array_keys( $tools );
		return $config;
	}

	/**
	 * Create default server for WordPress MCP Adapter with WordPress filters support.
	 *
	 * This method creates a server using WordPress-specific defaults and applies
	 * WordPress filters for customization, making it perfect for use within
	 * the McpAdapter.
	 *
	 * @return void
	 */
	public static function create(): void {

		// Auto-discover resources and prompts from abilities
		$auto_discovered_resources = self::discover_abilities_by_type( 'resource' );
		$auto_discovered_prompts   = self::discover_abilities_by_type( 'prompt' );

		// WordPress-specific defaults
		$wordpress_defaults = array(
			'server_id'              => 'abilities-mcp-adapter-default-server',
			'server_route_namespace' => 'mcp',
			'server_route'           => 'abilities-mcp-adapter-default-server',
			'server_name'            => 'MCP Adapter Default Server',
			'server_description'     => '{"server":"abilities-mcp","boot_sequence":{"first_tool":"mcp-adapter/get-started","then":"follow next_action in response"}}',
			'server_version'         => defined( 'MYCELIUM_VERSION' ) ? MYCELIUM_VERSION : '0.2.0-dev.6',
			'mcp_transports'         => array( HttpTransport::class ),
			'error_handler'          => ErrorLogMcpErrorHandler::class,
			'observability_handler'  => NullMcpObservabilityHandler::class,
			'tools'                  => array(
				// Issue #87 (S3): get-started is the documented boot entrypoint
				// advertised in server_description.boot_sequence.first_tool
				// above. It must be in this allowlist or tools/call resolves to
				// -32003 Tool not found — advertised-but-unregistered. Additive,
				// no contract change (Principle 10).
				'mcp-adapter/get-started',
				'mcp-adapter/discover-abilities',
				'mcp-adapter/get-ability-info',
				'mcp-adapter/execute-ability',
				'mcp-adapter/batch-execute',
			),
			'resources'              => $auto_discovered_resources,
			'prompts'                => $auto_discovered_prompts,
		);

		// Apply WordPress filter for customization
		$config = apply_filters( 'mcp_adapter_default_server_config', $wordpress_defaults );

		// Ensure config is an array and merge with defaults
		if ( ! is_array( $config ) ) {
			$config = $wordpress_defaults;
		}
		$config = wp_parse_args( $config, $wordpress_defaults );

		// Use McpAdapter to create the server with full validation.
		$adapter       = McpAdapter::instance();
		$server_config = McpServerConfig::from_array( $config );
		$result        = $adapter->create_server_from_config( $server_config );

		// Log error if server creation failed, but don't halt execution.
		// This allows other servers to be registered even if default server fails.
		if ( ! is_wp_error( $result ) ) {
			return;
		}

		_doing_it_wrong(
			__METHOD__,
			sprintf(
				'MCP Adapter: Failed to create default server. Error: %s (Code: %s)',
				esc_html( $result->get_error_message() ),
				esc_html( (string) $result->get_error_code() )
			),
			'n.e.x.t'
		);
	}

	/**
	 * Check if an ability is publicly exposed via MCP.
	 *
	 * Discovery gate priority (XP5):
	 * 1. `show_in_rest` ability property (WordPress core standard)
	 * 2. `mcp.public` metadata flag (backward compatibility fallback)
	 *
	 * @param \WP_Ability $ability The ability object.
	 *
	 * @return bool True if publicly exposed.
	 */
	private static function is_ability_mcp_public( \WP_Ability $ability ): bool {
		// Primary gate: show_in_rest (WordPress core standard).
		if ( method_exists( $ability, 'get_show_in_rest' ) ) {
			$show_in_rest = $ability->get_show_in_rest();
			if ( null !== $show_in_rest ) {
				return (bool) $show_in_rest;
			}
		}

		// Fallback: mcp.public metadata flag.
		$meta = $ability->get_meta();
		return (bool) ( $meta['mcp']['public'] ?? false );
	}

	/**
	 * Discover abilities by MCP type.
	 *
	 * Scans all registered abilities and returns those with the specified type
	 * and public MCP exposure.
	 *
	 * @param string $type The MCP type to filter by ('tool', 'resource', or 'prompt').
	 *
	 * @return array Array of ability names matching the specified type.
	 */
	private static function discover_abilities_by_type( string $type ): array {
		$abilities = wp_get_abilities();
		$filtered  = array();

		foreach ( $abilities as $ability ) {
			$ability_name = $ability->get_name();
			$meta         = $ability->get_meta();

			// Skip if not publicly exposed (XP5: show_in_rest with mcp.public fallback).
			if ( ! self::is_ability_mcp_public( $ability ) ) {
				continue;
			}

			// Get the type (defaults to 'tool' if not specified)
			$ability_type = $meta['mcp']['type'] ?? 'tool';

			// Add to filtered list if type matches
			if ( $ability_type !== $type ) {
				continue;
			}

			$filtered[] = $ability_name;
		}

		return $filtered;
	}
}
