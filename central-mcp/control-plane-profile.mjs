import {STAGING,PRODUCTION} from './staging-config.mjs';

export const PRODUCTION_TENANT='team-webactueel';

// Resolve only the immutable issuer/resource pair selected by the deployed
// Worker. A request can never choose or override its control-plane identity.
export function controlPlaneProfile(env){
  if(!env||typeof env!=='object')return null;
  const issuer=env.AUTH_SERVER_URL??env.ISSUER;
  const resource=env.MCP_SERVER_URL;
  if(env.DEPLOYMENT_MODE==='staging'&&issuer===STAGING.issuer&&resource===STAGING.resource&&
    (env.TENANT_ID??env.OUTBOUND_FIRST_TENANT??STAGING.tenant)===STAGING.tenant&&
    (env.SITE_ENROLLMENT_PROFILE===undefined||['staging','managed-read'].includes(env.SITE_ENROLLMENT_PROFILE))){
    return Object.freeze({mode:'staging',tenant:STAGING.tenant,issuer:STAGING.issuer,resource:STAGING.resource});
  }
  if(env.DEPLOYMENT_MODE==='production'&&issuer===PRODUCTION.issuer&&resource===PRODUCTION.resource&&
    (env.TENANT_ID??PRODUCTION_TENANT)===PRODUCTION_TENANT&&
    (env.SITE_ENROLLMENT_PROFILE===undefined||env.SITE_ENROLLMENT_PROFILE==='production-read')){
    return Object.freeze({mode:'production',tenant:PRODUCTION_TENANT,issuer:PRODUCTION.issuer,resource:PRODUCTION.resource});
  }
  return null;
}

export function controlPlaneAudience(env){
  const profile=controlPlaneProfile(env);
  return profile?new URL(profile.resource).origin:null;
}
