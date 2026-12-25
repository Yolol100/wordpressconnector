# Plugin control bridge

This document records the generic ChatGPT -> GitHub -> WordPress Connector control surface for supported WordPress plugins. The runtime is capability-driven: prefer plugin-owned APIs or narrowly allowlisted fields, never export credentials to GitHub, and use dry-run, state fingerprints, readback and rollback for mutations.

## Runtime gates

- `WPCONNECTOR_ALLOW_PRIVILEGED=1` is required for privileged plugin settings and filesystem reads.
- `WPCONNECTOR_ALLOW_WRITES=1` plus `confirm:true` is required for non-dry-run mutations.
- `WPCONNECTOR_ALLOW_SENSITIVE=1` is additionally required where an adapter explicitly handles sensitive records/settings.
- `WPCONNECTOR_ALLOW_SYSTEM_UPDATES=1` remains required for plugin/theme/core install, update and delete actions.
- `WPCONNECTOR_ALLOW_REMOTE_PACKAGE_URLS=1` is an additional explicit opt-in for private HTTPS ZIP URL downloads; it is off by default and public GitHub requests cannot use it.
- `WPCONNECTOR_ALLOW_FILESYSTEM_WRITES=1` is separately required for real `filesystem.write_text`, `filesystem.create_text` and `filesystem.delete_text` operations.
- Secrets, arbitrary plugin-setting code execution and unrestricted filesystem access are not exposed.


## Recovery point provider

The Connector exposes `recovery.issue` and `recovery.restore`. For plugin and theme updates the built-in provider creates a protected copy under `wp-content/wpconnector-recovery`, hashes every file, signs the target-bound record with the site's WordPress auth salt, and verifies the copy again before allowing the update. Restore verifies the same content fingerprint before returning the original directory.

The storage directory is protected with Apache/IIS deny rules. On Nginx or another host where those files are not enforced, the host must explicitly return `true` from the `wpconnector_recovery_storage_is_private` filter after configuring an equivalent deny rule. The provider fails closed if privacy cannot be established. Recovery records expire after seven days.

WordPress Core updates require a host-level full-site backup provider; a plugin/theme directory copy is not a valid Core recovery point. Implement these filters in the trusted host integration:

- `wpconnector_recovery_point_issue`: return a signed reference with `id`, `signature`, `provider`, `action`, `type`, `target`, `expires_at`, and `verified=true`.
- `wpconnector_recovery_point_verify`: verify that exact reference still exists and is restorable; return `verified=true`.
- `wpconnector_recovery_point_restore`: restore the full-site point and independently verify the site; return `readback_verified=true`.

Until that host provider is configured and tested, `core.update` remains blocked. Do not bypass the recovery gate.

For plugin/theme updates, issue a point first with `recovery.issue` using the exact action, type and target. Pass the returned `id` as `recovery_point_id` and its `signature` as `recovery_point_signature` in the confirmed update payload. The update handler verifies the signature, expiry, provider and exact target immediately before invoking the WordPress updater. A caller-supplied `recovery_point_verified` flag is never trusted.


## Durable mutation and OIDC replay safety

Mutation locks record their initiating request ID. A lock older than ten minutes is eligible for atomic reclaim **only** if that exact request has a durably recorded completed outcome; a pending, missing or legacy owner is not proof of safety. Unresolved locks require verified administrator reconciliation instead of automatic takeover. These guards cannot detect unrelated writers or external WordPress operations.

Before executing a confirmed mutation, the runtime creates a unique, durable `pending` record for its request ID. A retry of the same pending/unknown request is rejected, including after a timeout, database fault or PHP crash. Completed legacy idempotency records are still accepted. After the provider returns, the Connector requires database readback of the terminal result record; it also verifies any site-local rollback snapshot before advertising `rollback_request_id`. Database failure therefore produces an explicit uncertain outcome rather than a false success or rollback promise. These pending records are deliberately not removed by routine `connector.cleanup`: first inspect the exact target, request ID and storage state using authenticated administrator tools before any separate change or recovery.

Signed GitHub OIDC JWT IDs are consumed using an atomic unique-key WordPress option, not a cache-only transient. Claims issued before this upgrade remain protected by the previous transient during its short remaining lifetime. The private `connector.cleanup` action also removes old, verifiably expired replay claims in bounded batches. This is not a hosted OAuth provider or a site registry. Native plugin/theme package upgrades still do not guarantee a post-success rollback; existing hosting backups must have independently verified restore access before a production release.

## Read-only recovery inspection (1.20.7 candidate)

Private authenticated WordPress administrators with `manage_options` can call `connector.mutation_status` using exactly `{"request_id":"<existing-id>"}`. The result reports only the persisted request state (`completed`, `pending`, `legacy_terminal_unverified`, `unverifiable` or `not_verified`), action name when well formed, recorded time, terminal success/failure when verified, whether a rollback snapshot record exists and whether a connector mutation lock is observed for this request, another request or cannot be verified. It never returns the original input, stored payload, rollback instructions, hashes, credentials or signing tokens. The action is read-only and **not available to the public GitHub route or to lower-privileged WordPress accounts**.

A missing state record is **not** evidence that no write happened. A completed record is a stored execution outcome, **not** independent site readback. Every status reports `safe_to_retry_automatically: false`. Pending, missing, legacy and malformed states require manual reconciliation. Cleanup retains pending or unverifiable records and their site-local rollback snapshots; expired recovery data is removed only for verifiably completed records. This helper does **not** clear orphaned locks, redo any action or override host backup/restore checks.

## Native update version pinning

For `plugin.update` and `theme.update`, pass `expected_target_version` when the caller intends to deploy an exact release. The dry-run returns the installed version (`from_version`), the cached WordPress update offer (`available_version`), and the original state fingerprint. A pinned target must be newer than the installed version. A confirmed pinned update refreshes the WordPress offer, stops on drift before calling the upgrader, and checks the installed version after the operation.

The private `theme.list` inventory also reports `active_parent` and `in_use` (including the active parent theme for child-theme installations), alongside cached `update_available`, `available_version`, `can_update` and `updates_checked_gmt`. Unknown or never-checked update state remains `null`/`not_checked`, not a guaranteed healthy status. These fields are read-only WordPress Core cache indicators; they do not prove artifact provenance, website authorization, or actual update success.

The check **does not** turn GitHub commits into WordPress update offers. The target plugin/theme still needs a compatible update provider. If no native offer exists, use the guarded private `plugin.install_package` for a vetted plugin ZIP, with the known non-rollbackability caveat. Active themes without native update offers are not a generic ZIP replacement target. This contract is tested with the existing PHP lifecycle fixtures and the private read-only fleet planner; it is not a substitute for live site verification.

## Plugin control matrix

| Plugin / integration | Control mode | Connector surface |
| --- | --- | --- |
| ACF Content Analysis for Yoast SEO | Covered by ACF + Yoast | `acf.*`, `yoast.*` |
| ACF Page Text Manager | Project-specific ACF data | `acf.get`, `acf.update` |
| Advanced Custom Fields | Native adapter | `acf.field_groups`, `acf.get`, `acf.update` |
| All-in-One WP Migration and Backup | High-risk system operation | No generic import/export bridge; staging-first contract required |
| Asset CleanUp | Stored-settings inspection; separate cache maintenance | `optimizer.settings.inspect` for verified 1.4.0.x stored values only; optimizer writes and older rollback snapshots blocked pending provider API verification. Independently scoped `maintenance.cache_capabilities` and `maintenance.cache_flush` retained. |
| Auto Image Attributes | Native allowlist | `auto_image_attributes.inspect`, `auto_image_attributes.update`, `media.*` |
| Broken Link Checker | Version-bound / mixed cloud-local state | Dedicated installed-version contract required before writes; no generic link deletion or cloud account access |
| Code Snippets | Bounded exact patch + fixed catalogue preset | `code_snippets.patch` retains limited exact replacements. `code_snippets.catalog_only.inspect`, `.ensure` and `.undo` manage only the audited WooCommerce no-orders preset; arbitrary caller PHP and full-source public export remain blocked. |
| Content Sync Manager | Project-specific | Dedicated contract required |
| Classic Editor | Core editor preference | No settings write until a bounded editor-preference contract is proven |
| Duplicate Page | No dedicated adapter required | Model with `post.get` + `post.create` |
| Elementor / Elementor Pro | Native adapter | `elementor.capabilities`, `elementor.inspect`, `elementor.inventory`, `elementor.patch_element`, `elementor.replace_document`, `elementor.form_inspect`, `elementor.form_upsert` |
| GTranslate | Version-bound native allowlist | `gtranslate.settings.inspect`, `gtranslate.settings.update` for verified 5.0.x NL/EN settings |
| Joinchat 6.4.x | Native bounded option profile | `plugin.settings.inspect`, `plugin.settings.update` with `plugin=joinchat` for validated phone, WhatsApp text, tracking, placement and simple button fields; no arbitrary option edits |
| Imagify | WordPress Abilities API | `plugin.settings.inspect/update` profile `imagify`; API key is excluded |
| LiteSpeed Cache | Version-bound | Do not tune simultaneously with another active cache layer without an explicit migration decision |
| Loco Translate | Translation/filesystem-bound | Translation-aware workflow required rather than generic raw-file authoring |
| Really Simple Security | Plugin-owned settings helpers | `plugin.settings.inspect/update` profile `really_simple_security`; high-risk fields require sensitive gate |
| Redirection | Provider API required | Redirect writes require provider contract, loop detection and readback; not a generic option rewrite |
| Under Construction | Maintenance gate | No blanket disable or REST bypass; 403/access policy needs hosting/WAF/maintenance diagnosis |
| Site Kit by Google | OAuth/service-bound | OAuth tokens and encrypted service credentials are excluded |
| Wordfence Security | Security/internal-state boundary | No broad settings writes until stable public interfaces and safe allowlists are proven |
| WP File Manager | Shared filesystem interface | `filesystem.inspect`, `filesystem.list`, `filesystem.read_text`, `filesystem.write_text` |
| WP Mail SMTP | Secret/OAuth-bound | SMTP passwords, OAuth tokens and provider secrets are excluded |
| WP Rocket | Plugin-owned option functions | `plugin.settings.inspect/update` profile `wp_rocket` |
| Yoast SEO / Yoast SEO Premium | Native per-content and organization adapter | `yoast.inspect`, `yoast.update`, `yoast.site_representation.inspect`, `yoast.site_representation.update` |

## Yoast per-content control

`yoast.inspect` and `yoast.update` support focus keyphrase, SEO title/description, canonical URL, robots controls, breadcrumb title, cornerstone state, schema page/article type, primary category, OpenGraph/Twitter title/description/image fields and the legacy per-post redirect meta field.

The adapter performs dry-run planning, validation, state fingerprinting, post-write readback and rollback snapshot creation. The per-post redirect field is not a complete replacement for the Premium Redirect Manager.

## Joinchat settings control

The installed Joinchat 6.4.x version has a bounded, non-secret profile for `plugin.settings.inspect` and `plugin.settings.update` (`plugin=joinchat`). Only 12 fields are accepted: `telephone`, `mobile_only`, `button_tip`, `button_delay`, `whatsapp_web`, `message_text`, `message_send`, `message_start`, `position`, `tracking`, `show_brand`, and `color`. Input is validated against the provider's 6.4.x field model. Existing plugin and Premium fields remain untouched; updates support dry-run, state fingerprints, readback and compensating rollback. Changes to custom CSS, campaign IDs, opt-in markup, privacy policy, analytics accounts and security gates remain unsupported.

## Connector self-updates

`connector.update.check` is read-only. Since 1.17.19, `connector.update.apply` accepts an optional legacy boolean `restore_verified` but does not require an external restore attestation. A real update still requires `confirm=true`, a fresh fingerprint and the existing system-update capability gate. The verified ZIP uses WordPress Core's temporary-backup hooks; install/readback failures trigger recovery where possible. Core temporary backups do **not** guarantee recovery from a fatal error first appearing on a later request. An independently tested external restore remains recommended before significant updates.

## WP Rocket control

The adapter uses WP Rocket's `get_rocket_option()` / `update_rocket_option()` functions and an explicit allowlist for cache, CSS/JS optimization, lazy loading, preload, CDN, WebP and purge interval settings. Unknown fields fail closed.

## Imagify control

Imagify exposes `imagify/get-settings` and `imagify/update-settings` through WordPress Abilities. The connector uses those abilities and explicitly excludes `api_key` and internal version state.

## Really Simple Security control

The adapter discovers the plugin's own settings fields and reads/writes through `rsssl_get_option()` / `rsssl_update_option()`. Secret-like keys are excluded. Firewall/login/2FA/hardening/header and similar high-risk fields require the connector sensitive gate in addition to the normal privileged/write gates.

## Auto Image Attributes control

The adapter manages a conservative allowlist of upload/bulk settings stored by the plugin. Individual media title, alt text, caption and description remain available through `media.update`.

## WP File Manager and controlled filesystem access

WP File Manager is treated as the visual administrator interface over the same WordPress filesystem. The connector does **not** call or emulate WP File Manager's private `wp_ajax_mk_file_folder_manager` / elFinder request protocol. Instead it uses WordPress' own `WP_Filesystem` abstraction. A file changed through the connector is therefore visible in WP File Manager immediately because both interfaces address the same underlying file.

Filesystem actions intentionally have a narrower blast radius than the File Manager UI:

- `filesystem.inspect`: reports filesystem method, gates and File Manager integration state without exposing absolute server paths.
- `filesystem.list`: bounded listing inside the WordPress root; dotfiles, secret paths, uploads, caches, backups, upgrade state and security logs are excluded.
- `filesystem.read_text`: reads bounded UTF-8 text files, blocks credential-like files and refuses files that appear to contain embedded secret literals.
- `filesystem.write_text`: replaces **existing** UTF-8 text files only under `wp-content/plugins/*` or `wp-content/themes/*`, with WordPress file-modification policy checks, exact previous SHA-256, secret-literal scanning and readback. HTML/JS/MJS/CSS replacement requires the additional `acknowledge_active_content:true` property and its rollback retains the approval. 
- `filesystem.create_text` / `filesystem.delete_text`: private authenticated actions for **non-PHP** text assets inside existing plugin/theme directories only; create requires an absent target, delete requires exact previous SHA-256. Both have readback and site-local rollback. **HTML, JS/MJS and CSS are browser-active code/configuration** and require the additional explicit `acknowledge_active_content:true` payload property for confirmed writes; dry-runs identify this requirement. Never describe these assets as non-executable. Existing PHP file replacement remains a separate privileged action. No plugin PHP entrypoint, theme stylesheet, theme.json, block.json, configuration, uploaded data, secrets or core files can be deleted this way.
- `plugin.list`: returns a per-plugin status including activation, network status, native WordPress update availability when checked and the permitted management actions. `plugin.directory.search`: reads bounded results from the WordPress.org Plugins API to find candidate plugin slugs; installing still uses `plugin.install` and system-update capability gates. Both are for private authenticated WordPress sessions, not public GitHub PR receipts.
- `system.doctor`: reports DISALLOW_FILE_MODS / DISALLOW_FILE_EDIT and WordPress file-modification/capability checks. A 403 or blocked write does **not** prove a named security plugin caused the problem. Review server configuration, WAF logs and plugin-specific evidence; do not automatically disable security plugins or change their settings.
- WordPress core (`wp-admin`, `wp-includes` and root core files) is read-only.
- Uploads are managed through `media.*`, not raw filesystem writes.
- The connector cannot rewrite its own installed runtime files; connector releases go through the GitHub/release workflow.
- Arbitrary file creation or deletion outside the bounded `filesystem.create_text` / `filesystem.delete_text` scope, rename, chmod, archive extraction and directory writes are not part of this contract.
- Symlink traversal and `..` traversal are rejected.
- Real writes require direct WordPress filesystem mode; GitHub never supplies interactive FTP/SSH filesystem credentials.
- Real writes require the normal write gate plus the dedicated filesystem-write gate, `confirm:true`, and a matching `expected_sha256`.
- PHP/INC replacements are parser-validated, JSON replacements are decoded before write, the written bytes are verified by SHA-256 readback, and rollback stores the previous file contents.

### Optional native ChatGPT OAuth staging-file access

This is a separate, **off-by-default** authorization path. The existing read-only OAuth connection stays read-only. To authorize a new ChatGPT connection to **replace existing** CSS, TXT or Markdown files only:

1. Confirm this is a non-production test installation and configure WordPress with `WP_ENVIRONMENT_TYPE` set to `staging` using the host's approved site configuration process.
2. After taking a tested backup, set the server-side constant `WPCONNECTOR_OAUTH_ALLOW_STAGING_FILES` to literal `true` **and** set `WPCONNECTOR_OAUTH_STAGING_ORIGIN` to the exact HTTPS origin of this staging WordPress installation (for example, `https://staging.example.com`) in its server configuration. The origin must exactly match `home_url()` without a trailing slash. A cloned or production site with a different origin remains blocked. Do not apply these constants to production.
3. The WordPress administrator must have `manage_options` and appropriate WordPress `edit_plugins` or `edit_themes` capability, and WordPress file changes must be permitted.
4. Reconnect ChatGPT to the exact staging MCP resource and authorize the separate `wpconnector:files` permission together with `wpconnector:read`. The new WordPress consent page explicitly identifies staging-file edits.
5. Before each edit, preview using `filesystem.write_text` with `dry_run:true`, capture the current `sha256`, then confirm the specific change with `request_id`, `expected_sha256`, and `acknowledge_active_content:true` for CSS. Verify SHA-256 readback and keep rollback evidence.

ChatGPT's first MCP tool discovery always advertises only `wpconnector:read` for the normal execute tool, even when the site supports staging file edits. A later protected file action can request a separate `wpconnector:files` OAuth scope. If WordPress denies `edit_plugins` and `edit_themes` (for example when `DISALLOW_FILE_EDIT` is enabled), the consent page offers a **read-only** grant instead of blocking the connection. This explicit downscope is returned in the token response. The server never grants file editing without WordPress capabilities, separate consent and the existing policy gates; do not disable WordPress file security just to establish a ChatGPT connection.

The OAuth file scope allows only `filesystem.inspect`, scoped `filesystem.list`, scoped `filesystem.read_text` and scoped `filesystem.write_text` for existing CSS/TXT/MD files under `wp-content/plugins/<slug>/` or `wp-content/themes/<slug>/`. Directory discovery is limited to the plugin/theme roots and their subdirectories. Path and secret rules reuse the existing `FilesystemPolicy`, not a parallel allowlist. When a read-only OAuth token calls a staging filesystem action, the HTTP endpoint responds `403 insufficient_scope` with an exact file-scope challenge, allowing the MCP client to request new consent. OAuth scope ordering is accepted in either order and normalized before grant issuance. It does **not** allow PHP, JavaScript, creation, deletion, WordPress-core edits, connector self-edits, uploads, plugin updates, posts or general backend mutations. Existing `FilesystemPolicy` and `WPCONNECTOR_ALLOW_FILESYSTEM_WRITES` gates still apply; filesystem access is not a permission bypass. When WordPress stops reporting `staging` or site-owner opt-in is disabled, file-scoped bearer access stops immediately. Revoke the OAuth connection when work is complete.

This is a source-code feature until a verified connector release is installed and a real staging write, readback and restore test has passed. Green CI is not proof of live editing.


## Fast-path execution and access diagnosis

Call `plugin.settings.catalog` once per installed plugin inventory and reuse its proven action/profile mapping. Public GitHub `plugin.audit.inspect` receipts contain aggregate counts only; named plugin listings and plugin-specific checks require a private, separately authorized REST/MCP client. Do not infer a full private plugin inventory from public receipts. Prefer `connector.read_batch` (1-25 read-only actions with complete permission preflight and no mutation gates) for independent reads in one direct REST/MCP request or single GitHub request. Keep `connector.batch` for confirmed writes that need compensation; never mix an unsupported read into a write batch. Writes still require their own fingerprints, confirmations, compensations, readbacks and permission gates; not every action may be batched safely.

The zero-config GitHub executor intentionally has two trust-separated workflows: a credential-free request verifier and a trusted, short-lived OIDC executor. This boundary must not be collapsed just to reduce runner-start time. Presence probes retry **only** transient transport errors, HTTP 408, HTTP 429 and HTTP 5xx (at most three attempts per canonical/fallback route). Permanent 401/403, other 4xx, and malformed HTTP 200 presence responses fail fast. The standard `/wp-json/.../presence` route gets one `?rest_route=` fallback check; failure gives no permission to disable maintenance, WAF or authentication protections. An upstream block must be repaired by the site's administrator and independently retested.

WP Rocket and Asset CleanUp should not independently perform the same CSS/JS minification, JS combining, font preloading or unused CSS removal. Cache purges use the existing bounded maintenance actions after changes. Skip live performance claims while maintenance mode hides the real page.

## Deliberate exclusions

A request for "all plugin settings" does not mean exposing every option row or every server file. The bridge does not publish SMTP/OAuth/API credentials, security secrets, executable snippet state, backup archives or unrestricted server paths through GitHub. Integrations without a stable public interface remain version-bound until a dedicated allowlist and regression contract are added.
