import {canonicalSiteOrigin} from './src/site-policy.mjs';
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

// This only renders references chosen by the operator. It never makes a
// new service, migration, key or scope available in the default build.
export function privateVpcStaging(env,staging) {
  const enable=env.CENTRAL_STAGING_PRIVATE_VPC_ENABLED;
  if(enable===undefined||enable==='false')return null;
  if(enable!=='true'||!staging)throw new Error('Private VPC is staging only');
  const origin=env.CENTRAL_STAGING_WORDPRESS_ORIGIN;
  if(canonicalSiteOrigin(origin)!==origin)throw new Error('An exact HTTPS WordPress origin is required');
  const pattern=/^[a-z0-9][a-z0-9_-]{7,119}$/i;
  const storeId=reference(env,'CENTRAL_STAGING_PRIVATE_SECRET_STORE_ID',/^[a-f0-9]{32}$/i);
  const vault=reference(env,'CENTRAL_STAGING_PRIVATE_VAULT_SECRET_NAME',pattern);
  const egress=reference(env,'CENTRAL_STAGING_PRIVATE_EGRESS_SECRET_NAME',pattern);
  const enrollment=reference(env,'CENTRAL_STAGING_ENROLLMENT_SECRET_NAME',pattern);
  if(new Set([vault,egress,enrollment]).size!==3||[vault,egress,enrollment].includes(STAGING.secretName))throw new Error('Dedicated independent secret references required');
  return {
    origin,storeId,vault,egress,enrollment,
    service:reference(env,'CENTRAL_STAGING_PRIVATE_VPC_SERVICE_ID',/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/i),
    client:reference(env,'CENTRAL_STAGING_ENROLLMENT_CLIENT_ID',/^[a-zA-Z0-9_-]{12,128}$/),
  };
}
