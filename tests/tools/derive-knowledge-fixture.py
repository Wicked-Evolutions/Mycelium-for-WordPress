#!/usr/bin/env python3
"""Derive the knowledge-category subset of the master ability fixture (Stage 5).

Stage 5 moves the Abilities for AI Knowledge Layer category (`knowledge`) — the
final 27 of the 1,498 static slugs. This is the symmetric counterpart of
derive-scoped-fixture.py (which derives the Stage 2.1 CORE library, EXCLUDING
knowledge + the vendor suites): here we derive EXACTLY the `knowledge` category.

Reads contracts/fixtures/afa-abilities.json (the master, do-not-break contract)
and emits the subset whose category IS `knowledge` — the exact set the moved
Knowledge Layer must reproduce. It NEVER hand-edits the master fixture: it derives
the scope subset programmatically so the diff target is provably a projection of
the contract, with the same shape check_abilities.py consumes.

Usage:
  derive-knowledge-fixture.py [--fixture afa-abilities.json] [-o scoped.json]
"""
import argparse
import json
import os
import sys

HERE = os.path.dirname(os.path.abspath(__file__))
FIXTURES = os.path.normpath(os.path.join(HERE, os.pardir, os.pardir,
                                         "contracts", "fixtures"))

# The in-scope category for Stage 5 (the Knowledge Layer move).
IN_SCOPE_CATEGORY = "knowledge"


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
                if a.get("category") == IN_SCOPE_CATEGORY]

    doc = {
        "_meta": {
            "derived_from": os.path.basename(args.fixture),
            "derivation": ("category-scoped subset of the master fixture: every "
                           "ability whose category IS `knowledge` (the Stage 5 "
                           "in-scope set). Programmatically derived; the master "
                           "fixture is never hand-edited."),
            "in_scope_category": IN_SCOPE_CATEGORY,
            "distinct_slugs": len(in_scope),
        },
        "abilities": sorted(in_scope, key=lambda a: a["slug"]),
    }

    out = json.dumps(doc, indent=2)
    if args.output:
        with open(args.output, "w", encoding="utf-8") as fh:
            fh.write(out + "\n")
        print(f"wrote {args.output}: {len(in_scope)} in-scope knowledge slugs",
              file=sys.stderr)
    else:
        print(out)


if __name__ == "__main__":
    main()
