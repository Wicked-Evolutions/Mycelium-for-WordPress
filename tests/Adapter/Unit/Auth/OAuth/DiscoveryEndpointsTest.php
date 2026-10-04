<?php
/**
 * Tests for DiscoveryEndpoints pure methods.
 *
 * Verifies issuer() construction and resource_url() composition.
 * Output methods (serve_*) exit, so they are integration-only.
 *
 * @package WickedEvolutions\McpAdapter\Tests\Unit\Auth\OAuth
 */

declare( strict_types=1 );

namespace WickedEvolutions\McpAdapter\Tests\Unit\Auth\OAuth;

use PHPUnit\Framework\TestCase;
use WickedEvolutions\McpAdapter\Auth\OAuth\DiscoveryEndpoints;
use WickedEvolutions\McpAdapter\Auth\OAuth\OAuthHostAllowlist;

final class DiscoveryEndpointsTest extends TestCase {

	protected function setUp(): void {
		// Reset server globals.
		unset( $_SERVER['HTTP_HOST'], $_SERVER['HTTPS'], $_SERVER['HTTP_X_FORWARDED_PROTO'] );
		OAuthHostAllowlist::override( [ 'example.com', 'mysite.example.com', 'secure.example.com', 'localhost', '::1' ] );
	}

	protected function tearDown(): void {
		OAuthHostAllowlist::reset();
	}

	public function test_issuer_uses_http_when_not_ssl(): void {
		$_SERVER['HTTP_HOST'] = 'example.com';
		// is_ssl() stub returns false by default (no HTTPS server var).
		$issuer = DiscoveryEndpoints::issuer();
		$this->assertStringStartsWith( 'http://', $issuer );
		$this->assertStringContainsString( 'example.com', $issuer );
	}

	public function test_issuer_preserves_non_default_port(): void {
		$_SERVER['HTTP_HOST'] = 'example.com:8080';
		$issuer = DiscoveryEndpoints::issuer();
		$this->assertSame( 'http://example.com:8080', $issuer );
	}

	public function test_issuer_omits_default_http_port(): void {
		$_SERVER['HTTP_HOST'] = 'example.com:80';
		$this->assertSame( 'http://example.com', DiscoveryEndpoints::issuer() );
	}

	public function test_issuer_preserves_studio_port(): void {
		$_SERVER['HTTP_HOST'] = 'localhost:8882';
		$this->assertSame( 'http://localhost:8882', DiscoveryEndpoints::issuer() );
	}

	public function test_issuer_preserves_bracketed_ipv6_port(): void {
		$_SERVER['HTTP_HOST'] = '[::1]:8882';
		$this->assertSame( 'http://[::1]:8882', DiscoveryEndpoints::issuer() );
	}

	public function test_issuer_rejects_untrusted_authority(): void {
		$_SERVER['HTTP_HOST'] = 'example.com:443@evil.example';
		$this->expectException( \UnexpectedValueException::class );
		DiscoveryEndpoints::issuer();
	}

	public function test_issuer_uses_https_when_ssl(): void {
		$_SERVER['HTTP_HOST'] = 'secure.example.com';
		$_SERVER['HTTPS']     = 'on';
		$issuer = DiscoveryEndpoints::issuer();
		$this->assertStringStartsWith( 'https://', $issuer );
	}

	public function test_resource_url_ends_with_mcp_path(): void {
		$_SERVER['HTTP_HOST'] = 'example.com';
		$resource = DiscoveryEndpoints::resource_url();
		$this->assertStringEndsWith( '/wp-json/mcp/abilities-mcp-adapter-default-server', $resource );
	}

	public function test_resource_url_contains_issuer(): void {
		$_SERVER['HTTP_HOST'] = 'mysite.example.com';
		$issuer   = DiscoveryEndpoints::issuer();
		$resource = DiscoveryEndpoints::resource_url();
		$this->assertStringStartsWith( $issuer, $resource );
	}
}
