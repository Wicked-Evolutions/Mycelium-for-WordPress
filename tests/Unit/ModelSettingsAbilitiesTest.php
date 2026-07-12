<?php
/**
 * Unit Tests — Stage B2 stitch: the model-settings abilities (get-models,
 * set-default-model, set-agent-model) over the B2 model services.
 *
 * Boots includes/abilities/model-settings-abilities.php (plus agents-abilities.php,
 * since set-agent-model reuses mycelium_agent_find() + Document::update()) through
 * the kernel Core\Registrar, then exercises:
 *
 *   - get-models: happy path (served from a seeded cache), degraded (no live AI
 *     Client registry in this test lane => typed error, never fatal, never a
 *     fabricated entry), a text-only model flagged unusable WITH a reason, the
 *     provider_id filter, and refresh busting the cache.
 *   - set-default-model: round-trip, idempotent re-set, empty clears.
 *   - set-agent-model: round-trip + `resolved` falls back to the global default;
 *     a locked (bundled) agent rejects IDENTICALLY to mycelium/agents-update;
 *     clearing falls the agent back to the global default; the optional
 *     fallback_models override stores + validates (candidates trimmed/deduped).
 *
 * @package WickedEvolutions\Mycelium\Tests\Unit
 */

use PHPUnit\Framework\TestCase;
use WickedEvolutions\Mycelium\Settings\FallbackPolicy;
use WickedEvolutions\Mycelium\Settings\ModelSettings;
use WickedEvolutions\Mycelium\Providers\ModelCatalog;
use WickedEvolutions\Mycelium\Providers\ModelCatalogResult;
use WickedEvolutions\AbilitiesForAI\Knowledge\Document;
use WickedEvolutions\AbilitiesForAI\Knowledge\Agent;

class ModelSettingsAbilitiesTest extends TestCase {

	private const GET_MODELS       = 'mycelium/settings-get-models';
	private const SET_DEFAULT      = 'mycelium/settings-set-default-model';
	private const SET_AGENT_MODEL  = 'mycelium/settings-set-agent-model';

	protected function setUp(): void {
		global $_wp_options_store, $_wp_transient_store, $_wp_registered_abilities, $_wp_test_action_callbacks;
		$_wp_options_store         = array();
		$_wp_transient_store       = array();
		$_wp_registered_abilities  = array();
		$_wp_test_action_callbacks = array();
		unset( $GLOBALS['wpdb'] );
	}

	private function repo_root(): string {
		return dirname( __DIR__, 2 );
	}

	/** Boot agents-abilities.php + model-settings-abilities.php into a clean registry. */
	private function boot_abilities(): void {
		require $this->repo_root() . '/includes/abilities/agents-abilities.php';
		require $this->repo_root() . '/includes/abilities/model-settings-abilities.php';
		do_action( 'wp_abilities_api_init' );
	}

	// ── get-models ────────────────────────────────────────────────────────────────

	private function sample_rows() {
		return array(
			array(
				'provider_id'       => 'openrouter',
				'id'                => 'openai/gpt-oss-20b:free',
				'label'             => 'GPT OSS 20B (free)',
				'supported_options' => array( 'text', 'chat', 'functionDeclarations' ),
				'context_length'    => 8192,
			),
			array(
				'provider_id'       => 'openrouter',
				'id'                => 'some/text-only-model',
				'supported_options' => array( 'text', 'chat' ),
			),
			array(
				'provider_id'       => 'openai',
				'id'                => 'gpt-4o',
				'supported_options' => array( 'text', 'chat', 'functionDeclarations' ),
				'context_length'    => 128000,
				'is_free'           => false,
			),
		);
	}

	/** Seed the ModelCatalog transient so get() serves a "happy path" from cache. */
	private function seed_catalog_cache(): void {
		$result = ModelCatalogResult::ok( ModelCatalog::normalize_rows( $this->sample_rows() ) );
		set_transient( ModelCatalog::TRANSIENT_KEY, $result->to_cache_array(), 3600 );
	}

	public function test_get_models_happy_path_returns_normalized_entries_from_cache() {
		$this->boot_abilities();
		$this->seed_catalog_cache();

		$result = myc_test_execute_ability( self::GET_MODELS, null );

		$this->assertFalse( is_wp_error( $result ) );
		$this->assertCount( 3, $result['models'] );
		$this->assertTrue( $result['from_cache'] );
		$this->assertGreaterThan( 0, $result['generated_at'] );

		$by_id = array();
		foreach ( $result['models'] as $m ) {
			$by_id[ $m['id'] ] = $m;
		}
		$this->assertTrue( $by_id['openai/gpt-oss-20b:free']['tool_capable'] );
		$this->assertSame( 'overlay', $by_id['openai/gpt-oss-20b:free']['capability_source'] );
		$this->assertTrue( $by_id['openai/gpt-oss-20b:free']['is_free'] );
		$this->assertSame( 8192, $by_id['openai/gpt-oss-20b:free']['context_length'] );
	}

	public function test_get_models_degraded_without_a_live_registry_returns_typed_error() {
		$this->boot_abilities();
		// No cache seeded, no live AI Client SDK present in this test lane —
		// ModelCatalog::fetch_from_registry() throws, degrading typed. Never
		// fatal, never a fabricated (empty-but-silent-success) entry list.
		$result = myc_test_execute_ability( self::GET_MODELS, null );

		$this->assertTrue( is_wp_error( $result ) );
		$this->assertSame( 'mycelium_model_catalog_unavailable', $result->get_error_code() );
	}

	public function test_get_models_flags_text_only_model_unusable_with_reason() {
		$this->boot_abilities();
		$this->seed_catalog_cache();

		$result = myc_test_execute_ability( self::GET_MODELS, null );
		$text_only = null;
		foreach ( $result['models'] as $m ) {
			if ( 'some/text-only-model' === $m['id'] ) {
				$text_only = $m;
			}
		}
		$this->assertNotNull( $text_only );
		$this->assertFalse( $text_only['tool_capable'] );
		$this->assertNotSame( '', $text_only['reason'], 'a text-only model carries a non-empty reason.' );
		$this->assertStringContainsStringIgnoringCase( 'tool', $text_only['reason'] );

		// Reason never carries anything from the credential store.
		$this->assertStringNotContainsStringIgnoringCase( 'sk-', $text_only['reason'] );
		$this->assertStringNotContainsStringIgnoringCase( 'api_key', $text_only['reason'] );
	}

	public function test_get_models_filters_by_provider_id() {
		$this->boot_abilities();
		$this->seed_catalog_cache();

		$result = myc_test_execute_ability( self::GET_MODELS, array( 'provider_id' => 'openai' ) );
		$this->assertCount( 1, $result['models'] );
		$this->assertSame( 'gpt-4o', $result['models'][0]['id'] );
	}

	public function test_get_models_refresh_busts_the_cache() {
		$this->boot_abilities();
		$this->seed_catalog_cache();

		// refresh=true skips the cache and forces a fresh fetch — which, absent a
		// live AI Client SDK, degrades typed rather than silently reusing the
		// stale cached entries.
		$result = myc_test_execute_ability( self::GET_MODELS, array( 'refresh' => true ) );
		$this->assertTrue( is_wp_error( $result ) );
		$this->assertSame( 'mycelium_model_catalog_unavailable', $result->get_error_code() );
	}

	// ── set-default-model ────────────────────────────────────────────────────────

	public function test_set_default_model_round_trip() {
		$this->boot_abilities();
		$result = myc_test_execute_ability( self::SET_DEFAULT, array( 'model_id' => 'openai/gpt-4o' ) );

		$this->assertFalse( is_wp_error( $result ) );
		$this->assertSame( 'openai/gpt-4o', $result['default_model'] );
		$this->assertTrue( $result['configured'] );
		$this->assertSame( 'openai/gpt-4o', ModelSettings::get_default_model() );
	}

	public function test_set_default_model_idempotent_reset_reports_success() {
		$this->boot_abilities();
		myc_test_execute_ability( self::SET_DEFAULT, array( 'model_id' => 'openai/gpt-4o' ) );

		// Re-setting the SAME value: update_option() no-ops (real WP semantics) —
		// must still be reported as success, not mycelium_default_model_write_failed.
		$result = myc_test_execute_ability( self::SET_DEFAULT, array( 'model_id' => 'openai/gpt-4o' ) );
		$this->assertFalse( is_wp_error( $result ) );
		$this->assertSame( 'openai/gpt-4o', $result['default_model'] );
		$this->assertTrue( $result['configured'] );
	}

	public function test_set_default_model_empty_clears() {
		$this->boot_abilities();
		myc_test_execute_ability( self::SET_DEFAULT, array( 'model_id' => 'openai/gpt-4o' ) );

		$result = myc_test_execute_ability( self::SET_DEFAULT, array( 'model_id' => '' ) );
		$this->assertFalse( is_wp_error( $result ) );
		$this->assertSame( '', $result['default_model'] );
		$this->assertFalse( $result['configured'] );
		$this->assertFalse( ModelSettings::has_default_model() );
	}

	// ── set-agent-model ───────────────────────────────────────────────────────────

	/** Store an unlocked agent document (round-tripped through the real Document model). */
	private function store_agent( $slug, $locked = false ) {
		$data = Agent::import(
			"---\nname: {$slug}\nrole: r\nallowed_abilities: [content/get]\napproval_policy: read-only\n---\nrole prose",
			array( 'content/get' ),
			array( 'slug' => $slug, 'locked' => $locked )
		);
		$data['locked'] = $locked;
		return Document::create( $data );
	}

	public function test_set_agent_model_round_trip_and_resolved_falls_back_to_global_default() {
		$GLOBALS['wpdb'] = $this->kl_wpdb();
		$this->boot_abilities();
		$agent = $this->store_agent( 'writer' );

		// No global default configured yet: resolved is null until the agent's
		// own model is set.
		$result = myc_test_execute_ability( self::SET_AGENT_MODEL, array( 'agent_id' => (int) $agent->id, 'model_id' => 'openai/gpt-4o' ) );
		$this->assertFalse( is_wp_error( $result ) );
		$this->assertSame( (int) $agent->id, $result['agent_id'] );
		$this->assertSame( 'openai/gpt-4o', $result['model'] );
		$this->assertSame( 'openai/gpt-4o', $result['resolved'], 'the per-agent model resolves first.' );
		// No stored fallback override, and the site fallback policy is disabled by
		// default; the wiring exists, but there is no active runtime influence.
		$this->assertFalse( $result['fallback_active'] );

		// The store really holds it.
		$stored = Document::find( (int) $agent->id );
		$this->assertSame( 'openai/gpt-4o', $stored->metadata['model'] );
	}

	public function test_set_agent_model_locked_agent_rejects_identically_to_agents_update() {
		$GLOBALS['wpdb'] = $this->kl_wpdb();
		$this->boot_abilities();
		$agent = $this->store_agent( 'bundled-diagnostician', true );
		$this->assertTrue( (bool) $agent->locked, 'the stored agent really is locked.' );

		$result = myc_test_execute_ability( self::SET_AGENT_MODEL, array( 'agent_id' => (int) $agent->id, 'model_id' => 'openai/gpt-4o' ) );
		$this->assertTrue( is_wp_error( $result ) );
		$this->assertSame( 'locked', $result->get_error_code(), 'rejects with the SAME error code Document::update() (and mycelium/agents-update) uses.' );

		// Nothing was written.
		$stored = Document::find( (int) $agent->id );
		$this->assertArrayNotHasKey( 'model', (array) $stored->metadata );
	}

	public function test_set_agent_model_clear_falls_back_to_global_default() {
		$GLOBALS['wpdb'] = $this->kl_wpdb();
		$this->boot_abilities();
		ModelSettings::set_default_model( 'openai/gpt-4o-mini' );
		$agent = $this->store_agent( 'reader' );

		myc_test_execute_ability( self::SET_AGENT_MODEL, array( 'agent_id' => (int) $agent->id, 'model_id' => 'claude-sonnet-4' ) );

		$cleared = myc_test_execute_ability( self::SET_AGENT_MODEL, array( 'agent_id' => (int) $agent->id, 'model_id' => '' ) );
		$this->assertFalse( is_wp_error( $cleared ) );
		$this->assertSame( '', $cleared['model'] );
		$this->assertSame( 'openai/gpt-4o-mini', $cleared['resolved'], 'clearing falls the agent back to the global default.' );
	}

	public function test_set_agent_model_resolved_is_null_when_nothing_is_configured() {
		$GLOBALS['wpdb'] = $this->kl_wpdb();
		$this->boot_abilities();
		$agent = $this->store_agent( 'nobody' );

		$result = myc_test_execute_ability( self::SET_AGENT_MODEL, array( 'agent_id' => (int) $agent->id, 'model_id' => '' ) );
		$this->assertFalse( is_wp_error( $result ) );
		$this->assertSame( '', $result['model'] );
		$this->assertNull( $result['resolved'], 'no per-agent model and no global default => null, never a silent auto-select.' );
	}

	public function test_set_agent_model_missing_agent_id_returns_a_typed_error() {
		$this->boot_abilities();
		$result = myc_test_execute_ability( self::SET_AGENT_MODEL, array( 'model_id' => 'x' ) );
		$this->assertTrue( is_wp_error( $result ) );
		$this->assertSame( 'mycelium_missing_agent_id', $result->get_error_code() );
	}

	public function test_set_agent_model_unknown_agent_id_returns_a_typed_error() {
		$GLOBALS['wpdb'] = $this->kl_wpdb();
		$this->boot_abilities();
		$result = myc_test_execute_ability( self::SET_AGENT_MODEL, array( 'agent_id' => 999999, 'model_id' => 'x' ) );
		$this->assertTrue( is_wp_error( $result ) );
		$this->assertSame( 'not_found', $result->get_error_code() );
	}

	// ── set-agent-model: the optional fallback_models override ────────────────────

	public function test_set_agent_model_fallback_models_store_and_validate() {
		$GLOBALS['wpdb'] = $this->kl_wpdb();
		$this->boot_abilities();
		$agent = $this->store_agent( 'fallback-carrier' );

		$result = myc_test_execute_ability(
			self::SET_AGENT_MODEL,
			array(
				'agent_id'        => (int) $agent->id,
				'model_id'        => 'primary:free',
				// Duplicates + a blank entry — validated (trimmed, deduped, empties dropped)
				// by reusing FallbackPolicy's own clean_ids, not a parallel rule.
				'fallback_models' => array( 'sibling:free', 'sibling:free', '', 'paid-tools' ),
			)
		);

		$this->assertFalse( is_wp_error( $result ) );
		$this->assertSame( array( 'sibling:free', 'paid-tools' ), $result['fallback_models'] );
		$this->assertFalse( $result['fallback_active'], 'site fallback disabled means stored candidates are inert.' );

		// The store really holds it under the documented `fallback` metadata key,
		// in the FallbackPolicy::merge_agent_override contract shape.
		$stored = Document::find( (int) $agent->id );
		$this->assertSame( array( 'sibling:free', 'paid-tools' ), $stored->metadata['fallback']['candidates'] );
	}

	public function test_set_agent_model_fallback_active_requires_enabled_site_policy() {
		$GLOBALS['wpdb'] = $this->kl_wpdb();
		$this->boot_abilities();
		ModelSettings::set_fallback_policy( new FallbackPolicy( true, array( 'site-fallback' ), false ) );
		$agent = $this->store_agent( 'fallback-active' );

		$result = myc_test_execute_ability(
			self::SET_AGENT_MODEL,
			array(
				'agent_id'        => (int) $agent->id,
				'model_id'        => 'primary:free',
				'fallback_models' => array( 'sibling:free' ),
			)
		);

		$this->assertFalse( is_wp_error( $result ) );
		$this->assertTrue( $result['fallback_active'] );
	}

	public function test_set_agent_model_without_fallback_models_leaves_output_key_absent() {
		$GLOBALS['wpdb'] = $this->kl_wpdb();
		$this->boot_abilities();
		$agent = $this->store_agent( 'no-fallback' );

		$result = myc_test_execute_ability( self::SET_AGENT_MODEL, array( 'agent_id' => (int) $agent->id, 'model_id' => 'x' ) );
		$this->assertFalse( is_wp_error( $result ) );
		$this->assertArrayNotHasKey( 'fallback_models', $result );
	}

	public function test_set_agent_model_omitting_fallback_models_leaves_a_prior_override_untouched() {
		$GLOBALS['wpdb'] = $this->kl_wpdb();
		$this->boot_abilities();
		$agent = $this->store_agent( 'sticky-fallback' );

		myc_test_execute_ability(
			self::SET_AGENT_MODEL,
			array( 'agent_id' => (int) $agent->id, 'model_id' => 'primary:free', 'fallback_models' => array( 'sibling:free' ) )
		);

		// A later call that changes ONLY the model, omitting fallback_models,
		// must not clear the previously stored per-agent override (Document::
		// update()'s metadata merge is additive, never a blind overwrite).
		myc_test_execute_ability( self::SET_AGENT_MODEL, array( 'agent_id' => (int) $agent->id, 'model_id' => 'primary:paid' ) );

		$stored = Document::find( (int) $agent->id );
		$this->assertSame( array( 'sibling:free' ), $stored->metadata['fallback']['candidates'] );
	}

	// ── module registration + tiers ───────────────────────────────────────────────

	public function test_all_three_abilities_register_in_the_settings_category_with_expected_tiers() {
		$this->boot_abilities();
		$abilities = wp_get_abilities();

		foreach ( array( self::GET_MODELS, self::SET_DEFAULT, self::SET_AGENT_MODEL ) as $slug ) {
			$this->assertArrayHasKey( $slug, $abilities );
			$this->assertSame( 'settings', $abilities[ $slug ]['category'] );
		}
		$this->assertSame( 'free', $abilities[ self::GET_MODELS ]['meta']['tier'] );
		$this->assertSame( 'pro', $abilities[ self::SET_DEFAULT ]['meta']['tier'] );
		$this->assertSame( 'pro', $abilities[ self::SET_AGENT_MODEL ]['meta']['tier'] );
		$this->assertTrue( $abilities[ self::GET_MODELS ]['meta']['annotations']['readonly'] );
		$this->assertFalse( $abilities[ self::SET_DEFAULT ]['meta']['annotations']['readonly'] );
		$this->assertFalse( $abilities[ self::SET_AGENT_MODEL ]['meta']['annotations']['readonly'] );
	}

	/**
	 * An in-memory kl_documents $wpdb double — same contract as AgentJobsTest /
	 * ApprovalBudget7bTest: the Document model round-trips real
	 * create/find/update over it.
	 */
	private function kl_wpdb() {
		return new class {
			public $prefix = 'wp_';
			public $insert_id = 0;
			public $last_error = '';
			private $rows = array();
			private $next_id = 1;

			public function prepare( $query, ...$args ) {
				if ( 1 === count( $args ) && is_array( $args[0] ) ) {
					$args = $args[0];
				}
				$i = 0;
				return preg_replace_callback( '/%[dsif]|%i/', function ( $m ) use ( &$i, $args ) {
					$v = $args[ $i ] ?? '';
					$i++;
					if ( '%d' === $m[0] ) {
						return (string) (int) $v;
					}
					return "'" . str_replace( "'", "''", (string) $v ) . "'";
				}, $query );
			}

			public function esc_like( $text ) {
				return $text;
			}

			public function insert( $table, $data ) {
				if ( false !== strpos( $table, 'kl_revisions' ) ) {
					$this->insert_id = $this->next_id++;
					return 1;
				}
				$id                = $this->next_id++;
				$data['id']        = $id;
				$this->rows[ $id ] = $data;
				$this->insert_id   = $id;
				return 1;
			}

			public function update( $table, $data, $where ) {
				if ( false !== strpos( $table, 'kl_revisions' ) ) {
					return 1;
				}
				$id = (int) ( $where['id'] ?? 0 );
				if ( ! isset( $this->rows[ $id ] ) ) {
					return false;
				}
				foreach ( $data as $k => $v ) {
					$this->rows[ $id ][ $k ] = $v;
				}
				return 1;
			}

			public function get_row( $query ) {
				if ( preg_match( "/WHERE id = '?(\d+)'?/", $query, $m ) ) {
					$id = (int) $m[1];
					return isset( $this->rows[ $id ] ) ? (object) $this->rows[ $id ] : null;
				}
				if ( preg_match( "/doc_type = '([^']*)' AND slug = '([^']*)'/", $query, $m ) ) {
					foreach ( $this->rows as $row ) {
						if ( ( $row['doc_type'] ?? '' ) === $m[1] && ( $row['slug'] ?? '' ) === $m[2] ) {
							return (object) $row;
						}
					}
				}
				return null;
			}

			public function get_results( $query ) {
				return array();
			}

			public function get_var( $query ) {
				return 0;
			}

			public function get_col( $query ) {
				return array();
			}

			public function query( $query ) {
				return 1;
			}
		};
	}
}
