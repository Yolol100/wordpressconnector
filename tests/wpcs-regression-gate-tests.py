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

print("WPCS per-file/sniff/source-line baseline regression and fail-closed parser tests OK")

# WPCS-001 unit fixtures substitute only the file digest in the test process.
# The production CLI has no allowlist argument, environment switch or test mode.
import copy
import hashlib
import importlib.util
from unittest.mock import patch

spec = importlib.util.spec_from_file_location("wpcs_gate", SCRIPT)
gate = importlib.util.module_from_spec(spec)
spec.loader.exec_module(gate)
expected_positions = (
    (28, 15, "DirectQuery"), (28, 15, "NoCaching"),
    (46, 18, "DirectQuery"), (46, 18, "NoCaching"),
    (92, 28, "DirectQuery"), (92, 28, "NoCaching"),
    (100, 50, "DirectQuery"), (100, 50, "NoCaching"),
    (103, 24, "DirectQuery"), (103, 24, "NoCaching"),
    (125, 23, "DirectQuery"), (125, 23, "NoCaching"),
    (133, 28, "DirectQuery"), (138, 28, "DirectQuery"), (181, 28, "DirectQuery"),
)
assert gate.WPCS001_SHA256 == "1c3448d99f504055bc9b717f046a3877b86499ca8ce4c78b677acd2531a36b4d"
assert gate.WPCS001_PATH == "plugin/wordpressconnector/includes/Adapters/trait-centraldrafttitletransactionmethods.php"
assert gate.WPCS001_POSITIONS == tuple((line, column, "WordPress.DB.DirectDatabaseQuery." + sniff)
                                       for line, column, sniff in expected_positions)


def report_with_target():
    report = fixture({"includes/Auth.php": [("ERROR", "Sniff.Legacy")]})
    report["files"][PREFIX + gate.WPCS001_PATH.split(gate.ROOT, 1)[1]] = {
        "errors": 0, "warnings": 15,
        "messages": [{"type": "WARNING", "source": "WordPress.DB.DirectDatabaseQuery." + sniff,
                      "line": line, "column": column, "severity": 5, "fixable": False}
                     for line, column, sniff in expected_positions],
    }
    report["totals"]["warnings"] = 15
    return report


with tempfile.TemporaryDirectory(prefix="wpcs-001-") as directory:
    root = Path(directory)
    old_root, new_root = root / "base", root / "candidate"
    target = Path(gate.WPCS001_PATH)
    target_key = PREFIX + gate.WPCS001_PATH.split(gate.ROOT, 1)[1]
    ordinary = Path(gate.ROOT + "includes/Auth.php")
    approved_bytes = ("<?php\n" + "".join(f"// fixed fixture line {i}\n" for i in range(2, 182))).encode()
    plain = fixture({"includes/Auth.php": [("ERROR", "Sniff.Legacy")]})
    reviewed = report_with_target()
    cases = []

    def prepare(old, new):
        for source_root, content in ((old_root, old), (new_root, new)):
            path = source_root / ordinary
            path.parent.mkdir(parents=True, exist_ok=True)
            path.write_text("<?php\n", encoding="utf-8")
            path = source_root / target
            if path.is_symlink() or path.exists():
                path.unlink()
            if content is not None:
                path.parent.mkdir(parents=True, exist_ok=True)
                path.write_bytes(content)

    def check(name, before, after, expected, old=None, new=approved_bytes, roots=True, setup=None):
        prepare(old, new)
        if setup:
            setup()
        base_file, current_file = root / "before.json", root / "after.json"
        base_file.write_text(json.dumps(before), encoding="utf-8")
        current_file.write_text(json.dumps(after), encoding="utf-8")
        try:
            errors, summary = gate.compare(base_file, current_file, old_root if roots else None,
                                           new_root if roots else None)
            actual = 1 if errors else 0
        except ValueError as error:
            actual, summary = 2, str(error)
        assert actual == expected, (name, expected, actual, summary)
        if expected == 0 and new is not None:
            assert "15 exact reviewed warnings remain visible" in summary
            assert summary.count("  REVIEWED WARNING ") == 15
        cases.append(name)

    with patch.object(gate, "WPCS001_SHA256", hashlib.sha256(approved_bytes).hexdigest()):
        check("absent before feature", plain, plain, 0, new=None)
        check("exact initial exception", plain, reviewed, 0)
        check("exact after baseline adoption", reviewed, reviewed, 0, old=approved_bytes)
        check("new SQL despite unchanged report", plain, reviewed, 2, new=approved_bytes + b"SELECT 1;\n")
        check("baseline cannot launder changed bytes", reviewed, reviewed, 2, old=approved_bytes,
              new=approved_bytes.replace(b"fixture line 90", b"changed line 90"))
        check("unapproved baseline cannot authorize candidate", reviewed, reviewed, 2,
              old=approved_bytes + b"\n")
        check("retirement requires review", reviewed, plain, 2, old=approved_bytes, new=None)
        check("source absent despite report", plain, reviewed, 2, new=None)
        check("source exists but omitted from report", plain, plain, 2)
        check("source roots mandatory", plain, reviewed, 2, roots=False)
        check("roots mandatory after adoption", reviewed, reviewed, 2, old=approved_bytes, roots=False)
        for field, value in (("line", 29), ("column", 16), ("source", "Sniff.Other"),
                             ("severity", 4), ("fixable", True), ("line", True)):
            changed = copy.deepcopy(reviewed)
            changed["files"][target_key]["messages"][0][field] = value
            check("changed " + field, plain, changed, 2)
        changed = copy.deepcopy(reviewed)
        changed["files"][target_key]["messages"][0]["type"] = "ERROR"
        changed["totals"].update(errors=2, warnings=14)
        changed["files"][target_key].update(errors=1, warnings=14)
        check("error cannot be excepted", plain, changed, 2)
        changed = copy.deepcopy(reviewed)
        changed["files"][target_key]["messages"].append(copy.deepcopy(changed["files"][target_key]["messages"][0]))
        changed["files"][target_key]["warnings"] += 1
        changed["totals"]["warnings"] += 1
        check("duplicate approved warning", plain, changed, 2)
        changed = copy.deepcopy(reviewed)
        changed["files"][target_key]["messages"].pop()
        changed["files"][target_key]["warnings"] -= 1
        changed["totals"]["warnings"] -= 1
        check("missing approved warning", plain, changed, 2)
        changed = copy.deepcopy(reviewed)
        changed["files"]["/alias/" + target.as_posix()] = copy.deepcopy(changed["files"][target_key])
        changed["totals"]["warnings"] += 15
        check("duplicate report path", plain, changed, 2)
        changed = copy.deepcopy(reviewed)
        changed["files"][PREFIX + "includes/Auth.php"]["messages"].append(
            {"type": "WARNING", "source": gate.WPCS001_DIRECT, "line": 1, "column": 1})
        changed["files"][PREFIX + "includes/Auth.php"]["warnings"] += 1
        changed["totals"]["warnings"] += 1
        check("same sniff in another file remains blocked", plain, changed, 1)
        changed = copy.deepcopy(reviewed)
        changed["files"][PREFIX + "includes/Auth.php"]["messages"][0]["source"] = "Sniff.New"
        check("other new quality error remains blocked", plain, changed, 1)
        check("new suppression remains blocked", plain, reviewed, 1,
              setup=lambda: (new_root / ordinary).write_text("<?php\n// phpcs:disable\n", encoding="utf-8"))
        # Path symlinks are not portable on Windows; Linux CI must exercise this.
        if sys.platform != "win32":
            def link_target():
                path = new_root / target
                copy_path = root / "copy.php"
                copy_path.write_bytes(approved_bytes)
                path.unlink()
                path.symlink_to(copy_path)
            check("symlink cannot substitute approved source", plain, reviewed, 2, setup=link_target)
    print(f"WPCS-001 contract PASS ({len(cases)} positive and negative cases)")
