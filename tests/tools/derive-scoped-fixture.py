#!/usr/bin/env python3
"""Derive the category-scoped subset of the master ability fixture.

Stage 2.1 moves the Abilities for AI CORE library — every category EXCEPT the
vendor-suite categories (astra, presto-player, spectra, surecart) and the
Knowledge Layer category (knowledge), which are out of scope for this lane.

This script reads contracts/fixtures/afa-abilities.json (the master, do-not-
break contract) and emits the subset whose category is NOT excluded — the exact
set the moved library must reproduce. It NEVER hand-edits the master fixture: it
derives the scope subset programmatically so the diff target is provably a
projection of the contract, with the same shape check_abilities.py consumes.

Usage:
  derive-scoped-fixture.py [--fixture afa-abilities.json] [-o scoped.json]
"""
import argparse
import json
import os
import sys

HERE = os.path.dirname(os.path.abspath(__file__))
FIXTURES = os.path.normpath(os.path.join(HERE, os.pardir, os.pardir,
                                         "contracts", "fixtures"))

# Out-of-scope categories for Stage 2.1 (vendor suites + Knowledge Layer).
EXCLUDED_CATEGORIES = {"astra", "presto-player", "spectra", "surecart", "knowledge"}


def main():
    ap = argparse.ArgumentParser(description=__doc__,
                                 formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("--fixture", default=os.path.join(FIXTURES, "afa-abilities.json"),
                    help="Master ability fixture to scope (default: afa-abilities.json)")
    ap.add_argument("-o", "--output", help="Write to file instead of stdout")
    args = ap.parse_args()

    with open(args.fixture, encoding="utf-8") as fh:
        master = json.load(fh)

    in_scope = [a for a in master.get("abilities", [])
                if a.get("category") not in EXCLUDED_CATEGORIES]

    cats = sorted({a.get("category") for a in in_scope})
    doc = {
        "_meta": {
            "derived_from": os.path.basename(args.fixture),
            "derivation": ("category-scoped subset of the master fixture: every "
                           "ability whose category is NOT in the Stage 2.1 "
                           "out-of-scope set. Programmatically derived; the master "
                           "fixture is never hand-edited."),
            "excluded_categories": sorted(EXCLUDED_CATEGORIES),
            "in_scope_categories": cats,
            "distinct_slugs": len(in_scope),
        },
        "abilities": sorted(in_scope, key=lambda a: a["slug"]),
    }

    out = json.dumps(doc, indent=2)
    if args.output:
        with open(args.output, "w", encoding="utf-8") as fh:
            fh.write(out + "\n")
        print(f"wrote {args.output}: {len(in_scope)} in-scope slugs, "
              f"{len(cats)} categories", file=sys.stderr)
    else:
        print(out)


if __name__ == "__main__":
    main()
