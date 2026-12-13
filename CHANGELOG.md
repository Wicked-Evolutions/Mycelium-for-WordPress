# Changelog

All notable changes to Mycelium are recorded here. Mycelium consolidates
Abilities for AI, Abilities for Fluent Plugins, and Abilities MCP Adapter into
one product; entries note the migration semantics a consumer of the alpha
plugins must know.

The format follows [Keep a Changelog](https://keepachangelog.com/). The 0.x
releases remain pre-stable.

## [Unreleased]

## [0.2.2] — 2026-12-13

- Adds an eight-minute OAuth consent callback allowance in AI Connections for
  clients that forward the browser to a second HTTPS origin. A site
  administrator binds it to the exact registered callback and one WordPress
  account. The consent screen shows a matching fingerprint and the extra
  origin when the allowance applies.
- Clarifies how to recover from a blocked or already-submitted consent form.
  Removing the allowance returns newly rendered consent pages to the default
  policy. Existing OAuth credentials retain their normal lifetimes.

## [0.2.1] — 2026-11-02

- Adds product documentation for the paired Mycelium for WordPress and
  Mycelium Abilities MCP for WordPress setup, including the site-controlled
  OAuth authorization policy.
- Keeps standalone-plugin migration instructions in the separately packaged
  `MIGRATION.md` guide and links to that guide from the product README.
- Clarifies release-package and development-verification help links. No runtime
  behavior changes are included in this release.

## [0.2.0] — 2026-11-02

- Makes authorization lifetime controls easier to set and clarifies where to
  inspect a connection's actual issued expiry.
- Updates the admin dependency set and generated assets to remediate audited
  frontend dependency findings.
- Provides safer standalone-plugin migration guidance: back up first, verify the
  switched site before uninstalling, and use rollback/investigation if
  verification fails.
- **Migration evidence:** the exact standalone combination of Abilities for AI
  1.9.5, Abilities for Fluent Plugins 1.2.0, and Abilities MCP Adapter 1.4.9
  was switched to Mycelium 0.2.0 using the same original OAuth grant. Ordinary
  renewal, Knowledge and OAuth continuity, uninstall-after-verification, and
  rollback passed. This is not an unconditional token-survival or
  reauthorization-free promise for every installation; follow the backup and
  rollback guidance. Direct comparison of duplicate registrations and route
  callback multiplicity remains tracked in [#120](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/issues/120).

### Admin foundation — 0.2.0-dev.7 founder test build

- Added shared top navigation and isolated unrelated WordPress notices on
  Mycelium screens while retaining Mycelium's save and error feedback.
- Preserved Knowledge records, compact lists, quick/full views, metadata,
  revisions, tags, publication and actual session/finding relationships.
- Added reviewed permission and MCP access drafts, conditional saves that
  preserve concurrent restrictions, and compact data-protection controls.
- Clarified connection grants, revocation, recent audit history and passive
  diagnostics; separated operator Overview from technical Diagnostics.
- Preserved complete Activity evidence, filters and partial-result feedback.
  Reserved the responsive right companion layout for the later Chat sprint.
- Advanced the development version so installed browsers fetch the matching
  admin assets. This is a founder test build; no release or live deployment.

### Security and release hardening for the 0.2.0 candidate

- Enforced WordPress ability permission callbacks at the final TurnEngine
  execution boundary, including scheduled and nested meta-dispatch paths.
- Made filesystem writes, webhook delivery, OAuth registration/consent,
  sessions, rate limits, approval decisions, and credential redaction fail
  closed under symlink, DNS-rebinding, concurrency, and persistence failures.
- Hardened MCP JSON-RPC initialization, session binding, scope enforcement,
  tool projection, OAuth storage, and response redaction with adversarial tests.
- Added deterministic, commit-attributed plugin packaging with clean-tree
  enforcement, complete third-party notices, unsafe-archive rejection, locked
  Composer/pnpm inputs, and an authenticated WordPress 6.9.4 MCP/OAuth smoke.
- Pinned CI permissions, runner identity, actions, and smoke-test containers;
  added PHP 8.4 coverage and made package publication depend on the unit,
  adapter, contract, dependency, frontend, and WordPress integration gates.
- Removed the admin dashboard's runtime Google Fonts request so the plugin does
  not depend on an external font service or weaken strict CSP/privacy defaults.
- Bounded completed Fluent Messaging idempotency claims to a 90-day replay
  window with fail-closed retention for pending, malformed, or unconfirmed
  records; cleanup is cursor-paginated through the existing daily maintenance.
- Batched Fluent Messaging thread-list participant hydration across active
  pivots, Fluent profiles, and the WordPress user cache with a constant query
  ceiling independent of page size.

### Knowledge schema 0.7.2

- Enforced InnoDB across all nine Knowledge tables on fresh installs and
  migrations, with live verification before schema version or health is saved.
- Added periodic schema integrity verification and repair for current-version
  installations, including missing tables, the FULLTEXT index, and revision
  uniqueness.
- Added optimistic document write concurrency, unique document/version
  revisions, database failure propagation, and duplicate-revision repair.
- Fixed document tag persistence, disclosed bounded history pagination, and
  made WordPress publishing compensate failed document linking by removing the
  orphaned post.

### Added — Stage B2 backend: model catalog + capability flags + #28 fallback routing (services)

The model-picker SERVICE layer and the #28 fallback router, behind the B1 settings
surface (this lane registers NO abilities and ships NO screens). Fallback routing is
opt-in and OFF by default — this adds zero behavior until an operator enables it.

- **`Providers\ModelCatalog` + `ModelCatalogResult`** — fetches + normalizes the
  provider model list THROUGH the AI-client registry (the Slot-23 overlay-corrected
  OpenRouter directory included). Each entry: `id`, `label`, `provider_id`,
  `tool_capable` (derived from the `functionDeclarations` supported-option — the
  Slot-23 C-shape), `capability_source` (`metadata` | `overlay`), `context_length`
  (null on the live path — the SDK's `ModelMetadata` does not surface it), `is_free`,
  and a `reason` string. A KNOWN text-only model returns `tool_capable=false` WITH a
  reason ("flagged unusable-for-agents"). Transient-cached with a TTL + a manual
  `refresh()`; DEGRADES TYPED (empty list + `\WP_Error`) when the registry is absent
  — never fatal. The raw-row source is injectable, so normalization/cache/degrade are
  unit-tested without the SDK.
- **`Settings\FallbackPolicy` + `ModelSettings` site storage (#28)** — an ordered,
  opt-in candidate list (default OFF) stored site-level (`mycelium_fallback_policy`).
  `candidate_models()` enforces the binding guardrails IN CODE: the tool-capability
  floor holds on tools-bearing runs (a candidate the catalog cannot confirm
  tool_capable is dropped — UNKNOWN counts as not-capable, the floor never relaxes on
  faith); no silent free→paid (a free selection drops paid candidates unless the
  explicit flag is set). The A1 resolution order is untouched — fallback is only what
  happens when the ALREADY-resolved model is unavailable.
- **#28 mechanic (a) — OpenRouter-native server-side failover** — when the resolved
  model is an OpenRouter model and a (guardrail-filtered) fallback list is configured,
  `WpAiClientProvider` passes the ordered `models` array as a custom option; the
  OpenAI-compatible base serializes it straight into the request body, so OpenRouter
  fails over server-side in one request. Verified against php-ai-client
  (`AbstractOpenAiCompatibleTextGenerationModel` custom-option passthrough).
- **Overlay companion (required for mechanic (a))** — the Slot-23 metadata directory
  now also advertises the `customOptions` supported-option for tool-capable OpenRouter
  models. Without it, setting the `models` custom option makes the AI Client's model
  discovery find ZERO candidates (a `customOptions` RequiredOption is checked by
  `ModelRequirements::areMetBy`), reproducing the exact A2 "No models found" failure.
  Metadata-accurate (OpenAI-compatible models pass custom options through) and INERT
  for the existing path (nothing requires it unless a fallback list is set). Needs a
  WordPress 7.0 live re-validation (the overlay is live-proven; this is additive on
  the seam).
- **`served_model` trace key (#28 guardrail)** — the model that ACTUALLY served a turn
  (from `GenerativeAiResult::getModelMetadata()->getId()`, which can differ from the
  requested model under fallback) is captured on `ProviderResult` and recorded as a
  STRICTLY ADDITIVE turn-trace key (guarded by non-empty; `resolved_model` unchanged).
  Whether it reflects OpenRouter's failover model is a flagged live-verification item.
- **Seams flagged for later stitches:** the per-agent `fallback` override
  (`FallbackPolicy::merge_agent_override` is the documented merge; the Agent-contract
  wiring is NOT done here — it belongs to the enrichment lane that owns `Agent.php`);
  and the three settings abilities (B1 surface).

### Added — Stage B1-backend: provider settings abilities over the Connectors store

Two Mycelium-native abilities let an operator (or an AI client) read and set
provider API keys in the SAME store the provider adapters authenticate from —
the CREDENTIALS surface (ledger Slot 18; the model-list/picker surface lands
separately). No screens in this slice.

- **`mycelium/settings-get-provider-config`** (read, free) — per-provider config
  state: `provider_id`, `display_name`, `configured` (bool), `masked_preview`
  (`****last4`, never the full key), `key_source`, and `credentials_url`. Optional
  `provider_id` filter; otherwise every known provider. Full input AND output
  schemas (born enriched — ledger Slot 15 (b)).
- **`mycelium/settings-set-provider-key`** (write, pro) — `{provider_id, api_key}`
  validated against the AI-client registry / connectors, written to
  `connectors_ai_{provider_id}_api_key`. An empty `api_key` CLEARS the key. Returns
  the same per-provider config shape; NEVER echoes the submitted key.
- **`ProviderCredentials` made Connectors-first (A2 live correction to Slot 18).**
  On WordPress 7.0 + AI plugin ≥ 1.1 the live store is core Connectors
  (`connectors_ai_{id}_api_key`), not the pre-0.5 array option
  `wp_ai_client_provider_credentials`. The service now WRITES the connectors option
  and READS connectors-first, with the legacy array kept ONLY as a documented
  read-compat fallback (never created). Redaction discipline preserved: readers
  report presence/shape only; the full key is never returned.
- **No new module manifest — the existing `settings` module is reused.** The
  abilities register into the always-active, already-gated `settings`
  module/category (`includes/modules.php`); the Slot 5 PermissionStore gates them
  read/write like the native siblings. A second manifest would overwrite the core
  one (last-wins) or break the shipped module count — reuse is the drift-free path.

### Fixed — Stage C1 follow-up: category wildcards resolve the namespaced natives (#35)

The C1 rename (below) exposed a latent bug in three independent, byte-identical
copies of the scope wildcard matcher: a `<name>/*` category wildcard was
implemented as a pure slug-PREFIX test, so once the natives became namespaced
(`mycelium/agents-list`, whose first segment is now `mycelium`) an `agents/*`
wildcard — meaning "every ability in the AGENTS category" — stopped resolving
them. Landed ON the C1 branch so the rename and its repair merge atomically; no
commit ever ships broken native wildcards.

- **One shared matcher** (`WickedEvolutions\Mycelium\Loop\ScopeMatcher`) replaces
  the three copies — `Agent::resolve_scope` (scope wildcards), `GrantStore`
  (remembered allow/deny), and `PreconditionStore` (rule targets). The duplication
  was why the bug existed three times.
- **Superset-only semantics:** `<name>/*` matches a slug when its REGISTERED
  category equals `<name>` (the authoritative signal — `WP_Ability::get_category()`)
  OR the slug is prefixed `<name>/`. Strictly additive: every pre-fix match still
  matches (vendor `fluent-crm/*`, shipped `content/*` are byte-identical), and it
  never resolves more than (category ∪ prefix). DENY-WINS and
  empty-match-is-not-unknown are unchanged.
- **Degraded mode (documented, never fatal):** with no registry (a pure-unit
  context), matching falls back to prefix-only. The ENGINE path always supplies
  categories via a live-registry resolver, so runtime scope is never degraded.
- **Note — broader-than-natives category matches:** because the registered
  category is authoritative, a wildcard whose category differs from its slug prefix
  now resolves by category too — e.g. `filesystem/*` resolves `theme/update-asset`
  (registered category `filesystem`), `settings/*` resolves `suite/get-status`
  (category `settings`). This is the ruled semantics, within (category ∪ prefix),
  not a widening beyond it.
- **Permanent gates:** phpunit `ScopeMatcherTest` (the fixed rule + superset guard
  + degraded mode) and `WildcardAcrossRenameTest` (the three call sites, red-green
  across the rename); a fixture-invariant case in `contracts/tests/redgreen.py`
  (the precise-diff gate proved the rename NAMES — this proves the wildcard
  SEMANTICS hold over the renamed fixture).

### Changed — Stage C1: Mycelium-native abilities renamed to the `mycelium/*` vendor namespace (ledger Slot 17 / plan D-A)

The 28 unreleased Mycelium-native ability slugs (agents 6, skills 8, chat 4,
jobs 6, approvals 4) now use two-segment WordPress-valid `mycelium/*` names — `agents/list` ->
`mycelium/agents-list`, and likewise for the skills, chat, jobs, and approvals
categories. `knowledge/*` is NOT renamed (shipped Abilities for AI surface in
the frozen contract fixture); the 1,498 shipped vendor/core slugs are
untouched; no `memory/*` abilities exist. Categories, modules, OAuth scope
derivation (category-keyed), and the permission-module gate are unchanged —
verified by the committed precise-diff gate (`contracts/tests/precise_diff_c1.py`)
against the frozen Stage A0 pre-rename baseline, and adversarially reviewed.
Generic `agents/*` remains free for WordPress core's agents-api naming.

### Fixed — Stage 2.1 CI gate green: multisite emit + slug-level runtime conditional (#30)

The "Core ability library move (Stage 2.1) verification" check had been red on
main since 2026-06-11 (disclosed as inherited in the #27 merge note). Root cause:
`tests/tools/dump-core-library.php` emitted the registry in a **single-site**
context, where 9 multisite-conditional slugs never register — 6 `multisite/*`
(the module file returns early when `! is_multisite()`), plus
`content/clone-to-site`, `diagnostic/network-overview`, and
`diagnostic/multisite-map` (each behind `if ( is_multisite() )`). The dump
*intended* a multisite emit but its `if ( ! function_exists( 'is_multisite' ) )
{ return true; }` stub was dead code: `tests/stubs/wordpress-stubs.php` defines
`is_multisite()` first (reading `$GLOBALS['_wp_test_is_multisite']`), so the stub
never fired and the emit silently fell back to single-site, dropping the 9 slugs.

- **Multisite emit (the gate now verifies, not skips):** the dump declares
  `$GLOBALS['_wp_test_is_multisite'] = true` before the stubs load and stamps
  `_runtime.guards.multisite = true`, so all 177 in-scope slugs — the 9 included
  — are emitted and diffed live. Strongest, non-weakening fix.
- **Slug-level runtime-conditional flag (named, never silent):** the 9 slugs are
  flagged `"runtime_conditional": "multisite"` in the frozen master
  `afa-abilities.json` (additive metadata only — slug/category/operation/tier
  untouched). `check_abilities.py` resolves a flagged-and-absent slug against the
  candidate's `_runtime.guards[<context>]`: context **false** → `guard_skipped`
  (named notice); context **true** but absent → **FAIL** (regressed surface);
  context **undeclared** → **required** (FAIL — the skip must be earned by an
  explicit declaration). The 9 categories (content/diagnostic/multisite) are not
  `detection_guard` categories — they carry always-on slugs — so the guard lives
  on the slug, mirroring the category-level guard at slug granularity.
- **Red-green proofs (`contracts/tests/redgreen.py`):** single-site emit skips
  the 9 namedly and PASSes; a NON-flagged removal still FAILs; a multisite emit
  dropping a flagged slug FAILs; the full multisite set PASSes; the 9 absent with
  the context undeclared are required and FAIL. `run-all.py` self-check green.

## [0.2.0-dev.6] — 2026-07-06

Phase-2 validation-spine dev build for the Stage A2 live acceptance on the
full-stack test site. Built from `stage/a2-live-validation` (= main @ a590bd6
+ this version stamp).

### Added — Stage A1: engine Layer-0 wiring — model passing + error surfacing (#26)

- **Model resolution (never silent auto-select):** per-agent `model` field ->
  global default (`mycelium_default_model` via `Settings\ModelSettings`) ->
  typed `mycelium_no_model_selected` error (409) with no model call attempted.
  The resolved model rides `PromptSpec` to `WpAiClientProvider`, which
  expresses it via the AI Client's `using_model_preference()`.
- **Agent contract `model` field:** optional frontmatter field on the agent
  document; `agents/create` schema + compose-md passthrough accept it.
- **Provider-error diagnosability:** the errored turn's trace record now
  carries `error_code`/`error_message` (+ `status` when present) additively;
  `chat` send-turn responses carry `error_code`/`error_message` on error runs.
- **Settings backend slices (screens come later):** `Settings\ModelSettings`
  (global default model) and `Settings\ProviderCredentials` (masked reads /
  merge-writes over the shared `wp_ai_client_provider_credentials` store).
- Adversarially reviewed and signed: gate ordering, loop-stop conditions,
  error-before-metering, exception safety, and flush-on-exit all proven
  unchanged (PR #26).

### Added — Stage A0: contract baseline + live canary (#25)

- Frozen pre-rename baseline of the 28 Mycelium-native slugs
  (`contracts/fixtures/baselines/`); `category_counts` corrected (chat 4 +
  jobs 6); red-green identity label reads the count from the fixture; A0 live
  MCP canary evidence recorded (`contracts/evidence/`).

### Added — Stage 7c (Arc 3 closes): the TurnEngine's surfaces — agent jobs, cockpit chat, visitor-agent shape (issue #23)

The LAST build stage gives the TurnEngine its surfaces. Each COMPOSES the engine —
none reaches around its gates; the scope -> approval -> execute ordering is
untouched. The posture (interactive vs non-interactive) is chosen by the surface.

**Pre-step (issue #22).** F2 — the cost meter now records AFTER the `is_error()`
check in `TurnEngine.php`, so a provider-error turn no longer accrues a phantom
proxy estimate (the proxy ticks only a real turn). F1 — `approvals/respond` stays
UNIFIED (a bidirectional verb answering a pending pause in either direction, tiered
to its most-destructive outcome); splitting it would double a frozen contract for no
gain. F3 — the turn-granular cost cap is intended design; no code (the visitor
surface's per-IP budget builds on the same model, no mid-turn enforcement added).

**Agent jobs (scheduled autonomous runs).** A stored `agent-job` doc_type over
kl_documents (agent + objective + schedule interval + delivery target + budget +
enabled) — NO new tables. `Loop\Jobs\JobRunner` is the WP-Cron surface: one shared
hook (`mycelium_run_agent_jobs`) fires per interval and runs every enabled job at
that cadence. **The Hermes non-interactive posture is binding:** a job runs through
the new `Loop\NonInteractiveApprovalGate`, which WRAPS the real `PolicyApprovalGate`
and converts any DEFER into a DENY (deny-and-record) — a job has no human to pause
for, so it never pauses indefinitely. Remembered grants + precondition rules still
apply; a job performs a write ONLY when an operator pre-approved it out of band
(a remembered allow). Result delivery is a SEAM (`Loop\Jobs\JobDelivery`): the
always-available `KnowledgeDelivery` (result as a `job-result` document) ships, plus
`SeamDelivery` for email (wp_mail / FluentSMTP-transparent) / FluentCRM contact note
/ webhook (wp_remote_post) — each guarded by class/function existence, reporting a
typed gap when its dependency is absent, never a fatal. New operator abilities:
`jobs/list, get, create, update, delete, run-now` (native `jobs` category).

**Cockpit chat surface (the admin operator door).** `Loop\Chat\ChatSession` runs the
engine under the admin's identity + the INTERACTIVE posture (the opposite of a job):
a DEFER is a REAL persisted pause the admin answers via the reused
`approvals/respond` grant, and the next `chat/send-turn` resumes (the 7b
remembered-allow short-circuit). A `chat-session` doc_type holds the stable engine
session + status + pending action; the per-turn record is the engine's existing
`transcript`. New abilities: `chat/start-session, send-turn, get-transcript,
close-session` (native `chat` category). The approval answer REUSES
`approvals/respond` — no `chat/respond-approval` duplicate. The Stage-4 cockpit
shell's Abilities & Permissions area gains a `data-surface="cockpit-chat"` IA mount
slot; the rich visual UI is J + Claude Design later. Provider-agnostic via the
ProviderSeam.

**Visitor-agent shape (frontend door — SHAPE only).** A bundled `concierge` agent
(`surfaces: [frontend]`, `approval_policy: read-only`, a tiny literal read-only
allow-list). The safety stack is the point: a frontend agent's resolved scope
contains ZERO destructive abilities BY CONSTRUCTION — asserted by test with a
positive control (destructive neighbours present in the registry, none survive into
scope). `Loop\VisitorScope` is the checkable guard (`has_destructive`, `is_read_only`,
`harden` — a defence-in-depth read-only filter). Per-IP/session budget via the 7b
session key; a read-only write attempt is a HARD deny recorded as the
escalation-to-human signal (never a pause). **FLAGGED, NOT BUILT (security-review
territory):** the anonymous public-widget / public-REST / nonce wiring for anonymous
traffic is a separate lane gated on the WordPress 7.0 runtime pass — 7c ships the
shape + the safety assertions + tests only.

**Storage.** Three new doc_types over kl_documents (no new tables): `agent-job`,
`job-result`, `chat-session`. New modules/categories: `jobs`, `chat` (always-active
core, detection null) — module count 44 -> 46.

Verification: PHPUnit unit 314 (was 290; +1 issue #22 F2 test, +10 jobs, +5 chat,
+4 visitor end-to-end, +4 visitor-shape/scope), Adapter 1056 unchanged. Native
contract harness: 28 Mycelium-native slugs (was 18; +6 jobs +4 chat), check_abilities
/ check_schemas / check_meta_shape all PASS with ZERO allowlist entries. redgreen
33/33. run-all PASS.

### Fixed — Final build hardening: frontend scope hardening + webhook SSRF guard (issue #24)

Two pure-code security fixes from the Stage 7c standing review — the build's final
hardening. No new tables, no new abilities (Mycelium-native slugs stay 28, zero
allowlist), no change to the engine's scope -> approval -> execute ordering.

**F1 — `VisitorScope::harden()` wired into the live frontend resolve path.** The
zero-destructive guarantee for a frontend (visitor) agent was enforced ONLY by the
read-only approval policy's hard-deny; `VisitorScope::harden()` existed but was
referenced only in tests, never in the engine — the documented defence-in-depth was
not active at runtime. Now `TurnEngine::run()`, when the agent's `surfaces` list
contains `frontend`, passes the resolved scope through `VisitorScope::harden()`
BEFORE building the offered scope: every destructive, write, and unannotated/
unknown-shape ability is STRUCTURALLY stripped, regardless of the authored
allow-list, so the model is never even shown a non-read on a visitor surface. This
narrows scope COMPUTATION only — the scope -> approval -> execute ordering is
untouched, and the read-only policy remains as the inner backstop lock. The
non-frontend path (admin / mcp agents) is entirely unaffected: their authored scope
is unchanged and writes are governed by the approval gate as before. Positive
control (`TurnEngineTest`): a frontend agent with `content/delete` + `content/update`
wrongly in its allow-list — the engine's OFFERED scope contains ZERO destructive/
write slugs (the test FAILs on pre-fix code, where both survived); a non-frontend
agent with the same write keeps it. The annotation map the filter reads comes from
the live registry (the same source the dispatch gate reads), so the two locks agree
on what is a read.

**F2 — SSRF (server-side request forgery) guard on the `SeamDelivery` webhook.**
The webhook delivery target was validated by `wp_http_validate_url()` only — a
FORMAT check that does not stop an operator-set URL from targeting the internal
network. Before any POST, `SeamDelivery::deliver_webhook()` now rejects a target that
resolves to a non-public range: loopback (127.0.0.0/8, ::1), private (10/8,
172.16/12, 192.168/16), link-local (169.254.0.0/16 — including the cloud metadata
endpoint 169.254.169.254, and fe80::/10), unique-local (fc00::/7), and the reserved
blocks — via PHP's `FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE` over both
IP literals and resolved hostnames. A hostname must resolve entirely to public
addresses (DNS-rebinding / split-horizon defence); a host that does not resolve is
BLOCKED (deny-when-unsure). A blocked target returns the typed
`mycelium_job_delivery_blocked_target` error and NO request is made. There is no
opt-out config surface today — private ranges are hard-blocked; a per-job target
allowlist could be a later option (FLAGGED), added only when an operator has a
documented internal target. `SeamDelivery` drops `final` so its DNS step
(`resolve_host_ips()`, a protected seam) is overridable for hermetic testing.
Positive control (`AgentJobsTest`): six private/loopback/link-local targets each
return the typed error with no POST (the test FAILs on pre-fix code, where the POST
proceeded); a hostname resolving private is blocked; a public target proceeds and
POSTs once.

Verification: PHPUnit unit 325 (was 314; +3 F1 frontend-hardening, +8 F2 SSRF —
counting the 6-case blocked-host data provider), Adapter 1056 unchanged. Native
contract harness 28 native slugs / ZERO allowlist, redgreen 33/33, run-all PASS.

### Added — Stage 7b: approvals-with-memory + budgets — the real ApprovalGate and BudgetMeter (issue #21)

Stage 7b fills the two seams Stage 7a stubbed. The engine is unchanged in shape —
the gate ordering (scope -> approval -> execute) stays; this lane fills the
approval DECISION and the budget, behind the existing `ApprovalGate` and
`BudgetMeter` interfaces. Everything COMPOSES atop scope + WordPress capabilities
(PRINCIPLES 5) — approvals never widen scope and never bypass an ability's own
permission check (that still fires inside `execute()`).

**ApprovalGate — real, with memory (`PolicyApprovalGate`, the new wired-in default).**
Decision order (first match wins): (1) a remembered DENY (enforced, deny wins);
(2) an unsatisfied precondition rule (DENY); (3) a remembered ALLOW (short-circuits
the policy pause); (4) the agent's `approval_policy` against the ability's
annotations —
- `auto` — every in-scope op proceeds.
- `read-only` — reads ALLOW; write/destructive/unannotated DENY (a hard deny, never
  a pause — read-only has no approver path).
- `ask-on-write` — reads ALLOW; write/destructive/unannotated DEFER.
- `ask-on-destructive` — reads + writes ALLOW; destructive/unannotated DEFER.
An unannotated ability (empty annotation bucket — unknown shape) is treated
conservatively (never as a known write): DEFER under the ask-* policies, DENY under
read-only.

**DEFER is a resumable pause.** A DEFER suspends the run with the pending action
recorded (`TurnResult::PAUSED`, `TurnResult->pending = { ability, args, call_id,
turn, reason }`), persisted in the transcript. Resume: an operator records an allow
grant, then re-runs the engine for the session — the remembered allow short-
circuits the DEFER and the call proceeds.

**Remembered approvals (`GrantStore`) — the Wayland learned-permissions pattern.**
An operator decision (allow/deny an ability or `category/*` for a named agent)
persists and is consulted on future turns. **Storage: a dedicated `approval-grant`
doc_type over the existing `kl_documents` table — NO new tables.** (Judgement call:
NOT agent metadata — a grant is an independent operator-lifecycle entity, and
bundled agents are LOCKED so `Document::update()` would reject a grant written into
agent metadata; a separate doc_type sidesteps that and maps cleanly onto Document
CRUD.) Matching mirrors the scope resolver (literal slug or `category/*`); DENY WINS.

**Precondition gates (`PreconditionStore`) — exploration #119's buildable remainder.**
Rules expressible as "ability X requires ability Y earlier in this session,"
evaluated against the run's executed-so-far slugs. **Conservative default: no rules
= no gating** — the mechanism never invents a constraint. Stored as a
`precondition-rule` doc_type (same family as the grant store). ONE flagged example
rule installer ships (`install_example_delete_after_read_rule( $category )` — "look
before you delete"); NO rule library is invented.

**BudgetMeter — real (`CostBudgetMeter`, the new wired-in default).** Enforces both
Agent-contract budget fields: `max_turns` (clamped [1,50], default 8 — same as
`TurnCapMeter`) AND `max_cost`. Exhaustion is a clean typed termination
(`TurnResult::MAX_TURNS` / `MAX_COST`). Carries an optional **session key** (per-
session / per-IP) — the safety primitive the 7c visitor surface will aggregate on.

**Cost-signal finding (flagged).** The WordPress AI Client DOES surface token usage:
`GenerativeAiResult::getTokenUsage()` returns a `TokenUsage` with prompt/completion/
total tokens (VERIFIED-STATIC against the cloned `php-ai-client` —
`src/Results/DTO/GenerativeAiResult.php:138`, `TokenUsage.php:80/92/104`).
`WpAiClientProvider` now reads it into `ProviderResult->usage`, so `max_cost` meters
REAL tokens when a usage-bearing provider runs. The SDK exposes **no currency cost**
field (grep across both clones, positive control passed) — so `max_cost` is metered
in TOKENS, not dollars; a currency interpretation would need a Mycelium-maintained
price table (a later layer). When no usage is surfaced (WordPress 6.9 where the AI
Client is absent, the FakeProvider unless scripted, or a provider returning
`TokenUsage(0,0,0)`), the meter falls back to a turns proxy and **flags it**
(`CostBudgetMeter::using_proxy()` is true) so a proxy-derived cost reads as an
estimate, not a measurement.

**New abilities — the `approvals` operator surface (frozen contracts, PRINCIPLES 10).**
Four slugs in a new always-active `approvals` category (manifest in
`includes/modules-skills-agents.php`; abilities in
`includes/abilities/approvals-abilities.php`): `approvals/list` (read),
`approvals/grant` (write), `approvals/respond` + `approvals/revoke` (delete).
WordPress-native field names (`agent_slug`, `ability`, `decision`). Added to
`contracts/fixtures/mycelium-abilities.json` (14 -> 18 native slugs); the scoped
drift gate + the strict draft-2020-12 schema gate (ZERO allowlist) pass over all 18.
No precondition-rule CRUD ability is added (that would invite the excluded rule
library — operators install rules via the documented installer).

Verification: PHPUnit unit 290 (was 276; +1 issue #20 F2 test, +13 Stage 7b tests),
Adapter 1056, contracts harness PASS, red-green 33/33 (added an approvals-slug drift
positive control). The 7b test suite (`ApprovalBudget7bTest`) covers the policy x op
matrix, remembered allow/deny (over the real Document model round-trip), precondition
satisfied/unsatisfied/none, budget exhaustion (turns + cost real-usage + flagged
proxy), the session key, and the resumable-pause -> remembered-allow -> resume path.

### Fixed — Stage 7b pre-step: TurnEngine exception-safety + doc nits (issue #20 F2 + F3)

**F2 — exception-safety around the execute path.** `TurnEngine::dispatch()` now
wraps `$ability->execute()` in a `try/catch ( \Throwable )`. Before, a throwing
tool (RuntimeException, TypeError, fatal) propagated out of `run()`: the loop
aborted with the `TurnTrace` unflushed and the transcript unpersisted — one
throwing tool discarded the whole turn's observability with no recorded outcome.
A throw is now recorded as a typed `execution_error` denial in the trace AND the
transcript (with the thrown message as `detail`), the failure is fed back to the
model as a tool message so it can adapt, and the loop CONTINUES (it still ends
naturally on a final answer or the budget). Conservative posture: a thrown tool is
recorded data, identical to how a `WP_Error` RESULT is already fed back — not a
silent run-killer. Test: `test_throwing_tool_is_recorded_and_the_run_persists_trace_and_transcript`.

**F3 — citation/doc nits.** `WpAiClientProvider` docblock: the two resolver-path
citations now carry the `includes/` prefix (`includes/Builders/Prompt_Builder.php:149`,
`includes/Builders/Helpers/Ability_Function_Resolver.php:139`) matching the
ground-truth doc. `TranscriptStore::persist()` docblock no longer lists a `denied`
outcome (which `TurnResult` does not define); it lists the real outcomes plus the
7b `max_cost` budget reason.

### Added — Stage 7a (Arc 3 opens): the TurnEngine — the agent loop on the WordPress AI Client (issue #19)

Arc 3 opens. The TurnEngine is the loop that makes Mycelium an operator rather
than a registry. It COMPOSES the surfaces Arcs 1+2 built — it adds no storage, no
registered abilities, no second observability path. Its power is what it wires
together (`src/Loop/`).

**The loop (`TurnEngine::run( array $agent, string $objective, TurnContext $ctx )`).**
1. ASSEMBLE the prompt: the agent's role (system instruction) + the bodies of the
   agent's assigned skills (fetched by slug from the Knowledge Layer and injected
   verbatim — the skill IS the procedure) + the caller-supplied memory context
   (the MemoryClasses lens slices; the engine treats them as opaque and does not
   query memory itself — the lens is the read surface). The model is offered ONLY
   the agent's resolved scope.
2. CALL the model through a `ProviderSeam` (the one model-call seam).
3. DISPATCH each requested tool call: it MUST be in the agent's resolved scope
   (`Agent::resolve_scope()`, deny-wins, wildcards expanded against the live
   registry) — out-of-scope is a typed denial recorded in the trace and NEVER
   executed; it then passes the `ApprovalGate`; only then is it executed THROUGH
   `wp_get_ability()->execute()` — the registry path, the ONLY execution path
   (PRINCIPLES 1/3). The kernel `ActivityListener` fires inside that call, so the
   execution is captured at the inside door for free.
4. FEED the result (or the typed denial, so the model can adapt) back, and LOOP
   until the model produces a final answer or the `BudgetMeter` stops the run.
5. RECORD a `TurnTrace` through the existing `Observability\Sink` (a `loop.turn`
   boundary event — the loop-level signal the per-ability listener cannot see:
   model, requested vs executed abilities, denials, timing) and persist a
   `transcript` document.

**Seams (where 7b/7c plug in — built, not their features).**
- `ProviderSeam` — `FakeProvider` (scripted, for tests) + `WpAiClientProvider`, a
  thin adapter over `wp_ai_client_prompt()` compiled against the documented AI
  Client API (`docs/GROUND-TRUTH-wp-ai-client.md`), **gated on
  `function_exists('wp_ai_client_prompt')`**: on WordPress 6.9 it reports
  unavailable and `generate()` returns a typed `mycelium_ai_client_unavailable`
  error — never a fatal. Verified statically against the cloned SDK; no WordPress
  7.0 runtime in this lane.
- `ApprovalGate` + `DefaultApprovalGate` — the 7a posture is deny-writes-default:
  reads (annotation `readonly=true`) flow; writes/destructive/unannotated DEFER,
  and since 7a ships no approver a DEFER is a recorded denial-for-now (conservative:
  when in doubt, deny and record). 7b ("approvals-with-memory") replaces the gate;
  the engine does not change.
- `BudgetMeter` + `TurnCapMeter` — the 7a budget is a hard turn-count cap only
  (default 8, ceiling 50); no cost/token metering (that is 7b). The loop never runs
  past the cap.
- `TranscriptSink` + `TranscriptStore` — the run's transcript persisted as a
  `transcript` doc_type over `kl_documents` (same pattern as skill/agent — **no new
  tables**): session id, agent slug, objective, per-turn summaries, final text, and
  `activity_ids` linkage into `kl_activity` (the inside-door rows the listener wrote
  for this run's executions). Round-trip-safe metadata. Persistence is optional and
  gated — a transcript that cannot be stored is reported in the result, never fatal.

**No new registered abilities, no new tables.** The engine is internal (a library
the cockpit / job runner in 7c instantiates); the abilities to DRIVE it ship with
7c's surface. `transcript` added to `Document::TYPES`.

**Test stub change (`tests/stubs/wordpress-stubs.php`).** `Myc_Test_Ability` gained
a real `execute()` that mirrors `WP_Ability::execute()` (fires the before/after
hooks around the registered callback), plus `get_name`/`get_description`/
`get_input_schema`. The engine calls `$ability->execute()` exactly as production
does; `myc_test_execute_ability()` now delegates to it — one execution path, one
set of hook firings, so the existing ActivityListener tests are unchanged.

### Fixed — Stage 7a pre-step: Stage 6 contract pre-freeze items (issue #18 F1 + F3)

- **F1 — quote-aware flow-sequence parse (`src/AbilitiesForAI/Knowledge/Frontmatter.php`).**
  The serializer already quotes list items carrying a comma (`serialize_scalar`'s
  `$in_flow` branch) so the `[a, b]` flow shape stays unambiguous; the parser's
  naive `explode(',', …)` split the quoted item back into corrupted fragments —
  the one shape where the round-trip was not an exact inverse. `parse_flow_sequence`
  now defers item-splitting to `split_flow_items`, a quote-tracking walk that
  treats a comma as a separator only when no single/double quote is open. Quoting
  and item-splitting are now one concern each (scalar() still strips the matched
  outer quote). Proven by a fixpoint test — `serialize(parse(serialize(fm)))` equals
  `serialize(fm)` byte-for-byte for a comma-bearing quoted list item — plus a
  single-quoted variant case. Narrow reachability (slugs never carry commas;
  free-text `tags` can), so this corrects the Obsidian-compatibility promise
  without touching shipped seed content.
- **F3 — `status` default as a schema key on `skills/list` + `agents/list`.**
  Both abilities documented "Default: active." in description text but omitted the
  `'default' => 'active'` schema key that `knowledge/list` carries. Added so the
  default is contracted, not just narrated — matching the sibling idiom exactly.
  (F2 / ledger Slot 15 — output_schema richness — awaits J; the 14 authored
  abilities are left as built, no output_schemas added.)

### Added — Stage 6 (Arc 2 closes): Skills + Agents as first-class stored assets + management abilities (issue #17)

The final Arc 2 stage, and the FIRST lane authoring genuinely-new product surface
(prior lanes preserved inherited contracts; these are Mycelium's own, frozen the
day they ship). Skill and Agent become first-class stored assets in the Knowledge
Layer, managed THROUGH registered abilities (Registry First). No new tables —
doc_type `skill` / `agent` over the existing `kl_documents` model; metadata over
structure.

**The convergent Skill format (frozen contract).** A Skill is a markdown document
with YAML frontmatter: `name` · `description` · `when_to_use` · `required_abilities`
(ability-slug list, resolved against the live registry) · `required_permissions` ·
`provenance` (bundled | user | agent-created | hub) · `version` · optional `author`,
`tags`, `related_skills`. Body = the procedure in prose.

- **`src/AbilitiesForAI/Knowledge/Frontmatter.php`** — hand-written YAML-subset
  parse/serialize (no external dependency — elegant-minimal), designed as exact
  inverses. **Round-trip is byte-faithful**, including body-only files: the 7
  alpha seeded skills carry NO frontmatter and round-trip verbatim (no fence
  emitted for an empty frontmatter), preserving compatibility with the seeded docs.
- **`SkillDocument.php`** — import (parse → `Document::create`-ready) / export
  (byte-faithful reconstruction). **Unresolved `required_abilities` are STORED and
  MARKED** (`metadata.resolved=false` + `unresolved_abilities`), never rejected
  (pioneering-mindset). Curation metadata (`use_count`, `last_used_at`, `state`,
  `pinned`) lives in the metadata JSON.

**The Agent shape (frozen contract).** A stored definition binding `name` · `role`
· `allowed_abilities` (slugs + `category/*` wildcards) · `denied_abilities` (deny
wins) · `assigned_skills` · `approval_policy` (auto | ask-on-write |
ask-on-destructive | read-only) · `budget` (placeholder max_turns/max_cost —
enforcement is Arc 3) · `surfaces` (admin | frontend | mcp) · optional
`wp_user_binding`.

- **`Agent.php` + `Agent::resolve_scope()`** — a PURE function: `(allowed minus
  denied)` against the live registry, with `category/*` and bare `*` wildcards
  expanded, deny winning, and unknown literal allows flagged (reported, never
  silently kept). **No runtime enforcement in this lane** (Arc 3 wires the resolved
  set into the loop). Heavily matrix-tested.
- **5 bundled agent modes** — Diagnostician, Publisher, Designer, Maintainer,
  Operator (the dev2 knowledge/boot set) ship as `seed-content/agents/*.md` in the
  convergent Agent format with provenance `bundled`. The `Seeder` re-expresses the
  bundled agents in the new contract shape (FLAGGED divergence: the alpha's ad-hoc
  `lanes`/`permission_level`/`behavioral_rules` shape is replaced by the frozen
  Agent contract; the 5 slugs + bundled/locked/seed posture are preserved).

**Management abilities (NEW Mycelium-native slugs — ledger Slot 7).** Registered
through the kernel `Core\Registrar` (Class A discipline; read=free, write/delete=pro
per op-type defaults):

- `skills/list, get, create, update, archive, import, export, resolve` (8)
- `agents/list, get, create, update, archive, resolve-scope` (6)
- **Categories `skills` + `agents`** declared as inert manifest DATA
  (`includes/modules-skills-agents.php`). The Slot 5 `PermissionStore` derives its
  known-module set from the live registry, so registering the two manifests is the
  ONLY step needed for the store to gate the new abilities — a new module cannot
  ship ungated because it cannot ship without a manifest. **Module derivation 41 →
  43** (NOTE: the brief said 40 → 42; the verified baseline at HEAD is 41 modules,
  so the real derivation is 41 → 43 — the +2 delta and the Slot 6 machinery are as
  specified; the absolute baseline differed).
- **These are OUR first authored schemas.** The strict draft-2020-12 schema gate
  runs over the emission with ZERO allowlist tolerance — all 14 pass clean (every
  array property carries `items`).

**Fixture grows deliberately + CI.** New `contracts/fixtures/mycelium-abilities.json`
(the Mycelium-native contract — the alpha fixtures stay frozen as the inherited
contract). Wired into `run-all.py` (`check_abilities` + `check_schemas`) and a new
`skills-agents` CI job (zero-drift scoped diff + schema gate + meta-shape). Four new
red-green positive controls prove the native fixture CATCHES drift (removed slug,
changed tier, array-without-items) — "do not let the scanner become the oracle."

**Design note (analysis only, no decision).**
`docs/DESIGN-NOTE-agent-wp-user-binding.md` analyzes the dedicated-WP-user-per-agent
model (capability floor via role, attribution via authorship) and how it composes
with the three-layer permission architecture (Principle 5), what Arc 3 would
enforce, and the risks. `wp_user_binding` exists in the contract as an optional,
inert placeholder so the choice can be made later without a contract change.

**Verification.** Round-trip tests (incl. the 7 seeded skills byte-faithful);
`resolve_scope` 16-case matrix; the 14 emitted schemas pass the strict gate with 0
allowlist entries; the new fixture's scoped diff is zero-drift; the two new
categories appear in the registry-derived store + scope catalog (41 → 43).
Test deltas: Unit 209 → 260 (+51 across FrontmatterRoundTrip, AgentResolveScope,
SkillAgentDocument, BundledAgents, SkillsAgentsModules, SkillsAgentsSchema);
Adapter 1056 unchanged; harness PASS (now covering mycelium-abilities.json);
red-green 28 → 32. Test-infra hardening: the suite/fluent/core-library move tests'
`setUpBeforeClass` manifest capture changed from `require_once` to bare `require`
(re-includable) so it is independent of cross-class first-load order (a new
all-manifest test span would otherwise steal their one-time load).

### Added — Stage 5 (Arc 2 opens): Knowledge Layer subsystem move + the MemoryClasses read-only lens (issue #16)

Arc 2 opens. The Knowledge Layer — Mycelium's operational-memory substrate — moves
from Abilities for AI v1.9.5 into the kernel with contracts byte-preserved, and the
four memory classes the anatomy study mapped onto the existing kl_* tables get a
thin read-only lens the Agentic Operations Layer (Arc 3) will consume. **Evolution,
not replacement; read-only-first.**

**Part A — the subsystem move (contracts byte-preserved).** Mirrors the Stage 3
adapter-move discipline: byte-identical moved files (md5-verified), one diverged
glue file, every divergence flagged inline with its reason.

- **`src/AbilitiesForAI/Knowledge/**` (19 files)** — moved byte-identical. The
  namespace `WickedEvolutions\AbilitiesForAI\Knowledge` is preserved exactly (like
  the adapter preserved its namespace); only the PSR-4 base dir differs
  (`src/` → `src/AbilitiesForAI/`). Includes `Schema.php` (`VERSION 0.7.0`, option
  `kl_schema_version`, the **9 `kl_*` tables**, the **exact version-gated migration
  chain** — no destructive change, existing-site data reads back unchanged), the
  **7 REST controllers** (`abilities-kl/v1`, 21 routes byte-preserved), the
  models/services, `BoundaryEventLogger`, `Seeder`. Third PSR-4 prefix added to
  both the `mycelium.php` autoloader and `composer.json`.
- **The moved ability files** — `includes/abilities/knowledge-layer-abilities.php`
  (the CRUD/session/observation/revision abilities), `knowledge-tag-abilities.php`
  (the tag abilities), `knowledge-rest.php`, `activity-logger.php`,
  `boundary-logger.php` — all byte-identical. `knowledge-abilities.php` (the `.md`
  filesystem fallback) carries **two flagged divergences**: the direct
  `wp_register_ability_category('knowledge')` is removed (the manifest owns the
  category in Phase 1, like the core library), and the fallback path reads
  `MYCELIUM_PATH` not `ABILITIES_FOR_AI_PATH` (the latter is a SiblingGuard
  detection signal). The **27 `knowledge/*` ability slugs** register through the
  namespaced `WickedEvolutions\AbilitiesForAI\Core\Registrar` **compat shim**
  (`includes/compat-knowledge.php`, a separate file — `compat.php` is a braceless
  global-namespace file), mirroring the global `Abilities_For_AI_Registrar`. The
  `knowledge/boot` orientation/session-continuity contract is preserved verbatim.
- **`includes/modules-knowledge.php`** — the `knowledge` Module manifest:
  always-active core surface (detection null), capability `manage_options`, owning
  the declared `knowledge` category with the byte-faithful alpha label/description.
  Permission posture preserved exactly: knowledge is **not** read-only (it has
  create/update/delete abilities), so `PermissionStore` defaults it to
  `{ read, write, delete:false }` — byte-identical to the alpha
  `permission_defaults` knowledge entry.
- **`includes/knowledge.php`** — the diverged subsystem glue (the
  `includes/mcp-adapter.php` analogue): the **existing-data-safe** Schema migration
  (`plugins_loaded:5` + the activation seam + `wp_initialize_site:200`), REST
  registration, the SPA asset enqueue on the cockpit Knowledge page, and the table
  sink wiring. SiblingGuard short-circuit first (no double migration / REST / sink
  when a standalone Abilities for AI is active).
- **The observability seam closes (issue #6).** `src/Observability/TableSink.php`
  is the real `kl_activity` / `kl_boundary` sink, swapped in for the Stage 1
  `NullSink` via the `mycelium_observability_sink` filter. The Stage 1
  `ActivityListener` stays the **one** listener — the alpha standalone loggers are
  moved into the repo but **not** re-subscribed, so there is no double-capture.
  `kl_boundary` rows are delegated verbatim to the moved `BoundaryEventLogger`
  (the byte-faithful severity/IP-truncation/allowlisted-detail mapping);
  `kl_activity` rows carry the kernel listener's basic signal + the `compiled` /
  `replaces` namespaced-meta fields mapped onto `is_compiled` / `replaced_surface`,
  with safe defaults for the v0.6.0 extended columns (capturing those is a runtime
  follow-on).
- **The SPA** (`admin/kl/{js,css}`) moved byte-identical and now mounts at the
  **cockpit Knowledge submenu** (Stage 4 IA unchanged): the cockpit wrapper carries
  the alpha's `#abilities-kl-app` mount id inside its `#mycelium-knowledge-app`
  surface, so the byte-identical bundle mounts with **no rebuild**. Assets only.

**Part B — the MemoryClasses read-only lens.** `src/Memory/MemoryClasses.php` is
the thin kernel surface Arc 3 consumes to **read** the four classes the anatomy
study mapped onto the existing tables: **episodic** (recent sessions + the
ability-execution log), **semantic** (documents + tags), **observations** (open/all
runtime findings), **site_state** (the site-state / site-identity documents).
Read-only-first: **no new tables, no schema changes, no FTS, no transcripts** —
those are Stage 5 follow-ons gated on runtime validation. Every read delegates to
the moved model classes' existing read methods; `available()` gates every class to
an empty result when the Knowledge tables are absent. Thin on purpose — Arc 3
defines its consumption APIs on top.

**Verification (executed, not assumed).** Knowledge scoped diff **PASS**
(`checked=27 missing=0 changed=0 added=0`, zero drift) with a positive control
(dropping `knowledge/boot` → FAIL); the registered total reaches **1,486**
(1,459 + 27). Schema gate over the knowledge emission **PASS** (27 schemas, 0
non-allowlisted failures — allowlist empty, no inherited defects in the knowledge
category). Meta-shape **PASS** (27, `compiled`/`replaces` namespaced under
`wicked_evolutions`). `check_kl_tables` **PASS** (9 tables + `abilities-kl/v1` + 21
routes, exact-set match) with a positive control (dropping `kl_boundary` → FAIL).
Both suites + harness + redgreen green at every commit: **Unit 209 / 1364**
(+12 KnowledgeLayerMove, +8 MemoryClasses), **Adapter 1056 / 2699**, harness PASS,
redgreen 28/0. SPA assets load path verified statically (runtime render is the
standing live-runtime gate, ledger Slot 14).

### Fixed — Stage 5 pre-step: reconcile legacy permission-option reporting reads to the one store (issue #15 F1)

`Core\PermissionStore` (`mycelium_permissions`) is the sole **execution** gate, but
the moved Abilities for AI status/diagnostic tree still **reported** permission
state from the legacy `abilities_for_ai_permissions` option — a stale parallel
store the one store never touches, so any store save left the reports diverged
from the enforced state. The reporting **reads** are now reconciled to delegate to
the one store when it is wired, with FLAGGED DIVERGENCE headers on the three
byte-faithful files (the only change to each; the alpha is otherwise preserved):

- `includes/abilities/support/helpers.php` — `abilities_for_ai_get_permissions()`
  and `abilities_for_ai_ability_enabled()` delegate to
  `mycelium_permission_store()->module_permissions()` / `is_ability_enabled()`
  when the store function exists (the same module/operational-slug,
  `{read,write,delete}` shape — shape-preserving). No legacy-option **writes** were
  added; the lazy default-persist only runs on the unchanged fallback path.
- `includes/abilities/status-abilities.php` — header note only (its
  `get-permissions-summary` reports through the reconciled helper above).
- `includes/abilities/diagnostic-abilities.php` — the abilities-section
  `enabled_modules` enumeration sources from `PermissionStore::resolved()` when wired.

When the store is **absent** (the unit-stub context where these pure helpers are
tested in isolation), the byte-faithful legacy-option path is unchanged — so the
ported `HelpersTest` stays green and the helpers remain pure-testable.

- **Test:** `tests/Unit/PermissionReportingReconciliationTest.php` (5) — store save →
  the AFA reporting helpers and the diagnostic enumeration report the SAVED
  (enforced) state and explicitly NOT a contradictory stale legacy option, with a
  separate-process positive control proving the legacy-option fallback when the
  store function is genuinely undeclared.

### Changed — Stage 5 pre-step: the Abilities for Fluent Plugins default flip is a ratified DIVERGENCE, not preservation (issue #15 F2)

For the record, named explicitly: the alpha
`fluent_abilities_get_enabled_modules()` returns **empty on a fresh install**
(opt-in — no Fluent module is enabled until the operator turns it on). Mycelium's
fresh-install defaults instead read the **13 Fluent product modules + the
cross-module rule ON** from `Core\PermissionStore::default_permissions()`, because
its known-module set is **derived from the live registry** (ledger Slot 5,
fresh-install-first). This is an **intended behavioral divergence**, not
preservation: it closes the alpha's ungated-categories gap (Fluent + adapter
categories were never in the alpha's `permission_defaults`, so any gate over them
fell through — the `$source_map` lesson). It is recorded here so a consumer of the
alpha plugins knows the merged plugin enables detected Fluent modules by default
where the standalone required opt-in. (WordPress capability remains the BASE
truth — Principle 5 — so a detected, store-ON module still gates on
`current_user_can()`.)

### Changed — Stage 5 pre-step: risky-test annotation on the registry-derived coverage drift test (issue #15 F5)

`tests/Adapter/Unit/Auth/OAuth/ScopeCoverageDriftTest.php:163`
(`test_registry_derived_categories_are_all_covered`) was vacuous under an empty
unit registry (no assertion ran → PHPUnit Risky), which could mask a future
regression that silently stops asserting. It now asserts the categories list is
always iterable (a non-vacuous assertion that runs in every registry state) before
the per-category coverage assertions, so the Risky flag is cleared without
papering over the real coverage proof (the negative controls above it).

### Added — Stage 4: cockpit shell v1 — one admin menu housing the three surfaces (issue #14)

`src/Admin/CockpitShell.php` is the consolidated admin shell — **information
architecture only, zero new product UI** (product UI design is Arc 3). It mounts
on the existing `mycelium_boot_admin` seam under `is_admin()` and registers ONE
top-level **Mycelium** menu (slug `mycelium`) housing the three moved surfaces as
submenus:

- **Abilities &amp; Permissions** — the governance dashboard mount point (the
  default submenu, sharing the parent slug so the top-level click lands here). A
  placeholder shell with a `#mycelium-abilities-app` mount div; the dashboard UI
  itself is Arc 3.
- **Knowledge Layer** — an SPA mount-point placeholder (`#mycelium-knowledge-app`
  div only). The Knowledge Layer build mounts here in a later stage.
- **MCP Adapter** — the existing `McpAdapter\Admin\AdapterAdminPage` consolidated
  tab shell, **re-parented** as a submenu under its **preserved** `mcp-adapter`
  slug and rendering through the adapter's own unchanged `render_page` callback.

The re-parent is the standard WordPress idiom and **touches no adapter code**: the
shell hooks `admin_menu` at priority 11 (after the adapter's own priority-10
top-level registration), drops the standalone top-level entry with
`remove_menu_page( 'mcp-adapter' )`, and re-adds the same slug as a submenu of
`mycelium`. Because the slug is preserved, `?page=mcp-adapter` bookmarks resolve
unchanged and the adapter suite stays **1056/0**. The re-parent is gated by
`class_exists()` on the adapter page, so the cockpit still houses the abilities +
knowledge surfaces when the adapter subsystem is gated off.

`src/Admin/LegacyMenuRedirector.php` 301-redirects legacy standalone admin slugs
to the cockpit (`admin_init` + `network_admin_init`): `abilities-for-ai` (the
standalone Abilities for AI dashboard top-level slug) → the cockpit Abilities &amp;
Permissions surface. The adapter's `mcp-adapter` slug is intentionally **not** in
the map — it is preserved as a submenu and resolves natively; the adapter's
in-subsystem sub-page redirectors (`AbilitySettingsPage`, `SafetySettingsPage`)
are unchanged.

- **Cockpit tests:** `tests/Unit/CockpitShellTest.php` (17) — exactly one
  top-level menu, the three surfaces present and parented to the cockpit root,
  site vs. network capability, the adapter top-level entry removed after the
  re-parent (the cockpit is the only top-level left), the legacy slug preserved on
  the adapter submenu, the adapter submenu rendering through `AdapterAdminPage`,
  the SPA/dashboard render mount points only, and the legacy 301 (site + network +
  ignored unrelated/absent pages + the non-mapped preserved adapter slug).

### Changed — Stage 4: runtime-derived OAuth scope catalog (ledger Slot 6, issue #14)

`src/McpAdapter/Auth/OAuth/ScopeRegistry::all_scopes()` no longer reads from a
hand-maintained list of module arrays. It **derives the scope catalog at runtime**
from the union of (a) a classification overlay declared as class constants
(`NON_SENSITIVE_CATEGORIES` / `READ_ONLY_CATEGORIES` / `SENSITIVE_CATEGORIES` /
`SUITE_CATEGORIES` + `ADAPTER_CATEGORY` — the OAuth governance policy floor, a
deliberate security decision that stays declared in source) and (b) the categories
the **live ability registry** actually surfaces (`categories_from_registry()` over
`wp_get_abilities()`).

- **Vendor-positive defensive grant.** A category present in the live registry but
  absent from the overlay is **not dropped** — it gets an explicit-grant scope
  group (`:read` / `:write` / `:delete`, outside the umbrellas). A vendor we have
  not met yet is grantable, just never auto-implied. New private helpers
  `derived_categories()` (overlay ∪ live, sorted/unique) and `scope_catalog()`
  (per-class op set: read-only → `:read` only; `mcp-adapter` → `:read` + `:write`;
  everything else → full r/w/d).
- **Closes the #115 drift class** — the hand-maintained `all_scopes()` drifting
  from the live registry, the root of the #101 `site` and #102 `surecart-ecommerce`
  misses. The CI coverage-drift test (`ScopeCoverageDriftTest`) is the safeguard:
  every registered/snapshot public category is grantable, intentionally mapped, or
  explicitly non-OAuth — a new category cannot ship unmapped. Positive control =
  all 43 live snapshot categories covered; negative control = a synthetic uncovered
  category surfaces a miss (so a green run cannot mean "the comparator is broken").
- **Declared, pre-ratified adapter-subsystem divergence.** This is the ONE
  exception to the adapter's byte-preservation invariant (flagged in the
  `ScopeRegistry.php` header). Equivalence verified: the derived catalog is
  **byte-identical** to the alpha's hand-maintained catalog for the no-live-registry
  floor (124 scopes, zero set diff) and only unions live vendor categories on top.
  The change is isolated to `ScopeRegistry.php`; the eight scope **enforcement** call
  sites are untouched — gate behaviour is unchanged.

### Added — Stage 4: one permission model gating all registry abilities (ledger Slot 5, issue #14)

`src/Core/PermissionStore.php` is now **the ONE permission source of truth** for
the 1,459 registry abilities (the core library, the Abilities for Fluent Plugins
suite, and the four third-party vendor suites). It adopts the hardened Abilities
for AI permission model — option shape `module => { read, write, delete }` + a
per-ability `_overrides` map, the intentional-patch save isolation, and the pure
sanitizer (the #153 / #169 lessons) — as the Mycelium store under one option key
`mycelium_permissions` (single-site + multisite).

- **Defaults cover EVERY module in the registry (the `$source_map` closure).** The
  alpha Abilities for AI dashboard recognised Fluent + adapter categories for
  display, but its `permission_defaults` only covered Abilities for AI's own
  modules + the four suites — Fluent + adapter categories were never in the
  defaults and so fell through ungated. The store derives its known-module set
  from the live `Core\ModuleRegistry` (manifests are the one source), so a module
  cannot ship ungated because it cannot ship without a manifest. Verified against
  the real manifests: **40 modules, defaults coverage 1:1 with the registry** —
  18 core read/write/delete-default + 4 core read-only (`site-health`, `rest`,
  `diagnostic`, `editorial`) + 13 Fluent + 1 Fluent cross-module (`fluent-cross`)
  + 4 vendor suites. Default state: read ON, write ON, delete OFF (the hardened
  alpha default); read-only modules carry only `read`.
- **The kernel's injected permission gate gets its real implementation.** The
  `Core\Registrar`'s `permission_gate` callable (previously a default allow-all
  fake) is now wired, through the two compat adapters, to
  `PermissionStore::is_ability_enabled( $ability_name, $module, $op )` via the
  `mycelium_permission_gate()` host service. Per-ability overrides win over the
  module level; an unknown module never silently write-enables.
- **The Fluent compat module toggle becomes a wrapper over the one store** —
  `fluent_abilities_get_enabled_modules()` (in the moved `_shared/security.php`)
  now derives the enabled set from the one store on the merged plugin (a Fluent
  module is enabled when its `read` is on), falling back to the legacy
  `fluent_abilities_enabled_modules` option only off the merged plugin
  (standalone / unit). **Declared divergence** from the byte-identical Fluent move
  (the Stage 2.2 loader anticipated it); Layer 2 `current_user_can(
  "fluent_{module}_{level}" )` is untouched — WordPress capability stays the base
  truth (PRINCIPLES.md Principle 5). The Abilities MCP Adapter's 12 control-plane
  abilities (`mcp-adapter` category) keep their own `PermissionManager` boundary
  (Principle 3) and are not gated by this store.
- **Permission matrix tests:** `tests/Unit/PermissionStoreTest.php` (15) —
  every module class × read/write/delete × default/override, the sanitizer's
  filtered-save isolation (unsubmitted modules preserved byte-identically),
  override scoping + category→module mapping, the unknown-module deny, and the
  multisite network-option path.

### Notes — Stage 4: single module→tier/constant map (the AFP#33 drift class)

Sweep result (unscoped grep + positive control): **the manifest is already the
kernel's single detection source.** `Core\ModuleRegistry` resolves detection only
through `Module::is_active()` (the manifest's declared constant/class/callable) —
there is no kernel-level parallel detection map. The AFP#33 drift (an activation
auto-detect map drifting from the runtime-loader map) does not exist in Mycelium's
kernel: manifests replaced the activation auto-detect. The module→constant maps
that remain (`_shared/helpers.php`, `_shared/security.php`,
`fluent/loader.php`) are inside the byte-faithful Abilities for Fluent Plugins
tree, consumed by byte-faithful ability callbacks, and are intentionally divergent
alpha behaviour (e.g. `fluent_abilities_active_modules()` omits cart/player) — they
are not kernel paths, and the `PermissionStore`'s category→module map is itself
registry-derived, not a parallel table. No parallel kernel map to remove.

### Fixed — Stage 4 pre-step: moved adapter License sub-tab fatal + OAuth contract value gap (issue #13)

Two Stage 3 review findings (the Stage 4 governance lane's binding pre-step):

- **F1 — latent fatal in the moved adapter License sub-tab, guarded (not
  restored).** `src/McpAdapter/Admin/Tabs/AbilitiesTab.php` referenced
  `\Abilities_MCP_Adapter_License_Manager` at four call sites unguarded (two in
  `handle_license_actions()`, two in `render_license_subtab()`). The alpha loaded
  that class unconditionally; Mycelium defers the license seam (ledger Slot 3) and
  defines the class nowhere, so reaching Settings → adapter → Abilities → License
  (render or POST) fataled. Per the #13 disposition, each reference is now behind a
  `class_exists()` guard (`AbilitiesTab::license_manager_available()`); when absent
  the sub-tab renders an informational deferred-license notice and the POST handler
  no-ops cleanly. **This is the one adapter-subsystem file intentionally NOT
  byte-identical to the alpha** — the divergence is declared in the file header
  comment, reasoned and reviewer-bound. Unit coverage:
  `tests/Adapter/Unit/Admin/Tabs/AbilitiesTabLicenseSeamTest.php` (License sub-tab
  renders the notice with no fatal; stale license POST no-ops; the Abilities
  sub-tab is unaffected — negative control).
- **F2 — `contracts/bin/check_oauth.py` ignored the schema-version VALUE.** It
  compared the option NAME only, so a stamped-version regression (`1.2.0` →
  `1.1.0`) PASSed even though live OAuth tokens are bound to the 1.2.0 table shape
  (#88's `selected_role`). The check now compares `current_value` and reports a
  drift as `changed`. Red-green proof in `contracts/tests/redgreen.py`
  (`oauth/identity`, `oauth/schema-version-regressed` → FAIL,
  `oauth/schema-version-unchanged` → PASS).

### Notes — Stage 4 acceptance (Arc 1 build complete, issue #14)

Governance is unified: **one** permission source of truth (`Core\PermissionStore`,
Slot 5) gating every registry ability; the OAuth scope catalog **derived not
hand-maintained** with a green coverage-drift test over all live categories
(Slot 6); the single manifest-driven module map confirmed as the only kernel
detection source (no parallel map to remove); and **one** admin shell with legacy
slug redirects (cockpit v1). Suites + harness green at every commit: Unit 184,
Adapter 1056, contracts harness PASS (12 checks), redgreen 28/28, the adapter's
12 abilities' scoped diff 12/0/0/0, schema + meta-shape gates green. Gate
behaviour for the existing OAuth surfaces is unchanged. Arc 1 is ships-ready
pending the standing live-runtime gate (Slot 14).

### Added — Abilities MCP Adapter subsystem: the security boundary (Stage 3)

The **Abilities MCP Adapter v1.4.9** moved into Mycelium as the internal
connection / security subsystem, with the hard OAuth + transport boundary
preserved exactly (merge-seams plan Stage 3; PRINCIPLES.md Principle 3 — the
adapter projects the WordPress registry, never redefines it).

> **Implementation-accepted is NOT Stage-3-accepted.** This entry records the
> static + unit + harness acceptance only. **Final Stage 3 acceptance is gated on
> the live runtime pass** (ledger Slot 14): a full-stack test site must validate
> the activation tables, the `/.well-known/*` endpoints, the
> token/register/revoke routes, MCP protocol negotiation, **EXISTING-token
> validation** (live tokens issued against the standalone adapter must keep
> validating against the moved subsystem), and one safe ability execution through
> the adapter. Until that live pass exists, "harness green" must not be read as
> "the security boundary is proven in production."

- **108 source files moved byte-identical** into `src/McpAdapter/**`, with the
  `WickedEvolutions\McpAdapter\` namespace **preserved byte-for-byte** (only the
  PSR-4 base dir changed: `src/` → `src/McpAdapter/`; a second PSR-4 prefix is
  declared in `composer.json` and in the `mycelium.php` spl fallback). The two
  CSS assets moved to `includes/mcp-adapter/assets/`. **Zero files diverged from
  the source** (108/108 src + 2/2 assets md5-identical).
- **Dead code NOT moved:** `src/Plugin.php` (the legacy singleton — nothing
  references the `WickedEvolutions\McpAdapter\Plugin` class; the boot path is
  procedural). The EDD/FluentCart license-manager + updater (`includes/`) and the
  dev `bin/rate-limit-burst.php` are also not moved — the license seam is deferred
  per ledger Slot 3, the same posture as the Fluent license-manager-seam.
- **Boot wiring** lives in the one deliberately-diverged file
  `includes/mcp-adapter.php` (bootstrap glue replacing the standalone plugin-root
  `abilities-mcp-adapter.php`), invoked at the `mycelium.php` step-7 subsystem
  seam after the active-sibling guard boots:
  - **OAuth boots early and independently**, exactly as the standalone did —
    `AuthorizationServer::boot()` runs synchronously, registering DB migration
    (`plugins_loaded:10`), pre-WP discovery + `/oauth/authorize` route
    interception (`init` priority 0), the register/token/revoke REST routes
    (`rest_api_init`), and bearer auth narrowed to the MCP resource endpoint
    (`determine_current_user:20`).
  - **The MCP server is built strictly AFTER registry population** —
    `McpAdapter::instance()` on `plugins_loaded` defers server construction to the
    synthetic `mcp_adapter_init` action it fires from `rest_api_init:15`,
    untouched.
  - **Setting-gated, default ON** — the `mycelium_mcp_connection_enabled` option
    (and same-named filter) gates the subsystem; default ON matches the standalone
    plugin's behavior. The gate is read AFTER the sibling-guard snapshot.
- **The active-sibling guard is the double-boot guarantee.** When a real
  standalone Abilities MCP Adapter is still active (it defined
  `ABILITIES_MCP_ADAPTER_VERSION` at its own boot, before Mycelium's guard
  snapshotted), `should_register()` is false and the whole subsystem boot is a
  clean no-op — **no second `AuthorizationServer::boot()`** (no double OAuth route
  interception, no double bearer filter) and **no second `maybe_run_migration()`**
  (no double `dbDelta` over the four `kl_oauth_*` tables). The adapter move defines
  `ABILITIES_MCP_ADAPTER_VERSION` as a compat constant (the byte-faithful
  asset-URL builders reference it) — the same self-deadlock class the Fluent move
  hit; both orders are proven in `tests/Unit/SiblingGuardTest.php` (the binding
  pre-step). The compat constants are defined only AFTER the guard snapshot.
- **Byte-preserved public contracts (the do-not-break core — live tokens are
  bound to these):** the four `kl_oauth_*` tables + the `abilities_oauth_db_version`
  1.2.0 schema; the three `/.well-known/*` discovery endpoints + the
  `/wp-json/mcp/oauth/{register,token,revoke}` routes + the pre-WP
  `/oauth/authorize`; the default-server route
  `/wp-json/mcp/abilities-mcp-adapter-default-server` (the resource the bearer
  token is `hash_equals`-bound to); the C-1 bearer narrowing; redaction as the
  last-step boundary (schemas never redacted); `SUPPORTED_VERSIONS`
  `['2025-06-18', '2025-11-25']`. `oauth-contracts.json` is the fixture — verified
  present in the moved subsystem by a static extraction (`check_oauth`
  `checked=19 missing=0`).
- **The 12 control-plane abilities** (5 `mcp-adapter/*` meta-tools + 7
  `settings/*` redaction/bucket-safety) register through the subsystem as today;
  scoped diff vs `adapter-abilities.json` is zero-drift
  (`checked=12 missing=0 changed=0 added=0`).
- **Test suite ported in full** — the alpha's 93 unit test files moved
  byte-identical to `tests/Adapter/Unit/` (1052 tests / 2689 assertions, exit 0),
  on the alpha's rich stub bootstrap (`tests/Adapter/bootstrap.php`, two path
  lines adjusted for the moved layout). A separate `phpunit-adapter.xml.dist`
  testsuite + CI job runs them (the kernel `Unit` suite keeps its minimal stubs).
  `yoast/phpunit-polyfills ^2.0` added to `require-dev` (30 tests extend its
  TestCase — added rather than rewriting 30 byte-faithful files). The
  typed-construction posture per ledger Slot 10 is honored: the subsystem carries
  its own thin typed layer; **no `php-mcp-schema` dependency was taken**.

#### Known issues — inherited adapter schema defects (flagged, shipped as-is)

The strict draft-2020-12 schema gate over the 12 emitted abilities is BLOCKING
and PASSES with **two allowlisted NOTICEs**, both **inherited** Abilities MCP
Adapter v1.4.9 shipped-source defects (byte-identical to source, **not introduced
by the move**): `settings/exempt-ability-from-bucket3` and
`settings/remove-default-bucket3-keyword` declare `output_schema.properties.options`
as `type: array` without `items` (`SettingsAbilities.php:475` and `:606`). Ticketed
**`abilities-mcp-adapter#147`**. The abilities ship byte-as-is; the gate is
correct; never blanket-non-blocked, never adapted. Any new or non-allowlisted
invalid schema FAILs the build. One inherited PHPUnit-10 deprecation also ships
as-is: `Bucket3EmailFamilyTest::emailFamilyVariantProvider()` is a non-static data
provider (a PHPUnit-11 forward-compat notice, not a failure — the suite exits 0).

### Added — third-party vendor suites: Astra, Spectra, Presto Player, SureCart (Stage 2.3)

The four Abilities for AI **third-party vendor suites** (v1.9.5) moved into
Mycelium through the kernel: **185 abilities across 4 categories** — `surecart`
(91), `astra` (36), `presto-player` (33), `spectra` (25). Slugs, categories,
operations, and tiers are byte-preserved against the `afa-abilities.json` contract
— the suite-scoped fixture diff is zero-drift across all 185
(`checked=185 missing=0 changed=0 added=0`).

- **Files moved byte-identical** into `includes/abilities/suites/<suite>/`
  (40 files: astra 10, spectra 9, surecart 13, presto-player 8), preserving each
  suite's `__DIR__`-relative require chain. The suite-local helpers
  (`astra/helpers.php`, `spectra/helpers.php`, `surecart/helpers.php`) travel with
  their suite; Presto Player ships none. The one cross-suite global the moved
  files call — `abilities_for_ai_safe_value()` (3 SureCart call-sites) — was
  already ported in the Stage 2.1 core support library, so no new helper port was
  needed.
- **Per-suite detection, preserving the class-vs-constant shape each alpha loader
  actually uses**, declared as manifest DATA in `includes/modules-suites.php`:
  `astra` by the CONSTANT `ASTRA_THEME_VERSION` (product_type `theme`),
  `surecart` by the CONSTANT `SURECART_PLUGIN_FILE`, `spectra` by the CLASS
  `UAGB_Loader`, `presto-player` by the CLASS `PrestoPlayer\Plugin`. When a
  suite's symbol is absent, its category is guard_skipped (not registered) and its
  ability files never load — abilities referencing the category are never silently
  dropped. The category labels/descriptions are byte-faithful to the alpha
  `ability-categories.php`.
- **Registration model preserved per suite** in
  `includes/abilities/suites/loader.php`: Astra / Spectra / SureCart ability files
  each add their OWN `wp_abilities_api_init` action, so the loader requires them
  behind the suite-detection guard; Presto Player ability files register DIRECTLY
  at include time, so the loader requires them from inside a `wp_abilities_api_init`
  callback (byte-faithful to the alpha), with the two Pro files (analytics, bunny)
  loaded only when `PrestoPlayer\Pro\Plugin` exists.
- **The `surecart-ecommerce` category** is named in the categories contract but
  registers zero abilities in the shipped source; it is carried in the scoped diff
  as an explicit expected-empty so the five named categories are all covered.
- Abilities register through the **`Abilities_For_AI_Registrar` compat adapter**
  (the Stage 2.1 adapter, unchanged): category defaults to the suite slug, and the
  Abilities for AI per-operation tier rule (read => free, write/delete => pro) is
  applied to the byte-faithful files (which carry no `tier` key).

#### Known issue — 1 inherited suite schema defect (flagged, shipped as-is)

The strict draft-2020-12 schema gate over the full suite emission (185 abilities,
246 schemas) surfaced **one inherited shipped-source schema defect**:
`presto-player/update-setting` — its `input_schema.properties.value.oneOf[4]` is
`array( 'type' => 'array' )` with no `items`, which the gate correctly rejects (the
`value` field is intentionally heterogeneous, a `oneOf` of string/number/boolean/
object/array; the array alternative just omits `items`). It is byte-identical to
the Abilities for AI v1.9.5 source
(`includes/suites/presto-player/settings-abilities.php:100`) — NOT introduced by
the move. The ability ships byte-as-is; the schema gate is correct; it is recorded
in `_meta.schema_allowlist` (`tests/tools/dump-suites.php`) with the ticket ref
`abilities-for-ai#179` (the orchestrator files the source-repo ticket
and updates the ref). The blocking allowlisted gate passes it as a NOTICE while
FAILing on any new or non-allowlisted invalid schema.

#### Emission gap — zero (validated, with positive control)

`contracts/fixtures/suites-coverage-gaps.json` records the static-vs-emitted delta:
**all 185 suite slugs emit under the dump stubs**, so every schema is meta-validated
by the blocking gate (unvalidated count = 0). This is smaller than Fluent's 75 (and
smaller than the brief's expectation of "larger than Fluent's"): the suites'
vendor-runtime guards sit INSIDE the ability execute callbacks, not gating the
`$reg->read/write/delete` registration lines — so stubbing only the four
suite-detection symbols (plus the Presto Pro class, `ASTRA_EXT_VER`, and one
`post_type_exists('astra_adv_header')` check) emits the full set. The empty result
is reported WITH a positive control: removing an emitted slug from the emission set
makes the gap instrument flag it, so the zero gap is a true negative, not a blind
instrument.

### Added — Abilities for Fluent Plugins suite (Stage 2.2)

The complete **Abilities for Fluent Plugins** suite (v1.2.0) moved into Mycelium
through the kernel: **1,097 abilities across 14 categories** — `fluent-crm` (250),
`fluent-boards` (188), `fluent-cart` (149), `fluent-booking` (107), `fluent-player`
(99), `fluent-community` (98), `fluent-forms` (81), `fluent-affiliate` (50),
`fluent-support` (41), `fluent-messaging` (13), `fluent-snippets` (7), `fluent` (5,
cross-module), `fluent-smtp` (5), `fluent-auth` (4). Slugs, categories, operations,
and tiers are byte-preserved against the `afp-abilities.json` contract — the
scoped fixture diff is zero-drift across all 1,097.

- **Files moved byte-identical** into `includes/abilities/fluent/includes/<module>/`,
  preserving the alpha directory layout so every internal `__DIR__` require chain
  and the one `FLUENT_ABILITIES_PATH`-relative chain (boards) resolves unchanged.
- **Module detection by Fluent product constants** (`FLUENTCRM_PLUGIN_VERSION`,
  `FLUENTCART_VERSION`, …) declared as manifest DATA in
  `includes/modules-fluent.php` (13 product modules + the cross-module `fluent`
  category, which detects on the "any Fluent product active" rule). When a
  product constant is absent, its category is guard_skipped (not registered) and
  its ability files never load.
- **The special-case routing table** (cart / affiliate / booking / crm /
  community / messaging sub-file loading) moved VERBATIM from the alpha main
  plugin file into `includes/abilities/fluent/loader.php` (a glob refactor is a
  later lane — moving the files without these if-blocks silently drops abilities).
- **The 55 `fluent_abilities_*()` compat globals** moved as the contract surface
  (helpers, schemas, security, tier-gate), with the `Fluent_Abilities_Registrar`
  compat ADAPTER (not an alias — the alpha 1-arg `( $module )` constructor differs
  from the kernel's `( $module, $category, $args )`): it preserves the alpha
  category-defaulting rule (`fluent-{module}`, or `{module}` when already
  fluent-prefixed) and the all-pro tier policy, with the kernel-injected
  permission + tier gates.

#### Migration — `ability_disabled` / meta relocation apply to the Fluent suite too

The Fluent abilities register through the same kernel `Core\Registrar`, so the
`mycelium_ability_disabled` error-code rename and the namespaced
`meta['wicked_evolutions']` placement (above) apply to every moved Fluent ability.

#### Known issue — 121 inherited Fluent schema defects (flagged, shipped as-is)

The strict draft-2020-12 schema gate over the full Fluent emission (1,030
abilities, 2,022 schemas) surfaced **121 inherited shipped-source schema defects**
across 8 categories (fluent-crm 37, fluent-booking 27, fluent-forms 23,
fluent-boards 14, fluent-cart 10, fluent-community 5, fluent-player 4, fluent-smtp
1), in two classes: array-typed schema properties missing `items`, and
`properties` declared as an empty/sequential list instead of an object map. Each
is byte-identical to the Abilities for Fluent Plugins v1.2.0 source (NOT
introduced by the move). The abilities ship byte-as-is; the schema gate is
correct; each is recorded in the `_meta.schema_allowlist`
(`tests/tools/dump-fluent-suite.php`) with the ticket ref
`abilities-for-fluent-plugins#146` — a single same-root fix campaign on the
source repo. The blocking allowlisted gate passes them as NOTICEs while
FAILing on any new or non-allowlisted invalid schema.

#### Stubbed seams (flagged)

- **License manager** (`includes/abilities/fluent/_shared/license-manager-seam.php`):
  the moved `tier-gate.php` defines `fluent_abilities_pro_gate()` (a compat global)
  which references `Fluent_Abilities_License_Manager`. The real license client is
  excluded (release/licensing stage); the seam defines only the two methods the
  tier-gate references. Tiering is kernel-injected, so the alpha pro_gate is never
  on the live path.
- **Alpha plugin constants** (`FLUENT_ABILITIES_PATH`, `FLUENT_ABILITIES_VERSION`)
  are defined as a compat shim in the Fluent loader (after the sibling-guard
  snapshot) for the byte-faithful boards + security + cross-module files.

### Changed — kernel: callable module detection + SiblingGuard decision snapshot

- `Core\Module` gained a third detection type, `callable` (a bool predicate),
  alongside `constant` and `class` — for composite rules like the Fluent
  cross-module "any product active" detection. Constants stay preferred.
- `Core\SiblingGuard` now SNAPSHOTS its active-sibling decision on first
  evaluation instead of re-scanning `defined()` each call. This is load-bearing
  for the Fluent move: the moved suite defines a `FLUENT_ABILITIES_VERSION` compat
  constant whose name is also the standalone-sibling detection signal. The guard
  is consulted at boot before that constant is defined; snapshotting prevents
  Mycelium from later detecting itself as a sibling and refusing to register
  (a self-deadlock). A real standalone sibling — which defines the constant at its
  own boot, before Mycelium's guard is constructed — is still caught.

### Added — pinned known-failures schema allowlist + Registrar callback guard (issue #9)

Two pre-conditions for the Fluent suite move landed:

- **Pinned known-failures schema allowlist (F1).** The strict draft-2020-12
  schema gate over the full emitted registrations is now BLOCKING with a named,
  ticketed exception channel, replacing the previous blanket
  `continue-on-error`. The candidate's `_meta.schema_allowlist` maps an ability
  slug to a ticket reference; an invalid schema whose slug is allowlisted passes
  as a NOTICE, while any other invalid schema FAILs the build. The allowlist is
  self-auditing — an entry that no longer matches an invalid schema surfaces as a
  stale-entry notice (the C3 pattern). The single seeded entry is the inherited
  `patterns/list-categories` defect (`abilities-for-ai#178`). The process rule
  for every move lane: a NEW inherited defect is flagged, ticketed on the source
  repo, and added to the allowlist WITH its ticket ref — never blanket-non-
  blocked, never adapted in the shipped ability.
- **Registrar callback guard (F2).** `Core\Registrar` no longer reads
  `$config['callback']` unconditionally. A registration that omits a callable
  callback now returns a typed `mycelium_missing_callback` error at registration
  time (and registers nothing) instead of emitting a PHP warning and a null
  callable that would fatal later at execute time.

### Migration — registration meta relocation (issue #7 F1)

The governed registration-meta keys `compiled` and `replaces` have moved from the
**top of the `meta` array** (their location in Abilities for AI) to a namespaced
bucket:

- Old (Abilities for AI): `meta['compiled']`, `meta['replaces']`
  (set in `src/Core/Registrar.php` and read back in `includes/activity-logger.php`).
- New (Mycelium): `meta['wicked_evolutions']['compiled']`,
  `meta['wicked_evolutions']['replaces']`.

Mycelium never redefines official top-level `meta` fields — extension keys live
only under the `wicked_evolutions` namespace bucket. Any consumer that read the
old top-level keys must read the namespaced path; the alpha top-level shape now
reads back as absent through the namespaced listener. The contracts harness
gates this placement (`contracts/bin/check_meta_shape.py`): a governed key at
the top level of any ability's `meta` is a hard failure.

### Migration — `ability_disabled` error code renamed (issue #7 F2)

The operator-facing error code emitted when an ability's operation is disabled by
the permission gate has been renamed:

- Old (Abilities for AI): `ability_disabled`
- New (Mycelium): `mycelium_ability_disabled`
  (emitted by the kernel `Core\Registrar` permission gate).

Surface: operator-facing. Any client or tooling that matched on the literal
string `ability_disabled` must match on `mycelium_ability_disabled`. The mapping
is recorded as machine-readable contract data in
`contracts/fixtures/meta-contracts.json` (`error_code_mapping`).

### Added — WordPress core ability library (Stage 2.1)

The Abilities for AI **core WordPress ability library** moved into Mycelium
through the kernel: 177 abilities across 22 categories (content, taxonomies,
plugins, media, users, comments, menus, blocks, patterns, meta, settings,
site-health, cache, cron, themes, rest, rewrite, filesystem, revisions,
multisite, diagnostic, editorial). Slugs, categories, tiers, schemas, and
permission semantics are byte-preserved (the preserved-contract fixtures are the
contract). Categories register as module-manifest data through the two-phase
WordPress Abilities API discipline; abilities register through the
`Abilities_For_AI_Registrar` compat adapter backed by the kernel
`Core\Registrar`. The vendor suites (Astra, Presto Player, Spectra, SureCart),
the Knowledge Layer, and the MCP Adapter subsystem are explicitly out of scope
for this stage and move later.

### Known issue — `patterns/list-categories` invalid output schema (flagged, shipped as-is)

The shipped Abilities for AI source for `patterns/list-categories`
(`includes/abilities/patterns-abilities.php`) carries two stray config keys —
`'compiled' => false` and `'replaces' => 'site-editor.php?p=%2Fpattern'` — pasted
INSIDE the item-properties argument of
`abilities_for_ai_schema_collection_output( 'categories', [...] )`. They emit as
invalid sub-schemas under
`output_schema.properties.categories.items.properties`: `replaces` is a string
where a schema object is required, which the strict draft-2020-12 schema gate
correctly rejects. The ability is preserved byte-faithfully and ships as-is; the
gate is correct. This is recorded for disposition (fix-forward in the Abilities
for AI source, then re-extract) — neither the moved ability nor the gate was
adapted to hide it.
