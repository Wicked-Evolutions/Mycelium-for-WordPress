<?php
/**
 * Model settings abilities (Stage B2 stitch — the MODEL PICKER + DEFAULT surface).
 *
 * Three Mycelium-native abilities that expose the B2 model-catalog + fallback
 * backend (src/Providers/ModelCatalog.php, src/Settings/ModelSettings.php,
 * src/Settings/FallbackPolicy.php) through the same `settings` module/category
 * B1's provider-credentials pair already registers into. See
 * includes/abilities/provider-settings-abilities.php for the reuse rationale
 * (category/module NOT duplicated — ModuleRegistry keys by slug).
 *
 *   mycelium/settings-get-models        read  — the normalized model-picker list
 *                                                (id, label, provider_id,
 *                                                tool_capable, capability_source,
 *                                                reason, is_free, context_length).
 *                                                Degrades to a typed error, never
 *                                                fatal, never fabricated entries.
 *   mycelium/settings-set-default-model write — set (or clear) the global default
 *                                                model (ModelSettings, the A1
 *                                                resolution's fallback rung).
 *   mycelium/settings-set-agent-model   write — set (or clear) ONE agent's
 *                                                per-agent model override, via the
 *                                                SAME Document::update() metadata-
 *                                                merge mechanics mycelium/agents/
 *                                                update uses (locked agents reject
 *                                                identically — no parallel write
 *                                                path). Optionally also stores a
 *                                                per-agent #28 fallback candidate
 *                                                override (metadata key `fallback`,
 *                                                the documented FallbackPolicy::
 *                                                merge_agent_override contract
 *                                                shape) — additive: Document::
 *                                                update()'s metadata merge does not
 *                                                whitelist keys, and
 *                                                merge_agent_override tolerates a
 *                                                candidates-only override; #39
 *                                                wires that override into live
 *                                                provider construction and the
 *                                                Agent frontmatter contract.
 *
 * These are OUR authored schemas — born enriched (ledger Slot 15 (b)): full
 * input_schema AND output_schema, Class A discipline (every array property
 * carries `items`), validated with ZERO allowlist by the schema gate.
 *
 * Read = free, write = pro, per the kernel Registrar's op-type defaults.
 *
 * @package WickedEvolutions\Mycelium
 */

defined( 'ABSPATH' ) || exit;

use WickedEvolutions\Mycelium\Core\Registrar;
use WickedEvolutions\Mycelium\Providers\ModelCatalog;
use WickedEvolutions\Mycelium\Settings\ModelSettings;
use WickedEvolutions\Mycelium\Settings\FallbackPolicy;
use WickedEvolutions\AbilitiesForAI\Knowledge\Document;

add_action(
	'wp_abilities_api_init',
	static function () {

		// The kernel Registrar for the `settings` module + `settings` category —
		// the SAME reused manifest provider-settings-abilities.php registers into
		// (no second manifest; see that file's header for the ModuleRegistry
		// last-registration-wins rationale).
		$args = array( 'capability' => 'manage_options' );
		if ( function_exists( 'mycelium_permission_gate' ) ) {
			$args['permission_gate'] = mycelium_permission_gate();
		}
		$reg = new Registrar( 'settings', 'settings', $args );

		// The per-model catalog entry shape — reused by get-models' output schema.
		$model_entry_schema = array(
			'type'       => 'object',
			'properties' => array(
				'id'                => array( 'type' => 'string', 'description' => 'Provider model id (e.g. openai/gpt-oss-20b:free).' ),
				'label'             => array( 'type' => 'string', 'description' => 'Human-readable label (falls back to the id).' ),
				'provider_id'       => array( 'type' => 'string', 'description' => 'The registry provider id serving this model (e.g. openrouter, openai).' ),
				'tool_capable'      => array( 'type' => 'boolean', 'description' => 'Whether this model can drive an agent turn (advertises function/tool-calling support). Models with tool_capable=false are unusable for agent runs.' ),
				'capability_source' => array(
					'type'        => 'string',
					'description' => 'Where the tool-capability claim originates: "overlay" for an overlay-corrected provider (e.g. OpenRouter), "metadata" for a native adapter claim or a text-only "no tools" verdict.',
					'enum'        => array( 'metadata', 'overlay' ),
				),
				'context_length'    => array( 'type' => array( 'integer', 'null' ), 'description' => 'Context window size in tokens, when the metadata surfaces it; null when unknown.' ),
				'is_free'           => array( 'type' => 'boolean', 'description' => 'Whether this is a free-pool model (the #28 free->paid fallback guardrail reads this).' ),
				'reason'            => array( 'type' => 'string', 'description' => 'Non-empty ONLY when tool_capable is false — explains why the model is unusable for agent runs. Never derived from or containing anything from the credential store.' ),
			),
		);

		// ── mycelium/settings-get-models ──────────────────────────────────────────────
		$reg->read(
			'mycelium/settings-get-models',
			array(
				'label'         => 'Get Models',
				'description'   => "The model-picker's normalized list: every model the AI-client registry can serve, with capability data (tool_capable, capability_source, is_free, context_length) and a non-empty reason for any model unusable for agent runs. Degrades to a typed error when the registry is absent — never fatal, never a fabricated entry.",
				'input_schema'  => array(
					'type'       => 'object',
					'properties' => array(
						'refresh'     => array( 'type' => 'boolean', 'description' => 'Bust the cached catalog transient and force a fresh fetch. Default: false (serve from cache when fresh).' ),
						'provider_id' => array( 'type' => 'string', 'description' => 'Optional. Restrict the result to models served by one provider id.' ),
					),
				),
				'output_schema' => array(
					'type'       => 'object',
					'properties' => array(
						'models'       => array(
							'type'        => 'array',
							'items'       => $model_entry_schema,
							'description' => 'The normalized model list (filtered by provider_id when supplied).',
						),
						'generated_at' => array( 'type' => 'integer', 'description' => 'Unix time the underlying catalog data was generated.' ),
						'from_cache'   => array( 'type' => 'boolean', 'description' => 'Whether this result was served from the cached transient.' ),
					),
				),
				'callback'      => static function ( $input = null ) {
					$input   = is_array( $input ) ? $input : array();
					$refresh = ! empty( $input['refresh'] );

					$catalog = new ModelCatalog();
					$result  = $refresh ? $catalog->refresh() : $catalog->get();

					if ( $result->is_error() ) {
						// The catalog's OWN typed error — never fabricate a
						// different one, never fall back to a fake entry list.
						return $result->error_object();
					}

					$entries = $result->entries();

					$provider_id = isset( $input['provider_id'] ) ? trim( (string) $input['provider_id'] ) : '';
					if ( '' !== $provider_id ) {
						$entries = array_values(
							array_filter(
								$entries,
								static function ( $e ) use ( $provider_id ) {
									return isset( $e['provider_id'] ) && (string) $e['provider_id'] === $provider_id;
								}
							)
						);
					}

					return array(
						'models'       => $entries,
						'generated_at' => $result->generated_at(),
						'from_cache'   => $result->from_cache(),
					);
				},
			)
		);

		// ── mycelium/settings-set-default-model ───────────────────────────────────────
		$reg->write(
			'mycelium/settings-set-default-model',
			array(
				'label'         => 'Set Default Model',
				'description'   => "Set (or clear, with an empty model_id) the global default model — the A1 resolution's fallback rung when an agent carries no per-agent model. Returns the resulting default plus whether a default is now configured.",
				'input_schema'  => array(
					'type'       => 'object',
					'required'   => array( 'model_id' ),
					'properties' => array(
						'model_id' => array(
							'type'        => 'string',
							'description' => 'The model identifier to set as the global default. An empty string CLEARS the default (no global fallback configured).',
						),
					),
				),
				'output_schema' => array(
					'type'       => 'object',
					'properties' => array(
						'default_model' => array( 'type' => 'string', 'description' => 'The resulting global default model identifier; empty when cleared.' ),
						'configured'    => array( 'type' => 'boolean', 'description' => 'Whether a global default model is now configured.' ),
					),
				),
				'callback'      => static function ( $input = null ) {
					$input    = is_array( $input ) ? $input : array();
					$model_id = array_key_exists( 'model_id', $input ) ? (string) $input['model_id'] : '';

					$ok = ModelSettings::set_default_model( $model_id );
					if ( ! $ok ) {
						return new \WP_Error(
							'mycelium_default_model_write_failed',
							'Failed to write the global default model setting.',
							array( 'status' => 500 )
						);
					}

					return array(
						'default_model' => ModelSettings::get_default_model(),
						'configured'    => ModelSettings::has_default_model(),
					);
				},
			)
		);

		// ── mycelium/settings-set-agent-model ─────────────────────────────────────────
		$reg->write(
			'mycelium/settings-set-agent-model',
			array(
				'label'         => 'Set Agent Model',
				'description'   => "Set (or clear, with an empty model_id) one agent's per-agent model override. Uses the SAME Document::update() metadata-merge mechanics mycelium/agents-update uses — locked (bundled) agents reject identically. Clearing falls the agent back to the global default model (per the A1 resolution order). Optionally ALSO stores a per-agent #28 fallback candidate override (fallback_models) — the site-level FallbackPolicy still governs enabled/allow_free_to_paid and all runtime guardrail filtering; this only stores the candidate list.",
				'input_schema'  => array(
					'type'       => 'object',
					'required'   => array( 'agent_id', 'model_id' ),
					'properties' => array(
						'agent_id'        => array( 'type' => 'integer', 'description' => 'Agent document ID.' ),
						'model_id'        => array(
							'type'        => 'string',
							'description' => "This agent's preferred model identifier. An empty string CLEARS the per-agent override; the agent then falls back to the global default model.",
						),
						'fallback_models' => array(
							'type'        => 'array',
							'items'       => array( 'type' => 'string' ),
							'description' => "Optional per-agent #28 fallback CANDIDATE override (stored under the agent's `fallback` metadata key). Candidates are validated as strings (trimmed, deduped, empties dropped). At run time, only the candidate list can override the site-level FallbackPolicy; the site policy alone governs enabled/allow_free_to_paid, and all runtime guardrail filtering still applies. Omit to leave any existing per-agent override untouched; an empty array stores an empty candidate list (no per-agent candidates, site policy's other flags still apply).",
						),
					),
				),
				'output_schema' => array(
					'type'       => 'object',
					'properties' => array(
						'agent_id'        => array( 'type' => 'integer', 'description' => 'Agent document ID.' ),
						'model'           => array( 'type' => 'string', 'description' => 'The stored per-agent model identifier; empty when cleared.' ),
						'resolved'        => array(
							'type'        => array( 'string', 'null' ),
							'description' => 'The effective model after this change: the per-agent model when set, else the global default model when configured, else null (no model resolves — the A1 hard-error would trigger at run time).',
						),
						'fallback_active' => array(
							'type'        => 'boolean',
							'description' => 'Whether this agent has a stored fallback override that can influence live run provider construction under the enabled site fallback policy.',
						),
						'fallback_models' => array(
							'type'        => 'array',
							'items'       => array( 'type' => 'string' ),
							'description' => 'The stored per-agent fallback candidate override, present only when fallback_models was supplied in the input.',
						),
					),
				),
				'callback'      => static function ( $input = null ) {
					$input    = is_array( $input ) ? $input : array();
					$agent_id = isset( $input['agent_id'] ) ? (int) $input['agent_id'] : 0;
					if ( $agent_id <= 0 ) {
						return new \WP_Error(
							'mycelium_missing_agent_id',
							'A valid agent_id is required.',
							array( 'status' => 400 )
						);
					}

					// The same lookup the native agent-management abilities use.
					$doc = mycelium_agent_find( array( 'id' => $agent_id ) );
					if ( is_wp_error( $doc ) ) {
						return $doc;
					}

					$model_id = array_key_exists( 'model_id', $input )
						? ( function_exists( 'sanitize_text_field' ) ? sanitize_text_field( (string) $input['model_id'] ) : trim( (string) $input['model_id'] ) )
						: '';

					$metadata_update = array( 'model' => $model_id );

					$fallback_included = array_key_exists( 'fallback_models', $input );
					if ( $fallback_included ) {
						$candidates               = is_array( $input['fallback_models'] ) ? $input['fallback_models'] : array();
						// Reuse FallbackPolicy's own candidate validation (trim,
						// dedup, drop empties) rather than inventing a parallel
						// rule — the constructor runs clean_ids() on the way in.
						$validated                 = ( new FallbackPolicy( false, $candidates, false ) )->candidates;
						$metadata_update['fallback'] = array( 'candidates' => $validated );
					}

					// The SAME metadata-merge mechanics mycelium/agents-update uses
					// (Document::update()) — locked agents reject IDENTICALLY (the
					// 'locked' WP_Error), no parallel write path.
					$updated = Document::update( $agent_id, array( 'metadata' => $metadata_update ) );
					if ( is_wp_error( $updated ) ) {
						return $updated;
					}

					$stored_meta  = is_array( $updated->metadata ?? null ) ? $updated->metadata : array();
					$stored_model = isset( $stored_meta['model'] ) ? (string) $stored_meta['model'] : '';

					if ( $stored_model !== $model_id ) {
						return new \WP_Error(
							'mycelium_agent_model_write_failed',
							'Failed to write the agent model setting.',
							array( 'status' => 500, 'agent_id' => $agent_id )
						);
					}

					// The A1 resolution order, mirrored: per-agent model, else the
					// global default, else null (never a silent auto-select).
					$resolved = '' !== $stored_model
						? $stored_model
						: ( ModelSettings::has_default_model() ? ModelSettings::get_default_model() : null );
					$site_fallback   = ModelSettings::get_fallback_policy();
					$fallback_active = $site_fallback->enabled
						&& isset( $stored_meta['fallback'] )
						&& is_array( $stored_meta['fallback'] );

					$out = array(
						'agent_id' => $agent_id,
						'model'    => $stored_model,
						'resolved'        => $resolved,
						// Machine-readable runtime truth: per-agent candidates are
						// wired, but site fallback remains the opt-in activation
						// switch; agent metadata cannot turn fallback on by itself.
						'fallback_active' => $fallback_active,
					);

					if ( $fallback_included ) {
						$out['fallback_models'] = isset( $stored_meta['fallback']['candidates'] ) && is_array( $stored_meta['fallback']['candidates'] )
							? array_values( $stored_meta['fallback']['candidates'] )
							: array();
					}

					return $out;
				},
			)
		);
	}
);
