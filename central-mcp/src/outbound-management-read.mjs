import {wakeEnabled,WAKE_ORIGIN} from './outbound-wake.mjs';
import {managementEnvironment} from './management-environment.mjs';
// Shared opt-in management transport on the existing signed site binding,
// encryption key, rate limiter and native cron. Inventory and bounded writes
// retain separate permissions, feature flags and durable job contracts.
import {managementExecutionTargetAllowed,managementExplicitApprovalRequired} from '../staging-config.mjs';
import {AccessDenied,assertReadPrincipal} from './site-policy.mjs';
import {loadAuthorizedSitesByOrigin} from './registry.mjs';
import {outboundReady,loadOutboundKeys,limitedBody} from './outbound-read-http.mjs';
import {OUTBOUND_AUDIENCE} from './outbound-read-protocol.mjs';
import {MANAGEMENT_WRITE_ACTION,dispatchManagementWrite,submitManagementWrite} from './outbound-management-write.mjs';
import {dispatchManagementExecution,submitManagementExecution} from './outbound-management-execution.mjs';
import {managementDomainForAction} from './management-execution-policy.mjs';
import {managementOriginProofSql} from './management-site-consent.mjs';

export const MANAGEMENT_READ_SCOPE='sites:management-read';
export const MANAGEMENT_READ_ACTIONS=Object.freeze(['connector.actions','plugin.list','theme.list','connector.discover','filesystem.inspect','post.list','acf.field_groups','woocommerce.product.list']);
const DOMAIN='webactueel/wordpress-outbound-management-read/v1';
const prefix='/wordpress/outbound/management-read/';
const routes=new Map(['poll','announce','connect','result','revoke'].map(k=>[prefix+k,k]));
const enc=new TextEncoder(),dec=new TextDecoder('utf-8',{fatal:true});
const id=()=>Array.from(crypto.getRandomValues(new Uint8Array(16)),x=>x.toString(16).padStart(2,'0')).join('');
const hex=(v,n=32)=>typeof v==='string'&&v.length===n&&/^[a-f0-9]+$/.test(v);
const now=()=>Math.floor(Date.now()/1000);
const exact=(v,k)=>v!==null&&typeof v==='object'&&!Array.isArray(v)&&Object.keys(v).length===k.length&&k.every(x=>Object.hasOwn(v,x));
const action=a=>MANAGEMENT_READ_ACTIONS.includes(a);
const legacySupported=a=>action(a)||a===MANAGEMENT_WRITE_ACTION;
const supported=a=>name(a)&&(legacySupported(a)||a==='connector.batch'||managementDomainForAction(a)!==null||['recovery.issue','recovery.verify','recovery.restore'].includes(a));
const text=(s,n)=>typeof s==='string'&&enc.encode(s).byteLength<=n&&!/[\x00-\x1f\x7f]/.test(s);
const name=s=>text(s,160)&&/^[a-z0-9][a-z0-9._-]*$/.test(s);
const bool=v=>typeof v==='boolean';
const b64=buf=>{const a=new Uint8Array(buf);let s='';for(let i=0;i<a.length;i+=8192)s+=String.fromCharCode(...a.subarray(i,i+8192));return btoa(s);};
const unb64=s=>Uint8Array.from(atob(s),c=>c.charCodeAt(0));
const url64=buf=>b64(buf).replace(/\+/g,'-').replace(/\//g,'_').replace(/=+$/,'');
const frame=(kind,body)=>enc.encode(DOMAIN+'\n'+kind+'\n'+body);
const aad=(binding,epoch,a,job)=>enc.encode(JSON.stringify([DOMAIN,binding,epoch,a,job]));
const deny=()=>new AccessDenied('Management inventory unavailable');
const headers={'cache-control':'no-store','x-content-type-options':'nosniff'};
const empty=status=>new Response(null,{status,headers});
const MAX_RESULT=262144;
const FRESH=1800;
const TTL=2592000;
const currentGrant='g.binding_id=j.binding_id AND g.epoch=j.epoch AND g.active=1 AND g.expires_at>?'
 +' AND g.last_ts>=? AND EXISTS(SELECT 1 FROM json_each(g.actions) WHERE value=j.action)';
const currentJob='EXISTS(SELECT 1 FROM outbound_current_bindings b JOIN outbound_management_read_grants g ON g.binding_id=b.id'
 +' WHERE b.id=j.binding_id AND '+currentGrant+')';

export function managementReadReady(env){
 return outboundReady(env)&&managementEnvironment(env)!==null&&env.OUTBOUND_MANAGEMENT_READ_ENABLED==='1';
}
export const isManagementReadRoute=request=>routes.has(new URL(request.url).pathname);

function validActions(list){
 return Array.isArray(list)&&list.length>0&&list.length<=2048&&
  new Set(list).size===list.length&&list.every(supported);
}
export function validManagementReadResult(a,data){
 if(!action(a)||!exact(data,['items'])||!Array.isArray(data.items)||data.items.length>600)return false;
 const list=data.items;
 if(enc.encode(JSON.stringify(data)).byteLength>MAX_RESULT)return false;
 if(a==='connector.actions'){
  return new Set(list.map(x=>x?.name)).size===list.length&&list.every(x=>
   exact(x,['name','mutation','privileged','sensitive','system_update','capability','transport_supported','approved'])&&
   name(x.name)&&['mutation','privileged','sensitive','system_update','transport_supported','approved'].every(k=>bool(x[k]))&&
   (x.capability===null||name(x.capability))&&(!x.transport_supported||supported(x.name))&&
   (!legacySupported(x.name)||x.transport_supported)&&(!x.approved||x.transport_supported));
 }
 if(a==='connector.discover'){
  const builders=['gutenberg','elementor','elementor_pro','acf','woocommerce'];
  return list.length===builders.length&&new Set(list.map(x=>x?.name)).size===builders.length&&list.every(x=>
   exact(x,['name','available','version'])&&builders.includes(x.name)&&bool(x.available)&&(x.version===null||text(x.version,100)));
 }
 if(a==='filesystem.inspect'){
  const x=list[0];
  return list.length===1&&exact(x,['write_gate','text_max_bytes','edit_themes','edit_plugins','file_mod_allowed','disallow_file_edit'])&&
   ['write_gate','edit_themes','edit_plugins','disallow_file_edit'].every(k=>bool(x[k]))&&
   (x.file_mod_allowed===null||bool(x.file_mod_allowed))&&Number.isSafeInteger(x.text_max_bytes)&&x.text_max_bytes>0&&x.text_max_bytes<=1048576;
 }
 if(a==='post.list'||a==='woocommerce.product.list'){
  return list.length<=50&&new Set(list.map(x=>x?.id)).size===list.length&&list.every(x=>
   exact(x,['id','type','title','slug'])&&Number.isSafeInteger(x.id)&&x.id>0&&
   (a==='post.list'?['post','page'].includes(x.type):text(x.type,80)&&/^[a-z0-9_-]+$/.test(x.type))&&text(x.title,512)&&text(x.slug,240));
 }
 if(a==='acf.field_groups'){
  return list.length<=300&&new Set(list.map(x=>x?.key)).size===list.length&&list.every(x=>
   exact(x,['key','title','field_count'])&&text(x.key,100)&&/^group_[A-Za-z0-9_-]+$/.test(x.key)&&text(x.title,240)&&
   Number.isSafeInteger(x.field_count)&&x.field_count>=0&&x.field_count<=10000);
 }
 return list.length<=300&&new Set(list.map(x=>x?.id)).size===list.length&&list.every(x=>
  exact(x,['id','name','version','active','update_available','available_version'])&&text(x.id,240)&&x.id.length>0&&
  !x.id.startsWith('/')&&!x.id.includes('\\')&&!x.id.split('/').includes('..')&&
  text(x.name,240)&&text(x.version,100)&&bool(x.active)&&(x.update_available===null||bool(x.update_available))&&
  (x.available_version===null||text(x.available_version,100)));
}
async function selected(env,actor,origin,a){
 if(!managementReadReady(env)||!action(a))throw deny();
 assertReadPrincipal(actor);
 if(actor.tenantId!==managementEnvironment(env).tenant)throw deny();
 const {sites}=await loadAuthorizedSitesByOrigin(env.REGISTRY,actor,origin);
 if(sites.length!==1||sites[0].site_url!==origin)throw deny();
 const site=sites[0].site_id,t=now();
 const row=await env.REGISTRY.prepare(
  'SELECT b.id,g.epoch,g.expires_at FROM outbound_current_bindings b JOIN outbound_management_read_grants g ON g.binding_id=b.id WHERE b.tenant_id=? AND b.subject=? AND b.site_id=? AND b.origin=? AND g.active=1 AND g.expires_at>? AND g.last_ts>=? AND EXISTS(SELECT 1 FROM json_each(g.actions) WHERE value=?)'
 ).bind(actor.tenantId,actor.subject,site,origin,t,t-FRESH,a).first();
 if(!row||!hex(row.id)||!hex(row.epoch,64))throw deny();
 return {site,binding:row.id,epoch:row.epoch,expires:row.expires_at};
}
export async function managementReadScopeChallenge(env,actor,origin,a){
 await selected(env,actor,origin,a);
 if(actor.scopes.includes(MANAGEMENT_READ_SCOPE))throw deny();
 return {isError:true,content:[{type:'text',text:'Separate OAuth consent is required for approved WordPress management inventory. No job was created.'}],
  _meta:{'mcp/www_authenticate':['Bearer resource_metadata="'+new URL('/.well-known/oauth-protected-resource/mcp',managementEnvironment(env).resource).href+'", error="insufficient_scope", scope="sites:read '+MANAGEMENT_READ_SCOPE+'"']}};
}
export async function managementReadTool(env,actor,origin,a,job){
 assertReadPrincipal(actor);
 if(!actor.scopes.includes(MANAGEMENT_READ_SCOPE))throw deny();
 const s=await selected(env,actor,origin,a),db=env.REGISTRY,t=now();
 if(job===undefined){
  const next=id();
  const out=await db.batch([
   db.prepare('DELETE FROM outbound_management_read_jobs WHERE id IN (SELECT id FROM outbound_management_read_jobs WHERE expires_at<=? ORDER BY expires_at LIMIT 100)').bind(t),
   db.prepare('DELETE FROM outbound_management_read_jobs WHERE binding_id=? AND expires_at<=?').bind(s.binding,t),
   db.prepare("INSERT INTO outbound_management_read_jobs(id,binding_id,epoch,action,expires_at,state) SELECT ?,b.id,g.epoch,?,MIN(g.expires_at,?),'queued' FROM outbound_current_bindings b JOIN outbound_management_read_grants g ON g.binding_id=b.id WHERE b.id=? AND b.tenant_id=? AND b.subject=? AND b.site_id=? AND b.origin=? AND g.epoch=? AND g.active=1 AND g.expires_at>? AND g.last_ts>=? AND EXISTS(SELECT 1 FROM json_each(g.actions) WHERE value=?) ON CONFLICT(binding_id) DO NOTHING RETURNING id")
    .bind(next,a,t+1800,s.binding,actor.tenantId,actor.subject,s.site,origin,s.epoch,t,t-FRESH,a)
  ]);
  if(out[2]?.results?.[0]?.id!==next)throw deny();
  return {site_id:s.site,action:a,job_id:next,status:'queued',executed:false,expires_in_seconds:Math.min(1800,s.expires-t)};
 }
 if(!hex(job))throw deny();
 const {resultKey}=await loadOutboundKeys(env);
 const stamp=now();
 const row=await db.prepare("DELETE FROM outbound_management_read_jobs AS j WHERE id=? AND binding_id=? AND epoch=? AND action=? AND state='ready' AND expires_at>? AND "+currentJob+" RETURNING ciphertext")
  .bind(job,s.binding,s.epoch,a,stamp,stamp,stamp-FRESH).first();
 if(!row)return {site_id:s.site,action:a,job_id:job,status:'pending_or_unavailable',executed:false};
 const [iv,cipher]=row.ciphertext.split('.');
 const plain=await crypto.subtle.decrypt({name:'AES-GCM',iv:unb64(iv),additionalData:aad(s.binding,s.epoch,a,job)},resultKey,unb64(cipher));
 const result=JSON.parse(dec.decode(plain)),after=await selected(env,actor,origin,a);
 if(after.binding!==s.binding||after.epoch!==s.epoch||!validManagementReadResult(a,result))throw deny();
 return {site_id:s.site,action:a,job_id:job,status:'complete',executed:true,result};
}
export async function handleManagementReadHttp(request,env){
 const u=new URL(request.url),kind=routes.get(u.pathname);
 if(!managementReadReady(env)||!kind||request.method!=='POST'||u.origin!==OUTBOUND_AUDIENCE||u.search||u.hash)return empty(404);
 const binding=request.headers.get('x-wp-read-binding')??'',sig=request.headers.get('x-wp-read-signature')??'';
 if(!hex(binding)||!/^[A-Za-z0-9_-]{86}$/.test(sig)||request.headers.has('authorization')||request.headers.has('cookie')||
  request.headers.get('content-type')!=='application/json')return empty(403);
 try{
  if((await env.OUTBOUND_READ_LIMIT.limit({key:'wordpress-outbound-read'}))?.success!==true)return empty(429);
  const body=await limitedBody(request,kind==='result'?MAX_RESULT+2048:(['poll','announce','connect'].includes(kind)?32768:2048)),v=JSON.parse(body),t=now(),db=env.REGISTRY;
  const wake=kind==='poll'&&Object.hasOwn(v,'wake_job');
  if(wake&&(!wakeEnabled(env)||v.site!==WAKE_ORIGIN||!hex(v.wake_job)))return empty(403);
  const hasWriteFlag=['poll','announce','connect'].includes(kind)&&Object.hasOwn(v,'has_write_actions');
  const keys=['aud','site','grant','nonce','ts','epoch',...(wake?['wake_job']:[]),...(['poll','announce','connect'].includes(kind)?['consent_exp','actions',...(hasWriteFlag?['has_write_actions']:[])]:kind==='result'?['job','lease','action','data']:[])];
  if(!exact(v,keys)||v.aud!==OUTBOUND_AUDIENCE||v.grant!==binding||!hex(v.epoch,64)||!hex(v.nonce)||
   !Number.isSafeInteger(v.ts)||v.ts<t-30||v.ts>t+5)return empty(403);
  const b=await db.prepare('SELECT public_key FROM outbound_current_bindings WHERE id=? AND origin=? AND tenant_id=?').bind(binding,v.site,managementEnvironment(env).tenant).first();
  if(!b||b.public_key===env.OUTBOUND_FIRST_SERVER_PUBLIC_KEY)return empty(403);
  const pub=await crypto.subtle.importKey('jwk',{kty:'OKP',crv:'Ed25519',x:b.public_key},'Ed25519',false,['verify']);
  const signature=unb64(sig.replace(/-/g,'+').replace(/_/g,'/')+'==');
  if(url64(signature)!==sig||!await crypto.subtle.verify('Ed25519',pub,signature,frame(kind,body)))return empty(403);
  const at=now();
  if(v.ts<at-30||v.ts>at+5)return empty(403);
  if(kind==='revoke'){
   const out=await db.batch([
    db.prepare("INSERT INTO outbound_management_read_grants(binding_id,epoch,expires_at,active,actions,last_ts,attempt) SELECT id,?,?,0,'[]',?,? FROM outbound_current_bindings WHERE id=? AND origin=? AND tenant_id=? ON CONFLICT(binding_id,epoch) DO UPDATE SET active=0,last_ts=MAX(last_ts,excluded.last_ts) RETURNING epoch")
     .bind(v.epoch,at,v.ts,id(),binding,v.site,managementEnvironment(env).tenant),
    db.prepare(`UPDATE central_site_grants SET write_granted=0${managementExplicitApprovalRequired(env,v.site)?",manual_write_binding_epoch=NULL":""} WHERE site_id=(SELECT b.site_id FROM outbound_current_bindings b WHERE b.id=? AND b.origin=? AND b.tenant_id=?) AND tenant_id=? AND subject=(SELECT b.subject FROM outbound_current_bindings b WHERE b.id=? AND b.origin=? AND b.tenant_id=?) AND revoked_at IS NULL AND write_granted=1 RETURNING site_id`)
     .bind(binding,v.site,managementEnvironment(env).tenant,managementEnvironment(env).tenant,binding,v.site,managementEnvironment(env).tenant)
   ]);
   return empty(out[0]?.results?.[0]?.epoch===v.epoch?204:403);
  }
  if(kind==='poll'||kind==='announce'||kind==='connect'){
   if(!validActions(v.actions)||(hasWriteFlag&&typeof v.has_write_actions!=='boolean')||!Number.isSafeInteger(v.consent_exp)||v.consent_exp<=at||v.consent_exp>at+TTL+5)return empty(403);
   const {jobKey,resultKey}=await loadOutboundKeys(env,true);
   const stamp=now(),attempt=id(),lease=id(),deadline=Math.min(stamp+25,v.consent_exp);
   if(deadline<=stamp||v.ts<stamp-30)return empty(403);
   const connect=kind==='connect';
   // A signed inventory announcement describes the local action grant; it is
   // never a central write approval. Only the explicitly approved owner-v1
   // connect form may promote a current grant; the legacy browser confirmation
   // is independent. A poll can retain or remove a permission, never create it.
   const localWrite=hasWriteFlag?v.has_write_actions:v.actions.includes('site.identity.update');
   const manual=managementExplicitApprovalRequired(env,v.site);
   const explicitConnect=connect&&!manual&&env.OUTBOUND_MANAGEMENT_PROFILE==='owner-v1'&&
    managementExecutionTargetAllowed(env,v.site)&&
    env.OUTBOUND_MANAGEMENT_WRITE_ENABLED==='1'&&env.OUTBOUND_MANAGEMENT_EXECUTION_ENABLED==='1'&&
    env.OUTBOUND_MANAGEMENT_EXECUTION_WRITE_ENABLED==='1'&&localWrite&&
    v.actions.includes('connector.batch')&&v.actions.includes('site.identity.update');
   if(connect&&(!explicitConnect||!await db.prepare(`SELECT b.id FROM outbound_current_bindings b WHERE b.id=? AND b.origin=? AND b.tenant_id=? AND ${managementOriginProofSql(env,v.site)}`)
    .bind(binding,v.site,managementEnvironment(env).tenant).first()))return empty(403);
   const rowScope='site_id=(SELECT b.site_id FROM outbound_current_bindings b WHERE b.id=? AND b.origin=? AND b.tenant_id=?) AND tenant_id=? AND subject=(SELECT b.subject FROM outbound_current_bindings b WHERE b.id=? AND b.origin=? AND b.tenant_id=?) AND read_granted=1 AND revoked_at IS NULL';
   const bindingScope=[binding,v.site,managementEnvironment(env).tenant,managementEnvironment(env).tenant,binding,v.site,managementEnvironment(env).tenant];
   // Recheck the independent pin inside the promotion SQL; a concurrent
   // retirement cannot leave a new epoch inheriting stale central permission.
   const promotionProof=connect?` AND EXISTS(SELECT 1 FROM outbound_current_bindings b WHERE b.id=? AND b.origin=? AND b.tenant_id=? AND ${managementOriginProofSql(env,v.site)})`:'';
   const out=await db.batch([
    db.prepare('UPDATE outbound_management_read_grants SET active=0 WHERE binding_id=? AND active=1 AND expires_at<=?').bind(binding,stamp),
    // A new epoch (including a renewed binding) never inherits an old write
    // bit. Guard this reset against replay, competing epochs and retired rows.
    db.prepare(`UPDATE central_site_grants SET write_granted=0${manual?',manual_write_binding_epoch=NULL':''} WHERE ${rowScope} AND NOT EXISTS(SELECT 1 FROM outbound_management_read_grants WHERE binding_id=? AND (epoch=? OR active=1))`)
     .bind(...bindingScope,binding,v.epoch),
    db.prepare("INSERT INTO outbound_management_read_grants(binding_id,epoch,expires_at,active,actions,last_ts,attempt) SELECT id,?,?,1,?,?,? FROM outbound_current_bindings WHERE id=? AND origin=? AND tenant_id=? AND NOT EXISTS(SELECT 1 FROM outbound_management_read_grants g WHERE g.binding_id=? AND g.active=1 AND g.epoch<>?) ON CONFLICT(binding_id,epoch) DO UPDATE SET actions=excluded.actions,last_ts=excluded.last_ts,attempt=excluded.attempt WHERE active=1 AND expires_at=excluded.expires_at AND excluded.last_ts>last_ts RETURNING epoch")
     .bind(v.epoch,v.consent_exp,JSON.stringify(v.actions),v.ts,attempt,binding,v.site,managementEnvironment(env).tenant,binding,v.epoch),
    db.prepare('DELETE FROM outbound_management_read_jobs AS j WHERE binding_id=? AND (expires_at<=? OR (epoch=? AND EXISTS(SELECT 1 FROM outbound_management_read_grants g WHERE g.binding_id=j.binding_id AND g.epoch=j.epoch AND g.attempt=? AND NOT EXISTS(SELECT 1 FROM json_each(g.actions) WHERE value=j.action))))')
     .bind(binding,stamp,v.epoch,attempt),
    db.prepare(`UPDATE central_site_grants SET write_granted=CASE WHEN ?=1 THEN 1 WHEN ?=0 THEN 0 ELSE write_granted END${manual?',manual_write_binding_epoch=CASE WHEN ?=0 THEN NULL ELSE manual_write_binding_epoch END':''} WHERE ${rowScope}${promotionProof} AND EXISTS(SELECT 1 FROM outbound_management_read_grants g WHERE g.binding_id=? AND g.epoch=? AND g.active=1 AND g.expires_at>? AND g.last_ts>=? AND g.attempt=?) RETURNING write_granted`)
     .bind(explicitConnect?1:0,localWrite?1:0,...(manual?[localWrite?1:0]:[]),...bindingScope,...(connect?[binding,v.site,managementEnvironment(env).tenant]:[]),binding,v.epoch,stamp,stamp-FRESH,attempt),
    ...(kind==='poll'?[db.prepare("UPDATE outbound_management_read_jobs AS j SET state='leased',lease=?,lease_until=MIN(expires_at,?) WHERE binding_id=? AND epoch=? AND expires_at>? AND (state='queued' OR (state='leased' AND lease_until<=?)) AND (? IS NULL OR id=?) AND "+currentJob+" AND EXISTS(SELECT 1 FROM outbound_management_read_grants g WHERE g.binding_id=j.binding_id AND g.epoch=j.epoch AND g.attempt=?) RETURNING id,action,lease_until")
     .bind(lease,deadline,binding,v.epoch,stamp,stamp,v.wake_job??null,v.wake_job??null,stamp,stamp-FRESH,attempt)]:[])
   ]);
   if(out[2]?.results?.[0]?.epoch!==v.epoch)return empty(403);
   if(connect){
    if(out[4]?.results?.[0]?.write_granted!==1)return empty(403);
    return new Response(null,{status:204,headers:{...headers,'x-wp-grant':binding+'.'+v.epoch}});
   }
   if(kind==='announce')return empty(204);
   const j=out[5]?.results?.[0];
   let envelope;
   if(j){
    const after=now();
    if(j.lease_until<=after||!await db.prepare('SELECT 1 FROM outbound_management_read_jobs j WHERE id=? AND lease=? AND '+currentJob).bind(j.id,lease,after,after-FRESH).first())return empty(403);
    envelope={aud:v.aud,site:v.site,grant:binding,nonce:v.nonce,epoch:v.epoch,job:j.id,lease,exp:j.lease_until,action:j.action};
   }else{
    envelope=await dispatchManagementWrite(env,v,attempt,lease,resultKey);
    if(!envelope)envelope=await dispatchManagementExecution(env,v,attempt,lease,resultKey);
    if(!envelope)return empty(204);
   }
   const payload=JSON.stringify(envelope);
   return new Response(payload,{status:200,headers:{...headers,'content-type':'application/json','x-wp-read-signature':url64(await crypto.subtle.sign('Ed25519',jobKey,frame('job',payload)))}});
  }
  if(v.action===MANAGEMENT_WRITE_ACTION)return empty(await submitManagementWrite(env,v)?204:403);
  if(v.action==='connector.batch')return empty(await submitManagementExecution(env,v)?204:403);
  if(!hex(v.job)||!hex(v.lease)||!validManagementReadResult(v.action,v.data))return empty(403);
  const {resultKey}=await loadOutboundKeys(env),iv=crypto.getRandomValues(new Uint8Array(12));
  const cipher=await crypto.subtle.encrypt({name:'AES-GCM',iv,additionalData:aad(binding,v.epoch,v.action,v.job)},resultKey,enc.encode(JSON.stringify(v.data)));
  const stamp=now(),row=await db.prepare("UPDATE outbound_management_read_jobs AS j SET state='ready',lease=NULL,lease_until=NULL,ciphertext=?,expires_at=MIN(expires_at,?) WHERE id=? AND binding_id=? AND epoch=? AND action=? AND state='leased' AND lease=? AND lease_until>? AND expires_at>? AND "+currentJob+" RETURNING id")
   .bind(b64(iv)+'.'+b64(cipher),stamp+300,v.job,binding,v.epoch,v.action,v.lease,stamp,stamp,stamp,stamp-FRESH).first();
  return empty(row?.id===v.job?204:403);
 }catch{return empty(403);}
}
