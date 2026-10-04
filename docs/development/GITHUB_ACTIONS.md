# GitHub Actions verification policy

Issue [#109](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/issues/109)
uses one event-owning workflow: `ci.yml` runs for pull requests to `main`,
pushes to `main`, and explicit manual runs. `contracts.yml` and
`release-readiness.yml` are reusable components and do not subscribe to events.
This prevents a feature branch push plus its pull request from duplicating the
same full verification.

The change classifier is intentionally fail-closed. Only additive or modified
Markdown below `docs/`, plus the root governance file `AGENTS.md`, select
`prose` mode. New or unknown operational paths, mixed changes, renames,
deletions, operational Markdown, missing revisions, diff errors, empty diffs,
first pushes, and manual runs all select `full` mode. The classifier still runs pinned actionlint and its own
subprocess regression suite in every mode. The stable **CI gate** accepts full
mode only when every required named job succeeds, and prose mode only when all
expensive jobs are explicitly skipped; failures, cancellations, missing
outputs, and unfamiliar statuses fail the gate.

A full run expands to eleven jobs: one classifier/policy job, PHP lint, four
combined PHP unit-and-adapter matrix jobs, one consolidated emissions job, one
contract harness job, frontend dependencies, package smoke, and the final CI
gate. The emission job preserves the seven previous registration sequences as
separate named steps. The contract harness runs once and retains both its full
fixture check and red/green proof. Frontend dependency validation and the
deterministic ZIP/WordPress smoke remain in reusable release readiness, which
begins only after lint, all PHP matrix work, emissions, and contracts succeed.

The package archive is uploaded for seven days only for a `main` push or a
manual run. Pull-request packages are still built, verified, and smoke-tested
without storage. Workflow actions are immutable SHA references with read-only
contents permissions and checkout disables persisted credentials. The local and
CI actionlint wrapper downloads a specific upstream archive only after its
hard-coded SHA-256 matches; changing that pin requires updating all supported
platform hashes together.

GitHub Actions was disabled for this private repository when this policy was
created, so its initial local checks did not establish hosted run status,
duration, billing, or branch-protection configuration. Studio OAuth acceptance
is a distinct local runtime gate and is not replaced by this workflow policy.

The design uses job-level conditions rather than workflow-level path filters so
the final workflow check is always created and can report skipped expensive
work honestly. See GitHub's [workflow syntax
reference](https://docs.github.com/en/actions/reference/workflows-and-actions/workflow-syntax)
and [concurrency guidance](https://docs.github.com/en/actions/how-tos/write-workflows/choose-when-workflows-run/control-workflow-concurrency): pull-request
runs share a PR-number group and cancel superseded work, while main and manual
runs use a unique run identifier because a shared group can replace a pending
run even when cancellation is false. Immutable action SHAs, read-only token
permissions, and no secret inheritance follow GitHub's [secure-use
guidance](https://docs.github.com/en/actions/reference/security/secure-use).

No billing limit, spend control, or branch rule is configured by this change.
GitHub's [Actions billing
reference](https://docs.github.com/en/billing/concepts/product-billing/github-actions)
governs any future private-repository usage. A current private-Free API 403 is
not evidence that no branch protection exists, so the workflow does not claim
that a missing hosted check will block or permit a merge.

## Hosted runtime pin maintenance

The first hosted run warned that the prior GitHub-owned action revisions use a
deprecated Node 20 runtime. The workflows pin their reviewed Node 24-compatible
revisions by full commit SHA: `actions/checkout` v7.0.1
(`3d3c42e5aac5ba805825da76410c181273ba90b1`), `actions/setup-node` v7.0.0
(`820762786026740c76f36085b0efc47a31fe5020`), `actions/setup-python` v7.0.0
(`5fda3b95a4ea91299a34e894583c3862153e4b97`), and `actions/upload-artifact`
v7.0.1 (`043fb46d1a93c77aae656e7c1c64a875d1fc6a0a`). `pnpm/action-setup`
v6.1.0 (`ea17c68df8912ef543352723c149a84f56e3d413`) also uses Node 24 while
preserving its existing pnpm `10.32.1` input and the separate frozen install
and setup-node cache. Update a pin only after reviewing the official action
metadata and preserving the existing workflow inputs, permissions, graph,
cache settings and artifact behavior.

Actions is enabled with the existing organization Free-plan zero-dollar stop
and alerts preserved. Repository logs retain for 30 days and workflow package
artifacts for seven. Private-Free branch-protection APIs remain unavailable to
this setup, so a successful CI gate reports workflow evidence but does not
establish platform-enforced merge blocking. These facts do not authorize paid
billing, a release, deployment, or a change to repository security policy.

## Composer build-tool pin

Hosted log review identified Composer 2.9.2's token-handling advisory
`GHSA-f9f8-rm49-7jv2`; the setup action's authentication mitigation is not a
substitute for updating the executable. Composer 2.10.3 supersedes that old
auth-disable mitigation, so the setup action resumes its normal authentication
behavior under the existing defaults. The package workflow uses Composer 2.10.3,
selected because it includes later Composer security fixes beyond the first
2.9.8 token patch while preserving the existing `--prefer-dist` install and
strict audit behavior. Its package builder is pinned to the official
multi-architecture index digest
`composer@sha256:af98f42dfff7c68ba8d53c2164fd9fde1087b7d449514baa38c418b1f6bc4bac`.
The reviewed AMD64 child digest is
`bdd249749908be12facc9dec72e19704371bb893f96dff3e024ec89528a5a08d`; the
ARM64 child is
`6b0fbf488bd5f441362f6e9a67daf63f55f9fba8e5670e7292408150669d6171`.
`bin/build-plugin-zip.sh` enforces the same exact Composer version, so a
mismatched builder fails before packaging. Dependency locks, product runtime,
and audit thresholds remain outside this maintenance update. No new credentials
or permission settings are introduced.
