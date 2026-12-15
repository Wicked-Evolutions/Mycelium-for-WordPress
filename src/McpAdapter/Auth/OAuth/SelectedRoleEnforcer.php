<?php
/**
 * Selected-role capability downgrade for OAuth-bound requests (#88).
 *
 * When a multi-role operator picks a single role at the consent screen
 * (Appendix H.4.5 role switcher), that choice is persisted on the auth-code
 * → access-token → refresh-token chain and surfaced via OAuthRequestContext::
 * selected_role(). This enforcer wires the persisted role into WordPress'
 * capability resolution: for the OAuth-bound user on this request, only
 * WordPress grants supported by the chosen role survive. All other users
 * on the same request and all non-OAuth requests pass through untouched.
 *
 * Why a `user_has_cap` filter instead of mutating $current_user->roles /
 * allcaps directly: this is request-scoped, reversible, and orthogonal to
 * code that reads the user object directly. Selected-role is an OAuth-
 * session concept, not a user-record concept — `$user->roles` continues to
 * reflect the operator's actual roles on their underlying user record.
 *
 * Lookup is via wp_roles()->roles[$role]['capabilities'] by default;
 * a callable can be injected for tests.
 *
 * Copyright (C) 2026 Wicked Evolutions
 * License: GPL-2.0-or-later
 *
 * @package WickedEvolutions\McpAdapter\Auth\OAuth
 */

declare( strict_types=1 );

namespace WickedEvolutions\McpAdapter\Auth\OAuth;

/**
 * Apply the OAuthRequestContext-supplied selected_role as a cap downgrade.
 */
final class SelectedRoleEnforcer {

	/**
	 * Optional resolver injected by tests.
	 *
	 * Signature: (string $role_slug): array<string, bool>
	 *
	 * Production path uses {@see default_role_capabilities()} which reads
	 * {@see wp_roles()}.
	 */
	private static $resolver = null;

	/**
	 * Inject a custom role-capabilities resolver. Tests only.
	 *
	 * @param callable|null $resolver Pass null to restore the default.
	 */
	public static function set_resolver( ?callable $resolver ): void {
		self::$resolver = $resolver;
	}

	/**
	 * `user_has_cap` filter handler.
	 *
	 * Filter signature (WP core):
	 *   apply_filters( 'user_has_cap', $allcaps, $caps, $args, $user )
	 *
	 * Pass-through paths (in order):
	 *   1. Not an OAuth request — request was authenticated by a non-Bearer
	 *      mechanism (cookie, application password, etc.); selected_role does
	 *      not apply.
	 *   2. selected_role is empty — the token carries no role restriction.
	 *   3. The user being checked is not the OAuth-bound user — defensive
	 *      guard for code that does cap checks against arbitrary users
	 *      (e.g. admin UI checking another user's caps); we never downgrade
	 *      a user that did not authenticate via this token.
	 *
	 * On the downgrade path, evaluate core's derived grants on the narrowed
	 * role capabilities. Earlier filters, explicit denials and the normal
	 * WordPress meta-capability checks still restrict the result.
	 *
	 * @param array         $allcaps All caps the user is asserted to have.
	 * @param array         $caps    Capabilities required for this check.
	 * @param array         $args    Original args to current_user_can / similar.
	 * @param object|\WP_User|null $user  The user being checked.
	 * @return array
	 */
	public static function apply( $allcaps, $caps, $args, $user ): array {
		if ( ! is_array( $allcaps ) ) {
			$allcaps = array();
		}

		if ( ! OAuthRequestContext::is_oauth_request() ) {
			return $allcaps;
		}

		$role = OAuthRequestContext::selected_role();
		if ( '' === $role ) {
			return $allcaps;
		}

		$bound_user_id = OAuthRequestContext::user_id();
		if ( null === $bound_user_id ) {
			return $allcaps;
		}

		$checked_user_id = self::user_id_from( $user );
		if ( null === $checked_user_id || $checked_user_id !== $bound_user_id ) {
			return $allcaps;
		}

		$role_caps = self::role_capabilities( $role );
		if ( ! $role_caps ) {
			return array();
		}

		$granted     = array_filter( $allcaps );
		$is_denied   = static fn( $grant ): bool => ! $grant;
		$denied      = array_filter( $role_caps, $is_denied );
		// Core may set a derived grant to true over a stored explicit denial.
		foreach ( array( $user->allcaps ?? null, $user->caps ?? null ) as $stored_caps ) {
			if ( is_array( $stored_caps ) ) {
				$denied += array_filter( $stored_caps, $is_denied );
			}
		}

		$scoped = array_diff_key( array_intersect_key( $role_caps, $granted ), $denied );
		if ( ! $scoped ) {
			return array();
		}

		// Core's earlier callbacks saw the user's combined roles. Evaluate the
		// same grant rules using only prerequisites from the selected role.
		if ( self::core_grant_filter_is_active( 'wp_maybe_grant_install_languages_cap' ) ) {
			$scoped = wp_maybe_grant_install_languages_cap( $scoped );
		}
		if ( self::core_grant_filter_is_active( 'wp_maybe_grant_resume_extensions_caps' ) ) {
			$scoped = wp_maybe_grant_resume_extensions_caps( $scoped );
		}
		if ( is_object( $user ) && self::core_grant_filter_is_active( 'wp_maybe_grant_site_health_caps' ) ) {
			$scoped = wp_maybe_grant_site_health_caps( $scoped, $caps, $args, $user );
		}

		// Keep earlier removals and denials, including on derived grants.
		return array_diff_key( array_intersect_key( $scoped, $granted ), $denied );
	}

	/** Respect sites that remove one of the default WordPress grant callbacks. */
	private static function core_grant_filter_is_active( string $callback ): bool {
		return function_exists( $callback )
			&& function_exists( 'has_filter' )
			&& false !== has_filter( 'user_has_cap', $callback );
	}

	/**
	 * Resolve a role slug to its capability map ([cap_name => bool]).
	 *
	 * Returns an empty map when the role is unknown — defensive: an unknown
	 * role results in zero caps rather than full caps. An OAuth request bound
	 * to an unknown selected_role should fail closed.
	 */
	public static function role_capabilities( string $role_slug ): array {
		if ( '' === $role_slug ) {
			return array();
		}
		if ( null !== self::$resolver ) {
			$caps = call_user_func( self::$resolver, $role_slug );
			return is_array( $caps ) ? $caps : array();
		}
		return self::default_role_capabilities( $role_slug );
	}

	/**
	 * Default resolver: read the role's capabilities from wp_roles().
	 *
	 * Returns an empty array when wp_roles() is unavailable (CLI bootstrap
	 * or test environment without the function defined) or the role is
	 * unknown — fail-closed semantics.
	 */
	private static function default_role_capabilities( string $role_slug ): array {
		if ( ! function_exists( 'wp_roles' ) ) {
			return array();
		}
		$roles = wp_roles();
		if ( ! is_object( $roles ) || empty( $roles->roles[ $role_slug ]['capabilities'] ) ) {
			return array();
		}
		$caps = $roles->roles[ $role_slug ]['capabilities'];
		return is_array( $caps ) ? $caps : array();
	}

	/** Best-effort extraction of the user ID from the filter's `$user` argument. */
	private static function user_id_from( $user ): ?int {
		if ( is_object( $user ) && isset( $user->ID ) ) {
			return (int) $user->ID;
		}
		if ( is_numeric( $user ) ) {
			return (int) $user;
		}
		return null;
	}
}
