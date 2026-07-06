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

Slug-level runtime conditionals (issue #30): some abilities register only under
a named install-topology context (e.g. is_multisite()) whose CATEGORY is NOT a
detection_guard category — content/diagnostic/multisite all carry always-on
slugs too, so the guard cannot live on the category. A fixture ability MAY
therefore carry an additive `runtime_conditional` key naming that context (e.g.
"multisite"). When such a slug is absent from the candidate, its expected state
is resolved against the candidate's `_runtime.guards[<context>]` — the same
guards map the category branch reads, just keyed by context name:
  - guard reported FALSE -> guard_skipped (the context is off; the conditional
    registration was correctly skipped — a single-site emit skipping the
    multisite surfaces, NAMED, never a silent drop);
  - guard reported TRUE but the slug absent -> FAIL (the context is on; the
    surface regressed);
  - context undeclared -> the slug is required (strict-safe: the emit must
    declare the context to earn the skip).
This is the same explicit-guard discipline as the category-level mechanism, at
slug granularity.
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
        # Last write wins for duplicate slugs. Duplicate DETECTION happens in
        # find_duplicate_slugs() BEFORE this indexing destroys the evidence
        # (issue #1 Finding 5) — by the time we index, collisions are invisible.
        out[a["slug"]] = a
    return out


def find_duplicate_slugs(doc):
    """Return {slug: count} for slugs that appear more than once in the
    candidate's abilities list, scanning the raw list before any slug indexing
    collapses them (issue #1 Finding 5 — load-bearing for Slot 7 vendor
    coexistence where SureCart/FluentCRM collisions are real)."""
    counts = {}
    for a in doc.get("abilities", []):
        slug = a.get("slug")
        if slug is None:
            continue
        counts[slug] = counts.get(slug, 0) + 1
    return {s: n for s, n in counts.items() if n > 1}


def intentional_duplicate_allowlist(doc):
    """Read the explicit alias/deprecation allowlist from the candidate's
    `_meta.intentional_duplicates` (an array of slugs). This is the future
    alias/deprecation policy hook: a slug listed here is allowed to appear more
    than once without failing. Absent => empty allowlist (strict)."""
    meta = doc.get("_meta", {})
    allow = meta.get("intentional_duplicates", []) if isinstance(meta, dict) else []
    if not isinstance(allow, list):
        c.fail_hard("_meta.intentional_duplicates must be an array of slug strings")
    return set(allow)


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

    # --- Runtime-mode guard expectations (issue #1 Finding 4) ----------------
    # In a runtime snapshot the probe declares which detection guards it saw.
    # A guard reported TRUE turns guard_skipped into a hard FAIL for that
    # category (the surfaces MUST be present). full-stack mode also requires
    # that no guard is FALSE unless the module is in expected_inactive.
    rt = c.runtime_block(candidate)
    is_runtime = c.is_runtime_snapshot(candidate)
    guards = (rt or {}).get("guards", {})
    mode = (rt or {}).get("mode", "static")
    expected_inactive = set((rt or {}).get("expected_inactive", []))

    missing, changed, guard_skipped, failed = [], [], [], []
    for slug, fa in sorted(fix.items()):
        if slug not in cand:
            cat = fa.get("category")
            cond = fa.get("runtime_conditional")
            if cat in guarded and cat not in cand_categories:
                # In a runtime snapshot, a guard the probe reports TRUE must not
                # leave its surfaces absent — that is the full-stack false-PASS
                # this check exists to close.
                if is_runtime and guards.get(cat) is True:
                    failed.append(
                        f"{slug} (category '{cat}' guard reported TRUE but its "
                        f"abilities are absent from the candidate)")
                else:
                    guard_skipped.append(f"{slug} (category '{cat}' guard not satisfied in candidate)")
            elif cond is not None:
                # Slug-level runtime-context conditional (e.g. is_multisite();
                # issue #30). The category is NOT a detection_guard category, so
                # the guard lives on the slug and resolves against the candidate's
                # declared _runtime.guards[cond]. A declared-active-but-absent
                # context is a regression in any mode; a declared-inactive context
                # is a legitimate, named skip; an undeclared context cannot earn a
                # silent skip and is required (strict-safe).
                state = guards.get(cond)
                if state is False:
                    guard_skipped.append(
                        f"{slug} (runtime_conditional '{cond}' inactive in "
                        f"candidate — conditional registration correctly skipped)")
                elif state is True:
                    failed.append(
                        f"{slug} (runtime_conditional '{cond}' reported ACTIVE in "
                        f"candidate but the ability is absent — conditional surface "
                        f"regressed)")
                else:
                    missing.append(
                        f"{slug} (category={cat}, op={fa.get('operation')}; "
                        f"runtime_conditional '{cond}' but candidate declares no "
                        f"'{cond}' guard state — cannot confirm skip)")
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

    # full-stack completeness: every guarded category present in this fixture
    # must be reported active, or explicitly listed expected_inactive.
    if mode == "full-stack":
        fixture_guarded_cats = {fa.get("category") for fa in fix.values()
                                if fa.get("category") in guarded}
        for cat in sorted(fixture_guarded_cats):
            if guards.get(cat) is not True and cat not in expected_inactive:
                state = "missing from guards map" if cat not in guards else "reported FALSE"
                failed.append(
                    f"guard '{cat}' {state} in full-stack mode and not listed "
                    f"in _runtime.expected_inactive")

    # --- Duplicate-slug hard check (issue #1 Finding 5) ----------------------
    dupes = find_duplicate_slugs(candidate)
    allow = intentional_duplicate_allowlist(candidate)
    notices = []
    for slug in sorted(dupes):
        if slug in allow:
            guard_skipped.append(
                f"duplicate slug '{slug}' x{dupes[slug]} — allowlisted in "
                f"_meta.intentional_duplicates (alias/deprecation policy)")
        else:
            failed.append(
                f"duplicate slug '{slug}' appears {dupes[slug]}x in candidate "
                f"(last-write-wins would hide all but one); add to "
                f"_meta.intentional_duplicates to allow")

    # --- C3: stale-allowlist notice (issue #1 reviewer condition) ------------
    # An allowlist entry that matches no actual duplicate is silently accepted
    # today. As Slot 7 vendor-coexistence duplicates churn, a stale entry hides
    # the fact that a once-intentional collision is gone. Emit a notice (not a
    # FAIL — a stale entry is harmless, just untidy) so the allowlist stays
    # self-auditing. Notices never change the exit code.
    for slug in sorted(allow - set(dupes)):
        notices.append(
            f"allowlist entry '{slug}' in _meta.intentional_duplicates matches "
            f"no actual duplicate in the candidate — stale entry, consider "
            f"removing it (issue #1 C3)")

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
        failed=failed,
        notices=notices,
    ))


if __name__ == "__main__":
    main()
