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


# Explicit, owner-reviewed transaction exception. The full PHPCS scan and
# report remain unchanged. Only these warnings in these exact reviewed bytes
# may be accepted. Any changed transaction code requires fresh review.
REVIEWED_TRANSACTION_PATH = (
    ROOT + "includes/Adapters/trait-centraldrafttitletransactionmethods.php"
)
REVIEWED_TRANSACTION_SHA256 = "1c3448d99f504055bc9b717f046a3877b86499ca8ce4c78b677acd2531a36b4d"
REVIEWED_TRANSACTION_SNIFS = frozenset({
    "WordPress.DB.DirectDatabaseQuery.DirectQuery",
    "WordPress.DB.DirectDatabaseQuery.NoCaching",
})
REVIEWED_TRANSACTION_FINDINGS = (
    (28, "WordPress.DB.DirectDatabaseQuery.DirectQuery"),
    (28, "WordPress.DB.DirectDatabaseQuery.NoCaching"),
    (46, "WordPress.DB.DirectDatabaseQuery.DirectQuery"),
    (46, "WordPress.DB.DirectDatabaseQuery.NoCaching"),
    (92, "WordPress.DB.DirectDatabaseQuery.DirectQuery"),
    (92, "WordPress.DB.DirectDatabaseQuery.NoCaching"),
    (100, "WordPress.DB.DirectDatabaseQuery.DirectQuery"),
    (100, "WordPress.DB.DirectDatabaseQuery.NoCaching"),
    (103, "WordPress.DB.DirectDatabaseQuery.DirectQuery"),
    (103, "WordPress.DB.DirectDatabaseQuery.NoCaching"),
    (125, "WordPress.DB.DirectDatabaseQuery.DirectQuery"),
    (125, "WordPress.DB.DirectDatabaseQuery.NoCaching"),
    (133, "WordPress.DB.DirectDatabaseQuery.DirectQuery"),
    (138, "WordPress.DB.DirectDatabaseQuery.DirectQuery"),
    (181, "WordPress.DB.DirectDatabaseQuery.DirectQuery"),
)

def reviewed_transaction_counts(current: Counter, source_root: Path | None):
    """Verify the whole reviewed source and the exact visible warning set."""
    if source_root is None:
        return Counter(), []
    path = source_root / REVIEWED_TRANSACTION_PATH
    observed = Counter({
        key: value for key, value in current.items()
        if key[0] == REVIEWED_TRANSACTION_PATH and key[2] in REVIEWED_TRANSACTION_SNIFS
    })
    if not path.exists():
        return Counter(), []
    if path.is_symlink() or not path.is_file():
        raise ValueError("Reviewed transaction source is not a regular file")
    data = path.read_bytes()
    if hashlib.sha256(data).hexdigest() != REVIEWED_TRANSACTION_SHA256:
        if observed:
            return Counter(), ["Reviewed transaction source changed; fresh governance review required."]
        return Counter(), []
    lines = data.decode("utf-8").splitlines()
    expected = Counter(
        (REVIEWED_TRANSACTION_PATH, "WARNING", sniff,
         re.sub(r"\s+", " ", lines[number - 1].strip()))
        for number, sniff in REVIEWED_TRANSACTION_FINDINGS
    )
    if expected != observed:
        return Counter(), ["Reviewed transaction warning set differs from the exact approved audit."]
    return expected, []


def compare(
    base_file: Path, current_file: Path,
    base_root: Path | None = None, current_root: Path | None = None,
) -> tuple[list[str], str]:
    if (base_root is None) != (current_root is None):
        raise ValueError("Both trusted base and candidate source roots are required together")
    base, b = load_counts(base_file, base_root)
    current, c = load_counts(current_file, current_root)
    reviewed, review_errors = reviewed_transaction_counts(current, current_root)
    additions = [
        (file, level, sniff, source, count - base[(file, level, sniff, source)])
        for (file, level, sniff, source), count in current.items()
        if count > base[(file, level, sniff, source)] and (file, level, sniff, source) not in reviewed
    ]
    additions.sort()
    message = (
        f"WordPress Coding Standards regression gate: baseline "
        f"{b['errors']} errors / {b['warnings']} warnings; "
        f"current {c['errors']} errors / {c['warnings']} warnings.\n"
    )
    if additions:
        message += "NEW PHPCS findings (source + severity + file, not merely total):\n"
        message += "\n".join(
            f"  +{extra}: {level} {sniff} in {file}" +
            (f" on {source[:115]!r}" if source else "")
            for file, level, sniff, source, extra in additions
        ) + "\n"
    else:
        message += "PASS: no unreviewed new findings compared with the exact trusted base.\n"
    if reviewed:
        message += (f"REVIEWED EXCEPTION: {sum(reviewed.values())} transaction warnings remain visible; "
                    f"exact source SHA-256 {REVIEWED_TRANSACTION_SHA256}.\n")
    if review_errors:
        message += "\n".join(review_errors) + "\n"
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
        + suppression_errors + review_errors,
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
