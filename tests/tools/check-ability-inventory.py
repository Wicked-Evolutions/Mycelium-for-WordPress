#!/usr/bin/env python3
"""Verify permission and annotation fields in the emitted ability inventories."""

import argparse
import json
from copy import deepcopy
from pathlib import Path


FLAGS = ("readonly", "destructive", "idempotent")
FLUENT_SENTINELS = {
    "fluent-boards/move-subtask-to-board": ("write", False, True, False),
    "fluent-crm/update-contact-custom-fields": ("write", False, True, True),
}
# The tuples describe the declared permission and flags in FLAGS order. A small
# intentional set catches important regressions without pinning every row.
FAMILIES = {
    "core": {
        "content/get": ("read", True, False, True),
        "settings/update": ("write", False, False, True),
        "content/delete": ("delete", False, True, False),
    },
    "knowledge": {"knowledge/add-observation": ("write", False, False, True)},
    "fluent": FLUENT_SENTINELS,
    "fluent-player-pro": FLUENT_SENTINELS,
    "suites": {"astra/create-custom-layout": ("write", False, False, False)},
    "adapter": {
        "mcp-adapter/execute-ability": ("read", False, True, False),
        "mcp-adapter/batch-execute": ("read", False, True, False),
    },
    "native": {"mycelium/abilities-call": ("write", False, False, True)},
}
HISTORICAL = {slug: "delete" for slug in FAMILIES["adapter"]}


def expected_permission(annotations):
    """Independent check of PermissionManager precedence for supported metadata."""
    permission = annotations.get("permission")
    if permission in ("read", "write", "delete"):
        return permission
    if annotations.get("readonly"):
        return "read"
    if annotations.get("destructive"):
        return "delete"
    if any(annotations.get(flag) is not None for flag in FLAGS[:2]):
        return "write"
    return "read"


def check_row(row, sentinels, historical):
    slug = row["slug"]
    annotations = row.get("meta", {}).get("annotations") or {}
    errors = []
    if "permission" in annotations and annotations["permission"] not in ("read", "write", "delete"):
        errors.append(f"{slug} meta.annotations.permission is not read, write, or delete")
    for flag in FLAGS:
        declared = annotations.get(flag)
        if declared is not None and type(declared) is not bool:
            errors.append(f"{slug} meta.annotations.{flag} is not boolean")
        # bool and int compare equal in Python. Require the exact JSON value.
        if flag not in row or row[flag] is not declared:
            errors.append(f"{slug} {flag} differs from its declaration")
    permission = expected_permission(annotations)
    if row.get("permission_operation") != permission:
        errors.append(f"{slug} permission operation should be {permission}")
    contract = historical.get(slug)
    if row.get("operation") != (contract or permission):
        errors.append(f"{slug} operation differs from its inventory or fixture operation")
    if contract is None and "contract_operation" in row:
        errors.append(f"{slug} has an unexpected historical operation")
    if contract is not None and row.get("contract_operation") != contract:
        errors.append(f"{slug} is missing the labeled historical operation")
    reported = (row.get("permission_operation"), *(row.get(flag) for flag in FLAGS))
    if slug in sentinels and reported != sentinels[slug]:
        errors.append(f"{slug} sentinel changed from {sentinels[slug]} to {reported}")
    return errors


def check_inventory(rows, sentinels, historical):
    seen = set()
    errors = []
    for row in rows:
        slug = row["slug"]
        if slug in seen:
            errors.append(f"{slug} is duplicated")
        seen.add(slug)
        errors.extend(check_row(row, sentinels, historical))
    errors.extend(f"{slug} sentinel is missing" for slug in sorted(sentinels.keys() - seen))
    return errors


def mutation_controls(fluent_rows, adapter_rows):
    """The check should catch field drift, actual declaration drift, and omissions."""
    crm = deepcopy(next(row for row in fluent_rows if row["slug"] == "fluent-crm/update-contact-custom-fields"))
    crm["permission_operation"] = crm["operation"] = "delete"
    dispatcher = deepcopy(next(row for row in adapter_rows if row["slug"] == "mcp-adapter/execute-ability"))
    dispatcher["meta"]["annotations"]["destructive"] = dispatcher["destructive"] = False
    dispatcher_unlabeled = deepcopy(next(row for row in adapter_rows if row["slug"] == "mcp-adapter/batch-execute"))
    del dispatcher_unlabeled["contract_operation"]
    unannotated = {
        "slug": "fixture/only-idempotent",
        "meta": {"annotations": {"idempotent": True}},
        "operation": "read",
        "permission_operation": "read",
        "readonly": None,
        "destructive": None,
        "idempotent": True,
    }
    if check_row(unannotated, {}, {}):
        return ["the unannotated read-default positive control failed"]
    invalid_permission = deepcopy(unannotated)
    invalid_permission["meta"]["annotations"]["permission"] = "invalid"
    unannotated["permission_operation"] = unannotated["operation"] = "write"
    controls = {
        "destructive write confused with delete": check_row(crm, FLUENT_SENTINELS, {}),
        "missing destructive dispatcher hint": check_row(dispatcher, FAMILIES["adapter"], HISTORICAL),
        "unlabeled historical operation": check_row(dispatcher_unlabeled, FAMILIES["adapter"], HISTORICAL),
        "wrong default for unannotated ability": check_row(unannotated, {}, {}),
        "invalid explicit permission": check_row(invalid_permission, {}, {}),
        "missing sentinel": check_inventory([], FLUENT_SENTINELS, {}),
    }
    return [f"mutation control escaped: {name}" for name, errors in controls.items() if not errors]


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    for family in FAMILIES:
        parser.add_argument(family, type=Path, help=f"{family} emission JSON")
    args = vars(parser.parse_args())
    datasets = {}
    errors = []
    for family, sentinels in FAMILIES.items():
        rows = json.loads(args[family].read_text(encoding="utf-8"))["abilities"]
        datasets[family] = rows
        historical = HISTORICAL if family == "adapter" else {}
        errors.extend(f"{family}: {error}" for error in check_inventory(rows, sentinels, historical))
    if not errors:
        errors.extend(mutation_controls(datasets["fluent"], datasets["adapter"]))
    if errors:
        print("\n".join(errors))
        return 1
    print("Verified emitted permission operations and declared flags for each registration family.")
    print("Six inventory mutation controls rejected. Callback effects are verified separately.")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
