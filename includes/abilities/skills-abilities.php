<?php
/**
 * Skills management abilities (Stage 6 — issue #17).
 *
 * The first genuinely-new product surface: Skills as first-class stored assets,
 * managed THROUGH registered abilities (Registry First — PRINCIPLES). Eight
 * slugs in the Mycelium-native `skills` namespace (ledger Slot 7):
 *
 *   mycelium/skills-list     read   — list skill documents (filters)
 *   mycelium/skills-get      read   — get one skill by id or slug
 *   mycelium/skills-create   write  — create from frontmatter fields or a raw SKILL.md
 *   mycelium/skills-update   write  — update an existing skill
 *   mycelium/skills-archive  delete — soft-delete (status -> archived)
 *   mycelium/skills-import   write  — import a raw SKILL.md document (round-trip in)
 *   mycelium/skills-export   read   — export a skill to a byte-faithful SKILL.md (round-trip out)
 *   mycelium/skills-resolve  read   — resolve a skill's required_abilities vs the live registry
 *
 * These are OUR FIRST authored schemas — frozen public contracts the day they
 * ship (PRINCIPLES 10, Stable Ability Contracts). Class A discipline is enforced
 * with ZERO tolerance by the schema gate over these emissions (no allowlist
 * entries for new code): every array property carries `items`; no-arg abilities
 * would omit `properties` entirely (none here are strictly no-arg — all carry an
 * optional-filter object schema). WordPress-native field names (`slug`, `id`,
 * `doc_id`-free — we reuse the kl_documents `id` + `slug` the Knowledge Layer
 * already exposes, never an invented universal convention; PRINCIPLES 4).
 *
 * Read = free, write/delete = pro, per the kernel Registrar's op-type defaults
 * and the store's per-module defaults (skills module = { read, write, delete:off }).
 *
 * @package WickedEvolutions\Mycelium
 */

defined( 'ABSPATH' ) || exit;

use WickedEvolutions\Mycelium\Core\Registrar;
use WickedEvolutions\AbilitiesForAI\Knowledge\Document;
use WickedEvolutions\AbilitiesForAI\Knowledge\SkillDocument;

add_action(
	'wp_abilities_api_init',
	static function () {

		// The kernel Registrar for the `skills` module + `skills` category. The
		// permission gate (Slot 5 store) is injected when the host service exists;
		// in a unit/dump context without it the Registrar's allow-all fake applies.
		$args = array( 'capability' => 'manage_options' );
		if ( function_exists( 'mycelium_permission_gate' ) ) {
			$args['permission_gate'] = mycelium_permission_gate();
		}
		$reg = new Registrar( 'skills', 'skills', $args );

		// ── mycelium/skills-list ──────────────────────────────────────────────────────
		$reg->read(
			'mycelium/skills-list',
			array(
				'label'        => 'List Skills',
				'description'  => 'List stored Skill documents, optionally filtered by status or search term.',
				'input_schema' => array(
					'type'       => 'object',
					'properties' => array(
						'status'   => array( 'type' => 'string', 'description' => 'Filter by status (active, draft, seed, archived, all). Default: active.', 'default' => 'active' ),
						'search'   => array( 'type' => 'string', 'description' => 'Search title and excerpt.' ),
						'per_page' => array( 'type' => 'integer', 'description' => 'Items per page (1-100). Default: 20.', 'minimum' => 1, 'maximum' => 100, 'default' => 20 ),
						'page'     => array( 'type' => 'integer', 'description' => 'Page number. Default: 1.', 'minimum' => 1, 'default' => 1 ),
					),
				),
				// Document::list_documents() SELECTs the summary columns only —
				// content and metadata are NOT included (mycelium/skills-get returns
				// the full document). Shape verified against Document.php's
				// list_documents() (the SELECT + the { items, total, page, per_page }
				// return) — identical projection to mycelium/agents-list.
				'output_schema' => array(
					'type'       => 'object',
					'properties' => array(
						'items'    => array(
							'type'        => 'array',
							'items'       => array(
								'type'       => 'object',
								'properties' => array(
									'id'         => array( 'type' => 'integer', 'description' => 'Skill document ID.' ),
									'slug'       => array( 'type' => 'string', 'description' => 'Skill slug.' ),
									'doc_type'   => array( 'type' => 'string', 'description' => 'Always "skill" for this list.' ),
									'title'      => array( 'type' => 'string' ),
									'excerpt'    => array( 'type' => 'string', 'description' => 'The skill\'s one-line description.' ),
									'status'     => array( 'type' => 'string', 'description' => 'active | draft | seed | archived.' ),
									'source'     => array( 'type' => 'string', 'description' => 'ai | operator | fork, etc.' ),
									'version'    => array( 'type' => 'integer' ),
									'locked'     => array( 'type' => 'boolean', 'description' => 'True for bundled starter skills.' ),
									'author_id'  => array( 'type' => 'integer' ),
									'parent_id'  => array( 'type' => array( 'integer', 'null' ) ),
									'wp_post_id' => array( 'type' => array( 'integer', 'null' ) ),
									'created_at' => array( 'type' => 'string', 'description' => 'MySQL datetime (UTC).' ),
									'updated_at' => array( 'type' => 'string', 'description' => 'MySQL datetime (UTC).' ),
								),
							),
							'description' => 'Skill documents for the current page. content and metadata are NOT included here — use mycelium/skills-get for the full document.',
						),
						'total'    => array( 'type' => 'integer', 'description' => 'Total matching documents across all pages.' ),
						'page'     => array( 'type' => 'integer', 'description' => 'Current page number.' ),
						'per_page' => array( 'type' => 'integer', 'description' => 'Items per page.' ),
					),
				),
				'callback'     => static function ( $input = null ) {
					$input               = is_array( $input ) ? $input : array();
					$input['doc_type']   = SkillDocument::DOC_TYPE;
					return Document::list_documents( $input );
				},
			)
		);

		// ── mycelium/skills-get ───────────────────────────────────────────────────────
		$reg->read(
			'mycelium/skills-get',
			array(
				'label'        => 'Get Skill',
				'description'  => 'Get a single Skill document by id, or by slug.',
				'input_schema' => array(
					'type'       => 'object',
					'properties' => array(
						'id'   => array( 'type' => 'integer', 'description' => 'Skill document ID.' ),
						'slug' => array( 'type' => 'string', 'description' => 'Skill slug (the frontmatter name).' ),
					),
				),
				// The full Document row (Document::find() / find_by_slug(), decoded),
				// cast to array by the callback below — same projection as
				// mycelium/agents-get and mycelium/jobs-get.
				'output_schema' => array(
					'type'       => 'object',
					'properties' => array(
						'id'         => array( 'type' => 'integer', 'description' => 'Skill document ID.' ),
						'slug'       => array( 'type' => 'string', 'description' => 'Skill slug.' ),
						'doc_type'   => array( 'type' => 'string', 'description' => 'Always "skill".' ),
						'title'      => array( 'type' => 'string' ),
						'content'    => array( 'type' => 'string', 'description' => 'The procedure body (markdown).' ),
						'excerpt'    => array( 'type' => 'string', 'description' => 'The skill\'s one-line description.' ),
						'status'     => array( 'type' => 'string', 'description' => 'active | draft | seed | archived.' ),
						'source'     => array( 'type' => 'string', 'description' => 'ai | operator | fork, etc.' ),
						'version'    => array( 'type' => 'integer' ),
						'locked'     => array( 'type' => 'boolean', 'description' => 'True for bundled starter skills (rejects update/archive).' ),
						'metadata'   => array(
							'type'        => 'object',
							'description' => 'The convergent Skill frontmatter fields — name, description, when_to_use, required_abilities, required_permissions, provenance, version, resolved, unresolved_abilities, plus curation fields (use_count, last_used_at, state, pinned) and any optional frontmatter keys (see SkillDocument::build_metadata()). Free-form; not exhaustively typed here.',
						),
						'author_id'  => array( 'type' => 'integer' ),
						'parent_id'  => array( 'type' => array( 'integer', 'null' ) ),
						'wp_post_id' => array( 'type' => array( 'integer', 'null' ) ),
						'created_at' => array( 'type' => 'string', 'description' => 'MySQL datetime (UTC).' ),
						'updated_at' => array( 'type' => 'string', 'description' => 'MySQL datetime (UTC).' ),
					),
				),
				'callback'     => static function ( $input = null ) {
					$input = is_array( $input ) ? $input : array();
					$doc   = mycelium_skill_find( $input );
					if ( is_wp_error( $doc ) ) {
						return $doc;
					}
					return (array) $doc;
				},
			)
		);

		// ── mycelium/skills-create ────────────────────────────────────────────────────
		$reg->write(
			'mycelium/skills-create',
			array(
				'label'        => 'Create Skill',
				'description'  => 'Create a Skill document from the convergent frontmatter fields. The body is the procedure in prose.',
				'input_schema' => array(
					'type'       => 'object',
					'required'   => array( 'name', 'description' ),
					'properties' => array(
						'name'                 => array( 'type' => 'string', 'description' => 'Kebab slug (the skill name).' ),
						'description'          => array( 'type' => 'string', 'description' => 'One-line description.' ),
						'when_to_use'          => array( 'type' => 'string', 'description' => 'When an agent should reach for this skill.' ),
						'required_abilities'   => array(
							'type'        => 'array',
							'items'       => array( 'type' => 'string' ),
							'description' => 'Ability slugs this skill needs. Resolved against the live registry; unknown slugs are flagged, not rejected.',
						),
						'required_permissions' => array(
							'type'        => 'array',
							'items'       => array( 'type' => 'string' ),
							'description' => 'read/write/delete levels implied by the required abilities.',
						),
						'provenance'           => array( 'type' => 'string', 'description' => 'bundled | user | agent-created | hub. Default: user.' ),
						'version'              => array( 'type' => 'string', 'description' => 'Skill version.' ),
						'author'               => array( 'type' => 'string', 'description' => 'Optional author.' ),
						'tags'                 => array(
							'type'        => 'array',
							'items'       => array( 'type' => 'string' ),
							'description' => 'Optional tags.',
						),
						'related_skills'       => array(
							'type'        => 'array',
							'items'       => array( 'type' => 'string' ),
							'description' => 'Optional related skill slugs.',
						),
						'body'                 => array( 'type' => 'string', 'description' => 'The procedure, in markdown prose.' ),
					),
				),
				'callback'     => static function ( $input ) {
					$raw  = mycelium_skill_compose_md( (array) $input );
					$data = SkillDocument::import( $raw, mycelium_registry_ability_slugs() );
					$res  = Document::create( $data );
					if ( is_wp_error( $res ) ) {
						return $res;
					}
					return (array) $res;
				},
			)
		);

		// ── mycelium/skills-update ────────────────────────────────────────────────────
		$reg->write(
			'mycelium/skills-update',
			array(
				'label'        => 'Update Skill',
				'description'  => 'Update an existing Skill document. Creates a revision. Rejects locked (bundled) skills — fork through the Knowledge Layer instead.',
				'input_schema' => array(
					'type'       => 'object',
					'required'   => array( 'id', 'expected_version' ),
					'properties' => array(
						'id'               => array( 'type' => 'integer', 'description' => 'Skill document ID.' ),
						'expected_version' => array( 'type' => 'integer', 'minimum' => 1, 'description' => 'Document version read by the caller.' ),
						'title'            => array( 'type' => 'string', 'description' => 'New title.' ),
						'body'             => array( 'type' => 'string', 'description' => 'New procedure body (markdown).' ),
						'excerpt'          => array( 'type' => 'string', 'description' => 'New excerpt.' ),
						'status'           => array( 'type' => 'string', 'description' => 'New status.' ),
						'metadata'         => array( 'type' => 'object', 'description' => 'Frontmatter/curation fields to merge.' ),
					),
				),
				'callback'     => static function ( $input ) {
					$update = $input;
					if ( isset( $input['body'] ) ) {
						$update['content'] = $input['body'];
						unset( $update['body'] );
					}
					unset( $update['expected_version'] );
					$res = Document::update( (int) $input['id'], $update, false, (int) $input['expected_version'] );
					if ( is_wp_error( $res ) ) {
						return $res;
					}
					return (array) $res;
				},
			)
		);

		// ── mycelium/skills-archive ───────────────────────────────────────────────────
		$reg->delete(
			'mycelium/skills-archive',
			array(
				'label'        => 'Archive Skill',
				'description'  => 'Soft-delete a Skill document (status -> archived). Locked (bundled) skills cannot be archived.',
				'input_schema' => array(
					'type'       => 'object',
					'required'   => array( 'id', 'expected_version' ),
					'properties' => array(
						'id'               => array( 'type' => 'integer', 'description' => 'Skill document ID to archive.' ),
						'expected_version' => array( 'type' => 'integer', 'minimum' => 1, 'description' => 'Document version read by the caller.' ),
					),
				),
				'callback'     => static function ( $input ) {
					$res = Document::archive( (int) $input['id'], (int) $input['expected_version'] );
					if ( is_wp_error( $res ) ) {
						return $res;
					}
					return array( 'id' => (int) $input['id'], 'status' => 'archived' );
				},
			)
		);

		// ── mycelium/skills-import ────────────────────────────────────────────────────
		$reg->write(
			'mycelium/skills-import',
			array(
				'label'        => 'Import Skill',
				'description'  => 'Import a raw SKILL.md document (YAML frontmatter + body). Stored under doc_type skill; unresolved required_abilities are flagged, never rejected.',
				'input_schema' => array(
					'type'       => 'object',
					'required'   => array( 'content' ),
					'properties' => array(
						'content'    => array( 'type' => 'string', 'description' => 'The raw SKILL.md text.' ),
						'slug'       => array( 'type' => 'string', 'description' => 'Optional slug override (else the frontmatter name).' ),
						'provenance' => array( 'type' => 'string', 'description' => 'bundled | user | agent-created | hub. Default: user.' ),
					),
				),
				'callback'     => static function ( $input ) {
					$overrides = array();
					if ( ! empty( $input['slug'] ) ) {
						$overrides['slug'] = (string) $input['slug'];
					}
					if ( ! empty( $input['provenance'] ) ) {
						$overrides['provenance'] = (string) $input['provenance'];
					}
					$data = SkillDocument::import( (string) $input['content'], mycelium_registry_ability_slugs(), $overrides );
					$res  = Document::create( $data );
					if ( is_wp_error( $res ) ) {
						return $res;
					}
					return (array) $res;
				},
			)
		);

		// ── mycelium/skills-export ────────────────────────────────────────────────────
		$reg->read(
			'mycelium/skills-export',
			array(
				'label'        => 'Export Skill',
				'description'  => 'Export a Skill document to a byte-faithful SKILL.md string (frontmatter + body).',
				'input_schema' => array(
					'type'       => 'object',
					'properties' => array(
						'id'   => array( 'type' => 'integer', 'description' => 'Skill document ID.' ),
						'slug' => array( 'type' => 'string', 'description' => 'Skill slug.' ),
					),
				),
				'output_schema' => array(
					'type'       => 'object',
					'properties' => array(
						'slug'    => array( 'type' => 'string', 'description' => 'The skill slug.' ),
						'content' => array( 'type' => 'string', 'description' => 'The byte-faithful SKILL.md text (YAML frontmatter + body) — SkillDocument::export().' ),
					),
				),
				'callback'     => static function ( $input = null ) {
					$input = is_array( $input ) ? $input : array();
					$doc   = mycelium_skill_find( $input );
					if ( is_wp_error( $doc ) ) {
						return $doc;
					}
					return array(
						'slug'    => $doc->slug,
						'content' => SkillDocument::export( $doc ),
					);
				},
			)
		);

		// ── mycelium/skills-resolve ───────────────────────────────────────────────────
		$reg->read(
			'mycelium/skills-resolve',
			array(
				'label'        => 'Resolve Skill Required Abilities',
				'description'  => "Resolve a skill's required_abilities against the live ability registry. Returns the resolved set, the unresolved set, and whether all required abilities are present.",
				'input_schema' => array(
					'type'       => 'object',
					'properties' => array(
						'id'   => array( 'type' => 'integer', 'description' => 'Skill document ID.' ),
						'slug' => array( 'type' => 'string', 'description' => 'Skill slug.' ),
					),
				),
				// SkillDocument::resolve_required_abilities()'s return shape verbatim
				// (SkillDocument.php, the resolve_required_abilities() docblock + return array).
				'output_schema' => array(
					'type'       => 'object',
					'properties' => array(
						'resolved'     => array( 'type' => 'array', 'items' => array( 'type' => 'string' ), 'description' => 'Required-ability slugs found in the live registry.' ),
						'unresolved'   => array( 'type' => 'array', 'items' => array( 'type' => 'string' ), 'description' => 'Required-ability slugs NOT found in the live registry (never rejected, only flagged).' ),
						'all_resolved' => array( 'type' => 'boolean', 'description' => 'True when unresolved is empty.' ),
					),
				),
				'callback'     => static function ( $input = null ) {
					$input = is_array( $input ) ? $input : array();
					$doc   = mycelium_skill_find( $input );
					if ( is_wp_error( $doc ) ) {
						return $doc;
					}
					$metadata = is_array( $doc->metadata ?? null ) ? $doc->metadata : array();
					$required = isset( $metadata['required_abilities'] ) && is_array( $metadata['required_abilities'] )
						? $metadata['required_abilities']
						: array();
					return SkillDocument::resolve_required_abilities( $required, mycelium_registry_ability_slugs() );
				},
			)
		);
	}
);

if ( ! function_exists( 'mycelium_skill_find' ) ) {
	/**
	 * Find a skill document by id or by slug (doc_type forced to skill).
	 *
	 * @param array $input { id?:int, slug?:string }.
	 * @return object|\WP_Error
	 */
	function mycelium_skill_find( array $input ) {
		if ( ! empty( $input['id'] ) ) {
			$doc = Document::find( (int) $input['id'] );
		} elseif ( ! empty( $input['slug'] ) ) {
			$doc = Document::find_by_slug( SkillDocument::DOC_TYPE, (string) $input['slug'] );
		} else {
			return new \WP_Error( 'missing_params', 'Provide either id or slug.' );
		}
		if ( ! $doc || SkillDocument::DOC_TYPE !== $doc->doc_type ) {
			return new \WP_Error( 'not_found', 'Skill not found.' );
		}
		return $doc;
	}
}

if ( ! function_exists( 'mycelium_skill_compose_md' ) ) {
	/**
	 * Compose a SKILL.md string from create()'s frontmatter-field input.
	 *
	 * Routes through the SAME Frontmatter::serialize() path the export uses, so a
	 * create-then-export round-trips the authored fields. The body is the `body`
	 * field (or empty).
	 *
	 * @param array $input The mycelium/skills-create input.
	 * @return string Raw SKILL.md.
	 */
	function mycelium_skill_compose_md( array $input ) {
		$fm = array();
		foreach ( array( 'name', 'description', 'when_to_use', 'required_abilities', 'required_permissions', 'provenance', 'version', 'author', 'tags', 'related_skills' ) as $key ) {
			if ( ! array_key_exists( $key, $input ) ) {
				continue;
			}
			$fm[ $key ] = $input[ $key ];
		}
		$body = isset( $input['body'] ) ? (string) $input['body'] : '';
		return \WickedEvolutions\AbilitiesForAI\Knowledge\Frontmatter::serialize( $fm, $body );
	}
}

if ( ! function_exists( 'mycelium_registry_ability_slugs' ) ) {
	/**
	 * The live registry's ability slugs, for skill/agent resolution.
	 *
	 * @return string[]
	 */
	function mycelium_registry_ability_slugs() {
		if ( ! function_exists( 'wp_get_abilities' ) ) {
			return array();
		}
		$abilities = wp_get_abilities();
		return is_array( $abilities ) ? array_keys( $abilities ) : array();
	}
}
