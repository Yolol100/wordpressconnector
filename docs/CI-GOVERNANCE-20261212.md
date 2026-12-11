# Owner-reviewed CI governance candidate (2026-12-12)

This is a draft policy change, not an approval of production writes or a merge
authorization override. Existing rulesets and the Required PR Gate remain active.

- #1532: exact already-tested WordPress 7.2 matrix additions.
- #1479: exact central MCP CI and conditional required check.
- #1523: no PHPCS suppression, no sniff/category excluded. The exact transaction
  trait at 7023f2089889f2115dccf1228b4c66c053a5e79e is pinned to SHA-256
  1c3448d99f504055bc9b717f046a3877b86499ca8ce4c78b677acd2531a36b4d. Only 15 independently visible DirectQuery/NoCaching WARNING
  records from WPCS run 48864403767 are accepted. No errors, new warnings, other
  files, changed bytes, extra findings or hidden suppressions are excepted.

The queries enforce cache-independent row state, bounded InnoDB locking,
connection identity, transaction commit/rollback and session cleanup. The actual
title write still uses WordPress Core. The exception is not an authorization
grant, deployment flag or release approval. The report retains all warnings.

## Activation boundary

Review the exact combined candidate and run its full technical workflows. The
current protected-main gate must still reject governance paths. Do not make it
report a fabricated success, disable it, or bypass it through another account.
A separately authorized repository-owner governance mechanism is required before
these policy changes can enter main. Preserve the ruleset, rollback provenance
and the exact pre-change main SHA. Once the governance change is actually on
main, revalidate #1523 against that trusted base and its current exact source;
merge only after every required check succeeds. Keep all write features disabled
until their separately authorized staging acceptance is complete.
