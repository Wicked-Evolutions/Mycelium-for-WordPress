<?php
/**
 * OAuth scope catalog — single source of truth for all scope strings.
 *
 * Naming: abilities:<category>:<op>  (three-segment, abilities: root namespace).
 * Source: Appendix A of DESIGN — OAuth 2.1 in the Adapter 2026-04-27.
 *
 * ── DECLARED ADAPTER-SUBSYSTEM DIVERGENCE (Slot 6, issue #14) ──────────────
 * This file is intentionally NOT byte-identical to the alpha adapter. It is the
 * single pre-ratified exception to the adapter's byte-preservation invariant:
 * `all_scopes()` is now DERIVED at runtime (classification overlay ∪ live ability
 * registry) instead of the hand-maintained module arrays the alpha shipped. The
 * derived catalog is provably equivalent to the alpha's catalog for the no-live-
 * registry floor (124 scopes, identical set) and only adds live vendor categories
 * on top — the #115 drift class (the #101 `site` / #102 `surecart-ecommerce`
 * misses) cannot recur. Reviewed, reasoned, reviewer-bound. The divergence is
 * isolated to this file; scope ENFORCEMENT call sites are untouched.
 *
 * Copyright (C) 2026 Wicked Evolutions
 * License: GPL-2.0-or-later
 *
 * @package WickedEvolutions\McpAdapter\Auth\OAuth
 */

declare( strict_types=1 );

namespace WickedEvolutions\McpAdapter\Auth\OAuth;

/**
 * Registry of all valid OAuth scope strings and enforcement rules.
 */
final class ScopeRegistry {

	/**
	 * Scopes that MUST be explicitly granted — never implied by umbrella grants.
	 * These map to Bucket 1/2/3 redaction territory + admin-only WP caps.
	 */
	public const SENSITIVE_SCOPES = [
		'abilities:settings:read',
		'abilities:settings:write',
		'abilities:settings:delete',
		'abilities:users:read',
		'abilities:users:write',
		'abilities:users:delete',
		'abilities:filesystem:read',
		'abilities:filesystem:write',
		'abilities:filesystem:delete',
		'abilities:plugins:read',
		'abilities:plugins:write',
		'abilities:plugins:delete',
		'abilities:cron:read',
		'abilities:cron:write',
		'abilities:cron:delete',
		'abilities:multisite:read',
		'abilities:multisite:write',
		'abilities:multisite:delete',
		'abilities:themes:read',
		'abilities:themes:write',
		'abilities:themes:delete',
		'abilities:rewrite:read',
		'abilities:rewrite:write',
		'abilities:rewrite:delete',
	];

	/**
	 * Umbrella scopes and what they imply (excludes sensitive scopes by design).
	 * Key = umbrella scope, value = array of implied non-sensitive scopes.
	 */
	public const UMBRELLA_IMPLICATIONS = [
		'abilities:read'   => [
			'abilities:content:read',
			'abilities:taxonomies:read',
			'abilities:media:read',
			'abilities:menus:read',
			'abilities:blocks:read',
			'abilities:patterns:read',
			'abilities:meta:read',
			'abilities:comments:read',
			'abilities:revisions:read',
			'abilities:cache:read',
			'abilities:knowledge:read',
			'abilities:rest:read',
			'abilities:site-health:read',
			'abilities:diagnostic:read',
			'abilities:editorial:read',
			'abilities:site:read',
			'abilities:mcp-adapter:read',
		],
		'abilities:write'  => [
			'abilities:content:write',
			'abilities:taxonomies:write',
			'abilities:media:write',
			'abilities:menus:write',
			'abilities:blocks:write',
			'abilities:patterns:write',
			'abilities:meta:write',
			'abilities:comments:write',
			'abilities:cache:write',
			'abilities:knowledge:write',
			'abilities:mcp-adapter:write',
			// Sensitive scopes intentionally excluded.
		],
		'abilities:delete' => [
			'abilities:content:delete',
			'abilities:taxonomies:delete',
			'abilities:media:delete',
			'abilities:menus:delete',
			'abilities:patterns:delete',
			'abilities:meta:delete',
			'abilities:comments:delete',
			'abilities:revisions:delete',
			'abilities:knowledge:delete',
			// Sensitive delete scopes intentionally excluded.
		],
	];

	/**
	 * ── Slot 6 (issue #14): the classification OVERLAY ───────────────────────
	 *
	 * The scope CATALOG is no longer a hand-maintained list of module arrays. It
	 * is DERIVED at runtime from the union of (a) the categories below — the OAuth
	 * governance policy floor, which IS a deliberate security decision and stays
	 * declared here — and (b) the categories the live ability registry actually
	 * surfaces (see {@see self::scope_catalog()}). A category present in the live
	 * registry but absent from this overlay is NOT dropped: it gets a defensive
	 * explicit-grant scope group (read/write/delete, outside the umbrellas), the
	 * vendor-positive default — a vendor we have not met yet is grantable, just not
	 * auto-implied. The CI coverage-drift test ({@see ScopeCoverageDriftTest})
	 * guarantees every registered public category is grantable, intentionally
	 * mapped, or explicitly non-OAuth, so a new category cannot ship unmapped.
	 *
	 * This replaces the #115 class (hand-maintained all_scopes drifting from the
	 * live registry — the #101 `site` and #102 `surecart-ecommerce` misses).
	 */

	/**
	 * Non-sensitive categories — read/write/delete scopes, covered by the global
	 * umbrellas (abilities:read / :write / :delete). The everyday WordPress
	 * content surfaces.
	 */
	public const NON_SENSITIVE_CATEGORIES = [
		'content', 'taxonomies', 'media', 'menus', 'blocks', 'patterns',
		'meta', 'comments', 'revisions', 'cache', 'knowledge',
	];

	/**
	 * Read-only categories — only `:read` exists (no write/delete abilities are
	 * registered). Covered by the abilities:read umbrella.
	 */
	public const READ_ONLY_CATEGORIES = [ 'rest', 'site-health', 'diagnostic', 'editorial', 'site' ];

	/**
	 * Sensitive categories — read/write/delete scopes that are NEVER implied by an
	 * umbrella (admin-territory WP caps + redaction buckets). Explicit grant only.
	 * Kept in sync with {@see self::SENSITIVE_SCOPES}.
	 */
	public const SENSITIVE_CATEGORIES = [
		'settings', 'users', 'filesystem', 'plugins', 'cron', 'multisite', 'themes', 'rewrite',
	];

	/**
	 * Suite categories — third-party / Fluent product surfaces. read/write/delete
	 * scopes, explicit per-suite grant (NOT covered by the global umbrellas). This
	 * is also the DEFAULT classification for any unknown live-registry category
	 * (vendor-positive): a category we do not classify gets suite-style scopes.
	 */
	public const SUITE_CATEGORIES = [
		// Third-party vendor suites.
		'spectra', 'presto-player', 'surecart', 'surecart-ecommerce', 'astra',
		// Fluent per-module categories (#74) + the cross-module category.
		'fluent-crm', 'fluent-community', 'fluent-forms', 'fluent-support',
		'fluent-boards', 'fluent-booking', 'fluent-smtp', 'fluent-auth',
		'fluent-snippets', 'fluent-messaging', 'fluent-cart', 'fluent-affiliate',
		'fluent-player', 'fluent',
	];

	/**
	 * The adapter's own control-plane category — read + write scopes only (no
	 * delete control-plane scope), in the umbrellas. Always present (the registry
	 * always carries the adapter meta-abilities).
	 */
	public const ADAPTER_CATEGORY = 'mcp-adapter';

	/** All valid scope strings (dynamic — built from catalog). */
	private static ?array $all_scopes = null;

	/**
	 * Validate that every scope in $requested is a known, valid scope string.
	 *
	 * @param array $requested
	 * @return array Invalid scope strings (empty = all valid).
	 */
	public static function unknown_scopes( array $requested ): array {
		$known = self::all_scopes();
		return array_values( array_filter( $requested, fn( $s ) => ! in_array( $s, $known, true ) ) );
	}

	/**
	 * Expand umbrella scopes to their constituent non-sensitive scopes.
	 * Does NOT expand sensitive scopes — those must be explicitly granted.
	 *
	 * @param array $scopes Raw scope list (may contain umbrella scopes).
	 * @return array Deduplicated, expanded scope list.
	 */
	public static function expand( array $scopes ): array {
		$expanded = [];
		foreach ( $scopes as $scope ) {
			$expanded[] = $scope;
			if ( isset( self::UMBRELLA_IMPLICATIONS[ $scope ] ) ) {
				$expanded = array_merge( $expanded, self::UMBRELLA_IMPLICATIONS[ $scope ] );
			}
		}
		return array_values( array_unique( $expanded ) );
	}

	/**
	 * Whether a scope is sensitive (requires explicit grant, never implied).
	 */
	public static function is_sensitive( string $scope ): bool {
		return in_array( $scope, self::SENSITIVE_SCOPES, true );
	}

	/**
	 * All valid scope strings — DERIVED at runtime (Slot 6, issue #14).
	 *
	 * Built from {@see self::scope_catalog()} over the union of the classification
	 * overlay and the live ability registry. Cached because it is hot on every
	 * OAuth request; the cache resolves the live registry ONCE per request.
	 */
	public static function all_scopes(): array {
		if ( self::$all_scopes !== null ) {
			return self::$all_scopes;
		}
		self::$all_scopes = self::scope_catalog( self::derived_categories() );
		return self::$all_scopes;
	}

	/**
	 * The category set the catalog is built over: the classification overlay's
	 * declared categories UNION the categories the live ability registry surfaces.
	 *
	 * The overlay is the policy floor (the scopes that exist by design — keeps the
	 * catalog stable under an empty unit-test registry and guarantees the
	 * governance categories are always grantable). The live registry adds any
	 * vendor category not yet classified (vendor-positive defensive grant).
	 *
	 * @return string[] Sorted, unique category slugs.
	 */
	private static function derived_categories(): array {
		$overlay = array_merge(
			self::NON_SENSITIVE_CATEGORIES,
			self::READ_ONLY_CATEGORIES,
			self::SENSITIVE_CATEGORIES,
			self::SUITE_CATEGORIES,
			[ self::ADAPTER_CATEGORY ]
		);

		// The live registry — categories the running site actually surfaces. Empty
		// under the unit-test bootstrap (no abilities registered), which is why the
		// overlay is unioned in: the catalog stays stable off a live site.
		$live = self::categories_from_registry();

		$categories = array();
		foreach ( array_merge( $overlay, $live ) as $slug ) {
			$slug = strtolower( trim( (string) $slug ) );
			if ( '' === $slug ) {
				continue; // empty category -> mcp-adapter fallback at enforce time.
			}
			$categories[ $slug ] = true;
		}

		$out = array_keys( $categories );
		sort( $out );
		return $out;
	}

	/**
	 * Build the scope catalog for a given category set, applying the classification
	 * overlay per category.
	 *
	 * Operation set per classification:
	 *   - read-only category   -> :read only.
	 *   - adapter category      -> :read + :write (control-plane; no delete scope).
	 *   - everything else       -> :read + :write + :delete (non-sensitive,
	 *                              sensitive, suite, AND unknown vendor categories —
	 *                              the vendor-positive default).
	 *
	 * The non-sensitive/sensitive/suite distinction does NOT change which OP scopes
	 * exist — it governs UMBRELLA implication + the sensitive-grant rule (see
	 * {@see self::UMBRELLA_IMPLICATIONS} and {@see self::is_sensitive()}), not the
	 * catalog shape. An unknown category is treated as suite-style: full r/w/d, no
	 * umbrella implication (it is not in UMBRELLA_IMPLICATIONS), explicit grant.
	 *
	 * @param string[] $categories Category slugs to build scopes for.
	 * @return string[] Unique scope strings, including the three global umbrellas.
	 */
	private static function scope_catalog( array $categories ): array {
		$scopes = [ 'abilities:read', 'abilities:write', 'abilities:delete' ];

		$read_only = array_flip( self::READ_ONLY_CATEGORIES );

		foreach ( $categories as $cat ) {
			if ( self::ADAPTER_CATEGORY === $cat ) {
				$scopes[] = "abilities:{$cat}:read";
				$scopes[] = "abilities:{$cat}:write";
				continue;
			}
			$scopes[] = "abilities:{$cat}:read";
			if ( isset( $read_only[ $cat ] ) ) {
				continue; // read-only category: no write/delete scope.
			}
			$scopes[] = "abilities:{$cat}:write";
			$scopes[] = "abilities:{$cat}:delete";
		}

		return array_values( array_unique( $scopes ) );
	}

	/**
	 * Categories the OAuth scope enforcer would derive `abilities:<category>:<op>`
	 * from for the given ability list.
	 *
	 * Drives the coverage-test side of Principle 9 ("Scope Coverage Is
	 * Derived Or Coverage-Tested") — the {@see \WickedEvolutions\McpAdapter\Tests\Unit\Auth\OAuth\ScopeCoverageDriftTest}
	 * compares the categories surfaced by the live registry (via this helper
	 * over `wp_get_abilities()` or a captured snapshot) against
	 * {@see self::all_scopes()} and fails on any unmapped category. The CI
	 * test is the actual safeguard against another `site` (#101) /
	 * `surecart-ecommerce` (#102) — manual scope-list maintenance alone is
	 * the drift this principle prevents.
	 *
	 * Categories that resolve to the empty string fall back to `mcp-adapter`
	 * at scope-derivation time (see {@see OAuthScopeEnforcer::category_segment()}).
	 * The helper preserves the empty bucket as `''` here so the drift test
	 * can flag empty-category abilities explicitly rather than silently
	 * masking them as `mcp-adapter`.
	 *
	 * @param iterable<int|string,object>|null $abilities Optional ability iterable
	 *        (each must respond to `get_category()` / `get_meta()` / `get_name()`).
	 *        Defaults to `wp_get_abilities()` when available; an empty array when
	 *        the WP Abilities API isn't loaded (unit-test stubs handle this).
	 * @return string[] Sorted, deduplicated list of category slugs.
	 */
	public static function categories_from_registry( ?iterable $abilities = null ): array {
		if ( null === $abilities ) {
			if ( ! function_exists( 'wp_get_abilities' ) ) {
				return array();
			}
			$abilities = wp_get_abilities();
			if ( ! is_array( $abilities ) && ! ( $abilities instanceof \Traversable ) ) {
				return array();
			}
		}

		$categories = array();
		foreach ( $abilities as $ability ) {
			if ( ! is_object( $ability ) || ! method_exists( $ability, 'get_category' ) ) {
				continue;
			}
			$slug              = strtolower( trim( (string) $ability->get_category() ) );
			$categories[ $slug ] = true;
		}

		$out = array_keys( $categories );
		sort( $out );
		return $out;
	}

	/**
	 * Whether the given category has at least one scope of any operation
	 * (`:read` / `:write` / `:delete`) registered.
	 *
	 * Used by the drift test to surface unmapped categories.
	 */
	public static function has_category_coverage( string $category ): bool {
		$category = strtolower( trim( $category ) );
		if ( '' === $category ) {
			// Empty category falls back to `mcp-adapter` at enforce time;
			// `mcp-adapter` is always present in the registry.
			return true;
		}
		$prefix = 'abilities:' . $category . ':';
		foreach ( self::all_scopes() as $scope ) {
			if ( 0 === strncmp( $scope, $prefix, strlen( $prefix ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Test-only seam — clears the cached `all_scopes()` list so a test that
	 * needs to assert build-from-scratch behaviour can do so. Production
	 * code never calls this; the cache exists because `all_scopes()` is hot
	 * on every OAuth request.
	 *
	 * @internal
	 */
	public static function reset_cache_for_testing(): void {
		self::$all_scopes = null;
	}
}
