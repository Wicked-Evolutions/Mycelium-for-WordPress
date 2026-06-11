#!/usr/bin/env python3
"""Derive the vendor-suite-scoped subset of the master ability fixture.

Stage 2.3 moves the four Abilities for AI THIRD-PARTY VENDOR suites — astra,
spectra, presto-player, and surecart. The afp surecart-ecommerce category is in
the categories contract but carries ZERO abilities in afa-abilities.json (no
abilities register under it in the shipped source); it is included in scope as an
explicit expected-empty so the scoped diff covers all five named categories.

This script reads contracts/fixtures/afa-abilities.json (the master, do-not-break
contract) and emits the subset whose category IS one of the suite categories —
the exact set the moved suites must reproduce. It NEVER hand-edits the master
fixture: it derives the scope subset programmatically so the diff target is
provably a projection of the contract, with the same shape check_abilities.py
consumes.

Usage:
  derive-suites-fixture.py [--fixture afa-abilities.json] [-o scoped.json]
"""
import argparse
import json
import os
import sys

HERE = os.path.dirname(os.path.abspath(__file__))
FIXTURES = os.path.normpath(os.path.join(HERE, os.pardir, os.pardir,
                                         "contracts", "fixtures"))

# The five named suite categories for Stage 2.3. surecart-ecommerce is carried
# explicitly even though it has zero abilities in the contract (expected-empty),
# so the diff demonstrably covers all five.
SUITE_CATEGORIES = {"astra", "spectra", "presto-player", "surecart",
                    "surecart-ecommerce"}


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
                if a.get("category") in SUITE_CATEGORIES]

    cats = sorted({a.get("category") for a in in_scope})
    doc = {
        "_meta": {
            "derived_from": os.path.basename(args.fixture),
            "derivation": ("vendor-suite-scoped subset of the master fixture: "
                           "every ability whose category is one of the Stage 2.3 "
                           "suite categories (astra, spectra, presto-player, "
                           "surecart, surecart-ecommerce). Programmatically "
                           "derived; the master fixture is never hand-edited. "
                           "surecart-ecommerce carries zero abilities in the "
                           "contract (expected-empty)."),
            "suite_categories": sorted(SUITE_CATEGORIES),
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
