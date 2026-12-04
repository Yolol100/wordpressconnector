# Central management: bounded capability candidate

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
