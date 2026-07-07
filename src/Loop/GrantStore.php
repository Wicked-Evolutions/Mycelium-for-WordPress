<?php
/**
 * Loop — GrantStore: remembered approval decisions (Stage 7b).
 *
 * The persistence behind the "approvals-with-memory" gate (the Wayland
 * learned-permissions pattern). When an operator approves or denies an ability
 * for an agent, that decision is REMEMBERED so the next turn does not re-ask: a
 * remembered ALLOW short-circuits the DEFER (the call proceeds without a human),
 * a remembered DENY is enforced (the call never executes).
 *
 * ── Storage choice (the brief's flagged judgement call) ───────────────────────
 * A dedicated `approval-grant` doc_type over the existing kl_documents table —
 * NOT agent metadata. NO new tables (PRINCIPLES elegant-minimal), same pattern as
 * skill / agent / transcript. The reasoning:
 *
 *   1. A grant is an independent lifecycle entity — the OPERATOR creates and
 *      revokes it, the gate queries it per-turn. It is not part of the agent's
 *      authored definition, so it must not live in the agent document.
 *   2. The agent document has revisions + locking; BUNDLED agents are LOCKED and
 *      `Document::update()` rejects a locked doc — an operator could not record a
 *      grant against a bundled agent if grants lived in agent metadata. A separate
 *      doc_type sidesteps this entirely.
 *   3. The operator-facing approvals/* abilities map cleanly onto Document CRUD
 *      (list / grant=create / revoke=archive), no bespoke storage surface.
 *   4. Every field is a plain scalar/string — round-trip-safe through the metadata
 *      JSON column (verified by the Document model's encode/decode).
 *
 * Matching semantics mirror the scope resolver through the shared ScopeMatcher
 * (issue #35): a grant's `ability` is a literal slug or a `category/*` wildcard.
 * A `category/*` wildcard matches a call whose REGISTERED category is `category`
 * OR whose slug is prefixed `category/` — so a remembered `agents/*` decision
 * resolves the three-segment natives (`mycelium/agents/*`), degrading to
 * prefix-only when no registry is present. DENY WINS over ALLOW when both match.
 * Grants are scoped to one agent (by `agent_slug`); a `*` agent scope is intentionally
 * NOT supported (a grant is always for a named agent — no privileged-agent
 * concept, consistent with the multiple-site posture's no-privileged-entity rule).
 *
 * Persistence is OPTIONAL and gated exactly like TranscriptStore: with no Document
 * service / no $wpdb (a host before the Arc 2 migration, or a pure-unit context),
 * available() is false and the gate falls back to its policy-only decision — a
 * remembered decision simply does not exist, never a fatal.
 *
 * Copyright (C) 2026 Influencentricity | Wicked Evolutions
 * License: GPL-2.0-or-later
 *
 * @package WickedEvolutions\Mycelium\Loop
 */

namespace WickedEvolutions\Mycelium\Loop;

use WickedEvolutions\AbilitiesForAI\Knowledge\Document;

defined( 'ABSPATH' ) || exit;

final class GrantStore {

	const DOC_TYPE = 'approval-grant';

	const ALLOW = 'allow';
	const DENY  = 'deny';

	/**
	 * Category source for the shared ScopeMatcher (issue #35). A `category/*`
	 * grant pattern matches a call whose REGISTERED category is `category` OR whose
	 * slug is prefixed `category/`. Defaults to a live-registry resolver so a
	 * remembered `agents/*` deny resolves the three-segment natives (e.g.
	 * `mycelium/agents/update`) at run time; degrades to prefix-only when the
	 * registry is absent (a pure-unit context) — never a fatal.
	 *
	 * @var callable|array
	 */
	private $category_resolver;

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
	 * Whether remembered grants can be read/written on this host.
	 *
	 * @return bool
	 */
	public function available() {
		return class_exists( Document::class )
			&& isset( $GLOBALS['wpdb'] ) && is_object( $GLOBALS['wpdb'] );
	}

	/**
	 * The remembered decision for a call, or null when none is remembered.
	 *
	 * Loads every active grant for the agent, then matches the call's ability
	 * against each grant's pattern (literal or `category/*`). DENY WINS: if any
	 * matching grant denies, the result is DENY regardless of allows.
	 *
	 * @param string $agent_slug The agent the call belongs to.
	 * @param string $ability    The requested ability slug.
	 * @return string|null self::ALLOW | self::DENY, or null when nothing matches.
	 */
	public function decision_for( $agent_slug, $ability ) {
		$grants = $this->grants_for_agent( (string) $agent_slug );
		if ( empty( $grants ) ) {
			return null;
		}

		$matched_allow = false;
		foreach ( $grants as $grant ) {
			if ( ! $this->pattern_matches( $grant['ability'], (string) $ability ) ) {
				continue;
			}
			if ( self::DENY === $grant['decision'] ) {
				return self::DENY; // deny wins — short-circuit.
			}
			if ( self::ALLOW === $grant['decision'] ) {
				$matched_allow = true;
			}
		}

		return $matched_allow ? self::ALLOW : null;
	}

	/**
	 * Record (or update) a remembered decision for an agent + ability pattern.
	 *
	 * A grant is keyed by (agent_slug, ability pattern): re-granting the same pair
	 * with a different decision updates the existing grant (so an operator can flip
	 * a remembered allow to a deny without accumulating contradictory grants).
	 *
	 * @param string $agent_slug Named agent the grant is for.
	 * @param string $ability    Literal slug or `category/*` wildcard.
	 * @param string $decision   self::ALLOW | self::DENY.
	 * @param array  $extra       Optional { created_by, note }.
	 * @return object|null The created/updated grant document, or null when unavailable.
	 */
	public function grant( $agent_slug, $ability, $decision, array $extra = array() ) {
		if ( ! $this->available() ) {
			return null;
		}

		$agent_slug = (string) $agent_slug;
		$ability    = (string) $ability;
		$decision   = self::DENY === $decision ? self::DENY : self::ALLOW;
		$slug       = $this->slug_for( $agent_slug, $ability );

		$metadata = array(
			'agent_slug' => $agent_slug,
			'ability'    => $ability,
			'decision'   => $decision,
			'created_by' => isset( $extra['created_by'] ) ? (int) $extra['created_by'] : 0,
			'note'       => isset( $extra['note'] ) ? (string) $extra['note'] : '',
		);

		$existing = Document::find_by_slug( self::DOC_TYPE, $slug );
		if ( $existing && isset( $existing->id ) ) {
			$result = Document::update( (int) $existing->id, array(
				'status'         => 'active',
				'metadata'       => $metadata,
				'change_summary' => 'Updated remembered approval decision.',
			) );
			return is_object( $result ) ? $result : null;
		}

		$result = Document::create( array(
			'doc_type' => self::DOC_TYPE,
			'slug'     => $slug,
			'title'    => $this->title_for( $agent_slug, $ability, $decision ),
			'excerpt'  => $decision . ': ' . $ability,
			'content'  => $this->render_body( $agent_slug, $ability, $decision, $metadata ),
			'status'   => 'active',
			'source'   => 'operator',
			'metadata' => $metadata,
		) );
		return is_object( $result ) ? $result : null;
	}

	/**
	 * Revoke a remembered decision (soft-delete → archived; the gate ignores
	 * archived grants because grants_for_agent() lists status=active only).
	 *
	 * @param string $agent_slug
	 * @param string $ability
	 * @return bool True when a grant was found and archived.
	 */
	public function revoke( $agent_slug, $ability ) {
		if ( ! $this->available() ) {
			return false;
		}
		$slug     = $this->slug_for( (string) $agent_slug, (string) $ability );
		$existing = Document::find_by_slug( self::DOC_TYPE, $slug );
		if ( ! $existing || ! isset( $existing->id ) ) {
			return false;
		}
		$result = Document::archive( (int) $existing->id );
		return true === $result;
	}

	/**
	 * List the active remembered grants for an agent (decoded to plain arrays).
	 *
	 * @param string $agent_slug
	 * @return array[] [{ agent_slug, ability, decision }]
	 */
	public function grants_for_agent( $agent_slug ) {
		if ( ! $this->available() ) {
			return array();
		}

		$page  = Document::list_documents( array(
			'doc_type' => self::DOC_TYPE,
			'status'   => 'active',
			'per_page' => 100,
		) );
		$items = is_array( $page['items'] ?? null ) ? $page['items'] : array();

		$out = array();
		foreach ( $items as $row ) {
			// list_documents() does not select metadata; re-fetch the full row so
			// the decoded metadata (the match fields) is available.
			$doc = isset( $row->id ) ? Document::find( (int) $row->id ) : null;
			if ( ! $doc || ! isset( $doc->metadata ) || ! is_array( $doc->metadata ) ) {
				continue;
			}
			$meta = $doc->metadata;
			if ( (string) ( $meta['agent_slug'] ?? '' ) !== (string) $agent_slug ) {
				continue;
			}
			$out[] = array(
				'agent_slug' => (string) ( $meta['agent_slug'] ?? '' ),
				'ability'    => (string) ( $meta['ability'] ?? '' ),
				'decision'   => self::DENY === ( $meta['decision'] ?? '' ) ? self::DENY : self::ALLOW,
			);
		}
		return $out;
	}

	/**
	 * Whether a grant pattern (literal or `category/*`) matches an ability slug.
	 *
	 * Delegates to the shared ScopeMatcher (issue #35): a `category/*` wildcard
	 * matches by REGISTERED CATEGORY (via $this->category_resolver) OR by slug
	 * PREFIX. Superset-only — every pre-#35 prefix match still matches; the
	 * category clause additionally resolves the three-segment natives. With no
	 * registry (degraded mode) matching is prefix-only.
	 *
	 * @param string $pattern Grant ability pattern.
	 * @param string $ability Requested ability slug.
	 * @return bool
	 */
	private function pattern_matches( $pattern, $ability ) {
		return ScopeMatcher::matches( $pattern, $ability, $this->category_resolver );
	}

	/**
	 * Deterministic slug for an (agent, ability-pattern) grant.
	 *
	 * @param string $agent_slug
	 * @param string $ability
	 * @return string
	 */
	private function slug_for( $agent_slug, $ability ) {
		$stem = 'grant-' . $agent_slug . '-' . str_replace( array( '/', '*' ), array( '--', 'all' ), $ability );
		return function_exists( 'sanitize_title' ) ? sanitize_title( $stem ) : strtolower( $stem );
	}

	/**
	 * @param string $agent_slug
	 * @param string $ability
	 * @param string $decision
	 * @return string
	 */
	private function title_for( $agent_slug, $ability, $decision ) {
		return trim( $agent_slug . ' — ' . $decision . ' ' . $ability );
	}

	/**
	 * @param string $agent_slug
	 * @param string $ability
	 * @param string $decision
	 * @param array  $metadata
	 * @return string
	 */
	private function render_body( $agent_slug, $ability, $decision, array $metadata ) {
		$lines   = array();
		$lines[] = '# Remembered approval decision';
		$lines[] = '';
		$lines[] = '- Agent: ' . $agent_slug;
		$lines[] = '- Ability: ' . $ability;
		$lines[] = '- Decision: ' . $decision;
		if ( '' !== (string) ( $metadata['note'] ?? '' ) ) {
			$lines[] = '- Note: ' . (string) $metadata['note'];
		}
		return implode( "\n", $lines ) . "\n";
	}
}
