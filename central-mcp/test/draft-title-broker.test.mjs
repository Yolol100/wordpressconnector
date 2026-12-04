import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {DatabaseSync} from 'node:sqlite';
import test from 'node:test';
import {createDraftTitleBroker} from '../src/draft-title-broker.mjs';
import {delegateDraftTitle} from '../src/draft-title-delegation.mjs';

async function setup(t) {
  const db=new DatabaseSync(':memory:');t.after(()=>db.close());
  for(const file of ['schema.sql','schema-draft-title.sql']) db.exec(readFileSync(new URL('../'+file,import.meta.url),'utf8'));
  db.exec(`INSERT INTO central_sites (id,tenant_id,canonical_origin,status,origin_verified)
      VALUES ('site','tenant','https://example.org','active',1);
    INSERT INTO central_site_grants (site_id,tenant_id,subject,read_granted,write_granted)
      VALUES ('site','tenant','owner',1,1);
    INSERT INTO central_identity_links (provider,provider_subject,tenant_id,subject,status,approved_at)
      VALUES ('github','owner','tenant','owner','active',CURRENT_TIMESTAMP);`);
  const registry={prepare(sql){const s=db.prepare(sql);return {bind(...a){return {
    async first(){return s.get(...a);},
    async run(){return {success:true,meta:s.run(...a)};},
    async all(){return {success:true,results:s.all(...a)};},
  };}};}};
  const ident={tenant_id:'tenant',subject:'owner',site_id:'site',origin:'https://example.org',post_id:23,request_id:'request-test0001'};
  const snapshot='a'.repeat(64);
  const calls=[];
  let title='old title', status='draft', now=600_000, state=snapshot;
  const site={
    async previewDraftTitle(i){calls.push('preview');return {...i,type:'post',status,snapshot:state};},
    async applyDraftTitle({title:next,snapshot:before,...i}){
      calls.push('apply');
      if(before!==state || status!=='draft') throw new Error('stale preview');
      title=next;return {...i,type:'post',status};
    },
    async readDraftTitle(i){calls.push('read');return {...i,type:'post',status,title};},
  };
  const titleKey=await crypto.subtle.generateKey({name:'HMAC',hash:'SHA-256',length:256},false,['sign']);
  const broker=createDraftTitleBroker({registry,origin:ident.origin,titleKey,site,now:()=>now});
  const preview={...ident,mode:'preview',title:'New test title'};
  const apply={...preview,mode:'apply'};
  return {db,site,ident,calls,registry,broker,preview,apply,setStatus:v=>status=v,setState:v=>state=v,
    tick:()=>now+=301_000,approve:()=>db.exec('UPDATE central_draft_title_intents SET approved_at=600')};
}

test('real SQL, gateway through private broker, preview and verified readback',async t=>{
  const f=await setup(t);
  const env={SITE_DRAFT_TITLE_ENABLED:'1',SITE_DRAFT_TITLE_ORIGIN:f.ident.origin,
    SITE_DRAFT_TITLE_BROKER:f.broker,REGISTRY:f.registry};
  const actor={verified:true,tenantId:'tenant',subject:'owner',scopes:['sites:read','sites:draft-title']};
  const {tenant_id,subject,origin,...args}=f.preview;
  assert.equal((await delegateDraftTitle(env,actor,args)).state,'preview');
  assert.ok(!JSON.stringify(f.db.prepare('SELECT * FROM central_draft_title_intents').get()).includes(f.preview.title));
  f.approve();
  assert.deepEqual(await delegateDraftTitle(env,actor,{...args,mode:'apply'}),{
    state:'verified',post_id:23,request_id:f.ident.request_id});
  assert.deepEqual(f.calls,['preview','apply','read']);
});

test('no approval, wrong title or expired approval do not dispatch',async t=>{
  const f=await setup(t);
  await f.broker.draftTitle(f.preview);
  await assert.rejects(f.broker.draftTitle(f.apply));
  f.approve();
  await assert.rejects(f.broker.draftTitle({...f.apply,title:'Another title'}));
  f.tick();
  await assert.rejects(f.broker.draftTitle(f.apply));
  assert.deepEqual(f.calls,['preview']);
});

test('concurrent duplicates can consume an approval only once',async t=>{
  const f=await setup(t);
  await f.broker.draftTitle(f.preview);
  await assert.rejects(f.broker.draftTitle(f.preview));
  f.approve();
  const r=await Promise.allSettled([f.broker.draftTitle(f.apply),f.broker.draftTitle(f.apply)]);
  assert.equal(r.filter(x=>x.status==='fulfilled').length,1);
  assert.equal(f.calls.filter(x=>x==='apply').length,1);
});

test('a revoked write grant prevents apply even while read remains permitted',async t=>{
  const f=await setup(t);
  await f.broker.draftTitle(f.preview);
  f.approve();f.db.exec('UPDATE central_site_grants SET write_granted=0');
  await assert.rejects(f.broker.draftTitle(f.apply));
  assert.deepEqual(f.calls,['preview']);
});

test('non-draft preview and runtime stale-state rejection never become success',async t=>{
  const f=await setup(t);
  f.setStatus('publish');
  await assert.rejects(f.broker.draftTitle(f.preview));
  f.setStatus('draft');
  await f.broker.draftTitle(f.preview);
  f.approve();f.setState('b'.repeat(64));
  await assert.rejects(f.broker.draftTitle(f.apply));
  await assert.rejects(f.broker.draftTitle(f.apply));
  assert.deepEqual(f.calls,['preview','preview','apply']);
});

test('mismatched independent readback is not success or automatically retried',async t=>{
  const f=await setup(t);
  const read=f.site.readDraftTitle;
  f.site.readDraftTitle=async input=>({...await read(input),title:'unexpected'});
  await f.broker.draftTitle(f.preview);f.approve();
  await assert.rejects(f.broker.draftTitle(f.apply));
  await assert.rejects(f.broker.draftTitle(f.apply));
  assert.deepEqual(f.calls,['preview','apply','read']);
});

test('private broker rejects other origins, inputs and identities before native I/O',async t=>{
  const f=await setup(t);
  for(const change of [{origin:'https://other.org'},{subject:'other'},{site_id:'other'},{status:'draft'},{title:'<x>'}]){
    await assert.rejects(f.broker.draftTitle({...f.preview,...change}));
  }
  assert.deepEqual(f.calls,[]);
});
