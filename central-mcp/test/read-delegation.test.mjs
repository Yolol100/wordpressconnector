import test from 'node:test';
import assert from 'node:assert/strict';
import { executeDelegatedRead } from '../src/read-delegation.mjs';
import { AccessDenied } from '../src/site-policy.mjs';
const actor = {verified:true, tenantId:'test-tenant', subject:'test-user', scopes:['sites:read']};
const row = {id:'test-site',tenant_id:actor.tenantId,canonical_origin:'https://fixture.example.com',label:'Fixture',status:'active',origin_verified:1,revoked_at:null,subject:actor.subject,read_granted:1,grant_revoked_at:null};
function registry(rows=[row]) {
  let count=0;
  return {get count(){return count;}, rows, prepare(sql){
    assert.match(sql,/central_identity_links/);
    return {bind(tenant,subject){assert.equal(tenant,actor.tenantId);assert.equal(subject,actor.subject);return {async all(){count++;return {results:rows.slice()};}};}};
  }};
}
const identity={fields:{WPLANG:'',blogdescription:'Fixture',blogname:'Fixture',timezone_string:'UTC'},fingerprint:'a'.repeat(64)};
const discovery={environment:'staging',builders:Object.fromEntries(['gutenberg','elementor','elementor_pro','woocommerce','acf','yoast','wordpress_abilities'].map(k=>[k,false]))};
const envelope = (action='site.identity.inspect') => ({ok:true,site_id:row.id,action,tenant_id:actor.tenantId,subject:actor.subject,origin:row.canonical_origin,result:action==='site.identity.inspect'?identity:discovery});
const json = value => new Response(JSON.stringify(value),{headers:{'content-type':'application/json'}});
for (const action of ['site.identity.inspect','connector.discover']) {
  test('delegates only '+action+' over the private binding', async () => {
    const db=registry(); let called=0;
    const broker={async fetch(request){called++;assert.equal(request.url,'https://site-read-broker.internal/v1/read');assert.equal(request.redirect,'manual');assert.equal(request.headers.has('authorization'),false);assert.deepEqual(await request.json(),{tenant_id:actor.tenantId,subject:actor.subject,origin:row.canonical_origin,site_id:row.id,action,payload:{},dry_run:true,confirm:false});return json(envelope(action));}};
    assert.deepEqual(await executeDelegatedRead(db,broker,actor,row.id,action),{site_id:row.id,action,executed:true,result:envelope(action).result});
    assert.equal(called,1);assert.equal(db.count,2);
  });
}
test('denies unknown, unapproved, cross-tenant, revoked, unsafe and ambiguous sites before dispatch',async()=>{
  const broker={fetch(){assert.fail('unexpected dispatch');}};
  for(const rows of [[],[{...row,tenant_id:'other-tenant'}],[{...row,subject:'other-user'}],[{...row,revoked_at:'now'}],[{...row,grant_revoked_at:'now'}],[{...row,canonical_origin:'https://127.0.0.1'}],[row,row]]){
    await assert.rejects(executeDelegatedRead(registry(rows),broker,actor,row.id,'site.identity.inspect'),AccessDenied);
  }
});
test('rejects absent broker, forged actor, caller-selected origin and mutations',async()=>{
  const broker={fetch(){assert.fail('unexpected dispatch');}};
  for(const [b,a,id,action] of [[null,actor,row.id,'site.identity.inspect'],[broker,{...actor,verified:false},row.id,'site.identity.inspect'],[broker,actor,'https://other.example.com','site.identity.inspect'],[broker,actor,row.id,'post.update'],[broker,actor,row.id,'connector.setup.inspect']]){
    await assert.rejects(executeDelegatedRead(registry(),b,a,id,action),AccessDenied);
  }
});
test('rejects wrong identity, failed response, malformed or oversized payloads',async()=>{
  for(const response of [json({...envelope(),tenant_id:'other-tenant'}),json({...envelope(),origin:'https://other.example.com'}),json({...envelope(),action:'post.update'}),json({...envelope(),subject:'other-user'}),json({...envelope(),site_id:'other-site'}),json({...envelope(),ok:false}),json({...envelope(),result:null}),json({...envelope(),unexpected:'not allowed'}),new Response(JSON.stringify(envelope()),{headers:{'content-type':'text/plain'}}),new Response('bad',{status:503}),new Response('',{status:302,headers:{location:'https://other.example.com'}}),new Response('bad',{headers:{'content-type':'application/json'}}),json({...envelope(),result:{data:'x'.repeat(65536)}})]){
    await assert.rejects(executeDelegatedRead(registry(),{fetch:async()=>response},actor,row.id,'site.identity.inspect'),AccessDenied);
  }
});
test('central disclosure rejects malformed or expanded action results independently of the broker',async()=>{
  const cases=[
    ['site.identity.inspect', {...identity,unexpected:'fixture'}],
    ['site.identity.inspect', {...identity,fields:{...identity.fields,unexpected:'fixture'}}],
    ['site.identity.inspect', {...identity,fingerprint:'bad'}],
    ['site.identity.inspect', {...identity,fields:{...identity.fields,blogname:'x'.repeat(1025)}}],
    ['connector.discover', {...discovery,unexpected:'fixture'}],
    ['connector.discover', {...discovery,builders:{...discovery.builders,unexpected:true}}],
    ['connector.discover', {...discovery,environment:'production'}],
    ['connector.discover', {...discovery,builders:{...discovery.builders,acf:1}}],
  ];
  for(const [action,result] of cases){
    await assert.rejects(executeDelegatedRead(registry(),{fetch:async()=>json({...envelope(action),result})},actor,row.id,action),AccessDenied);
  }
});
test('denies disclosure if the site grant is revoked during dispatch',async()=>{
  const db=registry();const broker={async fetch(){db.rows.splice(0);return json(envelope());}};
  await assert.rejects(executeDelegatedRead(db,broker,actor,row.id,'site.identity.inspect'),AccessDenied);
});

test('hard deadline fails closed even if the broker ignores its abort signal',async()=>{
  let signal;
  const broker={fetch(request){signal=request.signal;return new Promise(()=>{});}};
  await assert.rejects(executeDelegatedRead(registry(),broker,actor,row.id,'site.identity.inspect'),AccessDenied);
  assert.equal(signal.aborted,true);
});

test('discover environment expectation follows the selected read profile',async()=>{
  const brokerFor=env=>({async fetch(){return json({...envelope('connector.discover'),result:{...discovery,environment:env}});}});
  // Production-read sites report the production Core environment; the gateway
  // must accept exactly that and keep rejecting a staging report.
  assert.equal((await executeDelegatedRead(registry(),brokerFor('production'),actor,row.id,'connector.discover','production-read')).result.environment,'production');
  await assert.rejects(executeDelegatedRead(registry(),brokerFor('staging'),actor,row.id,'connector.discover','production-read'),AccessDenied);
  // Staging keeps its exact expectation in both directions.
  assert.equal((await executeDelegatedRead(registry(),brokerFor('staging'),actor,row.id,'connector.discover','staging')).result.environment,'staging');
  await assert.rejects(executeDelegatedRead(registry(),brokerFor('production'),actor,row.id,'connector.discover','staging'),AccessDenied);
  // Managed read keeps accepting the site's actual Core environment.
  assert.equal((await executeDelegatedRead(registry(),brokerFor('production'),actor,row.id,'connector.discover','managed-read')).result.environment,'production');
  assert.equal((await executeDelegatedRead(registry(),brokerFor('staging'),actor,row.id,'connector.discover','managed-read')).result.environment,'staging');
});

test('deadline covers stalled initial registry lookup and prevents late dispatch',{timeout:8000},async()=>{
  let release,called=0;
  const db={prepare(){return {bind(){return {all(){return new Promise(r=>{release=r;});}};}};}};
  const broker={fetch(){called++;return json(envelope());}};
  await assert.rejects(executeDelegatedRead(db,broker,actor,row.id,'site.identity.inspect'),AccessDenied);
  assert.equal(typeof release,'function');
  release({results:[row]});await new Promise(r=>setImmediate(r));
  assert.equal(called,0);
});
