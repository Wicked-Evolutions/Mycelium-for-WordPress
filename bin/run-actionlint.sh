#!/usr/bin/env bash
# Downloads one pinned actionlint archive into a private temporary directory,
# verifies its hard-coded official SHA-256, then executes it. Update version and
# all supported platform hashes together when intentionally upgrading.
set -euo pipefail
version=1.7.12
case "$(uname -s)-$(uname -m)" in
  Linux-x86_64) target=linux_amd64; sha256=8aca8db96f1b94770f1b0d72b6dddcb1ebb8123cb3712530b08cc387b349a3d8 ;;
  Darwin-arm64) target=darwin_arm64; sha256=aba9ced2dee8d27fecca3dc7feb1a7f9a52caefa1eb46f3271ea66b6e0e6953f ;;
  *) printf 'Unsupported actionlint platform: %s-%s\n' "$(uname -s)" "$(uname -m)" >&2; exit 1 ;;
esac
workdir="$(mktemp -d "${TMPDIR:-/tmp}/mycelium-actionlint.XXXXXX")"
trap 'rm -rf "$workdir"' EXIT
archive="$workdir/actionlint.tar.gz"
url="https://github.com/rhysd/actionlint/releases/download/v${version}/actionlint_${version}_${target}.tar.gz"
curl --fail --location --proto '=https' --tlsv1.2 --silent --show-error "$url" -o "$archive"
printf '%s  %s\n' "$sha256" "$archive" | shasum -a 256 -c -
tar -xzf "$archive" -C "$workdir" --no-same-owner
"$workdir/actionlint" "$@"
