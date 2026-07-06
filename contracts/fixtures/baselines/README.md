# Fixture baselines

Frozen snapshots that later stages diff against. Files here are never edited —
a baseline that moves is not a baseline.

## mycelium-abilities-pre-rename-baseline.json

Stage A0 snapshot (2026-07-06) of `contracts/fixtures/mycelium-abilities.json`:
the 28 Mycelium-native ability slugs (agents 6, approvals 4, chat 4, jobs 6,
skills 8) under their OLD 2-segment names, byte-identical to the live fixture
at the moment the baseline was taken (after the A0 `category_counts`
housekeeping fix, before any rename work).

Purpose: the Stage C1 namespace rename (`agents/list` -> `mycelium/agents/list`
etc., ledger Slot 17 / plan D-A) must be provable as a PRECISE diff against
this file — exactly the 28 intended native slugs renamed and nothing else.
`knowledge/*` is NOT part of the rename scope (shipped frozen surface in
`afa-abilities.json`); no `memory/*` abilities exist.
