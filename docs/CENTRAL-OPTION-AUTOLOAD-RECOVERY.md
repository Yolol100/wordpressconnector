# Central option autoload: proof and recovery boundary

**Decision: fail closed.** The signed central `option.update` route must not enter the native provider during preview, apply or recovery. Its existing private/direct behavior is unchanged. No option is created, removed or changed by this contract check.

## Evidence

- WordPress' [Options API](https://developer.wordpress.org/reference/functions/update_option/) returns the option value; an unchanged value does not apply an autoload change.
- [wp_set_option_autoload()](https://developer.wordpress.org/reference/functions/wp_set_option_autoload/) was introduced in 6.4. It takes a boolean and has no raw-state getter.
- From 6.6, [wp_autoload_values_to_autoload()](https://developer.wordpress.org/reference/functions/wp_autoload_values_to_autoload/) groups different raw tokens as effectively autoloaded: `yes`, `on`, `auto-on` and `auto`. The boolean setter does not promise restoration of the exact old alias/heuristic token. Effective membership is not exact persisted state.
- The three-mode synthetic fixture `tests/core-option-autoload-boundary-contract.php` exercises modern, legacy (6.4/6.5) and unavailable native API behavior. It tests raw/effective-state collisions, old alias loss after boolean toggle and attempted inverse in the model, unchanged-value behavior, missing/null ambiguity, and denial before provider reads/writes for every managed preview/apply/recovery context.
- An experimental fixed prepared exact-row read produced the unchanged 117/25 scan totals only with an additional per-line PHPCS suppression. The regression gate rejected that new directive; it was not included. No suppressions, baseline allowances or WPCS rules are added to this implementation.

## Minimum conditions for a future supported recovery

1. Obtain the exact current blog identity, existing approved action/site grant and confirmation; target must be an explicitly bounded non-secret existing option. Reject protected keys, absent rows, unsupported value types and insufficient rights before mutation. Do not acquire additional scopes in this task.
2. Via a reviewed exact raw-state read that passes the existing WPCS gate, capture the exact option name, presence, stored value and raw autoload token. Use independent persisted readback, not only a cached value or effective autoload membership. Deny if aliases, version-specific tokens or native behavior make the original state unrepresentable.
3. For an autoload-only mutation, keep the option value byte-identical; require explicit boolean target for a representable explicit token. Bind the original and predicted raw state to durable fingerprints and verify the original again before any mutation. Never create or delete options as part of this route.
4. Invoke the native autoload setter once, then independently verify the entire predicted persisted state. On failure, examine exact persisted state: already original means no inverse needed; exact predicted state is eligible for a bounded, authorized inverse only after another equality guard; any other state is unknown and must never be overwritten. Verify original raw state after inverse and do not claim unobservable plugin effects are reverted.
5. Only an explicitly authorized write-staging run can certify real storage, native/version behavior, stale-state rejection, failure handling, health and independent rollback readback. Read-only staging permits no such test. Before approval, stop at the negative proof and preserve the existing action boundary. No production or live write is part of this package.
