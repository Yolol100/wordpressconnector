# Portable central WordPress MCP (development candidate)

Goal: a single ChatGPT custom MCP connection for independently authorized
WordPress installations. The resource handler, private read registry and
pairing transaction adapter run in Node without Cloudflare Workers, D1
services, Hostinger integration, or a provider account. Existing Worker and
direct WordPress transports remain unchanged in scope and are not retired.

## Scope delivered here

- `src/central-server.mjs` is the one shared tool factory for the existing
  Worker and the portable handler. It preserves the site list, read plan,
  and optional private broker read with the existing native action allowlist.
- `src/portable-resource.mjs` provides a Web-standard Fetch handler for
  exactly one HTTPS `/mcp` resource and its OAuth protected-resource metadata.
  It uses the pinned modern MCP SDK, bounds request bodies, revalidates
  authenticated actor claims per request, and keeps private responses out of
  caches. No OAuth token issuer, unauthenticated route, public broker, or
  production listener is supplied by this module.
- `src/sqlite-read-registry.mjs` adapts a private SQLite connection to the
  existing registry's parameterized reads. Open the operator-owned database
  with SQLite read-only mode for this connection in any deployment. The
  runtime must not accept database paths or SQL from MCP.
- `src/portable-pairing.mjs` adapts the existing private pairing coordinator
  to real SQLite transactions. A site becomes active only after independent
  fresh administrator consent and exact staging-origin/native-read proof.
  Only a read grant is created; the raw pairing secret is not stored.
  Enrollment is NOT an MCP tool or an externally exposed route.

## Operator integration gates (not satisfied by the fixture)

The public-facing resource needs a verified HTTPS ingress and a trusted OAuth
issuer, with resource metadata and the exact supported ChatGPT callback/client
contract. Configure one central issuer for the approved tenant, not one
ChatGPT app per website. An independently reviewed auth adapter must validate
issuer signature or authenticated introspection, expiry, revocation, client
binding, audience, and the identity mapping to the existing approved GitHub
numeric subject. The resource independently rejects mismatched claims.

The trusted `validateToken({token, resource, issuer, signal})` callback must
return verified claims in this exact semantic shape: `active: true`, `iss`,
`aud` (exact resource URL string), `tenant_id`, `provider: 'github'`, `sub`
(verified numeric GitHub subject), `exp` (integer Unix seconds), `scopes`
(array), and `client_id`. It must never derive claims from unverified JWT
decoding, request headers other than the validated bearer, tool arguments,
or a site registration. No token is forwarded to a WordPress installation.
Use only a trusted adapter; the callback is not exposed to MCP.

The existing private enrollment controller and managed credential vault
are still pinned to the previously accepted Worker staging environment.
They have **not** been repointed to this resource. Before enabling any actual
read execution, an independent owner-authenticated portable enrollment
controller and encrypted credential vault must be accepted and supply the
existing exact proof and private broker contracts. Bind the broker only
after its ingress, staging origin, TLS/DNS-pinned site transport, credential
rotation/revocation, and recovery are verified. No production credentials,
site inventory, or authorization grants belong in the source repository.

The registry schema is unchanged (`schema.sql`). Operator setup must use
private database paths, private directory/file permissions, foreign keys,
backups, exact schema checks, transaction recovery and single-owner database
lifecycle. Never initialize/migrate a production database automatically.
SQLite is a single-node option; a different private registry backend must
preserve the same authorization and atomic enrollment semantics.

## Standalone read-only listener

The candidate includes a concrete RFC 7662 token-introspection adapter
and a Node HTTPS listener. This is a resource server, **not** an OAuth
authorization server. The external issuer must be independently approved
and support ChatGPT's authorization-code + PKCE flow, exact resource
audience, the registered MCP client, and authenticated token
introspection. The issuer must supply authoritative access-token claims
including active status, issuer, exact audience, client ID, token type
(Bearer), token_use (access), expiry, scope, tenant ID, provider (github),
and verified numeric GitHub subject. An incompatible issuer is denied;
GitHub API tokens are not accepted as central access tokens.

On an approved POSIX host with Node 24 and the pinned dependencies, use
an existing private runtime directory, owned by the service account
(mode 0700), under trusted parent directories. It must contain regular
single-link files owned by that account (mode 0600):

- hub.json: non-secret keys origin, issuer, introspection_endpoint,
  tenant_id, client_id (the exact approved MCP OAuth client),
  introspection_client_id (separate resource credential), bind_host
  (specific IP, no wildcard), port (integer).
- issuer.secret: the independent introspection client secret.
- tls.key and tls.crt: the accepted server key and certificate chain.
- registry.sqlite: the existing approved, checkpointed registry database
  with schema.sql, no WAL or outstanding journal sidecars.

The listener opens the registry read-only. It does not create or migrate
it, modify its grants, enroll sites, expose the private broker, or
enable native execution. Its initial scope is the site list and
nonexecuting read plans. Windows ACLs are not accepted by this launcher.

Only after approval of the operator runtime, credentials, exact TLS
hostname and ingress, the explicit start command from central-mcp is:

    WPC_HUB_RUNTIME_DIR=/private/approved/hub node run-portable.mjs --listen

There is no automatic service installation, public DNS, tunnel or
infrastructure provisioning. The deployment must make the exact HTTPS
resource reachable to the accepted client without trusting arbitrary
forwarded host headers. Start locally first, with synthetic credentials
and an isolated registry. Do not use the generated test certificate
outside its fixture. Never store the runtime directory, secrets or real
site data in the repository.

Additional standalone tests (POSIX, OpenSSL in PATH):

    node --test runtime-portable-tls.mjs runtime-portable-config.mjs

These use genuine loopback TLS and SQLite but synthetic issuer claims
and a test resource handler; they do not prove the composed launcher,
real external issuer, ChatGPT consent or WordPress site execution.
Run the complete pinned SDK regression and a real authorized staging
acceptance before any release. Existing staged Worker enrollment,
encrypted vault and site-owner proofs are still pinned to their
original configuration and are not repointed by this launcher.

## Test without cloud provisioning

From `central-mcp/` using the pinned dependencies and Node 24 with node:sqlite:

```sh
npm ci
node --test test/portable-resource.test.mjs test/portable-pairing.test.mjs
npm test
```

The tests use real local SQLite and the official MCP SDK with synthetic
tokens and site-owner proofs, a loopback-only HTTP fixture, two separately
approved WordPress site identities, and synthetic native WordPress replies
through the existing read broker. They cover tenant/user isolation, revoked
membership and grants, invalid token claims, body/time bounds, two-site
selection, refusal of writes, redaction, one-time pairing, transaction
rollback, and competing completion requests. They do not start a production
listener, connect ChatGPT, access a real site or prove external OAuth.

## Remaining production gates

1. Review the portable issuer/controller/credential-vault integration,
   select an approved always-available runtime, and validate real HTTPS
   authorization, account consent, revocation and recovery. No infrastructure
   creation or deployment is authorized by this PR.
2. Connect the existing private ChatGPT app to the one accepted central
   resource. Register each site via its WordPress administrator once; verify
   at least two distinct authorized staging sites and cross-site denial.
3. Keep general writes disabled. Add each supported write action only with
   exact per-site permission, native capabilities, preview, confirmation,
   independent readback, recovery and negative tests. No central token or
   registry grant bypasses WordPress security.

Official protocol sources:
- https://developers.openai.com/api/docs/guides/custom-mcp-server
- https://developers.openai.com/plugins/build/auth
- https://github.com/modelcontextprotocol/typescript-sdk/blob/main/docs/protocol-versions.md
