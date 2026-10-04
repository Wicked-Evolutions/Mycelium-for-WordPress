#!/usr/bin/env bash
# Validate the final CI aggregation inputs. Missing or unfamiliar outcomes fail.
set -euo pipefail
mode="${1:?mode is required}"
classifier_job="${2:?classifier job result is required}"
classifier_output="${3:?classifier output result is required}"
shift 3

if [[ "$classifier_job" != success ]]; then
	printf '%s\n' 'CI classifier and policy job did not succeed.' >&2
	exit 1
fi
if [[ "$classifier_output" != success ]]; then
	printf '%s\n' 'CI classifier did not report success.' >&2
  exit 1
fi
case "$mode" in
  full|prose) ;;
  *) printf 'Unknown CI mode: %s\n' "$mode" >&2; exit 1 ;;
esac

# Remaining arguments are NAME=RESULT pairs. Names are fixed by ci.yml so a
# workflow edit that drops one is visible in the final check and policy tests.
# Keep this POSIX-era Bash compatible because macOS still ships Bash 3.2.
result_for() {
	local wanted="$1" pair name value
	for pair in "${pairs[@]}"; do
		name="${pair%%=*}"
		value="${pair#*=}"
		[[ "$name" != "$pair" && -n "$name" && -n "$value" ]] || { printf 'Malformed gate result: %s\n' "$pair" >&2; exit 1; }
		if [[ "$name" == "$wanted" ]]; then
			printf '%s' "$value"
			return 0
		fi
	done
	return 1
}
pairs=( "$@" )
seen='|'
for pair in "${pairs[@]}"; do
	name="${pair%%=*}"
	value="${pair#*=}"
	[[ "$name" != "$pair" && -n "$name" && -n "$value" ]] || { printf 'Malformed gate result: %s\n' "$pair" >&2; exit 1; }
	case "$value" in success|failure|cancelled|skipped) ;; *) printf 'Unknown job result: %s\n' "$value" >&2; exit 1 ;; esac
	case "$seen" in *"|$name|"*) printf 'Duplicate job result: %s\n' "$name" >&2; exit 1 ;; esac
	case "$name" in lint|php-tests|emissions|contracts|release-readiness) ;; *) printf 'Unknown job name: %s\n' "$name" >&2; exit 1 ;; esac
	seen+="$name|"
done
required=(lint php-tests emissions contracts release-readiness)
for name in "${required[@]}"; do
	result_for "$name" >/dev/null || { printf 'Missing required job result: %s\n' "$name" >&2; exit 1; }
done

if [[ "$mode" == full ]]; then
	for name in "${required[@]}"; do
		value="$(result_for "$name")"
		[[ "$value" == success ]] || { printf 'Full CI requires %s=success, got %s\n' "$name" "$value" >&2; exit 1; }
	done
else
	for name in "${required[@]}"; do
		value="$(result_for "$name")"
		[[ "$value" == skipped ]] || { printf 'Prose CI requires %s=skipped, got %s\n' "$name" "$value" >&2; exit 1; }
	done
fi
printf 'CI gate passed in %s mode.\n' "$mode"
