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

if ( ! function_exists( 'esc_attr' ) ) {
	function esc_attr( $text ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
	}
}

if ( ! function_exists( 'esc_attr__' ) ) {
	function esc_attr__( $text, $domain = 'default' ) {
		return esc_attr( __( $text, $domain ) );
	}
}

if ( ! function_exists( 'esc_url' ) ) {
	function esc_url( $url ) {
		return esc_url_raw( $url );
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

if ( ! function_exists( 'maybe_unserialize' ) ) {
	function maybe_unserialize( $value ) {
		if ( ! is_string( $value ) ) { return $value; }
		$decoded = @unserialize( $value, array( 'allowed_classes' => false ) );
		return false !== $decoded || 'b:0;' === $value ? $decoded : $value;
	}
}

if ( ! function_exists( 'maybe_serialize' ) ) {
	function maybe_serialize( $value ) {
		return is_array( $value ) || is_object( $value ) ? serialize( $value ) : $value;
	}
}

if ( ! function_exists( 'get_option' ) ) {
	function get_option( $option, $default = false ) {
		global $_wp_options_store;
		if ( array_key_exists( $option, $GLOBALS['_wp_test_stale_option_cache'] ?? array() ) ) {
			return $GLOBALS['_wp_test_stale_option_cache'][ $option ];
		}
		if ( ! empty( $GLOBALS['_wp_test_throw_get_option'][ $option ] ) ) {
			throw new RuntimeException( 'Simulated unreadable option storage.' );
		}
		if ( ! empty( $GLOBALS['_wp_test_track_option_queries'] ) ) {
			$autoloaded = ! empty( $GLOBALS['_wp_test_autoloaded_options'][ $option ] );
			if ( ! $autoloaded || empty( $GLOBALS['_wp_test_alloptions_loaded'] ) ) {
				$GLOBALS['_wp_test_option_query_count'] = (int) ( $GLOBALS['_wp_test_option_query_count'] ?? 0 ) + 1;
				if ( $autoloaded ) {
					$GLOBALS['_wp_test_alloptions_loaded'] = true;
				}
			}
		}
		return $_wp_options_store[ $option ] ?? $default;
	}
}
if ( ! function_exists( 'cache_users' ) ) {
	function cache_users( $user_ids ) {
		$GLOBALS['myc_messaging_user_cache_calls'] = (int) ( $GLOBALS['myc_messaging_user_cache_calls'] ?? 0 ) + 1;
		$GLOBALS['myc_messaging_user_cache_ids']   = array_values( array_map( 'intval', (array) $user_ids ) );
		foreach ( $GLOBALS['myc_messaging_user_cache_ids'] as $user_id ) {
			if ( isset( $GLOBALS['wp_test_users'][ $user_id ] ) ) {
				$GLOBALS['myc_wp_user_cache'][ $user_id ] = $GLOBALS['wp_test_users'][ $user_id ];
			}
		}
	}
}
if ( ! function_exists( 'wp_cache_get' ) ) {
	function wp_cache_get( $key, $group = '', $force = false, &$found = null ) {
		if ( 'users' === $group ) {
			$found = array_key_exists( (int) $key, $GLOBALS['myc_wp_user_cache'] ?? array() );
			return $found ? $GLOBALS['myc_wp_user_cache'][ (int) $key ] : false;
		}
		$found = false;
		return false;
	}
}
if ( ! function_exists( 'wp_cache_delete' ) ) {
	function wp_cache_delete( $key, $group = '' ) {
		$GLOBALS['_wp_test_cache_deletes'][] = array( $key, $group );
		return true;
	}
}
if ( ! function_exists( 'add_option' ) ) {
	function add_option( $option, $value = '', $deprecated = '', $autoload = 'yes' ) {
		global $_wp_options_store;
		if ( ! empty( $GLOBALS['_wp_test_fail_add_option'][ $option ] ) ) {
			return false;
		}
		if ( ! is_array( $_wp_options_store ) ) {
			$_wp_options_store = array();
		}
		if ( array_key_exists( $option, $_wp_options_store ) ) {
			return false;
		}
		$_wp_options_store[ $option ] = $value;
		return true;
	}
}
if ( ! function_exists( 'update_option' ) ) {
	function update_option( $option, $value, $autoload = null ) {
		global $_wp_options_store;
		if ( ! empty( $GLOBALS['_wp_test_track_update_option_calls'] ) ) {
			$GLOBALS['_wp_test_update_option_calls'][] = array( $option, $value, $autoload );
		}
		if ( ! empty( $GLOBALS['_wp_test_fail_update_option'][ $option ] ) ) {
			return false;
		}
		if ( null !== $autoload && isset( $GLOBALS['_wp_test_autoloaded_options'] ) ) {
			$GLOBALS['_wp_test_autoloaded_options'][ $option ] = (bool) $autoload;
		}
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
		if ( ! empty( $GLOBALS['_wp_test_fail_delete_option'][ $option ] ) ) {
			return false;
		}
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

// dbDelta lifecycle seam. Schema tests can install a callback that mutates a
// $wpdb double to model complete and partial DDL outcomes.
if ( ! function_exists( 'dbDelta' ) ) {
	function dbDelta( $queries = '', $execute = true ) {
		$callback = $GLOBALS['_wp_test_dbdelta_callback'] ?? $GLOBALS['_mycelium_schema_dbdelta'] ?? null;
		if ( is_callable( $callback ) ) {
			return call_user_func( $callback, $queries, $execute );
		}
		return array();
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
if ( ! function_exists( 'get_current_network_id' ) ) {
	function get_current_network_id() {
		return (int) ( $GLOBALS['wp_test_current_network_id'] ?? 1 );
	}
}
if ( ! function_exists( 'get_current_blog_id' ) ) {
	function get_current_blog_id() {
		return (int) ( $GLOBALS['wp_test_current_blog_id'] ?? 1 );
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
if ( ! function_exists( 'add_site_option' ) ) {
	function add_site_option( $option, $value ) {
		global $_wp_options_store;
		$key = 'site:' . $option;
		if ( ! empty( $GLOBALS['_wp_test_fail_add_site_option'][ $option ] ) || array_key_exists( $key, $_wp_options_store ) ) {
			return false;
		}
		$_wp_options_store[ $key ] = $value;
		return true;
	}
}

// In-memory registered abilities. wp_register_ability() records the full args
// array so tests can assert exactly what the Registrar emitted.
$_wp_registered_abilities = array();

if ( ! function_exists( 'wp_register_ability' ) ) {
	function wp_register_ability( $name, $args ) {
		global $_wp_registered_abilities;
		if ( ! is_string( $name ) || ! preg_match( '/^[a-z0-9-]+\/[a-z0-9-]+$/', $name ) ) {
			return new WP_Error( 'invalid_ability_name', 'Ability names must use the namespace/name format required by WordPress core.' );
		}
		if ( isset( $_wp_registered_abilities[ $name ] ) ) {
			return new WP_Error( 'ability_already_registered', 'Ability names must be unique.' );
		}
		$_wp_registered_abilities[ $name ] = $args;
		return $args;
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

if ( ! function_exists( 'wp_set_current_user' ) ) {
	function wp_set_current_user( $id, $name = '' ) {
		$id = (int) $id;
		$GLOBALS['_test_current_user_id'] = $id;
		$GLOBALS['_test_set_current_users'][] = $id;
		if ( function_exists( 'do_action' ) ) {
			do_action( 'set_current_user' );
		}
		return $GLOBALS['wp_test_users'][ $id ] ?? (object) array( 'ID' => 0 );
	}
}

if ( ! function_exists( 'get_userdata' ) ) {
	function get_userdata( $user_id ) {
		if ( isset( $GLOBALS['myc_messaging_get_userdata_ids'] ) ) {
			$GLOBALS['myc_messaging_get_userdata_ids'][] = (int) $user_id;
		}
		return $GLOBALS['wp_test_users'][ (int) $user_id ] ?? false;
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
if ( ! function_exists( 'wp_kses_post' ) ) {
	function wp_kses_post( $text ) {
		return (string) $text;
	}
}
if ( ! function_exists( 'is_admin' ) ) {
	function is_admin() {
		return false;
	}
}
if ( ! function_exists( 'sanitize_user' ) ) {
	function sanitize_user( $username ) {
		return preg_replace( '/[^a-z0-9_.@-]/i', '', (string) $username );
	}
}
if ( ! function_exists( 'sanitize_email' ) ) {
	function sanitize_email( $email ) {
		return filter_var( (string) $email, FILTER_SANITIZE_EMAIL );
	}
}
if ( ! function_exists( 'esc_url_raw' ) ) {
	function esc_url_raw( $url ) {
		return filter_var( (string) $url, FILTER_SANITIZE_URL );
	}
}
if ( ! function_exists( 'wp_normalize_path' ) ) {
	function wp_normalize_path( $path ) {
		return str_replace( '\\', '/', (string) $path );
	}
}
if ( ! function_exists( 'wp_is_file_mod_allowed' ) ) {
	function wp_is_file_mod_allowed( $context ) {
		return ! array_key_exists( 'wp_test_file_mod_allowed', $GLOBALS ) || (bool) $GLOBALS['wp_test_file_mod_allowed'];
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

if ( ! function_exists( 'get_editable_roles' ) ) {
	function get_editable_roles() {
		return $GLOBALS['wp_test_editable_roles'] ?? $GLOBALS['myc_test_editable_roles'] ?? array();
	}
}
if ( ! function_exists( 'wp_generate_password' ) ) {
	function wp_generate_password( $length = 12, $special_chars = true, $extra_special_chars = false ) {
		return str_repeat( 'x', max( 1, (int) $length ) );
	}
}
if ( ! function_exists( 'wp_insert_user' ) ) {
	function wp_insert_user( $userdata ) {
		$GLOBALS['wp_test_inserted_users']   = $GLOBALS['wp_test_inserted_users'] ?? array();
		$GLOBALS['wp_test_inserted_users'][] = $userdata;
		$GLOBALS['myc_test_inserted_user']   = $userdata;
		if ( isset( $GLOBALS['wp_test_insert_user_result'] ) ) {
			return $GLOBALS['wp_test_insert_user_result'];
		}
		$id = count( $GLOBALS['wp_test_inserted_users'] );
		$GLOBALS['wp_test_users'][ $id ] = (object) array(
			'ID'         => $id,
			'user_login' => $userdata['user_login'],
			'user_email' => $userdata['user_email'],
			'roles'      => array( $userdata['role'] ),
		);
		return $id;
	}
}
if ( ! function_exists( 'get_user_by' ) ) {
	function get_user_by( $field, $value ) {
		if ( 'id' === strtolower( (string) $field ) ) {
			return $GLOBALS['wp_test_users'][ (int) $value ] ?? false;
		}
		return false;
	}
}
if ( ! function_exists( 'wp_new_user_notification' ) ) {
	function wp_new_user_notification( $user_id, $deprecated = null, $notify = '' ) {
		$GLOBALS['wp_test_user_notifications'][] = array( $user_id, $notify );
	}
}

// Executable action/filter stubs with recording for boot-order tests.
$_wp_test_action_callbacks = array();
$_wp_test_filter_callbacks = array();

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
		$GLOBALS['_wp_test_filter_callbacks'][ $hook ][] = array(
			'callback' => $callback,
			'priority' => (int) $priority,
			'args'     => (int) $args,
		);
		return true;
	}
}
if ( ! function_exists( 'remove_filter' ) ) {
	function remove_filter( $hook, $callback, $priority = 10 ) {
		foreach ( $GLOBALS['_wp_test_filter_callbacks'][ $hook ] ?? array() as $index => $registered ) {
			if ( $registered['callback'] === $callback && $registered['priority'] === (int) $priority ) {
				unset( $GLOBALS['_wp_test_filter_callbacks'][ $hook ][ $index ] );
			}
		}
		return true;
	}
}
if ( ! function_exists( 'remove_action' ) ) {
	function remove_action( $hook, $callback, $priority = 10 ) {
		global $_wp_test_action_callbacks;
		foreach ( $_wp_test_action_callbacks[ $hook ] ?? array() as $index => $registered ) {
			if ( $registered === $callback ) {
				unset( $_wp_test_action_callbacks[ $hook ][ $index ] );
			}
		}
		return true;
	}
}
if ( ! function_exists( 'remove_all_actions' ) ) {
	function remove_all_actions( $hook, $priority = false ) {
		global $_wp_test_action_callbacks;
		unset( $_wp_test_action_callbacks[ $hook ] );
		return true;
	}
}
if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( $hook, $value, ...$args ) {
		$callbacks = $GLOBALS['_wp_test_filter_callbacks'][ $hook ] ?? array();
		usort( $callbacks, static function ( $a, $b ) {
			return $a['priority'] <=> $b['priority'];
		} );
		foreach ( $callbacks as $registered ) {
			if ( is_callable( $registered['callback'] ) ) {
				$filter_args = array_slice( array_merge( array( $value ), $args ), 0, max( 1, $registered['args'] ) );
				$value = call_user_func_array( $registered['callback'], $filter_args );
			}
		}
		return $value;
	}
}

if ( ! function_exists( 'sanitize_option' ) ) {
	function sanitize_option( $option, $value ) {
		return apply_filters( 'sanitize_option_' . $option, $value, $option, $value );
	}
}

// ── Admin-menu + redirect stubs (cockpit shell — Stage 4, issue #14) ─────────
// Menu pages are recorded into $GLOBALS['wp_test_menu_pages'] /
// ['wp_test_submenu_pages']; remove_menu_page drops a top-level entry by slug.
if ( ! function_exists( 'add_menu_page' ) ) {
	function add_menu_page( $page_title, $menu_title, $capability, $menu_slug, $callback = '', $icon = '', $position = null ) {
		$hook_suffix = 'toplevel_page_' . $menu_slug;
		$GLOBALS['wp_test_menu_pages'][] = compact( 'page_title', 'menu_title', 'capability', 'menu_slug', 'callback', 'icon', 'position', 'hook_suffix' );
		return $hook_suffix;
	}
}
if ( ! function_exists( 'add_submenu_page' ) ) {
	function add_submenu_page( $parent_slug, $page_title, $menu_title, $capability, $menu_slug, $callback = '', $position = null ) {
		$hook_suffix = $parent_slug . '_page_' . $menu_slug;
		$GLOBALS['wp_test_submenu_pages'][] = compact( 'parent_slug', 'page_title', 'menu_title', 'capability', 'menu_slug', 'callback', 'position', 'hook_suffix' );
		return $hook_suffix;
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
if ( ! function_exists( 'get_current_screen' ) ) {
	function get_current_screen() {
		return $GLOBALS['wp_test_current_screen'] ?? null;
	}
}

// Minimal structured HTML processor for unit tests. Production requires
// WordPress 6.9, whose WP_HTML_Tag_Processor performs this work.
if ( ! class_exists( 'WP_HTML_Tag_Processor' ) ) {
	class WP_HTML_Tag_Processor {

		private string $html;
		private int $cursor = 0;
		/** @var array{start:int,length:int,tag:string}|null */
		private ?array $current_tag = null;

		public function __construct( string $html ) {
			$this->html = $html;
		}

		public function next_tag( $query = null ): bool {
			while ( preg_match( '/<([a-zA-Z][^\\s\\/>]*)(?:\\s[^>]*)?>/', $this->html, $match, PREG_OFFSET_CAPTURE, $this->cursor ) ) {
				$tag   = $match[0][0];
				$start = $match[0][1];
				$this->cursor = $start + strlen( $tag );

				if ( is_array( $query ) && isset( $query['class_name'] ) && ! $this->has_class( $tag, (string) $query['class_name'] ) ) {
					continue;
				}

				$this->current_tag = array(
					'start'  => $start,
					'length' => strlen( $tag ),
					'tag'    => $tag,
				);
				return true;
			}

			$this->current_tag = null;
			return false;
		}

		public function add_class( string $class_name ): void {
			if ( null === $this->current_tag || $this->has_class( $this->current_tag['tag'], $class_name ) ) {
				return;
			}

			$tag = $this->current_tag['tag'];
			if ( preg_match( '/\\bclass=([' . "\"'" . '])([^' . "\"'" . ']*)\\1/i', $tag, $class_match, PREG_OFFSET_CAPTURE ) ) {
				$replacement = 'class=' . $class_match[1][0] . $class_match[2][0] . ' ' . $class_name . $class_match[1][0];
				$tag = substr_replace( $tag, $replacement, $class_match[0][1], strlen( $class_match[0][0] ) );
			} else {
				$tag = substr_replace( $tag, ' class="' . $class_name . '"', -1, 0 );
			}

			$delta = strlen( $tag ) - $this->current_tag['length'];
			$this->html = substr_replace( $this->html, $tag, $this->current_tag['start'], $this->current_tag['length'] );
			$this->cursor += $delta;
			$this->current_tag['length'] = strlen( $tag );
			$this->current_tag['tag']    = $tag;
		}

		public function get_updated_html(): string {
			return $this->html;
		}

		private function has_class( string $tag, string $class_name ): bool {
			if ( ! preg_match( '/\\bclass=([' . "\"'" . '])([^' . "\"'" . ']*)\\1/i', $tag, $class_match ) ) {
				return false;
			}

			return in_array( $class_name, preg_split( '/\\s+/', trim( $class_match[2] ) ), true );
		}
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

if ( ! function_exists( 'wp_schedule_single_event' ) ) {
	function wp_schedule_single_event( $timestamp, $hook, $args = array(), $wp_error = false ) {
		$GLOBALS['wp_test_cron'] = $GLOBALS['wp_test_cron'] ?? array();
		$key = $hook . ':' . md5( serialize( $args ) );
		if ( isset( $GLOBALS['wp_test_cron'][ $key ] ) ) {
			return $wp_error ? new WP_Error( 'duplicate_event', 'An identical event is already scheduled.' ) : false;
		}
		$GLOBALS['wp_test_cron'][ $key ] = array(
			'timestamp'  => (int) $timestamp,
			'recurrence' => false,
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
		return array_key_exists( 'wp_test_mail_result', $GLOBALS ) ? (bool) $GLOBALS['wp_test_mail_result'] : true;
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
if ( ! function_exists( 'home_url' ) ) {
	function home_url( $path = '' ) {
		return rtrim( $GLOBALS['wp_test_home_url'] ?? 'https://example.com', '/' ) . '/' . ltrim( (string) $path, '/' );
	}
}
if ( ! function_exists( 'get_permalink' ) ) {
	function get_permalink( $post_id = 0 ) {
		return $GLOBALS['wp_test_permalinks'][ (int) $post_id ] ?? false;
	}
}
if ( ! function_exists( 'wp_safe_remote_get' ) ) {
	function wp_safe_remote_get( $url, $args = array() ) {
		wp_test_dispatch_requests_curl_hooks( $url, $args, 'GET' );
		$GLOBALS['wp_test_safe_http'][] = array( 'url' => $url, 'args' => $args );
		if ( ! empty( $GLOBALS['wp_test_safe_http_responses'] ) ) {
			return array_shift( $GLOBALS['wp_test_safe_http_responses'] );
		}
		return $GLOBALS['wp_test_safe_http_response'] ?? array( 'response' => array( 'code' => 200, 'message' => 'OK' ), 'headers' => array(), 'body' => '' );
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
if ( ! function_exists( 'wp_safe_remote_post' ) ) {
	function wp_safe_remote_post( $url, $args = array() ) {
		if ( empty( $GLOBALS['wp_test_skip_pinned_http_hooks'] ) ) {
			wp_test_dispatch_requests_curl_hooks( $url, $args, 'POST' );
		}
		$GLOBALS['wp_test_safe_http_called'] = true;
		$GLOBALS['wp_test_safe_http'][]      = array( 'url' => $url, 'args' => $args );
		return wp_remote_post( $url, $args );
	}
}
if ( ! function_exists( 'wp_test_dispatch_requests_curl_hooks' ) ) {
	function wp_test_dispatch_requests_curl_hooks( $url, $args, $method ) {
		global $_wp_test_action_callbacks;
		$request_url = $url;
		$headers     = $args['headers'] ?? array();
		$data        = $args['body'] ?? null;
		$options     = array();
		foreach ( $_wp_test_action_callbacks['requests-requests.before_request'] ?? array() as $callback ) {
			$callback( $request_url, $headers, $data, $method, $options );
		}
		if ( empty( $options['transport'] ) || \WpOrg\Requests\Transport\Curl::class !== $options['transport'] ) {
			return;
		}
		$handle = curl_init();
		try {
			foreach ( $_wp_test_action_callbacks['http_api_curl'] ?? array() as $callback ) {
				$callback( $handle, $args, $url );
			}
		} finally {
			unset( $handle );
		}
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
if ( ! function_exists( 'wp_remote_retrieve_response_message' ) ) {
	function wp_remote_retrieve_response_message( $response ) {
		return is_array( $response ) ? (string) ( $response['response']['message'] ?? '' ) : '';
	}
}
if ( ! function_exists( 'wp_remote_retrieve_body' ) ) {
	function wp_remote_retrieve_body( $response ) {
		return is_array( $response ) ? (string) ( $response['body'] ?? '' ) : '';
	}
}
if ( ! function_exists( 'wp_remote_retrieve_headers' ) ) {
	function wp_remote_retrieve_headers( $response ) {
		return is_array( $response ) ? ( $response['headers'] ?? array() ) : array();
	}
}
if ( ! function_exists( 'wp_remote_retrieve_header' ) ) {
	function wp_remote_retrieve_header( $response, $header ) {
		foreach ( (array) wp_remote_retrieve_headers( $response ) as $name => $value ) {
			if ( 0 === strcasecmp( (string) $name, (string) $header ) ) {
				return $value;
			}
		}
		return '';
	}
}
