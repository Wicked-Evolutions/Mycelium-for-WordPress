#!/usr/bin/env python3
"""Stage C1 precise-diff proof (ledger Slot 17 / plan D-A).

Proves the namespace rename is EXACTLY the 28 intended native slugs and nothing
else, against the frozen A0 baseline:

  1. baseline and new fixture each hold 28 abilities;
  2. old->new is a 1:1 map, new slug == 'mycelium/' + old slug for all 28;
  3. every non-slug field (category, operation, tier, registration, module) is
     byte-stable per slug;
  4. category_counts and _meta are byte-identical (byte-for-byte);
  5. afa / afp / adapter fixtures + the baseline itself are unchanged in git.

Stdlib only. Exit 0 iff every assertion holds.
Run: python3 contracts/tests/precise_diff_c1.py
"""
import json
import os
import subprocess
import sys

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
    check(len(new["abilities"]) == 28, f"new fixture has 28 abilities (got {len(new['abilities'])})")

    base_by = {a["slug"]: a for a in base["abilities"]}
    new_by = {a["slug"]: a for a in new["abilities"]}
    check(len(base_by) == 28 and len(new_by) == 28, "both have 28 distinct slugs")

    print("== 2. old->new is 1:1, new == 'mycelium/' + old ==")
    expected_new = {"mycelium/" + s for s in base_by}
    check(set(new_by) == expected_new, "new slug set == { 'mycelium/'+old } exactly")
    check(len(set(base_by) & set(new_by)) == 0, "no slug is unchanged (all 28 renamed)")

    print("== 3. per-slug non-slug fields byte-stable ==")
    fields = ("category", "operation", "tier", "registration", "module")
    for old_slug, ba in sorted(base_by.items()):
        new_slug = "mycelium/" + old_slug
        na = new_by.get(new_slug)
        if na is None:
            check(False, f"{new_slug} present in new fixture")
            continue
        for f in fields:
            check(ba.get(f) == na.get(f),
                  f"{old_slug} -> {new_slug}: {f} stable ({ba.get(f)!r})")
        # No stray keys added/removed besides slug value.
        check(set(ba.keys()) == set(na.keys()),
              f"{old_slug}: same key set {sorted(ba.keys())}")

    print("== 4. category_counts + _meta byte-identical ==")
    check(json.dumps(base["category_counts"], sort_keys=True) ==
          json.dumps(new["category_counts"], sort_keys=True),
          "category_counts byte-identical")
    check(json.dumps(base["_meta"], sort_keys=True) ==
          json.dumps(new["_meta"], sort_keys=True),
          "_meta byte-identical")

    print("== 5. frozen fixtures unchanged in git ==")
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
    print("PRECISE-DIFF: PASS (exactly 28 renamed, nothing else changed)")
    sys.exit(0)


if __name__ == "__main__":
    main()
