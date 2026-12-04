// Non-secret references for explicit staging mode only. Never provision here.
export const CONFIGURATION_PATH='/wordpress/configure';
export const STAGING = Object.freeze({
  authName: 'webactueel-central-auth-staging',
  resourceName: 'webactueel-central-mcp-staging',
  issuer: 'https://webactueel-central-auth-staging.andrew-baeten.workers.dev',
  resource: 'https://webactueel-central-mcp-staging.andrew-baeten.workers.dev/mcp',
  tenant: 'team-webactueel-staging',
  secretName: 'central-auth-staging-github-oauth-secret',
});

export function isStagingMode(mode, isPreview = false) {
  if (isPreview) throw new Error('Central MCP previews are not configured');
  if (mode === 'staging') return true;
  if (mode === undefined || mode === 'production' || mode === 'development') return false;
  throw new Error('Unsupported central MCP configuration mode');
}

function reference(env, key, pattern, forbidden = '') {
  const value = env[key];
  if (typeof value !== 'string' || !pattern.test(value) ||
      value.toLowerCase() === forbidden.toLowerCase()) {
    throw new Error('Missing or unsafe staging reference: ' + key);
  }
  return value;
}

export function stagingRegistry(env, productionId) {
  return reference(env, 'CENTRAL_STAGING_D1_ID',
    /^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/i, productionId);
}

export function stagingAuth(env, productionKvId, productionClientId) {
  return {
    kvId: reference(env, 'CENTRAL_STAGING_KV_ID', /^[a-f0-9]{32}$/i, productionKvId),
    clientId: reference(env, 'CENTRAL_STAGING_GITHUB_CLIENT_ID', /^[A-Za-z0-9_]{12,128}$/, productionClientId),
    userId: reference(env, 'CENTRAL_STAGING_GITHUB_USER_ID', /^[1-9][0-9]{2,19}$/),
  };
}
