// Default-off, exact staging audience and explicitly pinned OAuth client.
import {STAGING} from '../../staging-config.mjs';
import {DIRECT_DRAFT_TITLE_SCOPE} from '../../src/direct-draft-title-broker.mjs';
const hasDirect=s=>Array.isArray(s)&&s.includes(DIRECT_DRAFT_TITLE_SCOPE);
export function directTitleOAuthPolicy(env,base){
  const flag=env.SITE_DIRECT_DRAFT_TITLE_ENABLED;
  if(flag!==undefined&&flag!=='0'&&flag!=='1')throw Error('Invalid direct title flag');
  const enabled=flag==='1';
  const client=env.SITE_DIRECT_DRAFT_TITLE_CLIENT_ID;
  if(enabled&&(env.DEPLOYMENT_MODE!=='staging'||env.ISSUER!==STAGING.issuer||
    env.MCP_SERVER_URL!==STAGING.resource||env.TENANT_ID!==STAGING.tenant||
    typeof client!=='string'||client.length>2048||client.length<12||
    /[\s\u0000-\u001f\u007f]/.test(client)||client===env.SITE_ENROLLMENT_CLIENT_ID))
    throw Error('Unapproved direct title client');
  function accept(request){
    if(!hasDirect(request.scope))return base.accept(request);
    const scopes=request.scope;
    return enabled&&request.resource===STAGING.resource&&request.clientId===client&&
      scopes.includes('sites:read')&&new Set(scopes).size===scopes.length&&
      scopes.every(s=>['sites:read','offline_access',DIRECT_DRAFT_TITLE_SCOPE].includes(s));
  }
  return {enabled,options:enabled?{...base.options,scopesSupported:[...base.options.scopesSupported,DIRECT_DRAFT_TITLE_SCOPE]}:base.options,
    accept,
    exchange({clientId,subjectClientId,grantType,scope,requestedScope,resource}){
      if(!hasDirect(scope)&&!hasDirect(requestedScope))return true;
      return enabled&&clientId===client&&subjectClientId===client&&
        ['authorization_code','refresh_token'].includes(grantType)&&
        accept({resource,scope,clientId})&&accept({resource,scope:requestedScope,clientId})&&
        hasDirect(scope)&&hasDirect(requestedScope);
    },
  };
}
