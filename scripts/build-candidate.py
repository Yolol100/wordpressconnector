#!/usr/bin/env python3
"""Build an exact, deterministic development ZIP from a committed Git tree.

No network, worktree files, credentials, tests or deployment actions.
Outputs a ZIP and its independently verifiable JSON manifest in a NEW directory.
"""
import argparse
import hashlib
import json
import re
import stat
import subprocess
from pathlib import Path, PurePosixPath
from zipfile import ZipFile, ZipInfo, ZIP_STORED

ROOT = Path(__file__).resolve().parents[1]
SLUG = "webactueel-mcp"
ROOT_FILES = {"cowboy-mcp.php", "LICENSE", "readme.txt", "NOTICE.md", "changelog.txt"}
RUNTIME_DIRS = {"admin", "includes", "languages"}
EXTENSIONS = {".php", ".css", ".js", ".png", ".mo", ".po", ".pot"}
MAX_FILE = 16 * 1024 * 1024
MAX_TOTAL = 64 * 1024 * 1024

def git(*args):
    return subprocess.check_output(["git", "-C", str(ROOT), *args])

def sha256(data):
    return hashlib.sha256(data).hexdigest()

def build(ref, out):
    if not re.fullmatch(r"[0-9a-f]{40}", ref):
        raise ValueError("An exact full commit SHA is required")
    if git("rev-parse", "--verify", ref + "^{commit}").decode().strip() != ref:
        raise ValueError("Commit mismatch")
    files = {}
    total = 0
    for entry in git("ls-tree", "-r", "-z", ref).split(b"\0"):
        if not entry:
            continue
        meta, raw = entry.split(b"\t", 1)
        mode, kind, oid = meta.decode("ascii").split()
        name = raw.decode("utf-8", errors="strict")
        p = PurePosixPath(name)
        if p.is_absolute() or ".." in p.parts or "\\" in name or str(p) != name:
            raise ValueError("Unsafe source path")
        if name not in ROOT_FILES and p.parts[0] not in RUNTIME_DIRS:
            continue
        if (mode != "100644" or kind != "blob"
                or any(part.startswith(".") for part in p.parts)
                or (name not in ROOT_FILES and p.suffix not in EXTENSIONS)
                or not re.fullmatch(r"[A-Za-z0-9_./-]+", name)):
            raise ValueError("Unexpected runtime file: " + name)
        if name.casefold() in {n.casefold() for n in files}:
            raise ValueError("Case-fold collision")
        size = int(git("cat-file", "-s", oid))
        total += size
        if size > MAX_FILE or total > MAX_TOTAL:
            raise ValueError("Package size limit exceeded")
        data = git("cat-file", "blob", oid)
        if len(data) != size:
            raise ValueError("Blob size mismatch")
        files[name] = data
    if not ROOT_FILES.issubset(files) or not all(any(n.startswith(d + "/") for n in files) for d in RUNTIME_DIRS):
        raise ValueError("Required runtime/licence files missing")
    header = files["cowboy-mcp.php"].decode("utf-8")
    version = re.search(r"^\s*\*\s*Version:\s*([0-9]+\.[0-9]+\.[0-9]+-dev\.[0-9]+)\s*$", header, re.M)
    if not version or "define( 'COWBOY_MCP_VERSION', '" + version.group(1) + "' );" not in header:
        raise ValueError("Candidate version missing or inconsistent")
    if "Update URI:  https://github.com/Yolol100/wordpressconnector" not in header:
        raise ValueError("Fork Update URI missing")
    if ("Stable tag: " + version.group(1) + "\n").encode() not in files["readme.txt"]:
        raise ValueError("Readme version mismatch")
    out.mkdir(parents=False, exist_ok=False)
    archive = out / (SLUG + "-" + version.group(1) + "-" + ref[:12] + ".zip")
    with ZipFile(archive, "x", compression=ZIP_STORED, allowZip64=False) as z:
        for name, data in sorted(files.items()):
            entry = ZipInfo(SLUG + "/" + name, (1980, 1, 1, 0, 0, 0))
            entry.create_system = 3
            entry.external_attr = (stat.S_IFREG | 0o644) << 16
            entry.compress_type = ZIP_STORED
            z.writestr(entry, data)
    with ZipFile(archive) as z:
        if z.testzip() is not None or z.namelist() != [SLUG + "/" + n for n in sorted(files)]:
            raise ValueError("ZIP inventory or CRC failure")
        for name, data in files.items():
            member = z.getinfo(SLUG + "/" + name)
            if member.file_size != len(data) or z.read(member) != data:
                raise ValueError("ZIP byte verification failure")
    manifest = {
        "candidate_only": True, "source_commit": ref, "slug": SLUG,
        "version": version.group(1), "archive": archive.name,
        "sha256": sha256(archive.read_bytes()), "archive_bytes": archive.stat().st_size,
        "files": [{"path": SLUG + "/" + name, "bytes": len(data), "sha256": sha256(data)}
                  for name, data in sorted(files.items())],
    }
    (out / "manifest.json").write_text(json.dumps(manifest, sort_keys=True, indent=2) + "\n", encoding="utf-8")
    print(json.dumps({k: v for k, v in manifest.items() if k != "files"} | {"file_count": len(files)}, sort_keys=True))
    return archive

if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--ref", required=True)
    parser.add_argument("--output-dir", type=Path, required=True)
    args = parser.parse_args()
    build(args.ref, args.output_dir)
