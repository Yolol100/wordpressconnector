// Private in-process broker composition. Hosting/ingress is a separate gate.
import {createPinnedSiteOAuth,createPinnedSiteTransport,createSiteOwnerVerifier} from './pinned-site-transport.mjs';
import {createSiteReadBroker,createPrivateOwnerProofHandler,boundedJson,READ_INGRESS,OWNER_PROOF_INGRESS,validateApproval} from './site-read-broker.mjs';
import {createWordPressVault} from './wordpress-vault.mjs';
import {loadAuthorizedSite} from './registry.mjs';
import {bindingOf,exact,fail,PREPARE_INGRESS,ABORT_INGRESS,WP_TOKEN,PKCE} from './wordpress-oauth-contract.mjs';
import {readProfile} from './native-read-profile.mjs';
const json=(data,status=200)=>Response.json(data,{status,headers:{'cache-control':'no-store'}});
// Bound pairing ingress independently of the caller; keep vault lifecycle semantics unchanged.
async function pairingInput(req,limit){
  const ctl=new AbortController(),stop=()=>ctl.abort();
  req.signal.addEventListener('abort',stop,{once:true});
  const timer=setTimeout(stop,4000);
  try{
    if(req.signal.aborted)stop();
    return await boundedJson(req,limit,ctl.signal);
  }finally{clearTimeout(timer);req.signal.removeEventListener('abort',stop);}
}
export function createManagedSiteBroker({registry,vaultDb,key,origin,resolve4,request,nativePost,now=Date.now,profile}={}){
  if(!registry||typeof registry.prepare!=='function')fail();
  const assertPending=async(b,signal)=>{
    signal.throwIfAborted();
    bindingOf(b,origin,now(),false,readProfile(profile).tenant);
    const row=await registry.prepare(`SELECT s.id AS site_id
      FROM central_sites s JOIN central_pairing_challenges c ON c.site_id=s.id
      WHERE s.id=? AND s.tenant_id=? AND s.canonical_origin=? AND s.status='pending'
        AND s.origin_verified=0 AND s.revoked_at IS NULL AND c.tenant_id=s.tenant_id
        AND c.subject=? AND c.secret_hash=? AND c.expires_at=? AND c.consumed_at IS NULL
        AND c.expires_at>? AND NOT EXISTS (SELECT 1 FROM central_site_grants g WHERE g.site_id=s.id)
        AND EXISTS (SELECT 1 FROM central_identity_links l WHERE l.tenant_id=s.tenant_id AND l.provider='github'
          AND l.provider_subject=c.subject AND l.subject=c.subject AND l.status='active' AND l.approved_at IS NOT NULL AND l.revoked_at IS NULL)`)
      .bind(b.site_id,b.tenant_id,b.origin,b.subject,b.challenge_sha256,b.expires_at,Math.floor(now()/1000)).first();
    signal.throwIfAborted();if(row?.site_id!==b.site_id)fail();
  };
  const assertGrant=async(a,signal)=>{
    signal.throwIfAborted();validateApproval(a,now());
    const site=await loadAuthorizedSite(registry,{verified:true,tenantId:a.tenant_id,subject:a.subject,scopes:['sites:read']},a.site_id);
    signal.throwIfAborted();validateApproval(a,now());
    if(site.site_url!==a.origin)fail();
  };
  const oauth=createPinnedSiteOAuth({origin,resolve4,request,nativePost,now,profile});
  const vault=createWordPressVault({db:vaultDb,key,origin,oauth,assertPending,now,profile});
  const verifier=createPrivateOwnerProofHandler({verifyOwner:createSiteOwnerVerifier({
    loadConsent:vault.loadConsent,loadCredential:vault.loadCredential,resolve4,request,nativePost,now,profile}),now,profile});
  return Object.freeze({async fetch(req){
    try{
      if(!(req instanceof Request)||req.method!=='POST'||req.headers.has('authorization')||req.headers.has('cookie')||req.signal.aborted)fail();
      if(req.url===OWNER_PROOF_INGRESS)return await verifier.fetch(req);
      if(req.url===READ_INGRESS){
        // Bound the entire read, including ingress and final grant checks.
        // Cancellation does not assume the registry honours abort signals.
        const ctl=new AbortController();let timer,rejectCancelled;
        const cancelled=new Promise((_,reject)=>{rejectCancelled=reject;});
        const stop=()=>{ctl.abort();rejectCancelled(new Error('Site read cancelled'));};
        req.signal.addEventListener('abort',stop,{once:true});
        try{
          req.signal.throwIfAborted();
          const deadline=new Promise((_,reject)=>{timer=setTimeout(()=>{ctl.abort();reject(new Error('Site read timeout'));},4000);});
          const run=async()=>{
            const input=await boundedJson(req,2048,ctl.signal);
            ctl.signal.throwIfAborted();
            const approval=vault.approval(input);
            const broker=createSiteReadBroker({db:registry,approval,now,profile,transport:createPinnedSiteTransport({
              origin,resolve4,request,nativePost,now,getCredential:signal=>vault.activeCredential(approval,signal,assertGrant)})});
            const response=await broker.fetch(new Request(READ_INGRESS,{method:'POST',headers:{'content-type':'application/json'},body:JSON.stringify(input),signal:ctl.signal}));
            ctl.signal.throwIfAborted();
            if(response.status===200){
              // A private vault revoke during native I/O must not return data.
              vault.approval(input);await assertGrant(approval,ctl.signal);vault.approval(input);
            }
            ctl.signal.throwIfAborted();
            return response;
          };
          return await Promise.race([run(),deadline,cancelled]);
        }finally{clearTimeout(timer);req.signal.removeEventListener('abort',stop);ctl.abort();}
      }
      if(req.url===PREPARE_INGRESS){
        const input=await pairingInput(req,4096);
        if(!exact(input,['binding','code','verifier'])||typeof input.code!=='string'||!WP_TOKEN.test(input.code)||
          typeof input.verifier!=='string'||!PKCE.test(input.verifier))fail();
        await vault.prepare(input.binding,input.code,input.verifier,req.signal);
        return json({ok:true});
      }
      if(req.url===ABORT_INGRESS){
        const input=await pairingInput(req,2048);
        if(!exact(input,['binding']))fail();
        const revoked=await vault.revoke(input.binding);
        return json({ok:revoked},revoked?200:503);
      }
      fail();
    }catch{return json({ok:false,error:'Site connection unavailable'},403);}
  }});
}
