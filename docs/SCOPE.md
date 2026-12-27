# Capability scope

The connector covers the editable WordPress object model without becoming an unrestricted remote-code channel.

## Batch mutation safety

`connector.batch` runs up to 25 ordered operations within one authenticated request. Before the first mutation, it validates every operation's shape, registered action-level permissions, public-repository restrictions, and fingerprint/state-token types. It rechecks action-level authorization immediately before each operation; object-level and provider-specific permissions are still checked by the target handler when that operation executes. Delegated WordPress Abilities with no reliable connector compensation contract are not accepted in a batch. The per-operation current-state fingerprint is validated **when that operation executes** so a later operation may depend on an earlier action. The existing compensating rollback is best effort: an operation without a rollback snapshot (for example, an updater) can leave partial changes after a later failure. This is **not** an atomic database transaction, a cross-site deployment, or an authorization bypass. High-risk package/core changes still require external restore verification and a controlled staging workflow.

The private administrator-only `connector.setup.inspect` reports capability and server-policy indicators for plugins, themes, core, options and guarded file operations. They show what current WordPress permission checks allow, not what an externally connected client has proved it can execute. Live write, ChatGPT OAuth, independent backup and hosting access remain separately unverified until tested.

## WordPress Core

Pages, posts, registered custom post types, revisions, trash/restore, registered metadata, taxonomies, classic menus, theme mods, comments, options, network options and WordPress Additional CSS.

Additional CSS is handled through WordPress core `wp_get_custom_css()`, `wp_get_custom_css_post()` and `wp_update_custom_css_post()` APIs. The connector does not write theme stylesheets directly for this feature. Public GitHub runtime may inspect only the active theme and may use `custom_css.patch` to upsert/remove one named managed block; full replacement stays on authenticated private/direct transports. Public receipts never include CSS bodies.

Numeric classic-menu targets are resolved by exact term ID, not Core's fallback to a slug or name. Assigning a nonzero menu to a registered theme location requires that menu to exist; zero (including the existing omitted/null default) unassigns the location. A write reports success only when the resulting location map matches the planned map. Repairs of orphaned numeric assignments explicitly report that rollback is unavailable; malformed existing assignments fail closed.

## Gutenberg

Parse, inspect, replace and patch serialized block trees using WordPress block parsing/serialization while preserving unrelated blocks. A successful replace or patch requires exact stored-content readback and returns `readback_verified=true`. If WordPress rejects or transforms the requested document, the connector does not report success or issue a blind compensating write; inspect the current post and reconcile the outcome before retrying.

## Native Site Editor (block themes)

The private authenticated Connector exposes `site_editor.template.list` and `site_editor.template.inspect` for Core `wp_template` / `wp_template_part` templates, plus `site_editor.global_styles.inspect` for the active block theme. These actions use Core's own `/wp/v2/templates`, `/wp/v2/template-parts` and `/wp/v2/global-styles/themes/{stylesheet}` REST permission checks. They are never allowed over public repository transport.

`site_editor.template.update` modifies only a previously customized template or part belonging to the current theme. Both the WordPress `edit_theme_options` and `edit_post` capabilities, the private authenticated transport, an exact preceding dry-run fingerprint, stable request ID, explicit confirm and the **server-only** `WPCONNECTOR_ALLOW_SITE_EDITOR_WRITES=1` gate are required. Changes use Core REST write/validation, byte-identical readback and a saved rollback. The read-only global styles action does not offer an arbitrary `theme.json` or global styles mutation route. Fresh file-backed templates, active theme ZIP replacement and programmatic theme switching are separate higher-risk workflows. A tested staging backup remains necessary for risky changes.

## Elementor

Inspect/create/replace Elementor documents and patch nested elements by stable Elementor element ID. Elementor page settings, edit mode, template type, Theme Builder conditions, capability inventory and V3/V4 forms are supported through Elementor APIs.

WordPress admin adds:

- **Export Elementor JSON** for Elementor-built Pages and Posts;
- Saved Template native export with connector fallback when Elementor's row action is absent;
- **Export Elementor + Site Parts** for Pages/Posts when Elementor Pro Theme Builder can resolve the active header/footer;
- **Import Elementor JSON** for Pages, Posts and Saved Templates, with explicit replace-existing or create-new-draft behavior.

Imports and connector mutations do not directly write `_elementor_data`.

## WooCommerce

Products, variations, global attributes, taxonomies and coupons use WooCommerce CRUD APIs. Orders support bounded read-only summaries through WooCommerce's order query/CRUD APIs; billing and shipping personal data is omitted by default and can only be requested for an individual order. Individual order line items are capped at 50. For WooCommerce core CPT and HPOS stores, the connector reads a bounded count plus at most 50 IDs from WooCommerce's shared order-item table before hydrating items through WooCommerce; unknown custom order data stores fail closed instead of being bypassed. One WooCommerce customer can be read by ID; contact and address data is omitted by default and requires an explicit per-customer request. Tax classes/rates and shipping zone locations are read-only; shipping method settings are excluded because plugins may place credentials or other secrets there. Order/refund/payment/subscription writes and bulk customer exports remain outside the generic connector surface.

## ACF

Read/update/delete ACF values and inspect field groups through ACF APIs, preserving installed field identity and structure.

Private/direct authenticated transports also support bounded schema creation for new field groups and new fields in existing groups. Supported schema field types are `text`, `textarea`, `number`, `email`, `url`, `image`, `relationship`, `group` and `repeater`, including nested sub fields up to the connector depth/count limits. Existing field groups are never rewritten through this route: ownership conflicts fail closed, confirmed writes use the normal connector stale-state/idempotency contract, exact readback is required, and rollback removes only schema that still matches the connector-created definition. These complex schema actions are not available through the public GitHub runtime.

## Media

List/read/import/update attachment metadata and assign featured images, WooCommerce galleries, Custom Logo and Site Icon. REST asset uploads are bounded and request-scoped.

## Administration

Explicit privileged actions cover users/roles, plugin/theme lifecycle, WordPress core updates, cron, rewrite/cache and multisite management. Software lifecycle actions require the system-update gate.

## Plugin abilities

The WordPress Abilities API catalog discovers client-exposed abilities from installed plugins and themes in bounded pages of at most 10 descriptors. Optional `namespace` filtering lets clients request a focused provider catalog such as `elementor/*`. Oversized schemas are omitted rather than partially returned, each catalog page is capped at 256 KiB, and discovery fails closed above 10,000 registered abilities.

Ability discovery and read execution remain generic and bounded. A read Ability must be client-exposed and explicitly declare `readonly=true` and `destructive=false`; native WordPress input validation and permission callbacks still run, and results remain bounded and recursively redacted. Delegated mutation execution is deliberately provider-authenticated: the Ability must explicitly declare `readonly=false` plus a boolean `destructive`, opt in with `meta.mcp.public=true`, use Elementor's native `execute_guarded` callback, report a provider ID that exactly matches the requested Ability, and resolve that provider callback to a real file inside an active canonical Elementor Core or Elementor Pro plugin root. Names, categories and annotations are not ownership proof by themselves. When `meta.mcp.public` exists it is authoritative for discovery/read exposure too, so `mcp.public=false` stays hidden even if `show_in_rest=true`.

`wordpress.ability.execute` is a private/direct authenticated Elementor mutation route. Connector dry-run reports eligibility/schema only and never invokes provider code. A real mutation still requires the normal connector write contract (`dry_run=false`, `confirm=true`, stable `request_id`), WordPress `manage_options`, provider-native validation/permissions and provider guards. Delegated Ability writes are not allowed inside `connector.batch` because the connector cannot promise compensation/rollback for foreign provider side effects. The bridge does not fabricate rollback or stale-state support. A completed write whose result exceeds output limits becomes a bounded terminal success; a provider exception or `WP_Error` after execution starts becomes a bounded terminal failure stored against the request ID. Either outcome prevents blind retry from re-executing the same mutation.

Native Elementor abilities are reused rather than reimplemented. On a target that actually registers and exposes them this includes the installed runtime's Atomic composition/element editing, global classes and variables, default styles, Components, interactions/resources, dynamic-tag resources, page settings, publishing and other Elementor MCP abilities. Elementor Pro or future Loop/Theme Builder abilities remain target-dependent and are executable only when their callback provenance resolves to the installed Elementor Pro root; the connector does not invent unavailable capabilities.

## Recovery-point storage and migration

Plugin/theme recovery points are stored only outside the public document root. The provider first attempts a private per-site sibling directory and then a per-site directory under the system temporary filesystem; both must be writable, canonical, outside the document root and verified with mode `0700`. If neither location can be secured, recovery creation and use fail closed with a machine-readable `recovery_storage_unavailable` error. There is no recovery fallback in `wp-content`, including hidden directories or web-server deny-file protection.

On first use, valid recovery records from the legacy `wp-content/wpconnector-recovery` location and the former hidden `.wpconnector-recovery` per-site location are migrated. The provider validates the existing record signature and backup fingerprint, copies and independently verifies the bytes externally, persists and reads back a newly signed external-storage marker, and only then removes the webroot copy. Migration failures fail closed; the original copy is not discarded before external verification and metadata persistence.

## State and extension contract

Mutations support idempotency, locking, `expected_fingerprint`, site-scoped `expected_state_token`, readback and rollback. Other plugins may register semantic actions through `wpconnector_register_actions`; every extension must declare security metadata and use its owner's supported API/storage contract.

## Compatibility matrix (1.22.0 source scope)

| Dimension | Evidence in this repository | Status and claim |
| --- | --- | --- |
| PHP 7.4, 8.0, 8.1, 8.2, 8.3, 8.4, 8.5 | Complete PHP contract suite is configured for each version in .github/workflows/ci.yml. | ONBEWEZEN for this 1.22.0 candidate until every exact-head matrix job is green; this is not proof of every WordPress/database combination. |
### Proven staging profiles — 26 December 2026

| Site / round | WordPress profile | PHP | Database | Environment | Evidence status |
| --- | --- | --- | --- | --- | --- |
| Testsite A `/var/www/wpconn-test-a` | WordPress 7.2 | 8.3.6 | SQLite | Ipsum; WooCommerce 11.4.1, Elementor, ACF and Yoast | PASS for the previously completed functional/API regression round. The 1.22.0 recovery changes still require Muse's round 4 live run. |
| Testsite B `/var/www/wpconn-test-b` | WordPress 6.8.5 baseline upgraded to 7.2 during the 26 December rounds | 8.3.6 | Exact per-site database pairing not retained in the available test record | Twenty Twenty-Four + Classic Editor; no Gutenberg | PASS for the previously completed functional/API regression round. The 1.22.0 recovery changes still require Muse's new FASE 3 run. |
| MySQL profile | MySQL was included in the 26 December A/B staging compatibility work; the surviving run record does not map that database to a specific site/version pairing. | 8.3.6 profile | MySQL | A/B staging rounds | PASS as an aggregate exercised database profile; exact site/version pairing remains ONBEWEZEN and must not be inferred. |

The WordPress 6.8.5 to 7.2 row records the upgrade path on testsite B, not proof that every intermediate WordPress point release was separately tested. The previous A/B functional regression results do not prove the new 1.22.0 recovery storage or cleanup implementation; those are explicitly pending Muse's current retest.

### Runtime and database scope

| Dimension | Evidence | Status and claim |
| --- | --- | --- |
| PHP 7.4, 8.0, 8.1, 8.2, 8.3, 8.4, 8.5 | Complete PHP contract suite is configured for each version in `.github/workflows/ci.yml`. | ONBEWEZEN for this 1.22.0 candidate until every exact-head matrix job is green; not proof of every WordPress/database combination. |
| PHP 8.3.6 | Explicitly exercised on testsites A and B in the 26 December rounds. | PASS for the previously completed A/B functional/API regression rounds; new 1.22.0 recovery acceptance remains pending. |
| WordPress 6.8.5 → 7.2 | Testsite B was upgraded from 6.8.5 to 7.2; testsite A was on 7.2. | PASS for the recorded baseline/upgrade path; intermediate versions not separately claimed. |
| SQLite | Explicitly recorded on testsite A. | PASS for the previous A/B functional/API regression round on A; new 1.22.0 recovery acceptance remains pending. |
| MySQL | Included in the 26 December A/B staging compatibility work; site/version pairing is not retained. | PASS as an aggregate tested database profile; exact site/version pairing ONBEWEZEN. |
| MariaDB | Plugin Check uses a pinned MariaDB image; full WordPress runtime matrix is not repeated against MariaDB. | ONBEWEZEN as a full WordPress runtime profile. |
| Multisite | Bounded network/multisite actions exist, but no complete end-to-end recovery/mutation/rollback matrix for network activation and per-site boundaries is established. | ONBEWEZEN as a full compatibility profile; do not claim blanket multisite support. |

### Web-server recovery status

| Server | Evidence | Status and claim |
| --- | --- | --- |
| Nginx | Recovery bytes are no longer stored under the document root, so no `.htaccess` or nginx dotfile rule is part of the storage security boundary. | External storage is the required design; exact-head live issue/restore/migration and HTTP denial checks remain pending Muse's two-site retest. |
| Apache | No live recovery issue/restore/cleanup result retained. | DESIGNED / NOT TESTED. |
| LiteSpeed | No live recovery issue/restore/cleanup result retained. | DESIGNED / NOT TESTED. |
| IIS | No live recovery issue/restore/cleanup result retained. | DESIGNED / NOT TESTED. |

Only individual combinations actually exercised by CI or a named staging site may be represented as supported. PHP contract coverage must not be multiplied into a claim that every PHP, WordPress, database and server combination was tested.