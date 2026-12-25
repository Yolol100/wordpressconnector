# Central plugin and theme lifecycle recovery boundary

## Status and reason for denial

The central managed apply actions `plugin.activate`, `plugin.deactivate`, and
`theme.switch` must remain outside the Runner's verified pre-write recovery
allowlist. An explicitly granted mock preview and the correct state fingerprint
do not make a confirmed apply eligible for recovery.

The native adapters call normal WordPress lifecycle APIs, including plugin
activation/deactivation callbacks and theme-switch hooks. Readback of the
activation flag or stylesheet proves only that particular state, not arbitrary
hook effects. Calling the inverse action may execute another hook and can leave
the database, files, scheduled events, or external systems different. It must
not be certified as complete rollback. Do not use silent lifecycle calls,
direct writes of activation flags, or scope expansion to bypass this boundary.

The existing Runner returns `No verified pre-write recovery adapter for this
operation.` before calling the provider, records `blocked_before_execution`,
and must not create a rollback receipt for an operation that did not start. The
contract fixture tests each of these three actions with the real signed grant
validator, Runner, durable audit/snapshot store, native action metadata, and an
instrumented fake provider. The native plugin/theme contract fixtures separately
show that an inverse call restores the flag/stylesheet but cannot undo the
representative hook effects. These are local/CI checks, not a live staging proof.

## Stage-specific evidence and recovery package (future authorized run only)

Stop when the staging grant is `access: read`, when an exact action is not
authorized, or when disposable isolated staging with a separately verified
recovery mechanism is unavailable. Never run a staging mutation or change
permissions to get past that stop. Do not use production or any real external
endpoint to prove hook behavior.

For a separately approved, disposable staging trial, collect and retain:

1. **Preflight**: exact PR/tree SHA, staging instance/site and WordPress/plugin/
   theme versions, plugin file or theme stylesheet, site versus network context,
   explicit per-action grant and required native capabilities, proof the test
   instance has no real users/transactions, and proof all outbound effects
   (mail, HTTP, external queues and integrations) are disabled or captured by
   non-delivering test doubles. Abort if a hook's possible external effects
   cannot be isolated.
2. **Durable before-image**: snapshot of the exact staging database, installed
   code and writable files; inventory and checksum for plugin activation state
   (site and network), active stylesheet/template, theme settings, menu/widget
   assignments, scheduled events, and test-visible provider side-effect ledger.
   Record version/checksum/identity and independent successful snapshot readback.
   Independently prove the snapshot restoration mechanism on a separate
   disposable copy before attempting any lifecycle mutation. No credentials or
   personal data in the public report.
3. **One bounded action per run**: obtain an exact dry-run fingerprint; reject
   an absent/stale/mismatched preview. Confirm only the named fixture action
   under the approved staging procedure. Capture execution ID, hook log,
   observed state, database/file/scheduler differences and isolated side-effect
   ledger. Stop immediately on provider error, unexpected scope, lost health,
   or unknown side effect. Do not repeat an uncertain write.
4. **Independent recovery**: do not trust the inverse action's return value.
   Use the already verified isolated snapshot recovery mechanism, then read
   back the full before-image and compare the version-bound state and checksums,
   including captured hook effects. Verify fresh front-end/admin and Connector
   health checks. Record exact before/after/restored fingerprints and the
   independent readback result. Keep the original audit evidence separate from
   restored state.
5. **Acceptance**: mark the specific plugin/theme/version/site fixture verified
   only if all state and isolated effects match the before-image and health is
   proven. Unknown or irrecoverable side effects remain BLOCKED. A successful
   isolated fixture recovery never certifies arbitrary third-party hooks or
   grants production/other-site access; central generic apply remains denied
   until an independently reviewed, action-specific recovery adapter actually
   proves its complete contract.

No staging action, permissions change, production change, or external delivery is
part of this evidence package.
