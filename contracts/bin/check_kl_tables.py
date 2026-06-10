#!/usr/bin/env python3
"""Check 6 (design 6) — Knowledge Layer tables and REST routes.

kl-tables.json records the Knowledge Layer surface from abilities-for-ai:
the nine {prefix}kl_* tables, the REST namespace (abilities-kl/v1), and every
registered route under it.

  PASS: every fixture table, the REST namespace, and every fixture route
        present in the candidate.
  FAIL: any table, the namespace, or any route missing.

A candidate snapshot lists tables under tables.list, rest_namespace, and
rest_routes[].routes (the same shape as the fixture); a runtime snapshot is
built from SHOW TABLES + rest_get_server()->get_routes('abilities-kl/v1').
"""
import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import _common as c  # noqa: E402

HERE = os.path.dirname(os.path.abspath(__file__))
FIXTURES = os.path.join(HERE, os.pardir, "fixtures")


def tables_of(doc):
    return set(doc.get("tables", {}).get("list", []))


def routes_of(doc):
    out = set()
    for ctrl in doc.get("rest_routes", []):
        out.update(ctrl.get("routes", []))
    return out


def main():
    args = c.standard_args(
        "Verify Knowledge Layer tables + REST routes (fixture vs candidate).",
        default_fixture=os.path.join(FIXTURES, "kl-tables.json"),
    )
    fix = c.load_json(args.fixture)
    cand = c.load_json(args.candidate)

    missing, changed, added = [], [], []

    f_tables = tables_of(fix)
    c_tables = tables_of(cand)
    for t in sorted(f_tables - c_tables):
        missing.append(f"kl table: {t}")
    for t in sorted(c_tables - f_tables):
        added.append(f"kl table: {t}")

    f_ns = fix.get("rest_namespace")
    c_ns = cand.get("rest_namespace")
    if f_ns and f_ns != c_ns:
        changed.append(f"rest_namespace: fixture={f_ns!r} candidate={c_ns!r}")

    f_routes = routes_of(fix)
    c_routes = routes_of(cand)
    for r in sorted(f_routes - c_routes):
        missing.append(f"kl route: {r}")
    for r in sorted(c_routes - f_routes):
        added.append(f"kl route: {r}")

    sys.exit(c.report(
        "check_kl_tables",
        checked=len(f_tables) + 1 + len(f_routes),  # tables + namespace + routes
        missing=missing,
        changed=changed,
        added=added,
    ))


if __name__ == "__main__":
    main()
