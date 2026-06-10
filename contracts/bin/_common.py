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


def standard_args(description, default_fixture):
    """Return parsed args with --fixture (default the repo fixture) and a
    positional candidate snapshot path. Both are snapshots of identical shape."""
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
    return p.parse_args()


def report(check_name, *, checked, missing, changed, added, guard_skipped=None):
    """Print a uniform report and return the exit code.

    missing / changed  -> FAIL (a preserved contract item is gone or altered)
    added / guard_skipped -> informational only
    """
    guard_skipped = guard_skipped or []
    print(f"== {check_name} ==")
    print(f"checked={checked} "
          f"missing={len(missing)} changed={len(changed)} "
          f"added={len(added)} guard_skipped={len(guard_skipped)}")
    if missing:
        print("\nMISSING (in fixture, absent from candidate) — FAIL:")
        for item in missing:
            print(f"  - {item}")
    if changed:
        print("\nCHANGED (present but altered vs fixture) — FAIL:")
        for item in changed:
            print(f"  ~ {item}")
    if added:
        print("\nADDED (in candidate, not in fixture) — informational, additive-OK:")
        for item in added:
            print(f"  + {item}")
    if guard_skipped:
        print("\nGUARD-SKIPPED (conditional contract, detection guard not satisfied) — informational:")
        for item in guard_skipped:
            print(f"  ? {item}")
    ok = not missing and not changed
    print("\nRESULT:", "PASS" if ok else "FAIL")
    return PASS if ok else FAIL


def fail_hard(msg):
    print(f"ERROR: {msg}", file=sys.stderr)
    sys.exit(FAIL)
