// Default-off, exact staging audience and explicitly pinned OAuth clients.
// Existing read/hosting policy is unchanged when the direct flags are off.
import {STAGING,managementExecutionOriginAllowed} from '../../staging-config.mjs';
import {isRetiredEnrollmentClient} from './enrollment-client-retirement.mjs';
import {DIRECT_DRAFT_TITLE_SCOPE} from '../../src/direct-draft-title-broker.mjs';
import {DIRECT_MANAGEMENT_SCOPES} from '../../src/management-policy.mjs';
const managementScopes=Object.values(DIRECT_MANAGEMENT_SCOPES);
import {FILE_CANARY_SCOPE} from '../../src/outbound-file-canary-policy.mjs';
import {MANAGEMENT_READ_SCOPE} from '../../src/outbound-management-read.mjs';
import {MANAGEMENT_WRITE_SCOPE} from '../../src/outbound-management-write.mjs';
import {
  MANAGEMENT_EXECUTION_SCOPE,MANAGEMENT_EXECUTION_SENSITIVE_SCOPE,MANAGEMENT_EXECUTION_SYSTEM_SCOPE,
  MANAGEMENT_EXECUTION_READ_SCOPES,MANAGEMENT_EXECUTION_WRITE_SCOPES,
} from '../../src/management-execution-policy.mjs';
const executionReadScopes=[...MANAGEMENT_EXECUTION_READ_SCOPES,MANAGEMENT_EXECUTION_SENSITIVE_SCOPE,MANAGEMENT_EXECUTION_SYSTEM_SCOPE];
const executionWriteScopes=[...MANAGEMENT_EXECUTION_WRITE_SCOPES,MANAGEMENT_EXECUTION_SENSITIVE_SCOPE,MANAGEMENT_EXECUTION_SYSTEM_SCOPE];
const allDirect=[DIRECT_DRAFT_TITLE_SCOPE,...managementScopes,FILE_CANARY_SCOPE,MANAGEMENT_READ_SCOPE,MANAGEMENT_WRITE_SCOPE,
  ...executionReadScopes,...executionWriteScopes,MANAGEMENT_EXECUTION_SCOPE];
const direct=s=>Array.isArray(s)?s.filter(x=>allDirect.includes(x)):[];
export function directTitleOAuthPolicy(env,base){
  const pins=new Map();
  function enable(flag,client,scopes){
    if(flag!==undefined&&flag!=='0'&&flag!=='1')throw Error('Invalid direct execution flag');
    if(flag!=='1')return false;
    if(env.DEPLOYMENT_MODE!=='staging'||(env.SITE_ENROLLMENT_PROFILE!==undefined&&env.SITE_ENROLLMENT_PROFILE!=='staging')||env.ISSUER!==STAGING.issuer||
       env.MCP_SERVER_URL!==STAGING.resource||env.TENANT_ID!==STAGING.tenant||
       typeof client!=='string'||client.length>2048||client.length<12||
       /[\s\u0000-\u001f\u007f]/.test(client)||(client===env.SITE_ENROLLMENT_CLIENT_ID||isRetiredEnrollmentClient(env,client)||client===env.OUTBOUND_FIRST_BROWSER_CLIENT_ID))throw Error('Unapproved direct execution client');
    for(const scope of scopes)pins.set(scope,client);
    return true;
  }
  const enabled=enable(env.SITE_DIRECT_DRAFT_TITLE_ENABLED,env.SITE_DIRECT_DRAFT_TITLE_CLIENT_ID,[DIRECT_DRAFT_TITLE_SCOPE]);
  enable(env.SITE_DIRECT_MANAGEMENT_ENABLED,env.SITE_DIRECT_MANAGEMENT_CLIENT_ID,managementScopes);
  enable(env.OUTBOUND_FILE_CANARY_ENABLED,env.OUTBOUND_FILE_CANARY_CLIENT_ID,[FILE_CANARY_SCOPE]);
  enable(env.OUTBOUND_MANAGEMENT_READ_ENABLED,env.OUTBOUND_MANAGEMENT_READ_CLIENT_ID,[MANAGEMENT_READ_SCOPE]);
  if(env.OUTBOUND_MANAGEMENT_WRITE_ENABLED==='1'&&env.OUTBOUND_MANAGEMENT_READ_ENABLED!=='1')throw Error('Management write requires the existing inventory transport');
  enable(env.OUTBOUND_MANAGEMENT_WRITE_ENABLED,env.OUTBOUND_MANAGEMENT_WRITE_CLIENT_ID,[MANAGEMENT_WRITE_SCOPE]);
  if(env.OUTBOUND_MANAGEMENT_PRODUCTION_ORIGIN!==undefined&&env.OUTBOUND_MANAGEMENT_EXECUTION_ENABLED!=='1')throw Error('Production origin requires general execution');
  if(env.OUTBOUND_MANAGEMENT_EXECUTION_ENABLED==='1'&&!managementExecutionOriginAllowed(env.OUTBOUND_MANAGEMENT_EXECUTION_ORIGIN,env.OUTBOUND_MANAGEMENT_PRODUCTION_ORIGIN))
    throw Error('General management execution requires a pinned staging or explicitly configured production origin');
  enable(env.OUTBOUND_MANAGEMENT_EXECUTION_ENABLED,env.OUTBOUND_MANAGEMENT_EXECUTION_CLIENT_ID,executionReadScopes);
  if(env.OUTBOUND_MANAGEMENT_EXECUTION_WRITE_ENABLED==='1'&&
    (env.OUTBOUND_MANAGEMENT_EXECUTION_ENABLED!=='1'||!managementExecutionOriginAllowed(env.OUTBOUND_MANAGEMENT_EXECUTION_ORIGIN,env.OUTBOUND_MANAGEMENT_PRODUCTION_ORIGIN)||env.OUTBOUND_MANAGEMENT_READ_ENABLED!=='1'||env.OUTBOUND_MANAGEMENT_WRITE_ENABLED!=='1'))
    throw Error('General management execution writes require the existing read and write transports');
  enable(env.OUTBOUND_MANAGEMENT_EXECUTION_WRITE_ENABLED,env.OUTBOUND_MANAGEMENT_EXECUTION_CLIENT_ID,executionWriteScopes);
  // One existing app, not another OAuth identity with overlapping privileges.
  if(new Set(pins.values()).size>1)throw Error('Direct capabilities must use the same approved client');
  function accept(request){
    const requested=direct(request.scope);
    if(!requested.length)return base.accept(request);
    return request.resource===STAGING.resource&&request.scope.includes('sites:read')&&
      new Set(request.scope).size===request.scope.length&&
      request.scope.every(s=>s==='sites:read'||s==='offline_access'||(pins.has(s)&&pins.get(s)===request.clientId));
  }
  return {enabled,options:pins.size?{...base.options,scopesSupported:[...base.options.scopesSupported,...pins.keys()]}:base.options,
    accept,
    exchange({clientId,subjectClientId,grantType,scope,requestedScope,resource}){
      const before=direct(scope),after=direct(requestedScope);
      if(!before.length&&!after.length)return true;
      return clientId===subjectClientId&&['authorization_code','refresh_token'].includes(grantType)&&
        before.length===after.length&&before.every(s=>after.includes(s))&&
        accept({resource,scope,clientId})&&accept({resource,scope:requestedScope,clientId});
    },
  };
}
