import test from 'node:test';
import assert from 'node:assert/strict';
import {DatabaseSync} from 'node:sqlite';
import {readFileSync} from 'node:fs';
import {rolloutManagement} from '../management-rollout.mjs';
import {outboundManagement} from '../outbound-pilot-config.mjs';
import {managementEnvironment} from '../src/management-environment.mjs';
import {PRODUCTION,STAGING} from '../staging-config.mjs';
const site='https://www.example.org';
const registryId='11111111-2222-4333-8444-555555555555';
const testBinding={expectedRegistryId:registryId,readRegistryIdentity:async ()=>registryId};
const env={CENTRAL_OUTBOUND_MANAGEMENT_PROFILE:'owner-v1',CENTRAL_OUTBOUND_MANAGEMENT_EXECUTION_ORIGIN:site,
 CENTRAL_OUTBOUND_MANAGEMENT_PRODUCTION_ORIGIN:site,CENTRAL_OUTBOUND_CHATGPT_CLIENT_ID:'https://chatgpt.com/oauth/client.json'};
test('one profile, explicit production transport and exact pin',()=>{
 const pilot={mode:'production',client:'enrollment'};
 assert.equal(outboundManagement(env,false,pilot).executionWrite,true);
 assert.throws(()=>outboundManagement(env,false,null));
 assert.throws(()=>outboundManagement({...env,CENTRAL_OUTBOUND_MANAGEMENT_WRITE_ENABLED:'false'},false,pilot));
 assert.throws(()=>outboundManagement({...env,CENTRAL_OUTBOUND_MANAGEMENT_EXECUTION_ORIGIN:site+'.example.org'},false,pilot));
});
test('production rejects staging endpoints and mismatched tenants',()=>{
 const runtime={DEPLOYMENT_MODE:'production',OUTBOUND_MANAGEMENT_PROFILE:'owner-v1',AUTH_SERVER_URL:PRODUCTION.issuer,
 MCP_SERVER_URL:PRODUCTION.resource,OUTBOUND_FIRST_TENANT:'team-webactueel',OUTBOUND_MANAGEMENT_EXECUTION_ORIGIN:site,
 OUTBOUND_MANAGEMENT_PRODUCTION_ORIGIN:site};
 assert.equal(managementEnvironment(runtime).tenant,'team-webactueel');
 for(const patch of [{AUTH_SERVER_URL:STAGING.issuer},{OUTBOUND_FIRST_TENANT:STAGING.tenant},{OUTBOUND_MANAGEMENT_PRODUCTION_ORIGIN:undefined}])
  assert.equal(managementEnvironment({...runtime,...patch}),null);
});
test('migration is repeatable and blocks release on missing readback',async()=>{
 const db=new DatabaseSync(':memory:');
 for(const name of ['schema','schema-outbound-read'])db.exec(readFileSync(new URL('../'+name+'.sql',import.meta.url),'utf8'));
 const registry={prepare:sql=>({sql,all:()=>({results:db.prepare(sql).all()})}),batch:items=>items.map(({sql})=>{db.exec(sql);return {success:true}})};
 let released=0;
 const release=({verifiedObjects})=>{assert.ok(verifiedObjects>=20);released++};
 for(let i=0;i<2;i++)await rolloutManagement({registry,release,...testBinding});
 await assert.rejects(rolloutManagement({registry:{...registry,prepare:sql=>({sql,all:()=>({results:sql.includes('name LIKE')?[]:db.prepare(sql).all()})})},release,...testBinding}),/Schema mismatch/);
 assert.equal(released,2);
 assert.equal(db.prepare('SELECT count(*) n FROM central_site_grants').get().n,0);
 db.close();
});

test('wrong identity or incomplete base never executes DDL or releases',async()=>{
 const db=new DatabaseSync(':memory:');
 let writes=0;
 const registry={
  prepare:sql=>({sql,all:()=>({results:db.prepare(sql).all()})}),
  batch:()=>{writes++;return []},
 };
 const release=()=>assert.fail('release must be blocked');
 await assert.rejects(rolloutManagement({registry,release}),/registry identity/);
 await assert.rejects(rolloutManagement({registry,release,...testBinding,
  readRegistryIdentity:async binding=>{
   assert.equal(binding,registry);
   return 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee';
  }}),/identity mismatch/);
 await assert.rejects(rolloutManagement({registry,release,...testBinding}),/Base schema mismatch/);
 db.exec("CREATE TABLE central_sites (id TEXT PRIMARY KEY NOT NULL);");
 await assert.rejects(rolloutManagement({registry,release,...testBinding}),/Base schema mismatch: central_sites/);
 assert.equal(writes,0);
 db.close();
});

import {handleManagementReadHttp} from '../src/outbound-management-read.mjs';
import {generateKeyPairSync,sign} from 'node:crypto';
test('signed connect grants once, revoke retires consent and blocks replay',async t=>{
 const db=new DatabaseSync(':memory:');
 for(const name of ['schema','schema-outbound-read'])db.exec(readFileSync(new URL('../'+name+'.sql',import.meta.url),'utf8'));
 const registry={prepare(sql){return {sql,bind(...values){return {first:()=>db.prepare(sql).get(...values),run:()=>db.prepare(sql).all(...values)}}}},
 batch(items){return items.map(i=>({success:true,results:i.run?i.run():db.exec(i.sql)}))}};
 await rolloutManagement({registry:{...registry,prepare(sql){return {...registry.prepare(sql),all:()=>({results:db.prepare(sql).all()})}}},release:()=>{},...testBinding});
 db.exec(readFileSync(new URL('../schema-outbound-read-pins.sql',import.meta.url),'utf8'));
 const key=generateKeyPairSync('ed25519').privateKey;
 const server=generateKeyPairSync('ed25519').privateKey.export({format:'jwk'});
 const binding='a'.repeat(32),epoch='e'.repeat(64),tenant=STAGING.tenant;
 db.prepare("INSERT INTO central_identity_links(provider,provider_subject,tenant_id,subject,status,approved_at) VALUES('github','123',?,'123','active','now')").run(tenant);
 db.prepare("INSERT INTO central_sites(id,tenant_id,canonical_origin,status,origin_verified) VALUES('s',?,?,'active',1)").run(tenant,site);
 db.prepare("INSERT INTO central_site_grants(site_id,tenant_id,subject,read_granted) VALUES('s',?,'123',1)").run(tenant);
 db.prepare('INSERT INTO outbound_site_pins(id,tenant_id,origin,public_key,active) VALUES(?,?,?,?,1)').run('7'.repeat(32),tenant,site,key.export({format:'jwk'}).x);
 db.prepare("INSERT INTO outbound_read_bindings VALUES(?,?,'s','123',?,?,1)").run(binding,tenant,site,key.export({format:'jwk'}).x);
 const runtime={DEPLOYMENT_MODE:'staging',AUTH_SERVER_URL:STAGING.issuer,MCP_SERVER_URL:STAGING.resource,
 REGISTRY:registry,OUTBOUND_READ_ENABLED:'1',OUTBOUND_READ_LIMIT:{limit:()=>({success:true})},
 OUTBOUND_FIRST_SERVER_PUBLIC_KEY:server.x,OUTBOUND_READ_JOB_SIGNER:{get:()=>JSON.stringify(server)},
 OUTBOUND_READ_RESULT_KEY:{get:()=>Buffer.alloc(32,1).toString('base64url')},
 OUTBOUND_MANAGEMENT_PROFILE:'owner-v1',OUTBOUND_MANAGEMENT_READ_ENABLED:'1',OUTBOUND_MANAGEMENT_WRITE_ENABLED:'1',
 OUTBOUND_MANAGEMENT_EXECUTION_ENABLED:'1',OUTBOUND_MANAGEMENT_EXECUTION_WRITE_ENABLED:'1',
 OUTBOUND_MANAGEMENT_EXECUTION_ORIGIN:site,OUTBOUND_MANAGEMENT_PRODUCTION_ORIGIN:site};
 const aud=new URL(STAGING.resource).origin,ts=Math.floor(Date.now()/1000);
 let clock=ts, activeBinding=binding;
 t.mock.method(Date,'now',()=>clock*1000);
 function send(kind,signAs=kind,consentEpoch=epoch,stamp=ts,expiry=ts+600,flag){
  const body=JSON.stringify({aud,site,grant:activeBinding,nonce:'b'.repeat(32),ts:stamp,epoch:consentEpoch,...(kind==='revoke'?{}:{actions:['connector.batch','site.identity.update'],consent_exp:expiry,...(flag===undefined?{}:{has_write_actions:flag})})});
  const sig=sign(null,Buffer.from('webactueel/wordpress-outbound-management-read/v1\n'+signAs+'\n'+body),key).toString('base64url');
  return handleManagementReadHttp(new Request(aud+'/wordpress/outbound/management-read/'+kind,{method:'POST',body,
   headers:{'content-type':'application/json','x-wp-read-binding':activeBinding,'x-wp-read-signature':sig}}),runtime);
 }
 const grant=()=>db.prepare('SELECT write_granted n FROM central_site_grants').get().n;
 assert.equal((await send('connect','announce')).status,403);
 assert.equal(grant(),0);
 const response=await send('connect');
 assert.equal(response.status,204);
 assert.equal(response.headers.get('x-wp-grant'),binding+'.'+epoch);
 assert.equal(grant(),1);
 assert.equal((await send('connect')).status,403);
 const insert=db.prepare("INSERT INTO outbound_management_execution_jobs(id,binding_id,epoch,origin,tenant_id,subject,site_id,domain,mode,request_id,expires_at,state,lease,deadline,payload_ciphertext,created_at) VALUES(?,?,?,?,?,'123','s','content',?,?,?, ?,?,?, 'opaque',?)");
 insert.run('1'.repeat(32),binding,epoch,site,tenant,'preview','req-one',ts+90,'queued',null,null,ts);
 insert.run('2'.repeat(32),binding,epoch,site,tenant,'apply','req-two',ts+90,'dispatched','f'.repeat(32),ts+25,ts);
 assert.equal((await send('revoke')).status,204);
 assert.deepEqual(db.prepare('SELECT state FROM outbound_management_execution_jobs ORDER BY id').all().map(row=>row.state),['cancelled','unknown']);
 assert.throws(()=>insert.run('3'.repeat(32),binding,epoch,site,tenant,'apply','req-three',ts+90,'queued',null,null,ts),/UNIQUE/);
 assert.equal(grant(),0);
 assert.equal((await send('connect')).status,403);
 assert.equal((await send('poll')).status,403);
 assert.equal(grant(),0);
 // A new read session cannot grant writes. A fresh explicit connect may,
 // but neither it nor an old signed poll may resurrect unresolved jobs.
 const freshEpoch='d'.repeat(64);
 assert.equal((await send('announce','announce',freshEpoch)).status,204);
 assert.equal((await send('poll','poll',freshEpoch,ts+1)).status,204);
 assert.equal(grant(),0);
 assert.equal((await send('announce','announce',freshEpoch,ts+2,ts+600,true)).status,204);
 assert.equal(grant(),0); // Even a signed declaration of real mutation capability is inventory only.
 assert.equal((await send('connect','connect',freshEpoch,ts+3,ts+600,false)).status,403);
 assert.equal(grant(),0);
 assert.equal((await send('connect','connect',freshEpoch,ts+3,ts+600,true)).status,204);
 assert.equal(grant(),1);
 assert.equal((await send('poll','poll',freshEpoch,ts+4)).status,204);
 assert.equal((await send('poll')).status,403);
 assert.deepEqual(db.prepare('SELECT state FROM outbound_management_execution_jobs ORDER BY id').all().map(row=>row.state),['cancelled','unknown']);
 // Natural expiration and re-enrollment are not write consent.
 clock=ts+601;
 const nextEpoch='c'.repeat(64);
 assert.equal((await send('announce','announce',nextEpoch,clock,clock+600,true)).status,204);
 assert.equal(grant(),0);
 assert.equal((await send('connect','connect',nextEpoch,clock+1,clock+600,true)).status,204);
 assert.equal(grant(),1);
 db.prepare('UPDATE outbound_read_bindings SET active=0 WHERE id=?').run(binding);
 activeBinding='9'.repeat(32);
 db.prepare("INSERT INTO outbound_read_bindings VALUES(?,?,'s','123',?,?,1)").run(activeBinding,tenant,site,key.export({format:'jwk'}).x);
 assert.equal((await send('announce','announce','8'.repeat(64),clock+2,clock+600,true)).status,204);
 assert.equal(grant(),0);
 // A separately and exactly pinned canonical site need not share the configured
 // transport origin. The new binding still requires an explicit signed connect.
 runtime.OUTBOUND_MANAGEMENT_EXECUTION_ORIGIN='https://transport.example.org';
 runtime.OUTBOUND_MANAGEMENT_PRODUCTION_ORIGIN=runtime.OUTBOUND_MANAGEMENT_EXECUTION_ORIGIN;
 assert.equal((await send('connect','connect','8'.repeat(64),clock+3,clock+600,true)).status,204);
 assert.equal(grant(),1);
 db.close();
});

test('shared owner-v1 promotes primary only; legacy secondary keeps exact manual epoch',async t=>{
 const db=new DatabaseSync(':memory:');t.after(()=>db.close());
 for(const f of ['schema.sql','schema-outbound-read.sql','schema-outbound-read-pins.sql','schema-outbound-management-read.sql','schema-outbound-management-write.sql','schema-outbound-management-execution.sql','schema-outbound-management-manual-consent.sql'])
  db.exec(readFileSync(new URL('../'+f,import.meta.url),'utf8'));
 const run=(sql,...args)=>db.prepare(sql).run(...args),get=(sql,...args)=>db.prepare(sql).get(...args);
 const registry={prepare(sql){return {bind(...args){return {first:async()=>get(sql,...args),run:async()=>run(sql,...args),all:async()=>({results:db.prepare(sql).all(...args)})}}}},
  async batch(stmts){db.exec('BEGIN IMMEDIATE');try{const out=[];for(const s of stmts)out.push(await s.all());db.exec('COMMIT');return out;}catch(error){db.exec('ROLLBACK');throw error;}}};
 const tenant=STAGING.tenant,subject='123',server=generateKeyPairSync('ed25519').privateKey.export({format:'jwk'});
 const primary='https://test.vroomrijscholen.nl',secondary='https://andrewbaeten.nl',third='https://new.example.org';
 const runtime={DEPLOYMENT_MODE:'staging',AUTH_SERVER_URL:STAGING.issuer,MCP_SERVER_URL:STAGING.resource,
  OUTBOUND_MANAGEMENT_EXECUTION_ORIGIN:primary,OUTBOUND_MANAGEMENT_ADDITIONAL_ORIGINS:secondary,OUTBOUND_MANAGEMENT_PROFILE:'owner-v1',
  OUTBOUND_READ_ENABLED:'1',OUTBOUND_MANAGEMENT_READ_ENABLED:'1',OUTBOUND_MANAGEMENT_WRITE_ENABLED:'1',
  OUTBOUND_MANAGEMENT_EXECUTION_ENABLED:'1',OUTBOUND_MANAGEMENT_EXECUTION_WRITE_ENABLED:'1',REGISTRY:registry,
  OUTBOUND_READ_LIMIT:{limit:async()=>({success:true})},OUTBOUND_FIRST_SERVER_PUBLIC_KEY:server.x,
  OUTBOUND_READ_JOB_SIGNER:{get:async()=>JSON.stringify(server)},OUTBOUND_READ_RESULT_KEY:{get:async()=>Buffer.alloc(32,1).toString('base64url')}};
 run("INSERT INTO central_identity_links(provider,provider_subject,tenant_id,subject,status,approved_at) VALUES('github',?,?,?,'active','fixture')",subject,tenant,subject);
 const cards=[primary,secondary,third].map((origin,i)=>{
  const siteId='site-fixture-'+i,key=generateKeyPairSync('ed25519').privateKey,binding=String(i+1).repeat(32),epoch=String(i+4).repeat(64),pub=key.export({format:'jwk'}).x;
  run("INSERT INTO central_sites(id,tenant_id,canonical_origin,status,origin_verified) VALUES(?,?,?,'active',1)",siteId,tenant,origin);
  run('INSERT INTO central_site_grants(site_id,tenant_id,subject,read_granted) VALUES(?,?,?,1)',siteId,tenant,subject);
  run('INSERT INTO outbound_site_pins(id,tenant_id,origin,public_key,active) VALUES(?,?,?,?,1)',String(i+7).repeat(32),tenant,origin,pub);
  run('INSERT INTO outbound_read_bindings VALUES(?,?,?,?,?,?,1)',binding,tenant,siteId,subject,origin,pub);
  return {origin,siteId,key,binding,epoch};
 });
 const [testsite,oldsite,other]=cards,ts=Math.floor(Date.now()/1000),expires=ts+600,aud=new URL(STAGING.resource).origin;
 let clock=ts,nonce=0;t.mock.method(Date,'now',()=>clock*1000);
 const actions=['connector.batch','site.identity.update'];
 const grant=c=>get('SELECT write_granted,manual_write_binding_epoch FROM central_site_grants WHERE site_id=?',c.siteId);
 const send=(c,kind,flag)=>{
  const payload={aud,site:c.origin,grant:c.binding,nonce:(++nonce).toString(16).padStart(32,'0'),ts:++clock,epoch:c.epoch,
   ...(kind==='revoke'?{}:{actions,consent_exp:expires,...(flag===undefined?{}:{has_write_actions:flag})})};
  const body=JSON.stringify(payload),sig=sign(null,Buffer.from('webactueel/wordpress-outbound-management-read/v1\n'+kind+'\n'+body),c.key).toString('base64url');
  return handleManagementReadHttp(new Request(aud+'/wordpress/outbound/management-read/'+kind,{method:'POST',body,headers:{'content-type':'application/json','x-wp-read-binding':c.binding,'x-wp-read-signature':sig}}),runtime);
 };
 // Fresh inventory (including legacy wire form) must never grant permission.
 assert.equal((await send(testsite,'announce',true)).status,204);assert.equal(grant(testsite).write_granted,0);
 assert.equal((await send(testsite,'poll',true)).status,204);assert.equal(grant(testsite).write_granted,0);
 assert.equal((await send(testsite,'connect',false)).status,403);assert.equal(grant(testsite).write_granted,0);
 assert.equal((await send(oldsite,'poll')).status,204);assert.equal(grant(oldsite).write_granted,0);
 assert.equal((await send(oldsite,'connect',true)).status,403);assert.equal(grant(oldsite).write_granted,0);
 assert.equal((await send(other,'connect',true)).status,403);assert.equal(grant(other).write_granted,0);
 // Simulate the existing independent browser approval exactly once; new
 // primary signed connect must not touch the secondary's standing grant.
 run('UPDATE central_site_grants SET write_granted=1,manual_write_binding_epoch=? WHERE site_id=?',oldsite.binding+':'+oldsite.epoch,oldsite.siteId);
 const manual={...grant(oldsite)};
 assert.equal((await send(testsite,'connect',true)).status,204);assert.equal(grant(testsite).write_granted,1);
 assert.equal((await send(oldsite,'poll')).status,204);assert.deepEqual({...grant(oldsite)},manual);
 assert.equal((await send(oldsite,'connect',true)).status,403);assert.deepEqual({...grant(oldsite)},manual);
 assert.equal((await send(testsite,'revoke')).status,204);assert.equal(grant(testsite).write_granted,0);assert.deepEqual({...grant(oldsite)},manual);
 assert.equal((await send(testsite,'connect',true)).status,403);assert.equal(grant(testsite).write_granted,0);
});
