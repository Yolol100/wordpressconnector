// Private broker and separate approval authority. Neither is a public HTTP
// handler. The site port and owner verifier MUST be independently accepted.
// The existing read credential cannot execute these operations.
import {canonicalSiteOrigin} from './site-policy.mjs';
import {CAPABILITIES,exact,deny,HEX,operation,checkValue,nativePlan} from './management-policy.mjs';

const grant= `SELECT m.grant_epoch FROM central_management_grants m
 JOIN central_sites s ON s.id=m.site_id AND s.tenant_id=m.tenant_id
 JOIN central_site_grants g ON g.site_id=s.id AND g.tenant_id=s.tenant_id AND g.subject=m.subject
 JOIN central_identity_links l ON l.tenant_id=s.tenant_id AND l.subject=g.subject
 WHERE m.tenant_id=? AND m.subject=? AND m.site_id=? AND s.canonical_origin=?
 AND m.capability=? AND m.target_key=? AND m.approved_at<=? AND m.revoked_at IS NULL
 AND s.status='active' AND s.origin_verified=1 AND s.revoked_at IS NULL
 AND g.read_granted=1 AND g.write_granted=1 AND g.revoked_at IS NULL
 AND l.provider='github' AND l.provider_subject=g.subject AND l.status='active'
 AND l.approved_at IS NOT NULL AND l.revoked_at IS NULL`;
const currentGrant='EXISTS ('+grant+' AND m.grant_epoch=?)';
const match='tenant_id=? AND subject=? AND site_id=? AND origin=? AND request_id=? AND capability=? AND target_key=? AND grant_epoch=? AND value_mac=?';
const pending='AND expires_at>? AND approved_at IS NULL AND consumed_at IS NULL';
const approved='AND expires_at>? AND approved_at IS NOT NULL AND approved_at<=? AND consumed_at IS NULL';
const validKey=key=>key?.type==='secret'&&key.extractable===false&&key.algorithm?.name==='HMAC'&&
  key.algorithm?.hash?.name==='SHA-256'&&key.algorithm?.length>=256&&key.usages?.includes('sign');
const ids=['tenant_id','subject','site_id','origin','request_id','capability','target_key'];
const idOf=op=>Object.freeze(Object.fromEntries(ids.map(k=>[k,op[k]])));
const baseOf=op=>[op.tenant_id,op.subject,op.site_id,op.origin,op.capability,op.target_key];
const hex=bytes=>Array.from(new Uint8Array(bytes),b=>b.toString(16).padStart(2,'0')).join('');
const enc=new TextEncoder();
async function mac(key,op,epoch,purpose,value){
  return hex(await crypto.subtle.sign('HMAC',key,enc.encode(JSON.stringify(['management-v1',purpose,...Object.values(idOf(op)),epoch,value]))));
}
async function bounded(run){
  const ctl=new AbortController();let timer;
  try{
    const deadline=new Promise((_,reject)=>{timer=setTimeout(()=>{ctl.abort();reject(new Error('Management deadline'));},8000);});
    return await Promise.race([Promise.resolve().then(()=>run(ctl.signal)),deadline]);
  }catch{deny();}finally{clearTimeout(timer);ctl.abort();}
}
function composition({registry,origin,key,site,now=Date.now}={}){
  if(canonicalSiteOrigin(origin)!==origin||typeof registry?.prepare!=='function'||!validKey(key)||
     !['preview','read','apply'].every(k=>typeof site?.[k]==='function')||typeof now!=='function')deny();
  const time=()=>{const t=Math.floor(now()/1000);if(!Number.isSafeInteger(t)||t<=0||t>Number.MAX_SAFE_INTEGER-300)deny();return t;};
  async function first(sql,args,signal){
    signal.throwIfAborted();const row=await registry.prepare(sql).bind(...args).first();signal.throwIfAborted();return row;
  }
  async function write(sql,args,signal){
    signal.throwIfAborted();const r=await registry.prepare(sql).bind(...args).run();signal.throwIfAborted();
    if(r?.success!==true||r.meta?.changes!==1)deny();
  }
  async function loadGrant(op,signal,expected){
    const row=await first(grant,[...baseOf(op),time()],signal);
    if(typeof row?.grant_epoch!=='string'||!HEX.test(row.grant_epoch)||(expected!==undefined&&row.grant_epoch!==expected))deny();
    return row.grant_epoch;
  }
  const grantArgs=(op,epoch,t)=>[...baseOf(op),t,epoch];
  const boundOf=async(op,epoch)=>[op.tenant_id,op.subject,op.site_id,op.origin,op.request_id,op.capability,op.target_key,epoch,
    await mac(key,op,epoch,'wanted',op.value)];
  function receipt(op,r,fields){
    const scope=CAPABILITIES[op.capability].nativeScope;
    if(!exact(r,[...ids,'environment','native_scope',...fields])||ids.some(k=>r[k]!==op[k])||
       r.environment!=='staging'||r.native_scope!==scope)deny();
    return r;
  }
  // The trusted site port must return ONLY the approved field/file, after
  // native identity/role/target/secret checks. Read is independent of apply.
  async function readState(op,signal,preview=false){
    signal.throwIfAborted();
    const id=idOf(op);
    const input=Object.freeze({...id,target:op.target,...(preview?{value:op.value}:{})});
    const r=receipt(op,await (preview?site.preview(input,signal):site.read(input,signal)),['snapshot','value']);
    signal.throwIfAborted();
    if(typeof r.snapshot!=='string'||!HEX.test(r.snapshot))deny();
    return Object.freeze({snapshot:r.snapshot,value:checkValue(op.capability,r.value)});
  }
  function fresh(row,t){
    if(typeof row?.snapshot!=='string'||!HEX.test(row.snapshot)||typeof row.before_mac!=='string'||!HEX.test(row.before_mac)||
       !Number.isSafeInteger(row.expires_at)||row.expires_at<=t||row.expires_at>t+300)deny();
    return row;
  }
  async function confirmBefore(op,epoch,row,signal){
    const before=await readState(op,signal);
    if(before.snapshot!==row.snapshot||await mac(key,op,epoch,'before',before.value)!==row.before_mac)deny();
    await loadGrant(op,signal,epoch);
    if(time()>=row.expires_at)deny();
    return before;
  }
  async function unresolved(op,signal){
    const r=await first('SELECT 1 AS blocked FROM central_management_intents WHERE origin=? AND capability=? AND target_key=? AND consumed_at IS NOT NULL AND verified_at IS NULL',
      [op.origin,op.capability,op.target_key],signal);
    if(r)deny();
  }
  return {time,first,write,loadGrant,grantArgs,boundOf,receipt,readState,fresh,confirmBefore,unresolved,
    parse:input=>operation(input,origin),key};
}

export function createManagementBroker(config){
  const p=composition(config),site=config.site;
  return Object.freeze({async manage(input){
    return bounded(async signal=>{
      if(!exact(input,['tenant_id','subject','site_id','origin','request_id','capability','target','value','mode'])||
        !['preview','apply'].includes(input.mode))deny();
      const {mode,...raw}=input,op=p.parse(raw);
      const epoch=await p.loadGrant(op,signal);
      const bound=await p.boundOf(op,epoch);
      await p.unresolved(op,signal);
      if(mode==='preview'){
        const start=p.time(),before=await p.readState(op,signal,true),t=p.time();
        if(t>=start+300||before.value===op.value)deny();
        const beforeMac=await mac(p.key,op,epoch,'before',before.value);
        await p.write(`INSERT INTO central_management_intents
          (tenant_id,subject,site_id,origin,request_id,capability,target_key,grant_epoch,value_mac,before_mac,snapshot,expires_at)
          SELECT ?,?,?,?,?,?,?,?,?,?,?,? WHERE ${currentGrant} ON CONFLICT DO NOTHING`,
          [...bound,beforeMac,before.snapshot,start+300,...p.grantArgs(op,epoch,p.time())],signal);
        await p.loadGrant(op,signal,epoch);
        return {...idOf(op),state:'preview',before:before.value,expires_at:start+300};
      }
      const t=p.time();
      const row=p.fresh(await p.first(`SELECT snapshot,before_mac,expires_at FROM central_management_intents
        WHERE ${match} ${approved} AND ${currentGrant}`,
        [...bound,t,t,...p.grantArgs(op,epoch,t)],signal),p.time());
      const before=await p.confirmBefore(op,epoch,row,signal);
      const claim=p.time();
      // The partial unique index serializes different IDs/users for the same
      // target. A consumed but unverified intent is never automatically reset.
      await p.write(`UPDATE central_management_intents SET consumed_at=?
        WHERE ${match} ${approved} AND snapshot=? AND before_mac=? AND expires_at=? AND ${currentGrant}`,
        [claim,...bound,claim,claim,row.snapshot,row.before_mac,row.expires_at,...p.grantArgs(op,epoch,claim)],signal);
      await p.loadGrant(op,signal,epoch);
      if(p.time()>=row.expires_at)deny();
      const beforeSha=op.capability==='file_text'?hex(await crypto.subtle.digest('SHA-256',enc.encode(before.value))):undefined;
      const plan=nativePlan(op,{snapshot:row.snapshot,before_sha256:beforeSha});
      await p.loadGrant(op,signal,epoch);
      // No arbitrary native action or incoming central bearer. The accepted
      // native controller must rebuild the fixed plan and revalidate the
      // exact capability, snapshot and deadline under its own mutation lock.
      signal.throwIfAborted();if(p.time()>=row.expires_at)deny();
      const result=p.receipt(op,await site.apply(Object.freeze({...idOf(op),target:op.target,value:op.value,
        snapshot:row.snapshot,expires_at:row.expires_at,native_request:plan.apply}),signal),['state']);
      if(result.state!=='applied')deny();
      const read=await p.readState(op,signal);
      await p.loadGrant(op,signal,epoch);
      const end=p.time();
      if(read.value!==op.value||read.snapshot===row.snapshot||end<claim||end>=row.expires_at)deny();
      await p.write(`UPDATE central_management_intents SET verified_at=? WHERE ${match}
        AND consumed_at=? AND verified_at IS NULL AND snapshot=? AND expires_at>? AND ${currentGrant}`,
        [end,...bound,claim,row.snapshot,end,...p.grantArgs(op,epoch,end)],signal);
      await p.loadGrant(op,signal,epoch);
      return {...idOf(op),state:'verified',value:read.value};
    });
  }});
}

// Only the separately authenticated owner UI may call this authority. Its
// verifier must independently check WordPress administrator capability and
// consume fresh, CSRF-protected consent for the exact before/after values,
// site, target, request, snapshot and grant epoch. Never bind it to MCP.
export function createManagementApproval(config){
  const p=composition(config),verify=config.verifyOwner;
  if(typeof verify!=='function')deny();
  return Object.freeze({async approve(input,ownerContext){
    return bounded(async signal=>{
      const op=p.parse(input),epoch=await p.loadGrant(op,signal),bound=await p.boundOf(op,epoch);
      await p.unresolved(op,signal);
      const start=p.time();
      const row=p.fresh(await p.first(`SELECT snapshot,before_mac,expires_at FROM central_management_intents
        WHERE ${match} ${pending} AND ${currentGrant}`,[...bound,start,...p.grantArgs(op,epoch,start)],signal),p.time());
      const before=await p.confirmBefore(op,epoch,row,signal);
      const binding=Object.freeze({...idOf(op),grant_epoch:epoch,value_mac:bound.at(-1),before_mac:row.before_mac,snapshot:row.snapshot,expires_at:row.expires_at});
      const proof=await verify(Object.freeze({...binding,target:op.target,before:before.value,value:op.value}),ownerContext,signal);
      signal.throwIfAborted();
      const t=p.time();
      if(!exact(proof,[...Object.keys(binding),'administrator_approved','verified_at'])||
        !Object.keys(binding).every(k=>proof[k]===binding[k])||proof.administrator_approved!==true||
        !Number.isSafeInteger(proof.verified_at)||proof.verified_at<start||proof.verified_at>t||
        t<start||t-start>8||t>=row.expires_at)deny();
      await p.write(`UPDATE central_management_intents SET approved_at=? WHERE ${match} ${pending}
        AND snapshot=? AND before_mac=? AND expires_at=? AND ${currentGrant}`,
        [t,...bound,t,row.snapshot,row.before_mac,row.expires_at,...p.grantArgs(op,epoch,t)],signal);
      await p.loadGrant(op,signal,epoch);
      return {...idOf(op),state:'approved'};
    });
  }});
}

// Direct mode shares the existing intent ledger and unresolved-target index
// with manual preview/apply. An old manual grant never authorizes this mode.
// resolveSite is a private, independently verified native capability resolver,
// not a generic fetcher. prepare must return a durable recovery reference for
// the exact current state; apply must recheck native consent, state, recovery,
// capabilities and the deadline under its own mutation lock.
const directGrant = `SELECT direct_grant_id,expires_at FROM central_management_direct_grants
 WHERE tenant_id=? AND subject=? AND site_id=? AND origin=? AND capability=? AND target_key=?
 AND grant_epoch=? AND approved_at<=? AND expires_at>? AND revoked_at IS NULL
 AND expires_at<=approved_at+2592000`;
const directExists='EXISTS ('+directGrant+' AND direct_grant_id=?) AND '+currentGrant;
const RECOVERY=/^[A-Za-z0-9_-]{12,80}$/;
export function createDirectManagementBroker({registry,key,resolveSite,now=Date.now}={}){
  if(typeof registry?.prepare!=='function'||!validKey(key)||typeof resolveSite!=='function'||typeof now!=='function')deny();
  return Object.freeze({async manageDirect(input){
    const ctl=new AbortController();let timer;
    const deadline=new Promise((_,reject)=>{timer=setTimeout(()=>{ctl.abort();reject(new Error('Direct management deadline'));},4500);});
    try{
      return await Promise.race([deadline,(async()=>{
        if(!input||typeof input.origin!=='string')deny();
        const op=operation(input,input.origin), signal=ctl.signal;
        let port;
        const site={preview:(i,s)=>port.preview(i,s),read:(i,s)=>port.read(i,s),apply:(i,s)=>port.apply(i,s)};
        const p=composition({registry,origin:op.origin,key,site,now});
        const start=p.time(),epoch=await p.loadGrant(op,signal);
        const args=t=>[...baseOf(op),epoch,t,t];
        const g=await p.first(directGrant,args(start),signal);
        if(typeof g?.direct_grant_id!=='string'||!HEX.test(g.direct_grant_id)||
           !Number.isSafeInteger(g.expires_at)||g.expires_at<=start)deny();
        const gid=g.direct_grant_id,until=Math.min(g.expires_at,start+5);
        const grantArgs=t=>[...args(t),gid,...p.grantArgs(op,epoch,t)];
        const requireDirect=async()=>{
          const t=p.time();
          if(t>=until||(await p.first('SELECT '+directExists+' AS allowed',grantArgs(t),signal))?.allowed!==1)deny();
        };
        await p.unresolved(op,signal);await requireDirect();
        if(await p.first('SELECT 1 AS used FROM central_management_intents WHERE tenant_id=? AND subject=? AND site_id=? AND request_id=?',[op.tenant_id,op.subject,op.site_id,op.request_id],signal))deny();
        port=await resolveSite(Object.freeze({...idOf(op),target:op.target,grant_epoch:epoch,direct_grant_id:gid}),signal);
        signal.throwIfAborted();
        if(!['prepare','read','apply'].every(k=>typeof port?.[k]==='function'))deny();
        // Native prepare verifies and persists a recovery snapshot before
        // returning. It must not mutate the target. Claiming the shared
        // ledger afterwards atomically excludes both manual and direct writes.
        const prepareInput=Object.freeze({...idOf(op),target:op.target,value:op.value,grant_epoch:epoch,direct_grant_id:gid,expires_at:until});
        const ready=p.receipt(op,await port.prepare(prepareInput,signal),['snapshot','value','recovery_id']);
        signal.throwIfAborted();
        if(typeof ready.snapshot!=='string'||!HEX.test(ready.snapshot)||
           typeof ready.recovery_id!=='string'||!RECOVERY.test(ready.recovery_id)||
           checkValue(op.capability,ready.value)===op.value)deny();
        const bound=await p.boundOf(op,epoch),beforeMac=await mac(key,op,epoch,'before',ready.value);
        await requireDirect();
        const claim=p.time();
        // approved_at stays NULL: standing consent is not a fabricated manual
        // approval. A consumed direct intent can never enter manual apply.
        await p.write(`INSERT INTO central_management_intents
          (tenant_id,subject,site_id,origin,request_id,capability,target_key,grant_epoch,value_mac,before_mac,snapshot,expires_at,consumed_at)
          SELECT ?,?,?,?,?,?,?,?,?,?,?,?,? WHERE ${directExists} ON CONFLICT DO NOTHING`,
          [...bound,beforeMac,ready.snapshot,until,claim,...grantArgs(claim)],signal);
        // If this insert or any later operation fails, retain the shared
        // unresolved claim. Never dispatch without a durable recovery record.
        const intentKey=[op.tenant_id,op.subject,op.site_id,op.request_id];
        const storedAt=p.time();
        await p.write(`INSERT INTO central_management_direct_recovery
          (tenant_id,subject,site_id,request_id,direct_grant_id,recovery_id,created_at)
          SELECT ?,?,?,?,?,?,? WHERE ${directExists} ON CONFLICT DO NOTHING`,
          [...intentKey,gid,ready.recovery_id,storedAt,...grantArgs(storedAt)],signal);
        await requireDirect();
        const beforeSha=op.capability==='file_text'?hex(await crypto.subtle.digest('SHA-256',enc.encode(ready.value))):undefined;
        const plan=nativePlan(op,{snapshot:ready.snapshot,before_sha256:beforeSha});
        await requireDirect();signal.throwIfAborted();
        const result=p.receipt(op,await port.apply(Object.freeze({...prepareInput,snapshot:ready.snapshot,
          recovery_id:ready.recovery_id,native_request:plan.apply}),signal),['state']);
        signal.throwIfAborted();if(result.state!=='applied')deny();
        const read=await p.readState(op,signal);
        await requireDirect();
        const end=p.time();
        if(read.value!==op.value||read.snapshot===ready.snapshot||end<claim||end>=until)deny();
        await p.write(`UPDATE central_management_intents SET verified_at=? WHERE ${match}
          AND consumed_at=? AND approved_at IS NULL AND verified_at IS NULL AND snapshot=? AND expires_at=?
          AND ${directExists} AND EXISTS (SELECT 1 FROM central_management_direct_recovery
            WHERE tenant_id=? AND subject=? AND site_id=? AND request_id=? AND direct_grant_id=? AND recovery_id=?)`,
          [end,...bound,claim,ready.snapshot,until,...grantArgs(end),...intentKey,gid,ready.recovery_id],signal);
        await requireDirect();
        return {...idOf(op),state:'verified',value:read.value};
      })()]);
    }catch{throw new Error('Direct management unavailable or unverified; reconcile before retrying');}
    finally{clearTimeout(timer);ctl.abort();}
  }});
}
