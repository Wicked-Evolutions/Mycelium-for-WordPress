<?php
/**
 * Tests for the first-party OAuth return controls and sealed handoffs.
 *
 * @package WickedEvolutions\McpAdapter\Tests\Unit\Auth\OAuth\Consent
 */

declare( strict_types=1 );

namespace WickedEvolutions\McpAdapter\Tests\Unit\Auth\OAuth\Consent;

use PHPUnit\Framework\TestCase;
use WickedEvolutions\McpAdapter\Auth\OAuth\Consent\ConsentReturn;
use WickedEvolutions\McpAdapter\Auth\OAuth\Consent\ConsentReturnScreen;
use WickedEvolutions\McpAdapter\Auth\OAuth\Consent\ConsentScreenRenderer;

final class ConsentReturnTest extends TestCase {

	private const USER_ID = 7;
	private const SESSION = 'synthetic-browser-session';
	private const ISSUER = 'https://issuer.example.test/subsite';
	private const RESOURCE = self::ISSUER . '/wp-json/mcp/abilities-mcp-adapter-default-server';
	private const PAYLOAD = array(
		'request' => array(
			'client_id'      => 'synthetic-registration',
			'redirect_uri'   => 'https://client.example.test/callback?test=opaque',
			'state'          => 'synthetic-oauth-state',
			'code_challenge' => 'synthetic-pkce-challenge',
		),
		'decision' => 'authorize',
		'scopes'   => array( 'abilities:content:read', 'abilities:knowledge:read' ),
		'role'     => 'editor',
	);

	private array $globals_before = array();

	protected function setUp(): void {
		parent::setUp();
		foreach ( array( 'wpdb', 'wp_test_transients', 'wp_test_blog_id', 'wp_test_auth_cookie_user', 'wp_test_session_token', 'wp_test_set_transient_result', 'wp_test_delete_transient_result' ) as $global ) {
			$this->globals_before[ $global ] = array( array_key_exists( $global, $GLOBALS ), $GLOBALS[ $global ] ?? null );
		}
		$GLOBALS['wp_test_transients']       = array();
		$GLOBALS['wp_test_blog_id']          = 1;
		$GLOBALS['wp_test_auth_cookie_user'] = self::USER_ID;
		$GLOBALS['wp_test_session_token']    = self::SESSION;
		unset( $GLOBALS['wp_test_set_transient_result'], $GLOBALS['wp_test_delete_transient_result'] );

		$GLOBALS['wpdb'] = new class() {
			public bool $available = true;
			public int $acquired = 0;
			public int $released = 0;

			public function prepare( string $query, ...$args ): string {
				return $query;
			}

			public function get_var( string $query ): string {
				if ( str_contains( $query, 'GET_LOCK' ) ) {
					++$this->acquired;
					return $this->available ? '1' : '0';
				}
				++$this->released;
				return '1';
			}
		};
	}

	protected function tearDown(): void {
		foreach ( $this->globals_before as $global => [ $present, $value ] ) {
			if ( $present ) {
				$GLOBALS[ $global ] = $value;
			} else {
				unset( $GLOBALS[ $global ] );
			}
		}
		parent::tearDown();
	}

	public function test_same_origin_document_post_and_get_require_no_sec_fetch_user_header(): void {
		foreach ( array( 'GET', 'POST' ) as $method ) {
			$this->assertTrue( ConsentReturn::is_first_party_navigation( self::navigation( $method ), $method ) );
		}
	}

	/** @dataProvider rejected_navigation_provider */
	public function test_non_first_party_or_speculative_navigation_is_rejected( array $changes ): void {
		$headers = array_replace( self::navigation( 'GET' ), $changes );
		$this->assertFalse( ConsentReturn::is_first_party_navigation( $headers, 'GET' ) );
	}

	public static function rejected_navigation_provider(): array {
		return array(
			'HEAD'             => array( array( 'REQUEST_METHOD' => 'HEAD' ) ),
			'wrong method'     => array( array( 'REQUEST_METHOD' => 'POST' ) ),
			'other site'       => array( array( 'HTTP_SEC_FETCH_SITE' => 'cross-site' ) ),
			'sibling origin'   => array( array( 'HTTP_SEC_FETCH_SITE' => 'same-site' ) ),
			'typed address'    => array( array( 'HTTP_SEC_FETCH_SITE' => 'none' ) ),
			'missing metadata' => array( array( 'HTTP_SEC_FETCH_SITE' => null ) ),
			'not navigation'   => array( array( 'HTTP_SEC_FETCH_MODE' => 'cors' ) ),
			'embedded frame'   => array( array( 'HTTP_SEC_FETCH_DEST' => 'iframe' ) ),
			'modern prefetch'  => array( array( 'HTTP_SEC_PURPOSE' => 'prefetch' ) ),
			'legacy prefetch'  => array( array( 'HTTP_PURPOSE' => 'prefetch' ) ),
			'Firefox prefetch' => array( array( 'HTTP_X_MOZ' => 'prefetch' ) ),
			'prerender'        => array( array( 'HTTP_SEC_PURPOSE' => 'prefetch;prerender', 'HTTP_SEC_FETCH_USER' => '?1' ) ),
		);
	}

	public function test_snapshot_is_encrypted_and_redeems_only_once(): void {
		$selector = $this->issue();
		$stored = $GLOBALS['wp_test_transients'][ $this->storage_key( $selector ) ]['value'];

		$this->assertMatchesRegularExpression( '/\A[a-f0-9]{64}\z/', $selector );
		foreach ( array( self::SESSION, $selector, self::PAYLOAD['request']['redirect_uri'], self::PAYLOAD['request']['state'], self::PAYLOAD['request']['code_challenge'] ) as $secret ) {
			$this->assertStringNotContainsString( $secret, $stored );
			$this->assertStringNotContainsString( $secret, base64_decode( $stored ) );
		}

		$result = $this->redeem( $selector );
		$this->assertIsArray( $result );
		$this->assertLessThanOrEqual( time() + ConsentReturn::TTL_SECONDS, $result['expires_at'] );
		unset( $result['expires_at'] );
		$this->assertSame( self::PAYLOAD, $result );
		$this->assertNull( $this->redeem( $selector ) );
		$this->assertSame( 2, $GLOBALS['wpdb']->acquired );
		$this->assertSame( 2, $GLOBALS['wpdb']->released );
	}

	public function test_wrong_session_user_blog_issuer_and_resource_cannot_redeem_or_discard_record(): void {
		$selector = $this->issue();
		$GLOBALS['wp_test_auth_cookie_user'] = 19;
		$this->assertNull( ConsentReturn::redeem( ConsentReturn::INTENT, $selector, 19, self::ISSUER, self::RESOURCE ) );
		$GLOBALS['wp_test_auth_cookie_user'] = self::USER_ID;
		$GLOBALS['wp_test_session_token'] = 'another-login-on-the-same-account';
		$this->assertNull( $this->redeem( $selector ) );
		$GLOBALS['wp_test_session_token'] = self::SESSION;
		$GLOBALS['wp_test_blog_id'] = 2;
		$this->assertNull( $this->redeem( $selector ) );
		$GLOBALS['wp_test_blog_id'] = 1;
		$this->assertNull( ConsentReturn::redeem( ConsentReturn::INTENT, $selector, self::USER_ID, self::ISSUER . '-other', self::RESOURCE ) );
		$this->assertNull( ConsentReturn::redeem( ConsentReturn::INTENT, $selector, self::USER_ID, self::ISSUER, self::RESOURCE . '-other' ) );
		$this->assertSame( self::PAYLOAD['request'], $this->redeem( $selector )['request'] );
	}

	public function test_a_cookie_that_does_not_validate_for_current_user_cannot_issue_or_redeem(): void {
		$selector = $this->issue();
		foreach ( array( false, 19 ) as $untrusted_user ) {
			$GLOBALS['wp_test_auth_cookie_user'] = $untrusted_user;
			$this->assertNull( $this->issue() );
			$this->assertNull( $this->redeem( $selector ) );
		}
		$GLOBALS['wp_test_auth_cookie_user'] = self::USER_ID;
		$GLOBALS['wp_test_session_token'] = '';
		$this->assertNull( $this->issue() );
		$this->assertNull( $this->redeem( $selector ) );
	}

	public function test_wrong_phase_fails_even_if_envelope_is_moved_and_delivery_does_not_extend_original_expiry(): void {
		$expires_at = time() + 15;
		$intent = $this->issue( self::PAYLOAD + array( 'expires_at' => $expires_at ) );
		$wrong_key = $this->storage_key( $intent, ConsentReturn::DELIVERY );
		$GLOBALS['wp_test_transients'][ $wrong_key ] = $GLOBALS['wp_test_transients'][ $this->storage_key( $intent ) ];
		$this->assertNull( $this->redeem( $intent, ConsentReturn::DELIVERY ) );

		$approved = $this->redeem( $intent );
		$this->assertSame( $expires_at, $approved['expires_at'] );
		$delivery = $this->issue( $approved, ConsentReturn::DELIVERY );
		$this->assertNotSame( $intent, $delivery );
		$this->assertNull( $this->redeem( $delivery ) );
		$this->assertSame( $expires_at, $this->redeem( $delivery, ConsentReturn::DELIVERY )['expires_at'] );
		$this->assertNull( $this->redeem( $delivery, ConsentReturn::DELIVERY ) );
		$this->assertNull( $this->issue( self::PAYLOAD + array( 'expires_at' => time() ), ConsentReturn::DELIVERY ) );
	}

	public function test_tampering_lock_failure_and_delete_failure_do_not_return_pending_authority(): void {
		$selector = $this->issue();
		$GLOBALS['wpdb']->available = false;
		$this->assertNull( $this->redeem( $selector ) );
		$GLOBALS['wpdb']->available = true;
		$GLOBALS['wp_test_delete_transient_result'] = false;
		$this->assertNull( $this->redeem( $selector ) );
		unset( $GLOBALS['wp_test_delete_transient_result'] );

		$key = $this->storage_key( $selector );
		$blob = base64_decode( $GLOBALS['wp_test_transients'][ $key ]['value'] );
		$blob[15] = chr( ord( $blob[15] ) ^ 1 );
		$GLOBALS['wp_test_transients'][ $key ]['value'] = base64_encode( $blob );
		$this->assertNull( $this->redeem( $selector ) );
		$this->assertNull( $this->redeem( 'selector[]' ) );
	}

	public function test_storage_failure_leaves_no_usable_selector(): void {
		$GLOBALS['wp_test_set_transient_result'] = false;
		$this->assertNull( $this->issue() );
		$this->assertSame( array(), $GLOBALS['wp_test_transients'] );
	}

	public function test_intent_shows_only_registered_origin_and_requires_a_post_decision(): void {
		$origin = ConsentScreenRenderer::callback_origin( self::PAYLOAD['request']['redirect_uri'] );
		$selector = str_repeat( 'a', 64 );
		$html = ConsentReturnScreen::build_intent_html( $origin, '/subsite/oauth/authorize', $selector, false );

		$this->assertStringContainsString( 'https://client.example.test</strong>', $html );
		$this->assertStringContainsString( 'method="post" action="/subsite/oauth/authorize"', $html );
		$this->assertStringContainsString( 'name="mcp_oauth_return" value="' . $selector . '"', $html );
		$this->assertStringContainsString( 'name="mcp_oauth_return_action" value="cancel"', $html );
		$this->assertStringContainsString( 'name="mcp_oauth_return_action" value="continue"', $html );
		$this->assertStringNotContainsString( 'http-equiv="refresh"', $html );
		foreach ( self::PAYLOAD['request'] as $hidden ) {
			$this->assertStringNotContainsString( $hidden, $html );
		}
		$this->assertStringNotContainsString( '<script', $html );
		$this->assertStringNotContainsString( '<link', $html );
		$this->assertStringContainsString( 'declined access', ConsentReturnScreen::build_intent_html( $origin, '/subsite/oauth/authorize', $selector, true ) );
	}

	public function test_delivery_uses_one_same_site_refresh_with_same_link_and_no_form(): void {
		$url = '/subsite/oauth/authorize?mcp_oauth_return=' . str_repeat( 'b', 64 );
		$html = ConsentReturnScreen::build_delivery_html( $url );
		$this->assertStringContainsString( 'http-equiv="refresh" content="0;url=' . $url . '"', $html );
		$this->assertStringContainsString( 'rel="noreferrer" href="' . $url . '"', $html );
		$this->assertStringNotContainsString( '<form', $html );
		$this->assertStringNotContainsString( '<script', $html );
	}

	private static function navigation( string $method ): array {
		return array(
			'REQUEST_METHOD'      => $method,
			'HTTP_SEC_FETCH_SITE' => 'same-origin',
			'HTTP_SEC_FETCH_MODE' => 'navigate',
			'HTTP_SEC_FETCH_DEST' => 'document',
		);
	}

	private function issue( array $data = self::PAYLOAD, string $phase = ConsentReturn::INTENT ): ?string {
		return ConsentReturn::issue( $phase, $data, self::USER_ID, self::ISSUER, self::RESOURCE );
	}

	private function redeem( string $selector, string $phase = ConsentReturn::INTENT ): ?array {
		return ConsentReturn::redeem( $phase, $selector, self::USER_ID, self::ISSUER, self::RESOURCE );
	}

	private function storage_key( string $selector, string $phase = ConsentReturn::INTENT ): string {
		return 'mcp_oauth_return_' . $phase . '_' . hash( 'sha256', $selector );
	}
}
