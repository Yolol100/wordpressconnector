import {wakeEnabled,WAKE_ORIGIN} from './outbound-wake.mjs';
// Opt-in WordPress sender boundary. OAuth actor tokens are never accepted here.
import { OUTBOUND_ACTION, OUTBOUND_AUDIENCE, OUTBOUND_CONFIGURE_PATH } from './outbound-read-protocol.mjs';
import { createOutboundReadQueue, OUTBOUND_JOB_TTL } from './outbound-read-queue.mjs';
import { STAGING } from '../staging-config.mjs';
import {outboundPublicKey} from './outbound-sites.mjs';
import {AccessDenied} from './site-policy.mjs';
import {loadAuthorizedSitesByOrigin} from './registry.mjs';

const routes=new Map([['/wordpress/outbound/read/poll','poll'],['/wordpress/outbound/read/result','result'],['/wordpress/outbound/read/revoke','revoke']]);
const noStore={'cache-control':'no-store','x-content-type-options':'nosniff'};
const response=status=>new Response(null,{status,headers:noStore});
const b64url=x=>typeof x==='string'&&/^[A-Za-z0-9_-]{43}$/.test(x);
const decode=x=>Uint8Array.from(atob(x.replace(/-/g,'+').replace(/_/g,'/')+'='),c=>c.charCodeAt(0));

export function outboundReady(env) {
  return env?.OUTBOUND_READ_ENABLED==='1' && env.MCP_SERVER_URL===STAGING.resource &&
    env.AUTH_SERVER_URL===STAGING.issuer && outboundPublicKey(env.OUTBOUND_FIRST_SERVER_PUBLIC_KEY) &&
    typeof env.REGISTRY?.batch==='function' && typeof env.OUTBOUND_READ_LIMIT?.limit==='function' &&
    typeof env.OUTBOUND_READ_JOB_SIGNER?.get==='function' && typeof env.OUTBOUND_READ_RESULT_KEY?.get==='function';
}

// The existing app uses one setup tool for the active transport profile.
export function outboundConfigurationReady(env){
  return outboundReady(env)&&env.OUTBOUND_FIRST_SETUP_ENABLED==='1'&&
    env.OUTBOUND_FIRST_TENANT===STAGING.tenant&&/^[1-9][0-9]{2,19}$/.test(env.OUTBOUND_FIRST_OWNER??'')&&
    typeof env.OUTBOUND_FIRST_BROWSER_CLIENT_ID==='string'&&/^[A-Za-z0-9_-]{12,128}$/.test(env.OUTBOUND_FIRST_BROWSER_CLIENT_ID)&&
    typeof env.AUTH_SERVER?.validateToken==='function';
}
export function outboundConfigurationUrl(env,actor){
  if(!outboundConfigurationReady(env)||actor?.verified!==true||actor.tenantId!==env.OUTBOUND_FIRST_TENANT||
    actor.subject!==env.OUTBOUND_FIRST_OWNER||!Array.isArray(actor.scopes)||!actor.scopes.includes('sites:read'))throw new Error('Outbound setup unavailable');
  return STAGING.issuer+OUTBOUND_CONFIGURE_PATH;
}

export async function loadOutboundKeys(env,verifySigner=false) {
  if(!outboundReady(env))throw new Error('Outbound read disabled');
  const [signer,storage]=await Promise.all([env.OUTBOUND_READ_JOB_SIGNER.get(),env.OUTBOUND_READ_RESULT_KEY.get()]);
  const raw=JSON.parse(signer);
  if(!raw||Object.keys(raw).sort().join(',')!=='crv,d,kty,x'||raw.kty!=='OKP'||raw.crv!=='Ed25519'||!b64url(raw.x)||raw.x!==env.OUTBOUND_FIRST_SERVER_PUBLIC_KEY||!b64url(raw.d)||!b64url(storage)) {
    throw new Error('Outbound read misconfigured');
  }
  const [jobKey,resultKey]=await Promise.all([
    crypto.subtle.importKey('jwk',raw,'Ed25519',false,['sign']),
    crypto.subtle.importKey('raw',decode(storage),{name:'AES-GCM'},false,['encrypt','decrypt']),
  ]);
  if(verifySigner){
    const publicKey=await crypto.subtle.importKey('jwk',{kty:'OKP',crv:'Ed25519',x:raw.x},'Ed25519',false,['verify']);
    const probe=new TextEncoder().encode('webactueel/outbound-key-verification/v1');
    if(!await crypto.subtle.verify('Ed25519',publicKey,await crypto.subtle.sign('Ed25519',jobKey,probe),probe))throw new Error('Outbound signing proof failed');
  }
  return {jobKey,resultKey};
}

export async function outwardQueue(env,verifySigner=false) {
  const {jobKey,resultKey}=await loadOutboundKeys(env,verifySigner);
  return createOutboundReadQueue({db:env.REGISTRY,jobKey,resultKey,now:()=>Math.floor(Date.now()/1000),
    serverPublicKey:env.OUTBOUND_FIRST_SERVER_PUBLIC_KEY,wakeOrigin:wakeEnabled(env)?WAKE_ORIGIN:null});
}

export function isOutboundReadRoute(request) {
  return routes.has(new URL(request.url).pathname);
}

export async function limitedBody(request,limit) {
  const reader=request.body?.getReader();
  if(!reader)throw new Error('Missing body');
  const chunks=[];let length=0,finished=false;
  const timeout=AbortSignal.timeout(1500);
  const cancel=()=>{void reader.cancel().catch(()=>{});};
  timeout.addEventListener('abort',cancel,{once:true});
  try {
    while(true){
      const {done,value}=await reader.read();
      timeout.throwIfAborted();
      if(done){finished=true;break;}
      length+=value.byteLength;if(length>limit)throw new Error('Body too large');
      chunks.push(value);
    }
  } finally {
    timeout.removeEventListener('abort',cancel);
    if(!finished)cancel();
    reader.releaseLock();
  }
  const raw=new Uint8Array(length);let pos=0;
  for(const part of chunks){raw.set(part,pos);pos+=part.byteLength;}
  return new TextDecoder('utf-8',{fatal:true}).decode(raw);
}

export async function handleOutboundReadHttp(request,env) {
  const u=new URL(request.url),kind=routes.get(u.pathname);
  if(!outboundReady(env)||u.origin!==OUTBOUND_AUDIENCE||u.search||u.hash||!kind||request.method!=='POST')return response(404);
  const signature=request.headers.get('x-wp-read-signature')??'';
  const grant=request.headers.get('x-wp-read-binding')??'';
  if(request.headers.has('authorization')||request.headers.has('cookie')||
    request.headers.get('content-type')?.split(';')[0].trim().toLowerCase()!=='application/json'||
    !/^[a-f0-9]{32}$/.test(grant)||!/^[A-Za-z0-9_-]{86}$/.test(signature))return response(403);
  try{
    // Fixed, isolated pilot limiter; never use a caller-selected value as the quota key.
    if((await env.OUTBOUND_READ_LIMIT.limit({key:'wordpress-outbound-read'}))?.success!==true)return response(429);
    const body=await limitedBody(request,kind==='result'?12288:1024);
    const q=await outwardQueue(env);
    if(kind==='result')return response(await q.submit(grant,body,signature)?204:403);
    if(kind==='revoke')return response(await q.revoke(grant,body,signature)?204:403);
    const job=await q.poll(grant,body,signature);
    if(!job)return response(204);
    return new Response(job.body,{status:200,headers:{...noStore,'content-type':'application/json','x-wp-read-signature':job.signature}});
  }catch{return response(403);}
}

export async function queueTool(env,actor,site,trackingId,siteUrl) {
  if ((site===undefined)===(siteUrl===undefined)) throw new AccessDenied('Select exactly one site identifier or HTTPS origin');
  const q=await outwardQueue(env);
  if(siteUrl!==undefined) {
    const {sites}=await loadAuthorizedSitesByOrigin(env.REGISTRY,actor,siteUrl);
    if(sites.length!==1) throw new AccessDenied('Site unavailable');
    site=sites[0].site_id;
  }
  // Both selectors still require the current signed outbound binding and grant.

  if(trackingId===undefined) {
    const id=await q.enqueue(actor,site,OUTBOUND_ACTION);
    return {site_id:site,job_id:id,status:'queued',executed:false,expires_in_seconds:OUTBOUND_JOB_TTL};
  }
  const data=await q.take(actor,site,trackingId);
  return data===null
    ? {site_id:site,job_id:trackingId,status:'pending_or_unavailable',executed:false}
    : {site_id:site,job_id:trackingId,status:'complete',executed:true,result:data};
}
