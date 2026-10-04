#!/usr/bin/env bash
set -euo pipefail
root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
classifier="$root/bin/ci-classify-changes.py"
gate="$root/bin/ci-verify-gate.sh"
tmp="$(mktemp -d "${TMPDIR:-/tmp}/mycelium-ci-policy.XXXXXX")"
trap 'rm -rf "$tmp"' EXIT
if [[ "${CI_POLICY_HOSTED_CHILD:-}" != 1 ]]; then
  inherited_output="$tmp/inherited-github-output"
  printf 'sentinel\n' > "$inherited_output"
  CI_POLICY_HOSTED_CHILD=1 GITHUB_OUTPUT="$inherited_output" "$0"
  [[ "$(cat "$inherited_output")" == sentinel ]] || { printf '%s\n' 'Policy test polluted inherited GITHUB_OUTPUT.' >&2; exit 1; }
fi
cd "$tmp"
git init -q
git config user.email ci-policy@example.test
git config user.name ci-policy
mkdir -p docs src tests .github
printf 'base\n' > docs/guide.md
git add . && git commit -qm base
base="$(git rev-parse HEAD)"

classify() {
  local event="$1" before="$2" after="$3"
  env -u GITHUB_OUTPUT CI_EVENT_NAME="$event" CI_BASE_SHA="$before" CI_HEAD_SHA="$after" "$classifier"
}
expect_mode() {
  local expected="$1" event="$2" before="$3" after="$4"
  output="$(classify "$event" "$before" "$after")"
  grep -qx "mode=$expected" <<<"$output"
  grep -qx 'result=success' <<<"$output"
}
commit_change() {
  local path="$1" text="$2"
  mkdir -p "$(dirname "$path")"
  printf '%s\n' "$text" > "$path"
  git add -A && git commit -qm "change $path"
  git rev-parse HEAD
}

docs_head="$(commit_change docs/guide.md docs)"
expect_mode prose pull_request "$base" "$docs_head"
mixed_head="$(commit_change src/plugin.php source)"
expect_mode full pull_request "$docs_head" "$mixed_head"
test_head="$(commit_change tests/example.php test)"
expect_mode full pull_request "$mixed_head" "$test_head"
config_head="$(commit_change composer.json config)"
expect_mode full pull_request "$test_head" "$config_head"
operational_md_head="$(commit_change README.md operational)"
expect_mode full pull_request "$config_head" "$operational_md_head"
unknown_head="$(commit_change new/path.txt unknown)"
expect_mode full pull_request "$operational_md_head" "$unknown_head"
# Renames are forced to delete/add by --no-renames, hence both directions fail closed.
git mv docs/guide.md outside.md && git commit -qm rename-out
rename_out="$(git rev-parse HEAD)"
expect_mode full pull_request "$unknown_head" "$rename_out"
git mv outside.md docs/guide.md && git commit -qm rename-in
rename_in="$(git rev-parse HEAD)"
expect_mode full pull_request "$rename_out" "$rename_in"
git rm docs/guide.md >/dev/null && git commit -qm delete
deleted="$(git rev-parse HEAD)"
expect_mode full pull_request "$rename_in" "$deleted"
expect_mode full workflow_dispatch "$base" "$docs_head"
expect_mode full push "$(printf '0%.0s' {1..40})" "$docs_head"
expect_mode full pull_request '' "$docs_head"
expect_mode full pull_request "$docs_head" "$docs_head"
expect_mode full pull_request missing "$docs_head"
expect_mode full pull_request HEAD "$docs_head"
# A controlled wrapper verifies a real git-diff subprocess failure stays full.
cat > "$tmp/git-fail-diff" <<'EOF'
#!/usr/bin/env bash
if [[ "$1" == diff ]]; then exit 1; fi
exec git "$@"
EOF
chmod +x "$tmp/git-fail-diff"
diff_error_output="$(env -u GITHUB_OUTPUT CI_GIT_BIN="$tmp/git-fail-diff" CI_EVENT_NAME=pull_request CI_BASE_SHA="$base" CI_HEAD_SHA="$docs_head" "$classifier")"
grep -qx 'mode=full' <<<"$diff_error_output"
grep -qx 'reason=diff-error' <<<"$diff_error_output"
# Simulate the hosted GITHUB_OUTPUT contract separately from command-capture.
runner_output="$tmp/github-output"
CI_EVENT_NAME=pull_request CI_BASE_SHA="$base" CI_HEAD_SHA="$docs_head" GITHUB_OUTPUT="$runner_output" "$classifier"
grep -qx 'mode=prose' "$runner_output"
grep -qx 'result=success' "$runner_output"
"$gate" prose success success lint=skipped php-tests=skipped emissions=skipped contracts=skipped release-readiness=skipped >/dev/null
"$gate" full success success lint=success php-tests=success emissions=success contracts=success release-readiness=success >/dev/null
for bad in \
  "prose success success lint=success php-tests=skipped emissions=skipped contracts=skipped release-readiness=skipped" \
  "full success success lint=success php-tests=failed emissions=success contracts=success release-readiness=success" \
  "full success success lint=success php-tests=cancelled emissions=success contracts=success release-readiness=success" \
  "full success success lint=success php-tests=skipped emissions=success contracts=success release-readiness=success" \
  "full success success lint=success php-tests=success emissions=success contracts=success" \
  "full failure success lint=success php-tests=success emissions=success contracts=success release-readiness=success" \
  "full success failure lint=success php-tests=success emissions=success contracts=success release-readiness=success" \
  "full success success lint=success php-tests=unknown emissions=success contracts=success release-readiness=success" \
  "full success success lint=success lint=success php-tests=success emissions=success contracts=success release-readiness=success" \
  "full success success lint=success php-tests=success emissions=success contracts=success release-readiness=success unexpected=failure"; do
  if "$gate" $bad >/dev/null 2>&1; then
    printf 'gate unexpectedly accepted: %s\n' "$bad" >&2
    exit 1
  fi
done
printf 'CI policy tests passed.\n'
