<?php
/**
 * Knowledge Layer — Skill document service (Stage 6).
 *
 * A Skill is a first-class stored asset: a markdown document with YAML
 * frontmatter, stored in kl_documents under doc_type `skill` (no new tables —
 * PRINCIPLES elegant-minimal). Both reference platforms independently chose this
 * convergent shape (issue #17); it is Obsidian-compatible by construction.
 *
 * ── The convergent Skill frontmatter (frozen public contract; issue #17) ──────
 *   name               kebab slug (the document slug)
 *   description        one-line description
 *   when_to_use        when an agent should reach for this skill
 *   required_abilities ability-slug list — MUST resolve against the live registry
 *   required_permissions read/write/delete levels implied by required_abilities
 *   provenance         bundled | user | agent-created | hub
 *   version            semver-ish string
 *   author             OPTIONAL
 *   tags               OPTIONAL list
 *   related_skills     OPTIONAL list of skill slugs
 * Body = the procedure in prose.
 *
 * ── Round-trip is the acceptance ──────────────────────────────────────────────
 * import( $raw ) parses the file into { frontmatter, body, slug, title, ... }
 * ready for Document::create(); export( $doc ) reconstructs the SKILL.md byte-
 * faithfully via Frontmatter::serialize(). A body-only file (the 7 alpha seeded
 * skills, which carry no frontmatter) round-trips byte-for-byte: import stores
 * the body verbatim with an empty frontmatter, export returns the body verbatim.
 *
 * ── Unresolved required_abilities: flag, never reject ─────────────────────────
 * A skill naming ability slugs the registry does not (yet) know is STORED and
 * MARKED unresolved (metadata.unresolved_abilities + metadata.resolved=false),
 * never rejected — pioneering-mindset: do not block what the registry has not
 * met yet (a skill may target an ability a not-yet-installed module provides).
 *
 * ── Curation metadata (the curator pattern; metadata, no new columns) ─────────
 *   use_count int · last_used_at string|null · state active|stale|archived ·
 *   pinned bool. Stored in the kl_documents.metadata JSON, alongside the
 *   frontmatter fields. NOTE the `state` curation field is distinct from the
 *   kl_documents.status COLUMN (active|draft|seed|archived): status is the
 *   storage lifecycle the existing model owns; state is the curator's view. They
 *   are kept separate deliberately (flagged in the Stage 6 design note).
 *
 * Copyright (C) 2026 Influencentricity | Wicked Evolutions
 * License: GPL-2.0-or-later
 *
 * @package WickedEvolutions\AbilitiesForAI\Knowledge
 */

namespace WickedEvolutions\AbilitiesForAI\Knowledge;

defined( 'ABSPATH' ) || exit;

class SkillDocument {

	const DOC_TYPE = 'skill';

	/**
	 * Frontmatter field keys, in canonical emit order. Optional fields are only
	 * emitted when present (see export()).
	 *
	 * @var string[]
	 */
	const FRONTMATTER_KEYS = array(
		'name',
		'description',
		'when_to_use',
		'required_abilities',
		'required_permissions',
		'provenance',
		'version',
		'author',
		'tags',
		'related_skills',
	);

	/** Optional frontmatter keys — emitted only when present. */
	const OPTIONAL_KEYS = array( 'author', 'tags', 'related_skills' );

	/** Frontmatter keys that are lists. */
	const LIST_KEYS = array( 'required_abilities', 'required_permissions', 'tags', 'related_skills' );

	/** Valid provenance values (frozen). */
	const PROVENANCE = array( 'bundled', 'user', 'agent-created', 'hub' );

	/**
	 * Import a SKILL.md document into a Document::create()-ready data array.
	 *
	 * The frontmatter `name` (or an explicit slug override) is the document slug.
	 * The body is the content, stored verbatim. required_abilities are resolved
	 * against the supplied known-slug set; unresolved slugs are flagged in
	 * metadata (never a rejection).
	 *
	 * @param string   $raw         Raw SKILL.md text.
	 * @param string[] $known_slugs Live-registry ability slugs (for resolution).
	 * @param array    $overrides   Optional: slug, title, provenance, status, source.
	 * @return array Data array for Document::create() (doc_type preset to 'skill').
	 */
	public static function import( $raw, array $known_slugs = array(), array $overrides = array() ) {
		$parsed = Frontmatter::parse( $raw );
		$fm     = $parsed['frontmatter'];
		$body   = $parsed['body'];

		$slug = $overrides['slug']
			?? ( isset( $fm['name'] ) ? (string) $fm['name'] : self::title_from_body( $body ) );
		$slug = sanitize_title( $slug );

		$title = $overrides['title']
			?? ( isset( $fm['description'] ) && '' !== $fm['description']
				? (string) $fm['description']
				: self::title_from_body( $body ) );
		if ( '' === (string) $title ) {
			$title = $slug;
		}

		$required = self::as_list( $fm['required_abilities'] ?? array() );
		$res      = self::resolve_required_abilities( $required, $known_slugs );

		$metadata = self::build_metadata( $fm, $res, $overrides );

		return array(
			'doc_type' => self::DOC_TYPE,
			'slug'     => $slug,
			'title'    => $title,
			'excerpt'  => isset( $fm['description'] ) ? (string) $fm['description'] : '',
			'content'  => $body,
			'status'   => $overrides['status'] ?? 'active',
			'source'   => $overrides['source'] ?? 'ai',
			'metadata' => $metadata,
		);
	}

	/**
	 * Export a stored skill document back to a byte-faithful SKILL.md string.
	 *
	 * Frontmatter is rebuilt from metadata in canonical key order; the body is the
	 * document content, verbatim. A skill stored from a body-only file (empty
	 * frontmatter in metadata) exports as the body verbatim — no fence emitted.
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
	 * Resolve a required-abilities list against the live registry's known slugs.
	 *
	 * Pure function: returns the resolved set, the unresolved set, and a boolean.
	 * Unresolved slugs are NEVER an error — they are reported for flagging.
	 *
	 * @param string[] $required    Required ability slugs.
	 * @param string[] $known_slugs Live-registry ability slugs.
	 * @return array { resolved: string[], unresolved: string[], all_resolved: bool }.
	 */
	public static function resolve_required_abilities( array $required, array $known_slugs ) {
		$known      = array_fill_keys( array_map( 'strval', $known_slugs ), true );
		$resolved   = array();
		$unresolved = array();

		foreach ( $required as $slug ) {
			$slug = (string) $slug;
			if ( '' === $slug ) {
				continue;
			}
			if ( isset( $known[ $slug ] ) ) {
				$resolved[] = $slug;
			} else {
				$unresolved[] = $slug;
			}
		}

		return array(
			'resolved'     => $resolved,
			'unresolved'   => $unresolved,
			'all_resolved' => empty( $unresolved ),
		);
	}

	/**
	 * Build the metadata array stored in kl_documents.metadata for a skill.
	 *
	 * Carries the convergent frontmatter fields, the resolution flag, and the
	 * curation fields (defaulted on import; preserved on re-import via overrides).
	 *
	 * @param array $fm        Parsed frontmatter.
	 * @param array $res       resolve_required_abilities() result.
	 * @param array $overrides Optional provenance/curation overrides.
	 * @return array
	 */
	private static function build_metadata( array $fm, array $res, array $overrides ) {
		$provenance = $overrides['provenance']
			?? ( isset( $fm['provenance'] ) ? (string) $fm['provenance'] : 'user' );
		if ( ! in_array( $provenance, self::PROVENANCE, true ) ) {
			$provenance = 'user';
		}

		$metadata = array(
			'name'                 => isset( $fm['name'] ) ? (string) $fm['name'] : '',
			'description'          => isset( $fm['description'] ) ? (string) $fm['description'] : '',
			'when_to_use'          => isset( $fm['when_to_use'] ) ? (string) $fm['when_to_use'] : '',
			'required_abilities'   => self::as_list( $fm['required_abilities'] ?? array() ),
			'required_permissions' => self::as_list( $fm['required_permissions'] ?? array() ),
			'provenance'           => $provenance,
			'version'              => isset( $fm['version'] ) ? (string) $fm['version'] : '',
			// Resolution flag (stored + marked; never a rejection).
			'resolved'             => $res['all_resolved'],
			'unresolved_abilities' => $res['unresolved'],
			// Curation (the curator pattern — metadata, no new columns).
			'use_count'            => isset( $overrides['use_count'] ) ? (int) $overrides['use_count'] : 0,
			'last_used_at'         => $overrides['last_used_at'] ?? null,
			'state'                => $overrides['state'] ?? 'active',
			'pinned'               => ! empty( $overrides['pinned'] ),
		);

		// Optional frontmatter fields, only stored when present.
		foreach ( self::OPTIONAL_KEYS as $key ) {
			if ( ! isset( $fm[ $key ] ) ) {
				continue;
			}
			if ( in_array( $key, self::LIST_KEYS, true ) ) {
				$metadata[ $key ] = self::as_list( $fm[ $key ] );
			} else {
				$metadata[ $key ] = (string) $fm[ $key ];
			}
		}

		return $metadata;
	}

	/**
	 * Rebuild the frontmatter array (canonical key order) from stored metadata.
	 *
	 * Only the convergent-format frontmatter keys are emitted; curation +
	 * resolution fields are storage-only and never written back to the file.
	 * Optional keys are emitted only when present in metadata.
	 *
	 * @param array $metadata
	 * @return array Ordered frontmatter (empty when metadata carries no fields —
	 *               the body-only round-trip).
	 */
	private static function frontmatter_from_metadata( array $metadata ) {
		// Body-only skill: nothing meaningful in the frontmatter keys.
		if ( ! self::has_frontmatter( $metadata ) ) {
			return array();
		}

		$fm = array();
		foreach ( self::FRONTMATTER_KEYS as $key ) {
			if ( in_array( $key, self::OPTIONAL_KEYS, true ) ) {
				if ( ! array_key_exists( $key, $metadata ) ) {
					continue;
				}
				if ( in_array( $key, self::LIST_KEYS, true ) && array() === $metadata[ $key ] ) {
					continue;
				}
				if ( ! in_array( $key, self::LIST_KEYS, true ) && '' === (string) $metadata[ $key ] ) {
					continue;
				}
			}
			if ( ! array_key_exists( $key, $metadata ) ) {
				$fm[ $key ] = in_array( $key, self::LIST_KEYS, true ) ? array() : '';
				continue;
			}
			$fm[ $key ] = $metadata[ $key ];
		}

		return $fm;
	}

	/**
	 * Does the stored metadata carry any convergent frontmatter content?
	 *
	 * A skill imported from a body-only file has empty/absent name + description +
	 * the rest, so it exports as a body-only document (no fence).
	 *
	 * @param array $metadata
	 * @return bool
	 */
	private static function has_frontmatter( array $metadata ) {
		foreach ( array( 'name', 'description', 'when_to_use', 'version' ) as $key ) {
			if ( '' !== (string) ( $metadata[ $key ] ?? '' ) ) {
				return true;
			}
		}
		foreach ( array( 'required_abilities', 'required_permissions' ) as $key ) {
			if ( ! empty( $metadata[ $key ] ) ) {
				return true;
			}
		}
		return false;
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
	 * Derive a fallback title/slug from the body's first H1, else first line.
	 *
	 * @param string $body
	 * @return string
	 */
	private static function title_from_body( $body ) {
		if ( preg_match( '/^#\s+(.+)$/m', (string) $body, $m ) ) {
			return trim( $m[1] );
		}
		$first = strtok( (string) $body, "\n" );
		return $first ? trim( $first ) : '';
	}
}
