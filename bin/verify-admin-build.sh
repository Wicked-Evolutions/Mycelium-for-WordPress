#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
OUT="$(mktemp -d "${TMPDIR:-/tmp}/mycelium-admin-build.XXXXXX")"
trap 'rm -rf "${OUT}"' EXIT

pnpm --dir "${ROOT}/kl-admin" exec vite build --outDir "${OUT}" --emptyOutDir

for asset in js/app.js css/style.css; do
	if ! cmp -s "${ROOT}/admin/kl/${asset}" "${OUT}/${asset}"; then
		echo "Committed admin asset is stale: admin/kl/${asset}" >&2
		exit 1
	fi
done

echo "Committed admin assets match a clean production build."
