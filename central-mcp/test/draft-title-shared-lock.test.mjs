import test from 'node:test';
import assert from 'node:assert/strict';
import {DatabaseSync} from 'node:sqlite';
import {readFileSync} from 'node:fs';
import {createHash} from 'node:crypto';
import {createDraftTitleBroker} from '../src/draft-title-broker.mjs';
import {createDirectDraftTitleBroker} from '../src/direct-draft-title-broker.mjs';
import {releaseDraftTitleLock} from '../src/draft-title-lock.mjs';

const NOW=1800000000,origin='https://example.org';
const id=(site='site-first',request='request-manual-01',tenant='tenant-first',subject='owner-first')=>
  ({tenant_id:tenant,subject,site_id:site,origin,post_id:23,request_id:request});
const alias=request=>id('site-alias',request,'tenant-alias','owner-alias');
const pause=()=>{
  let enter,release;
  const entered=new Promise(r=>enter=r),waiting=new Promise(r=>release=r);
  return {entered,release,wait:async()=>{enter();await waiting;}};
};

async function fixture(t,reverse=false){
  const db=new DatabaseSync(':memory:');t.after(()=>db.close());
  for(const f of ['schema.sql',...(reverse?['schema-direct-draft-title.sql','schema-draft-title.sql']:['schema-draft-title.sql','schema-direct-draft-title.sql'])])
    db.exec(readFileSync(new URL('../'+f,import.meta.url),'utf8'));
  for(const i of [id(),alias('request-alias-01')]){
    db.prepare("INSERT INTO central_sites(id,tenant_id,canonical_origin,status,origin_verified) VALUES (?,?,?,'active',1)").run(i.site_id,i.tenant_id,origin);
    db.prepare("INSERT INTO central_identity_links(provider,provider_subject,tenant_id,subject,status,approved_at) VALUES ('github',?,?,?,'active','fixture')").run(i.subject,i.tenant_id,i.subject);
    db.prepare('INSERT INTO central_site_grants(site_id,tenant_id,subject,read_granted,write_granted) VALUES (?,?,?,1,1)').run(i.site_id,i.tenant_id,i.subject);
    db.prepare('INSERT INTO central_direct_draft_title_grants(grant_id,tenant_id,subject,site_id,origin,post_id,approved_at,expires_at) VALUES (?,?,?,?,?,?,?,?)').run('grant-'+i.site_id,i.tenant_id,i.subject,i.site_id,origin,i.post_id,NOW-1,NOW+3600);
  }
  const registry={prepare(sql){const stmt=db.prepare(sql);return {bind(...args){return {
    async first(){return stmt.get(...args);},
    async run(){return {success:true,meta:stmt.run(...args)};}
  };}};}};
  let title='Original',beforeManual=async()=>{},beforeDirect=async()=>{},prepareDirect=async()=>{};
  const calls=[],snapshot=()=>createHash('sha256').update(title).digest('hex');
  const echo=i=>({...i,type:'post',status:'draft'});
  const key=await crypto.subtle.generateKey({name:'HMAC',hash:'SHA-256',length:256},false,['sign']);
  const site={
    async previewDraftTitle(i){return {...echo(i),snapshot:snapshot()};},
    async applyDraftTitle({title:next,snapshot:expected,...i}){calls.push('manual');await beforeManual();assert.equal(expected,snapshot());title=next;return echo(i);},
    async readDraftTitle(i){return {...echo(i),title};}
  };
  const manual=createDraftTitleBroker({registry,origin,titleKey:key,site,now:()=>NOW*1000});
  const direct=createDirectDraftTitleBroker({registry,titleKey:key,now:()=>NOW*1000,resolveSite:async()=>{
    return {
      async prepareDraftTitle(i){await prepareDirect();return {...echo(i),snapshot:snapshot(),recovery_id:'backup-'+i.request_id};},
      async applyDraftTitle({title:next,snapshot:expected,recovery_id,...i}){calls.push('direct');await beforeDirect();assert.equal(expected,snapshot());title=next;return echo(i);},
      async readDraftTitle(i){return {...echo(i),title};}
    };
  }});
  const approve=async(i=id(),next='Manual')=>{
    const input={...i,title:next,mode:'preview'};
    await manual.draftTitle(input);
    db.prepare('UPDATE central_draft_title_intents SET approved_at=? WHERE request_id=?').run(NOW,i.request_id);
    return {...input,mode:'apply'};
  };
  return {db,registry,manual,direct,approve,calls,title:()=>title,
    locks:()=>db.prepare('SELECT * FROM central_draft_title_locks').all(),
    onManual:fn=>beforeManual=fn,onDirect:fn=>beforeDirect=fn,onPrepare:fn=>prepareDirect=fn};
}

test('manual in-flight excludes direct across different registry site IDs sharing one origin',async t=>{
  const f=await fixture(t);const input=await f.approve(),p=pause();f.onManual(p.wait);
  const writing=f.manual.draftTitle(input);await p.entered;
  try{
    await assert.rejects(f.direct.directDraftTitle({...alias('request-direct-01'),title:'Direct'}));
    assert.deepEqual(f.calls,['manual']);assert.equal(f.locks()[0].lane,'manual');
  }finally{p.release();}
  assert.equal((await writing).state,'verified');assert.equal(f.locks().length,0);
  assert.equal((await f.direct.directDraftTitle({...alias('request-direct-02'),title:'Restored'})).state,'verified');
  assert.equal(f.title(),'Restored');assert.equal(f.locks().length,0);
});

test('direct in-flight excludes manual without consuming its approval; both schema orders work',async t=>{
  const f=await fixture(t,true),input=await f.approve(),p=pause();f.onDirect(p.wait);
  const writing=f.direct.directDraftTitle({...alias('request-direct-01'),title:'Original'});await p.entered;
  try{
    await assert.rejects(f.manual.draftTitle(input));
    assert.equal(f.db.prepare('SELECT consumed_at FROM central_draft_title_intents').get().consumed_at,null);
    assert.equal(f.locks()[0].lane,'direct');
  }finally{p.release();}
  assert.equal((await writing).state,'verified');assert.equal(f.locks().length,0);
  assert.equal((await f.manual.draftTitle(input)).state,'verified');
  assert.equal(f.title(),'Manual');assert.equal(f.locks().length,0);
});

test('unknown manual outcome blocks new direct and manual requests; wrong owner cannot clear it',async t=>{
  const f=await fixture(t);f.onManual(async()=>{throw Error('lost native reply');});
  await assert.rejects(f.manual.draftTitle(await f.approve()));
  assert.equal(f.locks()[0].lane,'manual');
  await assert.rejects(f.direct.directDraftTitle({...alias('request-direct-01'),title:'Direct'}));
  await assert.rejects(f.manual.draftTitle(await f.approve(id('site-first','request-manual-02'))));
  await assert.rejects(releaseDraftTitleLock(f.registry,alias('request-manual-01'),'manual',NOW));
  assert.equal(f.locks().length,1);assert.deepEqual(f.calls,['manual']);
});

test('unknown direct outcome excludes manual; known pre-dispatch failure releases only its lock',async t=>{
  const f=await fixture(t);f.onPrepare(async()=>{throw Error('no verified backup');});
  await assert.rejects(f.direct.directDraftTitle({...alias('request-direct-01'),title:'Direct'}));
  assert.equal(f.locks().length,0);assert.deepEqual(f.calls,[]);
  assert.equal((await f.manual.draftTitle(await f.approve())).state,'verified');
  f.onPrepare(async()=>{});f.onDirect(async()=>{throw Error('lost native reply');});
  await assert.rejects(f.direct.directDraftTitle({...alias('request-direct-02'),title:'Direct'}));
  assert.equal(f.locks()[0].lane,'direct');
  await assert.rejects(f.manual.draftTitle(await f.approve(id('site-first','request-manual-02'))));
  assert.deepEqual(f.calls,['manual','direct']);assert.equal(f.locks().length,1);
});
