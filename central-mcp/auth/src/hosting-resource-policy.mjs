import {STAGING} from '../../staging-config.mjs';

export const HOSTING_READ_SCOPE='hosting:read';
// Fixed separate staging audience; never accept a client-selected target.
export const HOSTING_STAGING_RESOURCE=STAGING.issuer.replace(
  '://webactueel-central-auth-staging.', '://webactueel-hostinger-mcp-staging.'
)+'/mcp';

export function hostingResourcePolicy(env){
  const primary=env.MCP_SERVER_URL,enabled=env.HMP_ENABLE_HOSTING_RESOURCE==='true';
  const options={resources:[primary],scopesSupported:['sites:read','offline_access']};
  if(!enabled){
    if(env.HMP_ENABLE_HOSTING_RESOURCE!==undefined&&env.HMP_ENABLE_HOSTING_RESOURCE!=='false')throw new Error('Invalid hosting enable flag');
    return {options,accept:({resource})=>resource===primary,enabled};
  }
  if(env.DEPLOYMENT_MODE!=='staging'||env.ISSUER!==STAGING.issuer||
     primary!==STAGING.resource||env.TENANT_ID!==STAGING.tenant||
     env.HMP_HOSTING_RESOURCE!==HOSTING_STAGING_RESOURCE)throw new Error('Unapproved hosting resource');
  return {enabled,options:{
    resources:[primary,HOSTING_STAGING_RESOURCE],
    scopesSupported:['sites:read',HOSTING_READ_SCOPE,'offline_access'],
    defaultResource:primary,legacyGrantResource:primary,
  },accept({resource,scope}){
    if(!Array.isArray(scope)||scope.some(s=>typeof s!=='string'))return false;
    if(resource===primary)return scope.every(s=>['sites:read','offline_access'].includes(s));
    return resource===HOSTING_STAGING_RESOURCE&&scope.includes(HOSTING_READ_SCOPE)&&scope.every(s=>[HOSTING_READ_SCOPE,'offline_access'].includes(s));
  }};
}
