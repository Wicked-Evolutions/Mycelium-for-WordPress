#!/usr/bin/env python3
"""Stage C1 precise-diff proof (ledger Slot 17 / plan D-A) — additions-aware.

Proves the namespace rename is EXACTLY the 28 intended native slugs and nothing
else, against the frozen A0 baseline — while ALLOWING the native surface to
grow after C1 (J's merge-train ruling, 2026-07-07): post-C1 additions must be
3-segment `mycelium/*` slugs absent from the baseline, and are reported as an
explicit count, never silently absorbed. The C1 proof stays green on main
permanently:

  1. the baseline holds exactly 28 abilities; the live fixture holds >= 28;
  2. every baseline slug maps 1:1 to 'mycelium/' + old slug in the live
     fixture (the 28 renames, byte-stable per-slug fields);
  3. every non-slug field (category, operation, tier, registration, module)
     of the 28 renamed abilities is byte-stable;
  4. every ADDITIONAL slug (present in the live fixture, not a rename target)
     is 3-segment 'mycelium/*' and absent from the baseline; additions are
     counted and listed explicitly;
  5. category_counts / _meta stay COHERENT with the live ability list (the
     baseline's copies cover only the 28 — additions legitimately change
     them, so coherence, not byte-identity, is the invariant);
  6. afa / afp / adapter / categories / oauth fixtures + the baseline itself
     are unchanged in git.

Stdlib only. Exit 0 iff every assertion holds.
Run: python3 contracts/tests/precise_diff_c1.py
"""
import json
import os
import subprocess
import sys
from collections import Counter

HERE = os.path.dirname(os.path.abspath(__file__))
FIX = os.path.normpath(os.path.join(HERE, os.pardir, "fixtures"))
ROOT = os.path.normpath(os.path.join(HERE, os.pardir, os.pardir))

BASELINE = os.path.join(FIX, "baselines", "mycelium-abilities-pre-rename-baseline.json")
NEW = os.path.join(FIX, "mycelium-abilities.json")

errors = []


def check(cond, msg):
    if not cond:
        errors.append(msg)
        print(f"  XX {msg}")
    else:
        print(f"  OK {msg}")


def load(p):
    with open(p, encoding="utf-8") as fh:
        return json.load(fh)


def main():
    base = load(BASELINE)
    new = load(NEW)

    print("== 1. counts ==")
    check(len(base["abilities"]) == 28, f"baseline has 28 abilities (got {len(base['abilities'])})")
    check(len(new["abilities"]) >= 28, f"live fixture has >= 28 abilities (got {len(new['abilities'])})")

    base_by = {a["slug"]: a for a in base["abilities"]}
    new_by = {a["slug"]: a for a in new["abilities"]}
    check(len(base_by) == 28, "baseline has 28 distinct slugs")
    check(len(new_by) == len(new["abilities"]), "live fixture slugs are distinct")

    print("== 2. the 28 renames: old->new 1:1, new == 'mycelium/' + old ==")
    expected_renames = {"mycelium/" + s for s in base_by}
    missing_renames = expected_renames - set(new_by)
    check(not missing_renames,
          f"every baseline slug present as its mycelium/ rename (missing: {sorted(missing_renames)})")
    check(len(set(base_by) & set(new_by)) == 0, "no baseline slug survives unrenamed")

    print("== 3. per-slug non-slug fields byte-stable for the 28 ==")
    fields = ("category", "operation", "tier", "registration", "module")
    for old_slug, ba in sorted(base_by.items()):
        new_slug = "mycelium/" + old_slug
        na = new_by.get(new_slug)
        if na is None:
            continue  # already reported in section 2
        for f in fields:
            check(ba.get(f) == na.get(f),
                  f"{old_slug} -> {new_slug}: {f} stable ({ba.get(f)!r})")
        check(set(ba.keys()) == set(na.keys()),
              f"{old_slug}: same key set {sorted(ba.keys())}")

    print("== 4. post-C1 additions: 3-segment mycelium/*, absent from baseline ==")
    additions = sorted(set(new_by) - expected_renames)
    for slug in additions:
        check(slug.startswith("mycelium/") and slug.count("/") == 2,
              f"addition {slug} is 3-segment mycelium/*")
        check(slug not in base_by and slug[len("mycelium/"):] not in base_by,
              f"addition {slug} has no baseline ancestry")
    print(f"  ** post-C1 native additions: {len(additions)}"
          + (f" ({', '.join(additions)})" if additions else ""))

    print("== 5. category_counts + _meta coherent with the live ability list ==")
    actual_counts = Counter(a["category"] for a in new["abilities"])
    check(dict(sorted(actual_counts.items())) == dict(sorted(new["category_counts"].items())),
          f"category_counts coherent (declared == computed: {dict(sorted(actual_counts.items()))})")
    check(int(new["_meta"].get("total_call_sites", -1)) == len(new["abilities"]),
          f"_meta.total_call_sites == ability count ({len(new['abilities'])})")
    check(int(new["_meta"].get("distinct_slugs", -1)) == len(new_by),
          f"_meta.distinct_slugs == distinct count ({len(new_by)})")

    print("== 6. frozen fixtures unchanged in git ==")
    for rel in ("contracts/fixtures/afa-abilities.json",
                "contracts/fixtures/afp-abilities.json",
                "contracts/fixtures/adapter-abilities.json",
                "contracts/fixtures/categories.json",
                "contracts/fixtures/oauth-contracts.json",
                "contracts/fixtures/baselines/mycelium-abilities-pre-rename-baseline.json"):
        rc = subprocess.run(["git", "diff", "--quiet", "--", rel], cwd=ROOT).returncode
        check(rc == 0, f"{rel} unchanged in git")

    print("\n== mapping table (old -> new) ==")
    for old_slug in sorted(base_by):
        print(f"  {old_slug:24s} -> mycelium/{old_slug}")

    print("\n" + "=" * 56)
    if errors:
        print(f"PRECISE-DIFF: FAIL ({len(errors)} problems)")
        sys.exit(1)
    print(f"PRECISE-DIFF: PASS (28 renames 1:1 byte-stable; "
          f"{len(additions)} post-C1 native addition(s), all 3-segment mycelium/*)")
    sys.exit(0)


if __name__ == "__main__":
    main()
