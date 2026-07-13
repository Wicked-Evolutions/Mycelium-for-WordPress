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

	public const KIND_SINGLE = 'single';
	public const KIND_BATCH  = 'batch';

	/**
	 * Authoritative dispatcher inventory.
	 *
	 * Canonical registry slugs are keys. Wire names are the names emitted by the
	 * MCP tools surface, where `/` is represented as `-`.
	 *
	 * @var array<string, array{wire:string,kind:string}>
	 */
	private const DISPATCHERS = array(
		'mcp-adapter/execute-ability' => array(
			'wire' => 'mcp-adapter-execute-ability',
			'kind' => self::KIND_SINGLE,
		),
		'mycelium/abilities-call' => array(
			'wire' => 'mycelium-abilities-call',
			'kind' => self::KIND_SINGLE,
		),
		'mcp-adapter/batch-execute' => array(
			'wire' => 'mcp-adapter-batch-execute',
			'kind' => self::KIND_BATCH,
		),
	);

	/**
	 * Return the inventory for parity checks and policy consumers.
	 *
	 * @return array<string, array{wire:string,kind:string}>
	 */
	public static function inventory(): array {
		return self::DISPATCHERS;
	}

	/**
	 * Resolve a canonical or MCP wire spelling to its canonical ability slug.
	 */
	public static function canonical_name( $target ): ?string {
		if ( ! is_string( $target ) || '' === $target ) {
			return null;
		}

		if ( isset( self::DISPATCHERS[ $target ] ) ) {
			return $target;
		}

		foreach ( self::DISPATCHERS as $canonical => $policy ) {
			if ( $policy['wire'] === $target ) {
				return $canonical;
			}
		}

		return null;
	}

	/** Return the dispatcher kind, or null for an ordinary ability. */
	public static function kind( $target ): ?string {
		$canonical = self::canonical_name( $target );
		return null === $canonical ? null : self::DISPATCHERS[ $canonical ]['kind'];
	}

	/** Whether the value is any canonical or MCP wire dispatcher spelling. */
	public static function is_dispatcher( $target ): bool {
		return null !== self::canonical_name( $target );
	}

	/**
	 * Reject a nested dispatcher without inspecting its potentially recursive payload.
	 *
	 * @param mixed $target Ability slug or MCP tool name.
	 * @return true|\WP_Error
	 */
	public static function check_target( $target ) {
		if ( ! self::is_dispatcher( $target ) ) {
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
