#!/usr/bin/env python3
"""Reject newly introduced WPCS findings by path, sniff and severity.

Existing, explicitly visible legacy findings remain in the archived audit.
No blanket sniff exclusions and no reliance on a single total error count.
"""
from __future__ import annotations

import argparse
import hashlib
from collections import Counter
import json
import re
from pathlib import Path
import sys

ROOT = "plugin/wordpressconnector/"



# PHP_CodeSniffer suppression comments can mask new findings even when
# candidate report totals match the trusted base. Keep a per-file baseline
# of the exact directive text, not merely a count of emitted sniff messages.
SUPPRESSION_DIRECTIVE = re.compile(
    r"(?i)\b(?:phpcs\s*:\s*(?:ignorefile|ignore|disable|enable|set)\b|"
    r"@?codingstandards(?:ignorefile|ignoreline|ignorestart|ignoreend|changesetting)\b)"
)


def source_suppression_directives(root: Path) -> Counter:
    plugin = root / ROOT
    if not plugin.is_dir():
        raise ValueError(f"Missing plugin source for suppression baseline: {plugin}")
    directives: Counter = Counter()
    scanned = 0
    for path in sorted(plugin.rglob("*.php")):
        if path.is_symlink() or not path.is_file():
            raise ValueError(f"Non-regular PHP file in source tree: {path}")
        scanned += 1
        relative = path.relative_to(root).as_posix()
        lines = path.read_text(encoding="utf-8").splitlines()
        for number, line in enumerate(lines):
            if SUPPRESSION_DIRECTIVE.search(line):
                normalized = re.sub(r"\s+", " ", line.strip())
                # Bind a suppression to its immediate source surroundings;
                # moving a previously permitted directive to new code must
                # not silently reuse an old allowlist slot in the same file.
                before = next((x.strip() for x in reversed(lines[:number]) if x.strip()), "")
                after = next((x.strip() for x in lines[number + 1:] if x.strip()), "")
                context = (
                    re.sub(r"\s+", " ", before),
                    re.sub(r"\s+", " ", after),
                )
                directives[(relative, normalized, context)] += 1
    if not scanned:
        raise ValueError(f"Empty plugin PHP source in {plugin}")
    return directives


def load_counts(path: Path, source_root: Path | None = None) -> tuple[Counter, dict]:
    report = json.loads(path.read_text(encoding="utf-8"))
    if not isinstance(report, dict) or not isinstance(report.get("files"), dict) or not report["files"]:
        raise ValueError(f"Missing or empty PHPCS file list: {path}")
    totals = report.get("totals", {})
    if not isinstance(totals.get("errors"), int) or not isinstance(totals.get("warnings"), int):
        raise ValueError(f"Invalid PHPCS totals: {path}")
    counts: Counter = Counter()
    observed = Counter()
    checked_lines = {}
    for fullpath, entry in report["files"].items():
        if not isinstance(fullpath, str) or ROOT not in fullpath or not isinstance(entry, dict):
            raise ValueError(f"Unrecognized PHPCS file path: {fullpath}")
        relative = ROOT + fullpath.split(ROOT, 1)[1].replace("\\", "/")
        messages = entry.get("messages")
        if not isinstance(messages, list):
            raise ValueError(f"Missing PHPCS messages in: {relative}")
        if source_root is not None and relative not in checked_lines:
            file_path = (source_root / relative).resolve()
            if not file_path.is_relative_to(source_root.resolve()) or not file_path.is_file():
                raise ValueError(f"PHPCS references a missing or unsafe source file: {relative}")
            checked_lines[relative] = file_path.read_text(encoding="utf-8").splitlines()
        for message in messages:
            if not isinstance(message, dict):
                raise ValueError("Malformed PHPCS message")
            severity, sniff = message.get("type"), message.get("source")
            if severity not in ("ERROR", "WARNING") or not isinstance(sniff, str) or not sniff:
                raise ValueError(f"Invalid PHPCS type or sniff: {relative}")
            # A simple count lets a new violation hide behind another fixed
            # violation of the SAME sniff in the SAME file. Bind each report
            # entry to its normalized offending source line instead.
            line_fingerprint = ""
            if source_root is not None:
                line_number = message.get("line")
                lines = checked_lines[relative]
                if not isinstance(line_number, int) or line_number <= 0 or line_number > len(lines):
                    raise ValueError(f"Invalid PHPCS source line in {relative}: {line_number}")
                line_fingerprint = re.sub(r"\s+", " ", lines[line_number - 1].strip())
            counts[(relative, severity, sniff, line_fingerprint)] += 1
            observed[severity] += 1
    if observed["ERROR"] != totals["errors"] or observed["WARNING"] != totals["warnings"]:
        raise ValueError(f"PHPCS totals disagree with messages: {path}")
    return counts, totals


# WPCS-001: proposed, separately reviewed exception for one fixed transaction
# implementation. No runtime option or PR-supplied allowlist activates it.
# Evidence: PR 1523, head 7023f2089889f2115dccf1228b4c66c053a5e79e,
# WPCS run 48864403767, artifact 16563737827 (complete report retained).
WPCS001_PATH = ROOT + "includes/Adapters/trait-centraldrafttitletransactionmethods.php"
WPCS001_SHA256 = "1c3448d99f504055bc9b717f046a3877b86499ca8ce4c78b677acd2531a36b4d"
WPCS001_DIRECT = "WordPress.DB.DirectDatabaseQuery.DirectQuery"
WPCS001_NOCACHE = "WordPress.DB.DirectDatabaseQuery.NoCaching"
WPCS001_POSITIONS = (
    (28, 15, WPCS001_DIRECT), (28, 15, WPCS001_NOCACHE),
    (46, 18, WPCS001_DIRECT), (46, 18, WPCS001_NOCACHE),
    (92, 28, WPCS001_DIRECT), (92, 28, WPCS001_NOCACHE),
    (100, 50, WPCS001_DIRECT), (100, 50, WPCS001_NOCACHE),
    (103, 24, WPCS001_DIRECT), (103, 24, WPCS001_NOCACHE),
    (125, 23, WPCS001_DIRECT), (125, 23, WPCS001_NOCACHE),
    (133, 28, WPCS001_DIRECT), (138, 28, WPCS001_DIRECT),
    (181, 28, WPCS001_DIRECT),
)


def wpcs001_findings(report_file: Path, root: Path | None, counts: Counter) -> Counter:
    """Verify the whole file and exact report independently of baseline counts."""
    report = json.loads(report_file.read_text(encoding="utf-8"))
    entries = [entry for path, entry in report["files"].items()
               if ROOT in path and ROOT + path.split(ROOT, 1)[1].replace("\\", "/") == WPCS001_PATH]
    if root is None:
        if entries:
            raise ValueError("WPCS-001 requires exact trusted and candidate source roots")
        return Counter()
    path = root.resolve()
    for part in Path(WPCS001_PATH).parts:
        path = path / part
        if path.is_symlink():
            raise ValueError("WPCS-001 rejects symlinked source paths")
    if not path.exists():
        if entries:
            raise ValueError("WPCS-001 report references an absent approved source")
        return Counter()
    if not path.is_file() or hashlib.sha256(path.read_bytes()).hexdigest() != WPCS001_SHA256:
        raise ValueError("WPCS-001 source bytes changed; separate review required")
    if len(entries) != 1:
        raise ValueError("WPCS-001 requires one complete, unambiguous file report")
    entry = entries[0]
    if (type(entry.get("errors")) is not int or entry["errors"] != 0
            or type(entry.get("warnings")) is not int or entry["warnings"] != len(WPCS001_POSITIONS)):
        raise ValueError("WPCS-001 report totals differ from the approved findings")
    positions = Counter()
    for item in entry["messages"]:
        if (item.get("type") != "WARNING" or type(item.get("severity")) is not int
                or item["severity"] != 5 or item.get("fixable") is not False
                or type(item.get("line")) is not int or type(item.get("column")) is not int):
            raise ValueError("WPCS-001 unexpected finding severity or location")
        positions[(item["line"], item["column"], item["source"])] += 1
    if positions != Counter(WPCS001_POSITIONS):
        raise ValueError("WPCS-001 exact finding identities differ; separate review required")
    lines = path.read_text(encoding="utf-8").splitlines()
    approved = Counter((WPCS001_PATH, "WARNING", sniff, re.sub(r"\s+", " ", lines[line - 1].strip()))
                       for line, column, sniff in WPCS001_POSITIONS)
    actual = Counter({key: count for key, count in counts.items() if key[0] == WPCS001_PATH})
    if actual != approved:
        raise ValueError("WPCS-001 findings disagree with the full scan comparison")
    return approved


def compare(
    base_file: Path, current_file: Path,
    base_root: Path | None = None, current_root: Path | None = None,
) -> tuple[list[str], str]:
    if (base_root is None) != (current_root is None):
        raise ValueError("Both trusted base and candidate source roots are required together")
    base, b = load_counts(base_file, base_root)
    current, c = load_counts(current_file, current_root)
    additions = [
        (file, level, sniff, source, count - base[(file, level, sniff, source)])
        for (file, level, sniff, source), count in current.items()
        if count > base[(file, level, sniff, source)]
    ]
    additions.sort()
    # Verify both sides even after the exact file becomes part of main. Never
    # turn these reviewed warnings into an unrestricted legacy baseline slot.
    base_approved = wpcs001_findings(base_file, base_root, base)
    approved = wpcs001_findings(current_file, current_root, current)
    if base_approved and not approved:
        raise ValueError("WPCS-001 retirement requires separate review")
    accepted = [item for item in additions if approved.get(item[:4], 0) >= item[4]]
    additions = [item for item in additions if approved.get(item[:4], 0) < item[4]]
    message = (
        f"WordPress Coding Standards regression gate: baseline "
        f"{b['errors']} errors / {b['warnings']} warnings; "
        f"current {c['errors']} errors / {c['warnings']} warnings.\n"
    )
    if approved:
        message += (f"WPCS-001: {sum(approved.values())} exact reviewed warnings remain visible; "
                    f"{sum(item[4] for item in accepted)} new findings accepted by the pinned exception.\n")
        for line, column, sniff in WPCS001_POSITIONS:
            message += f"  REVIEWED WARNING {sniff} in {WPCS001_PATH}:{line}:{column}\n"
    if additions:
        message += "NEW PHPCS findings (source + severity + file, not merely total):\n"
        message += "\n".join(
            f"  +{extra}: {level} {sniff} in {file}" +
            (f" on {source[:115]!r}" if source else "")
            for file, level, sniff, source, extra in additions
        ) + "\n"
    else:
        message += "PASS: no unapproved new findings compared with the exact trusted base.\n"
    suppression_errors = []
    if base_root is not None:
        base_directives = source_suppression_directives(base_root)
        new_directives = source_suppression_directives(current_root)
        for (file, directive, context), count in sorted(new_directives.items()):
            delta = count - base_directives[(file, directive, context)]
            if delta > 0:
                suppression_errors.append(f"{file}: new PHPCS suppression (+{delta}) {directive[:120]}")
    if suppression_errors:
        message += "NEW PHP_CodeSniffer suppression directives (not accepted as a clean scan):\n"
        message += "\n".join("  " + item for item in suppression_errors) + "\n"
    return (
        [f"{file} {level} {sniff} {source[:80]} +{extra}" for file, level, sniff, source, extra in additions]
        + suppression_errors,
        message,
    )


def main() -> int:
    parser = argparse.ArgumentParser()
    parser.add_argument("baseline", type=Path)
    parser.add_argument("current", type=Path)
    parser.add_argument("--summary", type=Path)
    parser.add_argument("--base-root", type=Path)
    parser.add_argument("--current-root", type=Path)
    args = parser.parse_args()
    try:
        errors, report = compare(
            args.baseline, args.current, args.base_root, args.current_root
        )
    except (OSError, ValueError, json.JSONDecodeError) as error:
        print(f"FAIL: invalid WPCS comparison evidence: {error}", file=sys.stderr)
        return 2
    print(report)
    if args.summary:
        with args.summary.open("a", encoding="utf-8") as file:
            file.write("### WPCS no-regression gate\n\n```\n" + report + "```\n")
    return 1 if errors else 0


if __name__ == "__main__":
    raise SystemExit(main())
