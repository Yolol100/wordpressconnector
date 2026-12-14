import {STAGING} from '../staging-config.mjs';
import {AccessDenied,assertReadPrincipal,canonicalSiteOrigin} from './site-policy.mjs';
import {loadAuthorizedSitesByOrigin} from './registry.mjs';
import {outboundReady,loadOutboundKeys,limitedBody} from './outbound-read-http.mjs';
import {OUTBOUND_AUDIENCE} from './outbound-read-protocol.mjs';
import {FILE_CANARY_SCOPE,FILE_CANARY_ACTION,FILE_CANARY_DOMAIN,FILE_CANARY_ORIGINAL,FILE_CANARY_CHANGED,canaryHex,canaryPath} from './outbound-file-canary-policy.mjs';

const enc=new TextEncoder();
const id=()=>Array.from(crypto.getRandomValues(new Uint8Array(16)),v=>v.toString(16).padStart(2,'0')).join('');
const time=()=>Math.floor(Date.now()/1000);
const exact=(v,keys)=>v!==null&&typeof v==='object'&&!Array.isArray(v)&&Object.keys(v).length===keys.length&&keys.every(k=>Object.hasOwn(v,k));
const successorDomain='webactueel/wordpress-outbound-file-canary/v2';
const frame=(kind,body,successor=false)=>enc.encode((successor?successorDomain:FILE_CANARY_DOMAIN)+'\n'+kind+'\n'+body);
const sigEncode=v=>btoa(String.fromCharCode(...new Uint8Array(v))).replace(/\+/g,'-').replace(/\//g,'_').replace(/=+$/,'');
const hash=async value=>Array.from(new Uint8Array(await crypto.subtle.digest('SHA-256',enc.encode(value))),v=>v.toString(16).padStart(2,'0')).join('');
const headers={'cache-control':'no-store','x-content-type-options':'nosniff'};
const empty=status=>new Response(null,{status,headers});
const unavailable=()=>new AccessDenied('File canary unavailable');
const prefix='/wordpress/outbound/file-canary/';
const methods=new Map([[prefix+'poll','poll'],[prefix+'result','result'],[prefix+'v2/poll','poll'],[prefix+'v2/result','result']]);
const successorReady=env=>fileCanaryReady(env)&&env.OUTBOUND_FILE_CANARY_SUCCESSOR_ENABLED==='1';
const current=table=>'EXISTS(SELECT 1 FROM outbound_current_bindings b WHERE b.id='+table+'.binding_id AND b.origin=? AND b.tenant_id=?)';
export const isFileCanaryRoute=request=>methods.has(new URL(request.url).pathname);

function fileCanaryOrigins(env){
  const raw=env.OUTBOUND_FILE_CANARY_ORIGIN;
  if(typeof raw!=='string'||raw.length>2540)return null;
  const values=raw.split(',');
  if(!values.length||values.length>10||values.some(value=>!value||value!==value.trim()))return null;
  try{
    const origins=values.map(canonicalSiteOrigin);
    return origins.every((origin,index)=>origin===values[index])&&new Set(origins).size===origins.length?origins:null;
  }catch{return null;}
}
const fileCanaryOriginAllowed=(env,origin)=>fileCanaryOrigins(env)?.includes(origin)??false;

export function fileCanaryReady(env){
  return outboundReady(env)&&env.DEPLOYMENT_MODE==='staging'&&env.OUTBOUND_FILE_CANARY_ENABLED==='1'&&null!==fileCanaryOrigins(env);
}

// The operator pins exact staging origins, never wildcards. Each site still
// needs its own existing binding and signed local administrator consent.
async function resolveFileCanaryTarget(env,actor,siteUrl){
  if(!fileCanaryReady(env))throw unavailable();
  assertReadPrincipal(actor);
  if(actor.tenantId!==STAGING.tenant||!fileCanaryOriginAllowed(env,siteUrl))throw unavailable();
  const {sites}=await loadAuthorizedSitesByOrigin(env.REGISTRY,actor,siteUrl);
  if(sites.length!==1)throw unavailable();
  const db=env.REGISTRY,site=sites[0].site_id;
  const binding=await db.prepare('SELECT id FROM outbound_current_bindings WHERE tenant_id=? AND subject=? AND site_id=? AND origin=?')
    .bind(actor.tenantId,actor.subject,site,siteUrl).first();
  if(!binding)throw unavailable();
  return {db,site,binding};
}

// A missing capability scope is an OAuth negotiation, not a grant.
// Never challenge an unknown, revoked, cross-tenant or non-pinned target.
export async function fileCanaryScopeChallenge(env,actor,siteUrl){
  assertReadPrincipal(actor);
  if(actor.scopes.includes(FILE_CANARY_SCOPE))throw unavailable();
  await resolveFileCanaryTarget(env,actor,siteUrl);
  const metadata=new URL('/.well-known/oauth-protected-resource/mcp',STAGING.resource).href;
  return {
    isError:true,
    content:[{type:'text',text:'Additional OAuth consent is required for the one-time staging TXT-file test. No job was created or executed.'}],
    _meta:{'mcp/www_authenticate':[
      'Bearer resource_metadata="'+metadata+'", error="insufficient_scope", error_description="Consent is required for the staging file canary", scope="sites:read '+FILE_CANARY_SCOPE+'"'
    ]}
  };
}

export async function fileCanaryTool(env,actor,siteUrl,jobId,retryOf){
  assertReadPrincipal(actor);
  if(!actor.scopes.includes(FILE_CANARY_SCOPE))throw unavailable();
  const {db,site,binding}=await resolveFileCanaryTarget(env,actor,siteUrl);
  const t=time();
  if(retryOf!==undefined){
    if(jobId!==undefined||!successorReady(env)||!canaryHex(retryOf))throw unavailable();
    const job=id();
    const row=await db.prepare(`INSERT INTO outbound_file_canary_successors(id,binding_id,origin,predecessor_id,created_at,expires_at,state)
      SELECT ?,p.binding_id,p.origin,p.id,?,?,'queued' FROM outbound_file_canary_jobs p
      JOIN outbound_current_bindings b ON b.id=p.binding_id
      WHERE p.id=? AND p.state='queued' AND p.expires_at<=? AND p.consent_id IS NULL
      AND p.path IS NULL AND p.dispatched_at IS NULL AND p.deadline IS NULL AND p.result IS NULL
      AND b.id=? AND b.origin=? AND b.tenant_id=? AND b.subject=? AND b.site_id=?
      ON CONFLICT DO NOTHING RETURNING id`).bind(job,t,t+1800,retryOf,t,binding.id,siteUrl,actor.tenantId,actor.subject,site).first();
    if(row?.id!==job)throw unavailable();
    return {site_id:site,job_id:job,predecessor_id:retryOf,status:'awaiting_fresh_job_bound_owner_consent',executed:false,expires_in_seconds:1800};
  }
  if(jobId===undefined){
    const job=id();
    const row=await db.prepare(`INSERT INTO outbound_file_canary_jobs(id,binding_id,origin,created_at,expires_at,state)
      SELECT ?,id,origin,?,?,'queued' FROM outbound_current_bindings WHERE id=? AND origin=? AND tenant_id=? AND subject=? AND site_id=?
      ON CONFLICT DO NOTHING RETURNING id`).bind(job,t,t+1800,binding.id,siteUrl,actor.tenantId,actor.subject,site).first();
    if(row?.id!==job)throw unavailable();
    return {site_id:site,job_id:job,status:'awaiting_local_owner_consent',executed:false,expires_in_seconds:1800};
  }
  if(!canaryHex(jobId))throw unavailable();
  let row=await db.prepare(`SELECT j.state,j.expires_at,j.deadline,j.path,j.result FROM outbound_file_canary_jobs j
    JOIN outbound_current_bindings b ON b.id=j.binding_id WHERE j.id=? AND b.id=? AND b.origin=? AND b.tenant_id=? AND b.subject=? AND b.site_id=?`)
    .bind(jobId,binding.id,siteUrl,actor.tenantId,actor.subject,site).first();
  if(!row){
    // Even when new successor dispatch is disabled, retain readback of a
    // previously accepted or uncertain operation. Old schemas fail closed.
    try{
      row=await db.prepare(`SELECT j.state,j.expires_at,j.deadline,j.path,j.result,j.predecessor_id FROM outbound_file_canary_successors j
        JOIN outbound_current_bindings b ON b.id=j.binding_id WHERE j.id=? AND b.id=? AND b.origin=? AND b.tenant_id=? AND b.subject=? AND b.site_id=?`)
        .bind(jobId,binding.id,siteUrl,actor.tenantId,actor.subject,site).first();
    }catch{throw unavailable();}
  }
  if(!row)throw unavailable();
  const status=row.state==='queued'?(row.expires_at<=t?'expired_not_dispatched':row.predecessor_id?'awaiting_fresh_job_bound_owner_consent':'awaiting_local_owner_consent'):
    row.state==='dispatched'?(row.deadline<=t?'unknown':'dispatched'):row.state;
  return {site_id:site,job_id:jobId,status,executed:status==='complete'?true:(status==='unknown'||status==='dispatched'?null:false),
    ...(row.predecessor_id?{predecessor_id:row.predecessor_id}:{}),...(row.path?{path:row.path}:{}),...(row.result?{result:JSON.parse(row.result)}:{})};
}

export async function handleFileCanaryHttp(request,env){
  const u=new URL(request.url),kind=methods.get(u.pathname),successor=u.pathname.startsWith(prefix+'v2/');
  const table=successor?'outbound_file_canary_successors':'outbound_file_canary_jobs';
  if(!fileCanaryReady(env)||(successor&&kind==='poll'&&!successorReady(env))||u.origin!==OUTBOUND_AUDIENCE||u.search||u.hash||!kind||request.method!=='POST')return empty(404);
  const binding=request.headers.get('x-wp-read-binding')??'',sig=request.headers.get('x-wp-read-signature')??'';
  if(!canaryHex(binding)||sig.length!==86||!/^[A-Za-z0-9_-]+$/.test(sig)||
    request.headers.has('authorization')||request.headers.has('cookie')||request.headers.get('content-type')!=='application/json')return empty(403);
  try{
    if((await env.OUTBOUND_READ_LIMIT.limit({key:'wordpress-outbound-read'}))?.success!==true)return empty(429);
    const body=await limitedBody(request,2048),v=JSON.parse(body),t=time(),db=env.REGISTRY;
    const fields=['aud','site','grant','nonce','ts','consent','path'];
    if(!exact(v,[...fields,...(kind==='poll'?(successor?['consent_exp','job','approved_at']:['consent_exp']):['job','result'])])||
      v.aud!==OUTBOUND_AUDIENCE||!fileCanaryOriginAllowed(env,v.site)||v.grant!==binding||
      !canaryHex(v.nonce)||!canaryPath(v.path,v.consent)||!Number.isSafeInteger(v.ts)||v.ts<t-30||v.ts>t+5)return empty(403);
    const site=await db.prepare('SELECT public_key FROM outbound_current_bindings WHERE id=? AND origin=? AND tenant_id=?').bind(binding,v.site,STAGING.tenant).first();
    if(!site||site.public_key===env.OUTBOUND_FIRST_SERVER_PUBLIC_KEY)return empty(403);
    const publicKey=await crypto.subtle.importKey('jwk',{kty:'OKP',crv:'Ed25519',x:site.public_key},'Ed25519',false,['verify']);
    const signature=Uint8Array.from(atob(sig.replace(/-/g,'+').replace(/_/g,'/')+'=='),c=>c.charCodeAt(0));
    if(sigEncode(signature)!==sig||!await crypto.subtle.verify('Ed25519',publicKey,signature,frame(kind,body,successor)))return empty(403);
    if(kind==='poll'){
      if(!Number.isSafeInteger(v.consent_exp)||v.consent_exp<=t||v.consent_exp>t+1800)return empty(403);
      if(successor&&(!canaryHex(v.job)||!Number.isSafeInteger(v.approved_at)||v.approved_at>t||v.approved_at>v.ts||v.consent_exp!==v.approved_at+1800))return empty(403);
      // Import the existing pinned signer before consuming the only dispatch.
      const {jobKey}=await loadOutboundKeys(env,true);
      const dispatchTime=time(),deadline=Math.min(dispatchTime+25,v.consent_exp);
      if(deadline<=dispatchTime||v.ts<dispatchTime-30)return empty(403);
      const row=successor?
        await db.prepare(`UPDATE outbound_file_canary_successors SET state='dispatched',consent_id=?,path=?,approved_at=?,dispatched_at=?,deadline=MIN(expires_at,?)
          WHERE id=? AND binding_id=? AND state='queued' AND expires_at>? AND created_at<=? AND ${current(table)} RETURNING id,deadline`)
          .bind(v.consent,v.path,v.approved_at,dispatchTime,deadline,v.job,binding,dispatchTime,v.approved_at,v.site,STAGING.tenant).first():
        await db.prepare(`UPDATE outbound_file_canary_jobs SET state='dispatched',consent_id=?,path=?,dispatched_at=?,deadline=MIN(expires_at,?)
          WHERE binding_id=? AND state='queued' AND expires_at>? AND created_at<=? AND ${current(table)} RETURNING id,deadline`)
          .bind(v.consent,v.path,dispatchTime,deadline,binding,dispatchTime,v.ts,v.site,STAGING.tenant).first();
      if(!row)return empty(204);
      // Never renew or re-dispatch a write lease. Lost response = unknown.
      const job=JSON.stringify({aud:v.aud,site:v.site,grant:binding,nonce:v.nonce,consent:v.consent,path:v.path,job:row.id,exp:row.deadline,action:FILE_CANARY_ACTION});
      return new Response(job,{status:200,headers:{...headers,'content-type':'application/json','x-wp-read-signature':sigEncode(await crypto.subtle.sign('Ed25519',jobKey,frame('job',job,successor)))}});
    }
    if(!canaryHex(v.job))return empty(403);
    const r=v.result;
    if(!exact(r,['status','original_sha256','changed_sha256','restored_sha256','removed'])&&
      !exact(r,['status','step']))return empty(403);
    let state;
    if(r.status==='complete'&&exact(r,['status','original_sha256','changed_sha256','restored_sha256','removed'])){
      const original=await hash(FILE_CANARY_ORIGINAL),changed=await hash(FILE_CANARY_CHANGED);
      if(r.original_sha256!==original||r.changed_sha256!==changed||r.restored_sha256!==original||r.removed!==true)return empty(403);
      state='complete';
    }else if(r.status==='unknown'&&exact(r,['status','step'])&&['claim','create','read','write','verify','restore','restore_verify','remove','finalize'].includes(r.step))state='unknown';
    else return empty(403);
    // A late authenticated result may resolve an uncertain dispatch, but never
    // trigger it again. Keep the durable record rather than consume it on status.
    const row=await db.prepare(`UPDATE ${table} SET state=?,result=? WHERE id=? AND binding_id=?
      AND consent_id=? AND path=? AND state='dispatched' AND ${current(table)} RETURNING id`)
      .bind(state,JSON.stringify(r),v.job,binding,v.consent,v.path,v.site,STAGING.tenant).first();
    return empty(row?.id===v.job?204:403);
  }catch{return empty(403);}
}
