# One owner connection • 20261222-057

Draft against ddf771f04fd4fc70e1126b76b73b4c3cb11f2a24. No deployment or environment changes.
On 22 December 2026 the 13:15 +07 minimum proposal was superseded at 13:16. Andrew delegated the choice to Muse, who retained all four original controls.

## Baseline evidence (line numbers at the base commit)

Paths are relative to central-mcp unless marked WP (plugin/wordpressconnector/includes).
This is a source inventory. Deployed flags, grants and registry contents were not inspected.

| Component | Existing contract | Production gap |
| --- | --- | --- |
| Resource | cloudflare.config.ts 6–16, 67–74 selects webactueel-central-mcp or staging, issuer, MCP URL, Auth service and D1. Pilot or VPC overrides default registry. | Bind only the approved production registry. Verify its identity before any DDL. |
| Auth | auth/cloudflare.config.ts 5–12, 68–90 selects client and tenant. auth/src/worker.mjs 45–66, 113–116, 213 checks client, issuer, staging and configuration path. | Dedicated production enrollment identity and redirect validation must match the production service. |
| Trust | staging-config.mjs 18–40, 140–152 and ../plugin/wordpressconnector/central-service.json 1–11 define two issuers and resources. Only staging has a signing public key. The default origin is https://test.vroomrijscholen.nl. An exact canonical HTTPS production pin excludes staging and service hosts. | Pin a verified production key in the package and Workers. Never substitute a staging key or a key supplied by the connecting site. |
| Transport | outbound-pilot-config.mjs 14–23 requires isolated staging D1, secret store and signer. src/outbound-read-http.mjs 15–25 and src/outbound-read-protocol.mjs 9–15 bind endpoints, audience and tenant. | A production site on a staging Worker still uses staging. Provision a separate production transport and parameterize both ends, including auth and write handlers. |
| Enrollment | auth/src/outbound-first-browser.mjs 101–139, 226–249 uses owner sign-in, sites:read, PKCE and signed proof. src/outbound-first-approval.mjs 58–97 creates identity, verified site, read grant and binding. schema.sql 4–27, 48–60 and schema-outbound-read.sql 2–12, 40–49 require active matching identity, site and grant. | Keep owner sign-in when required. Enrollment alone cannot authorize writes. Retire the separate browser grant requirement (browser lines 143–188) only on the managed path. |
| Permissions | outbound-pilot-config.mjs 78–108 defaults CENTRAL_OUTBOUND_MANAGEMENT_{READ,WRITE,EXECUTION,EXECUTION_WRITE}_ENABLED to false. src/worker.mjs 135–175 advertises domain preview/apply/rollback. src/management-execution-policy.mjs 53–85 adds sensitive/system scopes. src/outbound-management-execution.mjs 30–42, 70–83, 109–136 checks mode, actor, site, expiry, preview, scope and confirmation. | Keep these internal gates and ChatGPT confirmation. A read-only OAuth session must negotiate the required app scopes. |
| Signed synchronization | WP Admin/class-outboundreadadmin.php 93–100, 171–205, 287–331, 430–511 checks session, prepares keypair, checks consent fingerprint and redirects. WP Security/class-outboundmanagementread.php 54–116 signs announce. src/outbound-management-read.mjs 138–187 verifies and can already mirror write permission on pinned production-site polls. | Require fresh explicit connect intent. Ordinary polls must never re-enable revoked managed writes. |
| Stop and queue | WP Admin/class-outboundreadadmin.php 263–281 pauses locally and revokes. src/outbound-management-read.mjs 157–164 clears the central write grant. schema-outbound-management-execution.sql 4–45, 53–116 records jobs, cancels queued work, labels dispatched work unknown and blocks overlapping writes. src/outbound-management-execution.mjs 118–122 retires expired dispatches. | Test disconnect during dispatch, across reconnect and expiry. Keep unknown writes blocked until verified reconciliation. Never retry automatically. |
| Recovery | WP Runtime/Runner.php 217–251, 451–514 saves returned rollback instructions after execution and compensates batch failure. Runtime/SnapshotStore.php 27–40 verifies persisted records. WP Adapters/trait-systemadapteractions.php 115–149, 248–270 protects ID 1 on deletion. | Pre-write recovery and health verification need adapter-specific support. ID 1 is insufficient for role safety. |
| Release | MANAGEMENT.md 82–88, 671–695 requires isolated registry, matched app and origin, read then write then execution migrations, native preview, OAuth, isolation, expiry and revoke proof. | Integrate the migration callback with the authorized deployment runner and verify both builds before release. |

## Implementation and acceptance

1. Display the exact site, action list, expiry and central write consent. Only the current administrator may POST the versioned nonce. A private site signing key stays local. The existing code exchange binds the public key to a verified owner. A signed connect message binds origin, binding, consent epoch, timestamp and actions. Return success only on the matching database RETURNING value and matching TLS response header. A local cron schedule is not evidence of write permission. A read-only fallback must remain visibly read-only.
2. Both Workers derive internal switches from CENTRAL_OUTBOUND_MANAGEMENT_PROFILE=owner-v1. Reject mixed legacy switches. Preserve the legacy route for existing installations until migration. A production descriptor needs mode production, team-webactueel, production issuer/resource and identical approved origin pins. No production transport is provisioned here. Test wrong tenant, client, site, stale epoch, duplicate request, forged signature and expired approval.
3. After verifying target D1 identity and base schema, the trusted release runner passes its D1 binding and release callback to rolloutManagement. Apply the three ordered SQL files via batch, compare stored tables, indexes and triggers, then allow release. No credentials in inputs from a website. Re-run against a disposable D1 clone and assert zero new grants. The callback is not yet wired to live CI.
4. Persist per-operation time, site, actor, action, state digests, outcome and recovery status without raw inputs, tokens or passwords. Verify failure and compensation records as well as success. Close gaps for non-batch routes and retention before release.
5. For each heavy adapter require an exact native restore plan persisted before mutation, stale-state guard, readback and uncached health probe. On regression restore once, verify state and health, otherwise retain unknown and prevent replay. The first slice covers custom_css.update. Other matched heavy operations fail closed. Complete the action inventory and test fatal errors with an independent recovery worker before production.
6. Reject deletion or role removal of the last administrator on the target blog regardless of ID. Test concurrent requests, multisite, batch, rollback and indirect role paths. Verify one disconnect button revokes grants, cancels queued work and leaves dispatched writes unresolved. Run the full PHP, contract, Worker and WordPress integration suites before merge.

### Task 060: pre-write recovery boundary

This is a guard on management execution, not a new recovery adapter or a production grant.
The current tested pre-write path is a single `custom_css.update` operation. Leave the
other matched heavy operations blocked until their own recovery contracts are verified:

- Files and core: a checksum alone cannot recover file bytes, permissions, or a partial update.
- Plugins, themes and code snippets: activation hooks, data migrations and fatal errors can
  outlive an option restore; an independent health and recovery path is needed.
- Generic settings, network settings and infrastructure controls: rollback needs the exact
  scope and old values, plus verification that any related side effects were undone.
- Users, roles and multisite: recovering a role list does not restore sessions, permissions,
  deleted identities or transferred content; the last-administrator guard is separate.
- Connector configuration: restoring a local value does not restore remote grants or reconcile
  a dispatched write.

An audit record distinguishes a known refusal before execution from an unknown outcome.
Native non-batch routes and multi-operation compensation are not complete audit coverage.
