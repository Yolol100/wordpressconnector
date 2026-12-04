// Local disposable workerd integration. No deployed binding, real site,
// credential, network connection, or enrollment authority is created.
import assert from 'node:assert/strict';
import {readFile} from 'node:fs/promises';
import {resolve} from 'node:path';
import {Miniflare,convertV4MiniflareOptions} from 'miniflare';

const root=process.cwd();
const fixture=`import {DurableObject} from 'cloudflare:workers';
import {Buffer} from 'node:buffer';
import {createWordPressVault,VAULT_SQL} from './src/wordpress-vault.mjs';
import {createDurableVaultDb} from './src/durable-vault-db.mjs';
import {STAGING} from './staging-config.mjs';

const check=(v,msg)=>{if(!v)throw Error(msg);};
const rejects=async fn=>{let failed=false;try{await fn();}catch{failed=true;}check(failed,'Expected denial');};
const equal=(a,b,msg)=>check(JSON.stringify(a)===JSON.stringify(b),msg);
const origin='https://fixture.example.org',id='site-'+'a'.repeat(32);
const access='a'.repeat(43),refresh='r'.repeat(43),nextAccess='b'.repeat(43),nextRefresh='s'.repeat(43);
const binding={site_id:id,tenant_id:STAGING.tenant,subject:'123456789',origin,challenge_sha256:'d'.repeat(64),expires_at:1300};
const signal=()=>new AbortController().signal;
const pair=(now,a=access,r=refresh)=>({access_token:a,refresh_token:r,expires_at:now+900000});
const key=Buffer.alloc(32,7);
export class FixtureVault extends DurableObject{
 async run(){
  const sql=this.ctx.storage.sql,db=createDurableVaultDb(this.ctx.storage),results=[];
  const status=()=>sql.exec('SELECT status,revision FROM wpconnector_vault WHERE site_id=?',id).toArray()[0];
  let now=1000000,exchanges=0,refreshes=0,revokes=0,pending=true;
  let exchange=async()=>pair(now),rotate=async()=>pair(now,nextAccess,nextRefresh);
  let revoke=async()=>true;
  const oauth={
   exchange:async(...args)=>{exchanges++;equal(status()?.status,'exchanging','exchange before durable claim');return exchange(...args);},
   refresh:async(...args)=>{refreshes++;equal(status()?.status,'refreshing','refresh before durable claim');return rotate(...args);},
   revoke:async(...args)=>{revokes++;return revoke(...args);},
  };
  const create=(k=key,storage=db)=>createWordPressVault({db:storage,key:k,origin,oauth,assertPending:async()=>{if(!pending)throw Error('revoked pairing');},now:()=>now});
  const v=create(),grant=async()=>{},code='c'.repeat(43),verifier='v'.repeat(64);
  await rejects(()=>db.exec('DROP TABLE wpconnector_vault'));
  await rejects(()=>db.prepare('SELECT * FROM wpconnector_vault'));
  await rejects(()=>db.prepare(VAULT_SQL.read).get(id,'extra'));
  results.push('exact SQL allowlist');
  let release,entered;
  const hold=new Promise(r=>release=r),started=new Promise(r=>entered=r);
  exchange=async()=>{entered();await hold;return pair(now);};
  const first=v.prepare(binding,code,verifier,signal());await started;
  try{await rejects(()=>create().prepare(binding,code,verifier,signal()));equal(exchanges,1,'code replay');}
  finally{release();}
  await first;await this.ctx.storage.sync();
  const row=db.prepare(VAULT_SQL.read).get(id);
  check(Buffer.isBuffer(row.iv)&&row.iv.length===12&&Buffer.isBuffer(row.tag)&&row.tag.length===16,'BLOB conversion');
  check(!row.encrypted.includes(Buffer.from(refresh))&&!row.encrypted.includes(Buffer.from(access)),'plaintext token');
  const stale=db.prepare(VAULT_SQL.update).run(row.revision+1,'ready',row.iv,row.encrypted,row.tag,id,row.revision-1,'ready');
  equal(stale.changes,0,'stale CAS counted as success');
  const consent=await v.loadConsent(binding,signal());equal(consent.administrator_approved,true,'consent missing');
  equal((await create().loadCredential(binding,consent.consent_id,signal())).token,access,'reconstructed vault');
  await rejects(()=>create(Buffer.alloc(32,8)).approval(binding));
  results.push('real durable SQLite claim, encrypted BLOBs, exact CAS and reconstruction');
  const approval=create().approval(binding);
  now=1896000;
  await rejects(()=>v.activeCredential(approval,signal(),async()=>{throw Error('revoked');}));
  equal(refreshes,0,'revoked registry refreshed');
  let refreshEntered,refreshRelease;
  const refreshStart=new Promise(r=>refreshEntered=r),refreshHold=new Promise(r=>refreshRelease=r);
  rotate=async()=>{refreshEntered();await refreshHold;return pair(now,nextAccess,nextRefresh);};
  const rotating=v.activeCredential(v.approval(binding),signal(),grant);await refreshStart;
  try{await rejects(()=>create().activeCredential(approval,signal(),grant));equal(refreshes,1,'duplicate refresh');}
  finally{refreshRelease();}
  equal((await rotating).token,nextAccess,'refresh result');
  await this.ctx.storage.sync();
  equal((await create().activeCredential(create().approval(binding),signal(),grant)).token,nextAccess,'rotation not persisted');
  results.push('grant recheck and concurrent refresh rotation');
  equal(await v.revoke(binding),true,'remote revoke');
  await rejects(()=>create().approval(binding));
  equal(await create().revoke(binding),true,'durable revocation');
  equal(revokes,1,'repeated revoke');
  results.push('durable revoke and no token reuse');
  // A revocation during durable sync must never dispatch the old exchange.
  now=1900000;
  const fresh={...binding,challenge_sha256:'e'.repeat(64),expires_at:2200};
  let syncCount=0;
  const wrapped={...db,async sync(){
   await db.sync();
   if(++syncCount===1){equal(await create().revoke(fresh),false,'unknown exchange revoke');}
  }};
  const before=exchanges;
  await rejects(()=>create(key,wrapped).prepare(fresh,code,verifier,signal()));
  equal(exchanges,before,'exchange after revoke during persistence');
  await rejects(()=>create().approval(fresh));
  results.push('revoke during durable synchronization denies outbound exchange');
  return results;
 }
}
export default {async fetch(_request,env){
 const result=await env.VAULT.get(env.VAULT.idFromName('local-fixture')).run();
 return Response.json(result);
}};`;
const paths=['src/wordpress-vault.mjs','src/durable-vault-db.mjs','src/site-policy.mjs','src/wordpress-oauth-contract.mjs','staging-config.mjs'];
const modules=[{type:'ESModule',path:resolve(root,'fixture-durable-vault.mjs'),contents:fixture},
 ...await Promise.all(paths.map(async path=>({type:'ESModule',path:resolve(root,path),contents:await readFile(path,'utf8')})))];
const options=convertV4MiniflareOptions({host:'127.0.0.1',port:0,workers:[{
 name:'durable-vault-fixture',modulesRoot:root,modules,compatibilityDate:'2026-11-22',
 compatibilityFlags:['nodejs_compat','global_fetch_strictly_public'],
 durableObjects:{VAULT:{className:'FixtureVault',useSQLite:true}},
 outboundService:async()=>{throw Error('Unexpected outbound connection');},
}]});
const mf=new Miniflare(options);
try{
 const response=await mf.dispatchFetch('https://fixture.example/verify');
 assert.equal(response.status,200,await response.clone().text());
 const results=await response.json();
 assert.equal(results.length,5);
 for(const name of results)console.log('PASS '+name);
 console.log('DURABLE_VAULT_RUNTIME_PASS');
}finally{await mf.dispose();}
