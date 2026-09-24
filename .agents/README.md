# WordPress development skills

This directory vendors the WordPress Agent Skills selected for Mycelium for
WordPress. They guide task execution in this repository; they do not define
roles, automatically launch agents, or supersede current authority.

## Provenance

| Item | Value |
| --- | --- |
| Source | [WordPress/agent-skills](https://github.com/WordPress/agent-skills) |
| Pinned upstream revision | `9f4a603340bc7a474037967f66459391087e9165` |
| Installed | 2026-09-24 |
| License | GPL-2.0-or-later; see [skills/LICENSE](skills/LICENSE) |
| Installed directories | 15 |

The directories were installed from the pinned revision with Codex's
`skill-installer` helper using `--dest`. Keep upstream skill directories
pristine. Update only after reviewing a new upstream revision and recording it
here.

## Scope and use

Skills are task guidance. The principal selects only the sections and references
that match the assigned task, then delegates through the Mycelium team roles.
Roles remain responsible for authority, scope, model and effort selection,
implementation, testing, and independent review. No skill creates a dedicated
role or automatically starts an agent. Read each selected `SKILL.md` in full,
then only the supporting references needed for the task; do not cherry-pick
around a required safety or verification step.

Start new work with the task-relevant `wp-project-triage` evidence. Reuse fresh
triage when its repository, commit, runtime, and task scope still apply instead
of repeating broad scans. Planned or missing router destinations are not
capabilities: use the repository's actual commands and defined roles.

`.agents/skills/` is a repository-local discovery location for supported Codex
surfaces in this checkout; see the official [Build skills documentation](https://learn.chatgpt.com/docs/build-skills).
Upstream examples written as `skills/<name>/...` refer here to
`.agents/skills/<name>/...`. Reopen or start a new task after changing the
installed set only if the update does not appear automatically.

Skills are distributed with repository commits. A checkout or managed worktree
must contain `.agents/skills/` at its selected revision; a shared Git common
directory alone does not prove native discovery. New worktrees do not inherit
uncommitted files. Verify discovery in the actual task, including workers using
`--ignore-user-config`, before relying on the skills.

Skills are subordinate to `AGENTS.md`, current source and runtime evidence,
frozen contracts, WordPress capabilities, approval ordering, the active issue,
and required checks. Run the smallest relevant repository check first; an
upstream helper never replaces a Mycelium gate.

## Role mapping

| Need | Role and skill use |
| --- | --- |
| Assignment, integration, and gates | Principal uses `wordpress-router` to select needed lanes and skills. |
| Product, upstream, or WordPress evidence | Product and Knowledge Researcher uses `wp-project-triage` and focused references. |
| Source, runtime, contracts, or dependencies | Repository and Runtime Explorer uses `wp-project-triage` or `wp-abilities-audit`. |
| PHP, Vue, JS, scripts, or documentation change | Scoped Implementer uses `wp-plugin-development`, `wp-abilities-api`, or `wp-rest-api` as applicable. |
| Test design and verification | Verification and Test Engineer uses `wp-abilities-verify` or `wp-playground` as applicable. |
| Security, permissions, contracts, or material architecture | Independent Adversarial Reviewer reviews the candidate with the relevant skill evidence. |

## Installed set

| Skill | Use in Mycelium |
| --- | --- |
| `wordpress-router` | Classify WordPress work and choose a focused workflow. |
| `wp-project-triage` | Establish repository, tooling, and version evidence. |
| `wp-plugin-development` | Plugin lifecycle, settings, storage, security, and packaging. |
| `wp-abilities-api` | Ability registration, schemas, categories, and permissions. |
| `wp-abilities-audit` | Plan Abilities coverage from the plugin REST surface. |
| `wp-abilities-verify` | Verify ability behavior, annotations, permissions, and schemas. |
| `wp-rest-api` | REST routes, authentication, and response contracts. |
| `wp-playground` | Disposable WordPress environments and debugging. |
| `blueprint` | WordPress Playground Blueprints. |
| `wp-env` | `@wordpress/env` environments. |
| `wp-phpstan` | PHPStan with WordPress typing. |
| `wp-performance` | Queries, cache, cron, and HTTP behavior. |
| `wp-wpcli-and-ops` | Safe WP-CLI development diagnostics. |
| `wp-plugin-directory-guidelines` | WordPress.org distribution requirements. |
| `wpds` | WordPress Design System documentation when its MCP is available. |

## Mycelium constraints

### Supported baseline

Check upstream guidance against Mycelium's WordPress 6.9+ and PHP 8.2+
baseline. Skills do not install PHPStan, `@wordpress/env`, Playground, Docker,
WP-CLI, or another prerequisite. Establish the tool before relying on it.

### Abilities inventory and verification

A direct `wp_register_ability()` inventory is incomplete for Mycelium.
`src/Core/Registrar.php` and compatibility registration emit additional
registrations. Use the emitted-registration harness as representative evidence,
not a full inventory. For complete runtime inventory, inspect the live registry
under the explicit module and vendor context required by the task.

Keep WordPress-level and Mycelium-level authorization distinct. For
Registrar-managed abilities, the generated `permission_callback` uses only
`current_user_can(...)`; the Mycelium module and operation gate runs inside
`execute_callback` in `src/Core/Registrar.php` (lines 205–235). With safe
fixtures, test both layers and expect the relevant identity, capability, object,
and configuration results. Never loosen either guard to satisfy a generic
`admin=true` expectation.

### WPDS evidence

The project's `wordpress-design-system` MCP installation is configured and
operational. J confirmed that state on 2026-09-24; preserve the existing install
task evidence. Mycelium admin uses Vue 3 and Element Plus; interpret WPDS
guidance in that existing context, not a default React assumption. A successful
documentation MCP call supports documentation lookup only; it does not certify
a UI migration or current admin implementation.

The configured server uses `@wordpress/design-system-mcp@0.13.0` through
`npx`, requires Node.js 20.10+, and provides read-only documentation tools.
For this installed version, use `get_components`,
`get_component_details`, and `get_design_tokens`; it exposes no MCP
resources. Existing installation evidence records a successful handshake, tool
listing, and calls to all three tools; `codex mcp get` reported the server
enabled. Configuration, prior evidence, and current task availability are
separate facts.

## Verification and updates

Record the upstream revision, applicable checks, and observed tool availability
when this set changes. Do not add a testing framework, dependency, CI
requirement, router destination, or model configuration merely because a skill
mentions it.
