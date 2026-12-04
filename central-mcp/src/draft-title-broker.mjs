// Private RPC composition: no fetch handler, user token, URL input into transport,
// generic action dispatch, or approval-minting RPC. Disabled in shipped config.
import {AccessDenied, canonicalSiteOrigin, isIdentifier} from './site-policy.mjs';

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

export function createDraftTitleBroker({registry, origin, titleKey, site, now=Date.now}={}) {
  if (canonicalSiteOrigin(origin) !== origin || typeof registry?.prepare!=='function' ||
      typeof site?.previewDraftTitle!=='function' || typeof site?.applyDraftTitle!=='function' ||
      typeof site?.readDraftTitle!=='function' || titleKey?.type!=='secret' ||
      titleKey.extractable || titleKey.algorithm?.name!=='HMAC' ||
      titleKey.algorithm?.hash?.name!=='SHA-256' || titleKey.algorithm?.length<256 ||
      !titleKey.usages?.includes('sign')) deny();
  const time = () => Math.floor(now()/1000);
  const first = (sql,args) => registry.prepare(sql).bind(...args).first();
  const write = async (sql,args) => {
    const r=await registry.prepare(sql).bind(...args).run();
    if(r?.success!==true || r.meta?.changes!==1) deny();
  };
  return Object.freeze({async draftTitle(input) {
    if(!exact(input,[...fields,'mode','title']) ||
       !fields.slice(0,3).every(k=>isIdentifier(input[k])) ||
       input.origin!==origin || !Number.isSafeInteger(input.post_id) || input.post_id<1 ||
       typeof input.request_id!=='string' || !ID.test(input.request_id) ||
       typeof input.title!=='string' || input.title.length>160 || !TITLE.test(input.title) ||
       input.title.trim()!==input.title || !['preview','apply'].includes(input.mode)) deny();
    const identity=Object.freeze(Object.fromEntries(fields.map(k=>[k,input[k]])));
    const {mode,title}=input;
    const auth=[identity.tenant_id,identity.subject,identity.site_id,origin];
    const requireGrant=async()=>{if((await first('SELECT '+grant+' AS allowed',auth))?.allowed!==1) deny();};
    const siteResult=async (call,args,extra)=>{
      const r=await call(args);
      if(!exact(r,[...fields,'type','status',...extra]) ||
         fields.some(k=>r[k]!==identity[k]) || r.type!=='post' || r.status!=='draft') deny();
      return r;
    };
    const titleMac=Array.from(new Uint8Array(await crypto.subtle.sign('HMAC',titleKey,
      new TextEncoder().encode(JSON.stringify([1, ...auth,identity.request_id,identity.post_id,title]))
    )), byte=>byte.toString(16).padStart(2,'0')).join('');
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
    await write(`UPDATE central_draft_title_intents SET consumed_at=?
      WHERE ${match} ${fresh} AND snapshot=? AND ${grant}`,[claim,...bound,claim,claim,approved.snapshot,...auth]);
    await requireGrant();
    if(!Number.isSafeInteger(approved.expires_at) || time()>=approved.expires_at) deny();
    await siteResult(a=>site.applyDraftTitle(a),Object.freeze({...identity,title,snapshot:approved.snapshot}),[]);
    const read=await siteResult(a=>site.readDraftTitle(a),identity,['title']);
    await requireGrant();
    if(read.title!==title) deny();
    return {...identity,state:'verified'};
  }});
}
