<?php
/**
 * Knowledge Layer — Agent stored asset + scope resolution (Stage 6).
 *
 * An Agent is a stored definition binding a role, an ability scope, assigned
 * skills, and an approval policy. Stored in kl_documents under doc_type `agent`
 * (no new tables — PRINCIPLES elegant-minimal). The five proven agent modes
 * (Diagnostician, Publisher, Designer, Maintainer, Operator — the dev2
 * knowledge/boot set) ship as the bundled starter library (provenance
 * `bundled`).
 *
 * ── The Agent shape (frozen public contract; issue #17) ───────────────────────
 *   name              kebab slug (the document slug)
 *   role              persona / purpose prose (also the document body)
 *   allowed_abilities slugs and/or category wildcards (`content/*`)
 *   denied_abilities  slugs and/or wildcards — DENY WINS
 *   assigned_skills   skill slugs
 *   approval_policy   auto | ask-on-write | ask-on-destructive | read-only
 *   model             OPTIONAL model identifier the agent's runs prefer; the loop
 *                     resolves per-agent model first, then the global default
 *   fallback_models   OPTIONAL #28 fallback candidates for this agent; stored as
 *                     metadata fallback.candidates and merged over site policy
 *   budget            placeholder { max_turns, max_cost, max_tool_calls,
 *                     max_wall_seconds } — enforcement is Arc 3
 *   surfaces          admin | frontend | member | mcp (list)
 *   wp_user_binding   OPTIONAL WordPress user ID (see docs/ design note)
 *
 * ── resolve_scope() is the acceptance ─────────────────────────────────────────
 * A PURE function: given allowed + denied patterns and the live registry's known
 * slugs, it returns the concrete allowed ability-slug set = (allowed minus
 * denied), with `content/*` category wildcards expanded against the registry,
 * deny winning over allow, and unknown literal slugs flagged (reported, never
 * silently dropped). NO runtime enforcement in this lane — Arc 3 wires the
 * resolved set into the loop. The function takes the known-slug set as an
 * argument so it is testable without a live WordPress (the live wiring passes
 * `array_keys( wp_get_abilities() )`).
 *
 * Copyright (C) 2026 Influencentricity | Wicked Evolutions
 * License: GPL-2.0-or-later
 *
 * @package WickedEvolutions\AbilitiesForAI\Knowledge
 */

namespace WickedEvolutions\AbilitiesForAI\Knowledge;

use WickedEvolutions\Mycelium\Loop\ScopeMatcher;
use WickedEvolutions\Mycelium\Loop\AbilityName;
use WickedEvolutions\Mycelium\Settings\FallbackPolicy;

defined( 'ABSPATH' ) || exit;

class Agent {

	const DOC_TYPE = 'agent';

	/** Valid approval-policy values (frozen). */
	const APPROVAL_POLICIES = array( 'auto', 'ask-on-write', 'ask-on-destructive', 'read-only' );

	/** Valid surface values (frozen). */
	const SURFACES = array( 'admin', 'frontend', 'member', 'mcp' );

	/** Valid provenance values (frozen — shared vocabulary with skills). */
	const PROVENANCE = array( 'bundled', 'user', 'agent-created', 'hub' );

	/**
	 * Resolve an agent's concrete ability scope.
	 *
	 * PURE function (issue #17 acceptance). Semantics:
	 *   1. Expand `allowed_abilities`: a literal slug stays itself (flagged
	 *      `unknown` if not in $known_slugs); a `category/*` wildcard expands to
	 *      every known slug whose REGISTERED category equals `category` OR whose
	 *      slug is prefixed `category/` (the shared ScopeMatcher rule — see #35;
	 *      the category clause is what resolves namespaced natives such as
	 *      `mycelium/agents-list` from an `agents/*` wildcard); a bare `*` expands
	 *      to ALL known slugs.
	 *      A stored pre-release `mycelium/<group>/*` wildcard keeps its narrower
	 *      native-only meaning and expands only canonical `mycelium/<group>-...`
	 *      slugs, even when non-native abilities share the registered category.
	 *   2. Expand `denied_abilities` the same way (literal or wildcard). A denied
	 *      literal slug that is unknown is still honoured as a deny (deny is a
	 *      constraint, not a grant — an unknown deny narrows nothing but is not an
	 *      error and is not flagged unknown: it simply matches nothing).
	 *   3. DENY WINS: the resolved set is (expanded-allowed minus expanded-denied).
	 *   4. Unknown LITERAL allowed slugs are reported in `unknown` (a grant that
	 *      points at a slug the registry does not know — surfaced, never silently
	 *      kept in the resolved set).
	 *
	 * The optional $categories argument is the category source for the wildcard
	 * rule's category clause. Omit it (or pass null) and wildcards match by slug
	 * PREFIX only — the DOCUMENTED degraded mode (never a throw). The engine + the
	 * live abilities read it from the registry so native wildcards resolve; pure
	 * unit callers may pass an explicit slug→category map.
	 *
	 * @param array    $allowed     allowed_abilities patterns (slugs + wildcards).
	 * @param array    $denied      denied_abilities patterns (slugs + wildcards).
	 * @param string[] $known_slugs Live-registry ability slugs.
	 * @param callable|array|null $categories Category source for wildcard clause (i):
	 *        a slug→category map, a resolver callable fn(slug):category, or null for
	 *        prefix-only degraded matching. See ScopeMatcher::matches().
	 * @return array {
	 *     @type string[] resolved  Concrete granted ability slugs (sorted, unique).
	 *     @type string[] unknown   Allowed literal slugs not in the registry.
	 *     @type string[] denied    Concrete denied ability slugs that took effect.
	 * }
	 */
	public static function resolve_scope( array $allowed, array $denied, array $known_slugs, $categories = null ) {
		$known = array_values( array_unique( array_map( 'strval', $known_slugs ) ) );
		$known_index = array_fill_keys( $known, true );

		$unknown      = array();
		$allow_concrete = array();

		foreach ( $allowed as $pattern ) {
			$pattern = (string) $pattern;
			if ( '' === $pattern ) {
				continue;
			}
			$matched = self::expand_pattern( $pattern, $known, $known_index, $categories );
			if ( null === $matched ) {
				// A literal slug not in the registry: flag unknown, do not grant.
				$unknown[] = $pattern;
				continue;
			}
			foreach ( $matched as $slug ) {
				$allow_concrete[ $slug ] = true;
			}
		}

		$deny_concrete = array();
		foreach ( $denied as $pattern ) {
			$pattern = (string) $pattern;
			if ( '' === $pattern ) {
				continue;
			}
			$matched = self::expand_pattern( $pattern, $known, $known_index, $categories );
			if ( null === $matched ) {
				// Unknown literal deny matches nothing in the registry — still honour
				// it as a deny against the allow set (in case allow contained that
				// exact literal via a future-known path; here it removes that key).
				$deny_concrete[ $pattern ] = true;
				continue;
			}
			foreach ( $matched as $slug ) {
				$deny_concrete[ $slug ] = true;
			}
		}

		// DENY WINS.
		$resolved = array();
		foreach ( array_keys( $allow_concrete ) as $slug ) {
			if ( ! isset( $deny_concrete[ $slug ] ) ) {
				$resolved[] = $slug;
			}
		}

		// Denied that actually took effect (intersection with what allow granted).
		$effective_denied = array();
		foreach ( array_keys( $deny_concrete ) as $slug ) {
			if ( isset( $allow_concrete[ $slug ] ) ) {
				$effective_denied[] = $slug;
			}
		}

		sort( $resolved );
		sort( $unknown );
		sort( $effective_denied );

		return array(
			'resolved' => $resolved,
			'unknown'  => array_values( array_unique( $unknown ) ),
			'denied'   => $effective_denied,
		);
	}

	/**
	 * Expand one allow/deny pattern against the known-slug set.
	 *
	 * Bare `*` and the literal/unknown signalling are this function's own set
	 * semantics; category and canonical native-prefix wildcard decisions are
	 * delegated to the shared ScopeMatcher (issue #35) so all three matcher call
	 * sites agree. Ordinary category wildcards match by REGISTERED CATEGORY or slug
	 * PREFIX; legacy native wildcards match only their canonical native slug prefix.
	 * When $categories is null, ordinary category matching is prefix-only.
	 *
	 * @param string                    $pattern     A literal slug, a `category/*` wildcard, or `*`.
	 * @param string[]                  $known       Known slugs (ordered).
	 * @param array                     $known_index slug => true index.
	 * @param callable|array|null $categories  Category source for the wildcard rule
	 *                                                (map | callable | null). See resolve_scope().
	 * @return string[]|null Matched slugs, or null when the pattern is a LITERAL
	 *                       slug that is not in the registry (caller flags unknown).
	 */
	private static function expand_pattern( $pattern, array $known, array $known_index, $categories = null ) {
		$pattern = AbilityName::canonical( $pattern );

		// Bare `*` — every known slug.
		if ( '*' === $pattern ) {
			return $known;
		}

		// Category wildcard `category/*` or canonical legacy-native wildcard
		// `mycelium/<group>-*`. The shared matcher owns their distinct semantics;
		// this method only expands the matching set.
		if ( '/*' === substr( $pattern, -2 ) || '' !== AbilityName::native_wildcard_prefix( $pattern ) ) {
			$out = array();
			foreach ( $known as $slug ) {
				if ( ScopeMatcher::matches( $pattern, $slug, $categories ) ) {
					$out[] = $slug;
				}
			}
			// A wildcard that matches nothing is NOT unknown (the category may be
			// absent on this host) — return an empty match, not null.
			return $out;
		}

		// Literal slug.
		if ( isset( $known_index[ $pattern ] ) ) {
			return array( $pattern );
		}
		return null;
	}

	/**
	 * Import an AGENT.md document into a Document::create()-ready data array.
	 *
	 * The body is the role prose. Frontmatter carries the scope/policy fields.
	 * resolve_scope is computed at import so the resolved set + any unknown
	 * allowed slugs are stored for the cockpit (and re-derivable at any time).
	 *
	 * @param string   $raw         Raw AGENT.md text.
	 * @param string[] $known_slugs Live-registry ability slugs.
	 * @param array    $overrides   Optional slug/title/provenance/status/source.
	 * @param callable|array|null $categories Category source for wildcard resolution
	 *        (map | callable | null). null = prefix-only degraded mode. The live
	 *        agent-management abilities pass a live-registry resolver so a stored
	 *        agent's resolved_scope matches what the engine resolves at run time.
	 * @return array Data array for Document::create() (doc_type preset to 'agent').
	 */
	public static function import( $raw, array $known_slugs = array(), array $overrides = array(), $categories = null ) {
		$parsed = Frontmatter::parse( $raw );
		$fm     = $parsed['frontmatter'];
		$body   = $parsed['body'];

		$slug = $overrides['slug']
			?? ( isset( $fm['name'] ) ? (string) $fm['name'] : '' );
		$slug = sanitize_title( $slug );

		$title = $overrides['title']
			?? ( isset( $fm['name'] ) ? ucwords( str_replace( '-', ' ', (string) $fm['name'] ) ) : $slug );
		if ( '' === (string) $title ) {
			$title = $slug;
		}

		$metadata = self::build_metadata( $fm, $known_slugs, $overrides, $categories );

		return array(
			'doc_type' => self::DOC_TYPE,
			'slug'     => $slug,
			'title'    => $title,
			'excerpt'  => self::excerpt_from_role( $metadata['role'] ),
			'content'  => $body,
			'status'   => $overrides['status'] ?? 'active',
			'source'   => $overrides['source'] ?? 'ai',
			'metadata' => $metadata,
		);
	}

	/**
	 * Export a stored agent document back to a byte-faithful AGENT.md string.
	 *
	 * @param object|array $doc A Document row (object) or equivalent array.
	 * @return string
	 */
	public static function export( $doc ) {
		$doc      = (object) $doc;
		$metadata = is_array( $doc->metadata ?? null ) ? $doc->metadata : array();
		$body     = (string) ( $doc->content ?? '' );

		$fm = self::frontmatter_from_metadata( $metadata );

		return Frontmatter::serialize( $fm, $body );
	}

	/**
	 * Build the metadata array stored in kl_documents.metadata for an agent.
	 *
	 * @param array    $fm          Parsed frontmatter.
	 * @param string[] $known_slugs Live-registry ability slugs.
	 * @param array    $overrides   Optional provenance/status overrides.
	 * @param callable|array|null $categories Category source for wildcard resolution
	 *        (map | callable | null). See import().
	 * @return array
	 */
	private static function build_metadata( array $fm, array $known_slugs, array $overrides, $categories = null ) {
		$provenance = $overrides['provenance']
			?? ( isset( $fm['provenance'] ) ? (string) $fm['provenance'] : 'user' );
		if ( ! in_array( $provenance, self::PROVENANCE, true ) ) {
			$provenance = 'user';
		}

		$approval = isset( $fm['approval_policy'] ) ? (string) $fm['approval_policy'] : 'ask-on-write';
		if ( ! in_array( $approval, self::APPROVAL_POLICIES, true ) ) {
			$approval = 'ask-on-write';
		}

		$allowed = self::as_list( $fm['allowed_abilities'] ?? array() );
		$denied  = self::as_list( $fm['denied_abilities'] ?? array() );
		$scope   = self::resolve_scope( $allowed, $denied, $known_slugs, $categories );

		$surfaces = self::as_list( $fm['surfaces'] ?? array() );
		$surfaces = array_values( array_filter(
			$surfaces,
			static function ( $s ) {
				return in_array( $s, self::SURFACES, true );
			}
		) );

		$metadata = array(
			'name'              => isset( $fm['name'] ) ? (string) $fm['name'] : '',
			'role'              => isset( $fm['role'] ) ? (string) $fm['role'] : '',
			'allowed_abilities' => $allowed,
			'denied_abilities'  => $denied,
			'assigned_skills'   => self::as_list( $fm['assigned_skills'] ?? array() ),
			'approval_policy'   => $approval,
			'budget'            => self::build_budget( $fm ),
			'surfaces'          => $surfaces,
			'provenance'        => $provenance,
			// Derived scope (stored for the cockpit; re-derivable any time).
			'resolved_scope'    => $scope['resolved'],
			'unknown_abilities' => $scope['unknown'],
		);

		// model is OPTIONAL — the model this agent's runs prefer (the loop resolves
		// per-agent model first, then the global default). Only stored when present,
		// so a default-absent agent falls back to the global default setting and the
		// export round-trip of a model-less agent is byte-faithful.
		if ( isset( $fm['model'] ) && '' !== (string) $fm['model'] ) {
			$metadata['model'] = (string) $fm['model'];
		}

		// fallback_models is the AGENT.md frontmatter list shape for the stored
		// metadata key `fallback.candidates`. The fallback policy's enabled /
		// allow_free_to_paid flags remain site-level unless explicitly carried in
		// metadata by another writer; the frontmatter contract stays list-shaped to
		// match this class's deterministic YAML subset.
		if ( array_key_exists( 'fallback_models', $fm ) ) {
			$fallback = new FallbackPolicy( false, self::as_list( $fm['fallback_models'] ), false );
			$metadata['fallback'] = array(
				'candidates' => $fallback->candidates,
			);
		}

		// wp_user_binding is OPTIONAL — only stored when present (see design note).
		if ( isset( $fm['wp_user_binding'] ) && '' !== (string) $fm['wp_user_binding'] && null !== $fm['wp_user_binding'] ) {
			$metadata['wp_user_binding'] = (int) $fm['wp_user_binding'];
		} elseif ( isset( $overrides['wp_user_binding'] ) ) {
			$metadata['wp_user_binding'] = (int) $overrides['wp_user_binding'];
		}

		return $metadata;
	}

	/**
	 * Build the budget placeholder block (enforcement is Arc 3).
	 *
	 * @param array $fm
	 * @return array { max_turns: int|null, max_cost: int|float|null, max_tool_calls: int|null, max_wall_seconds: int|float|null }.
	 */
	private static function build_budget( array $fm ) {
		return array(
			'max_turns'        => isset( $fm['max_turns'] ) && '' !== (string) $fm['max_turns'] ? (int) $fm['max_turns'] : null,
			'max_cost'         => isset( $fm['max_cost'] ) && '' !== (string) $fm['max_cost'] ? $fm['max_cost'] + 0 : null,
			'max_tool_calls'   => isset( $fm['max_tool_calls'] ) && '' !== (string) $fm['max_tool_calls'] ? (int) $fm['max_tool_calls'] : null,
			'max_wall_seconds' => isset( $fm['max_wall_seconds'] ) && '' !== (string) $fm['max_wall_seconds'] ? $fm['max_wall_seconds'] + 0 : null,
		);
	}

	/**
	 * Rebuild the frontmatter array (canonical key order) from stored metadata.
	 *
	 * Only the Agent contract frontmatter keys are emitted; the derived
	 * resolved_scope / unknown_abilities are storage-only. budget flattens to its
	 * scalar caps; wp_user_binding emitted only when bound.
	 *
	 * @param array $metadata
	 * @return array
	 */
	private static function frontmatter_from_metadata( array $metadata ) {
		$fm = array(
			'name'              => (string) ( $metadata['name'] ?? '' ),
			'role'              => (string) ( $metadata['role'] ?? '' ),
			'allowed_abilities' => self::as_list( $metadata['allowed_abilities'] ?? array() ),
			'denied_abilities'  => self::as_list( $metadata['denied_abilities'] ?? array() ),
			'assigned_skills'   => self::as_list( $metadata['assigned_skills'] ?? array() ),
			'approval_policy'   => (string) ( $metadata['approval_policy'] ?? 'ask-on-write' ),
		);

		// model — emitted only when set (grouped with the behavioural config), so a
		// model-less agent round-trips byte-faithfully.
		if ( isset( $metadata['model'] ) && '' !== (string) $metadata['model'] ) {
			$fm['model'] = (string) $metadata['model'];
		}

		if ( isset( $metadata['fallback'] ) && is_array( $metadata['fallback'] ) && array_key_exists( 'candidates', $metadata['fallback'] ) ) {
			$fm['fallback_models'] = self::as_list( $metadata['fallback']['candidates'] ?? array() );
		}

		$budget = is_array( $metadata['budget'] ?? null ) ? $metadata['budget'] : array();
		if ( isset( $budget['max_turns'] ) && null !== $budget['max_turns'] ) {
			$fm['max_turns'] = (int) $budget['max_turns'];
		}
		if ( isset( $budget['max_cost'] ) && null !== $budget['max_cost'] ) {
			$fm['max_cost'] = $budget['max_cost'] + 0;
		}
		if ( isset( $budget['max_tool_calls'] ) && null !== $budget['max_tool_calls'] ) {
			$fm['max_tool_calls'] = (int) $budget['max_tool_calls'];
		}
		if ( isset( $budget['max_wall_seconds'] ) && null !== $budget['max_wall_seconds'] ) {
			$fm['max_wall_seconds'] = $budget['max_wall_seconds'] + 0;
		}

		$fm['surfaces']   = self::as_list( $metadata['surfaces'] ?? array() );
		$fm['provenance'] = (string) ( $metadata['provenance'] ?? 'user' );

		if ( isset( $metadata['wp_user_binding'] ) && null !== $metadata['wp_user_binding'] ) {
			$fm['wp_user_binding'] = (int) $metadata['wp_user_binding'];
		}

		return $fm;
	}

	/**
	 * Normalize a value to a list of strings.
	 *
	 * @param mixed $value
	 * @return string[]
	 */
	private static function as_list( $value ) {
		if ( is_array( $value ) ) {
			return array_values( array_map( 'strval', $value ) );
		}
		if ( '' === (string) $value || null === $value ) {
			return array();
		}
		return array( (string) $value );
	}

	/**
	 * First sentence/line of the role prose, as a short excerpt.
	 *
	 * @param string $role
	 * @return string
	 */
	private static function excerpt_from_role( $role ) {
		$role = trim( (string) $role );
		if ( '' === $role ) {
			return '';
		}
		$first = strtok( $role, "\n" );
		return $first ? trim( $first ) : '';
	}
}
