#!/usr/bin/env python3
"""Run every preserved-contract check against a directory of candidate snapshots.

Each check maps a fixture -> a candidate file of the same name in --candidates.
In self-check / smoke-test mode, point --candidates at contracts/fixtures
itself: every check runs fixture-vs-fixture and must PASS, proving the harness
machinery works end to end.

  run-all.py                          # self-check: candidates == bundled fixtures
  run-all.py --candidates /path/to/snapshots
  run-all.py --candidates /path/to/snapshots --fixtures /path/to/fixtures

Exit 0 if every check passes, 1 if any fails.
"""
import argparse
import os
import subprocess
import sys

HERE = os.path.dirname(os.path.abspath(__file__))
FIXTURES = os.path.normpath(os.path.join(HERE, os.pardir, "fixtures"))

# (check script, fixture filename). Ability checks reuse one script with a
# per-fixture --fixture argument. The schema check iterates the candidate
# abilities, so it runs once per ability snapshot too.
CHECKS = [
    ("check_categories.py", "categories.json"),
    ("check_abilities.py", "afa-abilities.json"),
    ("check_abilities.py", "afp-abilities.json"),
    ("check_abilities.py", "adapter-abilities.json"),
    # Mycelium-native surface (Stage 6, issue #17): the Skills + Agents management
    # contract. Separate from the frozen alpha fixtures (afa/afp/adapter); the
    # alpha fixtures stay the inherited contract, this one grows with Mycelium's
    # own authored slugs.
    ("check_abilities.py", "mycelium-abilities.json"),
    ("check_oauth.py", "oauth-contracts.json"),
    ("check_compat_globals.py", "compat-globals.json"),
    ("check_hooks_options.py", "hooks-and-options.json"),
    ("check_kl_tables.py", "kl-tables.json"),
    ("check_schemas.py", "afa-abilities.json"),
    ("check_schemas.py", "afp-abilities.json"),
    ("check_schemas.py", "adapter-abilities.json"),
    ("check_schemas.py", "mycelium-abilities.json"),
    # Meta-SHAPE check (issue #7 F1). Its --fixture is meta-contracts.json, but
    # its CANDIDATE is an ability snapshot — that is where per-ability `meta`
    # lives. Against the static slug fixtures (no meta) it skips with an
    # explicit notice; against a Mycelium-emitted meta-bearing snapshot it gates
    # placement. The candidate file is an ability snapshot; the meta-contracts
    # fixture is passed via --meta-fixture so run-all's fixture<->candidate
    # same-name mapping still resolves the candidate correctly.
    ("check_meta_shape.py", "afa-abilities.json"),
]

# Checks whose --fixture is NOT the same-name file as the candidate. run-all
# maps fixture_name -> candidate file of the same name; for these the contract
# fixture is a separate, fixed file.
FIXTURE_OVERRIDE = {
    "check_meta_shape.py": "meta-contracts.json",
}


def main():
    ap = argparse.ArgumentParser(description=__doc__,
                                 formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("--candidates", default=FIXTURES,
                    help="Directory of candidate snapshots (default: bundled fixtures = self-check)")
    ap.add_argument("--fixtures", default=FIXTURES,
                    help="Directory of preserved-contract fixtures (default: bundled)")
    args = ap.parse_args()

    failures = []
    for script, fixture_name in CHECKS:
        # fixture_name names the CANDIDATE file (resolved against --candidates).
        # Most checks use the same-name file as their --fixture; the few in
        # FIXTURE_OVERRIDE use a fixed contract fixture instead.
        candidate_path = os.path.join(args.candidates, fixture_name)
        fixture_file = FIXTURE_OVERRIDE.get(script, fixture_name)
        fixture_path = os.path.join(args.fixtures, fixture_file)
        cmd = [sys.executable, os.path.join(HERE, script),
               candidate_path, "--fixture", fixture_path]
        # flush=True: the header is written by this parent process while the
        # child writes directly to the same stdout. Without a flush the buffered
        # header interleaves AFTER the child's output (issue #1 Finding 6).
        print(f"\n>>> {script}  (fixture={fixture_name}, candidate={candidate_path})",
              flush=True)
        rc = subprocess.run(cmd).returncode
        if rc != 0:
            failures.append(f"{script} [{fixture_name}]")

    print("\n" + "=" * 60, flush=True)
    if failures:
        print("HARNESS RESULT: FAIL")
        for f in failures:
            print(f"  FAILED: {f}")
        sys.exit(1)
    print("HARNESS RESULT: PASS (all checks)")
    sys.exit(0)


if __name__ == "__main__":
    main()
