# Changelog

All notable changes to Mycelium are recorded here. Mycelium consolidates
Abilities for AI, Abilities for Fluent Plugins, and Abilities MCP Adapter into
one product; entries note the migration semantics a consumer of the alpha
plugins must know.

The format follows [Keep a Changelog](https://keepachangelog.com/); this project
is pre-release (0.x) and versions are not yet tagged.

## [Unreleased]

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
`abilities-for-ai#PENDING-TICKET` (the orchestrator files the source-repo ticket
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
