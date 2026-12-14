# Architecture

## Canonical paths

### 1. Direct HTTPS REST

Approved WordPress-authenticated client -> HTTPS REST -> strict request parser -> policy/capability checks -> semantic adapter -> readback/result.

### 2. Zero-config GitHub runtime

ChatGPT/GitHub request branch -> `wordpress-request.yml` credential-free guard -> trusted `wordpress-zero-config-execute.yml` on `main` -> GitHub Actions OIDC -> WordPress HTTPS REST -> semantic connector runtime -> private full result or sanitized public receipt.

The untrusted request PR never receives production credentials. The trusted executor has no persistent WordPress credential either; it obtains short-lived OIDC tokens from GitHub for the exact WordPress audience.

### 3. Native MCP

Approved authenticated MCP client -> WordPress REST `/mcp` -> MCP envelope validation -> existing WordPress authorization -> bounded MCP tool facade -> the same semantic `Runtime\\Request` and `Runner` -> policy/capability checks -> adapter -> readback/result.

MCP is transport only. It does not register a parallel WordPress action model, does not expose arbitrary REST/SQL/shell/filesystem primitives and does not weaken the existing mutation contract.

The MCP transport also serves fixed, authenticated read-only resources and user-selectable safe-workflow prompts via standards-based `resources/list`, `resources/read`, `prompts/list` and `prompts/get` (MCP 2025-11-25 and 2026-07-28). These metadata endpoints do not call the semantic Runner and cannot perform writes. Both resource URIs and prompt names are exact allowlists; modern responses use `cacheScope=private`. No subscriptions, arbitrary resource URLs, hidden credential transport, or OAuth service is implied. The bounded tool facade first exposes discovery/action metadata, then routes requested semantic actions through the canonical Runner. Confirmed writes require an explicit stable connector `request_id` so client retries remain inside the existing idempotency model.

## Central MCP consolidation

The target user experience is one installed WordPress Connector per site, one central ChatGPT app, and an administrator-controlled site connection. Do not require Jetpack or another connector on managed sites. The central gateway authenticates the ChatGPT actor and resolves only current authorized site registrations. The existing WordPress Registry, Runner and native Abilities adapter remain the execution authority; do not duplicate adapters or implement a second generic action runner in the gateway.

The direct WordPress MCP facade already provides stable action metadata, discovery and execution. The central gateway should converge on a similarly small, stable, policy-aware tool surface. This is a migration target, not a claim of current full central execution. Preserve explicit mutation classification, transport and site grants, native WordPress capability checks, request idempotency, bounded outputs and verified readback. Do not expose a generic unrestricted execute tool. Expose a capability only after its end-to-end transport and separate site authorization are verified.

The outbound staging identity tool accepts either an approved site ID or an exact HTTPS root URL, not both. URL lookup reuses the existing actor-scoped registry and cannot create a grant; enqueue and result retrieval still independently enforce the active outbound binding. This avoids a mandatory extra site-list call for a known website. A queued response is not execution proof. No new app, credentials, database or transport is needed for this change.

The central staging resource accepts standard 2025 Streamable HTTP initialization and stateless tool calls alongside MCP 2026-07-28 via the pinned Cloudflare SDK. This compatibility setting is restricted to the exact staging resource and issuer; production retains legacy rejection. Both protocol generations use the same OAuth validation, actor, registry, grants and tool descriptors. Isolated runtime tests cover initialization, identical tool annotations/scopes, absent grants, cross-tenant denial and revocation. Successful local compatibility tests are not proof of actual ChatGPT tool exposure.

Migration order: verify authenticated MCP discovery in the existing ChatGPT app; prove a real identity read and a second independent staging site; connect bounded read capabilities to the same WordPress action registry; validate separately authorized mutations with rollback and readback; consolidate overlapping transports and tools only after replacement parity. Keep the working direct and OIDC routes until their replacement is proven. Do not change production or remove historical recovery capabilities on the strength of synthetic CI alone. Hostinger or OS-level administration outside WordPress's granted capabilities remains a separate boundary.

## Fast read and failure diagnostics

Use the existing authenticated HTTPS REST/MCP path when an approved client already has access; it avoids launching a GitHub runner. Use `connector.read_batch` for 1-25 permitted, non-sensitive read actions in one request: all leaf permissions are checked before any read, and mutations, sensitive exports, delegated abilities and nested batches are disallowed. The zero-config GitHub OIDC workflow stays the safe fallback, never a second authorization model.

The runner returns deterministic, non-sensitive `meta.diagnostic` codes and safe recovery steps on error without copying request bodies or exception strings into diagnostic metadata. The GitHub executor fails when WordPress replies with HTTP 200 but a semantic `ok:false`, after persisting the allowed receipt. HTTP 401/403 and invalid routes fail fast; retry is reserved for transient read failures. For uncertain mutation outcomes, reconcile the original request ID before retrying.

## Connector self-update recovery

The release digest and ZIP identity checks are unchanged. Replacing an installed plugin now uses WordPress Core's temporary-backup upgrade hooks, not the plain overwrite-install path. Core can restore the previous version on installation failure; a readback-version mismatch attempts Core restoration only while that backup exists and verifies the old version. This is **not** guaranteed recovery from a fatal error discovered on a later request. The optional legacy `restore_verified` flag is accepted for compatibility but is **not enforced** by the current self-update runtime; the HTTP authorization, confirmation, fingerprint, ZIP integrity and plugin capability gates remain mandatory. Before manually updating production, take and test an external site backup and restore plan. This is an operational requirement for safe deployment, not a claim that the plugin validates backup existence. The result accurately reports `rollback_supported=false` for general post-success rollback. The native Plugins-screen update path uses the same verified ZIP identity/checksum logic and WordPress Core's update runner.

## Target selection

`site_url` is part of the temporary GitHub request envelope. It is validated as canonical HTTPS and removed before the semantic request is passed to `Runtime\Request`.

This removes the old repository-variable dependency while keeping target selection explicit and reviewable.

## WordPress authentication adapter

`Security\GitHubOidc` verifies GitHub's JWT signature and fixed claims. On success it sets a WordPress administrator execution context; normal action-level capability checks then apply. Invalid issuer, signature, audience, repository, owner, workflow, ref, event, runner, time window or replay fails closed.

## Request assets

Request branches may include bounded `assets/inbox/*` data. The trusted executor validates file modes, file count and total size before extraction. Each authenticated asset request uses short-lived GitHub OIDC, followed by a fresh authenticated token for final `/execute`. Public branches may contain only assets already safe to disclose; private/custom plugin packages remain excluded from public mode.

## Request trust split

The request workflow and trusted executor both validate same-repository origin and the allowed actor. The executor also validates the latest request commit author and exact head SHA, then re-reads the PR head immediately before WordPress execution. Result/receipt writeback checks the unchanged request branch again.

## Public/private split

Repository visibility comes from the verified GitHub OIDC claim and is propagated into `Security\Policy`.

- public: sensitive actions blocked; privileged actions only when marked public-safe; sanitized receipt only;
- private: authenticated capabilities and request-level safeguards govern the broader action catalog; full results may be written to the private request branch.

## Discovery

The `/presence` route gives deterministic recognition for a known domain. There is intentionally no anonymous global site registry inside this plugin. Enumerating unknown installations requires a separate authenticated registry/pairing component because neither GitHub nor WordPress can securely infer an unknown domain from plugin activation alone.

## State and mutation safety

The semantic connector runtime remains unchanged in principle: strict request IDs, dry-run, `confirm=true` for real mutations, capability checks, idempotency, mutation locking, stale-state fingerprints/tokens, exact readback and rollback where supported. GitHub OIDC changes transport authentication, not the semantic action contract.
