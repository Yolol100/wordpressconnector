// Private first-site registration core: no route, browser page or production binding.
// The caller must authenticate the existing app token before constructing actor.
// Pinned keys and exact owner are trusted deployment inputs, never HTTP arguments.
import { AccessDenied,assertReadPrincipal,isIdentifier } from './site-policy.mjs';
import { OUTBOUND_AUDIENCE } from './outbound-read-protocol.mjs';
import { STAGING } from '../staging-config.mjs';

import {outboundOrigin,outboundPublicKey,outboundSiteKey} from './outbound-sites.mjs';
import {loadAuthorizedSitesByOrigin} from './registry.mjs';
import {createOutboundEnrollment} from './outbound-read-enrollment.mjs';
import {outwardQueue} from './outbound-read-http.mjs';
import {previewManagementOwnerGrant,confirmManagementOwnerGrant} from './outbound-management-owner-grant.mjs';

const DOMAIN='webactueel/wordpress-outbound-enrollment/v1', ttl=300;
const unavailable=()=>new AccessDenied('First WordPress approval unavailable');
const enc=new TextEncoder();
const hex=a=>Array.from(new Uint8Array(a),x=>x.toString(16).padStart(2,'0')).join('');
const rand=n=>hex(crypto.getRandomValues(new Uint8Array(n)));
const digest=async(s)=>hex(await crypto.subtle.digest('SHA-256',enc.encode(s)));
const exact=(x,keys)=>x&&typeof x==='object'&&!Array.isArray(x)&&Object.keys(x).length===keys.length&&keys.every(k=>Object.hasOwn(x,k));
const decode=(x,n)=>{
  if(typeof x!=='string'||!(n===32?/^[A-Za-z0-9_-]{43}$/:/^[A-Za-z0-9_-]{86}$/).test(x))throw unavailable();
  const bytes=Uint8Array.from(atob(x.replace(/-/g,'+').replace(/_/g,'/')+(n===32?'=':'==')),v=>v.charCodeAt(0));
  const canonical=btoa(String.fromCharCode(...bytes)).replace(/\+/g,'-').replace(/\//g,'_').replace(/=+$/,'');
  if(bytes.length!==n||x!==canonical)throw unavailable();
  return bytes;
};
const newPin=`EXISTS(SELECT 1 FROM outbound_origin_approvals a WHERE a.tenant_id=? AND a.origin=? AND a.active=1)
 AND NOT EXISTS(SELECT 1 FROM outbound_site_pins WHERE origin=? OR public_key=?)`;
const eligibleFor=auto=>`(EXISTS(SELECT 1 FROM outbound_site_pins p WHERE p.origin=? AND p.tenant_id=? AND p.public_key=? AND p.active=1)
 ${auto?'OR ('+newPin+')':''})
 AND NOT EXISTS(SELECT 1 FROM central_sites WHERE canonical_origin=?)
 AND NOT EXISTS(SELECT 1 FROM central_identity_links l WHERE l.tenant_id=? AND l.subject=? AND
 (l.status<>'active' OR l.provider<>'github' OR l.provider_subject<>l.subject OR l.revoked_at IS NOT NULL OR l.approved_at IS NULL))`;
const claim=`id=? AND tenant_id=? AND subject=? AND origin=? AND site_key=? AND server_key=? AND challenge_hash=? AND expires_at>?`;

export function createOutboundFirstApproval({db,tenant,ownerSubject,origin,sitePublicKey,serverPublicKey,now,autoPin=false}) {
  outboundOrigin(origin);
  if(!outboundPublicKey(sitePublicKey)||!outboundPublicKey(serverPublicKey)||sitePublicKey===serverPublicKey)throw unavailable();
  const siteKey=decode(sitePublicKey,32);
  decode(serverPublicKey,32);
  if(typeof db?.prepare!=='function'||typeof db?.batch!=='function'||!isIdentifier(tenant)||
    typeof ownerSubject!=='string'||!/^[1-9][0-9]{2,19}$/.test(ownerSubject)||typeof now!=='function')throw unavailable();
  const st=(sql,...v)=>db.prepare(sql).bind(...v);
  const clock=()=>{const t=now();if(!Number.isSafeInteger(t)||t<=0||t>Number.MAX_SAFE_INTEGER-ttl)throw unavailable();return t;};
  const check=a=>{
    assertReadPrincipal(a);
    if(a.tenantId!==tenant||a.subject!==ownerSubject)throw unavailable();
  };
  const eligible=eligibleFor(autoPin===true),pinArgs=[tenant,origin,origin,sitePublicKey];
  const inputArgs=[origin,tenant,sitePublicKey,...(autoPin===true?pinArgs:[]),origin,tenant,ownerSubject];
  return {
    async prepare(actor) {
      check(actor);
      const t=clock(),id=rand(16),challenge=rand(32),hash=await digest(challenge);
      const res=await db.batch([
        st('DELETE FROM outbound_first_claims WHERE tenant_id=? AND subject=? AND origin=? AND expires_at<=?',tenant,ownerSubject,origin,t),
        st(`INSERT INTO outbound_first_claims(id,tenant_id,subject,origin,site_key,server_key,challenge_hash,expires_at)
           SELECT ?,?,?,?,?,?,?,? WHERE ${eligible} ON CONFLICT(tenant_id,subject,origin) DO NOTHING RETURNING id`,
          id,tenant,ownerSubject,origin,sitePublicKey,serverPublicKey,hash,t+ttl,...inputArgs),
      ]);
      if(res[1]?.results?.[0]?.id!==id)throw unavailable();
      return {id,challenge,expires_at:t+ttl,origin,audience:OUTBOUND_AUDIENCE,server_public_key:serverPublicKey};
    },
    async complete(actor,value) {
      check(actor);
      if(!exact(value,['id','challenge','signature'])||typeof value.id!=='string'||!(/^[a-f0-9]{32}$/).test(value.id)||
        typeof value.challenge!=='string'||!(/^[a-f0-9]{64}$/).test(value.challenge))throw unavailable();
      const signature=decode(value.signature,64);
      const evidence=[value.id,tenant,ownerSubject,origin,sitePublicKey,serverPublicKey,await digest(value.challenge)];
      const record=await st(`SELECT expires_at FROM outbound_first_claims WHERE ${claim} AND ${eligible}`,...evidence,clock(),...inputArgs).first();
      if(!record)throw unavailable();
      const key=await crypto.subtle.importKey('raw',siteKey,'Ed25519',false,['verify']);
      const signed=enc.encode([DOMAIN,OUTBOUND_AUDIENCE,origin,value.id,value.challenge,serverPublicKey,record.expires_at].join('\n'));
      if(!await crypto.subtle.verify('Ed25519',key,signature,signed))throw unavailable();
      const site='site-'+rand(16), binding=rand(16), checked=clock();
      // The last two INSERTs use scalar guarded IDs. Missing current proof or
      // membership creates NULL and aborts the whole D1 transaction.
      try {
        const res=await db.batch([
          ...(autoPin===true?[st(`INSERT INTO outbound_site_pins(id,tenant_id,origin,public_key,active)
            SELECT ?,?,?,?,1 WHERE EXISTS(SELECT 1 FROM outbound_first_claims WHERE ${claim} AND expires_at=?)
            AND ${newPin} AND ${eligible}`,rand(16),tenant,origin,sitePublicKey,...evidence,checked,record.expires_at,...pinArgs,...inputArgs)]:[]),
          st(`INSERT INTO central_identity_links(provider,provider_subject,tenant_id,subject,status,approved_at)
            SELECT 'github',?,?,?,'active',CURRENT_TIMESTAMP
            WHERE EXISTS(SELECT 1 FROM outbound_first_claims WHERE ${claim} AND expires_at=?) AND ${eligible}
            ON CONFLICT DO NOTHING`,ownerSubject,tenant,ownerSubject,...evidence,checked,record.expires_at,...inputArgs),
          st(`INSERT INTO central_sites(id,tenant_id,canonical_origin,status,origin_verified,verified_at)
            SELECT ?,?,?,'active',1,CURRENT_TIMESTAMP
            WHERE EXISTS(SELECT 1 FROM outbound_first_claims WHERE ${claim} AND expires_at=?) AND ${eligible}
            AND EXISTS(SELECT 1 FROM central_identity_links WHERE tenant_id=? AND subject=? AND provider='github'
              AND provider_subject=subject AND status='active' AND approved_at IS NOT NULL AND revoked_at IS NULL)`,
            site,tenant,origin,...evidence,checked,record.expires_at,...inputArgs,tenant,ownerSubject),
          st(`INSERT INTO central_site_grants(site_id,tenant_id,subject,read_granted,write_granted)
            VALUES((SELECT id FROM central_sites WHERE id=? AND canonical_origin=? AND tenant_id=?),?,?,1,0)`,
            site,origin,tenant,tenant,ownerSubject),
          st(`INSERT INTO outbound_read_bindings(id,tenant_id,site_id,subject,origin,public_key,active)
            VALUES(?,?,(SELECT id FROM central_sites WHERE id=? AND canonical_origin=? AND tenant_id=?),?,?,?,1) RETURNING id`,
            binding,tenant,site,origin,tenant,ownerSubject,origin,sitePublicKey),
          st('DELETE FROM outbound_first_claims WHERE id=? AND site_key=? AND server_key=?',value.id,sitePublicKey,serverPublicKey),
        ]);
        if(res[autoPin===true?4:3]?.results?.[0]?.id!==binding)throw unavailable();
        return {site_id:site,binding_id:binding,origin,access:'read'};
      }catch{throw unavailable();}
    },
  };
}

/** Private Worker service controller only. No public path or MCP registration. */
export function createPrivateOutboundFirstSetup(env) {
  if(env?.OUTBOUND_FIRST_SETUP_ENABLED!=='1'||env.MCP_SERVER_URL!==OUTBOUND_AUDIENCE+'/mcp'||
      env.AUTH_SERVER_URL!==STAGING.issuer||typeof env.OUTBOUND_FIRST_BROWSER_CLIENT_ID!=='string'||
      !/^[A-Za-z0-9_-]{12,128}$/.test(env.OUTBOUND_FIRST_BROWSER_CLIENT_ID)||
      typeof env.AUTH_SERVER?.validateToken!=='function')throw unavailable();
  const tenant=env.OUTBOUND_FIRST_TENANT, ownerSubject=env.OUTBOUND_FIRST_OWNER;
  const serverPublicKey=env.OUTBOUND_FIRST_SERVER_PUBLIC_KEY;
  if(!outboundPublicKey(serverPublicKey))throw unavailable();
  const api=(origin,sitePublicKey,autoPin)=>createOutboundFirstApproval({db:env.REGISTRY,tenant,ownerSubject,origin,
    sitePublicKey,serverPublicKey,autoPin,
    now:()=>Math.floor(Date.now()/1000)});
  async function identity(token) {
    if(typeof token!=='string'||!/^[\x21-\x7e]{20,4096}$/.test(token))throw unavailable();
    let v;
    try{ v=await env.AUTH_SERVER.validateToken(env.MCP_SERVER_URL,token); }catch{throw unavailable();}
    if(!v||v.audience!==env.MCP_SERVER_URL||v.props?.tenantId!==tenant||v.props?.userId!==ownerSubject||
      v.userId!==ownerSubject||v.clientId!==env.OUTBOUND_FIRST_BROWSER_CLIENT_ID||!Array.isArray(v.scope)||v.scope.length!==1||v.scope[0]!=='sites:read')throw unavailable();
    return {verified:true,tenantId:tenant,subject:ownerSubject,scopes:['sites:read']};
  }
  // The same browser flow registers a new origin or renews an independently
  // authorized existing site after its previous binding is retired. A
  // revoked/pending central site cannot be revived by either branch.
  const renew=createOutboundEnrollment({db:env.REGISTRY,serverPublicKey});
  async function target(actor,origin,candidate){
    outboundOrigin(origin);
    if(candidate!==undefined&&(!outboundPublicKey(candidate)||candidate===serverPublicKey))throw unavailable();
    const {sites:authorized}=await loadAuthorizedSitesByOrigin(env.REGISTRY,actor,origin);
    const row=await env.REGISTRY.prepare('SELECT public_key,tenant_id FROM outbound_site_pins WHERE origin=? AND active=1').bind(origin).first();
    if(row){
      const publicKey=await outboundSiteKey(env.REGISTRY,actor.tenantId,origin,serverPublicKey);
      if(candidate!==undefined&&candidate!==publicKey)throw unavailable();
      return {publicKey,siteId:authorized[0]?.site_id,autoPin:false};
    }
    // The existing origin approval is an independent operator action. An
    // unrecognized or previously retired origin/key cannot self-approve.
    if(authorized.length||candidate===undefined)throw unavailable();
    const allowed=await env.REGISTRY.prepare('SELECT ? AS origin WHERE EXISTS(SELECT 1 FROM outbound_origin_approvals WHERE tenant_id=? AND origin=? AND active=1)'+
      ' AND NOT EXISTS(SELECT 1 FROM outbound_site_pins WHERE origin=? OR public_key=?)')
      .bind(origin,actor.tenantId,origin,origin,candidate).first();
    if(allowed?.origin!==origin)throw unavailable();
    return {publicKey:candidate,siteId:undefined,autoPin:true};
  }
  const current=(actor,selected,origin)=>env.REGISTRY.prepare('SELECT id FROM outbound_current_bindings WHERE tenant_id=? AND subject=? AND site_id=? AND origin=? AND public_key=?')
    .bind(actor.tenantId,actor.subject,selected.siteId,origin,selected.publicKey).first();
  return {
    async managementGrantPreview(token,origin){
      return previewManagementOwnerGrant(env,await identity(token),origin);
    },
    async managementGrantConfirm(token,origin,snapshot){
      return confirmManagementOwnerGrant(env,await identity(token),origin,snapshot);
    },
    async prepare(token,origin,candidate){
      const actor=await identity(token),selected=await target(actor,origin,candidate);
      // Validate the actual bound signer and result encryption before a grant
      // can be created, not merely the shape of the public key.
      await outwardQueue(env,true);
      if(selected.siteId&&candidate!==undefined){
        const binding=await current(actor,selected,origin);
        if(binding)return {id:rand(16),challenge:rand(32),expires_at:Math.floor(Date.now()/1000)+ttl,origin,
          audience:OUTBOUND_AUDIENCE,server_public_key:serverPublicKey,recovery_binding:binding.id};
      }
      return selected.siteId
        ? renew.prepare(actor,selected.siteId,selected.publicKey)
        : api(origin,selected.publicKey,selected.autoPin).prepare(actor);
    },
    async complete(token,origin,proof,candidate,recovery){
      const actor=await identity(token),selected=await target(actor,origin,candidate);
      await outwardQueue(env,true);
      // A lost response may recover the exact current binding through a fresh
      // one-use encrypted browser session and signed site proof. Never create
      // or restore rights through the recovery branch.
      if(recovery!==undefined){
        if(!selected.siteId||!exact(recovery,['id','challenge','expires_at','origin','audience','server_public_key','recovery_binding'])||
          !exact(proof,['id','challenge','signature'])||recovery.id!==proof.id||recovery.challenge!==proof.challenge||
          !/^[a-f0-9]{32}$/.test(recovery.id)||!/^[a-f0-9]{64}$/.test(recovery.challenge)||
          recovery.origin!==origin||recovery.audience!==OUTBOUND_AUDIENCE||recovery.server_public_key!==serverPublicKey||
          !Number.isSafeInteger(recovery.expires_at)||recovery.expires_at<=Math.floor(Date.now()/1000)||
          recovery.expires_at>Math.floor(Date.now()/1000)+ttl)throw unavailable();
        const key=await crypto.subtle.importKey('raw',decode(selected.publicKey,32),'Ed25519',false,['verify']);
        const signed=enc.encode([DOMAIN,OUTBOUND_AUDIENCE,origin,proof.id,proof.challenge,serverPublicKey,recovery.expires_at].join('\n'));
        if(!await crypto.subtle.verify('Ed25519',key,decode(proof.signature,64),signed))throw unavailable();
        const row=await current(actor,selected,origin);
        if(!row||row.id!==recovery.recovery_binding||recovery.expires_at<=Math.floor(Date.now()/1000))throw unavailable();
        return {site_id:selected.siteId,binding_id:row.id,origin,access:'read'};
      }
      if(!selected.siteId)return api(origin,selected.publicKey,selected.autoPin).complete(actor,proof);
      const result=await renew.complete(actor,selected.siteId,proof);
      return {site_id:selected.siteId,binding_id:result.binding_id,origin:result.origin,access:'read'};
    },
  };
}
