<?php
/**
 * Tests for OAuthHostAllowlist.
 *
 * @package WickedEvolutions\McpAdapter\Tests\Unit\Auth\OAuth
 */

declare( strict_types=1 );

namespace WickedEvolutions\McpAdapter\Tests\Unit\Auth\OAuth;

use PHPUnit\Framework\TestCase;
use WickedEvolutions\McpAdapter\Auth\OAuth\OAuthHostAllowlist;

final class OAuthHostAllowlistTest extends TestCase {

	protected function setUp(): void {
		OAuthHostAllowlist::reset();
	}

	public function test_override_allows_injected_host(): void {
		OAuthHostAllowlist::override( [ 'example.com', 'sub.example.com' ] );

		$this->assertTrue( OAuthHostAllowlist::is_allowed( 'example.com' ) );
		$this->assertTrue( OAuthHostAllowlist::is_allowed( 'sub.example.com' ) );
	}

	public function test_host_not_in_override_is_rejected(): void {
		OAuthHostAllowlist::override( [ 'example.com' ] );

		$this->assertFalse( OAuthHostAllowlist::is_allowed( 'evil.example.com' ) );
		$this->assertFalse( OAuthHostAllowlist::is_allowed( 'attacker.com' ) );
	}

	public function test_port_is_stripped_before_check(): void {
		OAuthHostAllowlist::override( [ 'example.com' ] );

		// HTTP_HOST may include port — strip it before comparing.
		$this->assertTrue( OAuthHostAllowlist::is_allowed( 'example.com:8080' ) );
	}

	public function test_canonical_authority_retains_non_default_port(): void {
		OAuthHostAllowlist::override( [ 'example.com' ] );

		$this->assertSame( 'example.com:8080', OAuthHostAllowlist::canonical_authority( 'EXAMPLE.COM:8080', false ) );
	}

	public function test_canonical_authority_omits_scheme_default_port(): void {
		OAuthHostAllowlist::override( [ 'example.com' ] );

		$this->assertSame( 'example.com', OAuthHostAllowlist::canonical_authority( 'example.com:80', false ) );
		$this->assertSame( 'example.com', OAuthHostAllowlist::canonical_authority( 'example.com:443', true ) );
		$this->assertSame( 'example.com:443', OAuthHostAllowlist::canonical_authority( 'example.com:443', false ) );
		$this->assertSame( 'example.com:80', OAuthHostAllowlist::canonical_authority( 'example.com:80', true ) );
	}

	public function test_bracketed_ipv6_with_port_is_allowed_and_canonicalized(): void {
		OAuthHostAllowlist::override( [ '[::1]' ] );

		$this->assertTrue( OAuthHostAllowlist::is_allowed( '[::1]:8882' ) );
		$this->assertSame( '[::1]:8882', OAuthHostAllowlist::canonical_authority( '[::1]:8882', false ) );
	}

	public function test_fully_qualified_dns_name_requires_an_exact_allowlist_match(): void {
		OAuthHostAllowlist::override( [ 'example.com.' ] );

		$this->assertTrue( OAuthHostAllowlist::is_allowed( 'example.com.' ) );
		$this->assertFalse( OAuthHostAllowlist::is_allowed( 'example.com' ) );
	}

	/** @dataProvider malformed_authority_provider */
	public function test_malformed_authority_is_rejected( string $authority ): void {
		OAuthHostAllowlist::override( [ 'example.com' ] );

		$this->assertFalse( OAuthHostAllowlist::is_allowed( $authority ) );
		$this->assertNull( OAuthHostAllowlist::canonical_authority( $authority, false ) );
	}

	/** @return array<string, array{string}> */
	public static function malformed_authority_provider(): array {
		return [
			'userinfo suffix'  => [ 'example.com:443@evil.example' ],
			'path suffix'      => [ 'example.com/evil' ],
			'query suffix'     => [ 'example.com?evil=1' ],
			'fragment suffix'  => [ 'example.com#evil' ],
			'backslash suffix' => [ 'example.com\\evil' ],
			'leading whitespace' => [ ' example.com' ],
			'newline'          => [ "example.com\n" ],
			'zero port'        => [ 'example.com:0' ],
			'large port'       => [ 'example.com:65536' ],
			'non numeric port' => [ 'example.com:http' ],
			'unbracketed ipv6' => [ '::1' ],
			'malformed ipv6'   => [ '[::1' ],
		];
	}

	public function test_empty_host_rejected(): void {
		OAuthHostAllowlist::override( [ 'example.com' ] );

		$this->assertFalse( OAuthHostAllowlist::is_allowed( '' ) );
	}

	public function test_reset_clears_override_and_rebuild_from_env(): void {
		// Override with an arbitrary host, then reset.
		OAuthHostAllowlist::override( [ 'custom-injected.example.com' ] );
		OAuthHostAllowlist::reset();

		// After reset, the override is gone — the injected host is no longer explicitly allowed.
		// build() will re-run (from home_url stub) but won't include custom-injected.example.com.
		$this->assertFalse( OAuthHostAllowlist::is_allowed( 'custom-injected.example.com' ) );
	}
}
