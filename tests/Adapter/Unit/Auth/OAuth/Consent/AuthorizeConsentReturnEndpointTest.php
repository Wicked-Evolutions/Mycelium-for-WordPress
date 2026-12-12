<?php
/**
 * Exercise authorize endpoint control flow without sending an HTTP response.
 *
 * The namespaced status_header() capture only exists in these isolated test
 * processes. WordPress option and transient APIs use the adapter test stubs.
 *
 * @package WickedEvolutions\McpAdapter\Tests\Unit\Auth\OAuth\Consent
 */

declare( strict_types=1 );

namespace WickedEvolutions\McpAdapter\Auth\OAuth\Consent;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use WickedEvolutions\McpAdapter\Auth\OAuth\Endpoints\AuthorizeEndpoint;
use WickedEvolutions\McpAdapter\Auth\OAuth\OAuthHostAllowlist;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState( false )]
final class AuthorizeConsentReturnEndpointTest extends TestCase {

	private const USER_ID = 7;
	private const CLIENT_ID = 'synthetic-registration';
	private const CALLBACK = 'https://client.example.test/callback?test=opaque';
	private const RESOURCE = 'https://example.com/wp-json/mcp/abilities-mcp-adapter-default-server';

	protected function setUp(): void {
		parent::setUp();

		// Stop at the production render boundary. The class uses unqualified
		// status_header(), so this intercept is local to the renderer namespace.
		function status_header( $status ): never {
			throw new CapturedConsentPage( (int) $status, debug_backtrace( 0, 3 ) );
		}

		$_SERVER['HTTP_HOST'] = 'example.com';
		$_SERVER['HTTPS'] = 'on';
		OAuthHostAllowlist::override( array( 'example.com' ) );
		$GLOBALS['wp_test_current_user']     = self::USER_ID;
		$GLOBALS['wp_test_auth_cookie_user'] = self::USER_ID;
		$GLOBALS['wp_test_session_token']    = 'synthetic-wp-test-session';
		$GLOBALS['wp_test_users'][ self::USER_ID ] = array( 'roles' => array( 'editor' ) );
		$GLOBALS['wp_test_transients']       = array();
		$GLOBALS['wp_test_options']          = array();
		$GLOBALS['wpdb'] = new class( self::CLIENT_ID, self::CALLBACK ) {
			public string $prefix = 'wp_';
			public string $last_error = '';
			public int $inserts = 0;

			public function __construct( private string $client_id, private string $callback ) {}

			public function prepare( string $query, ...$args ): string {
				return $query;
			}

			public function get_row( string $query ): object {
				return (object) array(
					'client_id'     => $this->client_id,
					'client_name'   => 'Synthetic bridge',
					'redirect_uris' => json_encode( array( $this->callback ), JSON_THROW_ON_ERROR ),
					'registered_at' => '2026-07-01 09:00:00',
				);
			}

			public function get_var( string $query ): string {
				return '1';
			}

			public function insert( ...$args ): int {
				return ++$this->inserts;
			}
		};
	}

	public function test_final_https_post_stops_on_first_party_page_without_code_or_consent_record(): void {
		$page = $this->dispatch( 'POST', $this->valid_consent() );

		$this->assertSame( 200, $page->getCode() );
		$this->assertSame( 'render_intent', $page->renderer );
		$this->assertSame( 'https://client.example.test', $page->arguments[0] );
		$this->assertSame( '/oauth/authorize', $page->arguments[1] );
		$this->assertMatchesRegularExpression( '/\A[a-f0-9]{64}\z/', $page->arguments[2] );
		$this->assertCount( 1, $GLOBALS['wp_test_transients'] );
		$this->assertSame( 0, $GLOBALS['wpdb']->inserts );
		$this->assertNull( LastConsentLookup::timestamp_for( self::CLIENT_ID, self::USER_ID ) );
	}

	public function test_registered_https_post_that_fails_validation_is_rendered_locally(): void {
		$params = $this->valid_consent();
		$params['response_type'] = 'token';
		$page = $this->dispatch( 'POST', $params );

		$this->assertSame( 400, $page->getCode() );
		$this->assertSame( 'render_status', $page->renderer );
		$this->assertSame( 'Connection request changed', $page->arguments[0] );
		$this->assertStringNotContainsString( self::CALLBACK, implode( ' ', $page->arguments ) );
		$this->assertSame( 0, $GLOBALS['wpdb']->inserts );
		$this->assertNull( LastConsentLookup::timestamp_for( self::CLIENT_ID, self::USER_ID ) );
	}

	public function test_intent_cannot_be_used_as_delivery_and_cancel_consumes_without_minting(): void {
		$pending = $this->dispatch( 'POST', $this->valid_consent() );
		$selector = $pending->arguments[2];

		$wrong_phase = $this->dispatch( 'GET', array( ConsentReturn::SELECTOR_FIELD => $selector ) );
		$this->assertSame( 400, $wrong_phase->getCode() );
		$this->assertSame( 'Connection could not continue', $wrong_phase->arguments[0] );

		$cancel = $this->dispatch( 'POST', array(
			ConsentReturn::SELECTOR_FIELD => $selector,
			ConsentReturn::ACTION_FIELD   => ConsentReturn::ACTION_CANCEL,
		) );
		$this->assertSame( 200, $cancel->getCode() );
		$this->assertSame( 'Connection cancelled', $cancel->arguments[0] );

		$replay = $this->dispatch( 'POST', array(
			ConsentReturn::SELECTOR_FIELD => $selector,
			ConsentReturn::ACTION_FIELD   => ConsentReturn::ACTION_CONTINUE,
		) );
		$this->assertSame( 400, $replay->getCode() );
		$this->assertSame( 'Connection could not continue', $replay->arguments[0] );
		$this->assertEmpty( $GLOBALS['wp_test_transients'] );
		$this->assertSame( 0, $GLOBALS['wpdb']->inserts );
		$this->assertNull( LastConsentLookup::timestamp_for( self::CLIENT_ID, self::USER_ID ) );
	}

	private function valid_consent(): array {
		$state = 'synthetic-oauth-state';
		$challenge = str_repeat( 'A', 43 );
		$scopes = array( 'abilities:content:read', 'abilities:knowledge:read' );

		return array(
			'client_id'                            => self::CLIENT_ID,
			'redirect_uri'                         => self::CALLBACK,
			'response_type'                        => 'code',
			'scope'                                => implode( ' ', $scopes ),
			'state'                                => $state,
			'code_challenge'                       => $challenge,
			'code_challenge_method'                => 'S256',
			'resource'                             => self::RESOURCE,
			ConsentScreenRenderer::DECISION_FIELD  => ConsentScreenRenderer::DECISION_AUTHORIZE,
			ConsentScreenRenderer::ROLE_FIELD      => 'editor',
			ConsentScreenRenderer::SCOPE_FIELD     => array( 'abilities:content:read' ),
			ConsentScreenRenderer::NONCE_FIELD     => RenderedScopeNonce::issue(
				$scopes, self::USER_ID, self::CLIENT_ID, self::CALLBACK, $state, $challenge, 'S256', self::RESOURCE, 'code', 'editor'
			),
		);
	}

	private function dispatch( string $method, array $params ): CapturedConsentPage {
		$_SERVER['REQUEST_METHOD']      = $method;
		$_SERVER['HTTP_SEC_FETCH_SITE'] = 'same-origin';
		$_SERVER['HTTP_SEC_FETCH_MODE'] = 'navigate';
		$_SERVER['HTTP_SEC_FETCH_DEST'] = 'document';
		$_POST = 'POST' === $method ? $params : array();
		$_GET  = 'GET' === $method ? $params : array();

		try {
			AuthorizeEndpoint::dispatch();
		} catch ( CapturedConsentPage $page ) {
			return $page;
		}
	}
}

final class CapturedConsentPage extends \RuntimeException {

	public readonly string $renderer;
	public readonly array $arguments;

	public function __construct( int $status, array $trace ) {
		parent::__construct( '', $status );
		$frame = ConsentReturnScreen::class === ( $trace[2]['class'] ?? null ) ? $trace[2] : $trace[1];
		$this->renderer  = $frame['function'];
		$this->arguments = $frame['args'];
	}
}
