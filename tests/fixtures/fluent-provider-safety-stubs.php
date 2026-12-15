<?php

namespace FluentPlayerPro\App\Libraries {
	final class BunnyCDN {
		public static $response;
		public static int $requests = 0;

		public function getLibraries() {
			++self::$requests;
			return self::$response;
		}
	}
}

namespace FluentPlayerPro\App\Integrations {
	final class BunnyCDNStreamIntegration {
		public static bool $enabled = true;

		public function getClient() {
			return self::$enabled
				? new \FluentPlayerPro\App\Libraries\BunnyCDN()
				: new \WP_Error( 'disabled', 'provider error with private data' );
		}
	}
}

namespace {
	final class WP_REST_Request {
		public array $params = array();

		public function __construct( public string $method, public string $route ) {}

		public function set_param( string $name, $value ): void {
			$this->params[ $name ] = $value;
		}

		public function get_method(): string {
			return $this->method;
		}

		public function get_route(): string {
			return $this->route;
		}

		public function get_query_params(): array {
			return $this->params;
		}

		public function set_query_params( array $params ): void {
			$this->params = $params;
		}
	}

	function rest_do_request( WP_REST_Request $request ) {
		$GLOBALS['mycelium_fluent_safety_requests'][] = $request;
		return new class {
			public function is_error(): bool {
				return ! empty( $GLOBALS['mycelium_fluent_safety_rest_deny'] );
			}

			public function as_error(): WP_Error {
				return new WP_Error( 'rest_forbidden', 'Vendor policy denied the request.' );
			}

			public function get_data(): array {
				return array( 'success' => true );
			}
		};
	}
}
