<?php
/**
 * Unit Tests — Stage B1: ProviderCredentials made Connectors-first.
 *
 * The credential service now reads/writes the LIVE core-Connectors per-provider
 * option (`connectors_ai_{id}_api_key`) the provider adapters authenticate from,
 * with the pre-0.5 array option (`wp_ai_client_provider_credentials`) kept ONLY
 * as a documented read-compat fallback. This suite pins:
 *   - a write lands in the connectors option (never the legacy array);
 *   - a read resolves connectors-first, then legacy;
 *   - connectors wins when both stores carry a key;
 *   - an empty set clears BOTH managed stores (no phantom legacy key);
 *   - every read reports presence/shape only — the full key is NEVER echoed;
 *   - provider metadata (known set, display name, credentials_url, key source).
 *
 * @package WickedEvolutions\Mycelium\Tests\Unit
 */

use PHPUnit\Framework\TestCase;
use WickedEvolutions\Mycelium\Settings\ProviderCredentials;

class ProviderCredentialsConnectorsTest extends TestCase {

	protected function setUp(): void {
		global $_wp_options_store;
		$_wp_options_store = array();
	}

	private function connectors_opt( string $id ): string {
		return 'connectors_ai_' . $id . '_api_key';
	}

	// ── Write target: connectors option, not the legacy array ────────────────────

	public function test_write_lands_in_the_connectors_option() {
		ProviderCredentials::set_credential( 'openrouter', 'sk-or-v1-abcdEF1234' );

		$this->assertSame( 'sk-or-v1-abcdEF1234', get_option( $this->connectors_opt( 'openrouter' ) ) );
		// Legacy array never created.
		$this->assertFalse( get_option( ProviderCredentials::OPTION_PROVIDER_CREDENTIALS, false ) );
		$this->assertSame( 'connectors', ProviderCredentials::key_source( 'openrouter' ) );
	}

	public function test_read_resolves_the_connectors_option() {
		update_option( $this->connectors_opt( 'openai' ), 'sk-openai-KEY7890' );

		$this->assertTrue( ProviderCredentials::has_credential( 'openai' ) );
		$this->assertSame( 'connectors', ProviderCredentials::key_source( 'openai' ) );

		$preview = ProviderCredentials::preview( 'openai' );
		$this->assertTrue( $preview['configured'] );
		$this->assertSame( '****7890', $preview['masked'] );
	}

	// ── Legacy read-compat fallback ──────────────────────────────────────────────

	public function test_legacy_array_is_a_read_compat_fallback_when_connectors_absent() {
		// A pre-0.5 site: only the legacy array exists.
		update_option( ProviderCredentials::OPTION_PROVIDER_CREDENTIALS, array( 'anthropic' => 'sk-ant-legacyKEY42' ) );

		$this->assertTrue( ProviderCredentials::has_credential( 'anthropic' ) );
		$this->assertSame( 'legacy', ProviderCredentials::key_source( 'anthropic' ) );

		$preview = ProviderCredentials::preview( 'anthropic' );
		$this->assertTrue( $preview['configured'] );
		$this->assertSame( '****EY42', $preview['masked'] );
	}

	public function test_connectors_wins_when_both_stores_carry_a_key() {
		update_option( ProviderCredentials::OPTION_PROVIDER_CREDENTIALS, array( 'openai' => 'legacy-value-0000' ) );
		update_option( $this->connectors_opt( 'openai' ), 'connectors-value-9999' );

		$this->assertSame( 'connectors', ProviderCredentials::key_source( 'openai' ) );
		// Masked tail comes from the connectors value (the live store), not legacy.
		$this->assertSame( '****9999', ProviderCredentials::preview( 'openai' )['masked'] );
	}

	// ── Empty clears BOTH managed stores ─────────────────────────────────────────

	public function test_empty_set_clears_connectors_and_the_legacy_entry() {
		update_option( ProviderCredentials::OPTION_PROVIDER_CREDENTIALS, array( 'openai' => 'legacyKEY', 'google' => 'keep-google' ) );
		ProviderCredentials::set_credential( 'openai', 'sk-openai-live-1111' );
		$this->assertTrue( ProviderCredentials::has_credential( 'openai' ) );

		// Clear.
		$this->assertTrue( ProviderCredentials::set_credential( 'openai', '' ) );
		$this->assertFalse( ProviderCredentials::has_credential( 'openai' ) );
		$this->assertSame( 'none', ProviderCredentials::key_source( 'openai' ) );

		// The connectors option is gone and the legacy entry removed — no phantom key.
		$this->assertFalse( get_option( $this->connectors_opt( 'openai' ), false ) );
		$legacy = get_option( ProviderCredentials::OPTION_PROVIDER_CREDENTIALS, array() );
		$this->assertArrayNotHasKey( 'openai', $legacy );
		// A sibling provider's legacy key is preserved byte-identically.
		$this->assertSame( 'keep-google', $legacy['google'] );
	}

	public function test_clear_never_creates_the_legacy_option() {
		// Fresh site: no legacy array at all. A connectors set then clear must not
		// materialise the legacy option.
		ProviderCredentials::set_credential( 'openrouter', 'sk-or-v1-xyz' );
		ProviderCredentials::set_credential( 'openrouter', '' );
		$this->assertFalse( get_option( ProviderCredentials::OPTION_PROVIDER_CREDENTIALS, false ), 'the legacy option is never created.' );
	}

	// ── Redaction discipline: the full key is NEVER echoed ───────────────────────

	public function test_no_reader_ever_returns_the_full_key() {
		$secret = 'sk-SuperSecretValue-TAIL';
		ProviderCredentials::set_credential( 'openai', $secret );

		$config = ProviderCredentials::provider_config( 'openai' );
		$serial = json_encode( $config );

		$this->assertStringNotContainsString( $secret, $serial, 'provider_config must not carry the full key.' );
		$this->assertStringNotContainsString( 'SuperSecretValue', $serial, 'no interior of the key leaks.' );
		$this->assertSame( '****TAIL', $config['masked_preview'] );
		$this->assertTrue( $config['configured'] );

		// The bulk reader is presence/shape only across every provider.
		$all = json_encode( ProviderCredentials::all_provider_configs() );
		$this->assertStringNotContainsString( $secret, $all );
		$this->assertStringNotContainsString( 'SuperSecretValue', $all );
	}

	public function test_short_secret_is_fully_masked() {
		ProviderCredentials::set_credential( 'openai', 'abcd' );
		$this->assertSame( '****', ProviderCredentials::preview( 'openai' )['masked'] );
		ProviderCredentials::set_credential( 'openai', 'ab' );
		$this->assertSame( '**', ProviderCredentials::preview( 'openai' )['masked'] );
	}

	// ── Provider metadata / config shape ─────────────────────────────────────────

	public function test_unconfigured_provider_config_shape() {
		$config = ProviderCredentials::provider_config( 'google' );
		$this->assertSame(
			array( 'provider_id', 'display_name', 'configured', 'masked_preview', 'key_source', 'credentials_url' ),
			array_keys( $config )
		);
		$this->assertFalse( $config['configured'] );
		$this->assertSame( '', $config['masked_preview'] );
		$this->assertSame( 'none', $config['key_source'] );
		$this->assertSame( 'Google', $config['display_name'] );
		$this->assertNotSame( '', $config['credentials_url'] );
	}

	public function test_known_providers_and_validation() {
		$known = ProviderCredentials::known_providers();
		$this->assertContains( 'openai', $known );
		$this->assertContains( 'anthropic', $known );
		$this->assertContains( 'google', $known );
		$this->assertContains( 'openrouter', $known );

		$this->assertTrue( ProviderCredentials::is_known_provider( 'openai' ) );
		$this->assertFalse( ProviderCredentials::is_known_provider( 'not-a-provider' ) );
		$this->assertFalse( ProviderCredentials::is_known_provider( '' ) );
	}

	public function test_configured_providers_spans_providers_sorted() {
		ProviderCredentials::set_credential( 'openai', 'sk-a' );
		ProviderCredentials::set_credential( 'anthropic', 'sk-b' );
		$this->assertSame( array( 'anthropic', 'openai' ), ProviderCredentials::configured_providers() );
		$this->assertTrue( ProviderCredentials::any_configured() );

		ProviderCredentials::set_credential( 'openai', '' );
		$this->assertSame( array( 'anthropic' ), ProviderCredentials::configured_providers() );
	}

	public function test_absent_until_set_is_deterministic() {
		$this->assertFalse( ProviderCredentials::has_credential( 'openai' ) );
		$this->assertFalse( ProviderCredentials::any_configured() );
		$this->assertSame( array(), ProviderCredentials::configured_providers() );
		$this->assertSame( 'none', ProviderCredentials::key_source( 'openai' ) );
	}

	// ── Idempotent writes / clears report success truthfully (adversarial-review
	//    follow-up) — real WordPress returns FALSE from update_option() when the
	//    value is unchanged and from delete_option() when the option is already
	//    absent; neither is a failure when the store already matches intent. ────

	public function test_idempotent_reset_of_the_same_key_reports_success() {
		$this->assertTrue( ProviderCredentials::set_credential( 'openai', 'sk-same-key-0001' ) );

		// Re-setting the SAME key: update_option() returns false (real WP: the
		// submitted value already equals what's stored — a no-op) — the store
		// already matches intent, so this must be reported as success, not a 500.
		$this->assertTrue( ProviderCredentials::set_credential( 'openai', 'sk-same-key-0001' ) );
		$this->assertSame( 'sk-same-key-0001', get_option( $this->connectors_opt( 'openai' ) ) );
		$this->assertSame( 'connectors', ProviderCredentials::key_source( 'openai' ) );
	}

	public function test_clearing_a_never_configured_provider_reports_success() {
		// Fresh provider: no connectors option, no legacy entry anywhere.
		// delete_option() returns false (real WP: the option was already absent) —
		// nothing to clear is not a failure.
		$this->assertFalse( ProviderCredentials::has_credential( 'openrouter' ) );
		$this->assertTrue( ProviderCredentials::set_credential( 'openrouter', '' ) );
		$this->assertSame( 'none', ProviderCredentials::key_source( 'openrouter' ) );
	}

	public function test_clearing_a_legacy_only_provider_reports_success_and_key_source_becomes_none() {
		// A pre-0.5 site: only the legacy array carries this provider's key. The
		// connectors option was never created, so delete_option() on it returns
		// false (already absent) — yet the legacy entry IS removed. Success.
		update_option( ProviderCredentials::OPTION_PROVIDER_CREDENTIALS, array( 'google' => 'sk-legacy-google-9999' ) );
		$this->assertSame( 'legacy', ProviderCredentials::key_source( 'google' ) );

		$this->assertTrue( ProviderCredentials::set_credential( 'google', '' ) );
		$this->assertSame( 'none', ProviderCredentials::key_source( 'google' ) );

		$legacy = get_option( ProviderCredentials::OPTION_PROVIDER_CREDENTIALS, array() );
		$this->assertArrayNotHasKey( 'google', $legacy );
	}

	// ── LOW hardening 1: the service enforces its own is_known_provider() floor ──

	public function test_set_credential_rejects_an_unknown_provider_id_at_the_service_floor() {
		// The service itself validates provider_id — not only the ability layer —
		// so any future/direct caller of the public API gets the same guard.
		$this->assertFalse( ProviderCredentials::set_credential( 'not-a-provider', 'sk-x' ) );
		$this->assertFalse( get_option( 'connectors_ai_not-a-provider_api_key', false ), 'nothing is written for an unknown provider id.' );
		$this->assertSame( 'none', ProviderCredentials::key_source( 'not-a-provider' ) );

		$this->assertFalse( ProviderCredentials::set_credential( '', 'sk-x' ) );
	}

	// ── LOW hardening 2: redaction holds on a REJECTED write too (not just reads) ─

	public function test_a_rejected_set_never_leaks_the_attempted_key() {
		$secret = 'sk-REJECTED-Attempt-9999';
		$this->assertFalse( ProviderCredentials::set_credential( 'not-a-provider', $secret ) );

		// Nothing was stored, and no reader surfaces the attempted secret.
		$all = json_encode( ProviderCredentials::all_provider_configs() );
		$this->assertStringNotContainsString( $secret, $all );
		$this->assertStringNotContainsString( 'REJECTED-Attempt', $all );
	}
}
