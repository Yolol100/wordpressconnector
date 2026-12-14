import test from 'node:test';
import assert from 'node:assert/strict';
import {DatabaseSync} from 'node:sqlite';
import {readFileSync} from 'node:fs';
import {createHash,randomBytes} from 'node:crypto';
import {STAGING} from '../staging-config.mjs';
import {fileCanaryReady,fileCanaryTool,fileCanaryScopeChallenge,handleFileCanaryHttp} from '../src/outbound-file-canary.mjs';
import {FILE_CANARY_SCOPE,FILE_CANARY_ACTION,FILE_CANARY_DOMAIN,FILE_CANARY_ORIGINAL,FILE_CANARY_CHANGED} from '../src/outbound-file-canary-policy.mjs';
import {directTitleOAuthPolicy} from '../auth/src/direct-title-oauth-policy.mjs';
import {hostingResourcePolicy} from '../auth/src/hosting-resource-policy.mjs';

const origin='https://fixture.example.org',tenant=STAGING.tenant,subject='123456789',site='fixture-site';
const binding='a'.repeat(32),consent='b'.repeat(32);
const path='wp-content/themes/fixture/wpconnector-canary-'+consent+'.txt';
const aud=new URL(STAGING.resource).origin,actor={verified:true,tenantId:tenant,subject,scopes:['sites:read',FILE_CANARY_SCOPE]};
const sha=x=>createHash('sha256').update(x).digest('hex');
const proof={status:'complete',original_sha256:sha(FILE_CANARY_ORIGINAL),changed_sha256:sha(FILE_CANARY_CHANGED),restored_sha256:sha(FILE_CANARY_ORIGINAL),removed:true};

async function fixture(t){
  const db=new DatabaseSync(':memory:');t.after(()=>db.close());
  for(const file of ['schema.sql','schema-outbound-read.sql','schema-outbound-read-pins.sql','schema-outbound-file-canary.sql'])db.exec(readFileSync(new URL('../'+file,import.meta.url),'utf8'));
  const siteKeys=await crypto.subtle.generateKey('Ed25519',true,['sign','verify']),serverKeys=await crypto.subtle.generateKey('Ed25519',true,['sign','verify']);
  const sitePublic=(await crypto.subtle.exportKey('jwk',siteKeys.publicKey)).x;
  const {kty,crv,x,d}=await crypto.subtle.exportKey('jwk',serverKeys.privateKey);
  db.prepare("INSERT INTO central_identity_links(provider,provider_subject,tenant_id,subject,status,approved_at) VALUES ('github',?,?,?,'active',CURRENT_TIMESTAMP)").run(subject,tenant,subject);
  db.prepare("INSERT INTO central_sites(id,tenant_id,canonical_origin,status,origin_verified) VALUES (?,?,?,'active',1)").run(site,tenant,origin);
  db.prepare('INSERT INTO central_site_grants(site_id,tenant_id,subject,read_granted,write_granted) VALUES (?,?,?,1,0)').run(site,tenant,subject);
  db.prepare('INSERT INTO outbound_site_pins(id,tenant_id,origin,public_key,active) VALUES (?,?,?,?,1)').run('c'.repeat(32),tenant,origin,sitePublic);
  db.prepare('INSERT INTO outbound_read_bindings VALUES (?,?,?,?,?,?,1)').run(binding,tenant,site,subject,origin,sitePublic);
  const registry={prepare(sql){const stmt=db.prepare(sql);return {bind(...args){return {async first(){return stmt.get(...args)??null;},async all(){return {success:true,results:stmt.all(...args)};}};}};},batch(){throw Error('unexpected batch');}};
  const storage=randomBytes(32).toString('base64url');
  const env={DEPLOYMENT_MODE:'staging',AUTH_SERVER_URL:STAGING.issuer,MCP_SERVER_URL:STAGING.resource,OUTBOUND_READ_ENABLED:'1',
    OUTBOUND_FIRST_SERVER_PUBLIC_KEY:x,OUTBOUND_FILE_CANARY_ENABLED:'1',OUTBOUND_FILE_CANARY_ORIGIN:origin,REGISTRY:registry,
    OUTBOUND_READ_LIMIT:{limit:async()=>({success:true})},OUTBOUND_READ_JOB_SIGNER:{get:async()=>JSON.stringify({kty,crv,x,d})},
    OUTBOUND_READ_RESULT_KEY:{get:async()=>storage}};
  const now=()=>Math.floor(Date.now()/1000);
  async function message(kind,fields={},domain=FILE_CANARY_DOMAIN,key=siteKeys.privateKey){
    const v={aud,site:origin,grant:binding,nonce:randomBytes(16).toString('hex'),ts:now(),consent,path,...(kind==='poll'?{consent_exp:now()+900}:{}),...fields};
    const body=JSON.stringify(v),signature=Buffer.from(await crypto.subtle.sign('Ed25519',key,new TextEncoder().encode(domain+'\n'+kind+'\n'+body))).toString('base64url');
    return {body,headers:{'content-type':'application/json','x-wp-read-binding':v.grant,'x-wp-read-signature':signature}};
  }
  const send=(kind,init,config=env)=>handleFileCanaryHttp(new Request(aud+'/wordpress/outbound/file-canary/'+kind,{method:'POST',...init}),config);
  return {env,db,siteKeys,serverKeys,sitePublic,message,send,now};
}

test('exact staging scope, signed independent consent, one dispatch, verified receipt',async t=>{
  const {env,db,serverKeys,message,send,now}=await fixture(t);
  assert.equal(fileCanaryReady({...env,OUTBOUND_FILE_CANARY_ENABLED:'0'}),false);
  assert.equal(fileCanaryReady({...env,DEPLOYMENT_MODE:'production'}),false);
  assert.equal(fileCanaryReady({...env,OUTBOUND_FILE_CANARY_ORIGIN:origin+'/'}),false);
  assert.equal(fileCanaryReady({...env,OUTBOUND_FILE_CANARY_ORIGIN:origin+','+origin}),false);
  assert.equal(fileCanaryReady({...env,OUTBOUND_FILE_CANARY_ORIGIN:origin+', https://second.example.org'}),false);
  await assert.rejects(fileCanaryTool(env,{...actor,scopes:['sites:read']},origin));
  await assert.rejects(fileCanaryTool(env,{...actor,tenantId:'foreign-tenant'},origin));
  await assert.rejects(fileCanaryTool(env,actor,'https://other.example.org'));
  assert.equal((await send('poll',await message('poll'))).status,204);
  const q=await fileCanaryTool(env,actor,origin);
  assert.equal(q.status,'awaiting_local_owner_consent');assert.equal(q.executed,false);
  await assert.rejects(fileCanaryTool(env,actor,origin));
  const row=()=>db.prepare('SELECT state FROM outbound_file_canary_jobs').get().state;
  assert.equal(row(),'queued');
  for(const bad of [
    await message('poll',{consent_exp:now()-1}),
    await message('poll',{path:'wp-content/themes/fixture/style.css'}),
    await message('poll',{path:path+'\n'}),
    await message('poll',{site:'https://other.example.org'}),
    await message('poll',{ts:now()-31}),
    await message('poll',{action:'filesystem.write_text'}),
    await message('poll',{},'webactueel/wordpress-outbound-read/v1'),
    await message('poll',{},FILE_CANARY_DOMAIN,serverKeys.privateKey),
  ])assert.equal((await send('poll',bad)).status,403);
  assert.equal(row(),'queued');
  const packet=await message('poll');
  assert.equal((await send('poll',packet,{...env,OUTBOUND_FILE_CANARY_ENABLED:'0'})).status,404);
  const results=await Promise.all([send('poll',packet),send('poll',packet)]);
  assert.deepEqual(results.map(r=>r.status).sort(),[200,204]);
  const resp=results.find(r=>r.status===200),body=await resp.text(),j=JSON.parse(body);
  assert.equal(j.action,FILE_CANARY_ACTION);assert.equal(j.job,q.job_id);assert.equal(j.path,path);
  assert.equal(j.nonce,JSON.parse(packet.body).nonce);
  assert.ok(await crypto.subtle.verify('Ed25519',serverKeys.publicKey,Buffer.from(resp.headers.get('x-wp-read-signature'),'base64url'),new TextEncoder().encode(FILE_CANARY_DOMAIN+'\njob\n'+body)));
  assert.equal(row(),'dispatched');
  assert.equal((await fileCanaryTool(env,actor,origin,q.job_id)).executed,null);
  assert.equal((await send('result',await message('result',{job:j.job,result:{...proof,removed:false}}))).status,403);
  assert.equal((await send('result',await message('result',{job:j.job,result:{...proof,original_sha256:'0'.repeat(64)}}))).status,403);
  assert.equal(row(),'dispatched');
  const receipt=await message('result',{job:j.job,result:proof});
  assert.equal((await send('result',receipt)).status,204);
  assert.equal((await send('result',receipt)).status,403);
  const done=await fileCanaryTool(env,actor,origin,q.job_id);
  assert.equal(done.executed,true);assert.deepEqual(done.result,proof);
  assert.equal(db.prepare('SELECT write_granted FROM central_site_grants').get().write_granted,0);
  assert.equal(db.prepare('SELECT count(*) n FROM outbound_current_bindings').get().n,1);
});

test('multiple exact operator-approved staging origins share the same signed canary without widening targets',async t=>{
  const {env,db,siteKeys,message,send,now}=await fixture(t);
  const secondSiteKeys=await crypto.subtle.generateKey('Ed25519',true,['sign','verify']);
  const secondOrigin='https://andrewbaeten.nl',secondSite='fixture-site-second';
  const secondBinding='d'.repeat(32),secondConsent='e'.repeat(32);
  const secondPath='wp-content/themes/fixture/wpconnector-canary-'+secondConsent+'.txt';
  const secondPublic=(await crypto.subtle.exportKey('jwk',secondSiteKeys.publicKey)).x;
  db.prepare("INSERT INTO central_sites(id,tenant_id,canonical_origin,status,origin_verified) VALUES (?,?,?,'active',1)").run(secondSite,tenant,secondOrigin);
  db.prepare('INSERT INTO central_site_grants(site_id,tenant_id,subject,read_granted,write_granted) VALUES (?,?,?,1,0)').run(secondSite,tenant,subject);
  db.prepare('INSERT INTO outbound_site_pins(id,tenant_id,origin,public_key,active) VALUES (?,?,?,?,1)').run('f'.repeat(32),tenant,secondOrigin,secondPublic);
  db.prepare('INSERT INTO outbound_read_bindings VALUES (?,?,?,?,?,?,1)').run(secondBinding,tenant,secondSite,subject,secondOrigin,secondPublic);
  const multi={...env,OUTBOUND_FILE_CANARY_ORIGIN:origin+','+secondOrigin};
  assert.equal(fileCanaryReady(multi),true);
  const queued=await fileCanaryTool(multi,actor,secondOrigin);
  assert.equal(queued.status,'awaiting_local_owner_consent');
  assert.equal(queued.executed,false);
  await assert.rejects(fileCanaryTool(multi,actor,'https://unlisted.example.org'));
  const packet=await message('poll',{site:secondOrigin,grant:secondBinding,consent:secondConsent,path:secondPath},FILE_CANARY_DOMAIN,secondSiteKeys.privateKey);
  const response=await send('poll',packet,multi);
  assert.equal(response.status,200);
  const body=await response.text(),job=JSON.parse(body);
  assert.equal(job.site,secondOrigin);
  assert.equal(job.grant,secondBinding);
  assert.equal(job.job,queued.job_id);
  assert.equal(job.path,secondPath);
  const receipt=await message('result',{site:secondOrigin,grant:secondBinding,consent:secondConsent,path:secondPath,job:job.job,result:proof},FILE_CANARY_DOMAIN,secondSiteKeys.privateKey);
  assert.equal((await send('result',receipt,multi)).status,204);
  assert.equal((await fileCanaryTool(multi,actor,secondOrigin,queued.job_id)).executed,true);
  assert.equal(db.prepare('SELECT write_granted FROM central_site_grants WHERE site_id=?').get(secondSite).write_granted,0);
  assert.equal(db.prepare('SELECT count(*) n FROM outbound_file_canary_jobs').get().n,1);
  assert.equal(fileCanaryReady({...multi,OUTBOUND_FILE_CANARY_ORIGIN:origin+',https://unlisted.example.org/path'}),false);
});

test('OAuth reauthorization is limited to the already authorized pinned origin and creates no job',async t=>{
  const {env,db}=await fixture(t);
  const readActor={...actor,scopes:['sites:read']};
  const answer=await fileCanaryScopeChallenge(env,readActor,origin);
  assert.equal(answer.isError,true);
  assert.deepEqual(answer._meta['mcp/www_authenticate'],['Bearer resource_metadata="'+new URL('/.well-known/oauth-protected-resource/mcp',STAGING.resource).href+'", error="insufficient_scope", error_description="Consent is required for the staging file canary", scope="sites:read '+FILE_CANARY_SCOPE+'"']);
  for(const invalid of [
    [env,actor,origin],
    [env,{...readActor,tenantId:'foreign-tenant'},origin],
    [env,{...readActor,subject:'123456788'},origin],
    [env,readActor,'https://other.example.org'],
    [{...env,DEPLOYMENT_MODE:'production'},readActor,origin],
    [{...env,OUTBOUND_FILE_CANARY_ENABLED:'0'},readActor,origin]
  ])await assert.rejects(fileCanaryScopeChallenge(...invalid));
  db.prepare('UPDATE outbound_read_bindings SET active=0 WHERE id=?').run(binding);
  await assert.rejects(fileCanaryScopeChallenge(env,readActor,origin));
  assert.equal(db.prepare('SELECT count(*) n FROM outbound_file_canary_jobs').get().n,0);
  assert.equal(db.prepare('SELECT write_granted FROM central_site_grants').get().write_granted,0);
});

test('expired undispatched canary remains inert and cannot be requeued',async t=>{
  const {env,db,sitePublic,message,send,now}=await fixture(t);
  const q=await fileCanaryTool(env,actor,origin);
  const t0=now();
  db.prepare('UPDATE outbound_file_canary_jobs SET created_at=?,expires_at=? WHERE id=?').run(t0-1801,t0-1,q.job_id);
  const expired=await fileCanaryTool(env,actor,origin,q.job_id);
  assert.equal(expired.status,'expired_not_dispatched');
  assert.equal(expired.executed,false);
  const before=db.prepare('SELECT * FROM outbound_file_canary_jobs WHERE id=?').get(q.job_id);
  assert.equal((await send('poll',await message('poll'))).status,204);
  assert.equal((await send('result',await message('result',{job:q.job_id,result:proof}))).status,403);
  await assert.rejects(fileCanaryTool(env,actor,origin));
  assert.deepEqual(db.prepare('SELECT * FROM outbound_file_canary_jobs WHERE id=?').get(q.job_id),before);
  assert.equal(before.state,'queued');
  for(const field of ['consent_id','path','dispatched_at','deadline','result'])assert.equal(before[field],null);
  db.prepare('UPDATE outbound_read_bindings SET active=0 WHERE id=?').run(binding);
  await assert.rejects(fileCanaryTool(env,actor,origin,q.job_id));
  db.prepare('INSERT INTO outbound_read_bindings VALUES (?,?,?,?,?,?,1)').run('d'.repeat(32),tenant,site,subject,origin,sitePublic);
  await assert.rejects(fileCanaryTool(env,actor,origin));
  assert.equal(db.prepare('SELECT count(*) n FROM outbound_file_canary_jobs').get().n,1);
  assert.equal(db.prepare('SELECT write_granted FROM central_site_grants').get().write_granted,0);
});

test('expired dispatch is unknown, never renewed; revoked binding cannot disclose or re-enqueue',async t=>{
  const {env,db,sitePublic,message,send,now}=await fixture(t);
  const q=await fileCanaryTool(env,actor,origin);
  assert.equal((await send('poll',await message('poll'))).status,200);
  db.prepare('UPDATE outbound_file_canary_jobs SET deadline=?').run(now()-1);
  const unknown=await fileCanaryTool(env,actor,origin,q.job_id);
  assert.equal(unknown.status,'unknown');assert.equal(unknown.executed,null);
  assert.equal((await send('poll',await message('poll'))).status,204);
  await assert.rejects(fileCanaryTool(env,actor,origin));
  assert.equal((await send('result',await message('result',{job:q.job_id,result:{status:'unknown',step:'restore'}}))).status,204);
  db.prepare('UPDATE outbound_read_bindings SET active=0 WHERE id=?').run(binding);
  await assert.rejects(fileCanaryTool(env,actor,origin,q.job_id));
  db.prepare('INSERT INTO outbound_read_bindings VALUES (?,?,?,?,?,?,1)').run('d'.repeat(32),tenant,site,subject,origin,sitePublic);
  await assert.rejects(fileCanaryTool(env,actor,origin));
  assert.equal(db.prepare('SELECT count(*) n FROM outbound_file_canary_jobs').get().n,1);
});

test('dedicated scope stays disabled by default and is pinned to the same explicit staging client',()=>{
  const baseEnv={ISSUER:STAGING.issuer,MCP_SERVER_URL:STAGING.resource,DEPLOYMENT_MODE:'staging',TENANT_ID:tenant};
  const clientId='FixtureExistingAppClient01',scope=['sites:read',FILE_CANARY_SCOPE];
  const request={resource:STAGING.resource,clientId,scope};
  const off=directTitleOAuthPolicy(baseEnv,hostingResourcePolicy(baseEnv));
  assert.equal(off.options.scopesSupported.includes(FILE_CANARY_SCOPE),false);assert.equal(off.accept(request),false);
  const env={...baseEnv,OUTBOUND_FILE_CANARY_ENABLED:'1',OUTBOUND_FILE_CANARY_CLIENT_ID:clientId};
  const p=directTitleOAuthPolicy(env,hostingResourcePolicy(env));
  assert.equal(p.options.scopesSupported.includes(FILE_CANARY_SCOPE),true);
  assert.equal(p.accept(request),true);assert.equal(p.accept({...request,clientId:'OtherExistingClient01'}),false);
  assert.equal(p.exchange({clientId,subjectClientId:clientId,grantType:'refresh_token',resource:STAGING.resource,scope:['sites:read'],requestedScope:scope}),false);
  assert.throws(()=>directTitleOAuthPolicy({...env,DEPLOYMENT_MODE:'production'},hostingResourcePolicy(baseEnv)));
});

const successorDomain='webactueel/wordpress-outbound-file-canary/v2';
function applySuccessor(db){
  db.exec(readFileSync(new URL('../schema-outbound-file-canary-successor.sql',import.meta.url),'utf8'));
}
test('successor preserves the original, is opt-in and requires a newly signed job-bound consent',async t=>{
  const {env,db,message,send,serverKeys,now}=await fixture(t);
  const old=await fileCanaryTool(env,actor,origin);
  const beforeMigration=db.prepare('SELECT * FROM outbound_file_canary_jobs WHERE id=?').get(old.job_id);
  applySuccessor(db);
  assert.deepEqual(db.prepare('SELECT * FROM outbound_file_canary_jobs WHERE id=?').get(old.job_id),beforeMigration);
  const enabled={...env,OUTBOUND_FILE_CANARY_SUCCESSOR_ENABLED:'1'};
  await assert.rejects(fileCanaryTool(enabled,actor,origin,undefined,old.job_id));
  const expiredAt=now()-2;
  db.prepare('UPDATE outbound_file_canary_jobs SET created_at=?,expires_at=? WHERE id=?').run(expiredAt-1800,expiredAt,old.job_id);
  const historical=db.prepare('SELECT * FROM outbound_file_canary_jobs WHERE id=?').get(old.job_id);
  await assert.rejects(fileCanaryTool(env,actor,origin,undefined,old.job_id));
  await assert.rejects(fileCanaryTool(enabled,{...actor,scopes:['sites:read']},origin,undefined,old.job_id));
  await assert.rejects(fileCanaryTool(enabled,{...actor,subject:'123456788'},origin,undefined,old.job_id));
  await assert.rejects(fileCanaryTool(enabled,actor,origin,old.job_id,old.job_id));
  const enqueues=await Promise.allSettled([fileCanaryTool(enabled,actor,origin,undefined,old.job_id),fileCanaryTool(enabled,actor,origin,undefined,old.job_id)]);
  assert.deepEqual(enqueues.map(x=>x.status).sort(),['fulfilled','rejected']);
  const q=enqueues.find(x=>x.status==='fulfilled').value;
  assert.equal(q.status,'awaiting_fresh_job_bound_owner_consent');
  assert.equal(q.predecessor_id,old.job_id);
  assert.equal(q.executed,false);
  assert.notEqual(q.job_id,old.job_id);
  assert.deepEqual(db.prepare('SELECT * FROM outbound_file_canary_jobs WHERE id=?').get(old.job_id),historical);
  assert.equal((await fileCanaryTool(enabled,actor,origin,old.job_id)).status,'expired_not_dispatched');
  assert.equal((await fileCanaryTool(enabled,actor,origin,q.job_id)).status,'awaiting_fresh_job_bound_owner_consent');
  await assert.rejects(fileCanaryTool(enabled,actor,origin));
  await assert.rejects(fileCanaryTool(enabled,actor,origin,undefined,old.job_id));
  await assert.rejects(fileCanaryTool(enabled,actor,origin,undefined,q.job_id));
  assert.throws(()=>db.prepare('UPDATE outbound_file_canary_jobs SET expires_at=? WHERE id=?').run(now()+60,old.job_id));
  assert.throws(()=>db.prepare('DELETE FROM outbound_file_canary_jobs WHERE id=?').run(old.job_id));
  assert.throws(()=>db.prepare('DELETE FROM outbound_file_canary_successors WHERE id=?').run(q.job_id));
  assert.equal((await send('poll',await message('poll'),enabled)).status,204);
  const approved=now();
  const valid={job:q.job_id,approved_at:approved,consent_exp:approved+1800};
  const v2=(fields=valid,domain=successorDomain)=>message('poll',fields,domain);
  assert.equal((await send('v2/poll',await v2(),env)).status,404);
  assert.equal((await send('v2/poll',await v2(valid,FILE_CANARY_DOMAIN),enabled)).status,403);
  assert.equal((await send('v2/poll',await message('poll',{},successorDomain),enabled)).status,403);
  assert.equal((await send('v2/poll',await v2({...valid,job:old.job_id}),enabled)).status,204);
  assert.equal((await send('v2/poll',await v2({...valid,approved_at:expiredAt,consent_exp:expiredAt+1800}),enabled)).status,204);
  assert.equal((await send('v2/poll',await v2({...valid,consent_exp:approved+1799}),enabled)).status,403);
  assert.equal((await send('v2/poll',await v2({...valid,path:'wp-content/themes/fixture/style.css'}),enabled)).status,403);
  assert.equal(db.prepare('SELECT state FROM outbound_file_canary_successors').get().state,'queued');
  const packet=await v2();
  const replies=await Promise.all([send('v2/poll',packet,enabled),send('v2/poll',packet,enabled)]);
  assert.deepEqual(replies.map(r=>r.status).sort(),[200,204]);
  const response=replies.find(r=>r.status===200),body=await response.text(),job=JSON.parse(body);
  assert.equal(job.job,q.job_id);assert.equal(job.path,path);assert.equal(job.nonce,JSON.parse(packet.body).nonce);
  assert.ok(await crypto.subtle.verify('Ed25519',serverKeys.publicKey,Buffer.from(response.headers.get('x-wp-read-signature'),'base64url'),new TextEncoder().encode(successorDomain+'\njob\n'+body)));
  assert.equal((await fileCanaryTool(enabled,actor,origin,q.job_id)).executed,null);
  assert.equal((await send('result',await message('result',{job:q.job_id,result:proof}),enabled)).status,403);
  assert.equal((await send('v2/result',await message('result',{job:old.job_id,result:proof},successorDomain),enabled)).status,403);
  assert.equal((await send('v2/result',await message('result',{job:q.job_id,result:{...proof,removed:false}},successorDomain),enabled)).status,403);
  const receipt=await message('result',{job:q.job_id,result:proof},successorDomain);
  // Disabling new dispatch must not hide an outstanding operation or its late receipt.
  assert.equal((await fileCanaryTool(env,actor,origin,q.job_id)).executed,null);
  assert.equal((await send('v2/poll',packet,env)).status,404);
  assert.equal((await send('v2/result',receipt,env)).status,204);
  assert.equal((await send('v2/result',receipt,env)).status,403);
  const done=await fileCanaryTool(env,actor,origin,q.job_id);
  assert.equal(done.executed,true);assert.deepEqual(done.result,proof);
  assert.deepEqual(db.prepare('SELECT * FROM outbound_file_canary_jobs WHERE id=?').get(old.job_id),historical);
  assert.equal(db.prepare('SELECT write_granted FROM central_site_grants').get().write_granted,0);
  assert.equal(db.prepare('SELECT count(*) n FROM outbound_file_canary_successors').get().n,1);
});
test('dispatched, unknown and rebound predecessors cannot get a successor',async t=>{
  const {env,db,message,send,sitePublic,now}=await fixture(t);
  applySuccessor(db);
  const enabled={...env,OUTBOUND_FILE_CANARY_SUCCESSOR_ENABLED:'1'};
  const old=await fileCanaryTool(enabled,actor,origin);
  assert.equal((await send('poll',await message('poll'),enabled)).status,200);
  db.prepare('UPDATE outbound_file_canary_jobs SET deadline=?').run(now()-1);
  assert.equal((await fileCanaryTool(enabled,actor,origin,old.job_id)).status,'unknown');
  await assert.rejects(fileCanaryTool(enabled,actor,origin,undefined,old.job_id));
  db.prepare('UPDATE outbound_read_bindings SET active=0 WHERE id=?').run(binding);
  db.prepare('INSERT INTO outbound_read_bindings VALUES (?,?,?,?,?,?,1)').run('d'.repeat(32),tenant,site,subject,origin,sitePublic);
  await assert.rejects(fileCanaryTool(enabled,actor,origin,undefined,old.job_id));
  assert.equal(db.prepare('SELECT count(*) n FROM outbound_file_canary_successors').get().n,0);
});
test('successor remains unknown on lost result and cannot be leased or replaced twice',async t=>{
  const {env,db,message,send,now}=await fixture(t);
  applySuccessor(db);
  const enabled={...env,OUTBOUND_FILE_CANARY_SUCCESSOR_ENABLED:'1'};
  const old=await fileCanaryTool(enabled,actor,origin);
  db.prepare('UPDATE outbound_file_canary_jobs SET created_at=?,expires_at=? WHERE id=?').run(now()-1802,now()-2,old.job_id);
  const q=await fileCanaryTool(enabled,actor,origin,undefined,old.job_id);
  const approved=now(),packet=await message('poll',{job:q.job_id,approved_at:approved,consent_exp:approved+1800},successorDomain);
  assert.equal((await send('v2/poll',packet,enabled)).status,200);
  db.prepare('UPDATE outbound_file_canary_successors SET deadline=?').run(now()-1);
  assert.equal((await fileCanaryTool(enabled,actor,origin,q.job_id)).status,'unknown');
  assert.equal((await send('v2/poll',packet,enabled)).status,204);
  await assert.rejects(fileCanaryTool(enabled,actor,origin,undefined,old.job_id));
  await assert.rejects(fileCanaryTool(enabled,actor,origin,undefined,q.job_id));
  assert.equal((await send('v2/result',await message('result',{job:q.job_id,result:{status:'unknown',step:'verify'}},successorDomain),enabled)).status,204);
  assert.equal((await fileCanaryTool(enabled,actor,origin,q.job_id)).status,'unknown');
});

test('completed canary is never eligible for a successor',async t=>{
  const {env,db,message,send}=await fixture(t);
  applySuccessor(db);
  const enabled={...env,OUTBOUND_FILE_CANARY_SUCCESSOR_ENABLED:'1'};
  const old=await fileCanaryTool(env,actor,origin);
  assert.equal((await send('poll',await message('poll'),enabled)).status,200);
  assert.equal((await send('result',await message('result',{job:old.job_id,result:proof}),enabled)).status,204);
  const history=db.prepare('SELECT * FROM outbound_file_canary_jobs WHERE id=?').get(old.job_id);
  await assert.rejects(fileCanaryTool(enabled,actor,origin,undefined,old.job_id));
  assert.deepEqual(db.prepare('SELECT * FROM outbound_file_canary_jobs WHERE id=?').get(old.job_id),history);
  assert.equal(db.prepare('SELECT count(*) n FROM outbound_file_canary_successors').get().n,0);
});
