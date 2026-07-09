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

if ( ! function_exists( '__' ) ) {
	function __( $text, $domain = 'default' ) {
		return (string) $text;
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
		// Defensive: the file-scope `$_wp_options_store = array();` above runs in
		// whatever scope required this file (a PHPUnit bootstrap-loader method, not
		// necessarily the true global scope), so it does not reliably reach
		// $GLOBALS. A test suite that never explicitly resets the store before its
		// first option call would otherwise hit this as null. Coerce once, here.
		if ( ! is_array( $_wp_options_store ) ) {
			$_wp_options_store = array();
		}
		// REAL WP semantics: false when the submitted value is identical to what
		// is already stored (a no-op) — NOT the always-true stub behaviour this
		// replaces. Callers must not treat this false as a write failure; the
		// store already matches the submitted value.
		if ( array_key_exists( $option, $_wp_options_store ) && $_wp_options_store[ $option ] === $value ) {
			return false;
		}
		$_wp_options_store[ $option ] = $value;
		return true;
	}
}
if ( ! function_exists( 'delete_option' ) ) {
	function delete_option( $option ) {
		global $_wp_options_store;
		// Defensive: see the note in update_option() above — the store may not yet
		// be an array if this is the first option-store touch in the process.
		if ( ! is_array( $_wp_options_store ) ) {
			$_wp_options_store = array();
		}
		// REAL WP semantics: false when the option is already absent — nothing to
		// delete — NOT the always-true stub behaviour this replaces. Callers must
		// not treat this false as a failure; the store already matches "no option."
		if ( ! array_key_exists( $option, $_wp_options_store ) ) {
			return false;
		}
		unset( $_wp_options_store[ $option ] );
		return true;
	}
}

// Transient store (in-memory; TTL not enforced in unit mode — a delete or a
// setUp() reset is the way to expire). Backs the ModelCatalog cache tests.
$_wp_transient_store = array();

if ( ! function_exists( 'get_transient' ) ) {
	function get_transient( $key ) {
		global $_wp_transient_store;
		return array_key_exists( $key, $_wp_transient_store ) ? $_wp_transient_store[ $key ] : false;
	}
}
if ( ! function_exists( 'set_transient' ) ) {
	function set_transient( $key, $value, $expiration = 0 ) {
		global $_wp_transient_store;
		$_wp_transient_store[ $key ] = $value;
		return true;
	}
}
if ( ! function_exists( 'delete_transient' ) ) {
	function delete_transient( $key ) {
		global $_wp_transient_store;
		unset( $_wp_transient_store[ $key ] );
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

// current_time() — minimal MySQL-datetime stand-in for the Document model's
// created_at/updated_at stamps (the Knowledge Layer CRUD path).
if ( ! function_exists( 'current_time' ) ) {
	function current_time( $type = 'mysql', $gmt = 0 ) {
		return 'mysql' === $type ? gmdate( 'Y-m-d H:i:s' ) : time();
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
		private $name;
		private $args;
		public function __construct( array $args, $name = '' ) {
			$this->args = $args;
			$this->name = (string) $name;
		}
		public function get_name() {
			return $this->name;
		}
		public function get_category() {
			return $this->args['category'] ?? '';
		}
		public function get_meta() {
			return $this->args['meta'] ?? array();
		}
		public function get_description() {
			return $this->args['description'] ?? '';
		}
		public function get_input_schema() {
			return $this->args['input_schema'] ?? array();
		}
		public function check_permissions( $input = null ) {
			$callback = $this->args['permission_callback'] ?? null;
			return is_callable( $callback ) ? $callback( $input ) : true;
		}
		/**
		 * Mirror WP_Ability::execute(): fire wp_before_execute_ability, run the
		 * registered execute_callback, fire wp_after_execute_ability. This is the
		 * SAME path myc_test_execute_ability() drives — the engine calls
		 * $ability->execute() exactly as production does, and the passive
		 * ActivityListener fires inside it (PRINCIPLES: the registry is the only
		 * execution path; observability is captured for free).
		 *
		 * @param mixed $input
		 * @return mixed
		 */
		public function execute( $input = null ) {
			do_action( 'wp_before_execute_ability', $this->name, $input );
			$callback = $this->args['execute_callback'] ?? null;
			$result   = is_callable( $callback ) ? $callback( $input ) : null;
			do_action( 'wp_after_execute_ability', $this->name, $input, $result );
			return $result;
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
		return new Myc_Test_Ability( $_wp_registered_abilities[ $name ], $name );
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
		$ability = wp_get_ability( $name );
		if ( ! $ability ) {
			return null;
		}
		// Delegate to the same ->execute() the engine calls — one execution path,
		// one set of hook firings (PRINCIPLES: the registry is the only door).
		return $ability->execute( $input );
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

// ── Admin-menu + redirect stubs (cockpit shell — Stage 4, issue #14) ─────────
// Menu pages are recorded into $GLOBALS['wp_test_menu_pages'] /
// ['wp_test_submenu_pages']; remove_menu_page drops a top-level entry by slug.
if ( ! function_exists( 'add_menu_page' ) ) {
	function add_menu_page( $page_title, $menu_title, $capability, $menu_slug, $callback = '', $icon = '', $position = null ) {
		$GLOBALS['wp_test_menu_pages'][] = compact( 'page_title', 'menu_title', 'capability', 'menu_slug', 'callback', 'icon', 'position' );
		return $menu_slug;
	}
}
if ( ! function_exists( 'add_submenu_page' ) ) {
	function add_submenu_page( $parent_slug, $page_title, $menu_title, $capability, $menu_slug, $callback = '', $position = null ) {
		$GLOBALS['wp_test_submenu_pages'][] = compact( 'parent_slug', 'page_title', 'menu_title', 'capability', 'menu_slug', 'callback', 'position' );
		return $menu_slug;
	}
}
if ( ! function_exists( 'remove_menu_page' ) ) {
	function remove_menu_page( $menu_slug ) {
		if ( empty( $GLOBALS['wp_test_menu_pages'] ) || ! is_array( $GLOBALS['wp_test_menu_pages'] ) ) {
			return false;
		}
		$removed = false;
		foreach ( $GLOBALS['wp_test_menu_pages'] as $i => $entry ) {
			if ( isset( $entry['menu_slug'] ) && $entry['menu_slug'] === $menu_slug ) {
				unset( $GLOBALS['wp_test_menu_pages'][ $i ] );
				$removed = $entry;
			}
		}
		$GLOBALS['wp_test_menu_pages'] = array_values( $GLOBALS['wp_test_menu_pages'] );
		return $removed;
	}
}
if ( ! function_exists( 'is_network_admin' ) ) {
	function is_network_admin() {
		return ! empty( $GLOBALS['wp_test_is_network_admin'] );
	}
}
if ( ! function_exists( 'admin_url' ) ) {
	function admin_url( $path = '' ) {
		$base = $GLOBALS['wp_test_admin_url'] ?? 'https://example.com/wp-admin/';
		return $base . ltrim( (string) $path, '/' );
	}
}
if ( ! function_exists( 'network_admin_url' ) ) {
	function network_admin_url( $path = '' ) {
		$base = $GLOBALS['wp_test_network_admin_url'] ?? 'https://example.com/wp-admin/network/';
		return $base . ltrim( (string) $path, '/' );
	}
}
if ( ! function_exists( 'add_query_arg' ) ) {
	function add_query_arg( $args, $url = '' ) {
		$sep = ( false === strpos( (string) $url, '?' ) ) ? '?' : '&';
		return $url . $sep . http_build_query( (array) $args );
	}
}
if ( ! function_exists( 'sanitize_key' ) ) {
	function sanitize_key( $key ) {
		return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
	}
}
if ( ! function_exists( 'sanitize_title' ) ) {
	// Minimal sanitize_title: lowercase, spaces/underscores -> hyphens, strip
	// non [a-z0-9-], collapse + trim hyphens. Enough for slug derivation in tests.
	function sanitize_title( $title ) {
		$title = strtolower( (string) $title );
		$title = preg_replace( '/[\s_]+/', '-', $title );
		$title = preg_replace( '/[^a-z0-9\-]/', '', $title );
		$title = preg_replace( '/-+/', '-', $title );
		return trim( $title, '-' );
	}
}
if ( ! function_exists( 'esc_html__' ) ) {
	function esc_html__( $text, $domain = 'default' ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES );
	}
}

// Redirect stub — records the target and throws so callers' `exit` does not
// halt the test run. Mirrors the adapter suite's RedirectException contract.
if ( ! class_exists( 'WickedEvolutions\\Mycelium\\Tests\\RedirectException' ) ) {
	// Sentinel — production code calls `exit;` after wp_safe_redirect(); throwing
	// here captures the redirect target and unwinds before `exit;` runs. Declared
	// global then aliased into the namespace (this file is in the global scope).
	class WickedEvolutions_Mycelium_Tests_RedirectException extends \RuntimeException {}
	class_alias(
		'WickedEvolutions_Mycelium_Tests_RedirectException',
		'WickedEvolutions\\Mycelium\\Tests\\RedirectException'
	);
}
if ( ! function_exists( 'wp_safe_redirect' ) ) {
	function wp_safe_redirect( $location, $status = 302 ) {
		$GLOBALS['wp_test_redirect'] = array(
			'location' => (string) $location,
			'status'   => (int) $status,
		);
		throw new \WickedEvolutions\Mycelium\Tests\RedirectException( (string) $location );
	}
}

// ── WP-Cron stubs (Stage 7c — the JobRunner schedule surface) ─────────────────
// An in-memory scheduled-event store keyed by hook + serialized args, so a test
// can assert what the runner scheduled and fire a hook synchronously.
if ( ! function_exists( 'wp_next_scheduled' ) ) {
	function wp_next_scheduled( $hook, $args = array() ) {
		$key = $hook . ':' . md5( serialize( $args ) );
		return isset( $GLOBALS['wp_test_cron'][ $key ] ) ? (int) $GLOBALS['wp_test_cron'][ $key ]['timestamp'] : false;
	}
}
if ( ! function_exists( 'wp_schedule_event' ) ) {
	function wp_schedule_event( $timestamp, $recurrence, $hook, $args = array() ) {
		$GLOBALS['wp_test_cron']                                          = $GLOBALS['wp_test_cron'] ?? array();
		$GLOBALS['wp_test_cron'][ $hook . ':' . md5( serialize( $args ) ) ] = array(
			'timestamp'  => (int) $timestamp,
			'recurrence' => (string) $recurrence,
			'hook'       => (string) $hook,
			'args'       => $args,
		);
		return true;
	}
}
if ( ! function_exists( 'wp_unschedule_event' ) ) {
	function wp_unschedule_event( $timestamp, $hook, $args = array() ) {
		unset( $GLOBALS['wp_test_cron'][ $hook . ':' . md5( serialize( $args ) ) ] );
		return true;
	}
}
if ( ! function_exists( 'wp_clear_scheduled_hook' ) ) {
	function wp_clear_scheduled_hook( $hook, $args = array() ) {
		unset( $GLOBALS['wp_test_cron'][ $hook . ':' . md5( serialize( $args ) ) ] );
		return true;
	}
}

// ── Mail + HTTP API stubs (Stage 7c — the delivery seam) ──────────────────────
if ( ! function_exists( 'wp_mail' ) ) {
	function wp_mail( $to, $subject, $message, $headers = '', $attachments = array() ) {
		$GLOBALS['wp_test_mail']   = $GLOBALS['wp_test_mail'] ?? array();
		$GLOBALS['wp_test_mail'][] = array( 'to' => $to, 'subject' => $subject, 'message' => $message );
		return true;
	}
}
if ( ! function_exists( 'is_email' ) ) {
	function is_email( $email ) {
		return (bool) filter_var( (string) $email, FILTER_VALIDATE_EMAIL );
	}
}
if ( ! function_exists( 'wp_http_validate_url' ) ) {
	function wp_http_validate_url( $url ) {
		return filter_var( (string) $url, FILTER_VALIDATE_URL ) ? (string) $url : false;
	}
}
if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( $url, $component = -1 ) {
		return parse_url( (string) $url, (int) $component );
	}
}
if ( ! function_exists( 'wp_remote_post' ) ) {
	function wp_remote_post( $url, $args = array() ) {
		$GLOBALS['wp_test_http']   = $GLOBALS['wp_test_http'] ?? array();
		$GLOBALS['wp_test_http'][] = array( 'url' => $url, 'args' => $args );
		// A test can script a canned response/error via $GLOBALS['wp_test_http_response'].
		if ( isset( $GLOBALS['wp_test_http_response'] ) ) {
			return $GLOBALS['wp_test_http_response'];
		}
		return array( 'response' => array( 'code' => 200, 'message' => 'OK' ), 'body' => '' );
	}
}
if ( ! function_exists( 'wp_remote_retrieve_response_code' ) ) {
	function wp_remote_retrieve_response_code( $response ) {
		if ( is_array( $response ) && isset( $response['response']['code'] ) ) {
			return (int) $response['response']['code'];
		}
		return 0;
	}
}
