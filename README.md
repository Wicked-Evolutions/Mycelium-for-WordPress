# Mycelium

Mycelium by Wicked Evolutions is the AI Operation Layer for WordPress: the second-generation consolidation of three shipped plugins — Abilities for AI, Abilities for Fluent Plugins, and Abilities MCP Adapter — into one product. It exposes WordPress operations to AI clients through the WordPress Abilities API and the Model Context Protocol.

For the current development baseline, active acceptance state, Studio continuation
rules, and dispositions of dated plans, begin with [Current development state](docs/development/CURRENT_STATE.md).

## Switching from the standalone plugins

Mycelium replaces three standalone plugins — Abilities for AI, Abilities for Fluent Plugins, and Abilities MCP Adapter. It is its own release; you uninstall the old plugins rather than upgrade them in place.

If any of the three standalone plugins is still active when Mycelium runs, Mycelium pauses its own ability and category registration — running both would register the same ability names twice (a runtime registry collision). This pause is a clean no-op, never a fatal and never a partial registration, and Mycelium shows a persistent admin notice naming exactly which plugin(s) to deactivate.

To switch:

1. Take a full database and plugin-files backup first. Keep a way to restore both before deleting a standalone plugin.
2. Activate Mycelium. If a standalone sibling is still active, Mycelium stays paused and the admin notice tells you which plugin to deactivate.
3. Deactivate the named standalone plugin(s), then make a fresh request and verify that Mycelium has resumed registration and that the bridge connection you rely on still works.
4. Only after that verification, uninstall the named standalone plugin(s) — Abilities for AI, Abilities for Fluent Plugins, and/or Abilities MCP Adapter. If verification fails, restore the backup and keep the standalone installation in place while investigating.

Mycelium preserves the standalone Knowledge Layer and OAuth table contracts by design. A disposable migration test has verified the exact combination of Abilities for AI 1.9.5, Abilities for Fluent Plugins 1.2.0, and Abilities MCP Adapter 1.4.9 switching to Mycelium 0.2.0: the same original OAuth grant, ordinary renewal, Knowledge and OAuth data, uninstall-after-verification, and backup rollback all worked. This is evidence for that tested combination, not a promise that every older installation or credential will survive. If a bridge connection does not work after the switch, investigate and restore the previous setup as needed; repeat authorization only when the server shows the old grant is unusable.

The disposable migration gate follows the same order: it verifies the resumed
Mycelium installation while inactive sibling files are still present, then
uninstalls and verifies again, and finally proves the backup rollback. Its MCP
checks require a valid JSON-RPC `initialize` result, not merely an HTTP 200.
A non-OAuth tables-only run is explicitly partial: every OAuth checkpoint is
reported as skipped, never as passed.

Warnings for four inherited duplicate tool names recurred in the old standalone
baseline, guard, and rollback phases; none were observed in the Mycelium-only
phases. Direct comparison of duplicate registration attempts and REST route
callback multiplicity was not completed; [#120](https://github.com/Wicked-Evolutions/Mycelium-for-WordPress/issues/120)
remains open for that unmeasured verification follow-up. This does not change the backup,
verification, and rollback steps above.

## `contracts/` — the preserved-contract harness

`contracts/` is a do-not-break gate. Every future Mycelium build is machine-diffed against fixtures extracted from the three shipped plugins at their alpha versions (Abilities for AI v1.9.5, Abilities for Fluent Plugins v1.2.0, Abilities MCP Adapter v1.4.9). A contract item present in a fixture but missing or altered in a build is a FAIL; items a build *adds* are reported but never fail (growth is allowed, removal/rename is not).

- `contracts/fixtures/` — the eight preserved-contract fixtures (the do-not-break lists): ability slug inventories per plugin (`afa-abilities.json`, `afp-abilities.json`, `adapter-abilities.json`), the category registry, the adapter OAuth/MCP surface, compat global functions and class aliases, fired hooks and option keys, and the Knowledge Layer tables and routes.
- `contracts/HARNESS-DESIGN.md` — the design the checks implement.
- `contracts/bin/` — one runnable check per fixture plus a strict JSON Schema draft-2020-12 meta-validator, the static extraction scanner, and a runner. All are Python 3, stdlib only (no pip dependencies). Each check reads a *candidate snapshot* of the same shape as the fixtures, so the same check runs against a static extraction of a future build and against a runtime `discover-abilities` dump.

A check exits `0` on PASS and `1` on FAIL with a diff report naming exactly what is missing, changed, or added.

## Running a check locally

Self-check the whole harness (every check, fixture-vs-fixture — all must PASS):

```
python3 contracts/bin/run-all.py
```

Run one check against a candidate snapshot (a static extraction or a runtime dump, same shape as the fixture):

```
python3 contracts/bin/check_abilities.py path/to/candidate.json --fixture contracts/fixtures/afa-abilities.json
```

Generate a candidate ability snapshot from a plugin source tree:

```
python3 contracts/bin/extract-registry.py --root path/to/build -o candidate-abilities.json
```

Run the full suite against a directory of candidate snapshots:

```
python3 contracts/bin/run-all.py --candidates path/to/snapshots
```
