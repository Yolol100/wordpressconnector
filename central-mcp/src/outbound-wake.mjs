// Optional staging-only latency hint. It conveys no operation or grant.
// A response acknowledges the wake, never the requested job's execution.
import {assertReadPrincipal} from './site-policy.mjs';
import {OUTBOUND_AUDIENCE} from './outbound-read-protocol.mjs';
import {STAGING} from '../staging-config.mjs';

export const WAKE_ORIGIN='https://test.vroomrijscholen.nl';
const WAKE_PATH='/wp-json/webactueel-wordpress-connector/v1/outbound-wake';
const DOMAIN='webactueel/wordpress-outbound-wake/v1';
const hex=x=>typeof x==='string'&&/^[a-f0-9]{32}$/.test(x);
const nonce=()=>Array.from(crypto.getRandomValues(new Uint8Array(16)),v=>v.toString(16).padStart(2,'0')).join('');
const enc=new TextEncoder();
const url64=a=>btoa(String.fromCharCode(...new Uint8Array(a))).replaceAll('+','-').replaceAll('/','_').replace(/=+$/,'');
export function wakeEnabled(env){
 return env?.OUTBOUND_WAKE_ENABLED==='1'&&env.DEPLOYMENT_MODE==='staging'&&env.MCP_SERVER_URL===STAGING.resource&&
  env.AUTH_SERVER_URL===STAGING.issuer&&env.OUTBOUND_MANAGEMENT_EXECUTION_ORIGIN===WAKE_ORIGIN&&
  env.OUTBOUND_MANAGEMENT_PRODUCTION_ORIGIN===undefined;
}
export async function wakePacket(key,binding,purpose,job,t=Math.floor(Date.now()/1000)){
 if(!hex(binding)||!['identity','management','refresh'].includes(purpose)||!Number.isSafeInteger(t)||(purpose==='refresh'?job!==null:!hex(job)))throw new Error('Invalid wake');
 const body=JSON.stringify({aud:OUTBOUND_AUDIENCE,site:WAKE_ORIGIN,grant:binding,nonce:nonce(),purpose,job,ts:t});
 const signature=url64(await crypto.subtle.sign('Ed25519',key,enc.encode(DOMAIN+'\n'+body)));
 return {body,signature};
}
async function target(env,actor,siteId,origin){
 assertReadPrincipal(actor);
 if(actor.tenantId!==STAGING.tenant||origin!==WAKE_ORIGIN)return null;
 const sql='SELECT b.id,b.site_id FROM outbound_current_bindings b JOIN central_site_grants s ON s.site_id=b.site_id AND s.tenant_id=b.tenant_id AND s.subject=b.subject WHERE b.tenant_id=? AND b.subject=? AND b.origin=? AND s.read_granted=1 AND s.revoked_at IS NULL'+(siteId?' AND b.site_id=?':'');
 const stmt=env.REGISTRY.prepare(sql);
 const row=await stmt.bind(...[actor.tenantId,actor.subject,origin,...(siteId?[siteId]:[])]).first();
 return row&&hex(row.id)?row:null;
}
async function signal(env,binding,purpose,job,loadKeys,request=fetch){
 const {jobKey}=await loadKeys(env);
 const {body,signature}=await wakePacket(jobKey,binding,purpose,job);
 const response=await request(WAKE_ORIGIN+WAKE_PATH,{method:'POST',redirect:'error',signal:AbortSignal.timeout(10000),
  headers:{'content-type':'application/json','x-wp-wake-signature':signature},body});
 return response.status===204;
}
// Refreshes only an already active, unexpired but stale local management grant.
// Refresh never selects a job, changes site permissions or impersonates an owner.
export async function refreshForRequest(env,actor,origin,loadKeys){
 if(!wakeEnabled(env)||!actor?.scopes?.includes('sites:management-read')||origin!==WAKE_ORIGIN)return;
 try{
  const binding=await target(env,actor,null,origin);
  if(!binding)return;
  const t=Math.floor(Date.now()/1000);
  const stale=await env.REGISTRY.prepare('SELECT 1 AS eligible FROM outbound_management_read_grants WHERE binding_id=? AND active=1 AND expires_at>? AND last_ts<? LIMIT 1').bind(binding.id,t,t-1800).first();
  if(stale?.eligible===1&&await signal(env,binding.id,'refresh',null,loadKeys)){
   // Native signed poll/announcement timestamps are monotonic to the second.
   // Do not send a second message with the same site-clock timestamp.
   await new Promise(resolve=>setTimeout(resolve,1100));
  }
 }catch{/* A stale grant still fails the unchanged selected() guard. */}
}
// An authorized enqueue is already committed. A failed hint must not turn it
// into a generic error, encourage a duplicate, or be treated as a result.
export async function wakeQueued(env,actor,result,purpose,loadKeys){
 if(!wakeEnabled(env)||result?.status!=='queued'||!hex(result?.job_id)||!result.site_id)return result;
 if(!['identity','management'].includes(purpose))return result;
 try{
  const binding=await target(env,actor,result.site_id,WAKE_ORIGIN);
  if(!binding)return result;
  // Do not signal a job retired by a reconnect or claimed by native cron.
  const tables=purpose==='identity'?['outbound_read_jobs']:['outbound_management_read_jobs','outbound_management_write_jobs','outbound_management_execution_jobs'];
  const check=tables.map(table=>"SELECT id FROM "+table+" WHERE id=? AND binding_id=? AND state='queued'").join(' UNION ALL ');
  const queued=await env.REGISTRY.prepare(check).bind(...tables.flatMap(()=>[result.job_id,binding.id])).first();
  if(queued?.id!==result.job_id)return result;
  return {...result,wake_signal:await signal(env,binding.id,purpose,result.job_id,loadKeys)?'acknowledged':'unverified'};
 }catch{return {...result,wake_signal:'unverified'};}
}
