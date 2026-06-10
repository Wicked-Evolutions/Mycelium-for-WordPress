#!/usr/bin/env python3
"""Check 2 (design 2) — category registry diff.

categories.json lists every ability category the three plugins register
(42 distinct slugs). WordPress silently drops abilities whose category is
unregistered, so a missing category cascades into check 1 failures — this
check runs first in the suite.

  PASS: every fixture category slug present in the candidate.
  FAIL: any category slug missing.

Guard-conditional categories (detection_guard set — spectra/surecart/astra/
presto-player) are only required when present in the candidate; if absent they
are reported as guard_skipped, not missing. Unconditional categories are
always required.
"""
import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import _common as c  # noqa: E402

HERE = os.path.dirname(os.path.abspath(__file__))
FIXTURES = os.path.join(HERE, os.pardir, "fixtures")


def index(doc):
    return {x["slug"]: x for x in doc.get("categories", [])}


def main():
    args = c.standard_args(
        "Diff the ability category registry (fixture vs candidate snapshot).",
        default_fixture=os.path.join(FIXTURES, "categories.json"),
    )
    fix = index(c.load_json(args.fixture))
    cand = index(c.load_json(args.candidate))

    missing, guard_skipped = [], []
    for slug, fc in sorted(fix.items()):
        if slug in cand:
            continue
        if fc.get("detection_guard"):
            guard_skipped.append(f"{slug} (guard: {fc['detection_guard']})")
        else:
            missing.append(f"{slug} (repo={fc.get('repo')})")

    added = sorted(set(cand) - set(fix))

    sys.exit(c.report(
        "check_categories",
        checked=len(fix),
        missing=missing,
        changed=[],
        added=added,
        guard_skipped=guard_skipped,
    ))


if __name__ == "__main__":
    main()
