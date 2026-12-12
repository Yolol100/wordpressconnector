import {readProfile,PRODUCTION_READ,MANAGED_READ} from './native-read-profile.mjs';
import {AccessDenied, READ_ACTIONS, canonicalSiteOrigin} from './site-policy.mjs';
import {boundedJson,nativeReadBody,NATIVE_READ_HEADERS} from './site-read-broker.mjs';
import {exact,NATIVE_MCP_PATH,WP_NAMESPACE,WP_TOKEN,PKCE} from './wordpress-oauth-contract.mjs';

export const VPC_URL='http://wordpress-connector-egress.internal/v1/native';
export const VPC_AUTH='x-wordpress-egress-key';
const paths=Object.freeze({
  read:NATIVE_MCP_PATH, token:WP_NAMESPACE+'/oauth/token', revoke:WP_NAMESPACE+'/oauth/revoke',
});
const fail=()=>{throw new AccessDenied('Private WordPress egress unavailable');};
const keyPattern=/^[a-f0-9]{64}$/;
export function validateEgressConfig(origin,key){
  if(canonicalSiteOrigin(origin)!==origin||typeof key!=='string'||!keyPattern.test(key))fail();
}
export function normalizeEgressCall(input,origin,profile){
  const selected=readProfile(profile);
  const strict=selected.id===PRODUCTION_READ||selected.id===MANAGED_READ;
  const keys=strict?['op','body','bearer','profile']:['op','body','bearer'];
  if(!exact(input,keys)||(strict&&input.profile!==selected.id)||typeof input.op!=='string'||!Object.hasOwn(paths,input.op)||typeof input.body!=='string'||
    input.body.length>4096)fail();
  const target=new URL(origin+paths[input.op]);
  if(input.op==='read'){
    if(typeof input.bearer!=='string'||!WP_TOKEN.test(input.bearer))fail();
    const rpc=JSON.parse(input.body);
    const action=rpc?.params?.arguments?.action;
    if(!READ_ACTIONS.includes(action)||typeof rpc.id!=='string'||!/^[0-9a-f-]{36}$/.test(rpc.id)||
        nativeReadBody(action,rpc.id)!==input.body)fail();
    return {target,body:input.body,headers:{...NATIVE_READ_HEADERS,authorization:'Bearer '+input.bearer},limit:65536};
  }
  if(input.bearer!==null)fail();
  const form=new URLSearchParams(input.body);
  const fields=Object.fromEntries(form);
  if(new Set(form.keys()).size!==Array.from(form.keys()).length||
    fields.client_id!==selected.client||fields.resource!==origin+NATIVE_MCP_PATH)fail();
  const base=['client_id','resource'];
  if(input.op==='revoke'){
    if(!exact(fields,[...base,'token','token_type_hint'])||fields.token_type_hint!=='refresh_token'||!WP_TOKEN.test(fields.token))fail();
  }else if(fields.grant_type==='authorization_code'){
    if(!exact(fields,[...base,'grant_type','code','code_verifier','redirect_uri'])||!WP_TOKEN.test(fields.code)||
       !PKCE.test(fields.code_verifier)||fields.redirect_uri!==selected.wpRedirect)fail();
  }else if(fields.grant_type==='refresh_token'){
    if(!exact(fields,[...base,'grant_type','refresh_token'])||!WP_TOKEN.test(fields.refresh_token))fail();
  }else fail();
  return {target,body:form.toString(),headers:{'content-type':'application/x-www-form-urlencoded',accept:'application/json'},limit:8192};
}

// Use only from the private broker. The VPC service maps this logical URL to
// one private host and port. Never replace the service binding with global fetch.
export function createVPCWordPressPost({binding,origin,key,profile,multiple=false}){
  validateEgressConfig(origin,key);
  if(typeof binding?.fetch!=='function'||(multiple&&profile===PRODUCTION_READ))fail();
  return async (target,{body,headers,signal,limit=65536})=>{
    if(!(target instanceof URL)||target.origin!==origin||target.href!==origin+target.pathname||
      !signal||typeof signal.throwIfAborted!=='function')fail();
    const op=Object.keys(paths).find(k=>paths[k]===target.pathname);
    const bearer=headers?.authorization?.match(/^Bearer ([A-Za-z0-9_-]{43})$/)?.[1]??null;
    const input=(profile===PRODUCTION_READ||profile===MANAGED_READ)?{op,body,bearer,profile}:{op,body,bearer};
    const safe=normalizeEgressCall(input,origin,profile);
    if(limit!==safe.limit)fail();
    signal.throwIfAborted();
    const response=await binding.fetch(new Request(VPC_URL,{method:'POST',redirect:'manual',signal,
      headers:{'content-type':'application/json',[VPC_AUTH]:key},body:JSON.stringify(multiple?{...input,origin}:input)}));
    if(!(response instanceof Response)||response.status!==200||response.redirected||response.headers.has('content-encoding')){
      if(response instanceof Response&&response.body)void response.body.cancel().catch(()=>{});
      fail();
    }
    const result=await boundedJson(response,safe.limit,signal);
    signal.throwIfAborted();
    return Response.json(result,{headers:{'cache-control':'no-store'}});
  };
}
