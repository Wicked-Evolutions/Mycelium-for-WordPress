<?php
/**
 * Adversarial tests for DNS-pinned webhook delivery.
 *
 * @package WickedEvolutions\Mycelium\Tests\Unit
 */

namespace WickedEvolutions\Mycelium\Loop\Jobs {
	function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
		$GLOBALS['mycelium_webhook_hooks']['filters'][ $hook ][] = array( $callback, $priority );
		return \add_filter( $hook, $callback, $priority, $accepted_args );
	}

	function remove_filter( $hook, $callback, $priority = 10 ) {
		foreach ( $GLOBALS['mycelium_webhook_hooks']['filters'][ $hook ] ?? array() as $index => $registered ) {
			if ( $registered[0] === $callback && $registered[1] === $priority ) {
				unset( $GLOBALS['mycelium_webhook_hooks']['filters'][ $hook ][ $index ] );
			}
		}
		return \remove_filter( $hook, $callback, $priority );
	}

	function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
		$GLOBALS['mycelium_webhook_hooks']['actions'][ $hook ][] = array( $callback, $priority );
		return \add_action( $hook, $callback, $priority, $accepted_args );
	}

	function remove_action( $hook, $callback, $priority = 10 ) {
		foreach ( $GLOBALS['mycelium_webhook_hooks']['actions'][ $hook ] ?? array() as $index => $registered ) {
			if ( $registered[0] === $callback && $registered[1] === $priority ) {
				unset( $GLOBALS['mycelium_webhook_hooks']['actions'][ $hook ][ $index ] );
			}
		}
		return \remove_action( $hook, $callback, $priority );
	}

	function curl_setopt( $handle, $option, $value ) {
		$GLOBALS['mycelium_webhook_curl_options'][] = array( $option, $value );
		return ! in_array( $option, $GLOBALS['mycelium_webhook_curl_fail'] ?? array(), true );
	}

	function wp_safe_remote_post( $url, $args = array() ) {
		if ( ! empty( $GLOBALS['mycelium_webhook_transport_throws'] ) ) {
			throw new \RuntimeException( 'Synthetic transport exception.' );
		}
		if ( empty( $GLOBALS['mycelium_webhook_skip_requests_hook'] ) ) {
			$request_url = $url;
			$headers     = $args['headers'] ?? array();
			$data        = $args['body'] ?? null;
			$type        = 'POST';
			$options     = array( 'transport' => 'AlternateTransport' );
			foreach ( $GLOBALS['mycelium_webhook_hooks']['actions']['requests-requests.before_request'] ?? array() as $registered ) {
				$registered[0]( $request_url, $headers, $data, $type, $options );
			}
			$GLOBALS['mycelium_webhook_selected_transport'] = $options['transport'];
		}
		if ( empty( $GLOBALS['mycelium_webhook_skip_curl_hook'] ) ) {
			foreach ( $GLOBALS['mycelium_webhook_hooks']['actions']['http_api_curl'] ?? array() as $registered ) {
				$registered[0]( new \stdClass(), $args, $url );
			}
		}
		$GLOBALS['wp_test_skip_pinned_http_hooks'] = true;
		try {
			return \wp_safe_remote_post( $url, $args );
		} finally {
			unset( $GLOBALS['wp_test_skip_pinned_http_hooks'] );
		}
	}
}

namespace {
	use PHPUnit\Framework\TestCase;
	use WickedEvolutions\Mycelium\Loop\Jobs\SeamDelivery;
	use WickedEvolutions\Mycelium\Loop\TurnResult;

	final class SeamDeliverySecurityTest extends TestCase {
		private $proxy_environment = array();

		protected function setUp(): void {
			$GLOBALS['mycelium_webhook_hooks'] = array(
				'filters' => array(),
				'actions' => array(),
			);
			$GLOBALS['mycelium_webhook_curl_options'] = array();
			unset(
				$GLOBALS['mycelium_webhook_curl_fail'],
				$GLOBALS['mycelium_webhook_transport_throws'],
				$GLOBALS['mycelium_webhook_skip_requests_hook'],
				$GLOBALS['mycelium_webhook_skip_curl_hook'],
				$GLOBALS['mycelium_webhook_selected_transport'],
				$GLOBALS['wp_test_http'],
				$GLOBALS['wp_test_http_response'],
				$GLOBALS['wp_test_skip_pinned_http_hooks']
			);
			foreach ( array( 'http_proxy', 'https_proxy', 'all_proxy' ) as $name ) {
				$value                            = getenv( $name );
				$this->proxy_environment[ $name ] = false === $value ? null : $value;
				putenv( $name );
			}
		}

		protected function tearDown(): void {
			foreach ( $this->proxy_environment as $name => $value ) {
				putenv( null === $value ? $name : $name . '=' . $value );
			}
			unset(
				$GLOBALS['mycelium_webhook_hooks'],
				$GLOBALS['mycelium_webhook_curl_options'],
				$GLOBALS['mycelium_webhook_curl_fail'],
				$GLOBALS['mycelium_webhook_transport_throws'],
				$GLOBALS['mycelium_webhook_skip_requests_hook'],
				$GLOBALS['mycelium_webhook_skip_curl_hook'],
				$GLOBALS['mycelium_webhook_selected_transport'],
				$GLOBALS['wp_test_http'],
				$GLOBALS['wp_test_http_response'],
				$GLOBALS['wp_test_skip_pinned_http_hooks']
			);
		}

		/**
		 * @dataProvider nonGlobalAddressProvider
		 */
		public function test_non_global_resolutions_are_rejected_before_transport( string $ip ): void {
			$result = $this->delivery_resolving_to( array( $ip ) )
				->expose_prepare( 'https://hooks.example.test/deliver' );

			$this->assertTrue( is_wp_error( $result ) );
			$this->assertSame( 'mycelium_job_delivery_blocked_target', $result->get_error_code() );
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
			$result = $this->delivery_resolving_to( array( $ip ) )
				->expose_prepare( 'https://hooks.example.test/deliver' );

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

		public function test_public_resolution_is_pinned_to_the_exact_custom_port(): void {
			$url      = 'https://hooks.example.test:8443/deliver';
			$delivery = $this->delivery_resolving_to( array( '93.184.216.34' ) );
			$prepared = $delivery->expose_prepare( $url );

			$this->assertIsArray( $prepared );
			$this->assertSame( 'hooks.example.test:8443:93.184.216.34', $prepared['resolve'] );

			$args = $prepared['args_filter']( array( 'redirection' => 5 ), $url );
			$this->assertSame( 0, $args['redirection'] );
			$this->assertTrue( $args['reject_unsafe_urls'] );

			$prepared['curl_action']( new \stdClass(), array(), $url );
			$this->assertSame(
				array(
					array( CURLOPT_RESOLVE, array( 'hooks.example.test:8443:93.184.216.34' ) ),
					array( CURLOPT_FOLLOWLOCATION, false ),
					array( CURLOPT_PROXY, '' ),
					array( CURLOPT_NOPROXY, '*' ),
				),
				$GLOBALS['mycelium_webhook_curl_options']
			);
		}

		/**
		 * @dataProvider environmentProxyProvider
		 */
		public function test_environment_proxy_is_disabled_on_the_scoped_request( $environment_name ): void {
			putenv( $environment_name . '=http://127.0.0.1:8888' );
			$url      = 'https://hooks.example.test:9443/deliver';
			$prepared = $this->delivery_resolving_to( array( '93.184.216.34' ) )->expose_prepare( $url );

			$prepared['curl_action']( new \stdClass(), array(), $url );

			$this->assertContains( array( CURLOPT_RESOLVE, array( 'hooks.example.test:9443:93.184.216.34' ) ), $GLOBALS['mycelium_webhook_curl_options'] );
			$this->assertContains( array( CURLOPT_PROXY, '' ), $GLOBALS['mycelium_webhook_curl_options'] );
			$this->assertContains( array( CURLOPT_NOPROXY, '*' ), $GLOBALS['mycelium_webhook_curl_options'] );
		}

		public static function environmentProxyProvider(): array {
			return array(
				'http_proxy'  => array( 'http_proxy' ),
				'https_proxy' => array( 'https_proxy' ),
				'all_proxy'   => array( 'all_proxy' ),
			);
		}

		public function test_pin_callback_ignores_every_other_request(): void {
			$url      = 'https://hooks.example.test/deliver';
			$prepared = $this->delivery_resolving_to( array( '93.184.216.34' ) )->expose_prepare( $url );

			$prepared['curl_action']( new \stdClass(), array(), 'https://other.example.test/' );

			$this->assertSame( array(), $GLOBALS['mycelium_webhook_curl_options'] );
		}

		/**
		 * @dataProvider requiredCurlOptionProvider
		 */
		public function test_required_curl_option_failure_aborts_instead_of_sending( $failed_option ): void {
			$url      = 'https://hooks.example.test/deliver';
			$prepared = $this->delivery_resolving_to( array( '93.184.216.34' ) )->expose_prepare( $url );
			$GLOBALS['mycelium_webhook_curl_fail'] = array( $failed_option );

			$this->expectException( \RuntimeException::class );
			$this->expectExceptionMessage( 'could not apply the required DNS pin and direct-connection controls' );
			$prepared['curl_action']( new \stdClass(), array(), $url );
		}

		public static function requiredCurlOptionProvider(): array {
			return array(
				'DNS resolution pin' => array( CURLOPT_RESOLVE ),
				'redirect blocking'  => array( CURLOPT_FOLLOWLOCATION ),
				'proxy clearing'     => array( CURLOPT_PROXY ),
				'proxy bypass'       => array( CURLOPT_NOPROXY ),
			);
		}

		public function test_mixed_public_and_private_dns_answers_fail_closed(): void {
			$delivery = $this->delivery_resolving_to( array( '93.184.216.34', '127.0.0.1' ) );
			$result   = $delivery->deliver( $this->webhook_job(), $this->turn_result() );

			$this->assertTrue( is_wp_error( $result ) );
			$this->assertSame( 'mycelium_job_delivery_blocked_target', $result->get_error_code() );
			$this->assertEmpty( $GLOBALS['wp_test_http'] ?? array() );
		}

		public function test_proxied_request_fails_closed_before_transport(): void {
			$delivery = new class() extends SeamDelivery {
				public function __construct() {
					parent::__construct( SeamDelivery::TARGET_WEBHOOK );
				}

				protected function request_uses_proxy( $url ) {
					return true;
				}
			};
			$result = $delivery->deliver( $this->webhook_job(), $this->turn_result() );

			$this->assertTrue( is_wp_error( $result ) );
			$this->assertSame( 'mycelium_job_delivery_blocked_target', $result->get_error_code() );
			$this->assertEmpty( $GLOBALS['wp_test_http'] ?? array() );
		}

		public function test_request_hooks_are_removed_after_success(): void {
			$result = $this->delivery_resolving_to( array( '93.184.216.34' ) )
				->deliver( $this->webhook_job(), $this->turn_result() );

			$this->assertFalse( is_wp_error( $result ) );
			$this->assertSame( \WpOrg\Requests\Transport\Curl::class, $GLOBALS['mycelium_webhook_selected_transport'] );
			$this->assertNoWebhookHooksRemain();
		}

		public function test_webhook_response_body_is_limited_to_one_kibibyte(): void {
			$result = $this->delivery_resolving_to( array( '93.184.216.34' ) )
				->deliver( $this->webhook_job(), $this->turn_result() );

			$this->assertFalse( is_wp_error( $result ) );
			$this->assertSame( 1024, $GLOBALS['wp_test_http'][0]['args']['limit_response_size'] );
			$this->assertNoWebhookHooksRemain();
		}

		public function test_successful_transport_that_skips_curl_is_rejected(): void {
			$GLOBALS['mycelium_webhook_skip_curl_hook'] = true;
			$result = $this->delivery_resolving_to( array( '93.184.216.34' ) )
				->deliver( $this->webhook_job(), $this->turn_result() );

			$this->assertTrue( is_wp_error( $result ) );
			$this->assertSame( 'mycelium_job_delivery_http_failed', $result->get_error_code() );
			$this->assertStringContainsString( 'pinned Requests cURL transport', $result->get_error_message() );
			$this->assertNoWebhookHooksRemain();
		}

		public function test_successful_transport_that_skips_requests_selection_is_rejected(): void {
			$GLOBALS['mycelium_webhook_skip_requests_hook'] = true;
			$result = $this->delivery_resolving_to( array( '93.184.216.34' ) )
				->deliver( $this->webhook_job(), $this->turn_result() );

			$this->assertTrue( is_wp_error( $result ) );
			$this->assertSame( 'mycelium_job_delivery_http_failed', $result->get_error_code() );
			$this->assertNoWebhookHooksRemain();
		}

		public function test_request_hooks_are_removed_when_transport_throws(): void {
			$GLOBALS['mycelium_webhook_transport_throws'] = true;
			$result = $this->delivery_resolving_to( array( '93.184.216.34' ) )
				->deliver( $this->webhook_job(), $this->turn_result() );

			$this->assertTrue( is_wp_error( $result ) );
			$this->assertSame( 'mycelium_job_delivery_http_failed', $result->get_error_code() );
			$this->assertNoWebhookHooksRemain();
		}

		public function test_request_hooks_are_removed_when_proxy_suppression_fails(): void {
			$GLOBALS['mycelium_webhook_curl_fail'] = array( CURLOPT_PROXY );
			$result = $this->delivery_resolving_to( array( '93.184.216.34' ) )
				->deliver( $this->webhook_job(), $this->turn_result() );

			$this->assertTrue( is_wp_error( $result ) );
			$this->assertSame( 'mycelium_job_delivery_http_failed', $result->get_error_code() );
			$this->assertNoWebhookHooksRemain();
		}

		private function delivery_resolving_to( array $ips ): SeamDelivery {
			return new class( $ips ) extends SeamDelivery {
				private $ips;

				public function __construct( array $ips ) {
					parent::__construct( SeamDelivery::TARGET_WEBHOOK );
					$this->ips = $ips;
				}

				public function expose_prepare( $url ) {
					return $this->prepare_pinned_webhook( $url );
				}

				protected function resolve_host_ips( $host ) {
					return $this->ips;
				}

				protected function curl_transport_is_available( $needs_ssl ) {
					return true;
				}
			};
		}

		private function webhook_job(): array {
			return array(
				'delivery' => array(
					'options' => array( 'url' => 'https://hooks.example.test/deliver' ),
				),
			);
		}

		private function turn_result(): TurnResult {
			return new TurnResult( array( 'outcome' => 'completed', 'session_id' => 'session-1' ) );
		}

		private function assertNoWebhookHooksRemain(): void {
			$this->assertEmpty( $GLOBALS['mycelium_webhook_hooks']['filters']['http_request_args'] ?? array() );
			$this->assertEmpty( $GLOBALS['mycelium_webhook_hooks']['actions']['requests-requests.before_request'] ?? array() );
			$this->assertEmpty( $GLOBALS['mycelium_webhook_hooks']['actions']['http_api_curl'] ?? array() );
		}
	}
}
