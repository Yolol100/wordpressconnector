# Staging-only expired canary successor (candidate)

An expired, provably never-dispatched v1 job is preserved unchanged.
No existing file, general write grant, binding, production policy or original
consent is reset. A companion table permits at most one successor for that
origin and binding. Database triggers protect the original history and prevent deletion of a successor record.

The existing wordpress_file_canary_queued tool accepts an optional
retry_of_job_id instead of job_id, only under the existing exact staging
site scope and the default-off OUTBOUND_FILE_CANARY_SUCCESSOR_ENABLED=1
gate. The returned new ID must be entered by the actual WordPress
administrator in the separate file-test form showing the exact existing
disposable path. Expired prior local consent must be separately revoked
after readback establishes that no dispatch occurred. Old v1 consent or
polls cannot select a v2 successor. Signed v2 poll frames include the new ID
and fresh owner approval timestamp; the server checks that approval was
created after or at the new job creation time. The existing native Runner,
permissions, local atomic claim and verified TXT roundtrip are retained.

Deployment preparation (not authorization): apply the additive
schema-outbound-file-canary-successor.sql to an isolated copy first,
compare all original rows, check the exact deployment and rollback plan.
The live migration and staged WordPress update require separate approval.
Keep the gate off until both sides are verified. No retry after dispatched
or unknown outcome; a lost response must be reconciled, not replayed.
Turning off the successor gate stops new enqueue/dispatch while keeping
existing status and signed late receipts accessible under the base scope.
Never drop the successor table or original history during rollback. Revert
to the old transport only after outstanding outcomes are reconciled.

No actual site write, deployment, production migration or widened grant is
performed by these candidate changes.

## Candidate 1.20.32 verification

A completed original canary is never eligible for this recovery path. In
particular, a successful live v1 TXT receipt is a proof of the existing
transport, not of a v2 successor. Keep the v2 gate off if the selected
site has no eligible predecessor. The existing public release is unchanged.
