# Contract 11–14 recovery proof and staging stop gate

## Check and scope

The starting Draft PR is `#1591`, branch `build/057-one-button-owner`, head
`e5b605cd0d2a14da9b38aaf52c558de48ca9d61c`. Its 25 CI jobs and full
117-error / 25-warning WPCS baseline passed with no unapproved new findings.
The exact existing staging site, `https://test.vroomrijscholen.nl`, returned
`access: read` from the authenticated site-list connector. No apply, deployment,
grant, consent, or scope change is permitted by this batch. Production is excluded.

The remaining proof targets are menu slug and identity, option autoload rows,
last effective administrator, and arbitrary plugin/theme lifecycle hooks.
Static checks and mock providers are not a substitute for a real site write/readback.

## Plan and independent acceptance checklist

For each admitted action, retain the exact existing action grant, qualified
WordPress principal, site and target. A separate action grant and any existing
privileged or sensitive gate must still be proven; a read connection alone
cannot authorize a write. Use an isolated disposable site and an owner-approved
write-staging run only if that authorization already exists or is granted by the
owner outside this batch.

1. Read the native exact target and independently record its identity and full
   before-image (do not include unrelated user or option data). Record its
   fingerprint and the current plugin/WordPress versions. Reject missing or
   ambiguous targets and any unproven existing capability.
2. Preview without mutation and record the intended after-state and exact
   restore payload. Persist the action-bound before-image before execution
   under the same request ID. Reject a mismatched or unavailable snapshot,
   stale fingerprint, invalid target or non-single protected write.
3. Execute once only on explicitly disposable test data. Independently read
   the native target instead of accepting a provider success flag. Confirm
   exact after-state and site health; a dropped write or partial/foreign
   state cannot count as success.
4. Exercise the guarded automatic compensation path (synthetic fault in CI;
   on an authorized disposable staging target only). Match the current
   observed after-fingerprint before compensating, independently reread the
   original state and verify site health. If the result is not exact, mark
   recovery unknown, stop all writes and preserve the snapshot for the owner.
   No blind retry, no public signed manual rollback expansion.

| Target | Before/after and restore evidence required |
| --- | --- |
| Classic menu rename | Exact term ID, taxonomy identity, name, actual slug (including custom slug), parent/description/group, absence of collision; other menu items and locations unchanged. Restore original name and slug; reject shared, missing, stale or ambiguous term. |
| Option autoload | Exact existing option row, unchanged allowed value, raw autoload representation and logical state. Reject nonexistent, dynamic or unrepresentable raw states. No generic SQL write or deletion. Exact original autoload and value must reappear. |
| Last administrator | On isolated synthetic users, reject removal/demotion or role changes that impair the last effective administrator. Do not create, delete or demote a real administrator as a proof shortcut. Verify remaining effective capability and unchanged roles; central user/role apply remains denied absent a complete verified recovery contract. |
| Plugin/theme lifecycle | Active-plugin set or stylesheet alone is not a complete before-image. Hooks may alter rows, files, cron, external systems or credentials. Keep central activation/deactivation/switch denied before the provider until an isolated, authorized restore proof accounts for those effects. |

For lifecycle testing, an authorized separate disposable WordPress clone must
have a verified, restorable database and filesystem backup, exact installed
plugin/theme files and activation state, isolated outbound communication, and
an independently verified restore drill. Capture side effects, including
options, tables, cron, files and externally observable actions, before and after
the hook and restoration. If any effect cannot be enumerated or reversed,
the contract remains denied. Never infer rollback from successful inverse
activation alone.

## Stop conditions

- With staging `access: read`, the live apply and compensation steps are **BLOCKED**.
  Do not seek privileges, use an alternate write route, deploy, or attempt a
  write merely to see whether it fails.
- Missing snapshot, stale read, unauthorized action, lost target identity,
  unexpected state, failed health or unrepresentable inverse: no certification.
  Preserve the durable evidence, report the exact failure and do not retry
  uncontrolled writes.
- No production or main branch action, merge, force-push, deletion or external
  sending is authorized by this evidence package.

The CI and local fixtures are scoped to source behavior, including simulated
provider failure and independent state readback. They may establish a bounded
offline contract, but do not establish live staging permissions, site-specific
hook behavior, or a completed live rollback. Each live check stays open until
its separately authorized exact proof has passed.

## Batch 4 source disposition

- Menu: a bounded managed rename now uses the exact existing unshared native
  nav-menu term, deliberately preserving the actual custom slug for undo.
  The direct legacy route is unchanged. This new managed route uses
  `wp_update_term` rather than the nav-menu creation-capable wrapper; it
  does not fire the wrapper's `wp_update_nav_menu` event. Site-specific
  behavior of native term hooks is not certified. CI exercises a signed
  exact-grant fixture, failed durable snapshot, stale and conflicting state,
  exact after-read, health failure and exception after provider write, verified
  original, and refusal to overwrite an unexpected third state.
- Option: the public native API exposes effective load behavior, not exact raw
  aliases. The proposed raw-row reader required an additional source
  suppression which the pinned WPCS regression gate explicitly denied.
  It was not included. Managed preview/apply/recovery fail closed without a
  provider read or write; modern, legacy and missing API fixtures preserve the
  existing direct route. See [option recovery proof](CENTRAL-OPTION-AUTOLOAD-RECOVERY.md).
- Last administrator: strengthen the existing distinct administrator lookup with
  exact identity and effective `manage_options` / `promote_users` checks,
  recheck after profile hooks before demotion; profile-only compensation
  no longer changes roles. Role-changing operations never advertise complete
  rollback. Central user/role apply remains denied.
- Lifecycle: mock inverse plugin and theme actions restore their native
  flag/stylesheet, but deliberately leave hook side effects in the fixture.
  Exact signed previews may inspect state; confirmed lifecycle actions and
  fabricated manual undo snapshots are denied before provider or hooks. See
  [lifecycle recovery proof](central-lifecycle-recovery-proof.md).

Successful local fixture tests do not mark any live contract DONE.
