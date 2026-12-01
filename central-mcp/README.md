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

- src/site-policy.mjs: strict HTTPS root-origin validation, per-tenant grants, two explicitly allowlisted read plans, no active write transport.
- src/registry.mjs: parameter-bound D1 lookups by OAuth tenant and subject, filtered again before returning results.
- schema.sql: normalized registry/grants with cross-tenant foreign-key enforcement; pairing challenges store a SHA-256 digest, **not** a bearer secret or WordPress credential.
- src/pairing-challenge.mjs: isolated storage-only 256-bit random, five-minute, one-use pairing challenge reservation and atomic consumption. This code has **no public endpoint**, does not authenticate WordPress administrators, and never activates a site. Only wire it after independent per-site administrator authentication, consent, exact-origin verification, and a trusted caller boundary are implemented.
- test/: 34 Node security tests, including pairing misuse, expiry, revocation and replay; SQLite foreign-key isolation is also covered by CI.

Run: node --test central-mcp/test/*.test.mjs

## Identity enrollment and migration

- Successful GitHub OAuth login is not a site grant. Every registry read now requires a matching active, explicitly approved, non-revoked `central_identity_links` record for the verified numeric GitHub subject and exact tenant, as well as the existing site grant.
- Apply the additive `schema.sql` migration to the intended registry only after a backup and schema check. Do not insert memberships or site grants automatically; the registry administrator must verify and approve each identity. A missing membership table fails closed.
- The current OAuth issuer still uses its configured single-account allowlist. This change denies site access immediately after registry membership revocation, but does not itself revoke the OAuth token or prevent token issuance. Verify token revocation and require fresh consent before re-enrollment; do not reactivate an identity while stale grants/tokens can regain access.
- The migration and enrollment have not been run against Cloudflare or any live WordPress website.

## Mandatory gates before a usable central service

- Cloudflare Worker using the modern stateless createMcpHandler (NOT the deprecated McpAgent), plus a properly configured OAuth provider.
- ChatGPT CIMD or DCR client registration, OAuth 2.1, PKCE, user login, explicit consent, audience validation, token refresh/revoke.
- One-use WordPress administrator pairing and proof of origin; tenant ownership, revocation and credential rotation.
- Site credentials encrypted and isolated; DNS/public IP checks on every outbound request, redirect blocking, retries and SSRF prevention.
- Implement and test WordPress-scoped delegation without bypassing GitHub OIDC, site role/capabilities or disabled WordPress file editor settings.
- Site status API and read-only tool execution, later mutating tools only with fresh preview, explicit approval, readback and rollback.
- Non-root WordPress installations need separately validated canonical path support.
- WordPress/WooCommerce integration, ChatGPT browser OAuth, multi-tenant isolation and independent staging QA.

Cloudflare account currently has no Workers, and no OAuth identity provider or central hostname has been configured. This branch must not auto-deploy.

## Official references checked 2026-11-22

- https://developers.openai.com/api/docs/guides/custom-mcp-server
- https://github.com/modelcontextprotocol/modelcontextprotocol/blob/main/docs/specification/2025-11-25/basic/authorization.mdx
- https://developers.cloudflare.com/agents/model-context-protocol/protocol/transport/
- https://developers.cloudflare.com/agents/model-context-protocol/protocol/authorization/
- https://developer.wordpress.org/rest-api/using-the-rest-api/authentication/

## Central authorization server integration (draft, no deploy)

- `auth/src/worker.mjs` is a separate `OAuthAuthorizationServer` service. It requests browser consent before redirecting to GitHub using an S256 PKCE challenge and state bound by Workers OAuth Provider.
- GitHub identity is checked against a single server-side allowlisted numeric GitHub user ID. The GitHub access token is not persisted in OAuth grant props or sent to WordPress; the verified ID is bound to tenant `team-webactueel`.
- The authorization server supports Client ID Metadata Documents, Dynamic Client Registration and `offline_access` refresh tokens. Resource Worker validates tokens over the private `AUTH_SERVER` service binding.
- The authorization server is deliberately **fail-closed** without an independently created GitHub OAuth application, its client ID + secret in Cloudflare encrypted Worker secrets, and an exact callback `https://webactueel-central-auth.andrew-baeten.workers.dev/callback`.
- The standalone `main`-based PR contains no change to the existing WordPress Connector and does not expose or activate any site. Administrator consent, origin proof, read-only WordPress delegation and ChatGPT plugin installation still require runtime acceptance.
