<?php
/**
 * Loop — PreconditionStore: session-ordering precondition rules (Stage 7b).
 *
 * The buildable remainder of Abilities for AI exploration #119: rules expressible
 * as "ability X requires ability Y earlier in THIS session." The canonical example
 * is "no destructive delete in a category unless a corresponding read/get ran
 * first" — the agent must look before it deletes. The MECHANISM is shipped here;
 * the RULE LIBRARY is deliberately not invented (the brief: ship the mechanism +
 * maybe one safe example rule, flagged — no rule library).
 *
 * ── Storage choice (same family as GrantStore) ────────────────────────────────
 * A dedicated `precondition-rule` doc_type over kl_documents — NO new tables. A
 * rule is operator-curated content (Knowledge Layer content), queried per-turn by
 * the gate, independent of any one agent. Same reasoning as the approval-grant
 * doc_type: independent lifecycle, clean operator CRUD surface, round-trip-safe
 * scalar metadata.
 *
 * ── Conservative default (binding) ────────────────────────────────────────────
 * NO rules defined = NO extra gating. The gate only blocks a call when a rule's
 * `target` pattern matches the call AND its `prerequisite` has NOT run earlier in
 * the session. An empty store gates nothing — the mechanism never invents a
 * constraint the operator did not author.
 *
 * Rule shape (`metadata`):
 *   {
 *     target:       <pattern>   the ability the rule guards (literal or category/*)
 *     prerequisite: <pattern>   the ability that must have run first (literal or category/*)
 *     scope:        agent_slug? optional — when set, the rule applies only to that
 *                               agent; absent/empty = applies to every agent.
 *   }
 *
 * Evaluation: given the session's executed-so-far ability slugs, a rule is
 * SATISFIED when no `target` is being attempted, OR a matching `prerequisite`
 * already ran; UNSATISFIED otherwise. `requirement_for()` returns the first
 * unsatisfied rule for a call (the gate turns that into a DENY with a typed
 * reason), or null when every applicable rule is satisfied.
 *
 * Persistence is OPTIONAL and gated exactly like GrantStore / TranscriptStore.
 *
 * Copyright (C) 2026 Influencentricity | Wicked Evolutions
 * License: GPL-2.0-or-later
 *
 * @package WickedEvolutions\Mycelium\Loop
 */

namespace WickedEvolutions\Mycelium\Loop;

use WickedEvolutions\AbilitiesForAI\Knowledge\Document;

defined( 'ABSPATH' ) || exit;

final class PreconditionStore {

	const DOC_TYPE = 'precondition-rule';

	/**
	 * Category source for the shared ScopeMatcher (issue #35). A rule's `target`
	 * or `prerequisite` `category/*` pattern matches a call whose REGISTERED
	 * category is `category` OR whose slug is prefixed `category/`. Defaults to a
	 * live-registry resolver so a rule targeting `agents/*` gates namespaced
	 * natives; degrades to prefix-only when no registry is present — never a fatal.
	 *
	 * @var callable|array
	 */
	private $category_resolver;

	/** @var array|\WP_Error|null Request-local active-rule cache shared across instances. */
	private static $rules_cache = null;

	/** @var string|null Database/table scope owning the request-local cache. */
	private static $rules_cache_scope = null;

	/**
	 * @param callable|array|null $category_resolver Optional injected category
	 *        source (a resolver callable fn(slug):category, or a slug→category
	 *        map). Defaults to ScopeMatcher::live_category_resolver() — the seam
	 *        the ENGINE path uses to always supply categories.
	 */
	public function __construct( $category_resolver = null ) {
		$this->category_resolver = null !== $category_resolver
			? $category_resolver
			: ScopeMatcher::live_category_resolver();
	}

	/**
	 * Whether precondition rules can be read on this host.
	 *
	 * @return bool
	 */
	public function available() {
		return class_exists( Document::class )
			&& isset( $GLOBALS['wpdb'] ) && is_object( $GLOBALS['wpdb'] );
	}

	/**
	 * The first unsatisfied precondition for a call, or null when none applies.
	 *
	 * Conservative: with no rules (or no applicable rule), returns null = no
	 * gating. A rule applies when its `target` pattern matches the call's ability
	 * and its `scope` is empty or equals the agent. An applicable rule is
	 * unsatisfied when no executed-so-far slug matches its `prerequisite`.
	 *
	 * @param string   $agent_slug The agent making the call.
	 * @param string   $ability    The requested ability slug.
	 * @param string[] $executed   Ability slugs already executed this session.
	 * @return array|null|\WP_Error { target, prerequisite } of the first
	 *         unsatisfied rule, null when none applies, or an error when the
	 *         persistent store cannot be read.
	 */
	public function requirement_for( $agent_slug, $ability, array $executed ) {
		$rules = $this->all_rules();
		if ( is_wp_error( $rules ) ) {
			return $rules;
		}
		if ( empty( $rules ) ) {
			return null; // no rules = no gating.
		}

		foreach ( $rules as $rule ) {
			$scope = (string) ( $rule['scope'] ?? '' );
			if ( '' !== $scope && $scope !== (string) $agent_slug ) {
				continue; // rule scoped to a different agent.
			}
			if ( ! $this->pattern_matches( $rule['target'], (string) $ability ) ) {
				continue; // rule does not guard this call.
			}
			if ( ! $this->prerequisite_met( $rule['prerequisite'], $executed ) ) {
				return array(
					'target'       => (string) $rule['target'],
					'prerequisite' => (string) $rule['prerequisite'],
				);
			}
		}
		return null;
	}

	/**
	 * Install the single shipped EXAMPLE rule (flagged), idempotently.
	 *
	 * "A destructive delete requires a read earlier in the session" — look before
	 * you delete. This is the ONLY rule Mycelium ships; it is NOT installed
	 * automatically (no rule library is invented). An operator (or a test) calls
	 * this deliberately. The rule guards the supplied category's `delete` ability,
	 * requiring its `get` ability to have run earlier — patterns here are literal or
	 * category-wildcard, so the example takes the category from the caller and gates
	 * exactly the surface the operator intends.
	 *
	 * @param string $category  The category to guard (e.g. 'content').
	 * @param array  $overrides Optional { scope } to bind the rule to one agent.
	 * @return object|null The created rule document, or null when unavailable.
	 */
	public function install_example_delete_after_read_rule( $category, array $overrides = array() ) {
		if ( ! $this->available() ) {
			return null;
		}
		$category = (string) $category;
		$target   = $category . '/delete';
		$prereq   = $category . '/get';
		$scope    = isset( $overrides['scope'] ) ? (string) $overrides['scope'] : '';

		$metadata = array(
			'target'       => $target,
			'prerequisite' => $prereq,
			'scope'        => $scope,
		);
		$slug = $this->slug_for( $target, $prereq, $scope );

		$existing = Document::find_by_slug( self::DOC_TYPE, $slug );
		if ( $existing ) {
			return $existing; // idempotent.
		}

		$result = Document::create( array(
			'doc_type' => self::DOC_TYPE,
			'slug'     => $slug,
			'title'    => 'Example: ' . $target . ' requires ' . $prereq,
			'excerpt'  => 'Look before you delete (' . $category . ').',
			'content'  => "# Precondition rule (example)\n\n- Target: {$target}\n- Requires: {$prereq} earlier in the session\n",
			'status'   => 'active',
			'source'   => 'operator',
			'metadata' => $metadata,
		) );
		if ( is_object( $result ) && ! is_wp_error( $result ) ) {
			$this->invalidate_rules_cache();
			return $result;
		}
		return null;
	}

	/**
	 * All active precondition rules, decoded to plain arrays.
	 *
	 * @return array[]|\WP_Error [{ target, prerequisite, scope }], or an error
	 *         when the persistent store cannot be read.
	 */
	public function all_rules() {
		if ( ! $this->available() ) {
			return array();
		}
		$this->ensure_cache_scope();
		if ( null !== self::$rules_cache ) {
			return self::$rules_cache;
		}

		$items = Document::read_runtime_documents( array(
			'doc_type' => self::DOC_TYPE,
			'status'   => 'active',
		) );
		if ( is_wp_error( $items ) ) {
			return self::$rules_cache = $this->read_error( 'list_preconditions' );
		}

		$out = array();
		foreach ( $items as $doc ) {
			if ( ! isset( $doc->metadata ) || ! is_array( $doc->metadata ) ) {
				return self::$rules_cache = $this->read_error( 'decode_precondition' );
			}
			$meta   = $doc->metadata;
			$target = (string) ( $meta['target'] ?? '' );
			$prereq = (string) ( $meta['prerequisite'] ?? '' );
			if ( '' === $target || '' === $prereq ) {
				return self::$rules_cache = $this->read_error( 'validate_precondition' );
			}
			$out[] = array(
				'target'       => $target,
				'prerequisite' => $prereq,
				'scope'        => (string) ( $meta['scope'] ?? '' ),
			);
		}
		self::$rules_cache = $out;
		return $out;
	}

	/** @return void */
	private function invalidate_rules_cache() {
		$this->ensure_cache_scope();
		self::$rules_cache = null;
	}

	/** @return void */
	private function ensure_cache_scope() {
		global $wpdb;
		$scope = is_object( $wpdb ) ? spl_object_id( $wpdb ) . ':' . Document::table() : '';
		if ( self::$rules_cache_scope !== $scope ) {
			self::$rules_cache       = null;
			self::$rules_cache_scope = $scope;
		}
	}

	/**
	 * Build a stable, non-sensitive storage read error.
	 *
	 * @param string $operation Failed read operation.
	 * @return \WP_Error
	 */
	private function read_error( $operation ) {
		return new \WP_Error(
			'mycelium_precondition_store_unreadable',
			'Precondition controls could not be read.',
			array( 'operation' => (string) $operation )
		);
	}

	/**
	 * Whether any executed slug satisfies a prerequisite pattern.
	 *
	 * @param string   $prerequisite Literal slug or `category/*` wildcard.
	 * @param string[] $executed     Executed-so-far slugs.
	 * @return bool
	 */
	private function prerequisite_met( $prerequisite, array $executed ) {
		foreach ( $executed as $slug ) {
			if ( $this->pattern_matches( (string) $prerequisite, (string) $slug ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a rule pattern (literal or `category/*`) matches an ability slug.
	 *
	 * Delegates to the shared ScopeMatcher (issue #35): a `category/*` wildcard
	 * matches by REGISTERED CATEGORY (via $this->category_resolver) OR by slug
	 * PREFIX. Superset-only; degrades to prefix-only without a registry.
	 *
	 * @param string $pattern
	 * @param string $ability
	 * @return bool
	 */
	private function pattern_matches( $pattern, $ability ) {
		return ScopeMatcher::matches( $pattern, $ability, $this->category_resolver );
	}

	/**
	 * @param string $target
	 * @param string $prerequisite
	 * @param string $scope
	 * @return string
	 */
	private function slug_for( $target, $prerequisite, $scope ) {
		$stem = 'precond-' . $target . '-needs-' . $prerequisite . ( '' !== $scope ? '-' . $scope : '' );
		$stem = str_replace( array( '/', '*' ), array( '--', 'all' ), $stem );
		return function_exists( 'sanitize_title' ) ? sanitize_title( $stem ) : strtolower( $stem );
	}
}
