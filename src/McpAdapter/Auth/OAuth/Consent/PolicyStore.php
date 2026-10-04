<?php
/**
 * Per-site OAuth consent policy storage.
 *
 * Phase 3 introduces one policy field: `consent_max_silent_days` (Appendix
 * H.2.4 — long-lived auto-approve cap). Default 365 days. Operator-overridable
 * either via WP option (admin UI) or via the `abilities_oauth_consent_max_silent_days`
 * filter, mirroring the option+filter pattern Phase 1 uses for TTL knobs.
 *
 * Copyright (C) 2026 Wicked Evolutions
 * License: GPL-2.0-or-later
 *
 * @package WickedEvolutions\McpAdapter\Auth\OAuth\Consent
 */

declare( strict_types=1 );

namespace WickedEvolutions\McpAdapter\Auth\OAuth\Consent;

/**
 * Read consent policy values with sane defaults and filter overrides.
 */
final class PolicyStore {

	/** Site-default renewal policy option. */
	public const OPTION_RENEWAL_POLICY = 'abilities_oauth_renewal_policy_v1';

	public const DEFAULT_ACCESS_TTL = 86400;
	public const DEFAULT_REFRESH_TIMEOUT = 7776000;
	public const MIN_ACCESS_TTL = 300;
	public const MAX_ACCESS_TTL = 7776000;
	public const MIN_REFRESH_TIMEOUT = 3600;
	public const MAX_REFRESH_TIMEOUT = 63072000;
	public const MAX_DEADLINE_DAYS = 730;

	/** WP option name for the silent-cap override. */
	public const OPTION_SILENT_DAYS = 'abilities_oauth_consent_max_silent_days';

	/** Default silent cap per Appendix H.2.4. */
	public const DEFAULT_SILENT_DAYS = 365;

	/** Hard floor — re-prompts more than once a day are operator hostile. */
	public const MIN_SILENT_DAYS = 1;

	/** Hard ceiling — beyond two years a re-confirmation is mandatory. */
	public const MAX_SILENT_DAYS = 730;

	/**
	 * Resolve the silent-cap in days.
	 *
	 * Resolution order:
	 *   1. Filter override (`abilities_oauth_consent_max_silent_days`) — wins if non-empty integer.
	 *   2. WP option (admin-set).
	 *   3. {@see DEFAULT_SILENT_DAYS}.
	 *
	 * The result is clamped to [MIN_SILENT_DAYS, MAX_SILENT_DAYS].
	 */
	public static function consent_max_silent_days(): int {
		$option = (int) get_option( self::OPTION_SILENT_DAYS, self::DEFAULT_SILENT_DAYS );
		if ( $option <= 0 ) {
			$option = self::DEFAULT_SILENT_DAYS;
		}

		$filtered = (int) apply_filters( self::OPTION_SILENT_DAYS, $option );
		if ( $filtered <= 0 ) {
			$filtered = $option;
		}

		return self::clamp( $filtered );
	}

	/** Clamp a candidate value to the supported range. */
	public static function clamp( int $days ): int {
		if ( $days < self::MIN_SILENT_DAYS ) {
			return self::MIN_SILENT_DAYS;
		}
		if ( $days > self::MAX_SILENT_DAYS ) {
			return self::MAX_SILENT_DAYS;
		}
		return $days;
	}

	/**
	 * Return the validated site defaults. Developer filters are deliberately
	 * applied by TokenStore with the per-grant context, after these values.
	 *
	 * @return array{access_ttl_seconds:int,refresh_token_timeout_seconds:int,authorization_deadline_days:int}
	 */
	public static function renewal_policy(): array {
		$raw = get_option( self::OPTION_RENEWAL_POLICY, array() );
		$raw = is_array( $raw ) ? $raw : array();
		$access = self::option_integer( $raw['access_ttl_seconds'] ?? null, self::DEFAULT_ACCESS_TTL, self::MIN_ACCESS_TTL, self::MAX_ACCESS_TTL );
		$refresh = self::option_integer( $raw['refresh_token_timeout_seconds'] ?? null, self::DEFAULT_REFRESH_TIMEOUT, self::MIN_REFRESH_TIMEOUT, self::MAX_REFRESH_TIMEOUT );
		$deadline = self::option_integer( $raw['authorization_deadline_days'] ?? null, 0, 0, self::MAX_DEADLINE_DAYS );
		return array(
			'access_ttl_seconds' => $access,
			'refresh_token_timeout_seconds' => $refresh,
			'authorization_deadline_days' => $deadline,
		);
	}

	/** Return a stable UTC deadline for a new interactive authorization. */
	public static function new_authorization_deadline( ?int $now = null ): ?string {
		$days = self::renewal_policy()['authorization_deadline_days'];
		if ( 0 === $days ) {
			return null;
		}
		$now = $now ?? time();
		return gmdate( 'Y-m-d H:i:s', $now + ( $days * DAY_IN_SECONDS ) );
	}

	private static function option_integer( mixed $value, int $fallback, int $min, int $max ): int {
		if ( ! is_int( $value ) && ! ( is_string( $value ) && preg_match( '/^\d+$/', $value ) ) ) {
			return $fallback;
		}
		$value = (int) $value;
		return $value >= $min && $value <= $max ? $value : $fallback;
	}
}
