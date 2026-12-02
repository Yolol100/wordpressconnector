#!/usr/bin/env python3
"""Reject newly introduced WPCS findings by path, sniff and severity.

Existing, explicitly visible legacy findings remain in the archived audit.
No blanket sniff exclusions and no reliance on a single total error count.
"""
from __future__ import annotations

import argparse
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


def php_source_files(root: Path) -> dict[str, Path]:
    plugin = root / ROOT
    if plugin.is_symlink() or not plugin.is_dir():
        raise ValueError(f"Missing or unsafe plugin source: {plugin}")
    result = {}
    for path in sorted(plugin.rglob("*")):
        if path.is_symlink():
            raise ValueError(f"Symlink in plugin source: {path}")
        if path.suffix != ".php" or path.is_dir():
            continue
        if not path.is_file() or not path.resolve().is_relative_to(root.resolve()):
            raise ValueError(f"Non-regular PHP file in source tree: {path}")
        result[path.relative_to(root).as_posix()] = path
    if not result:
        raise ValueError(f"Empty plugin PHP source in {plugin}")
    return result


def legacy_forwarder(canonical_name: str) -> bytes:
    # Exact, auditable require-once shim; no arbitrary compatibility code.
    return (
        "<?php\n/**\n"
        " * Backward-compatible include for the moved class implementation.\n"
        " *\n * @package WordPressConnector\n */\n\n"
        "declare( strict_types = 1 );\n\n"
        f"require_once __DIR__ . '/{canonical_name}';\n"
    ).encode("utf-8")


def verified_class_relocations(base_root: Path, current_root: Path) -> dict[str, str]:
    """Recognize only byte-identical same-directory canonical class moves.

    This does not exempt a file or sniff from the scan. Existing diagnostics
    and exact suppression contexts travel with unchanged source; the legacy
    shim is still scanned and every new filename diagnostic remains new.
    """
    base_files = php_source_files(base_root)
    current_files = php_source_files(current_root)
    moves = {}
    for relative, old in base_files.items():
        name = old.name
        if not relative.startswith(ROOT + "includes/") or not re.fullmatch(r"[A-Z][A-Za-z0-9]+\.php", name):
            continue
        canonical_name = "class-" + old.stem.lower() + ".php"
        canonical = str(Path(relative).with_name(canonical_name).as_posix())
        if canonical in base_files or canonical not in current_files or relative not in current_files:
            continue
        old_bytes = old.read_bytes()
        # A file-sensitive implementation cannot be assumed equivalent
        # merely because bytes are identical. Same directory preserves __DIR__.
        if (b"__FILE__" in old_bytes or
                not re.search(rb"\bclass\s+" + re.escape(old.stem.encode("ascii")) + rb"\b", old_bytes)):
            continue
        if current_files[canonical].read_bytes() != old_bytes:
            continue
        if current_files[relative].read_bytes() != legacy_forwarder(canonical_name):
            continue
        moves[canonical] = relative
    return moves


def source_suppression_directives(root: Path, relocations: dict[str, str] | None = None) -> Counter:
    directives: Counter = Counter()
    for relative, path in php_source_files(root).items():
        relative = (relocations or {}).get(relative, relative)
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
    return directives


def load_counts(
    path: Path, source_root: Path | None = None,
    relocations: dict[str, str] | None = None,
) -> tuple[Counter, dict]:
    report = json.loads(path.read_text(encoding="utf-8"))
    if not isinstance(report, dict) or not isinstance(report.get("files"), dict) or not report["files"]:
        raise ValueError(f"Missing or empty PHPCS file list: {path}")
    totals = report.get("totals", {})
    if not isinstance(totals.get("errors"), int) or not isinstance(totals.get("warnings"), int):
        raise ValueError(f"Invalid PHPCS totals: {path}")
    counts: Counter = Counter()
    observed = Counter()
    checked_lines = {}
    seen = set()
    for fullpath, entry in report["files"].items():
        if not isinstance(fullpath, str) or ROOT not in fullpath or not isinstance(entry, dict):
            raise ValueError(f"Unrecognized PHPCS file path: {fullpath}")
        relative = ROOT + fullpath.split(ROOT, 1)[1].replace("\\", "/")
        if relative in seen:
            raise ValueError(f"Duplicate PHPCS file path: {relative}")
        seen.add(relative)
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
            # Filename findings describe the actual file path, not its
            # old contents. Never allow a new canonical filename violation
            # to spend an old legacy filename's diagnostic.
            comparison_path = relative
            if not sniff.startswith("WordPress.Files.FileName."):
                comparison_path = (relocations or {}).get(relative, relative)
            counts[(comparison_path, severity, sniff, line_fingerprint)] += 1
            observed[severity] += 1
    if source_root is not None and seen != set(php_source_files(source_root)):
        raise ValueError(f"PHPCS report does not cover the complete PHP tree: {path}")
    if observed["ERROR"] != totals["errors"] or observed["WARNING"] != totals["warnings"]:
        raise ValueError(f"PHPCS totals disagree with messages: {path}")
    return counts, totals


def compare(
    base_file: Path, current_file: Path,
    base_root: Path | None = None, current_root: Path | None = None,
) -> tuple[list[str], str]:
    if (base_root is None) != (current_root is None):
        raise ValueError("Both trusted base and candidate source roots are required together")
    relocations = verified_class_relocations(base_root, current_root) if base_root is not None else {}
    base, b = load_counts(base_file, base_root)
    current, c = load_counts(current_file, current_root, relocations)
    additions = [
        (file, level, sniff, source, count - base[(file, level, sniff, source)])
        for (file, level, sniff, source), count in current.items()
        if count > base[(file, level, sniff, source)]
    ]
    additions.sort()
    message = (
        f"WordPress Coding Standards regression gate: baseline "
        f"{b['errors']} errors / {b['warnings']} warnings; "
        f"current {c['errors']} errors / {c['warnings']} warnings.\n"
    )
    if relocations:
        message += "Verified byte-identical class relocations (raw findings retained):\n"
        message += "\n".join(f"  {old} -> {new}" for new, old in sorted(relocations.items())) + "\n"
    if additions:
        message += "NEW PHPCS findings (source + severity + file, not merely total):\n"
        message += "\n".join(
            f"  +{extra}: {level} {sniff} in {file}" +
            (f" on {source[:115]!r}" if source else "")
            for file, level, sniff, source, extra in additions
        ) + "\n"
    else:
        message += "PASS: no new findings compared with the exact trusted base.\n"
    suppression_errors = []
    if base_root is not None:
        base_directives = source_suppression_directives(base_root)
        new_directives = source_suppression_directives(current_root, relocations)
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
