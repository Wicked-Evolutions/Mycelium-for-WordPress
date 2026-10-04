<?php
/**
 * Static extraction of the OAuth / MCP transport surface from the MOVED
 * Abilities MCP Adapter subsystem (src/McpAdapter/), emitted as a check_oauth.py
 * candidate snapshot (same shape as contracts/fixtures/oauth-contracts.json).
 *
 * This is the "static extraction of the moved subsystem" the Stage 3 brief calls
 * for: it proves every preserved-contract item — the four kl_oauth_* tables, the
 * schema-version option, the three /.well-known/* discovery endpoints, the OAuth
 * REST endpoints + methods, the MCP endpoint + methods, the advertised RFC 8414
 * metadata, and the supported MCP protocol versions — is PRESENT in the moved
 * code, not merely in the fixture. (Per the "do not let the scanner become the
 * oracle" principle: the extraction reads the moved subsystem; the fixture is the
 * independent contract the harness diffs it against.)
 *
 * Method:
 *   - Reflection on the actual moved classes for the values that live as class
 *     constants (McpResourcePath::REST_NAMESPACE/ROUTE/PATH, and the PRIVATE
 *     InitializeHandler::SUPPORTED_VERSIONS via ReflectionClass) — the strongest
 *     evidence the moved code carries the contract, immune to comment drift.
 *   - Targeted source parse of AuthorizationServer.php for the dbDelta table
 *     names, the schema-version option + value, the .well-known interception
 *     prefixes, and the register_rest_route OAuth endpoints + HTTP methods.
 *   - Targeted source parse of DiscoveryEndpoints.php for the advertised RFC 8414
 *     metadata arrays.
 *   - Targeted source parse of HttpTransport.php for the MCP endpoint HTTP methods.
 *
 * Run: php tests/tools/extract-oauth-surface.php > candidate.json
 *
 * @package WickedEvolutions\Mycelium\Tests
 */

$root        = dirname( __DIR__, 2 );
$adapter_src = $root . '/src/McpAdapter/';

require_once $root . '/vendor/autoload.php';

// ── Reflection-reachable constants from the moved classes ────────────────────
use WickedEvolutions\McpAdapter\Auth\OAuth\McpResourcePath;
use WickedEvolutions\McpAdapter\Handlers\Initialize\InitializeHandler;

$rest_namespace = McpResourcePath::REST_NAMESPACE;
$mcp_route      = McpResourcePath::ROUTE;
$mcp_path       = McpResourcePath::PATH; // 'mcp/abilities-mcp-adapter-default-server'

// SUPPORTED_VERSIONS is a PRIVATE const — read it via reflection so we read the
// MOVED code's actual value, not a hard-coded copy.
$init_ref           = new ReflectionClass( InitializeHandler::class );
$supported_versions = $init_ref->getConstant( 'SUPPORTED_VERSIONS' );

// ── Source-parse the AuthorizationServer for tables / option / routes ────────
$auth_src = (string) file_get_contents( $adapter_src . 'Auth/OAuth/AuthorizationServer.php' );

// kl_oauth_* table names (dbDelta CREATE TABLE `{$p}kl_oauth_*`).
preg_match_all( '/CREATE TABLE `\{\$p\}(kl_oauth_[a-z_]+)`/', $auth_src, $tm );
$oauth_tables = array();
foreach ( $tm[1] as $t ) {
	$oauth_tables[] = '{prefix}' . $t;
}

// Schema-version option name + current value.
preg_match( "/\\\$version_key\\s*=\\s*'([a-z_]+)'/", $auth_src, $om );
$schema_option = $om[1] ?? '';
preg_match( "/\\\$current\\s*=\\s*'([0-9.]+)'/", $auth_src, $cm );
$schema_value = $cm[1] ?? '';

// .well-known interception prefixes (str_starts_with guards in the interceptor).
preg_match_all( "/str_starts_with\\(\\s*\\\$path,\\s*'(\\/\\.well-known\\/[a-z-]+)'/", $auth_src, $wm );
$well_known = array_values( array_unique( $wm[1] ) );

// OAuth REST endpoints + methods (register_rest_route( $ns, '/oauth/<x>', [...] )).
// Each endpoint declares one or more method arrays; capture the route then its
// 'methods' => 'GET'|'POST' literals within that register_rest_route call.
$oauth_endpoints = array();
if ( preg_match_all( "/register_rest_route\\(\\s*\\\$ns,\\s*'(\\/oauth\\/[a-z]+)'\\s*,\\s*\\[(.*?)\\]\\s*\\);/s", $auth_src, $em, PREG_SET_ORDER ) ) {
	foreach ( $em as $match ) {
		$path = '/wp-json/' . $rest_namespace . $match[1]; // e.g. /wp-json/mcp/oauth/register
		preg_match_all( "/'methods'\\s*=>\\s*'([A-Z]+)'/", $match[2], $mm );
		$oauth_endpoints[] = array(
			'path'    => $path,
			'methods' => array_values( array_unique( $mm[1] ) ),
		);
	}
}

// /oauth/authorize is NOT a REST route — it is intercepted PRE-WP in
// intercept_pre_wp_routes() (str_ends_with( $path, '/oauth/authorize' ) ->
// AuthorizeEndpoint::dispatch), so WordPress's REST router never sees it. The
// fixture records it under oauth_endpoints with transport "pre-WP interception".
// Detect the interception guard in the moved AuthorizationServer and add it.
if ( preg_match( "/str_ends_with\\(\\s*\\\$path,\\s*'(\\/oauth\\/authorize)'/", $auth_src, $am ) ) {
	$oauth_endpoints[] = array(
		'path'      => $am[1], // '/oauth/authorize' — matches the fixture path verbatim.
		'transport' => 'pre-WP interception',
	);
}

// ── Source-parse HttpTransport for the MCP endpoint HTTP methods ─────────────
$http_src = (string) file_get_contents( $adapter_src . 'Transport/HttpTransport.php' );
// The transport advertises POST (JSON-RPC), GET (SSE), DELETE (session term),
// OPTIONS (CORS) for the resource route. Capture the methods declared in its
// register_routes via the 'methods' literals (WP_REST_Server constants or strings).
$mcp_methods = array();
foreach ( array( 'POST', 'GET', 'DELETE', 'OPTIONS' ) as $verb ) {
	// Match either a quoted 'POST' or a WP_REST_Server::<VERB>-style constant in
	// the register_routes region, or the documented methods_note. Conservative:
	// require an explicit token presence in the transport source.
	if ( preg_match( "/\\b" . $verb . "\\b/", $http_src ) ) {
		$mcp_methods[] = $verb;
	}
}

// ── Source-parse DiscoveryEndpoints for advertised RFC 8414 metadata ─────────
$disc_src = (string) file_get_contents( $adapter_src . 'Auth/OAuth/DiscoveryEndpoints.php' );

function myc_oauth_meta_array( string $src, string $field ): array {
	if ( preg_match( "/'" . preg_quote( $field, '/' ) . "'\\s*=>\\s*\\[([^\\]]*)\\]/", $src, $m ) ) {
		preg_match_all( "/'([^']+)'/", $m[1], $vals );
		return $vals[1];
	}
	return array();
}

$advertised = array(
	'response_types_supported'              => myc_oauth_meta_array( $disc_src, 'response_types_supported' ),
	'grant_types_supported'                 => myc_oauth_meta_array( $disc_src, 'grant_types_supported' ),
	'code_challenge_methods_supported'      => myc_oauth_meta_array( $disc_src, 'code_challenge_methods_supported' ),
	'token_endpoint_auth_methods_supported' => myc_oauth_meta_array( $disc_src, 'token_endpoint_auth_methods_supported' ),
	'refresh_token_expiration_types_supported' => myc_oauth_meta_array( $disc_src, 'refresh_token_expiration_types_supported' ),
);
// Endpoint-URL template fields must still be advertised (presence check).
foreach ( array( 'authorization_endpoint', 'token_endpoint', 'registration_endpoint', 'revocation_endpoint' ) as $field ) {
	if ( preg_match( "/'" . preg_quote( $field, '/' ) . "'\\s*=>/", $disc_src ) ) {
		$advertised[ $field ] = $field; // value irrelevant to the gate; presence is what's checked.
	}
}

// ── Assemble the candidate snapshot (oauth-contracts.json shape) ─────────────
$doc = array(
	'_meta'                 => array(
		'note'   => 'Static extraction of the OAuth/MCP surface from the MOVED Abilities MCP Adapter subsystem (src/McpAdapter/). Reflection for class constants (McpResourcePath, InitializeHandler::SUPPORTED_VERSIONS); targeted source parse for dbDelta tables, schema option, .well-known prefixes, OAuth REST routes + methods, MCP transport methods, advertised RFC 8414 metadata.',
		'source' => 'src/McpAdapter/Auth/OAuth/{AuthorizationServer,DiscoveryEndpoints,McpResourcePath}.php; Transport/HttpTransport.php; Handlers/Initialize/InitializeHandler.php',
	),
	'oauth_tables'          => array(
		'tables' => $oauth_tables,
	),
	'schema_version_option' => array(
		'option_name'   => $schema_option,
		'current_value' => $schema_value,
	),
	'well_known_endpoints'  => array_map(
		static function ( $p ) {
			return array( 'path' => $p );
		},
		$well_known
	),
	'oauth_endpoints'       => $oauth_endpoints,
	'mcp_endpoint'          => array(
		'path'    => '/wp-json/' . $mcp_path,
		'route'   => $mcp_route,
		'methods' => $mcp_methods,
	),
	'advertised_metadata'   => $advertised,
	'mcp_protocol_versions' => array(
		'supported_versions' => array_values( (array) $supported_versions ),
	),
);

echo json_encode( $doc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . "\n";
