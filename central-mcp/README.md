# Webactueel Central MCP

One existing ChatGPT app, one central OAuth/MCP service, and one WordPress Connector installation per site. This candidate implements staging-only enrollment and two delegated read actions. It is not a production release.

## Architecture and security

- The resource Worker uses stateless `createMcpHandler`; the existing authorization Worker supplies OAuth, client registration, GitHub identity verification and PKCE through the private `AUTH_SERVER` binding.
- Each installation requires explicit WordPress administrator consent and an approved central identity. Activation alone grants no permission. The candidate single-connection profile starts enrollment automatically only on the exact pinned staging origin.
- D1 stores site identities, tenant/user grants and hashed one-use pairing challenges. It never stores WordPress credentials or a raw pairing secret.
- The private enrollment controller, broker and encrypted credential vault provide staging registration, origin verification, two authenticated native reads, atomic read-only activation, rotation and revocation. They remain disabled in deployment configuration until separately authorized.
- Every read requires current identity membership, exact site grant and verified origin. The central bearer is never forwarded to WordPress. The gateway independently validates the broker's returned identity and bounded results.
- The central tools list approved sites, prepare a nonexecuting read plan, and (only with a verified private broker binding) execute `site.identity.inspect` or `connector.discover`. There is no central write transport.
- Native WordPress capabilities and existing GitHub OIDC/REST/MCP transports remain intact pending tested migration and equivalent live management and recovery.

See [DELEGATED-READ.md](DELEGATED-READ.md) for the exact enrollment, credential, transport and response contracts and [STAGING.md](STAGING.md) for deployment boundaries and rollback.

For the independent Node/SQLite resource and private pairing candidate, see [PORTABLE.md](PORTABLE.md). It does not change the existing Worker staging deployment or enable actual site access.

## Local verification

From `central-mcp/`, install both pinned dependency trees:

```sh
npm ci
npm ci --prefix auth
npm run verify
npm run test:runtime
npm run test:runtime -- --staging
npm run test:runtime -- --broker
npm run test:runtime -- --staging --broker
npm run test:enrollment-runtime
```

`verify` runs both dependency audits, Node security/registry tests, both Worker builds and package dry-runs. The dry-runs use `--dry-run --no-provision`; they do not upload Workers or modify Cloudflare. Do not remove those flags without explicit approval. The runtime suites exercise real isolated Worker/RPC/D1/provider behavior with synthetic upstream WordPress and GitHub responses. They do not prove live site access. The automatic central-MCP CI workflow remains a separately protected governance proposal (PR #1479).

## Deployment and identity gates

The previous read-only infrastructure snapshot (2026-12-01) predates the two staging Workers. As verified on 2026-12-03, the staging auth/resource Workers and separate staging registry exist; the private broker and enrollment bindings/session configuration are not deployed. Consult current account metadata and the exact candidate acceptance record before any deployment; do not treat historical observations as current authorization.

- Use the existing staging resources only after verifying ownership, isolation, costs, rollback and exact OAuth client registration/callbacks. Keep production disabled.
- Verify and approve registry identity membership separately. The existing issuer uses a single-account allowlist. Login alone does not grant access. Revoked membership hides sites even if an OAuth token remains valid; revoke stale grants/tokens before re-enrollment.
- Apply additive registry/session schemas only to the independently verified authorized target after backup and schema checks. Do not grant permissions from installation or a presence endpoint.
- Prove private ingress, pinned public-IP TLS egress, credential isolation and real site-owner consent, including denial, rotation and revocation.
- Verify the existing ChatGPT app against the live staging endpoint and actual site discovery/read behavior. Do not create a replacement app or per-site MCP server.
- Non-root WordPress installations, additional native actions and mutations require separate compatibility and authorization tests. Do not retire existing transports until live feature parity and rollback are established.

## Official references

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
