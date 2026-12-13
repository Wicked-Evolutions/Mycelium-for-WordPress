<?php
/**
 * Tests for ConnectedBridgesTab — Phase 3 content + the H.2.6 diagnostic seam.
 *
 * Verifies:
 *   - The empty-state copy when no clients are registered.
 *   - The H.2.6 diagnostic seam (filter contract preserved from Phase 2).
 *   - The bridges table renders columns + warning icon + revoke form.
 *   - The revoke handler verifies nonce + capability + cascades through ClientRegistry::revoke().
 *
 * @package WickedEvolutions\McpAdapter\Tests
 */

declare( strict_types=1 );

namespace WickedEvolutions\McpAdapter\Tests\Unit\Admin\Tabs;

use WickedEvolutions\McpAdapter\Admin\Tabs\ConnectedBridgesTab;
use WickedEvolutions\McpAdapter\Admin\Bridges\BoundaryAuditBuffer;
use WickedEvolutions\McpAdapter\Auth\OAuth\ScopeRegistry;
use WickedEvolutions\McpAdapter\Auth\OAuth\Consent\ConsentCallbackAllowance;
use WickedEvolutions\McpAdapter\Auth\OAuth\Consent\LastConsentLookup;
use WickedEvolutions\McpAdapter\Auth\OAuth\Consent\PolicyStore;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

class ConnectedBridgesTabTest extends TestCase {
	private const CALLBACK_CLIENT = 'fixture-consent-client';
	private const CALLBACK_URI = 'https://login.example.test/oauth/callback?registered=exact';
	private const CALLBACK_ORIGIN = 'https://login.example.test';

	private ?object $original_wpdb;

	protected function set_up(): void {
		parent::set_up();
		$this->original_wpdb = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wp_test_filters']  = array();
		$GLOBALS['wp_test_options']  = array();
		$GLOBALS['wp_test_fail_update_option'] = array();
		$GLOBALS['wp_test_users']    = array();
		$_GET = array();
		$_POST = array();
		// Default: empty client list. Tests can override $wpdb to seed rows.
		$GLOBALS['wpdb'] = new class {
			public string $prefix = 'wp_';
			public function get_results( $query ) { return array(); }
			public function get_row( $query ) { return null; }
			public function get_var( $query ) { return null; }
			public function prepare( $query, ...$args ) { return $query; }
			public function insert( $table, $data, $format = null ) { return 1; }
			public function update( $table, $data, $where, $format = null, $where_format = null ) { return 1; }
			public function query( $sql ) { return true; }
		};
	}

	protected function tear_down(): void {
		if ( null === $this->original_wpdb ) {
			unset( $GLOBALS['wpdb'] );
		} else {
			$GLOBALS['wpdb'] = $this->original_wpdb;
		}
		parent::tear_down();
	}

	// ─── Diagnostic seam (Phase 2 contract, must remain intact) ─────────────────

	public function test_diagnostic_filter_name_is_documented_contract(): void {
		$this->assertSame(
			'mcp_adapter_bridges_authorization_header_status',
			ConnectedBridgesTab::DIAGNOSTIC_FILTER
		);
	}

	public function test_render_emits_unknown_state_when_no_listener(): void {
		$_GET['connections_view'] = 'diagnostics';
		$html = $this->capture_render();
		$this->assertStringContainsString( 'wp-mcp-adapter-status-dot--unknown', $html );
		$this->assertStringContainsString( 'has not reported yet', $html );
	}

	public function test_render_uses_listener_status_when_filter_returns_ok(): void {
		$_GET['connections_view'] = 'diagnostics';
		add_filter( ConnectedBridgesTab::DIAGNOSTIC_FILTER, function () {
			return array(
				'state'    => 'ok',
				'message'  => 'Detected on last 100 requests.',
				'docs_url' => 'https://example.com/setup',
			);
		} );
		$html = $this->capture_render();
		$this->assertStringContainsString( 'wp-mcp-adapter-status-dot--ok', $html );
		$this->assertStringContainsString( 'Detected on last 100 requests.', $html );
		$this->assertStringContainsString( 'https://example.com/setup', $html );
	}

	public function test_render_uses_warn_when_header_missing(): void {
		$_GET['connections_view'] = 'diagnostics';
		add_filter( ConnectedBridgesTab::DIAGNOSTIC_FILTER, function () {
			return array(
				'state'   => 'warn',
				'message' => 'No Authorization header detected on last 100 requests.',
			);
		} );
		$html = $this->capture_render();
		$this->assertStringContainsString( 'wp-mcp-adapter-status-dot--warn', $html );
		$this->assertStringContainsString( 'No Authorization header detected', $html );
	}

	public function test_unknown_state_value_collapses_to_unknown(): void {
		$_GET['connections_view'] = 'diagnostics';
		add_filter( ConnectedBridgesTab::DIAGNOSTIC_FILTER, function () {
			return array( 'state' => 'panic', 'message' => 'should be ignored' );
		} );
		$html = $this->capture_render();
		$this->assertStringContainsString( 'wp-mcp-adapter-status-dot--unknown', $html );
	}

	// ─── Empty + table render ────────────────────────────────────────────────────

	public function test_empty_state_shows_helpful_copy(): void {
		$html = $this->capture_render();
		// Phase 3 copy — operator-facing message.
		$this->assertStringContainsString( 'No registered clients are currently active', $html );
		$this->assertStringContainsString( 'No bridges yet', $html );
	}

	public function test_table_renders_with_seeded_clients(): void {
		$clients = array(
			(object) array(
				'client_id'        => 'cid-table-1',
				'client_name'      => 'Test Bridge One',
				'software_id'      => 'com.example.bridge',
				'software_version' => '1.0.0',
				'scopes'           => 'abilities:read',
				'registered_ip'    => '127.0.0.1',
				'registered_at'    => '2026-04-01 12:00:00',
			),
		);
		$this->seed_client_list( $clients );

		$html = $this->capture_render();
		$this->assertStringContainsString( 'Test Bridge One', $html );
		$this->assertStringContainsString( 'Requested / latest granted scopes', $html );
		$this->assertStringContainsString( 'wp-mcp-bridges-table', $html );
		// Revoke form rendered with client_id.
		$this->assertStringContainsString( 'cid-table-1', $html );
		$this->assertStringContainsString( 'mcp_bridges_action', $html );
		$this->assertStringContainsString( 'class="wp-mcp-connection-layout"', $html );
		$_GET['mcp_client'] = 'missing-client';
		$this->assertStringNotContainsString( 'has-inspector', $this->capture_render() );
	}

	public function test_selected_client_renders_inspector_with_only_registration_and_latest_token_metadata(): void {
		$clients = array(
			(object) array(
				'client_id' => 'cid-inspect', 'client_name' => 'Inspectable Client',
				'software_id' => 'com.example.client', 'software_version' => '1.2.3',
				'scopes' => 'openid abilities:read', 'registered_ip' => '127.0.0.1',
				'registered_at' => '2026-04-01 12:00:00', 'redirect_uris' => '["https://example.com/callback"]',
			),
		);
		$this->seed_client_list( $clients );
		$_GET = array( 'connections_view' => 'clients', 'mcp_client' => 'cid-inspect' );
		$html = $this->capture_render();
		$this->assertStringContainsString( 'wp-mcp-client-inspector', $html );
		$this->assertStringContainsString( 'wp-mcp-connection-layout has-inspector', $html );
		$this->assertStringContainsString( 'Requested scopes', $html );
		$this->assertStringContainsString( 'Latest granted scopes', $html );
		$this->assertStringContainsString( 'Server-recorded renewal', $html );
		$this->assertStringContainsString( 'Not yet verified', $html );
		$this->assertStringContainsString( 'https://example.com/callback', $html );
		$this->assertStringNotContainsString( 'client_secret', $html );
	}

	/** @dataProvider client_warning_provider */
	public function test_client_state_preserves_consent_and_refresh_warnings( string $state, bool $near_cap ): void {
		$client = (object) array( 'client_id' => 'cid-warning', 'client_name' => 'Warning fixture', 'scopes' => 'abilities:read' );
		$token = 'registered' === $state ? null : (object) array( 'user_id' => 7, 'scope' => 'abilities:read', 'expires_at' => gmdate( 'Y-m-d H:i:s', time() + ( 'expired' === $state ? -3600 : 3600 ) ) );
		$this->seed_client_list( array( $client ), $token );
		if ( $near_cap ) {
			LastConsentLookup::record( 'cid-warning', 7, time() - ( PolicyStore::consent_max_silent_days() - 10 ) * 86400 );
		}
		$_GET['mcp_client'] = 'cid-warning';
		$html = $this->capture_render();
		if ( $near_cap ) {
			$this->assertSame( 2, substr_count( $html, 'Interactive consent is due for reconfirmation soon.' ) );
		} else {
			$this->assertStringNotContainsString( 'Interactive consent is due for reconfirmation soon.', $html );
		}
		if ( 'expired' === $state ) {
			$this->assertStringContainsString( 'A refresh grant may remain usable.', $html );
			$this->assertStringContainsString( 'cannot determine whether a refresh grant remains usable', $html );
		} elseif ( 'registered' === $state ) {
			$this->assertStringContainsString( 'Registered only', $html );
			$this->assertStringNotContainsString( 'A refresh grant may remain usable.', $html );
		}
	}

	public static function client_warning_provider(): array {
		return array( 'near cap' => array( 'current', true ), 'expired' => array( 'expired', false ), 'registered only' => array( 'registered', false ) );
	}

	public function test_catalog_scopes_and_all_retained_boundary_events_have_operator_labels_and_identifiers(): void {
		$clients = array(
			(object) array( 'client_id' => 'cid-labels', 'client_name' => 'Labels', 'software_id' => '', 'software_version' => '', 'scopes' => implode( ' ', ScopeRegistry::all_scopes() ), 'registered_ip' => '', 'registered_at' => '2026-04-01 12:00:00' ),
		);
		$this->seed_client_list( $clients );
		foreach ( array( 'boundary.oauth_token_issued', 'boundary.oauth_token_refreshed', 'boundary.oauth_token_revoked', 'boundary.oauth_authorization_granted', 'boundary.oauth_authorization_auto_approved', 'boundary.oauth_authorization_denied', 'boundary.oauth_authorize_error', 'boundary.oauth_invalid_token' ) as $event ) {
			BoundaryAuditBuffer::capture( $event );
		}
		$clients_html = $this->capture_render();
		$this->assertStringContainsString( 'Selected routine read categories:', $clients_html );
		$this->assertStringContainsString( 'Read Users abilities (sensitive: explicit grant required)', $clients_html );
		$this->assertStringContainsString( 'Write Fluent Crm abilities (suite: explicit grant required)', $clients_html );
		$this->assertStringContainsString( 'Delete Cache abilities (explicit grant required)', $clients_html );
		$this->assertStringContainsString( 'Delete Blocks abilities (explicit grant required)', $clients_html );
		$this->assertStringContainsString( 'Write Revisions abilities (explicit grant required)', $clients_html );
		$this->assertStringNotContainsString( 'Unrecognized scope', $clients_html );
		$_GET['connections_view'] = 'activity';
		$html = $this->capture_render();
		foreach ( array( 'Access token issued', 'Access token refreshed', 'Access token revoked', 'Authorization granted', 'Authorization automatically approved', 'Authorization denied', 'Authorization request failed', 'Invalid token rejected', 'boundary.oauth_invalid_token' ) as $expected ) {
			$this->assertStringContainsString( $expected, $html );
		}
	}

	// ─── Revoke handler ──────────────────────────────────────────────────────────

	public function test_handle_action_does_nothing_without_capability(): void {
		$GLOBALS['wp_test_caps'] = array();
		$_POST = array(
			ConnectedBridgesTab::ACTION_FIELD => ConnectedBridgesTab::ACTION_REVOKE,
			ConnectedBridgesTab::NONCE_FIELD  => 'test-nonce',
			'client_id'                       => 'cid-x',
		);
		$revoke_calls = $this->spy_revokes();
		ConnectedBridgesTab::handle_action();
		$this->assertSame( 0, $revoke_calls() );
	}

	public function test_handle_action_does_nothing_without_valid_nonce(): void {
		$GLOBALS['wp_test_caps'] = array( 'manage_options' => true );
		$_POST = array(
			ConnectedBridgesTab::ACTION_FIELD => ConnectedBridgesTab::ACTION_REVOKE,
			ConnectedBridgesTab::NONCE_FIELD  => 'wrong-nonce',
			'client_id'                       => 'cid-x',
		);
		$revoke_calls = $this->spy_revokes();
		ConnectedBridgesTab::handle_action();
		$this->assertSame( 0, $revoke_calls() );
	}

	public function test_handle_action_revokes_when_nonce_and_capability_present(): void {
		$GLOBALS['wp_test_caps'] = array( 'manage_options' => true );
		$_POST = array(
			ConnectedBridgesTab::ACTION_FIELD => ConnectedBridgesTab::ACTION_REVOKE,
			ConnectedBridgesTab::NONCE_FIELD  => 'test-nonce',
			'client_id'                       => 'cid-revoke',
		);
		$revoke_calls = $this->spy_revokes();
		try {
			ConnectedBridgesTab::handle_action();
		} catch ( \WickedEvolutions\McpAdapter\Tests\RedirectException $e ) {
			// Redirect is expected on success — caught by the test stub.
		}
		$this->assertSame( 1, $revoke_calls() );
	}

	public function test_handle_action_saves_a_valid_site_renewal_policy(): void {
		$GLOBALS['wp_test_caps'] = array( 'manage_options' => true );
		$_POST = array(
			ConnectedBridgesTab::ACTION_FIELD => ConnectedBridgesTab::ACTION_SAVE_POLICY,
			ConnectedBridgesTab::NONCE_FIELD => 'test-nonce',
			'access_ttl_value' => '1',
			'access_ttl_unit' => 'hours',
			'refresh_token_timeout_value' => '2',
			'refresh_token_timeout_unit' => 'hours',
			'authorization_deadline_days' => '30',
		);

		ConnectedBridgesTab::handle_action();
		$this->assertSame(
			array( 'access_ttl_seconds' => 3600, 'refresh_token_timeout_seconds' => 7200, 'authorization_deadline_days' => 30 ),
			$GLOBALS['wp_test_options'][ PolicyStore::OPTION_RENEWAL_POLICY ]
		);
		$this->assertStringContainsString( 'Authorization policy saved.', $this->capture_render() );
	}

	public function test_handle_action_saves_a_ninety_day_access_policy_from_day_controls(): void {
		$GLOBALS['wp_test_caps'] = array( 'manage_options' => true );
		$_POST = array(
			ConnectedBridgesTab::ACTION_FIELD => ConnectedBridgesTab::ACTION_SAVE_POLICY,
			ConnectedBridgesTab::NONCE_FIELD => 'test-nonce',
			'access_ttl_value' => '90',
			'access_ttl_unit' => 'days',
			'refresh_token_timeout_value' => '365',
			'refresh_token_timeout_unit' => 'days',
			'authorization_deadline_days' => '0',
		);

		ConnectedBridgesTab::handle_action();
		$this->assertSame(
			array( 'access_ttl_seconds' => 7776000, 'refresh_token_timeout_seconds' => 31536000, 'authorization_deadline_days' => 0 ),
			$GLOBALS['wp_test_options'][ PolicyStore::OPTION_RENEWAL_POLICY ]
		);
		$this->assertStringContainsString( 'Authorization policy saved.', $this->capture_render() );
	}

	public function test_policy_duration_controls_round_trip_exact_custom_seconds(): void {
		$GLOBALS['wp_test_caps'] = array( 'manage_options' => true );
		$_POST = array(
			ConnectedBridgesTab::ACTION_FIELD => ConnectedBridgesTab::ACTION_SAVE_POLICY,
			ConnectedBridgesTab::NONCE_FIELD => 'test-nonce',
			'access_ttl_value' => '601',
			'access_ttl_unit' => 'seconds',
			'refresh_token_timeout_value' => '7201',
			'refresh_token_timeout_unit' => 'seconds',
			'authorization_deadline_days' => '0',
		);

		ConnectedBridgesTab::handle_action();
		$this->assertSame(
			array( 'access_ttl_seconds' => 601, 'refresh_token_timeout_seconds' => 7201, 'authorization_deadline_days' => 0 ),
			$GLOBALS['wp_test_options'][ PolicyStore::OPTION_RENEWAL_POLICY ]
		);
		$html = $this->capture_render();
		$this->assertStringContainsString( 'name="access_ttl_value" value="601"', $html );
		$this->assertStringContainsString( 'name="refresh_token_timeout_value" value="7201"', $html );
		$this->assertSame( 2, substr_count( $html, 'value="seconds" selected' ) );
	}

	public function test_policy_duration_controls_render_whole_days_for_common_durations(): void {
		$GLOBALS['wp_test_options'][ PolicyStore::OPTION_RENEWAL_POLICY ] = array( 'access_ttl_seconds' => 7776000, 'refresh_token_timeout_seconds' => 31536000, 'authorization_deadline_days' => 0 );

		$html = $this->capture_render();
		$this->assertStringContainsString( 'name="access_ttl_value" value="90"', $html );
		$this->assertStringContainsString( 'name="refresh_token_timeout_value" value="365"', $html );
		$this->assertSame( 2, substr_count( $html, 'value="days" selected' ) );
		$this->assertStringContainsString( 'for="access_ttl_unit"', $html );
		$this->assertStringContainsString( 'id="refresh_token_timeout_unit"', $html );
		$this->assertStringContainsString( 'does not change tokens already issued', $html );
		$this->assertStringContainsString( 'actual token expiry', $html );
	}

	public function test_policy_save_requires_capability_and_nonce(): void {
		$GLOBALS['wp_test_caps'] = array();
		$_POST = array(
			ConnectedBridgesTab::ACTION_FIELD => ConnectedBridgesTab::ACTION_SAVE_POLICY,
			ConnectedBridgesTab::NONCE_FIELD => 'test-nonce',
			'access_ttl_value' => '90',
			'access_ttl_unit' => 'days',
			'refresh_token_timeout_value' => '365',
			'refresh_token_timeout_unit' => 'days',
			'authorization_deadline_days' => '0',
		);
		ConnectedBridgesTab::handle_action();
		$this->assertArrayNotHasKey( PolicyStore::OPTION_RENEWAL_POLICY, $GLOBALS['wp_test_options'] );

		$GLOBALS['wp_test_caps'] = array( 'manage_options' => true );
		$_POST[ ConnectedBridgesTab::NONCE_FIELD ] = 'wrong-nonce';
		ConnectedBridgesTab::handle_action();
		$this->assertArrayNotHasKey( PolicyStore::OPTION_RENEWAL_POLICY, $GLOBALS['wp_test_options'] );
	}

	public function test_policy_save_rejects_an_oversized_duration_before_numeric_conversion(): void {
		$GLOBALS['wp_test_caps'] = array( 'manage_options' => true );
		$_POST = array(
			ConnectedBridgesTab::ACTION_FIELD => ConnectedBridgesTab::ACTION_SAVE_POLICY,
			ConnectedBridgesTab::NONCE_FIELD => 'test-nonce',
			'access_ttl_value' => str_repeat( '9', 1000 ),
			'access_ttl_unit' => 'days',
			'refresh_token_timeout_value' => '365',
			'refresh_token_timeout_unit' => 'days',
			'authorization_deadline_days' => '0',
		);

		ConnectedBridgesTab::handle_action();
		$this->assertArrayNotHasKey( PolicyStore::OPTION_RENEWAL_POLICY, $GLOBALS['wp_test_options'] );
		$this->assertStringContainsString( 'The policy was not saved.', $this->capture_render() );
	}

	public function test_policy_save_rejects_array_valued_post_fields_without_casting(): void {
		$GLOBALS['wp_test_caps'] = array( 'manage_options' => true );
		$valid = array(
			ConnectedBridgesTab::ACTION_FIELD => ConnectedBridgesTab::ACTION_SAVE_POLICY,
			ConnectedBridgesTab::NONCE_FIELD => 'test-nonce',
			'access_ttl_value' => '90',
			'access_ttl_unit' => 'days',
			'refresh_token_timeout_value' => '365',
			'refresh_token_timeout_unit' => 'days',
			'authorization_deadline_days' => '0',
		);

		foreach ( array( 'access_ttl_value', 'access_ttl_unit', 'refresh_token_timeout_value', 'refresh_token_timeout_unit', 'authorization_deadline_days' ) as $field ) {
			$GLOBALS['wp_test_options'] = array();
			$_POST = $valid;
			$_POST[ $field ] = array( 'malformed' );
			ConnectedBridgesTab::handle_action();
			$this->assertArrayNotHasKey( PolicyStore::OPTION_RENEWAL_POLICY, $GLOBALS['wp_test_options'], $field . ' must fail closed.' );
		}

		$legacy = array(
			ConnectedBridgesTab::ACTION_FIELD => ConnectedBridgesTab::ACTION_SAVE_POLICY,
			ConnectedBridgesTab::NONCE_FIELD => 'test-nonce',
			'access_ttl_seconds' => '7776000',
			'refresh_token_timeout_seconds' => '31536000',
			'authorization_deadline_days' => '0',
		);
		foreach ( array( 'access_ttl_seconds', 'refresh_token_timeout_seconds' ) as $field ) {
			$GLOBALS['wp_test_options'] = array();
			$_POST = $legacy;
			$_POST[ $field ] = array( 'malformed' );
			ConnectedBridgesTab::handle_action();
			$this->assertArrayNotHasKey( PolicyStore::OPTION_RENEWAL_POLICY, $GLOBALS['wp_test_options'], $field . ' must fail closed.' );
		}
	}

	public function test_handle_action_rejects_invalid_policy_without_replacing_saved_values(): void {
		$GLOBALS['wp_test_caps'] = array( 'manage_options' => true );
		$GLOBALS['wp_test_options'][ PolicyStore::OPTION_RENEWAL_POLICY ] = array( 'access_ttl_seconds' => 600, 'refresh_token_timeout_seconds' => 7200, 'authorization_deadline_days' => 0 );
		$_POST = array(
			ConnectedBridgesTab::ACTION_FIELD => ConnectedBridgesTab::ACTION_SAVE_POLICY,
			ConnectedBridgesTab::NONCE_FIELD => 'test-nonce',
			'access_ttl_seconds' => '7200',
			'refresh_token_timeout_seconds' => '7200',
			'authorization_deadline_days' => '0',
		);

		ConnectedBridgesTab::handle_action();
		$this->assertSame( 600, $GLOBALS['wp_test_options'][ PolicyStore::OPTION_RENEWAL_POLICY ]['access_ttl_seconds'] );
		$this->assertStringContainsString( 'The policy was not saved.', $this->capture_render() );
	}

	public function test_policy_storage_failure_retains_prior_values_and_is_visible(): void {
		$GLOBALS['wp_test_caps'] = array( 'manage_options' => true );
		$GLOBALS['wp_test_options'][ PolicyStore::OPTION_RENEWAL_POLICY ] = array( 'access_ttl_seconds' => 600, 'refresh_token_timeout_seconds' => 7200, 'authorization_deadline_days' => 0 );
		$GLOBALS['wp_test_fail_update_option'][ PolicyStore::OPTION_RENEWAL_POLICY ] = true;
		$_POST = array(
			ConnectedBridgesTab::ACTION_FIELD => ConnectedBridgesTab::ACTION_SAVE_POLICY,
			ConnectedBridgesTab::NONCE_FIELD => 'test-nonce',
			'access_ttl_seconds' => '600',
			'refresh_token_timeout_seconds' => '7200',
			'authorization_deadline_days' => '30',
		);

		ConnectedBridgesTab::handle_action();
		$this->assertSame( 0, $GLOBALS['wp_test_options'][ PolicyStore::OPTION_RENEWAL_POLICY ]['authorization_deadline_days'] );
		$this->assertStringContainsString( 'The policy could not be saved.', $this->capture_render() );
	}

	public function test_temporary_callback_save_and_removal_are_bound_to_the_actual_registration(): void {
		$binding = $this->prepare_callback_fixture();
		try {
			$html = $this->capture_render();
			$this->assertStringContainsString( 'Temporary consent callback', $html );
			$this->assertStringContainsString( '<code>' . ConsentCallbackAllowance::fingerprint( $binding ) . '</code>', $html );
			$this->assertStringContainsString( 'Allow for 8 minutes', $html );
			$this->assertStringNotContainsString( 'DedicatedConsentMember', $html );
			preg_match( '~<details class="wp-mcp-consent-callback-settings".*?</details>~s', $html, $form );
			$this->assertNotEmpty( $form );
			$this->assertStringNotContainsString( 'registered=exact', $form[0] );
			$this->assertStringContainsString( wp_create_nonce( ConnectedBridgesTab::ACTION_SAVE_CALLBACK . '_' . $binding ), $form[0] );

			ConnectedBridgesTab::handle_action();
			$html = $this->capture_render();
			$this->assertStringContainsString( 'Temporary callback allowance saved.', $html );
			$this->assertStringContainsString( 'Allows https://app.example.test until', $html );
			$this->assertStringContainsString( 'Remove allowance', $html );
			$this->assertStringContainsString( '<code>DedicatedConsentMember</code>', $html );
			$this->assertStringNotContainsString( 'Allow for 8 minutes', $html );
			unset( $GLOBALS['wp_test_caps']['list_users'] );
			$this->assertStringNotContainsString( 'DedicatedConsentMember', $this->capture_render() );

			$record = ConsentCallbackAllowance::active( $binding, self::CALLBACK_ORIGIN );
			$this->assertSame( 9, $record['user_id'] );
			$this->assertSame( array( 'origin', 'user_id', 'expires_at', 'id' ), array_keys( $record ) );
			$this->assertNotNull( $GLOBALS['wpdb']->get_row( 'kl_oauth_clients' ) );

			$save = $_POST;
			$_POST[ ConnectedBridgesTab::ACTION_FIELD ] = ConnectedBridgesTab::ACTION_REMOVE_CALLBACK;
			$_POST['callback_allowance_id'] = $record['id'];
			ConnectedBridgesTab::handle_action();
			$this->assertSame( $record, ConsentCallbackAllowance::active( $binding, self::CALLBACK_ORIGIN ) );
			$_POST['mcp_bridges_callback_nonce'] = wp_create_nonce( ConnectedBridgesTab::ACTION_REMOVE_CALLBACK . '_' . $binding . '_' . $record['id'] );
			$remove = $_POST;
			ConnectedBridgesTab::handle_action();
			$this->assertNull( ConsentCallbackAllowance::active( $binding, self::CALLBACK_ORIGIN ) );
			$this->assertStringContainsString( 'Temporary callback allowance removed.', $this->capture_render() );
			$this->assertNotNull( $GLOBALS['wpdb']->get_row( 'kl_oauth_clients' ) );

			$GLOBALS['wp_test_caps']['list_users'] = true;
			$_POST = $save;
			ConnectedBridgesTab::handle_action();
			$replacement = ConsentCallbackAllowance::active( $binding, self::CALLBACK_ORIGIN );
			$this->assertNotNull( $replacement );
			$this->assertNotSame( $record['id'], $replacement['id'] );
			$_POST = $remove;
			ConnectedBridgesTab::handle_action();
			$this->assertSame( $replacement, ConsentCallbackAllowance::active( $binding, self::CALLBACK_ORIGIN ) );
			$_POST['callback_allowance_id'] = $replacement['id'];
			ConnectedBridgesTab::handle_action();
			$this->assertSame( $replacement, ConsentCallbackAllowance::active( $binding, self::CALLBACK_ORIGIN ) );
			$GLOBALS['wp_test_users'][9]['site_memberships'] = array( 2 );
			$html = $this->capture_render();
			$this->assertStringNotContainsString( 'DedicatedConsentMember', $html );
			$this->assertStringContainsString( 'Remove allowance', $html );
			$_POST['mcp_bridges_callback_nonce'] = wp_create_nonce( ConnectedBridgesTab::ACTION_REMOVE_CALLBACK . '_' . $binding . '_' . $replacement['id'] );
			ConnectedBridgesTab::handle_action();
			$this->assertNull( ConsentCallbackAllowance::active( $binding, self::CALLBACK_ORIGIN ) );
		} finally {
			$this->clear_callback_fixture();
		}
	}

	/** @dataProvider denied_callback_action_provider */
	public function test_temporary_callback_rejects_unauthorized_or_mismatched_form( string $reason ): void {
		$binding = $this->prepare_callback_fixture();
		try {
			switch ( $reason ) {
				case 'network admin':
					$GLOBALS['wp_test_is_network_admin'] = true;
					$this->assertStringNotContainsString( 'Temporary consent callback', $this->capture_render() );
					break;
				case 'missing capability':
					unset( $GLOBALS['wp_test_caps']['manage_options'] );
					$this->assertStringNotContainsString( 'Temporary consent callback', $this->capture_render() );
					break;
				case 'cannot target another user':
					unset( $GLOBALS['wp_test_caps']['list_users'] );
					break;
				case 'missing login':
					unset( $_POST['callback_login'] );
					break;
				case 'array login':
					$_POST['callback_login'] = array( 'DedicatedConsentMember' );
					break;
				case 'case mismatch':
					$_POST['callback_login'] = 'dedicatedconsentmember';
					break;
				case 'nonmember':
					$GLOBALS['wp_test_users'][9]['site_memberships'] = array( 2 );
					break;
				case 'missing confirmation':
					unset( $_POST['callback_confirmed'] );
					break;
				case 'wrong nonce':
					$_POST['mcp_bridges_callback_nonce'] = wp_create_nonce( ConnectedBridgesTab::ACTION_SAVE_CALLBACK . '_' . str_repeat( 'a', 64 ) );
					break;
				case 'generic nonce':
					$_POST['mcp_bridges_callback_nonce'] = wp_create_nonce( ConnectedBridgesTab::NONCE_ACTION );
					break;
				case 'stale registration':
					$this->seed_client_list( array( (object) array(
						'client_id' => self::CALLBACK_CLIENT,
						'redirect_uris' => '["https://login.example.test/oauth/callback?registered=changed"]',
					) ) );
					break;
				case 'client mismatch':
					$_POST['client_id'] = 'another-client';
					break;
				case 'invalid origin':
					$_POST['callback_origin'] = 'https://app.example.test/';
					break;
				case 'failed lock':
					$GLOBALS['wpdb']->callback_lock_result = '0';
					break;
				case 'failed write':
					$GLOBALS['wp_test_set_transient_result'] = false;
					break;
			}
			ConnectedBridgesTab::handle_action();
			$this->assertSame( array(), $GLOBALS['wp_test_transients'] );
			$this->assertNull( ConsentCallbackAllowance::active( $binding, self::CALLBACK_ORIGIN ) );
		} finally {
			$this->clear_callback_fixture();
		}
	}

	public static function denied_callback_action_provider(): iterable {
		foreach ( array(
			'network admin', 'missing capability', 'cannot target another user', 'missing login',
			'array login', 'case mismatch', 'nonmember', 'missing confirmation', 'wrong nonce',
			'generic nonce', 'stale registration', 'client mismatch', 'invalid origin', 'failed lock', 'failed write',
		) as $reason ) {
			yield $reason => array( $reason );
		}
	}

	private function prepare_callback_fixture(): string {
		$this->seed_client_list( array( (object) array(
			'client_id'     => self::CALLBACK_CLIENT,
			'redirect_uris' => wp_json_encode( array( self::CALLBACK_URI, 'http://127.0.0.1:8192/cb' ) ),
		) ) );
		$GLOBALS['wp_test_caps'] = array( 'manage_options' => true, 'list_users' => true );
		$GLOBALS['wp_test_current_user'] = 7;
		$GLOBALS['wp_test_users'] = array(
			7 => array( 'user_login' => 'fixture-admin' ),
			9 => array( 'user_login' => 'DedicatedConsentMember' ),
		);
		$GLOBALS['wp_test_bind_nonce_action'] = true;
		$GLOBALS['wp_test_transients'] = array();
		$_GET['mcp_client'] = self::CALLBACK_CLIENT;

		$binding = ConsentCallbackAllowance::binding( self::CALLBACK_CLIENT, self::CALLBACK_URI );
		$_POST = array(
			ConnectedBridgesTab::ACTION_FIELD => ConnectedBridgesTab::ACTION_SAVE_CALLBACK,
			'mcp_bridges_callback_nonce' => wp_create_nonce( ConnectedBridgesTab::ACTION_SAVE_CALLBACK . '_' . $binding ),
			'client_id' => self::CALLBACK_CLIENT,
			'callback_binding' => $binding,
			'callback_login' => 'DedicatedConsentMember',
			'callback_origin' => 'https://app.example.test',
			'callback_confirmed' => '1',
		);
		return $binding;
	}

	private function clear_callback_fixture(): void {
		$this->capture_render();
		unset(
			$GLOBALS['wp_test_bind_nonce_action'],
			$GLOBALS['wp_test_current_user'],
			$GLOBALS['wp_test_caps'],
			$GLOBALS['wp_test_is_network_admin'],
			$GLOBALS['wp_test_set_transient_result'],
			$GLOBALS['wp_test_transients']
		);
		$_POST = array();
	}

	// ─── Helpers ────────────────────────────────────────────────────────────────

	/** Capture render output. */
	private function capture_render(): string {
		ob_start();
		ConnectedBridgesTab::render();
		return (string) ob_get_clean();
	}

	/** Seed a client list. Called once per test that wants a populated table. */
	private function seed_client_list( array $clients, ?object $token = null ): void {
		$GLOBALS['wpdb'] = new class( $clients, $token ) {
			public string $prefix = 'wp_';
			public string $callback_lock_result = '1';
			private array $clients;
			private ?object $token;
			public function __construct( array $clients, ?object $token ) { $this->clients = $clients; $this->token = $token; }
			public function get_results( $query ) {
				return str_contains( (string) $query, 'kl_oauth_clients' ) ? $this->clients : array();
			}
			public function get_row( $query ) {
				return str_contains( (string) $query, 'kl_oauth_clients' ) ? ( $this->clients[0] ?? null ) : $this->token;
			}
			public function get_var( $query ) { return str_contains( (string) $query, 'GET_LOCK' ) ? $this->callback_lock_result : null; }
			public function prepare( $query, ...$args ) { return $query; }
			public function insert( $table, $data, $format = null ) { return 1; }
			public function update( $table, $data, $where, $format = null, $where_format = null ) { return 1; }
			public function query( $sql ) { return true; }
		};
	}

	/**
	 * Replace the $wpdb->update() implementation with a counter so we can
	 * detect that ClientRegistry::revoke()'s cascade transaction ran.
	 *
	 * @return callable(): int Returns the number of UPDATE statements observed.
	 */
	private function spy_revokes(): callable {
		$counter = new \stdClass();
		$counter->n = 0;
		$counter->active = true;
		$GLOBALS['wpdb'] = new class( $counter ) {
			public string $prefix = 'wp_';
			private \stdClass $c;
			public function __construct( \stdClass $c ) { $this->c = $c; }
			public function get_results( $query ) { return array(); }
			public function get_row( $query ) { return $this->c->active ? (object) array( 'client_id' => 'cid-revoke' ) : null; }
			public function get_var( $query ) { return null; }
			public function prepare( $query, ...$args ) { return $query; }
			public function insert( $table, $data, $format = null ) { return 1; }
			public function update( $table, $data, $where, $format = null, $where_format = null ) {
				if ( str_contains( (string) $table, 'kl_oauth_clients' ) ) {
					$this->c->n++;
					$this->c->active = false;
				}
				return 1;
			}
			public function query( $sql ) { return true; }
		};
		return static fn() => $counter->n;
	}
}
