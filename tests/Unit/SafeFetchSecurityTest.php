<?php
/**
 * Unit tests for the DNS-pinned safe-fetch transport seam.
 *
 * @package WickedEvolutions\Mycelium\Tests\Unit
 */

use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/includes/abilities/support/helpers.php';

final class SafeFetchSecurityTest extends TestCase {
	/**
	 * @dataProvider nonGlobalAddressProvider
	 */
	public function test_non_global_resolutions_are_rejected_before_transport( string $ip ): void {
		$result = wp_abilities_prepare_safe_fetch(
			'https://example.test/resource',
			static fn() => $ip,
			null,
			null,
			static fn() => true
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'rest_forbidden', $result->get_error_code() );
	}

	public static function nonGlobalAddressProvider(): array {
		return array(
			'malformed'                    => array( 'not-an-ip' ),
			'IPv4 unspecified'             => array( '0.0.0.0' ),
			'IPv4 private 10/8'            => array( '10.0.0.1' ),
			'CGNAT lower boundary'         => array( '100.64.0.0' ),
			'CGNAT reported address'       => array( '100.64.0.1' ),
			'CGNAT upper boundary'         => array( '100.127.255.255' ),
			'IPv4 loopback'                => array( '127.0.0.1' ),
			'IPv4 link-local'              => array( '169.254.169.254' ),
			'IPv4 private 172/12'          => array( '172.31.255.255' ),
			'IETF protocol assignment'     => array( '192.0.0.8' ),
			'IPv4 documentation 1'         => array( '192.0.2.1' ),
			'deprecated 6to4 relay'        => array( '192.88.99.1' ),
			'IPv4 private 192/16'          => array( '192.168.1.1' ),
			'IPv4 benchmarking'            => array( '198.18.0.1' ),
			'IPv4 documentation 2'         => array( '198.51.100.1' ),
			'IPv4 documentation 3'         => array( '203.0.113.1' ),
			'IPv4 multicast lower'         => array( '224.0.0.1' ),
			'IPv4 multicast upper'         => array( '239.255.255.255' ),
			'IPv4 reserved'                => array( '240.0.0.1' ),
			'IPv4 limited broadcast'       => array( '255.255.255.255' ),
			'IPv6 unspecified'             => array( '::' ),
			'IPv6 loopback'                => array( '::1' ),
			'IPv4-mapped private'          => array( '::ffff:10.0.0.1' ),
			'IPv4-mapped public'           => array( '::ffff:8.8.8.8' ),
			'NAT64 embedded private'       => array( '64:ff9b::a00:1' ),
			'IPv6 local translation'       => array( '64:ff9b:1::1' ),
			'IPv6 discard-only'            => array( '100::1' ),
			'IPv6 dummy prefix'            => array( '100:0:0:1::1' ),
			'IPv6 benchmarking'            => array( '2001:2::1' ),
			'IPv6 documentation 1'         => array( '2001:db8::1' ),
			'IPv6 deprecated 6to4'         => array( '2002::1' ),
			'IPv6 documentation 2'         => array( '3fff::1' ),
			'IPv6 segment-routing SID'     => array( '5f00::1' ),
			'IPv6 unique-local'            => array( 'fd00::1' ),
			'IPv6 deprecated site-local'   => array( 'fec0::1' ),
			'IPv6 link-local'              => array( 'fe80::1' ),
			'IPv6 multicast'               => array( 'ff02::1' ),
			'unallocated IPv6 outside GUA' => array( '4000::1' ),
		);
	}

	/**
	 * @dataProvider globalAddressProvider
	 */
	public function test_truly_global_resolutions_are_accepted( string $ip ): void {
		$result = wp_abilities_prepare_safe_fetch(
			'https://example.test/resource',
			static fn() => $ip,
			static fn() => true,
			static fn() => false,
			static fn() => true
		);

		$this->assertIsArray( $result );
	}

	public static function globalAddressProvider(): array {
		return array(
			'public IPv4'                    => array( '8.8.8.8' ),
			'below CGNAT boundary'           => array( '100.63.255.255' ),
			'above CGNAT boundary'           => array( '100.128.0.0' ),
			'PCP anycast exception'          => array( '192.0.0.9' ),
			'TURN anycast exception'         => array( '192.0.0.10' ),
			'public IPv6'                    => array( '2606:4700:4700::1111' ),
			'global NAT64 public IPv4'       => array( '64:ff9b::808:808' ),
			'IPv6 PCP anycast exception'     => array( '2001:1::1' ),
			'IPv6 AMT exception'             => array( '2001:3::1' ),
			'IPv6 ORCHIDv2 global exception' => array( '2001:20::1' ),
		);
	}

	public function test_private_resolution_is_rejected_before_transport(): void {
		$result = wp_abilities_prepare_safe_fetch(
			'https://example.test/resource',
			static fn() => '127.0.0.1',
			null,
			null,
			static fn() => true
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'rest_forbidden', $result->get_error_code() );
	}

	public function test_public_resolution_exposes_supported_wordpress_curl_hooks(): void {
		$url          = 'https://example.test:8443/resource';
		$curl_options = array();
		$result       = wp_abilities_prepare_safe_fetch(
			$url,
			static fn() => '8.8.8.8',
			static function ( $handle, $option, $value ) use ( &$curl_options ): bool {
				$curl_options[] = array( $option, $value );
				return true;
			},
			static fn() => false,
			static fn() => true
		);

		$this->assertIsArray( $result );
		$this->assertIsCallable( $result['args_filter'] );
		$this->assertIsCallable( $result['curl_action'] );
		$this->assertIsCallable( $result['requests_action'] );
		$this->assertSame( 'example.test:8443:8.8.8.8', $result['resolve'] );
		$this->assertSame( $url, $result['url'] );

		$args = $result['args_filter']( array( 'redirection' => 5 ), $url );
		$this->assertTrue( $args['reject_unsafe_urls'] );
		$this->assertSame( 0, $args['redirection'] );

		$unrelated = $result['args_filter']( array( 'redirection' => 5 ), 'https://other.test/' );
		$this->assertSame( array( 'redirection' => 5 ), $unrelated );

		$request_url = $url;
		$headers     = array();
		$data        = null;
		$type        = 'GET';
		$options     = array( 'transport' => 'AlternateTransport' );
		$result['requests_action']( $request_url, $headers, $data, $type, $options );
		$this->assertSame( \WpOrg\Requests\Transport\Curl::class, $options['transport'] );
		$this->assertTrue( $result['hook_state']->transport_forced );

		$result['curl_action']( new stdClass(), array(), $url );
		$this->assertSame(
			array(
				array( CURLOPT_RESOLVE, array( 'example.test:8443:8.8.8.8' ) ),
				array( CURLOPT_FOLLOWLOCATION, false ),
				array( CURLOPT_PROXY, '' ),
				array( CURLOPT_NOPROXY, '*' ),
			),
			$curl_options
		);
	}

	public function test_curl_option_failure_aborts_the_request_and_cleans_up_hooks(): void {
		$url      = 'https://example.test/resource';
		$prepared = wp_abilities_prepare_safe_fetch(
			$url,
			static fn() => '8.8.8.8',
			static fn( $handle, $option ) => CURLOPT_RESOLVE !== $option,
			static fn() => false,
			static fn() => true
		);

		$response = wp_abilities_execute_prepared_safe_fetch(
			$prepared,
			array(),
			static function ( $request_url, $args ) use ( $prepared, $url ) {
				$prepared['curl_action']( new stdClass(), $args, $url );
				return array( 'response' => array( 'code' => 200 ) );
			}
		);

		$this->assertInstanceOf( WP_Error::class, $response );
		$this->assertSame( 'http_request_failed', $response->get_error_code() );
		$this->assertStringContainsString( 'could not apply', $response->get_error_message() );
		$this->assertFalse( $prepared['hook_state']->registered );
	}

	public function test_configured_proxy_is_rejected_before_transport_setup(): void {
		$curl_setter_called = false;
		$result              = wp_abilities_prepare_safe_fetch(
			'https://example.test/resource',
			static fn() => '8.8.8.8',
			static function () use ( &$curl_setter_called ): bool {
				$curl_setter_called = true;
				return true;
			},
			static fn() => true,
			static fn() => true
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'http_request_failed', $result->get_error_code() );
		$this->assertStringContainsString( 'proxy', $result->get_error_message() );
		$this->assertFalse( $curl_setter_called );
	}

	public function test_transport_exception_cleans_up_hooks(): void {
		$prepared = wp_abilities_prepare_safe_fetch(
			'https://example.test/resource',
			static fn() => '8.8.8.8',
			static fn() => true,
			static fn() => false,
			static fn() => true
		);

		$response = wp_abilities_execute_prepared_safe_fetch(
			$prepared,
			array(),
			static function () {
				throw new RuntimeException( 'Synthetic transport failure.' );
			}
		);

		$this->assertInstanceOf( WP_Error::class, $response );
		$this->assertSame( 'http_request_failed', $response->get_error_code() );
		$this->assertStringContainsString( 'Synthetic transport failure', $response->get_error_message() );
		$this->assertFalse( $prepared['hook_state']->registered );
	}

	public function test_successful_transport_that_skips_curl_is_rejected(): void {
		$url      = 'https://example.test/resource';
		$prepared = wp_abilities_prepare_safe_fetch(
			$url,
			static fn() => '8.8.8.8',
			static fn() => true,
			static fn() => false,
			static fn() => true
		);

		$response = wp_abilities_execute_prepared_safe_fetch(
			$prepared,
			array(),
			static function () use ( $prepared, $url ) {
				$request_url = $url;
				$headers     = array();
				$data        = null;
				$type        = 'GET';
				$options     = array();
				$prepared['requests_action']( $request_url, $headers, $data, $type, $options );
				return array( 'response' => array( 'code' => 200 ) );
			}
		);

		$this->assertInstanceOf( WP_Error::class, $response );
		$this->assertSame( 'http_request_failed', $response->get_error_code() );
		$this->assertStringContainsString( 'pinned Requests cURL transport', $response->get_error_message() );
		$this->assertTrue( $prepared['hook_state']->transport_forced );
		$this->assertFalse( $prepared['hook_state']->pin_applied );
		$this->assertFalse( $prepared['hook_state']->registered );
	}

	public function test_unavailable_requests_curl_transport_is_rejected_before_dns(): void {
		$resolver_called = false;
		$result = wp_abilities_prepare_safe_fetch(
			'https://example.test/resource',
			static function () use ( &$resolver_called ) {
				$resolver_called = true;
				return '8.8.8.8';
			},
			static fn() => true,
			static fn() => false,
			static fn() => false
		);

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'http_request_failed', $result->get_error_code() );
		$this->assertFalse( $resolver_called );
	}

	public function test_oversized_declared_content_length_is_rejected(): void {
		$response = array(
			'headers' => array( 'Content-Length' => '1025' ),
			'body'    => 'small body',
		);

		$result = wp_abilities_validate_safe_fetch_response_size( $response, 1024 );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'http_response_too_large', $result->get_error_code() );
	}

	public function test_oversized_chunked_body_is_rejected_without_content_length(): void {
		$response = array(
			'headers' => array( 'Transfer-Encoding' => 'chunked' ),
			'body'    => str_repeat( 'x', 1025 ),
		);

		$result = wp_abilities_validate_safe_fetch_response_size( $response, 1024 );

		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( 'http_response_too_large', $result->get_error_code() );
	}

	public function test_cross_origin_redirect_strips_credentials_but_same_origin_keeps_them(): void {
		$args = array( 'headers' => array(
			'Authorization' => 'Bearer secret',
			'Cookie'        => 'sid=secret',
			'X-Api-Key'     => 'secret',
			'X-Auth-Token'  => 'secret',
			'X-Goog-Api-Key' => 'secret',
			'Accept'        => 'application/json',
		), 'cookies' => array( 'sid' => 'argument-secret' ) );

		$same = wp_abilities_strip_cross_origin_sensitive_headers( $args, 'https://example.test/a', 'https://example.test/b' );
		$cross = wp_abilities_strip_cross_origin_sensitive_headers( $args, 'https://example.test/a', 'https://other.test/b' );

		$this->assertSame( $args, $same );
		$this->assertArrayNotHasKey( 'headers', $cross );
		$this->assertArrayNotHasKey( 'cookies', $cross );
	}

	public function test_cross_origin_redirect_drops_raw_header_representations(): void {
		foreach ( array(
			"Authorization: Bearer secret\r\nAccept: application/json",
			array( 'Authorization: Bearer secret', 'X-Api-Key: secret' ),
		) as $headers ) {
			$result = wp_abilities_strip_cross_origin_sensitive_headers(
				array( 'headers' => $headers ),
				'https://example.test/a',
				'https://other.test/b'
			);
			$this->assertArrayNotHasKey( 'headers', $result );
		}
	}
}
