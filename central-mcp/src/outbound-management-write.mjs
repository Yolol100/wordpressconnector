// First bounded native mutation, sharing the existing signed management poll.
// The current registry write grant, local standing action grant, dedicated
// OAuth scope and explicit confirmed fingerprint are all independently needed.
import {STAGING,managementExecutionOriginAllowed,managementExecutionTargets,managementExplicitApprovalRequired} from '../staging-config.mjs';
import {AccessDenied,assertReadPrincipal} from './site-policy.mjs';
import {loadAuthorizedSitesByOrigin} from './registry.mjs';
import {outboundReady,loadOutboundKeys} from './outbound-read-http.mjs';

export const MANAGEMENT_WRITE_SCOPE='sites:management-write';
export const MANAGEMENT_WRITE_ACTION='site.identity.update';
const domain='webactueel/wordpress-outbound-management-write/v1';
const enc=new TextEncoder(),dec=new TextDecoder('utf-8',{fatal:true});
const id=()=>Array.from(crypto.getRandomValues(new Uint8Array(16)),x=>x.toString(16).padStart(2,'0')).join('');
const now=()=>Math.floor(Date.now()/1000);
const hex=(v,n=64)=>typeof v==='string'&&v.length===n&&/^[a-f0-9]+$/.test(v);
const exact=(v,k)=>v!==null&&typeof v==='object'&&!Array.isArray(v)&&Object.keys(v).length===k.length&&k.every(x=>Object.hasOwn(v,x));
const deny=()=>new AccessDenied('Management write unavailable; inspect any existing request before attempting another change');
const FRESH=1800;
const b64=a=>btoa(String.fromCharCode(...new Uint8Array(a)));
const unb64=s=>Uint8Array.from(atob(s),c=>c.charCodeAt(0));
const aad=(r)=>enc.encode(JSON.stringify([domain,r.binding_id,r.epoch,r.id,r.origin]));
const permission="EXISTS(SELECT 1 FROM outbound_current_bindings b JOIN outbound_management_read_grants g ON g.binding_id=b.id JOIN central_site_grants s ON s.tenant_id=b.tenant_id AND s.subject=b.subject AND s.site_id=b.site_id WHERE b.id=w.binding_id AND b.origin=w.origin AND b.tenant_id=w.tenant_id AND b.subject=w.subject AND b.site_id=w.site_id AND g.epoch=w.epoch AND g.active=1 AND g.expires_at>? AND g.last_ts>=? AND s.write_granted=1 AND EXISTS(SELECT 1 FROM json_each(g.actions) WHERE value='site.identity.update'))";
const pollAttempt="EXISTS(SELECT 1 FROM outbound_management_read_grants g WHERE g.binding_id=w.binding_id AND g.epoch=w.epoch AND g.attempt=?)";

function writeOriginAllowed(env,origin){
 if(env.OUTBOUND_MANAGEMENT_ADDITIONAL_ORIGINS!==undefined&&(!managementExecutionTargets(env)||managementExplicitApprovalRequired(env,origin)))return false;
 return env.OUTBOUND_MANAGEMENT_PRODUCTION_ORIGIN===undefined||
  (env.OUTBOUND_MANAGEMENT_EXECUTION_ENABLED==='1'&&origin===env.OUTBOUND_MANAGEMENT_EXECUTION_ORIGIN&&managementExecutionOriginAllowed(origin,env.OUTBOUND_MANAGEMENT_PRODUCTION_ORIGIN));
}
export function managementWriteReady(env){
 return outboundReady(env)&&env.DEPLOYMENT_MODE==='staging'&&env.OUTBOUND_MANAGEMENT_READ_ENABLED==='1'&&env.OUTBOUND_MANAGEMENT_WRITE_ENABLED==='1';
}
function fieldsOk(fields){
 if(!fields||typeof fields!=='object'||Array.isArray(fields))return false;
 const keys=Object.keys(fields);
 return keys.length>0&&keys.length<=2&&keys.every(k=>{
  const v=fields[k],max=k==='blogname'?100:k==='blogdescription'?240:0;
  return max>0&&typeof v==='string'&&v.isWellFormed()&&v.length>0&&v.trim()===v&&enc.encode(v).length<=max&&
   !/[\u0000-\u001f\u007f<>\u202a-\u202e\u2066-\u2069]/u.test(v);
 });
}
export const validManagementWritePayload=p=>exact(p,['fields','expected_fingerprint'])&&fieldsOk(p.fields)&&hex(p.expected_fingerprint);

async function selected(env,actor,origin){
 if(!managementWriteReady(env)||!writeOriginAllowed(env,origin))throw deny();
 assertReadPrincipal(actor);
 if(actor.tenantId!==STAGING.tenant)throw deny();
 const {sites}=await loadAuthorizedSitesByOrigin(env.REGISTRY,actor,origin);
 if(sites.length!==1||sites[0].site_url!==origin)throw deny();
 const site=sites[0].site_id,t=now();
 const row=await env.REGISTRY.prepare("SELECT b.id AS binding_id,g.epoch,g.expires_at FROM outbound_current_bindings b JOIN outbound_management_read_grants g ON g.binding_id=b.id JOIN central_site_grants s ON s.tenant_id=b.tenant_id AND s.subject=b.subject AND s.site_id=b.site_id WHERE b.tenant_id=? AND b.subject=? AND b.site_id=? AND b.origin=? AND g.active=1 AND g.expires_at>? AND g.last_ts>=? AND s.write_granted=1 AND EXISTS(SELECT 1 FROM json_each(g.actions) WHERE value='site.identity.update')")
  .bind(actor.tenantId,actor.subject,site,origin,t,t-FRESH).first();
 if(!row||!hex(row.binding_id,32)||!hex(row.epoch))throw deny();
 return {...row,site};
}

export async function managementWriteScopeChallenge(env,actor,origin){
 await selected(env,actor,origin);
 if(actor.scopes.includes(MANAGEMENT_WRITE_SCOPE))throw deny();
 return {isError:true,content:[{type:'text',text:'Separate OAuth consent is required for this approved WordPress write capability. No job was created.'}],
  _meta:{'mcp/www_authenticate':['Bearer resource_metadata="'+new URL('/.well-known/oauth-protected-resource/mcp',STAGING.resource).href+'", error="insufficient_scope", scope="sites:read '+MANAGEMENT_WRITE_SCOPE+'"']}};
}
async function encrypt(key,row,payload){
 const iv=crypto.getRandomValues(new Uint8Array(12));
 const cipher=await crypto.subtle.encrypt({name:'AES-GCM',iv,additionalData:aad(row)},key,enc.encode(JSON.stringify(payload)));
 return b64(iv)+'.'+b64(cipher);
}
async function decrypt(key,row){
 const [iv,cipher]=row.ciphertext.split('.');
 const payload=JSON.parse(dec.decode(await crypto.subtle.decrypt({name:'AES-GCM',iv:unb64(iv),additionalData:aad(row)},key,unb64(cipher))));
 if(!validManagementWritePayload(payload))throw deny();
 return payload;
}

// Status is repeatable; enqueue is not. An unresolved write blocks the
// exact site even after a new enrollment. No automatic recovery or replay.
export async function managementWriteTool(env,actor,input){
 assertReadPrincipal(actor);
 if(!actor.scopes.includes(MANAGEMENT_WRITE_SCOPE)||!input||typeof input.request_id!=='string'||!/^[A-Za-z0-9_-]{12,80}$/.test(input.request_id))throw deny();
 const {site_url:origin,request_id:request}=input;
 const statusOnly=exact(input,['site_url','request_id']);
 const payload=statusOnly?null:{fields:input.fields,expected_fingerprint:input.expected_fingerprint};
 if(!statusOnly&&(!exact(input,['site_url','request_id','fields','expected_fingerprint','confirm'])||input.confirm!==true||!validManagementWritePayload(payload)))throw deny();
 const s=await selected(env,actor,origin),db=env.REGISTRY,t=now();
 if(statusOnly){
  const r=await db.prepare("SELECT w.id,w.state,w.expires_at,w.deadline,w.receipt FROM outbound_management_write_jobs w WHERE w.origin=? AND w.request_id=? AND w.binding_id=? AND w.epoch=? AND w.tenant_id=? AND w.subject=? AND w.site_id=? AND "+permission)
   .bind(origin,request,s.binding_id,s.epoch,actor.tenantId,actor.subject,s.site,t,t-FRESH).first();
  if(!r)throw deny();
  const state=r.state==='queued'&&r.expires_at<=t?'expired_not_dispatched':r.state==='dispatched'&&r.deadline<=t?'unknown':r.state;
  return {site_id:s.site,action:MANAGEMENT_WRITE_ACTION,request_id:request,job_id:r.id,status:state,executed:state==='verified'?true:['dispatched','unknown'].includes(state)?null:false,...(r.receipt?{receipt:JSON.parse(r.receipt)}:{})};
 }
 const job=id(),row={id:job,binding_id:s.binding_id,epoch:s.epoch,origin};
 const {resultKey}=await loadOutboundKeys(env),ciphertext=await encrypt(resultKey,row,payload);
 const stamp=now();
 const result=await db.batch([
  db.prepare("UPDATE outbound_management_write_jobs SET state='cancelled',ciphertext=NULL WHERE origin=? AND state='queued' AND expires_at<=?").bind(origin,stamp),
  db.prepare("INSERT INTO outbound_management_write_jobs(id,binding_id,epoch,origin,tenant_id,subject,site_id,request_id,expires_at,state,ciphertext) SELECT ?,b.id,g.epoch,b.origin,b.tenant_id,b.subject,b.site_id,?,MIN(g.expires_at,?),'queued',? FROM outbound_current_bindings b JOIN outbound_management_read_grants g ON g.binding_id=b.id JOIN central_site_grants s ON s.tenant_id=b.tenant_id AND s.subject=b.subject AND s.site_id=b.site_id WHERE b.id=? AND b.origin=? AND b.tenant_id=? AND b.subject=? AND b.site_id=? AND g.epoch=? AND g.active=1 AND g.expires_at>? AND g.last_ts>=? AND s.write_granted=1 AND EXISTS(SELECT 1 FROM json_each(g.actions) WHERE value='site.identity.update') ON CONFLICT DO NOTHING RETURNING id")
   .bind(job,request,stamp+1800,ciphertext,s.binding_id,origin,actor.tenantId,actor.subject,s.site,s.epoch,stamp,stamp-FRESH)
 ]);
 if(result[1]?.results?.[0]?.id!==job)throw deny();
 return {site_id:s.site,action:MANAGEMENT_WRITE_ACTION,request_id:request,job_id:job,status:'queued',executed:false};
}

// Called only after the shared sender boundary has authenticated a fresh,
// exact site poll and durably claimed its timestamp. Never re-lease a write.
export async function dispatchManagementWrite(env,v,attempt,lease,resultKey){
 if(!managementWriteReady(env)||!writeOriginAllowed(env,v.site)||!v.actions.includes(MANAGEMENT_WRITE_ACTION))return null;
 const db=env.REGISTRY,t=now();
 const r=await db.prepare("SELECT w.* FROM outbound_management_write_jobs w WHERE w.binding_id=? AND w.epoch=? AND w.origin=? AND w.state='queued' AND w.expires_at>? AND (? IS NULL OR w.id=?) AND "+permission+" AND "+pollAttempt)
  .bind(v.grant,v.epoch,v.site,t,v.wake_job??null,v.wake_job??null,t,t-FRESH,attempt).first();
 if(!r)return null;
 const payload=await decrypt(resultKey,r),stamp=now(),deadline=Math.min(stamp+25,v.consent_exp,r.expires_at);
 if(deadline<=stamp||v.ts<stamp-30)return null;
 const claimed=await db.prepare("UPDATE outbound_management_write_jobs AS w SET state='dispatched',lease=?,deadline=? WHERE id=? AND state='queued' AND expires_at>? AND "+permission+" AND "+pollAttempt+" RETURNING id")
  .bind(lease,deadline,r.id,stamp,stamp,stamp-FRESH,attempt).first();
 if(claimed?.id!==r.id)return null;
 return {aud:v.aud,site:v.site,grant:v.grant,nonce:v.nonce,epoch:v.epoch,job:r.id,lease,exp:deadline,action:MANAGEMENT_WRITE_ACTION,payload};
}
export async function submitManagementWrite(env,v){
 if(!managementWriteReady(env)||!writeOriginAllowed(env,v.site)||v.action!==MANAGEMENT_WRITE_ACTION||!hex(v.job,32)||!hex(v.lease,32))return false;
 const db=env.REGISTRY,t=now();
 const r=await db.prepare("SELECT w.* FROM outbound_management_write_jobs w WHERE w.id=? AND w.binding_id=? AND w.epoch=? AND w.origin=? AND w.state='dispatched' AND w.lease=? AND w.expires_at>? AND "+permission)
  .bind(v.job,v.grant,v.epoch,v.site,v.lease,t,t,t-FRESH).first();
 if(!r)return false;
 const d=v.data;let receipt;
 if(exact(d,['status'])&&['denied','unknown'].includes(d.status))receipt={status:d.status};
 else if(exact(d,['status','before_fingerprint','after_fingerprint','recovery_id','fields'])&&d.status==='verified'&&hex(d.before_fingerprint)&&hex(d.after_fingerprint)&&d.recovery_id==='management-write-'+v.job&&fieldsOk(d.fields)){
  const {resultKey}=await loadOutboundKeys(env),p=await decrypt(resultKey,r);
  if(d.before_fingerprint!==p.expected_fingerprint||!exact(d.fields,Object.keys(p.fields))||Object.keys(p.fields).some(k=>p.fields[k]!==d.fields[k]))return false;
  receipt={status:'verified',before_fingerprint:d.before_fingerprint,after_fingerprint:d.after_fingerprint,recovery_id:d.recovery_id,readback_verified:true};
 }else return false;
 const stamp=now(),out=await db.prepare("UPDATE outbound_management_write_jobs AS w SET state=?,ciphertext=NULL,receipt=? WHERE id=? AND binding_id=? AND epoch=? AND state='dispatched' AND lease=? AND expires_at>? AND "+permission+" RETURNING id")
  .bind(receipt.status,JSON.stringify(receipt),v.job,v.grant,v.epoch,v.lease,stamp,stamp,stamp-FRESH).first();
 return out?.id===v.job;
}
