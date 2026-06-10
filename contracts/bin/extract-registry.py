#!/usr/bin/env python3
"""Static registry extraction scanner.

Generate a candidate registry snapshot (same shape as contracts/fixtures/
*-abilities.json) from any plugin source tree with one command, so the diff
checks can run against a static extraction of a future build before a live
WordPress instance exists. Adapted from the Stage 0 extraction script
(scratch tmp/extract_abilities.py) — comment/string-aware AST-lite scan of
PHP source.

It scans *.php (excluding vendor/, tests/, bin/, releases/, node_modules/,
.git/) for:
  - Registrar method calls: $reg->read|write|delete( 'slug', ... )
  - direct wp_register_ability( 'slug', ... )
and resolves category + tier per the Registrar defaulting rules.

Usage:
  extract-registry.py --root /path/to/merged-build > candidate-abilities.json
  extract-registry.py --root /path/to/build --profile fluent   # fluent tier/category rule
  extract-registry.py --root /path/to/build --profile afa      # abilities-for-ai tier rule
  extract-registry.py --root /path/to/build --profile adapter  # no tier defaults

The default profile auto-applies BOTH special rules per-call only where they
apply: the fluent category rule is keyed off the registrar module prefix, so a
merged build containing all three plugins extracts correctly under --profile
merged (the default). Counts are static-extraction counts, not runtime counts.
"""
import argparse
import json
import os
import re
import sys
from collections import OrderedDict, defaultdict

EXCLUDE_DIRS = {"vendor", "tests", "node_modules", "releases", ".git", "bin"}
SLUG_RE = r"[a-z0-9-]+(?:/[a-z0-9-]+){1,3}"

# Per-profile tier defaults. The fluent registrar hardcodes meta tier 'pro';
# abilities-for-ai defaults read->free, write/delete->pro; the adapter sets no
# tier. 'merged' applies the fluent rule to fluent-prefixed modules and the
# afa rule otherwise (matching how a consolidated build would behave).
PROFILES = {
    "merged": {"afa_tier": True, "fluent_rule": "auto"},
    "afa": {"afa_tier": True, "fluent_rule": "off"},
    "fluent": {"afa_tier": False, "fluent_rule": "on"},
    "adapter": {"afa_tier": False, "fluent_rule": "off"},
}
AFA_TIER_DEFAULT = {"read": "free", "write": "pro", "delete": "pro"}


def build_code_mask(src):
    """Return list[bool]: True where char is real code (not string/comment)."""
    n = len(src)
    mask = [True] * n
    i = 0
    state = None  # None, "sq", "dq", "line", "block"
    while i < n:
        ch = src[i]
        if state is None:
            if ch == "'":
                state = "sq"; mask[i] = False
            elif ch == '"':
                state = "dq"; mask[i] = False
            elif ch == "/" and i + 1 < n and src[i + 1] == "/":
                state = "line"; mask[i] = False
            elif ch == "#":
                state = "line"; mask[i] = False
            elif ch == "/" and i + 1 < n and src[i + 1] == "*":
                state = "block"; mask[i] = False
        elif state in ("sq", "dq"):
            mask[i] = False
            if ch == "\\":
                if i + 1 < n:
                    mask[i + 1] = False
                i += 2
                continue
            if (state == "sq" and ch == "'") or (state == "dq" and ch == '"'):
                state = None
        elif state == "line":
            if ch == "\n":
                state = None
            else:
                mask[i] = False
        elif state == "block":
            mask[i] = False
            if ch == "*" and i + 1 < n and src[i + 1] == "/":
                mask[i + 1] = False
                i += 2
                state = None
                continue
        i += 1
    return mask


def find_matching_paren(src, mask, open_idx):
    depth = 0
    for j in range(open_idx, len(src)):
        if not mask[j]:
            continue
        if src[j] == "(":
            depth += 1
        elif src[j] == ")":
            depth -= 1
            if depth == 0:
                return j
    return None


def keys_with_depth(src, mask, start, end):
    """Within [start,end] yield (key, value, paren_depth) for 'key' => 'value'/true/false."""
    results = []
    depth = 0
    depths = [0] * (end - start + 1)
    for j in range(start, end + 1):
        if mask[j]:
            if src[j] == "(":
                depth += 1
            elif src[j] == ")":
                depth -= 1
        depths[j - start] = depth
    kv_re = re.compile(r"'([a-z_0-9]+)'\s*=>\s*('([^']*)'|true|false)")
    for m in kv_re.finditer(src, start, end + 1):
        d = depths[m.start() - start]
        val = m.group(3) if m.group(3) is not None else m.group(2)
        results.append((m.group(1), val, d))
    return results


def line_of(src, idx):
    return src.count("\n", 0, idx) + 1


CTOR_RE = re.compile(
    r"(\$[A-Za-z_0-9]+)\s*=\s*new\s+\\?(?:[A-Za-z_0-9\\]*?)(?:Registrar)\s*\(\s*'([a-z0-9_-]+)'"
)
CALL_RE = re.compile(r"(\$[A-Za-z_0-9]+)->(read|write|delete)\(\s*'(" + SLUG_RE + r")'")
DIRECT_RE = re.compile(r"wp_register_ability\(\s*'(" + SLUG_RE + r")'")


def extract(root, profile):
    cfg = PROFILES[profile]
    abilities = []
    ambiguities = []

    dir_module = {}
    for dirpath, dirnames, filenames in os.walk(root):
        dirnames[:] = [d for d in dirnames if d not in EXCLUDE_DIRS]
        for fn in sorted(filenames, key=lambda x: (x != "abilities.php", x)):
            if not fn.endswith(".php") or dirpath in dir_module:
                continue
            with open(os.path.join(dirpath, fn), encoding="utf-8", errors="replace") as f:
                s = f.read()
            m = CTOR_RE.search(s)
            if m:
                dir_module[dirpath] = m.group(2)

    for dirpath, dirnames, filenames in os.walk(root):
        dirnames[:] = [d for d in dirnames if d not in EXCLUDE_DIRS]
        for fn in sorted(filenames):
            if not fn.endswith(".php"):
                continue
            path = os.path.join(dirpath, fn)
            rel = os.path.relpath(path, root)
            with open(path, encoding="utf-8", errors="replace") as f:
                src = f.read()
            mask = build_code_mask(src)

            ctors = defaultdict(list)
            for m in CTOR_RE.finditer(src):
                if mask[m.start()]:
                    ctors[m.group(1)].append((m.start(), m.group(2)))

            def nearest_module(var, pos):
                cands = [x for x in ctors.get(var, []) if x[0] < pos]
                return cands[-1][1] if cands else None

            # Registrar calls
            for m in CALL_RE.finditer(src):
                if not mask[m.start()]:
                    continue
                var, op, slug = m.group(1), m.group(2), m.group(3)
                module = nearest_module(var, m.start())
                module_inferred = False
                if module is None and dirpath in dir_module:
                    module = dir_module[dirpath]
                    module_inferred = True
                if module is None:
                    ambiguities.append(
                        f"{rel}:{line_of(src, m.start())} {var}->{op}('{slug}') — no Registrar constructor found before call")
                open_idx = m.end(2)  # char after op name is '('
                close_idx = find_matching_paren(src, mask, open_idx)
                if close_idx is None:
                    ambiguities.append(f"{rel}:{line_of(src, m.start())} unmatched paren for '{slug}'")
                    close_idx = min(len(src) - 1, m.end() + 4000)
                kvs = keys_with_depth(src, mask, open_idx, close_idx)
                explicit_cat = next((v for k, v, d in kvs if k == "category" and d == 2), None)
                explicit_tier = next((v for k, v, d in kvs if k == "tier" and d == 2 and v in ("free", "pro")), None)

                module_is_fluent = (module or "").startswith("fluent")
                use_fluent_rule = cfg["fluent_rule"] == "on" or (
                    cfg["fluent_rule"] == "auto" and module_is_fluent)
                if use_fluent_rule:
                    default_cat = (module if module_is_fluent else "fluent-" + module) if module else None
                    tier = "pro"
                else:
                    default_cat = module
                    tier = explicit_tier or (AFA_TIER_DEFAULT.get(op) if cfg["afa_tier"] else None)

                rec = OrderedDict(
                    slug=slug,
                    category=explicit_cat or default_cat,
                    tier=tier,
                    operation=op,
                    registration="registrar",
                    module=module,
                    source_file=rel,
                    line=line_of(src, m.start()),
                )
                if module_inferred:
                    rec["module_inferred_from_directory"] = True
                abilities.append(rec)

            # Direct wp_register_ability with literal slug
            for m in DIRECT_RE.finditer(src):
                if not mask[m.start()]:
                    continue
                slug = m.group(1)
                open_idx = src.index("(", m.start())
                close_idx = find_matching_paren(src, mask, open_idx)
                if close_idx is None:
                    ambiguities.append(f"{rel}:{line_of(src, m.start())} unmatched paren for '{slug}'")
                    close_idx = min(len(src) - 1, m.end() + 8000)
                kvs = keys_with_depth(src, mask, open_idx, close_idx)
                explicit_cat = next((v for k, v, d in kvs if k == "category" and d == 2), None)
                tier = next((v for k, v, d in kvs if k == "tier" and v in ("free", "pro")), None)
                anns = {k: v for k, v, d in kvs if k in ("readonly", "destructive")}
                if anns.get("readonly") == "true":
                    op = "read"
                elif anns.get("destructive") == "true":
                    op = "delete"
                elif anns:
                    op = "write"
                else:
                    op = None
                abilities.append(OrderedDict(
                    slug=slug,
                    category=explicit_cat,
                    tier=tier,
                    operation=op,
                    registration="wp_register_ability",
                    module=None,
                    source_file=rel,
                    line=line_of(src, m.start()),
                ))
    return abilities, ambiguities


def main():
    ap = argparse.ArgumentParser(description=__doc__,
                                 formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument("--root", required=True, help="Plugin source tree to scan")
    ap.add_argument("--profile", default="merged", choices=sorted(PROFILES),
                    help="Tier/category defaulting profile (default: merged)")
    ap.add_argument("--version", default="unknown", help="Build version string for _meta")
    ap.add_argument("-o", "--output", help="Write to file instead of stdout")
    args = ap.parse_args()

    if not os.path.isdir(args.root):
        print(f"ERROR: --root is not a directory: {args.root}", file=sys.stderr)
        sys.exit(2)

    abilities, ambiguities = extract(args.root, args.profile)
    slugs = [a["slug"] for a in abilities]
    distinct = sorted(set(slugs))
    dupes = sorted({s for s in slugs if slugs.count(s) > 1})
    dupe_detail = {
        s: [f"{a['source_file']}:{a['line']}" for a in abilities if a["slug"] == s]
        for s in dupes
    }
    cat_counts = defaultdict(int)
    seen = set()
    for a in abilities:
        if a["slug"] in seen:
            continue
        seen.add(a["slug"])
        cat_counts[a["category"] or "(unknown)"] += 1

    doc = OrderedDict()
    doc["_meta"] = OrderedDict(
        source_repo=os.path.abspath(args.root),
        version=args.version,
        extraction_date="candidate-snapshot",
        method=("static grep/AST-lite scan of *.php (excluding vendor/, tests/, bin/, "
                "releases/) for $reg->read|write|delete( with literal slug and direct "
                "wp_register_ability( with literal slug; comment/string aware; category "
                "and tier resolved per Registrar defaulting rules. Counts are "
                "static-extraction counts, not runtime registry counts."),
        profile=args.profile,
        total_call_sites=len(abilities),
        distinct_slugs=len(distinct),
        duplicate_slugs=dupe_detail,
        ambiguities=ambiguities,
    )
    doc["abilities"] = sorted(abilities, key=lambda a: (a["slug"], a["source_file"], a["line"]))
    doc["category_counts"] = OrderedDict(sorted(cat_counts.items()))

    out = json.dumps(doc, indent=2)
    if args.output:
        with open(args.output, "w") as f:
            f.write(out + "\n")
        print(f"wrote {args.output}: {len(distinct)} distinct slugs, "
              f"{len(cat_counts)} categories, {len(ambiguities)} ambiguities",
              file=sys.stderr)
    else:
        print(out)


if __name__ == "__main__":
    main()
