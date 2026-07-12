#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
ZIP="${1:-}"
MAX_BYTES=$((20 * 1024 * 1024))
MAX_UNCOMPRESSED_BYTES=$((50 * 1024 * 1024))
MAX_ENTRY_BYTES=$((10 * 1024 * 1024))
MAX_ENTRIES=5000

if [[ -z "${ZIP}" || ! -f "${ZIP}" ]]; then
	echo "Usage: $0 /path/to/mycelium.zip" >&2
	exit 1
fi

CONTENTS="$(unzip -Z1 "${ZIP}")"

# The single-quoted string is PHP source, not shell interpolation.
# shellcheck disable=SC2016
if ! php -r '
$path                    = $argv[1];
$max_total_bytes         = (int) $argv[2];
$max_entry_bytes         = (int) $argv[3];
$max_entries             = (int) $argv[4];
$zip                     = new ZipArchive();
$opened                  = $zip->open( $path );
if ( true !== $opened || $zip->numFiles > $max_entries ) {
	exit( 1 );
}

$seen        = array();
$total_bytes = 0;
for ( $index = 0; $index < $zip->numFiles; ++$index ) {
	$stat = $zip->statIndex( $index, ZipArchive::FL_UNCHANGED );
	if ( false === $stat || ! isset( $stat["name"], $stat["size"] ) ) {
		exit( 1 );
	}

	$name = $stat["name"];
	if ( ! is_string( $name )
		|| "" === $name
		|| str_contains( $name, "\\" )
		|| str_starts_with( $name, "/" )
		|| ! str_starts_with( $name, "mycelium/" )
		|| preg_match( "#(^|/)\\.{1,2}(/|$)#", $name )
		|| isset( $seen[ $name ] )
	) {
		exit( 1 );
	}
	$seen[ $name ] = true;

	$entry_bytes = (int) $stat["size"];
	$total_bytes += $entry_bytes;
	if ( $entry_bytes > $max_entry_bytes || $total_bytes > $max_total_bytes ) {
		exit( 1 );
	}

	$opsys = 0;
	$attrs = 0;
	if ( $zip->getExternalAttributesIndex( $index, $opsys, $attrs ) && ZipArchive::OPSYS_UNIX === $opsys ) {
		$type = ( $attrs >> 16 ) & 0170000;
		if ( 0 !== $type && 0100000 !== $type && 0040000 !== $type ) {
			exit( 1 );
		}
	}
	if ( method_exists( $zip, "getEncryptionName" ) && false !== $zip->getEncryptionName( $index ) ) {
		exit( 1 );
	}
}
$zip->close();
' "${ZIP}" "${MAX_UNCOMPRESSED_BYTES}" "${MAX_ENTRY_BYTES}" "${MAX_ENTRIES}"; then
	echo "Package contains unsafe paths, entries, or expanded content." >&2
	exit 1
fi

for required in \
	mycelium/mycelium.php \
	mycelium/LICENSE \
	mycelium/THIRD_PARTY_NOTICES.md \
	mycelium/build-metadata.json \
	mycelium/composer.lock \
	mycelium/admin/kl/js/app.js \
	mycelium/admin/kl/css/style.css \
	mycelium/vendor/autoload.php; do
	if ! grep -Fxq "${required}" <<< "${CONTENTS}"; then
		echo "Required package file missing: ${required}" >&2
		exit 1
	fi
done

METADATA="$(unzip -p "${ZIP}" mycelium/build-metadata.json)"
# The single-quoted string is PHP source, not shell interpolation.
# shellcheck disable=SC2016
if ! METADATA_FIELDS="$(php -r '
$metadata = json_decode( stream_get_contents( STDIN ), true );
if ( ! is_array( $metadata )
	|| 1 !== ( $metadata["format"] ?? null )
	|| ! preg_match( "/^[a-f0-9]{40}$/", $metadata["source_commit"] ?? "" )
	|| ! is_bool( $metadata["source_dirty"] ?? null )
	|| ! is_string( $metadata["plugin_version"] ?? null )
	|| "" === $metadata["plugin_version"] ) {
	exit( 1 );
}
printf(
	"%s\n%s\n%s\n",
	$metadata["source_dirty"] ? "true" : "false",
	$metadata["source_commit"],
	$metadata["plugin_version"]
);
' <<< "${METADATA}")"; then
	echo "Package build metadata is invalid." >&2
	exit 1
fi

SOURCE_DIRTY="$(sed -n '1p' <<< "${METADATA_FIELDS}")"
SOURCE_COMMIT="$(sed -n '2p' <<< "${METADATA_FIELDS}")"
PLUGIN_VERSION="$(sed -n '3p' <<< "${METADATA_FIELDS}")"

if [[ "${SOURCE_DIRTY}" == "true" && "${MYCELIUM_ALLOW_DIRTY_BUILD:-0}" != "1" ]]; then
	echo "Package was built from an uncommitted tree and cannot be release-verified." >&2
	exit 1
fi

EXPECTED_COMMIT="${MYCELIUM_EXPECTED_COMMIT:-$(git -C "${ROOT}" rev-parse --verify HEAD)}"
if [[ "${SOURCE_COMMIT}" != "${EXPECTED_COMMIT}" ]]; then
	echo "Package source commit ${SOURCE_COMMIT} does not match expected commit ${EXPECTED_COMMIT}." >&2
	exit 1
fi

PACKAGED_VERSION="$(unzip -p "${ZIP}" mycelium/mycelium.php | sed -nE 's/^[[:space:]]*\*[[:space:]]*Version:[[:space:]]*([^[:space:]]+).*/\1/p' | head -n 1)"
if [[ -z "${PACKAGED_VERSION}" || "${PLUGIN_VERSION}" != "${PACKAGED_VERSION}" ]]; then
	echo "Package metadata version does not match the plugin header." >&2
	exit 1
fi

if grep -Ev '^mycelium/' <<< "${CONTENTS}" | grep -q .; then
	echo "Package contains files outside the mycelium/ plugin root." >&2
	exit 1
fi

if grep -E '/(tests|contracts|docs|kl-admin|node_modules|\.git|\.github|\.claude|bin)/' <<< "${CONTENTS}" | grep -q .; then
	echo "Package contains development-only files." >&2
	exit 1
fi

if grep -E '(^|/)(\.DS_Store|__pycache__)(/|$)|\.pyc$' <<< "${CONTENTS}" | grep -q .; then
	echo "Package contains machine-local generated files." >&2
	exit 1
fi

SIZE="$(wc -c < "${ZIP}" | tr -d ' ')"
if (( SIZE > MAX_BYTES )); then
	echo "Package is ${SIZE} bytes; limit is ${MAX_BYTES}." >&2
	exit 1
fi

printf 'Verified %s files, %s bytes\n' "$(wc -l <<< "${CONTENTS}" | tr -d ' ')" "${SIZE}"
