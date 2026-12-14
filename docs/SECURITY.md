# Security

## Trust boundary

The GitHub runtime is zero-config but not unauthenticated. `wordpress-zero-config-execute.yml` requests short-lived GitHub Actions OIDC JWTs using `id-token: write`. WordPress verifies:

- issuer `https://token.actions.githubusercontent.com`;
- RS256 signature against GitHub JWKS;
- audience equal to this site's connector REST namespace;
- repository is exactly one trusted runtime: public `Yolol100/wordpressconnector` or private `Yolol100/webactueel-wordpress-control-plane`;
- immutable repository ID matches that runtime (`1341990468` public, `1496408450` private);
- immutable owner ID `22932777`;
- ref `refs/heads/main`;
- exact trusted workflow ref (`wordpress-zero-config-execute.yml` in the public repo, `wordpressconnector-zero-config-execute.yml` in the private control plane);
- `workflow_dispatch` event;
- GitHub-hosted runner;
- validity window and one-time `jti` replay protection.

No WordPress password, Application Password or long-lived GitHub-to-WordPress secret is stored for this path. Since version 1.19.5, each site holds a locally administrator-approved, URL-bound GitHub OIDC grant. From version 1.19.6, **normal wp-admin plugin activation itself** provides that approval, using Core's activation permissions and nonce; uploading plugin files without activating, unattended CLI and network-wide activation do not automatically grant remote administrator access. Users must explicitly choose to activate this owner-controlled remote-management plugin. The approving administrator's user ID is the only WordPress identity eligible for OIDC; it is not silently assigned to the oldest administrator. Approval can be revoked from Settings → WordPress Connector and does not apply after a site URL change or to a different multisite blog. Upgrades do not silently re-pair previously unapproved sites.

## GitHub request trust

The credential-free request workflow accepts only same-repository requests from the repository owner or optional explicitly configured trusted actor. The trusted executor repeats that actor validation, validates the latest request commit author, exact base/head repositories and main base ref, file modes and paths, then re-reads the exact PR head immediately before execution.

Request assets are bounded to 10 files and 25 MiB total. Public request branches may contain only data safe to disclose.

## WordPress authorization

After OIDC verification and site-specific administrator approval, the connector uses only the administrator account that approved the current site. If that administrator loses `manage_options`, or the local approval is revoked, GitHub OIDC fails closed. Existing action-specific `current_user_can()` checks remain authoritative. Direct authenticated WordPress REST clients remain supported.

## Execution safety

Persistent checkbox gates are removed from normal setup. Safety is enforced at the request and semantic-action layers instead:

- real mutations require `confirm=true`;
- sensitive actions require `confirm=true`;
- sensitive actions are blocked in public-repository mode;
- privileged actions in public mode require `public_repository_safe`;
- action-specific WordPress capabilities are enforced;
- stale-state fingerprints/tokens remain enforced;
- mutation locks and idempotency remain enforced;
- supported writes retain readback/rollback checks;
- filesystem scope and secret-file restrictions remain unchanged.

`WPCONNECTOR_ALLOW_*` constants/environment variables remain optional server-side emergency overrides. They default to enabled for zero-config normal operation and can be explicitly set false by an operator to stop a class of actions.

## MCP transport

The native MCP route reuses the existing REST authorization callback. It does not introduce anonymous access, a second credential store or a second semantic action implementation.

- HTTPS and WordPress `manage_options` remain required through the existing authorization boundary.
- GitHub OIDC remains available only under the same exact JWT claim verification used by REST.
- Modern MCP envelope metadata and standard method/name headers are checked before tool execution.
- The MCP facade exposes three bounded tools and routes execution through `Runtime\\Request` and `Runner`.
- Dry-run remains the default. A non-dry-run MCP call requires both `confirm=true` and an explicit stable connector `request_id`.
- Existing capability checks, sensitive/public-mode policy, stale-state guards, mutation locks, idempotency, readback, rollback and redaction remain authoritative.
- `wordpress.ability.execute` is a privileged mutation action and is intentionally excluded from the public GitHub runtime allowlist.
- Generic read execution requires a client-exposed WordPress Ability with explicit `readonly=true` and `destructive=false`; native input validation and permission callbacks still run, and Connector output remains bounded and recursively redacted. Mutation-capable or ambiguous Abilities cannot use the read route.
- Delegated mutation execution additionally requires non-spoofable Elementor Core/Pro provider provenance: explicit `readonly=false`, a boolean `destructive`, explicit `meta.mcp.public=true`, the native `execute_guarded` callback, an exact provider-ID/requested-Ability match, and a callback source beneath an active canonical Elementor Core or Elementor Pro plugin root. Slugs, categories and annotation claims alone never grant mutation trust. If `meta.mcp.public` is present for discovery/read exposure, explicit `false` remains a hard opt-out even when `show_in_rest=true`.
- Ability dry-run is metadata-only and never calls the provider execute callback. Confirmed execution still passes through Connector confirmation/idempotency, then WordPress Ability input validation, permission checks and provider-specific guards. Delegated Ability mutations are forbidden inside `connector.batch` because no Connector rollback/compensation contract exists for them.
- Delegated Elementor Ability mutations do not receive a fabricated rollback or stale-state guarantee. Their response reports `rollback_supported=false`. A completed mutation with over-budget output becomes a bounded terminal success; a provider exception or `WP_Error` becomes a bounded terminal failure stored before replay, so the same request ID cannot blindly execute again.
- MCP adds no arbitrary shell, SQL, PHP eval, unrestricted filesystem write or generic HTTP proxy.
- `connector.rest_catalog` is a private authenticated administrator-only discovery action. It only returns bounded sanitized route patterns and HTTP methods, not endpoint arguments, credentials or callbacks, and never dispatches REST endpoint/permission callbacks. WordPress Core route filters may run while the registry is inspected. GET method presence does not prove an endpoint is safe to invoke.
- Hosted account/site registries, general-purpose OAuth brokerage, billing/quotas and background-job orchestration are outside this plugin's trust boundary. An optional, owner-enabled **site-local** ChatGPT-only OAuth authorization server is introduced in the unpublished 1.20.13 candidate, with no general identity-provider or client-registration capability.

## Public presence endpoint

`/presence` is intentionally minimal and HTTPS-only. It exposes only that WordPress Connector is present, zero-config capable and expects GitHub OIDC. It does not expose users, site settings, secrets or content.

## Private control-plane mode

The dedicated `Yolol100/webactueel-wordpress-control-plane` repository is private and is eligible for the private trust boundary **only when GitHub reports `repository_visibility=private`**. Its OIDC token must identify repository ID `1496408450`, owner ID `22932777`, `refs/heads/main`, the exact `wordpressconnector-zero-config-execute.yml` workflow, workflow SHA `be22e4a14d3ac0a03483819e43e592fb754d24a0` (the exact GitHub workflow-ref commit, not the last commit modifying the YAML file), `workflow_dispatch`, a GitHub-hosted runner and `repository_visibility=private`. The older `Yolol100/Wordpress` repository is public and is no longer trusted for private execution. Do not disable the visibility gate or export private results to a public repository. In this mode the public action allowlist is not applied, so the full registered connector action catalog can be used. This does not bypass connector security: mutations still require confirmation, action capabilities remain authoritative, sensitive actions remain confirmation-gated, stale-state/idempotency rules stay active, and filesystem/package operations retain their own bounds.

## Public repository mode

A public GitHub repository is not a private transport. Full WordPress results and sensitive data must not be committed to public request branches or emitted into public logs. Public runtime requests retain the explicit action allowlist and sanitized receipt builder. A public `plugin.audit.inspect` receipt contains only bounded aggregate counts and privacy flags, **not** plugin names/IDs, per-plugin activation, versions or configuration checks. Full installed-plugin inventories remain private to direct authorized REST/MCP clients. Additional CSS public access is limited to the active theme: inspection receipts expose only hashes/byte counts, managed `custom_css.patch` writes require `edit_css`, dry-run fingerprint protection, exact readback and rollback, and full `custom_css.update` remains unavailable through public GitHub transport.

`plugin.install_package` is allowed in public GitHub runtime only for publishable packages under the guarded package contract: exact SHA-256 and plugin identity, `network_wide=false`, explicit activation intent, and a preceding dry-run fingerprint before confirmation. New installs require `overwrite=false`; `overwrite=true` is restricted to the exact public Mailbox Bridge identity `webactueel-mailbox-bridge/webactueel-mailbox-bridge.php`. Private/confidential package bytes remain excluded from public GitHub runtime.

## Token handling

OIDC tokens are requested only inside the trusted executor. Authenticated asset calls and final execution use short-lived tokens; tokens are not committed, printed or persisted. JWT replay is rejected by WordPress. HTTPS verification remains enabled.

## Discovery boundary

The connector does not publish an anonymous global list of installations. `/presence` identifies only a domain that is already known. Discovering arbitrary unknown installed sites requires a separate authenticated registry/pairing service and must not be emulated with crawling, anonymous callbacks or credential leakage.

## Native third-party plugin Ability writes (off by default)

The private REST/MCP action `wordpress.ability.execute_approved` does **not** enable arbitrary third-party plugin settings or code. The operator must set `WPCONNECTOR_ALLOW_APPROVED_ABILITY_WRITES=1` and `WPCONNECTOR_APPROVED_ABILITY_PROVIDERS` in server-only configuration as a JSON map from exact `namespace/ability` names to exact installed `plugin-directory/main.php` plugin identities. Never pass those settings from ChatGPT, a request payload or public GitHub. The plugin must be active, the native Ability must explicitly mark `meta.mcp.public=true`, `readonly=false`, `destructive=false`, and the registered execute callback source must resolve under the approved plugin directory. Native WordPress input schema and permission callbacks still run. Connector write/sensitive gates, request confirmation, idempotency, output redaction, size limits and terminal failure behavior remain mandatory. No post-success rollback is implied. Abilities not declared by the installed plugin cannot be synthesized by the connector; provider functions without safe native Abilities still require a dedicated version-tested adapter.

## Site Editor template security (off by default)

The native Site Editor adapter allows only the fixed Core template/template-part REST routes and only active-theme exact `<theme>//<slug>` IDs. All actions require `edit_theme_options` plus Core REST's own permission callbacks. Actual writes are private-only, require `edit_post` on an already customized template, exact dry-run fingerprint, `confirm=true`, stable request ID, and server `WPCONNECTOR_ALLOW_SITE_EDITOR_WRITES=1` (default OFF). A second state read prevents known stale changes immediately before write. It never updates `theme.json`, file-backed templates, arbitrary REST routes, global styles or executable PHP/JS. Core REST performs validation and sanitation. A byte-level readback determines success, and failure attempts one checked restore; failure to restore is reported, not hidden. This is not a substitute for a tested host backup, live staging proof or multisite permissions.

## ChatGPT and full-site recovery readiness (v1.19.17)

The private `connector.setup.inspect` is a **read-only snapshot**, not an authorization/restore witness. It requires WordPress `manage_options` and cannot be requested by the public repository runner. It accepts an empty payload only; its hard-negative OAuth and recovery statuses remain false until real trusted provider integration and independent proof are implemented. Site pairing stored locally does not prove successful remote OIDC execution. Active backup plugin detection (UpdraftPlus, WPvivid, Duplicator, BackWPup) is merely presence and never attests to a complete database/files backup, offsite retention or a staging restore. Network-activated plugins are detected but never invoked. The admin setup page uses the same facts; it cannot issue tokens, register an OAuth client, create backup archives, connect hosting or bypass approvals. Treat risk gates on updates/theme installation/file operations as unchanged and do not enable them based on this UI alone.


## MCP local browser connection doctor (v1.19.18)

The administrator-only Settings page enqueues a small local script only on its own WordPress settings hook. The script sends a JSON-RPC `server/discover` request to the **same site** with `credentials=same-origin`, a short-lived Core `X-WP-Nonce` value and current modern MCP headers. It does not access Application Passwords, parse log files, send tokens, call the semantic Runner or enable OAuth/sensitive writes. The only clipboard content is the canonical public MCP endpoint URL. A green in-browser diagnostic is explicitly not an external OAuth or host restore proof. The test remains blocked on non-admin pages/users and uses visible status text for accessibility.
