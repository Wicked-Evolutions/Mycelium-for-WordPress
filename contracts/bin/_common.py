#!/usr/bin/env python3
"""Shared helpers for the preserved-contract check scripts.

Every check is a small Python 3 stdlib-only program that:
  - loads a fixture (the do-not-break list) and a candidate snapshot,
  - diffs the contract surface defined for that fixture,
  - prints a human-readable report,
  - exits 0 (PASS) when nothing is missing/changed, 1 (FAIL) otherwise.

Candidate snapshots are the SAME SHAPE as the fixtures, so a check runs
identically against:
  - a static extraction of a future merged build (contracts/bin/extract-registry.py), or
  - a runtime `discover-abilities` / registry dump from a booted instance, or
  - the fixture itself (self-check / fixture-vs-fixture smoke test).

Additive change (items the candidate ADDS) is reported but never fails the
build; removal or change of a preserved item fails. This mirrors the design
note: removal/rename is the regression we gate; growth is allowed.
"""
import argparse
import json
import sys

PASS = 0
FAIL = 1


def load_json(path):
    with open(path, encoding="utf-8") as fh:
        return json.load(fh)


# --- Snapshot runtime-mode model (issue #1 Finding 1 + Finding 4) -----------
#
# A candidate snapshot MAY declare a `_runtime` block:
#
#   "_runtime": {
#     "mode": "static" | "full-stack" | "partial",
#     "guards": { "<module>": true|false, ... }      # required for non-static
#   }
#
# Semantics:
#   - mode ABSENT (or mode == "static"): today's behavior — a static slug
#     inventory. Schemas optional, guarded categories absent => guard_skipped.
#     Mode-absent inputs are byte-identical in behavior to the pre-mode harness.
#   - mode == "full-stack" | "partial": this is a RUNTIME snapshot. The probe
#     declares which detection guards it observed. Checks then FAIL when a
#     guard is reported TRUE but its categories/abilities are absent. In
#     full-stack mode the snapshot additionally asserts completeness: a guard
#     reported FALSE FAILs unless the module is listed in `expected_inactive`.
#
# `_runtime` is metadata only; it never appears in the contract diff.

VALID_MODES = ("static", "full-stack", "partial")


def runtime_block(doc):
    """Return the snapshot's `_runtime` dict, or None when absent.

    Validates shape: when present, `mode` must be one of VALID_MODES and
    `guards` (if present) must map module slugs to booleans. A malformed
    `_runtime` block is a hard error — a runtime probe emitting garbage must
    not silently degrade to static behavior."""
    rt = doc.get("_runtime")
    if rt is None:
        return None
    if not isinstance(rt, dict):
        fail_hard("_runtime must be an object")
    mode = rt.get("mode", "static")
    if mode not in VALID_MODES:
        fail_hard(f"_runtime.mode {mode!r} invalid (allowed: {list(VALID_MODES)})")
    guards = rt.get("guards", {})
    if not isinstance(guards, dict):
        fail_hard("_runtime.guards must be an object mapping module -> bool")
    for name, val in guards.items():
        if not isinstance(val, bool):
            fail_hard(f"_runtime.guards.{name} must be a boolean, got {val!r}")
    ei = rt.get("expected_inactive", [])
    if not isinstance(ei, list) or not all(isinstance(x, str) for x in ei):
        fail_hard("_runtime.expected_inactive must be an array of strings")
    return rt


def runtime_mode(doc):
    """Return the declared mode ('static' if `_runtime` is absent)."""
    rt = runtime_block(doc)
    return (rt or {}).get("mode", "static")


def is_runtime_snapshot(doc):
    """True when the snapshot declares a non-static (runtime) mode."""
    return runtime_mode(doc) in ("full-stack", "partial")


def standard_args(description, default_fixture, add_args=None):
    """Return parsed args with --fixture (default the repo fixture) and a
    positional candidate snapshot path. Both are snapshots of identical shape.

    `add_args` is an optional callable receiving the ArgumentParser so a check
    can declare extra flags (e.g. check_schemas' --min-schemas) without losing
    the shared candidate/--fixture surface."""
    p = argparse.ArgumentParser(description=description)
    p.add_argument(
        "candidate",
        help="Path to the candidate registry/contract snapshot JSON "
        "(static extraction or runtime dump). Same shape as the fixture.",
    )
    p.add_argument(
        "--fixture",
        default=default_fixture,
        help="Path to the preserved-contract fixture (the do-not-break list). "
        "Defaults to the bundled fixture next to this harness.",
    )
    if add_args is not None:
        add_args(p)
    return p.parse_args()


def report(check_name, *, checked, missing, changed, added,
           guard_skipped=None, failed=None, notices=None):
    """Print a uniform report and return the exit code.

    missing / changed / failed -> FAIL
      missing  : a preserved contract item is gone
      changed  : a preserved contract item is altered
      failed   : a mode/guard/floor expectation was violated (runtime-mode
                 checks route here so the message names the expectation, not a
                 fixture diff)
    added / guard_skipped / notices -> informational only
    """
    guard_skipped = guard_skipped or []
    failed = failed or []
    notices = notices or []
    print(f"== {check_name} ==")
    # The `failed=` token is appended only when the runtime-mode/guard/floor
    # channel is exercised, so a mode-absent static run prints the exact header
    # it printed before the mode model existed (byte-identical static behavior).
    header = (f"checked={checked} "
              f"missing={len(missing)} changed={len(changed)} "
              f"added={len(added)} guard_skipped={len(guard_skipped)}")
    if failed:
        header += f" failed={len(failed)}"
    print(header)
    if missing:
        print("\nMISSING (in fixture, absent from candidate) — FAIL:")
        for item in missing:
            print(f"  - {item}")
    if changed:
        print("\nCHANGED (present but altered vs fixture) — FAIL:")
        for item in changed:
            print(f"  ~ {item}")
    if failed:
        print("\nFAILED (runtime-mode / guard / floor expectation violated) — FAIL:")
        for item in failed:
            print(f"  x {item}")
    if added:
        print("\nADDED (in candidate, not in fixture) — informational, additive-OK:")
        for item in added:
            print(f"  + {item}")
    if guard_skipped:
        print("\nGUARD-SKIPPED (conditional contract, detection guard not satisfied) — informational:")
        for item in guard_skipped:
            print(f"  ? {item}")
    if notices:
        print("\nNOTICE:")
        for item in notices:
            print(f"  i {item}")
    ok = not missing and not changed and not failed
    print("\nRESULT:", "PASS" if ok else "FAIL")
    return PASS if ok else FAIL


def fail_hard(msg):
    print(f"ERROR: {msg}", file=sys.stderr)
    sys.exit(FAIL)
