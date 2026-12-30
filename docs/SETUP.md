# Setup

## 1. Install

Install and **activate** `plugin/wordpressconnector` as a WordPress administrator on the target site. **Activation itself approves the site-bound trusted Webactueel GitHub OIDC runtimes (the public-safe connector workflow and the separately pinned private full-action control plane)**, with WordPress Core activation capability/nonce already enforced: there is no second authorization step in normal wp-admin installations. The connection remains scoped to that WordPress site and the activating administrator; it can be revoked at Settings → WordPress Connector. A file upload without activation, unattended WP-CLI activation, network-wide activation, or upgrade of an older unpaired site does not silently grant GitHub administrator access: an administrator can use **Reconnect trusted GitHub Actions** when necessary. Do not install this remote-management plugin on a site that you do not authorize the named GitHub owner to manage.

The plugin immediately registers:

- HTTPS REST routes under `/wp-json/webactueel-wordpress-connector/v1/`;
- an authenticated MCP endpoint at `/wp-json/webactueel-wordpress-connector/v1/mcp`;
- the semantic action registry;
- an informational `Settings -> WordPress Connector` page;
- optional WP-CLI commands.

## Connect a site to the central ChatGPT app (managed read)

Use the same released WordPress Connector plugin on each eligible site and the existing central ChatGPT app. No per-site plugin customization, additional ChatGPT app or manually copied WordPress credentials are needed for this profile.

1. The operator verifies the exact canonical HTTPS root and approves it in the staging control-plane and private relay allowlists.
2. Install and activate the verified plugin on that site. Use the central managed configuration page supplied by the existing app.
3. Sign in with the approved central identity and complete the separate WordPress administrator consent. Review the actual site and read-only scope.
4. Once approved, find the website in ChatGPT by its exact HTTPS root. Check actual connector discovery and site identity. Reuse the existing site grant for later requests; re-enroll if consent is revoked or no longer valid.

This profile provides only `connector.discover` and `site.identity.inspect`. Content, media, orders, file operations and mutations are not exposed through this central profile. Native plugin activation may separately approve the guarded GitHub transport; it never supplies the central ChatGPT grant. Root HTTPS, matching native WordPress REST/admin URLs and independent consent are required. WordPress multisite and non-root installations are not supported by this enrollment. Production rollout, recovery, additional actions and live ChatGPT acceptance require separate evidence.

## Ordinary content management — owner experience roadmap (not implemented)

The central managed-read profile above remains read-only. This is a product acceptance goal, not an available management feature or a change to existing permissions.

- Show the exact connected website and its existing authorized scope. Clearly distinguish available, allowed, unconfirmed and successfully executed actions. A saved connection or local schedule is not proof of execution.
- Present ordinary content tasks in plain language: create or edit a draft post/page, or edit media title, caption, description and alternative text, only where the existing permissions allow the task.
- Show the proposed change and target before confirmation. After confirmation, show the actual result and independent readback, or clearly label an unavailable, failed or unknown outcome. Never imply that success occurred just because processing was scheduled.
- Keep the existing owner control for disconnecting and withdrawing access visible. No change to grants, permissions or WordPress safeguards is proposed.
- Acceptance starts with isolated synthetic fixtures for the owner interface and those content tasks; distinguish test results from separately approved real-site verification. Do not show an ordinary task as working on a connected website until its end-to-end behavior has been verified there.

## Outbound read (one-click staging candidate)

One package serves every independently approved HTTPS WordPress installation.
The packaged `central-service.json` is the single public service trust profile,
shared by the WordPress code and both central Workers. Its endpoints describe
the control plane, not an authorized customer site. No per-site build, URL
hardcode, secret, or setup field is needed. Only the private origin approval
and actual owner consent determine access. A service-domain migration must
coordinate verified DNS, OAuth callbacks, package trust and existing grants;
never substitute an unverified address or remove the pinned service identity.

Install and activate the same verified Connector on an independently approved
staging site. In the WordPress Plugins row or Settings → WordPress Connector → Verbinding,
choose **Verbinden met Webactueel**. The explicit action approves only the local
site-identity read and bounded automatic processing. The native administrator
browser is redirected to the existing central GitHub owner sign-in, which shows
the exact HTTPS origin; it returns to the same WordPress login session. No
manual key, proof, registration or binding code is shown.

The existing app's public verification key is a nonsecret release pin; WordPress
creates and encrypts its own independent key if needed. The operator approves
exact origins in the private staging registry before enrollment. Existing pins
must match; an approved new origin receives its unique pin only in the same
transaction as the verified signed first registration. Expired or retired
state, different origins, incorrect keys and revoked central access fail closed.
The PKCE authorization code is short-lived and one-use, and its verifier is
derived from the initiating authenticated WordPress session. Challenges and
proofs travel only in bounded HTTPS server requests. The verified binding is
saved for revocation before the initial signed poll and native 15-minute event.
A returned or scheduled state alone is not proof of a real read. Select
**Trek toegang in** to revoke local and central access; a failed central
retirement preserves the binding for retry. See [DELEGATED-READ](../central-mcp/DELEGATED-READ.md).
No public release, live deployment, file or write permission is implied.

## Inspecting private management access

After authenticating as the administrator of the **exact** WordPress installation over HTTPS, invoke `connector.setup.inspect` with an empty payload through private REST/MCP. Its `management.capabilities` map reports the current WordPress user's install/update/delete and theme/file-edit capabilities. `management.server_policy_gates` reports connector policy toggles; `management.wordpress_file_modifications_allowed` reflects WordPress's file-update gate. A missing role permission, disabled server gate or filesystem restriction must be resolved by the site owner; never disable security protections as a workaround. Every `site_write_verified` claim stays false until a separately authorized real test and independent readback succeed. The same inspection does not grant ChatGPT OAuth, create a private website registry, or verify backup/restore.

`connector.batch` now preflights each leaf's action-level authorization and request shape before beginning and rechecks authorization immediately before each execution. Object-level and provider-owned permissions can still fail later. This prevents predictable partial changes from a later denied leaf; unexpected runtime failures are compensated only where a leaf supplied a verified rollback action. Preview and back up high-risk changes, and do not interpret a successful dry-run as an atomic cross-site deployment.

The private `connector.setup.inspect` candidate also reports `management.connector_auto_update`: `native_opt_in_recorded` is true/false for the exact native plugin selection, or null for unavailable or malformed data. `wp_cron_spawn_disabled` and `automatic_updater_disabled_constant` reflect static WordPress constants only; external cron and hosting filters may change effective behavior. `background_execution_verified` remains false. Inspection is read-only and does not authorize or execute updates. The production acceptance requirements below still apply.

## Native Plugins-screen updates (1.19.0+)

After the one-time upgrade from 1.18.9 (which declares `Update URI: false`), WordPress Core checks the canonical GitHub release via the plugin's `Update URI` response filter. From 1.19.6, the Plugins/Updates admin screen also checks the verified release with a bounded two-minute throttle, without resetting other plugins' update transients. Administrators can click **Check GitHub update now** next to WordPress Connector for an explicit immediate refresh. The native **Update Now** row appears when a valid release version is higher than the installed plugin. The existing SHA-256 and plugin ZIP identity verification run again before Core receives the update package. Other GitHub plugins are not intercepted.

Do not confuse this ordinary WordPress dashboard upgrade with the guarded `connector.update.apply` REST action. Both share trusted package verification; WordPress's temporary backup is not a general rollback after a successful installation. Take and test an external backup before a first production upgrade. Automatic background updates are not forced by the Connector. From the unpublished 1.20.19 candidate, equal-version metadata keeps the native per-plugin opt-in control available when the installed version matches the latest canonical release. The administrator can enable or disable automatic updates specifically for WordPress Connector in Plugins (Network Admin on multisite). WordPress Core's normal cron, filesystem, compatibility and hosting policies remain authoritative; the existing verified pre-download path must accept only a newer canonical published release. Never install raw main-branch ZIPs. Enable production auto-updates only after a tested offsite files-and-database restore and successful supervised staging update, including verification of the exact released package and post-update activation and readback. An unchanged source version or commit to main is not a published update; publish only through the protected release workflow.

## Yoast SEO templates and secure transport

The existing `yoast.templates.inspect`, `yoast.templates.update` and rollback action use an explicit, bounded field map rather than arbitrary `wpseo_titles` option access. The separate private-only `yoast.features.inspect`, `yoast.features.update`, and `yoast.features.restore` actions cover selected boolean Yoast Site features, integration toggles and archive/indexing toggles, with a one-option-group limit and extra `risk_acknowledged=true` for high-impact SEO switches. No provider OAuth tokens, MyYoast credentials or Premium entitlements are writable. Version 1.19.1 expands the privately authorized snippet template allowlist beyond `category_description` (`metadesc-tax-category`) to text templates for tags, author/date archives, special search/404 results, six bounded breadcrumb text labels, and the existing content type / social appearance sections. This is **not blanket support for every Yoast setting**: booleans, structured options, private provider accounts and Premium workflows require their own validated adapters. See [`YOAST-ADMIN-COVERAGE.md`](YOAST-ADMIN-COVERAGE.md) for the menu-by-menu plan. Current per-post `yoast.inspect` / `yoast.update` remain scoped to their already supported SEO fields. Yoast SEO 28.6+ may expose native `yoast-seo/get-post-seo-data` and `yoast-seo/update-post-seo-data` Abilities when installed and authorized; the generic Connector Ability mutation route must not be broadened to other providers without specific guards.

**Public GitHub runtime does not offer arbitrary Yoast settings.** Its `yoast.templates.inspect` result includes only `category_title` and `product_category_title`, and the public request validator accepts updates to exactly those title fields. In particular `category_description` is intentionally not available through the public transport. Do not relax `Policy` or the public request/receipt guards to reach other settings.

To manage the full allowlisted template map, use a separately authenticated, authorized **private** Connector REST/MCP surface and require WordPress `manage_options`, a dry-run, exact stale-state fingerprint, write confirmation, readback and rollback evidence. Yoast's `/wp-json/yoast/v1/get_head` API is read-only, useful for verifying generated metadata after a change, not for saving options. The official WordPress Abilities API (WordPress 6.9+) and MCP Adapter are an optional future integration route, **not installed or enabled by this release**.

## 2. Zero-config GitHub runtime

A runtime request includes the target site itself:

```json
{
  "version": 1,
  "site_url": "https://example.com",
  "request_id": "example-request-001",
  "action": "post.update",
  "dry_run": true,
  "confirm": false,
  "payload": {
    "id": 123,
    "excerpt": "Preview text"
  }
}
```

Flow:

1. Create a short-lived same-repository branch from `main`.
2. Add exactly one `requests/*.json` file. Optional request assets go under `assets/inbox/*`.
3. Open a pull request to `main`.
4. `wordpress-request.yml` validates the request without production credentials.
5. `wordpress-zero-config-execute.yml` revalidates the PR, actor, latest commit author and exact head SHA.
6. The executor checks the HTTPS `/presence` endpoint on `site_url`.
7. GitHub Actions issues short-lived OIDC tokens with the site REST namespace as audience.
8. WordPress verifies GitHub's JWT signature and trusted claims before accepting asset uploads or `/execute`.
9. Public repositories receive only a sanitized `receipts/*.json`; private repositories may receive a full `results/*.json`.
10. Close the runtime PR without merging its request/result/receipt payloads.

No long-lived GitHub-to-WordPress credential is needed. Normal **administrator activation is now the single pairing step** on new sites. An existing site upgrading from older versions is not silently re-authorized by the update itself: if it has no pairing, use **Settings → WordPress Connector → Reconnect trusted GitHub Actions** once, or deactivate/reactivate deliberately. Moving/cloning to another canonical URL invalidates the existing binding. Presence alone never grants access.

## 3. What zero-config discovery means

Once a domain is known, the plugin can prove it is installed via the public presence route **even if GitHub OIDC is not yet authorized**:

`https://example.com/wp-json/webactueel-wordpress-connector/v1/presence`

GitHub cannot securely enumerate arbitrary unknown WordPress domains merely because this plugin is installed. Automatic “list every connected website” discovery requires a separate authenticated site registry/pairing service. The connector intentionally does not publish a global installation list or crawl the web to guess installations.

## 4. Private full-action control plane

For full connector administration a separately verified **private** `Yolol100/webactueel-wordpress-control-plane` repository is required with its trusted `wordpressconnector-request.yml` -> `wordpressconnector-zero-config-execute.yml` flow, pinned to workflow SHA `4337cb9b09da8838daf68a8d0910785a1ad9a1e5`. Private request branches may use the full registered action catalog and may persist full `results/*.json`. This is still not an unrestricted shell: connector confirmation, WordPress capabilities, semantic payload validation, idempotency, stale-state protection, readback/rollback and filesystem/package guards remain enforced.

## 5. Repository visibility and public-mode restrictions

This repository is currently public. Private mailbox transport must remain on a separate private control plane; the public WordPress Connector runtime persists only sanitized receipts.

The public runtime remains restricted to the explicit public-safe contract, including:

- `post.update` on existing published content;
- `custom_css.inspect` for the active theme, with public receipts limited to hash/byte evidence;
- guarded `custom_css.patch` for one named managed CSS block on the active theme, with dry-run fingerprint, readback and rollback;
- post-targeted `acf.update`;
- `connector.batch` containing only those public content operations;
- `connector.rollback`;
- `connector.update.check`;
- guarded `connector.update.apply` using dry-run-first fingerprint protection;
- guarded `plugin.install_package` for publishable packages with exact SHA-256/plugin identity, `network_wide=false`, explicit activation intent and a preceding dry-run fingerprint; `overwrite=true` is restricted to `webactueel-mailbox-bridge/webactueel-mailbox-bridge.php`.

Sensitive actions stay blocked in public mode. Secret-like payload keys and `expected_state_token` are rejected. Full/private WordPress or mailbox responses must never be committed to a public branch, log, issue, artifact or receipt.

Private/custom plugin ZIPs must not be placed on a public request branch. Request assets in a public repository are themselves public.

### Bounded site identity on public GitHub

Authenticated owner/trusted-actor OIDC requests may read or update only `blogname`, `blogdescription`, `timezone_string` and `WPLANG` using `site.identity.inspect`/`site.identity.update`. The WordPress actor must still have `manage_options`. Writes require a site-state fingerprint from a prior dry-run; rollback remains site-local. Site identity fields must be plain text, a valid IANA timezone or a supported installed locale. This is not generic option access: `option.get` and `option.update` remain blocked. A separate provider-owned public-safe allowlist permits only GTranslate language settings and Yoast organization name/description (not logos, private options or secrets), always with WordPress `manage_options`, fingerprints, readback, rollback and sanitized public receipts.

## 6. Request confirmation and safety

The direct authenticated REST/MCP surface is operational after activation. **Normal administrator activation approves the pinned GitHub OIDC workflow automatically**; other installation modes remain unpaired until a local administrator reconnects. Pairing never bypasses any request controls:

- mutations require `dry_run:false` and `confirm:true`;
- action-specific WordPress capabilities remain required;
- stale-state fingerprints/tokens remain supported;
- mutations remain idempotent and serialized;
- supported changes retain readback and rollback;
- sensitive actions require request-level confirmation and a non-public transport.

Optional `WPCONNECTOR_ALLOW_*` constants or environment variables can still disable writes, privileged actions, sensitive actions, system updates or filesystem writes server-side. These are emergency/hosting controls, not normal setup requirements.

## 7. Assets

The zero-config executor preserves request-scoped asset transport:

- maximum 10 assets;
- maximum 25 MiB total;
- safe `assets/inbox/*` paths only;
- a fresh short-lived GitHub OIDC authentication is used for each authenticated asset request and for final execution;
- WordPress cleans request assets after execution.

## 8. Direct REST clients

Non-GitHub clients may still use normal WordPress authentication over HTTPS, including an authenticated WordPress session or Application Password where appropriate. GitHub OIDC only removes persistent credentials from the canonical GitHub runtime.

## 9. Native MCP clients

The MCP endpoint uses the same WordPress authentication boundary as the direct REST endpoints. It is not an anonymous pairing endpoint. Connect an approved client with an authenticated WordPress HTTPS session or Application Password where that client supports normal WordPress HTTP authentication.

Modern MCP clients may use protocol revision `2026-07-28` with `server/discover`; the connector also retains the legacy `2025-11-25` initialize flow. The MCP facade keeps its three bounded action tools and additionally advertises **two read-only resources** and **two user-selectable prompts**, without registering a second WordPress execution interface. Modern results carry private cache hints. `resources/list` and `resources/read` expose fixed safety/integration guides at `wordpress-connector://guide/safe-changes` and `wordpress-connector://guide/integrations`. `prompts/list` and `prompts/get` expose `wordpress_connector_readonly_audit` and `wordpress_connector_plan_safe_change` (optional one-line `goal` up to 240 bytes). These guides/templates do not perform or authorize writes, do not read site secrets, and always use the same authenticated HTTPS route. It does not provide global site discovery, billing, quotas, hosted skills or background-job orchestration.

For provider-native WordPress Abilities, first run `wordpress.abilities`; add payload `{"namespace":"elementor"}` to focus discovery on the installed Elementor MCP surface. `wordpress.ability.read` remains generic for client-exposed WordPress Abilities that explicitly declare `readonly=true` and `destructive=false`; native validation and permission callbacks still run and Connector output is bounded/redacted. `wordpress.ability.execute` is narrower: only explicitly MCP-exposed native Elementor Core/Pro mutations whose `execute_guarded` provider ID matches the requested Ability and whose callback source resolves beneath an active canonical Elementor plugin root are eligible; a matching slug or category is insufficient. Explicit `mcp.public=false` stays hidden. Preview mutations with connector `dry_run=true`, then execute only with `dry_run=false`, `confirm=true` and a stable explicit `request_id`. Dry-run is metadata-only and never invokes provider code.

For dedicated connector writes, use the same safe sequence as REST: discovery -> dry-run -> capture fingerprint/state when supported -> confirmed call with a stable explicit `request_id` -> readback -> rollback when supported. Delegated Elementor Ability mutations cannot run inside `connector.batch` and do not claim connector rollback/fingerprint support; validate their target state with Elementor's read surface and appropriate QA. A completed Ability whose response is too large/deep becomes a bounded terminal success; a provider exception/`WP_Error` becomes a stored terminal failure so replay of that request ID does not blindly execute again.

## 10. Acceptance sequence

1. Verify `/presence` on the target staging site; this does **not** prove OIDC authority. A normal admin activation already pairs the site. On older unpaired/CLI/network installations, use Settings → WordPress Connector for recovery.
2. Run an authenticated `/health` through the GitHub OIDC route.
3. Run `connector.discover` / `system.doctor` where the transport allows it.
4. Perform a harmless dry-run.
5. Perform one disposable confirmed staging mutation with stale-state protection.
6. Verify exact readback.
7. Test rollback.
8. For asset-dependent actions, test one bounded upload plus execution.
9. Independently verify the resulting WordPress/Elementor state.

Static CI is not production-runtime proof. First live writes remain staging-first or require equivalent target-runtime evidence. A change on GitHub `main` is not automatically downloadable: `Connector CI` must pass and the `Connector Release` job must publish a new versioned GitHub ZIP. WordPress does not receive an instant push; opening Plugins after the short check interval or clicking **Check GitHub update now** triggers the bounded native update notice check. If the host blocks outgoing GitHub API requests, WordPress cannot show a verified new release.

## ChatGPT and full-site recovery setup assistant (v1.19.17)

Open **WordPress → Settings → WordPress Connector → ChatGPT connection and recovery setup**. The guide is read-only and checks the current HTTPS context, whether GitHub administrator pairing is recorded, and a small fixed list of **active** backup plugins. It shows actual outstanding steps for OAuth, database+files backup, offsite storage and independent staging restoration. Backup-plugin detection **never** marks backup, offsite copy or a restore as verified.

The new private `connector.setup.inspect` action requires authenticated `manage_options`, is excluded from the public GitHub request allowlist, accepts no inputs and cannot create credentials, call third-party servers, run backups, trigger restores, modify settings or grant write permission. If a site has no supported plugin, the host may still manage backups; this guide cannot see host backups without a separately consented, provider-specific API. Core's plugin/theme temporary backup protects update failures only and is not a full-site backup.

**Development candidate v1.20.18: WordPress-hosted ChatGPT OAuth (no third-party provider account).** Go to **Settings → WordPress Connector → WordPress-hosted ChatGPT OAuth** on a verified HTTPS staging site. An administrator must deliberately enable the native authorization server. The existing GitHub Actions OIDC pairing remains independent, and native OAuth is mutually exclusive with the previous externally configured issuer. The native server verifies the pinned official ChatGPT CIMD document at `https://chatgpt.com/oauth/client.json` over HTTPS and accepts only its exact advertised callback. It supports authorization code with PKCE S256, explicit signed-in administrator consent, one-time codes, 15-minute opaque read-only access tokens, rotating refresh tokens, resource/audience binding, and an administrator disable-and-revoke action. The plugin does not need an extra OAuth provider account or API key. No bearer credential, application password, or authorization code belongs in GitHub or a chat.

**Optional staging file edits in 1.20.18:** Read-only OAuth remains the default. For a separate wpconnector:files consent, configure the staging environment, explicit owner opt-in and exact staging origin as documented in [PLUGIN-CONTROL](PLUGIN-CONTROL.md). Only existing CSS/TXT/Markdown assets in plugin or theme folders are eligible; PHP, JavaScript, core and production writes remain excluded.

**ChatGPT browser-configuration error:** A ChatGPT error saying this app has no browser configuration URL is not proof of broken WordPress MCP/OAuth discovery. The WordPress plugin cannot register a ChatGPT-managed app browser URL. In ChatGPT Plugins, create a new custom MCP server connection with the HTTPS WordPress `/wp-json/webactueel-wordpress-connector/v1/mcp` URL and OAuth. Verify the new connection before removing the existing one, and explicitly approve newly requested scopes. Do not expose tokens in URLs or weaken WordPress authentication to bypass this error. See the [official custom MCP guide](https://developers.openai.com/api/docs/guides/custom-mcp-server).

**Native OAuth is off by default.** An administrator must explicitly enable it per installed site, then connect the WordPress MCP endpoint from an eligible ChatGPT workspace and approve consent. Do not claim ChatGPT OAuth works from a local browser self-test or GitHub OIDC alone. On staging, verify the issuer's `/.well-known/oauth-authorization-server` and the resource's `/.well-known/oauth-protected-resource/wp-json/webactueel-wordpress-connector/v1/mcp` are served by the WordPress front controller; hosting/WAF rules can block those paths. Verify the public metadata, PKCE S256, issuer (`iss`), exact redirect, token exchange, resource binding, 401/403 handling, refresh/replay/revocation, permission downgrade, and logout/relink with the real ChatGPT client before publishing or enabling production access. For the original external OAuth resource-server mode, a trusted issuer still has to be configured separately. HTTPS Basic Auth/Application Password is not a ChatGPT OAuth substitute. Track external pairing acceptance in issue #984.

**This is not a full backup engine.** A real usable backup needs database + files, storage independent of the site/host, and a verified restore on an isolated staging clone. The site owner must connect/approve a compatible host or backup provider and perform the first restore test. Staging and backup providers differ; no universal authenticated host restore API exists in WordPress Core.

## Direct MCP credential button (admin opt-in)

An authenticated administrator may use **Settings > WordPress Connector > Generate my direct MCP password**. This opt-in creates a dedicated WordPress Application Password for the **currently signed-in** account only; it does not select the first account. The form requires a valid WordPress nonce, explicit acceptance, HTTPS, the `create_app_password` capability and WordPress Application Password availability. Only the one-time response displays the plaintext value, with no-cache headers; revoke it from the WordPress Profile page. Do not post this password to a GitHub repository, workflow, issue, log or conversation.

**ChatGPT web custom MCP is a different authentication client:** current ChatGPT custom MCP connection choices include OAuth and unauthenticated transport; WordPress Application Password / Basic Auth is **not** a replacement for OAuth in that workflow. Do not mark direct ChatGPT linking as working merely because the button generates a password. Use a separately security-reviewed OAuth authorization server or trusted OAuth-capable bridge before enabling ChatGPT connections. The current GitHub workflow already uses short-lived OIDC without Application Passwords, and remains unchanged.

Before using either path on a real site: read back the currently deployed Connector version; validate WordPress REST/MCP authorization, HTTP 401/403 rejection, capability enforcement, explicit confirmation, and revocation. Use an isolated WordPress test and security acceptance before deploying this change.


## Read-only local MCP connection doctor (v1.19.18)

In **WordPress > Settings > WordPress Connector > ChatGPT connection and recovery setup**, an administrator can **Copy endpoint** and **Test MCP connection from this WordPress browser**. The browser test uses the current authenticated WordPress session and a WordPress REST nonce to call exactly one MCP `server/discover` endpoint with the `2026-07-28` protocol headers. It performs no write and stores no token or password.

Successful status means **only that the currently signed-in browser can reach the site's authenticated MCP endpoint**. It is **not** evidence that ChatGPT has completed OAuth, that the internet or ChatGPT can reach the endpoint, or that backups are usable. The entire flow uses no Application Password and does not weaken GitHub OIDC. A failed browser test suggests a missing nonce/auth state, a REST/protocol incompatibility or a WAF/reverse proxy issue.

The research and requirement matrix is in [MCP competitor audit, 2026-10-18](MCP-COMPETITOR-AUDIT-2026-10-18.md). Follow [OAuth issue #984](https://github.com/Yolol100/wordpressconnector/issues/984) for the separately secured authorization server and real ChatGPT account linking. Existing WordPress permissions, capability flags, `confirm=true` and verified restore gates stay authoritative.

## Guarded image filename renaming (candidate)

Use `media.rename` on an individual WordPress attachment with `id` and `filename` (e.g. `rijschool-voorburg.webp`), starting with `dry_run=true`. Requires administrator privileges, upload permission and edit permission on the attachment. Only lowercase hyphenated `.jpg`, `.jpeg`, `.png`, `.webp`, `.gif` names with unchanged extension are accepted. Source and all derivative files must be normal files inside uploads; filename conflicts, separate `original_image` and unsupported derivatives abort the operation.

On confirmed execution the Connector **copies** the original image and recognized thumbnails to the new names, updates the attachment file path and image metadata using WordPress functions and checks saved data. Existing files and legacy URLs remain intact; this does not rewrite Elementor/HTML links and does not promise that every external URL is redirected. It consumes extra disk space and is intentionally not a destructive file-move operation. If an error happens, the connector attempts to restore the original metadata and removes new copies; verify site backup and front-end before enabling production use. Since 1.20.47 a successful rename reports `rollback_supported=true`: the managed route stores an exact original-name restore package and `media.rename` in rollback mode renames back through the same guarded path with fingerprint verification. Public GitHub request mode does not allow `media.rename`.


## Hardened Elementor bulk filename matching (1.20.3)

The administrator-only bulk importer matches an existing Elementor document by its **exact post type and slug**, never by a similar title. Prefer a trustworthy export `source.slug` and `source.post_type` when available. For ordinary Elementor JSON files without source metadata, these filename forms can be recognized: `<slug>-elementor.json`, `<slug>-elementor-with-site-parts.json`, `<slug>-elementor-SEO-HERZIEN.json`, `<slug>-elementor-LANG-MIN125.json`, and their WordPress-sanitized numeric copy suffixes. Unknown filename suffixes are **not stripped** and ambiguous/missing targets block the full preview. The preview displays the exact target ID and requires human confirmation.

Bulk import uses a Connector mutation lock and per-document readback but is not a database transaction. A failed in-progress document can remain uncertain even if previously completed documents were compensated. Inspect Elementor history and backups before retrying. This contract does not imply site-specific import acceptance.

## Media assignment and image rename safeguards (1.20.3)

Mutating media requires appropriate WordPress upload and object-level permissions. Featured images require permission to edit their target post. Clearing a previously empty featured-image state is permitted only inside an authenticated Connector rollback, never by supplying `id: 0` to a normal media assignment. Logo and site-icon mutations require the WordPress theme/options capabilities respectively.

On a rename failure, the Connector checks the original stored attachment path and metadata before deleting newly copied files. If the original database state cannot be verified, it retains the new copies and reports an explicitly uncertain recovery state; an operator must reconcile the media attachment using a backup. This does not imply every WordPress/plugin-generated URL has been rewritten.
