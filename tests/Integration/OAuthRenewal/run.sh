#!/usr/bin/env bash
set -euo pipefail

# Disposable, cross-repository OAuth renewal integration gate.
# The candidate plugin ZIP and bridge checkout are supplied explicitly so this
# script never touches an operator's configured sites, keychain, or checkout.

PLUGIN_ZIP_INPUT="${1:-}"
BRIDGE_DIR_INPUT="${2:-${ABILITIES_MCP_DIR:-}}"

if [[ -z "${PLUGIN_ZIP_INPUT}" || -z "${BRIDGE_DIR_INPUT}" ]]; then
	echo "Usage: $0 /absolute/path/to/mycelium.zip /absolute/path/to/abilities-mcp" >&2
	exit 64
fi

HARNESS_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PLUGIN_ZIP="$(cd "$(dirname "${PLUGIN_ZIP_INPUT}")" && pwd)/$(basename "${PLUGIN_ZIP_INPUT}")"
BRIDGE_DIR="$(cd "${BRIDGE_DIR_INPUT}" && pwd)"

if [[ ! -f "${PLUGIN_ZIP}" ]]; then
	echo "Candidate plugin ZIP does not exist: ${PLUGIN_ZIP}" >&2
	exit 66
fi
if [[ ! -f "${BRIDGE_DIR}/abilities-mcp.js" || ! -f "${BRIDGE_DIR}/package.json" ]]; then
	echo "Bridge directory is not an Abilities MCP checkout: ${BRIDGE_DIR}" >&2
	exit 66
fi

HARNESS_TMP_DIR="$(mktemp -d "${TMPDIR:-/tmp}/mycelium-oauth-renewal.XXXXXX")"
PROJECT="mycelium-oauth-renewal-$(basename "${HARNESS_TMP_DIR}" | tr '[:upper:].' '[:lower:]-')"
WP_TEST_ADMIN_PASSWORD="$(openssl rand -hex 24)"

cleanup() {
	docker compose --project-name "${PROJECT}" --file "${HARNESS_DIR}/compose.yml" down --volumes --remove-orphans >/dev/null 2>&1 || true
	rm -rf "${HARNESS_TMP_DIR}"
}
trap cleanup EXIT

export PLUGIN_ZIP BRIDGE_DIR HARNESS_DIR HARNESS_TMP_DIR WP_TEST_ADMIN_PASSWORD

dc() {
	docker compose --project-name "${PROJECT}" --file "${HARNESS_DIR}/compose.yml" "$@"
}

wp_cli() {
	dc run --rm cli php -d memory_limit=512M /usr/local/bin/wp "$@"
}

dc up --detach db
wp_cli core download --allow-root --version=6.9.4 --force
wp_cli config create --allow-root --dbname=wordpress --dbuser=wordpress --dbpass=wordpress --dbhost=db --skip-check
wp_cli core install --allow-root --url=http://mycelium.test --title=Mycelium \
	--admin_user=admin --admin_password="${WP_TEST_ADMIN_PASSWORD}" --admin_email=admin@example.test --skip-email
wp_cli config set WP_ENVIRONMENT_TYPE local --allow-root
wp_cli plugin install /artifact/mycelium.zip --allow-root --activate
wp_cli rewrite structure '/%postname%/' --allow-root

# WP-CLI and Apache use the same volume but separate containers, so install
# standard rewrite rules before the web container receives OAuth requests.
wp_cli eval --allow-root '
$rules = "<IfModule mod_rewrite.c>\nRewriteEngine On\nRewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]\nRewriteBase /\nRewriteRule ^index\\.php$ - [L]\nRewriteCond %{REQUEST_FILENAME} !-f\nRewriteCond %{REQUEST_FILENAME} !-d\nRewriteRule . /index.php [L]\n</IfModule>\n";
if ( false === file_put_contents( ABSPATH . ".htaccess", $rules ) ) {
	WP_CLI::error( "Could not create Apache rewrite rules." );
}
'

dc up --detach --wait web
wp_cli eval-file /harness/server-contract.php --allow-root

if [[ "${OAUTH_RENEWAL_RUN_BRIDGE_FLOW:-0}" == "1" ]]; then
	# The bridge intentionally accepts local HTTP only for loopback hosts. The
	# Node service shares Apache's network namespace, so this changes only the
	# disposable site's generated OAuth endpoints from its compose alias to
	# 127.0.0.1; the already-completed server contract continues to use the
	# compose-internal mycelium.test hostname.
	echo "Preparing disposable loopback endpoint for the bridge flow."
	wp_cli option update home http://127.0.0.1 --allow-root
	echo "Prepared disposable home endpoint."
	wp_cli option update siteurl http://127.0.0.1 --allow-root
	echo "Prepared disposable site URL endpoint."
	dc run --rm node node /harness/headless-consent.js
else
	echo "Server OAuth contract passed; bridge flow pending OAUTH_RENEWAL_RUN_BRIDGE_FLOW=1."
fi
