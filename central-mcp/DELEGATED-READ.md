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

The existing WordPress-hosted OAuth issuer now recognizes the statically registered public client `webactueel-central-mcp-staging` and exactly `https://webactueel-central-auth-staging.andrew-baeten.workers.dev/wordpress/callback`. It reuses the original administrator/nonce/PKCE consent, opaque token, refresh and revocation machinery; no separate login, application password, or automatic grant at installation is introduced. This client is disabled by default and requires existing native OAuth opt-in, HTTPS, actual staging environment, exact canonical site and an explicit `WPCONNECTOR_CENTRAL_STAGING_ORIGIN` server pin for a designated staging installation. Its scope is strictly `wpconnector:read` even when ChatGPT's separate file-edit scope is enabled. Codes, tokens, grants, refresh reuse and revocation retain client identity; one client cannot consume or revoke the other's grant. The existing ChatGPT registration and callback behavior are preserved. Changing the environment to production denies central tokens; revoke the native grant before moving or repurposing a site rather than treating environment flags as permanent grant deletion. The candidate includes the central callback/consent controller and private token provider described below; do not enable the staging client before verified deployment and live acceptance. No production support or central write permissions are implied.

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

### Site-originated reader: disabled protocol draft

The optional, tunnel-free design has an isolated Ed25519 interoperability
layer for one existing semantic action, `site.identity.inspect`. It adds
no tool, public route, job scheduler, grant, deploy flag or credential. It is
not a fallback to the private VPC profile. Both halves bind each message to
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
until retention is reviewed. A bounded cleanup call is provided but not
scheduled. No production binding or scheduler is configured. Provide provisioning,
quality assurance and a payment-free measured timer before any activation.
Run the isolated, synthetic Cloudflare D1 runtime tests with
`npm run test:outbound-runtime`. No Cloudflare account is accessed.

Candidate wiring (not configured): the existing OAuth-protected MCP worker can
queue a site identity read, then collect it once with the returned job ID.
Site polling, response submission and revocation use fixed first-party HTTPS POST
paths and signed envelopes, not forwarded WordPress or ChatGPT bearer tokens. These paths fail closed
unless all exact existing-app, pilot-origin, database, separate secret and
dedicated rate-limit bindings are present. With no explicit bindings, the
new MCP tool does not exist and these paths return 404. WordPress has a
one-cycle client that verifies the pinned Cloudflare job and current local
outbound grant, calls the existing fixed identity adapter, and
rechecks local consent before returning a bounded response. It registers
no schedule, REST action, credentials or automatic invocation. No path
allows a draft write, file read, plugin change or caller-selected URL.

Remaining rollout blockers: secure key provisioning, rotation, measured
scheduler timing on the actual hosting in an acceptable HTTPS context, and
original-app live acceptance. Do not weaken the HTTPS guard for a scheduler.

Enrollment candidate (not an HTTP handler): an already authorized central
owner prepares a five-minute proof for the exact pilot, after independently
checking the site signing public key in their authenticated WordPress
administration. Only a hash of the one-time challenge is retained. The
WordPress signer requires a current administrator and the exact active local
outbound read grant and signs the exact app, origin, challenge, expiry and
independently pinned app signing key. Completion is transactionally one-use;
it rechecks the same tenant, user, site and registry permission. Changing or
revoking permission invalidates an unfinished challenge. Rotation requires
retiring the old binding and enrolling again. No local grant identifier, private key
or bearer token is returned by the proof.

This is **second-stage enrollment** for a site already present and approved
in the central registry. The pilot's deployed registry is not populated by
these helpers. Use the distinct first approval path for an empty dedicated
registry.
Never display or transport a raw challenge through ChatGPT tool output,
URL parameters, logs or conventional email.

The first-registration candidate is a separate disabled private service
entrypoint, `OutboundFirstSetup`. It is limited to the exact existing app,
server-pinned owner identity, pilot origin and independently pinned key pair
of public keys. Its authenticated prepare step creates a hashed challenge
without activating a site. On valid administrator-signed site proof it can
atomically create the first identity link (without overwriting or reviving
an existing one), site, read-only grant and outbound binding. It cannot
reactivate an already registered or revoked site. No production resource
binds this entrypoint.

The draft browser handoff reuses the existing issuer with a dedicated,
short-lived PKCE browser client. All browser state is encrypted and consumed
once; no refresh token or public registration endpoint is introduced for this
flow. The browser proof form is same-origin and requires its secure session.
WordPress has an administrator-only nonce-checked Settings screen, explicitly
disabled by default, to approve and sign the one-time challenge. The screen
never accepts or displays a secret key or native OAuth grant.

Still required: secure provisioning of site/server keys, exact OAuth callback
registration on the existing issuer, private Worker bindings and
infrastructure validation. Do not deploy or activate it from the test fixtures.

The WordPress consent screen now has a separate explicit local grant for
`site.identity.inspect`, rather than depending on the old inbound native OAuth
token exchange. It is bound to the exact pilot URL, existing administrator and
both signing keys, expires, and can be removed by an administrator. No WordPress
or central OAuth token is created or modified. Re-check the grant immediately
before reading and submitting. Local revoke stops WordPress from sending
results. With the exact binding code, WordPress can also send a signed
Cloudflare retirement request; only report that after its explicit 204.
The browser screen can start a single manual pull using an enrolled binding;
this is not background scheduling.

The site-side signing key and pinned app public key still need secure, separate
provisioning. With no server flag and exact local keys, the screen and client
remain inactive. Do not paste private keys in a browser field or a chat.

#### Opt-in deploy profile (operator preflight)

The `CENTRAL_OUTBOUND_PILOT_ENABLED=true` profile is valid only in the
existing app's staging-named Worker configuration, only for
`https://andrewbaeten.nl`, and is incompatible with either VPC reader
profile or the staging hosting resource. It pins a dedicated registry,
separate Secret Store roles and a dedicated temporary browser client.
The profile keeps the existing app URLs, GitHub login, OAuth issuer and KV.
Both Worker dry runs must use `--no-provision` first. Dry runs do not access
or create cloud resources.

Preflight requires exact source CI, an attested WordPress package, recovery
access and snapshot-free rollback tested with the exact prior package,
the EU registry migration, matching independently provisioned public keys
and secret bindings, and the exact callback
`/wordpress/outbound-configure/callback` registered on the existing issuer.
Before updating Workers, record both prior versions and verify the rollback
permissions separately. Never set this profile for an unrelated staging
site. Do not bind pilot secrets to shared testing resources.
