<?php
/**
 * Agents management abilities (Stage 6 — issue #17).
 *
 * Agents as first-class stored assets, managed THROUGH registered abilities
 * (Registry First — PRINCIPLES). Six slugs in the Mycelium-native `agents`
 * namespace (ledger Slot 7):
 *
 *   mycelium/agents/list          read   — list agent documents (filters)
 *   mycelium/agents/get           read   — get one agent by id or slug
 *   mycelium/agents/create        write  — create from the Agent contract fields or raw AGENT.md
 *   mycelium/agents/update        write  — update an existing agent
 *   mycelium/agents/archive       delete — soft-delete (status -> archived)
 *   mycelium/agents/resolve-scope read   — resolve allowed minus denied vs the live registry
 *
 * OUR FIRST authored schemas alongside skills/* — frozen the day they ship
 * (PRINCIPLES 10). Class A discipline, ZERO schema-gate tolerance for new code:
 * every array property carries `items`. WordPress-native field names (`slug`,
 * `id` — reusing the kl_documents identifiers, no invented convention;
 * PRINCIPLES 4).
 *
 * mycelium/agents/resolve-scope is the public face of Agent::resolve_scope() — a read
 * ability returning the concrete granted set, the effective denials, and any
 * unknown allowed slugs. NO runtime enforcement in this lane (Arc 3 wires the
 * resolved set into the loop); this surfaces the resolution for the cockpit + AI.
 *
 * @package WickedEvolutions\Mycelium
 */

defined( 'ABSPATH' ) || exit;

use WickedEvolutions\Mycelium\Core\Registrar;
use WickedEvolutions\AbilitiesForAI\Knowledge\Document;
use WickedEvolutions\AbilitiesForAI\Knowledge\Agent;
use WickedEvolutions\Mycelium\Loop\ScopeMatcher;

add_action(
	'wp_abilities_api_init',
	static function () {

		$args = array( 'capability' => 'manage_options' );
		if ( function_exists( 'mycelium_permission_gate' ) ) {
			$args['permission_gate'] = mycelium_permission_gate();
		}
		$reg = new Registrar( 'agents', 'agents', $args );

		// ── mycelium/agents/list ──────────────────────────────────────────────────────
		$reg->read(
			'mycelium/agents/list',
			array(
				'label'        => 'List Agents',
				'description'  => 'List stored Agent documents, optionally filtered by status or search term.',
				'input_schema' => array(
					'type'       => 'object',
					'properties' => array(
						'status'   => array( 'type' => 'string', 'description' => 'Filter by status (active, draft, seed, archived, all). Default: active.', 'default' => 'active' ),
						'search'   => array( 'type' => 'string', 'description' => 'Search title and excerpt.' ),
						'per_page' => array( 'type' => 'integer', 'description' => 'Items per page (1-100). Default: 20.' ),
						'page'     => array( 'type' => 'integer', 'description' => 'Page number. Default: 1.' ),
					),
				),
				'callback'     => static function ( $input = null ) {
					$input             = is_array( $input ) ? $input : array();
					$input['doc_type'] = Agent::DOC_TYPE;
					return Document::list_documents( $input );
				},
			)
		);

		// ── mycelium/agents/get ───────────────────────────────────────────────────────
		$reg->read(
			'mycelium/agents/get',
			array(
				'label'        => 'Get Agent',
				'description'  => 'Get a single Agent document by id, or by slug.',
				'input_schema' => array(
					'type'       => 'object',
					'properties' => array(
						'id'   => array( 'type' => 'integer', 'description' => 'Agent document ID.' ),
						'slug' => array( 'type' => 'string', 'description' => 'Agent slug (the frontmatter name).' ),
					),
				),
				'callback'     => static function ( $input = null ) {
					$input = is_array( $input ) ? $input : array();
					$doc   = mycelium_agent_find( $input );
					if ( is_wp_error( $doc ) ) {
						return $doc;
					}
					return (array) $doc;
				},
			)
		);

		// ── mycelium/agents/create ────────────────────────────────────────────────────
		$reg->write(
			'mycelium/agents/create',
			array(
				'label'        => 'Create Agent',
				'description'  => 'Create an Agent document from the Agent contract fields. The role prose is the body. Scope resolves against the live registry at create time.',
				'input_schema' => array(
					'type'       => 'object',
					'required'   => array( 'name', 'role' ),
					'properties' => array(
						'name'              => array( 'type' => 'string', 'description' => 'Kebab slug (the agent name).' ),
						'role'              => array( 'type' => 'string', 'description' => 'Persona / purpose prose.' ),
						'allowed_abilities' => array(
							'type'        => 'array',
							'items'       => array( 'type' => 'string' ),
							'description' => 'Ability slugs and/or category wildcards (e.g. content/*) to grant.',
						),
						'denied_abilities'  => array(
							'type'        => 'array',
							'items'       => array( 'type' => 'string' ),
							'description' => 'Ability slugs and/or wildcards to deny. Deny wins over allow.',
						),
						'assigned_skills'   => array(
							'type'        => 'array',
							'items'       => array( 'type' => 'string' ),
							'description' => 'Skill slugs assigned to this agent.',
						),
						'approval_policy'   => array( 'type' => 'string', 'description' => 'auto | ask-on-write | ask-on-destructive | read-only.' ),
						'model'             => array( 'type' => 'string', 'description' => 'Optional model identifier this agent\'s runs prefer. Absent => the global default model applies.' ),
						'surfaces'          => array(
							'type'        => 'array',
							'items'       => array( 'type' => 'string' ),
							'description' => 'admin | frontend | mcp.',
						),
						'max_turns'         => array( 'type' => 'integer', 'description' => 'Budget placeholder — max turns (enforcement is Arc 3).' ),
						'max_cost'          => array( 'type' => 'number', 'description' => 'Budget placeholder — max cost (enforcement is Arc 3).' ),
						'wp_user_binding'   => array( 'type' => 'integer', 'description' => 'Optional WordPress user ID this agent acts as (see the Stage 6 design note).' ),
						'provenance'        => array( 'type' => 'string', 'description' => 'bundled | user | agent-created | hub. Default: user.' ),
					),
				),
				'callback'     => static function ( $input ) {
					$raw  = mycelium_agent_compose_md( (array) $input );
					// Live category resolver (issue #35) so the stored resolved_scope
					// matches what the engine resolves at run time — native `agents/*`
					// wildcards resolve by registered category, not just slug prefix.
					$data = Agent::import( $raw, mycelium_registry_ability_slugs(), array(), ScopeMatcher::live_category_resolver() );
					$res  = Document::create( $data );
					if ( is_wp_error( $res ) ) {
						return $res;
					}
					return (array) $res;
				},
			)
		);

		// ── mycelium/agents/update ────────────────────────────────────────────────────
		$reg->write(
			'mycelium/agents/update',
			array(
				'label'        => 'Update Agent',
				'description'  => 'Update an existing Agent document. Creates a revision. Rejects locked (bundled) agents.',
				'input_schema' => array(
					'type'       => 'object',
					'required'   => array( 'id' ),
					'properties' => array(
						'id'       => array( 'type' => 'integer', 'description' => 'Agent document ID.' ),
						'title'    => array( 'type' => 'string', 'description' => 'New title.' ),
						'role'     => array( 'type' => 'string', 'description' => 'New role prose (the body).' ),
						'status'   => array( 'type' => 'string', 'description' => 'New status.' ),
						'metadata' => array( 'type' => 'object', 'description' => 'Agent contract fields to merge (allowed/denied_abilities, approval_policy, etc.).' ),
					),
				),
				'callback'     => static function ( $input ) {
					$update = $input;
					if ( isset( $input['role'] ) ) {
						$update['content'] = $input['role'];
						unset( $update['role'] );
					}
					$res = Document::update( (int) $input['id'], $update );
					if ( is_wp_error( $res ) ) {
						return $res;
					}
					return (array) $res;
				},
			)
		);

		// ── mycelium/agents/archive ───────────────────────────────────────────────────
		$reg->delete(
			'mycelium/agents/archive',
			array(
				'label'        => 'Archive Agent',
				'description'  => 'Soft-delete an Agent document (status -> archived). Locked (bundled) agents cannot be archived.',
				'input_schema' => array(
					'type'       => 'object',
					'required'   => array( 'id' ),
					'properties' => array(
						'id' => array( 'type' => 'integer', 'description' => 'Agent document ID to archive.' ),
					),
				),
				'callback'     => static function ( $input ) {
					$res = Document::archive( (int) $input['id'] );
					if ( is_wp_error( $res ) ) {
						return $res;
					}
					return array( 'id' => (int) $input['id'], 'status' => 'archived' );
				},
			)
		);

		// ── mycelium/agents/resolve-scope ─────────────────────────────────────────────
		$reg->read(
			'mycelium/agents/resolve-scope',
			array(
				'label'        => 'Resolve Agent Scope',
				'description'  => "Resolve an agent's concrete ability scope: (allowed minus denied) against the live registry, with category wildcards expanded and deny winning. Unknown allowed slugs are flagged. No runtime enforcement in this stage.",
				'input_schema' => array(
					'type'       => 'object',
					'properties' => array(
						'id'                => array( 'type' => 'integer', 'description' => 'Agent document ID (resolve a stored agent).' ),
						'slug'              => array( 'type' => 'string', 'description' => 'Agent slug (resolve a stored agent).' ),
						'allowed_abilities' => array(
							'type'        => 'array',
							'items'       => array( 'type' => 'string' ),
							'description' => 'Resolve an ad-hoc allow list instead of a stored agent.',
						),
						'denied_abilities'  => array(
							'type'        => 'array',
							'items'       => array( 'type' => 'string' ),
							'description' => 'Resolve an ad-hoc deny list (deny wins).',
						),
					),
				),
				'callback'     => static function ( $input = null ) {
					$input = is_array( $input ) ? $input : array();

					// Ad-hoc resolution when allowed/denied are supplied directly.
					if ( isset( $input['allowed_abilities'] ) || isset( $input['denied_abilities'] ) ) {
						$allowed = isset( $input['allowed_abilities'] ) && is_array( $input['allowed_abilities'] ) ? $input['allowed_abilities'] : array();
						$denied  = isset( $input['denied_abilities'] ) && is_array( $input['denied_abilities'] ) ? $input['denied_abilities'] : array();
						return Agent::resolve_scope( $allowed, $denied, mycelium_registry_ability_slugs(), ScopeMatcher::live_category_resolver() );
					}

					// Otherwise resolve a stored agent's allowed/denied from metadata.
					$doc = mycelium_agent_find( $input );
					if ( is_wp_error( $doc ) ) {
						return $doc;
					}
					$metadata = is_array( $doc->metadata ?? null ) ? $doc->metadata : array();
					$allowed  = isset( $metadata['allowed_abilities'] ) && is_array( $metadata['allowed_abilities'] ) ? $metadata['allowed_abilities'] : array();
					$denied   = isset( $metadata['denied_abilities'] ) && is_array( $metadata['denied_abilities'] ) ? $metadata['denied_abilities'] : array();
					return Agent::resolve_scope( $allowed, $denied, mycelium_registry_ability_slugs(), ScopeMatcher::live_category_resolver() );
				},
			)
		);
	}
);

if ( ! function_exists( 'mycelium_agent_find' ) ) {
	/**
	 * Find an agent document by id or by slug (doc_type forced to agent).
	 *
	 * @param array $input { id?:int, slug?:string }.
	 * @return object|\WP_Error
	 */
	function mycelium_agent_find( array $input ) {
		if ( ! empty( $input['id'] ) ) {
			$doc = Document::find( (int) $input['id'] );
		} elseif ( ! empty( $input['slug'] ) ) {
			$doc = Document::find_by_slug( Agent::DOC_TYPE, (string) $input['slug'] );
		} else {
			return new \WP_Error( 'missing_params', 'Provide either id or slug.' );
		}
		if ( ! $doc || Agent::DOC_TYPE !== $doc->doc_type ) {
			return new \WP_Error( 'not_found', 'Agent not found.' );
		}
		return $doc;
	}
}

if ( ! function_exists( 'mycelium_agent_compose_md' ) ) {
	/**
	 * Compose an AGENT.md string from create()'s contract-field input.
	 *
	 * Routes through the SAME Frontmatter::serialize() path Agent::export uses, so
	 * a create-then-export round-trips the authored fields. The role is the body.
	 *
	 * @param array $input The mycelium/agents/create input.
	 * @return string Raw AGENT.md.
	 */
	function mycelium_agent_compose_md( array $input ) {
		$fm = array();
		if ( array_key_exists( 'name', $input ) ) {
			$fm['name'] = $input['name'];
		}
		// `role` is BOTH the frontmatter role field and the body — store it as the
		// body (the document content) and let Agent::import read role from frontmatter
		// only if present; here we keep role in frontmatter for the contract and ALSO
		// as the body so export reconstructs the file. Agent::import reads role from
		// frontmatter; the body is the role prose.
		if ( array_key_exists( 'role', $input ) ) {
			$fm['role'] = $input['role'];
		}
		foreach ( array( 'allowed_abilities', 'denied_abilities', 'assigned_skills', 'approval_policy', 'model', 'max_turns', 'max_cost', 'surfaces', 'provenance', 'wp_user_binding' ) as $key ) {
			if ( array_key_exists( $key, $input ) ) {
				$fm[ $key ] = $input[ $key ];
			}
		}
		$body = array_key_exists( 'role', $input ) ? (string) $input['role'] : '';
		return \WickedEvolutions\AbilitiesForAI\Knowledge\Frontmatter::serialize( $fm, $body );
	}
}
