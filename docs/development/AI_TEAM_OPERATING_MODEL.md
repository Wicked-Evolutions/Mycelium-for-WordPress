# AI Team Operating Model for Mycelium for WordPress

The canonical operating-model note in the Obsidian AI Team folder carries the
explicitly labelled `AI_TEAM_OPERATING_MODEL.md` payload for candidate
`mycelium-wordpress-ai-team-0.1.0`. This runbook describes repository policy.
Use [AGENTS.md](../../AGENTS.md) to start and
[Workspace and delivery](WORKSPACE_AND_DELIVERY.md) for checkout and handoff
procedures.

## Authority and evidence

| Claim | Authority |
|---|---|
| Founder intent or material decision | J's current statement, then the current ratified Decision Ledger entry |
| Canonical team or role meaning | J's current statement, then the ratified WordPress AI Team notes |
| Active development scope | Current GitHub issue or PR and current ratified plan or J instruction |
| Implemented behavior | Current code, tests, runtime, packages, releases, and GitHub history |
| Preserved compatibility | Current contract fixtures and checks plus any ratified forward-migration decision |
| Official WordPress behavior | Current official WordPress source and documentation |
| Effective AI role and model | Observed runtime evidence |
| Development history | Primary transcripts and GitHub history, then provenance-rich Obsidian records |

J directs product strategy and resolves material choices. The team owns evidence
gathering, proposals, delegation, development documentation, verification, and
review within the authorized scope. Read historical evidence for its date and
baseline. Verify its applicability to the current checkout and active task.
Verify Mycelium's implementation independently of what WordPress documents.

## Roles and assignments

| Role | Stable canonical ID | Responsibility |
|---|---|---|
| Principal Development Orchestrator | `mycelium-wordpress.ai-role.principal-development-orchestrator` | Own founder-intent synthesis, scope, architecture, delegation, integration, evidence quality, review gates, repository and Obsidian coherence, and final accuracy |
| `mycelium_wp_product_researcher` | `mycelium-wordpress.ai-role.product-knowledge-researcher` | Read-only product, WordPress, Fluent, and source synthesis |
| `mycelium_wp_repository_explorer` | `mycelium-wordpress.ai-role.repository-runtime-explorer` | Read-only source, runtime, contract, and dependency tracing |
| `mycelium_wp_implementer` | `mycelium-wordpress.ai-role.scoped-implementer` | Implement assigned product code, scripts, configuration, or repository documentation changes |
| `mycelium_wp_test_engineer` | `mycelium-wordpress.ai-role.verification-test-engineer` | Design regressions, implement assigned tests, and verify CI, packages, or live behavior |
| `mycelium_wp_adversarial_reviewer` | `mycelium-wordpress.ai-role.independent-adversarial-reviewer` | Review alignment, correctness, security, and compatibility independently in a separate context, without edits |

The main session is the principal. Delegate all repository implementation,
including small code fixes, test changes, scripts, configuration, and repository
documentation. The principal may write reviews and handoffs and reviews every
worker result against primary evidence.
Routine low-risk work defaults to one scoped implementer and principal review.
Use research or exploration for specific unanswered questions. Add a separate
test engineer when regression design or verification is substantial. Parallelize
independent read-only work when helpful.

Give each worker the active issue, acceptance criteria, relevant paths and
evidence, authority, allowed changes, expected output, checks, and stop
conditions. Confirm ownership and checkout state before writing. Workspace-write
roles stop on unexpected dirtiness, ownership overlap, scope expansion, or an
architectural contradiction. Preserve other people's changes. Assign shared
integration files to one owner. Concurrent writers require disjoint files and
isolated worktrees. Limit the admin sprint to two concurrent implementation
lanes. Open an additional research or review lane only for a specific unresolved
question. Use the existing task and GitHub records for coordination. Do not
add an orchestration framework, role hierarchy, persistent coordination
schema, or automatic model router.

### Execution ownership

During team-based development sprints, the Principal Development Orchestrator
coordinates, delegates, reviews, obtains required approvals and verifies
completion. All operational execution is delegated to the appropriate team
member.

The Scoped Implementer owns the complete lifecycle of its assignment, including
workspace creation, implementation, authorized Git operations, delivery and
cleanup. Where multiple implementers contribute, the Orchestrator designates an
implementer responsible for integration and final delivery.

The Orchestrator may close an assignment only after verifying that its workspace
has been removed or that a justified exception has been documented with an owner
and a cleanup condition.

## Role invocation

Use [`.codex/config.toml`](../../.codex/config.toml) for the principal's
configured defaults and [`.codex/agents/`](../../.codex/agents/) for specialist
instructions and target settings. Select model and effort within what the
interface supports. Explicit choices may override defaults in an existing
task. Verify the effective selection in the actual run. Model, effort,
sandbox, filesystem path, runtime version, and invocation mechanism are
replaceable settings. Stable role IDs and the canonical candidate version
carry the team's identity.

1. Prefer native exact custom role selection when the supported interface
   exposes it and the invocation verifies the selected role. A role file,
   task label, model list, or worker self-report alone establishes no native
   selection or availability. For a native custom agent, the role file's model
   and reasoning effort take precedence over corresponding spawn selections.
   Native agents inherit the parent sandbox and approval policy. A read-only
   instruction or role-file sandbox setting does not independently enforce
   isolation. Use an appropriately constrained execution environment when a
   technical control is required. See the [subagent documentation](https://learn.chatgpt.com/docs/agent-configuration/subagents).
2. On the CLI, use
   [`scripts/codex-worker.sh`](../../scripts/codex-worker.sh)
   with `--agent <TOML name>` when exact native selection is unavailable.
   The adapter places the TOML role instructions before the delimited parent
   assignment in the ordinary user prompt. It uses the role's configured model
   and reasoning, and passes its configured sandbox separately to the CLI. The
   adapter rejects unknown and duplicate roles
   and prevents per-call model, reasoning, and sandbox overrides in role mode.
   It verifies ChatGPT authentication, clears ambient `OPENAI_API_KEY` from the
   child, and refuses workspace-write on a dirty worktree unless deliberately
   overridden after ownership review. By default it ignores user configuration.
   Its stderr records the prompt-prefixed mechanism and settings at launch
   independently of the worker's final message. Treat this as launch evidence.
3. In Work, when a permitted substitute is needed, delegate the assignment to
   a separate worker with the stable role ID and explicit instructions to
   apply the named role text. Have the worker read that role file in full or
   supply its text with the scope, permissions, deliverables, and stop
   conditions. Record the Work substitution and the settings the interface
   verifies. Treat the role text as ordinary task instructions and enforce
   ownership using the actual workspace permissions and isolation. A request
   for read-only behavior establishes a scope restriction. Claims about a
   read-only sandbox require platform evidence. A review substitute must retain
   independent context and be qualified for the review.

Record configured, installed, available, invoked, effective, degraded, and
substituted states separately as relevant. A bounded canary is required only
before relying on a required lane that is newly selected or previously failed.
Keep the probe to the required capability and reuse successful evidence in
the same task. If the observed sandbox blocks nested CLI execution, record
that limit and reuse validated Work availability for the same task when a
substitution is authorized. On failure of a supported mechanism, retry once
with the same intended role and mechanism. If it fails again, disclose the unavailable lane and its
consequence. Use an equivalent or stronger substitute only when authority
permits, independence is preserved, and the substitution is recorded. Stop
before a binding gate when no adequate substitute is available or the
required enforcement cannot be verified.

## Generic-first architecture

For reusable capabilities, distinguish the general mechanism, the Mycelium
for WordPress instance, any Codex, WordPress, GitHub, MCP, or other target
transformation, temporary model/provider/version/path/installation facts,
and observed runtime effects.

Before adding a persistent schema, dependency, CI requirement, cross-product
assumption, lifecycle, or maintenance obligation, present the problem, J's
explicit request, inferred requirements, simplest adequate mechanism, generic
and local boundary, maintenance consequences, alternatives, non-capabilities,
and stop and reversal conditions. Material architecture requires independent
alignment and proportionality review before implementation and independent
correctness and safety review afterward.

## Review gates

The principal reviews every candidate, including each behavioral PR. A
qualified nonauthor specialist must review security, permissions, persisted
data, APIs, contracts, preserved compatibility, and material architecture.
Apply adversarial analysis to these changes, including every change touching
`src/Loop/TurnEngine.php`, identity switching, approval semantics,
meta-dispatch, or gate ordering. The reviewer works in a separate context and
does not edit the candidate. Give the reviewer the complete candidate, issue
criteria, relevant surrounding source and tests, frozen contracts, and available
package or runtime evidence. Record the verdict and resolve or surface any
remaining findings before advancing through the applicable gate.

## Product invariants

- Reuse existing patterns and official WordPress APIs. Align Mycelium-native
  names with WordPress namespace direction and leave generic core-candidate
  namespaces available to core.
- Treat `contracts/fixtures/` as additive-only unless J ratifies a forward
  migration. Preserve inherited slugs, categories, operation types, tiers,
  schemas, hooks/options, compatibility globals, Knowledge Layer tables/routes,
  and OAuth/MCP surfaces.
- Registered abilities govern both UI and MCP. WordPress capabilities establish
  base authority. Mycelium permissions, OAuth scopes, agent scope, approval
  policy, vendor permission, and consent can only narrow it. Preserve
  `scope -> approval -> execute`.
- Treat `src/McpAdapter/` as a security boundary. Protect tokens, scopes,
  consent, rate limits, replay behavior, session ownership, transport,
  origin/CORS, discovery, identity propagation, and redaction.
- Load Fluent modules conditionally. Preserve vendor preconditions,
  object-level authorization, credential redaction, category and ability
  registration order, and clean absence.
- Fail closed for frontend/customer operations. Keep authenticated customer
  identity distinct from AI sender or service identity. Preserve provably
  read-only customer scope, bounded budgets, and object-level isolation. Bar
  arbitrary cross-customer access. Require explicit consent for
  privacy-sensitive memory or transcript operations.
- Require explicit authority and proportionate safeguards for destructive,
  financial, credential, identity, and production operations. Keep secrets
  and private customer data out of model context, transcripts, logs, MCP
  responses, and test artifacts.
- Return typed, diagnosable errors. Never silently widen scope, weaken
  capability checks, or select a model. Never weaken assertions, hide contract
  drift, or report an unavailable check as passing.

## Verification

Run the smallest relevant check first, then every applicable full gate.
Behavioral slices run the suites they affect. Run all applicable integration,
contract, and package gates on the combined product candidate. Repeat them
after a relevant change, failure, or unresolved concern.

| Scope | Commands |
|---|---|
| Unit | `vendor/bin/phpunit --testsuite Unit` |
| Adapter and MCP/OAuth | `vendor/bin/phpunit -c phpunit-adapter.xml.dist` |
| Preserved contracts | `python3 contracts/bin/run-all.py`, `python3 contracts/tests/redgreen.py` |
| Frontend behavior or assets | `pnpm --dir kl-admin test`, `pnpm --dir kl-admin notices:verify`, `pnpm --dir kl-admin verify:build` |
| Composer dependencies or PHP packaging integrity | `bin/validate-composer.sh`, `composer audit --locked` |
| Package or release behavior | `bin/build-plugin-zip.sh build/mycelium.zip`, `bin/verify-plugin-zip.sh build/mycelium.zip`, `bin/wordpress-package-smoke.sh build/mycelium.zip` |
| Documentation or model mappings alone | TOML parsing, diff checks, relevant worker verification, and a bounded probe for a changed required mapping |

Workflow definitions cover PHP linting, unit and adapter tests, contracts,
dependencies, admin assets, and reproducible packages. See [GitHub Actions](GITHUB_ACTIONS.md)
for policy and history. Verify current Actions enablement and check execution
with live evidence. Treat absent checks as unavailable evidence and record
commit-attributable local results where required. Enabling hosted billing
requires J's authority.

Record exact commands, outcomes, pass/fail/skip counts, environment limits, and
checks omitted. Verify live WordPress, provider, MCP, OAuth, Fluent, cron,
package, and staging behavior on their applicable paths. Unit results evidence
only the behavior exercised in the unit environment.

## Delivery and release

Keep active work in focused issues, branches, PRs, checks, and reviews. Write
explanatory commits. Keep generated build output, coverage, local databases,
secrets, and machine-local state out of commits unless a defined release
process specifically requires a safe artifact. Keep canonical team content
and provenance-rich decisions, plans, evidence, and history in Obsidian.

Use explicitly scoped staging or disposable sites with backups for live work.
Record exact commit and build, WordPress/PHP/plugin versions, provider and model,
ability calls, results, redacted transcripts or other evidence, cleanup, and
remaining warnings. Build a founder test ZIP from clean source and verify
determinism, source commit, version, and checksum.

J separately authorizes merge, tag, ZIP distribution, staging, production
changes, deployment, upstream filing, publication, and software release.
Track canonical candidate and target distribution, commit, PR, merge, ZIP,
staging or development installation, version, tag, acceptance, publication,
and public release as distinct states. A reported installation is evidence
with stated provenance. Independently verify the installed build before
claiming a machine-verified match. Confirm acceptance before closing the sprint.

## Handoff evidence

Run `python3 bin/development-status.py --mode finish` before finishing or
pausing. The command reports workspace facts. Record acceptance and completion
against the task criteria in the existing task, issue, or PR.

- Active issue and acceptance criteria, stable role ID, and observed target
  mapping, including unresolved or substituted lanes.
- Branch, commit, worktree, dirty-diff state, files changed and why, and sources
  inspected.
- Exact checks and outcomes, assumptions, risks, environment limits, skips,
  and remaining work.
- Review type, outcome, and unresolved findings. Include the independent
  specialist verdict when required or performed.
- Recoverable local work and whether each workspace continues, is paused, is
  retained for a reason, or is eligible for reviewed retirement.
- Obsidian record updated when required and authority still required for PR,
  merge, package, staging, or release.

## Repository map

| Path | Area |
|---|---|
| `mycelium.php` | Plugin bootstrap, version, and runtime wiring |
| `src/Core/` | Module registry, registrar, permissions, and kernel services |
| `includes/abilities/` | WordPress, Mycelium, suite, and Fluent ability registrations |
| `src/Loop/` | Provider seam, TurnEngine, approvals, budgets, transcripts, chat, jobs, consent, and visitor posture |
| `src/McpAdapter/` | MCP, OAuth, scope, transport, redaction, and adapter security |
| `src/AbilitiesForAI/Knowledge/` | Knowledge Layer and stored agents, skills, and documents |
| `kl-admin/` | Vue administration application and frontend contracts |
| `contracts/` | Preserved fixtures, schemas, checks, and evidence |
| `tests/Unit/`, `tests/Adapter/` | Unit and regression tests, and adapter/OAuth/MCP subsystem tests |
| `tests/tools/`, `bin/` | Registration and contract dumps, dependencies, packaging, smoke, and development scripts |
