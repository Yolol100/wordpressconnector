// Request-time wake-up of the existing, already authorized signed queue.
// No WordPress credential, alternate executor, redirect, arbitrary URL or new route.
import {STAGING} from '../staging-config.mjs';
import {canonicalSiteOrigin,assertReadPrincipal} from './site-policy.mjs';
import {outboundReady,loadOutboundKeys} from './outbound-read-http.mjs';
import {OUTBOUND_AUDIENCE} from './outbound-read-protocol.mjs';

const TABLES=Object.freeze({identity:'outbound_read_jobs',inventory:'outbound_management_read_jobs',
  execution:'outbound_management_execution_jobs',write:'outbound_management_write_jobs'});
const hex=v=>typeof v==='string'&&/^[a-f0-9]{32}$/.test(v);
// The exact origin comes only from the authenticated, owner-approved binding
// selected from the registry below. WordPress independently verifies its
// staging environment, local grant and the signed site/binding tuple.
const allowed=origin=>{try{return canonicalSiteOrigin(origin)===origin;}catch{return false;}};
const enc=new TextEncoder();
const frame=body=>enc.encode('webactueel/wordpress-outbound-read/v1\nwake\n'+body);
const url64=buf=>btoa(String.fromCharCode(...new Uint8Array(buf))).replace(/\+/g,'-').replace(/\//g,'_').replace(/=+$/,'');
const now=()=>Math.floor(Date.now()/1000);
const enabled=(env,actor)=>outboundReady(env)&&env.DEPLOYMENT_MODE==='staging'&&env.OUTBOUND_WAKE_ENABLED==='1'&&actor?.tenantId===STAGING.tenant;
export async function makeWakeEnvelope(key,origin,binding,channel,job,t){
  if(!allowed(origin)||!hex(binding)||!Number.isSafeInteger(t)||!['identity','management','refresh'].includes(channel)||
    (channel==='refresh'?job!==null:!hex(job)))throw new Error('Invalid immediate wake');
  const body=JSON.stringify({aud:OUTBOUND_AUDIENCE,site:origin,grant:binding,channel,job,exp:t+15});
  return {body,signature:url64(await crypto.subtle.sign('Ed25519',key,frame(body)))};
}
export async function sendWake(key,origin,binding,channel,job,{fetcher=fetch,time=now}={}){
  const {body,signature}=await makeWakeEnvelope(key,origin,binding,channel,job,time());
  // The existing Worker enforces public-only egress. The destination is the
  // exact canonical origin of the already approved binding; no bearer credential
  // is sent, and WordPress independently enforces staging + local owner grant.
  const reply=await fetcher(origin+'/wp-json/webactueel-wordpress-connector/v1/execute',{
    method:'POST',redirect:'manual',signal:AbortSignal.timeout(12000),
    headers:{'content-type':'application/json','x-wpconnector-wake-signature':signature,'cache-control':'no-store'},
    body
  });
  await reply.body?.cancel();
  return reply.status===204&&!reply.redirected;
}
export async function wakeQueued(env,actor,kind,result,collect){
  if(!enabled(env,actor)||!Object.hasOwn(TABLES,kind)||result?.status!=='queued'||!hex(result.job_id))return result;
  let attempted=false;
  try{
    assertReadPrincipal(actor);
    const row=await env.REGISTRY.prepare('SELECT b.id,b.origin FROM outbound_current_bindings b JOIN '+TABLES[kind]+' j ON j.binding_id=b.id WHERE b.tenant_id=? AND b.subject=? AND b.site_id=? AND j.id=? AND j.state=\'queued\' AND j.expires_at>?')
      .bind(actor.tenantId,actor.subject,result.site_id,result.job_id,now()).first();
    if(!row||!allowed(row.origin)||!hex(row.id))return result;
    const {jobKey}=await loadOutboundKeys(env,true);
    attempted=true;
    // Transport failure is not execution failure. Collect the same existing job
    // exactly once; never enqueue a successor or repeat a mutation.
    try{await sendWake(jobKey,row.origin,row.id,kind==='identity'?'identity':'management',result.job_id);}catch{}
    const collected=await collect(result.job_id);
    if(collected?.isError)return {...result,status:'pending_or_unavailable',executed:null};
    return collected;
  }catch{
    return attempted?{...result,status:'pending_or_unavailable',executed:null}:result;
  }
}
export async function refreshManagement(env,actor,origin){
  if(!enabled(env,actor)||!allowed(origin)||!actor?.scopes?.includes('sites:management-read'))return;
  try{
    assertReadPrincipal(actor);
    const t=now();
    const row=await env.REGISTRY.prepare('SELECT b.id,m.last_ts FROM outbound_current_bindings b JOIN outbound_management_read_grants m ON m.binding_id=b.id WHERE b.tenant_id=? AND b.subject=? AND b.origin=? AND m.active=1 AND m.expires_at>? AND m.last_ts<?')
      .bind(actor.tenantId,actor.subject,origin,t,t-1795).first();
    if(!row||!hex(row.id))return;
    const {jobKey}=await loadOutboundKeys(env,true);
    // Announce only an existing local profile, never lease a job. Allow a new
    // signed timestamp for the subsequent targeted poll.
    if(await sendWake(jobKey,origin,row.id,'refresh',null))await new Promise(resolve=>setTimeout(resolve,1050));
  }catch{/* Normal authorization remains authoritative; no grant fabrication. */}
}
