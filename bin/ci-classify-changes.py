#!/usr/bin/env python3
"""Fail-closed change classifier for the single GitHub Actions entry workflow."""
from __future__ import annotations

import os
import re
import subprocess
import sys
from typing import NoReturn


def output(key: str, value: str) -> None:
    destination = os.environ.get("GITHUB_OUTPUT")
    line = f"{key}={value}\n"
    if destination:
        with open(destination, "a", encoding="utf-8") as stream:
            stream.write(line)
    else:
        sys.stdout.write(line)


def report(mode: str, reason: str) -> NoReturn:
    output("result", "success")
    output("mode", mode)
    output("reason", reason)
    raise SystemExit(0)


def git(*args: str) -> subprocess.CompletedProcess[bytes]:
    return subprocess.run([os.environ.get("CI_GIT_BIN", "git"), *args], stdout=subprocess.PIPE, stderr=subprocess.PIPE, check=False)


def valid_commit(value: str) -> bool:
    return bool(re.fullmatch(r"[0-9a-fA-F]{40}", value)) and git("rev-parse", "--verify", "--quiet", f"{value}^{{commit}}").returncode == 0


def prose_path(path: str) -> bool:
    # Only documentation under docs and the repository-governance AGENTS file
    # receive the inexpensive path. Root README, notices and configuration
    # markdown remain operational and select the complete suite.
    return (path.startswith("docs/") and path.endswith(".md")) or path == "AGENTS.md"


def main() -> None:
    event = os.environ.get("CI_EVENT_NAME", "")
    base = os.environ.get("CI_BASE_SHA", "")
    head = os.environ.get("CI_HEAD_SHA", "")
    if event == "workflow_dispatch":
        report("full", "manual")
    if event not in {"pull_request", "push"}:
        report("full", "unknown-event")
    if event == "push" and (not base or set(base) == {"0"}):
        report("full", "first-push")
    if not base or not head:
        report("full", "missing-revision")
    if not valid_commit(base) or not valid_commit(head):
        report("full", "invalid-revision")

    changed = git("diff", "--no-renames", "--name-status", "-z", base, head)
    if changed.returncode != 0:
        report("full", "diff-error")
    fields = changed.stdout.split(b"\0")
    if fields[-1:] != [b""] or len(fields) < 3:
        report("full", "malformed-diff")
    pairs = fields[:-1]
    if len(pairs) % 2:
        report("full", "malformed-diff")
    if not pairs:
        report("full", "empty-diff")
    for raw_status, raw_path in zip(pairs[::2], pairs[1::2]):
        try:
            status = raw_status.decode("ascii")
            path = raw_path.decode("utf-8", "surrogateescape")
        except UnicodeDecodeError:
            report("full", "malformed-diff")
        if status not in {"A", "M"}:
            report("full", "non-additive-change")
        if not prose_path(path):
            report("full", "operational-path")
    report("prose", "docs-only")


if __name__ == "__main__":
    main()
