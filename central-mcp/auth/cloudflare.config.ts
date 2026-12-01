import {bindings, defineConfig} from 'cf/config';
import {STAGING, isStagingMode, stagingAuth} from '../staging-config.mjs';

export default defineConfig(({mode, isPreview}) => {
  const staging = isStagingMode(mode, isPreview);
  const productionKvId = '9112d5d0c4b34e0ba8e28ae6737506e4';
  const productionClientId = 'Ov23li4w6NyZWDQ5kEa0';
  const selected = staging ? stagingAuth(process.env, productionKvId, productionClientId) : {
    kvId: productionKvId, clientId: productionClientId, userId: '22932777',
  };
  return {
  worker: {
    name: staging ? STAGING.authName : 'webactueel-central-auth',
    entrypoint: './src/worker.mjs',
    compatibilityDate: '2026-11-22',
    compatibilityFlags: ['nodejs_compat', 'global_fetch_strictly_public'],
    observability: {
      enabled: true,
      headSamplingRate: 0.1,
      redactQueryString: true,
      logs: {
        enabled: true,
        headSamplingRate: 0.1,
        invocationLogs: true,
        // Avoid persisted log ingestion until retention and cost are approved.
        persist: false,
      },
      traces: {
        enabled: true,
        headSamplingRate: 0.05,
        // Avoid persisted trace ingestion until retention and cost are approved.
        persist: false,
      },
    },
    env: {
      OAUTH_KV: bindings.kv({id: selected.kvId}),
      ISSUER: bindings.text(staging ? STAGING.issuer : 'https://webactueel-central-auth.andrew-baeten.workers.dev'),
      MCP_SERVER_URL: bindings.text(staging ? STAGING.resource : 'https://webactueel-central-mcp.andrew-baeten.workers.dev/mcp'),
      DEPLOYMENT_MODE: bindings.text(staging ? 'staging' : 'production'),
      TENANT_ID: bindings.text(staging ? STAGING.tenant : 'team-webactueel'),
      GITHUB_ALLOWED_USER_ID: bindings.text(selected.userId),
      GITHUB_CLIENT_ID: bindings.text(selected.clientId),
      GITHUB_CLIENT_SECRET: bindings.secretsStoreSecret({
        storeId: '7a6cddd59ea6486380347454d35f98f4',
        secretName: staging ? STAGING.secretName : 'central-auth-github-oauth-secret',
      }),
    },
  },
  };
});
