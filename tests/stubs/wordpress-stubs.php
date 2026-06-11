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
