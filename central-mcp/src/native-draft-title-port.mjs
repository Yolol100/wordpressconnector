// Private native draft-title protocol. No generic HTTP endpoint, caller
// URL, credentials or broader WordPress scope. This module is Node-only.
import {createHash} from 'node:crypto';
import {resolve4 as dnsResolve4} from 'node:dns/promises';
import {request as httpsRequest} from 'node:https';
import {versions,release} from 'node:process';
import {canonicalSiteOrigin,isIdentifier,AccessDenied} from './site-policy.mjs';
import {NATIVE_READ_HEADERS,boundedJson} from './site-read-broker.mjs';
import {WP_TOKEN,NATIVE_MCP_PATH,exact} from './wordpress-oauth-contract.mjs';
import {isPublicIPv4,pinnedJsonPost} from './pinned-site-transport.mjs';
import {STAGING} from '../staging-config.mjs';

export const WP_DRAFT_TITLE_SCOPE='wpconnector:read wpconnector:draft-title';
const ID=/^[A-Za-z0-9_-]{12,80}$/;
const HEX=/^[a-f0-9]{64}$/;
const TITLE=/^[^<>\u0000-\u001f\u007f\u202a-\u202e\u2066-\u2069]+$/u;
const FIELDS=['tenant_id','subject','site_id','origin','post_id','request_id'];
const TARGET=FIELDS.filter(k=>k!=='request_id');
const BINDING=[...TARGET,'grant_id'];
const fail=()=>{throw new AccessDenied('Private native draft title unavailable');};
const validTitle=t=>typeof t==='string'&&t.length<=160&&TITLE.test(t)&&t.trim()===t;
const idFor=(phase,id)=>'wpdt-'+phase+'-'+createHash('sha256').update(id.post_id+':'+id.request_id).digest('hex');
const match=(a,b,keys)=>keys.every(k=>a?.[k]===b?.[k]);
const validId=i=>exact(i,FIELDS)&&i.tenant_id===STAGING.tenant&&
  [i.subject,i.site_id].every(isIdentifier)&&canonicalSiteOrigin(i.origin)===i.origin&&
  Number.isSafeInteger(i.post_id)&&i.post_id>0&&typeof i.request_id==='string'&&ID.test(i.request_id);

function bodyFor(phase,id,extra) {
  const requestId=idFor(phase,id);
  const action='post.draft_title.'+phase;
  const dry_run=phase==='read';
  return {requestId,action,dry_run,body:JSON.stringify({
    jsonrpc:'2.0',id:requestId,method:'tools/call',
    params:{name:'wordpress_connector_execute',arguments:{action,
      payload:{id:id.post_id,operation_id:id.request_id,...extra},
      dry_run,confirm:!dry_run,request_id:requestId},
      _meta:{'io.modelcontextprotocol/protocolVersion':'2026-07-28',
        'io.modelcontextprotocol/clientInfo':{name:'webactueel-private-draft-broker',version:'0.1.0'},
        'io.modelcontextprotocol/clientCapabilities':{}}}
  })};
}

// The trusted private owner controller must supply independently verified,
// current native consent AND the scoped credential from a separate vault.
// Both are bound to the exact central standing grant and native post.
// Neither provider may take its identity or authorization from user data.
// The read-only vault is NOT a compatible credential provider.
//
// The Node egress uses a real custom DNS lookup and TLS hostname checks.
// Do not bundle into a Worker: its node:https shim ignores those options.
export function createPinnedDraftTitleResolver({loadConsent,loadCredential,
  resolve4=dnsResolve4,request=httpsRequest,now=Date.now}={}) {
  if(release?.name!=='node'||typeof versions?.uv!=='string'||versions.workerd||
     ![loadConsent,loadCredential,resolve4,request,now].every(x=>typeof x==='function'))fail();

  return async (input,grantId,outer)=>{
    if(!validId(input)||typeof grantId!=='string'||!ID.test(grantId)||
       !outer||typeof outer.throwIfAborted!=='function')fail();
    outer.throwIfAborted();
    const id=Object.freeze(Object.fromEntries(FIELDS.map(k=>[k,input[k]])));
    const binding=Object.freeze({...Object.fromEntries(TARGET.map(k=>[k,id[k]])),grant_id:grantId});
    const target=new URL(id.origin+NATIVE_MCP_PATH);
    let consent;
    const current=async signal=>{
      signal.throwIfAborted();
      const c=await loadConsent(binding,signal);
      signal.throwIfAborted();
      const t=now();
      if(!exact(c,[...BINDING,'consent_id','administrator_approved','scope','approved_at','expires_at','revoked_at'])||
        !match(c,binding,BINDING)||c.administrator_approved!==true||c.scope!==WP_DRAFT_TITLE_SCOPE||
        c.revoked_at!==null||typeof c.consent_id!=='string'||!ID.test(c.consent_id)||
        !Number.isSafeInteger(c.approved_at)||!Number.isSafeInteger(c.expires_at)||
        c.approved_at>t||c.expires_at<=t||c.expires_at>c.approved_at+2592000000||
        (consent&&!match(c,consent,Object.keys(consent))))fail();
      consent=Object.freeze({...c});
    };
    async function call(phase,args,signal) {
      const extraKeys=phase==='apply'?['title','snapshot','recovery_id']:[];
      if(!signal||signal!==outer||!exact(args,[...FIELDS,...extraKeys])||!match(args,id,FIELDS))fail();
      const extra=Object.freeze(Object.fromEntries(extraKeys.map(k=>[k,args[k]])));
      if(phase==='apply'&&(!validTitle(extra.title)||typeof extra.snapshot!=='string'||
        !HEX.test(extra.snapshot)||extra.recovery_id!==idFor('apply',id)))fail();
      const ctl=new AbortController();
      let timer,rejectAbort;
      const cancelled=new Promise((_,reject)=>{rejectAbort=reject;});
      const abort=()=>{ctl.abort();rejectAbort(new AccessDenied());};
      signal.addEventListener('abort',abort,{once:true});
      try{
        signal.throwIfAborted();
        const deadline=new Promise((_,reject)=>{timer=setTimeout(()=>{ctl.abort();reject(new AccessDenied());},3000);});
        const run=async()=>{
          await current(ctl.signal);
          const ips=await resolve4(target.hostname);
          ctl.signal.throwIfAborted();
          if(!Array.isArray(ips)||ips.length<1||ips.length>32||!ips.every(isPublicIPv4))fail();
          const pinned=ips[0];
          await current(ctl.signal);
          const credential=await loadCredential(binding,consent.consent_id,ctl.signal);
          ctl.signal.throwIfAborted();
          const t=now();
          if(!exact(credential,[...BINDING,'consent_id','audience','scope','token','expires_at'])||
             !match(credential,binding,BINDING)||credential.consent_id!==consent.consent_id||
             credential.audience!==target.href||credential.scope!==WP_DRAFT_TITLE_SCOPE||
             typeof credential.token!=='string'||!WP_TOKEN.test(credential.token)||
             !Number.isSafeInteger(credential.expires_at)||credential.expires_at<=t||
             credential.expires_at>t+900000)fail();
          // Snapshot the exact private credential before any further await.
          const {token,expires_at}=credential;
          await current(ctl.signal);
          if(expires_at<=now()||consent.expires_at<=now())fail();
          const req=bodyFor(phase,id,extra);
          const upstream=await pinnedJsonPost(target,{request,pinned,signal:ctl.signal,body:req.body,
            headers:{...NATIVE_READ_HEADERS,authorization:'Bearer '+token}});
          const rpc=await boundedJson(upstream,65536,ctl.signal);
          ctl.signal.throwIfAborted();
          const value=rpc?.result?.structuredContent?.result;
          if(rpc?.jsonrpc!=='2.0'||rpc.id!==req.requestId||rpc.error||
             rpc.result?.isError!==false||value?.version!==1||value.ok!==true||
             value.action!==req.action||value.request_id!==req.requestId||value.dry_run!==req.dry_run)fail();
          const data=value.data;
          const expected=phase==='prepare'?['snapshot','recovery_id']:phase==='read'?['title']:[];
          if(!exact(data,['post_id','type','status',...expected])||data.post_id!==id.post_id||
             data.type!=='post'||data.status!=='draft')fail();
          if(phase==='prepare'&&(typeof data.snapshot!=='string'||!HEX.test(data.snapshot)||
             data.recovery_id!==idFor('apply',id)))fail();
          if(phase==='read'&&!validTitle(data.title))fail();
          await current(ctl.signal);
          return Object.freeze({...id,type:'post',status:'draft',
            ...Object.fromEntries(expected.map(k=>[k,data[k]]))});
        };
        return await Promise.race([run(),deadline,cancelled]);
      }catch{fail();}
      finally{clearTimeout(timer);signal.removeEventListener('abort',abort);ctl.abort();}
    }
    // Do not perform unbounded I/O during resolver creation. Each operation
    // is independently consent checked and cancellable under broker deadline.
    return Object.freeze({
      prepareDraftTitle:(a,s)=>call('prepare',a,s),
      applyDraftTitle:(a,s)=>call('apply',a,s),
      readDraftTitle:(a,s)=>call('read',a,s)
    });
  };
}
