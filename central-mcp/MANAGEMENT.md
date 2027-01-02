# Central management: bounded capability candidate

## Current rollout status: blocked

This document contains architecture, code-candidate and fixture details. It is
not a setup guide for enabling live ChatGPT writes. The documented deployed
central ChatGPT app issues read-only tokens and provides only limited identity
read plus the separately approved staging file-test surface. The full
management owner-grant lifecycle and deployed native management port are not
available. Names such as `sites:management-read` and
`sites:management-write` in source are reserved scope identifiers; they are
not proof that the current OAuth issuer grants those scopes.

The blockers documented here are:

1. **OAuth issuance:** the existing central issuer does not issue the separate
   management scopes required by the candidate.
2. **Owner authorization:** the current read enrollment and its local consent
   cover identity inspection only. A live, separately consented local and
   central site/action grant lifecycle for the management profile is not
   deployed.
3. **Execution and recovery:** the identity-only signed outbound contract is
   not a deployed management job contract. A versioned signed write path,
   deployed private RPC/native management port, durable unknown-outcome
   reconciliation, verified readback and restoration are still required.
4. **Acceptance evidence:** synthetic Worker/SQLite/Miniflare fixtures and
   green CI do not prove real WordPress, Elementor or WooCommerce mutations,
   external ChatGPT approval, or a tested staging restore. Those checks must
   pass on an explicitly approved disposable staging target before any live
   write is advertised.

Therefore, there is no WordPress settings switch that can turn the current
read-only ChatGPT connection into a live management connection. The sections
below describe candidate architecture and the remaining gates; do not treat
their routes, screens, scopes or flags as deployed merely because they are
implemented in source or described here. Existing read-only grants remain
unchanged.


## Target architecture: unified owner-authorized management

The product goal is one existing ChatGPT app and one installed Connector per
website, with access to the existing native action registry rather than a
collection of special-purpose live test tools. An administrator explicitly
authorizes the exact website and the desired registered management actions
through the existing Connection screen. Standing grants can cover selected
action families and target classes for routine work; ordinary requests do not
require a new connection or a new owner approval when an existing standing
grant expressly covers the operation. Consent is revocable and never implies
access to another origin, tenant, owner or newly registered action.

The effective permission is the intersection of the current central OAuth
scope, verified identity and site grant, the distinct local owner grant,
the installed registry descriptor, native WordPress capabilities, existing
server policy and adapter-level target/payload checks. Installation, identity
read consent, or permissive server flags alone cannot create a management
grant. Registry discovery must report actual availability, not promise that
a registered action can execute. No automatic privilege escalation, security
policy override, wildcard authorization of future actions or use of an
environment label as a substitute for consent. The central service still
requires the approved deployment profile and real staging acceptance before
any write enablement.

The read-only `wordpress_sites_list` output deliberately reports
`access: read` for site identity enrollment, even while the separate central
site write grant is active. It neither grants nor denies management access.
Inspect the exact site's authenticated owner management screen to determine
its central write-grant status, then use the supported action's management
preview to check current OAuth, native authorization and rollback eligibility.
No write is authorized by either the list or the preview alone.


Reuse the existing signed outbound connection, Registry, Runner, native
adapters and durable management intent/recovery machinery. Keep the existing
read-only protocol and scope unchanged; management needs a separately
authorized, versioned signed contract and verified current owner grant.
Do not create an unrestricted remote execute bridge or forward a central
bearer to WordPress. Resolve the exact canonical origin through the current
registry; validate the selected registered action and its native payload;
require preview, confirmation, state preconditions and recovery wherever
the existing action contract requires them. Preserve separate safeguards
for publishing, sensitive data, destructive operations, executable assets,
system updates and payments. Deny unapproved, unavailable, stale or revoked
actions and reconcile uncertain results before retrying.

The first native implementation is OutboundManagementAuthorization, which
projects the installed Registry, persists exact independently approved action
descriptor fingerprints under a fresh owner grant epoch and checks current
connection, site, plugin version, owner and policy on every authorization
lookup. Sensitive and system-update descriptors are excluded from routine
standing grants. The class is a local authorization component, not a public
route or unrestricted remote execution bridge. The existing Connection screen
calls approve/revoke only after native authenticated nonce-protected consent.
The same form can save an explicitly changed selection; unchanged valid
selections keep the existing epoch, expiry and queued jobs. A changed
selection retires the previous epoch through the existing signed revoke
route before creating a new local approval. If central retirement cannot be
confirmed, it must not create a new grant. No additional owner login or
re-enrollment is introduced. The existing identity-read enrollment and
management grant expiration/version checks remain unchanged.
The management port must also enforce the distinct central and target grants,
adapter-specific checks and recovery. The existing identity-read and
canary protocols do not consume these grants. No deployment is authorized.

The next candidate adds one optional signed management inventory profile on
the existing site binding, app, keys, rate limiter, encrypted result key and
15-minute native cron. It executes the existing connector.actions, plugin.list
and theme.list through Runner under the approving WordPress identity. The
same read-only queue also supports connector.discover (builder availability
and versions), filesystem.inspect (native permissions and text-read limit),
post.list (first 50 published post/page identifiers), acf.field_groups (group
keys, titles and field counts), and woocommerce.product.list (first 50
published catalogue product identifiers). Each action needs its own standing
local approval. Queries are fixed; output is allowlisted. Password-protected,
hidden or unpublished objects, raw content, file bytes, field values, orders,
customers and secrets are not returned. The
catalog exposes registered metadata separately from transport support and
current local approval. The existing Connection tab offers these eight
inventory actions and the independently selected bounded mutation below.
Inventory grants never confer write permission. Local approvals are
bound to the current read enrollment, exact descriptors, owner, expiry and
epoch; signed poll synchronizes that grant, and central OAuth additionally
requires sites:management-read. Central grant retirement discards pending
and ready jobs; read-only results are encrypted and consumed once. A missing
central revocation acknowledgement is explicitly distinguished from local
revocation. No implicit migration of old grants or client permissions.

The optional schema-outbound-management-read.sql migration must be applied
only to a separately approved staging registry. Both resource and auth
Workers require OUTBOUND_MANAGEMENT_READ_ENABLED=1; auth additionally
requires the existing approved app client pin OUTBOUND_MANAGEMENT_READ_CLIENT_ID.
No deployment configuration is enabled here. Verify real native execution,
scope negotiation, signed cross-site isolation and revoke/expiry before
advertising the tool as usable. General content, filesystem and all other
mutations remain outside this profile; the bounded identity mutation below
uses the same signed transport. No production change is authorized.

The existing signed management poll now also supports a bounded mutation
profile, initially site.identity.update for blogname and blogdescription
only. This is not a generic write bridge. It requires a separately selected
native action grant, current central site write grant, separate pinned OAuth
scope sites:management-write, a stable request ID, explicit confirmation and
the prior identity fingerprint. The native Runner performs its existing
policy, mutation reservation and stale-state checks, with a durable verified
before-image prepared first and independent readback afterwards. One open
write per exact origin is enforced even across re-enrollment. A dispatched
write is never re-leased. Unknown outcomes survive revocation and require
independent reconciliation. Values are encrypted until terminal receipt;
terminal central receipts retain hashes and recovery references, not text.
No write grant or feature flag is created automatically.

Apply schema-outbound-management-write.sql after the management-read
migration only in an independently approved staging registry. Both Workers
require OUTBOUND_MANAGEMENT_WRITE_ENABLED=1 and the existing inventory flag;
the auth Worker additionally requires the same approved app client pin in
OUTBOUND_MANAGEMENT_WRITE_CLIENT_ID. The staging pilot currently enables
management reads only; writes remain disabled until the separate central site
write grant is approved. Source configuration keeps both switches default-off.
A read-only enrollment, a file canary consent or the native action catalog
never authorizes a write. Other registered mutations are not exposed by this
profile. Native post.update, elementor.patch_element, acf.update and
woocommerce.product.update now independently compare their observed before
image with Runner's confirmed prewrite fingerprint before provider mutation.
This hardening closes a stale-state check gap in the existing native actions;
it does not authorize or expose them through the central app. Filesystem
replacement retains its existing mandatory byte-checksum and readback guard.
The existing filesystem.write_text, post.update, elementor.patch_element,
acf.update and woocommerce.product.update adapters now also report a
readback_verified flag and the ordinary fingerprint of their actual native
readback. No extra provider read or new action is introduced. File and
Elementor writes already enforce matching readback; post, ACF and product
updates report false when the expected values cannot be verified exactly,
without changing existing mutation/rollback semantics. A dry run is not a
verified write. These native fields are subject to the existing Result
redaction policy and do not themselves authorize or expose remote writes.
The general result redaction, grant model, and deployed transport remain
unchanged. The remaining central integration and recovery proofs are still
required.

The currently deployed central app has only the limited identity-read and
single approved staging-file-test surfaces; the native management port and
owner-grant lifecycle for full registry coverage are not deployed.
The existing manual/direct management contracts below are candidate
foundations, not evidence of full remote management. Extend them in place,
prove native execution and recovery on approved disposable staging targets,
and retire superseded experimental test routes only after verified migration.
A real identity read on andrewbaeten.nl completed via the existing app;
this is evidence of connectivity, not authorization for file or other writes.

This extends the existing central gateway candidate; do not deploy it or
advertise live WordPress write access. GitHub is used for source development
and verification, not the daily management transport. All checked-in
deployment configurations and the existing OAuth issuer remain unchanged.

## First supported management contracts

Two conditional MCP tools, wordpress_management_preview and
wordpress_management_apply, are absent from all default deployment modes.
They accept only the following fixed capability and target shapes:

| Capability | Separate central scope | Fixed native adapters |
| --- | --- | --- |
| file_text | sites:files-text | filesystem.read_text / filesystem.write_text |
| elementor_heading | sites:elementor-heading | elementor.inspect / elementor.patch_element |
| woocommerce_draft_name | sites:woocommerce-draft-name | woocommerce.product.get / woocommerce.product.update |

The file contract replaces one existing, owner-approved UTF-8 CSS/TXT/Markdown
file inside an approved theme or plugin, at most 16 KiB, with the original
SHA-256 and state token. The native filesystem policy, capability, explicit
active-content acknowledgement for CSS and rollback checks remain mandatory.
No PHP/JS execution, uploads/backups/configuration files, symlinks, arbitrary
paths, creation, deletion or credential-bearing content.

The Elementor contract targets one existing, owner-approved plain heading
widget in an unpublished draft page, by numeric post ID and exact element
ID. The native port must reject ambiguous IDs, other widget types, dynamic
or shortcode titles, non-editable documents and published or concurrently
changed targets. Only settings.title can be submitted. Atomic/V4 or
third-party widget schemas are not inferred from this V3 heading contract.

The WooCommerce contract targets one existing, owner-approved simple draft
product by ID, changing only its plain name. The native port must check
type/status/capability immediately before write and independently read back
the exact same product. No creation, publishing, prices, stock, orders,
customers, tax, shipping, coupons, payments or refunds.

## Independent authorization and approval

Enable only in the exact accepted staging deployment, with
SITE_MANAGEMENT_ENABLED=1, SITE_MANAGEMENT_ORIGIN set to the one canonical
approved staging origin, DEPLOYMENT_MODE=staging and a verified private RPC
binding SITE_MANAGEMENT_BROKER. The resource uses the authenticated central
principal and checks current read grant and capability scope. The broker
independently checks active identity, exact verified site origin, current
site read AND write grant, and a distinct per-capability/per-target grant.

Apply schema-management.sql only to an approved dedicated staging registry
after backup. The private owner controller must be separately authenticated
and create/revoke central_management_grants only after independently
verified WordPress owner consent. Each newly granted or renewed permission
requires a new unpredictable grant_epoch; global site/identity revocation
must also retire affected target grants. Do not clear revoked_at to revive
old intent approvals. No general management or write permission is inferred
from installation, read credentials, or a chat instruction.

Preview creates an expiring (five-minute) internal intent without changing
WordPress. The broker stores request/target identity, state token and
domain-separated HMACs of before/after values using a separate nonextractable
HMAC-SHA-256 key; no plaintext content. Preview returns only the exact
approved field/file and proposed value, not complete native documents or
product/customer records. It is an internal state-changing approval
reservation, not an idempotent tool.

The private createManagementApproval authority is NOT an MCP tool, public
route, or generic RPC. Its trusted verifyOwner callback must independently
authenticate the exact WordPress administrator, show the exact site, target,
original and proposed value, and consume fresh CSRF-protected consent bound
to the request, grant epoch, snapshot and HMACs. It must not be a caller-
provided assertion. Approval is atomic, short-lived, and single-use.

Before dispatch, independent readback must still match the approved snapshot
and original value. The broker consumes approval with a conditional update,
and an unresolved-target uniqueness index serializes mutations even across
request IDs and users. The private site port independently enforces the
exact native scope, target, deadline, locked state, native capabilities and
Runner/adapter policy. The central bearer is never forwarded. It must
reconstruct the fixed native request rather than trust generic action
arguments. After write, a separate read must match the exact target and new
value; only then can the broker mark the intent verified.

A timeout, unexpected receipt, readback mismatch, or revoked grant after
claim remains an unknown outcome, not a confirmed failure/no-change.
Never retry or clear the unresolved marker automatically. An independently
authorized operator must reconcile actual site state and backup before
clearing it. The verified original value can be restored by a new preview,
new owner consent and exact current-state guard. This restores only the
approved value; full WordPress metadata, database and filesystem recovery
must be tested separately before live use.

## Remaining integration and release gates

The actual existing native OAuth server still issues read-only tokens for
the central client. No new central or native write scopes, site-local
approval UI, encrypted management credential store, real native
management port or deployed private RPC binding are included here.
The native scopes in management-policy.mjs are reserved names, not usable
tokens. Do not substitute legacy admin credentials, GitHub OIDC, or a
browser write to claim app success. The private native controller must
enforce the independently consented scopes, role revocation, per-object
target locks, exact draft and widget status under the lock, canonical
case-sensitive file path, no secret exposure, native state token, bounded
TLS/egress and tested snapshot/restore. No general filesystem or provider
ability bridge is authorized.

The existing draft-title candidate is preserved, still disabled. First
prove site pairing and the accepted native release on one approved staging
installation. Add one native scope/action at a time; pass real WordPress,
Elementor and WooCommerce runtime checks, independent backup/restore and
external ChatGPT read/preview/apply/restore before enabling other sites.
Never use a published page, live shop order or an unapproved test object.
The existing central service remains the intended single ChatGPT app.

## Verification

    npm ci
    npm test
    npm run build
    node runtime-management.mjs

The Node suite uses real SQLite and simulated native operations and owner
consent. The separate runtime-management fixture uses the actual built
resource Worker and MCP SDK, isolated Miniflare D1 and a private RPC binding
to the real management broker, with synthetic auth tokens and WordPress
replies. It tests all three roundtrips and denies read-only tokens, missing
approval, unknown target and duplicate execution in the unit suite.
It is not the real OAuth issuer, native WordPress runtime or deployed app.
All fixture data is synthetic and there are no external requests.
Run the existing default, staging-broker and enrollment regressions too.

## Direct execution with standing target grants

The opt-in wordpress_management_direct tool handles exactly the three existing
capability families in one request, without a new owner-consent prompt for each
routine change. The old preview/apply and independently approved recovery
routes remain available; no existing grant is promoted automatically.

The separate schema-management-direct.sql migration requires schema.sql and
schema-management.sql first. It creates no permissions. Each direct grant
requires independently verified owner consent for the exact tenant, subject,
site, canonical origin, capability, target and current base grant epoch.
Grants expire within 30 days; renewal or reauthorization must use a new
unpredictable grant ID and a new base grant epoch, retiring the previous
grant. Global site/identity revocation must retire associated grants too.
A CSS direct grant must explicitly cover browser-active content for its exact
approved existing file. Native WordPress policy remains mandatory.

The new OAuth scopes are sites:files-text:direct,
sites:elementor-heading:direct and sites:woocommerce-draft-name:direct.
They are distinct from the original manual scopes. Set the direct management
feature flag and exact independently verified client pin only after separate
staging acceptance. Both direct management and direct title modes, when
enabled, must use the same approved MCP OAuth client. The existing default
read-only issuer and resource configurations are unchanged. The resource
needs the separate private SITE_DIRECT_MANAGEMENT_BROKER binding with
manageDirect, SITE_DIRECT_MANAGEMENT_ENABLED=1, and exact staging endpoints.
There is no checked-in deployment or automatic enrollment.

The private broker resolves an authorized site only after all current grant
checks, requires an exact durable native recovery receipt, claims the same
intent ledger and unresolved-target index as manual management, and persists
the recovery reference before dispatch. No manual approval is fabricated:
approved_at remains NULL on direct intents. Concurrent manual/direct claims
cannot both write the same target. Replay is denied before native preparation
when a request already exists. A concurrent preparation may leave a harmless
extra native backup; the native port must support safe bounded backup cleanup.
A failure after the claim leaves it unresolved until independent operator
reconciliation. Do not mark an unverified mutation as success or automatically
retry it. No raw file or content value is stored in the central intent ledger.

The trusted native resolver must select a separately consented and
authenticated site-bound capability. Its prepare method must persist and
verify a native recovery snapshot without editing the target; its apply
method must enforce the same local authorization, grant epoch, direct grant,
recovery record, exact native target, capability, state token and deadline
under the site's own mutation lock. Readback must independently observe
persisted native state. These are deployment gates, not implemented native
OAuth or recovery endpoints. The native port must not accept arbitrary
actions or credentials forwarded from the central client. The direct route
has a 4.5-second broker deadline and a 6-second gateway deadline; timeouts
retain unresolved claims where a write may have happened. No external
latency guarantee follows from local timing.

Verification: node --test test/management-direct.test.mjs, npm test,
npm run build, npm run build:auth, node runtime-management-direct.mjs.
The new runtime script runs the real built MCP and OAuth Workers, private
Worker RPC and local D1; all site owner consents and native ports are synthetic.
It proves one-call change and restoration for all three capability families
on two fixture sites, separate OAuth scope enforcement, client pinning,
read-only denial, replay denial and revocation after refresh. The shared
ledger tests also cover simultaneous manual/direct operations and recovery
record failure. This is not real WordPress, Elementor or WooCommerce
provider integration, external ChatGPT approval, or deployed app evidence.
The native connection, independent full recovery, owner enrollment and
scope rollout must pass separate acceptance before live enablement.

## Same-app integration regression (staging fixture)

The existing signed outbound identity reader and conditional management tools now have a combined isolated MCP/OAuth/D1 regression. The same registered app first obtains only `sites:read`, completes signed identity jobs for two synthetic origins, and cannot retrieve another site's result or reuse a consumed result. A write attempt remains denied before any native preparation. The conditional management tools explicitly advertise their existing OAuth scopes as alternatives paired with `sites:read`; the selected capability and its independent exact site/target grant are still checked at dispatch. A write scope without the separate central write grant is denied while the read binding remains active. The direct fixture then reads, prepares, changes, independently verifies and restores each approved synthetic target; grant revocation and replay remain denied. The existing direct draft-title runtime also checks its exact scope metadata. Both scripts are included in the existing Central MCP CI workflow.

This is a fixture composition only, using the existing outbound read contract and the existing private management broker with synthetic native objects. It does not attach a native write port to the live signed outbound reader, and it must not be deployed as a combined profile. The current outbound local consent and v1 envelope authorize only `site.identity.inspect`; do not widen that grant, reuse a read lease for mutation, or substitute a different live transport. The next real integration must separately authorize a single exact staging draft or disposable asset at WordPress and the central registry, adapt the existing broker's durable recovery and verified transaction to an explicitly versioned signed job (including terminal/unknown-outcome reconciliation), and prove the native write and restoration before enabling it in the existing app. Existing read-only sites and old clients remain unchanged.

## First signed outbound file canary (candidate, default off)

The single existing app conditionally exposes `wordpress_file_canary_queued`.
It accepts only the exact pinned HTTPS staging origin and optional existing job
identifier. A distinct OAuth scope `sites:file-canary` is pinned to the same
approved MCP OAuth client. The central resource additionally requires its
own explicit staging flag and a comma-separated list of exact, canonical,
operator-approved staging origins (maximum ten; no wildcards). Each origin
must still resolve to its own active site, tenant, read grant and outbound
binding; the list does not grant WordPress writes. Existing
read-only grants do not enable this tool; general site write grants remain
unchanged. WordPress's `WP_ENVIRONMENT_TYPE` is descriptive, not an access grant
or a prerequisite for local consent. The authenticated administrator must
separately approve this exact website as a test target and the generated TXT
path in the existing nonce-protected connection screen. The gateway's exact
operator-approved test origin, signed dispatch, binding and independent owner
approval remain mandatory; no actual production test is authorized. No client
domain is hardcoded in the repository. The connection screen always displays
local eligibility or a concrete denial reason. The canary checks the same
native WordPress capabilities, file-modification policy and existing connector
write/privileged gates before approval, before polling under the consented owner
identity, and before mutation. Denials are not changed by consent. The normal
Runner and filesystem adapter remain authoritative and revalidate at execution.
No capability grants, policy overrides or alternate filesystem transport are added.

The poll and job are signed in a separate protocol domain using the existing
site and pinned service keys. The signed approval identifies exactly one
binding, current local read enrollment, inert path and bounded deadline.
The server never issues a second dispatch for the same origin, even after
re-enrollment. A durable local insert-only claim precedes native operations.
All file operations use the existing Runner, FilesystemAdapter, policy,
per-operation mutation lock, checksum guards and rollback snapshots. The
only possible sequence is exclusive creation of fixed synthetic bytes in the
approved theme directory, independent readback, replacement with fixed
synthetic bytes, independent readback, restoration, independent readback
and checksum-guarded removal of that temporary file. An existing path is
refused. No arbitrary path, contents, published content or executable file
is accepted. A missing receipt or interrupted operation is unknown, not proof
of no change. The original durable claim and native recovery records remain
for reconciliation; there is no automatic retry or reset. The cleanup is
only for the newly created fixture file, not any existing site asset.

The new SQL schema is opt-in, not a deployment migration. Do not enable the
feature until both gateway and auth deployment pins, the exact independently
approved test origin, local consent and real native file
roundtrip are verified. The Node test covers signed dispatch, replay,
revocation and exact scope. The PHP contract uses synthetic core functions
and Runner state, but real Sodium and the actual canary implementation.
It does not establish real WordPress, live MCP OAuth consent, or filesystem
integration. Before a live test verify both Worker versions and the installed
signed plugin release; preserve existing bindings and read functionality.

### Native runtime verification

The isolated fixture `tests/central-file-canary-native-runtime.php` now
executes the actual installed WordPress plugin, native owner capability checks,
encrypted key preparation, cron hook, Runner, ProcessedStore, SnapshotStore
and FilesystemAdapter against WordPress 7.1.5, PHP 8.3 and MariaDB 11.4.
Use fresh disposable containers, read-only source checkout at `/src`, copy
WordPress from `/usr/src/wordpress` to `/tmp/wp` and the plugin under its
plugins directory. Start the disposable MariaDB with database/user
`fixture`, password `fixture-only`, no published ports and no network.
Run the WordPress container in the database container's network namespace
(loopback only). Set `WPCONNECTOR_FILE_CANARY_FIXTURE=1` and invoke
`php /src/tests/central-file-canary-native-runtime.php install` followed by
`php /src/tests/central-file-canary-native-runtime.php test`. Require the
exact `REAL_WORDPRESS_FILE_CANARY_PASS` marker, not merely PHP exit status.
Remove only the temporary fixture containers/volumes afterward.

The native run on revision `d03eced37c944761fdf38407e698586c86c78b62`
passed all assertions, including exact content and restored SHA-256,
verified file absence, unchanged active stylesheet, four persisted native
mutation outcomes and rollback records, wrong signed path denial,
no write polling under read-only consent, and no replay. The first
disposable database setup failed to resolve its isolated network alias;
the successful rerun used a private shared loopback namespace. All test
containers and temporary network were removed. This uses simulated gateway
HTTP responses with real signatures; live application OAuth, installed
release, staging owner consent and deployed gateway composition remain
separate acceptance requirements.

## Unified WordPress administration and completion checklist (1.20.28 candidate)

### Design research and decisions

- WordPress Design System and core [components](https://developer.wordpress.org/block-editor/reference-guides/components/) / [package guidance](https://developer.wordpress.org/block-editor/contributors/design/design-system-packages/):
  use WordPress-provided `wp-element` and `wp-components`, existing admin colors,
  focus states and native forms. No second React runtime or independent theme.
- [WordPress DataViews](https://developer.wordpress.org/block-editor/reference-guides/packages/packages-dataviews/):
  adopt search, filtering, grouping and data-driven lists. Use core SearchControl,
  SelectControl and a server-rendered table instead of bundling a new DataViews
  dependency across the supported WordPress versions.
- [WooCommerce React settings](https://developer.woocommerce.com/2026/07/08/settings-ui/)
  (Brian Coords): presentation above established settings contracts, rather than
  replacement of every settings storage and validation layer.
- [MainWP](https://wordpress.org/plugins/mainwp/): independent site enrollment,
  central management and update/recovery boundaries. Reuse our existing plugin and
  central gateway; do not install MainWP or introduce a second client.
- [Core administration menus](https://developer.wordpress.org/plugins/administration-menus/)
  and [REST API resources](https://developer.wordpress.org/rest-api/reference/):
  one canonical settings entry and links to existing core admin functionality.
- [Abilities API](https://developer.wordpress.org/apis/abilities-api/) and
  [WordPress MCP Adapter](https://developer.wordpress.org/news/2026/02/from-abilities-to-ai-agents-introducing-the-wordpress-mcp-adapter/):
  discover typed abilities, validate provider permissions and keep execution
  separate from presentation. Existing native ability actions remain canonical.
- [Elementor editor](https://developers.elementor.com/docs/editor/) and
  [controls](https://developers.elementor.com/docs/editor-controls/using-controls.html),
  [ACF REST integration](https://www.advancedcustomfields.com/resources/wp-rest-api-integration/):
  preserve provider-specific document, control, dynamic-data and field schemas;
  do not equate one successful heading change with editor-wide parity.
- Khalid Majrashi, International Journal of Human-Computer Studies (2019),
  [menu ordering consistency study](https://doi.org/10.1016/j.ijhcs.2019.06.001):
  consistent ordering can improve navigation across interfaces. Raluca Budiu,
  [Recognition Rather Than Recall](https://www.nngroup.com/articles/recognition-and-recall/):
  make choices and status visible. These inform the layout, not a measured
  usability claim for this plugin.

### Capability inventory and evidence score

Static source catalog at the start of this revision: 219 registered actions
(88 non-mutations, 131 mutations). Actual provider availability depends on
installed plugins, version, object, capabilities and policy. The new screen
uses the actual runtime Registry rather than maintaining a separate list.
Counts are not a percentage of every conceivable WordPress action.

| Domain | Registered actions | Native implementation | Central app evidence |
| --- | ---: | --- | --- |
| Site identity | 3 | Registered | Live identity read, not updates |
| Posts/pages/revisions | 12 | Registered | Draft title candidate only; no live write |
| Plugins | 12 | Registered install/update/activate/deactivate/delete | Not enabled |
| Themes | 6 | Registered install/update/switch/delete | Not enabled |
| Files | 6 | Registered | Native isolated TXT roundtrip; live canary pending |
| Elementor | 12 | Registered | Simulated bounded draft heading only |
| WooCommerce | 37 | Registered | Simulated bounded draft product name only |
| ACF | 11 | Registered | Not enabled |
| Yoast | 19 | Registered | Not enabled |
| Gutenberg / Site Editor | 8 | Registered | Not enabled |
| Media | 7 | Registered | Not enabled |
| Menus / terms | 13 | Registered | Not enabled |
| Options / theme modifications / network options | 9 | Registered | Not enabled |
| Users / roles / comments | 14 | Registered | Not enabled; sensitive data |
| Connector / abilities | 15 | Registered | Identity/discovery only within current grant |
| Other groups | 35 | Registered | Not enabled |

Evidence scale, independent of action count:
0 = unavailable through central app; 1 = implemented or isolated/simulated
candidate, not live end-to-end; 2 = live, authorized, independently read back.
Only site identity reads on the two enrolled sites qualify as 2. The file
canary and bounded draft-heading/product-name/title work are 1. The new UI
does not promote those candidates to 2.

### Executed consolidation

- [x] Keep one Settings -> WordPress Connector menu and canonical page.
- [x] Remove duplicate outbound menu registration and independent page markup.
- [x] Replace decorative dashboard styles with scoped core-like admin layout;
  keep one three-tab React navigator and visible server-rendered fallback.
- [x] Integrate existing owner connection, revocation and separately approved
  file canary into Connection. Preserve independently existing native/GitHub
  authorizations and recovery without advertising new alternate connections
  in the managed profile.
- [x] Add capability-checked links to the actual WordPress administration
  screens and a searchable/type/group-filterable native Registry inventory.
  This screen does not execute remote mutations or expand grants.
- [x] Keep old page and section links as compatibility redirects/aliases,
  not duplicate renderers. Preserve nonce, session, origin, signature,
  schedule, state, revocation, and recovery contracts.
- [x] Bump unpublished candidate version to 1.20.28, retain public 1.20.26
  and the existing staging authorization deployments.
- [x] Local React navigation/filter contracts, PHP admin/enrollment,
  explicit server opt-out, one-click handoff, MCP diagnostics, direct admin
  credential and file-canary contracts; changed PHP passed WPCS.
- [ ] Actual installed 1.20.28 staging page, visual browser acceptance and
  live owner consent/file canary. The extra local real-WordPress fixture
  launch was blocked by the execution tool; do not claim this test passed.
- [ ] Full authorized central management: extend existing signed queue,
  never reuse identity-only consent as general permission. Establish
  scoped read requests, provider/target validation, bounded results,
  independently authorized mutation intents, one-use claim/lease,
  stale-state checks, durable outcomes, readback, and recovery.
- [ ] Test each management domain on an explicitly authorized disposable
  staging object (read/create/update/delete as applicable); keep destructive
  and system-update operations distinct, with tested recovery and approvals.
- [ ] Complete provider/version parity including Elementor document schema,
  responsive states, Atomic/V4, templates, dynamic tags and third-party
  widgets; ACF fields and options; WooCommerce products, stock, tax/shipping,
  orders and settings; provider-specific abilities and integration settings.
- [ ] Cover asset transfers, missing lifecycle operations and host-level
  backup/restore where available. Do not expose arbitrary shell, SQL,
  credential options, secret exports or unrestricted executable-file writes.
- [ ] Retire older authorization/transport routes only after dependency
  inventory and verified migration of actual clients. Do not delete
  live grants or needed revocation/recovery paths simply because their
  menu entry was removed.

Acceptance order: preserve the verified identity-read connection; implement
the independent standing management grant and actual native signed execution
contract using the existing registry and recovery machinery. Validate scoped
inventory and CRUD in each domain on exact approved staging targets; the
single file canary remains a transport proof, not the product authorization
model or a prerequisite repeated for every website or action. Retire
proven-unused compatibility routes after migration. No production changes,
public release or widened site permission are implied by the candidate.


## Staging deployment switches

The Cloudflare configuration keeps outbound management disabled by default.
For the isolated staging pilot, set `CENTRAL_OUTBOUND_MANAGEMENT_READ_ENABLED=true` and pin
`CENTRAL_OUTBOUND_CHATGPT_CLIENT_ID=https://chatgpt.com/oauth/client.json` to expose the
bounded inventory scope to the existing ChatGPT app. Preserve the existing file-canary
configuration with `CENTRAL_OUTBOUND_FILE_CANARY_ENABLED=true` and an exact
`CENTRAL_OUTBOUND_FILE_CANARY_ORIGINS` allowlist. The write switch remains
false unless the separate central site write grant is independently approved;
when enabled, read must also be enabled. These deployment switches never
create a local WordPress action grant or a central site grant.


## General signed native management execution

The general execution candidate adds a domain-scoped MCP surface over the
existing signed outbound management poll, encryption key, rate limiter,
WordPress cron and native Runner. It does not add a bearer-token forwarding
route, a second site connection or a generic WordPress REST proxy.

The current canonical catalog contains 251 unique actions. Its exact map is
241 named domain leaves, four dedicated control leaves, and six transport or
Ability controls. Of the 241 mapped leaves, `core.update`, `plugin.update`,
and `theme.update` are excluded from generic execution. Thus 238 mapped generic
leaves, seven dedicated leaves, and six transport/Ability controls are accounted
for; none is granted by its category or mapping. Actual authorization requires
an exact per-action local grant, central OAuth and native policy/capabilities.

Dedicated system controls reuse the existing signed encrypted queue, one-use
lease, exact origin, binding, owner grant epoch, system-update scope and native
Runner. Core is single-action, no recovery reference or rollback, with current
and offered version/locale fingerprint and independent installed version/health
readback. `plugin.update` and `theme.update` require separate signed issue,
verify, update and restore controls. The local point stores a signed owner-bound
reference and verified original bytes; the caller receives an opaque ID, never
the stored signature. Apply rechecks the approved state; restore requires
verified update provenance and exact current target bytes. Ordinary local legacy
recovery and public repository mode are unchanged. `settings.restore` is only
the stored before-image of a verified single `settings.update` source job.
Coupon create/delete and the legacy standalone coupon mutation aliases remain
unavailable through this managed route. A bounded `shop.coupon` update uses the
exact native normalized after-image, duplicate-code and stale-state guards, and
verified stored-source rollback. Do not infer support from the catalog. No production writes or additional permission enablement are
part of this candidate. Live group/action capability and readiness remain
unproven until an authorized site independently verifies them.

Every ordinary leaf action must be present in the current exact local owner
grant. The local poll signs the current action list and grant epoch. The
central resource checks the same active binding and epoch, the exact
staging origin, the central site read/write grant, the OAuth scope for the
domain and action class, and the currently approved leaf actions before it
encrypts an intent. The native Worker verifies the one-use signed lease and
rechecks the local owner grant for every leaf before calling Runner.

The request flow is:

1. `wordpress_management_<domain>_preview` creates a short-lived,
   encrypted preview intent. It does not write WordPress data.
   Only one queued/dispatched preview is allowed per origin. If the exact
   current principal also has all original action scopes and the same active
   grant, a conflicting preview returns `preview_already_pending` with the
   existing request/job identifiers. The new request was not queued. Collect
   that original job; do not retry or remove the unique queue guard.
   Cross-domain, cross-principal and insufficient-scope failures disclose no
   pending job identifiers.
2. The existing cron poll claims one queued intent with a signed, one-use
   lease and calls `connector.batch` through Runner under the approved
   WordPress owner.
3. The preview returns each action's mutation classification, current
   fingerprint, and whether the native action supplied a recovery contract.
   A preview remains inspectable when recovery is unavailable, but apply is
   refused unless every mutation has a valid preview fingerprint and verified
   recovery support. Ordinary applicable mutation-only previews have a result
   window of up to 15 minutes, never beyond the original 30-minute job or
   local grant expiry. Read-only, mixed, sensitive, system and unsupported
   previews keep the five-minute result window. Manual rollback remains on
   its separate control path.
4. `wordpress_management_<domain>_apply` requires the matching preview ID
   and `confirm=true` before the preview expires. The approved intent has a
   separate dispatch window of at most 30 minutes, bounded by the current
   local grant; it survives the normal 15-minute cron interval. The central site grant must also have
   `write_granted=1`, automatically synchronized from the current signed local full-profile
   owner grant only on the exact configured production origin. Central write feature flags
   and ChatGPT OAuth write scopes independently gate actual execution on every request.
   Local profile revocation clears the central write bit and cancels pending writes.
   Runner rechecks the fingerprint immediately before
   each write, serializes mutations, records the rollback snapshot, and
   returns only a verified receipt after adapter readback succeeds.
5. A completed multi-action batch exposes its rollback request ID.
   Manual `connector.rollback` remains a separate Runner control and is not
   nested in a domain batch. `wordpress_management_settings_rollback` restores
   a single verified `site.identity.update`. `wordpress_management_seo_rollback`
   restores only a single verified `yoast.snippet.update`. Both work within 24 hours, using the exact
   source job, current grant epoch, original action scopes and explicit confirmation.
   It accepts no restore payload, requires native snapshot provenance, enforces
   the stored after-state fingerprint and verifies restore readback. The source
   job can be used once; uncertain results are never replayed. Other native
   recovery adapters are not exposed through these two fixed controls. Batch failures attempt reverse-order
   compensation for snapshots already returned by adapters.
   Expired or ambiguous dispatches become `unknown`; they are never
   automatically replayed. Both write queues share an atomic origin-level
   unresolved-write guard. Native ciphertext is scrubbed after result expiry
   on subsequent authenticated polls or requests, while request tombstones and
   minimal verified recovery receipts remain. A completed job can return its
   verified receipt (without native result data) during the existing 24-hour
   recovery window, after rechecking current site, epoch and action scopes.
   Both dispatched and unknown jobs report
   `executed:null`, never definite non-execution.

Sensitive and system-update previews require explicit per-request confirmation
(`confirm=true`), bound into the encrypted intent and signed lease.
Sensitive actions add `sites:management-sensitive`; system-update actions
add `sites:management-system-updates`. The local WordPress owner must also
explicitly select each action and the native site policy must allow the
corresponding sensitive/system flag through explicit site configuration (the general native zero-config defaults do not grant eligibility for these central high-risk actions). Privileged capabilities, payload
allowlists, target checks and adapter-specific confirmation remain in force.
Signed payloads are bounded to 256 KiB and 59 nested leaf containers
(the PHP decoder also counts the four enclosing containers).
The queue itself never grants publishing, executable-file access, payments,
or production deployment.

### Server-side polling interval

The existing single native cron event remains phased per origin and defaults to
900 seconds. The exact installation's server configuration may set
`WPCONNECTOR_OUTBOUND_POLL_INTERVAL` (constant or environment variable) to an
integer from 120 to 900 seconds. Invalid values retain the default. Existing
scheduled events are not duplicated or forcibly rescheduled; the next native
successor uses the validated interval. No public endpoint, permission, or new
management action is introduced. The HTTPS, consent, binding and rate-limit
guards are unchanged. Only opt in after measuring site and account capacity;
do not accelerate the fleet indiscriminately. An external system scheduler
must invoke due WordPress cron events at the appropriate cadence. This setting
does not promise immediate execution or bypass a required preview/approval.

### On-demand staging candidate (default off)

A queued request without wake enabled still waits for native WordPress cron.
A quiet staging site can delay the next due event. Shortening that interval
is not an on-demand transport.

The staging candidate adds an opt-in, signed wake at the existing WordPress
REST namespace. The central service sends it only after a committed exact
queued job, to the fixed independently enrolled origin
`https://test.vroomrijscholen.nl`, with no redirects. The envelope contains
only the current binding, audience, purpose, nonce, timestamp and queued ID.
The PHP endpoint verifies the pinned Ed25519 signature, exact origin,
current local consent, expiry and atomic replay reservation; it requests the
exact native signed poll, with no caller-provided action or payload. A
permitted stale-grant refresh sends only the existing local announcement;
it cannot claim a job or grant writes. The signed poll restricts its lease
to the requested existing job. All existing scopes, grants, preview,
fingerprint, lease, unknown-write and recovery checks remain authoritative.
The wake's 204 means only that the signal was accepted; collect the original
job by ID. A failed signal does not undo enqueue or authorize a retry.
WordPress cron remains a recovery mechanism. The file canary retains its
separate local approval and scheduled path.

Enable only after explicit staging review: central resource build
`CENTRAL_OUTBOUND_WAKE_ENABLED=true` on the exact isolated staging execution
profile; on the exact staging installation define
`WPCONNECTOR_OUTBOUND_WAKE_ENABLED` to boolean true. Default off on both
sides; production and every other origin are denied even if opted in.
No app scope, credential, site grant or WordPress action is added.
The candidate has local signed-envelope, exact-target, replay, false-ack,
stale-grant refresh and no-cron Runner contracts. A live staging acceptance
still requires a reviewed matching plugin/Worker installation and proof
of immediate read, preview, authorized apply and independently verified
rollback. Candidate code and green tests alone do not mean live activation.

### Migration and default-off staging configuration

For the existing outbound pilot, preserve the independently bound
`webactueel-wordpress-live-read` registry configured by `CENTRAL_OUTBOUND_D1_ID`.
Do not replace it with the generic empty staging registry or production registry.
Apply `schema-outbound-management-execution.sql` only after
`schema-outbound-management-read.sql` and
`schema-outbound-management-write.sql` on the independently approved
staging registry. The migration creates no grants and no queued jobs.
Grant revocation, loss of read permission, loss of write permission, and
removal of an approved action cancel queued work or mark in-flight work
unknown.

All new execution switches default off. Without a separate production pin the
isolated candidate origin remains `https://test.vroomrijscholen.nl`. An operator
may configure one exact independently approved production origin on the existing
isolated app with `CENTRAL_OUTBOUND_MANAGEMENT_PRODUCTION_ORIGIN` equal to
`CENTRAL_OUTBOUND_MANAGEMENT_EXECUTION_ORIGIN`. Both Workers must have the same
pin; mismatches, alternate sites and wildcard origins are rejected. This is a
configuration boundary, not a site grant or local administrator consent. To expose preview
tools in staging, the operator must set
`CENTRAL_OUTBOUND_MANAGEMENT_READ_ENABLED=true`,
`CENTRAL_OUTBOUND_MANAGEMENT_EXECUTION_ENABLED=true`,
`CENTRAL_OUTBOUND_MANAGEMENT_EXECUTION_ORIGIN=https://test.vroomrijscholen.nl`,
and retain the exact existing
`CENTRAL_OUTBOUND_CHATGPT_CLIENT_ID=https://chatgpt.com/oauth/client.json`.
The auth Worker receives the matching
`OUTBOUND_MANAGEMENT_EXECUTION_CLIENT_ID` pin.

Apply tools additionally require
`CENTRAL_OUTBOUND_MANAGEMENT_WRITE_ENABLED=true` and
`CENTRAL_OUTBOUND_MANAGEMENT_EXECUTION_WRITE_ENABLED=true`, the existing
staging write transport, central `write_granted=1`, and a current local
WordPress action grant. None of these flags or grants is created by this
candidate. Do not enable the write flags until the preview-only staging
suite passes and the staging owner explicitly approves the exact actions.
The production opt-in must start with preview-only execution, verified owner
consent for the exact local actions and independently approved central write
permission before enabling apply. Refresh the existing ChatGPT OAuth consent;
never mint or edit grants as a substitute for the authenticated approval.
No deployment or production grant is created by this source change.

### Independent central site-write confirmation

When the exact production pin is configured and preview is enabled, the existing
central browser login exposes `/wordpress/outbound-configure/management`.
It authenticates the pinned GitHub owner with the existing temporary read-only
PKCE browser client; that token alone never authorizes a grant. A second explicit
same-origin, one-use encrypted-session form displays the exact origin and the
currently signed WordPress action selection. Central approval requires a fresh
local grant containing `connector.batch` and `site.identity.update`, current
binding, and unchanged action snapshot. The private service binding conditionally
updates only the corresponding site's `write_granted` bit and reads it back.
The same page explicitly revokes central writes. No OAuth scope, local action grant,
write feature flag, WordPress mutation or other site permission is created by
this browser route. Existing recovery, per-request confirmation and native action
eligibility remain mandatory.

The WordPress settings screen exposes one default full management profile, without
individual permission checkboxes. Its explicit connection approval computes the
entire currently eligible catalog on the server, binds the nonce to the owner,
site binding and exact descriptors, and delegates to existing local consent storage.
The status distinguishes registered, eligible and locally approved actions from
central OAuth and write permission. The profile does not enable disabled high-risk
flags, silently add future actions or grant permissions on plugin activation or update.
The central confirmation link may contain only the exact configured site as a query
parameter; a different origin or duplicate parameter is rejected.

### Combined initial connection and immediate consent synchronization

The initial native owner form explicitly displays the complete eligible local management
profile. Its distinct nonce binds the exact owner, origin and current descriptors;
the original session and one-use callback carry only the profile fingerprint. After
verified binding, an unchanged snapshot is stored through the canonical local owner
consent path. An existing read-only connection, page load or upgrade never widens access.
The signed `announce` endpoint publishes the existing exact grant epoch, expiry and
action set using the same signature and replay checks as poll. It cannot lease, dispatch
or execute a job and does not set central site-write permission. Local and central
revocation, 30-day expiry, and OAuth scope restrictions remain authoritative.
The reviewed 1.20.36/1.20.37 to 1.20.38 and 1.20.36–1.20.38 to 1.20.39
transitions retain existing exact, unexpired local grants without changing their
records, epochs or expiry. Native
action implementations remain unchanged and descriptor, owner, capability and
policy checks still apply. Unreviewed version transitions fail closed. Failed announcement does not undo the local grant; ordinary cron
continues under the existing approved profile.

### Existing shared staging compatibility (version 28)

The existing deployed staging resource also serves the individually enrolled
`https://andrewbaeten.nl` via the explicitly configured additional origin.
A candidate replacement must not silently drop that existing site or change
its independently approved write authorization. The compatibility profile
accepts only the exact prior value `CENTRAL_OUTBOUND_MANAGEMENT_ADDITIONAL_ORIGINS=https://andrewbaeten.nl`
with the existing exact Vroom staging primary, no production pin and no
owner-v1 profile. Both Worker configs retain this existing value only when
explicitly provided. No other origin, list, wildcard, credential or scope is
enabled. The additional site's legacy direct-write route remains denied.
Generic management writes to that site still require the exact existing
`manual_write_binding_epoch = binding_id || ':' || epoch` at preview/apply,
dispatch, native result, rollback and explicit central owner approval.
Revocation clears that pin. No automatic grant is created by refresh or wake.

The optional schema file `schema-outbound-management-manual-consent.sql` is
for an isolated registry where the column is proven absent; the current shared
registry already contains it. Never reapply it to that registry. Both sites are
tested in one disposable registry, including wrong-job denial, stable
additional-site manual grant and the Vroom-only wake path. The live shared
Worker version and its additional site's actual grant remain untouched by
the candidate code. Shared Worker activation still requires separate owner
authorization and version-pinned rollback, because the existing additional
site is a production website. The new wake remains off by default, and cannot
signal the additional site even when the shared compatibility flag is enabled.

### Bounded central text assets

The signed files domain supports one `filesystem.create_text`, `filesystem.write_text`, or `filesystem.delete_text` for a policy-allowed non-executable `.txt` or `.md` asset in an existing plugin/theme directory. It requires a local direct filesystem, the existing filesystem gate and WordPress editor capability, exact SHA-256 for replace/delete, and a fresh presence/byte/mode/owner/group fingerprint. Only a single-link regular file with the native reproducible POSIX owner/group/mode and a non-shared parent is admitted. No PHP, active HTML/JS/CSS, sensitive path, package manifest, symlink, hardlink, or arbitrary path primitive. Preview persists no change. Central apply saves the before-image before mutation; recovery uses the signed opaque source-job-ID-only rollback tool for the source action, a guarded inverse, and independent presence/byte/mode/owner/group readback. Inode and timestamps are not promised across recreation. Changed/unknown state is never blindly retried.

### Bounded central role recovery

The users domain requires its write plus sensitive OAuth scope for `role.create/update/delete`. Only unassigned non-core, non-default custom role blueprints with exact persisted native state are admitted. Roles with any assigned user are refused; updates change at most one capability the current administrator owns. The original complete role-map semantic fingerprint is restored and independently checked. No administration role or user's permissions are silently changed.

### Bounded central cron recovery

One existing native one-shot event with exact bounded scalar hook arguments may be duplicated at a distinct future timestamp or deleted. Both original and proposed times must lie beyond the 24-hour recovery window plus one hour. Rollback targets only the exact event, never clears unrelated events, and verifies the entire persisted native cron-map fingerprint. Active storage/scheduling overrides, recurring events, uncertain storage and near-term events are refused. No cron hook is executed.
