<?php
/**
 * Find the most recent active token's scope set for a (client_id, user_id)
 * pair. Used to compute "previously granted" for the consent decision.
 *
 * Direct DB query — intentionally bypasses object cache, since stale data
 * here would cause incorrect auto-approve routing.
 *
 * Copyright (C) 2026 Wicked Evolutions
 * License: GPL-2.0-or-later
 *
 * @package WickedEvolutions\McpAdapter\Auth\OAuth\Consent
 */

declare( strict_types=1 );

namespace WickedEvolutions\McpAdapter\Auth\OAuth\Consent;

/**
 * Read previously-granted scopes from kl_oauth_tokens.
 */
final class PriorGrantLookup {

	/**
	 * Return deadline evidence for a silent authorization. The latest row is
	 * selected before validity checks so an expired/revoked newer grant cannot
	 * fall back to an older unlimited grant.
	 *
	 * @return array{eligible:bool,deadline:?string}|null
	 */
	public static function deadline_evidence_for_silent( string $client_id, int $user_id ): ?array {
		global $wpdb;
		$table = $wpdb->prefix . 'kl_oauth_tokens';
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT revoked, expires_at, authorization_expires_at FROM `{$table}`
				 WHERE client_id = %s AND user_id = %d
				 ORDER BY created_at DESC, id DESC LIMIT 1",
				$client_id,
				$user_id
			)
		);
		if ( ( isset( $wpdb->last_error ) && '' !== (string) $wpdb->last_error ) || ! $row || ! empty( $row->revoked ) ) {
			return null;
		}
		$now = time();
		$expires = self::utc_timestamp( (string) ( $row->expires_at ?? '' ) );
		if ( null === $expires || $expires <= $now ) {
			return null;
		}
		$deadline = $row->authorization_expires_at ?? null;
		if ( null !== $deadline ) {
			$parsed = self::utc_timestamp( (string) $deadline );
			if ( null === $parsed || $parsed <= $now ) {
				return null;
			}
		}
		return array( 'eligible' => true, 'deadline' => null === $deadline ? null : (string) $deadline );
	}

	/** Strictly parse a persisted UTC DATETIME. */
	private static function utc_timestamp( string $value ): ?int {
		$date = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $value, new \DateTimeZone( 'UTC' ) );
		$errors = \DateTimeImmutable::getLastErrors();
		if ( false === $date || ( is_array( $errors ) && ( 0 !== $errors['warning_count'] || 0 !== $errors['error_count'] ) ) || $date->format( 'Y-m-d H:i:s' ) !== $value ) {
			return null;
		}
		return $date->getTimestamp();
	}

	/**
	 * Return the latest active grant, including the role required for safe silent authorization.
	 *
	 * A missing/empty selected_role is represented as null. Callers must route
	 * that case back through interactive consent rather than silently restoring
	 * the user's aggregate capabilities.
	 *
	 * @return array{scopes:string[],selected_role:?string}|null
	 */
	public static function grant_for( string $client_id, int $user_id ): ?array {
		global $wpdb;

		$table = $wpdb->prefix . 'kl_oauth_tokens';
		$row   = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT scope, selected_role FROM `{$table}`
				 WHERE client_id = %s AND user_id = %d AND revoked = 0
				 ORDER BY created_at DESC
				 LIMIT 1",
				$client_id,
				$user_id
			)
		);

		if ( ! $row ) {
			return null;
		}

		$scope = isset( $row->scope ) ? (string) $row->scope : '';
		$role  = isset( $row->selected_role ) && '' !== (string) $row->selected_role
			? (string) $row->selected_role
			: null;

		return array(
			'scopes'        => '' === $scope ? array() : array_values( array_filter( explode( ' ', $scope ) ) ),
			'selected_role' => $role,
		);
	}

	/**
	 * Return the scope set of the most recent non-revoked, non-expired
	 * access token for this (client_id, user_id), or empty array if none.
	 *
	 * Even an expired token counts as "previously granted scopes" for the
	 * scope-diff classification — what matters is whether the operator has
	 * ever consented to those scopes for this client. Expiry alone does not
	 * un-grant. (Revocation does.)
	 *
	 * @return string[]
	 */
	public static function scopes_for( string $client_id, int $user_id ): array {
		$grant = self::grant_for( $client_id, $user_id );
		return $grant['scopes'] ?? array();
	}
}
