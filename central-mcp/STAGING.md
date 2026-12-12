# Central MCP staging deployment preparation

Status: configuration and isolated runtime verification only. This does not authorize provisioning, deploying, connecting an actual user or pairing a WordPress site.

## Environment boundary

Use `cf --mode staging` (the pinned local CLI via `npx cf`); never deploy this candidate without an explicit staging mode. Production/default configuration remains available for existing local verification. Unsupported modes and unconfigured Worker Previews fail closed.

Staging uses:
- `webactueel-central-auth-staging` and `webactueel-central-mcp-staging` Workers, with the resource binding targeting only the staging auth Worker.
- A dedicated EU D1 registry and KV namespace, not the existing production-intended IDs.
- A separate GitHub OAuth application with the exact callback at the staging authentication origin in the [public package profile](../plugin/wordpressconnector/central-service.json) plus `/callback`, and a verified allowed user.
- A separate `central-auth-staging-github-oauth-secret` entry in the account Secrets Store. Cloudflare currently supports one Secrets Store per account, so use a distinct secret entry, not a shared secret value or a second store.
- A separate `team-webactueel-staging` tenant with no implicit memberships or site grants.

The configuration accepts explicit non-secret environment references: `CENTRAL_STAGING_D1_ID`, `CENTRAL_STAGING_KV_ID`, `CENTRAL_STAGING_GITHUB_CLIENT_ID`, and `CENTRAL_STAGING_GITHUB_USER_ID`. Missing, malformed or known production references are refused. Never put secret values in these settings, the repository or a chat. Before deploying, verify all references against account metadata, resource ownership, data location, actual OAuth application callback and the intended cost/permission scope. Syntax checks alone cannot prove ownership.

## Local checks (no upload or provisioning)

Install the two pinned dependency trees using npm ci in central-mcp and auth. Run the ordinary unit tests. With synthetic non-production reference values supplied only to the test process, run:
```sh
npx cf deploy --mode staging --dry-run --no-provision
(cd auth && npx cf deploy --mode staging --dry-run --no-provision)
npm run test:runtime -- --staging
```
Inspect the two generated worker.config.json files: staging names, exact origins, staging-only service binding, D1/KV references, dedicated secret name, and nonpersisted redacted observability. The runtime regression uses isolated Miniflare bindings and mocked GitHub, not the real staging resources. It proves neither live OAuth nor ChatGPT compatibility. Run ordinary default-mode builds and the default runtime regression too.

## Acceptance gates before connection

1. Review and accept exact source and dependency revisions; run the protected checks without overrides.
2. Obtain authorization for resource creation, costs, staging deployment and the separate OAuth app. Confirm resource names/IDs and absence of conflicting resources. Apply the schema to the empty dedicated registry only after verifying its target. Record resource inventory and rollback ownership.
3. Verify staging OAuth app registration and callback; place its secret directly in the dedicated Secrets Store entry without revealing its value. Deploy the auth Worker first and the resource Worker second only under the approved staging mode. Verify deployed bindings and metadata.
4. Test real user consent, PKCE, client registration, discovery, token exchange, refresh, revoke, disconnect, denial, and identity/tenant isolation. Confirm actual ChatGPT protocol/client compatibility (the existing local suite covers 2026-07-28).
5. Connect the private Webactueel plugin only to the verified staging MCP URL. Initially expose only registry list and nonexecuting read-plan tools. Do not grant WordPress access merely because login succeeded.
6. Site pairing and delegated read execution require independent per-site administrator consent, origin verification, scoped credentials, and staging acceptance. No production writes or site enrollment are permitted by this preparation.

Rollback: remove the staging MCP connection and revoke test grants/tokens; disable or roll back only the two dedicated staging Workers. Preserve unrelated resources. A Worker rollback does not restore its database or KV state. Remove test data or dedicated resources only after exact ownership and cleanup approval are confirmed.

References:
- https://developers.cloudflare.com/cf/projects/
- https://developers.cloudflare.com/cf/projects/cloudflare-config/
- https://developers.cloudflare.com/workers/previews/configuration/
- https://developers.cloudflare.com/secrets-store/manage-secrets/
