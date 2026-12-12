# Mycelium for WordPress — AI Development Team

Develop Mycelium by Wicked Evolutions as the AI Operation Layer for WordPress. It brings Abilities for AI, Abilities for Fluent Plugins, and Abilities MCP Adapter into one abilities-first product, adds governed agentic operation, and aligns with official WordPress core and agent standards.

The canonical team is `mycelium-wordpress.ai-team`, candidate `mycelium-wordpress-ai-team-0.1.0`. Its source is the explicitly labelled `AGENTS.md` payload in the repository-instructions note in the `06 2.0 Influencentricity OS MVP` Obsidian vault under `Abilities For AI 2.0/Mycelium Dev/AI Team`. Use the [operating model](docs/development/AI_TEAM_OPERATING_MODEL.md) for detailed policy.

## Start or resume

Understand how the current system fits together before changing it. Trace the proposed change through the affected behavior and boundaries.

1. Run `python3 bin/development-status.py --mode resume --fresh` in the intended checkout. Identify worktrees, task continuity, and ownership of existing changes. Use `--mode new` for a genuinely new baseline. Preserve changes you did not create.
2. Read the active GitHub issue, acceptance criteria, PR state, and required checks. Read the minimum relevant plan, Decision Ledger entries, evidence, and handoff. Verify claims about implementation against current source, tests, runtime, packages, releases, and GitHub. See [authority and evidence](docs/development/AI_TEAM_OPERATING_MODEL.md#authority-and-evidence) and the [current development entry point](docs/development/CURRENT_STATE.md).
3. Before any writer starts, state scope, authority, assumptions, assigned files and ownership, checks, and stop conditions. Prefer a Codex-managed worktree and focused branch from a verified default branch for new tasks. Resume on the identified task branch. Give concurrent writers separate worktrees and disjoint ownership. Keep active checkouts in place until their intended continuation is verified. Follow the [workspace procedure](docs/development/WORKSPACE_AND_DELIVERY.md) for handoff and reviewed retirement.

Select only relevant WordPress skills from [`.agents/skills/`](.agents/skills/). Read each selected `SKILL.md` in full, then the supporting references needed. Follow the [skills guide](.agents/README.md), the WordPress 6.9+ and PHP 8.2+ baseline, and project authority, contracts, and gates.

## Delegate and review

The main session is the Principal Development Orchestrator. It owns scope, architecture, integration, and review. **The principal never codes, including small fixes.** Delegate every code change. For routine low-risk work, use one scoped implementer plus principal review. Add research, exploration, or separate test engineering when the assignment needs it. See [roles and assignments](docs/development/AI_TEAM_OPERATING_MODEL.md#roles-and-assignments).

Use [verified role invocation](docs/development/AI_TEAM_OPERATING_MODEL.md#role-invocation). For a required lane that is new or previously failed, follow the bounded availability and retry procedure. Record the observed mechanism, effective settings, and any substituted role. Stop before a binding gate if an adequate reviewer is unavailable.

Require a nonauthor specialist review for security, permissions, persisted data, APIs, preserved compatibility, and material architecture. Material architecture also requires independent alignment review before implementation. Apply the [generic-first design rules](docs/development/AI_TEAM_OPERATING_MODEL.md#generic-first-architecture) and [review gates](docs/development/AI_TEAM_OPERATING_MODEL.md#review-gates).

## Protect product boundaries

- Preserve inherited [contract fixtures](contracts/fixtures/) and project names. Registered abilities are the operational source of truth for both UI and MCP. WordPress capabilities are the base authority, and Mycelium and vendor gates can only narrow access.
- Preserve `scope -> approval -> execute`. Changes touching `src/Loop/TurnEngine.php`, identity switching, approval semantics, meta-dispatch, or gate ordering require explicit adversarial review.
- Protect the MCP and OAuth boundary. Preserve conditional Fluent loading and object-level authorization. Keep customer operation fail-closed, customer identity distinct from AI sender identity, and privacy-sensitive memory and transcript operations subject to explicit consent.
- Keep secrets and private customer data out of model context, transcripts, logs, MCP responses, and test artifacts. Get explicit authority for destructive, financial, credential, identity, and production operations.
- Apply all [product invariants](docs/development/AI_TEAM_OPERATING_MODEL.md#product-invariants).

## Verify and hand off

Run the smallest relevant check first, then the [applicable verification gates](docs/development/AI_TEAM_OPERATING_MODEL.md#verification). Report exact outcomes, skips, and environment limits. Check current hosted workflow evidence and use commit-attributable local evidence where required.

Before completion or a deliberate pause, run `python3 bin/development-status.py --mode finish` and record the [handoff evidence](docs/development/AI_TEAM_OPERATING_MODEL.md#handoff-evidence) in the existing task, issue, or PR. Preserve recoverable work and record the workspace disposition.

J resolves material product choices and controls merge and release. Get explicit J authority before merging, tagging, distributing a ZIP, staging, deploying, patching production, filing upstream, or publishing. Record commit, PR, merge, package, installation, acceptance, and release as distinct evidenced states. Follow [delivery and release](docs/development/AI_TEAM_OPERATING_MODEL.md#delivery-and-release).
