# AI Team Operating Model for Mycelium for WordPress

This is the repository/Codex runbook for the candidate WordPress-local AI Team
release `mycelium-wordpress-ai-team-0.1.0`. It is a target distribution, not the
canonical source of role semantics. The canonical operating model is
`mycelium-wordpress.ai-team.operating-model`; target mappings and observed
runtime effects remain replaceable evidence.

## Topology and authority

The main session is the Principal Development Orchestrator. It owns integration
and remains accountable for every delegated result. The five specialist target
roles are:

| Target name | Canonical role ID | Target mapping |
|---|---|---|
| `mycelium_wp_product_researcher` | `mycelium-wordpress.ai-role.product-knowledge-researcher` | `gpt-5.6-luna`, medium, read-only |
| `mycelium_wp_repository_explorer` | `mycelium-wordpress.ai-role.repository-runtime-explorer` | `gpt-5.6-luna`, medium, read-only |
| `mycelium_wp_implementer` | `mycelium-wordpress.ai-role.scoped-implementer` | `gpt-5.6-terra`, high, workspace-write |
| `mycelium_wp_test_engineer` | `mycelium-wordpress.ai-role.verification-test-engineer` | `gpt-5.6-terra`, high, workspace-write |
| `mycelium_wp_adversarial_reviewer` | `mycelium-wordpress.ai-role.independent-adversarial-reviewer` | `gpt-5.5`, high, read-only, separate context |

The target name, model, reasoning effort, sandbox, filesystem path, Codex
version, and invocation mechanism do not define canonical role meaning. File
presence proves only configured intent. Record these evidence states separately:
configured, installed, available, invoked, effective, degraded, substituted,
merged, and released.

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

Start each task by inspecting Git status, branch, HEAD, worktrees, existing
changes, the active issue/PR, and minimum relevant canonical sources. Define the
goal, non-goals, acceptance criteria, authority, assigned paths, risks, tests,
and stop conditions before a writer starts.

Concurrent writers use disjoint ownership and separate worktrees based on the
current `origin/main`:

```bash
git fetch origin
git worktree add ../mycelium-<task> -b <type>/<task> origin/main
```

No role overwrites or reverts another person's changes. Workspace-write roles
stop on unexpected dirtiness or ownership overlap. The implementer changes only
assigned behavior; the test engineer changes only assigned tests or verification
surfaces; the reviewer never edits during an independent pass.

## Review and availability gates

Use an independent pre-implementation alignment review for material persistent
architecture. It checks problem fit, founder intent, generic/local boundary,
maintenance cost, alternatives, non-capabilities, and stop conditions.

After implementation, use independent adversarial review for correctness,
security, compatibility, and sufficiency of evidence. The implementer does not
certify its own work, and the principal's own second look is not independent.
For security- or contract-sensitive changes, give the reviewer the complete
candidate plus surrounding source, tests, frozen contracts, issue criteria, and
package/runtime evidence.

Before relying on an advisor or reviewer lane, run a bounded availability canary.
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

Unit evidence does not prove a real WordPress, provider, MCP, OAuth, Fluent,
cron, package, or staging path. Never weaken assertions, hide contract drift,
widen authority, or claim an unavailable check passed.

## Handoff evidence

Every handoff records the canonical role ID and target mapping; branch, commit,
worktree, and dirty-diff state; sources/files inspected or changed; exact checks
and outcomes; assumptions, risks, substitutions, and checks not run; review
verdict and unresolved findings; and remaining founder authority. Keep canonical
release, target distribution, PR, merge, package, staging, tag, and software
release as separate states.
