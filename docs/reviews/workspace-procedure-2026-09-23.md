# Workspace procedure verification — 23 September 2026

Adds read-only workspace observations and an explicit new-baseline check, with
resume/finish semantics that preserve ongoing development. No plugin behavior,
model defaults, deployment or release state is changed.

## Verification

- `PYTHONDONTWRITEBYTECODE=1 python3 tests/tools/test_development_status.py`: 18 tests passed in disposable Git repositories.
- `git diff --check`: passed.
- Read-only inspection of the existing legacy checkout detected its 59-commit lag, local changes and missing project guidance. Resume inspection preserved that state.
- A separate clean checkout at the verified remote-main commit passed the new-baseline check. This establishes source-baseline suitability only; active ownership is a separate check.
- Existing package verification is retained without duplication. Product/runtime suites were not run for this workflow-only change.

## Independent review

The configured read-only adversarial reviewer ran through the repository's
prompt-prefixed worker adapter using Astra/high in a separate context; native
custom-role selection is not claimed. Design review narrowed the mechanism to
an advisory startup hook plus explicit finish check. Implementation review found
implicit Git lazy-fetch writes, inherited Git environment overrides and invalid
hook paths. These were fixed with regression coverage.

The independent recheck found no remaining findings and returned **ready for
founder review**. It verified the fixes and bounded read-only cases. The full
fixture suite could not run in that reviewer's read-only sandbox; the 18-test
result is principal-owned evidence.

## Activation and ongoing work

The repository does not automatically install hooks. On the development host,
a fixed reviewed copy was installed separately and its scoped SessionStart
definition trusted through Codex's supported hook interface, without a trust
bypass. A fresh ephemeral CLI 0.153.4 run received the correct workspace facts
and returned them without tool calls. An unrelated-directory invocation of the
installed script returned empty output. This verifies CLI delivery on that
host, not every client/version or already-running session.

The lightweight Luna canary was rejected as unavailable to that CLI account;
the disclosed substitute was the known-working Astra model at low effort.
Workers using `--ignore-user-config` still require the explicit check.

Existing active development checkouts and test installations remain in place.
The ongoing product sprint is not completed or published by this change.
Historical-work reconciliation, any cleanup and deliberate checkout migration
are separate recovery steps; no original workspace was removed or switched.
