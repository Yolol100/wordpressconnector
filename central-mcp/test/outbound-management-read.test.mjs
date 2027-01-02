import {previewManagementOwnerGrant,confirmManagementOwnerGrant} from '../src/outbound-management-owner-grant.mjs';
import test from 'node:test';
import assert from 'node:assert/strict';
import {DatabaseSync} from 'node:sqlite';
import {readFileSync} from 'node:fs';
import {STAGING} from '../staging-config.mjs';
import {OUTBOUND_AUDIENCE} from '../src/outbound-read-protocol.mjs';
import {MANAGEMENT_READ_SCOPE,managementReadReady,managementReadTool,managementReadScopeChallenge,handleManagementReadHttp,validManagementReadResult} from '../src/outbound-management-read.mjs';
import {MANAGEMENT_WRITE_SCOPE,MANAGEMENT_WRITE_ACTION,managementWriteReady,managementWriteTool,managementWriteScopeChallenge} from '../src/outbound-management-write.mjs';
import {managementExecutionTool,managementRollbackTool} from '../src/outbound-management-execution.mjs';
import {managementScopesForOperations} from '../src/management-execution-policy.mjs';
import {directTitleOAuthPolicy} from '../auth/src/direct-title-oauth-policy.mjs';

const domain='webactueel/wordpress-outbound-management-read/v1';
const origin='https://inventory-fixture.example.org',siteId='site-fixture',binding='a'.repeat(32),subject='123456789';
const baseActor={verified:true,tenantId:STAGING.tenant,subject,scopes:['sites:read']};
const actor={...baseActor,scopes:['sites:read',MANAGEMENT_READ_SCOPE]};
const epoch='b'.repeat(64),epoch2='c'.repeat(64);
const stamp=()=>Math.floor(Date.now()/1000);

test('catalog projection keeps stored-source settings.restore registered but never generic-transport approved',()=>{
 const row={name:'settings.restore',mutation:true,privileged:true,sensitive:true,system_update:false,capability:'manage_options',transport_supported:false,approved:false};
 assert.equal(validManagementReadResult('connector.actions',{items:[row]}),true);
 assert.equal(validManagementReadResult('connector.actions',{items:[{...row,transport_supported:true}]}),false);
 assert.equal(validManagementReadResult('connector.actions',{items:[{...row,approved:true}]}),false);
});

test('existing signed connection: separate inventory grant, native action selection, encrypted one-use receipt, isolation and retirement',async t=>{
 const db=new DatabaseSync(':memory:');t.after(()=>db.close());
 for(const f of ['schema.sql','schema-outbound-read.sql','schema-outbound-read-pins.sql','schema-outbound-management-read.sql','schema-outbound-management-write.sql','schema-outbound-management-execution.sql'])
  db.exec(readFileSync(new URL('../'+f,import.meta.url),'utf8'));
 const run=(sql,...args)=>db.prepare(sql).run(...args),get=(sql,...args)=>db.prepare(sql).get(...args);
 const registry={
  prepare(sql){return {bind(...args){return {
   async first(){return db.prepare(sql).get(...args)??null;},
   async all(){return {success:true,results:db.prepare(sql).all(...args)};}
  };}};},
  async batch(stmts){db.exec('BEGIN IMMEDIATE');try{const out=[];for(const s of stmts)out.push(await s.all());db.exec('COMMIT');return out;}catch(e){db.exec('ROLLBACK');throw e;}}
 };
 const siteKeys=await crypto.subtle.generateKey('Ed25519',true,['sign','verify']);
 const sitePublic=(await crypto.subtle.exportKey('jwk',siteKeys.publicKey)).x;
 const signer=await crypto.subtle.generateKey('Ed25519',true,['sign','verify']);
 const {kty,crv,x,d}=await crypto.subtle.exportKey('jwk',signer.privateKey);
 const cipher=Buffer.from(crypto.getRandomValues(new Uint8Array(32))).toString('base64url');
 const env={DEPLOYMENT_MODE:'staging',MCP_SERVER_URL:STAGING.resource,AUTH_SERVER_URL:STAGING.issuer,
  REGISTRY:registry,OUTBOUND_READ_ENABLED:'1',OUTBOUND_FIRST_SERVER_PUBLIC_KEY:x,
  OUTBOUND_MANAGEMENT_READ_ENABLED:'1',OUTBOUND_READ_LIMIT:{limit:async()=>({success:true})},
  OUTBOUND_READ_JOB_SIGNER:{get:async()=>JSON.stringify({kty,crv,x,d})},OUTBOUND_READ_RESULT_KEY:{get:async()=>cipher}};
 run("INSERT INTO central_sites(id,tenant_id,canonical_origin,status,origin_verified) VALUES(?,?,?,'active',1)",siteId,STAGING.tenant,origin);
 run("INSERT INTO central_site_grants(site_id,tenant_id,subject,read_granted) VALUES(?,?,?,1)",siteId,STAGING.tenant,subject);
 run("INSERT INTO central_identity_links(provider,provider_subject,tenant_id,subject,status,approved_at) VALUES('github',?,?,?,'active',CURRENT_TIMESTAMP)",subject,STAGING.tenant,subject);
 run("INSERT INTO outbound_site_pins(id,tenant_id,origin,public_key,active) VALUES(?,?,?,?,1)",'f'.repeat(32),STAGING.tenant,origin,sitePublic);
 run('INSERT INTO outbound_read_bindings VALUES(?,?,?,?,?,?,1)',binding,STAGING.tenant,siteId,subject,origin,sitePublic);
 let clock=stamp(),next=0;
 t.mock.method(Date,'now',()=>clock*1000);
 const signed=async(kind,fields,override={})=>{
  const body=JSON.stringify({aud:OUTBOUND_AUDIENCE,site:origin,grant:binding,nonce:(++next).toString(16).padStart(32,'0'),ts:++clock,...fields,...override});
  const sig=Buffer.from(await crypto.subtle.sign('Ed25519',siteKeys.privateKey,new TextEncoder().encode(domain+'\n'+kind+'\n'+body))).toString('base64url');
  return {body,sig,kind};
 };
 const send=packet=>handleManagementReadHttp(new Request(OUTBOUND_AUDIENCE+'/wordpress/outbound/management-read/'+packet.kind,{method:'POST',headers:{'content-type':'application/json','x-wp-read-binding':binding,'x-wp-read-signature':packet.sig},body:packet.body}),env);
 const exp=stamp()+3600;
 const poll=(e=epoch,actions=['connector.actions','plugin.list','theme.list'])=>signed('poll',{epoch:e,consent_exp:exp,actions});
 const queue=(a,j)=>managementReadTool(env,actor,origin,a,j);
 const data={items:[{name:'connector.actions',mutation:false,privileged:false,sensitive:false,system_update:false,capability:null,transport_supported:true,approved:true},{name:'post.update',mutation:true,privileged:false,sensitive:false,system_update:false,capability:'edit_posts',transport_supported:false,approved:false}]};
 assert.equal(managementReadReady({...env,OUTBOUND_MANAGEMENT_READ_ENABLED:'0'}),false);
 assert.equal(managementReadReady({...env,DEPLOYMENT_MODE:'production'}),false);
 await assert.rejects(queue('connector.actions')); // Identity grant alone is not consent.
 await assert.rejects(managementReadScopeChallenge(env,baseActor,origin,'connector.actions'));
 const initial=await poll();
 assert.equal((await send({...initial,sig:'x'.repeat(86)})).status,403);
 assert.equal((await send(initial)).status,204);
 assert.equal((await send(await signed('announce',{epoch,consent_exp:exp,actions:['connector.actions','post.update'],has_write_actions:true}))).status,204);
 assert.equal(get('SELECT write_granted AS n FROM central_site_grants WHERE site_id=?',siteId).n,0); // An authenticated inventory announcement is not central write consent.
 assert.equal((await send(await signed('announce',{epoch,consent_exp:exp,actions:['connector.actions'],has_write_actions:false}))).status,204);
 assert.equal(get('SELECT write_granted AS n FROM central_site_grants WHERE site_id=?',siteId).n,0);
 assert.equal((await send(await signed('announce',{epoch,consent_exp:exp,actions:['connector.actions'],has_write_actions:'true'}))).status,403);
 await assert.rejects(managementReadTool(env,baseActor,origin,'connector.actions'));
 assert.match((await managementReadScopeChallenge(env,baseActor,origin,'connector.actions'))._meta['mcp/www_authenticate'][0],/sites:management-read/);
 await assert.rejects(managementReadTool(env,{...actor,subject:'987654321'},origin,'connector.actions'));
 await assert.rejects(managementReadTool(env,actor,'https://other.example.org','connector.actions'));
 await assert.rejects(queue('filesystem.write_text'));
 const first=await queue('connector.actions');
 assert.equal(first.executed,false);
 await assert.rejects(queue('plugin.list'));
 assert.equal((await send(initial)).status,403);
 const resp=await send(await poll());
 assert.equal(resp.status,200);
 const body=await resp.text(),j=JSON.parse(body);
 assert.equal(j.job,first.job_id);assert.equal(j.action,'connector.actions');assert.equal(j.epoch,epoch);
 assert.ok(await crypto.subtle.verify('Ed25519',signer.publicKey,Buffer.from(resp.headers.get('x-wp-read-signature'),'base64url'),new TextEncoder().encode(domain+'\njob\n'+body)));
 const result={epoch,job:j.job,lease:j.lease,action:j.action,data};
 assert.equal((await send(await signed('result',{...result,lease:'0'.repeat(32)}))).status,403);
 assert.equal((await send(await signed('result',{...result,data:{items:[{...data.items[0],secret:'must not leave site'}]}}))).status,403);
 const receipt=await signed('result',result);
 assert.equal((await send(receipt)).status,204);
 assert.equal((await send(receipt)).status,403);
 assert.ok(!get('SELECT ciphertext FROM outbound_management_read_jobs WHERE id=?',j.job).ciphertext.includes('post.update'));
 assert.deepEqual((await queue('connector.actions',j.job)).result,data);
 assert.equal((await queue('connector.actions',j.job)).executed,false);

 const second=await queue('plugin.list');
 assert.equal((await send(await poll(epoch,['connector.actions','theme.list']))).status,204);
 assert.equal(get('SELECT count(*) AS n FROM outbound_management_read_jobs WHERE id=?',second.job_id).n,0);
 await assert.rejects(queue('plugin.list'));
 const third=await queue('theme.list');
 const r=await send(await poll(epoch,['connector.actions','theme.list']));
 assert.equal(r.status,200);const k=await r.json();
 assert.equal(k.job,third.job_id);
 const themes={items:[{id:'fixture-theme',name:'Fixture theme',version:'1.0',active:true,update_available:null,available_version:null}]};
 assert.equal((await send(await signed('result',{epoch,job:k.job,lease:k.lease,action:k.action,data:themes}))).status,204);
 const revoked=await signed('revoke',{epoch});
 assert.equal((await send(revoked)).status,204);
 await assert.rejects(queue('theme.list',k.job));
 assert.equal(get('SELECT count(*) AS n FROM outbound_management_read_jobs').n,0);
 assert.equal((await send(await poll(epoch))).status,403);
 // Old identity read grant remains current.
 assert.equal(get('SELECT count(*) AS n FROM outbound_current_bindings WHERE id=?',binding).n,1);
 assert.equal((await send(await poll(epoch2))).status,204);
 // Each extended read uses the same queue and separate exact local approval.
 const extra=[
  ['connector.discover',{items:['gutenberg','elementor','elementor_pro','acf','woocommerce'].map(name=>({name,available:true,version:null}))}],
  ['filesystem.inspect',{items:[{write_gate:true,text_max_bytes:131072,edit_themes:false,edit_plugins:false,file_mod_allowed:false,disallow_file_edit:true}]}],
  ['post.list',{items:[{id:11,type:'page',title:'Public page',slug:'public-page'}]}],
  ['acf.field_groups',{items:[{key:'group_fixture',title:'Example fields',field_count:1}]}],
  ['woocommerce.product.list',{items:[{id:13,type:'simple',title:'Public product',slug:'public-product'}]}]
 ];
 for(const [action] of extra)await assert.rejects(queue(action));
 const extendedActions=['connector.actions','plugin.list','theme.list',...extra.map(([action])=>action)];
 assert.equal((await send(await poll(epoch2,extendedActions))).status,204);
 for(const [action,data] of extra){
  const job=await queue(action);
  const response=await send(await poll(epoch2,extendedActions));
  assert.equal(response.status,200);
  const j=await response.json();
  assert.equal(j.job,job.job_id);
  assert.equal(j.action,action);
  assert.equal(Object.hasOwn(j,'payload'),false);
  const receipt={epoch:epoch2,job:j.job,lease:j.lease,action,data};
  assert.equal((await send(await signed('result',{...receipt,data:{items:[{...data.items[0],unexpected:'not approved'}]}}))).status,403);
  assert.equal((await send(await signed('result',receipt))).status,204);
  assert.deepEqual((await queue(action,j.job)).result,data);
  assert.equal((await queue(action,j.job)).executed,false);
 }
 await assert.rejects(queue('acf.update'));
 await assert.rejects(queue('elementor.patch_element'));
 await assert.rejects(queue('woocommerce.product.update'));
 // Same signed connection, separate local action and central write consent.
 const writer={...baseActor,scopes:['sites:read',MANAGEMENT_WRITE_SCOPE]};
 const update={site_url:origin,request_id:'fixture-write-0001',fields:{blogname:'Fixture updated title',blogdescription:'Fixture tagline'},expected_fingerprint:'d'.repeat(64),confirm:true};
 const write=input=>managementWriteTool(env,writer,input);
 const inspect=request_id=>write({site_url:origin,request_id});
 const writeActions=['connector.actions','plugin.list','theme.list',MANAGEMENT_WRITE_ACTION];
 assert.equal(managementWriteReady(env),false);
 await assert.rejects(write(update));
 env.OUTBOUND_MANAGEMENT_WRITE_ENABLED='1';
 assert.equal(managementWriteReady(env),true);
 assert.equal((await send(await poll(epoch2,writeActions))).status,204);
 assert.equal(get('SELECT write_granted AS n FROM central_site_grants WHERE site_id=?',siteId).n,0);
 await assert.rejects(write(update)); // Local consent alone is not central write permission.
 run('UPDATE central_site_grants SET write_granted=1 WHERE site_id=?',siteId); // Independent central approval fixture.
 await assert.rejects(managementWriteTool(env,actor,update)); // Read scope is not write scope.
 assert.match((await managementWriteScopeChallenge(env,actor,origin))._meta['mcp/www_authenticate'][0],/sites:management-write/);
 await assert.rejects(write({...update,fields:{siteurl:'https://different.example.org'}}));
 await assert.rejects(write({...update,confirm:false}));
 await assert.rejects(write({...update,expected_fingerprint:'bad'}));
 const w=await write(update);
 assert.equal(w.executed,false);
 assert.equal((await inspect(update.request_id)).status,'queued');
 await assert.rejects(write(update));
 await assert.rejects(write({...update,request_id:'fixture-write-0002'}));
 assert.ok(!get('SELECT ciphertext FROM outbound_management_write_jobs WHERE id=?',w.job_id).ciphertext.includes(update.fields.blogname));
 const dispatch=await send(await poll(epoch2,writeActions));
 assert.equal(dispatch.status,200);
 const wbody=await dispatch.text(),wj=JSON.parse(wbody);
 assert.ok(await crypto.subtle.verify('Ed25519',signer.publicKey,Buffer.from(dispatch.headers.get('x-wp-read-signature'),'base64url'),new TextEncoder().encode(domain+'\njob\n'+wbody)));
 assert.equal(wj.job,w.job_id);assert.equal(wj.action,MANAGEMENT_WRITE_ACTION);
 assert.deepEqual(wj.payload,{fields:update.fields,expected_fingerprint:update.expected_fingerprint});
 assert.equal((await send(await poll(epoch2,writeActions))).status,204); // Never re-lease a dispatched mutation.
 assert.equal((await inspect(update.request_id)).executed,null);
 const wdata={status:'verified',before_fingerprint:update.expected_fingerprint,after_fingerprint:'e'.repeat(64),recovery_id:'management-write-'+wj.job,fields:update.fields};
 const wreceipt={epoch:epoch2,job:wj.job,lease:wj.lease,action:wj.action,data:wdata};
 assert.equal((await send(await signed('result',{...wreceipt,data:{...wdata,fields:{...update.fields,blogname:'Wrong title'}}}))).status,403);
 const completed=await signed('result',wreceipt);
 assert.equal((await send(completed)).status,204);
 assert.equal((await send(completed)).status,403);
 assert.equal((await inspect(update.request_id)).status,'verified');
 const terminal=get('SELECT ciphertext,receipt FROM outbound_management_write_jobs WHERE id=?',w.job_id);
 assert.equal(terminal.ciphertext,null);assert.ok(!terminal.receipt.includes(update.fields.blogname));
 assert.equal((await inspect(update.request_id)).receipt.readback_verified,true);
 const uncertain=await write({...update,request_id:'fixture-write-0002'});
 assert.equal((await send(await poll(epoch2,writeActions))).status,200);
 run('UPDATE central_site_grants SET write_granted=0 WHERE site_id=?',siteId);
 assert.equal(get('SELECT state FROM outbound_management_write_jobs WHERE id=?',uncertain.job_id).state,'unknown');
 await assert.rejects(inspect('fixture-write-0002'));
 run('UPDATE central_site_grants SET write_granted=1 WHERE site_id=?',siteId);
 assert.equal((await inspect('fixture-write-0002')).status,'unknown');
 await assert.rejects(write({...update,request_id:'fixture-write-0003'}));
 const fresh=await queue('plugin.list');
 assert.equal(fresh.executed,false);
 run('UPDATE central_site_grants SET read_granted=0 WHERE site_id=?',siteId);
 assert.equal(get('SELECT count(*) AS n FROM outbound_management_read_jobs').n,0);
 await assert.rejects(queue('plugin.list',fresh.job_id));
});

test('optional inventory OAuth scope is default-off, exact existing app client only',()=>{
 const base={options:{scopesSupported:['sites:read']},accept:r=>r.scope.every(s=>s==='sites:read')};
 const env={DEPLOYMENT_MODE:'staging',ISSUER:STAGING.issuer,MCP_SERVER_URL:STAGING.resource,TENANT_ID:STAGING.tenant};
 const request={resource:STAGING.resource,scope:['sites:read',MANAGEMENT_READ_SCOPE],clientId:'approved-fixture-client'};
 assert.equal(directTitleOAuthPolicy(env,base).accept(request),false);
 const p=directTitleOAuthPolicy({...env,OUTBOUND_MANAGEMENT_READ_ENABLED:'1',OUTBOUND_MANAGEMENT_READ_CLIENT_ID:request.clientId},base);
 assert.equal(p.accept(request),true);assert.ok(p.options.scopesSupported.includes(MANAGEMENT_READ_SCOPE));
 assert.equal(p.accept({...request,clientId:'another-fixture-client'}),false);
 assert.equal(p.accept({...request,scope:[MANAGEMENT_READ_SCOPE]}),false);
 assert.equal(p.exchange({clientId:request.clientId,subjectClientId:request.clientId,grantType:'refresh_token',scope:['sites:read'],requestedScope:request.scope,resource:STAGING.resource}),false);
 const writeRequest={...request,scope:['sites:read',MANAGEMENT_WRITE_SCOPE]};
 assert.equal(p.accept(writeRequest),false);
 const both=directTitleOAuthPolicy({...env,OUTBOUND_MANAGEMENT_READ_ENABLED:'1',OUTBOUND_MANAGEMENT_READ_CLIENT_ID:request.clientId,OUTBOUND_MANAGEMENT_WRITE_ENABLED:'1',OUTBOUND_MANAGEMENT_WRITE_CLIENT_ID:request.clientId},base);
 assert.equal(both.accept(writeRequest),true);
 assert.equal(both.accept({...writeRequest,clientId:'another-fixture-client'}),false);
 assert.throws(()=>directTitleOAuthPolicy({...env,OUTBOUND_MANAGEMENT_WRITE_ENABLED:'1',OUTBOUND_MANAGEMENT_WRITE_CLIENT_ID:request.clientId},base));
});

for(const profile of ['staging','production opt-in','existing secondary'])test('signed generic execution binds confirmation, real preview receipt, kill switch and unknown-write guard ('+profile+')',async t=>{
 const production=profile==='production opt-in',legacy=profile==='existing secondary';
 const siteId=legacy?'site-'+ '9'.repeat(32):'site-fixture';
 const origin=production?'https://owner-production.example.org':legacy?'https://andrewbaeten.nl':'https://test.vroomrijscholen.nl';
 const db=new DatabaseSync(':memory:');t.after(()=>db.close());
 for(const f of ['schema.sql','schema-outbound-read.sql','schema-outbound-read-pins.sql','schema-outbound-management-read.sql','schema-outbound-management-write.sql','schema-outbound-management-execution.sql'])
  db.exec(readFileSync(new URL('../'+f,import.meta.url),'utf8'));
 if(legacy)db.exec(readFileSync(new URL('../schema-outbound-management-manual-consent.sql',import.meta.url),'utf8'));
 const run=(sql,...args)=>db.prepare(sql).run(...args),get=(sql,...args)=>db.prepare(sql).get(...args);
 const registry={
  prepare(sql){return {bind(...args){return {
   async run(){return db.prepare(sql).run(...args);},
   async first(){return db.prepare(sql).get(...args)??null;},
   async all(){return {success:true,results:db.prepare(sql).all(...args)};}
  };}};},
  async batch(stmts){db.exec('BEGIN IMMEDIATE');try{const out=[];for(const s of stmts)out.push(await s.all());db.exec('COMMIT');return out;}catch(e){db.exec('ROLLBACK');throw e;}}
 };
 const siteKeys=await crypto.subtle.generateKey('Ed25519',true,['sign','verify']);
 const sitePublic=(await crypto.subtle.exportKey('jwk',siteKeys.publicKey)).x;
 const signer=await crypto.subtle.generateKey('Ed25519',true,['sign','verify']);
 const {kty,crv,x,d}=await crypto.subtle.exportKey('jwk',signer.privateKey);
 const cipher=Buffer.from(crypto.getRandomValues(new Uint8Array(32))).toString('base64url');
 const env={DEPLOYMENT_MODE:'staging',MCP_SERVER_URL:STAGING.resource,AUTH_SERVER_URL:STAGING.issuer,
  REGISTRY:registry,OUTBOUND_READ_ENABLED:'1',OUTBOUND_FIRST_SERVER_PUBLIC_KEY:x,
  OUTBOUND_MANAGEMENT_READ_ENABLED:'1',OUTBOUND_MANAGEMENT_EXECUTION_ENABLED:'1',
  ...(production?{OUTBOUND_MANAGEMENT_PRODUCTION_ORIGIN:origin}:{OUTBOUND_WAKE_ENABLED:'1'}),
  ...(legacy?{OUTBOUND_MANAGEMENT_ADDITIONAL_ORIGINS:origin,OUTBOUND_FIRST_TENANT:STAGING.tenant,OUTBOUND_FIRST_OWNER:subject}:{}),
  OUTBOUND_MANAGEMENT_EXECUTION_ORIGIN:legacy?'https://test.vroomrijscholen.nl':origin,OUTBOUND_MANAGEMENT_EXECUTION_WRITE_ENABLED:'1',OUTBOUND_MANAGEMENT_WRITE_ENABLED:'1',OUTBOUND_READ_LIMIT:{limit:async()=>({success:true})},
  OUTBOUND_READ_JOB_SIGNER:{get:async()=>JSON.stringify({kty,crv,x,d})},OUTBOUND_READ_RESULT_KEY:{get:async()=>cipher}};
 run("INSERT INTO central_sites(id,tenant_id,canonical_origin,status,origin_verified) VALUES(?,?,?,'active',1)",siteId,STAGING.tenant,origin);
 run("INSERT INTO central_site_grants(site_id,tenant_id,subject,read_granted) VALUES(?,?,?,1)",siteId,STAGING.tenant,subject);
 run('UPDATE central_site_grants SET write_granted=1 WHERE site_id=?',siteId);
 run("INSERT INTO central_identity_links(provider,provider_subject,tenant_id,subject,status,approved_at) VALUES('github',?,?,?,'active',CURRENT_TIMESTAMP)",subject,STAGING.tenant,subject);
 run("INSERT INTO outbound_site_pins(id,tenant_id,origin,public_key,active) VALUES(?,?,?,?,1)",'f'.repeat(32),STAGING.tenant,origin,sitePublic);
 run('INSERT INTO outbound_read_bindings VALUES(?,?,?,?,?,?,1)',binding,STAGING.tenant,siteId,subject,origin,sitePublic);
 let clock=stamp(),next=0;
 t.mock.method(Date,'now',()=>clock*1000);
 const signed=async(kind,fields,override={})=>{
  const body=JSON.stringify({aud:OUTBOUND_AUDIENCE,site:origin,grant:binding,nonce:(++next).toString(16).padStart(32,'0'),ts:++clock,...fields,...override});
  const sig=Buffer.from(await crypto.subtle.sign('Ed25519',siteKeys.privateKey,new TextEncoder().encode(domain+'\n'+kind+'\n'+body))).toString('base64url');
  return {body,sig,kind};
 };
 const send=packet=>handleManagementReadHttp(new Request(OUTBOUND_AUDIENCE+'/wordpress/outbound/management-read/'+packet.kind,{method:'POST',headers:{'content-type':'application/json','x-wp-read-binding':binding,'x-wp-read-signature':packet.sig},body:packet.body}),env);
 const exp=stamp()+3600;
 const poll=(e=epoch,actions=['connector.actions','plugin.list','theme.list'])=>signed('poll',{epoch:e,consent_exp:exp,actions});
 const actions=['connector.actions','connector.batch','post.update','user.list','role.list','site.identity.update','yoast.snippet.update','core.update','plugin.update','theme.update','recovery.issue','recovery.verify','recovery.restore','settings.update','shop.coupon'];
 const pollNow=()=>sendPromise(poll(epoch,actions));
 const sendPromise=async packet=>send(await packet);
 assert.equal((await pollNow()).status,204);
 assert.equal(get('SELECT write_granted AS n FROM central_site_grants WHERE site_id=?',siteId).n,0); // Fresh epoch does not inherit write.
 if(!legacy)run('UPDATE central_site_grants SET write_granted=1 WHERE site_id=?',siteId); // Separately approved fixture.
 const ops=[{action:'post.update',payload:{id:42,content:'x'.repeat(3000)}}];
 const sensitive=[{action:'user.list',payload:{}}];
 const scoped=(domain,operations,mode)=>({...baseActor,scopes:['sites:read',...managementScopesForOperations(domain,operations,mode)]});
 const call=(domain,operations,mode,input,principal=scoped(domain,operations,mode))=>managementExecutionTool(env,principal,domain,{site_url:origin,...input},mode);
 const row=job=>get('SELECT * FROM outbound_management_execution_jobs WHERE id=?',job);
 const sensitiveInput={request_id:'fixture-sensitive-001',operations:sensitive};
 await assert.rejects(call('users',sensitive,'preview',sensitiveInput));
 assert.equal(get('SELECT count(*) AS n FROM outbound_management_execution_jobs').n,0);
 const sp=await call('users',sensitive,'preview',{...sensitiveInput,confirm:true});
 // A token with the same domain scope but without the original sensitive scope
 // may not discover the ID or state of the outstanding sensitive preview.
 const ordinaryUsers=[{action:'role.list',payload:{}}];
 await assert.rejects(call('users',ordinaryUsers,'preview',{request_id:'fixture-no-sensitive-002',operations:ordinaryUsers}));
 const queuedScope=await call('users',sensitive,'preview',{request_id:sensitiveInput.request_id,job_id:sp.job_id},baseActor);
 assert.equal(queuedScope.isError,true);
 await assert.rejects(call('users',sensitive,'preview',{request_id:'different-request-001',job_id:sp.job_id}));
 const signedSensitive=await pollNow();
 assert.equal(signedSensitive.status,200);
 const sj=await signedSensitive.json();
 assert.equal(sj.job,sp.job_id);assert.equal(sj.confirm,true);
 const receipt=(j,data)=>sendPromise(signed('result',{epoch,job:j.job,lease:j.lease,action:j.action,data}));
 const native=(j,operations,extra={})=>({request_id:'management-exec-'+j.job,action:'connector.batch',dry_run:j.mode==='preview',ok:true,data:{operations,...extra}});
 assert.equal((await receipt(sj,native(sj,[{action:'user.list',mutation:false,expected_fingerprint:null,recovery_supported:false,readback_verified:false,result:{items:[]}}]))).status,204);
 assert.equal(row(sp.job_id).receipt,null);
 assert.ok(row(sp.job_id).expires_at<=clock+300);
 const sResult=await call('users',sensitive,'preview',{request_id:sensitiveInput.request_id,job_id:sp.job_id},baseActor);
 assert.equal(sResult.isError,true);
 const read=(id,operations=ops)=>call('content',operations,'preview',{request_id:id,operations});
 const stale=await read('fixture-expired-001');
 run('UPDATE outbound_management_execution_jobs SET expires_at=? WHERE id=?',stamp()-1,stale.job_id);
 const preview=await read('fixture-preview-001');
 assert.equal(row(stale.job_id).state,'cancelled');
 const pending=await read('fixture-preview-pending-002');
 assert.deepEqual(pending,{site_id:siteId,domain:'content',request_id:'fixture-preview-pending-002',status:'preview_already_pending',executed:false,existing_request_id:'fixture-preview-001',existing_job_id:preview.job_id,existing_status:'queued'});
 assert.equal(get("SELECT count(*) AS n FROM outbound_management_execution_jobs WHERE request_id='fixture-preview-pending-002'").n,0);
 // A different domain cannot use a duplicate enqueue to discover the active request.
 await assert.rejects(call('settings',[{action:'site.identity.update',payload:{fields:{blogdescription:'test'}}}],'preview',{request_id:'fixture-preview-other-003',operations:[{action:'site.identity.update',payload:{fields:{blogdescription:'test'}}}]}));
 // An exact wake must not claim a different queued inventory or preview.
 const wakePoll=job=>sendPromise(signed('poll',{epoch,consent_exp:exp,actions,wake_job:job}));
 let waitingInventory=null;
 if(production||legacy){
  assert.equal((await wakePoll(preview.job_id)).status,403);
 }else{
  waitingInventory=await managementReadTool(env,scoped('content',ops,'preview'),origin,'connector.actions');
  assert.equal((await wakePoll('0'.repeat(32))).status,204);
  assert.equal(row(preview.job_id).state,'queued');
  assert.equal(get('SELECT state FROM outbound_management_read_jobs WHERE id=?',waitingInventory.job_id).state,'queued');
 }
 const signedPreview=await (production||legacy?pollNow():wakePoll(preview.job_id));
 assert.equal(signedPreview.status,200);
 const previewBody=await signedPreview.text(),pj=JSON.parse(previewBody);
 if(waitingInventory)assert.equal(get('SELECT state FROM outbound_management_read_jobs WHERE id=?',waitingInventory.job_id).state,'queued');
 assert.ok(Buffer.byteLength(previewBody)>2048);
 assert.ok(await crypto.subtle.verify('Ed25519',signer.publicKey,Buffer.from(signedPreview.headers.get('x-wp-read-signature'),'base64url'),new TextEncoder().encode(domain+'\njob\n'+previewBody)));
 assert.equal(pj.job,preview.job_id);assert.equal(pj.confirm,false);
 const fingerprint='d'.repeat(64);
 const previewItem={action:'post.update',mutation:true,expected_fingerprint:fingerprint,recovery_supported:true,readback_verified:false,result:{}};
 assert.equal((await receipt(pj,native(pj,[previewItem]))).status,204);
 assert.equal(row(preview.job_id).state,'ready');assert.equal(row(preview.job_id).receipt,null);
 if(waitingInventory){
  const inventoryLease=await wakePoll(waitingInventory.job_id);
  assert.equal(inventoryLease.status,200);
  const inventoryJob=await inventoryLease.json();
  assert.equal(inventoryJob.job,waitingInventory.job_id);
  assert.equal((await receipt(inventoryJob,{items:[]})).status,204);
  const inventoryResult=await managementReadTool(env,scoped('content',ops,'preview'),origin,'connector.actions',waitingInventory.job_id);
  assert.equal(inventoryResult.status,'complete');
 }
 assert.ok(row(preview.job_id).expires_at>clock+300);
 assert.ok(row(preview.job_id).expires_at<=clock+900);
 clock+=301; // Approval remains possible after the former five-minute result window.
 const collected=await call('content',ops,'preview',{request_id:'fixture-preview-001',job_id:preview.job_id});
 assert.equal(collected.status,'preview_ready');
 assert.equal(row(sp.job_id).state,'cancelled');
 assert.equal(row(sp.job_id).result_ciphertext,null);
 const applyInput={request_id:'fixture-preview-001',preview_id:preview.job_id,confirm:true};
 if(legacy){
  // The additional site's raw write bit must never suffice without the exact signed epoch.
  run('UPDATE central_site_grants SET manual_write_binding_epoch=NULL WHERE site_id=?',siteId);
  await assert.rejects(call('content',ops,'apply',applyInput));
  run('UPDATE central_site_grants SET manual_write_binding_epoch=? WHERE site_id=?',binding+':'+epoch2,siteId);
  await assert.rejects(call('content',ops,'apply',applyInput));
  // A signed local announcement cannot manufacture a manual central epoch pin.
  assert.equal((await sendPromise(signed('announce',{epoch,consent_exp:exp,actions}))).status,204);
  assert.equal(get('SELECT manual_write_binding_epoch AS pin FROM central_site_grants WHERE site_id=?',siteId).pin,binding+':'+epoch2);
  await assert.rejects(call('content',ops,'apply',applyInput));
  const snapshot=await previewManagementOwnerGrant(env,baseActor,origin);
  assert.equal(snapshot.write_granted,false);
  assert.equal((await confirmManagementOwnerGrant(env,baseActor,origin,snapshot)).write_granted,true);
  assert.equal(get('SELECT manual_write_binding_epoch AS pin FROM central_site_grants WHERE site_id=?',siteId).pin,binding+':'+epoch);
 }
 if(production){
  delete env.OUTBOUND_MANAGEMENT_PRODUCTION_ORIGIN;
  await assert.rejects(call('content',ops,'apply',applyInput));
  env.OUTBOUND_MANAGEMENT_PRODUCTION_ORIGIN=origin;
  run('UPDATE central_site_grants SET write_granted=0 WHERE site_id=?',siteId);
  await assert.rejects(call('content',ops,'apply',applyInput));
  run('UPDATE central_site_grants SET write_granted=1 WHERE site_id=?',siteId);
  await assert.rejects(managementExecutionTool(env,scoped('content',ops,'preview'),'content',{site_url:'https://other.example.org',request_id:'wrong-origin-001',operations:ops},'preview'));
 }
 // Legacy queue and general queue share the same atomic origin write gate.
 const legacyId='9'.repeat(32);
 run("INSERT INTO outbound_management_write_jobs(id,binding_id,epoch,origin,tenant_id,subject,site_id,request_id,expires_at,state) VALUES(?,?,?,?,?,?,?,?,?,'unknown')",legacyId,binding,epoch,origin,STAGING.tenant,subject,siteId,'legacy-unresolved-fixture',stamp()+3600);
 await assert.rejects(call('content',ops,'apply',applyInput));
 // Reconcile only the isolated fixture; live unknown writes are never cleared automatically.
 run("UPDATE outbound_management_write_jobs SET state='verified' WHERE id=?",legacyId);
 const apply=await call('content',ops,'apply',applyInput);
 run("INSERT INTO outbound_management_write_jobs(id,binding_id,epoch,origin,tenant_id,subject,site_id,request_id,expires_at,state,ciphertext) VALUES(?,?,?,?,?,?,?,?,?,'queued','fixture-ciphertext')", '8'.repeat(32),binding,epoch,origin,STAGING.tenant,subject,siteId,'legacy-blocked-fixture',stamp()+3600);
 assert.equal(get("SELECT count(*) AS n FROM outbound_management_write_jobs WHERE request_id='legacy-blocked-fixture'").n,0);

 const pendingApplyScope=await call('content',ops,'apply',{request_id:applyInput.request_id,job_id:apply.job_id},baseActor);
 assert.equal(pendingApplyScope.isError,true);
 env.OUTBOUND_MANAGEMENT_EXECUTION_WRITE_ENABLED='0';
 assert.equal((await pollNow()).status,204);assert.equal(row(apply.job_id).state,'queued');
 env.OUTBOUND_MANAGEMENT_EXECUTION_WRITE_ENABLED='1';
 if(legacy){
  run('UPDATE central_site_grants SET manual_write_binding_epoch=NULL WHERE site_id=?',siteId);
  assert.equal((await sendPromise(signed('announce',{epoch,consent_exp:exp,actions}))).status,204);
  assert.equal(row(apply.job_id).state,'queued');
  assert.equal(get('SELECT manual_write_binding_epoch AS pin FROM central_site_grants WHERE site_id=?',siteId).pin,null);
  run('UPDATE central_site_grants SET manual_write_binding_epoch=? WHERE site_id=?',binding+':'+epoch,siteId); // Restore the fixture's independently approved pin.
 }
 const previewExpiry=row(preview.job_id).expires_at;
 clock+=900; // WordPress's actual scheduled poll interval.
 assert.ok(clock>previewExpiry);
 assert.ok(row(preview.job_id).payload_ciphertext);

 assert.ok(row(apply.job_id).expires_at>clock);
 const dispatch=await pollNow();assert.equal(dispatch.status,200);
 assert.equal(row(preview.job_id).state,'cancelled');
 assert.equal(row(preview.job_id).payload_ciphertext,null);assert.equal(row(preview.job_id).result_ciphertext,null);
 const aj=await dispatch.json();assert.equal(aj.job,apply.job_id);assert.equal(aj.confirm,true);assert.equal(aj.payload.operations[0].expected_fingerprint,fingerprint);
 const applied={...previewItem,readback_verified:true};
 assert.equal((await receipt(aj,native(aj,[applied],{rollback_request_id:'management-exec-'+aj.job}))).status,204);
 assert.equal(row(apply.job_id).state,'complete');
 const noScope=await call('content',ops,'apply',{request_id:applyInput.request_id,job_id:apply.job_id},baseActor);
 assert.equal(noScope.isError,true);
 const appliedResult=await call('content',ops,'apply',{request_id:applyInput.request_id,job_id:apply.job_id});
 assert.equal(appliedResult.receipt.status,'verified');
 // A rollback is a separate, once-only signed control referencing a verified
 // source receipt, never an arbitrary restore payload or a nested control.
 const identity=[{action:'site.identity.update',payload:{fields:{blogname:'Temporary title'}}}];
 const identityId='fixture-identity-001';
 const ip=await call('settings',identity,'preview',{request_id:identityId,operations:identity});
 const ij=await (await pollNow()).json();
 const identityItem={action:'site.identity.update',mutation:true,expected_fingerprint:fingerprint,recovery_supported:true,readback_verified:false,result:{}};
 assert.equal((await receipt(ij,native(ij,[identityItem]))).status,204);
 const ia=await call('settings',identity,'apply',{request_id:identityId,preview_id:ip.job_id,confirm:true});
 const iaj=await (await pollNow()).json();
 assert.equal((await receipt(iaj,native(iaj,[{...identityItem,readback_verified:true}],{rollback_request_id:'management-exec-'+iaj.job}))).status,204);
 const identityActor=scoped('settings',identity,'apply');
 const rollback=(input,principal=identityActor)=>managementRollbackTool(env,principal,{site_url:origin,source_job_id:ia.job_id,...input});
 await assert.rejects(rollback({}));
 await assert.rejects(rollback({confirm:true,payload:{fields:{blogname:'arbitrary'}}}));
 assert.equal((await rollback({confirm:true},baseActor)).isError,true);
 await assert.rejects(rollback({source_job_id:apply.job_id,confirm:true}));
 clock+=301; // Keep source recovery receipt after native result retention expires.
 const reconciled=await call('settings',identity,'apply',{request_id:identityId,job_id:ia.job_id});
 assert.equal(reconciled.status,'complete');
 assert.equal(reconciled.executed,true);
 assert.equal(reconciled.result,null);
 assert.equal(reconciled.receipt.status,'verified');
 assert.equal((await call('settings',identity,'apply',{request_id:identityId,job_id:ia.job_id},baseActor)).isError,true);
 const rb=await rollback({confirm:true});
 assert.equal(row(ia.job_id).result_ciphertext,null);assert.equal(JSON.parse(row(ia.job_id).receipt).status,'verified');
 assert.equal(rb.status,'queued');
 await assert.rejects(rollback({confirm:true}));
 const rbj=await (await pollNow()).json();
 assert.equal(rbj.rollback_of,ia.job_id);
 assert.deepEqual(rbj.payload,{operations:[{action:'site.identity.update',payload:{}}]});
 const restored={request_id:'management-exec-'+rbj.job,action:'connector.rollback',dry_run:false,ok:true,data:{stored_request_id:'management-exec-'+ia.job_id,stored_with:'connector.batch',result:{restored:true}}};
 assert.equal((await receipt(rbj,restored)).status,204);
 const rbResult=await rollback({job_id:rb.job_id});
 assert.equal(rbResult.receipt.rollback_of,ia.job_id);
 assert.equal(rbResult.receipt.status,'verified');
 assert.equal(rbResult.executed,true);
 assert.equal((await rollback({job_id:rb.job_id},baseActor)).isError,true);
 await assert.rejects(rollback({confirm:true}));
 const seoAction='yoast.snippet.update';
 const seo=[{action:seoAction,payload:{id:42,fields:{title:'Temporary SEO title'}}}];
 const seoId='fixture-seo-rollback-001';
 const spv=await call('seo',seo,'preview',{request_id:seoId,operations:seo});
 const sej=await (await pollNow()).json();
 const seoItem={action:seoAction,mutation:true,expected_fingerprint:fingerprint,recovery_supported:true,readback_verified:false,result:{}};
 assert.equal((await receipt(sej,native(sej,[seoItem]))).status,204);
 const sa=await call('seo',seo,'apply',{request_id:seoId,preview_id:spv.job_id,confirm:true});
 const saj=await (await pollNow()).json();
 assert.equal((await receipt(saj,native(saj,[{...seoItem,readback_verified:true}],{rollback_request_id:'management-exec-'+saj.job}))).status,204);
 const seoActor=scoped('seo',seo,'apply');
 const seoRollback=(input,principal=seoActor)=>managementRollbackTool(env,principal,{site_url:origin,source_job_id:sa.job_id,...input},'seo');
 await assert.rejects(seoRollback({}));
 await assert.rejects(seoRollback({confirm:true,operations:seo}));
 await assert.rejects(seoRollback({confirm:true,source_job_id:ia.job_id}));
 assert.equal((await seoRollback({confirm:true},identityActor)).isError,true);
 const sr=await seoRollback({confirm:true});
 const srj=await (await pollNow()).json();
 assert.equal(srj.rollback_of,sa.job_id);
 assert.deepEqual(srj.payload,{operations:[{action:seoAction,payload:{}}]});
 const seoRestored={request_id:'management-exec-'+srj.job,action:'connector.rollback',dry_run:false,ok:true,data:{stored_request_id:'management-exec-'+sa.job_id,stored_with:'connector.batch',result:{restored:true}}};
 assert.equal((await receipt(srj,seoRestored)).status,204);
 const srResult=await seoRollback({job_id:sr.job_id});
 assert.equal(srResult.receipt.status,'verified');
 assert.deepEqual(srResult.receipt.actions,[seoAction]);
 assert.equal(srResult.receipt.rollback_of,sa.job_id);
 await assert.rejects(seoRollback({confirm:true}));
 // The managed coupon rollback is only a verified exact source job, never caller fields.
 const coupon=[{action:'shop.coupon',payload:{operation:'update',id:42,fields:{amount:'8'}}}],couponId='fixture-coupon-update-001';
 const cup=await call('woocommerce',coupon,'preview',{request_id:couponId,operations:coupon,confirm:true});
 const cpj=await (await pollNow()).json();
 const couponItem={action:'shop.coupon',mutation:true,expected_fingerprint:'a'.repeat(64),recovery_supported:true,readback_verified:false,result:{before:{id:42,amount:'5'},after:{id:42,amount:'8'}}};
 assert.equal((await receipt(cpj,native(cpj,[couponItem]))).status,204);
 const cua=await call('woocommerce',coupon,'apply',{request_id:couponId,preview_id:cup.job_id,confirm:true});
 const cajob=await (await pollNow()).json();
 assert.equal((await receipt(cajob,native(cajob,[{...couponItem,readback_verified:true}],{rollback_request_id:'management-exec-'+cajob.job}))).status,204);
 const couponActor=scoped('woocommerce',coupon,'apply');
 const couponRollback=(input,principal=couponActor)=>managementRollbackTool(env,principal,{site_url:origin,source_job_id:cua.job_id,...input},'woocommerce','shop.coupon');
 await assert.rejects(couponRollback({}));await assert.rejects(couponRollback({confirm:true,operations:coupon}));
 assert.equal((await couponRollback({confirm:true},identityActor)).isError,true);
 const cur=await couponRollback({confirm:true});const curj=await (await pollNow()).json();
 assert.equal(curj.rollback_of,cua.job_id);assert.deepEqual(curj.payload,{operations:[{action:'shop.coupon',payload:{}}]});
 const couponRestored={request_id:'management-exec-'+curj.job,action:'connector.rollback',dry_run:false,ok:true,data:{stored_request_id:'management-exec-'+cua.job_id,stored_with:'connector.batch',result:{restored:true}}};
 assert.equal((await receipt(curj,couponRestored)).status,204);
 assert.equal((await couponRollback({job_id:cur.job_id})).receipt.status,'verified');
 await assert.rejects(couponRollback({confirm:true}));
 // Dedicated signed queue contract: one opaque route with current grant and state binding.
 const core=[{action:'core.update',payload:{}}];
 const coreId='fixture-core-preview-001';
 await assert.rejects(call('core_control',core,'preview',{request_id:coreId,operations:core}));
 const cp=await call('core_control',core,'preview',{request_id:coreId,operations:core,confirm:true});
 const cj=await (await pollNow()).json();
 assert.equal(cj.direct_control,'core_control');assert.equal(cj.job,cp.job_id);assert.equal(cj.exp-stamp(),25);
 const directNative=(j,action,data)=>({request_id:'management-exec-'+j.job,action,dry_run:j.mode==='preview',ok:true,data});
 const ch='d'.repeat(64);
 assert.equal((await receipt(cj,directNative(cj,'core.update',{would_update:true,current_version:'6.8.5',target_version:'7.2',rollback_supported:false,current_fingerprint:ch}))).status,204);
 const ca=await call('core_control',core,'apply',{request_id:coreId,preview_id:cp.job_id,confirm:true});
 const caj=await (await pollNow()).json();
 assert.equal(caj.direct_control,'core_control');assert.equal(caj.payload.operations[0].expected_fingerprint,ch);assert.equal(caj.exp-stamp(),300);
 assert.equal((await receipt(caj,directNative(caj,'core.update',{updated:true,target_version:'7.2',installed_version:'7.2',rollback_supported:false,readback_verified:true,health_verified:true}))).status,204);
 const cr=await call('core_control',core,'apply',{request_id:coreId,job_id:ca.job_id});
 assert.equal(cr.receipt.status,'verified');assert.equal(cr.receipt.rollback_request_id,null);
 for(const kind of ['issue','verify','update','restore']){
   const domain=`plugin_${kind}_control`,action=kind==='update'?'plugin.update':`recovery.${kind}`,recovery_id='b'.repeat(32);
   const target={action:'plugin.update',type:'plugin',target:'fixture/fixture.php'};
   const backup='a'.repeat(64);
   const payload={...target,...(kind==='issue'?{}:{recovery_id}),...(kind==='update'?{expected_target_version:'2.0'}:{})};
   const ops=[{action,payload}],request_id=`fixture-plugin-${kind}-001`;
   const preview=await call(domain,ops,'preview',{request_id,operations:ops,confirm:true});
   const j=await (await pollNow()).json();assert.equal(j.direct_control,domain);assert.equal(j.job,preview.job_id);
   const previewData={...target,...(kind==='issue'?{would_issue:true}:{recovery_id,verified:true}),current_fingerprint:ch,...(kind==='issue'?{}:{backup_fingerprint:backup}),...(kind==='update'?{target_version:'2.0',would_update:true}:kind==='restore'?{would_restore:true}:{})};
   assert.equal((await receipt(j,directNative(j,action,previewData))).status,204);
   if(kind==='verify'){
     await assert.rejects(call(domain,ops,'apply',{request_id,preview_id:preview.job_id,confirm:true}));continue;
   }
   const apply=await call(domain,ops,'apply',{request_id,preview_id:preview.job_id,confirm:true});
   const aj=await (await pollNow()).json();assert.equal(aj.direct_control,domain);assert.equal(aj.payload.operations[0].expected_fingerprint,ch);
   const data={...target,recovery_id,verified:true,readback_verified:true,...(kind==='issue'?{backup_fingerprint:ch}:kind==='update'?{updated:true,installed_version:'2.0',health_verified:true,rollback_supported:true,backup_fingerprint:backup,target_fingerprint:ch}:{restored:true,health_verified:true,backup_fingerprint:backup,restored_fingerprint:backup})};
   assert.equal((await receipt(aj,directNative(aj,action,data))).status,204);
   const result=await call(domain,ops,'apply',{request_id,job_id:apply.job_id});assert.equal(result.receipt.status,'verified');
 }
 const nextPreview=await read('fixture-preview-002');
 const nextDispatch=await pollNow();assert.equal(nextDispatch.status,200);
 const nj=await nextDispatch.json();
 assert.equal((await receipt(nj,native(nj,[previewItem]))).status,204);
 const nextApply=await call('content',ops,'apply',{request_id:'fixture-preview-002',preview_id:nextPreview.job_id,confirm:true});
 assert.equal((await pollNow()).status,200);
 run('UPDATE outbound_management_execution_jobs SET deadline=? WHERE id=?',stamp()-1,nextApply.job_id);
 assert.equal((await pollNow()).status,204);
 assert.equal(row(nextApply.job_id).state,'unknown');
 const uncertain=await call('content',ops,'apply',{request_id:'fixture-preview-002',job_id:nextApply.job_id});
 assert.equal(uncertain.status,'unknown');assert.equal(uncertain.executed,null);assert.equal(uncertain.receipt.executed,null);

 const third=await read('fixture-preview-003');
 const thirdDispatch=await pollNow();assert.equal(thirdDispatch.status,200);
 const tj=await thirdDispatch.json();assert.equal((await receipt(tj,native(tj,[previewItem]))).status,204);
 await assert.rejects(call('content',ops,'apply',{request_id:'fixture-preview-003',preview_id:third.job_id,confirm:true}));
 if(legacy){
  // Exercise both exact origins in one registry. The staging wake must neither
  // select the secondary queue nor alter the existing secondary consent.
  const pOrigin='https://test.vroomrijscholen.nl',pSite='site-'+ '8'.repeat(32),pBinding='7'.repeat(32);
  const pKeys=await crypto.subtle.generateKey('Ed25519',true,['sign','verify']);
  const pPublic=(await crypto.subtle.exportKey('jwk',pKeys.publicKey)).x;
  run("INSERT INTO central_sites(id,tenant_id,canonical_origin,status,origin_verified) VALUES(?,?,?,'active',1)",pSite,STAGING.tenant,pOrigin);
  run("INSERT INTO central_site_grants(site_id,tenant_id,subject,read_granted) VALUES(?,?,?,1)",pSite,STAGING.tenant,subject);
  run("INSERT INTO outbound_site_pins(id,tenant_id,origin,public_key,active) VALUES(?,?,?,?,1)",'6'.repeat(32),STAGING.tenant,pOrigin,pPublic);
  run('INSERT INTO outbound_read_bindings VALUES(?,?,?,?,?,?,1)',pBinding,STAGING.tenant,pSite,subject,pOrigin,pPublic);
  const pSend=async(kind,fields)=>{
   const body=JSON.stringify({aud:OUTBOUND_AUDIENCE,site:pOrigin,grant:pBinding,nonce:(++next).toString(16).padStart(32,'0'),ts:++clock,epoch:epoch2,...fields});
   const sig=Buffer.from(await crypto.subtle.sign('Ed25519',pKeys.privateKey,new TextEncoder().encode(domain+'\n'+kind+'\n'+body))).toString('base64url');
   return handleManagementReadHttp(new Request(OUTBOUND_AUDIENCE+'/wordpress/outbound/management-read/'+kind,{method:'POST',headers:{'content-type':'application/json','x-wp-read-binding':pBinding,'x-wp-read-signature':sig},body}),env);
  };
  const before=get('SELECT write_granted,manual_write_binding_epoch FROM central_site_grants WHERE site_id=?',siteId);
  assert.equal((await pSend('announce',{consent_exp:clock+3600,actions})).status,204);
  const p=await managementExecutionTool(env,scoped('content',ops,'preview'),'content',{site_url:pOrigin,request_id:'primary-preview-isolated-001',operations:ops},'preview');
  assert.equal(p.status,'queued');
  assert.equal((await wakePoll(p.job_id)).status,403);
  assert.equal(row(p.job_id).state,'queued');
  const granted=await pSend('poll',{consent_exp:clock+3600,actions,wake_job:p.job_id});
  // Consent expiry must exactly match announcement; use the native exact configured value.
  assert.equal(granted.status,403); // changed signed expiry denied, no accidental claim
  assert.equal(row(p.job_id).state,'queued');
  const pExpiry=get('SELECT expires_at FROM outbound_management_read_grants WHERE binding_id=? AND epoch=?',pBinding,epoch2).expires_at;
  const actual=await pSend('poll',{consent_exp:pExpiry,actions,wake_job:p.job_id});
  assert.equal(actual.status,200);
  assert.equal((await actual.json()).job,p.job_id);
  assert.deepEqual(get('SELECT write_granted,manual_write_binding_epoch FROM central_site_grants WHERE site_id=?',siteId),before);
  assert.equal(get('SELECT write_granted FROM central_site_grants WHERE site_id=?',pSite).write_granted,0);
  await assert.rejects(managementWriteTool(env,{...baseActor,scopes:['sites:read',MANAGEMENT_WRITE_SCOPE]},{site_url:origin,request_id:'legacy-direct-denied-001'}));
 }
});
