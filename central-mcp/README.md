# Webactueel Central MCP - foundation (NOT deployed)

This is the first, fail-closed security layer for a single ChatGPT app controlling several WordPress websites. It does not currently expose a public MCP server, issue OAuth tokens, pair WordPress sites, or dispatch WordPress actions. Those are separate integration gates. The live WordPress Connector and all GitHub Actions remain untouched.

## Architecture

1. ChatGPT connects **once** to one Webactueel-owned HTTPS Streamable HTTP MCP server, with OAuth.
2. Each new WordPress installation obtains **one explicit site administrator consent** to register its exact canonical origin and tenant.
3. The central registry stores tenant/user access grants and site identities, not an unrestricted global WordPress administrator credential.
4. OAuth grants are bound to the central MCP audience. Site-specific delegation is separate and revocable. **Never forward a ChatGPT bearer token to a WordPress site.**
5. Every site selection is filtered by tenant, verified OAuth subject, site status, actual site grant and verified origin.
6. WordPress continues checking capabilities, policy flags, request fingerprints, idempotency and rollback for each delegated operation.
7. Existing GitHub OIDC Actions and per-site REST/MCP transports remain available throughout migration.

## Implemented and locally tested

- src/site-policy.mjs: strict HTTPS root-origin validation, per-tenant grants, a single read-only action (`site.identity.inspect`) that matches the WordPress MCP `wpconnector:read` gate, and no active write transport. `connector.setup.inspect` remains admin-only.
- src/registry.mjs: parameter-bound D1 lookups by OAuth tenant and subject, filtered again before returning results.
- schema.sql: normalized registry/grants with cross-tenant foreign-key enforcement; pairing challenges store a SHA-256 digest, **not** a bearer secret or WordPress credential.
- src/pairing-challenge.mjs: private staging enrollment coordinator. Replaces the unused storage-only reserve/consume helpers with one private service: transactional pending site + hashed 256-bit five-minute challenge, then independent owner/origin/authenticated-read proof, atomic read-only grant + activation + consumption. Active enrolled membership is required at reservation and completion. No proof or credential is accepted from a public tool. The private Node owner verifier reuses the existing pinned HTTPS transport and native MCP read validation. Its trusted consent/vault providers, owner consent UI and private credential lifecycle are still required. The same resource Worker now exports an optional private named enrollment entrypoint, gated to exact staging URLs and a verified private broker binding; it reuses the existing authorization Worker and does not expose a public pairing route. Deployment configuration leaves it disabled. No production sites can be activated through this candidate.
- test/: Node security contracts, including real SQLite enrollment transactions, OAuth provider response bounds, pairing misuse, expiry, revocation, replay, tenant isolation and SQLite foreign-key checks. These have been run locally; automatic central-MCP CI is proposed in draft PR #1479 and remains blocked by the repository's protected-workflow governance gate.

Run: node --test central-mcp/test/*.test.mjs

## Local verification

From `central-mcp/`, install both lockfiles once:

```sh
npm ci
npm ci --prefix auth
```

Then run `npm run verify`. This runs both dependency audits, all central security/registry tests, both Worker builds and both `cf deploy --dry-run --no-provision` package checks. The dry-run commands build and validate deployment packages but do not upload Workers or mutate Cloudflare resources. Do not remove the dry-run flags without explicit deployment approval.

## Identity enrollment and migration

- Successful GitHub OAuth login is not a site grant. Every registry read now requires a matching active, explicitly approved, non-revoked `central_identity_links` record for the verified numeric GitHub subject and exact tenant, as well as the existing site grant.
- The existing EU D1 registry already contains the four application tables from `schema.sql`. A read-only check on 2026-12-01 found zero sites, grants, identity links and pairing challenges; `PRAGMA foreign_key_check` returned no violations. For a different environment, apply the additive schema only after a backup and schema check. Do not insert memberships or site grants from an unverified installation. The registry administrator must first verify and approve each identity; the private pairing coordinator may create a read-only staging grant only after independent, fresh, exact site-owner and authenticated-read proof. A missing membership table fails closed.
- The current OAuth issuer still uses its configured single-account allowlist. This change denies site access immediately after registry membership revocation, but does not itself revoke the OAuth token or prevent token issuance. Verify token revocation and require fresh consent before re-enrollment; do not reactivate an identity while stale grants/tokens can regain access.
- No identity enrollment, site grant or pairing has been created, and no live WordPress website has been connected.

## Mandatory gates before a usable central service

- Cloudflare Worker using the modern stateless createMcpHandler (NOT the deprecated McpAgent), plus a properly configured OAuth provider.
- ChatGPT CIMD or DCR client registration, OAuth 2.1, PKCE, user login, explicit consent, audience validation, token refresh/revoke.
- One-use WordPress administrator pairing and proof of origin; tenant ownership, revocation and credential rotation.
- Site credentials encrypted and isolated; DNS/public IP checks on every outbound request, redirect blocking, retries and SSRF prevention.
- Implement and test WordPress-scoped delegation without bypassing GitHub OIDC, site role/capabilities or disabled WordPress file editor settings.
- Site status API and read-only tool execution, later mutating tools only with fresh preview, explicit approval, readback and rollback.
- Non-root WordPress installations need separately validated canonical path support.
- WordPress/WooCommerce integration, ChatGPT browser OAuth, multi-tenant isolation and independent staging QA.

## Verified Cloudflare state (read-only, 2026-12-01)

- The account's `andrew-baeten.workers.dev` subdomain exists, but there are no deployed Worker scripts and no custom Worker domains.
- The EU D1 database `webactueel-central-mcp-registry` exists in region EEUR. Its four application tables are present; the site, grant, identity-link and pairing-challenge tables each contain zero rows. The foreign-key check is clean.
- The EU KV namespace `webactueel-central-mcp-oauth` exists.
- The default Secrets Store has an active metadata entry named `central-auth-github-oauth-secret` with Workers scope. Its secret value was not retrieved.
- A GitHub OAuth client ID is configured in source. The GitHub OAuth app callback registration and a real browser OAuth flow have not been verified.
- Neither Worker is deployed, the configured MCP URL is not yet a live endpoint, and no WordPress site is paired. Do not auto-deploy this branch.

The central-MCP Worker configs enable sampled logs and traces with query-string redaction. Persistence is disabled pending an explicit retention and cost decision.

## Official references checked 2026-12-01

- https://developers.openai.com/api/docs/guides/custom-mcp-server
- https://github.com/modelcontextprotocol/modelcontextprotocol/blob/main/docs/specification/2025-11-25/basic/authorization.mdx
- https://developers.cloudflare.com/agents/model-context-protocol/protocol/transport/
- https://developers.cloudflare.com/agents/model-context-protocol/protocol/authorization/
- https://developers.cloudflare.com/workers/best-practices/workers-best-practices/
- https://developers.cloudflare.com/workers/configuration/compatibility-flags/#global-fetch-strictly-public
- https://developers.cloudflare.com/workers/observability/traces/workers-tracing/
- https://developers.cloudflare.com/cf/projects/
- https://developers.cloudflare.com/d1/configuration/data-location/
- https://developer.wordpress.org/rest-api/using-the-rest-api/authentication/

## Central authorization server integration (draft, no deploy)

- `auth/src/worker.mjs` is a separate `OAuthAuthorizationServer` service. It requests browser consent before redirecting to GitHub using an S256 PKCE challenge and state bound by Workers OAuth Provider.
- GitHub identity is checked against a single server-side allowlisted numeric GitHub user ID. The GitHub access token is not persisted in OAuth grant props or sent to WordPress; the verified ID is bound to tenant `team-webactueel`.
- The authorization server supports Client ID Metadata Documents, Dynamic Client Registration and `offline_access` refresh tokens. Resource Worker validates tokens over the private `AUTH_SERVER` service binding.
- The authorization server is deliberately **fail-closed** until the GitHub OAuth application, secret binding and exact callback `https://webactueel-central-auth.andrew-baeten.workers.dev/callback` are verified end-to-end. The configured client ID and active Secrets Store secret metadata are present, but the secret value was not read and the callback registration was not verified.
- The standalone `main`-based PR contains no change to the existing WordPress Connector and does not expose or activate any site. Administrator consent, origin proof and read-only WordPress delegation still require runtime acceptance. A private Webactueel Management ChatGPT plugin has been created with workflow skills only; it will be updated with the verified MCP connection after a live endpoint passes runtime acceptance.
