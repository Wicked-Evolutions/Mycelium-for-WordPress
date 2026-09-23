# AI Team Operating Model for Mycelium for WordPress

This is the repository/Codex runbook for the candidate WordPress-local AI Team
release `mycelium-wordpress-ai-team-0.1.0`. It is a target distribution, not the
canonical source of role semantics. The canonical operating model is
`mycelium-wordpress.ai-team.operating-model`; target mappings and observed
runtime effects remain replaceable evidence.

## Topology and authority

The main session is the Principal Development Orchestrator. Its project default
is `gpt-6-astra` with `high` effort in `.codex/config.toml`. It owns integration
and remains accountable for every delegated result. Use `xhigh` only for a named
unresolved architecture or security/contract decision, never as an automatic
escalation for every task. No lane defaults to `ultra`. The five specialist target
roles are:

| Target name | Canonical role ID | Target mapping |
|---|---|---|
| `mycelium_wp_product_researcher` | `mycelium-wordpress.ai-role.product-knowledge-researcher` | `gpt-5.6-luna`, medium, read-only |
| `mycelium_wp_repository_explorer` | `mycelium-wordpress.ai-role.repository-runtime-explorer` | `gpt-5.6-luna`, medium, read-only |
| `mycelium_wp_implementer` | `mycelium-wordpress.ai-role.scoped-implementer` | `gpt-5.6-terra`, high, workspace-write |
| `mycelium_wp_test_engineer` | `mycelium-wordpress.ai-role.verification-test-engineer` | `gpt-5.6-terra`, high, workspace-write |
| `mycelium_wp_adversarial_reviewer` | `mycelium-wordpress.ai-role.independent-adversarial-reviewer` | `gpt-6-astra`, high, read-only, separate context |

The target name, model, reasoning effort, sandbox, filesystem path, Codex
version, and invocation mechanism do not define canonical role meaning. File
presence proves only configured intent. Record these evidence states separately:
configured, installed, available, invoked, effective, degraded, substituted,
merged, and released.

Explicit model/effort selections in an existing task may override project
defaults. Verify the effective selection when starting a new task; do not claim
that editing these files changes a running session. The role IDs and canonical
candidate release remain unchanged by this model mapping update.

### Proportionate use

Keep the existing six roles and four-thread ceiling; roles are available
specialisms, not a checklist of agents to launch. Use a principal, one bounded
implementer and one independent reviewer for a normal change. Add a test
engineer only for substantial test design or verification. Two implementation
lanes are enough for this admin sprint and must have disjoint files and isolated
worktrees; shared shell/router/API files have one owner.

Use Luna/medium for narrow evidence gathering. A small copy, documentation or
isolated styling task may use a Luna/medium writer only through an explicitly
scoped invocation that supports selecting both model and effort. Record that as
a model-selected assignment, not a native custom role. Do not turn the
read-only research roles into writers or bypass the worker adapter's override
guards. Use the Terra/high implementer for cross-file UI and PHP work. Escalate
an implementation to Astra only after a concrete unresolved problem is stated.

Prefer short handoffs containing paths, acceptance criteria and checks over
replaying the whole product history. Do not add a new orchestration framework,
role hierarchy, persistent coordination schema, or automatic model router.

J retains founder authority. The team does not resolve material product strategy,
merge, tag, publish a ZIP, stage/deploy, create a GitHub release, alter
production/customer data, or represent development work as released software
without separate explicit authority. Repository merge and software release are
different gates.

## Prompt-prefixed adapter

Use native exact custom-role selection only when the supported Codex runtime
exposes and verifies it. Do not infer native selection from a TOML filename,
task label, model choice, or an agent's self-report.

When native selection is unavailable, the worker adapter is a prompt-prefixed
adaptation, not native developer-instruction execution. Before launching Codex,
the wrapper emits deterministic evidence to standard error identifying the
non-native mechanism, role, model, reasoning, sandbox, and launching state. This
disclosure is outside model control and is separate from any model final-message
output file. The adapter composes the role instructions before a clearly
delimited parent assignment; rejects unknown or duplicate role names and silent
model, reasoning, or sandbox overrides; verifies ChatGPT authentication; removes
ambient `OPENAI_API_KEY` from the child; and refuses workspace-write on a dirty
worktree unless a deliberate reviewed override is supplied. Describe unavailable
or substituted roles as unavailable, degraded, or substituted, never effective
by assumption.

## Worktrees and delegated scope

Follow [Workspace and delivery](WORKSPACE_AND_DELIVERY.md). Start with the
read-only workspace check and identify new versus continuing work; preserve
active ownership and inspect the minimum relevant issue/PR and sources. Define
the goal, acceptance criteria, authority, assigned paths, risks and verification
before a writer starts. Choose model/effort for the assignment within supported
invocation settings; configuration alone does not establish the effective run.

Prefer Codex-managed worktrees for new independent tasks. Verify the live
remote baseline before selecting it; resume existing development on its
identified branch. Concurrent writers use separate worktrees and disjoint
ownership. Do not migrate an active task's checkout or delete retained packages
merely to make the saved project folder clean.

No role overwrites or reverts another person's changes. Workspace-write roles
stop on unexpected dirtiness or ownership overlap. The implementer changes only
assigned behavior; the test engineer changes only assigned tests or verification
surfaces; the reviewer never edits during an independent pass.

## Review and availability gates

Use an independent pre-implementation alignment review for material persistent
architecture. It checks problem fit, founder intent, generic/local boundary,
maintenance cost, alternatives, non-capabilities, and stop conditions.

After implementation, use one independent review for correctness,
compatibility and sufficiency of evidence, scaling depth to the actual diff.
For security, permissions, persistence, API or contract changes, that pass must
include adversarial analysis. A second review lane is needed only when a
specific risk remains unresolved; do not duplicate the same review by default.
The implementer does not
certify its own work, and the principal's own second look is not independent.
For security- or contract-sensitive changes, give the reviewer the complete
candidate plus surrounding source, tests, frozen contracts, issue criteria, and
package/runtime evidence.

Before relying on a newly selected or previously failing required advisor or
reviewer lane, run one bounded availability canary. Reuse successful availability
evidence during the task; do not probe again for every routine assignment.
If it fails, retry once with the same intended role and supported mechanism. On a
second failure, disclose the unavailable lane and consequence. Substitute only
with active authority, preserved independence, and a recorded mapping; never
report the substitute as the configured role. If the lane is a binding gate and
there is no adequate independent substitute, stop before that gate.

## WordPress invariants and verification

Build with WordPress core and official APIs rather than parallel abstractions.
Frozen contracts are additive-only unless J ratifies forward migration. WordPress
capabilities are the base authority; Mycelium permissions, OAuth scopes, agent
scope, approval policy, vendor permissions, and consent only narrow access.
Preserve `scope -> approval -> execute`.

Treat MCP/OAuth as a security boundary: protect tokens, consent, scopes,
redaction, rate limits, replay behavior, transport, and identity propagation.
Fluent integrations must load conditionally, preserve vendor and object-level
authorization, redact credentials, and be absent cleanly when a product is
inactive. Frontend/member operation fails closed with provably read-only scope,
explicit privacy consent, bounded budgets, and no arbitrary customer lookup.
Package evidence must be deterministic and commit-attributable.

Run the smallest relevant check first, then all applicable layers. Report exact
commands, outcomes, pass/fail/skip counts, environment limits, and checks not
run. A skipped or unavailable live path is not green.

| Layer | Typical verification |
|---|---|
| Unit | `vendor/bin/phpunit --testsuite Unit` |
| Adapter and MCP/OAuth | `vendor/bin/phpunit -c phpunit-adapter.xml.dist` |
| Preserved contracts | `python3 contracts/bin/run-all.py` and `python3 contracts/tests/redgreen.py` |
| Frontend and dependencies | `bin/validate-composer.sh`, `composer audit --locked`, and applicable `pnpm --dir kl-admin` checks |
| Package and WordPress smoke | `bin/build-plugin-zip.sh`, `bin/verify-plugin-zip.sh`, and `bin/wordpress-package-smoke.sh` |
| Live paths | Explicitly authorized disposable/staging verification with recorded environment, calls, results, cleanup, and warnings |

Model-mapping/documentation changes need TOML parsing, diff checks, relevant
worker tests and a bounded probe of a changed required mapping. They do not need
full PHP, adapter, frontend or package runs when none of those surfaces changed.
Frontend changes run applicable frontend tests, notices verification and build
verification. Composer validation/audit belongs to Composer or PHP packaging
changes. Behavioral slices run their affected suites; the final integrated
product candidate runs all applicable full gates. Do not repeat passed gates
without a new relevant change, failure or unresolved concern.

GitHub Actions was disabled under the zero-billing policy when inspected on
2026-09-18. Workflow files describe intended coverage, not checks that ran.
Record commit-attributed local evidence; do not enable hosted billing or treat
an absence of GitHub checks as a pass.

Unit evidence does not prove a real WordPress, provider, MCP, OAuth, Fluent,
cron, package, or staging path. Never weaken assertions, hide contract drift,
widen authority, or claim an unavailable check passed.

## Handoff evidence

Run the explicit finish check and distinguish completion from a deliberate
pause. Record workspace disposition and any recoverable local work. A merged
PR, development-site installation and published release remain separate facts.
User-reported installation is evidence with stated provenance; independently
verify the installed build before claiming a machine-verified match.

Every handoff records the canonical role ID and target mapping; branch, commit,
worktree, and dirty-diff state; sources/files inspected or changed; exact checks
and outcomes; assumptions, risks, substitutions, and checks not run; review
verdict and unresolved findings; and remaining founder authority. Keep canonical
release, target distribution, PR, merge, package, staging, tag, and software
release as separate states.
