<?php
/**
 * Additional WordPress stubs loaded only by AuthoredAbilitiesSecurityTest.
 *
 * @package WickedEvolutions\Mycelium\Tests
 */

require_once dirname( __DIR__ ) . '/stubs/requests-stubs.php';

if ( ! function_exists( 'wp_normalize_path' ) ) {
	function wp_normalize_path( $path ) {
		return str_replace( '\\', '/', (string) $path );
	}
}

if ( ! function_exists( 'wp_safe_remote_get' ) ) {
	function wp_safe_remote_get( $url, $args = array() ) {
		$GLOBALS['myc_test_safe_http_calls'][] = array( 'url' => $url, 'args' => $args );
		return array_shift( $GLOBALS['myc_test_safe_http_responses'] );
	}
}

if ( ! function_exists( 'wp_remote_retrieve_body' ) ) {
	function wp_remote_retrieve_body( $response ) {
		return is_array( $response ) ? ( $response['body'] ?? '' ) : '';
	}
}

if ( ! function_exists( 'wp_remote_retrieve_headers' ) ) {
	function wp_remote_retrieve_headers( $response ) {
		return is_array( $response ) ? ( $response['headers'] ?? array() ) : array();
	}
}

if ( ! function_exists( 'wp_remote_retrieve_header' ) ) {
	function wp_remote_retrieve_header( $response, $header ) {
		$headers = wp_remote_retrieve_headers( $response );
		foreach ( $headers as $name => $value ) {
			if ( 0 === strcasecmp( $name, $header ) ) {
				return $value;
			}
		}
		return '';
	}
}

if ( ! class_exists( 'WP_Http' ) ) {
	class WP_Http {
		public static function make_absolute_url( $maybe_relative_path, $url ) {
			if ( wp_http_validate_url( $maybe_relative_path ) ) {
				return $maybe_relative_path;
			}
			$parts = wp_parse_url( $url );
			$base  = $parts['scheme'] . '://' . $parts['host'];
			if ( isset( $parts['port'] ) ) {
				$base .= ':' . $parts['port'];
			}
			return $base . '/' . ltrim( $maybe_relative_path, '/' );
		}
	}
}

if ( ! function_exists( 'get_editable_roles' ) ) {
	function get_editable_roles() {
		return $GLOBALS['myc_test_editable_roles'] ?? array();
	}
}

if ( ! function_exists( 'sanitize_user' ) ) {
	function sanitize_user( $username ) {
		return preg_replace( '/[^a-z0-9_.-]/i', '', (string) $username );
	}
}

if ( ! function_exists( 'sanitize_email' ) ) {
	function sanitize_email( $email ) {
		return filter_var( (string) $email, FILTER_SANITIZE_EMAIL );
	}
}

if ( ! function_exists( 'wp_generate_password' ) ) {
	function wp_generate_password() {
		return 'generated-test-password';
	}
}

if ( ! function_exists( 'wp_insert_user' ) ) {
	function wp_insert_user( $userdata ) {
		$GLOBALS['myc_test_inserted_user'] = $userdata;
		return 41;
	}
}

if ( ! function_exists( 'wp_new_user_notification' ) ) {
	function wp_new_user_notification() {
		return true;
	}
}

if ( ! function_exists( 'get_user_by' ) ) {
	function get_user_by( $field, $value ) {
		if ( 'ID' !== $field || 41 !== $value ) {
			return false;
		}
		$userdata = $GLOBALS['myc_test_inserted_user'];
		return (object) array(
			'user_login' => $userdata['user_login'],
			'user_email' => $userdata['user_email'],
			'roles'      => array( $userdata['role'] ),
		);
	}
}
