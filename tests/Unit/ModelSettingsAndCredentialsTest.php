<?php
/**
 * Unit Tests — Stage A1 backend slices: the default-model setting, the provider
 * credential store, and the Agent contract's optional `model` field.
 *
 *   - ModelSettings: get/set/has the global default model (the B1 slice the loop's
 *     resolution reads).
 *   - ProviderCredentials: presence/shape reads over the SHARED
 *     wp_ai_client_provider_credentials store, and a per-provider write that merges
 *     without echoing secrets (the B2 slice).
 *   - Agent: the optional `model` frontmatter field imports into metadata and
 *     round-trips byte-faithfully, while a model-less agent gains no `model` key.
 *
 * @package WickedEvolutions\Mycelium\Tests\Unit
 */

use PHPUnit\Framework\TestCase;
use WickedEvolutions\Mycelium\Settings\ModelSettings;
use WickedEvolutions\Mycelium\Settings\ProviderCredentials;
use WickedEvolutions\AbilitiesForAI\Knowledge\Agent;

class ModelSettingsAndCredentialsTest extends TestCase {

	protected function setUp(): void {
		global $_wp_options_store;
		$_wp_options_store = array();
	}

	// ── ModelSettings (B1) ─────────────────────────────────────────────────────────

	public function test_default_model_is_empty_until_set() {
		$this->assertSame( '', ModelSettings::get_default_model() );
		$this->assertFalse( ModelSettings::has_default_model() );
	}

	public function test_set_and_get_default_model() {
		ModelSettings::set_default_model( 'openai/gpt-4o' );
		$this->assertSame( 'openai/gpt-4o', ModelSettings::get_default_model() );
		$this->assertTrue( ModelSettings::has_default_model() );
	}

	public function test_empty_set_clears_the_default_model() {
		ModelSettings::set_default_model( 'openai/gpt-4o' );
		ModelSettings::set_default_model( '' );
		$this->assertSame( '', ModelSettings::get_default_model() );
		$this->assertFalse( ModelSettings::has_default_model() );
	}

	// ── Idempotent writes / clears report success truthfully (train item 4 —
	//    the #36 read-back pattern applied to ModelSettings::set_default_model()).
	//    Real WordPress returns FALSE from update_option() when the submitted
	//    value is unchanged; that is a no-op, not a failure. ─────────────────────

	public function test_idempotent_reset_of_the_same_default_model_reports_success() {
		$this->assertTrue( ModelSettings::set_default_model( 'openai/gpt-4o' ) );

		// Re-setting the SAME value: update_option() returns false (real WP: the
		// submitted value already equals what's stored — a no-op) — the store
		// already matches intent, so this must be reported as success.
		$this->assertTrue( ModelSettings::set_default_model( 'openai/gpt-4o' ) );
		$this->assertSame( 'openai/gpt-4o', get_option( ModelSettings::OPTION_DEFAULT_MODEL ), 'store matches intent.' );
	}

	public function test_clearing_an_already_unset_default_model_reports_success() {
		// Fresh site: no default ever configured. Setting '' again is still a
		// no-op update_option() call (the option may not even exist yet) — never
		// a failure, because the store already matches the "no default" intent.
		$this->assertFalse( ModelSettings::has_default_model() );
		$this->assertTrue( ModelSettings::set_default_model( '' ) );
		$this->assertFalse( ModelSettings::has_default_model() );
	}

	public function test_default_model_store_matches_intent_after_idempotent_writes() {
		// Explicit store-matches-intent assertion, spanning both a re-set and a
		// re-clear so the no-op-false path is proven on both directions.
		ModelSettings::set_default_model( 'openai/gpt-4o' );
		ModelSettings::set_default_model( 'openai/gpt-4o' ); // no-op re-set
		$this->assertSame( 'openai/gpt-4o', get_option( ModelSettings::OPTION_DEFAULT_MODEL ) );

		ModelSettings::set_default_model( '' );
		$ok = ModelSettings::set_default_model( '' ); // no-op re-clear
		$this->assertTrue( $ok );
		$this->assertSame( '', get_option( ModelSettings::OPTION_DEFAULT_MODEL ) );
	}

	// ── ProviderCredentials (B2) ────────────────────────────────────────────────────

	public function test_credential_absent_until_set() {
		$this->assertFalse( ProviderCredentials::has_credential( 'openai' ) );
		$this->assertFalse( ProviderCredentials::any_configured() );
		$this->assertSame( array(), ProviderCredentials::configured_providers() );
		$this->assertSame( array( 'configured' => false, 'masked' => '' ), ProviderCredentials::preview( 'openai' ) );
	}

	public function test_set_credential_then_presence_and_masked_preview() {
		$this->assertTrue( ProviderCredentials::set_credential( 'openai', 'sk-secretkey1234' ) );

		$this->assertTrue( ProviderCredentials::has_credential( 'openai' ) );
		$this->assertTrue( ProviderCredentials::any_configured() );
		$this->assertSame( array( 'openai' ), ProviderCredentials::configured_providers() );

		$preview = ProviderCredentials::preview( 'openai' );
		$this->assertTrue( $preview['configured'] );
		// Masked: last 4 only, prefix starred — the full key is never echoed.
		$this->assertSame( '****1234', $preview['masked'] );
		$this->assertStringNotContainsString( 'secretkey', $preview['masked'] );
	}

	public function test_set_credential_writes_the_connectors_option_not_the_legacy_array() {
		// Connectors-first (Stage B1, A2 live correction): a write lands in the LIVE
		// core-Connectors per-provider option the adapters authenticate from, NOT the
		// pre-0.5 legacy array (which is never written/created).
		ProviderCredentials::set_credential( 'anthropic', 'sk-ant-xyz' );

		$this->assertSame( 'connectors_ai_anthropic_api_key', ProviderCredentials::connectors_option_name( 'anthropic' ) );
		$this->assertSame( 'sk-ant-xyz', get_option( 'connectors_ai_anthropic_api_key' ) );

		// The legacy array option is left untouched (its const still names the old store).
		$this->assertSame( 'wp_ai_client_provider_credentials', ProviderCredentials::OPTION_PROVIDER_CREDENTIALS );
		$this->assertFalse( get_option( ProviderCredentials::OPTION_PROVIDER_CREDENTIALS, false ) );
	}

	public function test_set_credential_merges_and_empty_removes_only_that_provider() {
		ProviderCredentials::set_credential( 'openai', 'sk-a' );
		ProviderCredentials::set_credential( 'anthropic', 'sk-b' );
		$this->assertSame( array( 'anthropic', 'openai' ), ProviderCredentials::configured_providers() );

		// Clearing one leaves the other byte-identical.
		ProviderCredentials::set_credential( 'openai', '' );
		$this->assertFalse( ProviderCredentials::has_credential( 'openai' ) );
		$this->assertTrue( ProviderCredentials::has_credential( 'anthropic' ) );
		$this->assertSame( array( 'anthropic' ), ProviderCredentials::configured_providers() );
	}

	// ── Agent contract: the optional `model` field ─────────────────────────────────

	public function test_agent_import_reads_the_model_field_into_metadata() {
		$raw  = "---\nname: writer\nrole: Writer\nallowed_abilities: [content/get]\napproval_policy: read-only\nmodel: openai/gpt-4o\n---\nWriter role prose\n";
		$data = Agent::import( $raw, array( 'content/get' ) );
		$this->assertSame( 'openai/gpt-4o', $data['metadata']['model'] );
	}

	public function test_model_bearing_agent_export_is_a_fixpoint_and_keeps_the_model() {
		$raw  = "---\nname: writer\nrole: Writer\nallowed_abilities: [content/get]\napproval_policy: read-only\nmodel: openai/gpt-4o\n---\nWriter role prose\n";
		$data = Agent::import( $raw, array( 'content/get' ) );

		$exported = Agent::export( (object) array( 'metadata' => $data['metadata'], 'content' => $data['content'] ) );
		$this->assertStringContainsString( 'model: openai/gpt-4o', $exported, 'the model is emitted in the exported frontmatter.' );

		// Export is a fixpoint: re-importing the export and re-exporting is identical,
		// and the model survives the round-trip.
		$reparsed = Agent::import( $exported, array( 'content/get' ) );
		$this->assertSame( 'openai/gpt-4o', $reparsed['metadata']['model'] );
		$this->assertSame(
			$exported,
			Agent::export( (object) array( 'metadata' => $reparsed['metadata'], 'content' => $reparsed['content'] ) ),
			'export is a fixpoint for a model-bearing agent.'
		);
	}

	public function test_agent_fallback_models_frontmatter_round_trips_to_fallback_metadata() {
		$raw  = "---\nname: writer\nrole: Writer\nallowed_abilities: [content/get]\napproval_policy: read-only\nmodel: primary:free\nfallback_models: [sibling:free, paid-tools]\n---\nWriter role prose\n";
		$data = Agent::import( $raw, array( 'content/get' ) );

		$this->assertSame( array( 'sibling:free', 'paid-tools' ), $data['metadata']['fallback']['candidates'] );

		$exported = Agent::export( (object) array( 'metadata' => $data['metadata'], 'content' => $data['content'] ) );
		$this->assertStringContainsString( 'fallback_models: [sibling:free, paid-tools]', $exported );

		$reparsed = Agent::import( $exported, array( 'content/get' ) );
		$this->assertSame( array( 'sibling:free', 'paid-tools' ), $reparsed['metadata']['fallback']['candidates'] );
		$this->assertSame(
			$exported,
			Agent::export( (object) array( 'metadata' => $reparsed['metadata'], 'content' => $reparsed['content'] ) ),
			'export is a fixpoint for a fallback-bearing agent.'
		);
	}

	public function test_model_less_agent_has_no_model_key_and_no_model_line() {
		$raw  = "---\nname: reader\nrole: Reader\nallowed_abilities: [content/get]\napproval_policy: read-only\n---\nReader role prose\n";
		$data = Agent::import( $raw, array( 'content/get' ) );
		$this->assertArrayNotHasKey( 'model', $data['metadata'], 'a model-less agent gains no model key.' );

		$exported = Agent::export( (object) array( 'metadata' => $data['metadata'], 'content' => $data['content'] ) );
		$this->assertStringNotContainsString( 'model:', $exported, 'no model line is emitted for a model-less agent.' );
	}
}
