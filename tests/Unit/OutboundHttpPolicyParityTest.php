<?php
/**
 * #51 parity and intentional differences for outbound fetch/webhook security.
 *
 * @package WickedEvolutions\Mycelium\Tests\Unit
 */

use PHPUnit\Framework\TestCase;
use WickedEvolutions\Mycelium\Loop\Jobs\SeamDelivery;

require_once dirname( __DIR__, 2 ) . '/includes/abilities/support/helpers.php';

final class OutboundHttpPolicyParityTest extends TestCase {

	/** @dataProvider addressSetProvider */
	public function test_fetch_and_webhook_share_all_address_admission( array $addresses, bool $allowed ): void {
		$url     = 'https://policy.example.test:8443/path';
		$fetch   = wp_abilities_prepare_safe_fetch(
			$url,
			static fn() => $addresses,
			static fn() => true,
			static fn() => false,
			static fn() => true
		);
		$webhook = ( new OutboundPolicyDeliveryProbe( $addresses ) )->prepare( $url );

		$this->assertSame( $allowed, is_array( $fetch ), 'general fetch admission' );
		$this->assertSame( $allowed, is_array( $webhook ), 'webhook admission' );
		if ( $allowed ) {
			$this->assertSame( $fetch['resolve'], $webhook['resolve'], 'both surfaces pin the same validated address' );
		}
	}

	public static function addressSetProvider(): array {
		return array(
			'public IPv4'               => array( array( '8.8.8.8' ), true ),
			'public IPv6'               => array( array( '2606:4700:4700::1111' ), true ),
			'multiple public addresses' => array( array( '8.8.8.8', '2606:4700:4700::1111' ), true ),
			'mixed public and private'  => array( array( '8.8.8.8', '127.0.0.1' ), false ),
			'private IPv4'              => array( array( '10.0.0.1' ), false ),
			'private IPv6'              => array( array( 'fd00::1' ), false ),
			'malformed answer'          => array( array( 'not-an-ip' ), false ),
			'empty answer set'          => array( array(), false ),
		);
	}

	public function test_both_surfaces_reject_a_configured_proxy_before_dns_pinning(): void {
		$fetch = wp_abilities_prepare_safe_fetch(
			'https://policy.example.test/path',
			static fn() => array( '8.8.8.8' ),
			static fn() => true,
			static fn() => true,
			static fn() => true
		);
		$webhook = ( new OutboundPolicyDeliveryProbe( array( '8.8.8.8' ), true ) )
			->prepare( 'https://policy.example.test/path' );

		$this->assertTrue( is_wp_error( $fetch ) );
		$this->assertTrue( is_wp_error( $webhook ) );
	}

	public function test_redirect_and_response_limits_remain_intentionally_distinct(): void {
		$url = 'https://policy.example.test/path';
		$fetch = wp_abilities_prepare_safe_fetch(
			$url,
			static fn() => array( '8.8.8.8' ),
			static fn() => true,
			static fn() => false,
			static fn() => true
		);
		$delivery = new OutboundPolicyDeliveryProbe( array( '8.8.8.8' ) );
		$webhook  = $delivery->prepare( $url );

		$fetch_args   = $fetch['args_filter']( array(), $url );
		$webhook_args = $webhook['args_filter']( array(), $url );

		$this->assertSame( 0, $fetch_args['redirection'], 'each fetch hop disables transport redirects before manual revalidation' );
		$this->assertSame( 5, WP_ABILITIES_SAFE_FETCH_MAX_REDIRECTS, 'general fetch may manually follow five revalidated hops' );
		$this->assertArrayNotHasKey( 'limit_response_size', $fetch_args, 'general fetch applies its larger cap at execution' );
		$this->assertSame( 10 * 1024 * 1024, WP_ABILITIES_SAFE_FETCH_MAX_RESPONSE_BYTES );

		$this->assertSame( 0, $webhook_args['redirection'], 'webhooks never follow redirects' );
		$this->assertSame( 1024, $webhook_args['limit_response_size'], 'webhooks retain only a status-sized response' );
	}

	public function test_fluent_booking_webhook_uses_the_pinned_transport_seam(): void {
		$source = file_get_contents( dirname( __DIR__, 2 ) . '/includes/abilities/fluent/includes/booking/abilities-webhooks.php' );

		$this->assertStringContainsString( 'wp_abilities_prepare_safe_fetch( $url )', $source );
		$this->assertStringContainsString( 'wp_abilities_execute_prepared_safe_fetch', $source );
		$this->assertStringNotContainsString( '$response = wp_remote_post( $url, $args )', $source );
	}
}

final class OutboundPolicyDeliveryProbe extends SeamDelivery {
	private array $addresses;
	private bool $proxied;

	public function __construct( array $addresses, bool $proxied = false ) {
		parent::__construct( SeamDelivery::TARGET_WEBHOOK );
		$this->addresses = $addresses;
		$this->proxied   = $proxied;
	}

	public function prepare( string $url ) {
		return $this->prepare_pinned_webhook( $url );
	}

	protected function resolve_host_ips( $host ) {
		return $this->addresses;
	}

	protected function request_uses_proxy( $url ) {
		return $this->proxied;
	}

	protected function curl_transport_is_available( $needs_ssl ) {
		return true;
	}
}
