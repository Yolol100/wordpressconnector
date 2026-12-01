# WordPress Connector repository instructions

## Scope

- This repository is the canonical live WordPress/Elementor runtime bridge for Webactueel.
- `webactueel-workflow` remains the controller for cross-domain routing and approvals; WordPress Connector owns only the technical WordPress runtime boundary.
- The primary direct route is `approved client -> authenticated HTTPS REST -> WordPress Connector`.
- The guarded GitHub runtime is zero-config: temporary same-repository request PR -> credential-free validation -> trusted `wordpress-zero-config-execute.yml` on `main` -> short-lived GitHub Actions OIDC -> authenticated HTTPS REST -> WordPress Connector -> private full result or sanitized public receipt.
- GitHub transport must not require WordPress usernames, Application Passwords, repository target variables or connector checkboxes for normal use.
- The GitHub transport is only a client/dispatcher. It must not duplicate connector business logic, bypass semantic actions or become a credential store.
- Do not add arbitrary shell, SQL, unrestricted filesystem, eval or HTTP-proxy primitives.

## Before changing files

Read `README.md`, `docs/ARCHITECTURE.md`, `docs/ACTION-CATALOG.md`, `docs/SCOPE.md`, `docs/SECURITY.md`, `docs/SETUP.md`, CI, `wordpress-request.yml` and `wordpress-zero-config-execute.yml`.

Preserve:

- strict top-level request input validation, including canonical HTTPS `site_url` for GitHub transport;
- the distinction between the GitHub transport envelope and the semantic connector request;
- dry-run and explicit request confirmation;
- sensitive confirmation and public-repository blocking;
- optional server-side `WPCONNECTOR_ALLOW_*` emergency overrides without restoring normal-use checkboxes;
- stable request IDs and idempotency;
- `expected_fingerprint` and site-scoped `expected_state_token` stale-state protection in the connector;
- no `expected_state_token` in public GitHub request branches;
- Elementor document API writes instead of direct `_elementor_data` mutation;
- exact readback and rollback for supported mutations;
- secretless validation of request PRs before trusted execution;
- GitHub OIDC `id-token: write` only on the trusted executor;
- exact issuer, JWKS signature, site audience, repository ID, owner ID, workflow ref, main ref, event, runner, time-window and replay checks on WordPress;
- one short-lived OIDC token per REST operation and no token persistence/logging;
- same-repository, trusted-actor and latest-commit-author validation;
- exact PR head-SHA revalidation before execution and before result/receipt writeback;
- bounded request asset transport and public/private asset restrictions;
- public mode limited to the explicit public-safe action contract;
- a privileged public-safe action must be explicitly permitted by both the runtime public allowlist and the transport validator, retain its own WordPress capabilities and keep action-specific guards; self-update and verified package installs additionally require their dedicated system-update and asset safety checks;
- public connector self-update accepts no caller-supplied package URL/version/archive and still requires normal WordPress capability, write/system-update policy, dry-run and fingerprint confirmation;
- private, secret-bearing or client-confidential plugin/theme ZIP bytes never routed through public request branches; explicitly allowed public package requests must use nonsecret assets and strict path, SHA-256, plugin/theme identity, overwrite and capability validation;
- public mode never persists full connector responses and never logs response bodies;
- sanitized public receipts contain only bounded status/readback evidence, deterministic fingerprints and explicitly safe connector version/checksum evidence;
- runtime request/result/receipt payloads never merged to `main`;
- every third-party GitHub Action pinned to a full commit SHA;
- release ZIP and SPDX SBOM built deterministically, reproducibly and attested against exact release bytes;
- plugin-declared PHP support covered by CI rather than assumed;
- uninstall removes plugin-owned settings, OIDC/transient runtime state, mutation locks, rollback snapshots and idempotency state;
- temporary migration or diagnostic workflows removed immediately after their one-time purpose is complete.

## Discovery boundary

A known domain may expose only the minimal HTTPS `/presence` response needed to identify the connector. Do not claim that GitHub can enumerate unknown plugin installations. Global site discovery requires a separate authenticated registry/pairing component; never emulate it with crawling, anonymous callbacks or embedded GitHub credentials.

## Validation

Run the same canonical contract runner as Connector CI:

```bash
bash scripts/run-contracts.sh
```

Repository CI is source/static or controlled-runtime proof only. Live compatibility and mutation safety remain staging-first or require equivalent target-runtime evidence.

For repeatable *local Windows* PHP-contract testing, use `scripts/local-docker-contracts.ps1 -ExpectedSha <full-git-sha>` from a clean checkout, with the trusted `wordpress:php8.3-apache` image already present; see `docs/LOCAL-RUNTIME-TESTING.md`. Require exact Git HEAD both before and after Docker, rejection of untracked or Git-ignored PHP inputs, safe image-name parsing and verified sha256 image identity, no network, read-only source, uniquely scoped container cleanup and an external SHA-256 evidence receipt. For routine PRs retain the existing protected CI governance files byte-for-byte; use the canonical `scripts/run-contracts.sh` for new regressions. This is **not** a substitute for GitHub `wp-env` WordPress runtime activation, CI, release approval, staging or live site access. Do not add a self-hosted runner on a personal PC, Docker socket exposure, secrets, or auto-deployment merely to reproduce these checks.

A connector version that predates GitHub OIDC still needs a one-time plugin update before zero-config transport can exist on that site. Never add a generic remote-code workaround to bypass that bootstrap boundary.

## Permanent GitHub PR and release governance

- The `Connector Required PR Gate` workflow is a trusted-base, read-only `pull_request_target` check. It must evaluate the exact current PR head against successful eligible `ci.yml` runs and the conditional Docker requirement. Never check out or execute PR-head code in this privileged event.
- `ci.yml` intentionally ignores request/result/receipt transport paths. Do not make a path-filtered or conditional job a universally required context. Transport-only runtime PRs must remain unmerged; their green transport workflows are not release acceptance.
- Native main protection was independently read back on 2026-10-23: `Protect main` ruleset #24222354 blocks deletion/force pushes; the separate active `Require WordPress Connector PR Gate` ruleset #25757975 requires a pull request, resolved review threads and the GitHub Actions `Required PR Gate` check (App 15368). A direct-write negative probe was rejected by GitHub HTTP 409 and left `main` unchanged. Required external reviewer approvals are **0** for the single-owner repository; neither mandatory independent human review nor strict up-to-date-branch policy is claimed. Revalidate live rules and both positive/negative outcomes before future security claims.
- GitHub Actions event-policy availability must be verified for `pull_request_target`; if the event is unavailable, required-check enforcement must not be enabled under a missing check.
- `Connector Release` is manual `workflow_dispatch` only and requires `PUBLISH`, the approved matching plugin version and exact CI-green `main` SHA. Never reintroduce unattended publish through a dependent `workflow_run` or bypass staging, backup/restore and evidence-based Website QA. The same executor may perform QA and final evidence checks; no separate reviewer is required.

## Agent capability and impact policy

Before an agent changes repository or external state:

- Classify the intended action as `read_only`, `safe_write` or `high_risk_write`.
- `read_only` may inspect, search, diff, lint and test without mutating external state.
- `safe_write` must be bounded and reversible, with target preflight, stale-state/idempotency protection where relevant, exact readback and rollback when the target supports it.
- `high_risk_write` includes destructive, production, deploy, publish, permission, security-sensitive or broadly scoped mutations. Keep it behind an explicit owner/approval gate and stronger verification.
- Tool availability, an agent request or a green CI run never grants broader write permission.

Before non-trivial source changes, build a bounded impact context from the changed paths, their direct imports/dependencies, relevant contracts/workflows and the tests that prove the behavior. A generated graph or index is commit-bound evidence/cache only: do not treat it as project truth, durable memory or a second controller.

GitHub Trending and external repositories are discovery signals only. Extract patterns, then verify them against the repository's owner contract, current primary/official documentation and local regression evidence. Do not copy code, prompts, assets or configuration without compatible usage rights and an explicit repository-level reason.

