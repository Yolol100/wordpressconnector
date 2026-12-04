import test from 'node:test';
import assert from 'node:assert/strict';
import {DatabaseSync} from 'node:sqlite';
import {readFileSync} from 'node:fs';
import {createHash} from 'node:crypto';
import {createDirectManagementBroker,createManagementBroker,createManagementApproval} from '../src/management-broker.mjs';
import {delegateDirectManagement,directManagementAvailable} from '../src/management-delegation.mjs';
import {CAPABILITIES,DIRECT_MANAGEMENT_SCOPES,operation,nativePlan} from '../src/management-policy.mjs';
import {STAGING} from '../staging-config.mjs';
import {DIRECT_DRAFT_TITLE_SCOPE} from '../src/direct-draft-title-broker.mjs';
import {hostingResourcePolicy,HOSTING_STAGING_RESOURCE} from '../auth/src/hosting-resource-policy.mjs';
import {directTitleOAuthPolicy} from '../auth/src/direct-title-oauth-policy.mjs';

const tenant=STAGING.tenant,subject='123456789',NOW=1800000000;
const hash=x=>createHash('sha256').update(x).digest('hex');
const actor={verified:true,tenantId:tenant,subject,scopes:['sites:read',...Object.values(DIRECT_MANAGEMENT_SCOPES)]};
const entries={
 file_text:{target:{path:'wp-content/themes/fixture/style.css'},before:'/* original */',after:'/* changed */'},
 elementor_heading:{target:{post_id:71,element_id:'heading01'},before:'Original heading',after:'Edited heading'},
 woocommerce_draft_name:{target:{product_id:82},before:'Original name',after:'Edited name'},
};
const ids=['tenant_id','subject','site_id','origin','request_id','capability','target_key'];
function input(cap='file_text',s='alpha-site',suffix='change',value=entries[cap].after){return {
 tenant_id:tenant,subject,site_id:s,origin:'https://'+s+'.example.org',request_id:'request-'+s+'-'+cap+'-'+suffix,capability:cap,target:entries[cap].target,value};}
const args=({tenant_id,subject,origin,...x})=>x;
async function setup(t){
 const db=new DatabaseSync(':memory:');t.after(()=>db.close());
 for(const name of ['schema.sql','schema-management.sql','schema-management-direct.sql'])db.exec(readFileSync(new URL('../'+name,import.meta.url),'utf8'));
 db.prepare("INSERT INTO central_identity_links(provider,provider_subject,tenant_id,subject,status,approved_at) VALUES ('github',?,?,?,'active','fixture')").run(subject,tenant,subject);
 const states=new Map(),backups=new Map(),calls=[];let time=NOW*1000;
 const epoch=(s,c)=>hash(s+':'+c),gid=(s,c)=>hash('grant:'+s+':'+c);
 for(const s of ['alpha-site','bravo-site']){
  const origin='https://'+s+'.example.org';
  db.prepare("INSERT INTO central_sites(id,tenant_id,canonical_origin,status,origin_verified) VALUES (?,?,?,'active',1)").run(s,tenant,origin);
  db.prepare('INSERT INTO central_site_grants(site_id,tenant_id,subject,read_granted,write_granted) VALUES (?,?,?,1,1)').run(s,tenant,subject);
  for(const c of Object.keys(entries)){
   const op=operation(input(c,s),origin);
   db.prepare('INSERT INTO central_management_grants(tenant_id,subject,site_id,capability,target_key,grant_epoch,approved_at) VALUES (?,?,?,?,?,?,?)').run(tenant,subject,s,c,op.target_key,epoch(s,c),NOW-60);
   db.prepare('INSERT INTO central_management_direct_grants(direct_grant_id,tenant_id,subject,site_id,origin,capability,target_key,grant_epoch,approved_at,expires_at) VALUES (?,?,?,?,?,?,?,?,?,?)').run(gid(s,c),tenant,subject,s,origin,c,op.target_key,epoch(s,c),NOW-60,NOW+3600);
   states.set(s+':'+c,{value:entries[c].before,revision:1,other:'unchanged',status:'draft'});
  }
 }
 const registry={prepare(sql){const stmt=db.prepare(sql);return {bind(...params){return {async first(){return stmt.get(...params);},async all(){return {success:true,results:stmt.all(...params)};},async run(){return {success:true,meta:stmt.run(...params)};}};}};}};
 const key=await crypto.subtle.generateKey({name:'HMAC',hash:'SHA-256',length:256},false,['sign']);
 const snap=s=>hash(JSON.stringify(s)),state=i=>states.get(i.site_id+':'+i.capability);
 let onPrepare=async()=>{},onApply=async()=>{},onRead=async()=>{},patch={};
 const receipt=(i,extra)=>({...Object.fromEntries(ids.map(k=>[k,i[k]])),environment:'staging',native_scope:CAPABILITIES[i.capability].nativeScope,...extra,...patch});
 const site={
  async prepare(i,signal){calls.push(['prepare',i.site_id,i.capability]);signal.throwIfAborted();await onPrepare(i);signal.throwIfAborted();const s=state(i);
   assert.equal(i.direct_grant_id,gid(i.site_id,i.capability));assert.equal(i.grant_epoch,epoch(i.site_id,i.capability));
   if(s.status!=='draft')throw Error('not a permitted native target');
   const recovery_id='backup-'+i.request_id;backups.set(recovery_id,structuredClone(s));
   return receipt(i,{snapshot:snap(s),value:s.value,recovery_id});},
  async preview(i,signal){signal.throwIfAborted();const s=state(i);return receipt(i,{snapshot:snap(s),value:s.value});},
  async read(i,signal){calls.push(['read',i.site_id,i.capability]);signal.throwIfAborted();await onRead(i);const s=state(i);return receipt(i,{snapshot:snap(s),value:s.value});},
  async apply(i,signal){calls.push(['apply',i.site_id,i.capability]);signal.throwIfAborted();await onApply(i);signal.throwIfAborted();const s=state(i);
   assert.equal(s.status,'draft');assert.equal(i.snapshot,snap(s));
   if(i.recovery_id){assert.equal(snap(backups.get(i.recovery_id)),i.snapshot);
     assert.equal(db.prepare('SELECT recovery_id FROM central_management_direct_recovery WHERE request_id=?').get(i.request_id).recovery_id,i.recovery_id);}
   const op=operation({...Object.fromEntries(['tenant_id','subject','site_id','origin','request_id','capability','target','value'].map(k=>[k,i[k]]))},i.origin);
   assert.deepEqual(i.native_request,nativePlan(op,{snapshot:i.snapshot,before_sha256:i.capability==='file_text'?hash(s.value):undefined}).apply);
   s.value=i.value;s.revision++;return receipt(i,{state:'applied'});}
 };
 const config={registry,key,now:()=>time,resolveSite:async i=>{calls.push(['resolve',i.site_id,i.capability]);assert.ok(i.origin==='https://'+i.site_id+'.example.org');return site;}};
 const broker=createDirectManagementBroker(config);
 const env={AUTH_SERVER_URL:STAGING.issuer,MCP_SERVER_URL:STAGING.resource,SITE_DIRECT_MANAGEMENT_ENABLED:'1',SITE_DIRECT_MANAGEMENT_BROKER:broker,REGISTRY:registry};
 const manualConfig={registry,key,origin:'https://alpha-site.example.org',site,now:()=>time};
 const manual=createManagementBroker(manualConfig);
 const approval=createManagementApproval({...manualConfig,verifyOwner:async(i,ctx)=>{assert.equal(ctx,'fixture-owner');const {target,before,value,...b}=i;return {...b,administrator_approved:true,verified_at:Math.floor(time/1000)};}});
 return {db,calls,states,backups,broker,manual,approval,env,site,config,state,gid,
  direct:(i=input(),a=actor,e=env)=>delegateDirectManagement(e,a,args(i)),
  run:i=>broker.manageDirect(i),row:i=>db.prepare('SELECT * FROM central_management_intents WHERE request_id=?').get(i.request_id),
  onPrepare:fn=>onPrepare=fn,onApply:fn=>onApply=fn,onRead:fn=>onRead=fn,patch:x=>patch=x,tick:n=>time+=n};
}
test('all three capabilities, two sites, one call per change and restore with existing standing grants',async t=>{
 const f=await setup(t);
 for(const s of ['alpha-site','bravo-site'])for(const c of Object.keys(entries)){
  const i=input(c,s);assert.equal((await f.direct(i)).state,'verified');
  assert.equal(f.state(i).value,i.value);assert.equal(f.state(i).other,'unchanged');
  const restore=input(c,s,'restore',entries[c].before);
  assert.equal((await f.direct(restore)).value,restore.value);assert.equal(f.state(i).value,entries[c].before);
  assert.equal(f.state(i).status,'draft');assert.equal(f.row(i).approved_at,null);assert.ok(f.row(i).verified_at!==null);
 }
 assert.equal(f.db.prepare('SELECT count(*) n FROM central_management_direct_recovery').get().n,12);
 assert.equal(f.db.prepare('SELECT count(*) n FROM central_management_direct_grants').get().n,6);
 assert.deepEqual(f.calls.map(c=>c[0]),Array(12).fill(['resolve','prepare','apply','read']).flat());
 const stored=JSON.stringify(f.db.prepare('SELECT * FROM central_management_intents').all());
 for(const e of Object.values(entries))assert.ok(!stored.includes(e.before)&&!stored.includes(e.after));
});
test('manual grant alone, wrong token, site, capability, target and untrusted parameters denied before native I/O',async t=>{
 const f=await setup(t),i=input();
 assert.equal(directManagementAvailable({}),false);
 for(const scopes of [['sites:read'],['sites:read','sites:files-text'],['sites:read',DIRECT_MANAGEMENT_SCOPES.elementor_heading]])await assert.rejects(f.direct(i,{...actor,scopes}));
 await assert.rejects(f.direct(i,{...actor,tenantId:'foreign-tenant'}));
 await assert.rejects(f.direct(i,actor,{...f.env,AUTH_SERVER_URL:'https://foreign.example.org'}));
 await assert.rejects(f.run({...i,origin:'https://bravo-site.example.org'}));
 await assert.rejects(f.run({...i,target:{path:'wp-config.php'}}));
 await assert.rejects(f.run({...i,action:'post.update'}));
 await assert.rejects(f.run({...i,target:{path:'wp-content/themes/fixture/other.css'}}));
 f.db.exec("DELETE FROM central_management_direct_grants WHERE site_id='alpha-site' AND capability='file_text'");
 await assert.rejects(f.direct(i));assert.deepEqual(f.calls,[]);
});
test('revocation, replacement epoch and expiry never grant access through the old standing consent',async t=>{
 const f=await setup(t),i=input();
 f.db.prepare('UPDATE central_management_grants SET grant_epoch=? WHERE site_id=? AND capability=?').run(hash('new epoch'),i.site_id,i.capability);
 await assert.rejects(f.direct(i));assert.deepEqual(f.calls,[]);
 const j=input('elementor_heading');
 f.onPrepare(async()=>{f.db.prepare('UPDATE central_management_direct_grants SET revoked_at=? WHERE direct_grant_id=?').run(NOW,f.gid(j.site_id,j.capability));});
 await assert.rejects(f.direct(j));assert.equal(f.calls.filter(x=>x[0]==='apply').length,0);
 f.tick(3600000);await assert.rejects(f.direct(input('woocommerce_draft_name')));
});
test('replay and concurrent manual/direct changes share the same unresolved-target lock',async t=>{
 const f=await setup(t),i=input(),m=input('file_text','alpha-site','manual');
 await f.manual.manage({...m,mode:'preview'});await f.approval.approve(m,'fixture-owner');
 let release,entered;const wait=new Promise(r=>release=r),start=new Promise(r=>entered=r);
 f.onApply(async()=>{entered();await wait;});
 const pending=f.direct(i);await start;
 try{
  await assert.rejects(f.direct(i));
  await assert.rejects(f.direct(input('file_text','alpha-site','second')));
  await assert.rejects(f.manual.manage({...m,mode:'apply'}));
  assert.equal(f.calls.filter(c=>c[0]==='apply').length,1);
 }finally{release();}
 assert.equal((await pending).state,'verified');await assert.rejects(f.direct(i));
 assert.equal(f.state(i).value,i.value);
});
test('manual in-flight write also blocks direct request before any native prepare',async t=>{
 const f=await setup(t),m=input('file_text','alpha-site','manual');
 await f.manual.manage({...m,mode:'preview'});await f.approval.approve(m,'fixture-owner');
 let release,entered;const wait=new Promise(r=>release=r),start=new Promise(r=>entered=r);
 f.onApply(async()=>{entered();await wait;});
 const p=f.manual.manage({...m,mode:'apply'});await start;
 try{await assert.rejects(f.direct());assert.equal(f.calls.filter(c=>c[0]==='prepare').length,0);}finally{release();}
 assert.equal((await p).state,'verified');
});
test('missing recovery receipt or failed durable recovery insert cannot dispatch',async t=>{
 const f=await setup(t),i=input();
 f.patch({recovery_id:'bad'});await assert.rejects(f.direct(i));assert.equal(f.row(i),undefined);
 f.patch({});f.db.exec("CREATE TRIGGER fixture_recovery_failure BEFORE INSERT ON central_management_direct_recovery BEGIN SELECT RAISE(ABORT,'fixture'); END;");
 await assert.rejects(f.direct(i));assert.equal(f.calls.filter(c=>c[0]==='apply').length,0);
 assert.equal(f.row(i).verified_at,null);assert.ok(f.row(i).consumed_at!==null);
});
test('unknown outcome and wrong readback preserve backup and block both modes',async t=>{
 const f=await setup(t),i=input('woocommerce_draft_name');
 f.onRead(async()=>{f.state(i).value='Concurrent independent change';});
 await assert.rejects(f.direct(i));assert.equal(f.row(i).verified_at,null);
 const b=f.db.prepare('SELECT recovery_id FROM central_management_direct_recovery WHERE request_id=?').get(i.request_id);
 assert.equal(f.backups.get(b.recovery_id).value,entries[i.capability].before);
 await assert.rejects(f.direct(input(i.capability,'alpha-site','other')));
 await assert.rejects(f.manual.manage({...input(i.capability,'alpha-site','manual'),mode:'preview'}));
 assert.equal(f.calls.filter(c=>c[0]==='apply').length,1);
});
test('stale snapshot or owner grant revoked during dispatch cannot report verified',async t=>{
 const f=await setup(t),i=input('elementor_heading');
 f.onApply(async()=>{f.state(i).revision++;});await assert.rejects(f.direct(i));assert.equal(f.row(i).verified_at,null);
 const j=input('file_text','bravo-site');f.onApply(async()=>{f.db.prepare('UPDATE central_management_direct_grants SET revoked_at=? WHERE direct_grant_id=?').run(NOW,f.gid(j.site_id,j.capability));});
 await assert.rejects(f.direct(j));assert.equal(f.row(j).verified_at,null);
});
test('non-cooperative native write times out and leaves the exact shared lock',async t=>{
 const f=await setup(t);f.onApply(async()=>new Promise(()=>{}));const start=performance.now();
 await assert.rejects(f.run(input()));assert.ok(performance.now()-start>=4400&&performance.now()-start<6500);
 assert.equal(f.row(input()).verified_at,null);await assert.rejects(f.run(input('file_text','alpha-site','after-timeout')));
});
test('OAuth flags default off, direct capabilities separately enabled, same exact client and audience only',()=>{
 const base={DEPLOYMENT_MODE:'staging',ISSUER:STAGING.issuer,MCP_SERVER_URL:STAGING.resource,TENANT_ID:tenant};
 const c='fixture-direct-app-client',scopes=['sites:read',...Object.values(DIRECT_MANAGEMENT_SCOPES)];
 const env={...base,SITE_DIRECT_MANAGEMENT_ENABLED:'1',SITE_DIRECT_MANAGEMENT_CLIENT_ID:c};
 const policy=e=>directTitleOAuthPolicy(e,hostingResourcePolicy(e));
 assert.equal(policy(base).accept({resource:STAGING.resource,clientId:c,scope:scopes}),false);
 const p=policy(env);
 assert.equal(p.accept({resource:STAGING.resource,clientId:c,scope:scopes}),true);
 for(const patch of [{clientId:'different-client'},{resource:HOSTING_STAGING_RESOURCE},{scope:[...scopes,DIRECT_DRAFT_TITLE_SCOPE]},{scope:['sites:read','sites:files-text'] .concat(scopes.slice(1))}])assert.equal(p.accept({resource:STAGING.resource,clientId:c,scope:scopes,...patch}),false);
 const both=policy({...env,SITE_DIRECT_DRAFT_TITLE_ENABLED:'1',SITE_DIRECT_DRAFT_TITLE_CLIENT_ID:c});
 assert.equal(both.accept({resource:STAGING.resource,clientId:c,scope:[...scopes,DIRECT_DRAFT_TITLE_SCOPE]}),true);
 assert.throws(()=>policy({...env,SITE_DIRECT_DRAFT_TITLE_ENABLED:'1',SITE_DIRECT_DRAFT_TITLE_CLIENT_ID:'another-client'}));
 assert.throws(()=>policy({...env,DEPLOYMENT_MODE:'production'}));
 const exchange={clientId:c,subjectClientId:c,grantType:'authorization_code',resource:STAGING.resource,scope:scopes,requestedScope:scopes};
 assert.equal(p.exchange(exchange),true);assert.equal(p.exchange({...exchange,grantType:'refresh_token'}),true);
 assert.equal(p.exchange({...exchange,requestedScope:['sites:read',DIRECT_MANAGEMENT_SCOPES.file_text]}),false);
 assert.equal(p.exchange({...exchange,subjectClientId:'other-client'}),false);
});
