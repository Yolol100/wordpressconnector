// Fixed profiles only. Select using trusted Worker configuration, never
// request input. Both preserve the existing public MCP and auth URLs.
import {STAGING,CONFIGURATION_PATH} from '../staging-config.mjs';

export const STAGING_READ='staging';
export const PRODUCTION_READ='production-read';
const make=(id,environment,client,start,central,callback,configure)=>Object.freeze({
  id,environment,client,start,central,callback,configure,
  centralRedirect:STAGING.issuer+central,wpRedirect:STAGING.issuer+callback,
});
const staging=make(STAGING_READ,'staging','webactueel-central-mcp-staging',
  '/wordpress/connect','/wordpress/central-callback','/wordpress/callback',CONFIGURATION_PATH);
const production=make(PRODUCTION_READ,'production','webactueel-central-mcp-production-read',
  '/wordpress/production-connect','/wordpress/production-central-callback','/wordpress/production-callback',
  '/wordpress/production-configure');
export const readProfile=(id=STAGING_READ)=>{
  if(id===STAGING_READ)return staging;
  if(id===PRODUCTION_READ)return production;
  throw new Error('Unsupported native WordPress read profile');
};
export const profilePaths=p=>[p.start,p.central,p.callback,p.configure];
export const ALL_ENROLLMENT_PATHS=Object.freeze([...profilePaths(staging),...profilePaths(production)]);
