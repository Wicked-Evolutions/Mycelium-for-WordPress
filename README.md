# Mycelium

Mycelium by Wicked Evolutions is the AI Operation Layer for WordPress: the second-generation consolidation of three shipped plugins — Abilities for AI, Abilities for Fluent Plugins, and Abilities MCP Adapter — into one product. It exposes WordPress operations to AI clients through the WordPress Abilities API and the Model Context Protocol.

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
