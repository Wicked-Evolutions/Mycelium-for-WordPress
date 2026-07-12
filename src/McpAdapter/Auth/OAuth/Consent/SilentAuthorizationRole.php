<?php
/**
 * Resolve the role that a silent authorization may safely preserve.
 *
 * Copyright (C) 2026 Wicked Evolutions
 * License: GPL-2.0-or-later
 *
 * @package WickedEvolutions\McpAdapter\Auth\OAuth\Consent
 */

declare( strict_types=1 );

namespace WickedEvolutions\McpAdapter\Auth\OAuth\Consent;

/**
 * Pure fail-closed policy for reusing a prior selected-role downgrade.
 */
final class SilentAuthorizationRole {

	/**
	 * @param array{scopes:string[],selected_role:?string}|null $prior_grant
	 * @param string[] $current_roles
	 */
	public static function resolve( ?array $prior_grant, array $current_roles ): ?string {
		$role = $prior_grant['selected_role'] ?? null;
		if ( ! is_string( $role ) || '' === $role ) {
			return null;
		}
		return in_array( $role, $current_roles, true ) ? $role : null;
	}
}
