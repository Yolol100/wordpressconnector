import {managementEnvironment} from './management-environment.mjs';
// Default-off general management queue over the existing signed outbound site binding.
// ChatGPT never sends a native action directly to WordPress: the resource validates
// domain scopes and grants, encrypts a bounded intent, then signs a one-use job for
// the WordPress cron Runner. Unknown writes are never re-leased or retried.
import {managementExecutionTargets,managementExecutionTargetAllowed} from '../staging-config.mjs';
import {managementOriginProofSql,managementWriteGrantedSql} from './management-site-consent.mjs';
import {AccessDenied,assertReadPrincipal} from './site-policy.mjs';
import {loadAuthorizedSitesByOrigin} from './registry.mjs';
import {outboundReady,loadOutboundKeys} from './outbound-read-http.mjs';
import {
  MANAGEMENT_EXECUTION_SCOPE,MANAGEMENT_EXECUTION_SENSITIVE_SCOPE,
  MANAGEMENT_EXECUTION_SYSTEM_SCOPE,MANAGEMENT_EXECUTION_DOMAINS,
  directControlForDomain,directControlGrants,managementExecutionDomain,validDirectControlPreview,validDirectControlResult,
  managementScopesForOperations,validateManagementOperations,validateManagementPreviewResult,managementPreviewApplicable,isSensitiveManagementAction,isSystemManagementAction,
} from './management-execution-policy.mjs';

const RESTORABLE_ACTIONS=new Map([['settings',new Set(['site.identity.update','settings.update','cron.schedule','cron.delete'])],['seo',new Set(['yoast.snippet.update'])],['woocommerce',new Set(['shop.coupon'])],['themes',new Set(['theme_mod.remove'])],['files',new Set(['filesystem.create_text','filesystem.write_text','filesystem.delete_text'])],['users',new Set(['role.create','role.update','role.delete'])]]);
const canRestore=(domain,action)=>RESTORABLE_ACTIONS.get(domain)?.has(action)===true;
const MANAGEMENT_READ_SCOPE='sites:management-read';
const MANAGEMENT_WRITE_SCOPE='sites:management-write';
const DOMAIN='webactueel/wordpress-outbound-management-execution/v1';
const enc=new TextEncoder(),dec=new TextDecoder('utf-8',{fatal:true});
const now=()=>Math.floor(Date.now()/1000);
const id=()=>Array.from(crypto.getRandomValues(new Uint8Array(16)),x=>x.toString(16).padStart(2,'0')).join('');
const hex=(v,n=32)=>typeof v==='string'&&v.length===n&&/^[a-f0-9]+$/.test(v);
const record=v=>v!==null&&typeof v==='object'&&!Array.isArray(v);
const b64=a=>{const bytes=new Uint8Array(a);let s='';for(let i=0;i<bytes.length;i+=8192)s+=String.fromCharCode(...bytes.subarray(i,i+8192));return btoa(s);};
const unb64=s=>Uint8Array.from(atob(s),c=>c.charCodeAt(0));
const aad=row=>enc.encode(JSON.stringify([DOMAIN,row.binding_id,row.epoch,row.id,row.mode]));
const deny=()=>new AccessDenied('Central management execution unavailable; inspect the existing request before attempting another change');
const MAX_REQUEST=262144,FRESH=1800,TTL=1800,RESULT_TTL=300,PREVIEW_RESULT_TTL=900,RECOVERY_TTL=86400;

export function managementExecutionReady(env){
 return outboundReady(env)&&managementEnvironment(env)!==null&&
  env.OUTBOUND_MANAGEMENT_READ_ENABLED==='1'&&env.OUTBOUND_MANAGEMENT_EXECUTION_ENABLED==='1'&&
  managementExecutionTargets(env)!==null;
}
export function managementExecutionWriteReady(env){
 return managementExecutionReady(env)&&env.OUTBOUND_MANAGEMENT_WRITE_ENABLED==='1'&&
  env.OUTBOUND_MANAGEMENT_EXECUTION_WRITE_ENABLED==='1';
}
export function managementExecutionScopes(){
 return [MANAGEMENT_EXECUTION_SCOPE,MANAGEMENT_READ_SCOPE,MANAGEMENT_WRITE_SCOPE,
  MANAGEMENT_EXECUTION_SENSITIVE_SCOPE,MANAGEMENT_EXECUTION_SYSTEM_SCOPE,
  ...MANAGEMENT_EXECUTION_DOMAINS.flatMap(d=>[d.readScope,d.writeScope])];
}
async function keys(env){return (await loadOutboundKeys(env)).resultKey;}
async function encrypt(key,row,value){
 const iv=crypto.getRandomValues(new Uint8Array(12));
 const bytes=enc.encode(JSON.stringify(value));
 if(bytes.byteLength>MAX_REQUEST)throw deny();
 const cipher=await crypto.subtle.encrypt({name:'AES-GCM',iv,additionalData:aad(row)},key,bytes);
 return b64(iv)+'.'+b64(cipher);
}
async function decryptPayload(key,row){
 if(typeof row.payload_ciphertext!=='string')throw deny();
 const parts=row.payload_ciphertext.split('.');
 if(parts.length!==2)throw deny();
 return JSON.parse(dec.decode(await crypto.subtle.decrypt({name:'AES-GCM',iv:unb64(parts[0]),additionalData:aad(row)},key,unb64(parts[1]))));
}
async function decryptResult(key,row){
 if(typeof row.result_ciphertext!=='string')throw deny();
 const parts=row.result_ciphertext.split('.');
 if(parts.length!==2)throw deny();
 return JSON.parse(dec.decode(await crypto.subtle.decrypt({name:'AES-GCM',iv:unb64(parts[0]),additionalData:aad(row)},key,unb64(parts[1]))));
}
function hasScopes(actor,scopes){return Array.isArray(actor?.scopes)&&scopes.every(scope=>actor.scopes.includes(scope));}
function scopeChallenge(env,scopes){
 const required=[...new Set(['sites:read',...scopes])].join(' ');
 return {isError:true,content:[{type:'text',text:'Separate OAuth consent is required for the requested WordPress management domain and action classes. No job was created.'}],
  _meta:{'mcp/www_authenticate':['Bearer resource_metadata="'+new URL('/.well-known/oauth-protected-resource/mcp',managementEnvironment(env).resource).href+'", error="insufficient_scope", scope="'+required+'"']}};
}
async function selected(env,actor,siteUrl,domainKey,mode,operations){
 if(!managementExecutionReady(env)||!managementExecutionTargetAllowed(env,siteUrl)||
  !record(actor)||actor.tenantId!==managementEnvironment(env).tenant)throw deny();
 assertReadPrincipal(actor);
 const domain=managementExecutionDomain(domainKey);
 if(!domain)throw deny();
 if(mode==='apply'&&!managementExecutionWriteReady(env))throw deny();
 const {sites}=await loadAuthorizedSitesByOrigin(env.REGISTRY,actor,siteUrl);
 if(sites.length!==1||sites[0].site_url!==siteUrl)throw deny();
 const t=now();
 const row=await env.REGISTRY.prepare(
  `SELECT b.id AS binding_id,g.epoch,g.expires_at,g.actions,s.read_granted,CASE WHEN ${managementWriteGrantedSql(env,siteUrl)} THEN 1 ELSE 0 END AS write_granted FROM outbound_current_bindings b JOIN outbound_management_read_grants g ON g.binding_id=b.id JOIN central_site_grants s ON s.tenant_id=b.tenant_id AND s.subject=b.subject AND s.site_id=b.site_id WHERE b.tenant_id=? AND b.subject=? AND b.site_id=? AND b.origin=? AND g.active=1 AND g.expires_at>? AND g.last_ts>=? AND s.read_granted=1 AND s.revoked_at IS NULL AND ${managementOriginProofSql(env,siteUrl)}`
 ).bind(actor.tenantId,actor.subject,sites[0].site_id,siteUrl,t,t-FRESH).first();
 if(!row||!hex(row.binding_id)||!hex(row.epoch,64)||!Number.isSafeInteger(row.expires_at)||row.expires_at<=t)throw deny();
 let granted;
 try{granted=JSON.parse(row.actions);}catch{throw deny();}
 if(!Array.isArray(granted)||!granted.includes('connector.batch')||
   grantNames(domainKey,operations).some(action=>!granted.includes(action)))throw deny();
 if(mode==='apply'&&row.write_granted!==1)throw deny();
 return {site_id:sites[0].site_id,binding_id:row.binding_id,epoch:row.epoch,expires_at:row.expires_at,
  domain,tenant_id:actor.tenantId,subject:actor.subject};
}
const grantNames=(domain,operations)=>[...new Set([...operations.map(op=>op.action),...directControlGrants(domain)])];
function validateScopes(env,actor,domain,operations,mode){
 const scopes=managementScopesForOperations(domain,operations,mode);
 return hasScopes(actor,scopes)?null:scopeChallenge(env,scopes);
}
function previewApplicable(domainKey,operations,result){
 const batch=result?.data;
 return record(batch)&&managementPreviewApplicable(domainKey,operations,batch);
}
function applyPayload(domainKey,operations,result){
 if(directControlForDomain(domainKey)){
  if(!validDirectControlPreview(domainKey,operations[0],result?.data))throw deny();
  const data=result.data,control=directControlForDomain(domainKey);
  const direct_evidence=control.kind==='core'?{target_version:data.target_version}:control.kind==='issue'?{backup_fingerprint:data.current_fingerprint}:{backup_fingerprint:data.backup_fingerprint};
  return {operations:validateManagementOperations(domainKey,[{...operations[0],expected_fingerprint:data.current_fingerprint}],'apply'),direct_evidence};
 }
 if(!previewApplicable(domainKey,operations,result))throw new AccessDenied('At least one requested mutation has no native fingerprint or verified recovery contract; no write was queued');
 const previews=result.data.operations;
 if(!previews.some(item=>item.mutation===true))throw new AccessDenied('The selected preview contains no mutation to apply');
 return {operations:operations.map((op,index)=>{
  const p=previews[index];
  return p.mutation?{...op,expected_fingerprint:p.expected_fingerprint}:op;
 })};
}
function confirmationRequired(operations,mode){
 return mode==='apply'||operations.some(op=>isSensitiveManagementAction(op.action)||isSystemManagementAction(op.action));
}
async function retireExpired(db,binding,epoch,origin,t){
 // Scrub expired native data across every epoch of the approved origin, while
 // keeping immutable request IDs, verified recovery receipts and unknown-write
 // tombstones. A ready preview must transition before its ciphertext is removed.
 // Of these states only 'ready' can retain a payload, and it must also have a result.
 // Match the existing partial expiry index instead of scanning the site's job history.
 await db.prepare("UPDATE outbound_management_execution_jobs SET state=CASE WHEN state='ready' THEN 'cancelled' ELSE state END,payload_ciphertext=NULL,result_ciphertext=NULL WHERE origin=? AND expires_at<=? AND state IN ('ready','complete','unknown','denied','cancelled') AND result_ciphertext IS NOT NULL").bind(origin,t).run();

 await db.prepare("UPDATE outbound_management_execution_jobs SET state='cancelled',payload_ciphertext=NULL WHERE binding_id=? AND epoch=? AND origin=? AND state='queued' AND expires_at<=?").bind(binding,epoch,origin,t).run();
 await db.prepare("UPDATE outbound_management_execution_jobs SET state='unknown',lease=NULL,deadline=NULL,payload_ciphertext=NULL,receipt=COALESCE(receipt,?) WHERE binding_id=? AND epoch=? AND origin=? AND state='dispatched' AND deadline<=?")
  .bind(JSON.stringify({status:'unknown',executed:null,reason:'Dispatch deadline expired; reconcile before retry'}),binding,epoch,origin,t).run();
}
async function enqueue(env,actor,siteUrl,domainKey,requestId,mode,operations,previewId,confirm,rollbackOf=null,directEvidence=null){
 if(typeof confirm!=='boolean'||(confirmationRequired(operations,mode)&&!confirm))throw deny();
 const selectedSite=await selected(env,actor,siteUrl,domainKey,mode,operations);
 const challenge=validateScopes(env,actor,domainKey,operations,mode);
 if(challenge)return challenge;
 const db=env.REGISTRY,t=now(),job=id(),resultKey=await keys(env);
 const expiresAt=Math.min(t+TTL,selectedSite.expires_at);
 if(previewId){
  const preview=await db.prepare("SELECT expires_at FROM outbound_management_execution_jobs WHERE id=? AND binding_id=? AND epoch=? AND origin=? AND tenant_id=? AND subject=? AND site_id=? AND domain=? AND mode='preview' AND request_id=? AND state='ready' AND expires_at>?")
   .bind(previewId,selectedSite.binding_id,selectedSite.epoch,siteUrl,selectedSite.tenant_id,selectedSite.subject,selectedSite.site_id,domainKey,requestId,t).first();
  if(!preview)throw deny();
  // The preview must still be valid at approval, not at the next cron poll.
  // The approved intent has its own bounded lifetime; Runner rechecks state.
 }
 const row={id:job,binding_id:selectedSite.binding_id,epoch:selectedSite.epoch,mode};
 await retireExpired(db,selectedSite.binding_id,selectedSite.epoch,siteUrl,t);
 // A new request ID, refreshed grant or reconnected epoch must not bypass an
 // unresolved write. Unknown results require independent manual reconciliation.
 if(mode==='apply'){
  const unresolved=await db.prepare("SELECT id FROM outbound_management_execution_jobs WHERE tenant_id=? AND site_id=? AND origin=? AND mode='apply' AND state IN ('unknown','dispatched') LIMIT 1")
   .bind(selectedSite.tenant_id,selectedSite.site_id,siteUrl).first();
  if(unresolved)throw new AccessDenied('An earlier management write has an unknown outcome; reconcile it before another write');
 }
 const ciphertext=await encrypt(resultKey,row,{operations,confirm,...(rollbackOf?{rollback_of:rollbackOf}:{}),...(directEvidence?{direct_evidence:directEvidence}:{})});
 const inserted=await db.prepare(
  `INSERT INTO outbound_management_execution_jobs(id,binding_id,epoch,origin,tenant_id,subject,site_id,domain,mode,request_id,preview_id,expires_at,state,payload_ciphertext,created_at) SELECT ?,?,?,?,?,?,?,?,?,?,?,?,'queued',?,? WHERE EXISTS(SELECT 1 FROM outbound_current_bindings b JOIN outbound_management_read_grants g ON g.binding_id=b.id JOIN central_site_grants s ON s.tenant_id=b.tenant_id AND s.subject=b.subject AND s.site_id=b.site_id WHERE b.id=? AND b.origin=? AND b.tenant_id=? AND b.subject=? AND b.site_id=? AND g.epoch=? AND g.active=1 AND g.expires_at>? AND g.last_ts>=? AND s.read_granted=1 AND s.revoked_at IS NULL AND ${managementOriginProofSql(env,siteUrl)} AND (?='preview' OR ${managementWriteGrantedSql(env,siteUrl)}) AND EXISTS(SELECT 1 FROM json_each(g.actions) WHERE value='connector.batch') AND NOT EXISTS(SELECT 1 FROM json_each(?) requested_action WHERE NOT EXISTS(SELECT 1 FROM json_each(g.actions) approved_action WHERE approved_action.value=requested_action.value))) AND (? IS NULL OR EXISTS(SELECT 1 FROM outbound_management_execution_jobs p WHERE p.id=? AND p.binding_id=? AND p.epoch=? AND p.origin=? AND p.tenant_id=? AND p.subject=? AND p.site_id=? AND p.domain=? AND p.request_id=? AND p.mode='preview' AND p.state='ready' AND p.expires_at>?)) ON CONFLICT DO NOTHING RETURNING id`
 ).bind(job,selectedSite.binding_id,selectedSite.epoch,siteUrl,selectedSite.tenant_id,selectedSite.subject,selectedSite.site_id,domainKey,mode,requestId,previewId??null,expiresAt,ciphertext,t,selectedSite.binding_id,siteUrl,selectedSite.tenant_id,selectedSite.subject,selectedSite.site_id,selectedSite.epoch,t,t-FRESH,mode,JSON.stringify(grantNames(domainKey,operations)),previewId??null,previewId??null,selectedSite.binding_id,selectedSite.epoch,siteUrl,selectedSite.tenant_id,selectedSite.subject,selectedSite.site_id,domainKey,requestId,now()).first();
 if(inserted?.id!==job){
  // A guarded insert can lose the site-wide queue slot. Expose only an
  // already authorized same-actor/same-binding/same-domain preview, never
  // another tenant's identifiers or another domain's pending work.
  if(mode==='preview'){
   const pending=await db.prepare(`SELECT j.* FROM outbound_management_execution_jobs j JOIN outbound_current_bindings b ON b.id=j.binding_id JOIN outbound_management_read_grants g ON g.binding_id=b.id AND g.epoch=j.epoch JOIN central_site_grants s ON s.site_id=b.site_id AND s.tenant_id=b.tenant_id AND s.subject=b.subject WHERE j.binding_id=? AND j.epoch=? AND j.origin=? AND j.tenant_id=? AND j.subject=? AND j.site_id=? AND j.domain=? AND j.mode='preview' AND j.state IN ('queued','dispatched') AND j.expires_at>? AND g.active=1 AND g.expires_at>? AND g.last_ts>=? AND s.read_granted=1 AND s.revoked_at IS NULL AND ${managementOriginProofSql(env,siteUrl)} LIMIT 1`)
    .bind(selectedSite.binding_id,selectedSite.epoch,siteUrl,selectedSite.tenant_id,selectedSite.subject,selectedSite.site_id,domainKey,t,t,t-FRESH).first();
   if(pending&&hex(pending.id)&&typeof pending.request_id==='string'){
    const priorChallenge=await authorizeJob(env,actor,siteUrl,domainKey,pending,'preview');
    if(priorChallenge)throw deny();
    return {site_id:selectedSite.site_id,domain:domainKey,request_id:requestId,status:'preview_already_pending',executed:false,existing_request_id:pending.request_id,existing_job_id:pending.id,existing_status:pending.state};
   }
  }
  throw deny();
 }
 return {site_id:selectedSite.site_id,domain:domainKey,request_id:requestId,job_id:job,status:'queued',executed:false,expires_in_seconds:expiresAt-t};
}
async function loadJob(env,actor,siteUrl,domainKey,jobId,requestId,mode){
 if(!hex(jobId))throw deny();
 const site=await selected(env,actor,siteUrl,domainKey,mode,[]);
 const t=now();
 await retireExpired(env.REGISTRY,site.binding_id,site.epoch,siteUrl,t);
 const row=await env.REGISTRY.prepare(
  "SELECT j.* FROM outbound_management_execution_jobs j WHERE j.id=? AND j.binding_id=? AND j.epoch=? AND j.origin=? AND j.tenant_id=? AND j.subject=? AND j.site_id=? AND j.domain=? AND j.mode=? AND j.request_id=? AND (j.expires_at>? OR j.state IN ('unknown','cancelled') OR (j.state='complete' AND j.created_at>=?)) AND j.state IN ('queued','ready','complete','unknown','dispatched','cancelled')"
 ).bind(jobId,site.binding_id,site.epoch,siteUrl,actor.tenantId,actor.subject,site.site_id,domainKey,mode,requestId,t,t-RECOVERY_TTL).first();
 if(!row)throw deny();
 return {site,row};
}
function normalizedJobOperations(row,payload){
 if(payload?.rollback_of===undefined)return validateManagementOperations(row.domain,payload.operations,row.mode);
 const op=Array.isArray(payload.operations)&&payload.operations.length===1?payload.operations[0]:null;
 if(!hex(payload.rollback_of)||row.mode!=='apply'||!RESTORABLE_ACTIONS.has(row.domain)||row.request_id!=='rollback-'+payload.rollback_of||
  !record(op)||!canRestore(row.domain,op.action)||!record(op.payload)||Object.keys(op.payload).length!==0||Object.keys(op).length!==2)throw deny();
 return [{action:op.action,payload:{}}];
}
async function authorizeJob(env,actor,siteUrl,domainKey,row,mode){
 // Pending and terminal metadata are part of the same scoped request.
 // Unknown outcomes without a retained action list expose no native data.
 let operations=[];
 if(row.payload_ciphertext){
  const payload=await decryptPayload(await keys(env),row);
  operations=normalizedJobOperations(row,payload);
 }else if(row.receipt){
  const receipt=JSON.parse(row.receipt);
  if(Array.isArray(receipt?.actions)&&receipt.actions.length){
   if(directControlForDomain(domainKey)){
    if(JSON.stringify([...receipt.actions].sort())!==JSON.stringify(directControlGrants(domainKey).sort()))throw deny();
    operations=receipt.actions.map(action=>({action,payload:{}}));
   }else operations=validateManagementOperations(domainKey,receipt.actions.map(action=>({action,payload:action==='shop.coupon'?{operation:'update'}:{}})),mode);
  }else if(row.state==='complete')throw deny();
 }else if(row.state==='complete')throw deny();
 await selected(env,actor,siteUrl,domainKey,mode,operations);
 return validateScopes(env,actor,domainKey,operations,mode);
}
// Separate recovery command. The only initially eligible adapter has a native
// after-state guard and verified restore readback. Never accept caller-supplied
// restore payloads, and never retry a rollback whose execution is uncertain.
export async function managementRollbackTool(env,actor,input,domainKey='settings',action=domainKey==='settings'?'site.identity.update':'yoast.snippet.update'){
 if(!canRestore(domainKey,action))throw deny();
 assertReadPrincipal(actor);
 if(!record(input)||typeof input.site_url!=='string'||!hex(input.source_job_id))throw deny();
 const requestId='rollback-'+input.source_job_id;
 if(input.job_id!==undefined){
  if(Object.keys(input).some(k=>!['site_url','source_job_id','job_id'].includes(k)))throw deny();
  return managementExecutionTool(env,actor,domainKey,{site_url:input.site_url,request_id:requestId,job_id:input.job_id},'apply');
 }
 if(Object.keys(input).some(k=>!['site_url','source_job_id','confirm'].includes(k))||input.confirm!==true)throw deny();
 const ops=[{action,payload:{}}];
 const site=await selected(env,actor,input.site_url,domainKey,'apply',ops);
 const challenge=validateScopes(env,actor,domainKey,ops,'apply');
 if(challenge)return challenge;
 const source=await env.REGISTRY.prepare(
  "SELECT receipt FROM outbound_management_execution_jobs WHERE id=? AND binding_id=? AND epoch=? AND origin=? AND tenant_id=? AND subject=? AND site_id=? AND domain=? AND mode='apply' AND state='complete' AND created_at>=?"
 ).bind(input.source_job_id,site.binding_id,site.epoch,input.site_url,actor.tenantId,actor.subject,site.site_id,domainKey,now()-RECOVERY_TTL).first();
 if(!source?.receipt)throw deny();
 const receipt=JSON.parse(source.receipt);
 if(receipt.status!=='verified'||receipt.executed!==true||receipt.rollback_request_id!=='management-exec-'+input.source_job_id||
  !Array.isArray(receipt.actions)||receipt.actions.length!==1||receipt.actions[0]!==action||receipt.rollback_of)throw deny();
 return enqueue(env,actor,input.site_url,domainKey,requestId,'apply',ops,null,true,input.source_job_id);
}
export async function managementExecutionTool(env,actor,domainKey,input,mode){
 assertReadPrincipal(actor);
 if(!record(input)||typeof input.site_url!=='string'||typeof input.request_id!=='string'||
  !/^[A-Za-z0-9_-]{12,80}$/.test(input.request_id)||
  (input.job_id===undefined&&input.request_id.startsWith('rollback-')))throw deny();
 if(mode==='preview'){
  if(input.job_id!==undefined){
   if(Object.keys(input).some(k=>!['site_url','request_id','job_id'].includes(k)))throw deny();
   const {site,row}=await loadJob(env,actor,input.site_url,domainKey,input.job_id,input.request_id,'preview');
   const challenge=await authorizeJob(env,actor,input.site_url,domainKey,row,'preview');
   if(challenge)return challenge;
   if(row.state!=='ready')return {site_id:site.site_id,domain:domainKey,request_id:row.request_id,job_id:row.id,status:row.state,executed:['dispatched','unknown'].includes(row.state)?null:false,result:null,receipt:row.receipt?JSON.parse(row.receipt):null};
   const result=await decryptResult(await keys(env),row);
   return {site_id:site.site_id,domain:domainKey,request_id:row.request_id,job_id:row.id,preview_id:row.id,status:'preview_ready',executed:true,result};
  }
  if(Object.keys(input).some(k=>!['site_url','request_id','operations','confirm'].includes(k))||
   (input.confirm!==undefined&&typeof input.confirm!=='boolean'))throw deny();
  const operations=validateManagementOperations(domainKey,input.operations,'preview');
  return enqueue(env,actor,input.site_url,domainKey,input.request_id,'preview',operations,null,input.confirm===true);
 }
 if(mode==='apply'){
  if(input.job_id!==undefined){
   if(Object.keys(input).some(k=>!['site_url','request_id','job_id'].includes(k)))throw deny();
   const {site,row}=await loadJob(env,actor,input.site_url,domainKey,input.job_id,input.request_id,'apply');
   const challenge=await authorizeJob(env,actor,input.site_url,domainKey,row,'apply');
   if(challenge)return challenge;
   const receipt=row.receipt?JSON.parse(row.receipt):null;
   if(row.state!=='complete')return {site_id:site.site_id,domain:domainKey,request_id:row.request_id,job_id:row.id,status:row.state,executed:['dispatched','unknown'].includes(row.state)?null:false,result:null,receipt};
   // Native result data is short-lived; the minimal verified receipt remains
   // inspectable in the existing recovery window after ciphertext scrubbing.
   let payload=null;
   if(row.result_ciphertext===null){
    if(row.expires_at>now()||receipt?.status!=='verified'||receipt.executed!==true)throw deny();
   }else payload=await decryptResult(await keys(env),row);
   return {site_id:site.site_id,domain:domainKey,request_id:row.request_id,job_id:row.id,status:'complete',executed:true,result:payload,receipt};
  }
  if(Object.keys(input).some(k=>!['site_url','request_id','preview_id','confirm'].includes(k))||
   input.confirm!==true||!hex(input.preview_id))throw deny();
  const site=await selected(env,actor,input.site_url,domainKey,'apply',[]);
  const t=now();
  const preview=await env.REGISTRY.prepare(
   "SELECT j.* FROM outbound_management_execution_jobs j WHERE j.id=? AND j.binding_id=? AND j.epoch=? AND j.origin=? AND j.tenant_id=? AND j.subject=? AND j.site_id=? AND j.domain=? AND j.mode='preview' AND j.request_id=? AND j.state='ready' AND j.expires_at>?"
  ).bind(input.preview_id,site.binding_id,site.epoch,input.site_url,actor.tenantId,actor.subject,site.site_id,domainKey,input.request_id,t).first();
  if(!preview)throw deny();
  const resultKey=await keys(env),original=await decryptPayload(resultKey,preview),previewResult=await decryptResult(resultKey,preview);
  const operations=validateManagementOperations(domainKey,original.operations,'preview');
  const challenge=validateScopes(env,actor,domainKey,operations,'apply');
  if(challenge)return challenge;
  const payload=applyPayload(domainKey,operations,previewResult);
  return enqueue(env,actor,input.site_url,domainKey,input.request_id,'apply',payload.operations,input.preview_id,true,null,payload.direct_evidence??null);
 }
 throw deny();
}

export async function dispatchManagementExecution(env,v,attempt,lease,resultKey){
 if(!managementExecutionReady(env)||!managementExecutionTargetAllowed(env,v.site)||!Array.isArray(v.actions)||!v.actions.includes('connector.batch'))return null;
 const db=env.REGISTRY,t=now();
 await retireExpired(db,v.grant,v.epoch,v.site,t);
 const row=await db.prepare(
  `SELECT j.* FROM outbound_management_execution_jobs j WHERE j.binding_id=? AND j.epoch=? AND j.origin=? AND j.state='queued' AND j.expires_at>? AND (? IS NULL OR j.id=?) AND (j.mode='preview' OR ?=1) AND EXISTS(SELECT 1 FROM outbound_current_bindings b JOIN outbound_management_read_grants g ON g.binding_id=b.id JOIN central_site_grants s ON s.tenant_id=b.tenant_id AND s.subject=b.subject AND s.site_id=b.site_id WHERE b.id=j.binding_id AND b.origin=j.origin AND g.epoch=j.epoch AND g.active=1 AND g.expires_at>? AND g.last_ts>=? AND g.attempt=? AND s.read_granted=1 AND s.revoked_at IS NULL AND ${managementOriginProofSql(env,v.site)} AND (j.mode='preview' OR ${managementWriteGrantedSql(env,v.site)}) AND EXISTS(SELECT 1 FROM json_each(g.actions) WHERE value='connector.batch')) ORDER BY j.created_at LIMIT 1`
 ).bind(v.grant,v.epoch,v.site,t,v.wake_job??null,v.wake_job??null,managementExecutionWriteReady(env)?1:0,t,t-FRESH,attempt).first();
 if(!row||(row.mode==='apply'&&!managementExecutionWriteReady(env)))return null;
 const payload=await decryptPayload(resultKey,row);
 if(!record(payload)||!Array.isArray(payload.operations)||payload.operations.length<1||payload.operations.length>25||
  grantNames(row.domain,payload.operations).some(action=>!v.actions.includes(action)))return null;
 const normalized=normalizedJobOperations(row,payload);
 if(typeof payload.confirm!=='boolean'||(confirmationRequired(normalized,row.mode)&&!payload.confirm))return null;
 const actionNames=grantNames(row.domain,normalized);
 const currentGrant=await db.prepare(`SELECT 1 FROM outbound_current_bindings b JOIN outbound_management_read_grants g ON g.binding_id=b.id JOIN central_site_grants s ON s.tenant_id=b.tenant_id AND s.subject=b.subject AND s.site_id=b.site_id WHERE b.id=? AND b.origin=? AND g.epoch=? AND g.active=1 AND g.expires_at>? AND g.last_ts>=? AND s.read_granted=1 AND s.revoked_at IS NULL AND ${managementOriginProofSql(env,v.site)} AND (?='preview' OR ${managementWriteGrantedSql(env,v.site)}) AND EXISTS(SELECT 1 FROM json_each(g.actions) WHERE value='connector.batch') AND NOT EXISTS(SELECT 1 FROM json_each(?) requested_action WHERE NOT EXISTS(SELECT 1 FROM json_each(g.actions) approved_action WHERE approved_action.value=requested_action.value))`)
  .bind(row.binding_id,row.origin,row.epoch,now(),now()-FRESH,row.mode,JSON.stringify(actionNames)).first();
 if(!currentGrant)return null;
 const stamp=now(),leaseSeconds=directControlForDomain(row.domain)&&row.mode==='apply'?300:25;
 const deadline=Math.min(stamp+leaseSeconds,v.consent_exp??stamp+leaseSeconds,row.expires_at);
 if(deadline<=stamp||v.ts<stamp-30||(row.mode==='apply'&&!managementExecutionWriteReady(env)))return null;
 const claimed=await db.prepare(
  `UPDATE outbound_management_execution_jobs SET state='dispatched',lease=?,deadline=? WHERE id=? AND state='queued' AND expires_at>? AND EXISTS(SELECT 1 FROM outbound_current_bindings b JOIN outbound_management_read_grants g ON g.binding_id=b.id JOIN central_site_grants s ON s.tenant_id=b.tenant_id AND s.subject=b.subject AND s.site_id=b.site_id WHERE b.id=? AND b.origin=? AND g.epoch=? AND g.active=1 AND g.expires_at>? AND g.last_ts>=? AND g.attempt=? AND s.read_granted=1 AND s.revoked_at IS NULL AND ${managementOriginProofSql(env,v.site)} AND (outbound_management_execution_jobs.mode='preview' OR ${managementWriteGrantedSql(env,v.site)}) AND EXISTS(SELECT 1 FROM json_each(g.actions) WHERE value='connector.batch') AND NOT EXISTS(SELECT 1 FROM json_each(?) requested_action WHERE NOT EXISTS(SELECT 1 FROM json_each(g.actions) approved_action WHERE approved_action.value=requested_action.value))) RETURNING id`
 ).bind(lease,deadline,row.id,stamp,row.binding_id,row.origin,row.epoch,stamp,stamp-FRESH,attempt,JSON.stringify(actionNames)).first();
 if(claimed?.id!==row.id)return null;
 return {aud:v.aud,site:v.site,grant:v.grant,nonce:v.nonce,epoch:v.epoch,job:row.id,lease,exp:deadline,
  action:'connector.batch',mode:row.mode,confirm:payload.confirm,payload:{operations:normalized},...(directControlForDomain(row.domain)?{direct_control:row.domain}:{}),...(payload.rollback_of?{rollback_of:payload.rollback_of}:{})};
}
export async function submitManagementExecution(env,v){
 if(!managementExecutionReady(env)||!managementExecutionTargetAllowed(env,v.site)||!hex(v.job)||!hex(v.lease)||v.action!=='connector.batch'||!record(v.data))return false;
 const db=env.REGISTRY,t=now();
 const row=await db.prepare(
  `SELECT j.* FROM outbound_management_execution_jobs j WHERE j.id=? AND j.binding_id=? AND j.epoch=? AND j.origin=? AND j.state='dispatched' AND j.lease=? AND j.deadline>? AND j.expires_at>? AND EXISTS(SELECT 1 FROM outbound_current_bindings b JOIN outbound_management_read_grants g ON g.binding_id=b.id JOIN central_site_grants s ON s.tenant_id=b.tenant_id AND s.subject=b.subject AND s.site_id=b.site_id WHERE b.id=j.binding_id AND b.origin=j.origin AND g.epoch=j.epoch AND g.active=1 AND g.expires_at>? AND g.last_ts>=? AND s.read_granted=1 AND s.revoked_at IS NULL AND ${managementOriginProofSql(env,v.site)} AND (j.mode='preview' OR ${managementWriteGrantedSql(env,v.site)}) AND EXISTS(SELECT 1 FROM json_each(g.actions) WHERE value='connector.batch'))`
 ).bind(v.job,v.grant,v.epoch,v.site,v.lease,t,t,t,t-FRESH).first();
 if(!row)return false;
 const result=v.data,requestId='management-exec-'+row.id;
 const resultKey=await keys(env),stamp=now(),intent=await decryptPayload(resultKey,row);
 const rollbackOf=intent.rollback_of,directControl=directControlForDomain(row.domain);
 if(result.request_id!==requestId||result.action!==(rollbackOf?'connector.rollback':directControl?directControl.action:'connector.batch')||result.dry_run!==(row.mode==='preview')||
  typeof result.ok!=='boolean'||!record(result.data)||(!rollbackOf&&!directControl&&!Array.isArray(result.data.operations)))return false;
 let state='unknown',receipt={status:'unknown',executed:null},actionNames=[];
 if(rollbackOf){
  const action=intent.operations?.[0]?.action;
  if(!canRestore(row.domain,action)||!hex(rollbackOf)||row.mode!=='apply'||row.request_id!=='rollback-'+rollbackOf||
   intent.operations?.length!==1||intent.operations[0]?.action!==action)return false;
  actionNames=[action];
  if(result.ok===true&&result.data.stored_request_id==='management-exec-'+rollbackOf&&
   result.data.stored_with==='connector.batch'&&result.data.result?.restored===true){
   state='complete';receipt={status:'verified',executed:true,rollback_of:rollbackOf,rollback_request_id:null,actions:actionNames};
  }else receipt={status:'unknown',executed:null,rollback_of:rollbackOf,actions:actionNames};
 }else if(directControl){
  const normalized=validateManagementOperations(row.domain,intent.operations,row.mode);
  actionNames=grantNames(row.domain,normalized);
  if(result.ok===true&&row.mode==='preview'&&validDirectControlPreview(row.domain,normalized[0],result.data)){state='ready';receipt=null;}
  else if(result.ok===true&&row.mode==='apply'&&validDirectControlResult(row.domain,normalized[0],result.data,intent.direct_evidence)){
   state='complete';receipt={status:'verified',executed:true,rollback_request_id:null,actions:actionNames};
  }else receipt={status:'unknown',executed:null,reason:'Dedicated system control readback was not verified',actions:actionNames};
 }else if(result.ok===true&&row.mode==='preview'){
  const original=await decryptPayload(resultKey,row);
  if(!record(original)||!Array.isArray(original.operations)||!validateManagementPreviewResult(row.domain,original.operations,result.data))return false;
  actionNames=original.operations.map(x=>x.action);
  state='ready';receipt=null;
 }else if(result.ok===true&&row.mode==='apply'){
  const original=await decryptPayload(resultKey,row);
  if(!record(original)||!Array.isArray(original.operations)||original.operations.length!==result.data.operations.length)return false;
  actionNames=original.operations.map(x=>x.action);
  const operationsValid=original.operations.every((op,index)=>{
    const item=result.data.operations[index];
    return record(item)&&item.action===op.action&&typeof item.mutation==='boolean'&&
      typeof item.recovery_supported==='boolean'&&typeof item.readback_verified==='boolean';
  });
  if(!operationsValid)return false;
  const writes=result.data.operations.filter(x=>x.mutation===true);
  const verified=!writes.length||
    (result.data.rollback_request_id===requestId&&writes.every(x=>x.recovery_supported===true&&x.readback_verified===true));
  if(verified){state='complete';receipt={status:'verified',executed:true,rollback_request_id:result.data.rollback_request_id??null,actions:original.operations.map(x=>x.action)};}
  else receipt={status:'unknown',executed:null,reason:'Native readback or recovery verification was not returned',actions:original.operations.map(x=>x.action)};
 }
 if(actionNames.length){
  const currentGrant=await db.prepare(`SELECT 1 FROM outbound_current_bindings b JOIN outbound_management_read_grants g ON g.binding_id=b.id JOIN central_site_grants s ON s.tenant_id=b.tenant_id AND s.subject=b.subject AND s.site_id=b.site_id WHERE b.id=? AND b.origin=? AND g.epoch=? AND g.active=1 AND g.expires_at>? AND g.last_ts>=? AND s.read_granted=1 AND s.revoked_at IS NULL AND ${managementOriginProofSql(env,v.site)} AND (?='preview' OR ${managementWriteGrantedSql(env,v.site)}) AND EXISTS(SELECT 1 FROM json_each(g.actions) WHERE value='connector.batch') AND NOT EXISTS(SELECT 1 FROM json_each(?) requested_action WHERE NOT EXISTS(SELECT 1 FROM json_each(g.actions) approved_action WHERE approved_action.value=requested_action.value))`)
   .bind(row.binding_id,row.origin,row.epoch,stamp,stamp-FRESH,row.mode,JSON.stringify(actionNames)).first();
  if(!currentGrant)return false;
 }
 // Extend only applicable ordinary mutation-only previews, still capped by
 // the original job lifetime and grant. Sensitive/system/read results retain
 // the existing short data-retention window.
 const approvalWindow=state==='ready'&&!directControl&&result.data.operations.every(item=>item.mutation===true)&&
  intent.operations.every(op=>!isSensitiveManagementAction(op.action)&&!isSystemManagementAction(op.action))&&
  managementPreviewApplicable(row.domain,intent.operations,result.data)?PREVIEW_RESULT_TTL:RESULT_TTL;
 const cipher=await encrypt(resultKey,row,result),finished=now();
 // Encryption is asynchronous. Recheck origin proof and the exact current
 // grant atomically at settlement, not just before encryption.
 const update=await db.prepare(
  `UPDATE outbound_management_execution_jobs SET state=?,lease=NULL,deadline=NULL,payload_ciphertext=CASE WHEN ?='ready' THEN payload_ciphertext ELSE NULL END,result_ciphertext=?,receipt=?,expires_at=MIN(expires_at,?) WHERE id=? AND state='dispatched' AND lease=? AND deadline>? AND expires_at>? AND EXISTS(SELECT 1 FROM outbound_current_bindings b JOIN outbound_management_read_grants g ON g.binding_id=b.id JOIN central_site_grants s ON s.tenant_id=b.tenant_id AND s.subject=b.subject AND s.site_id=b.site_id WHERE b.id=? AND b.origin=? AND g.epoch=? AND g.active=1 AND g.expires_at>? AND g.last_ts>=? AND s.read_granted=1 AND s.revoked_at IS NULL AND ${managementOriginProofSql(env,v.site)} AND (?='preview' OR ${managementWriteGrantedSql(env,v.site)}) AND EXISTS(SELECT 1 FROM json_each(g.actions) WHERE value='connector.batch') AND NOT EXISTS(SELECT 1 FROM json_each(?) requested_action WHERE NOT EXISTS(SELECT 1 FROM json_each(g.actions) approved_action WHERE approved_action.value=requested_action.value))) RETURNING id`
 ).bind(state,state,cipher,receipt===null?null:JSON.stringify(receipt),stamp+approvalWindow,row.id,v.lease,finished,finished,row.binding_id,row.origin,row.epoch,finished,finished-FRESH,row.mode,JSON.stringify(grantNames(row.domain,intent.operations))).first();
 return update?.id===row.id;
}
