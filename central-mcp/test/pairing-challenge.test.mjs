import test from 'node:test';
import assert from 'node:assert/strict';
import {DatabaseSync} from 'node:sqlite';
import {readFileSync} from 'node:fs';
import {createHash} from 'node:crypto';
import {createSitePairing} from '../src/pairing-challenge.mjs';
import {loadAuthorizedSites} from '../src/registry.mjs';
import {AccessDenied} from '../src/site-policy.mjs';

const actor={verified:true,tenantId:'fixture-tenant',subject:'123456789',scopes:['sites:read']};
const origin='https://fixture.example.com';
const schema=readFileSync(new URL('../schema.sql',import.meta.url),'utf8');
const hash=x=>createHash('sha256').update(x).digest('hex');

function fixture(t,{member=true,verify}={}) {
  const sql=new DatabaseSync(':memory:');
  t.after(()=>sql.close());
  sql.exec(schema);
  let time=1000, calls=0;
  const enrolled=()=>sql.prepare(`INSERT INTO central_identity_links
    (provider,provider_subject,tenant_id,subject,status,approved_at)
    VALUES ('github',?,?,?,'active','fixture')`).run(actor.subject,actor.tenantId,actor.subject);
  if(member)enrolled();
  const db={
    prepare(query){return{bind(...args){return {
      async first(){return sql.prepare(query).get(...args)??null;},
      async all(){return {success:true,results:sql.prepare(query).all(...args)};},
      query,args,
    };}};},
    async batch(statements){
      sql.exec('BEGIN IMMEDIATE');
      try {
        const result=statements.map(({query,args})=>({success:true,results:sql.prepare(query).all(...args)}));
        sql.exec('COMMIT'); return result;
      }catch(e){sql.exec('ROLLBACK');throw e;}
    },
  };
  const valid=b=>({...b,administrator_approved:true,origin_verified:true,read_verified:true,
    environment:'staging',scope:'wpconnector:read',verified_at:time});
  const pairing=createSitePairing({db,now:()=>time,verifyOwner:async(b,signal)=>{
    calls++; assert.equal(signal.aborted,false);
    assert.ok(Object.isFrozen(b));assert.equal('secret' in b,false);
    return verify ? verify(b,valid,sql,()=>time, v=>time=v) : valid(b);
  }});
  const reserve=(input={origin},a=actor)=>pairing.reserve(a,input);
  const complete=(p,a=actor,overrides={})=>pairing.complete(a,{site_id:p.site_id,origin:p.origin,secret:p.secret,...overrides});
  const visible=()=>loadAuthorizedSites(db,actor);
  const state=()=>({
    sites:sql.prepare('SELECT * FROM central_sites ORDER BY id').all(),
    challenges:sql.prepare('SELECT * FROM central_pairing_challenges ORDER BY site_id').all(),
    grants:sql.prepare('SELECT * FROM central_site_grants ORDER BY site_id').all(),
  });
  return {sql,db,pairing,valid,reserve,complete,visible,state,enrolled,setTime:v=>time=v,calls:()=>calls};
}
const denied=p=>assert.rejects(p,AccessDenied);

test('requires a trusted verifier and transactional database before issuing any challenge',t=>{
  const f=fixture(t);
  assert.throws(()=>createSitePairing({db:f.db}),AccessDenied);
  assert.throws(()=>createSitePairing({db:{prepare:f.db.prepare},verifyOwner:f.valid}),AccessDenied);
  assert.throws(()=>createSitePairing({db:f.db,verifyOwner:f.valid,cryptoProvider:{}}),AccessDenied);
  assert.deepEqual(f.state(),{sites:[],challenges:[],grants:[]});
});
test('reserves a new site atomically, stores only hashed secret, remains invisible until proof',async t=>{
  const f=fixture(t);const p=await f.reserve();
  assert.match(p.site_id,/^site-[a-f0-9]{32}$/);assert.match(p.secret,/^[a-f0-9]{64}$/);
  assert.equal(p.expires_at,1300);assert.equal(p.origin,origin);
  const state=f.state();assert.equal(state.sites[0].status,'pending');
  assert.equal(state.challenges[0].secret_hash,hash(p.secret));
  assert.equal(state.challenges[0].consumed_at,null);assert.equal(state.grants.length,0);
  assert.ok(!JSON.stringify(state).includes(p.secret));assert.deepEqual(await f.visible(),[]);
});
test('requires active exact enrolled identity; missing/pending/revoked membership leaves no pending site',async t=>{
  const f=fixture(t,{member:false});await denied(f.reserve());assert.equal(f.state().sites.length,0);
  f.enrolled();
  f.sql.exec("UPDATE central_identity_links SET status='pending'");
  await denied(f.reserve());assert.equal(f.state().sites.length,0);
  f.sql.exec("UPDATE central_identity_links SET status='active',revoked_at='fixture'");
  await denied(f.reserve());assert.equal(f.state().sites.length,0);
  f.sql.exec("UPDATE central_identity_links SET revoked_at=NULL,provider_subject='87654321'");
  await denied(f.reserve());assert.equal(f.state().sites.length,0);
});
test('denies unverified actor, missing scope, invalid origins and caller-supplied approval fields',async t=>{
  const f=fixture(t);
  for(const a of [{...actor,verified:false},{...actor,scopes:[]},{...actor,tenantId:'other-tenant'},{...actor,subject:'987654321'}])await denied(f.reserve({origin},a));
  for(const bad of ['http://fixture.example.com','https://127.0.0.1','https://fixture.example.com:443','https://fixture.example.com/path','https://fixture.example.com?'])await denied(f.reserve({origin:bad}));
  await denied(f.reserve({origin,administrator_approved:true}));
  assert.deepEqual(f.state(),{sites:[],challenges:[],grants:[]});
});
test('valid proof consumes once, activates exact site and grants read only',async t=>{
  const f=fixture(t);const p=await f.reserve();f.setTime(1001);
  assert.deepEqual(await f.complete(p),{site_id:p.site_id,site_url:origin,access:'read'});
  const s=f.state();assert.equal(s.sites[0].status,'active');assert.equal(s.sites[0].origin_verified,1);
  assert.equal(s.challenges[0].consumed_at,1001);assert.equal(s.grants[0].read_granted,1);assert.equal(s.grants[0].write_granted,0);
  assert.deepEqual(await f.visible(),[{site_id:p.site_id,site_url:origin,label:'',access:'read'}]);
  await denied(f.complete(p));await denied(f.reserve());assert.equal(f.calls(),1);
  assert.deepEqual(f.state(),s);
});
test('rejects wrong challenge, tenant, subject, origin, id and forged proof before contacting verifier',async t=>{
  const f=fixture(t);const p=await f.reserve();const s=f.state();
  await denied(f.complete(p,actor,{secret:'a'.repeat(64)}));
  await denied(f.complete(p,{...actor,tenantId:'other-tenant'}));
  await denied(f.complete(p,{...actor,subject:'987654321'}));
  await denied(f.complete(p,actor,{origin:'https://other.example.com'}));
  await denied(f.complete(p,actor,{site_id:'site-other'}));
  await denied(f.complete(p,actor,{proof:{administrator_approved:true}}));
  assert.equal(f.calls(),0);assert.deepEqual(f.state(),s);
});
test('active challenge cannot be replaced; exact expiry allows fresh challenge without duplicate site',async t=>{
  const f=fixture(t);const p=await f.reserve();f.setTime(1299);await denied(f.reserve());
  assert.equal(f.state().challenges[0].secret_hash,hash(p.secret));
  f.setTime(1300);await denied(f.complete(p));const next=await f.reserve({origin:origin+'/'});
  assert.equal(p.site_id,next.site_id);assert.notEqual(p.secret,next.secret);
  assert.equal(f.state().sites.length,1);assert.equal(next.expires_at,1600);
  await denied(f.complete(p));assert.equal(f.calls(),0);await f.complete(next);
});
for(const [name,alter] of [
  ['wrong proof tenant',p=>({...p,tenant_id:'other-tenant'})],
  ['wrong proof subject',p=>({...p,subject:'987654321'})],
  ['wrong proof site',p=>({...p,site_id:'site-other'})],
  ['wrong proof origin',p=>({...p,origin:'https://other.example.com'})],
  ['wrong proof challenge',p=>({...p,challenge_sha256:'a'.repeat(64)})],
  ['wrong proof expiry',p=>({...p,expires_at:p.expires_at+1})],
  ['missing owner approval',p=>({...p,administrator_approved:false})],
  ['unverified origin',p=>({...p,origin_verified:false})],
  ['missing authenticated read',p=>({...p,read_verified:false})],
  ['production disabled',p=>({...p,environment:'production'})],
  ['write scope rejected',p=>({...p,scope:'wpconnector:write'})],
  ['stale proof',p=>({...p,verified_at:p.verified_at-1})],
  ['future proof',p=>({...p,verified_at:p.verified_at+1})],
  ['credential-bearing proof rejected',p=>({...p,token:'synthetic-token'})],
  ['malformed proof',()=>null],
])test(name,async t=>{
  const f=fixture(t,{verify:(b,v)=>alter(v(b))});const p=await f.reserve();const s=f.state();
  await denied(f.complete(p));assert.deepEqual(f.state(),s);assert.deepEqual(await f.visible(),[]);
});
test('a verifier exception or late proof never grants access',async t=>{
  const f=fixture(t,{verify:()=>{throw new Error('synthetic verifier failure');}});
  const p=await f.reserve();const s=f.state();await denied(f.complete(p));assert.deepEqual(f.state(),s);
  const g=fixture(t,{verify:(b,v,_db,time,setTime)=>{setTime(time()+6);return v(b);}});
  const q=await g.reserve();await denied(g.complete(q));assert.equal(g.state().grants.length,0);
});
test('expiry during verification and clock rollback fail closed',async t=>{
  const f=fixture(t,{verify:(b,v,_db,_time,setTime)=>{setTime(1300);return v(b);}});
  const p=await f.reserve();f.setTime(1299);await denied(f.complete(p));assert.equal(f.state().grants.length,0);
  const g=fixture(t,{verify:(b,v,_db,time,setTime)=>{setTime(time()-1);return v(b);}});
  await denied(g.complete(await g.reserve()));assert.equal(g.state().grants.length,0);
});
test('membership revoked during proof aborts the atomic grant and leaves pending challenge unconsumed',async t=>{
  const f=fixture(t,{verify:(b,v,db)=>{db.exec("UPDATE central_identity_links SET revoked_at='fixture'");return v(b);}});
  const p=await f.reserve();await denied(f.complete(p));assert.equal(f.state().grants.length,0);
  assert.equal(f.state().sites[0].status,'pending');assert.equal(f.state().challenges[0].consumed_at,null);
});
test('site suspended/revoked during proof is not activated',async t=>{
  const f=fixture(t,{verify:(b,v,db)=>{db.exec("UPDATE central_sites SET status='suspended',revoked_at='fixture'");return v(b);}});
  await denied(f.complete(await f.reserve()));assert.equal(f.state().grants.length,0);
  assert.equal(f.state().sites[0].status,'suspended');f.setTime(1300);await denied(f.reserve());
});
test('concurrent completions cannot replay or create more than one grant',async t=>{
  const f=fixture(t);const p=await f.reserve();
  const result=await Promise.allSettled([f.complete(p),f.complete(p)]);
  assert.equal(result.filter(r=>r.status==='fulfilled').length,1);
  assert.equal(result.filter(r=>r.status==='rejected'&&r.reason instanceof AccessDenied).length,1);
  assert.equal(f.state().grants.length,1);assert.equal(f.state().sites[0].status,'active');
});
test('transaction rollback leaves no orphan grant or consumed challenge after activation write fails',async t=>{
  const f=fixture(t);const p=await f.reserve();const s=f.state();
  f.sql.exec("CREATE TRIGGER reject_activation BEFORE UPDATE OF status ON central_sites WHEN NEW.status='active' BEGIN SELECT RAISE(ABORT,'fixture failure'); END;");
  await denied(f.complete(p));assert.deepEqual(f.state(),s);
  f.sql.exec('DROP TRIGGER reject_activation');await f.complete(p);assert.equal(f.state().grants.length,1);
});
test('transaction rollback also undoes activation if consuming challenge fails',async t=>{
  const f=fixture(t);const p=await f.reserve();const s=f.state();
  f.sql.exec("CREATE TRIGGER reject_consume BEFORE UPDATE OF consumed_at ON central_pairing_challenges WHEN NEW.consumed_at IS NOT NULL BEGIN SELECT RAISE(ABORT,'fixture failure'); END;");
  await denied(f.complete(p));assert.deepEqual(f.state(),s);
});
test('pre-existing grant on pending site fails closed instead of promoting it',async t=>{
  const f=fixture(t);const p=await f.reserve();
  f.sql.prepare('INSERT INTO central_site_grants(site_id,tenant_id,subject,read_granted,write_granted) VALUES (?,?,?,1,1)').run(p.site_id,actor.tenantId,'987654321');
  const s=f.state();await denied(f.complete(p));await denied(f.reserve());assert.deepEqual(f.state(),s);
});
test('revoking the enrolled identity immediately hides successfully paired site',async t=>{
  const f=fixture(t);await f.complete(await f.reserve());
  f.sql.exec("UPDATE central_identity_links SET revoked_at='fixture'");assert.deepEqual(await f.visible(),[]);
});
