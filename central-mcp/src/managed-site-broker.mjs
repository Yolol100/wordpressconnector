// Private in-process broker composition. Hosting/ingress is a separate gate.
import {createPinnedSiteOAuth,createPinnedSiteTransport,createSiteOwnerVerifier} from './pinned-site-transport.mjs';
import {createSiteReadBroker,createPrivateOwnerProofHandler,boundedJson,OWNER_PROOF_INGRESS,validateApproval} from './site-read-broker.mjs';
import {createWordPressVault} from './wordpress-vault.mjs';
import {loadAuthorizedSites} from './registry.mjs';
import {bindingOf,exact,fail,PREPARE_INGRESS,ABORT_INGRESS,WP_TOKEN,PKCE} from './wordpress-oauth-contract.mjs';
const READ_INGRESS='https://site-read-broker.internal/v1/read';
const json=(data,status=200)=>Response.json(data,{status,headers:{'cache-control':'no-store'}});
export function createManagedSiteBroker({registry,vaultDb,key,origin,resolve4,request,now=Date.now}={}){
  if(!registry||typeof registry.prepare!=='function')fail();
  const assertPending=async(b,signal)=>{
    signal.throwIfAborted();
    bindingOf(b,origin,now());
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
    const sites=await loadAuthorizedSites(registry,{verified:true,tenantId:a.tenant_id,subject:a.subject,scopes:['sites:read']});
    signal.throwIfAborted();validateApproval(a,now());
    if(sites.filter(s=>s.site_id===a.site_id&&s.site_url===a.origin).length!==1)fail();
  };
  const oauth=createPinnedSiteOAuth({origin,resolve4,request,now});
  const vault=createWordPressVault({db:vaultDb,key,origin,oauth,assertPending,now});
  const verifier=createPrivateOwnerProofHandler({verifyOwner:createSiteOwnerVerifier({
    loadConsent:vault.loadConsent,loadCredential:vault.loadCredential,resolve4,request,now}),now});
  return Object.freeze({async fetch(req){
    try{
      if(!(req instanceof Request)||req.method!=='POST'||req.headers.has('authorization')||req.headers.has('cookie')||req.signal.aborted)fail();
      if(req.url===OWNER_PROOF_INGRESS)return await verifier.fetch(req);
      if(req.url===READ_INGRESS){
        const input=await boundedJson(req,2048,req.signal);
        const approval=vault.approval(input);
        const broker=createSiteReadBroker({db:registry,approval,now,transport:createPinnedSiteTransport({
          origin,resolve4,request,now,getCredential:signal=>vault.activeCredential(approval,signal,assertGrant)})});
        const response=await broker.fetch(new Request(READ_INGRESS,{method:'POST',headers:{'content-type':'application/json'},body:JSON.stringify(input),signal:req.signal}));
        req.signal.throwIfAborted();
        if(response.status===200){
          // A private vault revoke during native I/O must not return data.
          vault.approval(input);await assertGrant(approval,req.signal);vault.approval(input);
        }
        return response;
      }
      if(req.url===PREPARE_INGRESS){
        const input=await boundedJson(req,4096,req.signal);
        if(!exact(input,['binding','code','verifier'])||typeof input.code!=='string'||!WP_TOKEN.test(input.code)||
          typeof input.verifier!=='string'||!PKCE.test(input.verifier))fail();
        await vault.prepare(input.binding,input.code,input.verifier,req.signal);
        return json({ok:true});
      }
      if(req.url===ABORT_INGRESS){
        const input=await boundedJson(req,2048,req.signal);
        if(!exact(input,['binding']))fail();
        const revoked=await vault.revoke(input.binding);
        return json({ok:revoked},revoked?200:503);
      }
      fail();
    }catch{return json({ok:false,error:'Site connection unavailable'},403);}
  }});
}
