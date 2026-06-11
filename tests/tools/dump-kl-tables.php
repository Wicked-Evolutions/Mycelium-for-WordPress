<?php
/**
 * Dump the moved Knowledge Layer table + REST surface as a kl-tables candidate
 * snapshot (Stage 5 — Arc 2), in the shape check_kl_tables.py consumes.
 *
 * Reads the REAL moved surface — Schema's CREATE TABLE list and the REST
 * controllers' registered routes — by introspection, NOT by re-declaring the
 * fixture:
 *   - tables.list: derived from Schema::get_sql() output by matching the
 *     `CREATE TABLE {prefix}kl_*` headers (the same source the fixture's _meta
 *     documents). Run with a $wpdb stub whose prefix is '' so the emitted names
 *     are the bare `kl_*` forms the fixture records as `{prefix}kl_*` (we re-prefix
 *     below to match the fixture's `{prefix}` token).
 *   - rest_namespace + rest_routes: captured by instantiating each moved
 *     controller and calling register_routes() with a register_rest_route() stub
 *     that records (namespace, route) — the route patterns become
 *     /wp-json/{namespace}{route}, matching the fixture's route strings.
 *
 * Run: php tests/tools/dump-kl-tables.php > candidate.json
 *
 * @package WickedEvolutions\Mycelium\Tests
 */

$mycelium_dump_autoload = dirname( __DIR__, 2 ) . '/vendor/autoload.php';
if ( file_exists( $mycelium_dump_autoload ) ) {
	require_once $mycelium_dump_autoload;
}

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__, 2 ) . '/' );
}
if ( ! defined( 'MYCELIUM_PATH' ) ) {
	define( 'MYCELIUM_PATH', dirname( __DIR__, 2 ) . '/' );
}

// ── Captured REST routes ─────────────────────────────────────────────────────
$GLOBALS['__kl_routes'] = array();

if ( ! function_exists( 'register_rest_route' ) ) {
	function register_rest_route( $namespace, $route, $args = array(), $override = false ) {
		$GLOBALS['__kl_routes'][] = array( 'namespace' => $namespace, 'route' => $route );
		return true;
	}
}
// Minimal WP shims the controllers/Schema touch at construction / route build.
foreach ( array( 'sanitize_text_field', 'esc_html', 'wp_unslash' ) as $fn ) {
	if ( ! function_exists( $fn ) ) {
		eval( "function {$fn}( \$v ) { return \$v; }" );
	}
}
if ( ! function_exists( '__' ) ) {
	function __( $t, $d = 'default' ) {
		return $t;
	}
}
if ( ! function_exists( 'current_user_can' ) ) {
	function current_user_can( $c ) {
		return true;
	}
}
// The moved REST controllers extend WP_REST_Controller (WP core). A bare stub
// base is enough for route capture — register_routes() only calls the
// register_rest_route() stub above; no core method is invoked.
if ( ! class_exists( 'WP_REST_Controller' ) ) {
	class WP_REST_Controller {}
}
// WP_REST_Server method-constant stub (controllers reference ::READABLE etc. in
// their route `methods` args — values are irrelevant for route-pattern capture).
if ( ! class_exists( 'WP_REST_Server' ) ) {
	class WP_REST_Server {
		const READABLE  = 'GET';
		const CREATABLE = 'POST';
		const EDITABLE  = 'POST, PUT, PATCH';
		const DELETABLE = 'DELETE';
		const ALLMETHODS = 'GET, POST, PUT, PATCH, DELETE';
	}
}

// ── $wpdb stub: prefix '' so Schema::get_sql() emits bare kl_* names ──────────
$GLOBALS['wpdb'] = new class() {
	public $prefix = '';
	public function get_charset_collate() {
		return '';
	}
};

use WickedEvolutions\AbilitiesForAI\Knowledge\Schema;

// ── Table list: introspect Schema::get_sql() via reflection (private static) ──
$ref = new ReflectionMethod( Schema::class, 'get_sql' );
// PHP 8.1+: private methods are invokable via reflection without setAccessible()
// (deprecated/no-effect in 8.5). Invoke directly.
$sql = $ref->invoke( null, '', '' );

$tables = array();
if ( preg_match_all( '/CREATE TABLE\s+(kl_[a-z_]+)/i', (string) $sql, $m ) ) {
	foreach ( $m[1] as $t ) {
		$tables[] = '{prefix}' . $t;
	}
}
$tables = array_values( array_unique( $tables ) );

// ── REST routes: instantiate each controller, capture register_routes() ──────
$controllers = array(
	'DocumentsController',
	'SessionsController',
	'ObservationsController',
	'TagsController',
	'DashboardController',
	'ActivityController',
	'BoundaryController',
);

$rest_namespace = null;
$rest_routes_by_controller = array();
foreach ( $controllers as $short ) {
	$fqcn = 'WickedEvolutions\\AbilitiesForAI\\Knowledge\\REST\\' . $short;
	$GLOBALS['__kl_routes'] = array();
	$instance = new $fqcn();
	$instance->register_routes();
	$routes = array();
	foreach ( $GLOBALS['__kl_routes'] as $r ) {
		$rest_namespace = $rest_namespace ?? $r['namespace'];
		$routes[]       = '/wp-json/' . $r['namespace'] . $r['route'];
	}
	$rest_routes_by_controller[] = array( 'controller' => $short, 'routes' => $routes );
}

$doc = array(
	'tables'         => array( 'list' => $tables ),
	'rest_namespace' => $rest_namespace,
	'rest_routes'    => $rest_routes_by_controller,
);

echo json_encode( $doc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . "\n";
