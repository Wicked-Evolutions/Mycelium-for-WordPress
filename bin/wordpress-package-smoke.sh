#!/usr/bin/env bash
set -euo pipefail

ZIP="${1:-}"
if [[ -z "${ZIP}" || ! -f "${ZIP}" ]]; then
	echo "Usage: $0 /path/to/mycelium.zip" >&2
	exit 1
fi

ZIP="$(cd "$(dirname "${ZIP}")" && pwd)/$(basename "${ZIP}")"
REPO="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
WORK="$(mktemp -d "${TMPDIR:-/tmp}/mycelium-wp-smoke.XXXXXX")"
PROJECT="mycelium-smoke-$(basename "${WORK}" | tr '[:upper:].' '[:lower:]-')"

cleanup() {
	docker compose --project-name "${PROJECT}" --file "${WORK}/compose.yml" down --volumes --remove-orphans >/dev/null 2>&1 || true
	rm -rf "${WORK}"
}
trap cleanup EXIT

cat > "${WORK}/compose.yml" <<EOF
services:
  db:
    image: mariadb:11.4@sha256:a794d9eb009e20de605858a11f32f63b4075cbd197c650436f0e3b457e4caed7
    environment:
      MARIADB_DATABASE: wordpress
      MARIADB_USER: wordpress
      MARIADB_PASSWORD: wordpress
      MARIADB_ROOT_PASSWORD: root
    healthcheck:
      test: ["CMD", "healthcheck.sh", "--connect", "--innodb_initialized"]
      interval: 2s
      timeout: 5s
      retries: 30
  cli:
    image: wordpress:cli-2.12.0-php8.2@sha256:b93ed9324c515901534955dfb528b7e1de158827815d7bb699d774b6bb6df8aa
    user: "0:0"
    environment:
      WP_CLI_PHP_ARGS: "-d memory_limit=512M"
    depends_on:
      db:
        condition: service_healthy
    volumes:
      - wordpress:/var/www/html
      - "${ZIP}:/artifact/mycelium.zip:ro"
      - "${REPO}/tests/Integration/AbilityBehavior:/harness/ability-behavior:ro"
  web:
    image: wordpress:6.9.4-php8.2-apache@sha256:29a3af5db27d8c1716367575280bbf449cd231ced707daf8ce411895c042ed76
    environment:
      WORDPRESS_DB_HOST: db
      WORDPRESS_DB_NAME: wordpress
      WORDPRESS_DB_USER: wordpress
      WORDPRESS_DB_PASSWORD: wordpress
    depends_on:
      db:
        condition: service_healthy
    volumes:
      - wordpress:/var/www/html
    networks:
      default:
        aliases:
          - mycelium.test
    healthcheck:
      test: ["CMD-SHELL", "php -r 'exit(@fsockopen(\"127.0.0.1\", 80) ? 0 : 1);'"]
      interval: 2s
      timeout: 5s
      retries: 30
volumes:
  wordpress:
EOF

dc() {
	docker compose --project-name "${PROJECT}" --file "${WORK}/compose.yml" "$@"
}

wp_cli() {
	dc run --rm cli php -d memory_limit=512M /usr/local/bin/wp "$@"
}

dc up --detach db
wp_cli core download --allow-root --version=6.9.4 --force
wp_cli config create --allow-root \
	--dbname=wordpress --dbuser=wordpress --dbpass=wordpress --dbhost=db --skip-check
wp_cli core install --allow-root \
	--url=http://mycelium.test --title=Mycelium --admin_user=admin \
	--admin_password=test-password --admin_email=admin@example.test --skip-email
wp_cli config set WP_ENVIRONMENT_TYPE local --allow-root
wp_cli plugin install /artifact/mycelium.zip --allow-root --activate
wp_cli rewrite structure '/%postname%/' --allow-root
# WP-CLI cannot write .htaccess from the separate CLI image, so install the
# standard single-site rules explicitly in the shared test volume.
# shellcheck disable=SC2016
wp_cli eval --allow-root '
$rules = "<IfModule mod_rewrite.c>\nRewriteEngine On\nRewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]\nRewriteBase /\nRewriteRule ^index\\.php$ - [L]\nRewriteCond %{REQUEST_FILENAME} !-f\nRewriteCond %{REQUEST_FILENAME} !-d\nRewriteRule . /index.php [L]\n</IfModule>\n";
if ( false === file_put_contents( ABSPATH . ".htaccess", $rules ) ) {
	WP_CLI::error( "Could not create Apache rewrite rules." );
}
'

# PHP variables must reach wp eval literally.
# shellcheck disable=SC2016
wp_cli eval --allow-root '
$abilities = wp_get_abilities();
$native = array_values( array_filter( array_keys( $abilities ), static fn( $name ) => str_starts_with( $name, "mycelium/" ) ) );
if ( 38 !== count( $native ) ) {
	WP_CLI::error( "Expected 38 Mycelium abilities, found " . count( $native ) . ": " . implode( ", ", $native ) );
}
foreach ( $native as $name ) {
	if ( ! preg_match( "/^[a-z0-9-]+\/[a-z0-9-]+$/", $name ) ) {
		WP_CLI::error( "Invalid WordPress ability name: {$name}" );
	}
}
WP_CLI::success( "Registered 38 valid Mycelium abilities." );
'

# PHP variables must reach wp eval literally.
# shellcheck disable=SC2016
wp_cli eval --allow-root '
global $wpdb;
$required = array( "kl_documents", "kl_sessions", "kl_observations", "kl_meta", "kl_revisions", "kl_tags", "kl_activity", "kl_boundary", "kl_taggables" );
$assert_innodb = static function ( $table ) use ( $wpdb ) {
	$engine = $wpdb->get_var(
		$wpdb->prepare(
			"SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s",
			$table
		)
	);
	if ( "INNODB" !== strtoupper( (string) $engine ) ) {
		WP_CLI::error( "Knowledge table {$table} uses unexpected engine: " . ( $engine ?: "missing" ) );
	}
};
foreach ( $required as $suffix ) {
	$table = $wpdb->prefix . $suffix;
	if ( $wpdb->get_var( $wpdb->prepare( "SHOW TABLES LIKE %s", $table ) ) !== $table ) {
		WP_CLI::error( "Missing Knowledge table: {$table}" );
	}
	$assert_innodb( $table );
}
$index = $wpdb->get_results( "SHOW INDEX FROM `{$wpdb->prefix}kl_documents` WHERE Key_name = \"idx_fulltext\"" );
if ( empty( $index ) ) {
	WP_CLI::error( "Missing kl_documents FULLTEXT index." );
}
if ( "0.8.0" !== get_option( "kl_schema_version" ) ) {
	WP_CLI::error( "Unexpected Knowledge schema version: " . get_option( "kl_schema_version", "missing" ) );
}

// Reproduce a damaged 0.7.0 installation and require the packaged migration
// to repair it against real MariaDB, not only unit-test doubles.
$wpdb->query( "ALTER TABLE `{$wpdb->prefix}kl_documents` DROP INDEX idx_fulltext" );
$wpdb->query( "ALTER TABLE `{$wpdb->prefix}kl_revisions` DROP INDEX idx_document_version_unique" );
$myisam_table = $wpdb->prefix . "kl_sessions";
if ( false === $wpdb->query( "ALTER TABLE `{$myisam_table}` ENGINE=MyISAM" ) ) {
	WP_CLI::error( "Could not prepare MyISAM Knowledge repair scenario: {$wpdb->last_error}" );
}
$damaged_engine = $wpdb->get_var(
	$wpdb->prepare(
		"SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s",
		$myisam_table
	)
);
if ( "MYISAM" !== strtoupper( (string) $damaged_engine ) ) {
	WP_CLI::error( "Knowledge repair scenario did not switch {$myisam_table} to MyISAM." );
}
$wpdb->query( "DROP TABLE `{$wpdb->prefix}kl_boundary`" );
update_option( "kl_schema_version", "0.7.0", true );
delete_option( "kl_schema_health" );
if ( ! \WickedEvolutions\AbilitiesForAI\Knowledge\Schema::maybe_migrate() ) {
	WP_CLI::error( "Knowledge 0.7.0 repair migration failed." );
}
$repaired_index = $wpdb->get_results( "SHOW INDEX FROM `{$wpdb->prefix}kl_documents` WHERE Key_name = \"idx_fulltext\"" );
$revision_index = $wpdb->get_results( "SHOW INDEX FROM `{$wpdb->prefix}kl_revisions` WHERE Key_name = \"idx_document_version_unique\"" );
$boundary_table = $wpdb->prefix . "kl_boundary";
if ( "0.8.0" !== get_option( "kl_schema_version" )
	|| empty( $repaired_index )
	|| empty( $revision_index )
	|| $wpdb->get_var( $wpdb->prepare( "SHOW TABLES LIKE %s", $boundary_table ) ) !== $boundary_table
) {
	WP_CLI::error( "Knowledge 0.7.0 repair did not restore all 0.8.0 schema components." );
}
foreach ( $required as $suffix ) {
	$assert_innodb( $wpdb->prefix . $suffix );
}
WP_CLI::success( "Knowledge 0.7.0 table, index, and engine repair verified." );
'

# Exercise the adapter, OAuth schema, tool projection, and advisory-lock-backed
# session store inside the packaged plugin before testing the HTTP boundary.
# shellcheck disable=SC2016
wp_cli eval --allow-root '
global $wpdb;
foreach ( array( "kl_oauth_clients", "kl_oauth_codes", "kl_oauth_tokens", "kl_oauth_refresh_tokens" ) as $suffix ) {
	$table = $wpdb->prefix . $suffix;
	if ( $wpdb->get_var( $wpdb->prepare( "SHOW TABLES LIKE %s", $table ) ) !== $table ) {
		WP_CLI::error( "Missing OAuth table: {$table}" );
	}
}
if ( "1.3.0" !== get_option( "abilities_oauth_db_version" ) ) {
	WP_CLI::error( "Unexpected OAuth schema version." );
}
foreach ( array(
	"kl_oauth_codes" => array( "authorization_expires_at" ),
	"kl_oauth_tokens" => array( "authorization_expires_at" ),
	"kl_oauth_refresh_tokens" => array( "authorization_expires_at", "last_successful_renewal_at" ),
) as $suffix => $columns ) {
	$table = $wpdb->prefix . $suffix;
	foreach ( $columns as $column ) {
		if ( ! $wpdb->get_var( $wpdb->prepare( "SHOW COLUMNS FROM `{$table}` LIKE %s", $column ) ) ) {
			WP_CLI::error( "Missing OAuth renewal schema column: {$table}.{$column}" );
		}
	}
}

$adapter = \WickedEvolutions\McpAdapter\Core\McpAdapter::instance();
$server  = $adapter->get_server( "abilities-mcp-adapter-default-server" );
if ( ! $server ) {
	WP_CLI::error( "Default MCP server was not created." );
}
$tools = $server->get_tools();
$expected_tools = array();
foreach ( wp_get_abilities() as $name => $ability ) {
	if ( ! $ability instanceof WP_Ability ) {
		continue;
	}
	$meta         = $ability->get_meta();
	$show_in_rest = method_exists( $ability, "get_show_in_rest" ) ? $ability->get_show_in_rest() : null;
	$is_public    = null !== $show_in_rest ? (bool) $show_in_rest : (bool) ( $meta["mcp"]["public"] ?? false );
	if ( $is_public && "tool" === ( $meta["mcp"]["type"] ?? "tool" ) ) {
		$expected_tools[] = str_replace( "/", "-", (string) $name );
	}
}
$actual_tools = array_keys( $tools );
sort( $expected_tools );
sort( $actual_tools );
if ( $expected_tools !== $actual_tools ) {
	$missing = array_values( array_diff( $expected_tools, $actual_tools ) );
	$extra   = array_values( array_diff( $actual_tools, $expected_tools ) );
	WP_CLI::error( "MCP tool projection mismatch; missing=" . implode( ",", $missing ) . " extra=" . implode( ",", $extra ) );
}
if ( ! isset( $tools["mcp-adapter-execute-ability"] ) ) {
	WP_CLI::error( "MCP execute-ability tool is missing." );
}

$session = \WickedEvolutions\McpAdapter\Transport\Infrastructure\SessionManager::create_session(
	1,
	array( "clientInfo" => array( "name" => "package-smoke" ) )
);
if ( ! is_array( $session )
	|| empty( $session["session_id"] )
	|| empty( $session["session_token"] )
	|| ! \WickedEvolutions\McpAdapter\Transport\Infrastructure\SessionManager::verify_session_token( 1, $session["session_id"], $session["session_token"] )
) {
	WP_CLI::error( "MCP session creation or token verification failed." );
}
\WickedEvolutions\McpAdapter\Transport\Infrastructure\SessionManager::delete_session( 1, $session["session_id"] );
WP_CLI::success( "OAuth storage, MCP tools, and session persistence verified." );
'

dc up --detach --wait web

# Make authenticated JSON-RPC requests through Apache and WordPress REST. This
# catches route boot order, request parsing, session headers, and tool exposure
# failures that an in-process class test cannot see.
# shellcheck disable=SC2016
wp_cli eval --allow-root '
$created = WP_Application_Passwords::create_new_application_password(
	1,
	array( "name" => "Mycelium package smoke " . wp_generate_uuid4() )
);
if ( is_wp_error( $created ) ) {
	WP_CLI::error( "Could not create application password: " . $created->get_error_message() );
}

$url     = "http://mycelium.test/?rest_route=/mcp/abilities-mcp-adapter-default-server";
$headers = array(
	"Authorization" => "Basic " . base64_encode( "admin:" . $created[0] ),
	"Content-Type"  => "application/json",
	"Accept"        => "application/json, text/event-stream",
);
$initialize = wp_remote_post(
	$url,
	array(
		"timeout" => 20,
		"headers" => $headers,
		"body"    => wp_json_encode(
			array(
				"jsonrpc" => "2.0",
				"id"      => "smoke-init",
				"method"  => "initialize",
				"params"  => array(
					"protocolVersion" => "2025-11-25",
					"capabilities"    => new stdClass(),
					"clientInfo"      => array( "name" => "package-smoke", "version" => "1.0" ),
				),
			)
		),
	)
);
if ( is_wp_error( $initialize ) ) {
	WP_CLI::error( "MCP initialize HTTP request failed: " . $initialize->get_error_message() );
}
$body          = json_decode( wp_remote_retrieve_body( $initialize ), true );
$session_id    = wp_remote_retrieve_header( $initialize, "mcp-session-id" );
$session_token = wp_remote_retrieve_header( $initialize, "mcp-session-token" );
if ( 200 !== wp_remote_retrieve_response_code( $initialize )
	|| "smoke-init" !== ( $body["id"] ?? null )
	|| "2025-11-25" !== ( $body["result"]["protocolVersion"] ?? null )
	|| ! is_string( $session_id ) || "" === $session_id
	|| ! is_string( $session_token ) || "" === $session_token
) {
	WP_CLI::error( "MCP initialize returned an invalid response: " . wp_json_encode( $body ) );
}

$headers["Mcp-Session-Id"]    = $session_id;
$headers["Mcp-Session-Token"] = $session_token;
$list = wp_remote_post(
	$url,
	array(
		"timeout" => 20,
		"headers" => $headers,
		"body"    => wp_json_encode( array( "jsonrpc" => "2.0", "id" => 2, "method" => "tools/list", "params" => new stdClass() ) ),
	)
);
$listed = json_decode( wp_remote_retrieve_body( $list ), true );
$tools  = $listed["result"]["tools"] ?? null;
if ( 200 !== wp_remote_retrieve_response_code( $list ) || ! is_array( $tools ) || count( $tools ) < 200 ) {
	WP_CLI::error( "MCP tools/list HTTP request failed: " . wp_json_encode( $listed ) );
}
$names = array_column( $tools, "name" );
if ( count( $names ) !== count( array_unique( $names ) ) || ! in_array( "mcp-adapter-execute-ability", $names, true ) ) {
	WP_CLI::error( "MCP tools/list returned duplicates or omitted execute-ability." );
}

$discovery = wp_remote_get( "http://mycelium.test/.well-known/oauth-authorization-server", array( "timeout" => 20 ) );
$metadata  = json_decode( wp_remote_retrieve_body( $discovery ), true );
if ( 200 !== wp_remote_retrieve_response_code( $discovery ) || empty( $metadata["token_endpoint"] ) || empty( $metadata["registration_endpoint"] ) ) {
	WP_CLI::error( "OAuth discovery HTTP request failed: " . wp_json_encode( $metadata ) );
}
WP_CLI::success( "Authenticated MCP JSON-RPC and OAuth discovery HTTP smoke passed." );
'

# Exercise the public-client OAuth lifecycle over HTTP. Browser consent is the
# only seam: WP-CLI stores a PKCE-bound code exactly as the consent handler does,
# while registration, exchange, MCP access, rotation, and revocation all cross
# Apache and the packaged plugin endpoints. Plaintext credentials remain inside
# this PHP process and are never included in diagnostics.
# shellcheck disable=SC2016
wp_cli eval --allow-root '
$authorization_metadata_url = "http://mycelium.test/.well-known/oauth-authorization-server";
$metadata_response          = wp_remote_get( $authorization_metadata_url, array( "timeout" => 20 ) );
$metadata_status            = wp_remote_retrieve_response_code( $metadata_response );
$metadata                   = json_decode( wp_remote_retrieve_body( $metadata_response ), true );

if ( is_wp_error( $metadata_response ) || 200 !== $metadata_status || ! is_array( $metadata ) ) {
	WP_CLI::error( "OAuth metadata request failed before lifecycle smoke (status {$metadata_status})." );
}
foreach ( array( "registration_endpoint", "token_endpoint", "revocation_endpoint" ) as $endpoint_key ) {
	if ( empty( $metadata[ $endpoint_key ] ) || ! is_string( $metadata[ $endpoint_key ] ) ) {
		WP_CLI::error( "OAuth metadata omitted {$endpoint_key}." );
	}
}

$redirect_uri = "http://127.0.0.1:49152/oauth/callback";
$scope        = "abilities:read";
$registration = wp_remote_post(
	$metadata["registration_endpoint"],
	array(
		"timeout" => 20,
		"headers" => array( "Content-Type" => "application/json" ),
		"body"    => wp_json_encode(
			array(
				"client_name"      => "Mycelium package OAuth smoke",
				"redirect_uris"    => array( $redirect_uri ),
				"grant_types"      => array( "authorization_code", "refresh_token" ),
				"response_types"   => array( "code" ),
				"token_endpoint_auth_method" => "none",
				"scope"            => $scope,
			)
		),
	)
);
$registration_status = wp_remote_retrieve_response_code( $registration );
$registration_body   = json_decode( wp_remote_retrieve_body( $registration ), true );
if ( is_wp_error( $registration )
	|| 201 !== $registration_status
	|| ! is_array( $registration_body )
	|| empty( $registration_body["client_id"] )
	|| "none" !== ( $registration_body["token_endpoint_auth_method"] ?? null )
	|| $scope !== ( $registration_body["scope"] ?? null )
) {
	WP_CLI::error( "Dynamic client registration failed contract checks (status {$registration_status})." );
}
$client_id = (string) $registration_body["client_id"];
if ( ! \WickedEvolutions\McpAdapter\Auth\OAuth\ClientRegistry::find( $client_id ) ) {
	WP_CLI::error( "Dynamically registered OAuth client was not persisted." );
}

// Controlled consent seam: issue a one-time code for the admin user with the
// same PKCE, redirect, expanded scope, and resource bindings as /oauth/authorize.
$code_verifier = rtrim( strtr( base64_encode( random_bytes( 48 ) ), "+/", "-_" ), "=" );
$code_challenge = \WickedEvolutions\McpAdapter\Auth\OAuth\AuthorizationCodeStore::compute_challenge( $code_verifier );
$authorization_code = bin2hex( random_bytes( 32 ) );
$resource = rest_url( \WickedEvolutions\McpAdapter\Auth\OAuth\McpResourcePath::PATH );
$granted_scope = implode(
	" ",
	\WickedEvolutions\McpAdapter\Auth\OAuth\ScopeRegistry::expand( array( $scope ) )
);
if ( ! \WickedEvolutions\McpAdapter\Auth\OAuth\AuthorizationCodeStore::store(
	hash( "sha256", $authorization_code ),
	$client_id,
	1,
	$redirect_uri,
	$granted_scope,
	$resource,
	$code_challenge
) ) {
	WP_CLI::error( "Controlled consent seam could not persist an authorization code." );
}

$exchange = wp_remote_post(
	$metadata["token_endpoint"],
	array(
		"timeout" => 20,
		"body"    => array(
			"grant_type"    => "authorization_code",
			"code"          => $authorization_code,
			"client_id"     => $client_id,
			"redirect_uri"  => $redirect_uri,
			"code_verifier" => $code_verifier,
		),
	)
);
$exchange_status = wp_remote_retrieve_response_code( $exchange );
$token_pair      = json_decode( wp_remote_retrieve_body( $exchange ), true );
if ( is_wp_error( $exchange )
	|| 200 !== $exchange_status
	|| ! is_array( $token_pair )
	|| empty( $token_pair["access_token"] )
	|| empty( $token_pair["refresh_token"] )
	|| "Bearer" !== ( $token_pair["token_type"] ?? null )
	|| $granted_scope !== ( $token_pair["scope"] ?? null )
) {
	WP_CLI::error( "Authorization-code exchange failed contract checks (status {$exchange_status})." );
}

$mcp_initialize = static function ( string $access_token, string $request_id ) use ( $resource ) {
	return wp_remote_post(
		$resource,
		array(
			"timeout" => 20,
			"headers" => array(
				"Authorization" => "Bearer " . $access_token,
				"Content-Type"  => "application/json",
				"Accept"        => "application/json, text/event-stream",
			),
			"body" => wp_json_encode(
				array(
					"jsonrpc" => "2.0",
					"id"      => $request_id,
					"method"  => "initialize",
					"params"  => array(
						"protocolVersion" => "2025-11-25",
						"capabilities"    => new stdClass(),
						"clientInfo"      => array( "name" => "package-oauth-smoke", "version" => "1.0" ),
					),
				)
			),
		)
	);
};

$initialize = $mcp_initialize( (string) $token_pair["access_token"], "oauth-init" );
$initialize_status = wp_remote_retrieve_response_code( $initialize );
$initialize_body   = json_decode( wp_remote_retrieve_body( $initialize ), true );
$session_id        = wp_remote_retrieve_header( $initialize, "mcp-session-id" );
$session_token     = wp_remote_retrieve_header( $initialize, "mcp-session-token" );
if ( is_wp_error( $initialize )
	|| 200 !== $initialize_status
	|| "oauth-init" !== ( $initialize_body["id"] ?? null )
	|| ! is_string( $session_id ) || "" === $session_id
	|| ! is_string( $session_token ) || "" === $session_token
) {
	WP_CLI::error( "Bearer-authenticated MCP initialize failed (status {$initialize_status})." );
}

$list = wp_remote_post(
	$resource,
	array(
		"timeout" => 20,
		"headers" => array(
			"Authorization"     => "Bearer " . $token_pair["access_token"],
			"Content-Type"      => "application/json",
			"Accept"            => "application/json, text/event-stream",
			"Mcp-Session-Id"    => $session_id,
			"Mcp-Session-Token" => $session_token,
		),
		"body" => wp_json_encode( array( "jsonrpc" => "2.0", "id" => "oauth-tools", "method" => "tools/list", "params" => new stdClass() ) ),
	)
);
$list_status = wp_remote_retrieve_response_code( $list );
$list_body   = json_decode( wp_remote_retrieve_body( $list ), true );
if ( is_wp_error( $list )
	|| 200 !== $list_status
	|| ! is_array( $list_body["result"]["tools"] ?? null )
	|| ! in_array( "mcp-adapter-execute-ability", array_column( $list_body["result"]["tools"], "name" ), true )
) {
	WP_CLI::error( "Bearer-authenticated MCP tools/list failed (status {$list_status})." );
}

$rotation = wp_remote_post(
	$metadata["token_endpoint"],
	array(
		"timeout" => 20,
		"body"    => array(
			"grant_type"    => "refresh_token",
			"refresh_token" => $token_pair["refresh_token"],
			"client_id"     => $client_id,
		),
	)
);
$rotation_status = wp_remote_retrieve_response_code( $rotation );
$rotated_pair    = json_decode( wp_remote_retrieve_body( $rotation ), true );
if ( is_wp_error( $rotation )
	|| 200 !== $rotation_status
	|| ! is_array( $rotated_pair )
	|| empty( $rotated_pair["access_token"] )
	|| empty( $rotated_pair["refresh_token"] )
	|| hash_equals( (string) $token_pair["access_token"], (string) $rotated_pair["access_token"] )
	|| hash_equals( (string) $token_pair["refresh_token"], (string) $rotated_pair["refresh_token"] )
) {
	WP_CLI::error( "Refresh-token rotation failed contract checks (status {$rotation_status})." );
}

$rotated_initialize = $mcp_initialize( (string) $rotated_pair["access_token"], "oauth-rotated-init" );
$rotated_initialize_status = wp_remote_retrieve_response_code( $rotated_initialize );
$rotated_initialize_body   = json_decode( wp_remote_retrieve_body( $rotated_initialize ), true );
if ( is_wp_error( $rotated_initialize )
	|| 200 !== $rotated_initialize_status
	|| "oauth-rotated-init" !== ( $rotated_initialize_body["id"] ?? null )
) {
	WP_CLI::error( "Rotated bearer token could not access MCP (status {$rotated_initialize_status})." );
}

$revocation = wp_remote_post(
	$metadata["revocation_endpoint"],
	array(
		"timeout" => 20,
		"body"    => array(
			"token"           => $rotated_pair["refresh_token"],
			"token_type_hint" => "refresh_token",
			"client_id"       => $client_id,
		),
	)
);
$revocation_status = wp_remote_retrieve_response_code( $revocation );
if ( is_wp_error( $revocation ) || 200 !== $revocation_status ) {
	WP_CLI::error( "OAuth token revocation failed (status {$revocation_status})." );
}

$rejected = $mcp_initialize( (string) $rotated_pair["access_token"], "oauth-revoked-init" );
$rejected_status    = wp_remote_retrieve_response_code( $rejected );
$authenticate       = wp_remote_retrieve_header( $rejected, "www-authenticate" );
if ( is_wp_error( $rejected )
	|| 401 !== $rejected_status
	|| ! is_string( $authenticate )
	|| ! str_contains( $authenticate, "error=\"invalid_token\"" )
) {
	WP_CLI::error( "Revoked bearer token was not rejected with invalid_token (status {$rejected_status})." );
}

WP_CLI::success( "OAuth DCR, PKCE code exchange, bearer MCP, refresh rotation, revocation, and rejection verified." );
'

wp_cli plugin is-active mycelium --allow-root
wp_cli eval-file /harness/ability-behavior/core-effects.php --allow-root
echo "WordPress 6.9.4 package activation and MCP/OAuth HTTP smoke passed."
