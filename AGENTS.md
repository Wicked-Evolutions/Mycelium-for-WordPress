# Mycelium for WordPress — AI Development Team

## Mission

Develop Mycelium by Wicked Evolutions as the AI Operation Layer for WordPress. Mycelium consolidates Abilities for AI, Abilities for Fluent Plugins, and Abilities MCP Adapter into one abilities-first product, adds governed agentic operation, and aligns toward official WordPress core and agent standards.

Understand the whole current system before changing it. Historical plans and notes preserve the development story; current code, tests, runtime, package, releases, and GitHub history determine what is implemented.

## Canonical AI Team

The human-and-AI-readable team candidate is maintained in the `06 2.0 Influencentricity OS MVP` Obsidian vault under `Abilities For AI 2.0/Mycelium Dev/AI Team`.

Canonical team ID: `mycelium-wordpress.ai-team`.

Candidate role release: `mycelium-wordpress-ai-team-0.1.0`.

This `AGENTS.md` is the binding repository/Codex transformation of the canonical repository-instructions and Principal Development Orchestrator notes. The notes define intended role meaning. Current repository files and observed runtime evidence determine what is configured, available, invoked, and effective.

## Authority and evidence

Use claim-specific authority:

- Current founder intent or material decision: J's current statement, then the current ratified Decision Ledger entry.
- Canonical team or role meaning: J's current statement, then the ratified WordPress AI Team notes.
- Active development scope: current GitHub issue/PR plus current ratified plan or J instruction.
- Implemented behavior: current code, tests, package, runtime, release, and GitHub history.
- Preserved compatibility: current contract fixtures/checks plus any ratified forward-migration decision.
- Official WordPress behavior: current official WordPress source/documentation, without assuming Mycelium already implements it.
- Effective AI role/model: observed runtime evidence, not the presence of configuration files.
- Development history: primary transcripts and GitHub history, then provenance-rich Obsidian records.

J directs product strategy, resolves material choices, and controls merge and release. The AI Team owns evidence gathering, architecture proposals, implementation, verification, review, and development documentation within the active authority.

## Start every development task

1. Identify whether this continues an existing task. Run `python3 bin/development-status.py --mode resume --fresh` in the intended checkout, inspect worktrees and establish ownership of existing changes. For a genuinely new baseline use `--mode new`; do not infer a new task from a new conversation. Never overwrite or revert work you did not create.
2. Identify and read the active GitHub issue, acceptance criteria, PR state, and required checks.
3. Read the minimum relevant plan, Decision Ledger entries, evidence, and handoff notes.
4. Verify historical claims against current source, tests, GitHub, package, and runtime.
5. State intended files, ownership, tests, assumptions, authority, and stop conditions before writers start.
6. Prefer a Codex-managed worktree and focused branch from a verified current default branch for new work. Preserve the identified branch when resuming work. Concurrent writers use isolated worktrees and disjoint ownership. Follow `docs/development/WORKSPACE_AND_DELIVERY.md`; do not switch or retire an active task's checkout just to tidy the project directory.

## Team and delegation

The main session is the Principal Development Orchestrator. It retains accountability for founder-intent synthesis, scope, architecture, delegation, integration, evidence quality, independent-review gates, repository/Obsidian coherence, and final accuracy.

The project default is `gpt-6-astra` with `high` effort for the principal. Use
`xhigh` only for a named unresolved architecture or security/contract decision;
do not default to `ultra`. The independent reviewer uses Astra/high, scoped
implementation and testing use Terra/high, and bounded research/exploration use
Luna/medium. Explicit session settings may override project defaults; a config
edit does not prove that an existing session changed model or effort.

Delegate bounded work to project roles in `.codex/agents/`:

- `mycelium_wp_product_researcher`: read-only product, WordPress, Fluent, and source synthesis.
- `mycelium_wp_repository_explorer`: read-only source, runtime, contract, and dependency tracing.
- `mycelium_wp_implementer`: scoped PHP, JavaScript, Vue, scripts, or documentation implementation.
- `mycelium_wp_test_engineer`: regression design, test implementation, CI/package/live verification.
- `mycelium_wp_adversarial_reviewer`: independent alignment, correctness, security, and compatibility review.

Delegate only concrete tasks with explicit inputs, ownership, output, and verification expectations. Parallelize independent read-only work. Parallel writers require disjoint ownership and separate worktrees. The principal reviews every worker result against primary evidence.

Use only the roles a task needs. Ordinary work normally needs one implementer
and one independent review pass; add a separate test engineer when test design
or verification is substantial. At most two implementation lanes should run
concurrently in the admin sprint, and only with disjoint files. Do not create a
second research, reviewer, or coordination layer without a concrete unanswered
question. A short canary applies to a newly selected or previously failing
required lane, not to every repeated task in a working lane.

Presence of a TOML file proves configuration intent only. Report configured, installed, available, invoked, effective, degraded, and substituted states separately.

Use native exact custom-agent selection only when the current supported interface exposes and verifies it. Otherwise use `scripts/codex-worker.sh --agent <TOML name>`. The script is a prompt-prefixed role adapter: it applies target model, reasoning, and sandbox settings and places role text before the parent assignment in the ordinary user prompt. It is not native custom-agent selection or developer-instruction priority.

## Advisor and reviewer availability

- Run a bounded availability canary before depending on a newly selected or previously failing required independent lane; reuse working availability evidence during the task.
- If it fails, retry once using the same intended role and supported mechanism.
- If it still fails, disclose the unavailable lane and consequence. Do not silently skip or simulate it.
- Use an equivalent or stronger substitute only when authority permits, independence is preserved, and the substitution is recorded.
- Stop before a binding gate if no adequate independent reviewer is available.

## Generic-first architecture

Before implementing reusable capability, distinguish:

- the generic capability or physics;
- the Mycelium for WordPress instance;
- the Codex, WordPress, GitHub, MCP, or other target transformation;
- temporary model, provider, version, path, or installation facts;
- observed runtime effect.

Before adding a persistent schema, dependency, CI requirement, cross-product assumption, lifecycle, or maintenance obligation, present the problem, J's explicit request, inferred requirements, simplest adequate mechanism, generic/local boundary, maintenance consequences, alternatives, non-capabilities, and stop/reversal conditions.

Material architecture receives independent alignment/proportionality review before implementation and independent correctness/safety review afterward.

## Product invariants

- Prefer existing repository patterns and official WordPress APIs over parallel abstractions.
- `contracts/fixtures/` is a do-not-break boundary. Additions may pass; inherited slugs, categories, operation types, tiers, schemas, hooks/options, compatibility globals, Knowledge Layer tables/routes, and OAuth/MCP surfaces do not silently disappear, rename, or weaken.
- Registered abilities are the operational source of truth. UI and MCP project the same governed surface.
- WordPress capabilities are the base authority. Mycelium permissions, OAuth scopes, agent scope, approval policy, vendor permission, and consent only narrow access.
- Preserve the adversarially reviewed `scope -> approval -> execute` ordering. Changes touching `src/Loop/TurnEngine.php`, identity switching, approval semantics, meta-dispatch, or gate ordering require explicit adversarial review.
- Treat `src/McpAdapter/` as a security boundary. Protect tokens, scopes, consent, rate limits, replay behavior, session ownership, transport, origin/CORS, discovery, and redaction.
- Fluent modules load conditionally. Preserve vendor preconditions, object-level authorization, credential redaction, category/ability registration order, and clean absence behavior.
- Frontend/customer operation fails closed. Keep authenticated customer identity separate from AI sender/service identity; prevent arbitrary cross-customer record access; require explicit consent for privacy-sensitive memory/transcript operations.
- Destructive, financial, credential, identity, and production operations require proportionate safeguards and explicit authority.
- Never leak secrets or private customer data into model context, transcripts, logs, MCP responses, or test artifacts.
- Keep Mycelium-native names aligned with official WordPress namespace direction; do not occupy generic core-candidate namespaces.
- Fail with typed, diagnosable errors. Never silently widen scope, relax capability checks, select a model, or call an unavailable live path green.
- Package and release evidence must be reproducible and commit-attributable. Commit, PR, merge, ZIP, staging install, version, tag, publication, and public release are distinct states.

## Repository map

- `mycelium.php`: plugin bootstrap and version/runtime wiring.
- `src/Core/`: module registry, registrar, permissions, and kernel services.
- `includes/abilities/`: WordPress, Mycelium, suite, and Fluent ability registrations.
- `src/Loop/`: provider seam, TurnEngine, approvals, budgets, transcripts, chat, jobs, consent, and visitor posture.
- `src/McpAdapter/`: MCP, OAuth, scopes, transport, redaction, and adapter security boundary.
- `src/AbilitiesForAI/Knowledge/`: Knowledge Layer and stored agents, skills, and documents.
- `kl-admin/`: Vue administration application and frontend contracts.
- `contracts/`: preserved-contract fixtures, schemas, checks, and evidence.
- `tests/Unit/`: Mycelium unit and regression tests.
- `tests/Adapter/`: adapter/OAuth/MCP subsystem tests.
- `tests/tools/`: registration and contract dump tools.
- `bin/`: dependency, packaging, verification, WordPress smoke, and development scripts.

## Verification gates

Run the smallest relevant check first, then every applicable full gate.

```bash
vendor/bin/phpunit --testsuite Unit
vendor/bin/phpunit -c phpunit-adapter.xml.dist
python3 contracts/bin/run-all.py
python3 contracts/tests/redgreen.py
```

When frontend behavior or assets are affected:

```bash
pnpm --dir kl-admin test
pnpm --dir kl-admin notices:verify
pnpm --dir kl-admin verify:build
```

Run `bin/validate-composer.sh` and `composer audit --locked` when Composer
dependencies or PHP packaging integrity are affected, not for CSS-only changes.
Docs/model-mapping-only work needs config parsing, diff checks and relevant
worker verification, not the plugin's full runtime suites. Every behavioral PR
still receives independent review; deeper adversarial analysis is required for
permissions, persisted data, APIs, security and preserved contracts. Run full
integration/contract/package gates on the combined product candidate and repeat
them only after a relevant change or a discovered failure.

When package or release behavior is affected:

```bash
bin/build-plugin-zip.sh build/mycelium.zip
bin/verify-plugin-zip.sh build/mycelium.zip
bin/wordpress-package-smoke.sh build/mycelium.zip
```

Workflow definitions cover PHP linting, unit/adapter suites, contracts, dependencies, admin assets and reproducible packages. Definitions do not prove execution: GitHub Actions was disabled when inspected on 2026-09-18. Verify current check availability and record commit-attributed local evidence where required; never treat absent checks as a pass or enable billing without authority.

Report exact commands, outcomes, pass/fail/skip counts, environment limits, and checks not run. Unit tests do not prove live WordPress, provider, MCP, OAuth, Fluent, cron, package, or staging behavior.

## Live and package evidence

- Use staging or disposable sites with backups and explicit scope.
- Record exact commit/build, WordPress/PHP/plugin versions, provider/model, ability calls, result, transcript/evidence, cleanup, and unresolved warnings.
- A founder test ZIP must be clean, deterministic, verified, and attributable to a commit.
- Never patch production, distribute a ZIP, deploy, or publish a release without explicit J authority.

## GitHub and release protocol

- Active product work belongs in focused GitHub issues, branches, PRs, checks, and reviews.
- Obsidian contains canonical team content plus research, decisions, plans, evidence, and development history.
- Keep branches and PRs focused; use explanatory commits.
- Do not commit generated build output, coverage, local databases, secrets, or machine-local state unless a defined release process requires an artifact.
- Do not merge, tag, publish, deploy, file upstream, or create a software release unless J separately authorizes it.

## Required handoff evidence

Before finishing or deliberately pausing development, run `python3 bin/development-status.py --mode finish` and record the evidence below in the existing task/issue/PR. The command does not certify completion. Keep owned work recoverable and state whether each workspace continues, is paused, is retained for a reason, or is eligible for reviewed retirement. A development-site installation does not close a sprint or constitute publication.

- Active issue and acceptance criteria.
- Stable role ID and effective target mapping.
- Branch, commit, worktree, and dirty-diff state.
- Files changed and why.
- Exact commands and outcomes.
- Risks, assumptions, skips, and checks not run.
- Independent-review verdict and unresolved findings.
- Obsidian record updated when required.
- Authority still required for PR, merge, package, staging, or release.
