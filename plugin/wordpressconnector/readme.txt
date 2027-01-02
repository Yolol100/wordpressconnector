=== WordPress Connector ===
Contributors: webactueel
Tags: rest-api, github, automation, elementor, woocommerce
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.23.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Zero-config controlled WordPress automation bridge over authenticated HTTPS REST, native MCP and optional local WP-CLI recovery.

== Description ==

WordPress Connector provides authenticated HTTPS REST, native MCP and optional WP-CLI access to administrator-approved WordPress operations. Supported integrations include Elementor, WooCommerce and SEO tools. Actions use scoped authorization and guarded execution. WordPress Core updates run through the native Core upgrader without a Connector recovery point or backup-provider prerequisite; plugin and theme updates retain their target-bound recovery-point requirements.
Security: HTTPS and administrator permission checks are required for privileged actions. Confirmed writes use guarded authorization and fingerprint checks; the action log records Core updates as non-rollbackable. External full-site backups remain an independent site-owner safety measure, not a precondition for `core.update`. This plugin does not expose a general shell or SQL endpoint.

For full historic release notes and security boundaries, see https://github.com/Yolol100/wordpressconnector/blob/main/docs/connector-release-history.md.

== Installation ==

1. Install the canonical WordPress Connector package from the trusted GitHub release.
2. Activate as a WordPress administrator and approve the exact site for GitHub OIDC if using the GitHub workflow.
3. Check the built-in connection diagnostics and verify HTTPS, capabilities and a tested external restore path before updates.

== Updates ==

WordPress Connector uses the native WordPress plugin updater. It checks the canonical stable GitHub Release for a newer version. On the Plugins screen, use **Check GitHub update now** for an immediate bounded check; WordPress then shows its normal **Update now** action when a newer verified release is available. WordPress Core installs the package through its own upgrader after the Connector verifies the canonical release, GitHub asset SHA-256 digests, the ZIP identity and every packaged file against the protected-main source commit. Drafts, prereleases, raw branch archives, unknown packages and downgrades are rejected.

Background updates are optional. In Plugins, the site administrator can enable **Enable auto-updates** for WordPress Connector only. The Connector never adds itself to WordPress' `auto_update_plugins` selection and never forces an unattended installation. WordPress Core must honour that per-plugin opt-in, cron, filesystem, compatibility and hosting policy. Leave automatic updates disabled until a tested files-and-database backup/restore and a supervised staging update are available.

== Changelog ==

= 1.23.2 =
* Keep central write approval explicit, verify the exact owner grant and origin, distinguish read-only and write-capable connection profiles, and align scoped management discovery without elevating existing read-only tokens.
* Retire the four multisite network-site management actions from the native and central catalogs; preserve site isolation and existing WordPress multisite safeguards.

= 1.23.1 =
* Fix GitHub OIDC authentication for the private control plane: update the pinned workflow SHA to the current main HEAD of Yolol100/webactueel-wordpress-control-plane, restoring private management requests that were rejected with wpconnector_oidc_rejected after the control-plane main branch moved.

= 1.23.0 =
* The wp-admin Connect button now maintains the owner management constants in wp-config.php itself: when a site administrator connects, the plugin ensures WPCONNECTOR_PUBLIC_REPOSITORY is false and WPCONNECTOR_ALLOW_SENSITIVE and WPCONNECTOR_ALLOW_SYSTEM_UPDATES are true, so the full management catalog can be granted with one click and no manual wp-config edit on any site. The write is preceded by a timestamped backup copy, is atomic, is verified by readback, and is idempotent; when the file changed, the settings page asks for one more click because the owner nonce is bound to the exact selection shown. All file operations run on WP_Filesystem_Direct.
* Fix central read discovery for the production-read profile: the gateway now expects the selected profile's own environment instead of a hardcoded staging expectation, so discover no longer fails with INVALID_ARGUMENT for production-read sites.

= 1.22.0 =
* Store verified recovery snapshots in a per-site directory under the canonical system temporary filesystem, and fail closed if that filesystem is inside the detected webroot. WP-CLI subdirectory installs resolve the public root from site_url() and ABSPATH; an explicit WPCONNECTOR_RECOVERY_DOCUMENT_ROOT override is available for non-standard mappings. Existing seven-day recovery records remain restorable from the legacy location; expiry cleanup scans both layouts and removes indexed and unindexed orphan directories before dropping their registration.
* Keep restore and failed-restore quarantine directories beside the target plugin/theme directory, so directory renames remain on the target filesystem when private recovery storage uses a separate mount.
* Make menu.get use id as its canonical key while accepting menu_id as a compatibility alias; conflicting IDs fail closed.
* Validate both menu.get ID keys independently before comparing them; malformed values return explicit input errors without PHP array-cast warnings.
* Expand durable mutation-status verification and document exact PHP, database, server and multisite compatibility limits.

= 1.21.1 =
* Fix WordPress 7.2 admin rendering without Gutenberg: remove Gutenberg-only script dependencies and add the native Heading fallback.

= 1.21.0 =
* Add bounded WordPress administration inspections and guarded settings updates with rollback snapshots.


= 1.20.44 =
* Use the exact reviewed private GitHub Control Plane workflow revision for OIDC authentication. No changes to site permissions.

= 1.20.43 =
* Simplify the management screen to one primary action; keep revocation available under Advanced and preserve all existing capabilities, authorization boundaries, logging and rollback.

= 1.20.42 =
* Complete the one-button staging connection: the WordPress owner approves the full eligible management profile in the same connect action, then continues directly to the exact-site central owner confirmation. Central staging writes remain separately owner-approved, OAuth-scoped, revocable and bound to the staging origin.

= 1.20.41 =
* Fix the central Yoast snippet recovery contract: preview reports guarded recovery without storing a snapshot; execution reports readback only after reading back and comparing the saved values. No new permissions or endpoints.

= 1.20.40 =
* Add a bounded recovery route for one previously verified Yoast snippet update. The original site and action grant, recent verified receipt, exact saved state, and per-request confirmation still apply. Existing exact unexpired owner grants are retained without new rights or extended validity.

= 1.20.39 =
* Improve the existing signed management queue: retain verified minimal receipts after native result expiry and allow a bounded server-side polling interval from 120 to 900 seconds while keeping the 900-second default. Preserve exact unexpired owner grants from reviewed 1.20.36 through 1.20.38 without expanding their actions, renewing expiry or changing credentials. No new management endpoint or action.

= 1.20.38 =
* Combine initial owner connection and the full eligible local management profile in one explicit WordPress action. Bind the profile snapshot to the native nonce, session and callback. Immediately synchronize existing or newly approved profiles using a signed announcement that cannot lease or execute jobs. Keep read-only recovery, independent central write/OAuth approval, expiry and revocation unchanged. Retain only exact, unexpired approvals across the reviewed 1.20.36/1.20.37 upgrade; no new rights or renewed expiry.

= 1.20.37 =
* Simplify the admin overview: show connection and management status with the relevant actions; move inventory counts, detailed rights, duplicate WordPress navigation and diagnostic tools into native disclosures or the existing advanced panel. Preserve visible revocation and active test notices. No change to authorization, action scope, runtime or site settings.

= 1.20.36 =
* Make the full eligible management profile the default: remove individual permission checkboxes, show authorization status and counts, and retain one explicit connection approval and revocation. Refresh the responsive admin interface using native WordPress React controls and accessible status feedback. Exact site, owner, registry descriptor, capability, policy, nonce and expiry guards remain mandatory. No automatic grant on installation or upgrade.

= 1.20.35 =
* Refresh the private GitHub Actions OIDC workflow SHA pin to the current exact `main` commit and preserve the required `refs/heads/main` boundary. The public runtime policy is unchanged. No WordPress content or management grants are changed by this release.

= 1.20.34 =
* Add a dedicated private GitHub Actions OIDC control plane pinned to repository ID 1496408450, the exact trusted executor workflow and immutable workflow SHA 4337cb9b09da8838daf68a8d0910785a1ad9a1e5. Remove the retired public Wordpress repository from private trust. Public runtime restrictions remain unchanged; private actions still enforce WordPress capabilities, confirmation, idempotency, stale-state protection, readback and rollback.


= 1.20.33 =
* Add the owner-only read connection check using the existing pinned signed identity-read grant. Repair a missing native cron event without new enrollment or management consent; expose only bounded status and verify the result in ChatGPT. Existing file and management policies are unchanged.

= 1.20.32 =
* Unpublished staging candidate: one strictly job-bound successor for an expired, never-dispatched temporary TXT test. Preserve the previous record and require fresh, separate owner consent. No general write grants or automatic retry of dispatched jobs.
* Native self-update acceptance: exercise the real Connector GitHub update offer against WordPress Core's `WP_Automatic_Updater`; verify opt-out, per-plugin opt-in, equal-version update-toggle metadata and that the Connector never enables unattended updates itself. Document the existing verified GitHub-release update flow.

= 1.20.31 =
* Candidate only: signed native inventory of builders, filesystem prerequisites, published content, ACF group summaries, catalogue products, plugins and themes, plus bounded title/tagline writes. Separate explicit read/write grants; no live write enablement.
* Unpublished candidate: native standing-management authorization foundation based on the existing action registry. No new remote write endpoints or automatically enabled permissions.

= 1.20.30 =
* Unpublished candidate: expose the actual local reason a separately approved file test is blocked, and check native WordPress and connector write policy before requesting a signed job. No capability or filesystem-policy override, no new permission, and no production deployment.

= 1.20.29 =
* Unpublished candidate: the existing connection screen no longer depends on WordPress's environment label for the separately consented temporary TXT test. The centrally approved exact test origin, signed job, local administrator consent, file guards and cleanup are unchanged. No general write grant or production deployment is authorized.

= 1.20.28 =
* Unpublished staging candidate: one WordPress-native Connector settings screen with central connection, searchable registry catalog, native administration links and advanced recovery. Legacy connection bookmarks redirect to the canonical screen. No changes to existing authorization or live central management scope.

= 1.20.27 =
* Unpublished staging candidate: one separately consented, signed disposable TXT-file roundtrip. The central app requires a dedicated pinned scope and exact staging origin; native WordPress requires explicit staging and a separate owner approval. Existing read-only grants remain unchanged. No public release or production update is authorized.

= 1.20.26 =
* One shared, package-pinned public central-service profile for every installation. No personal or customer website address in connector logic; the same origin-scoped consent and registration apply to every approved HTTPS WordPress site. Existing service identity remains unchanged until a verified service-domain migration. No per-site build or configuration.

= 1.20.25 =
* Unpublished staging candidate: one native Connect action prepares the local key, records explicit site-identity consent, completes existing GitHub owner login with an automatic PKCE browser return, and stores the verified binding for native automatic processing. No registration secrets, proof or binding code to copy.
* Exact independent staging origin approval, one-use signed site proof, current central and local authorization, protected release and live acceptance remain required. No file or write access.

= 1.20.24 =
* Unpublished staging candidate: administrator-only preparation generates and encrypts an independent site signing key locally. No private key is displayed, no consent is implied, existing server key settings remain authoritative and an explicit opt-out blocks setup.
* Local read consent, central verified public site pin, signed enrollment and separate automatic polling approval are still required. No file, write or production grant is added.

= 1.20.23 =
* Release candidate: replaces the fixed outbound pilot site with one shared, independently approved site registry and one signed read-only enrollment, renewal and revocation flow. Optional native WordPress Cron processing is disabled until explicitly configured and approved.
* Restricts outbound operation to the existing site identity projection. No file or write permission, automatic production rollout, live site grant, or public release is implied.

= 1.20.22 =
* Adds a uniform, explicitly administrator-approved read-only connection through the existing central WordPress Connector. Exact site approval, independent consent, HTTPS and revocation remain required. No file or write scope, automatic production authorization, or automatic rollout is enabled.
* Release candidate: public publication, verified recovery, real site enrollment and ChatGPT read acceptance remain separate gates.

= 1.20.21 =
* Add an opt-in, read-only site identity connection through the existing Webactueel WordPress Connector. It remains disabled unless explicitly configured and independently approved.

= 1.20.20 =
* Allows independently consented, read-only production ChatGPT site inspection to retain a valid GitHub Actions authorization when the exact site is explicitly configured. The two approvals are revocable separately. No production authorization or write permissions are enabled by upgrading.

= 1.20.19 =
* Unpublished release candidate: preserve native WordPress auto-update opt-in controls when the installed version matches the latest canonical release. No package is offered for equal or older versions. Existing per-site consent, protected-main package verification and Core updater policies remain authoritative. Automatic rollout, staging restore and release acceptance require separate evidence.

= 1.20.18 =
* OAuth pairing uses read-only scope by default even when optional staging file editing is configured. Only a specific file action can request separate file-scope consent.
* If the WordPress administrator cannot edit plugin/theme files, consent now offers read-only access instead of a 403. A file-editing grant still requires exact staging host, explicit opt-in, separate consent and current WordPress capabilities.
* WordPress dashboard reports actual account-level file-editor eligibility. No WordPress capabilities, file security or production authorization are bypassed.

= 1.20.17 =
* Staging development candidate: clarify ChatGPT custom MCP connection recovery, distinguish ChatGPT browser-configuration errors from WordPress OAuth failures and show separately consented wpconnector:files availability in the WordPress admin screen. Does not create a ChatGPT app browser-configuration URL or alter existing OAuth grants.
* Existing OAuth/file scope enforcement is unchanged. Live ChatGPT relink, file-edit readback and complete restore remain acceptance gates.

= 1.20.16 =
* Development-only, UNPUBLISHED staging candidate: separately consented native ChatGPT OAuth file scope for existing CSS, TXT and Markdown assets inside plugin/theme directories. File edits require an explicit server opt-in, pinned staging origin, WordPress staging environment, administrator capability, write policy, SHA-256 precondition and confirmation; never enable automatically on production.
* WordPress-native React dashboard and WordPress 6.8.13 / PHP 8.4 compatibility coverage. Installation, real staging write/readback and full backup restore require separate acceptance.

= 1.20.13 =
* Development-only, UNPUBLISHED: opt-in WordPress-hosted OAuth authorization server using the verified ChatGPT CIMD identity, S256 PKCE, explicit administrator consent, one-use authorization codes, 15-minute opaque access tokens, rotating refresh tokens, strict resource binding, and owner revocation. Off by default; no production pairing, release or authorization is claimed.

= 1.20.12 =
* **Unpublished / NO-GO candidate.** Version 1.20.12 prepares source metadata above 1.20.10. On 21 November 2026, Hostinger reports ACDrive is running 1.20.10; its 60 files match the `v1.20.10` source paths and sizes, but installed file hashes are unavailable and a previous 1.20.11 report remains unreconciled. Security PR #1392 is merged. Protected governance PR #1393, real staging backup/restore and error tests, ChatGPT OAuth account pairing, final ZIP/SPDX/source attestation and explicit publication approval remain outstanding. No production deployment or published 1.20.12 release is claimed.

= 1.20.10 =
* Prefix internal bootstrap/uninstall globals and document only precisely scoped PHPCS exceptions for intentional atomic/fresh database operations and stable external hooks. No public API changes.

= 1.20.9 =
* Verified compatibility with WordPress 7.1.4 and legacy 7.0.8, WooCommerce 11.2.1 and Elementor 4.3.5. Existing REST/MCP permissions remain unchanged.

= 1.20.8 =
* Fixed missing request protocol version for WP-CLI actions and doctor. Added CLI regression coverage.

= 1.20.7 =
* Added read-only mutation status diagnostics and safer unresolved-state cleanup.

The complete changelog and historical release notes remain in docs/connector-release-history.md.
