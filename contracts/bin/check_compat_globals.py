#!/usr/bin/env python3
"""Check 4 (design 4) — global functions and class aliases.

compat-globals.json records the load-bearing global symbols a merged build
must keep defined: every fluent_abilities_* and abilities_for_ai_* global
function, plus the two Registrar class aliases (Fluent_Abilities_Registrar,
Abilities_For_AI_Registrar) that resolve to the namespaced Core\\Registrar
classes. Module files and third-party code call these unconditionally — one
missing name is a fatal at runtime.

  PASS: every fixture function name and class alias present in the candidate.
  FAIL: any function name or class alias absent.

A candidate snapshot (static extraction or a runtime function_exists/
class_exists dump) lists the same fluent_abilities_functions /
abilities_for_ai_functions arrays and class_aliases array.
"""
import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import _common as c  # noqa: E402

HERE = os.path.dirname(os.path.abspath(__file__))
FIXTURES = os.path.join(HERE, os.pardir, "fixtures")


def func_names(doc, key):
    return {f["name"] for f in doc.get(key, [])}


def alias_names(doc):
    return {a["alias"] for a in doc.get("class_aliases", [])}


def main():
    args = c.standard_args(
        "Verify compat global functions + class aliases (fixture vs candidate).",
        default_fixture=os.path.join(FIXTURES, "compat-globals.json"),
    )
    fix = c.load_json(args.fixture)
    cand = c.load_json(args.candidate)

    missing, added = [], []
    checked = 0
    for key, label in (
        ("fluent_abilities_functions", "fn"),
        ("abilities_for_ai_functions", "fn"),
    ):
        f_set = func_names(fix, key)
        c_set = func_names(cand, key)
        checked += len(f_set)
        for name in sorted(f_set - c_set):
            missing.append(f"function: {name}()")
        for name in sorted(c_set - f_set):
            added.append(f"function: {name}()")

    f_alias = alias_names(fix)
    c_alias = alias_names(cand)
    checked += len(f_alias)
    for a in sorted(f_alias - c_alias):
        missing.append(f"class alias: {a}")
    for a in sorted(c_alias - f_alias):
        added.append(f"class alias: {a}")

    sys.exit(c.report(
        "check_compat_globals",
        checked=checked,
        missing=missing,
        changed=[],
        added=added,
    ))


if __name__ == "__main__":
    main()
