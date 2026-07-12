<?php
/**
 * Loop — ScopeMatcher: the ONE category-wildcard matcher (issue #35).
 *
 * Before this class the same "does pattern P match slug S?" logic lived, copied
 * byte-for-byte, in THREE places — Agent::resolve_scope (scope wildcards),
 * GrantStore (remembered allow/deny patterns), and PreconditionStore (rule target
 * patterns). All three implemented a `<name>/*` wildcard as a pure SLUG-PREFIX
 * test (`0 === strpos( $slug, "<name>/" )`). That was correct while native slugs
 * originally used category-prefixed names (`agents/list`), but the C1 rename
 * moved them under the `mycelium` namespace (`mycelium/agents-list`), so a
 * `agents/*` wildcard — whose intent is "every ability in the AGENTS category" —
 * stopped resolving the very natives it names. The category and the first slug
 * segment are no longer the same string, and prefix matching conflated them.
 *
 * ── Ordinary category wildcard semantics (superset-only) ─────────────────────
 * A `<name>/*` category wildcard matches a slug S when EITHER:
 *
 *   (i)  S's REGISTERED category equals `<name>`  — the authoritative signal
 *        (`WP_Ability::get_category()`); this is what resumes native wildcards
 *        (`agents/*` → `mycelium/agents-list`, whose registered category is
 *        `agents`), and
 *   (ii) S has the string prefix `<name>/`        — the legacy, byte-identical
 *        path; every match that resolved before this fix still resolves.
 *
 * The result is a strict SUPERSET of the old prefix-only behaviour: nothing that
 * matched before stops matching (clause ii preserves it), and the ONLY additions
 * are slugs whose registered category is exactly `<name>`. It never resolves MORE
 * than (category ∪ prefix): a `<name>/*` wildcard cannot reach a slug that is
 * neither in category `<name>` nor prefixed `<name>/`. For every wildcard whose
 * category already equals its first segment (vendor `fluent-crm/*`, shipped
 * `content/*`) clauses (i) and (ii) select the identical slug set, so those
 * results are byte-identical to before.
 *
 * A stored pre-release native wildcard (`mycelium/<group>/*`) is different: its
 * original meaning was the native slug group only. AbilityName canonicalises it
 * to the internal pattern `mycelium/<group>-*`, which matches that canonical slug
 * prefix and never the registered category. This prevents, for example, a legacy
 * `mycelium/settings/*` grant from reaching unrelated `settings/update` abilities
 * merely because both are registered in the `settings` category.
 *
 * A literal (non-wildcard) pattern matches by exact string equality, unchanged.
 * A bare `*` is NOT special-cased here — the historical call sites never passed
 * one to their per-slug matcher (Agent handles `*` in its own set-expansion, and
 * the grant/precondition stores only ever store `literal | <name>/*` patterns), so
 * `matches( '*', $slug )` yields `'*' === $slug` exactly as the three copies did.
 *
 * ── Degraded mode (documented, never fatal) ───────────────────────────────────
 * Clause (i) needs to know a slug's registered category. Where that is
 * unavailable — a pure-unit context, or the abilities registry not yet booted —
 * the resolver returns '' and matching falls back to clause (ii) PREFIX-ONLY. This
 * is the DOCUMENTED degraded mode: it is never a throw and never a fatal, it
 * simply cannot resolve an ordinary category wildcard where the category differs
 * from the slug prefix until a live registry is present. Canonical native-prefix
 * wildcards do not need category metadata. The ENGINE path always supplies
 * categories via live_category_resolver(), so runtime scope resolution is never
 * degraded.
 *
 * The category source is passed in (a slug→category map, or a resolver callable,
 * or null for degraded) so the matcher stays a PURE function of its arguments —
 * testable without a live WordPress. Only live_category_resolver() reaches for the
 * registry, and it degrades gracefully when the registry is absent.
 *
 * Copyright (C) 2026 Influencentricity | Wicked Evolutions
 * License: GPL-2.0-or-later
 *
 * @package WickedEvolutions\Mycelium\Loop
 */

namespace WickedEvolutions\Mycelium\Loop;

defined( 'ABSPATH' ) || exit;

final class ScopeMatcher {

	/**
	 * Whether a scope pattern matches a single ability slug.
	 *
	 * Pattern forms:
	 *   `<name>/*`  — CATEGORY WILDCARD. Matches when S's registered category is
	 *                 `<name>` (clause i, needs $category_of), OR S is prefixed
	 *                 `<name>/` (clause ii, always available). Superset-only.
	 *   `mycelium/<native-group>-*` — canonical legacy-native wildcard. Matches
	 *                 only the corresponding canonical native slug prefix.
	 *   `<literal>` — exact slug equality after pre-release native-name migration.
	 *   '' (empty)  — never matches (returns false), mirroring the three historical
	 *                 copies which all short-circuited an empty pattern.
	 *
	 * @param string                    $pattern     A literal, category wildcard, or native wildcard.
	 * @param string                    $slug        The ability slug to test.
	 * @param callable|array|null $category_of A category source used by clause (i):
	 *        - callable  fn( string $slug ): string   — returns the registered
	 *          category for a slug, '' when unknown;
	 *        - array     [ slug => category, ... ]     — a slug→category map;
	 *        - null      DEGRADED MODE — clause (i) is skipped, prefix-only matching.
	 * @return bool True when the pattern matches the slug.
	 */
	public static function matches( $pattern, $slug, $category_of = null ) {
		$pattern = AbilityName::canonical( $pattern );
		$slug    = AbilityName::canonical( $slug );

		if ( '' === $pattern ) {
			return false;
		}

		// A pre-release `mycelium/<group>/*` meant the native group, not every
		// ability sharing its registered category. Its canonical `-*` form is an
		// internal prefix wildcard and deliberately bypasses category matching.
		$native_prefix = AbilityName::native_wildcard_prefix( $pattern );
		if ( '' !== $native_prefix ) {
			return 0 === strpos( $slug, $native_prefix );
		}

		// Category wildcard `<name>/*`.
		if ( '/*' === substr( $pattern, -2 ) ) {
			$name = substr( $pattern, 0, -2 );

			// (ii) PREFIX — the byte-identical legacy path; also the degraded mode.
			// Checked first so a match here is provably indistinguishable from the
			// pre-fix behaviour.
			if ( 0 === strpos( $slug, $name . '/' ) ) {
				return true;
			}

			// (i) REGISTERED CATEGORY — lets ordinary category wildcards reach
			// namespaced native slugs whose string prefix differs from the category.
			// Only ever ADDS matches (superset); guarded so an unknown/empty
			// category never matches an empty-name wildcard.
			if ( null !== $category_of ) {
				$category = self::resolve_category( $slug, $category_of );
				if ( '' !== $category && $category === $name ) {
					return true;
				}
			}

			return false;
		}

		// Literal slug — exact equality (unchanged).
		return $pattern === $slug;
	}

	/**
	 * Resolve a slug's registered category from a category source.
	 *
	 * Normalises the three accepted shapes of $category_of. An absent slug (map
	 * miss) or a null source yields '' — the caller treats '' as "unknown category"
	 * and falls back to prefix-only matching (degraded mode).
	 *
	 * @param string                    $slug
	 * @param callable|array|null $category_of See matches().
	 * @return string The registered category, or '' when unknown.
	 */
	private static function resolve_category( $slug, $category_of ) {
		if ( is_array( $category_of ) ) {
			return isset( $category_of[ $slug ] ) ? (string) $category_of[ $slug ] : '';
		}
		if ( is_callable( $category_of ) ) {
			return (string) call_user_func( $category_of, $slug );
		}
		return '';
	}

	/**
	 * A memoising resolver over the LIVE abilities registry.
	 *
	 * Returns a closure `fn( string $slug ): string` that answers a slug's
	 * registered category from `wp_get_abilities()`, building the slug→category map
	 * ONCE on first use and reusing it thereafter. When the registry is unavailable
	 * (WordPress absent / not booted) the map is empty and every lookup returns '' —
	 * the graceful degraded mode. This is the seam the ENGINE path uses so scope
	 * resolution against the live registry is never degraded.
	 *
	 * @return callable fn( string $slug ): string
	 */
	public static function live_category_resolver() {
		$map = null; // Lazily built on first lookup, then reused.
		return static function ( $slug ) use ( &$map ) {
			if ( null === $map ) {
				$map = self::build_live_category_map();
			}
			return isset( $map[ $slug ] ) ? (string) $map[ $slug ] : '';
		};
	}

	/**
	 * Build a slug→category map from the live abilities registry.
	 *
	 * Robust to both shapes `wp_get_abilities()` can yield:
	 *   - a `WP_Ability`-like object exposing `get_category()` (live WordPress);
	 *   - a plain args array carrying a `category` key (the unit-test registry).
	 *
	 * @return array<string,string> slug => registered category. Empty when the
	 *         registry function is unavailable or returns a non-array.
	 */
	public static function build_live_category_map() {
		if ( ! function_exists( 'wp_get_abilities' ) ) {
			return array();
		}
		$abilities = wp_get_abilities();
		if ( ! is_array( $abilities ) ) {
			return array();
		}

		$map = array();
		foreach ( $abilities as $slug => $ability ) {
			$map[ (string) $slug ] = self::category_of_ability( $ability );
		}
		return $map;
	}

	/**
	 * Read a single ability's registered category, tolerating both registry shapes.
	 *
	 * @param mixed $ability A WP_Ability-like object or a plain args array.
	 * @return string The registered category, or '' when it cannot be read.
	 */
	private static function category_of_ability( $ability ) {
		if ( is_object( $ability ) && method_exists( $ability, 'get_category' ) ) {
			return (string) $ability->get_category();
		}
		if ( is_array( $ability ) && isset( $ability['category'] ) ) {
			return (string) $ability['category'];
		}
		return '';
	}
}
