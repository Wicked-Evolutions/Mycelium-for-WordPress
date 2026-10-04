#!/usr/bin/env python3
"""Check 3 (design 3) — adapter OAuth / MCP surface presence.

oauth-contracts.json records the adapter's OAuth + MCP transport contract:
the four kl_oauth_* tables, the schema-version option, three /.well-known/
discovery endpoints, the OAuth REST endpoints, the MCP endpoint + its HTTP
methods, the advertised RFC 8414 metadata, and the supported MCP protocol
versions.

This check verifies PRESENCE of every contract item in the candidate snapshot
(same shape as the fixture). A real candidate snapshot is produced either by
static extraction or by probing a booted instance over HTTP and recording the
observed surface into this shape.

  PASS: every fixture table, endpoint path, REST method, advertised-metadata
        field, and protocol version is present in the candidate.
  FAIL: any table absent, any endpoint path 404 / absent, any required HTTP
        method dropped, any advertised field dropped, or the supported
        protocol-version list SHRINKS (growing it is additive-OK).
"""
import os
import sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import _common as c  # noqa: E402

HERE = os.path.dirname(os.path.abspath(__file__))
FIXTURES = os.path.join(HERE, os.pardir, "fixtures")


def methods_of(endpoint):
    return set(endpoint.get("methods") or [])


def main():
    args = c.standard_args(
        "Verify the adapter OAuth/MCP surface (fixture vs candidate snapshot).",
        default_fixture=os.path.join(FIXTURES, "oauth-contracts.json"),
    )
    fix = c.load_json(args.fixture)
    cand = c.load_json(args.candidate)

    missing, changed, added = [], [], []

    # --- OAuth tables -----------------------------------------------------
    fix_tables = set(fix.get("oauth_tables", {}).get("tables", []))
    cand_tables = set(cand.get("oauth_tables", {}).get("tables", []))
    for t in sorted(fix_tables - cand_tables):
        missing.append(f"oauth table: {t}")
    for t in sorted(cand_tables - fix_tables):
        added.append(f"oauth table: {t}")

    # --- schema version option (NAME and VALUE) --------------------------
    # Live OAuth tokens are bound to the table shape stamped by current_value
    # (#88 added selected_role at 1.2.0). Comparing the option NAME alone let a
    # schema-version regression (1.2.0 -> 1.1.0) PASS — the reviewer's mutation
    # (issue #13 F2). Compare current_value too: a different stamped version is a
    # changed contract, not a missing one (the option still exists, its value
    # drifted), so it lands in `changed`.
    f_opt = fix.get("schema_version_option", {})
    c_opt = cand.get("schema_version_option", {})
    if f_opt.get("option_name") and f_opt.get("option_name") != c_opt.get("option_name"):
        missing.append(f"schema option name: {f_opt.get('option_name')}")
    elif f_opt.get("option_name"):
        # Name matches (or fixture declares one) — now check the stamped value.
        f_ver = f_opt.get("current_value")
        c_ver = c_opt.get("current_value")
        if f_ver is not None and f_ver != c_ver:
            changed.append(
                f"schema version: {f_opt.get('option_name')} expected current_value "
                f"{f_ver!r}, candidate has {c_ver!r}"
            )

    # --- well-known discovery endpoints ----------------------------------
    f_wk = {e["path"] for e in fix.get("well_known_endpoints", [])}
    c_wk = {e["path"] for e in cand.get("well_known_endpoints", [])}
    for p in sorted(f_wk - c_wk):
        missing.append(f"well-known endpoint: {p}")
    for p in sorted(c_wk - f_wk):
        added.append(f"well-known endpoint: {p}")

    # --- OAuth REST endpoints (path + required methods) ------------------
    f_oa = {e["path"]: e for e in fix.get("oauth_endpoints", [])}
    c_oa = {e["path"]: e for e in cand.get("oauth_endpoints", [])}
    for path, fe in sorted(f_oa.items()):
        if path not in c_oa:
            missing.append(f"oauth endpoint: {path}")
            continue
        dropped = methods_of(fe) - methods_of(c_oa[path])
        if dropped:
            changed.append(f"oauth endpoint {path}: dropped methods {sorted(dropped)}")
    for path in sorted(set(c_oa) - set(f_oa)):
        added.append(f"oauth endpoint: {path}")

    # --- MCP endpoint (path + required methods) --------------------------
    f_mcp = fix.get("mcp_endpoint", {})
    c_mcp = cand.get("mcp_endpoint", {})
    if f_mcp.get("path") and f_mcp.get("path") != c_mcp.get("path"):
        missing.append(f"mcp endpoint path: {f_mcp.get('path')} (candidate={c_mcp.get('path')!r})")
    else:
        dropped = set(f_mcp.get("methods") or []) - set(c_mcp.get("methods") or [])
        if dropped:
            changed.append(f"mcp endpoint: dropped methods {sorted(dropped)}")

    # --- advertised RFC 8414 metadata fields -----------------------------
    META_FIELDS = (
        "response_types_supported", "grant_types_supported",
        "code_challenge_methods_supported", "token_endpoint_auth_methods_supported",
        "refresh_token_expiration_types_supported",
    )
    f_md = fix.get("advertised_metadata", {})
    c_md = cand.get("advertised_metadata", {})
    for field in META_FIELDS:
        f_vals = set(f_md.get(field) or [])
        c_vals = set(c_md.get(field) or [])
        dropped = f_vals - c_vals
        if dropped:
            changed.append(f"advertised_metadata.{field}: dropped {sorted(dropped)}")
        for v in sorted(c_vals - f_vals):
            added.append(f"advertised_metadata.{field}: {v}")
    # endpoint-URL template fields must still be advertised
    for field in ("authorization_endpoint", "token_endpoint",
                  "registration_endpoint", "revocation_endpoint"):
        if f_md.get(field) and field not in c_md:
            missing.append(f"advertised_metadata.{field}")

    # --- MCP protocol versions (shrink = FAIL, grow = OK) ----------------
    f_ver = set(fix.get("mcp_protocol_versions", {}).get("supported_versions", []))
    c_ver = set(cand.get("mcp_protocol_versions", {}).get("supported_versions", []))
    for v in sorted(f_ver - c_ver):
        missing.append(f"mcp protocol version dropped: {v}")
    for v in sorted(c_ver - f_ver):
        added.append(f"mcp protocol version: {v}")

    checked = (len(fix_tables) + len(f_wk) + len(f_oa) + 1  # mcp endpoint
               + len(META_FIELDS) + len(f_ver) + 1)  # schema option
    sys.exit(c.report(
        "check_oauth",
        checked=checked,
        missing=missing,
        changed=changed,
        added=added,
    ))


if __name__ == "__main__":
    main()
