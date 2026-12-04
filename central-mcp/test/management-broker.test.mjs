import test from 'node:test';
import assert from 'node:assert/strict';
import {DatabaseSync} from 'node:sqlite';
import {readFileSync} from 'node:fs';
import {createHash} from 'node:crypto';
import {CAPABILITIES,operation,nativePlan} from '../src/management-policy.mjs';
import {createManagementBroker,createManagementApproval} from '../src/management-broker.mjs';
import {delegateManagement,managementAvailable} from '../src/management-delegation.mjs';

const origin='https://staging.example.org',tenant='tenant-one',subject='123456789',siteId='site-alpha';
const OWNER=Object.freeze({fixture:'independent-admin-consent'});
const identityKeys=['tenant_id','subject','site_id','origin','request_id','capability','target_key'];
const hash=value=>createHash('sha256').update(value).digest('hex');
const targets={
  file_text:{target:{path:'wp-content/themes/fixture/assets/style.css'},before:'/* original fixture */',after:'/* changed fixture */'},
  elementor_heading:{target:{post_id:71,element_id:'heading01'},before:'Original heading',after:'Changed heading'},
  woocommerce_draft_name:{target:{product_id:82},before:'Original product',after:'Changed product'},
};
const request=(capability,value=targets[capability].after,suffix='0001')=>({
  tenant_id:tenant,subject,site_id:siteId,origin,request_id:'fixture-request-'+capability+'-'+suffix,
  capability,target:targets[capability].target,value,
});
const gatewayArgs=(raw,mode)=>{const {tenant_id,subject,origin,...args}=raw;return {...args,mode};};
async function setup(t){
  const db=new DatabaseSync(':memory:');t.after(()=>db.close());
  for(const name of ['schema.sql','schema-management.sql'])db.exec(readFileSync(new URL('../'+name,import.meta.url),'utf8'));
  db.prepare("INSERT INTO central_sites(id,tenant_id,canonical_origin,status,origin_verified) VALUES (?,?,?,'active',1)").run(siteId,tenant,origin);
  db.prepare("INSERT INTO central_site_grants(site_id,tenant_id,subject,read_granted,write_granted) VALUES (?,?,?,1,1)").run(siteId,tenant,subject);
  db.prepare("INSERT INTO central_identity_links(provider,provider_subject,tenant_id,subject,status,approved_at) VALUES ('github',?,?,?,'active','fixture')").run(subject,tenant,subject);
  let clock=Date.now(),receiptPatch={},afterApply=()=>{},beforeApproval=()=>{},pendingApply=null,ownerAllowed=true;
  const calls=[],states=new Map();
  for(const capability of Object.keys(targets)){
    const op=operation(request(capability),origin);
    db.prepare('INSERT INTO central_management_grants(tenant_id,subject,site_id,capability,target_key,grant_epoch,approved_at) VALUES (?,?,?,?,?,?,?)')
      .run(tenant,subject,siteId,capability,op.target_key,hash(capability),Math.floor(clock/1000)-1);
    states.set(capability,{value:targets[capability].before,rev:1});
  }
  const registry={prepare(sql){const stmt=db.prepare(sql);return {bind(...args){return{
    async first(){return stmt.get(...args);},async all(){return {success:true,results:stmt.all(...args)};},
    async run(){return {success:true,meta:stmt.run(...args)};},
  };}};}};
  const key=await crypto.subtle.generateKey({name:'HMAC',hash:'SHA-256',length:256},false,['sign']);
  const snapshot=s=>hash(JSON.stringify([s.value,s.rev]));
  const receipt=(input,extra)=>({...Object.fromEntries(identityKeys.map(k=>[k,input[k]])),environment:'staging',
    native_scope:CAPABILITIES[input.capability].nativeScope,...extra,...receiptPatch});
  const get=input=>{
    const op=operation(request(input.capability),origin);
    for(const k of ['tenant_id','subject','site_id','origin','capability','target_key'])assert.equal(input[k],op[k]);
    assert.deepEqual(input.target,op.target);
    return states.get(input.capability);
  };
  const site={
    async preview(input,signal){
      signal.throwIfAborted();calls.push(['preview',input.capability]);assert.ok(Object.hasOwn(input,'value'));
      const s=get(input);return receipt(input,{snapshot:snapshot(s),value:s.value});
    },
    async read(input,signal){
      signal.throwIfAborted();calls.push(['read',input.capability]);assert.equal(Object.hasOwn(input,'value'),false);
      const s=get(input);return receipt(input,{snapshot:snapshot(s),value:s.value});
    },
    async apply(input,signal){
      signal.throwIfAborted();calls.push(['apply',input.capability]);
      const s=get(input);assert.equal(input.snapshot,snapshot(s));
      const op=operation({...Object.fromEntries(['tenant_id','subject','site_id','origin','request_id','capability','target','value'].map(k=>[k,input[k]]))},origin);
      const expected=nativePlan(op,{snapshot:input.snapshot,before_sha256:op.capability==='file_text'?hash(s.value):undefined});
      assert.deepEqual(input.native_request,expected.apply);
      if(pendingApply)await pendingApply;
      signal.throwIfAborted();assert.equal(input.snapshot,snapshot(s));assert.ok(input.expires_at>Math.floor(clock/1000));
      s.value=input.value;s.rev++;afterApply(input);
      return receipt(input,{state:'applied'});
    },
  };
  const config={registry,origin,key,site,now:()=>clock};
  const approval=createManagementApproval({...config,verifyOwner:async(input,context,signal)=>{
    signal.throwIfAborted();assert.equal(context,OWNER);
    const s=get(input);assert.equal(input.before,s.value);assert.equal(input.snapshot,snapshot(s));
    beforeApproval(input);
    const {target,before,value,...binding}=input;
    return {...binding,administrator_approved:ownerAllowed,verified_at:Math.floor(clock/1000)};
  }});
  const broker=createManagementBroker(config);
  const env={DEPLOYMENT_MODE:'staging',SITE_MANAGEMENT_ENABLED:'1',SITE_MANAGEMENT_ORIGIN:origin,
    SITE_MANAGEMENT_BROKER:broker,REGISTRY:registry};
  const actor={verified:true,tenantId:tenant,subject,scopes:['sites:read',...Object.values(CAPABILITIES).map(x=>x.scope)]};
  return {db,env,actor,site,approval,broker,calls,states,config,
    value:c=>states.get(c).value,approve:i=>approval.approve(i,OWNER),
    run:(i,mode)=>delegateManagement(env,actor,gatewayArgs(i,mode)),
    tick:ms=>{clock+=ms;},alter:(c,v)=>{states.get(c).value=v;states.get(c).rev++;},
    patch:p=>{receiptPatch=p;},onApply:fn=>{afterApply=fn;},onApproval:fn=>{beforeApproval=fn;},
    hold:p=>{pendingApply=p;},allowOwner:b=>{ownerAllowed=b;}};
}

test('all three capabilities: separate approval, exact native mapping, independent readback and fresh approved restoration',async t=>{
  const f=await setup(t);
  for(const capability of Object.keys(targets)){
    const input=request(capability),before=targets[capability].before;
    const p=await f.run(input,'preview');
    assert.equal(p.state,'preview');assert.equal(p.before,before);assert.equal(p.proposed,input.value);
    await assert.rejects(f.run(input,'apply'),/not verified/);
    assert.equal(f.value(capability),before);
    await f.approve(input);
    assert.equal((await f.run(input,'apply')).state,'verified');assert.equal(f.value(capability),input.value);
    assert.deepEqual(f.calls.slice(-3),[['read',capability],['apply',capability],['read',capability]]);
    await assert.rejects(f.run(input,'apply'));
    const restore=request(capability,before,'restore');
    assert.equal((await f.run(restore,'preview')).before,input.value);
    await f.approve(restore);
    assert.equal((await f.run(restore,'apply')).value,before);
    assert.equal(f.value(capability),before);
  }
  const rows=f.db.prepare('SELECT * FROM central_management_intents').all();
  assert.equal(rows.length,6);assert.ok(rows.every(r=>r.verified_at!==null&&r.consumed_at!==null));
  const serialized=JSON.stringify(rows);
  for(const entry of Object.values(targets))for(const value of [entry.before,entry.after])assert.ok(!serialized.includes(value));
});

test('default-off, staging-only, wrong scope, wrong site and exact target grant are fail-closed',async t=>{
  const f=await setup(t),input=request('file_text'),args=gatewayArgs(input,'preview');
  assert.equal(managementAvailable({}),false);
  for(const e of [{DEPLOYMENT_MODE:'production'},{SITE_MANAGEMENT_ENABLED:'0'},{SITE_MANAGEMENT_BROKER:null},{SITE_MANAGEMENT_ORIGIN:origin+'/'}]){
    assert.equal(managementAvailable({...f.env,...e}),false);
    await assert.rejects(delegateManagement({...f.env,...e},f.actor,args));
  }
  for(const scopes of [['sites:read'],['sites:files-text'],['sites:read','sites:elementor-heading']])
    await assert.rejects(delegateManagement(f.env,{...f.actor,scopes},args));
  await assert.rejects(delegateManagement(f.env,f.actor,{...args,site_id:'other-site'}));
  await assert.rejects(f.run({...input,target:{path:'wp-content/themes/fixture/another.css'}},'preview'));
  f.db.exec('UPDATE central_site_grants SET write_granted=0');
  await assert.rejects(f.run(input,'preview'));
  assert.deepEqual(f.calls,[]);
});

test('independent exact owner proof, changed value, wrong account and concurrent approval',async t=>{
  const f=await setup(t),input=request('elementor_heading');
  await f.run(input,'preview');
  await assert.rejects(f.approve({...input,value:'Unauthorized other title'}));
  await assert.rejects(f.approval.approve(input,{}));
  f.allowOwner(false);await assert.rejects(f.approve(input));f.allowOwner(true);
  await assert.rejects(f.run(input,'apply'));
  const r=await Promise.allSettled([f.approve(input),f.approve(input)]);
  assert.equal(r.filter(x=>x.status==='fulfilled').length,1);
  await assert.rejects(f.run({...input,value:'Wrong title'},'apply'));
  assert.equal((await f.run(input,'apply')).state,'verified');
});

test('revocation and fresh grant epoch do not resurrect an earlier approval',async t=>{
  const f=await setup(t),input=request('woocommerce_draft_name');
  await f.run(input,'preview');await f.approve(input);
  f.db.exec("UPDATE central_management_grants SET revoked_at=1 WHERE capability='woocommerce_draft_name'");
  await assert.rejects(f.run(input,'apply'));
  f.db.prepare("UPDATE central_management_grants SET revoked_at=NULL,grant_epoch=? WHERE capability='woocommerce_draft_name'").run(hash('new consent epoch'));
  await assert.rejects(f.run(input,'apply'));
  assert.equal(f.calls.filter(c=>c[0]==='apply').length,0);
});

test('stale preview, wrong environment, mismatched native scope and expiry do not dispatch',async t=>{
  const f=await setup(t),input=request('elementor_heading');
  for(const patch of [{environment:'production'},{native_scope:'wpconnector:read'},{origin:'https://other.example.org'},{secret:'not allowed'}]){
    f.patch(patch);await assert.rejects(f.run(input,'preview'));
  }
  f.patch({});await f.run(input,'preview');await f.approve(input);
  f.alter(input.capability,'Concurrent external edit');
  await assert.rejects(f.run(input,'apply'));
  assert.equal(f.calls.filter(c=>c[0]==='apply').length,0);
  const next=request(input.capability,'New attempt','0002');
  await f.run(next,'preview');await f.approve(next);f.tick(301000);
  await assert.rejects(f.run(next,'apply'));
  assert.equal(f.value(input.capability),'Concurrent external edit');
});

test('one target cannot have two in-flight writes, even with separate approved request IDs',async t=>{
  const f=await setup(t),one=request('file_text'),two=request('file_text','/* another fixture */','0002');
  await f.run(one,'preview');await f.approve(one);await f.run(two,'preview');await f.approve(two);
  let release;f.hold(new Promise(resolve=>{release=resolve;}));
  const first=f.run(one,'apply');
  for(let i=0;i<100&&!f.calls.some(c=>c[0]==='apply');i++)await new Promise(r=>setTimeout(r,5));
  try{
    assert.ok(f.calls.some(c=>c[0]==='apply'));
    await assert.rejects(f.run(two,'apply'));
    await assert.rejects(f.run(one,'apply'));
    assert.equal(f.calls.filter(c=>c[0]==='apply').length,1);
  }finally{release();}
  assert.equal((await first).state,'verified');
  assert.equal(f.value('file_text'),one.value);
});

test('unknown outcome blocks same-target retries and other request IDs until reconciliation',async t=>{
  const f=await setup(t),input=request('woocommerce_draft_name');
  await f.run(input,'preview');await f.approve(input);
  f.onApply(()=>f.patch({state:'unknown'}));
  await assert.rejects(f.run(input,'apply'));
  assert.equal(f.value(input.capability),input.value); // simulated mutation may have happened
  f.patch({});await assert.rejects(f.run(input,'apply'));
  await assert.rejects(f.run(request(input.capability,'Other name','0002'),'preview'));
  assert.equal(f.calls.filter(c=>c[0]==='apply').length,1);
  const unresolved=f.db.prepare('SELECT consumed_at,verified_at FROM central_management_intents').get();
  assert.ok(unresolved.consumed_at!==null&&unresolved.verified_at===null);
  assert.equal((await f.run(request('file_text'),'preview')).state,'preview');
});

test('revocation during approval or after native write suppresses approval or success',async t=>{
  const f=await setup(t),input=request('file_text');
  await f.run(input,'preview');
  f.onApproval(()=>f.db.exec("UPDATE central_management_grants SET revoked_at=1 WHERE capability='file_text'"));
  await assert.rejects(f.approve(input));
  assert.equal(f.db.prepare('SELECT approved_at FROM central_management_intents').get().approved_at,null);
  const other=request('elementor_heading');
  f.onApproval(()=>{});await f.run(other,'preview');await f.approve(other);
  f.onApply(()=>f.db.exec("UPDATE central_management_grants SET revoked_at=1 WHERE capability='elementor_heading'"));
  await assert.rejects(f.run(other,'apply'));
  assert.equal(f.db.prepare("SELECT verified_at FROM central_management_intents WHERE capability='elementor_heading'").get().verified_at,null);
});

test('strict paths, payloads, native scopes and size limits',()=>{
  const base=request('file_text');
  for(const path of ['wp-config.php','wp-content/themes/fixture/functions.php','wp-content/plugins/fixture/run.js',
    'wp-content/themes/fixture/../style.css','wp-content/themes/fixture/.secret.txt','wp-content/plugins/fixture/auth.txt',
    'wp-content/uploads/fixture/note.txt','wp-content/themes/fixture/backup/note.txt','wp-content/themes/fixture//style.css'])
    assert.throws(()=>operation({...base,target:{path}},origin));
  for(const value of ['x'.repeat(16385),'\u0000','\ud800','a\u202eb'])assert.throws(()=>operation({...base,value},origin));
  assert.throws(()=>operation({...base,action:'post.update'},origin));
  assert.throws(()=>operation({...base,capability:'__proto__'},origin));
  for(const v of ['<script>','[shortcode]','{{dynamic}}','   '])assert.throws(()=>operation(request('elementor_heading',v),origin));
  assert.throws(()=>operation({...request('woocommerce_draft_name'),target:{product_id:0}},origin));
  assert.throws(()=>operation({...request('woocommerce_draft_name'),target:{product_id:5,status:'publish'}},origin));
  const op=operation(base,origin),plan=nativePlan(op,{snapshot:'a'.repeat(64),before_sha256:'b'.repeat(64)});
  assert.equal(plan.apply.action,'filesystem.write_text');assert.equal(plan.apply.payload.acknowledge_active_content,true);
  assert.equal(plan.apply.payload.expected_sha256,'b'.repeat(64));assert.equal(plan.apply.expected_state_token,'a'.repeat(64));
  assert.throws(()=>nativePlan(op,{snapshot:'a'.repeat(64)}));
});

test('independent readback mismatch never marks an intent verified',async t=>{
  const f=await setup(t),input=request('elementor_heading');
  await f.run(input,'preview');await f.approve(input);
  f.onApply(()=>f.alter(input.capability,'Different saved heading'));
  await assert.rejects(f.run(input,'apply'),/not verified/);
  const row=f.db.prepare('SELECT consumed_at,verified_at FROM central_management_intents').get();
  assert.ok(row.consumed_at!==null&&row.verified_at===null);
  await assert.rejects(f.run(request(input.capability,'Retry title','retry'),'preview'));
  assert.equal(f.calls.filter(c=>c[0]==='apply').length,1);
});

test('unchanged native state token cannot certify a changed field',async t=>{
  const f=await setup(t),input=request('woocommerce_draft_name');
  await f.run(input,'preview');await f.approve(input);
  const before=f.db.prepare('SELECT snapshot FROM central_management_intents').get().snapshot;
  // Simulate a provider returning stale readback token despite the new value.
  const read=f.site.read;let applied=false;
  f.onApply(()=>{applied=true;});
  f.site.read=async(i,signal)=>{const r=await read(i,signal);return applied?{...r,snapshot:before}:r;};
  await assert.rejects(f.run(input,'apply'),/not verified/);
  assert.equal(f.db.prepare('SELECT verified_at FROM central_management_intents').get().verified_at,null);
});

test('unresolved write interlock also covers another tenant alias for the same physical origin',async t=>{
  const f=await setup(t),input=request('file_text');
  await f.run(input,'preview');await f.approve(input);
  f.onApply(()=>f.patch({state:'unknown'}));
  await assert.rejects(f.run(input,'apply'));
  const otherTenant='tenant-two',otherSite='site-alias',otherSubject='987654321';
  f.db.prepare("INSERT INTO central_sites(id,tenant_id,canonical_origin,status,origin_verified) VALUES (?,?,?,'active',1)").run(otherSite,otherTenant,origin);
  f.db.prepare("INSERT INTO central_site_grants(site_id,tenant_id,subject,read_granted,write_granted) VALUES (?,?,?,1,1)").run(otherSite,otherTenant,otherSubject);
  f.db.prepare("INSERT INTO central_identity_links(provider,provider_subject,tenant_id,subject,status,approved_at) VALUES ('github',?,?,?,'active','fixture')").run(otherSubject,otherTenant,otherSubject);
  f.db.prepare('INSERT INTO central_management_grants(tenant_id,subject,site_id,capability,target_key,grant_epoch,approved_at) VALUES (?,?,?,?,?,?,?)')
    .run(otherTenant,otherSubject,otherSite,input.capability,input.target.path,hash('other grant'),1);
  const count=f.calls.length;
  await assert.rejects(f.broker.manage({...input,tenant_id:otherTenant,site_id:otherSite,subject:otherSubject,
    request_id:'other-alias-0001',mode:'preview'}));
  assert.equal(f.calls.length,count);
});
