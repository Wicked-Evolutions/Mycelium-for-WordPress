<?php
/**
 * Provider settings abilities (Stage B1 — the CREDENTIALS surface).
 *
 * Two Mycelium-native abilities that let an operator (or an AI client) read and
 * set provider API keys in the SAME store the provider adapters authenticate
 * from — core Connectors (`connectors_ai_{provider_id}_api_key`), with a
 * documented legacy read-compat fallback. See src/Settings/ProviderCredentials.php.
 *
 *   mycelium/settings/get-provider-config  read   — per-provider config state
 *                                                   (configured?, masked tail,
 *                                                   key source, credentials_url).
 *                                                   NEVER a full key.
 *   mycelium/settings/set-provider-key     write  — set (or clear, with an empty
 *                                                   value) a provider's key; echoes
 *                                                   back the same per-provider
 *                                                   config shape, NEVER the key.
 *
 * ── Category / module: the EXISTING `settings` module is reused, not duplicated ─
 * These abilities register into category `settings`. The `settings`
 * module/category ALREADY exists as an always-active, gated Mycelium module
 * (includes/modules.php: label "Settings", capability manage_options,
 * product_type core, detection null) — so the Slot 5 PermissionStore already
 * gates it with the non-read-only default { read:true, write:true, delete:false }.
 * A read is therefore free/enabled and a write is gated by the module's write
 * permission, exactly like the skills/agents/approvals/jobs/chat siblings.
 *
 * A SECOND `settings` manifest is deliberately NOT added: ModuleRegistry keys by
 * slug (last-registration-wins), so a duplicate would silently overwrite the core
 * manifest (duplication drift), and a differently-slugged module claiming the
 * `settings` category would be ignored by the category->module map (first-wins)
 * while breaking the shipped module-count invariant. Reuse is the correct,
 * drift-free path; ProviderSettingsAbilitiesTest proves `settings` is a known,
 * gated module and that both slugs gate by operation.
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
use WickedEvolutions\Mycelium\Settings\ProviderCredentials;

add_action(
	'wp_abilities_api_init',
	static function () {

		// The kernel Registrar for the `settings` module + `settings` category.
		// The permission gate (Slot 5 store) is injected when the host service
		// exists; in a unit/dump context the Registrar's allow-all fake applies.
		$args = array( 'capability' => 'manage_options' );
		if ( function_exists( 'mycelium_permission_gate' ) ) {
			$args['permission_gate'] = mycelium_permission_gate();
		}
		$reg = new Registrar( 'settings', 'settings', $args );

		// The per-provider config object shape — reused by both output schemas.
		$provider_config_schema = array(
			'type'       => 'object',
			'properties' => array(
				'provider_id'     => array( 'type' => 'string', 'description' => 'Provider id (e.g. openai, anthropic, google, openrouter).' ),
				'display_name'    => array( 'type' => 'string', 'description' => 'Human-readable provider name.' ),
				'configured'      => array( 'type' => 'boolean', 'description' => 'Whether a non-empty key is stored for this provider.' ),
				'masked_preview'  => array( 'type' => 'string', 'description' => 'A masked tail of the stored key (e.g. ****1234); empty when not configured. NEVER the full key.' ),
				'key_source'      => array(
					'type'        => 'string',
					'description' => 'Where the configured key resolves from. This backend reads the two option stores it manages (connectors|legacy|none); env and constant are reserved for a future slice reading the connector\'s own default-key resolution.',
					'enum'        => array( 'connectors', 'legacy', 'env', 'constant', 'none' ),
				),
				'credentials_url' => array( 'type' => 'string', 'description' => 'Where the operator obtains a key for this provider, when the connector declares one; else empty.' ),
			),
		);

		// ── mycelium/settings/get-provider-config ─────────────────────────────────────
		$reg->read(
			'mycelium/settings/get-provider-config',
			array(
				'label'         => 'Get Provider Config',
				'description'   => 'Report per-provider credential configuration state: whether a key is configured, a masked preview, the key source, and the credentials URL. Never returns a full key. Optionally restrict to a single provider id.',
				'input_schema'  => array(
					'type'       => 'object',
					'properties' => array(
						'provider_id' => array(
							'type'        => 'string',
							'description' => 'Optional. Restrict the result to a single provider id. Omit to return every known provider.',
						),
					),
				),
				'output_schema' => array(
					'type'       => 'object',
					'properties' => array(
						'providers' => array(
							'type'        => 'array',
							'items'       => $provider_config_schema,
							'description' => 'One config object per provider. Masked previews only — never a full key.',
						),
					),
				),
				'callback'      => static function ( $input = null ) {
					$input       = is_array( $input ) ? $input : array();
					$provider_id = isset( $input['provider_id'] ) ? trim( (string) $input['provider_id'] ) : '';

					if ( '' !== $provider_id ) {
						if ( ! ProviderCredentials::is_known_provider( $provider_id ) ) {
							return new \WP_Error(
								'mycelium_unknown_provider',
								sprintf(
									/* translators: 1: provider id, 2: known provider ids. */
									'Unknown provider id "%1$s". Known providers: %2$s.',
									$provider_id,
									implode( ', ', ProviderCredentials::known_providers() )
								),
								array( 'status' => 400, 'provider_id' => $provider_id )
							);
						}
						return array( 'providers' => array( ProviderCredentials::provider_config( $provider_id ) ) );
					}

					return array( 'providers' => ProviderCredentials::all_provider_configs() );
				},
			)
		);

		// ── mycelium/settings/set-provider-key ────────────────────────────────────────
		$reg->write(
			'mycelium/settings/set-provider-key',
			array(
				'label'         => 'Set Provider Key',
				'description'   => 'Store a provider API key in the live core-Connectors option (connectors_ai_{provider_id}_api_key) — the store the provider adapters authenticate from. An empty api_key CLEARS the stored key. Returns the resulting per-provider config (configured + masked preview); NEVER echoes the submitted key.',
				'input_schema'  => array(
					'type'       => 'object',
					'required'   => array( 'provider_id', 'api_key' ),
					'properties' => array(
						'provider_id' => array(
							'type'        => 'string',
							'description' => 'Provider id, validated against the AI Client registry / connectors (e.g. openai, anthropic, google, openrouter).',
						),
						'api_key'     => array(
							'type'        => 'string',
							'description' => 'The API key to store. An empty string CLEARS the provider\'s key. Never echoed back.',
						),
					),
				),
				'output_schema' => array(
					'type'       => 'object',
					'properties' => array(
						'provider' => $provider_config_schema,
						'cleared'  => array( 'type' => 'boolean', 'description' => 'True when an empty api_key cleared the stored key.' ),
					),
				),
				'callback'      => static function ( $input = null ) {
					$input       = is_array( $input ) ? $input : array();
					$provider_id = isset( $input['provider_id'] ) ? trim( (string) $input['provider_id'] ) : '';
					$api_key     = array_key_exists( 'api_key', $input ) ? (string) $input['api_key'] : '';

					if ( '' === $provider_id ) {
						return new \WP_Error(
							'mycelium_missing_provider',
							'A provider_id is required.',
							array( 'status' => 400 )
						);
					}
					if ( ! ProviderCredentials::is_known_provider( $provider_id ) ) {
						return new \WP_Error(
							'mycelium_unknown_provider',
							sprintf(
								/* translators: 1: provider id, 2: known provider ids. */
								'Unknown provider id "%1$s". Known providers: %2$s.',
								$provider_id,
								implode( ', ', ProviderCredentials::known_providers() )
							),
							array( 'status' => 400, 'provider_id' => $provider_id )
						);
					}

					$cleared = ( '' === trim( $api_key ) );
					$ok      = ProviderCredentials::set_credential( $provider_id, $api_key );
					if ( ! $ok ) {
						return new \WP_Error(
							'mycelium_credential_write_failed',
							sprintf(
								/* translators: %s: provider id. */
								'Failed to write the credential for provider "%s".',
								$provider_id
							),
							array( 'status' => 500, 'provider_id' => $provider_id )
						);
					}

					return array(
						'provider' => ProviderCredentials::provider_config( $provider_id ),
						'cleared'  => $cleared,
					);
				},
			)
		);
	}
);
