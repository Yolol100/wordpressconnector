#!/usr/bin/env python3
"""Evaluate bounded private observations; no network, writes to WordPress, or alert delivery."""
import argparse
import json
import os
import re
import stat
import sys
from pathlib import Path

CHECKS = ("authorization", "freshness", "health", "failure_rate", "version", "oauth", "backup", "restore")
STATES = ("ok", "not_applicable", "unknown", "warning", "critical")
RANK = {"ok": 0, "not_applicable": 0, "unknown": 1, "warning": 2, "critical": 3}
REF = re.compile(r"[A-Za-z0-9][A-Za-z0-9_-]{0,63}\Z")
VERSION = re.compile(r"(?:0|[1-9][0-9]{0,7})(?:\.(?:0|[1-9][0-9]{0,7})){2}\Z")
MAX_BYTES = 2 * 1024 * 1024


class EvidenceError(ValueError):
    pass


def object_keys(value, keys, optional=()):
    if not isinstance(value, dict) or set(keys) - value.keys() or value.keys() - (set(keys) | set(optional)):
        raise EvidenceError("Invalid evidence object.")
    return value


def boolean(value):
    if type(value) is not bool:
        raise EvidenceError("Expected boolean evidence.")
    return value


def number(value, lower=0, upper=2**53-1):
    if type(value) is not int or not lower <= value <= upper:
        raise EvidenceError("Invalid integer evidence.")
    return value


def reference(value):
    if not isinstance(value, str) or not REF.fullmatch(value):
        raise EvidenceError("Invalid opaque reference.")
    return value


def version(value):
    if value is None:
        return None
    if not isinstance(value, str) or not VERSION.fullmatch(value):
        raise EvidenceError("Invalid stable version.")
    return tuple(map(int, value.split(".")))


def timestamp(value, ceiling):
    if value is None:
        return None
    return number(value, 1, ceiling)


def observations(site, as_of):
    object_keys(site, ("site_ref", "owner_ref", "authorized", "read_verified", "observed_at",
                        "health", "requests", "installed_version", "published_version",
                        "offered_version", "oauth_required", "oauth_expires_at", "backup"))
    reference(site["site_ref"])
    reference(site["owner_ref"])
    authorized, verified = boolean(site["authorized"]), boolean(site["read_verified"])
    observed = timestamp(site["observed_at"], as_of)
    health = site["health"]
    if health is not None and health not in ("healthy", "degraded", "unreachable"):
        raise EvidenceError("Invalid health observation.")
    sample = site["requests"]
    if sample is not None:
        object_keys(sample, ("total", "failed", "window_seconds"))
        total = number(sample["total"], 0, 10000000)
        failed = number(sample["failed"], 0, total)
        window = number(sample["window_seconds"], 1, 900)
    installed, published, offered = (version(site[x]) for x in ("installed_version", "published_version", "offered_version"))
    oauth_required = boolean(site["oauth_required"])
    expires = timestamp(site["oauth_expires_at"], 2**53-1)
    if not oauth_required and expires is not None:
        raise EvidenceError("Contradictory OAuth evidence.")
    backup = site["backup"]
    if backup is not None:
        object_keys(backup, ("completed_at", "offsite", "files_and_database", "restore_verified_at"))
        completed = timestamp(backup["completed_at"], observed or as_of)
        restored = timestamp(backup["restore_verified_at"], observed or as_of)
        offsite = boolean(backup["offsite"])
        full = boolean(backup["files_and_database"])
    states = dict.fromkeys(CHECKS, "unknown")
    states["authorization"] = "ok" if authorized and verified else "critical"
    states["freshness"] = "ok" if observed is not None and as_of - observed <= 900 else "critical"
    # Missing authorization or stale evidence cannot clear an old incident.
    if states["authorization"] != "ok" or states["freshness"] != "ok":
        return states
    states["health"] = {"healthy":"ok", "degraded":"warning", "unreachable":"critical"}.get(health, "unknown")
    if sample is not None and total >= 20 and window >= 60:
        # Exact integer comparison; no float rounding near policy thresholds.
        states["failure_rate"] = "critical" if failed * 100 >= 10 * total else "warning" if failed * 100 >= 5 * total else "ok"
    if installed is not None and published is not None:
        if offered is not None and offered != published:
            states["version"] = "warning"
        elif installed < published:
            states["version"] = "warning"
        elif installed > published:
            states["version"] = "warning"
        else:
            states["version"] = "ok"
    if not oauth_required:
        states["oauth"] = "not_applicable"
    elif expires is not None:
        states["oauth"] = "critical" if expires <= as_of else "warning" if expires - as_of <= 86400 else "ok"
    if backup is not None:
        if not offsite or not full:
            states["backup"] = "critical"
        elif completed is not None:
            states["backup"] = "ok" if as_of - completed <= 86400 else "critical"
        if restored is not None and offsite and full:
            states["restore"] = "ok" if as_of - restored <= 30*86400 else "critical"
        elif not offsite or not full:
            states["restore"] = "critical"
    return states


def evaluate(data):
    object_keys(data, ("schema_version", "as_of", "sites"), ("previous",))
    if type(data["schema_version"]) is not int or data["schema_version"] != 1:
        raise EvidenceError("Unsupported schema version.")
    as_of = number(data["as_of"], 1)
    sites = data["sites"]
    if not isinstance(sites, list) or len(sites) > 500:
        raise EvidenceError("Require at most 500 observations.")
    previous = data.get("previous")
    prior = {}
    if previous is not None:
        object_keys(previous, ("as_of", "sites"))
        number(previous["as_of"], 1, as_of-1)
        if not isinstance(previous["sites"], list) or len(previous["sites"]) > 500:
            raise EvidenceError("Invalid previous report.")
        for row in previous["sites"]:
            object_keys(row, ("site_ref", "owner_ref", "observed_at", "checks"))
            ref = reference(row["site_ref"])
            owner = reference(row["owner_ref"])
            if ref in prior:
                raise EvidenceError("Duplicate prior reference.")
            checks = object_keys(row["checks"], CHECKS)
            if any(not isinstance(state, str) or state not in STATES for state in checks.values()):
                raise EvidenceError("Invalid previous check state.")
            prior[ref] = (owner, timestamp(row["observed_at"], previous["as_of"]), checks)
    if not sites and not prior:
        raise EvidenceError("Require observations or a prior inventory.")
    rows, transitions, seen = [], [], set()
    for site in sites:
        states = observations(site, as_of)
        ref, owner = site["site_ref"], site["owner_ref"]
        if ref in seen:
            raise EvidenceError("Duplicate site reference.")
        seen.add(ref)
        old = prior.get(ref)
        if old is not None and old[0] != owner:
            raise EvidenceError("Incident owner identity changed; reconcile first.")
        observed = site["observed_at"]
        if old is not None and observed is not None and old[1] is not None and observed < old[1]:
            raise EvidenceError("Observation precedes prior verified report.")
        old_checks = old[2] if old else {}
        new_observation = observed is not None and (old is None or old[1] is None or observed > old[1])
        for check in CHECKS:
            # An old snapshot cannot prove recovery, even when re-evaluated
            # within the freshness window or after a prior missing report.
            before = old_checks.get(check)
            if before in ("unknown", "warning", "critical"):
                candidate = states[check]
                if candidate == "not_applicable":
                    states[check] = before
                    transitions.append({"site_ref":ref,"owner_ref":owner,"check":check,
                                        "event":"scope_changed_reconcile","state":before})
                    continue
                if RANK[candidate] < RANK[before] and (
                    candidate == "unknown" or not new_observation
                    or states["authorization"] != "ok" or states["freshness"] != "ok"
                ):
                    states[check] = before
                    transitions.append({"site_ref":ref,"owner_ref":owner,"check":check,
                                        "event":"recovery_unverified","state":before})
                    continue
            state, before = states[check], old_checks.get(check)
            event = None
            if state in ("unknown", "warning", "critical"):
                if before is None or before in ("ok", "not_applicable"):
                    event = "opened"
                elif RANK[state] > RANK[before]:
                    event = "escalated"
                elif state != before:
                    event = "changed"
            elif before in ("unknown", "warning", "critical") and state == "ok":
                event = "recovered"
            if event:
                transitions.append({"site_ref": ref, "owner_ref": owner, "check": check, "event": event, "state": state})
        overall = max(states.values(), key=lambda s:RANK[s])
        if RANK[overall] == 0:
            overall = "ok"
        rows.append({"site_ref":ref, "owner_ref":owner, "observed_at":observed if observed is not None else (old[1] if old else None), "observation_present":True, "checks":states, "overall":overall})
    # An omitted site must not silently disappear from the incident queue.
    for ref, (owner, observed, old_checks) in prior.items():
        if ref not in seen:
            # Keep omitted sites in every subsequent report, not only in a
            # one-time transition. Never erase unresolved incidents by omission.
            missing = {check: old_checks[check] if old_checks[check] in ("warning", "critical") else "unknown" for check in CHECKS}
            missing["freshness"] = "critical"
            rows.append({"site_ref":ref,"owner_ref":owner,"observed_at":observed,"observation_present":False,
                         "checks":missing,"overall":"critical"})
            transitions.append({"site_ref":ref,"owner_ref":owner,"check":"observation","event":"missing_reconcile","state":"critical"})
    if len(rows) > 500:
        raise EvidenceError("Combined incident inventory exceeds bound.")
    rows.sort(key=lambda row:row["site_ref"])
    transitions.sort(key=lambda row:(row["site_ref"],row["check"]))
    summary = {state:sum(row["overall"] == state for row in rows) for state in ("ok","unknown","warning","critical")}
    return {"schema_version":1,"as_of":as_of,"observations_self_reported":True,
            "execution_enabled":False,"alert_delivery_verified":False,"release_authorized":False,
            "summary":summary,"sites":rows,"transitions":transitions}


def unique_keys(pairs):
    result = {}
    for key, value in pairs:
        if key in result:
            raise EvidenceError("Duplicate JSON field.")
        result[key] = value
    return result


def input_stamp(info):
    return (info.st_dev, info.st_ino, info.st_mode, info.st_nlink,
            info.st_size, info.st_mtime_ns, info.st_ctime_ns)


def read_private(path):
    # Keep the same bounded file-identity contract as plan-fleet-release.py.
    # This still requires a trusted private parent directory and, on Windows,
    # independently verified ACLs.
    before = path.lstat()
    if not stat.S_ISREG(before.st_mode) or before.st_nlink != 1:
        raise EvidenceError("Require regular private input file with one link.")
    fd = os.open(path, os.O_RDONLY | getattr(os, "O_NOFOLLOW", 0) |
                 getattr(os, "O_NONBLOCK", 0) | getattr(os, "O_BINARY", 0))
    with os.fdopen(fd, "rb") as handle:
        info = os.fstat(handle.fileno())
        if (not stat.S_ISREG(info.st_mode) or info.st_nlink != 1
                or input_stamp(info) != input_stamp(before)):
            raise EvidenceError("Private input file identity changed or is invalid.")
        if os.name == "posix" and info.st_mode & 0o077:
            raise EvidenceError("Private input must not be group/world accessible.")
        if info.st_size > MAX_BYTES:
            raise EvidenceError("Evidence exceeds byte limit.")
        content = handle.read(MAX_BYTES + 1)
        try:
            after = path.lstat()
        except OSError:
            raise EvidenceError("Private input changed during read.") from None
        if (input_stamp(os.fstat(handle.fileno())) != input_stamp(info)
                or input_stamp(after) != input_stamp(info)):
            raise EvidenceError("Private input changed during read.")
    if len(content) > MAX_BYTES:
        raise EvidenceError("Evidence exceeds byte limit.")
    if len(content) != info.st_size:
        raise EvidenceError("Private input length changed during read.")
    return json.loads(content.decode("utf-8"), object_pairs_hook=unique_keys,
                      parse_constant=lambda _value: (_ for _ in ()).throw(EvidenceError("Non-finite JSON value.")))


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--input", type=Path, required=True)
    parser.add_argument("--output", type=Path, required=True)
    args = parser.parse_args()
    result = evaluate(read_private(args.input))
    if args.input.resolve() == args.output.resolve():
        raise EvidenceError("Input and output must differ.")
    # Never overwrite existing evidence; operator owns the private directory.
    content = json.dumps(result, indent=2, sort_keys=True) + "\n"
    fd = os.open(args.output, os.O_WRONLY|os.O_CREAT|os.O_EXCL, 0o600)
    with os.fdopen(fd,"w",encoding="utf-8") as handle:
        handle.write(content)
    print("Private health evaluation: " + ", ".join(f"{key}={value}" for key,value in result["summary"].items()))
    return 0


if __name__ == "__main__":
    try:
        sys.exit(main())
    except (EvidenceError, ValueError, OSError, UnicodeError, RecursionError, TypeError) as error:
        # Do not log paths, refs, evidence payloads or secrets.
        print("Health evidence rejected: " + type(error).__name__, file=sys.stderr)
        sys.exit(1)
