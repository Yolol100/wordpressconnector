#!/usr/bin/env python3
"""Synthetic data only; test evaluator, not delivery or real-site monitoring."""
import copy
import importlib.util
import json
import os
from pathlib import Path
import stat
import subprocess
import sys
import tempfile
import unittest
from unittest.mock import patch

SCRIPT = Path(__file__).resolve().parents[1] / "scripts/evaluate-fleet-health.py"
SPEC = importlib.util.spec_from_file_location("fleet_health",SCRIPT)
health = importlib.util.module_from_spec(SPEC)
SPEC.loader.exec_module(health)
NOW=1796180000

def fixture():
    return {"schema_version":1,"as_of":NOW,"sites":[{
        "site_ref":"site-001","owner_ref":"owner-001","authorized":True,"read_verified":True,
        "observed_at":NOW-60,"health":"healthy","requests":{"total":100,"failed":0,"window_seconds":300},
        "installed_version":"1.20.19","published_version":"1.20.19","offered_version":None,
        "oauth_required":True,"oauth_expires_at":NOW+172800,
        "backup":{"completed_at":NOW-3600,"offsite":True,"files_and_database":True,"restore_verified_at":NOW-86400}
    }]}

def previous(report):
    return {"as_of":report["as_of"],"sites":[{k:row[k] for k in ("site_ref","owner_ref","observed_at","checks")} for row in report["sites"]]}

class FleetHealthTests(unittest.TestCase):
    def setUp(self):
        self.data=fixture()
        self.site=self.data["sites"][0]

    def report(self):
        return health.evaluate(self.data)

    def state(self,key):
        return self.report()["sites"][0]["checks"][key]

    def test_healthy_does_not_authorize_release_or_claim_delivery(self):
        result=self.report()
        self.assertEqual(result["summary"],{"ok":1,"unknown":0,"warning":0,"critical":0})
        self.assertEqual(result["transitions"],[])
        for flag in ("execution_enabled","alert_delivery_verified","release_authorized"):
            self.assertFalse(result[flag])
        self.assertTrue(result["observations_self_reported"])

    def test_unauthorized_or_stale_never_recovers(self):
        self.site["health"]="unreachable"
        old=self.report()
        self.data["previous"]=previous(old)
        self.data["as_of"]+=1
        self.site["health"]="healthy"
        for key in ("authorized","read_verified"):
            self.site[key]=False
            result=self.report()
            self.assertEqual(result["sites"][0]["overall"],"critical")
            self.assertEqual(result["sites"][0]["checks"]["health"],"critical")
            self.assertFalse(any(x["event"]=="recovered" for x in result["transitions"]))
            self.site[key]=True
        # Age the same observation, rather than fabricating an older sample.
        self.data["as_of"]=NOW+901
        self.assertEqual(self.state("freshness"),"critical")
        self.site["observed_at"]=NOW-901
        with self.assertRaises(health.EvidenceError):
            self.report()

    def test_rate_threshold_and_insufficient_sample(self):
        for total,failed,window,expected in ((100,5,300,"warning"),(100,10,300,"critical"),(100,4,300,"ok"),(19,19,300,"unknown"),(100,20,59,"unknown")):
            self.site["requests"]={"total":total,"failed":failed,"window_seconds":window}
            self.assertEqual(self.state("failure_rate"),expected)

    def test_versions_missing_stale_and_different_offer(self):
        for version,offer,expected in ((None,None,"unknown"),("1.20.18",None,"warning"),("1.20.20",None,"warning"),("1.20.19","1.20.20","warning"),("1.20.19","1.20.19","ok")):
            self.site["installed_version"]=version
            self.site["offered_version"]=offer
            self.assertEqual(self.state("version"),expected)

    def test_credential_expiration_and_scope(self):
        for expires,expected in ((None,"unknown"),(NOW,"critical"),(NOW+86400,"warning"),(NOW+86401,"ok")):
            self.site["oauth_expires_at"]=expires
            self.assertEqual(self.state("oauth"),expected)
        self.site["oauth_required"]=False
        self.site["oauth_expires_at"]=None
        self.assertEqual(self.state("oauth"),"not_applicable")

    def test_backup_missing_incomplete_or_old(self):
        b=self.site["backup"]
        b["completed_at"]=NOW-86401
        self.assertEqual(self.state("backup"),"critical")
        b["completed_at"]=NOW-3600
        b["restore_verified_at"]=NOW-31*86400
        self.assertEqual(self.state("restore"),"critical")
        b["restore_verified_at"]=None
        self.assertEqual(self.state("restore"),"unknown")
        b["offsite"]=False
        self.assertEqual(self.state("backup"),"critical")
        self.assertEqual(self.state("restore"),"critical")
        self.site["backup"]=None
        self.assertEqual(self.state("backup"),"unknown")

    def test_incident_open_escalation_and_recovery(self):
        self.site["health"]="degraded"
        old=self.report()
        self.assertIn({"site_ref":"site-001","owner_ref":"owner-001","check":"health","event":"opened","state":"warning"},old["transitions"])
        self.data["previous"]=previous(old)
        self.data["as_of"]+=1
        self.site["health"]="unreachable"
        escalated=self.report()
        self.assertEqual(escalated["transitions"][0]["event"],"escalated")
        self.data["previous"]=previous(escalated)
        self.data["as_of"]+=1
        self.site["health"]="healthy"
        self.assertEqual(self.report()["transitions"][0]["event"],"recovery_unverified")
        self.site["observed_at"]+=1
        self.assertEqual(self.report()["transitions"][0]["event"],"recovered")

    def test_scope_change_not_recovery(self):
        self.site["oauth_expires_at"]=NOW
        old=self.report()
        self.data["previous"]=previous(old)
        self.data["as_of"]+=1
        self.site["oauth_required"]=False
        self.site["oauth_expires_at"]=None
        report=self.report()
        self.assertEqual(report["transitions"][0]["event"],"scope_changed_reconcile")
        self.assertEqual(report["sites"][0]["checks"]["oauth"],"critical")
        self.data["previous"]=previous(report)
        self.data["as_of"]+=1
        self.site["observed_at"]+=1
        repeat=self.report()
        self.assertEqual(repeat["sites"][0]["checks"]["oauth"],"critical")
        self.assertEqual(repeat["transitions"][0]["event"],"scope_changed_reconcile")

    def test_unknown_cannot_erase_incident_even_when_newer(self):
        self.site["health"]="unreachable"
        self.data["previous"]=previous(self.report())
        self.data["as_of"]+=1
        self.site["observed_at"]+=1
        self.site["health"]=None
        self.assertEqual(self.state("health"),"critical")
        self.assertIn("recovery_unverified",[x["event"] for x in self.report()["transitions"]])
        self.site["health"]="healthy"
        self.assertEqual(self.state("health"),"ok")

    def test_same_observation_cannot_lower_critical_to_warning(self):
        self.site["health"]="unreachable"
        self.data["previous"]=previous(self.report())
        self.data["as_of"]+=1
        self.site["health"]="degraded"
        self.assertEqual(self.state("health"),"critical")
        self.site["observed_at"]+=1
        self.assertEqual(self.state("health"),"warning")

    def test_entire_inventory_missing_stays_critical(self):
        self.data["previous"]=previous(self.report())
        self.data["as_of"]+=1
        self.data["sites"]=[]
        report=self.report()
        self.assertEqual(report["summary"]["critical"],1)
        self.assertFalse(report["sites"][0]["observation_present"])
        self.data["previous"]=previous(report)
        self.data["as_of"]+=1
        self.assertEqual(self.report()["summary"]["critical"],1)
        del self.data["previous"]
        with self.assertRaises(health.EvidenceError):
            self.report()

    @unittest.skipUnless(os.name=="posix","POSIX private hardlink test")
    def test_private_input_hardlink_rejected(self):
        with tempfile.TemporaryDirectory() as directory:
            p=Path(directory)/"input.json"
            p.write_text(json.dumps(self.data),encoding="utf-8")
            p.chmod(0o600)
            os.link(p,Path(directory)/"alias.json")
            with self.assertRaises(health.EvidenceError):
                health.read_private(p)

    @unittest.skipUnless(os.name=="posix","POSIX private input race tests")
    def test_private_input_rejects_replacement_before_open(self):
        with tempfile.TemporaryDirectory() as directory:
            p=Path(directory)/"input.json"
            replacement=Path(directory)/"replacement.json"
            p.write_text(json.dumps(self.data),encoding="utf-8")
            replacement.write_text(json.dumps(self.data),encoding="utf-8")
            p.chmod(0o600)
            replacement.chmod(0o600)
            real_open=os.open
            def swap_before_open(path, flags):
                replacement.replace(p)
                return real_open(path,flags)
            with patch.object(health.os,"open",side_effect=swap_before_open):
                with self.assertRaisesRegex(health.EvidenceError,"identity changed"):
                    health.read_private(p)

    @unittest.skipUnless(os.name=="posix","POSIX private input race tests")
    def test_private_input_rejects_changes_during_read(self):
        # Real temporary file operations, deterministically scheduled after
        # the initial descriptor stat. All data is invented.
        for change in ("content","mode","replace","hardlink","unlink"):
            with self.subTest(change=change), tempfile.TemporaryDirectory() as directory:
                p=Path(directory)/"input.json"
                replacement=Path(directory)/"replacement.json"
                raw=json.dumps(self.data)
                p.write_text(raw,encoding="utf-8")
                replacement.write_text(raw,encoding="utf-8")
                p.chmod(0o600)
                replacement.chmod(0o600)
                real_fstat=os.fstat
                calls=0
                def mutate_once(fd):
                    nonlocal calls
                    info=real_fstat(fd)
                    calls+=1
                    if calls==1:
                        if change=="content":
                            changed=raw.replace("site-001","site-002",1)
                            self.assertNotEqual(changed,raw)
                            self.assertEqual(len(changed),len(raw))
                            p.write_text(changed,encoding="utf-8")
                            os.utime(p,ns=(info.st_atime_ns,info.st_mtime_ns+1000000000))
                        elif change=="mode":
                            p.chmod(0o644)
                        elif change=="replace":
                            replacement.replace(p)
                        elif change=="hardlink":
                            os.link(p,Path(directory)/"alias.json")
                        else:
                            p.unlink()
                    return info
                with patch.object(health.os,"fstat",side_effect=mutate_once):
                    with self.assertRaisesRegex(health.EvidenceError,"changed during read"):
                        health.read_private(p)

    def test_private_input_size_limit_and_stable_file(self):
        with tempfile.TemporaryDirectory() as directory:
            p=Path(directory)/"input.json"
            p.write_bytes(b" "* (health.MAX_BYTES+1))
            p.chmod(0o600)
            with self.assertRaisesRegex(health.EvidenceError,"byte limit"):
                health.read_private(p)
            p.write_text(json.dumps(self.data),encoding="utf-8")
            self.assertEqual(health.read_private(p),self.data)

    def test_missing_site_requires_reconciliation(self):
        old=self.report()
        self.data["previous"]=previous(old)
        self.data["as_of"]+=1
        self.site["site_ref"]="site-002"
        report=self.report()
        self.assertEqual(report["transitions"][0]["event"],"missing_reconcile")
        self.assertEqual(report["summary"]["critical"],1)
        self.assertFalse(report["sites"][0]["observation_present"])
        self.data["previous"]=previous(report)
        self.data["as_of"]+=1
        repeat=self.report()
        self.assertEqual(repeat["summary"]["critical"],1)
        self.assertEqual(repeat["transitions"][0]["event"],"missing_reconcile")
        self.data["sites"][0]["site_ref"]="site-001"
        self.data["sites"][0]["observed_at"]=NOW-61
        with self.assertRaises(health.EvidenceError):
            self.report()

    def test_bad_evidence_fails_closed(self):
        cases=[("authorized",1),("observed_at",NOW+1),("site_ref","https://example.test"),("health",True),("installed_version","nightly"),("oauth_required",False),("requests",{"total":1,"failed":2,"window_seconds":300}),("backup",{"completed_at":NOW,"offsite":True,"files_and_database":True,"restore_verified_at":None}),("unexpected","private")]
        for key,value in cases:
            data=fixture()
            data["sites"][0][key]=value
            with self.subTest(key=key),self.assertRaises(health.EvidenceError):
                health.evaluate(data)
        self.data["sites"].append(copy.deepcopy(self.site))
        with self.assertRaises(health.EvidenceError):
            self.report()

    def test_previous_identity_and_time_guard(self):
        old=self.report()
        self.data["previous"]=previous(old)
        with self.assertRaises(health.EvidenceError):
            self.report()
        self.data["as_of"]+=1
        self.site["owner_ref"]="different-owner"
        with self.assertRaises(health.EvidenceError):
            self.report()

    def test_private_cli_rejects_duplicate_fields_and_overwrite(self):
        with tempfile.TemporaryDirectory() as directory:
            p=Path(directory)/"input.json"
            out=Path(directory)/"output.json"
            p.write_text(json.dumps(self.data),encoding="utf-8")
            p.chmod(0o600)
            cmd=[sys.executable,"-I","-B",str(SCRIPT),"--input",str(p),"--output",str(out)]
            def run():
                return subprocess.run(cmd,capture_output=True,text=True,check=False)
            result=run()
            self.assertEqual(result.returncode,0,result.stderr)
            self.assertNotIn("site-001",result.stdout)
            self.assertNotIn("owner-001",result.stdout)
            if os.name=="posix":
                self.assertEqual(stat.S_IMODE(out.stat().st_mode),0o600)
            original=out.read_bytes()
            self.assertNotEqual(run().returncode,0)
            self.assertEqual(out.read_bytes(),original)
            out.unlink()
            p.write_text('{"schema_version":1,"schema_version":1}',encoding="utf-8")
            self.assertNotEqual(run().returncode,0)
            self.assertFalse(out.exists())
            if os.name=="posix":
                p.write_text(json.dumps(self.data),encoding="utf-8")
                p.chmod(0o644)
                self.assertNotEqual(run().returncode,0)
                self.assertFalse(out.exists())

if __name__=="__main__":
    unittest.main(verbosity=2)
