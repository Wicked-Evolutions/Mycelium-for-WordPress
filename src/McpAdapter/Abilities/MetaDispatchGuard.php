<?php
/**
 * Guard against recursive MCP meta-dispatch.
 *
 * Copyright (C) 2026 Influencentricity | Wicked Evolutions
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 *
 * @package WickedEvolutions\McpAdapter
 */

declare( strict_types=1 );

namespace WickedEvolutions\McpAdapter\Abilities;

/**
 * Rejects a meta-dispatcher when it is used as another dispatcher's target.
 */
final class MetaDispatchGuard {

	/** @var array<string, true> */
	private const META_TARGETS = array(
		'mcp-adapter/execute-ability' => true,
		'mcp-adapter-execute-ability' => true,
		'mycelium/abilities-call'      => true,
		'mycelium-abilities-call'      => true,
		'mcp-adapter/batch-execute'   => true,
		'mcp-adapter-batch-execute'   => true,
	);

	/**
	 * Reject a nested dispatcher without inspecting its potentially recursive payload.
	 *
	 * @param mixed $target Ability slug or MCP tool name.
	 * @return true|\WP_Error
	 */
	public static function check_target( $target ) {
		if ( ! is_string( $target ) || ! isset( self::META_TARGETS[ $target ] ) ) {
			return true;
		}

		return new \WP_Error(
			'nested_meta_dispatch',
			'MCP meta-dispatch tools cannot target another meta-dispatch tool.',
			array(
				'reason' => 'nested_meta_dispatch',
				'target' => $target,
			)
		);
	}
}
