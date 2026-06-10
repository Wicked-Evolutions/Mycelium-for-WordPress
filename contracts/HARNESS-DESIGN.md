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
