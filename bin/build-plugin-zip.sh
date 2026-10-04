#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
OUTPUT="${1:-${ROOT}/build/mycelium.zip}"
REQUIRED_COMPOSER_VERSION="2.10.3"

SOURCE_COMMIT="$(git -C "${ROOT}" rev-parse --verify HEAD)"
SOURCE_DIRTY="false"
if [[ -n "$(git -C "${ROOT}" status --porcelain --untracked-files=normal)" ]]; then
	SOURCE_DIRTY="true"
	if [[ "${MYCELIUM_ALLOW_DIRTY_BUILD:-0}" != "1" ]]; then
		echo "Refusing to package an uncommitted working tree." >&2
		echo "Commit the release source, or set MYCELIUM_ALLOW_DIRTY_BUILD=1 for a non-release test build." >&2
		exit 1
	fi
fi

COMPOSER_VERSION="$(composer --version --no-ansi | sed -E 's/^Composer version ([^ ]+).*/\1/')"
if [[ "${COMPOSER_VERSION}" != "${REQUIRED_COMPOSER_VERSION}" ]]; then
	echo "Composer ${REQUIRED_COMPOSER_VERSION} is required; found ${COMPOSER_VERSION}." >&2
	exit 1
fi

if [[ "${OUTPUT}" != /* ]]; then
	OUTPUT="${ROOT}/${OUTPUT}"
fi

STAGING="$(mktemp -d "${TMPDIR:-/tmp}/mycelium-package.XXXXXX")"
trap 'rm -rf "${STAGING}"' EXIT

SOURCE_ROOT="${ROOT}"
if [[ "${SOURCE_DIRTY}" == "false" ]]; then
	SOURCE_ROOT="${STAGING}/source"
	mkdir -p "${SOURCE_ROOT}"
	git -C "${ROOT}" archive --format=tar "${SOURCE_COMMIT}" | tar -xf - -C "${SOURCE_ROOT}"
fi

PLUGIN_VERSION="$(sed -nE 's/^[[:space:]]*\*[[:space:]]*Version:[[:space:]]*([^[:space:]]+).*/\1/p' "${SOURCE_ROOT}/mycelium.php" | head -n 1)"
if [[ -z "${PLUGIN_VERSION}" ]]; then
	echo "Could not determine the plugin version from mycelium.php." >&2
	exit 1
fi

PLUGIN_DIR="${STAGING}/mycelium"
mkdir -p "${PLUGIN_DIR}" "$(dirname "${OUTPUT}")"

while IFS= read -r entry || [[ -n "${entry}" ]]; do
	[[ -z "${entry}" || "${entry}" == \#* ]] && continue

	if [[ "${entry}" == /* || "${entry}" == *".."* ]]; then
		echo "Invalid distribution entry: ${entry}" >&2
		exit 1
	fi
	if [[ ! -e "${SOURCE_ROOT}/${entry}" ]]; then
		echo "Missing distribution entry: ${entry}" >&2
		exit 1
	fi

	mkdir -p "${PLUGIN_DIR}/$(dirname "${entry}")"
	cp -R "${SOURCE_ROOT}/${entry}" "${PLUGIN_DIR}/${entry}"
done < "${SOURCE_ROOT}/dist-include.txt"

printf '{\n  "format": 1,\n  "source_commit": "%s",\n  "source_dirty": %s,\n  "plugin_version": "%s"\n}\n' \
	"${SOURCE_COMMIT}" "${SOURCE_DIRTY}" "${PLUGIN_VERSION}" > "${PLUGIN_DIR}/build-metadata.json"

# Recursive runtime directories may contain ignored workstation debris. Remove
# it explicitly so the same tracked source produces the same package everywhere.
find "${PLUGIN_DIR}" -name '.DS_Store' -type f -delete
find "${PLUGIN_DIR}" -name '*.pyc' -type f -delete
find "${PLUGIN_DIR}" -name '__pycache__' -type d -prune -exec rm -rf {} +

COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_ROOT_VERSION=dev-main composer install \
	--working-dir="${PLUGIN_DIR}" \
	--no-dev \
	--classmap-authoritative \
	--no-interaction \
	--no-progress \
	--prefer-dist

for required in \
	mycelium.php \
	LICENSE \
	THIRD_PARTY_NOTICES.md \
	build-metadata.json \
	admin/kl/js/app.js \
	admin/kl/css/style.css \
	vendor/autoload.php; do
	if [[ ! -f "${PLUGIN_DIR}/${required}" ]]; then
		echo "Required runtime file missing from package: ${required}" >&2
		exit 1
	fi
done

# Normalize permissions and timestamps so identical inputs produce identical ZIPs.
find "${PLUGIN_DIR}" -type d -exec chmod 0755 {} +
find "${PLUGIN_DIR}" -type f -exec chmod 0644 {} +
find "${PLUGIN_DIR}" -exec touch -t 202601010000 {} +

rm -f "${OUTPUT}"
(
	cd "${STAGING}"
	LC_ALL=C find mycelium -type f -print | LC_ALL=C sort | zip -X -q "${OUTPUT}" -@
)

"${ROOT}/bin/verify-plugin-zip.sh" "${OUTPUT}"
printf 'Built %s\n' "${OUTPUT}"
