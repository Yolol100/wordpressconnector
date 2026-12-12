import {readProfile,matchesReadEnvironment} from './native-read-profile.mjs';
import { AccessDenied, READ_ACTIONS, canonicalSiteOrigin } from './site-policy.mjs';
import { loadAuthorizedSite } from './registry.mjs';
import { exact, record, NATIVE_MCP_PATH, WP_SCOPE } from './wordpress-oauth-contract.mjs';

export const READ_INGRESS = 'https://site-read-broker.internal/v1/read';
export const OWNER_PROOF_INGRESS = 'https://site-read-broker.internal/v1/pairing/verify';
const ID = /^[a-zA-Z0-9][a-zA-Z0-9_-]{2,79}$/;
export const IDENTITY_FIELDS = Object.freeze(['WPLANG','blogdescription','blogname','timezone_string']);
export const BUILDER_FIELDS = Object.freeze(['gutenberg','elementor','elementor_pro','woocommerce','acf','yoast','wordpress_abilities']);
const FIELDS = ['action','confirm','dry_run','origin','payload','site_id','subject','tenant_id'];
const APPROVAL = ['expires_at','origin','site_id','subject','tenant_id'];
const fail = () => { throw new AccessDenied('Private site read unavailable'); };
const json = (data, status=200) => new Response(JSON.stringify(data), {status, headers:{'content-type':'application/json','cache-control':'no-store'}});

export function validateApproval(approval, now=Date.now()) {
  if (!exact(approval, APPROVAL) || ![approval.site_id, approval.tenant_id, approval.subject].every(x => typeof x==='string' && ID.test(x)) ||
      typeof approval.origin !== 'string' || canonicalSiteOrigin(approval.origin)!==approval.origin ||
      !Number.isSafeInteger(approval.expires_at) || approval.expires_at<=now || approval.expires_at>now+86400000) fail();
  return Object.freeze({...approval});
}

export async function boundedJson(message, limit, signal) {
  if (!message.body || !/^application\/json(?:\s*;|$)/i.test(message.headers.get('content-type')??'')) fail();
  const reader=message.body.getReader(); const chunks=[]; let size=0;
  const cancel=()=>{void reader.cancel().catch(()=>{});};
  signal?.addEventListener('abort',cancel,{once:true});
  try {
    signal?.throwIfAborted();
    while(true) {
      const {done,value}=await reader.read();
      signal?.throwIfAborted();
      if(done) break;
      size+=value.byteLength; if(size>limit) fail(); chunks.push(value);
    }
  } finally { signal?.removeEventListener('abort',cancel); cancel(); reader.releaseLock(); }
  const bytes=new Uint8Array(size); let offset=0;
  for(const part of chunks){bytes.set(part,offset);offset+=part.byteLength;}
  return JSON.parse(new TextDecoder('utf-8',{fatal:true}).decode(bytes));
}

function validateEnvelope(value, approval) {
  if (!exact(value,FIELDS) || value.dry_run!==true || value.confirm!==false || !exact(value.payload,[]) ||
      !READ_ACTIONS.includes(value.action) || !['tenant_id','subject','site_id','origin'].every(k=>value[k]===approval[k])) fail();
  return value;
}

function narrowResult(action, data, origin, environment) {
  if(!record(data)) fail();
  if(action==='site.identity.inspect') {
    const keys=IDENTITY_FIELDS;
    if(!exact(data.fields,keys) || !keys.every(k=>typeof data.fields[k]==='string' && data.fields[k].length<=1024) || typeof data.fingerprint!=='string' || !/^[a-f0-9]{64}$/.test(data.fingerprint)) fail();
    return {fields:Object.fromEntries(keys.map(k=>[k,data.fields[k]])),fingerprint:data.fingerprint};
  }
  // Return only fixed capability booleans; no plugin inventory, paths, raw options or secrets.
  if(!record(data.wordpress) || !record(data.builders) || !matchesReadEnvironment(environment,data.wordpress.environment_type) ||
     typeof data.wordpress.site_url!=='string' || canonicalSiteOrigin(data.wordpress.site_url)!==origin) fail();
  const keys=BUILDER_FIELDS;
  if(!keys.every(k=>typeof data.builders[k]==='boolean')) fail();
  return {environment:data.wordpress.environment_type,builders:Object.fromEntries(keys.map(k=>[k,data.builders[k]]))};
}

export const NATIVE_READ_HEADERS=Object.freeze({'content-type':'application/json',accept:'application/json','mcp-protocol-version':'2026-07-28','mcp-method':'tools/call','mcp-name':'wordpress_connector_execute'});

// Rebuild the same fixed read envelope at both transport boundaries.
export function nativeReadBody(action,id) {
  const params={name:'wordpress_connector_execute',arguments:{action,payload:{},dry_run:true,confirm:false,request_id:id},_meta:{'io.modelcontextprotocol/protocolVersion':'2026-07-28','io.modelcontextprotocol/clientInfo':{name:'webactueel-private-read-broker',version:'0.1.0'},'io.modelcontextprotocol/clientCapabilities':{}}};
  return JSON.stringify({jsonrpc:'2.0',id,method:'tools/call',params});
}

// Callers must independently establish current consent.
export async function callNativeRead({approval,transport,action,signal,now=Date.now,uuid=()=>crypto.randomUUID(),profile}) {
  if(!signal || !transport || typeof transport.fetch!=='function' || !READ_ACTIONS.includes(action)) fail();
  signal.throwIfAborted();
  const approved=validateApproval(approval,now());
  const id=uuid();
  if(typeof id!=='string' || !/^[0-9a-f-]{36}$/.test(id)) fail();
  const upstream=await transport.fetch(new Request(approved.origin+NATIVE_MCP_PATH,{method:'POST',redirect:'manual',signal,headers:NATIVE_READ_HEADERS,body:nativeReadBody(action,id)}),{approvalExpiresAt:approved.expires_at});
  if(signal.aborted || !(upstream instanceof Response) || upstream.status!==200 || upstream.redirected){
    if(upstream instanceof Response && upstream.body)void upstream.body.cancel().catch(()=>{});
    fail();
  }
  const rpc=await boundedJson(upstream,65536,signal);
  signal.throwIfAborted();
  validateApproval(approved,now());
  const value=rpc?.result?.structuredContent?.result;
  if(rpc?.jsonrpc!=='2.0' || rpc.id!==id || rpc.error || rpc.result.isError!==false || !record(value) || value.version!==1 || value.ok!==true || value.action!==action || value.dry_run!==true || value.request_id!==id) fail();
  return narrowResult(action,value.data,approved.origin,readProfile(profile).environment);
}

async function checkGrant(db, actor, approval) {
  const site=await loadAuthorizedSite(db,actor,approval.site_id);
  if(site.site_url!==approval.origin) fail();
}

// Private ingress only. The transport is a separately verified single-site credential
// boundary (not global fetch); no public endpoint or caller-supplied URL is accepted.
export function createSiteReadBroker({db, approval, transport, now=Date.now, uuid=()=>crypto.randomUUID(),profile}) {
  return {async fetch(request) {
    let timer; const ctl=new AbortController();
    let rejectCancelled;
    const cancelled=new Promise((_,reject)=>{rejectCancelled=reject;});
    const onAbort=()=>{ctl.abort();rejectCancelled(new AccessDenied('Site read cancelled'));};
    try {
      if(!(request instanceof Request) || request.url!==READ_INGRESS || request.method!=='POST' || request.headers.has('authorization') || request.headers.has('cookie') || !transport || typeof transport.fetch!=='function') fail();
      request.signal.addEventListener('abort',onAbort,{once:true});
      if(request.signal.aborted) fail();
      const approved=validateApproval(approval,now());
      const remaining=Math.min(4000,approved.expires_at-now());
      if(remaining<=0) fail();
      const deadline=new Promise((_,reject)=>{timer=setTimeout(()=>{ctl.abort();reject(new AccessDenied());},remaining);});
      const run=async()=>{
        const input=validateEnvelope(await boundedJson(request,2048,ctl.signal),approved);
        ctl.signal.throwIfAborted();
        const actor={verified:true,tenantId:approved.tenant_id,subject:approved.subject,scopes:['sites:read']};
        const current=async()=>{
          ctl.signal.throwIfAborted();
          validateApproval(approved,now());
          await checkGrant(db,actor,approved);
          ctl.signal.throwIfAborted();
          validateApproval(approved,now());
        };
        await current();
        const call=action=>callNativeRead({approval:approved,transport,action,signal:ctl.signal,now,uuid,profile});
        // Check the actual WordPress environment before any identity result.
        const discovery=await call('connector.discover');
        await current();
        const result=input.action==='connector.discover'?discovery:await call(input.action);
        await current();
        return json({ok:true,tenant_id:approved.tenant_id,subject:approved.subject,site_id:approved.site_id,origin:approved.origin,action:input.action,result});
      };
      return await Promise.race([run(),deadline,cancelled]);
    } catch { return json({ok:false,error:'Site read unavailable'},403); }
    finally { clearTimeout(timer); if(request instanceof Request) request.signal.removeEventListener('abort',onAbort); }
  }};
}

/**
 * Private proof handler for the same broker service, independent of the read
 * grant (which does not exist yet). The injected verifier MUST be the trusted
 * challenge-bound consent/vault verifier, never supplied by a caller.
 * Do not expose this handler as a public HTTP route.
 */
export function createPrivateOwnerProofHandler({verifyOwner,now=Date.now,profile}={}){
  const environment=readProfile(profile).environment;
  if(typeof verifyOwner!=='function'||typeof now!=='function')fail();
  return {async fetch(request){
    const ctl=new AbortController();let timer,rejectCancelled;
    const cancelled=new Promise((_,reject)=>{rejectCancelled=reject;});
    const onAbort=()=>{ctl.abort();rejectCancelled(new AccessDenied());};
    try {
      if(!(request instanceof Request)||request.url!==OWNER_PROOF_INGRESS||request.method!=='POST'||
          request.headers.has('authorization')||request.headers.has('cookie'))fail();
      request.signal.addEventListener('abort',onAbort,{once:true});
      if(request.signal.aborted)fail();
      const deadline=new Promise((_,reject)=>{timer=setTimeout(()=>{ctl.abort();reject(new AccessDenied());},4000);});
      const run=async()=>{
        const input=await boundedJson(request,2048,ctl.signal);
        ctl.signal.throwIfAborted();
        if(!exact(input,['site_id','tenant_id','subject','origin','challenge_sha256','expires_at'])||
            typeof input.challenge_sha256!=='string'||!/^[a-f0-9]{64}$/.test(input.challenge_sha256)||
            !Number.isSafeInteger(input.expires_at)||!Number.isSafeInteger(input.expires_at*1000))fail();
        const time=now();
        validateApproval({site_id:input.site_id,tenant_id:input.tenant_id,subject:input.subject,
          origin:input.origin,expires_at:input.expires_at*1000},time);
        if(input.expires_at*1000-time>300000)fail();
        const binding=Object.freeze({...input});
        const proof=await verifyOwner(binding,ctl.signal);
        ctl.signal.throwIfAborted();
        if(!record(proof)||!exact(proof,[...Object.keys(binding),'administrator_approved','origin_verified',
            'read_verified','environment','scope','verified_at'])||
            !Object.keys(binding).every(k=>proof[k]===binding[k])||
            proof.administrator_approved!==true||proof.origin_verified!==true||proof.read_verified!==true||
            !matchesReadEnvironment(environment,proof.environment)||proof.scope!==WP_SCOPE||
            !Number.isSafeInteger(proof.verified_at)||proof.verified_at<Math.floor(time/1000)||
            proof.verified_at>Math.floor(now()/1000)||now()>=input.expires_at*1000)fail();
        return json(proof);
      };
      return await Promise.race([run(),deadline,cancelled]);
    } catch { return json({ok:false,error:'Site pairing unavailable'},403); }
    finally {clearTimeout(timer);if(request instanceof Request)request.signal.removeEventListener('abort',onAbort);}
  }};
}
