<?php
/**
 * Minimal Requests capability stubs for HTTP transport unit tests.
 *
 * @package WickedEvolutions\Mycelium\Tests
 */

namespace WpOrg\Requests {
	if ( ! class_exists( Capability::class ) && ! interface_exists( Capability::class ) ) {
		interface Capability {
			public const SSL = 'ssl';
		}
	}
}

namespace WpOrg\Requests\Transport {
	if ( ! class_exists( Curl::class ) ) {
		final class Curl {
			public static function test( $capabilities = array() ) {
				return empty( $GLOBALS['wp_test_requests_curl_unavailable'] );
			}
		}
	}
}
