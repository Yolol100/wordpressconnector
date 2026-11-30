# Direct ChatGPT OAuth for WordPress Connector — candidate integration

**Status: integration candidate, not a completed ChatGPT connection or release.**
The existing GitHub Actions OIDC flow and WordPress Application Password support are unchanged.

## Trust architecture

The WordPress Connector is an **OAuth protected MCP resource**, not an authorization server.
Use an independently trusted OAuth 2.1 provider supporting:
- Authorization Code + PKCE **S256** and explicit human sign-in/consent.
- Public-client CIMD (preferred for ChatGPT) or an explicitly configured, approved
  pre-registered client. Do not use password or client-credentials grants.
- OAuth Authorization Server Metadata (RFC 8414 or OIDC discovery) with PKCE support.
- RFC 7662 token introspection over HTTPS using client_secret_basic.
- Issued **access tokens** introspecting to `active:true`, exact `iss`, `sub`,
  `aud`, `scope`, and `exp`; audience must be the **exact site's MCP URL**,
  scope includes `wpconnector:read`; token expiration must be within 1 hour.

The user must explicitly link an issuer subject to one **named existing WordPress
administrator** in the site's server configuration. No user/email/first-admin lookup,
auto-enrollment or arbitrary identity mapping is permitted. The provider must confirm
consent to this exact site/resource, not to arbitrary customer websites. Do not send
secret credentials to ChatGPT, GitHub, a file in the plugin ZIP or a chat.

## Server-side example (synthetic placeholders only)

In `wp-config.php`, outside version control, configure with real values supplied
by the trusted provider/owner:

```php
define( 'WPCONNECTOR_OAUTH_ISSUER', 'https://identity.example.invalid/realm/wordpress' );
define( 'WPCONNECTOR_OAUTH_INTROSPECTION_URL', 'https://identity.example.invalid/realm/wordpress/protocol/openid-connect/token/introspect' );
define( 'WPCONNECTOR_OAUTH_CLIENT_ID', 'wordpress-connector-private-introspection-client' );
define( 'WPCONNECTOR_OAUTH_CLIENT_SECRET', 'REPLACE_VIA_SECURE_CONFIGURATION_ONLY' );
// Optional strict pin to ONE OAuth authorization client when the provider returns RFC 7662 client_id:
define( 'WPCONNECTOR_OAUTH_EXPECTED_TOKEN_CLIENT_ID', 'CHATGPT_CLIENT_ID_FROM_TRUSTED_PROVIDER' );
define( 'WPCONNECTOR_OAUTH_ACCOUNT_SUBJECT', 'SUBJECT_FROM_TRUSTED_IDENTITY_PROVIDER' );
define( 'WPCONNECTOR_OAUTH_WORDPRESS_USER_ID', 123 );
define( 'WPCONNECTOR_OAUTH_ACCOUNT_LINK_APPROVED', true );
```

The original seven values are mandatory; `WPCONNECTOR_OAUTH_EXPECTED_TOKEN_CLIENT_ID` is optional but recommended for a fixed ChatGPT OAuth client whose provider includes the authorized client ID in RFC 7662 introspection. It must be the **authorization client ID**, not the Connector's private introspection Basic credential. If this pin is enabled, absent/wrong/array client_id is rejected with 401. For dynamic registration/CIMD providers, bind authorized clients, resource, user and consent in the issuer policy; only enable this server-side pin once an actual provider token introspection confirms a stable expected client ID. Never add a default that silently blocks legitimate dynamic clients.

Issuer and introspection endpoints must use
HTTPS on the same host/port. Localhost or HTTP setups must not be used on a real
site. Never turn this on for a generic/shared admin identity. Disable it simply
by removing the approval constant (or setting it to `false`).

## ChatGPT connection after deployment and provider setup

1. Confirm the provider supports PKCE S256 and ChatGPT's approved client registration
   (CIMD recommended). Configure its access-token audience to the *exact* MCP URL:
   `https://wordpress.example.invalid/wp-json/webactueel-wordpress-connector/v1/mcp`.
2. Install the **reviewed and signed** future Connector release. Do not install
   an unreviewed branch/ZIP on live sites.
3. Check HTTPS presence and the canonical RFC 9728 metadata URL:
   `https://wordpress.example.invalid/.well-known/oauth-protected-resource/wp-json/webactueel-wordpress-connector/v1/mcp`.
   The existing `/wp-json/webactueel-wordpress-connector/v1/oauth-resource` remains
   an optional REST alias. The hosting web server **must forward the .well-known
   path to WordPress** (some Nginx/Apache/CDN rules intercept it); a PHP route alone
   is not proof that the public URI works. HTTP 401 from the MCP resource advertises
   this canonical metadata location in `WWW-Authenticate`.
4. In ChatGPT Plugins, add a custom MCP server using this exact MCP URL, select
   OAuth, complete the authorization-provider login and consent as the linked
   account. This requires a workspace supporting custom authenticated MCP.
5. Confirm a *genuine* remote MCP OAuth handshake and read-only
   `site.identity.inspect`, then verify token expiry, invalid-audience denial,
   revoked-token denial, user-right downgrade and disconnect behavior.

## Scope and security boundaries

- The default integration grants **read-only MCP access only**. A separately approved, opt-in `wpconnector:update` scope allows only the canonical Connector release updater, never general writes.
- All OAuth bearer `tools/call` requests may execute only `connector.discover`
  or `site.identity.inspect`, `dry_run:true`, `confirm:false`, empty payload.
- GitHub OIDC and existing WordPress session/Application Password permissions are
  unchanged. OAuth bearer tokens do not grant `/execute` or `/assets` REST access.
- Introspection is a separate server-to-provider call for every bearer request.
  It sends only RFC 7662's `token` and `token_type_hint` fields, verifies the
  returned `aud` against the exact MCP URL, bounds provider responses to 16 KiB
  during download, disables redirects, verifies TLS and times out after five seconds.
  A network timeout, 4xx/5xx, malformed JSON, missing audience/scope, wrong issuer,
  wrong subject, expired token or reduced WordPress capability **fails closed**.
- **Operational rate limiting:** enforce HTTPS upstream and a trusted edge/CDN/WAF limit for the exact `/wp-json/webactueel-wordpress-connector/v1/mcp` endpoint (including rewritten `.well-known` discovery). Limit burst and sustained requests by the trusted ingress client key, not unvalidated X-Forwarded-For. Cap payload sizes and introspection traffic separately; use synthetic concurrent clients to verify 429 without leaking tokens. Check 503 handling when the identity provider is down, and forbid caching private bearer responses.
- A WordPress transient-based guard permits at most 12 introspections per verified
  web-server remote IP and 60 per site per minute. The guard is best-effort under
  concurrency; also configure a trusted CDN/WAF rate limit at the edge, especially
  behind proxies that reuse a server IP. Never trust an unvalidated X-Forwarded-For
  value as proof of a distinct client.
- The `WWW-Authenticate` bearer challenge reports `invalid_token` on invalid
  401 responses and `insufficient_scope` on missing OAuth scope, with no error
  code for the initial unauthenticated discovery challenge.
- No access token or secret is persisted or logged by the Connector.
- The introspection client secret is **server-to-provider** and is not the
  OAuth client credential used by ChatGPT for the authorization-code/PKCE flow.
  The external authorization server must support CIMD or approved DCR/client
  registration, explicit user consent and the matching ChatGPT redirect URL.
- An `isConfigured` indicator proves only local configuration. It does **not**
  mean the provider supports ChatGPT, the OAuth grant succeeded, or the linked
  WordPress user explicitly consented. Real OAuth, multisite and provider tests
  are separate gates.

## Optional, owner-approved Connector self-update from ChatGPT

This capability is **disabled by default**. Once a trusted OAuth 2.1 authorization
server has been connected, the site owner may separately configure in wp-config.php:

```php
define( 'WPCONNECTOR_OAUTH_ALLOW_SELF_UPDATE', true );
```

Before a release can be approved, the WordPress server administrator must
**independently verify the release artifact attestation** against the protected
`Yolol100/wordpressconnector` repository, trusted release workflow,
and the **exact ZIP bytes** (for example with the official `gh attestation
verify` workflow), then pin the authenticated ZIP SHA-256 in the site's
secure `wp-config.php`:

```php
// EXAMPLE PLACEHOLDER. Replace only after verifying trusted attestation.
define( 'WPCONNECTOR_OAUTH_ATTESTED_RELEASE_SHA256', 'sha256:YOUR_VERIFIED_64_HEX_DIGEST' );
```

A GitHub release ZIP/checksum pair alone **does not prove provenance**.
Without the independently verified, exact pinned digest the WordPress
approval form remains unavailable and installation is denied. The plugin
does **not** implement native Sigstore attestation verification; the manual
attestation verification/pin is an explicit release prerequisite, not proof
that any current real release was verified.

After the provider is linked and this digest is pinned, the linked owner
opens **WordPress → Plugins**, clicks **Review Connector release** to trigger a
fresh, owner-initiated verification, reviews the release tag and ZIP digest,
and then clicks **Approve this Connector release** with their real WordPress
cookie session and nonce. That approval lasts at most 10 minutes and is
one-use only. A ChatGPT-supplied `confirm:true` without this independent
server-held browser approval always fails. No arbitrary OAuth client can
create or renew the approval.

Do not enable it based on a ChatGPT prompt alone. The exact linked WordPress
account must currently possess `update_plugins`, and the access token must
contain **both** `wpconnector:read` and `wpconnector:update`. Neither scope
grants broad WordPress updates or arbitrary source-code editing.

**Provider and lifecycle acceptance:** verify the issuer advertises Authorization Code + S256 PKCE, exact allowed redirect URIs, issuer metadata, client registration or CIMD/DCR, audience restriction, user-scoped consent, bounded token lifetime, refresh token rotation/reuse rejection (if refresh is issued), token revocation and immediate 401 after disconnect. Test wrong issuer, wrong client ID, wrong resource, missing scopes, expired/revoked token, privilege removal, multiple concurrent clients and throttling. These provider features are NOT implemented by the WordPress resource server and cannot be established by local PHP-only contracts.

The update procedure in the ChatGPT MCP connection is:

1. Call `wordpress_connector_release_preview` to inspect the **latest published**
   canonical GitHub release, protected-`main` source proof, ZIP SHA-256 and
   installed version. Copy the exact **64-character** `release_fingerprint` from
   `structuredContent.result.data.release_fingerprint`; the site state token
   is **not** a substitute for this field. Preview changes no WordPress files.
2. Confirm the independent release attestation, pinned ZIP digest, offsite
   recovery plan and explicit per-release authorization. The **linked owner**
   must open WordPress **Plugins** in their own authenticated HTTPS browser,
   click **Review Connector release** (a nonce-guarded explicit verification),
   inspect the release details and then click **Approve this Connector release**. Approval lasts 10 minutes
   and cannot be issued by the OAuth client or inferred from `confirm:true`.
3. Call `wordpress_connector_release_apply` with a stable `request_id`,
   the exact preview fingerprint as `expected_fingerprint`, and `confirm:true`.
   The mutation lock, replay check, owner-approval **record ID**, and a fresh
   complete protected-source preview run **before** reserving the request ID.
   This prevents an unverified network failure from stranding a pending ID.
   The database-unique claim must still match that exact preflighted approval
   ID, even if a second approval replaced it while verification ran. The
   guarded updater streams ZIP bytes with a 20 MiB + 1 byte HTTP transfer cap
   and verifies checksum, protected source and installation preconditions
   before consuming approval. Provably pre-upgrader failures are terminal;
   once WordPress Core begins the upgrader, an uncertain outcome remains
   pending for manual reconciliation. Repeat the **same** request ID to replay
   a completed result. A new ID requires fresh owner approval. Never blindly
   retry an unknown outcome.
4. The existing `connector.update.apply` rechecks the canonical GitHub
   `releases/latest` metadata, checksum, plugin ZIP identity and exact
   protected-`main` source before the WordPress Core Upgrader runs. The
   repository ancestry/tree check is **not a replacement** for the separately
   verified artifact attestation and manual digest pin. Core temporary
   backups may help with installation/readback failure; **post-success
   rollback is not guaranteed**. Independently verify installed version,
   activation, HTTPS presence and representative authenticated read operations.

Never allow ChatGPT to submit raw PHP, arbitrary Git branches, file paths,
external ZIP URLs or credentials as upgrade inputs. Development happens in
a GitHub PR; tests, security review, approval and a separately published
release precede any live installation. This feature installs no draft commit.

**Important:** the OAuth protected-resource code is merged on `main`, but that does not
enable ChatGPT itself. A real provider with OAuth Authorization Code + PKCE,
approved user consent, site-local confidential introspection settings,
workspace MCP registration and production-host `.well-known` routing
remain separate prerequisites. Until these pass, the new tools remain
unavailable on live WordPress.

## Release decision

Do not merge/publish/deploy based solely on local contracts. The release executor
must verify OAuth trust boundaries, run WordPress/MySQL integration and the
exact-provider handshake on owner-approved staging, confirm the already merged
protected workflow from PR #1273 on protected main, and preserve rollback. A
separate reviewer is not required; the same executor may perform these checks.
Explicit owner approval, provider authorization and all technical security gates
remain mandatory. No unapproved provider or credentials are configured by this
repository change.
