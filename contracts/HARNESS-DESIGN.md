# Preserved-Contract Test Harness — Design Note (Stage 0)

Date: 2026-06-10. Fixtures extracted from: abilities-for-ai v1.9.5,
abilities-for-fluent-plugins v1.2.0, abilities-mcp-adapter v1.4.9.
All fixture counts are static-extraction counts (what the source registers),
not runtime registry counts (which depend on active target plugins and
enabled modules).

## Principle

Each fixture file is a do-not-break list. The harness boots a WordPress
instance (wp-env or Playground CLI) with the merged-plugin build active,
extracts the same contract surface from the RUNNING build, and diffs it
against the fixture. A contract item missing from the build is a FAIL.
Items the build ADDS are reported but do not fail (additive change is
allowed; removal/rename is not).

## One check per fixture file

### 1. abilities-{repo}.json (x3) — ability slug inventory
Boot with all target plugins active (full-stack test site so every module
registers), fire `wp_abilities_api_init`, read `wp_get_abilities()`.
- PASS: every fixture slug present in the runtime registry, with matching
  category and matching annotations-derived operation (readonly→read,
  destructive→delete, else write). Tier (`meta.tier`) matches.
- FAIL: any fixture slug absent, or present with changed category/operation/
  tier. Conditional suites (spectra/surecart/astra/presto-player, fluent-*)
  are checked only when their detection guard is satisfied in the test
  environment; the harness must assert the guard status explicitly rather
  than silently skipping (report: checked N, guard-skipped M, missing 0).

### 2. categories.json — category registry
Fire `wp_abilities_api_categories_init`, read the category registry.
- PASS: all 42 fixture slugs registered (guard-conditional ones evaluated as
  in check 1).
- FAIL: any category slug missing — WordPress silently drops abilities whose
  category is unregistered, so a missing category cascades into check 1
  failures; the harness should report category failures first.

### 3. oauth-contracts.json — adapter OAuth/MCP surface
- Tables: after activation, `SHOW TABLES LIKE '{prefix}kl_oauth_%'` returns
  all four; `get_option('abilities_oauth_db_version') === '1.2.0'` (or the
  fixture-updated value).
- Endpoints: HTTP GET each of the three /.well-known/ paths → 200 JSON;
  the RFC 8414 body advertises exactly the fixture's endpoint shapes.
  REST routes /mcp/oauth/{register,token,revoke} exist in the route table
  with GET+POST; /mcp/abilities-mcp-adapter-default-server exists with
  POST/GET/DELETE/OPTIONS.
- Protocol: `initialize` over real HTTP negotiates each version in
  `supported_versions` and reflects it back.
- PASS: all of the above. FAIL: any path 404s, any table absent, version
  list shrinks (growing the list is additive-OK).

### 4. compat-globals.json — global functions and class aliases
Pure PHP check inside the booted instance:
`function_exists()` for all 55 fluent_abilities_* and 62 abilities_for_ai_*
names; `class_exists('Fluent_Abilities_Registrar')` and
`class_exists('Abilities_For_AI_Registrar')` resolve to the namespaced
Registrar classes.
- PASS: every name defined. FAIL: any undefined — module files and
  third-party code call these unconditionally; one missing name is a fatal
  at runtime.

### 5. hooks-and-options.json — extension contracts
- Hooks: static grep of the merged build's source for each fired hook name
  (do_action/apply_filters with the exact string). Runtime verification for
  the cheap ones: add a listener for `mcp_adapter_init` and assert it fires
  during boot.
- Options: assert each option name is still the key the code reads/writes
  (static grep), and for the version options assert the runtime values
  (`kl_schema_version` = 0.7.0, `abilities_oauth_db_version` = 1.2.0, or
  fixture-updated values).
- PASS: every hook name and option key present in the build. FAIL: any
  renamed or removed. Note: `wp_abilities_suite_permissions` is recorded in
  the fixture as NOT FOUND at these versions — the harness must not require it.

### 6. kl-tables.json — Knowledge Layer surface
After activation: all nine `{prefix}kl_*` tables exist; REST index
`/wp-json/abilities-kl/v1` lists the namespace; each fixture route is
present in the route table (compare against
`rest_get_server()->get_routes('abilities-kl/v1')`).
- PASS: all tables + routes present. FAIL: any missing.

## Strict draft-2020-12 schema validation check

For every ability in the runtime registry: extract `input_schema` and
`output_schema` and validate each as a SCHEMA (not as data) against the
JSON Schema draft 2020-12 meta-schema using a strict validator
(e.g. python jsonschema with format checks, or ajv in strict mode).
This catches the known silent-failure class: `'properties' => (object) array()`,
array types missing `items`, invalid type names. WordPress core validates
leniently and drops or misbehaves silently; the harness is the strict gate.
- PASS: every schema is a valid draft-2020-12 schema.
- FAIL: any schema rejected; report ability slug + validator error verbatim.

## Real-HTTP registration canary

A static registry diff cannot catch hook-order or fatal-on-boot regressions.
Canary: against the booted instance, over real HTTP (not internal dispatch):
1. `initialize` handshake on /wp-json/mcp/abilities-mcp-adapter-default-server
   → session id issued.
2. `tools/list` (or mcp-adapter/discover-abilities) → tool count is compared
   to the fixture-derived expected count for the active plugin set.
3. Execute one known-safe readonly ability per repo
   (`suite/get-status`, `fluent/get-active-modules`, `mcp-adapter/get-started`)
   → 200, JSON-RPC result, no error member.
- PASS: all three steps succeed. FAIL: any HTTP error, handshake failure,
  count below expectation, or error result.

## Reporting

Single JSON report per CI run: per-check {checked, passed, missing[],
changed[], added[], guard_skipped[]}. `missing` or `changed` non-empty
anywhere = red build. `added` is informational and feeds fixture updates
(fixtures are regenerated deliberately, never auto-updated by CI).

## Stage 0 implementation notes

What the Stage 0 seed implements vs. what the design above describes in full
(recorded here so the design and the code stay honest with each other):

- The `contracts/bin/check_*.py` scripts implement the static-diff core of
  checks 1-6 plus the schema meta-validation, each reading a *candidate
  snapshot* of the same shape as its fixture. The same script runs against a
  static extraction (`contracts/bin/extract-registry.py`) and against a
  runtime `discover-abilities` / registry dump.

- Schema meta-validation: the design says "for every ability in the runtime
  registry." The Stage 0 *fixtures are static slug inventories and carry no
  input_schema/output_schema* (see each ability fixture's `_meta.method`), so
  the check validates every schema *present in the candidate it is given* and
  reports the count. Against the static fixtures it finds zero schemas and
  passes (nothing to meta-validate); against a runtime/registry snapshot it is
  the strict draft-2020-12 gate. The validator is a focused stdlib
  implementation (no pip deps); its keyword coverage is documented in
  `check_schemas.py`.

- The booting half of the design — real WordPress instance, `function_exists`/
  `class_exists`/`SHOW TABLES` runtime assertions, the real-HTTP registration
  canary, and the `initialize` protocol negotiation — is intentionally NOT in
  the Stage 0 seed: there is no plugin code yet. Those run when a merged build
  exists. A runtime probe writes its observations into the same snapshot shape
  these checks already consume, so no check needs rewriting to go live; CI
  gains a job that produces the snapshot and points `run-all.py --candidates`
  at it.

## Snapshot mode model (issues #1 + #7 — harness hardening)

The Stage 0 checks were static-inventory only: a candidate with zero schemas or
a guarded category absent always PASSed, which is correct for a static slug
extraction but a *false-PASS* for a runtime/registry dump whose surfaces were
stripped by a regression. The mode model closes that gap WITHOUT changing
static behavior.

A candidate snapshot MAY declare a top-level `_runtime` block:

```json
{ "_runtime": {
    "mode": "static" | "full-stack" | "partial",
    "guards": { "surecart": true, "spectra": false, "astra": true,
                "presto-player": true, "fluent": true },
    "expected_inactive": ["surecart"]
} }
```

- **mode absent / `static`** — today's behavior, unchanged. Schemas optional;
  guarded categories absent => `guard_skipped`; mode-absent output is
  byte-identical to the pre-mode harness (verified by diff against HEAD).
- **`partial`** — a runtime snapshot of a partial environment. Schemas required
  (floor 1, override `--min-schemas N`). A guard reported **true** whose
  categories/abilities are absent => **FAIL** (it was supposed to be present).
  A guard reported **false** => `guard_skipped` (legitimately not installed).
- **`full-stack`** — a runtime snapshot of a complete test site. Everything in
  `partial`, plus: any guarded category whose guard is **false / missing from
  the guards map** => **FAIL** unless the module is listed in
  `expected_inactive`. This is the case the external review flagged: a missing
  SureCart/Spectra/Astra/Presto/Fluent surface must not pass silently when the
  site claims to be full-stack.

`_runtime` is metadata only — it never appears in the contract diff. A
malformed `_runtime` (bad mode, non-bool guard, non-array `expected_inactive`)
is a hard error, so a probe emitting garbage cannot silently degrade to static.

### check_schemas — runtime schema floor (#1 Finding 1)

`check_schemas.py` gains `--min-schemas N`. For a runtime snapshot
(`mode` = full-stack/partial) the schema count must meet the floor (default 1,
or `--min-schemas`); a 0-or-degraded-schema runtime dump FAILs. Static snapshots
are unaffected (0 schemas still PASS) unless a caller explicitly passes a
positive `--min-schemas`.

### check_abilities / check_categories — guard expectations (#1 Finding 4)

Both checks read `_runtime.guards`. A guard reported true that leaves its
surfaces absent FAILs (was `guard_skipped`); in full-stack mode a guard
reported false/missing FAILs unless `expected_inactive` lists the module. The
guard name keys on the category slug (`surecart`, `spectra`, `astra`,
`presto-player`).

### check_abilities — duplicate-slug hard check (#1 Finding 5)

Duplicate slugs are detected in `find_duplicate_slugs()` BEFORE the
last-write-wins `index_by_slug()` collapses them. Each duplicate FAILs, named,
unless the candidate carries an explicit `_meta.intentional_duplicates: [...]`
allowlist (the future alias/deprecation policy hook — load-bearing for Slot 7
vendor coexistence). Applies in all modes.

### check_abilities — slug-level runtime conditionals (#30)

Some abilities register only under a named install-topology context — the moved
core library registers 9 slugs (6 `multisite/*`, `content/clone-to-site`,
`diagnostic/network-overview`, `diagnostic/multisite-map`) only when
`is_multisite()` is true (the `multisite` module file returns early on
single-site; the content/diagnostic pair sit behind `if ( is_multisite() )`).
Their CATEGORIES are NOT `detection_guard` categories — content/diagnostic/
multisite carry always-on slugs too — so the category-level guard mechanism
cannot express this: the guard has to live on the SLUG.

A fixture ability MAY therefore carry an additive `runtime_conditional` key
naming the context (the master `afa-abilities.json` flags exactly those 9 with
`"runtime_conditional": "multisite"`; the frozen slug/category/operation/tier
surface is untouched — flags are additive). When such a slug is absent from the
candidate, its expected state resolves against the candidate's
`_runtime.guards[<context>]` — the SAME guards map the category branch reads,
keyed by context name instead of category:

- guard reported **false** → `guard_skipped` (context off; the conditional
  registration was correctly skipped — a single-site emit skipping the multisite
  surfaces, NAMED in the report, never a silent drop);
- guard reported **true** but the slug absent → **FAIL** (context on; the
  conditional surface regressed);
- context **undeclared** → the slug is **required** (missing/FAIL) — the skip
  must be earned by an explicit context declaration; strict-safe.

The Stage 2.1 CI emit (`dump-core-library.php`) declares
`$GLOBALS['_wp_test_is_multisite'] = true` before the stubs load and stamps
`_runtime.guards.multisite = true`, so all 177 in-scope slugs (the 9 included)
are emitted and diffed live — the gate is not merely un-reddened, it now
verifies the multisite surfaces rather than skipping them. (Before #30 the emit
carried a dead `if ( ! function_exists( 'is_multisite' ) )` stub that never
fired — the stubs define `is_multisite()` first — so the emit silently fell back
to single-site and the 9 slugs read as missing, reddening the gate since
2026-06-11.)

### check_meta_shape — registration meta placement (#7 F1)

New check + fixture `contracts/fixtures/meta-contracts.json`. The slug fixtures
carry no `meta`, so `run-all.py` could not catch a regression that puts the
consumed `compiled`/`replaces` keys back at the TOP of meta instead of under
the namespaced `meta['wicked_evolutions']` bucket. The alpha stores them
top-level (`src/Core/Registrar.php:157,161`) and reads them back
(`includes/activity-logger.php:209,273`); Mycelium's forward-migrated location
is namespaced (ActivityListener reads ONLY there). `check_meta_shape.py` FAILs
when a governed key appears top-level in any meta-bearing ability; a static slug
snapshot (no meta) SKIPS with an explicit notice (never a silent pass). The
fixture also records the documented operator-facing error-code mapping
(`ability_disabled` → `mycelium_ability_disabled`, #7 F2) as contract data for
the future CHANGELOG gate.

### CI de-duplication (#1 Finding 2)

`.github/workflows/contracts.yml` previously ran the schema check twice (an
explicit per-fixture loop AND `run-all.py`). The explicit loop is removed;
`run-all.py` is the single path. CI also runs `contracts/tests/redgreen.py`.

### Hygiene (#1 Finding 6)

`run-all.py` header prints use `flush=True` so they no longer interleave after
child output.

### Red-green proofs

`contracts/tests/redgreen.py` builds corrupted/legitimate snapshots in a temp
dir and asserts each new FAIL/PASS path: zero-schema full-stack FAILs;
guard-true-but-absent FAILs (abilities + categories); duplicate slug FAILs;
allowlisted duplicate PASSes; top-level `compiled`/`replaces` FAILs; namespaced
PASSes; mode-absent static PASSes. The #30 slug-level runtime-conditional cases:
single-site emit (guards.multisite false) skips the 9 flagged slugs NAMEDLY and
PASSes; a NON-flagged removal still FAILs; a multisite emit (guards.multisite
true) that drops a flagged slug FAILs; the full multisite set PASSes; the 9
absent with the context UNDECLARED are required and FAIL (skip is never silent). Stdlib only; run directly or via CI.
