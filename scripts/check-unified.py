#!/usr/bin/env python3
"""Run offline source and controlled-runtime checks; not WordPress acceptance."""
from pathlib import Path
import subprocess

root = Path(__file__).resolve().parents[1]
subprocess.run(["php", "-r", "if (PHP_VERSION_ID < 80000) exit(1);"], check=True)
files = sorted(p for p in root.rglob("*.php") if ".git" not in p.relative_to(root).parts)
assert files, "PHP files missing"
for path in files:
    subprocess.run(["php", "-l", str(path)], check=True, stdout=subprocess.DEVNULL)
print(f"PHP_LINT_PASS {len(files)} files", flush=True)
tests = sorted((root / "tests").glob("webactueel-*.php"))
assert tests, "No tests found"
for test in tests:
    if test.name == "webactueel-registry-contract.php":
        for profile in ["core", "all"]:
            subprocess.run(["php", str(test), profile], check=True)
    elif test.name == "webactueel-cache-provider-contract.php":
        for profile in ["wp-rocket", "litespeed"]:
            subprocess.run(["php", str(test), profile], check=True)
    else:
        subprocess.run(["php", str(test)], check=True)
print("CONTROLLED_RUNTIME_PASS; real WordPress, OAuth, providers and live site are NOT_RUN")
