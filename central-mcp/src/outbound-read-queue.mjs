// Internal opt-in queue only. This module registers no endpoints or tools.
import { assertReadPrincipal, AccessDenied, isIdentifier } from './site-policy.mjs';
import { loadAuthorizedSiteRead } from './registry.mjs';
import { makeReadJob, verifySiteMessage, OUTBOUND_ACTION, OUTBOUND_AUDIENCE } from './outbound-read-protocol.mjs';

import {outboundPublicKey,outboundSiteKey} from './outbound-sites.mjs';

const enc = new TextEncoder();
const id = () => Array.from(crypto.getRandomValues(new Uint8Array(16)), x => x.toString(16).padStart(2, '0')).join('');
const isId = x => typeof x === 'string' && /^[a-f0-9]{32}$/.test(x);
const aad = (binding, job) => enc.encode(JSON.stringify(['wp-outbound-read/v1', binding, job]));
const b64 = a => btoa(String.fromCharCode(...new Uint8Array(a)));
const bytes = s => Uint8Array.from(atob(s), c => c.charCodeAt(0));
const unavailable = () => new AccessDenied('Outbound site read unavailable');
const current = 'SELECT 1 FROM outbound_current_bindings b WHERE b.id=outbound_read_jobs.binding_id';
export const OUTBOUND_JOB_TTL=1800;
const OUTBOUND_RESULT_TTL=300;
const receipt = `EXISTS(SELECT 1 FROM outbound_read_receipts n
 WHERE n.binding_id=outbound_read_jobs.binding_id AND n.nonce=? AND n.attempt=?)`;

export function createOutboundReadQueue({db, jobKey, resultKey, now, serverPublicKey, wakeOrigin=null}) {
  if (typeof db?.prepare!=='function' || typeof db?.batch!=='function' || jobKey?.type!=='private' ||
      jobKey.algorithm?.name!=='Ed25519' || !jobKey.usages.includes('sign') ||
      resultKey?.type!=='secret' || resultKey.extractable!==false || resultKey.algorithm?.name!=='AES-GCM' || resultKey.algorithm.length!==256 ||
      !['encrypt','decrypt'].every(x=>resultKey.usages.includes(x)) || typeof now!=='function' || !outboundPublicKey(serverPublicKey)) throw unavailable();
  const st = (sql,...args) => db.prepare(sql).bind(...args);
  const time = () => { const t=now(); if(!Number.isSafeInteger(t)||t<0)throw unavailable(); return t; };
  const receiptStmt = (binding,m,attempt,t) => st(`INSERT INTO outbound_read_receipts(binding_id,nonce,attempt,expires_at)
    SELECT id,?,?,? FROM outbound_current_bindings WHERE id=? AND ? BETWEEN ? AND ?
    ON CONFLICT(binding_id,nonce) DO NOTHING`,m.nonce,attempt,t+45,binding,m.ts,t-30,t+5);
  const prune = (binding,t) => st('DELETE FROM outbound_read_receipts WHERE binding_id=? AND expires_at<=?',binding,t);
  const author = (actor,site) => {if(!isIdentifier(site))throw unavailable();return assertReadPrincipal(actor);};
  async function bindingForPoll(binding,kind,body,signature) {
    if(!isId(binding))throw unavailable();
    const row=await st('SELECT origin,public_key FROM outbound_current_bindings WHERE id=?',binding).first();
    if(!row||!outboundPublicKey(row.public_key)||row.public_key===serverPublicKey)throw unavailable();
    const scope={aud:OUTBOUND_AUDIENCE,site:row.origin,grant:binding};
    const key=await crypto.subtle.importKey('jwk',{kty:'OKP',crv:'Ed25519',x:row.public_key},'Ed25519',false,['verify']);
    return {scope,m:await verifySiteMessage(key,kind,body,signature,scope,time())};
  }

  const purgeExpired=async()=>{
    const t=time();
    return db.batch([
      st('DELETE FROM outbound_read_jobs WHERE id IN (SELECT id FROM outbound_read_jobs WHERE expires_at<=? ORDER BY expires_at LIMIT 100)',t),
      st(`DELETE FROM outbound_read_receipts WHERE (binding_id,nonce) IN
        (SELECT binding_id,nonce FROM outbound_read_receipts WHERE expires_at<=? ORDER BY expires_at LIMIT 100)`,t),
    ]);
  };
  return {
    purgeExpired,
    async enqueue(actor,site,action) {
      author(actor,site);
      if(action!==OUTBOUND_ACTION)throw unavailable();
      const {origin}=await loadAuthorizedSiteRead(db,actor,site,action);
      const siteKey=await outboundSiteKey(db,actor.tenantId,origin,serverPublicKey);
      // Bounded cleanup after authorization; expired results of offline sites cannot be disclosed.
      await purgeExpired();
      const t=time(),job=id();
      const res=await db.batch([
        st(`DELETE FROM outbound_read_jobs WHERE expires_at<=? AND binding_id IN
          (SELECT id FROM outbound_current_bindings WHERE tenant_id=? AND subject=? AND site_id=? AND origin=?)`,
          t,actor.tenantId,actor.subject,site,origin),
        st(`INSERT INTO outbound_read_jobs(id,binding_id,expires_at,state)
          SELECT ?,id,?,'queued' FROM outbound_current_bindings WHERE tenant_id=? AND subject=? AND site_id=? AND origin=? AND public_key=?
          ON CONFLICT(binding_id) DO NOTHING RETURNING id`,job,t+OUTBOUND_JOB_TTL,actor.tenantId,actor.subject,site,origin,siteKey),
      ]);
      if(res[1]?.results?.[0]?.id!==job)throw unavailable();
      return job;
    },
    async poll(binding,body,signature) {
      const {scope,m}=await bindingForPoll(binding,'poll',body,signature);
      if(m.wake_job!==undefined&&scope.site!==wakeOrigin)throw unavailable();
      const t=time(),attempt=id(),lease=id();
      // A signed poll timestamp is a monotonic, durable per-binding replay
      // barrier. One row is updated even when there is no job; no idle nonce
      // log or expiry-index churn. Result/revoke retain their nonce receipts.
      const res=await db.batch([
        st(`INSERT INTO outbound_poll_clock(binding_id,last_ts,attempt)
          SELECT id,?,? FROM outbound_current_bindings WHERE id=? AND ? BETWEEN ? AND ?
          ON CONFLICT(binding_id) DO UPDATE SET last_ts=excluded.last_ts,attempt=excluded.attempt
          WHERE excluded.last_ts>outbound_poll_clock.last_ts RETURNING binding_id`,m.ts,attempt,binding,m.ts,t-30,t+5),
        prune(binding,t),
        st('DELETE FROM outbound_read_jobs WHERE binding_id=? AND expires_at<=?',binding,t),
        st(`UPDATE outbound_read_jobs SET state='leased',lease=?,lease_until=MIN(expires_at,?)
          WHERE binding_id=? AND expires_at>? AND (state='queued' OR (state='leased' AND lease_until<=?)) AND (? IS NULL OR id=?)
          AND EXISTS(${current}) AND EXISTS(SELECT 1 FROM outbound_poll_clock c
            WHERE c.binding_id=outbound_read_jobs.binding_id AND c.attempt=?)
          RETURNING id,lease_until`,lease,t+25,binding,t,t,m.wake_job??null,m.wake_job??null,attempt),
      ]);
      const row=res[3]?.results?.[0];
      if(!row)return null;
      const after=time();
      if(row.lease_until<=after||!await st('SELECT id FROM outbound_current_bindings WHERE id=?',binding).first())throw unavailable();
      return makeReadJob(jobKey,scope,{nonce:m.nonce,job:row.id,lease,exp:row.lease_until},after);
    },
    async submit(binding,body,signature) {
      const {m}=await bindingForPoll(binding,'result',body,signature);
      const iv=crypto.getRandomValues(new Uint8Array(12));
      const cipher=await crypto.subtle.encrypt({name:'AES-GCM',iv,additionalData:aad(binding,m.job)},resultKey,enc.encode(JSON.stringify(m.identity)));
      const value=b64(iv)+'.'+b64(cipher);
      const t=time(),attempt=id();
      const res=await db.batch([
        prune(binding,t),receiptStmt(binding,m,attempt,t),
        st(`UPDATE outbound_read_jobs SET state='ready',ciphertext=?,expires_at=MIN(expires_at,?),lease=NULL,lease_until=NULL
          WHERE id=? AND binding_id=? AND state='leased' AND lease=? AND lease_until>? AND expires_at>?
          AND EXISTS(${current}) AND ${receipt} RETURNING id`,
          value,t+OUTBOUND_RESULT_TTL,m.job,binding,m.lease,t,t,m.nonce,attempt),
      ]);
      return res[2]?.results?.[0]?.id===m.job;
    },
    async revoke(binding,body,signature) {
      const {m}=await bindingForPoll(binding,'revoke',body,signature);
      const t=time(),attempt=id();
      const res=await db.batch([
        prune(binding,t),receiptStmt(binding,m,attempt,t),
        st(`UPDATE outbound_read_bindings SET active=0 WHERE id=? AND active=1
          AND EXISTS(SELECT 1 FROM outbound_current_bindings b WHERE b.id=outbound_read_bindings.id)
          AND EXISTS(SELECT 1 FROM outbound_read_receipts n WHERE n.binding_id=outbound_read_bindings.id AND n.nonce=? AND n.attempt=?)
          RETURNING id`,binding,m.nonce,attempt),
      ]);
      return res[2]?.results?.[0]?.id===binding;
    },
    async take(actor,site,job) {
      author(actor,site);
      if(!isId(job))throw unavailable();
      const {origin}=await loadAuthorizedSiteRead(db,actor,site,OUTBOUND_ACTION);
      const siteKey=await outboundSiteKey(db,actor.tenantId,origin,serverPublicKey);
      const res=await st(`DELETE FROM outbound_read_jobs WHERE id=? AND state='ready' AND expires_at>?
        AND EXISTS(${current} AND b.tenant_id=? AND b.subject=? AND b.site_id=? AND b.origin=? AND b.public_key=?)
        RETURNING binding_id,ciphertext`,job,time(),actor.tenantId,actor.subject,site,origin,siteKey).first();
      if(!res)return null;
      const [iv,content]=res.ciphertext.split('.');
      const out=await crypto.subtle.decrypt({name:'AES-GCM',iv:bytes(iv),additionalData:aad(res.binding_id,job)},resultKey,bytes(content));
      // Disclose only while the same enrollment remains approved after decrypting.
      if(!await st('SELECT id FROM outbound_current_bindings WHERE id=? AND tenant_id=? AND subject=? AND site_id=? AND origin=? AND public_key=?',
          res.binding_id,actor.tenantId,actor.subject,site,origin,siteKey).first())throw unavailable();
      return JSON.parse(new TextDecoder('utf-8',{fatal:true}).decode(out));
    },
  };
}
