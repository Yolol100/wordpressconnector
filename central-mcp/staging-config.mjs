import {approvedOrigins} from './src/staging-origins.mjs';
import {canonicalSiteOrigin} from './src/site-policy.mjs';
import service from '../plugin/wordpressconnector/central-service.json' with {type:'json'};
// Non-secret references for explicit staging mode only. Never provision here.
export const CONFIGURATION_PATH='/wordpress/configure';
const LIVE_SECRET_PREFIX='central-wp-live-read-';
const SECRET_NAME=/^[a-z0-9][a-z0-9_-]{7,119}$/i;
const STAGING_SECRET_REFS=[
  'CENTRAL_STAGING_PRIVATE_VAULT_SECRET_NAME',
  'CENTRAL_STAGING_PRIVATE_EGRESS_SECRET_NAME',
  'CENTRAL_STAGING_ENROLLMENT_SECRET_NAME',
];

function stagingSecrets(env) {
  return ['central-auth-github-oauth-secret',STAGING.secretName,
    ...STAGING_SECRET_REFS.map(key=>env[key]).filter(value=>typeof value==='string')].map(value=>value.toLowerCase());
}
// The WordPress package and both Workers use the same public trust profile.
// Service endpoints identify the control plane, not authorized customer sites.
function serviceOrigin(value,path){
  if(typeof value!=='string'||value.length>260||!value.endsWith(path))throw new Error('Central service profile unavailable');
  const origin=path?value.slice(0,-path.length):value;
  if(canonicalSiteOrigin(origin)!==origin||!/\.[a-z]{2,63}$/.test(origin)||/\.(?:local|internal|localhost|test|invalid)$/.test(origin)||
    !/^https:\/\/(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/.test(origin))throw new Error('Central service profile unavailable');
  return origin;
}
if(!service||Object.keys(service).sort().join(',')!=='production,staging'||
  !service.staging||Object.keys(service.staging).sort().join(',')!=='issuer,outbound_public_key,resource'||
  !service.production||Object.keys(service.production).sort().join(',')!=='issuer,resource'||
  typeof service.staging.outbound_public_key!=='string'||!/^[A-Za-z0-9_-]{42}[AEIMQUYcgkosw048]$/.test(service.staging.outbound_public_key)||
  new Set([serviceOrigin(service.staging.issuer,''),serviceOrigin(service.staging.resource,'/mcp'),
    serviceOrigin(service.production.issuer,''),serviceOrigin(service.production.resource,'/mcp')]).size!==4)throw new Error('Central service profile unavailable');
export const PRODUCTION = Object.freeze({issuer:service.production.issuer,resource:service.production.resource});
export const STAGING = Object.freeze({
  authName: 'webactueel-central-auth-staging',
  resourceName: 'webactueel-central-mcp-staging',
  issuer: service.staging.issuer,
  resource: service.staging.resource,
  outboundPublicKey: service.staging.outbound_public_key,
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
  const managed=env.CENTRAL_STAGING_MANAGED_READ_ENABLED;
  if(managed!==undefined&&managed!=='false'&&managed!=='true')throw new Error('Invalid managed read switch');
  if(managed==='true'&&(!staging||enable!=='true'))throw new Error('Managed read is an explicit isolated staging control-plane profile');
  if(enable===undefined||enable==='false')return null;
  if(enable!=='true'||!staging)throw new Error('Private VPC is staging only');
  const origins=approvedOrigins(env.CENTRAL_STAGING_WORDPRESS_ORIGIN,env.CENTRAL_STAGING_WORDPRESS_ORIGINS);
  const target=origins.length===1?{origin:origins[0]}:{origins};
  const storeId=reference(env,'CENTRAL_STAGING_PRIVATE_SECRET_STORE_ID',/^[a-f0-9]{32}$/i);
  const [vault,egress,enrollment]=STAGING_SECRET_REFS.map(key=>reference(env,key,SECRET_NAME));
  const names=[vault,egress,enrollment].map(value=>value.toLowerCase());
  if(new Set(names).size!==3||names.some(name=>name.startsWith(LIVE_SECRET_PREFIX)||name===STAGING.secretName||name==='central-auth-github-oauth-secret'))throw new Error('Dedicated independent staging secret references required');
  const client=reference(env,'CENTRAL_STAGING_ENROLLMENT_CLIENT_ID',/^[a-zA-Z0-9_-]{12,128}$/);
  const retired=env.CENTRAL_STAGING_MANAGED_READ_RETIRED_CLIENT_ID;
  if(retired!==undefined&&(managed!=='true'||!/^[a-zA-Z0-9_-]{12,128}$/.test(retired)||retired===client))
    throw new Error('Retired enrollment client must be distinct and managed-profile only');
  return {
    ...target,storeId,vault,egress,enrollment,client,
    ...(managed==='true'?{profile:'managed-read',...(retired?{retired}:{})}:{}),
    service:reference(env,'CENTRAL_STAGING_PRIVATE_VPC_SERVICE_ID',/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/i),
  };
}

// Keep the existing app/issuer identity and select one isolated native
// WordPress profile. This is config rendering only, not provisioning.
export function privateVpcForExistingApp(env,staging,protectedRegistryId){
  const enabled=env.CENTRAL_LIVE_WORDPRESS_READ_ENABLED;
  if(enabled!==undefined&&enabled!=='false'&&enabled!=='true')throw new Error('Invalid production reader switch');
  const stage=privateVpcStaging(env,staging);
  const ids=/^[a-zA-Z0-9_-]{12,128}$/;
  if(enabled!=='true'){
    const retired=env.CENTRAL_LIVE_WORDPRESS_ENROLLMENT_CLIENT_ID;
    if(!stage||retired===undefined)return stage;
    if(!ids.test(retired)||retired===stage.client||(stage.retired&&stage.retired!==retired))throw new Error('Conflicting enrollment client retirement');
    return {...stage,retired};
  }
  if(!staging||stage||env.CENTRAL_STAGING_WORDPRESS_ORIGINS!==undefined||env.CENTRAL_STAGING_HOSTING_RESOURCE_ENABLED==='true')throw new Error('Production reader requires its own existing-app profile');
  const uuid=/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/i;
  const stageRegistry=stagingRegistry(env,protectedRegistryId);
  const registryId=reference(env,'CENTRAL_LIVE_WORDPRESS_D1_ID',uuid,stageRegistry);
  if(registryId.toLowerCase()===protectedRegistryId.toLowerCase())throw new Error('Production reader requires an independent registry');
  const origin=env.CENTRAL_LIVE_WORDPRESS_ORIGIN;
  if(canonicalSiteOrigin(origin)!==origin||origin===env.CENTRAL_STAGING_WORDPRESS_ORIGIN||
     origin===STAGING.issuer||origin===new URL(STAGING.resource).origin)throw new Error('Independent exact HTTPS WordPress origin required');
  // Cloudflare supplies one account-level store. Bind only independently
  // named, role-specific live keys; sharing the store must not share secrets.
  const storeId=reference(env,'CENTRAL_LIVE_WORDPRESS_SECRET_STORE_ID',/^[a-f0-9]{32}$/i);
  const blocked=stagingSecrets(env);
  const [vault,egress,enrollment]=['vault','egress','enrollment'].map(role=>{
    const key='CENTRAL_LIVE_WORDPRESS_'+role.toUpperCase()+'_SECRET_NAME';
    const name=reference(env,key,SECRET_NAME);
    const prefix=LIVE_SECRET_PREFIX+role+'-';
    if(!name.startsWith(prefix)||name.length<=prefix.length||blocked.includes(name.toLowerCase()))throw new Error('Independent production secret reference required: '+key);
    return name;
  });
  const retired=env.CENTRAL_STAGING_ENROLLMENT_CLIENT_ID??'';
  if(retired&&!ids.test(retired))throw new Error('Invalid old enrollment client');
  return {profile:'production-read',registryId,origin,storeId,vault,egress,enrollment,retired,
    service:reference(env,'CENTRAL_LIVE_WORDPRESS_VPC_SERVICE_ID',uuid,env.CENTRAL_STAGING_PRIVATE_VPC_SERVICE_ID),
    client:reference(env,'CENTRAL_LIVE_WORDPRESS_ENROLLMENT_CLIENT_ID',ids,retired)};
}

// General management execution is opt-in and pinned to the disposable
// staging site. Production origins are deliberately excluded.
export const STAGING_MANAGEMENT_EXECUTION_ORIGINS = Object.freeze(['https://test.vroomrijscholen.nl']);
export const STAGING_MANAGEMENT_EXECUTION_DEFAULTS = Object.freeze({enabled:'0',writeEnabled:'0',origin:''});

// A separately configured production target is never inferred from a site grant,
// the WordPress environment label, or a request argument. One exact origin only.
export function managementExecutionOriginAllowed(origin, productionOrigin) {
  if(productionOrigin===undefined)return STAGING_MANAGEMENT_EXECUTION_ORIGINS.includes(origin);
  try {
    return typeof productionOrigin==='string' && origin===productionOrigin &&
      canonicalSiteOrigin(productionOrigin)===productionOrigin &&
      !STAGING_MANAGEMENT_EXECUTION_ORIGINS.includes(productionOrigin) &&
      ![STAGING.issuer,PRODUCTION.issuer,new URL(STAGING.resource).origin,new URL(PRODUCTION.resource).origin].includes(productionOrigin);
  } catch {return false;}
}

// Compatibility for the already enrolled second site in the shared staging
// resource version 28. This is NOT a general additional-origin list.
// It is disabled by default and preserves only the previous explicit opt-in.
export const EXISTING_SHARED_STAGING_ORIGIN='https://andrewbaeten.nl';
export function managementExecutionTargets(env){
  const primary=env.OUTBOUND_MANAGEMENT_EXECUTION_ORIGIN;
  const production=env.OUTBOUND_MANAGEMENT_PRODUCTION_ORIGIN;
  if(!managementExecutionOriginAllowed(primary,production))return null;
  const extra=env.OUTBOUND_MANAGEMENT_ADDITIONAL_ORIGINS;
  if(extra===undefined)return {primary,additional:[]};
  if(env.DEPLOYMENT_MODE!=='staging'||![undefined,'owner-v1'].includes(env.OUTBOUND_MANAGEMENT_PROFILE)||
    primary!=='https://test.vroomrijscholen.nl'||production!==undefined||extra!==EXISTING_SHARED_STAGING_ORIGIN)return null;
  return {primary,additional:[extra]};
}
// The old browser confirmation flow remains restricted to the explicit
// configured targets. The generic signed owner-v1 connect path separately
// proves an independently approved origin pin before promoting write access.
export function managementExecutionConfiguredTargetAllowed(env,origin){
  const targets=managementExecutionTargets(env);
  return targets!==null&&(targets.primary===origin||targets.additional.includes(origin));
}
export function managementExecutionTargetAllowed(env,origin){
  // This validates the transport target only; the caller must still select
  // an active grant for the authenticated subject and exact site binding.
  if(managementExecutionTargets(env)===null)return false;
  try {
    return canonicalSiteOrigin(origin)===origin &&
      ![STAGING.issuer,PRODUCTION.issuer,new URL(STAGING.resource).origin,new URL(PRODUCTION.resource).origin].includes(origin);
  } catch {return false;}
}
// Shared staging may activate owner-v1 on the explicitly configured primary
// only. The existing secondary keeps its independent, epoch-bound confirmation.
// Other canonical origins do not acquire a signed-connect promotion in this
// shared profile. Standalone owner-v1 retains its independent pin checks.
export function managementOwnerConnectTargetAllowed(env,origin){
  const targets=managementExecutionTargets(env);
  return env.OUTBOUND_MANAGEMENT_PROFILE==='owner-v1'&&targets!==null&&
    (!targets.additional.length||origin===targets.primary)&&managementExecutionTargetAllowed(env,origin);
}
export function managementExplicitApprovalRequired(env,origin){
  return managementExecutionTargets(env)?.additional.includes(origin)===true;
}
