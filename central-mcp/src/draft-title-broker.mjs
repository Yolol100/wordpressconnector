// Private RPC composition: no fetch handler, user token, URL input into transport,
// generic action dispatch, or approval-minting RPC. Disabled in shipped config.
import {AccessDenied, canonicalSiteOrigin, isIdentifier} from './site-policy.mjs';
import {acquireDraftTitleLock,releaseDraftTitleLock} from './draft-title-lock.mjs';

const HEX = /^[a-f0-9]{64}$/;
const ID = /^[A-Za-z0-9_-]{12,80}$/;
const TITLE = /^[^<>\u0000-\u001f\u007f\u202a-\u202e\u2066-\u2069]+$/u;
const fields = ['tenant_id','subject','site_id','origin','post_id','request_id'];
const exact = (o, k) => !!o && typeof o === 'object' && !Array.isArray(o) &&
  Object.keys(o).length === k.length && k.every(key => Object.hasOwn(o,key));
const deny = () => {throw new AccessDenied('Private draft action unavailable');};

// Check the write grant independently of the gateway's read grant and OAuth scope.
const grant = `EXISTS (
 SELECT 1 FROM central_sites s JOIN central_site_grants g
   ON s.id=g.site_id AND s.tenant_id=g.tenant_id
 JOIN central_identity_links l ON l.tenant_id=s.tenant_id AND l.subject=g.subject
 WHERE s.tenant_id=? AND g.subject=? AND s.id=? AND s.canonical_origin=?
 AND s.status='active' AND s.origin_verified=1 AND s.revoked_at IS NULL
 AND g.read_granted=1 AND g.write_granted=1 AND g.revoked_at IS NULL
 AND l.provider='github' AND l.provider_subject=g.subject AND l.status='active'
 AND l.approved_at IS NOT NULL AND l.revoked_at IS NULL
)`;
const match = 'tenant_id=? AND subject=? AND site_id=? AND origin=? AND request_id=? AND post_id=? AND title_mac=?';
const fresh = 'AND expires_at>? AND approved_at IS NOT NULL AND approved_at<=? AND consumed_at IS NULL';

const pending = 'AND expires_at>? AND approved_at IS NULL AND consumed_at IS NULL';
const validKey = key => key?.type==='secret' && key.extractable===false &&
  key.algorithm?.name==='HMAC' && key.algorithm?.hash?.name==='SHA-256' &&
  key.algorithm?.length>=256 && key.usages?.includes('sign');
const validIntent = (input,origin) => fields.slice(0,3).every(k=>isIdentifier(input[k])) &&
  input.origin===origin && Number.isSafeInteger(input.post_id) && input.post_id>=1 &&
  typeof input.request_id==='string' && ID.test(input.request_id) &&
  typeof input.title==='string' && input.title.length<=160 && TITLE.test(input.title) &&
  input.title.trim()===input.title;
const authOf = input => [input.tenant_id,input.subject,input.site_id,input.origin];
const macOf = async (key,input) => Array.from(new Uint8Array(await crypto.subtle.sign('HMAC',key,
  new TextEncoder().encode(JSON.stringify([1,...authOf(input),input.request_id,input.post_id,input.title]))
)), byte=>byte.toString(16).padStart(2,'0')).join('');
const identityOf = input => Object.freeze(Object.fromEntries(fields.map(k=>[k,input[k]])));
const clock = now => {
  const t=Math.floor(now()/1000);
  if(!Number.isSafeInteger(t)||t<=0||t>Number.MAX_SAFE_INTEGER-300) deny();
  return t;
};

export function createDraftTitleBroker({registry, origin, titleKey, site, now=Date.now}={}) {
  if (canonicalSiteOrigin(origin) !== origin || typeof registry?.prepare!=='function' ||
      typeof site?.previewDraftTitle!=='function' || typeof site?.applyDraftTitle!=='function' ||
      typeof site?.readDraftTitle!=='function' || !validKey(titleKey) || typeof now!=='function') deny();
  const time = () => clock(now);
  const first = (sql,args) => registry.prepare(sql).bind(...args).first();
  const write = async (sql,args) => {
    const r=await registry.prepare(sql).bind(...args).run();
    if(r?.success!==true || r.meta?.changes!==1) deny();
  };
  return Object.freeze({async draftTitle(input) {
    if(!exact(input,[...fields,'mode','title']) ||
       !validIntent(input,origin) || !['preview','apply'].includes(input.mode)) deny();
    const identity=identityOf(input);
    const {mode,title}=input;
    const auth=[identity.tenant_id,identity.subject,identity.site_id,origin];
    const requireGrant=async()=>{if((await first('SELECT '+grant+' AS allowed',auth))?.allowed!==1) deny();};
    const siteResult=async (call,args,extra)=>{
      const r=await call(args);
      if(!exact(r,[...fields,'type','status',...extra]) ||
         fields.some(k=>r[k]!==identity[k]) || r.type!=='post' || r.status!=='draft') deny();
      return r;
    };
    const titleMac=await macOf(titleKey,{...identity,title});
    const bound=[...auth,identity.request_id,identity.post_id,titleMac];
    await requireGrant();
    if(mode==='preview'){
      const start=time();
      const p=await siteResult(a=>site.previewDraftTitle(a),identity,['snapshot']);
      if(typeof p.snapshot!=='string' || !HEX.test(p.snapshot) || time()>=start+300) deny();
      await write(`INSERT INTO central_draft_title_intents
        (tenant_id,subject,site_id,origin,request_id,post_id,title_mac,snapshot,expires_at)
        SELECT ?,?,?,?,?,?,?,?,? WHERE ${grant} ON CONFLICT DO NOTHING`, [...bound,p.snapshot,start+300,...auth]);
      return {...identity,state:'preview'};
    }
    const t=time();
    const approved=await first(`SELECT snapshot,expires_at FROM central_draft_title_intents
      WHERE ${match} ${fresh} AND ${grant}`,[...bound,t,t,...auth]);
    if(typeof approved?.snapshot!=='string' || !HEX.test(approved.snapshot)) deny();
    // Claim once, before dispatch, with the same approval, grant and snapshot in the SQL predicate.
    // Unknown write outcomes are deliberately not retryable.
    const claim=time();
    await acquireDraftTitleLock(registry,identity,'manual',claim);
    let dispatched=false;
    try{
      await write(`UPDATE central_draft_title_intents SET consumed_at=?
        WHERE ${match} ${fresh} AND snapshot=? AND ${grant}`,[claim,...bound,claim,claim,approved.snapshot,...auth]);
      await requireGrant();
      if(!Number.isSafeInteger(approved.expires_at) || time()>=approved.expires_at) deny();
      dispatched=true;
      await siteResult(a=>site.applyDraftTitle(a),Object.freeze({...identity,title,snapshot:approved.snapshot}),[]);
      const read=await siteResult(a=>site.readDraftTitle(a),identity,['title']);
      await requireGrant();
      if(read.title!==title) deny();
    }catch(error){
      // No native write was dispatched: only our exact claim may be released.
      // Otherwise preserve exclusion across both lanes, even on timeout.
      if(!dispatched)await releaseDraftTitleLock(registry,identity,'manual',claim);
      throw error;
    }
    await releaseDraftTitleLock(registry,identity,'manual',claim);
    return {...identity,state:'verified'};
  }});
}

// Private owner-consent composition ONLY. Never expose this authority as an
// MCP tool, browser-supplied verifier, public broker method or generic RPC.
// verifyOwner must independently authenticate a WordPress administrator and
// consume that administrator's fresh, explicit, CSRF-protected consent to the
// exact origin, identity tuple, snapshot and title shown in the owner UI.
// This contract is not a deployed owner UI or a site capability issuer.
export function createDraftTitleApproval({registry,origin,titleKey,verifyOwner,now=Date.now}={}) {
  if(canonicalSiteOrigin(origin)!==origin || typeof registry?.prepare!=='function' ||
     !validKey(titleKey) || typeof verifyOwner!=='function' || typeof now!=='function') deny();
  return Object.freeze({async approve(input,ownerContext) {
    try {
      if(!exact(input,[...fields,'title']) || !validIntent(input,origin)) deny();
      const identity=identityOf(input), title=input.title;
      const auth=authOf(identity), mac=await macOf(titleKey,{...identity,title});
      const bound=[...auth,identity.request_id,identity.post_id,mac];
      const started=clock(now);
      const row=await registry.prepare(`SELECT snapshot,expires_at FROM central_draft_title_intents
        WHERE ${match} ${pending} AND ${grant}`).bind(...bound,started,...auth).first();
      if(typeof row?.snapshot!=='string'||!HEX.test(row.snapshot)||
         !Number.isSafeInteger(row.expires_at)||row.expires_at<=started||row.expires_at>started+300) deny();
      const binding=Object.freeze({...identity,title_mac:mac,snapshot:row.snapshot,expires_at:row.expires_at});
      // Context must originate in the trusted owner controller, never in MCP
      // parameters. The verifier can see the title privately; no plaintext
      // title is persisted or returned by this authority.
      const controller=new AbortController();
      let timer,proof;
      try {
        const deadline=new Promise((_,reject)=>{timer=setTimeout(()=>{controller.abort();reject(new AccessDenied());},5000);});
        proof=await Promise.race([Promise.resolve().then(()=>verifyOwner(
          Object.freeze({...binding,title}),ownerContext,controller.signal)),deadline]);
        controller.signal.throwIfAborted();
      } finally {clearTimeout(timer);controller.abort();}
      const approvedAt=clock(now);
      if(!exact(proof,[...Object.keys(binding),'administrator_approved','verified_at']) ||
         !Object.keys(binding).every(k=>proof[k]===binding[k]) || proof.administrator_approved!==true ||
         !Number.isSafeInteger(proof.verified_at)||proof.verified_at<started||proof.verified_at>approvedAt ||
         approvedAt<started||approvedAt-started>5||approvedAt>=binding.expires_at) deny();
      // Atomic compare-and-swap. No grant creation, overwriting approval,
      // extending expiry or approval after revocation/consumption is possible.
      const r=await registry.prepare(`UPDATE central_draft_title_intents SET approved_at=?
        WHERE ${match} ${pending} AND snapshot=? AND expires_at=? AND ${grant}`)
        .bind(approvedAt,...bound,approvedAt,binding.snapshot,binding.expires_at,...auth).run();
      if(r?.success!==true||r.meta?.changes!==1) deny();
      return Object.freeze({...identity,state:'approved'});
    } catch {deny();}
  }});
}
