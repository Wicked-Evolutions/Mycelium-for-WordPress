<?php
/**
 * WordPress Function Stubs for Unit Tests — Mycelium
 *
 * Minimal stubs that let the kernel (Core\Registrar and the bootstrap seam)
 * load and run without a full WordPress environment. Integration tests use the
 * real WP test suite. Only stub what the tested code actually calls.
 *
 * @package WickedEvolutions\Mycelium
 */

// Core constants.
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', '/tmp/wp/' );
}
if ( ! defined( 'MYCELIUM_VERSION' ) ) {
	define( 'MYCELIUM_VERSION', 'test' );
}

// WP_Error class.
if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		public $errors     = array();
		public $error_data = array();

		public function __construct( $code = '', $message = '', $data = array() ) {
			if ( $code ) {
				$this->errors[ $code ][] = $message;
				if ( $data ) {
					$this->error_data[ $code ] = $data;
				}
			}
		}

		public function get_error_code() {
			$codes = array_keys( $this->errors );
			return $codes[0] ?? '';
		}

		public function get_error_message( $code = '' ) {
			if ( ! $code ) {
				$code = $this->get_error_code();
			}
			return $this->errors[ $code ][0] ?? '';
		}

		public function get_error_data( $code = '' ) {
			if ( ! $code ) {
				$code = $this->get_error_code();
			}
			return $this->error_data[ $code ] ?? null;
		}
	}
}

if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( $thing ) {
		return $thing instanceof WP_Error;
	}
}

if ( ! function_exists( 'esc_html' ) ) {
	function esc_html( $text ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
	}
}

if ( ! function_exists( 'wp_parse_args' ) ) {
	function wp_parse_args( $args, $defaults = array() ) {
		return array_merge( (array) $defaults, (array) $args );
	}
}

// In-memory option store.
$_wp_options_store = array();

if ( ! function_exists( 'get_option' ) ) {
	function get_option( $option, $default = false ) {
		global $_wp_options_store;
		return $_wp_options_store[ $option ] ?? $default;
	}
}
if ( ! function_exists( 'update_option' ) ) {
	function update_option( $option, $value, $autoload = null ) {
		global $_wp_options_store;
		$_wp_options_store[ $option ] = $value;
		return true;
	}
}
if ( ! function_exists( 'delete_option' ) ) {
	function delete_option( $option ) {
		global $_wp_options_store;
		unset( $_wp_options_store[ $option ] );
		return true;
	}
}

// Multisite stubs. Default single-site ($_wp_test_is_multisite falsy); a test
// can flip $GLOBALS['_wp_test_is_multisite'] = true to exercise the network path.
// Network options share the same in-memory store under a `site:` prefix so the
// single-site and multisite branches don't collide.
if ( ! function_exists( 'is_multisite' ) ) {
	function is_multisite() {
		return ! empty( $GLOBALS['_wp_test_is_multisite'] );
	}
}
if ( ! function_exists( 'get_site_option' ) ) {
	function get_site_option( $option, $default = false ) {
		global $_wp_options_store;
		return $_wp_options_store[ 'site:' . $option ] ?? $default;
	}
}
if ( ! function_exists( 'update_site_option' ) ) {
	function update_site_option( $option, $value ) {
		global $_wp_options_store;
		$_wp_options_store[ 'site:' . $option ] = $value;
		return true;
	}
}

// In-memory registered abilities. wp_register_ability() records the full args
// array so tests can assert exactly what the Registrar emitted.
$_wp_registered_abilities = array();

if ( ! function_exists( 'wp_register_ability' ) ) {
	function wp_register_ability( $name, $args ) {
		global $_wp_registered_abilities;
		$_wp_registered_abilities[ $name ] = $args;
	}
}
if ( ! function_exists( 'wp_get_abilities' ) ) {
	function wp_get_abilities() {
		global $_wp_registered_abilities;
		return $_wp_registered_abilities;
	}
}

// In-memory registered ability categories. wp_register_ability_category()
// records the args so tests can assert exactly which categories the module
// registry emitted (and in what order).
$_wp_registered_ability_categories = array();

if ( ! function_exists( 'wp_register_ability_category' ) ) {
	function wp_register_ability_category( $slug, $args = array() ) {
		global $_wp_registered_ability_categories;
		$_wp_registered_ability_categories[ $slug ] = $args;
		return true;
	}
}
if ( ! function_exists( 'wp_get_ability_categories' ) ) {
	function wp_get_ability_categories() {
		global $_wp_registered_ability_categories;
		return $_wp_registered_ability_categories;
	}
}

// wp_json_encode() — thin json_encode wrapper (matches WP semantics closely
// enough for the listener's input hashing).
if ( ! function_exists( 'wp_json_encode' ) ) {
	function wp_json_encode( $data, $options = 0, $depth = 512 ) {
		return json_encode( $data, $options, $depth );
	}
}

// get_current_user_id() — overridable via $GLOBALS['_test_current_user_id'].
if ( ! function_exists( 'get_current_user_id' ) ) {
	function get_current_user_id() {
		return (int) ( $GLOBALS['_test_current_user_id'] ?? 0 );
	}
}

// wp_unslash() / sanitize_text_field() — minimal stubs for session id capture.
if ( ! function_exists( 'wp_unslash' ) ) {
	function wp_unslash( $value ) {
		return is_string( $value ) ? stripslashes( $value ) : $value;
	}
}
if ( ! function_exists( 'sanitize_text_field' ) ) {
	function sanitize_text_field( $str ) {
		return trim( preg_replace( '/[\r\n\t ]+/', ' ', (string) $str ) );
	}
}

/**
 * Minimal stand-in for a registered WP_Ability instance, exposing the two
 * accessors the observability listener reads: get_category() and get_meta().
 * Built from the args the Registrar passed to wp_register_ability().
 */
if ( ! class_exists( 'Myc_Test_Ability' ) ) {
	class Myc_Test_Ability {
		private $args;
		public function __construct( array $args ) {
			$this->args = $args;
		}
		public function get_category() {
			return $this->args['category'] ?? '';
		}
		public function get_meta() {
			return $this->args['meta'] ?? array();
		}
	}
}

// wp_get_ability() — returns a Myc_Test_Ability built from the recorded args.
if ( ! function_exists( 'wp_get_ability' ) ) {
	function wp_get_ability( $name ) {
		global $_wp_registered_abilities;
		if ( ! isset( $_wp_registered_abilities[ $name ] ) ) {
			return null;
		}
		return new Myc_Test_Ability( $_wp_registered_abilities[ $name ] );
	}
}

/**
 * Fake core execute pipeline — mirrors WP_Ability::execute(): fire
 * wp_before_execute_ability, run the registered execute_callback, fire
 * wp_after_execute_ability with the result. The MCP Adapter dispatches through
 * this SAME path (resolved fact from exploration #119: no bypass), so a test
 * driving this captures both the REST path and the MCP path identically.
 *
 * @param string $name  Registered ability name.
 * @param mixed  $input Input passed to the callback (and the hooks).
 * @return mixed The callback result (or null if the ability is not registered).
 */
if ( ! function_exists( 'myc_test_execute_ability' ) ) {
	function myc_test_execute_ability( $name, $input = null ) {
		global $_wp_registered_abilities;
		if ( ! isset( $_wp_registered_abilities[ $name ] ) ) {
			return null;
		}
		do_action( 'wp_before_execute_ability', $name, $input );
		$callback = $_wp_registered_abilities[ $name ]['execute_callback'];
		$result   = $callback( $input );
		do_action( 'wp_after_execute_ability', $name, $input, $result );
		return $result;
	}
}

// current_user_can() — returns true by default; tests can override via
// $GLOBALS['_test_user_caps'] (array of allowed capability strings).
if ( ! function_exists( 'current_user_can' ) ) {
	function current_user_can( $capability, ...$args ) {
		if ( isset( $GLOBALS['_test_user_caps'] ) && is_array( $GLOBALS['_test_user_caps'] ) ) {
			return in_array( $capability, $GLOBALS['_test_user_caps'], true );
		}
		return true;
	}
}

// Action / filter no-op stubs with a recording variant for boot-order tests.
$_wp_test_action_callbacks = array();

if ( ! function_exists( 'add_action' ) ) {
	function add_action( $hook, $callback, $priority = 10, $args = 1 ) {
		global $_wp_test_action_callbacks;
		$_wp_test_action_callbacks[ $hook ][] = $callback;
		return true;
	}
}
if ( ! function_exists( 'do_action' ) ) {
	function do_action( $hook, ...$args ) {
		global $_wp_test_action_callbacks;
		foreach ( $_wp_test_action_callbacks[ $hook ] ?? array() as $cb ) {
			if ( is_callable( $cb ) ) {
				call_user_func_array( $cb, $args );
			}
		}
	}
}
if ( ! function_exists( 'add_filter' ) ) {
	function add_filter( $hook, $callback, $priority = 10, $args = 1 ) {
		return true;
	}
}
if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( $hook, $value, ...$args ) {
		return $value;
	}
}
