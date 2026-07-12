<?php
/**
 * Tests for RenderedScopeNonce — Appendix H.4.5 server-bound consent nonce.
 *
 * Critical invariants:
 *   - Server is the ONLY source of truth for "what scope set was rendered."
 *   - Submitted scope set must be a subset of the rendered scope set.
 *   - Nonce is single-use (atomic redeem on first call).
 *   - Mismatched user_id, client_id, redirect_uri, or state → reject.
 *
 * @package WickedEvolutions\McpAdapter\Tests\Unit\Auth\OAuth\Consent
 */

declare( strict_types=1 );

namespace WickedEvolutions\McpAdapter\Tests\Unit\Auth\OAuth\Consent;

use PHPUnit\Framework\TestCase;
use WickedEvolutions\McpAdapter\Auth\OAuth\Consent\RenderedScopeNonce;

final class RenderedScopeNonceTest extends TestCase {
	private bool $had_original_wpdb;
	private $original_wpdb;

	protected function setUp(): void {
		parent::setUp();
		$this->had_original_wpdb = array_key_exists( 'wpdb', $GLOBALS );
		$this->original_wpdb     = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wp_test_transients'] = array();
		$GLOBALS['wpdb']               = $this->locking_database();
		unset( $GLOBALS['wp_test_delete_transient_result'] );
	}

	protected function tearDown(): void {
		if ( $this->had_original_wpdb ) {
			$GLOBALS['wpdb'] = $this->original_wpdb;
		} else {
			unset( $GLOBALS['wpdb'] );
		}
		unset( $GLOBALS['wp_test_delete_transient_result'] );
		parent::tearDown();
	}

	private const RENDERED  = array( 'abilities:content:read', 'abilities:content:write', 'abilities:taxonomies:read' );
	private const USER_ID   = 99;
	private const CLIENT    = 'client-abc';
	private const REDIRECT  = 'http://127.0.0.1/cb';
	private const STATE     = 'state-xyz';
	private const CHALLENGE = 'challenge-xyz';
	private const RESOURCE  = 'https://example.com/wp-json/mcp/abilities-mcp-adapter-default-server';
	private const ROLE      = 'editor';

	public function test_issued_nonce_can_be_redeemed_with_matching_request(): void {
		$payload = $this->payload();

		$this->assertIsArray( $payload );
		$this->assertSame( self::USER_ID, $payload['user_id'] );
		$this->assertSame( self::CLIENT, $payload['client_id'] );
		$this->assertSame( self::REDIRECT, $payload['redirect_uri'] );
		$this->assertSame( hash( 'sha256', self::STATE ), $payload['state_hash'] );
		$this->assertSame( self::RENDERED, $payload['rendered_scopes'] );
		$this->assertSame( hash( 'sha256', self::CHALLENGE ), $payload['challenge_hash'] );
		$this->assertSame( 'S256', $payload['code_method'] );
		$this->assertSame( hash( 'sha256', self::RESOURCE ), $payload['resource_hash'] );
		$this->assertSame( 'code', $payload['response_type'] );
		$this->assertSame( self::ROLE, $payload['selected_role'] );
	}

	public function test_redeem_is_single_use(): void {
		$nonce = RenderedScopeNonce::issue( self::RENDERED, self::USER_ID, self::CLIENT, self::REDIRECT, self::STATE );
		$first  = RenderedScopeNonce::redeem( $nonce );
		$second = RenderedScopeNonce::redeem( $nonce );

		$this->assertIsArray( $first );
		$this->assertNull( $second );
	}

	public function test_concurrent_redeemer_cannot_consume_nonce_while_lock_is_held(): void {
		$nonce      = RenderedScopeNonce::issue( self::RENDERED, self::USER_ID, self::CLIENT, self::REDIRECT, self::STATE );
		$concurrent = 'not-run';
		$database   = $this->locking_database();
		$database->on_acquire = static function () use ( $nonce, &$concurrent ): void {
			$concurrent = RenderedScopeNonce::redeem( $nonce );
		};
		$GLOBALS['wpdb'] = $database;

		$first = RenderedScopeNonce::redeem( $nonce );

		$this->assertIsArray( $first );
		$this->assertNull( $concurrent );
		$this->assertNull( RenderedScopeNonce::redeem( $nonce ) );
		$this->assertSame( 1, $database->max_simultaneous_holders );
	}

	public function test_lock_contention_fails_closed_without_consuming_nonce(): void {
		$nonce            = RenderedScopeNonce::issue( self::RENDERED, self::USER_ID, self::CLIENT, self::REDIRECT, self::STATE );
		$database         = $this->locking_database();
		$database->locked = true;
		$GLOBALS['wpdb']  = $database;

		$this->assertNull( RenderedScopeNonce::redeem( $nonce ) );

		$database->locked = false;
		$this->assertIsArray( RenderedScopeNonce::redeem( $nonce ) );
	}

	public function test_delete_failure_never_returns_replayable_payload(): void {
		$nonce = RenderedScopeNonce::issue( self::RENDERED, self::USER_ID, self::CLIENT, self::REDIRECT, self::STATE );
		$GLOBALS['wp_test_delete_transient_result'] = false;

		$this->assertNull( RenderedScopeNonce::redeem( $nonce ) );

		unset( $GLOBALS['wp_test_delete_transient_result'] );
		$this->assertIsArray( RenderedScopeNonce::redeem( $nonce ) );
	}

	public function test_redeem_returns_null_for_unknown_nonce(): void {
		$this->assertNull( RenderedScopeNonce::redeem( 'never-issued' ) );
	}

	public function test_redeem_returns_null_for_empty_nonce(): void {
		$this->assertNull( RenderedScopeNonce::redeem( '' ) );
	}

	// ─── Subset validation (the H.4.5 core protection) ──────────────────────────

	public function test_subset_is_valid_when_submitted_equals_rendered(): void {
		$payload = $this->payload();
		$this->assertTrue(
			RenderedScopeNonce::submitted_subset_is_valid( $payload, self::USER_ID, self::CLIENT, self::REDIRECT, self::STATE, self::RENDERED, self::CHALLENGE, 'S256', self::RESOURCE, 'code' )
		);
	}

	public function test_subset_is_valid_when_submitted_is_proper_subset_of_rendered(): void {
		$payload = $this->payload();
		$this->assertTrue(
			RenderedScopeNonce::submitted_subset_is_valid( $payload, self::USER_ID, self::CLIENT, self::REDIRECT, self::STATE, array( 'abilities:content:read' ), self::CHALLENGE, 'S256', self::RESOURCE, 'code' )
		);
	}

	public function test_subset_is_invalid_when_submitted_contains_unrendered_scope(): void {
		// This is the browser-extension threat: form mutated to add a scope the server never rendered.
		$payload = $this->payload();
		$this->assertFalse(
			RenderedScopeNonce::submitted_subset_is_valid(
				$payload,
				self::USER_ID,
				self::CLIENT,
				self::REDIRECT,
				self::STATE,
				array( 'abilities:content:read', 'abilities:settings:write' )
			)
		);
	}

	public function test_subset_is_invalid_for_wrong_user(): void {
		$payload = $this->payload();
		$this->assertFalse(
			RenderedScopeNonce::submitted_subset_is_valid( $payload, 1234, self::CLIENT, self::REDIRECT, self::STATE, self::RENDERED )
		);
	}

	public function test_subset_is_invalid_for_wrong_client_id(): void {
		$payload = $this->payload();
		$this->assertFalse(
			RenderedScopeNonce::submitted_subset_is_valid( $payload, self::USER_ID, 'other-client', self::REDIRECT, self::STATE, self::RENDERED )
		);
	}

	public function test_subset_is_invalid_for_wrong_redirect_uri(): void {
		$payload = $this->payload();
		$this->assertFalse(
			RenderedScopeNonce::submitted_subset_is_valid( $payload, self::USER_ID, self::CLIENT, 'http://attacker/cb', self::STATE, self::RENDERED )
		);
	}

	public function test_subset_is_invalid_for_wrong_state(): void {
		$payload = $this->payload();
		$this->assertFalse(
			RenderedScopeNonce::submitted_subset_is_valid( $payload, self::USER_ID, self::CLIENT, self::REDIRECT, 'tampered-state', self::RENDERED )
		);
	}

	/** @dataProvider mutated_request_provider */
	public function test_request_binding_rejects_security_relevant_mutation(
		string $challenge,
		string $method,
		string $resource,
		string $response_type
	): void {
		$this->assertFalse(
			RenderedScopeNonce::submitted_subset_is_valid(
				$this->payload(),
				self::USER_ID,
				self::CLIENT,
				self::REDIRECT,
				self::STATE,
				self::RENDERED,
				$challenge,
				$method,
				$resource,
				$response_type
			)
		);
	}

	public static function mutated_request_provider(): array {
		return array(
			'pkce challenge' => array( 'different-challenge', 'S256', self::RESOURCE, 'code' ),
			'pkce method'    => array( self::CHALLENGE, 'plain', self::RESOURCE, 'code' ),
			'resource'       => array( self::CHALLENGE, 'S256', 'https://attacker.example/mcp', 'code' ),
			'response type'  => array( self::CHALLENGE, 'S256', self::RESOURCE, 'token' ),
		);
	}

	public function test_final_role_must_exactly_match_server_bound_role(): void {
		$payload = $this->payload();
		$this->assertTrue( RenderedScopeNonce::submitted_role_is_valid( $payload, self::ROLE ) );
		$this->assertFalse( RenderedScopeNonce::submitted_role_is_valid( $payload, 'administrator' ) );
		$this->assertFalse( RenderedScopeNonce::submitted_role_is_valid( $payload, 'author' ) );
	}

	public function test_unbound_role_requires_confirmation_and_cannot_authorize(): void {
		$nonce = RenderedScopeNonce::issue(
			self::RENDERED,
			self::USER_ID,
			self::CLIENT,
			self::REDIRECT,
			self::STATE,
			self::CHALLENGE,
			'S256',
			self::RESOURCE,
			'code',
			null
		);
		$payload = RenderedScopeNonce::redeem( $nonce );

		$this->assertTrue( RenderedScopeNonce::requires_role_confirmation( $payload ) );
		$this->assertFalse( RenderedScopeNonce::submitted_role_is_valid( $payload, self::ROLE ) );
	}

	private function payload(): array {
		$nonce = RenderedScopeNonce::issue(
			self::RENDERED,
			self::USER_ID,
			self::CLIENT,
			self::REDIRECT,
			self::STATE,
			self::CHALLENGE,
			'S256',
			self::RESOURCE,
			'code',
			self::ROLE
		);
		return RenderedScopeNonce::redeem( $nonce );
	}

	private function locking_database(): object {
		return new class {
			public bool $locked = false;
			public bool $callback_fired = false;
			public int $max_simultaneous_holders = 0;
			public $on_acquire = null;

			public function prepare( $query, ...$args ): string {
				return (string) $query;
			}

			public function get_var( $query ) {
				$query = (string) $query;
				if ( str_contains( $query, 'RELEASE_LOCK' ) ) {
					$this->locked = false;
					return '1';
				}
				if ( $this->locked ) {
					return '0';
				}

				$this->locked                   = true;
				$this->max_simultaneous_holders = max( $this->max_simultaneous_holders, 1 );
				if ( is_callable( $this->on_acquire ) && ! $this->callback_fired ) {
					$this->callback_fired = true;
					( $this->on_acquire )();
				}

				return '1';
			}
		};
	}
}
