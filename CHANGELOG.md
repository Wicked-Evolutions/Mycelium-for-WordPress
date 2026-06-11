# Changelog

All notable changes to Mycelium are recorded here. Mycelium consolidates
Abilities for AI, Abilities for Fluent Plugins, and Abilities MCP Adapter into
one product; entries note the migration semantics a consumer of the alpha
plugins must know.

The format follows [Keep a Changelog](https://keepachangelog.com/); this project
is pre-release (0.x) and versions are not yet tagged.

## [Unreleased]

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
