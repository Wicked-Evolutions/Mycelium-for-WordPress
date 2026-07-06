#!/usr/bin/env python3
"""Red-green proofs for the harness-hardening behaviors (issues #1, #7).

Each case writes a candidate snapshot to a temp dir and asserts the check's
exit code (0 = PASS / green, 1 = FAIL / red). Covers every new FAIL path the
hardening adds, plus the legitimate paths that must still PASS — including the
acceptance-listed cases:

  - zero-schema full-stack snapshot FAILs
  - guard-true-but-absent FAILs (abilities + categories)
  - duplicate slug FAILs; intentional-duplicate allowlisted PASSes
  - top-level compiled/replaces in a Mycelium snapshot FAILs; namespaced PASSes
  - mode-absent static behavior PASSes (unchanged)
  - full-stack guard-false-without-expected-inactive FAILs; expected_inactive PASSes
  - --min-schemas floor enforcement

Stdlib only. Run: python3 contracts/tests/redgreen.py
Exit 0 if every case behaves as expected, 1 otherwise.
"""
import json
import os
import subprocess
import sys
import tempfile

HERE = os.path.dirname(os.path.abspath(__file__))
BIN = os.path.normpath(os.path.join(HERE, os.pardir, "bin"))
FIXTURES = os.path.normpath(os.path.join(HERE, os.pardir, "fixtures"))

results = []


def run(script, candidate_obj, *, fixture, extra=None, tmp):
    """Write candidate_obj to a temp file, run `script` against it, return rc."""
    path = os.path.join(tmp, "candidate.json")
    with open(path, "w", encoding="utf-8") as fh:
        json.dump(candidate_obj, fh)
    cmd = [sys.executable, os.path.join(BIN, script), path, "--fixture", fixture]
    if extra:
        cmd += extra
    proc = subprocess.run(cmd, capture_output=True, text=True)
    return proc.returncode, proc.stdout + proc.stderr


def expect(name, rc, want, out):
    got = "FAIL" if rc == 1 else ("PASS" if rc == 0 else f"rc={rc}")
    ok = (rc == (1 if want == "FAIL" else 0))
    results.append((ok, name, want, got))
    tag = "OK " if ok else "XX "
    print(f"[{tag}] {name}: want {want}, got {got}")
    if not ok:
        print("---- output ----")
        print(out)
        print("----------------")


# Issue #35: the fixed category-wildcard rule, mirrored for the fixture-invariant
# gate below. A `<name>/*` wildcard matches a slug by REGISTERED CATEGORY or by
# slug PREFIX (the shared ScopeMatcher rule). These mirror src/Loop/ScopeMatcher.php
# so the fixture guard reasons about the SAME semantics the PHP enforces.
def superset_match(name, slug, category):
    """category-or-prefix (the FIXED rule)."""
    if slug.startswith(name + "/"):
        return True
    return category != "" and category == name


def prefix_only_match(name, slug):
    """slug prefix only (the pre-#35 buggy rule)."""
    return slug.startswith(name + "/")


def main():
    afa = os.path.join(FIXTURES, "afa-abilities.json")
    cats = os.path.join(FIXTURES, "categories.json")
    meta_fix = os.path.join(FIXTURES, "meta-contracts.json")
    oauth_fix = os.path.join(FIXTURES, "oauth-contracts.json")

    with tempfile.TemporaryDirectory() as tmp:
        # ---- Issue #13 F2: check_oauth schema-version VALUE comparison ----
        # The fixture-as-candidate identity case PASSes (every surface present,
        # value matches). Mutating the stamped schema version (1.2.0 -> 1.1.0)
        # must FAIL — the bug the reviewer found: NAME-only comparison let the
        # mutation through, but live tokens are bound to the 1.2.0 table shape.
        with open(oauth_fix, encoding="utf-8") as fh:
            oauth_doc = json.load(fh)

        # GREEN: identity candidate — every contract item present, value matches.
        rc, out = run("check_oauth.py", oauth_doc, fixture=oauth_fix, tmp=tmp)
        expect("oauth/identity (value matches)", rc, "PASS", out)

        # RED: schema-version value regressed 1.2.0 -> 1.1.0 (same option NAME).
        mutated = json.loads(json.dumps(oauth_doc))  # deep copy
        mutated["schema_version_option"]["current_value"] = "1.1.0"
        rc, out = run("check_oauth.py", mutated, fixture=oauth_fix, tmp=tmp)
        version_flagged = "schema version" in out
        expect("oauth/schema-version-regressed" + ("" if version_flagged else " [VALUE NOT COMPARED]"),
               rc, "FAIL", out)

        # GREEN (negative control on the comparator): the SAME value still PASSes
        # — proves the FAIL above is the value drift, not a false alarm on every
        # candidate. Re-stamp the fixture value explicitly.
        same = json.loads(json.dumps(oauth_doc))
        same["schema_version_option"]["current_value"] = oauth_doc["schema_version_option"]["current_value"]
        rc, out = run("check_oauth.py", same, fixture=oauth_fix, tmp=tmp)
        expect("oauth/schema-version-unchanged", rc, "PASS", out)

        # A minimal fixture-like candidate built from a couple of real fixture
        # slugs so the diff core is satisfied and we isolate the NEW behavior.
        with open(afa, encoding="utf-8") as fh:
            afa_doc = json.load(fh)
        # Pick a guarded-category ability (surecart) + an unguarded one.
        guarded_ab = next(a for a in afa_doc["abilities"] if a["category"] == "surecart")
        plain_ab = next(a for a in afa_doc["abilities"] if a["category"] == "content")

        # ---- Finding 1: runtime-mode schema floor ----
        # GREEN: static snapshot, 0 schemas (today's behavior, mode absent)
        rc, out = run("check_schemas.py",
                      {"abilities": [dict(plain_ab)]},
                      fixture=afa, tmp=tmp)
        expect("schemas/static-0-schemas (mode absent)", rc, "PASS", out)

        # RED: full-stack runtime snapshot with 0 schemas (stripped regression)
        rc, out = run("check_schemas.py",
                      {"_runtime": {"mode": "full-stack",
                                    "guards": {"surecart": True}},
                       "abilities": [dict(plain_ab)]},
                      fixture=afa, tmp=tmp)
        expect("schemas/full-stack-0-schemas", rc, "FAIL", out)

        # GREEN: full-stack runtime snapshot WITH a schema present
        ab_with_schema = dict(plain_ab)
        ab_with_schema["input_schema"] = {"type": "object",
                                          "properties": {"id": {"type": "integer"}}}
        rc, out = run("check_schemas.py",
                      {"_runtime": {"mode": "full-stack",
                                    "guards": {"surecart": True}},
                       "abilities": [ab_with_schema]},
                      fixture=afa, tmp=tmp)
        expect("schemas/full-stack-with-schema", rc, "PASS", out)

        # RED: partial mode, --min-schemas 5 but only 1 present
        rc, out = run("check_schemas.py",
                      {"_runtime": {"mode": "partial", "guards": {}},
                       "abilities": [ab_with_schema]},
                      fixture=afa, extra=["--min-schemas", "5"], tmp=tmp)
        expect("schemas/partial-min-schemas-floor", rc, "FAIL", out)

        # ---- Finding 4: guard-true-but-absent (check_abilities) ----
        # Candidates start from the FULL fixture slug set so the baseline diff
        # is clean and the ONLY variable is the new guard behavior. Guarded
        # categories present in afa: surecart/spectra/astra/presto-player.
        full = [dict(a) for a in afa_doc["abilities"]]
        no_surecart = [a for a in full if a["category"] != "surecart"]
        all_guards_true = {"surecart": True, "spectra": True,
                           "astra": True, "presto-player": True}

        # RED: surecart guard reported TRUE but its abilities are removed
        rc, out = run("check_abilities.py",
                      {"_runtime": {"mode": "partial",
                                    "guards": {"surecart": True}},
                       "abilities": no_surecart},
                      fixture=afa, tmp=tmp)
        expect("abilities/guard-true-but-absent", rc, "FAIL", out)

        # GREEN: surecart guard reported FALSE in partial mode, its abilities
        # absent -> guard_skipped (correct for partial environments)
        rc, out = run("check_abilities.py",
                      {"_runtime": {"mode": "partial",
                                    "guards": {"surecart": False}},
                       "abilities": no_surecart},
                      fixture=afa, tmp=tmp)
        expect("abilities/partial-guard-false-skips", rc, "PASS", out)

        # ---- Finding 4: full-stack guard-false completeness ----
        # RED: full-stack, surecart guard FALSE, not in expected_inactive
        # (full slug set present so any FAIL is purely the guard-completeness rule)
        rc, out = run("check_abilities.py",
                      {"_runtime": {"mode": "full-stack",
                                    "guards": dict(all_guards_true, surecart=False)},
                       "abilities": full},
                      fixture=afa, tmp=tmp)
        expect("abilities/full-stack-guard-false-no-allowlist", rc, "FAIL", out)

        # GREEN: same but surecart in expected_inactive, and its abilities removed
        rc, out = run("check_abilities.py",
                      {"_runtime": {"mode": "full-stack",
                                    "guards": dict(all_guards_true, surecart=False),
                                    "expected_inactive": ["surecart"]},
                       "abilities": no_surecart},
                      fixture=afa, tmp=tmp)
        expect("abilities/full-stack-guard-false-expected-inactive", rc, "PASS", out)

        # GREEN: full-stack, all guards TRUE, full slug set -> PASS
        rc, out = run("check_abilities.py",
                      {"_runtime": {"mode": "full-stack", "guards": all_guards_true},
                       "abilities": full},
                      fixture=afa, tmp=tmp)
        expect("abilities/full-stack-all-guards-true-complete", rc, "PASS", out)

        # ---- Finding 4: guard-true-but-absent (check_categories) ----
        with open(cats, encoding="utf-8") as fh:
            cats_doc = json.load(fh)
        cats_no_surecart = {"categories": [c for c in cats_doc["categories"]
                                           if c["slug"] != "surecart"]}
        # RED: surecart guard TRUE but category absent
        cand = dict(cats_no_surecart)
        cand["_runtime"] = {"mode": "partial", "guards": {"surecart": True}}
        rc, out = run("check_categories.py", cand, fixture=cats, tmp=tmp)
        expect("categories/guard-true-but-absent", rc, "FAIL", out)

        # GREEN: surecart guard FALSE, partial -> guard_skipped
        cand = dict(cats_no_surecart)
        cand["_runtime"] = {"mode": "partial", "guards": {"surecart": False}}
        rc, out = run("check_categories.py", cand, fixture=cats, tmp=tmp)
        expect("categories/partial-guard-false-skips", rc, "PASS", out)

        # ---- Finding 5: duplicate slugs ----
        # Full slug set + one appended duplicate of an existing slug, so the
        # ONLY thing that can fail is the duplicate-slug rule.
        dup_slug = plain_ab["slug"]
        full_plus_dupe = full + [dict(plain_ab)]
        # RED: duplicate slug, not allowlisted
        rc, out = run("check_abilities.py",
                      {"abilities": full_plus_dupe},
                      fixture=afa, tmp=tmp)
        expect("abilities/duplicate-slug-not-allowlisted", rc, "FAIL", out)

        # GREEN: duplicate slug, allowlisted via _meta.intentional_duplicates
        rc, out = run("check_abilities.py",
                      {"_meta": {"intentional_duplicates": [dup_slug]},
                       "abilities": full_plus_dupe},
                      fixture=afa, tmp=tmp)
        expect("abilities/duplicate-slug-allowlisted", rc, "PASS", out)

        # ---- #7 F1: meta-shape placement ----
        # RED: ability carries top-level meta.compiled (broken alpha shape)
        bad_meta = dict(plain_ab)
        bad_meta["meta"] = {"compiled": True, "tier": "free"}
        rc, out = run("check_meta_shape.py",
                      {"abilities": [bad_meta]},
                      fixture=meta_fix, tmp=tmp)
        expect("meta-shape/top-level-compiled", rc, "FAIL", out)

        # RED: top-level meta.replaces
        bad_meta2 = dict(plain_ab)
        bad_meta2["meta"] = {"replaces": "wp-admin/users.php"}
        rc, out = run("check_meta_shape.py",
                      {"abilities": [bad_meta2]},
                      fixture=meta_fix, tmp=tmp)
        expect("meta-shape/top-level-replaces", rc, "FAIL", out)

        # GREEN: namespaced under meta.wicked_evolutions
        good_meta = dict(plain_ab)
        good_meta["meta"] = {"wicked_evolutions": {"compiled": True,
                                                   "replaces": "wp-admin/users.php"},
                             "tier": "free"}
        rc, out = run("check_meta_shape.py",
                      {"abilities": [good_meta]},
                      fixture=meta_fix, tmp=tmp)
        expect("meta-shape/namespaced-ok", rc, "PASS", out)

        # GREEN: static slug fixture (no meta) -> explicit skip, PASS
        rc, out = run("check_meta_shape.py",
                      {"abilities": [dict(plain_ab)]},
                      fixture=meta_fix, tmp=tmp)
        skipped = "SKIPPED" in out
        expect("meta-shape/no-meta-skips" + ("" if skipped else " [MISSING SKIP NOTICE]"),
               rc, "PASS", out)

        # ---- C1: real Registrar-emitted namespaced meta passes meta-shape ----
        # The dump now projects per-ability meta with compiled/replaces under
        # meta['wicked_evolutions']. Mirror that exact shape: the namespaced-PASS
        # path runs green against meta-bearing emission (not the skip path).
        emitted = dict(plain_ab)
        emitted["meta"] = {
            "show_in_rest": True,
            "mcp": {"public": True, "type": "tool"},
            "annotations": {"readonly": True, "destructive": False,
                            "idempotent": True, "permission": "read"},
            "tier": "free",
            "wicked_evolutions": {"compiled": False, "replaces": None},
        }
        rc, out = run("check_meta_shape.py",
                      {"_runtime": {"mode": "partial", "guards": {}},
                       "abilities": [emitted]},
                      fixture=meta_fix, tmp=tmp)
        not_skipped = "SKIPPED" not in out
        expect("meta-shape/emitted-namespaced-ok" + ("" if not_skipped else " [UNEXPECTED SKIP]"),
               rc, "PASS", out)

        # ---- C2: runtime schema floor cannot be disarmed ----
        # --min-schemas 0 (or negative) must be rejected outright (hard error),
        # otherwise a stripped 0-schema runtime dump would silently PASS.
        rc, out = run("check_schemas.py",
                      {"_runtime": {"mode": "partial", "guards": {}},
                       "abilities": [dict(plain_ab)]},
                      fixture=afa, extra=["--min-schemas", "0"], tmp=tmp)
        expect("schemas/min-schemas-zero-rejected", rc, "FAIL", out)

        rc, out = run("check_schemas.py",
                      {"_runtime": {"mode": "partial", "guards": {}},
                       "abilities": [ab_with_schema]},
                      fixture=afa, extra=["--min-schemas", "-1"], tmp=tmp)
        expect("schemas/min-schemas-negative-rejected", rc, "FAIL", out)

        # ---- #9 F1: pinned known-failures schema allowlist ----
        # An ability carrying an INVALID schema (array type without items — the
        # known silent-failure class) is the probe. The slug is realistic.
        bad_schema_ab = dict(plain_ab)
        bad_schema_ab["slug"] = "patterns/list-categories"
        bad_schema_ab["output_schema"] = {
            "type": "object",
            "properties": {"items": {"type": "array"}},  # array without items -> invalid
        }

        # RED: invalid schema, NOT allowlisted -> FAIL (blocking). This is the
        # core of F1: a new/inherited defect cannot pass without a ticket.
        rc, out = run("check_schemas.py",
                      {"_runtime": {"mode": "partial", "guards": {}},
                       "abilities": [bad_schema_ab]},
                      fixture=afa, tmp=tmp)
        expect("schemas/invalid-not-allowlisted-fails", rc, "FAIL", out)

        # GREEN: same invalid schema, slug allowlisted WITH a ticket ref ->
        # NOTICE, gate green. Named, ticketed exception only.
        rc, out = run("check_schemas.py",
                      {"_meta": {"schema_allowlist":
                                 {"patterns/list-categories": "abilities-for-ai#178"}},
                       "_runtime": {"mode": "partial", "guards": {}},
                       "abilities": [bad_schema_ab]},
                      fixture=afa, tmp=tmp)
        named = "abilities-for-ai#178" in out and "ALLOWLISTED" in out
        expect("schemas/invalid-allowlisted-passes" + ("" if named else " [MISSING TICKET/NOTICE]"),
               rc, "PASS", out)

        # RED: allowlist entry WITHOUT a ticket ref (empty string) is rejected
        # outright — an exception without a ticket is not permitted.
        rc, out = run("check_schemas.py",
                      {"_meta": {"schema_allowlist":
                                 {"patterns/list-categories": ""}},
                       "_runtime": {"mode": "partial", "guards": {}},
                       "abilities": [bad_schema_ab]},
                      fixture=afa, tmp=tmp)
        expect("schemas/allowlist-without-ticket-rejected", rc, "FAIL", out)

        # GREEN: stale allowlist entry (allowlisted slug whose schemas are all
        # valid / absent) -> NOTICE, never a FAIL (C3 self-auditing pattern).
        good_schema_ab = dict(plain_ab)
        good_schema_ab["slug"] = "patterns/list-categories"
        good_schema_ab["output_schema"] = {
            "type": "object",
            "properties": {"items": {"type": "array", "items": {"type": "object"}}},
        }
        rc, out = run("check_schemas.py",
                      {"_meta": {"schema_allowlist":
                                 {"patterns/list-categories": "abilities-for-ai#178"}},
                       "_runtime": {"mode": "partial", "guards": {}},
                       "abilities": [good_schema_ab]},
                      fixture=afa, tmp=tmp)
        stale = "stale entry" in out
        expect("schemas/stale-allowlist-notice" + ("" if stale else " [MISSING STALE NOTICE]"),
               rc, "PASS", out)

        # ---- C3: stale allowlist entry emits a notice but does not FAIL ----
        # An intentional-duplicates entry matching no actual duplicate is a
        # harmless-but-untidy stale entry: NOTICE, never a FAIL. Full slug set so
        # the only signal is the stale-allowlist notice.
        rc, out = run("check_abilities.py",
                      {"_meta": {"intentional_duplicates": [plain_ab["slug"]]},
                       "abilities": full},
                      fixture=afa, tmp=tmp)
        has_notice = "matches\nno actual duplicate" in out or "stale entry" in out
        expect("abilities/stale-allowlist-notice" + ("" if has_notice else " [MISSING NOTICE]"),
               rc, "PASS", out)

        # ---- Stage 6 (issue #17): the Mycelium-native fixture is a real contract.
        # "Do not let the scanner become the oracle" — prove the scoped diff over
        # mycelium-abilities.json CATCHES drift, not just declares green when the
        # candidate happens to match. Positive controls: identity PASSes; a removed
        # slug FAILs; a flipped tier FAILs.
        myc = os.path.join(FIXTURES, "mycelium-abilities.json")
        with open(myc, encoding="utf-8") as fh:
            myc_doc = json.load(fh)

        # GREEN: identity candidate (the fixture itself) PASSes. The slug count
        # in the label reads from the fixture — the fixture is the oracle, not
        # a hardcoded number that drifts when native surfaces are added.
        native_count = len(myc_doc["abilities"])
        rc, out = run("check_abilities.py", myc_doc, fixture=myc, tmp=tmp)
        expect(f"mycelium/identity ({native_count} native slugs present)", rc, "PASS", out)

        # RED: drop one native slug — a missing contract slug FAILs.
        dropped = json.loads(json.dumps(myc_doc))
        dropped["abilities"] = [a for a in dropped["abilities"] if a["slug"] != "mycelium/agents/resolve-scope"]
        rc, out = run("check_abilities.py", dropped, fixture=myc, tmp=tmp)
        missed = "mycelium/agents/resolve-scope" in out
        expect("mycelium/removed-slug-fails" + ("" if missed else " [SLUG NOT FLAGGED]"),
               rc, "FAIL", out)

        # RED (Stage 7b positive control): drop a NEW approvals/* slug — the 7b
        # contract surface is caught by the drift gate, not just the Stage 6 slugs.
        dropped_approval = json.loads(json.dumps(myc_doc))
        dropped_approval["abilities"] = [a for a in dropped_approval["abilities"] if a["slug"] != "mycelium/approvals/grant"]
        rc, out = run("check_abilities.py", dropped_approval, fixture=myc, tmp=tmp)
        caught = "mycelium/approvals/grant" in out
        expect("mycelium/removed-approvals-slug-fails" + ("" if caught else " [SLUG NOT FLAGGED]"),
               rc, "FAIL", out)

        # RED: flip a tier (mycelium/skills/create write should be 'pro') — a changed tier FAILs.
        tier_flip = json.loads(json.dumps(myc_doc))
        for a in tier_flip["abilities"]:
            if a["slug"] == "mycelium/skills/create":
                a["tier"] = "free"
        rc, out = run("check_abilities.py", tier_flip, fixture=myc, tmp=tmp)
        expect("mycelium/changed-tier-fails", rc, "FAIL", out)

        # RED: a Mycelium-native ability with an array property missing `items`
        # FAILs the strict schema gate with ZERO allowlist (new code gets none).
        bad_schema = {
            "_runtime": {"mode": "partial", "guards": {}},
            "abilities": [
                {
                    "slug": "mycelium/skills/create",
                    "category": "skills",
                    "operation": "write",
                    "tier": "pro",
                    "input_schema": {
                        "type": "object",
                        "properties": {
                            # array WITHOUT items — the silent-failure class.
                            "required_abilities": {"type": "array"},
                        },
                    },
                }
            ],
        }
        rc, out = run("check_schemas.py", bad_schema, fixture=myc, tmp=tmp)
        expect("mycelium/array-without-items-fails", rc, "FAIL", out)

        # ---- Issue #35: category wildcards resolve the three-segment natives ----
        # The C1 rename made every native slug three-segment (`mycelium/agents/list`)
        # while its REGISTERED category stayed the module name (`agents`). The scope
        # matcher was fixed (src/Loop/ScopeMatcher.php) so a `<name>/*` wildcard
        # resolves by REGISTERED CATEGORY or slug PREFIX — otherwise `agents/*` no
        # longer reaches `mycelium/agents/*`.
        #
        # FLAGGED SUBSTITUTION (issue #35 ruling item 5): redgreen.py is a Python
        # harness over JSON fixtures and cannot exercise the PHP matcher directly.
        # The AUTHORITATIVE, CI-enforced SEMANTIC gate is the phpunit suite
        # (tests/Unit/ScopeMatcherTest.php — the fixed rule, superset guard, degraded
        # mode; tests/Unit/WildcardAcrossRenameTest.php — the three call sites red-
        # green). This case is the faithful fixture-side equivalent: it locks the
        # INVARIANT the PHP fix depends on — every native's registered category
        # equals its module segment, so a category wildcard resolves it — and pins
        # the bug shape (prefix-only misses the natives). A want-PASS/want-FAIL pair
        # over the SAME semantics, mirrored in superset_match()/prefix_only_match().
        natives = myc_doc["abilities"]

        # GREEN: under the FIXED rule, each native's own `<category>/*` wildcard
        # resolves it (via the category clause) — the whole point of the fix.
        superset_ok = all(
            superset_match(a["category"], a["slug"], a["category"]) for a in natives
        )
        expect("wildcard/superset-resolves-every-native (issue #35)" +
               ("" if superset_ok else " [A CATEGORY WILDCARD MISSES ITS NATIVE]"),
               0 if superset_ok else 1, "PASS", "")

        # RED (bug shape, want-FAIL): under the OLD prefix-only rule, NO native is
        # resolved by its `<category>/*` wildcard — every native is `mycelium/…`, so
        # its first segment is `mycelium`, never the category. Pinned so a fixture
        # drift that silently re-aligned category to prefix would be caught.
        prefix_hits_any_native = any(
            prefix_only_match(a["category"], a["slug"]) for a in natives
        )
        expect("wildcard/prefix-only-misses-every-native (bug shape)" +
               ("" if not prefix_hits_any_native else " [PREFIX UNEXPECTEDLY MATCHED A NATIVE]"),
               0 if prefix_hits_any_native else 1, "FAIL", "")

        # GREEN (superset / privilege-widening guard): a native category wildcard
        # must NEVER resolve a native of a DIFFERENT category (never widen beyond
        # category ∪ prefix). e.g. `agents/*` must not reach `mycelium/skills/list`.
        no_cross_category_widening = all(
            not superset_match(a["category"], b["slug"], b["category"])
            for a in natives
            for b in natives
            if a["category"] != b["category"]
        )
        expect("wildcard/no-cross-category-widening (issue #35)" +
               ("" if no_cross_category_widening else " [CROSS-CATEGORY WIDENING]"),
               0 if no_cross_category_widening else 1, "PASS", "")

        # ---- Issue #30: slug-level runtime-context conditional (multisite) ----
        # The 9 multisite-conditional core slugs register only under is_multisite().
        # Their categories (content/diagnostic/multisite) are NOT detection_guard
        # categories — they carry always-on slugs too — so the guard lives on the
        # SLUG (fixture key runtime_conditional="multisite") and resolves against
        # the candidate's _runtime.guards["multisite"]. These cases prove the gate
        # is not weakened: a single-site emit skips the 9 NAMEDLY (not silently),
        # a multisite emit that drops one FAILs, and a non-flagged removal always
        # FAILs. `afa` now carries the runtime_conditional flag on exactly the 9.
        MS = {"content/clone-to-site", "diagnostic/multisite-map",
              "diagnostic/network-overview", "multisite/create-site",
              "multisite/delete-site", "multisite/get-network-settings",
              "multisite/get-site", "multisite/list-sites", "multisite/update-site"}
        # Sanity: the fixture flags exactly these 9 and nothing else.
        flagged = {a["slug"] for a in afa_doc["abilities"]
                   if a.get("runtime_conditional") == "multisite"}
        expect("multisite/fixture-flags-exactly-the-9" +
               ("" if flagged == MS else f" [flagged={sorted(flagged)}]"),
               0 if flagged == MS else 1, "PASS", "")
        full_no_ms = [a for a in full if a["slug"] not in MS]

        # (i) GREEN: single-site emit (guards.multisite FALSE) with the 9 absent ->
        # each is guard_skipped (a VISIBLE notice), never missing. PASS.
        rc, out = run("check_abilities.py",
                      {"_runtime": {"mode": "partial",
                                    "guards": {"multisite": False}},
                       "abilities": full_no_ms},
                      fixture=afa, tmp=tmp)
        named_skip = ("runtime_conditional 'multisite' inactive" in out
                      and "GUARD-SKIPPED" in out and "multisite/list-sites" in out)
        expect("multisite/single-site-skips-namedly (i)" +
               ("" if named_skip else " [MISSING NAMED SKIP NOTICE]"),
               rc, "PASS", out)

        # (ii) RED: a NON-flagged, always-on slug removed still FAILs — the gate
        # did not go blind to ordinary drift. (multisite guard TRUE so the 9 are
        # all present; the ONLY change is the non-conditional removal.)
        non_conditional = next(a["slug"] for a in afa_doc["abilities"]
                               if a["category"] == "content" and a["slug"] not in MS)
        plain_gone = [a for a in full if a["slug"] != non_conditional]
        rc, out = run("check_abilities.py",
                      {"_runtime": {"mode": "partial",
                                    "guards": {"multisite": True}},
                       "abilities": plain_gone},
                      fixture=afa, tmp=tmp)
        flagged_named = non_conditional in out
        expect("multisite/non-flagged-missing-fails (ii)" +
               ("" if flagged_named else " [SLUG NOT NAMED]"),
               rc, "FAIL", out)

        # (iii) RED: multisite-context emit (guards.multisite TRUE) that DROPS a
        # flagged slug -> guard-active-but-absent FAIL. The conditional surface is
        # genuinely gated: a regression in the moved multisite module is caught.
        ms_regressed = [a for a in full if a["slug"] != "multisite/list-sites"]
        rc, out = run("check_abilities.py",
                      {"_runtime": {"mode": "partial",
                                    "guards": {"multisite": True}},
                       "abilities": ms_regressed},
                      fixture=afa, tmp=tmp)
        regressed_named = ("multisite/list-sites" in out
                           and "reported ACTIVE" in out)
        expect("multisite/active-but-absent-fails (iii)" +
               ("" if regressed_named else " [REGRESSION NOT NAMED]"),
               rc, "FAIL", out)

        # (iv) GREEN positive control: multisite emit with the FULL set present
        # (all 9 among them) PASSes — the 9 are verified live, not just skippable.
        rc, out = run("check_abilities.py",
                      {"_runtime": {"mode": "partial",
                                    "guards": {"multisite": True}},
                       "abilities": full},
                      fixture=afa, tmp=tmp)
        expect("multisite/full-present-passes (iv)", rc, "PASS", out)

        # (v) RED strict-safe: the 9 absent with NO multisite guard declared ->
        # they are REQUIRED (missing/FAIL). The skip must be earned by an explicit
        # context declaration; an undeclared context is never a silent drop.
        rc, out = run("check_abilities.py",
                      {"_runtime": {"mode": "partial", "guards": {}},
                       "abilities": full_no_ms},
                      fixture=afa, tmp=tmp)
        strict = "cannot confirm skip" in out
        expect("multisite/undeclared-context-required (v)" +
               ("" if strict else " [NOT STRICT-SAFE]"),
               rc, "FAIL", out)

    failures = [r for r in results if not r[0]]
    print("\n" + "=" * 60)
    print(f"red-green cases: {len(results)} run, {len(failures)} unexpected")
    if failures:
        for _, name, want, got in failures:
            print(f"  UNEXPECTED: {name} (want {want}, got {got})")
        sys.exit(1)
    print("ALL RED-GREEN CASES BEHAVED AS EXPECTED")
    sys.exit(0)


if __name__ == "__main__":
    main()
