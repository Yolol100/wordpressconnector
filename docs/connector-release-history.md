# WordPress Connector - Complete historical release notes

## Version 1.22.0

- Recovery snapshots use a validated private per-site sibling root when available, then a validated system temporary root; each signed record pins its typed root and canonical path. Creation fails closed if neither root is safely outside the public document root. Read-only verification never migrates legacy records; only an authorized recovery issue or rollback migrates a valid, unexpired record while preserving its original signed reference. Cleanup retires expired records only after authenticating metadata and safely removing any existing snapshot; missing expired snapshots no longer block a new issue. No `wp-content` fallback is used.
- menu.get treats id as canonical and accepts menu_id as a compatibility alias. Both keys are independently validated as positive IDs before equality checks; malformed values return explicit input errors without PHP array-cast warnings.
- Durable mutation-status coverage explicitly exercises terminal success, pending/unknown, missing, legacy, corrupt, malformed and unauthorized reads. It remains read-only and never authorizes retry.
- Compatibility scope is documented by runtime evidence; untested PHP/database combinations and multisite remain explicitly unclaimed.


Content moved without deletion from the original plugin readme. The WordPress readme keeps a bounded Description and Changelog for plugin directory parsers.

Version 1.20.38 combines first-time connection and explicit full eligible local management approval without a separate local profile step. The initiating native admin nonce and one-use session preserve the exact owner, origin and profile snapshot. Existing or new approved profiles synchronize immediately through a signed announcement with no job lease or native execution; normal cron remains the fallback. No upgrade, page load, read-only reconnect or OAuth refresh grants new permissions. Existing expiry and independent central write/OAuth approval remain in force. The specifically reviewed 1.20.36/1.20.37 to 1.20.38 transition retains only unexpired, exact original approvals whose native action descriptors and current capability/policy still match. The record, epoch, expiry, and action set are never renewed or expanded; every other version transition remains version-bound.

Version 1.20.37 reduces admin visual noise through progressive disclosure. The default overview keeps honest connection status, management status, necessary action and revocation. Counts, action descriptions, native navigation shortcuts and one-time test diagnostics remain accessible on demand. No permission or runtime contract is changed.

Version 1.20.36 replaces the per-action permission editor with a fixed full management profile computed from the current eligible registry. The authenticated owner authorizes the complete profile once, without checkbox selection; the exact connection, owner and descriptor fingerprint remain nonce-bound. The admin page shows registered, eligible and locally approved counts and preserves revocation, signed polling, high-risk policy and native action restrictions. It never grants permissions merely by installing or updating the plugin. The native WordPress React tab and catalog filter components remain the compatibility baseline; the responsive presentation uses scoped layout styles and explicit status text. The public connector-update receipt also binds its modern confirmation fingerprint to the package digest and source commit rather than the installed version alone.

Version 1.20.35 refreshes the private full-action GitHub OIDC runtime's exact workflow SHA pin to the current `main` commit `be22e4a14d3ac0a03483819e43e592fb754d24a0` in `Yolol100/webactueel-wordpress-control-plane`, repository ID `1496408450`. The required `refs/heads/main` and exact `workflow_ref` boundaries remain enforced. This corrects the stale private workflow SHA without weakening signature, audience, replay, administrator-pairing, capability or mutation-confirmation checks. It does not grant new site actions or modify WordPress content.

Version 1.20.34 pins the private full-action GitHub OIDC runtime to the dedicated private repository `Yolol100/webactueel-wordpress-control-plane`, immutable repository ID `1496408450`, exact `main` workflow reference and workflow-file SHA `4337cb9b09da8838daf68a8d0910785a1ad9a1e5`. The previously referenced `Yolol100/Wordpress` repository is public and is removed from private trust. The public connector runtime retains its restrictive action allowlist. This does not add WordPress write grants or enable unattended updates; the private runtime still uses the existing administrator pairing, native WordPress capabilities, action validation, explicit mutation confirmation, idempotency, stale-state checks, readback and rollback.

== Other Notes ==

= Release Notes =

Version 1.20.12 is an **UNPUBLISHED / NO-GO source candidate** based on protected `main` `32e268f386f841aa552572734f936fe0ee4cbea2` after security PR #1392 merged. The candidate only changes plugin version metadata and release notes compared with that source commit. ACDrive is currently reported by Hostinger as having **1.20.10 active (21 November 2026)**; all 60 installed file paths and byte sizes match the GitHub `v1.20.10` source tree, but their file hashes could not be retrieved. An earlier 1.20.11 installation report is therefore **unreconciled**, and no byte-level installed-version equivalence is claimed. Governance PR #1393 is ready for review, with additional P1 hardening proposed, but the protected governance gate still rejects its merge by design. Release publication remains blocked pending verified external staging backup and full restore, negative update/recovery tests, real OAuth 2.1 provider/PKCE/ChatGPT consent and revocation, final exact-main ZIP/SPDX provenance attestation, and separate owner publication approval. A source-branch merge is not a GitHub Release or site update; no production website installation, public 1.20.12 tag, or working direct ChatGPT OAuth pairing is claimed.

Version 1.20.10 prefixes only internal plugin-scope variables and adds narrow per-line PHPCS explanations for deliberate prepared, cache-free database operations that protect mutation locks, replay security and current WooCommerce state. Elementor's external hook names and published Connector hooks remain unchanged; no site has been modified. This documentation is a code-quality remediation, not independent evidence of production backup or rollback.

Version 1.20.9 updates verified compatibility coverage for the WordPress 7.1.4 security patch (including isolated WordPress/MySQL runtime and plugin/theme upgrade and rollback checks), WordPress 7.0.8 legacy support, and stable WooCommerce 11.2.1 with both HPOS and legacy order storage. Elementor 4.3.5 MCP and its older 4.3.4 comparison remain independently tested. This release does not modify existing REST/MCP commands, permission checks, site content, customer installations, or update WordPress/PHP/WooCommerce/Elementor itself. Keep WordPress Core and your hosting PHP security patches current separately.

Version 1.20.8 fixes the WP-CLI actions and doctor helpers by supplying the required request protocol version. Both commands are now covered by a CLI regression contract. This change does not alter REST/MCP behavior, deployment permissions or customer sites.

Version 1.20.7 adds `connector.mutation_status`, a private administrator-only read action to inspect one request ID's sanitized recorded outcome and mutation-lock state without exposing its request or rollback payload. It does not retry or restore the operation. Expired idempotency and rollback cleanup now retains unverified, pending and orphaned recovery evidence. Live websites, customer inventories, backups, staging environments, ChatGPT OAuth and multi-site deployment are unchanged.

Version 1.20.6 makes mutation-lock recovery fail closed. A lock older than ten minutes can be reclaimed only when its original request has a verified, durable completed outcome. A pending request, missing record or legacy lock is never considered finished based on elapsed time alone; administrator reconciliation is required for unresolved locks. No website deployment or hosted OAuth is introduced.

Version 1.20.5 hardens mutations with durable, one-time request reservations before any write. Unknown outcomes remain blocked from automatic replay; verified rollback snapshots are required before reporting rollback availability. Signed GitHub OIDC tokens now use atomic, database-backed replay claims; expired claims can be cleared with the privileged connector.cleanup action. No automatic site deployments, Hostinger restore checks, or direct ChatGPT OAuth are added.

Version 1.20.4 adds optional exact-version pinning to native plugin/theme update actions, preflight checks for changing WordPress update offers and post-upgrade version verification. It adds a non-executing private-site release planner for authorized inventory inputs. This does not enable direct ChatGPT OAuth, build a hosted site registry, publish a GitHub release, or deploy to websites automatically. Live deployments still need real authorization and a working recovery plan.

Version 1.20.0 fixes false Elementor element readback failures by comparing the database with Elementor's normalized save data. It adds a guarded multiple-JSON preview/import for existing pages, posts and supported template types, and a private administrative media.rename operation that preserves old URLs. Bulk operations are permission-gated and compensation is best effort rather than fully atomic; filename renaming creates compatibility copies and intentionally does not rewrite third-party links. Use a backup and staging before installation on production sites.

Version 1.19.20 hardens private Connector request assets against symlink traversal, unsafe permissions and partial file writes; REST storage errors return generic messages without exposing private paths. It also fixes WordPress database readiness/file-modification diagnostics, Elementor MCP callback arity, native update hooks, and WooCommerce variation readback failures. Version 1.19.19 preflights all connector.batch operation schemas, registered WordPress action permissions and public-mode restrictions before the first mutation, then rechecks action-level permissions at execution time. Fingerprints are still checked at execution time because later operations can depend on earlier successful writes; compensation after a runtime failure is best effort, not a database transaction. Native and private administrator connection readiness now reports WordPress capability and server-policy indicators without claiming OAuth, hosting access or a successful live write. No private multi-site registry, automatic site deployment, or self-removal is introduced by this release.

Version 1.19.10 makes existing-file replacements honor WordPress file-modification policies and requires explicit acknowledge_active_content=true for browser-active HTML, JavaScript and CSS replacements, including guarded rollback. Replacement content now receives the same embedded-secret check as file reads; PHP/INC parser validation and existing per-file SHA-256 readback remain. Disposable WordPress/Docker integration tests cover read, write, restore, create and delete. Public GitHub file access is not expanded. These tests do not prove private hosted-site filesystem access.

Version 1.19.9 improves diagnostic categories for verified WordPress connection, version/extension compatibility, site approval, GitHub rate limits, file permissions, plugin installation and readback failures without exposing raw URLs or secrets. On multisite, plugin.list now follows WordPress Core REST visibility: inactive network-only plugins are hidden from site administrators who lack manage_network_plugins, while network administrators and active plugins remain visible. The existing public/private transport gates and plugin management adapters are unchanged. Automated contract and WordPress/Docker tests do not prove a particular hosted site can complete privileged writes or native dashboard upgrades.

Version 1.19.8 restores normal WordPress activation hooks for authenticated plugin activation and verified package installation, verifies official WordPress.org plugin/theme package URL identity before installation, and requires explicit `acknowledge_active_content:true` when creating or deleting HTML/JavaScript/CSS assets. HTML, JavaScript and CSS can affect or execute code in browsers; they are **not** described as inert files. Previously installed packages are not retroactively reactivated. Dedicated tests cover changed package origins, denied asset writes and real WordPress ZIP installation, activation, deactivation and file creation/deletion; live hosting behavior remains environment-specific.


Version 1.19.7 enhances private authenticated WordPress management with official plugin-directory search, per-installed-plugin available update and action eligibility, and guarded creation/deletion of HTML/CSS/JS/text assets under existing plugin and theme directories. File modification must be permitted by WordPress and hosting. PHP, WordPress core, wp-config, secrets, connector runtime, critical manifests and backups cannot be created/deleted via these actions. Every filesystem lifecycle mutation has dry-run, capability checks, SHA-256 verification, readback and site-local rollback. These privileged actions are **not available via public GitHub receipts**; use a separately authorized private REST/MCP session.


Version 1.19.6 simplifies first use: clicking Activate as a WordPress administrator also authorizes the pinned Yolol100 GitHub OIDC workflow for this website; there is no separate initial authorization button. Activation is an administrator action and intentionally grants that trusted workflow site administration privileges. Network-wide or unattended CLI activation does not silently authorize every website; use the WordPress settings page to approve sites that cannot be paired during admin activation. Existing installations are not silently re-paired on upgrades. OIDC issuer, repository claims, permissions, per-action confirmation, readback and rollback remain enforced. The Plugins screen checks validated GitHub releases more frequently and provides a manual Check GitHub update now link; installation still uses verified SHA-256 ZIP downloads. This does not provide push notifications or guarantee a release is available immediately after a GitHub commit.


Version 1.19.5 requires a site-specific WordPress administrator approval before GitHub OIDC can impersonate an administrator on **each** WordPress installation. Approve or revoke this at Settings > WordPress Connector, using a nonce-protected local form. A moved/cloned site needs fresh approval. Authenticated direct REST/MCP remains available without GitHub pairing. The local settings page provides a compatibility preflight. Existing sites will require one-time approval after upgrading; never publish this upgrade without a site administrator ready to approve it.


Version 1.19.4 adds an explicitly bounded public GitHub OIDC action for SEO titles and meta descriptions of published pages, posts and products only, with dry-run, permission checks, fingerprint, readback and rollback. Other private Yoast metadata remains protected.


Version 1.19.0 integrates canonical verified GitHub Releases with the native WordPress Plugins > Update Now workflow. The existing dry-run gated REST self-updater remains available; third-party plugins and public/private connector policies are unchanged. Downloaded update ZIPs retain the current release checksum and package-identity checks; an invalid package prevents Core from starting an upgrade.


Version 1.18.8 supports safely replacing exact redirected links in published Elementor headers and fixing only blog/product category SEO title templates through confirmed, fingerprint-guarded requests. Neither operation allows arbitrary private template exports or broad SEO setting writes.


Version 1.18.7 blocks confirmed public batch mutations unless every nested operation has a valid expected fingerprint from its dry-run. Both the GitHub validator and WordPress runtime enforce this. Existing dry-run behavior and private-run boundaries are preserved.


Version 1.18.6 adds guarded, opt-in Elementor CSS regeneration and accurate provider-completion reporting. GitHub and WordPress authorization, explicit confirmation, fingerprints and site-local privacy boundaries remain unchanged. Regeneration does not itself prove public CSS URLs are reachable; verify affected pages separately.

Version 1.18.5 recognizes the four actual Hostinger plugins (AI, Easy Onboarding, Reach and Tools) as distinct inventory entries with explicit provider-account and security boundaries. It also reports only a presence/absence/unknown state for the saved Joinchat WhatsApp phone number, never the number itself. Provider settings and account connections remain inaccessible through the public GitHub audit. WordPress must-use plugins and drop-ins are counted separately via Core APIs; their names and file paths are never exported, and an unavailable inventory is reported as unknown. No automatic plugin activation, migration, mail sending, checkout changes or provider writes are introduced.

Version 1.18.4 adds a strictly read-only, administrator-gated audit of every installed plugin through the existing integration catalog. Known providers expose only narrowly allowlisted configuration indicators; unmodeled providers remain explicitly inventory-only. Public GitHub requests have an empty payload, require dry-run, and receive fully enumerated secret-free receipts. No arbitrary plugin options, payment secrets, SMTP credentials, login/security configuration, automatic writes or unsupported vendor APIs are exposed. Existing 1.18.3 update lifecycle protection is preserved.

Version 1.18.3 fixes REST self-update lifecycle: it does not attach WordPress Core's browser-only deactivation hook, preserves the active plugin state, verifies activation, and attempts guarded reactivation if an external updater hook deactivated the plugin. A failed reactivation reports an error instead of claiming complete. This does not remotely reactivate a plugin already disabled on another site; use authenticated WP Admin recovery first.

Version 1.18.2 additionally makes provider-owned GTranslate language fields and Yoast organization name/description available under the same trusted GitHub OIDC and manage_options checks. Strict public payloads, preflight fingerprints, sanitized receipts and guarded provider rollback remain mandatory. Arbitrary options, private vendor internals, logo changes and secret fields remain blocked.

Version 1.18.2 introduces an explicit, nonsecret site identity adapter for WordPress title, tagline, IANA timezone and installed English/Dutch locales via trusted GitHub OIDC and WordPress manage_options. All writes require a preflight fingerprint, strict field allowlist, readback and site-local rollback. Generic privileged option access remains blocked in public mode.

Version 1.18.1 adds a narrow public-safe literal-phrase correction for existing published WordPress pages. Changes require an exact preview fingerprint, confirmed match count, edit permission, site-local rollback and sanitized public receipts. Private configuration and other public security restrictions are unchanged.

Version 1.18.0 introduces private read-only discovery of WordPress REST namespaces, route patterns and advertised HTTP methods with bounded pagination and sensitive-route suppression. It also audits registration coverage for declared plugin integration actions and corrects existing Code Snippets and updater documentation. Discovery never grants automatic arbitrary plugin execution. Core connector safeguards, WordPress Abilities/MCP bridge and previous WooCommerce catalogue guards are unchanged.

Version 1.17.19 makes external restore attestation optional for the existing guarded Connector self-updater, at the site owner's request. The existing WordPress Core temporary backup remains required for install/readback failures, with GitHub release identity, checksum verification, plugin permissions, dry-run fingerprint, and confirmation unchanged. There is no guaranteed restore if a fatal error first appears after a successful update. Optional legacy restore_verified values remain accepted but do not gate updates.

Version 1.17.18 explicitly blocks alternate WooCommerce Store API cart/items and batch mutations, and checkout reads that can create draft orders, while preserving product/price read APIs and the guarded Code Snippets provider lifecycle. Existing classic checkout and product purchase guards remain in force. Regressions run against WooCommerce 11.2.1 and Code Snippets 3.10.2.

Version 1.17.17 adds a built-in, fixed WooCommerce catalogue-only preset for the already-installed Code Snippets provider. It exposes only inspect/ensure/guarded rollback, with no caller-controlled PHP, dry-run, exact readback and recovery. Purchasability, cart, classic checkout and WooCommerce Store API ordering are blocked while existing prices can display. Earlier connector actions and site VAT settings remain unchanged.


Version 1.17.16 provides guarded EWWW 8.8.x image-display settings via the plugin's own accessors, with multisite permission checks, dry-run, stale-state protection, readback and rollback. Asset CleanUp 1.4.0.x settings inspection reports stored values only, not verified effective provider state; optimizer writes and legacy optimizer rollback are blocked until a supported provider API is proven. Asset CleanUp cache-maintenance actions remain independent. WP Rocket keeps sole responsibility for Remove Unused CSS.


Version 1.17.14 adds a version-bound GTranslate 5.0.x interface for Dutch/English language selection: default language, visible languages and browser-language detection. Protected by manage_options, exact state fingerprint, dry-run, provider readback and rollback; unrelated paid/translation/widget/domain options remain unchanged.


Version 1.17.13 redacts merchant, bank and provider-specific WooCommerce values in settings inventories by default. Nested payment-gateway and shipping-method settings now expose only explicit safe fields; arbitrary extension values and credential-like settings cannot be read or updated through GitHub. Regression tests verify secret isolation and allowed shipping cost/rollback behavior.


Version 1.17.12 adds critical-gated WooCommerce shipping zone/location, shipping method and tax-rate provisioning. Shipping location edits support exact JSON REST, dry-run and rollback, as do new zone/method/tax-rate creates with changed-state safeguards. New shipping methods are disabled by default. Tax creation has an additional site-only policy gate; no existing resources are deleted by normal actions.


Version 1.17.11 widens provider REST support to all nonsecret WooCommerce core settings with opt-in critical server gate, exact state checks and rollback; adds provider-owned shipping zone, shipping method, tax-rate and payment gateway read/guarded-update actions, including Mollie gateway display settings where available. Payment activation requires a separate local gate and successful sandbox verification. Credentials, irreversible operations and live orders remain inaccessible through GitHub.


Version 1.17.10 adds bounded WooCommerce settings-group and admin tab/subtab discovery, paged admin subtab field inspection, safe settings readback with secret redaction, and capability-guarded updates for a small explicit list of low-risk core display/product-review settings through WooCommerce's REST API. Payment, tax, shipping method, POS and third-party provider settings remain read-only or require dedicated staging-first controls. All writes include dry-run, readback and rollback.


Version 1.17.9 advertises the guarded global Yoast snippet template actions in the installed-plugin capabilities catalog. No new permission surface.


Version 1.17.8 adds capability-guarded global Yoast SEO snippet template read, bounded update and restore for homepage, pages, posts, WooCommerce products and product categories. Changes use a strict field allowlist, dry-run, exact readback and rollback, preserving unrelated provider options.


Version 1.17.7 adds an explicitly non-mutating fast read batch (up to 25 independently authorized reads), safe structured error diagnostics, and a guarded Core temporary-backup path for Connector self-updates. A confirmed update requires `restore_verified=true`, an owner-tested external restore, and normal state/permission gates. WordPress Core's temporary-backup recovery is limited to install/readback failures and does not guarantee post-success rollback.


Version 1.17.4 hardens complex ACF schema creation compensation. If a nested field creation fails after its parent or earlier sub fields were persisted, the connector now tracks the exact created field IDs, removes them in reverse order, verifies cleanup readback and reports compensation failure instead of leaving silent partial schema residue.

Version 1.17.3 adds guarded private/direct ACF schema creation for new field groups and bounded complex fields, including image, relationship, group and repeater structures with nested sub fields. The new routes fail closed on existing ownership conflicts, enforce bounded schemas and location rules, require normal connector confirmation/stale-state handling, verify exact readback and retain rollback definitions. The existing public GitHub ACF text-schema route remains unchanged; complex schema mutation is not public.

Version 1.17.2 adds an exact private GitHub OIDC control-plane trust path for `Yolol100/Wordpress`. The existing public `Yolol100/wordpressconnector` runtime remains restricted to its public-safe allowlist; the private control plane may use the full registered connector action catalog while preserving request confirmation, WordPress capabilities, idempotency, stale-state guards, readback/rollback and bounded asset transport.

Version 1.17.1 hardens the Ability bridge introduced in 1.17.0. Generic delegated reads remain available for client-exposed WordPress Abilities with explicit readonly=true and destructive=false annotations, native validation/permissions, and bounded redacted output. Delegated writes require explicit MCP exposure plus native Elementor Core/Pro callback provenance, an exact provider-ID match and an active canonical plugin root; slugs, categories and annotations alone do not establish mutation trust. Explicit MCP opt-outs are authoritative, delegated writes cannot run inside connector.batch, completed over-budget results become bounded terminal successes, and provider failures after execution starts become stored terminal failures so stable request-ID retries do not blindly execute again.

Version 1.17.0 adds namespace-filtered WordPress Ability discovery and guarded Elementor Ability execution on private/direct authenticated transports. Mutating Ability dry-runs are metadata-only; live calls still require connector confirmation and a stable request ID plus native WordPress/Elementor validation, permissions and provider guards.

Version 1.16.1 adds guarded public GitHub-runtime access to WordPress Additional CSS without making full CSS replacement public. It introduces a managed `custom_css.patch` action that upserts or removes one named CSS block, requires dry-run fingerprint protection for live writes, preserves unrelated CSS, verifies exact readback and stores rollback. Public CSS inspection and mutation receipts expose only hashes, byte counts and patch metadata, never the CSS body. The action is restricted to the active theme stylesheet and the WordPress `edit_css` capability.

Version 1.16.0 adds a bounded authenticated MCP endpoint over the existing semantic action registry and Runner. It supports modern 2026-07-28 discovery plus the legacy 2025-11-25 initialize flow, exposes only action discovery, runtime discovery and semantic execution tools, defaults execution to dry-run and requires confirm=true plus an explicit stable request_id for real writes. MCP reuses the existing WordPress/OIDC authorization, capabilities, stale-state, idempotency, readback and rollback controls and adds no generic shell, SQL or unrestricted proxy primitive.

WordPress Connector is the canonical single-plugin bridge for WordPress posts/pages/CPTs, Gutenberg, Elementor, WooCommerce, ACF, Yoast SEO, media, terms, menus, options, WordPress Additional CSS, controlled filesystem access and controlled system actions.

Version 1.15.11 allows guarded public overwrite only for the already-installed Webactueel Mailbox Bridge. The request remains checksum-, identity- and dry-run-fingerprint-gated, network-wide install remains forbidden, and all other public plugin overwrites remain blocked.

Version 1.15.10 closes the remaining WooCommerce order-read compatibility gap with bounded stock CPT/HPOS item queries across pre-11.1 and current WooCommerce, declares HPOS compatibility, and makes ambiguous WordPress Ability annotations fail closed. CI now includes real MySQL-backed WordPress/WooCommerce runtime coverage for the supported storage paths.

Version 1.15.9 allows the existing plugin.install_package action through public GitHub runtime only for publishable ZIPs with exact SHA-256 and plugin identity, overwrite:false, network_wide:false, explicit activation intent and a required dry-run fingerprint before confirmation. Public receipts remain sanitized and private/confidential packages remain forbidden on public request branches.

Version 1.15.8 adds bounded WooCommerce customer, shipping-zone and tax catalog reads, with WooCommerce capability checks and sensitive-data opt-ins. Shipping zones and tax rates use paginated fixed queries and return bounded geographic restrictions with counts and truncation evidence. Order summaries omit customer identifiers and line-item details by default, validate sensitive identifiers strictly, and load at most 50 individual-order line items through the active WooCommerce data-store boundary with fail-closed fallback when bounded item-ID access is unavailable. REST-exposed read-only WordPress Ability results redact credential-shaped fields and are capped at 10,000 values, 20 levels and 256 KiB; Ability discovery is paginated to 10 descriptors per page, omits over-budget schemas and caps each page at 256 KiB.

Version 1.15.7 adds a guarded emergency user-password reset action for incident response. It rotates the password server-side, revokes all sessions, creates a fresh reset key, sends a dedicated security reset link, never returns secret material, and remains blocked from public-repository runtime.

Version 1.15.6 makes Asset CleanUp cache verification version-tolerant by planting a short-lived `wpacu_css_*` sentinel transient and requiring Asset CleanUp's own cache-clear routine to remove it.

Version 1.15.5 aligns Asset CleanUp cache maintenance with the current 1.4.0.6 runtime: it uses the plugin's own namespace-to-classes autoload contract during REST/OIDC requests, calls `clearCache()` when available, and verifies completion through `wpacu_clear_cache_after` plus the plugin's `_last_clear_cache` transient.

Version 1.15.4 fixes Asset CleanUp cache clearing in REST/OIDC requests by loading the plugin's own helper classes needed by its official `clearAllCache()` path before execution. No generic cache-directory deletion is introduced.

Version 1.15.3 adds a bounded WP Rocket fallback: if the normal full-domain purge cannot produce completion evidence in the REST runtime, the connector uses WP Rocket's own full cache-directory purge and verifies its official completion hook.\n\nVersion 1.15.2 hardens the cache-maintenance adapter by accepting WP Rocket's own successful purge return as readback evidence, lazily loading Asset CleanUp's official cache class from its own verified plugin directory during REST requests, and separating provider versions from the receipt schema.\n\nVersion 1.15.1 adds bounded cache maintenance for Elementor, WP Rocket and Asset CleanUp. It exposes read-only availability and an exact one-layer flush action with dry-run fingerprint protection and sanitized readback evidence.\n\nVersion 1.15.0 adds a narrowly bounded `code_snippets.patch` action for one existing Code Snippets PHP record. It permits only exact replacements on a uniquely identified target, requires dry-run fingerprint protection for public writes, preserves snippet metadata and activation state, verifies exact readback and stores a guarded rollback without exposing snippet source in public receipts.\n\nVersion 1.14.9 adds a narrowly bounded `portfolio.case_text_update` action for portfolio intro, problem and solution copy on standard posts, including unpublished targets. It is fingerprint-gated for writes, exact-readback verified and rollbackable without exposing draft content in public receipts.\n\nVersion 1.14.8 extends the guarded public ACF editorial route to existing `text`, `textarea` and `wysiwyg` fields that belong to an applicable field group on a published editable post. Multiline/WYSIWYG values remain plain-text only in public-repository mode, keep the existing 1000-byte limit, and retain capability, field-key, stale-state, readback and rollback boundaries.

Version 1.14.7 makes the public sanitized receipt builder self-contained so trusted executors no longer depend on a separately materialized legacy helper. Existing receipt contracts, including connector self-update and bounded portfolio-stat evidence, remain preserved and are covered by an isolated workspace regression test.

Version 1.14.6 fixes the public GitHub trusted-workspace packaging regression introduced in 1.14.5 by provisioning the preserved legacy validator alongside the portfolio-specific validator in every affected request and executor workflow. It adds isolated trusted-workspace regression coverage for portfolio dry/live gating and existing public post, ACF, Elementor, rollback and connector-update routes.

Version 1.14.5 aligns the public GitHub transport prefilter with the guarded portfolio-stat runtime introduced in 1.14.4. A bounded `acf.portfolio_stats_update` dry-run can now reach Runner admission without `confirm=true`; the transport independently enforces the fixed eight-field allowlist and requires an expected fingerprint plus confirmation for live writes. All non-portfolio public request validation continues through the preserved legacy validator unchanged.

Version 1.14.4 hardens the dedicated portfolio-stat action introduced in 1.14.3. Public GitHub execution now uses Runner-level payload admission instead of the self-update-only `public_repository_safe` bypass, confirmed writes require the fingerprint from the preceding dry-run, unpublished portfolio rollbacks use the same bounded action and exact readback, failed-write compensation is readback-verified, and sanitized receipts expose deterministic before/after fingerprints plus mutation readback and rollback evidence without exposing field values.

Version 1.14.3 adds a dedicated, narrowly bounded `acf.portfolio_stats_update` action for the eight existing portfolio-stat text fields on standard WordPress posts, including draft, pending, private, future and password-protected published targets. It does not relax generic public post reads or generic `acf.update`: the action requires edit capability, an applicable ACF field group, exact allowlisted field names, text-only values, confirmation for writes and exact readback, with immediate compensation if a write/readback fails.

Version 1.14.2 fixes the guarded public-runtime contract for post-targeted ACF updates and rollback. Public `acf.update` remains privileged by default, but the runtime may admit only a narrowly validated existing text-field update on one published editable post; rollback snapshots now retain their source/public provenance so public rollback cannot cross into unrelated privileged snapshots.

Version 1.14.1 fixes ACF schema text-field creation so top-level fields use the field group's persistent numeric parent ID, verifies readback against that parent and safely recovers an orphaned generated text field left by an interrupted 1.14.0 schema write.

Version 1.14.0 adds narrowly bounded public-runtime Elementor inspection/settings patching and controlled ACF text-field schema creation for verified public targets. Confirmed writes remain fingerprint-gated, sanitized receipts expose only bounded evidence, and rollback is retained for supported mutations.

Version 1.13.0 made the guarded GitHub runtime zero-config after plugin activation. The WordPress admin no longer requires connector checkboxes, GitHub site variables, WordPress usernames or Application Passwords for the canonical GitHub path. The trusted GitHub Actions executor requests a short-lived GitHub OIDC token and WordPress validates its signature, audience, repository identity, owner identity, main-branch workflow identity, runner environment, validity window and replay identifier before execution.

A minimal HTTPS presence endpoint allows a known site URL to prove that the connector is installed without exposing WordPress content. The target site URL travels with the temporary runtime request and is validated before execution. GitHub cannot securely enumerate arbitrary unknown websites merely because a plugin was installed; global site discovery requires a separate authenticated registry and is intentionally not simulated with public crawling or leaked site lists.

Mutation safety remains request-scoped: real writes require confirm=true; stale-state fingerprints/tokens remain available; mutations remain idempotent and serialized; supported changes retain exact readback and rollback. Public post-targeted ACF writes are additionally limited to existing ACF text, textarea or WYSIWYG fields whose field groups apply to the selected published post. Public textarea/WYSIWYG values must remain plain text without HTML markup, and public rollback is limited to snapshots created by the guarded public runtime itself. Optional WPCONNECTOR_ALLOW_* constants or environment variables can still disable execution classes server-side without requiring WordPress admin setup.

Public GitHub repositories remain deliberately restricted. Public runtime branches may only use the explicit public-safe action contract, sensitive actions stay blocked, full WordPress responses are never persisted publicly, and only sanitized receipts are written back.

Elementor writes use Elementor's document save API for element data and page settings, followed by readback verification. The connector exposes active Elementor capability/usage inventory plus complete V3 Form and V4 Atomic Form inspection/upsert with runtime-schema validation and rollback. Elementor-built pages and posts get an "Export Elementor JSON" row action in WordPress admin; saved templates keep Elementor's native export action, with a connector fallback when that action is unavailable. Pages, posts and saved templates also get an "Import Elementor JSON" action for replacing the target Elementor structure and page settings through the same verified document-save/rollback path.

WordPress Additional CSS can be read and replaced through WordPress core Custom CSS APIs. Writes are bounded, privileged, support stale-state guards, verify exact readback and store a rollback snapshot.

Custom or private plugin ZIPs can be uploaded through the authenticated REST asset endpoint and installed or overwritten through `plugin.install_package`. Packages require a matching SHA-256 checksum and exact plugin identity and are checked for size limits, unsafe paths, symlinks and archive expansion before WordPress Plugin_Upgrader receives them. The generic package action cannot replace the connector itself. Private plugin ZIPs must not be placed on a public GitHub request branch; use direct authenticated REST or a private transport for those packages.

From 1.12.0 onward, `connector.update.check` and `connector.update.apply` provide a dedicated connector self-update route. It is pinned to canonical release assets from `Yolol100/wordpressconnector`, downloads only the canonical package/checksum/SBOM set, verifies GitHub asset digests, checksum bytes, SHA-256 and ZIP identity before overwrite, and performs exact version readback. From 1.12.2 onward these two canonical self-update actions may also run through the guarded public GitHub runtime: the public request must use an empty payload, a dry-run is required to obtain the current fingerprint, and a confirmed apply must carry that fingerprint. Sanitized receipts expose only safe version/integrity evidence. Connector self-updates are intentionally non-rollbackable, so staging remains the preferred first target.

Installations that predate the self-update actions cannot bootstrap themselves through those actions. Such installations require one manual upgrade to a release that contains the updater before future updates can use the automated route.

`system.doctor` reports the universal WordPress runtime as healthy when WordPress bootstrap and database access are available. WP-CLI remains a separate informational capability because authenticated REST is the canonical remote transport and local WP-CLI is optional recovery tooling.

Local WP-CLI commands remain available for host-local diagnostics and recovery.

== Security ==

REST endpoints require HTTPS. The canonical GitHub runtime uses short-lived GitHub Actions OIDC authentication bound to the canonical repository and workflow; ordinary authenticated WordPress administrators remain supported for direct REST access. The connector exposes no generic shell, arbitrary SQL, eval or unrestricted filesystem endpoint.

Confirmed writes still require request confirmation. Sensitive actions require explicit request confirmation and are blocked in public-repository mode. Privileged/system/filesystem action classes can be disabled server-side through WPCONNECTOR_ALLOW_* constants or environment variables. Public GitHub transport never persists full WordPress responses and never permits sensitive actions. The bounded public ACF exception is evaluated dynamically against the exact published post, existing ACF textual-field identity (`text`, `textarea` or `wysiwyg`), applicable field group and edit capability; textarea/WYSIWYG updates are plain-text only in public-repository mode, and the broad privileged ACF action remains blocked outside that bounded case. The dedicated portfolio-stat action is separately limited to the standard `post` type, five normal content statuses, the eight `portfolio_stat_*` text fields and exact readback; public execution is admitted only after payload validation and confirmed writes require the preceding dry-run fingerprint. It does not make unpublished post content readable.

Do not commit credentials, passwords, private plugin ZIPs, payment data, patient/medical records or other sensitive production records to GitHub.

== Changelog ==

= 1.20.3 =
* Verify WordPress edit_post capabilities for media assignment, updates, regeneration and attachment-parent changes; require theme/site settings permissions for logo and icon mutations.
* Fix featured-image replacement when the prior thumbnail is empty and verify idempotent assignments and rollback readback.
* Keep copied image files when metadata rollback readback cannot be proven, rather than deleting files that WordPress might still reference.
* Recognize known Elementor JSON export filename suffixes when safely matching the exact existing post type and slug; never guess unfamiliar suffixes.
* Report potentially modified in-flight Elementor documents separately from completed items during failed bulk imports.
* Add source contracts and isolated WordPress/Elementor regression coverage for these critical paths.

= 1.20.2 =
* Verify Elementor page template setting against _wp_page_template instead of regular page settings; retain strict checks for other settings.
* Include the stored WordPress page template in Elementor document snapshots so an import rollback can restore the previous layout.
* Test existing Elementor page template import and verified rollback on disposable WordPress runtime.

= 1.20.1 =
* Fix existing Elementor page/post/template replacement readback: compare persisted data against Elementor-normalized save output instead of original JSON, preventing false import rollbacks.
* Add an installed-Elementor regression that replaces a populated existing document with unnnormalized input and confirms the saved content.

= 1.20.0 =
* Compare persisted Elementor elements with Elementor's normalized after_save output, retaining strict verification and rollback.
* Add an administrator-only multi-JSON import preview that maps to exact existing slugs and post types, checks target IDs and fingerprints, and requires explicit confirmation.
* Block ambiguous, duplicate, wrong-type or non-Elementor targets; share the connector mutation lock and attempt verified compensation of earlier completed items if a later file fails.
* Add a guarded media.rename action with dry-run, WordPress metadata readback, collision checks and legacy URL compatibility copies; unsupported image layouts fail closed.
* Add WordPress/Elementor and media runtime regression tests. Site-specific staging validation remains required.

= 1.19.20 =
* Reject symlink traversal in private request asset paths, roots and cleanup; fail closed on unsafe file permissions.
* Do not expose server filesystem paths in private asset REST error responses; log failed cleanup with a fixed, non-sensitive message.
* Require complete same-directory atomic JSON writes with rollback-safe temporary-file cleanup.
* Fix system.doctor protected wpdb readiness and consistent WordPress file-modification policy reporting.
* Correct Elementor MCP guard callback arity and WordPress native update-action return contract.
* Validate WooCommerce variation product type on post-save readback to avoid errors from missing or incorrect products.
* Prepare WooCommerce shipping and tax table identifiers using the WordPress 6.2+ %i identifier placeholder, with PHP and real WooCommerce regressions.
* Add focused regressions and retain GitHub OIDC authorization, write permissions and release gates.

= 1.19.19 =
* Preflight operation schemas, permissions and public-repository restrictions before connector.batch mutation begins.
* Add site-scoped dry-run and execution-time permission verification while retaining stale-state fingerprints and best-effort rollback.
* Improve WordPress Connector read-only administrator connection readiness and optional backup provider detection without claiming a verified restore.

= 1.19.18 =
* Compare current OpenAI OAuth requirements and WordPress/Elementor/WooCommerce/MainWP/WP Umbrella MCP management patterns in a comprehensive evidence-backed repository report.
* Add a one-click authenticated WordPress-browser MCP connection test and credential-free copy endpoint control under Settings > WordPress Connector.
* Verify modern MCP server/discover with the signed-in WordPress REST nonce. Report blocked REST/headers/WAF without pretending that ChatGPT OAuth or a complete backup has been verified.
* Exercise admin-only behavior, successful/denied/WAF JavaScript states, no credential transport, and real WordPress admin rendering/enqueue behavior.
* Preserve existing permissions, confirmation and backup limits; OAuth account linking and external full-site staging restore still require separately verified providers and consent.

= 1.19.17 =
* Add an administrator-only ChatGPT connection and full-site recovery setup guide under Settings > WordPress Connector.
* Add private read-only connector.setup.inspect to report WordPress HTTPS/pairing evidence and detect a small set of active backup plugins without exporting credentials.
* Fail closed: no backup, offsite copy, staging restore, GitHub OIDC execution or OAuth account authorization is marked verified merely because a plugin or setting exists.
* No automatic credentials, OAuth issuer, host accounts, backup archives, database exports, restores or new write permissions are created.
* Add isolated privacy/permission/negative tests and real WordPress admin-page/Docker tests. Existing GitHub actions are unchanged.

= 1.19.16 =
* Add private, native WordPress Site Editor template/template-part inventory, inspection and opt-in updates of already customized active-theme templates.
* Restrict template writes to exact IDs, WordPress permissions, dry-run fingerprints, confirmation and a default-off server flag; verify changes and stored rollback via Core REST.
* Expose read-only active-theme Global Styles inspection; arbitrary theme.json, file-backed template edits and direct server access remain unsupported.
* Cover negative inputs, permissions and rollback with PHP contracts plus disposable native WordPress Docker CRUD/restore checks. Live deployment and ChatGPT OAuth are still separate gates.

= 1.19.15 =
* Add standards-based MCP resources/list, resources/read, prompts/list and prompts/get without duplicating the semantic WordPress action model.
* Expose only two fixed, authenticated safety/integration text resources and two safe user-selectable prompt templates; no secrets, arbitrary resource URI fetching, second write API or new site access.
* Preserve modern MCP 2026-07-28 cacheScope=private and legacy 2025-11-25 compatibility. Reject forged resource URIs, unknown prompt arguments, stale cursors and mismatched MCP headers.
* Extend contract and isolated real-WordPress Docker tests for resources/prompts, authentication and no-side-effect boundaries. Direct ChatGPT OAuth remains a separate, unimplemented task.

= 1.19.14 =
* Verify activation and deletion of themes with strict WordPress readback rather than assuming success.
* Add an explicit HTTPS-only, signed-in administrator consent button for generating one WordPress Application Password for approved direct REST/MCP clients; no password is stored in GitHub, and ChatGPT OAuth remains a separate connection requirement.
* Prepare inactive-theme ZIP overwrite with verified package identity, WordPress temporary backup and failure recovery. Server-side WPCONNECTOR_ALLOW_THEME_PACKAGE_REPLACE is OFF by default. Do not enable without a tested external backup and staging acceptance.
* Allow operator-approved, non-destructive third-party native Abilities from exact active plugin providers on private authenticated transports only; disabled by default and blocked from public GitHub mode.
* Validate combined changes with PHP, plugin, WordPress/WooCommerce and Docker theme recovery tests; no live-site deployment is implied.

= 1.19.13 =
Add guarded theme ZIP new installation through public owner-authorized OIDC with exact ZIP checksum and style.css/theme identity validation, dry-run fingerprint and confirm=true. Theme overwrites and arbitrary theme/plugin deletion remain excluded from public transport. Existing private-only file changes, plugin/theme management and backups remain subject to their own security permissions. Fix OIDC regression test error expectation. Require WordPress runtime verification before publishing or deploying.

= 1.19.12 =
Permit the canonical pinned wordpressconnector GitHub Actions OIDC workflow in both signed public and signed private repository visibility modes. Existing public request allowlist, private permission checks, explicit confirmation, idempotency, replay protection, stale-state and rollback boundaries remain in force. Private GitHub repositories require private Actions allowance and cannot assume public GitHub Releases are accessible to the WordPress updater. Deploy only after CI and site-level acceptance.

= 1.19.11 =
Recover the original file after failed existing-file writes or readback verification, verify the restored SHA-256, and keep the operation failed. Report when manual recovery is required.

= 1.19.3 =
Fix the public Yoast product SEO title/description template execution gate to match the four-field GitHub validator and Yoast adapter. Preserve read-only inspection, explicit dry-run fingerprint, scope-limited writes and rollback safeguards. Add a direct runtime boundary regression test across supported PHP versions.


= 1.19.2 =
Expand Yoast SEO integration with private guarded WordPress Abilities for metadata and analysis on supported versions (WP >=6.9, Yoast >=28.6). The public GitHub OIDC route can now inspect/patch strictly allowlisted global product SEO title and description templates, in addition to taxonomy titles. Permissions, dry-run fingerprint, rollback/readback and private/public transport boundaries remain in place. Premium and license-gated Yoast features are not automatically exposed.


= 1.19.1 =
* Expand the existing privately authorized Yoast text-template allowlist: category/tag archive descriptions, author/date/search/404 titles and descriptions, and content-type/taxonomy/social metadata templates and bounded breadcrumb labels based on documented Yoast option names. Do not expose credentials or broad arbitrary settings.
* Test private read/dry-run/write/rollback and ensure the public GitHub route still exposes only the two permitted taxonomy title fields.
* Add an explicitly private-only typed Yoast feature/advanced-toggle adapter, limiting writes to one option group and requiring acknowledgement for sitemap/indexability/Schema changes; provider readback and guarded rollback remain mandatory.
* Keep role checks, confirmation, fingerprints and existing plugin action boundaries unchanged.


= 1.19.0 =
* Register a native WordPress Update URI and release-response hook for WordPress Connector only.
* Verify canonical GitHub ZIP checksums, release digest, package identity and version before native Core plugin upgrades.
* Reuse existing verified-package code for both native and connector self-updates; preserve WordPress Core temporary-backup behavior and manual update intent.


= 1.18.9 =
* Add a read-only, restricted Elementor header link preflight diagnostic with non-sensitive eligibility and exact-match counts.
* Preserve existing authenticated permission checks and avoid exporting template settings or full document JSON in public GitHub receipts.


= 1.18.8 =
* Add guarded same-site Elementor header Icon List URL replacements with exact stale-state checks and provider readback.
* Add narrowly scoped public Yoast taxonomy-title inspection and updates for category and product category templates.
* Maintain all OIDC, WordPress permission, preview, confirmation and privacy gates.


= 1.18.7 =
* Require exact per-operation SHA-256 fingerprints for confirmed public connector.batch writes, in transport validation and WordPress runtime.
* Preserve private/direct batch behavior and the existing public dry-run.


= 1.18.6 =
* Add opt-in Elementor generated CSS regeneration after successful cache clear, with provider completion verification.
* Clarify provider-only cache readback and retain all authentication, approval and stale-state checks.
* Validate regeneration as an Elementor-only boolean in public transport and runtime.


= 1.17.16 =
* Fail closed on Asset CleanUp optimizer writes until effective provider readback is verified.
* Use EWWW provider-aware option accessors, guard network permissions and normalise boolean requests.
* Correct optimizer capability advertisement and canonical REST/MCP state-token handoff.



= 1.17.4 =
* Track every persisted node during complex ACF field-tree creation so mid-tree failures can be compensated exactly.
* Delete created nodes in reverse order, verify readback and surface compensation failures.
* Add failure-injection runtime coverage proving no parent/subfield residue remains after a nested creation error.

= 1.17.3 =
* Add private/direct `acf.schema.ensure_fields` and `acf.schema.remove_fields` for bounded complex fields in existing field groups.
* Add private/direct `acf.schema.create_field_group` and `acf.schema.delete_field_group` with exact schema ownership/readback guards and rollback.
* Support text, textarea, number, email, URL, image, relationship, group and repeater schemas with bounded nested sub fields and location rules.
* Keep complex schema actions outside the public GitHub allowlist and preserve the existing public text-field schema contract.

= 1.17.2 =
* Trust the exact private `Yolol100/Wordpress` GitHub OIDC executor in addition to the canonical public runtime.
* Keep public-repository restrictions unchanged while private runtime execution can reach the full registered action catalog subject to normal connector security gates.
* Add OIDC regression coverage for repository identity, workflow identity and visibility separation.

= 1.17.1 =
* Keep generic delegated reads compatible with client-exposed WordPress Abilities that explicitly declare readonly=true and destructive=false, while requiring verified active Elementor Core/Pro callback provenance, native execute_guarded and an exact provider-ID match for delegated writes; third-party mutation spoofing remains non-executable.
* Treat explicit `mcp.public=false` as an authoritative discovery/execution opt-out even when `show_in_rest=true`.
* Convert completed over-budget Elementor mutations to bounded terminal successes and provider exceptions/`WP_Error` outcomes to stored terminal failures, preserving stable request-ID idempotency on retry.
* Block delegated Ability mutations inside `connector.batch` because they have no Connector rollback/compensation guarantee.
* Add real WordPress 6.9 Abilities and WordPress 7.1 + Elementor 4.3.4 controlled-runtime coverage, including native read, disposable create-page mutation/readback, spoof rejection and replay.
* Keep delegated Ability writes blocked from public GitHub runtime and preserve native WordPress/Elementor validation, permissions and provider guards.

= 1.17.0 =
* Add `wordpress.ability.execute` for explicitly annotated, client-exposed mutating WordPress Abilities on private/direct authenticated transports.
* Add namespace-filtered Ability discovery so `elementor/*` can expose native Atomic/V4 capabilities without duplicating Elementor business logic.
* Respect an explicit provider `mcp.public=false` execution gate even when the Ability is otherwise REST-exposed.
* Keep mutating Ability dry-run metadata-only; real execution requires normal connector confirmation/idempotency plus native schema, permission and provider guards.
* Keep generic Ability writes out of public GitHub runtime and report no fabricated rollback support.
* Extend contract coverage for Elementor-like non-destructive and destructive Ability execution, namespace filtering, MCP disablement and output redaction.

= 1.16.3 =
* Route Asset CleanUp cache purges from REST execution through a short-lived, single-use internal admin-post loopback so Asset CleanUp Lite loads in its supported non-REST context.
* Protect the loopback with a 256-bit random bearer token stored only as a short-lived SHA-256 transient and consumed before execution.
* Keep cache authorization in the connector policy while using Asset CleanUp's own clearCache completion signals for readback verification.

= 1.16.2 =
* Fix Asset CleanUp cache-flush verification to rely on the plugin's own completion hook and last-clear transient instead of a connector-owned sentinel, preventing false-negative flush failures.

= 1.16.1 =
* Add guarded `custom_css.inspect` and managed `custom_css.patch` support to the public GitHub runtime while keeping full `custom_css.update` off the public allowlist.
* Restrict public CSS actions to the active theme and the WordPress `edit_css` capability.
* Require dry-run fingerprint protection for confirmed CSS patch writes, exact readback and rollback.
* Sanitize public CSS receipts to hashes, byte counts and patch metadata only; never persist CSS bodies.
* Update the WordPress 7.1 runtime matrix to 7.1.3.

= 1.16.0 =
* Add an authenticated native MCP endpoint at /wp-json/webactueel-wordpress-connector/v1/mcp as a thin transport over the existing Registry and Runner.
* Support MCP 2026-07-28 server/discover plus the legacy 2025-11-25 initialize flow with bounded tools/list and tools/call handling.
* Expose only action discovery, runtime discovery and semantic connector execution; preserve WordPress/OIDC authorization and all existing policy/capability gates.
* Keep MCP execution dry-run by default and require confirm=true plus an explicit stable request_id for real writes.
* Add fail-closed modern header/metadata validation and controlled-runtime contract coverage.

= 1.15.11 =
* Allow guarded public overwrite only for `webactueel-mailbox-bridge/webactueel-mailbox-bridge.php` with exact SHA/plugin identity and prior dry-run fingerprint; keep all other public plugin overwrites blocked.

= 1.15.10 =
* Bound core WooCommerce line-item reads with COUNT plus LIMIT 50 for both legacy CPT and HPOS stores, including WooCommerce releases before get_item_ids() existed.
* Fail closed for unknown custom order data stores instead of bypassing their storage contract.
* Declare HPOS compatibility and add MySQL-backed WordPress/WooCommerce runtime CI for legacy and HPOS modes.
* Require WordPress Abilities to declare both readonly=true and destructive=false, and cap discovery at 10,000 registered abilities.

= 1.15.9 =
* Allow guarded public plugin package installation only for publishable, checksum-pinned packages with exact identity, no overwrite/network-wide install, explicit activation intent and prior dry-run fingerprint.

= 1.15.8 =
* Add bounded WooCommerce customer, shipping-zone and tax-class/tax-rate reads with explicit management capability requirements and bounded tax-rate location details.
* Paginate shipping zones and cap each zone's geographic locations; include the default zone at the end of the list and reject noncanonical zone IDs.
* Include the default shipping zone in zone discovery and support subscriber accounts plus customer roles with WooCommerce order history.
* Keep order list summaries free of customer identifiers and line-item details; cap single-order line items at 50 and accept either WooCommerce order-status form.
* Redact credential-shaped values from REST-exposed read-only WordPress Ability results.
* Add isolated WooCommerce read contracts and keep the plugin header and stable tag aligned at 1.15.8.

= 1.15.7 =
* Add `user.force_password_reset` as a sensitive, privileged, confirmed mutation for incident response.
* Rotate the password server-side, revoke all sessions, generate a fresh reset key and send a dedicated security reset link without exposing password or reset-key material.
* Keep the action blocked from public-repository runtime and cover the flow with a regression contract that forbids the normal `retrieve_password()` email path after rotation.

= 1.15.6 =
* Verify Asset CleanUp clearing with a short-lived `wpacu_css_*` sentinel transient removed by the provider-owned cache clear.
* Retain the existing hook/marker evidence as a compatibility fallback and clean the sentinel if verification fails.

= 1.15.5 =
* Align Asset CleanUp REST cache maintenance with the current plugin autoload convention instead of hardcoding legacy helper paths.
* Prefer the current `OptimizeCommon::clearCache()` API, retain legacy `clearAllCache()` fallback, and verify execution through Asset CleanUp's completion hook plus last-clear transient.
* Keep the integration bounded to Asset CleanUp's own classes and cache API; no generic filesystem delete is added.

= 1.15.4 =
* Load Asset CleanUp `Misc`, `Tools`, CSS/JS optimizer and plugin helper classes from its verified plugin root when REST requests do not preload them.
* Keep execution on Asset CleanUp's own `OptimizeCommon::clearAllCache()` API and retain JSON-cache verification; no generic filesystem deletion is added.

= 1.15.3 =
* If `rocket_clean_domain()` cannot provide completion evidence in the REST runtime, fall back only to WP Rocket's own `rocket_clean_cache_dir()` API.
* Verify the fallback with WP Rocket's `after_rocket_clean_cache_dir` completion hook and keep the action bounded to the WP Rocket cache layer.
* Preserve dry-run fingerprint protection, public receipt minimization and all existing cache-maintenance contracts.

= 1.15.2 =
* Accept WP Rocket's successful `rocket_clean_domain()` return or its completion hook as bounded purge verification.
* Load Asset CleanUp's official `OptimizeCommon` cache class from its verified plugin directory when REST requests do not preload it.
* Preserve public receipt schema version and expose cache plugin versions as `provider_version`.

= 1.15.1 =
* Add bounded cache capability discovery and one-layer cache flush for Elementor, WP Rocket and Asset CleanUp.
* Require dry-run fingerprint protection for public cache mutations and provider-specific execution verification.
* Keep cache maintenance non-rollbackable and sanitize public receipts to provider/version/layer/readback metadata only.

= 1.15.0 =
* Add bounded `code_snippets.patch` for one existing site-scoped PHP snippet using 1-4 exact replacements and a unique ID or code marker.
* Require dry-run-first fingerprint protection for confirmed public writes, preserve activation/scope/priority metadata, verify exact readback and store a guarded rollback snapshot.
* Keep arbitrary snippet creation/execution, direct public rollback actions and full snippet source out of the public transport/receipt contract.

= 1.14.9 =
* Add bounded `portfolio.case_text_update` for post content plus the fixed `description_1` and `description_2` ACF fields on standard posts, including unpublished portfolio records.
* Require edit capability, allowed status, exact field identity, dry-run fingerprint for confirmed public writes, exact readback and compensating rollback.
* Keep public receipts content-free by exposing only post id, verification state and before/after fingerprints.

= 1.14.8 =
* Extend guarded public `acf.update` to existing ACF `textarea` and `wysiwyg` fields in addition to `text` fields when the field belongs to an applicable group on the published target.
* Keep public multiline/WYSIWYG values plain-text only, bounded to the existing 1000-byte value limit and protected by the existing field-key, capability, stale-state, readback and rollback controls.
* Add regression coverage for allowed textarea/WYSIWYG updates, non-text rejection and HTML-markup rejection.

= 1.14.7 =
* Make `build-public-receipt.php` self-contained so trusted public executors do not require a separately materialized legacy receipt helper.
* Preserve sanitized connector-update, post, ACF, Elementor, rollback, batch and portfolio-stat receipt behavior.
* Add an isolated workspace regression proving connector update-check/apply and portfolio receipts work with only the main receipt builder present.

= 1.14.6 =
* Provision `validate-public-request-legacy.php` alongside the delegated public validator in every affected WordPress and DoctorCura trusted workspace.
* Add isolated trusted-workspace coverage proving bounded portfolio dry/live validation and existing public post, ACF, Elementor, rollback and connector-update routes still validate.
* Keep unsafe public actions fail-closed and retain fingerprint plus confirmation requirements for live portfolio writes.

= 1.14.5 =
* Admit bounded `acf.portfolio_stats_update` dry-runs through the public GitHub transport without requiring mutation confirmation.
* Enforce the exact eight portfolio field keys, positive integer post ID and bounded text values before dispatching the request.
* Require `confirm=true` and the preceding dry-run fingerprint for live portfolio-stat requests at both transport and Runner layers.
* Preserve all non-portfolio public request validation through the existing validator and add transport regression coverage.

= 1.14.4 =
* Route `acf.portfolio_stats_update` through payload-aware Runner admission instead of the self-update-only `public_repository_safe` marker.
* Require confirmed public portfolio-stat writes to carry the exact fingerprint produced by the preceding dry-run.
* Store portfolio-stat rollback snapshots using the same bounded unpublished-capable action and retain guarded compatibility with existing 1.14.3 snapshots.
* Verify immediate compensation by exact readback if a write or post-write readback fails.
* Emit sanitized portfolio-stat receipts with readback status, deterministic before/after fingerprints and rollback availability without exposing ACF values.
* Add end-to-end contract coverage for guarded draft/private writes, fingerprint enforcement, executable public rollback and receipt minimization.

= 1.14.3 =
* Add dedicated `acf.portfolio_stats_update` for the eight existing portfolio-stat ACF text fields on standard WordPress posts, including unpublished targets.
* Keep generic `post.get`, `post.list` and `acf.update` visibility rules unchanged; the exception cannot expose unpublished post content or update arbitrary ACF fields.
* Require target edit capability, a normal content status, applicable ACF field groups, exact allowlisted field names, text-only values and write confirmation.
* Verify exact ACF readback and immediately restore the captured pre-write values if any field write or readback fails.
* Add regression coverage for draft/private success and custom post types, Trash, non-text, wrong-group, non-allowlisted and malformed field failures.

= 1.14.2 =
* Align the public transport and runtime contracts for post-targeted `acf.update` without marking the broad privileged ACF action public-safe.
* Permit only existing ACF text field keys whose field groups apply to the selected published, non-password-protected post and require target edit capability.
* Reject field names, options/user/term targets, non-text fields, secret-like names, unknown payload keys and fields outside the target post's applicable groups.
* Persist rollback source/public provenance and allow guarded public rollback only for eligible snapshots created by the public runtime itself.
* Add regression coverage proving the raw privileged ACF action remains blocked while the bounded runtime exception succeeds and unsafe variants fail closed.

= 1.14.1 =
* Resolve ACF field-group keys to persistent numeric group IDs before creating top-level text fields.
* Verify ACF schema readback and rollback against the persistent parent ID returned by ACF.
* Recover only matching generated orphan text fields with parent 0, while failing closed on conflicting global fields.
* Append newly created/recovered fields with deterministic menu order and add regression coverage for the parent/orphan boundary.

= 1.14.0 =
* Add bounded public-runtime `elementor.inspect` and settings-only `elementor.patch_element` with mandatory fingerprint protection for confirmed writes.
* Add sanitized Elementor receipts that expose only safe element metadata, selected public settings, fingerprints and rollback/readback evidence.
* Add bounded ACF field-group discovery and text-field schema creation for existing field groups that apply to verified public posts.
* Preserve existing ACF fields and values; schema rollback removes only exact fields created by the guarded schema action.
* Add regression coverage for forbidden full-element replacement, widget-type changes, secret-like fields, unsafe identifiers, schema-in-batch attempts and public receipt leakage.

= 1.13.0 =
* Replace long-lived GitHub-to-WordPress Application Password transport with short-lived GitHub Actions OIDC for the canonical GitHub executor.
* Remove normal connector setup checkboxes, GitHub site variables and WordPress credential requirements from the canonical GitHub route.
* Add an HTTPS-only zero-config presence endpoint and validated per-request `site_url` targeting.
* Bind OIDC tokens to the canonical repository, repository/owner IDs, main-branch workflow, GitHub-hosted runner, site-specific audience, validity window and replay protection.
* Preserve public-repository privacy restrictions, request confirmation, WordPress capabilities, stale-state protection, idempotency, readback and rollback.
* Keep optional server-side WPCONNECTOR_ALLOW_* overrides as emergency kill switches without WordPress admin setup.

= 1.12.3 =
* Bind connector self-update to GitHub-provided package/checksum asset SHA-256 digests and require the canonical SPDX SBOM asset before installation.
* Add explicit `update_plugins` and `install_plugins` action capabilities so authorization fails at the registry boundary before deeper lifecycle checks.
* Produce reproducible SPDX 2.3 SBOMs with SHA-1/SHA-256 file checksums and a valid package verification code, while retaining exact ZIP SHA-256 evidence.
* Expand CI across declared PHP 7.4-8.5 support, run the official WordPress Plugin Check action, and keep all third-party actions pinned to full commit SHAs.
* Complete uninstall cleanup for all connector gates, mutation locks, rollback snapshots and idempotency records, including multisite cleanup.
* Remove the one-time self-writing audit migration workflow after use and add regression coverage for the audit hardening boundaries.

= 1.12.2 =
* Add a narrowly marked `public_repository_safe` exception for the two canonical connector self-update actions while keeping sensitive actions blocked and privileged/write/system-update gates mandatory.
* Allow `connector.update.check` and guarded `connector.update.apply` through the public GitHub runtime with empty payloads, dry-run-first fingerprint protection and confirmation for real updates.
* Extend sanitized public receipts with safe connector-version and self-update verification metadata without exposing raw WordPress responses, state tokens, gates or user data.
* Keep `plugin.install_package` blocked in public GitHub runtime so custom/private ZIPs cannot be published through a public request branch.
* Add regression coverage for public self-update allowlisting, stale-state protection, health-data minimization and private-package rejection.

= 1.12.1 =
* Make `system.doctor` treat WP-CLI as optional informational recovery capability instead of a requirement for healthy REST runtime status.
* Finish strict request-identity hardening for rollback request IDs by requiring an absolute regex end boundary.
* Make connector release-contract version checks derive the active release version instead of hardcoding one patch version.

= 1.12.0 =
* Add `connector.update.check` and `connector.update.apply` for a dedicated self-update path from canonical GitHub releases.
* Pin self-updates to `Yolol100/wordpressconnector` release assets and require SHA-256, semantic-version, ZIP path, symlink and exact plugin identity validation before overwrite.
* Add a release workflow that publishes only after successful `Connector CI` on `main`, with package, checksum and reproducible SBOM assets plus provenance attestation.
* Keep self-update behind privileged, write and system-update gates and preserve the generic `plugin.install_package` self-replacement block.

= 1.11.0 =
* Add `plugin.install_package` for verified custom/private plugin ZIP delivery through authenticated REST request assets.
* Require SHA-256 verification, exact expected plugin identity and strict ZIP structure checks before installation or overwrite.
* Keep package operations behind privileged, write and system-update gates and block connector self-replacement.
* Extend the request asset transport with a narrow `plugin-packages/*.zip` allowance while preserving normal media restrictions.

= 1.10.0 =
* Add privileged `custom_css.inspect` and `custom_css.update` actions for WordPress Additional CSS.
* Use WordPress core Custom CSS APIs instead of direct database or filesystem mutation.
* Add a 512 KiB request bound, installed-theme validation, stale-state fingerprint support, exact readback and rollback.
* Align the plugin stable tag with the runtime version and add CI coverage for the Additional CSS contract.

= 1.8.0 =
* Add "Import Elementor JSON" actions for WordPress Pages, Posts and Saved Templates.
* Allow choosing an existing target and uploading a standard Elementor JSON document up to 5 MB.
* Reuse the canonical ElementorAdapter save/readback/automatic-rollback path; no direct `_elementor_data` writes are introduced.
* Keep row-level export limited to Elementor-built Pages/Posts and the existing Saved Templates native/fallback export behavior.
* Continue the Elementorconnector consolidation into this single canonical live plugin.

= 1.7.0 =
* Restore local Elementor JSON download for Elementor-built WordPress pages and posts from their admin list row actions.
* Keep Elementor's native Saved Templates export action and provide a connector fallback for editable `elementor_library` documents when the native row action is unavailable.
* Build downloads from Elementor's document `get_export_data()` API and emit the standard `content`, `page_settings`, `version`, `title` and `type` fields instead of reading raw `_elementor_data`.
* Require the normal WordPress `edit_post` capability plus a per-document nonce for every local download.

= 1.6.0 =
* Add runtime-aware `elementor.form_capabilities` for V3 Form controls/actions and V4 Atomic Form element/prop schemas.
* Add `elementor.form_inspect` for complete V3/V4 form subtree readback.
* Add `elementor.form_upsert` to insert or fully replace one complete V3 Form widget or V4 Atomic Form subtree with schema checks, readback and rollback.
* Validate V3 field IDs and registered submit actions; validate V4 typed props, registered Atomic types, required messages, exactly one submit button and nested-form rejection.
* Add stale-schema fingerprint guards, exact readback verification and automatic full-document rollback on failed writes.

= 1.5.0 =
* Add bounded WP_Filesystem inspection and existing plugin/theme text-file replacement with dedicated gates, checksums, validation, readback and rollback.

= 1.4.0 =
* Add controlled plugin-settings bridge and plugin-specific safe settings adapters.

= 1.3.0 =
* Add read-only `elementor.inventory` with paginated site-wide Elementor document scanning.
* Identify registered widget provenance as Elementor Core, Elementor Pro, plugin add-on, theme or unknown, including available version metadata.
* Count widget usage per document and report widget types that remain in saved Elementor data but are no longer registered.
* Report legacy section/column, container and Atomic element architecture usage per document.

= 1.2.0 =
* Consolidate the active WordPress/Elementor route into one canonical WordPress Connector plugin.
* Add first-class Yoast SEO inspect/update actions with dry-run, fingerprint, readback and rollback support.
* Add Elementor document/widget/element/dynamic-tag/breakpoint capability inventory.
* Add safe WordPress Abilities API catalog discovery without generic ability execution.
* Save Elementor element data and document settings through Elementor's document API instead of direct _elementor_data mutation.
* Add exact Elementor readback checks after create, replace and patch operations.
* Expand the WordPress settings page with the canonical GitHub Actions setup and legacy-bridge migration guidance.

= 1.1.0 =
* Add authenticated HTTPS REST transport using the existing connector action registry.
* Add request-scoped asset upload transport with strict path and size limits.
* Add WordPress-side execution gate settings.
* Switch the default GitHub request workflow to automatically provisioned ubuntu-latest runners.

= 1.0.0 =
* Initial complete connector runtime.

