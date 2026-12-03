#!/usr/bin/env python3
"""Executable regression tests: drift and malformed WPCS evidence fail closed."""
import json
from pathlib import Path
import subprocess
import sys
import tempfile

ROOT = Path(__file__).resolve().parents[1]
SCRIPT = ROOT / "scripts" / "wpcs-regression-gate.py"
PREFIX = "/home/runner/work/wordpressconnector/wordpressconnector/plugin/wordpressconnector/"


def fixture(spec):
    files = {}
    errors = warnings = 0
    for file, messages in spec.items():
        rows = []
        for level, source in messages:
            rows.append({"type": level, "source": source, "line": 1, "column": 1})
            errors += level == "ERROR"
            warnings += level == "WARNING"
        files[PREFIX + file] = {"errors": sum(m["type"] == "ERROR" for m in rows),
                                "warnings": sum(m["type"] == "WARNING" for m in rows),
                                "messages": rows}
    return {"totals": {"errors": errors, "warnings": warnings}, "files": files}


def run_case(baseline, current, expected, name):
    with tempfile.TemporaryDirectory(prefix="wpcs-gate-") as directory:
        basefile, nowfile = Path(directory) / "base.json", Path(directory) / "now.json"
        basefile.write_text(json.dumps(baseline), encoding="utf-8")
        nowfile.write_text(json.dumps(current), encoding="utf-8")
        result = subprocess.run(
            [sys.executable, "-I", "-B", str(SCRIPT), str(basefile), str(nowfile)],
            text=True, capture_output=True, check=False,
        )
        if result.returncode != expected:
            raise AssertionError(f"{name}: expected {expected}, got {result.returncode}\n{result.stdout}\n{result.stderr}")


base = fixture({
    "includes/Legacy.php": [("ERROR", "Sniff.A"), ("WARNING", "Sniff.C")],
    "includes/Auth.php": [("ERROR", "Sniff.B")],
})
run_case(base, base, 0, "no regression")
run_case(base, fixture({
    "includes/Legacy.php": [("WARNING", "Sniff.C")],
    "includes/Auth.php": [("ERROR", "Sniff.B")],
}), 0, "fewer findings")
run_case(base, fixture({
    "includes/Legacy.php": [("ERROR", "Sniff.B"), ("WARNING", "Sniff.C")],
    "includes/Auth.php": [("ERROR", "Sniff.B")],
}), 1, "new sniff even if total unchanged")
run_case(base, fixture({
    "includes/Legacy.php": [("ERROR", "Sniff.A"), ("WARNING", "Sniff.C")],
    "includes/Auth.php": [("ERROR", "Sniff.B"), ("ERROR", "Sniff.B")],
}), 1, "existing sniff increased")
run_case(base, {"totals": {"errors": 0, "warnings": 0}, "files": {}}, 2, "missing evidence")
run_case(base, {"totals": {"errors": 1, "warnings": 0}, "files": base["files"]}, 2, "corrupt totals")
# A net-unchanged count must NOT hide an entirely new violation on a
# different source line. This is the runtime mode used by GitHub Actions.
with tempfile.TemporaryDirectory(prefix="wpcs-lines-") as directory:
    root = Path(directory)
    base_root, candidate_root = root / "base", root / "candidate"
    rel = Path("plugin/wordpressconnector/includes/Auth.php")
    for source_root, content in ((base_root, "<?php\nunsafe_old();\n"),
                                 (candidate_root, "<?php\nunsafe_new();\n")):
        target = source_root / rel
        target.parent.mkdir(parents=True, exist_ok=True)
        target.write_text(content, encoding="utf-8")
    report = fixture({"includes/Auth.php": [("ERROR", "Sniff.Untrusted")]})
    # Fixture source line 1 must be moved to the actual offending source line.
    report["files"][PREFIX + "includes/Auth.php"]["messages"][0]["line"] = 2
    basefile, nowfile = root / "before.json", root / "after.json"
    basefile.write_text(json.dumps(report), encoding="utf-8")
    nowfile.write_text(json.dumps(report), encoding="utf-8")
    cmd = [sys.executable, "-I", "-B", str(SCRIPT), str(basefile), str(nowfile),
           "--base-root", str(base_root), "--current-root", str(candidate_root)]
    changed = subprocess.run(cmd, capture_output=True, text=True, check=False)
    if changed.returncode != 1 or "unsafe_new" not in changed.stdout:
        raise AssertionError("New source-line violation must fail even when sniff counts match")
    (candidate_root / rel).write_text("<?php\nunsafe_old();\n", encoding="utf-8")
    stable = subprocess.run(cmd, capture_output=True, text=True, check=False)
    if stable.returncode != 0:
        raise AssertionError("Identical source lines should pass exact-file/sniff gate")

    # PHPCS is silent about locally suppressed findings. Verify the exact
    # trusted-base PHP comment lines, even when both JSON reports match.
    allowed = "<?php\nunsafe_old();\n// phpcs:ignore WordPress.Security.EscapeOutput\n"
    (base_root / rel).write_text(allowed, encoding="utf-8")
    (candidate_root / rel).write_text(allowed, encoding="utf-8")
    baseline_ok = subprocess.run(cmd, capture_output=True, text=True, check=False)
    if baseline_ok.returncode != 0:
        raise AssertionError("Existing identical suppression must retain baseline acceptance")
    for added in ("// phpcs:disable\n", "// phpcs:set WordPress.Debug false\n",
                  "// @codingStandardsIgnoreStart\n", "// @codingStandardsIgnoreLine\n"):
        (candidate_root / rel).write_text(allowed + added, encoding="utf-8")
        rejected = subprocess.run(cmd, capture_output=True, text=True, check=False)
        if rejected.returncode != 1 or "NEW PHP_CodeSniffer suppression" not in rejected.stdout:
            raise AssertionError("New PHPCS suppression must fail even with identical JSON evidence")
    (candidate_root / rel).write_text(
        allowed.replace("phpcs:ignore", "phpcs:ignoreFile"), encoding="utf-8")
    broadened = subprocess.run(cmd, capture_output=True, text=True, check=False)
    if broadened.returncode != 1:
        raise AssertionError("Broadening an existing suppression must fail closed")
    (candidate_root / rel).write_text(
        "<?php\nunsafe_old();\nnew_code();\n"
        "// phpcs:ignore WordPress.Security.EscapeOutput\n", encoding="utf-8")
    relocated = subprocess.run(cmd, capture_output=True, text=True, check=False)
    if relocated.returncode != 1 or "NEW PHP_CodeSniffer suppression" not in relocated.stdout:
        raise AssertionError("Moving a baseline suppression within one file must fail")

# Preserve all diagnostics and suppression contexts across only exact same-directory
# class relocations; missing reports or modified code must never get an allowance.
with tempfile.TemporaryDirectory(prefix="wpcs-moves-") as directory:
    root = Path(directory)
    base_root, candidate_root = root / "base", root / "candidate"
    legacy = Path("plugin/wordpressconnector/includes/Legacy.php")
    canonical = legacy.with_name("class-legacy.php")
    old_source = ("<?php\nclass Legacy {\n// phpcs:ignore WordPress.Security.EscapeOutput\n"
                  "public function oldMethod() {}\n}\n")
    shim = ("<?php\n/**\n * Backward-compatible include for the moved class implementation.\n"
            " *\n * @package WordPressConnector\n */\n\ndeclare( strict_types = 1 );\n\n"
            "require_once __DIR__ . '/class-legacy.php';\n")
    for path in (base_root / legacy, candidate_root / legacy):
        path.parent.mkdir(parents=True, exist_ok=True)
    (base_root / legacy).write_bytes(old_source.encode("utf-8"))
    (candidate_root / legacy).write_bytes(shim.encode("utf-8"))
    (candidate_root / canonical).write_bytes(old_source.encode("utf-8"))
    filename = "WordPress.Files.FileName.NotHyphenatedLowercase"
    method = "WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid"
    before = fixture({"includes/Legacy.php": [("ERROR", filename), ("ERROR", method)]})
    before["files"][PREFIX + "includes/Legacy.php"]["messages"][1]["line"] = 4
    after = fixture({"includes/Legacy.php": [("ERROR", filename)],
                     "includes/class-legacy.php": [("ERROR", method)]})
    after["files"][PREFIX + "includes/class-legacy.php"]["messages"][0]["line"] = 4
    basefile, nowfile = root / "before.json", root / "after.json"
    basefile.write_text(json.dumps(before), encoding="utf-8")
    nowfile.write_text(json.dumps(after), encoding="utf-8")
    cmd = [sys.executable, "-I", "-B", str(SCRIPT), str(basefile), str(nowfile),
           "--base-root", str(base_root), "--current-root", str(candidate_root)]

    def check(code, label, needle=""):
        result = subprocess.run(cmd, capture_output=True, text=True, check=False)
        if result.returncode != code or needle not in result.stdout + result.stderr:
            raise AssertionError(f"{label}: expected {code}, got {result.returncode}\n{result.stdout}\n{result.stderr}")

    check(0, "exact relocation with unchanged suppression", "Verified byte-identical class relocations")
    # Fixtures model exact Git blob bytes, independent of the host OS newline mode.
    (candidate_root / legacy).write_bytes(shim.replace("\n", "\r\n").encode("utf-8"))
    check(1, "CRLF shim must not qualify as an exact LF relocation")
    (candidate_root / legacy).write_bytes(shim.encode("utf-8"))
    (candidate_root / canonical).write_bytes((old_source + "// changed\n").encode("utf-8"))
    check(1, "changed canonical source must not inherit findings")
    (candidate_root / canonical).write_bytes(old_source.encode("utf-8"))
    (candidate_root / legacy).write_bytes((shim + "// phpcs:ignoreFile\n").encode("utf-8"))
    check(1, "modified shim cannot inherit findings or hide suppressions")
    (candidate_root / legacy).write_bytes(shim.encode("utf-8"))
    wrong_filename = fixture({"includes/Legacy.php": [], "includes/class-legacy.php": [("ERROR", filename)]})
    nowfile.write_text(json.dumps(wrong_filename), encoding="utf-8")
    check(1, "new canonical filename finding cannot spend old filename allowance")
    nowfile.write_text(json.dumps(fixture({"includes/Legacy.php": [("ERROR", filename)]})), encoding="utf-8")
    check(2, "omitted canonical file is incomplete evidence", "complete PHP tree")
    nowfile.write_text(json.dumps(after), encoding="utf-8")
    (base_root / canonical).write_bytes(old_source.encode("utf-8"))
    check(2, "omitted base file is incomplete evidence")
    (base_root / canonical).unlink()
    (candidate_root / canonical).unlink()
    (candidate_root / canonical).symlink_to(base_root / legacy)
    check(2, "symlink cannot qualify as a pure move", "Symlink")
    (candidate_root / canonical).unlink()
    (candidate_root / canonical).write_bytes(old_source.encode("utf-8"))
    check(0, "exact candidate remains valid after negative fixtures")

print("WPCS exact source-line, suppression, complete-report and byte-identical relocation tests OK")