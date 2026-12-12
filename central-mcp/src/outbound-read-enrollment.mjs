// Private enrollment core. Never expose a raw challenge via MCP, a URL or a log.
import { AccessDenied, assertReadPrincipal, isIdentifier } from './site-policy.mjs';
import { loadAuthorizedSiteRead } from './registry.mjs';
import { OUTBOUND_ACTION,OUTBOUND_AUDIENCE } from './outbound-read-protocol.mjs';

import {outboundSiteKey} from './outbound-sites.mjs';

const enc=new TextEncoder(), domain='webactueel/wordpress-outbound-enrollment/v1';
const h32=x=>typeof x==='string'&&/^[a-f0-9]{32}$/.test(x);
const h64=x=>typeof x==='string'&&/^[a-f0-9]{64}$/.test(x);
const b64=x=>btoa(String.fromCharCode(...x)).replace(/\+/g,'-').replace(/\//g,'_').replace(/=+$/,'');
const decode=(x,n)=>{
  if(typeof x!=='string'||!new RegExp('^[A-Za-z0-9_-]{'+(n===32?'43':'86')+'}$').test(x))throw unavailable();
  const b=Uint8Array.from(atob(x.replace(/-/g,'+').replace(/_/g,'/')+(n===32?'=':'==')),c=>c.charCodeAt(0));
  if(b.length!==n||b64(b)!==x)throw unavailable();
  return b;
};
const unavailable=()=>new AccessDenied('Outbound enrollment unavailable');
const hex=a=>Array.from(new Uint8Array(a),x=>x.toString(16).padStart(2,'0')).join('');
const digest=async(s)=>hex(await crypto.subtle.digest('SHA-256',enc.encode(s)));
const rand=n=>hex(crypto.getRandomValues(new Uint8Array(n)));
const active=`SELECT s.tenant_id,s.id,g.subject,s.canonical_origin FROM central_sites s
 JOIN central_site_grants g ON s.id=g.site_id AND s.tenant_id=g.tenant_id
 JOIN central_identity_links l ON l.tenant_id=s.tenant_id AND l.subject=g.subject
 WHERE s.id=? AND s.tenant_id=? AND g.subject=? AND s.canonical_origin=?
 AND s.status='active' AND s.origin_verified=1 AND s.revoked_at IS NULL
 AND g.read_granted=1 AND g.revoked_at IS NULL AND l.provider='github' AND l.provider_subject=g.subject
 AND l.status='active' AND l.approved_at IS NOT NULL AND l.revoked_at IS NULL`;
const scopeKeys=['id','challenge','signature'];
const exact=(o,keys)=>o&&typeof o==='object'&&!Array.isArray(o)&&Object.keys(o).length===keys.length&&keys.every(k=>Object.hasOwn(o,k));

export function createOutboundEnrollment({db,serverPublicKey,now=()=>Math.floor(Date.now()/1000)}) {
  decode(serverPublicKey,32);
  if(typeof db?.prepare!=='function'||typeof db?.batch!=='function'||typeof now!=='function')throw unavailable();
  const st=(sql,...args)=>db.prepare(sql).bind(...args);
  const clock=()=>{const t=now();if(!Number.isSafeInteger(t)||t<1||t>Number.MAX_SAFE_INTEGER-300)throw unavailable();return t;};
  async function owner(actor,site) {
    assertReadPrincipal(actor);
    if(!isIdentifier(site))throw unavailable();
    const p={verified:true,tenantId:actor.tenantId,subject:actor.subject,scopes:['sites:read']};
    const {origin}=await loadAuthorizedSiteRead(db,p,site,OUTBOUND_ACTION);
    await outboundSiteKey(db,p.tenantId,origin,serverPublicKey);
    return [site,p.tenantId,p.subject,origin];
  }
  return {
    // expectedPublicKey must have been independently read/compared by the owner
    // in verified wp-admin. A browser controller must enforce that confirmation.
    async prepare(actor,site,expectedPublicKey) {
      decode(expectedPublicKey,32);
      const args=await owner(actor,site), origin=args[3];
      if(expectedPublicKey!==await outboundSiteKey(db,actor.tenantId,origin,serverPublicKey))throw unavailable();
      const t=clock(), id=rand(16), challenge=rand(32), hash=await digest(challenge);
      const res=await db.batch([
        st('DELETE FROM outbound_read_enrollment WHERE site_id=? AND tenant_id=? AND subject=? AND origin=? AND expires_at<=?',...args,t),
        st(`INSERT INTO outbound_read_enrollment(id,tenant_id,site_id,subject,origin,site_key,challenge_hash,expires_at)
          SELECT ?,s.tenant_id,s.id,s.subject,s.canonical_origin,?,?,? FROM (${active}) s
          WHERE EXISTS(SELECT 1 FROM outbound_site_pins p WHERE p.tenant_id=s.tenant_id AND p.origin=s.canonical_origin AND p.public_key=? AND p.active=1)
          AND NOT EXISTS(SELECT 1 FROM outbound_current_bindings b WHERE b.tenant_id=s.tenant_id AND b.site_id=s.id AND b.subject=s.subject)
          ON CONFLICT(tenant_id,site_id,subject) DO NOTHING RETURNING id`,id,expectedPublicKey,hash,t+300,...args,expectedPublicKey),
      ]);
      if(res[1]?.results?.[0]?.id!==id)throw unavailable();
      return {id,challenge,expires_at:t+300,origin,audience:OUTBOUND_AUDIENCE,server_public_key:serverPublicKey};
    },
    async complete(actor,site,proof) {
      if(!exact(proof,scopeKeys)||!h32(proof.id)||!h64(proof.challenge))throw unavailable();
      const signature=decode(proof.signature,64);
      const args=await owner(actor,site), origin=args[3], hash=await digest(proof.challenge);
      const where='id=? AND site_id=? AND tenant_id=? AND subject=? AND origin=? AND challenge_hash=? AND expires_at>?';
      const evidence=[proof.id,...args,hash];
      const record=await st(`SELECT site_key,expires_at FROM outbound_read_enrollment WHERE ${where}`,...evidence,clock()).first();
      if(!record||record.site_key!==await outboundSiteKey(db,actor.tenantId,origin,serverPublicKey))throw unavailable();
      const key=await crypto.subtle.importKey('raw',decode(record.site_key,32),'Ed25519',false,['verify']);
      const signed=enc.encode([domain,OUTBOUND_AUDIENCE,origin,proof.id,proof.challenge,serverPublicKey,record.expires_at].join('\n'));
      if(!await crypto.subtle.verify('Ed25519',key,signature,signed))throw unavailable();
      const next=rand(16);
      const res=await db.batch([
        st(`INSERT INTO outbound_read_bindings(id,tenant_id,site_id,subject,origin,public_key,active)
          SELECT ?,c.tenant_id,c.site_id,c.subject,c.origin,c.site_key,1
          FROM outbound_read_enrollment c WHERE ${where} AND c.site_key=? AND c.expires_at=? AND EXISTS(SELECT 1 FROM outbound_site_pins p WHERE p.tenant_id=c.tenant_id AND p.origin=c.origin AND p.public_key=c.site_key AND p.active=1) AND EXISTS(${active})
          ON CONFLICT DO NOTHING RETURNING id`,next,...evidence,clock(),record.site_key,record.expires_at,...args),
        st('DELETE FROM outbound_read_enrollment WHERE id=? AND EXISTS(SELECT 1 FROM outbound_read_bindings WHERE id=?)',proof.id,next),
      ]);
      if(res[0]?.results?.[0]?.id!==next)throw unavailable();
      return {binding_id:next,origin};
    },
    // Rotation is explicit retire-then-enroll; never overwrite an active binding.
    async retire(actor,site,binding) {
      if(!h32(binding))throw unavailable();
      const args=await owner(actor,site);
      const row=await st(`UPDATE outbound_read_bindings SET active=0 WHERE id=? AND site_id=? AND tenant_id=?
        AND subject=? AND origin=? AND active=1 AND EXISTS(${active}) RETURNING id`,binding,...args,...args).first();
      return row?.id===binding;
    },
  };
}
