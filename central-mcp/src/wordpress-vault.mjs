import {readProfile} from './native-read-profile.mjs';
// Private vault using an owner-only synchronous SQLite adapter and a
// separately managed 256-bit key. Never open a public listener.
import {createCipheriv,createDecipheriv,randomBytes} from 'node:crypto';
import {canonicalSiteOrigin} from './site-policy.mjs';
import {bindingOf,sameBinding,exact,WP_TOKEN,WP_SCOPE,NATIVE_MCP_PATH,ID,fail} from './wordpress-oauth-contract.mjs';

// Shared exact statements; the Worker storage adapter must not expose generic SQL.
export const VAULT_SQL=Object.freeze({
  schema:`CREATE TABLE IF NOT EXISTS wpconnector_vault (
    site_id TEXT PRIMARY KEY NOT NULL,
    revision INTEGER NOT NULL CHECK(revision>0),
    status TEXT NOT NULL CHECK(status IN ('exchanging','ready','refreshing','blocked','revoked')),
    iv BLOB NOT NULL CHECK(length(iv)=12),
    encrypted BLOB NOT NULL CHECK(length(encrypted)<=8192),
    tag BLOB NOT NULL CHECK(length(tag)=16)
  ) STRICT`,
  read:"SELECT * FROM wpconnector_vault WHERE site_id=?",
  insert:"INSERT OR IGNORE INTO wpconnector_vault(site_id,revision,status,iv,encrypted,tag) VALUES (?,1,'exchanging',?,?,?)",
  update:"UPDATE wpconnector_vault SET revision=?,status=?,iv=?,encrypted=?,tag=? WHERE site_id=? AND revision=? AND status=?",
});
const GRANT_TTL=2592000000;
const VALID=['exchanging','ready','refreshing','blocked','revoked'];
const ACCESS_KEYS=['access_token','refresh_token','expires_at'];
const checkSignal=s=>{if(!s||typeof s.throwIfAborted!=='function')fail();s.throwIfAborted();};
const sameSite=(a,b)=>['site_id','tenant_id','subject','origin'].every(k=>a?.[k]===b?.[k]);
const assertPair=(p,time)=>{
  if(!exact(p,ACCESS_KEYS)||typeof p.access_token!=='string'||!WP_TOKEN.test(p.access_token)||
      typeof p.refresh_token!=='string'||!WP_TOKEN.test(p.refresh_token)||p.access_token===p.refresh_token||
      !Number.isSafeInteger(p.expires_at)||p.expires_at<=time||p.expires_at>time+900000)fail();
  return {access_token:p.access_token,refresh_token:p.refresh_token,expires_at:p.expires_at};
};

export function createWordPressVault({db,key,origin,oauth,assertPending,now=Date.now,profile}={}){
  if(!db||typeof db.prepare!=='function'||typeof db.exec!=='function'||!Buffer.isBuffer(key)||key.length!==32||
      canonicalSiteOrigin(origin)!==origin||!oauth||!['exchange','refresh','revoke'].every(k=>typeof oauth[k]==='function')||
      typeof assertPending!=='function'||typeof now!=='function')fail();
  const secret=Buffer.from(key);
  const sync=typeof db.sync==='function'?()=>db.sync():null;
  db.exec(VAULT_SQL.schema);
  const selected=readProfile(profile);
  const version=selected.environment==='production'?'wpconnector-production-vault-v1':selected.id==='managed-read'?'wpconnector-managed-read-vault-v1':'wpconnector-vault-v1';
  const tenant=selected.tenant;
  const aad=(id,rev,status)=>Buffer.from(JSON.stringify([version,tenant,id,rev,status]));
  function seal(id,rev,status,value){
    const iv=randomBytes(12),cipher=createCipheriv('aes-256-gcm',secret,iv);
    cipher.setAAD(aad(id,rev,status));
    const encrypted=Buffer.concat([cipher.update(JSON.stringify(value),'utf8'),cipher.final()]);
    if(encrypted.length>8192)fail();
    return [iv,encrypted,cipher.getAuthTag()];
  }
  function row(id){
    if(typeof id!=='string'||!ID.test(id))fail();
    const r=db.prepare(VAULT_SQL.read).get(id);
    if(!r)return null;
    if(r.site_id!==id||!Number.isSafeInteger(r.revision)||r.revision<=0||!VALID.includes(r.status))fail();
    try{
      const decipher=createDecipheriv('aes-256-gcm',secret,r.iv);
      decipher.setAAD(aad(id,r.revision,r.status));decipher.setAuthTag(r.tag);
      const plain=Buffer.concat([decipher.update(r.encrypted),decipher.final()]);
      const v=JSON.parse(plain.toString('utf8'));plain.fill(0);
      if(!exact(v,['binding','consent_id','approved_at','grant_expires_at','pair','remote_revoked'])||v.binding.site_id!==id||
          typeof v.consent_id!=='string'||!/^consent-[a-f0-9]{32}$/.test(v.consent_id)||
          !Number.isSafeInteger(v.approved_at)||!Number.isSafeInteger(v.grant_expires_at)||
          v.grant_expires_at!==v.approved_at+GRANT_TTL||typeof v.remote_revoked!=='boolean'||(v.remote_revoked&&(r.status!=='revoked'||v.pair!==null)))fail();
      v.binding=bindingOf(v.binding,origin,now(),true,selected.tenant);
      return {id,rev:r.revision,status:r.status,value:v};
    }catch{fail();}
  }
  function insert(binding,value){
    const parts=seal(binding.site_id,1,'exchanging',value);
    const n=db.prepare(VAULT_SQL.insert).run(binding.site_id,...parts);
    if(n.changes!==1)fail();
    return {id:binding.site_id,rev:1,status:'exchanging',value};
  }
  function change(r,status,value=r.value){
    const rev=r.rev+1,parts=seal(r.id,rev,status,value);
    const n=db.prepare(VAULT_SQL.update)
      .run(rev,status,...parts,r.id,r.rev,r.status);
    if(n.changes!==1)fail();
    return {id:r.id,rev,status,value};
  }
  function requireBinding(b,{expired=false,status=['ready']}={}){
    const binding=bindingOf(b,origin,now(),expired,selected.tenant),r=row(binding.site_id);
    if(!r||!status.includes(r.status)||!sameBinding(r.value.binding,binding))fail();
    return r;
  }
  async function revokeRemote(pair){
    if(!pair||typeof pair.refresh_token!=='string'||!WP_TOKEN.test(pair.refresh_token))return false;
    const ctl=new AbortController();let timer;
    try{
      const limit=new Promise(resolve=>{timer=setTimeout(()=>{ctl.abort();resolve(false);},3000);});
      return await Promise.race([Promise.resolve(oauth.revoke(pair.refresh_token,ctl.signal)).then(v=>v===true,()=>false),limit]);
    }catch{return false;}finally{clearTimeout(timer);}
  }
  function credential(r){
    if(r.status!=='ready'||r.value.grant_expires_at<=now())fail();
    const pair=assertPair(r.value.pair,now());
    return Object.freeze({audience:origin+NATIVE_MCP_PATH,scope:WP_SCOPE,token:pair.access_token,expires_at:pair.expires_at});
  }
  return Object.freeze({
    // Called only after the browser state, central principal and WP callback
    // have been authenticated. Consent is proven by the actual PKCE exchange.
    async prepare(input,code,verifier,signal){
      checkSignal(signal);
      const binding=bindingOf(input,origin,now(),false,selected.tenant);
      await assertPending(binding,signal);checkSignal(signal);
      const previous=row(binding.site_id);
      const approvedAt=now();
      const value={binding,consent_id:'consent-'+randomBytes(16).toString('hex'),approved_at:approvedAt,
        grant_expires_at:approvedAt+GRANT_TTL,pair:null,remote_revoked:false};
      // Only a confirmed locally cleared revocation permits a new challenge.
      let claimed;
      if(previous){
        if(previous.status!=='revoked'||previous.value.remote_revoked!==true||previous.value.pair!==null||sameBinding(previous.value.binding,binding))fail();
        claimed=change(previous,'exchanging',value);
      }else claimed=insert(binding,value);
      let pair;
      try{
        if(sync){await sync();await assertPending(binding,signal);if(row(claimed.id)?.rev!==claimed.rev)fail();}
        checkSignal(signal);bindingOf(binding,origin,now(),false,selected.tenant);
        pair=assertPair(await oauth.exchange(code,verifier,signal),now());
        checkSignal(signal);bindingOf(binding,origin,now(),false,selected.tenant);
        await assertPending(binding,signal);checkSignal(signal);
        change(claimed,'ready',{...value,pair});
        return true;
      }catch{
        // A code exchange may have succeeded before a crash or revocation.
        // Never retry blindly; block the local record and revoke a known pair.
        let stopped=null;
        try{stopped=change(claimed,'blocked',{...value,pair:pair??null});}catch{
          // Revocation can win while a code exchange is in flight. Keep
          // the late pair encrypted and denied until remote revoke succeeds.
          // Never alter a newer enrollment or an uncertain exchange.
          if(pair){
            try{
              const current=row(claimed.id);
              if(current?.status==='revoked'&&current.rev===claimed.rev+1&&
                  sameBinding(current.value.binding,binding)&&current.value.consent_id===value.consent_id&&
                  current.value.pair===null&&!current.value.remote_revoked){
                stopped=change(current,'revoked',{...current.value,pair});
              }
            }catch{}
          }
        }
        if(pair&&await revokeRemote(pair)&&stopped){try{change(stopped,'revoked',{...stopped.value,pair:null,remote_revoked:true});}catch{}}
        fail();
      }
    },
    async loadConsent(binding,signal){
      checkSignal(signal);
      const r=requireBinding(binding);
      await assertPending(r.value.binding,signal);checkSignal(signal);
      const current=requireBinding(binding);
      if(current.rev!==r.rev)fail();
      return Object.freeze({...current.value.binding,consent_id:current.value.consent_id,administrator_approved:true,
        approved_at:current.value.approved_at,revoked_at:null,scope:WP_SCOPE});
    },
    async loadCredential(binding,consentId,signal){
      checkSignal(signal);
      const r=requireBinding(binding);
      if(r.value.consent_id!==consentId)fail();
      await assertPending(r.value.binding,signal);checkSignal(signal);
      const current=requireBinding(binding);
      if(current.rev!==r.rev||current.value.consent_id!==consentId)fail();
      return credential(current);
    },
    // Only the existing broker consumes these private methods. Registry
    // membership, site and grant are independently checked on every read.
    approval(input){
      const r=row(input?.site_id);
      if(!r||r.status!=='ready'||!sameSite(r.value.binding,input)||r.value.grant_expires_at<=now())fail();
      const {site_id,tenant_id,subject,origin}=r.value.binding;
      return Object.freeze({site_id,tenant_id,subject,origin,expires_at:Math.min(now()+60000,r.value.grant_expires_at)});
    },
    async activeCredential(approval,signal,assertGrant){
      checkSignal(signal);
      if(typeof assertGrant!=='function')fail();
      await assertGrant(approval,signal);checkSignal(signal);
      const r=row(approval.site_id);
      if(!r||r.status!=='ready'||!sameSite(r.value.binding,approval)||r.value.grant_expires_at<=now()||!r.value.pair)fail();
      if(r.value.pair.expires_at>now()+5000)return credential(r);
      // Durable compare-and-swap before using a rotating refresh token.
      // A competing request or an uncertain exchange cannot retry it.
      const claimed=change(r,'refreshing');
      let next;
      try{
        if(sync){await sync();await assertGrant(approval,signal);if(row(claimed.id)?.rev!==claimed.rev)fail();}
        checkSignal(signal);
        if(r.value.grant_expires_at<=now())fail();
        next=assertPair(await oauth.refresh(r.value.pair.refresh_token,signal),now());
        if(next.refresh_token===r.value.pair.refresh_token)fail();
        checkSignal(signal);
        await assertGrant(approval,signal);checkSignal(signal);
        if(r.value.grant_expires_at<=now())fail();
        const fresh=change(claimed,'ready',{...r.value,pair:next});
        return credential(fresh);
      }catch{
        let blocked=null;
        try{blocked=change(claimed,'blocked',{...r.value,pair:next??r.value.pair});}catch{}
        if(await revokeRemote(next??r.value.pair)&&blocked){try{change(blocked,'revoked',{...r.value,pair:null,remote_revoked:true});}catch{}}
        fail();
      }
    },
    async revoke(binding){
      // Exact private binding only. Local denial precedes any network call.
      const r=requireBinding(binding,{expired:true,status:VALID});
      if(r.status==='revoked'&&r.value.pair===null)return r.value.remote_revoked===true;
      const stopped=r.status==='revoked'?r:change(r,'revoked');
      if(sync){await sync();if(row(stopped.id)?.rev!==stopped.rev)fail();}
      if(!stopped.value.pair){
        // An exchange may be in flight; a late token pair must be revoked
        // by its losing writer. Do not report remote revocation as verified.
        return false;
      }
      if(!await revokeRemote(stopped.value.pair))return false;
      change(stopped,'revoked',{...stopped.value,pair:null,remote_revoked:true});
      if(sync)await sync();
      return true;
    },
  });
}
