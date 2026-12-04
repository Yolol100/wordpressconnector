// Opt-in, private broker. No public HTTP route, grant creation, general
// WordPress credential, arbitrary action, or user-supplied transport.
// The authenticated owner provisions a bounded, revocable standing grant
// separately. Every ordinary call has automatic state/backup/readback checks.
import {AccessDenied,canonicalSiteOrigin,isIdentifier} from './site-policy.mjs';
import {acquireDraftTitleLock,releaseDraftTitleLock} from './draft-title-lock.mjs';

export const DIRECT_DRAFT_TITLE_SCOPE='sites:draft-title:direct';
const ID=/^[A-Za-z0-9_-]{12,80}$/;
const HEX=/^[a-f0-9]{64}$/;
const TITLE=/^[^<>\u0000-\u001f\u007f\u202a-\u202e\u2066-\u2069]+$/u;
const fields=['tenant_id','subject','site_id','origin','post_id','request_id'];
const exact=(v,k)=>!!v&&typeof v==='object'&&!Array.isArray(v)&&Object.keys(v).length===k.length&&k.every(x=>Object.hasOwn(v,x));
const denied=()=>{throw new AccessDenied('Direct draft title unavailable');};
const unverified=()=>{throw new AccessDenied('Direct draft title outcome unverified; reconcile before another change');};
const validKey=k=>k?.type==='secret'&&k.extractable===false&&k.algorithm?.name==='HMAC'&&k.algorithm?.hash?.name==='SHA-256'&&k.algorithm?.length>=256&&k.usages?.includes('sign');

const baseGrant=`EXISTS (
 SELECT 1 FROM central_sites s JOIN central_site_grants g
 ON s.id=g.site_id AND s.tenant_id=g.tenant_id
 JOIN central_identity_links l ON l.tenant_id=s.tenant_id AND l.subject=g.subject
 WHERE s.tenant_id=? AND g.subject=? AND s.id=? AND s.canonical_origin=?
 AND s.status='active' AND s.origin_verified=1 AND s.revoked_at IS NULL
 AND g.read_granted=1 AND g.write_granted=1 AND g.revoked_at IS NULL
 AND l.provider='github' AND l.provider_subject=g.subject AND l.status='active'
 AND l.approved_at IS NOT NULL AND l.revoked_at IS NULL
)`;
const activeGrant=`tenant_id=? AND subject=? AND site_id=? AND origin=? AND post_id=?
 AND approved_at<=? AND expires_at>? AND revoked_at IS NULL
 AND expires_at<=approved_at+2592000`;
const matchRequest='tenant_id=? AND subject=? AND site_id=? AND request_id=? AND grant_id=?';
const grantExists=`EXISTS (SELECT 1 FROM central_direct_draft_title_grants WHERE grant_id=? AND ${activeGrant}) AND ${baseGrant}`;

function inputOk(input){
  try {
    return exact(input,[...fields,'title'])&&fields.slice(0,3).every(k=>isIdentifier(input[k]))&&
      canonicalSiteOrigin(input.origin)===input.origin&&Number.isSafeInteger(input.post_id)&&input.post_id>0&&
      typeof input.request_id==='string'&&ID.test(input.request_id)&&typeof input.title==='string'&&
      input.title.length<=160&&TITLE.test(input.title)&&input.title.trim()===input.title;
  }catch{return false;}
}

// resolveSite is a trusted private adapter which selects a separately
// consented, site-bound native writer. It is never a generic URL fetcher.
// prepareDraftTitle MUST durably store a verified native recovery snapshot
// before returning. applyDraftTitle MUST enforce the same recovery record,
// exact state and current local capability atomically, never publish.
// readDraftTitle MUST independently read persisted WordPress state.
// No fallback, blind retry, or generic compensation is attempted here.
export function createDirectDraftTitleBroker({registry,titleKey,resolveSite,now=Date.now}={}){
  if(typeof registry?.prepare!=='function'||!validKey(titleKey)||typeof resolveSite!=='function'||typeof now!=='function')denied();
  const time=()=>{const t=Math.floor(now()/1000);if(!Number.isSafeInteger(t)||t<=0||t>Number.MAX_SAFE_INTEGER-2592000)denied();return t;};
  const first=(sql,args)=>registry.prepare(sql).bind(...args).first();
  const write=async(sql,args)=>{
    const r=await registry.prepare(sql).bind(...args).run();
    if(r?.success!==true||r.meta?.changes!==1)denied();
  };
  return Object.freeze({async directDraftTitle(input){
    if(!inputOk(input))denied();
    const id=Object.freeze(Object.fromEntries(fields.map(k=>[k,input[k]]))),title=input.title;
    const auth=[id.tenant_id,id.subject,id.site_id,id.origin];
    const target=[...auth,id.post_id];
    const start=time();
    const grantRow=await first(`SELECT grant_id,expires_at FROM central_direct_draft_title_grants
      WHERE ${activeGrant} AND ${baseGrant}`,[...target,start,start,...auth]);
    if(typeof grantRow?.grant_id!=='string'||!ID.test(grantRow.grant_id)||
       !Number.isSafeInteger(grantRow.expires_at)||grantRow.expires_at<=start)denied();
    const grantId=grantRow.grant_id;
    const grantArgs=t=>[grantId,...target,t,t,...auth];
    const requireGrant=async()=>{if((await first('SELECT '+grantExists+' AS allowed',grantArgs(time())))?.allowed!==1)denied();};
    const key=[id.tenant_id,id.subject,id.site_id,id.request_id,grantId];
    const mac=Array.from(new Uint8Array(await crypto.subtle.sign('HMAC',titleKey,new TextEncoder().encode(
      JSON.stringify([2,...target,id.request_id,grantId,title])
    ))),b=>b.toString(16).padStart(2,'0')).join('');
    const claimedAt=time();
    // Single SQL claim checks current standing authorization AND serializes
    // writes to the same native post across identities. Never replace a row.
    await write(`INSERT INTO central_direct_draft_title_requests
      (tenant_id,subject,site_id,origin,post_id,request_id,grant_id,title_mac,state,started_at)
      SELECT ?,?,?,?,?,?,?,?,'claimed',? WHERE ${grantExists} ON CONFLICT DO NOTHING`,
      [...target,id.request_id,grantId,mac,claimedAt,...grantArgs(claimedAt)]);
    let dispatched=false,locked=false;
    const ctl=new AbortController();
    let timer;
    const deadline=new Promise((_,reject)=>{timer=setTimeout(()=>{ctl.abort();reject(new AccessDenied());},4500);});
    void deadline.catch(()=>{});
    const run=operation=>Promise.race([Promise.resolve().then(()=>{ctl.signal.throwIfAborted();return operation();}),deadline]);
    const result=async(fn,args,extra)=>{
      const r=await run(()=>fn(args,ctl.signal));
      if(!exact(r,[...fields,'type','status',...extra])||fields.some(k=>r[k]!==id[k])||
         r.type!=='post'||r.status!=='draft')denied();
      return r;
    };
    try{
      await requireGrant();
      await acquireDraftTitleLock(registry,id,'direct',claimedAt);
      locked=true;
      await requireGrant();
      const site=await run(()=>resolveSite(id,grantId,ctl.signal));
      if(typeof site?.prepareDraftTitle!=='function'||typeof site?.applyDraftTitle!=='function'||
         typeof site?.readDraftTitle!=='function')denied();
      const p=await result((a,s)=>site.prepareDraftTitle(a,s),id,['snapshot','recovery_id']);
      if(typeof p.snapshot!=='string'||!HEX.test(p.snapshot)||typeof p.recovery_id!=='string'||!ID.test(p.recovery_id))denied();
      const preparedAt=time();
      await write(`UPDATE central_direct_draft_title_requests SET snapshot=?,recovery_id=?
        WHERE ${matchRequest} AND state='claimed' AND snapshot IS NULL AND ${grantExists}`,
        [p.snapshot,p.recovery_id,...key,...grantArgs(preparedAt)]);
      await requireGrant();ctl.signal.throwIfAborted();
      // After this point any lost response is an unknown outcome. Preserve
      // the record and recovery ID; never overwrite newer WordPress state.
      dispatched=true;
      await result((a,s)=>site.applyDraftTitle(a,s),Object.freeze({...id,title,snapshot:p.snapshot,recovery_id:p.recovery_id}),[]);
      const read=await result((a,s)=>site.readDraftTitle(a,s),id,['title']);
      if(read.title!==title)unverified();
      const finished=time();
      ctl.signal.throwIfAborted();
      await write(`UPDATE central_direct_draft_title_requests SET state='verified',finished_at=?
        WHERE ${matchRequest} AND state='claimed' AND snapshot=? AND recovery_id=? AND ${grantExists}`,
        [finished,...key,p.snapshot,p.recovery_id,...grantArgs(finished)]);
      await releaseDraftTitleLock(registry,id,'direct',claimedAt);
      return Object.freeze({...id,state:'verified'});
    }catch{
      // A failure to persist the terminal status leaves the claim locked.
      // An uncertain mutation blocks this object until independent recovery.
      try{await write(`UPDATE central_direct_draft_title_requests SET state=?,finished_at=?
        WHERE ${matchRequest} AND state='claimed'`,[dispatched?'unverified':'denied',time(),...key]);}catch{}
      if(locked&&!dispatched){
        try{await releaseDraftTitleLock(registry,id,'direct',claimedAt);}catch{}
      }
      if(dispatched)unverified();
      denied();
    }finally{clearTimeout(timer);ctl.abort();}
  }});
}
