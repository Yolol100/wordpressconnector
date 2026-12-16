import test from 'node:test';
import assert from 'node:assert/strict';
import {DatabaseSync} from 'node:sqlite';
import {readFileSync} from 'node:fs';
import {createHash} from 'node:crypto';
import {createSitePairing,createPrivateEnrollment} from '../src/pairing-challenge.mjs';
import {STAGING} from '../staging-config.mjs';
import {createPrivateOwnerProofHandler,OWNER_PROOF_INGRESS} from '../src/site-read-broker.mjs';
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

const stagingActor={verified:true,tenantId:STAGING.tenant,subject:'123456789',scopes:['sites:read']};
const stagingToken='synthetic-central-access-token-not-real';
const tokenContext={audience:STAGING.resource,props:{tenantId:STAGING.tenant,userId:stagingActor.subject},
  userId:stagingActor.subject,clientId:'fixture-client',scope:['sites:read']};
function privateFixture(t,{context=tokenContext,changeContext,proofChange}={}){
  const f=fixture(t,{member:false});
  f.sql.prepare(`INSERT INTO central_identity_links (provider,provider_subject,tenant_id,subject,status,approved_at)
    VALUES ('github',?,?,?,'active','fixture')`).run(stagingActor.subject,stagingActor.tenantId,stagingActor.subject);
  let authCalls=0,proofCalls=0;
  const env={REGISTRY:f.db,SITE_ENROLLMENT_ENABLED:'1',DEPLOYMENT_MODE:'staging',TENANT_ID:STAGING.tenant,MCP_SERVER_URL:STAGING.resource,AUTH_SERVER_URL:STAGING.issuer,
    AUTH_SERVER:{async validateToken(resource,token){
      assert.equal(resource,STAGING.resource);assert.equal(token,stagingToken);authCalls++;
      return changeContext?changeContext(authCalls):context;
    }},
    SITE_READ_BROKER:{async fetch(request){
      proofCalls++;assert.equal(request.url,OWNER_PROOF_INGRESS);
      assert.equal(request.headers.has('authorization'),false);assert.equal(request.headers.has('cookie'),false);
      const b=await request.json();assert.equal('secret' in b,false);assert.ok(!JSON.stringify(b).includes(stagingToken));
      const proof={...b,administrator_approved:true,origin_verified:true,read_verified:true,
        environment:'staging',scope:'wpconnector:read',verified_at:Math.floor(Date.now()/1000)};
      return Response.json(proofChange?proofChange(proof):proof);
    }}};
  return {...f,env,counts:()=>({authCalls,proofCalls}),enrollment:()=>createPrivateEnrollment(env)};
}
test('private enrollment requires exact staging endpoints, explicit flag and both private services',t=>{
  const f=privateFixture(t);
  for(const patch of [{SITE_ENROLLMENT_ENABLED:undefined},{SITE_ENROLLMENT_ENABLED:true},
    {MCP_SERVER_URL:'https://production.example.com/mcp'},{AUTH_SERVER_URL:'https://wrong.example.com'},
    {AUTH_SERVER:null},{SITE_READ_BROKER:null},{REGISTRY:null}]) {
    assert.throws(()=>createPrivateEnrollment({...f.env,...patch}),AccessDenied);
  }
  assert.deepEqual(f.counts(),{authCalls:0,proofCalls:0});
  assert.equal(f.state().sites.length,0);
});
test('private adapter validates real principal shape and central resource before reservation',async t=>{
  for(const ctx of [null,{...tokenContext,audience:'https://wrong.example.com/mcp'},
    {...tokenContext,scope:[]},{...tokenContext,userId:'987654321'},
    {...tokenContext,props:{...tokenContext.props,tenantId:'other-tenant'}},
    {...tokenContext,clientId:''}]) {
    const f=privateFixture(t,{context:ctx});
    await denied(f.enrollment().reserve(stagingToken,{origin}));
    assert.equal(f.state().sites.length,0);assert.equal(f.counts().proofCalls,0);
  }
});
test('private adapter uses the same token principal, revalidates after proof, never forwards token',async t=>{
  const f=privateFixture(t),e=f.enrollment(),p=await e.reserve(stagingToken,{origin});
  assert.equal(f.state().grants.length,0);
  assert.deepEqual(await e.complete(stagingToken,{site_id:p.site_id,origin:p.origin,secret:p.secret}),
    {site_id:p.site_id,site_url:origin,access:'read'});
  assert.deepEqual(f.counts(),{authCalls:3,proofCalls:1});
  assert.equal(f.state().grants[0].write_granted,0);
});
test('private adapter blocks revoked/changed central token during owner proof',async t=>{
  for(const changed of [null,{...tokenContext,clientId:'other-client'},{...tokenContext,userId:'987654321'}]){
    const f=privateFixture(t,{changeContext:n=>n<3?tokenContext:changed}),e=f.enrollment();
    const p=await e.reserve(stagingToken,{origin}),s=f.state();
    await denied(e.complete(stagingToken,{site_id:p.site_id,origin:p.origin,secret:p.secret}));
    assert.deepEqual(f.state(),s);
  }
});
test('private adapter never activates on mismatched or credential-bearing proof',async t=>{
  for(const change of [p=>({...p,subject:'987654321'}),p=>({...p,token:stagingToken})]){
    const f=privateFixture(t,{proofChange:change}),e=f.enrollment(),p=await e.reserve(stagingToken,{origin});
    await denied(e.complete(stagingToken,{site_id:p.site_id,origin:p.origin,secret:p.secret}));
    assert.equal(f.state().grants.length,0);
  }
});
const proofInput={site_id:'site-fixture',tenant_id:STAGING.tenant,subject:stagingActor.subject,origin,
  challenge_sha256:'b'.repeat(64),expires_at:1300};
const proofRequest=(input=proofInput,headers={},url=OWNER_PROOF_INGRESS)=>new Request(url,{method:'POST',
  headers:{'content-type':'application/json',...headers},body:JSON.stringify(input)});
const validProof=b=>({...b,administrator_approved:true,origin_verified:true,read_verified:true,
  environment:'staging',scope:'wpconnector:read',verified_at:1000});
test('same private broker proof handler rejects unauthorized envelopes before calling verifier',async()=>{
  let calls=0;const h=createPrivateOwnerProofHandler({now:()=>1000000,verifyOwner:async b=>{calls++;return validProof(b);}});
  for(const request of [proofRequest(proofInput,{authorization:'Bearer should-not-forward'}),
    proofRequest(proofInput,{cookie:'wrong=true'}),proofRequest(proofInput,{},'https://public.example.com/v1/pairing/verify'),
    proofRequest({...proofInput,secret:'not-allowed'}),proofRequest({...proofInput,expires_at:1000}),
    proofRequest({...proofInput,expires_at:1301}),proofRequest({...proofInput,origin:'https://127.0.0.1'}),
    proofRequest({...proofInput,origin:'https://other.example.com/path'})]) {
    assert.equal((await h.fetch(request)).status,403);
  }
  assert.equal(calls,0);const response=await h.fetch(proofRequest());
  assert.equal(response.status,200);assert.equal(response.headers.get('cache-control'),'no-store');
  assert.deepEqual(await response.json(),validProof(proofInput));assert.equal(calls,1);
});
test('private proof handler rejects verifier output that is not exact, current staging read proof',async()=>{
  for(const change of [p=>({...p,token:stagingToken}),p=>({...p,subject:'987654321'}),
    p=>({...p,administrator_approved:false}),p=>({...p,environment:'production'}),p=>({...p,verified_at:999})]){
    const h=createPrivateOwnerProofHandler({now:()=>1000000,verifyOwner:async b=>change(validProof(b))});
    assert.equal((await h.fetch(proofRequest())).status,403);
  }
});
