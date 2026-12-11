import test from 'node:test';
import assert from 'node:assert/strict';
import {DatabaseSync} from 'node:sqlite';
import {readFileSync} from 'node:fs';
import {createHash} from 'node:crypto';
import {createDraftTitleApproval,createDraftTitleBroker} from '../src/draft-title-broker.mjs';

async function setup(t) {
  const db=new DatabaseSync(':memory:');t.after(()=>db.close());
  for(const file of ['schema.sql','schema-draft-title.sql']) db.exec(readFileSync(new URL('../'+file,import.meta.url),'utf8'));
  db.exec(`INSERT INTO central_sites(id,tenant_id,canonical_origin,status,origin_verified)
      VALUES ('site','tenant','https://example.org','active',1);
    INSERT INTO central_site_grants(site_id,tenant_id,subject,read_granted,write_granted)
      VALUES ('site','tenant','owner',1,1);
    INSERT INTO central_identity_links(provider,provider_subject,tenant_id,subject,status,approved_at)
      VALUES ('github','owner','tenant','owner','active',CURRENT_TIMESTAMP);`);
  const registry={prepare(sql){const s=db.prepare(sql);return {bind(...args){return {
    async first(){return s.get(...args);},async run(){return {success:true,meta:s.run(...args)};},
  };}};}};
  const id={tenant_id:'tenant',subject:'owner',site_id:'site',origin:'https://example.org',post_id:23,request_id:'request-test0001'};
  const ownerSession=Object.freeze({fixture:true});
  let currentTime=600000,title='Original draft',status='draft',content='unchanged content',proofTransform=x=>x;
  const calls=[];
  const snapshot=()=>createHash('sha256').update(JSON.stringify([id.post_id,title,status,content])).digest('hex');
  const site={
    async previewDraftTitle(i){calls.push('preview');return {...i,type:'post',status,snapshot:snapshot()};},
    async applyDraftTitle({title:next,snapshot:before,...i}){
      calls.push('apply');if(before!==snapshot()||status!=='draft')throw Error('stale');
      title=next;return {...i,type:'post',status};
    },
    async readDraftTitle(i){calls.push('read');return {...i,type:'post',status,title};},
  };
  const titleKey=await crypto.subtle.generateKey({name:'HMAC',hash:'SHA-256',length:256},false,['sign']);
  const now=()=>currentTime;
  const config={registry,origin:id.origin,titleKey,now};
  const broker=createDraftTitleBroker({...config,site});
  const approval=createDraftTitleApproval({...config,verifyOwner:async(binding,session,signal)=>{
    assert.equal(session,ownerSession);signal.throwIfAborted();assert.ok(Object.isFrozen(binding));
    calls.push('owner');const {title,...proof}=binding;assert.ok(title.length);
    return proofTransform({...proof,administrator_approved:true,verified_at:Math.floor(now()/1000)});
  }});
  const intent={...id,title:'Changed draft'};
  return {db,registry,broker,approval,ownerSession,intent,site,config,calls,
    title:()=>title,status:()=>status,content:()=>content,
    preview:(i=intent)=>broker.draftTitle({...i,mode:'preview'}),
    approve:(i=intent,session=ownerSession)=>approval.approve(i,session),
    apply:(i=intent)=>broker.draftTitle({...i,mode:'apply'}),
    row:()=>db.prepare('SELECT * FROM central_draft_title_intents WHERE request_id=?').get(intent.request_id),
    transform:fn=>{proofTransform=fn;},tick:(ms=301000)=>{currentTime+=ms;},
    changeStatus:value=>{status=value;},changeTitle:value=>{title=value;},
  };
}

test('independent owner approval, exact mutation and separate approved restoration',async t=>{
  const f=await setup(t);
  assert.deepEqual(Object.keys(f.broker),['draftTitle']);
  await assert.rejects(f.approve());
  assert.deepEqual(f.calls,[]);
  await f.preview();
  assert.equal(f.row().approved_at,null);
  await assert.rejects(f.apply());
  assert.deepEqual(await f.approve(),{...Object.fromEntries(Object.entries(f.intent).filter(([k])=>k!=='title')),state:'approved'});
  assert.equal(f.row().approved_at,600);
  assert.equal(f.row().consumed_at,null);
  assert.equal((await f.apply()).state,'verified');assert.equal(f.title(),'Changed draft');
  assert.equal(f.row().consumed_at,600);
  const restore={...f.intent,request_id:'request-restore01',title:'Original draft'};
  await f.preview(restore);await assert.rejects(f.apply(restore));
  await f.approve(restore);assert.equal((await f.apply(restore)).state,'verified');
  assert.equal(f.title(),'Original draft');assert.equal(f.status(),'draft');assert.equal(f.content(),'unchanged content');
  assert.deepEqual(f.calls,['preview','owner','apply','read','preview','owner','apply','read']);
  const stored=JSON.stringify(f.db.prepare('SELECT * FROM central_draft_title_intents').all());
  assert.ok(!stored.includes('Original draft')&&!stored.includes('Changed draft'));
});

test('wrong title, target, identity, owner session and missing write grant cannot approve',async t=>{
  const f=await setup(t);await f.preview();
  for(const patch of [{title:'Different draft'},{origin:'https://other.example.org'},{post_id:24},{site_id:'other-site'},{subject:'other-owner'},{tenant_id:'other-tenant'},{request_id:'request-other0001'},{approve:true}])await assert.rejects(f.approve({...f.intent,...patch}));
  assert.deepEqual(f.calls,['preview']);
  await assert.rejects(f.approve(f.intent,{fixture:true}));assert.equal(f.row().approved_at,null);
  f.db.exec('UPDATE central_site_grants SET write_granted=0');await assert.rejects(f.approve());
  assert.equal(f.row().approved_at,null);await assert.rejects(f.apply());assert.equal(f.title(),'Original draft');
});

test('proof must bind fresh owner approval to the exact preview, without additional fields',async t=>{
  const f=await setup(t);await f.preview();
  for(const patch of [{administrator_approved:false},{snapshot:'f'.repeat(64)},{title_mac:'f'.repeat(64)},{expires_at:901},{verified_at:599},{verified_at:601},{verified_at:600.5},{subject:'foreign'},{title:'extra'},{site_id:'wrong-site'}]){
    f.transform(proof=>({...proof,...patch}));await assert.rejects(f.approve());assert.equal(f.row().approved_at,null);
  }
  f.transform(()=>{throw Error('private fixture details');});await assert.rejects(f.approve(),{message:'Private draft action unavailable'});
  assert.equal(f.row().approved_at,null);assert.ok(!f.calls.includes('apply'));
});

test('revocation or changed preview during owner verification fails atomically',async t=>{
  const f=await setup(t);await f.preview();
  f.transform(proof=>{f.db.exec("UPDATE central_identity_links SET revoked_at='test'");return proof;});
  await assert.rejects(f.approve());assert.equal(f.row().approved_at,null);
  f.db.exec('UPDATE central_identity_links SET revoked_at=NULL');
  f.transform(proof=>{f.db.prepare('UPDATE central_draft_title_intents SET snapshot=?').run('f'.repeat(64));return proof;});
  await assert.rejects(f.approve());assert.equal(f.row().approved_at,null);
  f.transform(proof=>{f.db.exec('UPDATE central_draft_title_intents SET expires_at=899');return proof;});
  await assert.rejects(f.approve());assert.equal(f.row().approved_at,null);
  assert.ok(!f.calls.includes('apply'));
});

test('concurrent approval, replay and consumption remain one-use',async t=>{
  const f=await setup(t);await f.preview();
  const approvals=await Promise.allSettled([f.approve(),f.approve()]);
  assert.equal(approvals.filter(r=>r.status==='fulfilled').length,1);
  await assert.rejects(f.approve());
  const applies=await Promise.allSettled([f.apply(),f.apply()]);
  assert.equal(applies.filter(r=>r.status==='fulfilled').length,1);assert.equal(f.calls.filter(c=>c==='apply').length,1);
  await assert.rejects(f.approve());await assert.rejects(f.apply());
});

test('expired preview, expired consent window and invalid clock fail closed',async t=>{
  const f=await setup(t);await f.preview();
  f.transform(proof=>{f.tick(6000);return proof;});await assert.rejects(f.approve());assert.equal(f.row().approved_at,null);
  f.tick(301000);await assert.rejects(f.approve());assert.equal(f.row().approved_at,null);
  assert.throws(()=>createDraftTitleApproval({...f.config,verifyOwner:undefined}));
  const invalid=createDraftTitleApproval({...f.config,now:()=>NaN,verifyOwner:()=>{throw Error('must not call');}});
  await assert.rejects(invalid.approve(f.intent,f.ownerSession));
});

test('stale draft state, status changes and wrong readback are not verified; no blind retry',async t=>{
  const f=await setup(t);await f.preview();await f.approve();f.changeStatus('publish');
  await assert.rejects(f.apply());assert.equal(f.title(),'Original draft');
  await assert.rejects(f.apply());assert.equal(f.calls.filter(c=>c==='apply').length,1);
  // A possibly dispatched write locks the object, even under a new intent.
  f.changeStatus('draft');const next={...f.intent,request_id:'request-second01'};
  await f.preview(next);await f.approve(next);await assert.rejects(f.apply(next));
  assert.equal(f.calls.filter(c=>c==='apply').length,1);
  assert.equal(f.db.prepare('SELECT count(*) n FROM central_draft_title_locks').get().n,1);
  // Independent fixture: verify wrong readback without clearing an unknown claim.
  const g=await setup(t);await g.preview();await g.approve();const read=g.site.readDraftTitle;
  g.site.readDraftTitle=async i=>({...await read(i),title:'wrong readback'});
  await assert.rejects(g.apply());await assert.rejects(g.apply());
  assert.equal(g.calls.filter(c=>c==='apply').length,1);
});
