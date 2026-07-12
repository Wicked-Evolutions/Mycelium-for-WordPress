#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"

if [[ ! -f "${ROOT}/composer.lock" ]]; then
	echo "composer.lock is required for reproducible development and release builds." >&2
	exit 1
fi

composer validate \
	--working-dir="${ROOT}" \
	--strict \
	--check-lock \
	--no-check-publish
