#!/usr/bin/env python3
"""Check 1 (design 1) — ability slug inventory diff.

For one ability fixture (afa-abilities.json, afp-abilities.json, or
adapter-abilities.json) vs a candidate snapshot of the same shape:

  PASS: every fixture slug is present in the candidate, with matching
        category, matching operation (read/write/delete), and matching tier.
  FAIL: any fixture slug absent, or present with a changed
        category / operation / tier.

Additive: candidate slugs not in the fixture are reported, never fail.

Conditional suites: abilities whose category is a guard-conditional category
(per categories.json — e.g. spectra/surecart/astra/presto-player) are only
required when that category is present in the candidate. If the candidate omits
a guarded category entirely, the abilities under it are reported as
guard_skipped rather than missing — the design's "assert the guard status
explicitly rather than silently skipping". When categories.json cannot be
located the check degrades to requiring every slug (no category is treated as
conditional), which is the strict-safe default.
"""
import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import _common as c  # noqa: E402

HERE = os.path.dirname(os.path.abspath(__file__))
FIXTURES = os.path.join(HERE, os.pardir, "fixtures")


def index_by_slug(doc):
    out = {}
    for a in doc.get("abilities", []):
        # Last write wins for duplicate slugs; duplicates are recorded in
        # _meta.duplicate_slugs of the fixture and are not a contract concern
        # here (the slug existing with the right shape is what we gate).
        out[a["slug"]] = a
    return out


def guarded_categories():
    """Return the set of category slugs that are guard-conditional, read from
    categories.json. Empty set if the file is unavailable."""
    path = os.path.join(FIXTURES, "categories.json")
    if not os.path.exists(path):
        return set()
    cats = c.load_json(path).get("categories", [])
    return {x["slug"] for x in cats if x.get("detection_guard")}


def main():
    args = c.standard_args(
        "Diff an ability slug inventory (fixture vs candidate snapshot).",
        default_fixture=os.path.join(FIXTURES, "afa-abilities.json"),
    )
    fixture = c.load_json(args.fixture)
    candidate = c.load_json(args.candidate)

    fix = index_by_slug(fixture)
    cand = index_by_slug(candidate)
    cand_categories = {a.get("category") for a in candidate.get("abilities", [])}
    guarded = guarded_categories()

    missing, changed, guard_skipped = [], [], []
    for slug, fa in sorted(fix.items()):
        if slug not in cand:
            cat = fa.get("category")
            if cat in guarded and cat not in cand_categories:
                guard_skipped.append(f"{slug} (category '{cat}' guard not satisfied in candidate)")
            else:
                missing.append(f"{slug} (category={fa.get('category')}, op={fa.get('operation')})")
            continue
        ca = cand[slug]
        diffs = []
        for field in ("category", "operation", "tier"):
            if fa.get(field) != ca.get(field):
                diffs.append(f"{field}: fixture={fa.get(field)!r} candidate={ca.get(field)!r}")
        if diffs:
            changed.append(f"{slug}: " + "; ".join(diffs))

    added = sorted(set(cand) - set(fix))
    added = [f"{s} (category={cand[s].get('category')}, op={cand[s].get('operation')})" for s in added]

    label = os.path.basename(args.fixture)
    sys.exit(c.report(
        f"check_abilities [{label}]",
        checked=len(fix),
        missing=missing,
        changed=changed,
        added=added,
        guard_skipped=guard_skipped,
    ))


if __name__ == "__main__":
    main()
