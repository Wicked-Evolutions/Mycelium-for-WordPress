<?php
/**
 * Tests for ConsentScreenRenderer::build_html() and ::build_error_html().
 *
 * Verifies the rendered HTML contains all the operator-facing pieces the
 * binding spec requires:
 *   - Hidden inputs that round-trip the OAuth flow params (state, code_challenge, etc.)
 *   - Server-issued nonce field (Appendix H.4.5)
 *   - Each requested scope rendered as a TOGGLEABLE checkbox (H.3.4 — none locked)
 *   - "Granted YYYY-MM-DD" badge for previously-granted scopes (H.3.4)
 *   - Sensitive scope badge + lock icon for sensitive scopes (H.3.4)
 *   - Role switcher constrained to provided role list (H.4.5)
 *   - No <script> tags anywhere (server-rendered, no JS — H.4.5)
 *   - All dynamic values escaped (no XSS surface)
 *
 * @package WickedEvolutions\McpAdapter\Tests\Unit\Auth\OAuth\Consent
 */

declare( strict_types=1 );

namespace WickedEvolutions\McpAdapter\Tests\Unit\Auth\OAuth\Consent;

use PHPUnit\Framework\TestCase;
use WickedEvolutions\McpAdapter\Auth\OAuth\Consent\ConsentDecision;
use WickedEvolutions\McpAdapter\Auth\OAuth\Consent\ConsentCallbackAllowance;
use WickedEvolutions\McpAdapter\Auth\OAuth\Consent\ConsentScreenRenderer;
use WickedEvolutions\McpAdapter\Auth\OAuth\Consent\RenderedScopeNonce;

final class ConsentScreenRendererTest extends TestCase {
	private const CALLBACK_ORIGIN_FILTER = 'mycelium_oauth_consent_callback_origins';
	private const REGISTERED_CALLBACK     = 'https://login.example.test/callback?flow=one%20two';
	private const CLIENT_ID               = 'fixture-client';
	private const CALLBACK_ORIGIN         = 'https://login.example.test';
	private const CONSENT_USER            = 717;

	private bool $had_original_wpdb;
	private $original_wpdb;

	protected function setUp(): void {
		parent::setUp();
		$this->had_original_wpdb = array_key_exists( 'wpdb', $GLOBALS );
		$this->original_wpdb     = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wp_test_transients'] = array();
		$GLOBALS['wp_test_current_user'] = self::CONSENT_USER;
		$GLOBALS['wp_test_users'][ self::CONSENT_USER ] = array( 'user_login' => 'consent_member' );
		$GLOBALS['wpdb'] = new class {
			public function prepare( $query, ...$args ): string { return (string) $query; }
			public function get_var( $query ) { return '1'; }
		};
	}

	protected function tearDown(): void {
		if ( $this->had_original_wpdb ) {
			$GLOBALS['wpdb'] = $this->original_wpdb;
		} else {
			unset( $GLOBALS['wpdb'] );
		}
		unset( $GLOBALS['wp_test_current_user'], $GLOBALS['wp_test_users'][ self::CONSENT_USER ], $GLOBALS['wp_test_blog_id'] );
		remove_all_filters( self::CALLBACK_ORIGIN_FILTER );
		parent::tearDown();
	}

	/** Build a baseline params array a test can mutate. */
	private function params( array $overrides = array() ): array {
		$decision = $overrides['decision'] ?? new ConsentDecision(
			ConsentDecision::RENDER_FULL,
			array( 'abilities:content:read', 'abilities:settings:read' ),
			array( 'abilities:content:read' ),
			array( 'abilities:settings:read' ),
			array( 'abilities:settings:read' ),
			'sensitive_scope_requested'
		);
		return array_merge( array(
			'client_id'                  => 'client-uuid',
			'client_name'                => 'Acme Bridge',
			'redirect_uri'               => 'http://127.0.0.1:8765/cb',
			'scope'                      => 'abilities:content:read abilities:settings:read',
			'state'                      => 'rnd-state-xyz',
			'code_challenge'             => 'CHALLENGE-XXXXXXXXXXXXXXXXXXXXXXXXXX',
			'resource'                   => 'https://example.com/wp-json/mcp/abilities-mcp-adapter-default-server',
			'user_id'                    => 7,
			'user_login'                 => 'jacob',
			'user_display'               => 'Jacob Willow',
			'available_roles'            => array( 'editor', 'author' ),
			'decision'                   => $decision,
			'previously_granted_at_unix' => 1_700_000_000,
			'action_url'                 => 'https://example.com/oauth/authorize',
		), $overrides );
	}

	// ─── Form structure ─────────────────────────────────────────────────────────

	public function test_html_contains_form_with_action_url(): void {
		$html = ConsentScreenRenderer::build_html( $this->params() );
		$this->assertStringContainsString( '<form method="post"', $html );
		$this->assertStringContainsString( 'action="https://example.com/oauth/authorize"', $html );
	}

	// ─── CSP callback navigation ───────────────────────────────────────────────

	public function test_csp_permits_only_the_validated_loopback_callback_origin(): void {
		$csp = $this->csp_for( 'http://127.0.0.1:49152/callback?flow=one' );

		$this->assertSame(
			"Content-Security-Policy: default-src 'none'; style-src 'self'; form-action 'self' http://127.0.0.1:49152; frame-ancestors 'none'",
			$csp
		);
		$this->assertStringNotContainsString( 'callback?', $csp );
		$this->assertStringNotContainsString( 'flow=one', $csp );
	}

	/** @dataProvider https_callback_provider */
	public function test_csp_serializes_registered_https_callback_origins( string $uri, string $origin ): void {
		$this->assertStringContainsString( "form-action 'self' " . $origin . ';', $this->csp_for( $uri ) );
	}

	public static function https_callback_provider(): array {
		return array(
			'non-default port' => array( 'https://callback.example.test:8443/cb?state=opaque', 'https://callback.example.test:8443' ),
			'explicit default port' => array( 'https://callback.example.test:443/cb', 'https://callback.example.test:443' ),
		);
	}

	public function test_csp_serializes_ipv6_loopback_with_brackets(): void {
		$this->assertStringContainsString( "form-action 'self' http://[::1]:49152;", $this->csp_for( 'http://[::1]:49152/callback' ) );
	}

	/** @dataProvider unsafe_callback_provider */
	public function test_csp_rejects_unsafe_callback_sources( string $uri ): void {
		$this->assertSame(
			"Content-Security-Policy: default-src 'none'; style-src 'self'; form-action 'self'; frame-ancestors 'none'",
			$this->csp_for( $uri )
		);
	}

	public static function unsafe_callback_provider(): array {
		return array(
			'userinfo' => array( 'https://operator@callback.example.test/cb' ),
			'userinfo with password' => array( 'https://operator:password@callback.example.test/cb' ),
			'fragment' => array( 'https://callback.example.test/cb#fragment' ),
			'protocol relative' => array( '//callback.example.test/cb' ),
			'non-loopback HTTP' => array( 'http://callback.example.test/cb' ),
			'header whitespace' => array( "https://callback.example.test/cb\r\nform-action *" ),
			'wildcard host' => array( 'https://*.example.test/cb' ),
			'semicolon host' => array( 'https://callback.example.test;form-action=*/cb' ),
			'nested IPv6 brackets' => array( 'http://[[::1]]:49152/callback' ),
			'port zero' => array( 'http://127.0.0.1:0/callback' ),
			'port above maximum' => array( 'http://127.0.0.1:65536/callback' ),
		);
	}

	public function test_csp_adds_one_origin_for_the_exact_site_user_client_and_registered_callback(): void {
		$unconfigured = $this->csp_for( self::REGISTERED_CALLBACK, self::CLIENT_ID );
		$this->assertStringContainsString( "form-action 'self' https://login.example.test;", $unconfigured );
		$binding = ConsentCallbackAllowance::binding( self::CLIENT_ID, self::REGISTERED_CALLBACK );
		$this->assertTrue( ConsentCallbackAllowance::save( $binding, self::CALLBACK_ORIGIN, 'https://App.Example.test:8443', self::CONSENT_USER ) );

		$configured = str_replace( 'https://login.example.test;', 'https://login.example.test https://app.example.test:8443;', $unconfigured );
		$this->assertSame( $configured, $this->csp_for( self::REGISTERED_CALLBACK, self::CLIENT_ID ) );
		$this->assertSame( $configured, $this->csp_for( self::REGISTERED_CALLBACK, self::CLIENT_ID ), 'An allowance survives the role confirmation render.' );
		$this->assertSame( $unconfigured, $this->csp_for( self::REGISTERED_CALLBACK, '' ) );
		$this->assertSame( $unconfigured, $this->csp_for( self::REGISTERED_CALLBACK, 'Fixture-Client' ) );
		$this->assertSame( $unconfigured, $this->csp_for( 'https://login.example.test/other?flow=one%20two', self::CLIENT_ID ) );
		$this->assertSame( $unconfigured, $this->csp_for( 'https://login.example.test/callback?flow=one+two', self::CLIENT_ID ) );
		$this->assertSame( $unconfigured, $this->csp_for( 'https://Login.Example.test/callback?flow=one%20two', self::CLIENT_ID ) );
		$this->assertSame( $unconfigured, $this->csp_for( self::REGISTERED_CALLBACK, self::CLIENT_ID, 718 ) );
		$GLOBALS['wp_test_current_user'] = 718;
		$this->assertSame( $unconfigured, $this->csp_for( self::REGISTERED_CALLBACK, self::CLIENT_ID ) );
		$GLOBALS['wp_test_current_user'] = self::CONSENT_USER;
		$GLOBALS['wp_test_blog_id'] = 2;
		$GLOBALS['wp_test_users'][ self::CONSENT_USER ]['site_memberships'] = array( 1, 2 );
		$this->assertSame( $unconfigured, $this->csp_for( self::REGISTERED_CALLBACK, self::CLIENT_ID ) );
		$GLOBALS['wp_test_blog_id'] = 1;
		$GLOBALS['wp_test_users'][ self::CONSENT_USER ]['site_memberships'] = array( 2 );
		$this->assertSame( $unconfigured, $this->csp_for( self::REGISTERED_CALLBACK, self::CLIENT_ID ) );
	}

	public function test_csp_does_not_consult_the_unreleased_draft_filter(): void {
		add_filter( self::CALLBACK_ORIGIN_FILTER, function (): array {
			$this->fail( 'The draft filter must not contribute extra origins.' );
		} );
		$this->assertStringNotContainsString( 'https://app.example.test', $this->csp_for( self::REGISTERED_CALLBACK, self::CLIENT_ID ) );
	}

	public function test_consent_shows_the_fingerprint_and_only_the_effective_extra_origin(): void {
		$params = $this->params( array(
			'client_id'    => self::CLIENT_ID,
			'redirect_uri' => self::REGISTERED_CALLBACK,
			'user_id'      => self::CONSENT_USER,
		) );
		$binding = ConsentCallbackAllowance::binding( self::CLIENT_ID, self::REGISTERED_CALLBACK );
		$html = ConsentScreenRenderer::build_html( $params );
		$this->assertStringContainsString( 'Registration fingerprint', $html );
		$this->assertStringContainsString( '<code>' . ConsentCallbackAllowance::fingerprint( $binding ) . '</code>', $html );
		$this->assertStringNotContainsString( $binding, $html );
		$this->assertStringNotContainsString( 'temporarily allowed', $html );
		$this->assertTrue( ConsentCallbackAllowance::save( $binding, self::CALLBACK_ORIGIN, 'https://app.example.test', self::CONSENT_USER ) );
		$html = ConsentScreenRenderer::build_html( $params );
		$this->assertStringContainsString( 'temporarily allowed this client to continue consent through https://app.example.test', $html );
		$params['selected_role'] = 'author';
		$html = ConsentScreenRenderer::build_html( $params );
		$this->assertStringContainsString( 'temporarily allowed this client to continue consent through https://app.example.test', $html );
	}

	/** @dataProvider non_https_or_local_callback_provider */
	public function test_csp_ignores_bindings_for_existing_loopback_and_invalid_callbacks( string $redirect_uri ): void {
		$this->assertNull( ConsentCallbackAllowance::binding( self::CLIENT_ID, $redirect_uri ) );
		$this->assertSame( $this->csp_for( $redirect_uri ), $this->csp_for( $redirect_uri, self::CLIENT_ID ) );
	}

	public static function non_https_or_local_callback_provider(): array {
		return array(
			'IPv4 loopback callback' => array( 'http://127.0.0.1:49152/callback' ),
			'IPv6 loopback callback' => array( 'http://[::1]:49152/callback' ),
			'HTTPS loopback callback' => array( 'https://127.0.0.1:49152/callback' ),
			'invalid registered callback origin' => array( 'https://invalid*.example.test/callback' ),
		);
	}

	/** @dataProvider invalid_origin_provider */
	public function test_csp_rejects_malformed_or_redundant_origins( string $origin ): void {
		$unconfigured = $this->csp_for( self::REGISTERED_CALLBACK, self::CLIENT_ID );
		$binding = ConsentCallbackAllowance::binding( self::CLIENT_ID, self::REGISTERED_CALLBACK );
		$this->assertFalse( ConsentCallbackAllowance::save( $binding, self::CALLBACK_ORIGIN, $origin, self::CONSENT_USER ) );
		$this->assertSame( $unconfigured, $this->csp_for( self::REGISTERED_CALLBACK, self::CLIENT_ID ) );
	}

	public static function invalid_origin_provider(): iterable {
		$defects = array(
			'multiple origins string' => 'https://app.example.test https://other.example.test',
			'wildcard'               => 'https://*.example.test',
			'cleartext'              => 'http://app.example.test',
			'protocol relative'      => '//app.example.test',
			'path'                   => 'https://app.example.test/callback',
			'root path'              => 'https://app.example.test/',
			'query'                  => 'https://app.example.test?flow=one',
			'empty query'            => 'https://app.example.test?',
			'fragment'               => 'https://app.example.test#flow',
			'userinfo'               => 'https://name@app.example.test',
			'empty port'             => 'https://app.example.test:',
			'zero port'              => 'https://app.example.test:0',
			'out of range port'      => 'https://app.example.test:65536',
			'non-canonical port'     => 'https://app.example.test:0443',
			'directive separator'    => 'https://app.example.test;form-action',
			'line break'             => "https://app.example.test\r\n",
			'backslash'              => 'https://app.example.test\\path',
			'invalid hostname'       => 'https://-app.example.test',
			'trailing hostname dot'  => 'https://app.example.test.',
			'ambiguous IPv4'         => 'https://127.1',
			'hex IPv4'               => 'https://0x7f000001',
			'same origin'            => 'https://login.example.test',
			'same origin with port'  => 'https://LOGIN.example.test:443',
			'local address'          => 'https://127.0.0.1',
			'local hostname'         => 'https://test.localhost',
		);
		foreach ( $defects as $label => $origin ) {
			yield $label => array( $origin );
		}
	}

	public function test_csp_defaults_after_expiry_removal_and_malformed_persistence(): void {
		$unconfigured = $this->csp_for( self::REGISTERED_CALLBACK, self::CLIENT_ID );
		$binding = ConsentCallbackAllowance::binding( self::CLIENT_ID, self::REGISTERED_CALLBACK );
		$before = time();
		$this->assertTrue( ConsentCallbackAllowance::save( $binding, self::CALLBACK_ORIGIN, 'https://app.example.test', self::CONSENT_USER ) );
		$entry = ConsentCallbackAllowance::active( $binding, self::CALLBACK_ORIGIN );
		$this->assertGreaterThanOrEqual( $before + 480, $entry['expires_at'] );
		$this->assertLessThanOrEqual( time() + 480, $entry['expires_at'] );
		$this->assertFalse( ConsentCallbackAllowance::save( $binding, self::CALLBACK_ORIGIN, 'https://other.example.test', self::CONSENT_USER ) );
		$this->assertSame( $entry, ConsentCallbackAllowance::active( $binding, self::CALLBACK_ORIGIN ) );
		$key = array_key_first( $GLOBALS['wp_test_transients'] );
		foreach ( array(
			null,
			array_merge( $entry, array( 'origin' => array( $entry['origin'], 'https://other.example.test' ) ) ),
			array_merge( $entry, array( 'origin' => 'https://app.example.test/path' ) ),
			array_merge( $entry, array( 'user_id' => (string) self::CONSENT_USER ) ),
			array_merge( $entry, array( 'expires_at' => time() + 3600 ) ),
			array_merge( $entry, array( 'expires_at' => time() ) ),
		) as $invalid ) {
			$GLOBALS['wp_test_transients'][ $key ]['value'] = $invalid;
			$this->assertSame( $unconfigured, $this->csp_for( self::REGISTERED_CALLBACK, self::CLIENT_ID ) );
		}
		$GLOBALS['wp_test_transients'][ $key ]['value'] = $entry;
		$this->assertTrue( ConsentCallbackAllowance::remove( $binding, self::CALLBACK_ORIGIN, $entry['id'] ) );
		$this->assertSame( $unconfigured, $this->csp_for( self::REGISTERED_CALLBACK, self::CLIENT_ID ) );
	}

	public function test_html_round_trips_oauth_flow_parameters_as_hidden_inputs(): void {
		$html = $this->collapse_ws( ConsentScreenRenderer::build_html( $this->params() ) );

		$this->assertStringContainsString( 'name="client_id" value="client-uuid"', $html );
		$this->assertStringContainsString( 'name="redirect_uri" value="http://127.0.0.1:8765/cb"', $html );
		$this->assertStringContainsString( 'name="state" value="rnd-state-xyz"', $html );
		$this->assertStringContainsString( 'name="code_challenge" value="CHALLENGE-XXXXXXXXXXXXXXXXXXXXXXXXXX"', $html );
		$this->assertStringContainsString( 'name="code_challenge_method" value="S256"', $html );
		$this->assertStringContainsString( 'name="response_type" value="code"', $html );
	}

	public function test_html_contains_server_issued_scope_nonce(): void {
		$html = ConsentScreenRenderer::build_html( $this->params() );
		$this->assertStringContainsString( 'name="' . ConsentScreenRenderer::NONCE_FIELD . '"', $html );
		$this->assertMatchesRegularExpression(
			'/name="' . ConsentScreenRenderer::NONCE_FIELD . '" value="[a-f0-9]{32}"/',
			$html,
			'Nonce hidden input must contain a 32-hex-char server-issued nonce.'
		);
	}

	// ─── Scope rendering (Appendix H.3.4) ───────────────────────────────────────

	public function test_every_requested_scope_renders_as_toggleable_checkbox(): void {
		$html = $this->collapse_ws( ConsentScreenRenderer::build_html( $this->params() ) );
		$this->assertStringContainsString( 'name="' . ConsentScreenRenderer::SCOPE_FIELD . '[]" value="abilities:content:read" checked', $html );
		$this->assertStringContainsString( 'name="' . ConsentScreenRenderer::SCOPE_FIELD . '[]" value="abilities:settings:read" checked', $html );

		// H.3.4 explicitly requires NO locked rows — `disabled` must not appear on scope inputs.
		$this->assertStringNotContainsString( 'disabled', $html, 'No scope checkbox may be disabled (H.3.4).' );
	}

	public function test_previously_granted_scope_shows_granted_date_badge(): void {
		$html = ConsentScreenRenderer::build_html( $this->params() );
		// timestamp 1_700_000_000 = 2023-11-14 in UTC — that's the badge text.
		$this->assertStringContainsString( 'Granted 2023-11-14', $html );
	}

	public function test_sensitive_scope_shows_sensitive_badge_and_lock_icon(): void {
		$html = ConsentScreenRenderer::build_html( $this->params() );
		$this->assertStringContainsString( 'wp-mcp-consent-badge--sensitive', $html );
		$this->assertStringContainsString( 'wp-mcp-consent-lock', $html );
		$this->assertStringContainsString( 'wp-mcp-consent-group--sensitive', $html );
	}

	// ─── Role switcher (Appendix H.4.5) ─────────────────────────────────────────

	public function test_role_select_lists_only_provided_roles(): void {
		$html = ConsentScreenRenderer::build_html( $this->params() );
		$this->assertStringContainsString( '<option value="editor">editor</option>', $html );
		$this->assertStringContainsString( '<option value="author">author</option>', $html );
		$this->assertStringNotContainsString( 'administrator', $html, 'Role switcher must not list roles outside the provided allowlist.' );
	}

	public function test_role_with_one_option_renders_as_hidden_input_not_select(): void {
		$html = ConsentScreenRenderer::build_html( $this->params( array( 'available_roles' => array( 'subscriber' ) ) ) );
		$this->assertStringContainsString( 'name="' . ConsentScreenRenderer::ROLE_FIELD . '" value="subscriber"', $html );
		$this->assertStringNotContainsString( '<select', $html, 'Single-role users get a hidden input, not a select.' );
	}

	public function test_confirmed_role_is_hidden_and_bound_into_nonce(): void {
		$html = ConsentScreenRenderer::build_html( $this->params( array( 'selected_role' => 'author' ) ) );
		$this->assertStringContainsString( 'name="' . ConsentScreenRenderer::ROLE_FIELD . '" value="author"', $html );
		$this->assertStringNotContainsString( '<select', $html );

		preg_match( '/name="' . ConsentScreenRenderer::NONCE_FIELD . '" value="([a-f0-9]{32})"/', $html, $matches );
		$payload = RenderedScopeNonce::redeem( $matches[1] ?? '' );
		$this->assertSame( 'author', $payload['selected_role'] ?? null );
	}

	// ─── No JavaScript on the consent screen (Appendix H.4.5) ───────────────────

	public function test_no_script_tags_in_consent_screen(): void {
		$html = ConsentScreenRenderer::build_html( $this->params() );
		$this->assertStringNotContainsString( '<script', $html );
		$this->assertStringNotContainsString( 'onload=', $html );
		$this->assertStringNotContainsString( 'onclick=', $html );
	}

	// ─── XSS escaping ───────────────────────────────────────────────────────────

	public function test_dangerous_chars_in_client_name_are_escaped(): void {
		$html = ConsentScreenRenderer::build_html( $this->params( array(
			'client_name' => '<script>alert(1)</script>',
		) ) );
		$this->assertStringNotContainsString( '<script>alert(1)</script>', $html );
		$this->assertStringContainsString( '&lt;script&gt;', $html );
	}

	public function test_dangerous_chars_in_state_are_escaped_in_hidden_input(): void {
		$html = ConsentScreenRenderer::build_html( $this->params( array(
			'state' => 'state"><script>alert(1)</script>',
		) ) );
		$this->assertStringNotContainsString( '"><script>alert(1)', $html );
	}

	// ─── Action buttons ─────────────────────────────────────────────────────────

	public function test_html_renders_authorize_and_deny_buttons(): void {
		$html = $this->collapse_ws( ConsentScreenRenderer::build_html( $this->params() ) );
		$this->assertStringContainsString( 'name="' . ConsentScreenRenderer::DECISION_FIELD . '" value="' . ConsentScreenRenderer::DECISION_AUTHORIZE . '"', $html );
		$this->assertStringContainsString( 'name="' . ConsentScreenRenderer::DECISION_FIELD . '" value="' . ConsentScreenRenderer::DECISION_DENY . '"', $html );
	}

	public function test_role_selection_and_confirmation_both_explain_how_to_retry(): void {
		foreach ( array( null, 'editor' ) as $selected_role ) {
			$html = ConsentScreenRenderer::build_html( $this->params( array( 'selected_role' => $selected_role ) ) );
			$this->assertStringContainsString( 'Submit each form only once.', $html );
			$this->assertStringContainsString( 'start a new connection attempt in your client.', $html );
		}
	}

	/** Collapse whitespace runs to a single space — lets attribute-order assertions ignore tab/newline alignment. */
	private function collapse_ws( string $html ): string {
		return (string) preg_replace( '/\s+/', ' ', $html );
	}

	private function csp_for( string $redirect_uri, string $client_id = '', int $user_id = self::CONSENT_USER ): string {
		$policy = new \ReflectionMethod( ConsentScreenRenderer::class, 'callback_policy' );
		$callback = $policy->invoke( null, compact( 'redirect_uri', 'client_id', 'user_id' ) );
		$csp = new \ReflectionMethod( ConsentScreenRenderer::class, 'content_security_policy' );
		return (string) $csp->invoke( null, $callback['origin'], $callback['extra_origin'] );
	}

	// ─── Notice copy reflects the consent reason ────────────────────────────────

	public function test_silent_cap_decision_shows_reauth_notice(): void {
		$decision = new ConsentDecision(
			ConsentDecision::RENDER_FULL,
			array( 'abilities:content:read' ),
			array( 'abilities:content:read' ),
			array(),
			array(),
			'silent_cap_exceeded'
		);
		$html = ConsentScreenRenderer::build_html( $this->params( array( 'decision' => $decision ) ) );
		$this->assertStringContainsString( 'wp-mcp-consent-notice--reauth', $html );
		$this->assertStringContainsString( 'have not reviewed this bridge', $html );
	}

	public function test_incremental_decision_shows_incremental_notice(): void {
		$decision = new ConsentDecision(
			ConsentDecision::RENDER_INCREMENTAL,
			array( 'abilities:content:read', 'abilities:taxonomies:read' ),
			array( 'abilities:content:read' ),
			array( 'abilities:taxonomies:read' ),
			array(),
			'new_non_sensitive_scopes'
		);
		$html = ConsentScreenRenderer::build_html( $this->params( array( 'decision' => $decision ) ) );
		$this->assertStringContainsString( 'wp-mcp-consent-notice--incremental', $html );
		$this->assertStringContainsString( 'additional permissions', $html );
	}

	// ─── Error renderer ─────────────────────────────────────────────────────────

	public function test_build_error_html_contains_title_and_detail(): void {
		$html = ConsentScreenRenderer::build_error_html( 'Authorization request invalid', 'redirect_uri is not registered for this client.' );
		$this->assertStringContainsString( 'Authorization request invalid', $html );
		$this->assertStringContainsString( 'redirect_uri is not registered', $html );
		$this->assertStringContainsString( 'wp-mcp-consent-shell--error', $html );
	}

	public function test_build_error_html_escapes_user_supplied_strings(): void {
		$html = ConsentScreenRenderer::build_error_html( 'Bad input', '<script>alert(1)</script>' );
		$this->assertStringNotContainsString( '<script>alert(1)</script>', $html );
		$this->assertStringContainsString( '&lt;script&gt;', $html );
	}
}
