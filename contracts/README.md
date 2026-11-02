# Mycelium compatibility contracts

`contracts/` is a do-not-break gate. The fixtures preserve ability inventories, categories, the adapter OAuth/MCP surface, compatibility globals, hooks and option keys, and Knowledge Layer tables and routes from the predecessor plugins. A candidate may add items, but a preserved item may not silently disappear or change.

See [HARNESS-DESIGN.md](HARNESS-DESIGN.md) for the contract design.

## Checks

Self-check every fixture:

```sh
python3 contracts/bin/run-all.py
```

Check one candidate snapshot against a fixture:

```sh
python3 contracts/bin/check_abilities.py path/to/candidate.json --fixture contracts/fixtures/afa-abilities.json
```

Generate a candidate ability snapshot from plugin source:

```sh
python3 contracts/bin/extract-registry.py --root path/to/build -o candidate-abilities.json
```

Run every contract against a directory of candidate snapshots:

```sh
python3 contracts/bin/run-all.py --candidates path/to/snapshots
```
