# Private fleet health evidence evaluator

This is an offline, deterministic decision/reporting helper for already authorized private observations. It does not collect observations, authenticate a site, send alerts, schedule jobs, deploy anything or authorize a release. Do not put real customer observations/reports in public GitHub. All CI tests use invented data.

Run only in a private workspace with a new output file:
```sh
python3 -I -B scripts/evaluate-fleet-health.py --input /private/observations.json --output /private/health.json
```

Input schema v1: top-level `schema_version: 1`, `as_of` UTC Unix seconds, and 1–500 unique `sites`. Each site supplies opaque `site_ref`, `owner_ref`, boolean `authorized`, `read_verified`, UTC `observed_at` or null, `health` (healthy/degraded/unreachable/null), `requests` (total, failed, window_seconds or null), stable three-part `installed_version`, `published_version`, `offered_version` (each nullable), boolean `oauth_required`, nullable `oauth_expires_at`, and `backup` (completed_at, offsite, files_and_database, restore_verified_at or null). All times are integer Unix seconds. Unknowns must be null rather than fabricated. An optional `previous` object contains an earlier as_of and sites with only site_ref, owner_ref, checks from a previously reviewed private report. No real URLs, tokens, cookies, error bodies, or backup data.

Initial conservative defaults: 15-minute observation maximum age; failure rate warning at 5%, critical at 10%, at least 20 requests and one minute of measurement within a 15-minute window; warn on any installed/published/offer mismatch; OAuth expires within 24 hours warning, expired critical; full independently verified offsite files+DB backup within 24 hours, restore proof within 30 days. These are policy proposals, not measured SLAs. Unknown and unauthorized evidence is never healthy. Incident opening/escalation/change/recovery is computed from fresh validated input, but recovery remains a report transition rather than proof of successful notification. Missing sites and changed scope require manual reconciliation. The output has no execution permission or live alert-delivery proof. The operator must independently verify provenance, site identity, incident owner, backup completeness, restore success and delivery/recovery in the private control plane.

The input must be a regular private file (0600 on POSIX); output is created exclusively, never overwritten, with mode 0600. CLI logs aggregate counts only. Do not assume filesystem ACLs on Windows from POSIX mode. Real monitoring, scheduler, delivery and incident recovery remain separate acceptance checks.
