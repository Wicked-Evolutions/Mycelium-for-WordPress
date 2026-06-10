#!/usr/bin/env python3
"""Check 5 (design 5) — extension hooks and option keys.

hooks-and-options.json records the merged build's extension contract: every
fired hook (do_action / apply_filters name third parties bind to) and every
option key the code reads/writes. Renaming or removing either breaks
extenders and stored data.

  PASS: every fired-hook name and every required option key present in the
        candidate.
  FAIL: any hook name or option key renamed / removed.

Special case from the design: wp_abilities_suite_permissions is recorded in
the fixture as NOT FOUND at these versions (repo == null, used_in == []). The
harness must NOT require it — such "recorded-absent" option entries are
skipped (reported as guard_skipped/informational).
"""
import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import _common as c  # noqa: E402

HERE = os.path.dirname(os.path.abspath(__file__))
FIXTURES = os.path.join(HERE, os.pardir, "fixtures")


def hook_names(doc):
    return {h["name"] for h in doc.get("fired_hooks", [])}


def split_options(doc):
    """Return (required, recorded_absent) option-name sets.
    A recorded-absent option has repo == null (e.g. wp_abilities_suite_permissions)."""
    required, absent = set(), set()
    for o in doc.get("options", []):
        if o.get("repo") is None:
            absent.add(o["name"])
        else:
            required.add(o["name"])
    return required, absent


def main():
    args = c.standard_args(
        "Verify fired hooks + option keys (fixture vs candidate snapshot).",
        default_fixture=os.path.join(FIXTURES, "hooks-and-options.json"),
    )
    fix = c.load_json(args.fixture)
    cand = c.load_json(args.candidate)

    missing, added, guard_skipped = [], [], []

    f_hooks = hook_names(fix)
    c_hooks = hook_names(cand)
    for h in sorted(f_hooks - c_hooks):
        missing.append(f"hook: {h}")
    for h in sorted(c_hooks - f_hooks):
        added.append(f"hook: {h}")

    f_required, f_absent = split_options(fix)
    # Candidate option names = everything it lists (any repo value, incl. null).
    c_opts = {o["name"] for o in cand.get("options", [])}
    for o in sorted(f_required - c_opts):
        missing.append(f"option: {o}")
    for o in sorted(c_opts - f_required - f_absent):
        added.append(f"option: {o}")
    for o in sorted(f_absent):
        guard_skipped.append(f"option recorded NOT FOUND at these versions, not required: {o}")

    sys.exit(c.report(
        "check_hooks_options",
        checked=len(f_hooks) + len(f_required),
        missing=missing,
        changed=[],
        added=added,
        guard_skipped=guard_skipped,
    ))


if __name__ == "__main__":
    main()
