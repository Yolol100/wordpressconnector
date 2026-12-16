// Fixed profiles only. Select using trusted Worker configuration, never
// request input. Both preserve the existing public MCP and auth URLs.
import {STAGING,PRODUCTION,CONFIGURATION_PATH} from '../staging-config.mjs';

export const STAGING_READ='staging';
export const PRODUCTION_READ='production-read';
export const MANAGED_READ='managed-read';
const make=(id,environment,issuer,resource,tenant,client,start,central,callback,configure)=>Object.freeze({
  id,environment,issuer,resource,tenant,client,start,central,callback,configure,
  centralRedirect:issuer+central,wpRedirect:issuer+callback,
});
const staging=make(STAGING_READ,'staging',STAGING.issuer,STAGING.resource,STAGING.tenant,'webactueel-central-mcp-staging',
  '/wordpress/connect','/wordpress/central-callback','/wordpress/callback',CONFIGURATION_PATH);
const production=make(PRODUCTION_READ,'production',PRODUCTION.issuer,PRODUCTION.resource,'team-webactueel','webactueel-central-mcp-production-read',
  '/wordpress/production-connect','/wordpress/production-central-callback','/wordpress/production-callback',
  '/wordpress/production-configure');
const managed=make(MANAGED_READ,MANAGED_READ,STAGING.issuer,STAGING.resource,STAGING.tenant,'webactueel-central-mcp-managed-read',
  '/wordpress/managed-connect','/wordpress/managed-central-callback','/wordpress/managed-callback',
  '/wordpress/managed-configure');
export const readProfile=(id=STAGING_READ)=>{
  if(id===STAGING_READ)return staging;
  if(id===PRODUCTION_READ)return production;
  if(id===MANAGED_READ)return managed;
  throw new Error('Unsupported native WordPress read profile');
};
export const profilePaths=p=>[p.start,p.central,p.callback,p.configure];
// Managed read access never derives a staging/write permission from the
// WordPress environment. Verify and return its actual, known Core value.
export const matchesReadEnvironment=(expected,actual)=>expected===MANAGED_READ
  ? ['local','development','staging','production'].includes(actual)
  : actual===expected;
export const ALL_ENROLLMENT_PATHS=Object.freeze([...profilePaths(staging),...profilePaths(production),...profilePaths(managed)]);
