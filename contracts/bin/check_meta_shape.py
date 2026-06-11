#!/usr/bin/env python3
"""Check 7 (issue #7 F1) — registration meta-SHAPE validation.

The slug-inventory fixtures (afa/afp/adapter-abilities.json) carry no
registration `meta`, so `run-all.py` cannot catch a regression where a
Mycelium-emitted ability puts `compiled`/`replaces` back at the TOP of meta
instead of under the namespaced `meta['wicked_evolutions']` bucket. The alpha
stores them top-level (Registrar.php:157,161) and reads them back
(activity-logger.php:209,273); Mycelium's namespaced location is the
forward-migrated contract. This check is the binding pre-condition for Stage 2
module porting: it gates meta PLACEMENT.

Contract source: contracts/fixtures/meta-contracts.json (extracted read-only
from the real alpha sources). For each governed meta key the fixture declares:
  - mycelium_required_location  (e.g. meta.wicked_evolutions.compiled)
  - mycelium_forbidden_location (e.g. top-level meta.compiled)

Snapshot shape: a Mycelium-emitted snapshot carries per-ability registration
meta at ability["meta"] (a dict, the same array passed to wp_register_ability).
The check inspects each ability's meta:

  FAIL: a governed key (compiled/replaces) appears at TOP-LEVEL of any
        ability's meta — that is the broken alpha shape the consumer can no
        longer read through the namespaced listener.
  PASS: governed keys are absent OR live only under the namespace bucket.

When NO ability in the candidate carries a `meta` object (the static slug
fixtures), the check SKIPS with an explicit notice — never a silent pass. The
check earns its keep against Mycelium-emitted (meta-bearing) snapshots.
"""
import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import _common as c  # noqa: E402

HERE = os.path.dirname(os.path.abspath(__file__))
FIXTURES = os.path.join(HERE, os.pardir, "fixtures")


def main():
    args = c.standard_args(
        "Validate registration-meta placement of governed keys in a snapshot.",
        default_fixture=os.path.join(FIXTURES, "meta-contracts.json"),
    )
    contract = c.load_json(args.fixture)
    candidate = c.load_json(args.candidate)

    bucket = contract.get("namespace_bucket", "wicked_evolutions")
    governed = [m for m in contract.get("meta_keys", [])]
    governed_keys = [m["key"] for m in governed]

    abilities = candidate.get("abilities", [])
    meta_bearing = [a for a in abilities if isinstance(a.get("meta"), dict)]

    failed, notices, checked = [], [], 0

    if not meta_bearing:
        # Static slug fixtures carry no meta — explicit skip, not silent.
        notices.append(
            "no ability in the candidate carries a `meta` object (static slug "
            "inventory). Meta-placement gates Mycelium-emitted (meta-bearing) "
            "snapshots; nothing to validate here. SKIPPED.")
        sys.exit(c.report(
            "check_meta_shape (registration meta placement)",
            checked=0, missing=[], changed=[], added=[],
            failed=failed, notices=notices,
        ))

    for a in meta_bearing:
        slug = a.get("slug", "<no-slug>")
        meta = a["meta"]
        checked += 1
        for key in governed_keys:
            # The binding rule: governed key MUST NOT appear top-level in meta.
            if key in meta:
                failed.append(
                    f"{slug}: meta['{key}'] present at TOP LEVEL — must live under "
                    f"meta['{bucket}']['{key}'] (alpha top-of-meta shape reads back "
                    f"NULL through the namespaced listener; issue #7 F1)")

    print(f"(meta-bearing abilities scanned: {checked}; "
          f"governed keys: {governed_keys}; namespace bucket: '{bucket}')")

    sys.exit(c.report(
        "check_meta_shape (registration meta placement)",
        checked=checked, missing=[], changed=[], added=[],
        failed=failed, notices=notices,
    ))


if __name__ == "__main__":
    main()
