<?php
/**
 * Unit Tests — Stage B1: the provider-settings abilities + their gating.
 *
 * Boots includes/abilities/provider-settings-abilities.php through the kernel
 * Core\Registrar (the same harness the native ability tests use), then exercises:
 *   - get-provider-config on an unconfigured provider (configured=false, no key);
 *   - a set -> get round-trip surfacing a masked preview (never the full key);
 *   - set with an unknown provider id -> a typed WP_Error;
 *   - the redaction invariant: NO execute response path carries the raw key.
 *
 * And proves the module gating WITHOUT a new manifest: the abilities register
 * into the EXISTING always-active `settings` module (includes/modules.php), which
 * the Slot 5 PermissionStore already gates read/write like the native siblings,
 * and the shipped module count is unchanged (no duplicate/new `settings` module).
 *
 * @package WickedEvolutions\Mycelium\Tests\Unit
 */

use PHPUnit\Framework\TestCase;
use WickedEvolutions\Mycelium\Core\ModuleRegistry;
use WickedEvolutions\Mycelium\Core\PermissionStore;

class ProviderSettingsAbilitiesTest extends TestCase {

	private const GET = 'mycelium/settings-get-provider-config';
	private const SET = 'mycelium/settings-set-provider-key';

	protected function setUp(): void {
		global $_wp_options_store, $_wp_registered_abilities, $_wp_test_action_callbacks;
		$_wp_options_store         = array();
		$_wp_registered_abilities  = array();
		$_wp_test_action_callbacks = array();
	}

	private function repo_root(): string {
		return dirname( __DIR__, 2 );
	}

	/** Boot the ability file into a clean registry and fire the registration hook. */
	private function boot_abilities(): void {
		require $this->repo_root() . '/includes/abilities/provider-settings-abilities.php';
		do_action( 'wp_abilities_api_init' );
	}

	// ── the two abilities register into the settings category ────────────────────

	public function test_both_abilities_register_in_the_settings_category() {
		$this->boot_abilities();
		$abilities = wp_get_abilities();

		$this->assertArrayHasKey( self::GET, $abilities );
		$this->assertArrayHasKey( self::SET, $abilities );
		$this->assertSame( 'settings', $abilities[ self::GET ]['category'] );
		$this->assertSame( 'settings', $abilities[ self::SET ]['category'] );
		// Read = free, write = pro (kernel Registrar op-type defaults).
		$this->assertSame( 'free', $abilities[ self::GET ]['meta']['tier'] );
		$this->assertSame( 'pro', $abilities[ self::SET ]['meta']['tier'] );
		$this->assertTrue( $abilities[ self::GET ]['meta']['annotations']['readonly'] );
		$this->assertFalse( $abilities[ self::SET ]['meta']['annotations']['readonly'] );
	}

	// ── get on an unconfigured provider ──────────────────────────────────────────

	public function test_get_on_unconfigured_provider_reports_not_configured() {
		$this->boot_abilities();
		$result = myc_test_execute_ability( self::GET, array( 'provider_id' => 'openai' ) );

		$this->assertArrayHasKey( 'providers', $result );
		$this->assertCount( 1, $result['providers'] );
		$p = $result['providers'][0];
		$this->assertSame( 'openai', $p['provider_id'] );
		$this->assertFalse( $p['configured'] );
		$this->assertSame( '', $p['masked_preview'] );
		$this->assertSame( 'none', $p['key_source'] );
	}

	public function test_get_without_provider_id_lists_every_known_provider() {
		$this->boot_abilities();
		$result = myc_test_execute_ability( self::GET, null );
		$ids    = array_map( static fn( $p ) => $p['provider_id'], $result['providers'] );

		$this->assertContains( 'openai', $ids );
		$this->assertContains( 'anthropic', $ids );
		$this->assertContains( 'google', $ids );
		$this->assertContains( 'openrouter', $ids );
	}

	// ── set -> get round-trip with a masked preview ──────────────────────────────

	public function test_set_then_get_round_trip_surfaces_a_masked_preview() {
		$this->boot_abilities();

		$set = myc_test_execute_ability( self::SET, array( 'provider_id' => 'openrouter', 'api_key' => 'sk-or-v1-round7788' ) );
		$this->assertFalse( is_wp_error( $set ) );
		$this->assertFalse( $set['cleared'] );
		$this->assertTrue( $set['provider']['configured'] );
		$this->assertSame( '****7788', $set['provider']['masked_preview'] );
		$this->assertSame( 'connectors', $set['provider']['key_source'] );

		// The key really landed in the live connectors option.
		$this->assertSame( 'sk-or-v1-round7788', get_option( 'connectors_ai_openrouter_api_key' ) );

		// get now reports it configured with the same masked tail.
		$get = myc_test_execute_ability( self::GET, array( 'provider_id' => 'openrouter' ) );
		$this->assertTrue( $get['providers'][0]['configured'] );
		$this->assertSame( '****7788', $get['providers'][0]['masked_preview'] );
	}

	public function test_empty_api_key_clears_the_key() {
		$this->boot_abilities();
		myc_test_execute_ability( self::SET, array( 'provider_id' => 'openai', 'api_key' => 'sk-live-0000' ) );

		$cleared = myc_test_execute_ability( self::SET, array( 'provider_id' => 'openai', 'api_key' => '' ) );
		$this->assertTrue( $cleared['cleared'] );
		$this->assertFalse( $cleared['provider']['configured'] );
		$this->assertSame( 'none', $cleared['provider']['key_source'] );
		$this->assertFalse( get_option( 'connectors_ai_openai_api_key', false ) );
	}

	// ── unknown provider id -> typed error ───────────────────────────────────────

	public function test_set_with_unknown_provider_id_returns_a_typed_error() {
		$this->boot_abilities();
		$result = myc_test_execute_ability( self::SET, array( 'provider_id' => 'not-a-provider', 'api_key' => 'sk-x' ) );

		$this->assertTrue( is_wp_error( $result ) );
		$this->assertSame( 'mycelium_unknown_provider', $result->get_error_code() );
		// Nothing was written for the bogus id.
		$this->assertFalse( get_option( 'connectors_ai_not-a-provider_api_key', false ) );
	}

	public function test_get_with_unknown_provider_id_returns_a_typed_error() {
		$this->boot_abilities();
		$result = myc_test_execute_ability( self::GET, array( 'provider_id' => 'bogus' ) );
		$this->assertTrue( is_wp_error( $result ) );
		$this->assertSame( 'mycelium_unknown_provider', $result->get_error_code() );
	}

	// ── the redaction invariant: no response path carries the raw key ────────────

	public function test_no_execute_response_ever_contains_the_raw_key() {
		$this->boot_abilities();
		$secret = 'sk-DO-NOT-ECHO-abcd';

		$set    = myc_test_execute_ability( self::SET, array( 'provider_id' => 'anthropic', 'api_key' => $secret ) );
		$serial = json_encode( $set );
		$this->assertStringNotContainsString( $secret, $serial, 'set response must not echo the submitted key.' );
		$this->assertStringNotContainsString( 'DO-NOT-ECHO', $serial, 'no interior of the key leaks from set.' );
		$this->assertSame( '****abcd', $set['provider']['masked_preview'] );

		$get    = myc_test_execute_ability( self::GET, array( 'provider_id' => 'anthropic' ) );
		$serial = json_encode( $get );
		$this->assertStringNotContainsString( $secret, $serial, 'get response must not echo the stored key.' );
		$this->assertStringNotContainsString( 'DO-NOT-ECHO', $serial );

		$all = json_encode( myc_test_execute_ability( self::GET, null ) );
		$this->assertStringNotContainsString( $secret, $all, 'the bulk read must not echo any stored key.' );
	}

	// ── redaction holds on ERROR responses too, not only success responses ──────

	public function test_unknown_provider_error_response_never_echoes_the_submitted_key() {
		$this->boot_abilities();
		$secret = 'sk-UNKNOWN-PROVIDER-should-not-leak';

		$result = myc_test_execute_ability( self::SET, array( 'provider_id' => 'not-a-real-provider', 'api_key' => $secret ) );
		$this->assertTrue( is_wp_error( $result ) );
		$this->assertSame( 'mycelium_unknown_provider', $result->get_error_code() );

		$serial = json_encode( array( 'errors' => $result->errors, 'error_data' => $result->error_data ) );
		$this->assertStringNotContainsString( $secret, $serial, 'an unknown-provider error must not echo the submitted key.' );
		$this->assertStringNotContainsString( 'UNKNOWN-PROVIDER-should-not-leak', $serial );

		// Nothing was written for the bogus id either.
		$this->assertFalse( get_option( 'connectors_ai_not-a-real-provider_api_key', false ) );
	}

	// ── module gating WITHOUT a new manifest (the settings module is reused) ─────

	private function full_registry(): ModuleRegistry {
		global $_wp_test_action_callbacks;
		$_wp_test_action_callbacks = array();

		$inc = $this->repo_root() . '/includes/';
		require $inc . 'modules.php';
		require $inc . 'modules-fluent.php';
		require $inc . 'modules-suites.php';
		require $inc . 'modules-knowledge.php';
		require $inc . 'modules-skills-agents.php';

		$registry = new ModuleRegistry();
		do_action( 'mycelium_register_modules', $registry );
		return $registry;
	}

	public function test_settings_is_an_existing_known_gated_module() {
		global $_wp_options_store;
		$_wp_options_store = array();

		$store    = new PermissionStore( $this->full_registry() );
		$defaults = $store->default_permissions();

		$this->assertArrayHasKey( 'settings', $defaults );
		// Non-read-only default — read + write on, delete off — exactly like the
		// native skills/agents siblings.
		$this->assertSame( array( 'read' => true, 'write' => true, 'delete' => false ), $defaults['settings'] );
		$this->assertContains( 'settings', $store->known_modules() );
	}

	public function test_the_two_abilities_gate_by_operation_via_the_settings_module() {
		global $_wp_options_store;
		$_wp_options_store = array();

		$store = new PermissionStore( $this->full_registry() );

		$this->assertTrue( $store->is_ability_enabled( self::GET, 'settings', 'read' ) );
		$this->assertTrue( $store->is_ability_enabled( self::SET, 'settings', 'write' ) );
		// The settings category maps back to the settings module (derived, not hardcoded).
		$this->assertSame( 'settings', $store->category_to_module_map()['settings'] );
	}

	public function test_no_duplicate_or_new_settings_module_was_added() {
		$slugs = array_keys( $this->full_registry()->all() );
		// The shipped native surface is 47 modules; B1 adds NO module manifest
		// (it reuses the existing `settings` module), so the count is unchanged.
		$this->assertSame( 47, count( $slugs ), 'B1 must not add a settings manifest — the count stays 47.' );
		$this->assertContains( 'settings', $slugs );
	}
}
