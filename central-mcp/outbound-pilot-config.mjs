// Opt-in configuration rendering only. No secrets or cloud resources created.
import { stagingRegistry,STAGING,managementExecutionOriginAllowed,EXISTING_SHARED_STAGING_ORIGIN } from './staging-config.mjs';
import {parseRetiredEnrollmentClients} from './auth/src/enrollment-client-retirement.mjs';
const UUID=/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/i;
const ref=(env,n,p)=>{
  const s=env[n];
  if(typeof s!=='string'||!p.test(s))throw new Error('Missing or unsafe pilot reference: '+n);
  return s;
};
function publicKey(env,n){
  const value=ref(env,n,/^[A-Za-z0-9_-]{42}[AEIMQUYcgkosw048]$/);
  return value;
}
export function outboundPilot(env,staging,protectedRegistryId,vpc) {
  const on=env.CENTRAL_OUTBOUND_PILOT_ENABLED;
  if(on===undefined||on==='false')return null;
  if(on!=='true'||!staging||vpc||env.CENTRAL_STAGING_HOSTING_RESOURCE_ENABLED==='true')throw new Error('Outbound reader requires the isolated existing-app pilot');
  if(env.CENTRAL_OUTBOUND_SITE!==undefined||env.CENTRAL_OUTBOUND_SITE_PUBLIC_KEY!==undefined)throw new Error('Use the single outbound sites configuration');
  const registry=ref(env,'CENTRAL_OUTBOUND_D1_ID',UUID);
  if([protectedRegistryId,stagingRegistry(env,protectedRegistryId)].some(id=>id.toLowerCase()===registry.toLowerCase()))
    throw new Error('Pilot registry must be independent');
  const store=ref(env,'CENTRAL_OUTBOUND_SECRET_STORE_ID',/^[a-f0-9]{32}$/i);
  const reserved=[STAGING.secretName,'central-auth-github-oauth-secret',...Object.entries(env)
    .filter(([n,v])=>/^CENTRAL_(?:STAGING|LIVE_WORDPRESS)_.*SECRET_NAME$/.test(n)&&typeof v==='string').map(([,v])=>v)]
    .map(s=>s.toLowerCase());
  const [signer,result,browser]=['signer','result','browser'].map(role=>{
    const n='CENTRAL_OUTBOUND_'+role.toUpperCase()+'_SECRET_NAME';
    const value=ref(env,n,new RegExp('^central-wp-outbound-'+role+'-[a-z0-9][a-z0-9_-]{0,63}$'));
    if(reserved.includes(value.toLowerCase()))throw new Error('Pilot secret reuse is forbidden');
    return value;
  });
  const client=ref(env,'CENTRAL_OUTBOUND_BROWSER_CLIENT_ID',/^[A-Za-z0-9_-]{12,128}$/);
  const prior=[env.CENTRAL_STAGING_ENROLLMENT_CLIENT_ID,env.CENTRAL_STAGING_MANAGED_READ_RETIRED_CLIENT_ID,
    env.CENTRAL_LIVE_WORDPRESS_ENROLLMENT_CLIENT_ID].filter(x=>x!==undefined);
  const retiredClients=parseRetiredEnrollmentClients(JSON.stringify([...new Set([
    ...prior,...parseRetiredEnrollmentClients(env.CENTRAL_OUTBOUND_RETIRED_CLIENT_IDS),
  ])]));
  if(retiredClients.includes(client)||client===env.CENTRAL_STAGING_GITHUB_CLIENT_ID||
     retiredClients.includes(env.CENTRAL_STAGING_GITHUB_CLIENT_ID))
    throw new Error('Pilot browser client and retired enrollment clients must be distinct');
  const owner=ref(env,'CENTRAL_STAGING_GITHUB_USER_ID',/^[1-9][0-9]{2,19}$/);
  const serverKey=STAGING.outboundPublicKey;
  if(env.CENTRAL_OUTBOUND_SERVER_PUBLIC_KEY!==undefined&&publicKey(env,'CENTRAL_OUTBOUND_SERVER_PUBLIC_KEY')!==serverKey)
    throw new Error('Outbound signer does not match the shared release profile');
  const rate=Number(ref(env,'CENTRAL_OUTBOUND_RATE_NAMESPACE',/^[1-9][0-9]{4,8}$/));
  return {registry,store,signer,result,browser,client,owner,serverKey,rate,retiredClients};
}

// A single exact ChatGPT client pin is shared by the staging file canary and
// the optional management scopes. These switches never create site grants.
export function outboundFileCanary(env,staging,pilot) {
  const on=env.CENTRAL_OUTBOUND_FILE_CANARY_ENABLED??'false';
  const successor=env.CENTRAL_OUTBOUND_FILE_CANARY_SUCCESSOR_ENABLED??'false';
  if(!['true','false'].includes(on)||!['true','false'].includes(successor))
    throw new Error('Invalid outbound file-canary feature switch');
  const enabled=on==='true',successorEnabled=successor==='true';
  if(!enabled){
    if(successorEnabled)throw new Error('File-canary successor requires the base file-canary feature');
    return {enabled:false,successor:false,origins:null,client:null};
  }
  if(!staging||!pilot)throw new Error('Outbound file canary is restricted to the isolated staging pilot');
  const raw=ref(env,'CENTRAL_OUTBOUND_FILE_CANARY_ORIGINS',/^https:\/\/[A-Za-z0-9.-]+(?:,https:\/\/[A-Za-z0-9.-]+){0,9}$/);
  const origins=raw.split(',');
  if(origins.some(origin=>origin!==origin.trim()))throw new Error('File-canary origins must be canonical HTTPS origins');
  for(const origin of origins){
    const parsed=new URL(origin);
    if(parsed.protocol!=='https:'||parsed.origin!==origin||parsed.username||parsed.password)
      throw new Error('File-canary origins must be canonical HTTPS origins');
  }
  const client=ref(env,'CENTRAL_OUTBOUND_CHATGPT_CLIENT_ID',/^https:\/\/chatgpt\.com\/oauth\/client\.json$/);
  if(client===pilot.client||client===env.CENTRAL_STAGING_GITHUB_CLIENT_ID)
    throw new Error('File canary requires the existing ChatGPT app client, not an enrollment client');
  return {enabled:true,successor:successorEnabled,origins:origins.join(','),client};
}

// The existing ChatGPT client receives only separately enabled staging scopes.
// These switches never create a site grant or a local WordPress owner approval.
export function outboundManagement(env,staging,pilot) {
  const profile=env.CENTRAL_OUTBOUND_MANAGEMENT_PROFILE;
  const additionalOrigins=env.CENTRAL_OUTBOUND_MANAGEMENT_ADDITIONAL_ORIGINS;
  if(additionalOrigins!==undefined&&(![undefined,'owner-v1'].includes(profile)||!staging||!pilot||additionalOrigins!==EXISTING_SHARED_STAGING_ORIGIN||
      env.CENTRAL_OUTBOUND_MANAGEMENT_EXECUTION_ORIGIN!=='https://test.vroomrijscholen.nl'||env.CENTRAL_OUTBOUND_MANAGEMENT_PRODUCTION_ORIGIN!==undefined||
      (profile===undefined&&env.CENTRAL_OUTBOUND_MANAGEMENT_EXECUTION_ENABLED!=='true')))
    throw new Error('Only the already approved exact shared staging origin can be retained');
  if(profile!==undefined){
    if(profile!=='owner-v1'||Object.keys(env).some(k=>/^CENTRAL_OUTBOUND_MANAGEMENT_(READ|WRITE|EXECUTION|EXECUTION_WRITE)_ENABLED$/.test(k)))
      throw new Error('Choose only the managed owner-v1 profile');
    const origin=env.CENTRAL_OUTBOUND_MANAGEMENT_EXECUTION_ORIGIN;
    const pin=env.CENTRAL_OUTBOUND_MANAGEMENT_PRODUCTION_ORIGIN;
    if(!pilot||!managementExecutionOriginAllowed(origin,pin)||(!staging&&(!pin||pilot.mode!=='production')))
      throw new Error('Missing isolated transport or exact management origin');
    const client=ref(env,'CENTRAL_OUTBOUND_CHATGPT_CLIENT_ID',/^https:\/\/chatgpt\.com\/oauth\/client\.json$/);
    if(client===pilot.client||client===env.CENTRAL_STAGING_GITHUB_CLIENT_ID)throw new Error('Invalid management client');
    return {profile,read:true,write:true,executionRead:true,executionWrite:true,executionOrigin:origin,client,
      ...(pin===undefined?{}:{productionOrigin:pin}),...(additionalOrigins===undefined?{}:{additionalOrigins})};
  }
  const read=env.CENTRAL_OUTBOUND_MANAGEMENT_READ_ENABLED??'false';
  const write=env.CENTRAL_OUTBOUND_MANAGEMENT_WRITE_ENABLED??'false';
  const execution=env.CENTRAL_OUTBOUND_MANAGEMENT_EXECUTION_ENABLED??'false';
  const executionWrite=env.CENTRAL_OUTBOUND_MANAGEMENT_EXECUTION_WRITE_ENABLED??'false';
  if(![read,write,execution,executionWrite].every(x=>['true','false'].includes(x)))
    throw new Error('Invalid outbound management feature switch');
  const readEnabled=read==='true',writeEnabled=write==='true';
  const executionReadEnabled=execution==='true',executionWriteEnabled=executionWrite==='true';
  if(writeEnabled&&!readEnabled)throw new Error('Outbound management write requires read inventory');
  if(executionReadEnabled&&!readEnabled)throw new Error('General management execution requires the signed management-read transport');
  if(executionWriteEnabled&&(!executionReadEnabled||!writeEnabled))
    throw new Error('General management execution write requires the existing read and write transports');
  const productionOrigin=env.CENTRAL_OUTBOUND_MANAGEMENT_PRODUCTION_ORIGIN;
  if(productionOrigin!==undefined&&!executionReadEnabled)throw new Error('Production origin requires explicitly enabled general execution');
  if(!readEnabled&&!writeEnabled&&!executionReadEnabled&&!executionWriteEnabled)
    return {read:false,write:false,executionRead:false,executionWrite:false,executionOrigin:null,client:null};
  if(!staging||!pilot)throw new Error('Outbound management is restricted to the isolated staging pilot');
  const client=ref(env,'CENTRAL_OUTBOUND_CHATGPT_CLIENT_ID',/^https:\/\/chatgpt\.com\/oauth\/client\.json$/);
  if(client===pilot.client||client===env.CENTRAL_STAGING_GITHUB_CLIENT_ID)
    throw new Error('Management scopes require the existing ChatGPT app client, not an enrollment client');
  let executionOrigin=null;
  if(executionReadEnabled){
    executionOrigin=ref(env,'CENTRAL_OUTBOUND_MANAGEMENT_EXECUTION_ORIGIN',/^https:\/\/[A-Za-z0-9.-]+$/);
    if(!managementExecutionOriginAllowed(executionOrigin,productionOrigin))
      throw new Error('General management execution requires the staging WordPress origin or an explicitly pinned exact production origin');
  }else if(env.CENTRAL_OUTBOUND_MANAGEMENT_EXECUTION_ORIGIN!==undefined){
    throw new Error('Remove the unused management execution origin while the feature is disabled');
  }
  return {read:readEnabled,write:writeEnabled,executionRead:executionReadEnabled,
    executionWrite:executionWriteEnabled,executionOrigin,client,...(productionOrigin===undefined?{}:{productionOrigin}),
    ...(additionalOrigins===undefined?{}:{additionalOrigins})};
}
