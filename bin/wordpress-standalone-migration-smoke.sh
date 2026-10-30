#!/usr/bin/env bash
set -euo pipefail

# Verify the documented standalone-to-Mycelium switch in an isolated WordPress
# and MariaDB installation. This test deliberately keeps the initial OAuth
# grant's plaintext only in a mode-0600 temporary file, removes it in cleanup,
# and never prints it. It is a release gate, not a development-site helper.

CANDIDATE_ZIP="${1:-}"
AFA_ZIP="${2:-}"
AFP_ZIP="${3:-}"
ADAPTER_ZIP="${4:-}"

if [[ -z "${CANDIDATE_ZIP}" || -z "${AFA_ZIP}" || -z "${AFP_ZIP}" || -z "${ADAPTER_ZIP}" ]]; then
	echo "Usage: $0 /path/to/mycelium.zip /path/to/abilities-for-ai.zip /path/to/abilities-for-fluent-plugins.zip /path/to/abilities-mcp-adapter.zip" >&2
	exit 1
fi

for archive in "${CANDIDATE_ZIP}" "${AFA_ZIP}" "${AFP_ZIP}" "${ADAPTER_ZIP}"; do
	if [[ ! -f "${archive}" ]]; then
		echo "Missing archive: ${archive}" >&2
		exit 1
	fi
done

CANDIDATE_ZIP="$(cd "$(dirname "${CANDIDATE_ZIP}")" && pwd)/$(basename "${CANDIDATE_ZIP}")"
AFA_ZIP="$(cd "$(dirname "${AFA_ZIP}")" && pwd)/$(basename "${AFA_ZIP}")"
AFP_ZIP="$(cd "$(dirname "${AFP_ZIP}")" && pwd)/$(basename "${AFP_ZIP}")"
ADAPTER_ZIP="$(cd "$(dirname "${ADAPTER_ZIP}")" && pwd)/$(basename "${ADAPTER_ZIP}")"
LEGACY_RESOURCE_ROUTE="${LEGACY_RESOURCE_ROUTE:-abilities-mcp-adapter-default-server}"

# TABLES_ONLY deliberately exercises only non-OAuth schema/data continuity. It
# must never be combined with BASELINE_ONLY, whose purpose is a complete legacy
# OAuth/MCP baseline. These two scopes are mutually exclusive rather than a
# source of misleading "OAuth baseline passed" output.
if [[ "${TABLES_ONLY:-0}" == "1" && "${BASELINE_ONLY:-0}" == "1" ]]; then
	echo "TABLES_ONLY=1 cannot be combined with BASELINE_ONLY=1: the latter requires the OAuth/MCP baseline." >&2
	exit 1
fi

WORK="$(mktemp -d "${TMPDIR:-/tmp}/mycelium-standalone-migration.XXXXXX")"
PROJECT="mycelium-migration-$(basename "${WORK}" | tr '[:upper:].' '[:lower:]-')"
umask 077
SUCCESS_SUMMARY=""

cleanup() {
	local status=$?
	local cleanup_failed=0
	local resource_ids=""
	trap - EXIT HUP INT TERM
	if [[ "${status}" -ne 0 && "${MIGRATION_DEBUG_FAILURE:-0}" == "1" ]]; then
		echo "--- disposable web log after failure ---" >&2
		docker compose --project-name "${PROJECT}" --file "${WORK}/compose.yml" logs --no-color web >&2 || true
	fi
	if ! docker compose --project-name "${PROJECT}" --file "${WORK}/compose.yml" down --volumes --remove-orphans >/dev/null 2>&1; then
		echo "Cleanup failed: docker compose down did not complete for ${PROJECT}." >&2
		cleanup_failed=1
	fi
	for resource_type in container volume network; do
		case "${resource_type}" in
			container) resource_command=( docker ps --all --quiet --filter "label=com.docker.compose.project=${PROJECT}" ) ;;
			volume) resource_command=( docker volume ls --quiet --filter "label=com.docker.compose.project=${PROJECT}" ) ;;
			network) resource_command=( docker network ls --quiet --filter "label=com.docker.compose.project=${PROJECT}" ) ;;
		esac
		if ! resource_ids="$("${resource_command[@]}")"; then
			echo "Cleanup failed: could not inspect ${resource_type} resources for ${PROJECT}." >&2
			cleanup_failed=1
			continue
		fi
		if [[ -n "${resource_ids}" ]]; then
			echo "Cleanup failed: ${resource_type} resources remain for ${PROJECT}: ${resource_ids}" >&2
			cleanup_failed=1
		fi
	done
	# Credentials and database backups never survive either a successful or failed
	# run. A failed Docker teardown retains only a non-secret project identifier
	# so an operator can remove the named resources manually.
	rm -f "${WORK}/credential.json" "${WORK}/knowledge-state.json" "${WORK}/pre-switch.sql"
	if ! rm -rf "${WORK}"; then
		echo "Cleanup failed: could not remove disposable evidence directory." >&2
		cleanup_failed=1
	fi
	if [[ "${cleanup_failed}" -ne 0 ]]; then
		local identity_file="${WORK}.cleanup-failure.txt"
		printf 'Disposable Docker project requiring manual cleanup: %s\n' "${PROJECT}" > "${identity_file}" || true
		chmod 0600 "${identity_file}" 2>/dev/null || true
		echo "Only non-secret cleanup identity retained at ${identity_file}." >&2
		if [[ "${status}" -eq 0 ]]; then
			exit 1
		fi
		exit "${status}"
	fi
	if [[ "${status}" -eq 0 && -n "${SUCCESS_SUMMARY}" ]]; then
		echo "${SUCCESS_SUMMARY}"
	fi
	exit "${status}"
}
trap cleanup EXIT
trap 'exit 129' HUP
trap 'exit 130' INT
trap 'exit 143' TERM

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
      LEGACY_RESOURCE_ROUTE: "${LEGACY_RESOURCE_ROUTE}"
    depends_on:
      db:
        condition: service_healthy
    volumes:
      - wordpress:/var/www/html
      - "${CANDIDATE_ZIP}:/artifact/mycelium.zip:ro"
      - "${AFA_ZIP}:/artifact/abilities-for-ai.zip:ro"
      - "${AFP_ZIP}:/artifact/abilities-for-fluent-plugins.zip:ro"
      - "${ADAPTER_ZIP}:/artifact/abilities-mcp-adapter.zip:ro"
      - "${WORK}:/evidence"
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

# Keep response validation in one small, testable helper. HTTP 200 is not an
# MCP success: the response must be a matching JSON-RPC initialize result with
# the essential InitializeResult fields and no JSON-RPC error.
cat > "${WORK}/mcp-assertions.php" <<'PHP'
<?php
function mycelium_migration_initialize_error( $response, string|int $expected_id, string $phase ): ?string {
	if ( is_wp_error( $response ) ) {
		return $phase . ': HTTP request failed: ' . $response->get_error_message();
	}
	if ( 200 !== wp_remote_retrieve_response_code( $response ) ) {
		return $phase . ': expected HTTP 200.';
	}
	$decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );
	if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $decoded ) ) {
		return $phase . ': response was not a JSON object.';
	}
	if ( '2.0' !== ( $decoded['jsonrpc'] ?? null ) || $expected_id !== ( $decoded['id'] ?? null ) ) {
		return $phase . ': response did not match the JSON-RPC request.';
	}
	if ( isset( $decoded['error'] ) ) {
		return $phase . ': JSON-RPC returned an error.';
	}
	$result = $decoded['result'] ?? null;
	if ( ! is_array( $result ) || empty( $result['protocolVersion'] ) || ! is_array( $result['capabilities'] ?? null )
		|| ! is_array( $result['serverInfo'] ?? null ) || empty( $result['serverInfo']['name'] ) || empty( $result['serverInfo']['version'] ) ) {
		return $phase . ': response did not contain an InitializeResult.';
	}
	return null;
}
function mycelium_migration_assert_initialize( $response, string|int $expected_id, string $phase ): void {
	$error = mycelium_migration_initialize_error( $response, $expected_id, $phase );
	if ( null !== $error ) {
		WP_CLI::error( $error );
	}
}
function mycelium_migration_assertion_self_test(): void {
	$valid = array( 'response' => array( 'code' => 200 ), 'body' => wp_json_encode( array(
		'jsonrpc' => '2.0', 'id' => 101, 'result' => array( 'protocolVersion' => '2025-11-25', 'capabilities' => array(), 'serverInfo' => array( 'name' => 'test', 'version' => '1.0' ) ),
	) ) );
	if ( null !== mycelium_migration_initialize_error( $valid, 101, 'valid numeric self-test' ) ) {
		WP_CLI::error( 'MCP response validator rejected a valid numeric InitializeResult.' );
	}
	$mismatched_integer = array( 'response' => array( 'code' => 200 ), 'body' => wp_json_encode( array(
		'jsonrpc' => '2.0', 'id' => 102, 'result' => array( 'protocolVersion' => '2025-11-25', 'capabilities' => array(), 'serverInfo' => array( 'name' => 'test', 'version' => '1.0' ) ),
	) ) );
	$stringified_integer = array( 'response' => array( 'code' => 200 ), 'body' => wp_json_encode( array(
		'jsonrpc' => '2.0', 'id' => '101', 'result' => array( 'protocolVersion' => '2025-11-25', 'capabilities' => array(), 'serverInfo' => array( 'name' => 'test', 'version' => '1.0' ) ),
	) ) );
	$error = array( 'response' => array( 'code' => 200 ), 'body' => '{"jsonrpc":"2.0","id":"self-test","error":{"code":-32603,"message":"failure"}}' );
	$malformed = array( 'response' => array( 'code' => 200 ), 'body' => '<html>not MCP</html>' );
	if ( null === mycelium_migration_initialize_error( $mismatched_integer, 101, 'mismatched integer self-test' )
		|| null === mycelium_migration_initialize_error( $stringified_integer, 101, 'stringified integer self-test' )
		|| null === mycelium_migration_initialize_error( $error, 'self-test', 'error self-test' )
		|| null === mycelium_migration_initialize_error( $malformed, 'self-test', 'malformed self-test' ) ) {
		WP_CLI::error( 'MCP response validator accepted a mismatched ID, HTTP-200 error, or malformed response.' );
	}
}
PHP

dc() {
	docker compose --project-name "${PROJECT}" --file "${WORK}/compose.yml" "$@"
}

wp_cli() {
	dc run --rm cli php -d memory_limit=512M /usr/local/bin/wp "$@"
}

checkpoint() {
	echo "PASS [$1/10] $2"
}

skipped() {
	echo "SKIP [$1/10] $2"
}


dc up --detach db
if [[ "${MIGRATION_TEST_FAIL_AFTER_UP:-0}" == "1" ]]; then
	echo "Intentional failure after disposable resources started (cleanup regression probe)." >&2
	exit 91
fi
if [[ "${MIGRATION_TEST_TERMINATE_AFTER_UP:-0}" == "1" ]]; then
	echo "Intentional TERM after disposable resources started (cleanup regression probe)." >&2
	kill -TERM "$$"
fi
wp_cli core download --allow-root --version=6.9.4 --force
wp_cli config create --allow-root --dbname=wordpress --dbuser=wordpress --dbpass=wordpress --dbhost=db --skip-check
wp_cli core install --allow-root --url=http://mycelium.test --title=Mycelium --admin_user=migration-admin --admin_password=test-password --admin_email=admin@example.test --skip-email
wp_cli eval --allow-root 'require "/evidence/mcp-assertions.php"; mycelium_migration_assertion_self_test();'
wp_cli config set WP_ENVIRONMENT_TYPE local --allow-root
wp_cli rewrite structure '/%postname%/' --allow-root
# WP-CLI runs in a separate volume-mounted container and cannot write Apache's
# rewrite file for the web container. Install the standard single-site rules
# explicitly, as the package smoke does, so .well-known and /oauth/authorize
# reach the adapter's early route interceptor.
# shellcheck disable=SC2016
wp_cli eval --allow-root '
$rules = "<IfModule mod_rewrite.c>\nRewriteEngine On\nRewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]\nRewriteBase /\nRewriteRule ^index\\.php$ - [L]\nRewriteCond %{REQUEST_FILENAME} -f [OR]\nRewriteCond %{REQUEST_FILENAME} -d\nRewriteRule ^ - [L]\nRewriteRule . /index.php [L]\n</IfModule>\n";
if ( false === file_put_contents( ABSPATH . ".htaccess", $rules ) ) { WP_CLI::error( "Could not write Apache rewrite rules." ); }
'
# AFA and the historical standalone adapter both register the adapter's four
# meta-tools. Their simultaneous activation is therefore an unsafe source
# baseline, not a valid migration setup. Create genuine legacy Knowledge data
# with AFA alone, deactivate it, then issue the OAuth grant with the adapter
# alone. The adapter is the active sibling for the OAuth continuity check.
wp_cli plugin install /artifact/abilities-for-ai.zip --allow-root --activate
# shellcheck disable=SC2016
wp_cli eval --allow-root '
$doc = \WickedEvolutions\AbilitiesForAI\Knowledge\Document::create( array(
	"doc_type" => "knowledge", "title" => "Standalone migration sentinel", "content" => "Continuity sentinel", "source" => "manual", "author_id" => 1,
) );
if ( is_wp_error( $doc ) || empty( $doc->id ) ) { WP_CLI::error( "Could not create legacy Knowledge sentinel." ); }
$option = "mycelium_migration_120_sentinel";
$value = wp_generate_uuid4();
update_option( $option, $value, false );
file_put_contents( "/evidence/knowledge-state.json", wp_json_encode( array(
	"document_id" => (int) $doc->id, "sentinel_option" => $option, "sentinel_value" => $value,
	"knowledge_schema_before" => (string) get_option( "kl_schema_version" ),
), JSON_UNESCAPED_SLASHES ), LOCK_EX );
chmod( "/evidence/knowledge-state.json", 0600 );
'
wp_cli plugin deactivate abilities-for-ai --allow-root
wp_cli plugin install /artifact/abilities-for-fluent-plugins.zip --allow-root
wp_cli plugin install /artifact/abilities-mcp-adapter.zip --allow-root --activate
dc up --detach --wait web
checkpoint 1 "exact standalone releases installed; AFA Knowledge data created, adapter active"

if [[ "${TABLES_ONLY:-0}" != "1" ]]; then
# A real, interactive-consent OAuth grant against the standalone adapter. The
# WP auth cookie is generated for this disposable test admin, then the actual
# authorize page is fetched and its rendered nonce is posted back. No direct
# AuthorizationCodeStore insertion is used. The client id and plaintext token
# pair are only retained in /evidence/credential.json (mode 0600) until cleanup.
# shellcheck disable=SC2016
wp_cli eval --allow-root '
$base = "http://mycelium.test";
$metadata_response = wp_remote_get( $base . "/.well-known/oauth-authorization-server", array( "timeout" => 20 ) );
$metadata = json_decode( wp_remote_retrieve_body( $metadata_response ), true );
if ( is_wp_error( $metadata_response ) || 200 !== wp_remote_retrieve_response_code( $metadata_response ) || ! is_array( $metadata ) ) {
	WP_CLI::error( "Standalone OAuth metadata was unavailable." );
}
$redirect_uri = "http://127.0.0.1:49152/oauth/callback";
$registration = wp_remote_post( $metadata["registration_endpoint"], array(
	"timeout" => 20,
	"headers" => array( "Content-Type" => "application/json" ),
	"body" => wp_json_encode( array(
		"client_name" => "Standalone migration smoke",
		"redirect_uris" => array( $redirect_uri ),
		"grant_types" => array( "authorization_code", "refresh_token" ),
		"response_types" => array( "code" ),
		"token_endpoint_auth_method" => "none",
		"scope" => "abilities:read",
	) ),
) );
$client = json_decode( wp_remote_retrieve_body( $registration ), true );
if ( is_wp_error( $registration ) || 201 !== wp_remote_retrieve_response_code( $registration ) || empty( $client["client_id"] ) ) {
	WP_CLI::error( "Standalone dynamic client registration failed." );
}
$verifier = rtrim( strtr( base64_encode( random_bytes( 48 ) ), "+/", "-_" ), "=" );
$challenge = rtrim( strtr( base64_encode( hash( "sha256", $verifier, true ) ), "+/", "-_" ), "=" );
$resource = $base . "/wp-json/mcp/" . getenv( "LEGACY_RESOURCE_ROUTE" );
$query = http_build_query( array(
	"response_type" => "code", "client_id" => $client["client_id"], "redirect_uri" => $redirect_uri,
	"scope" => "abilities:read", "state" => "standalone-migration-state", "code_challenge" => $challenge,
	"code_challenge_method" => "S256", "resource" => $resource,
) );
$cookie_name = LOGGED_IN_COOKIE;
$cookie_value = wp_generate_auth_cookie( 1, time() + HOUR_IN_SECONDS, "logged_in" );
$headers = array( "Cookie" => $cookie_name . "=" . $cookie_value );
$consent = wp_remote_get( $base . "/oauth/authorize?" . $query, array( "timeout" => 20, "headers" => $headers ) );
$html = wp_remote_retrieve_body( $consent );
if ( is_wp_error( $consent ) || 200 !== wp_remote_retrieve_response_code( $consent ) || ! str_contains( $html, "mcp_oauth_consent_nonce" ) ) {
	WP_CLI::error( "Standalone normal authorize request did not render consent." );
}
$fields = array();
if ( ! preg_match_all( "/<input[^>]+name=\\\"([^\\\"]+)\\\"[^>]+value=\\\"([^\\\"]*)\\\"/", $html, $matches, PREG_SET_ORDER ) ) {
	WP_CLI::error( "Could not parse the rendered standalone consent form." );
}
foreach ( $matches as $match ) {
	$name = html_entity_decode( $match[1], ENT_QUOTES, "UTF-8" );
	$value = html_entity_decode( $match[2], ENT_QUOTES, "UTF-8" );
	if ( "mcp_oauth_scope[]" === $name ) { $fields["mcp_oauth_scope"][] = $value; } else { $fields[ $name ] = $value; }
}
$fields["mcp_oauth_decision"] = "authorize";
$approved = wp_remote_post( $base . "/oauth/authorize", array( "timeout" => 20, "headers" => $headers, "body" => $fields, "redirection" => 0 ) );
$location = wp_remote_retrieve_header( $approved, "location" );
if ( is_wp_error( $approved ) || 302 !== wp_remote_retrieve_response_code( $approved ) || ! is_string( $location ) || ! str_contains( $location, "code=" ) ) {
	WP_CLI::error( "Standalone interactive consent did not redirect with a code." );
}
parse_str( (string) parse_url( $location, PHP_URL_QUERY ), $redirect );
$exchange = wp_remote_post( $metadata["token_endpoint"], array( "timeout" => 20, "body" => array(
	"grant_type" => "authorization_code", "code" => $redirect["code"] ?? "", "client_id" => $client["client_id"],
	"redirect_uri" => $redirect_uri, "code_verifier" => $verifier,
) ) );
$tokens = json_decode( wp_remote_retrieve_body( $exchange ), true );
if ( is_wp_error( $exchange ) || 200 !== wp_remote_retrieve_response_code( $exchange ) || empty( $tokens["access_token"] ) || empty( $tokens["refresh_token"] ) ) {
	WP_CLI::error( "Standalone authorization-code exchange failed." );
}
$mcp = wp_remote_post( $resource, array( "timeout" => 20, "headers" => array(
	"Authorization" => "Bearer " . $tokens["access_token"], "Content-Type" => "application/json", "Accept" => "application/json, text/event-stream",
), "body" => wp_json_encode( array( "jsonrpc" => "2.0", "id" => 101, "method" => "initialize", "params" => array(
	"protocolVersion" => "2025-11-25", "capabilities" => new stdClass(), "clientInfo" => array( "name" => "migration-smoke", "version" => "1.0" ),
) ) ) ) );
	require "/evidence/mcp-assertions.php";
	mycelium_migration_assert_initialize( $mcp, 101, "Standalone bearer token" );
global $wpdb;
$knowledge = json_decode( (string) file_get_contents( "/evidence/knowledge-state.json" ), true );
if ( ! is_array( $knowledge ) ) { WP_CLI::error( "Missing private Knowledge continuity record." ); }
$oauth_counts = array();
foreach ( array( "kl_oauth_clients", "kl_oauth_codes", "kl_oauth_tokens", "kl_oauth_refresh_tokens" ) as $suffix ) {
	$oauth_counts[ $suffix ] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$wpdb->prefix}{$suffix}`" );
}
$record = array(
	"client_id" => (string) $client["client_id"], "access_token" => (string) $tokens["access_token"], "refresh_token" => (string) $tokens["refresh_token"],
	"resource" => $resource, "token_endpoint" => (string) $metadata["token_endpoint"], "oauth_counts" => $oauth_counts,
	"oauth_schema_before" => (string) get_option( "abilities_oauth_db_version" ),
);
file_put_contents( "/evidence/credential.json", wp_json_encode( $record, JSON_UNESCAPED_SLASHES ), LOCK_EX );
chmod( "/evidence/credential.json", 0600 );
'
checkpoint 2 "normal standalone login and consent issued a working grant"
else
	skipped 2 "OAuth grant intentionally excluded from non-OAuth continuity pass"
fi

if [[ "${BASELINE_ONLY:-0}" == "1" ]]; then
	SUCCESS_SUMMARY="PASS [baseline-only] historical standalone OAuth/MCP baseline completed and disposable resources removed"
	exit 0
fi

# Backup before either the plugin files or database state are changed. The dump
# is deliberately private and is restored below before the disposable cleanup.
dc exec -T db mariadb-dump -uroot -proot --single-transaction --routines --events wordpress > "${WORK}/pre-switch.sql"
chmod 0600 "${WORK}/pre-switch.sql"
test -s "${WORK}/pre-switch.sql"
checkpoint 3 "private pre-switch MariaDB backup created"

wp_cli plugin install /artifact/mycelium.zip --allow-root --activate
# shellcheck disable=SC2016
wp_cli eval --allow-root '
if ( ! defined( "ABILITIES_MCP_ADAPTER_VERSION" ) ) {
	WP_CLI::error( "Standalone adapter was not active during guard verification." );
}
if ( ( new \WickedEvolutions\Mycelium\Core\SiblingGuard() )->should_register() ) {
	WP_CLI::error( "Mycelium sibling guard does not detect the active standalone adapter." );
}
if ( "1.2.0" !== get_option( "abilities_oauth_db_version" ) ) {
	WP_CLI::error( "Mycelium migrated OAuth while the standalone adapter was active." );
}
'
checkpoint 4 "Mycelium activation while the standalone adapter is active is a clean guarded no-op"

# First perform the reversible documented switch: deactivate every sibling but
# leave its files in place. The checks below must pass at this point before the
# irreversible WordPress uninstall path is allowed to run.
for plugin in abilities-for-ai abilities-for-fluent-plugins abilities-mcp-adapter; do
	wp_cli plugin deactivate "${plugin}" --allow-root
	if wp_cli plugin is-active "${plugin}" --allow-root >/dev/null 2>&1; then
		echo "WordPress did not deactivate ${plugin}." >&2
		exit 1
	fi
	if ! wp_cli plugin is-installed "${plugin}" --allow-root >/dev/null 2>&1; then
		echo "WordPress unexpectedly removed ${plugin} during deactivation." >&2
		exit 1
	fi
done

if [[ "${TABLES_ONLY:-0}" == "1" ]]; then
	# shellcheck disable=SC2016
	wp_cli eval --allow-root '
	if ( ! function_exists( "wp_get_ability" ) || ! wp_get_ability( "mcp-adapter/get-started" ) ) { WP_CLI::error( "Mycelium did not resume its owned MCP ability after sibling deactivation." ); }
	if ( "1.3.0" !== get_option( "abilities_oauth_db_version" ) ) { WP_CLI::error( "Mycelium did not run the expected additive OAuth migration." ); }
	$knowledge = json_decode( (string) file_get_contents( "/evidence/knowledge-state.json" ), true );
	$document = is_array( $knowledge ) ? \WickedEvolutions\AbilitiesForAI\Knowledge\Document::find( (int) $knowledge["document_id"] ) : null;
	if ( ! $document || "Standalone migration sentinel" !== $document->title || get_option( $knowledge["sentinel_option"] ) !== $knowledge["sentinel_value"] ) { WP_CLI::error( "Knowledge data or expected option did not survive sibling deactivation." ); }
	'
	skipped 5 "OAuth grant checks intentionally excluded; sibling files remain and non-OAuth data continuity passed"
else
	# shellcheck disable=SC2016
	wp_cli eval --allow-root '
	$record = json_decode( (string) file_get_contents( "/evidence/credential.json" ), true );
	if ( ! is_array( $record ) ) { WP_CLI::error( "Missing private migration credential record." ); }
	if ( ! function_exists( "wp_get_ability" ) || ! wp_get_ability( "mcp-adapter/get-started" ) ) { WP_CLI::error( "Mycelium did not resume its owned MCP ability after sibling deactivation." ); }
	if ( "1.3.0" !== get_option( "abilities_oauth_db_version" ) ) { WP_CLI::error( "Mycelium did not run its expected OAuth additive migration after sibling deactivation." ); }
	$knowledge = json_decode( (string) file_get_contents( "/evidence/knowledge-state.json" ), true );
	$document = is_array( $knowledge ) ? \WickedEvolutions\AbilitiesForAI\Knowledge\Document::find( (int) $knowledge["document_id"] ) : null;
	if ( ! $document || "Standalone migration sentinel" !== $document->title || get_option( $knowledge["sentinel_option"] ) !== $knowledge["sentinel_value"] ) { WP_CLI::error( "Knowledge data or expected option did not survive sibling deactivation." ); }
	global $wpdb;
	$client_row = $wpdb->get_var( $wpdb->prepare( "SELECT client_id FROM `{$wpdb->prefix}kl_oauth_clients` WHERE client_id = %s", $record["client_id"] ) );
	if ( $client_row !== $record["client_id"] ) { WP_CLI::error( "Standalone OAuth client row did not survive sibling deactivation." ); }
	$initialize = static function( string $token, int $id ) use ( $record ) {
		return wp_remote_post( $record["resource"], array( "timeout" => 20, "headers" => array( "Authorization" => "Bearer " . $token, "Content-Type" => "application/json", "Accept" => "application/json, text/event-stream" ), "body" => wp_json_encode( array( "jsonrpc" => "2.0", "id" => $id, "method" => "initialize", "params" => array( "protocolVersion" => "2025-11-25", "capabilities" => new stdClass(), "clientInfo" => array( "name" => "migration-smoke", "version" => "1.0" ) ) ) ) ) );
	};
	require "/evidence/mcp-assertions.php";
	mycelium_migration_assert_initialize( $initialize( $record["access_token"], 201 ), 201, "Same standalone bearer after sibling deactivation" );
	$refresh = wp_remote_post( $record["token_endpoint"], array( "timeout" => 20, "body" => array( "grant_type" => "refresh_token", "refresh_token" => $record["refresh_token"], "client_id" => $record["client_id"] ) ) );
	$rotated = json_decode( wp_remote_retrieve_body( $refresh ), true );
	if ( is_wp_error( $refresh ) || 200 !== wp_remote_retrieve_response_code( $refresh ) || empty( $rotated["access_token"] ) || empty( $rotated["refresh_token"] ) || hash_equals( $record["access_token"], (string) $rotated["access_token"] ) || hash_equals( $record["refresh_token"], (string) $rotated["refresh_token"] ) ) { WP_CLI::error( "Standard refresh after sibling deactivation failed." ); }
	mycelium_migration_assert_initialize( $initialize( (string) $rotated["access_token"], 202 ), 202, "Rotated same-grant bearer after sibling deactivation" );
	$record["post_deactivation_access_token"] = (string) $rotated["access_token"];
	$record["post_deactivation_refresh_token"] = (string) $rotated["refresh_token"];
	file_put_contents( "/evidence/credential.json", wp_json_encode( $record, JSON_UNESCAPED_SLASHES ), LOCK_EX );
	chmod( "/evidence/credential.json", 0600 );
	'
	checkpoint 5 "Mycelium resumed while standalone files remain; existing grant and ordinary refresh succeeded"
fi

# Now exercise WordPress's actual delete path. Source inspection established
# these exact releases have no custom uninstall hook; checks run again after it.
for plugin in abilities-for-ai abilities-for-fluent-plugins abilities-mcp-adapter; do
	wp_cli plugin uninstall "${plugin}" --allow-root
	if wp_cli plugin is-installed "${plugin}" --allow-root >/dev/null 2>&1; then
		echo "WordPress did not remove ${plugin}." >&2
		exit 1
	fi
done
checkpoint 6 "WordPress deleted standalone plugin files only after pre-uninstall verification"

# Verify the same data and, when included, the same grant after deletion too.
# No authorize request appears after the initial standalone consent flow.
if [[ "${TABLES_ONLY:-0}" == "1" ]]; then
	# shellcheck disable=SC2016
	wp_cli eval --allow-root '
	if ( "1.3.0" !== get_option( "abilities_oauth_db_version" ) ) { WP_CLI::error( "Mycelium did not run the expected additive OAuth migration." ); }
	$knowledge = json_decode( (string) file_get_contents( "/evidence/knowledge-state.json" ), true );
	$document = is_array( $knowledge ) ? \WickedEvolutions\AbilitiesForAI\Knowledge\Document::find( (int) $knowledge["document_id"] ) : null;
		if ( ! $document || "Standalone migration sentinel" !== $document->title || get_option( $knowledge["sentinel_option"] ) !== $knowledge["sentinel_value"] ) { WP_CLI::error( "Knowledge data or expected option did not survive standalone uninstallation." ); }
	'
	skipped 7 "OAuth grant checks intentionally excluded; non-OAuth continuity also passed after uninstallation"
else
# shellcheck disable=SC2016
wp_cli eval --allow-root '
$record = json_decode( (string) file_get_contents( "/evidence/credential.json" ), true );
if ( ! is_array( $record ) ) { WP_CLI::error( "Missing private migration credential record." ); }
if ( "1.3.0" !== get_option( "abilities_oauth_db_version" ) ) {
	WP_CLI::error( "Mycelium did not run its expected OAuth additive migration after sibling removal." );
}
$knowledge = json_decode( (string) file_get_contents( "/evidence/knowledge-state.json" ), true );
if ( ! is_array( $knowledge ) ) { WP_CLI::error( "Missing private Knowledge continuity record." ); }
$document = \WickedEvolutions\AbilitiesForAI\Knowledge\Document::find( (int) $knowledge["document_id"] );
if ( ! $document || "Standalone migration sentinel" !== $document->title || get_option( $knowledge["sentinel_option"] ) !== $knowledge["sentinel_value"] ) {
	WP_CLI::error( "Knowledge data or expected option did not survive the switch." );
}
global $wpdb;
$client_row = $wpdb->get_var( $wpdb->prepare( "SELECT client_id FROM `{$wpdb->prefix}kl_oauth_clients` WHERE client_id = %s", $record["client_id"] ) );
if ( $client_row !== $record["client_id"] ) { WP_CLI::error( "Standalone OAuth client row did not survive the switch." ); }
	$initialize = static function( string $token, int $id ) use ( $record ) {
	return wp_remote_post( $record["resource"], array( "timeout" => 20, "headers" => array(
		"Authorization" => "Bearer " . $token, "Content-Type" => "application/json", "Accept" => "application/json, text/event-stream",
	), "body" => wp_json_encode( array( "jsonrpc" => "2.0", "id" => $id, "method" => "initialize", "params" => array(
		"protocolVersion" => "2025-11-25", "capabilities" => new stdClass(), "clientInfo" => array( "name" => "migration-smoke", "version" => "1.0" ),
	) ) ) ) );
};
	require "/evidence/mcp-assertions.php";
	mycelium_migration_assert_initialize( $initialize( $record["post_deactivation_access_token"], 301 ), 301, "Same standalone bearer after uninstallation" );
$refresh = wp_remote_post( $record["token_endpoint"], array( "timeout" => 20, "body" => array(
		"grant_type" => "refresh_token", "refresh_token" => $record["post_deactivation_refresh_token"], "client_id" => $record["client_id"],
) ) );
$rotated = json_decode( wp_remote_retrieve_body( $refresh ), true );
	if ( is_wp_error( $refresh ) || 200 !== wp_remote_retrieve_response_code( $refresh ) || empty( $rotated["access_token"] ) || empty( $rotated["refresh_token"] )
		|| hash_equals( $record["post_deactivation_access_token"], (string) $rotated["access_token"] ) || hash_equals( $record["post_deactivation_refresh_token"], (string) $rotated["refresh_token"] ) ) {
		WP_CLI::error( "Standard refresh after standalone uninstallation failed." );
}
	mycelium_migration_assert_initialize( $initialize( (string) $rotated["access_token"], 302 ), 302, "Rotated same-grant bearer after uninstallation" );
$codes_now = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$wpdb->prefix}kl_oauth_codes`" );
if ( $codes_now !== (int) $record["oauth_counts"]["kl_oauth_codes"] ) { WP_CLI::error( "Unexpected OAuth authorization-code issuance after switch." ); }
'
	checkpoint 7 "same standalone grant, shared OAuth rows, and Knowledge sentinel work after uninstallation"
fi

# Exercise rollback from the private backup. Plugin files are restored from the
# same released ZIPs, then the pre-switch bearer is used against the adapter.
dc exec -T db mariadb -uroot -proot -e 'DROP DATABASE wordpress; CREATE DATABASE wordpress; GRANT ALL PRIVILEGES ON wordpress.* TO "wordpress"@"%"; FLUSH PRIVILEGES;'
dc exec -T db mariadb -uroot -proot wordpress < "${WORK}/pre-switch.sql"
wp_cli plugin install /artifact/abilities-for-ai.zip --allow-root --force
wp_cli plugin install /artifact/abilities-for-fluent-plugins.zip --allow-root --force
wp_cli plugin install /artifact/abilities-mcp-adapter.zip --allow-root --force
if [[ "${TABLES_ONLY:-0}" == "1" ]]; then
	# shellcheck disable=SC2016
	wp_cli eval --allow-root '
	$knowledge = json_decode( (string) file_get_contents( "/evidence/knowledge-state.json" ), true );
	global $wpdb;
	$title = is_array( $knowledge ) ? $wpdb->get_var( $wpdb->prepare( "SELECT title FROM `{$wpdb->prefix}kl_documents` WHERE id = %d", (int) $knowledge["document_id"] ) ) : null;
	if ( "Standalone migration sentinel" !== $title || get_option( $knowledge["sentinel_option"] ) !== $knowledge["sentinel_value"] ) { WP_CLI::error( "Rollback did not restore legacy Knowledge data and option." ); }
	'
	checkpoint 8 "database and exact standalone packages restored pre-switch Knowledge data"
else
	# shellcheck disable=SC2016
	wp_cli eval --allow-root '
$record = json_decode( (string) file_get_contents( "/evidence/credential.json" ), true );
$response = wp_remote_post( $record["resource"], array( "timeout" => 20, "headers" => array(
	"Authorization" => "Bearer " . $record["access_token"], "Content-Type" => "application/json", "Accept" => "application/json, text/event-stream",
), "body" => wp_json_encode( array( "jsonrpc" => "2.0", "id" => 401, "method" => "initialize", "params" => array(
	"protocolVersion" => "2025-11-25", "capabilities" => new stdClass(), "clientInfo" => array( "name" => "migration-smoke", "version" => "1.0" ),
) ) ) ) );
require "/evidence/mcp-assertions.php";
mycelium_migration_assert_initialize( $response, 401, "Rollback original standalone bearer" );
'
checkpoint 8 "database and exact standalone packages restored the pre-switch bearer path"
fi

rm -f "${WORK}/credential.json" "${WORK}/knowledge-state.json" "${WORK}/pre-switch.sql"
checkpoint 9 "private test credential and backup removed before disposable cleanup"
if [[ "${TABLES_ONLY:-0}" == "1" ]]; then
	SUCCESS_SUMMARY="PARTIAL PASS: non-OAuth standalone-to-Mycelium continuity completed; OAuth grant continuity is SKIPPED/unverified; disposable resources removed"
else
	SUCCESS_SUMMARY="PASS [10/10] standalone-to-Mycelium migration gate completed and disposable resources removed"
fi
