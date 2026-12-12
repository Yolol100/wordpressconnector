# Private site read delegation (candidate only)

The central MCP gateway may prepare empty-payload read plans for exactly
`site.identity.inspect` and `connector.discover`. These are the two actions
permitted by the native WordPress OAuth read boundary in MCP/Controller.php.
No central write scope is enabled.

A new optional tool, `wordpress_site_read_execute`, is registered only if
the operator has supplied a separately verified private Worker service binding
named `SITE_READ_BROKER`. Neither default nor staging configuration supplies
this binding. **Do not bind an unverified broker or deploy this candidate.**
The candidate now includes a private broker handler and a Node-only pinned HTTPS egress adapter. No deployed service entrypoint, site credential, or private hosting/Cloudflare bridge is configured.

## Broker contract

- Only a private service binding, no public route or fallback fetch.
- POST to the fixed internal path `/v1/read`; body contains exactly the
  verified registry tenant, subject, site ID, canonical HTTPS origin, allowlisted
  action, empty payload, `dry_run:true` and `confirm:false`.
- Independently validate current enrolled identity, site grant, administrator
  consent, origin ownership, and a separately scoped WordPress credential.
  Never forward the central bearer, accept an arbitrary URL, use GitHub OIDC
  outside its trusted workflow, or infer a grant from a site presence response.
- Use the exact site MCP resource, DNS/public-IP protection on every request,
  verified TLS, no redirects, and the native Connector policy/capability gate.
  Keep credentials outside source, request files, browser output and logs.
- Success is HTTP 200 application/json with exactly the fields
  `ok:true`, `tenant_id`, `subject`, `site_id`, `origin`, `action`, and
  `result` (a bounded redacted object from the native action, not a fabricated
  success). The gateway checks the returned identity, a 64 KiB stream bound,
  a five-second deadline and the current grant again before disclosure.
- Rejection, wrong origin/identity, invalid data, timeout or revocation must
  fail closed. No automatic retry or mutation.

## Before enabling the private binding

Deploying the implemented private broker and credential lifecycle requires separately approved private hosting and ingress/egress, explicit site administrator consent, verified origin/pairing and an independently accepted native WordPress release. Run all four isolated Miniflare modes and the enrollment runtime, then verify the actual private binding, designated staging site with valid/revoked credentials, and existing ChatGPT app discovery. Synthetic binding and upstream fixtures are not deployment evidence.

Broader content, Elementor, ACF, WooCommerce, SEO, plugin/theme management and
mutations require their own native action, scope, capability, payload,
approval, readback and rollback contracts. No general management or write
permission is implied by this adapter.

## Single-site broker implementation (not deployed)

- `src/site-read-broker.mjs` accepts only the fixed internal ingress and two native read actions. It requires an independent, expiring approval for one exact tenant, subject, site ID and canonical origin. The current registry membership/grant is checked before dispatch, after native discovery, and before returning data. Discovery must report `environment_type=staging` and the exact origin. Discovery exposes only seven fixed capability booleans; identity inspection exposes four site identity fields and a fingerprint. The request ID, action, dry-run and native MCP response are verified. Private ingress is a hard prerequisite, not authenticated by the hostname alone. Never publish the handler as a public route.
- `src/pinned-site-transport.mjs` is a **Node-only** adapter (not a Cloudflare Worker polyfill). It makes real HTTPS requests to the exact canonical MCP path when provided a trusted, owner-approved, independently issued, short-lived site OAuth token with exact audience and `wpconnector:read`. It resolves IPv4 on each call, refuses private/reserved addresses and mixed private answers, pins the selected public IP to the TCP lookup, preserves TLS certificate hostname checks, rejects redirects and bounds requests, responses and time. IPv6-only targets are deliberately unsupported. It reconstructs a fixed read-only MCP payload rather than forwarding arbitrary input. No central token, WordPress admin Application Password, GitHub secret or general HTTP proxy is used. No public listener is implemented. The managed broker and private vault supply scoped on-demand token refresh; deployment must provision them privately and WordPress must independently validate actual token scope/audience/subject.
- The private `SITE_READ_BROKER` binding must remain absent until a verified deployment environment provides a private ingress and pinned egress, an independently authorized staging-site credential, and a current D1 grant. Do not use the Node adapter in Workers without proving its actual DNS/TLS semantics. Prefer an independently tested equivalent native Cloudflare egress if it satisfies the same controls without paid infrastructure. A `global_fetch_strictly_public` flag alone is not evidence of DNS pinning. No production binding or staging deployment changes are included.
- `test/site-read-broker.test.mjs` exercises the existing gateway through the broker and pinned transport against synthetic native MCP, DNS and HTTPS fixtures. The built Miniflare enrollment fixture covers the broker and credential lifecycle with synthetic upstream responses. Real staging WordPress, deployed TLS/DNS, and actual ChatGPT acceptance remain separate gates.

## Local Worker/broker integration fixture

`runtime-integration.mjs --broker` injects an isolated Miniflare service binding into the existing built resource Worker and calls the actual broker handler with the local D1 registry. All native WordPress replies are synthetic; no network transport, real site credential or deployed service is involved. The default suite still requires exactly two tools when the binding is absent. The additional fixture expects discovery and identity success, rejects cross-tenant actions, mutations, simulated native credential denial and revoked identity without dispatch. Run all four modes and the enrollment fixture after the pinned dependency install and builds:

```sh
npm run test:runtime
npm run test:runtime -- --staging
npm run test:runtime -- --broker
npm run test:runtime -- --staging --broker
npm run test:enrollment-runtime
```

Do not treat the existence of this test as evidence it has passed. The runtime suite requires built Workers and the pinned Miniflare dependency; a deployment remains prohibited until it and the real staging acceptance gates pass.

## Cancellation and total time limits

The gateway five-second deadline starts before its first registry query, including preflight and final readback. The broker and Node transport cancel bounded JSON readers when the caller aborts and fail closed if a stalled registry/DNS/transport resolves after cancellation. The broker and transport retain four- and three-second hard deadlines. All three read-only tool descriptors declare bounded read safety metadata; server-side authorization remains mandatory. No deployment or credential provisioning is implied.

The approval's remaining lifetime also bounds the broker and native egress deadlines. Recheck approval after every registry query and immediately before each native call, including after asynchronous DNS and credential lookup in the trusted in-process adapter. Empty payload means zero keys (including no empty-name key); fingerprints must be scalar 64-character hexadecimal strings. Expiry, cancellation or invalid results fail closed. This does not provision a live broker or credential.

## Enrollment verifier (candidate, no public route)

The existing broker and the private Node enrollment verifier use the same canonical native-read envelope, origin checks and bounded response validation. `createSiteOwnerVerifier` requires a private challenge-bound administrator-consent record and separate vault credential provider, rechecks consent before and after each credential lookup and read, and uses the same pinned HTTPS transport for actual `connector.discover` then `site.identity.inspect`. Only fresh staging read proof is returned to `createSitePairing`, which atomically consumes the challenge and grants read-only registry access. A consent record is not a public request payload: the providers must independently verify the real signed site-owner approval and native OAuth credential lifecycle. Missing, revoked, changed, mismatched, stale or failed consent/read blocks activation. No token, consent ID, WordPress fields or raw challenge is returned in the proof. The candidate provides an administrator consent flow and native credential issuance through the private managed broker; no production verifier deployment, public pairing RPC or central write transport is enabled. The Miniflare tests use actual D1 and synthetic owner consent, DNS and native HTTPS replies; do not infer live site authorization from them.

## Private enrollment service entrypoint

The existing resource Worker exports the named `SiteEnrollment` RPC entrypoint. Its `reserve` and `complete` methods are available only over an explicitly configured private Cloudflare service binding; its HTTP fetch rejects requests. The public MCP resource and read-only tool catalog are unchanged. Both operations validate the central OAuth token via the existing authorization Worker for the exact staging resource, subject and tenant. The completion verifies the same central principal again after private owner proof. An approved registry identity and site-specific independent WordPress consent remain required; neither installation nor a central read token grants WordPress access.

The entrypoint is disabled unless the exact staging issuer/resource, `SITE_ENROLLMENT_ENABLED=1`, registry and existing private `SITE_READ_BROKER` binding are present. It calls the fixed internal `/v1/pairing/verify` path on that broker, never forwarding the central bearer or raw challenge. The broker's `createPrivateOwnerProofHandler` uses bounded JSON and a deadline and requires the existing private Node owner verifier backed by authenticated consent and vault providers. It rejects public routes, bearer/cookie forwarding, wrong challenge, malformed/stale proof and production. No site secret is accepted by a public MCP tool.

The staging+broker Miniflare mode exercises the named Worker RPC, actual auth-to-resource token validation, D1 transactions, private broker proof handler and pinned native read verifier with synthetic site consent, DNS and HTTPS responses. Other modes must deny enrollment. No deployment configuration enables the entrypoint or binds a caller or broker; never expose a public proxy to this private RPC. Actual private broker hosting and live verification of the implemented owner-consent and native credential lifecycle are still required. Use an explicit staging-only deployment decision and preserve existing read routes.

## Native staging client registration (candidate)

The existing WordPress-hosted OAuth issuer now recognizes the statically registered public client `webactueel-central-mcp-staging` and exactly the staging authentication origin in the [public package profile](../plugin/wordpressconnector/central-service.json) plus `/wordpress/callback`. It reuses the original administrator/nonce/PKCE consent, opaque token, refresh and revocation machinery; no separate login, application password, or automatic grant at installation is introduced. This client is disabled by default and requires existing native OAuth opt-in, HTTPS, actual staging environment, exact canonical site and an explicit `WPCONNECTOR_CENTRAL_STAGING_ORIGIN` server pin for a designated staging installation. Its scope is strictly `wpconnector:read` even when ChatGPT's separate file-edit scope is enabled. Codes, tokens, grants, refresh reuse and revocation retain client identity; one client cannot consume or revoke the other's grant. The existing ChatGPT registration and callback behavior are preserved. Changing the environment to production denies central tokens; revoke the native grant before moving or repurposing a site rather than treating environment flags as permanent grant deletion. The candidate includes the central callback/consent controller and private token provider described below; do not enable the staging client before verified deployment and live acceptance. No production support or central write permissions are implied.

## One browser enrollment and private credential lifecycle (candidate)

The WordPress administrator settings offer a fixed `Connect ChatGPT` link for the single-connection installation profile on the explicitly pinned staging origin. The existing auth Worker handles `/wordpress/connect`, `/wordpress/central-callback` and `/wordpress/callback` only when the staging enrollment flag, exact origin, pinned central browser OAuth client, encrypted session store, named resource enrollment binding and existing private broker binding are all configured. Register the central browser client once on the existing issuer with the exact `/wordpress/central-callback`, authorization-code grant and public PKCE. This is not another MCP server or per-site ChatGPT app. Central OAuth uses the existing GitHub login and explicit consent. The WordPress step uses its existing administrator/nonce/PKCE consent and the fixed central client. Browser state is random, cookie-bound (`__Host-`, Secure, HttpOnly, SameSite=Lax), atomically consumed by D1, short-lived, capped to 16 concurrent sessions and AEAD-encrypted with a separate key; apply `schema-enrollment.sql` to the authorized staging session store. Only an exact canonical origin configured by the operator may start; no generic URL forwarding. Temporary central tokens and raw challenge never go to the WordPress broker. The callback calls the private broker with the exact binding, native code and verifier, then uses existing `SiteEnrollment.complete` with the verified central token. It only reports read-only success after the registry confirms activation. The exact pinned staging browser enrollment client receives access tokens valid for at most 300 seconds, with no refresh token. Its token exchange rejects wider scopes, other grant types and non-staging configuration; existing MCP app token defaults are unchanged. Temporary browser OAuth tokens are revoked on completion/handled failure on a best-effort basis. Expired abandoned sessions are removed on new enrollment; operator cleanup/revocation of abandoned provider grants and ingress rate limiting remain deployment gates.

`createManagedSiteBroker` composes the existing private read and owner-proof handlers, the same DNS-pinned TLS transport, native code exchange/refresh/revoke and a private SQLite AES-256-GCM vault. The vault accepts a code only for a current pending challenge and independent membership; successful WordPress PKCE exchange supplies the consent record and read token. Credentials remain encrypted in a separately protected private database/key, never in browser/registry/MCP output. Ready credentials cannot serve reads until the existing registry proves an active current grant; enrollment completion still requires both exact native reads. On-demand refresh takes a durable compare-and-swap claim before using the rotating token; concurrent/uncertain exchanges fail closed, never blindly retry, and revoke any known resulting grant where possible. Local disable precedes remote revocation, and unknown remote outcomes are not acknowledged as successful. No plaintext credential store, new provider or scheduled refresh. Private broker hosting and owner-only file/key storage, approved `SITE_ENROLLMENT` and `SITE_READ_BROKER` bindings, `SITE_ENROLLMENT_SESSIONS`, separately provisioned 32-byte hex `SITE_ENROLLMENT_KEY`, exact staging origin and one pre-registered `SITE_ENROLLMENT_CLIENT_ID` remain unconfigured in deployment. Restrict private ingress to the existing authorized services; do not expose a public broker or generic RPC proxy. Confirm actual issuer registration/redirect and rollback, bounded cleanup, rate limits and real native TLS/OAuth before activation. Production and central writes remain disabled; preserve prior routes.

## Single connection installation profile (candidate)

A fresh installation with the existing explicit staging-origin pin and no previous native or GitHub approval now selects the central route only. Ordinary administrator activation queues a short-lived navigation to the existing central connection on the next normal Plugins-screen GET after WordPress Core completes activation; the per-administrator, site-bound activation record is consumed once and no untrusted activation query parameter is used; no native OAuth mode, grant, token, GitHub approval or external request is created by activation. The single settings page and fallback notice offer only Connect ChatGPT, plus local revocation when applicable. The existing WordPress administrator/nonce/PKCE consent POST initializes the native OAuth epoch for the central client, with no separate enable switch. A central-mode approval disables the standalone OAuth client and standalone file scope; it fails closed if the staging pin is no longer valid. Central-profile settings cannot create a new legacy GitHub pairing or direct MCP application password. Existing installations with stored legacy approvals retain their routes and revocation controls until a tested migration, and existing native WordPress authentication is not removed. Local approval is explicitly not proof of central registration. No production authorization, automatic ChatGPT account linking, central write grants, live registry disconnect/re-enrollment or legacy transport retirement is inferred from this profile. The already approved site/account registration, deployed private broker and live acceptance remain prerequisites.

## Browser entry for the existing ChatGPT app (staging only)

The fixed `wordpress_site_configuration` tool offers `/wordpress/configure`
on the existing staging issuer, only with the approved private binding.
The browser page accepts a same-origin POST for one preconfigured exact
HTTPS origin. It cannot grant permissions by itself: GitHub identity
and explicit WordPress administrator consent are verified separately.
The default build has no active form. No new ChatGPT app is needed.

## Uniform managed read-only enrollment (candidate)

The same existing ChatGPT MCP URL and central account can offer the fixed
`/wordpress/managed-configure` page when the isolated control plane is
explicitly deployed with `CENTRAL_STAGING_MANAGED_READ_ENABLED=true`.
Approve each exact HTTPS origin centrally (the same single/list configuration
and private VPC relay allowlist), register a distinct public PKCE browser
client with the exact `/wordpress/managed-central-callback` URI, and set the
relay profile to `managed-read`. The native WordPress client and
`/wordpress/managed-callback` are fixed, never supplied by the caller. Use
independent staging keys and retire the prior enrollment client using
`CENTRAL_STAGING_MANAGED_READ_RETIRED_CLIENT_ID` before switching; do not switch a nonempty registry without a reviewed migration.

The same plugin offers Connect ChatGPT in its administrator settings without
requiring a per-site origin constant or `WP_ENVIRONMENT_TYPE`. WordPress
must have a canonical HTTPS root and matching REST/admin URLs, no conflicting
external OAuth issuer, and no existing native or server-pinned profile to
overwrite. Multisite remains unsupported. Existing legacy GitHub authorization
remains independent. Initial requests only offer the existing authenticated,
nonce-protected administrator consent. The exact origin, administrator,
native OAuth epoch and actual Core environment are recorded at consent;
an environment/origin change blocks the existing token. The profile cannot
issue file, draft-title or update scopes and does not treat a WordPress
installation as staging. The central owner proof and discovery report the
actual supported Core environment, not a fabricated staging marker.
The approved origin and dedicated browser client are enforced at the private
enrollment RPC and the relay as well. The browser sessions and vault use
separate profile contexts. Existing pinned staging and production profiles
retain their original authorization checks.

The candidate is not active by default. It does not authorize production
access, remove the central origin approval, migrate existing grants, or
publish or install a release. Live site enrollment, separate administrator
consent and a real ChatGPT read remain acceptance gates.

## Private Cloudflare VPC read-only staging composition

The existing staging app and issuer can now be configured with a named
`ManagedSiteRead` binding and a private SQLite Durable Object
`PrivateSiteReadVault`. Only the existing four exact internal broker routes
can reach the private vault. Central owner consent, D1 grants, OAuth rotation
and revocation are unchanged. The only native operations the VPC transport
accepts are the existing two fixed read probes and the read token/revoke
endpoints. A separate constant-time checked relay key is distinct from the
vault and enrollment keys and is not forwarded to WordPress. Node on the
relay independently resolves the configured registrable-domain origin,
rejects non-public IPv4, pins the chosen TCP address, verifies the exact
HTTPS hostname/certificate, never follows redirects and bounds I/O. There
is no public relay route, no arbitrary URL, and no global-fetch fallback.

All new bindings are off by default. To render staging configuration only,
use explicit refs for the dedicated single-host/single-port Cloudflare
Workers VPC Service, three independent secret names, GitHub browser PKCE
client and registered WordPress staging origin. See
`privateVpcStaging` in `staging-config.mjs` for exact environment keys.
The staging resource Worker owns the named broker and creates the SQLite
namespace through its export declaration. The staging auth Worker calls
that broker and the existing enrollment RPC; the enrollment sessions use
the approved staging D1, not production. Apply `schema-enrollment.sql` only
after verifying the exact staging D1 and its recovery snapshot. The
private broker host's `run-private-wordpress-egress.mjs --listen` binds
only to 127.0.0.1. Use a same-host named Cloudflare Tunnel and scoped VPC
Service only if the actual private relay mapping has been verified.
Do not expose a hostname, LAN listener, broad network or public proxy
to get around a binding failure. Do not put secret values in Git, CLI
arguments, console, request logs, or the ChatGPT conversation.

Before traffic: verify billing and access, reserve the exact approved
private service and native staging site, install a separately authorized
signed WordPress release that supports the staging client, and prove
fresh owner consent, TLS, negative authorization checks and restoration.
Stage-only service bindings must not change the default public app catalog;
after accepted read deployment refresh the existing app's tools and test
one real app read, then revoke and verify denial. Restore both Worker
deployments to the captured versions if the staging rollout fails, disable
the new binding, revoke any grants minted during the attempt and take the
private relay offline. Do not delete the encrypted vault or edit production
DNS. No WordPress write, production OAuth approval, paid resource, or live
tunnel is authorized by this source change.

`node runtime-enrollment.mjs --durable-broker` uses real local Miniflare
Workers, PKCE provider, D1, named RPC and SQLite-backed Durable Object
storing the existing encrypted vault records. It uses synthetic GitHub
and WordPress endpoints and a synthetic VPC binding. Run also the original
mode, `--vpc-egress`, the unit suite and both Worker dry runs without
provisioning. The loopback relay test exercises its actual HTTP listener.
These tests do not prove a live Cloudflare Tunnel, deployed VPC routing,
WordPress-side production support, a real ChatGPT owner grant or a write.

Official references:
- https://developers.cloudflare.com/workers-vpc/configuration/vpc-services/
- https://developers.cloudflare.com/workers-vpc/api/
- https://help.openai.com/en/articles/12584461-connecting-custom-mcp-servers-in-chatgpt

## Production WordPress reader (WordPress-side candidate only)

This change registers a separate, read-only native WordPress OAuth client
`webactueel-central-mcp-production-read`. The client uses exactly
`/wordpress/production-callback` on the existing central issuer, not the
staging callback, and does not create another ChatGPT app. It requires the
existing administrator/nonce consent, S256 PKCE, a single-site WordPress
installation reporting `production`, HTTPS and an explicit
`WPCONNECTOR_CENTRAL_PRODUCTION_READ_ORIGIN` bound to the exact origin,
native resource and administration endpoint. Existing standalone OAuth
approvals still block this profile; a valid, site-bound GitHub approval may
remain in place. The two approvals are shown and revoked independently.
Neither approval authorizes the other. There is no production
activation redirect, default grant, admin password sharing, write, file,
update or publication permission. Existing native read bearer execution
remains limited to the exact discovery and site identity probes.

Do not set the live site's pin yet. This candidate implements only the
WordPress half. The matching central start and callback paths, distinct
profile-bound registry grants and vault, real private egress, and end-to-end
consent and revocation tests must be shipped and verified first. The central
production-read profile must attest the actual production environment and
must not share staging credentials, session state, grant identity or an
egress fallback. A signed WordPress package, a recoverable site backup and
explicit administrator approval are required before trying the original
ChatGPT app. A mode or origin mismatch denies credentials while it
persists; revoke the grant before moving or restoring the configuration
instead of relying on the mismatch for permanent revocation.

## Cloudflare counterpart for the existing app's production reader

On the existing app's Workers, the production-read exception is explicitly
selected by `CENTRAL_LIVE_WORDPRESS_READ_ENABLED=true`. The app's current
MCP URL, auth issuer, OAuth KV and GitHub login are not replaced. One
approved native origin is selected at a time; the production profile is
mutually exclusive with staging enrollment and the hosting-resource
extension. This is not a multi-site deployment. No new read or write scope
is added.

Use the independent `CENTRAL_LIVE_WORDPRESS_*` refs in `staging-config.mjs`.
They require a distinct D1 registry, three independent, separately generated
secret values in the account's single Cloudflare Secret Store, a private
VPC service, and a distinct temporary browser OAuth client. In that store,
give the production keys role-specific names prefixed
`central-wp-live-read-vault-`, `central-wp-live-read-egress-`, and
`central-wp-live-read-enrollment-` with a nonempty rotation suffix. Staging
cannot bind the reserved production/keyspace names. Never point either
profile at the GitHub client secret, reuse values, or grant broader access
to the store just to deploy. The Durable Object instance, encryption contexts,
browser cookie, setup URL and both callbacks are separate from staging.
When switching profiles, supply the known inactive browser client ID
so it cannot mint a normal grant. Disable and revoke old enrollment
registrations and tokens before reverting to older code that knows nothing
about them. The real Node relay must run with
`WPC_PRIVATE_EGRESS_PROFILE=production-read` and its own exact origin and
key; neither side accepts an egress request from the other profile. Only
two native read probes are delegated, and discovery must confirm the
production environment before identity inspection.

Read-only rollout checkpoints, in order: verify both reviewed commits and an
approved signed WordPress package; identify a verified backup and restore
route; provision only approved distinct private refs and verify TLS on the
authorized host; apply the registry and enrollment schemas to the exact
dedicated D1 and approve only the known owner; verify release/rollback
versions; pin the site and get separate WordPress admin consent; refresh
tools in the existing ChatGPT app and prove the two reads. Revoke the
registry and native WordPress grants, verify denial, and restore the old
Worker versions if the canary fails. Do not copy production data into a
fixture, treat a staging environment label as production, or expose a
public relay. A persistent egress service must be independently verified
before any availability claim. This commit deploys nothing.

Run `node runtime-enrollment.mjs --production-read` after building both
Workers. It uses real local Miniflare Workers, D1 and SQLite Durable Object
storage, with synthetic GitHub, WordPress and private VPC endpoints. It
does not authenticate a real WordPress site or call the actual ChatGPT app.

### Site-originated reader: disabled-by-default candidate

The optional, tunnel-free design has an isolated Ed25519 interoperability
layer for one existing semantic action, `site.identity.inspect`. The existing opt-in MCP and signed HTTP routes, native cron event and
enrollment require independently approved deployment and local consent.
They are not enabled by default, nor an automatic fallback to the private
VPC profile. Both halves bind each message to
the exact existing app audience, site, grant, purpose and a bounded timestamp.
The allowed response matches the existing site-identity projection.

Before activation, integrate issuance and acceptance with independently
authorized site and ChatGPT grants, use durable atomic claim/revoke checks
before WordPress execution and before delivery, and protect queued responses
at rest. Bind enrolled keys to the installation and exact site; provide
rotation, rollback and revocation. The WordPress HTTP bridge must pin the
fixed HTTPS app URL, reject redirects and never accept a caller-supplied URL.
Measure the hosting timer and use a queued status if the existing tool's
synchronous timeout cannot accommodate the measured polling interval.
No changes to live deployment settings are necessary to review this draft.

The draft D1 mailbox consumes the same `central_sites`, `central_site_grants`
and `central_identity_links` conditions as the current read registry. Missing
or revoked enrollment denies queueing, leasing, submission and delivery.
Retirement is irreversible for the old binding and removes pending jobs and
receipts; reapproval requires a newly provisioned binding. Job data is limited
to the site-identity projection, encrypted with a dedicated nonextractable
AES-256-GCM key, and logically deleted after one authorized delivery. Logical
deletion is not a guarantee of physical deletion from backups; do not deploy
until retention is reviewed. Bounded expiry cleanup is performed on authorized enqueue and per-binding
poll. No production binding or central cleanup trigger is configured.
Provide secure provisioning, quality assurance and a measured timer within
the account budget before any activation.
Run the isolated, synthetic Cloudflare D1 runtime tests with
`npm run test:outbound-runtime`. No Cloudflare account is accessed.

### Generic outbound read and enrollment (disabled candidate)

The original isolated single-site pilot was intentionally pinned to one
installation to establish consent, signed messages, replay protection and
revocation before broader rollout. It is replaced by a site-independent
implementation. Both Workers and WordPress use the same protocol for every
eligible HTTPS root; no domain-specific PHP, client ID or app is created.

The existing D1 outbound registry is the authority for operator-approved
site pins. Apply the existing outbound schema and the additive
schema-outbound-read-pins.sql migration atomically on a verified isolated
registry after backup and reconciliation. The migration replaces the
current-binding view, retires old bindings lacking an independently
approved matching pin and discards their pending challenges. A pin contains
the tenant, canonical HTTPS root and its independently verified public
signing key. It is not an access grant. Active origin and signing key
uniqueness prevent reuse across installations. Retire old pins; never
reactivate, overwrite or delete historical keys. Retirement cancels only
that site's jobs, bindings and pending claims.

The one-click WordPress admin flow opens the existing central GitHub owner
authorization for the exact HTTPS origin. Before a first registration, the
operator independently approves that origin in the private
schema-outbound-origin-approvals.sql table. An existing operator pin is
authoritative; an approved new origin receives a unique local public key pin
only atomically with the verified signed first registration. No self-approved,
retired, previously registered or duplicate key can restore a central grant.
Retiring an origin approval also retires its active pins and outstanding first
claims. This migration is additive, staging-only, and must be applied on the
isolated registry after reconciliation and backup.

An existing encrypted browser session binds the central owner's OAuth state
and consent page to the exact origin, site public key, local state and
PKCE challenge. The browser returns to the canonical HTTPS WordPress
admin-post callback with a short-lived, single-use authorization code, not
a read token or a raw registration challenge. The initiating WordPress
login session derives the verifier and checks its local state and grant.
The fixed server-only exchange consumes the code and returns the bounded
registration challenge; a second one-use exchange submits its local signed
proof. No manual challenge, proof, secret or binding code is shown. The
private worker verifies the actual app signing key and encryption binding,
central owner, local site proof, pin and current registry rights. A fresh
authenticated session may recover only an identical still-current binding
after an uncertain response; it cannot revive a retired binding or grant.

WordPress derives its exact local identity from the canonical HTTPS root
and validates it against the current local grant. A copy to a different
site cannot reuse consent. The same nonce-checked administrator screen,
fixed HTTPS app URL and bounded read client apply on each installation.
The single explicit native Connect action prepares the local independent key
against the compiled public app pin and records the separate read-only grant.
A non-autoloaded encrypted record remains sealed with origin-bound key
material derived from the configured WordPress authentication keys and salts.
Existing server key constants remain authoritative, and an explicit server
opt-out denies setup. Damaged or copied records fail closed and are never
automatically replaced. The local browser return requires the same live
WordPress administrator session, matching state and grant, then automatically
exchanges the one-use code and submits the signed proof. The exact acknowledged
binding is saved before the signed initial poll and event scheduling, so a
failed schedule still permits revocation. No automatic grants on installation
or page view; no new account or external secret store.
The scope remains site.identity.inspect only; installation or a pin never
authorizes a file read, draft write, plugin update or other management
action. Local revoke stops subsequent reads; signed central revocation
retires the exact binding and its queued work. Renew via fresh local
consent and a newly approved binding.

The existing MCP tool queues one site identity read and collects the result
once by job ID. The queue verifies current membership, site/grant, pin,
signature, lease, nonce and exact result projection. Results remain
encrypted, and are released only while all current checks pass. The existing one-cycle client now also supports an explicitly approved native WordPress Cron single events, every 15 minutes with a per-origin distributed initial phase. It creates no schedule on activation, stores only the binding, origin and local consent identifier, rechecks owner consent and HTTPS on every tick, and retains no extra private key. Manual and scheduled pulls share one client. Revocation and deactivation stop the local schedule; a failed central retirement retains its binding for an explicit retry. Uninstall removes the option and event. WP-Cron depends on actual hosting loopbacks/traffic; a configured event is not proof of execution. Do not weaken the HTTPS guard for CLI or HTTP cron. The queue expires pending jobs after 30 minutes, leases after at most 25 seconds, and results after at most five minutes. Poll replay protection is a single monotonic signed timestamp per binding, while result/revoke retain nonce receipts. Expired work is purged in bounded authorized enqueue and per-binding poll paths; no separate scheduled central cleanup or deployment is implied.

#### Opt-in deploy profile (operator preflight)

CENTRAL_OUTBOUND_PILOT_ENABLED=true is the existing deployment switch for
this generic staging-only candidate. It remains incompatible with either
VPC reader profile and the staging hosting resource. It uses the independent
outbound D1 registry, existing app URLs, issuer, GitHub login and KV, separate
Secret Store roles and dedicated temporary browser client. The historical
CENTRAL_OUTBOUND_SITE and CENTRAL_OUTBOUND_SITE_PUBLIC_KEY parameters are
rejected; configure approved site pins in D1, not per-site environment
variables. This avoids Cloudflare's 5 KB environment variable limit.
Preserve the previous dedicated enrollment client references and all historical
retired client IDs when switching profiles. Pass the existing
CENTRAL_STAGING_ENROLLMENT_CLIENT_ID, CENTRAL_STAGING_MANAGED_READ_RETIRED_CLIENT_ID
and any prior CENTRAL_LIVE_WORDPRESS_ENROLLMENT_CLIENT_ID; provide any additional
retired IDs as a JSON array in CENTRAL_OUTBOUND_RETIRED_CLIENT_IDS. The auth
Worker denies these clients on consent, exchange and token validation. Never
silently drop existing retirement references or retire the normal MCP client.

Apply no schema or Worker changes to a live registry merely because tests
pass. Verify exact source CI, attested WordPress package, recovery and
rollback, independently provisioned per-site signing keys, app signing
key, secret bindings, and the exact registered callback
/wordpress/outbound-configure/callback. Back up and reconcile the actual
registry before migrating; do not replace an active VPC registry or
silently grant rights to existing sites. Both Worker dry runs require
--no-provision. First prove an actual staging installation and existing
ChatGPT app read, renewal and revocation. Other routes remain intact until
equivalent live functionality and recovery are demonstrated.

At 220 enrolled sites, a 15-minute cadence estimates 21,120 idle polls and the same number of primary poll-clock row writes per day, before job/result traffic and other account workloads. This is a capacity estimate, not a measured invoice or a guarantee. Automatic polling still requires measured HTTPS scheduling and a fleet-wide budget. Cloudflare Free has 100,000 Worker requests and 100,000 D1 rows
written per day across the account, including other workloads and index
writes. Do not enable frequent polling on the fleet without verifying
actual usage, idle-write cost, job expiry and rate limits. See
https://developers.cloudflare.com/workers/platform/limits/ and
https://developers.cloudflare.com/d1/platform/pricing/. The isolated
npm run test:outbound-runtime regression uses real local D1 with two
independently enrolled synthetic sites, renewal, key rotation, denial,
and 220 operator pins; no real hosting or live consent is inferred.

## Experimental draft-title gateway (not deployable)

The draft-title gateway adds two conditional tools, preview and apply, for one existing
unpublished post. They are absent in all checked-in deployment modes. They require
an explicit enable flag, a canonical exact origin, a private broker binding, a separately
issued `sites:draft-title` OAuth scope, and a current registry grant for the exact site.
An existing read grant, by itself, never permits an update.

The private RPC cannot accept a URL or general WordPress action from a caller.
An exact receipt and a current registry match are required after dispatch. The private
broker must independently enforce real owner consent for the exact request, draft
status, WordPress capabilities and a fresh state token under the native mutation lock.
It must verify the independently reread title, support a separately approved restore,
and fail closed without forwarding the central OAuth token or logging draft bodies.
No issuer changes, broker deployment, release package or production authorization
are included. A matching local fixture is not a live WordPress or ChatGPT test.

The central MCP gateway may prepare empty-payload read plans for exactly
`site.identity.inspect` and `connector.discover`. These are the two actions
permitted by the native WordPress OAuth read boundary in MCP/Controller.php.
No central write scope is enabled.

A new optional tool, `wordpress_site_read_execute`, is registered only if
the operator has supplied a separately verified private Worker service binding
named `SITE_READ_BROKER`. Neither default nor staging configuration supplies
this binding. **Do not bind an unverified broker or deploy this candidate.**
The candidate now includes a private broker handler and a Node-only pinned HTTPS egress adapter. No deployed service entrypoint, site credential, or private hosting/Cloudflare bridge is configured.

## Single-draft title broker (unbound candidate)

`createDraftTitleBroker` implements the gateway's private `draftTitle` contract. Its opt-in migration records a five-minute preview and an exact title HMAC (a separate non-extractable HMAC-SHA-256 key), never the text. The broker independently checks the pinned origin, authenticated gateway identity tuple and current registry write grant. It does not approve edits: a separate authenticated owner surface must show the exact title and target and approve that exact intent. Before dispatch, one conditional database update consumes the approval and rechecks the site grant, identity, expiry and preview snapshot. Unknown outcomes consume the approval; do not automatically retry or mint another intent. Confirm success only after an independent read returns the exact title for the same unpublished post and the grant remains active. Retain consumed IDs for reconciliation before applying any retention policy.

The injected private site port is intentionally not connected to the general WordPress action endpoint or the existing read credential. Before activation it must use a separately issued native site capability, check the draft predicate and snapshot against the locked WordPress state immediately before the mutation via the canonical Runner, and provide authenticated independent readback, bounded I/O and tested restoration. The deployable private RPC binding, verified owner approval surface, separate OAuth scope issuance, gated grant lifecycle, site write port, restore verification and live acceptance remain unconfigured. The npm tests exercise the broker and gateway with real SQLite predicates and synthetic native site operations; this is not WordPress or Cloudflare deployment evidence.

The private `createDraftTitleApproval` composition now shares the broker's exact title HMAC and validation. It requires a trusted, independently authenticated owner-consent verifier to attest the exact identity, title digest, snapshot, expiry and fresh administrator approval. A conditional SQL update approves only a current pending intent with an unchanged snapshot and current write grant. It neither grants site access nor mints an OAuth token. The verification callback and authenticated owner UI are not implemented by this composition; it must never be registered as an MCP tool or a public approval endpoint. Seven additional tests exercise the real SQLite approval predicate, concurrent and repeated consent, revocation, expiry, exact-title binding, synthetic write/readback and separate restoration. This does not prove a real WordPress write or recovery. The deployment remains disabled pending all native site, credential, owner-consent and actual app acceptance gates.

## Bounded central management (unbound candidate)

See [MANAGEMENT.md](MANAGEMENT.md) for the three exact capability contracts, independent grants, approval authority, unresolved-write interlock and isolated Worker/D1 regression. No new native write scope or production deployment is enabled.

## Direct execution profile (opt-in staging candidate)

Routine changes must not require an extra owner prompt after the owner has
explicitly granted the particular operation and target. The new
wordpress_draft_title_direct tool is the first bounded action family. It does
not expose the generic Runner, filesystem, Elementor or WooCommerce writes.
The previous separately approved preview/apply tools remain unchanged.

The separate OAuth scope sites:draft-title:direct is disabled by default.
The auth Worker may advertise and issue it only for the existing, independently
verified MCP client ID, exact staging issuer/resource and tenant. Code and
refresh token exchanges require the exact approved client, read scope and
direct scope; enrollment and other resources may not inherit it. The resource
Worker needs the separate private SITE_DIRECT_DRAFT_TITLE_BROKER binding and
SITE_DIRECT_DRAFT_TITLE_ENABLED='1'; neither is configured in deployment.
OAuth login alone never grants access to a WordPress site or post. ChatGPT's
own tool approval policies are independent and are not bypassed.

The optional schema-direct-draft-title.sql migration creates standing grants
and a durable request ledger, but creates no permissions. A trusted private
owner controller must verify administrator consent, exact tenant/user/site/
origin/post and native scope before creating a grant. Grants expire within
30 days; revocation precedes replacement and grant IDs are never reused.
The original central write grant and read grant remain necessary. This
first candidate permits repeated title changes only on one explicitly
authorized existing unpublished post per standing grant. Multiple approved
sites and objects use separate grants under the same app. The owner-grant
provisioning UI, native credential and verified WordPress transport are
not supplied by the fixture or this migration.

One MCP call performs an insert-only request claim, obtains a private
site port, obtains a durable pre-write recovery reference and state digest,
rechecks the current exact grant, applies the narrow change and independently
reads the persisted result. The local port must enforce current native
WordPress permission and locked snapshot/status and persist compensation
before mutation; it must never publish or modify unrelated fields.
Both manual and direct title migrations now define the same shared
canonical-origin/post lock. Each broker acquires it before native dispatch,
including when different registry records refer to the same origin. Only a
verified write or a confirmed pre-dispatch failure releases its exact claim.
A lost reply, revoked grant after dispatch or wrong readback retains the
shared lock for independent reconciliation. No expiry or automatic stealing
is permitted. If an earlier candidate schema was used, reconcile all prior
in-flight and uncertain requests before enabling this new lock; these
migrations do not infer historical outcomes. A lost lock-acquisition receipt
may also require independent reconciliation.
Concurrent or repeated requests cannot dispatch again. A lost reply, revoked
grant after dispatch or wrong readback retains an unverified object claim
and recovery reference. No blind retry or destructive automatic rollback is
allowed; independent reconciliation must establish the real site state before
releasing that claim. The ledger stores a keyed title digest, not draft text.
An explicit restore to the known original title can be a subsequent ordinary
authorized command after a verified change. Automatic native compensation
and the private reconciliation/recovery controller remain deployment gates.

Local verification with pinned dependencies, no cloud provisioning:
    npm test
    npm run build
    npm run build:auth
    node runtime-integration.mjs
    node runtime-integration.mjs --staging --broker
    node runtime-enrollment.mjs
    node runtime-direct-draft-title.mjs

The last script uses actual built OAuth and MCP Workers, genuine named
private Worker RPC and local D1. It registers synthetic OAuth clients with
the provider, proves denied scope from a different client, proves read-only
tokens cannot dispatch, and runs direct edit/restore on two synthetic native
site ports under a single direct OAuth grant. The independent database
readbacks validate the synthetic native state and retained recovery record.
It also checks request replay and revocation after OAuth refresh.
The fixture grants, fake native tables and fixture HMAC key must never be
deployed. No actual owner consent, WordPress save, external app invocation,
public latency or live restore has been demonstrated by this script.

## Cloudflare-compatible private vault storage (unbound candidate)

The existing encrypted WordPress vault can now use the synchronous SQLite
API of a SQLite-backed Durable Object through createDurableVaultDb. It uses
the same AES-256-GCM records, exact schema, owner binding, revisions and
compare-and-swap lifecycle as the Node SQLite vault. Only the four exact
internal vault statements are accepted. Mutation counts use RETURNING
rather than billing rowsWritten (which includes index operations), and BLOB
values are converted without exposing or serializing credential values.

The adapter consumes every SQL cursor before yielding and explicitly waits
for storage.sync before a code exchange, token rotation or remote revoke.
After the wait it rechecks the current claim and relevant grant. A deployed
composition must retain normal Durable Object input/output gates; do not use
allowUnconfirmed, disable output gates, expose the database or expose a token
returning RPC. Only a trusted private broker may construct the vault with a
securely managed independent key. This change does not create that broker,
provision a namespace, bind a resource, grant permissions, or migrate any
existing database. SQLite-backed Durable Objects have a free-plan option;
the account's real plan and usage limits must be verified before provisioning.

Run node runtime-durable-vault.mjs after the pinned npm install. It uses actual
local workerd Durable Object SQLite storage and synthetic native OAuth calls.
It checks exact SQL access, encrypted BLOBs, a stale CAS, concurrent code and
refresh claims, fresh vault construction from the same stored rows, revoked
registry denial, durable revocation and a revocation during storage sync.
The fixture contains no deployable WordPress credentials or owner consent.
The existing Node enrollment suite is retained.

The DNS-pinned TLS egress adapter remains Node-only. The Worker storage
adapter is NOT a substitute for verified pinned HTTPS transport or native
WordPress OAuth write support. Do not enable enrollment or management using
this change alone; no production origin or environment policy is relaxed.

## Native draft-title private Node transport and real WordPress bridge

The exact scoped native port now implements the direct broker's
prepareDraftTitle/applyDraftTitle/readDraftTitle interface using the
existing DNS-pinned Node HTTPS helper and MCP 2026-07-28 envelopes.
It validates the standing central grant binding and separate native
owner consent (tenant, subject, site, origin, post, grant and consent
IDs, exact scope, expiration and revocation) before obtaining the
credential, immediately before HTTPS dispatch and after the response.
The native request IDs and recovery ID are derived using the exact PHP
adapter contract. Only an independently verified native receipt is
returned; no bearer, unrelated post fields or arbitrary action/URL
crosses the broker boundary. The existing read vault cannot supply this
scope. The trusted separate consent and credential providers still
require implementation and accepted deployment; this resolver does
not create grants or mint credentials.

The existing Node HTTPS pinning must not run in a Cloudflare Worker.
Cloudflare's node:https client is fetch-backed and does not implement
custom lookup, servername or rejectUnauthorized options. Its
resolveOverride option does not provide arbitrary cross-zone IP
pinning. A local workerd TCP/TLS test also cannot establish deployed
edge SNI/certificate behavior. Do not weaken the DNS/TLS boundary
or enable the Worker binding merely because this private adapter
passes Node tests. A verified equivalent private transport (with no
unapproved provisioning or costs) remains a deployment gate.

References:
- https://developers.cloudflare.com/workers/runtime-apis/nodejs/http/
- https://developers.cloudflare.com/workers/runtime-apis/nodejs/https/
- https://developers.cloudflare.com/workers/runtime-apis/request/
- https://github.com/cloudflare/workerd/issues/6903

Local validation:
- npm test in central-mcp exercises the exact broker/port contract,
  scoped identity and consent denial, private/mixed DNS, receipt
  correlation, oversized responses, cancellation and restoration.
- The real WordPress bridge fixture is a second independent test:
  create a fresh internal Docker network (no published ports) and a
  fresh MariaDB 11.4 service at alias db, with the synthetic fixture
  database/user/password documented in docs/LOCAL-RUNTIME-TESTING.md.
  Start the PHP 8.3 WordPress container named
  wpdt-bridge-<10 lowercase hex characters>-wp, mount source read-only
  at /src, set WPCONNECTOR_DRAFT_FIXTURE=1 and WPCONNECTOR_DRAFT_BRIDGE=1.
  Copy the distribution and Connector to /tmp/wp as in that runbook,
  run the PHP fixture install mode, then execute
  central-mcp/runtime-native-draft-title.mjs on the real Node host with
  WPCONNECTOR_DRAFT_BRIDGE_CONTAINER set to that container name.
  Always delete the disposable containers, anonymous volumes and network.
  The private pipe passes synthetic bearer data only between the local
  test processes, not logs or repository files. It replaces the network
  transport, but uses real central SQLite claims, the native WordPress
  OAuth token exchange, modern MCP REST dispatch, WordPress title saves
  and independent MariaDB readbacks. It demonstrates modify/restore,
  protected content and other draft, and revoked central/native consent
  denial. The pipe, synthetic DNS/consent and fixture origin are not
  deployable; no edge HTTPS, actual browser owner consent, real site
  enrollment or connected ChatGPT app invocation is evidenced.

## Multiple operator-approved staging origins (candidate)

The private VPC staging profile accepts an alternative JSON array of exact
HTTPS origins via CENTRAL_STAGING_WORDPRESS_ORIGINS instead of the legacy
single-origin setting. Configure the same private list on the loopback relay
with WPC_PRIVATE_EGRESS_ORIGINS instead of WPC_PRIVATE_EGRESS_ORIGIN. Both
workers render the same list into SITE_ENROLLMENT_ORIGINS. Never combine the
single and multiple settings, or use this profile for production. Adding an
origin to the operator list is not a grant: each installation still requires
independent WordPress administrator consent, native staging identity proof,
a separate encrypted credential and an active registry grant. No arbitrary
origin, write action, public relay or cross-site token forwarding is enabled.
Removing a site grant blocks future access independently of other sites.
The runtime regression uses the existing app OAuth client, two synthetic
native sites, the built Workers, D1 and the private Durable Object vault:

    node runtime-enrollment.mjs --multi-site

This does not provision the private VPC service, secrets, relay or live site
permissions. Keep the profile disabled pending the existing deployment gates.
The list is an operator-controlled staging configuration, not unrestricted
self-service enrollment.
