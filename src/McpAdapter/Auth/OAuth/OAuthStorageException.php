<?php
/**
 * Typed failure raised when OAuth persistence cannot complete atomically.
 *
 * Copyright (C) 2026 Wicked Evolutions
 * License: GPL-2.0-or-later
 *
 * @package WickedEvolutions\McpAdapter\Auth\OAuth
 */

declare( strict_types=1 );

namespace WickedEvolutions\McpAdapter\Auth\OAuth;

/**
 * Carries a stable operation code without exposing database details to clients.
 */
final class OAuthStorageException extends \RuntimeException {

	public function __construct(
		public readonly string $operation,
		public readonly string $database_error = '',
		?\Throwable $previous = null
	) {
		parent::__construct( 'OAuth storage operation failed: ' . $operation, 0, $previous );
	}

	/** Build an exception from wpdb without exposing its error publicly. */
	public static function from_wpdb( string $operation, object $wpdb, ?\Throwable $previous = null ): self {
		$database_error = isset( $wpdb->last_error ) ? (string) $wpdb->last_error : '';
		return new self( $operation, $database_error, $previous );
	}
}
