import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { Miniflare,convertV4MiniflareOptions } from 'miniflare';
import { createOutboundReadQueue } from './src/outbound-read-queue.mjs';
import { OUTBOUND_ACTION,OUTBOUND_AUDIENCE } from './src/outbound-read-protocol.mjs';

const mf=new Miniflare(await convertV4MiniflareOptions({host:'127.0.0.1',port:0,workers:[{
  name:'outbound-queue-test',modules:true,script:'export default {fetch(){return new Response(null,{status:404})}}',
  d1Databases:{DB:'outbound-queue-fixture'},
}]}));
try {
  const db=await mf.getD1Database('DB','outbound-queue-test');
  const base=(await readFile(new URL('./schema.sql',import.meta.url),'utf8')).split(/\r?\n/).filter(x=>!x.trimStart().startsWith('--')).join('\n').split(';').map(x=>x.trim()).filter(x=>x&&!x.startsWith('PRAGMA'));
  const migration=(await readFile(new URL('./schema-outbound-read.sql',import.meta.url),'utf8')).split('-- @statement');
  for(const sql of [...base,...migration])await db.prepare(sql.trim()).run();
  const keys=await crypto.subtle.generateKey('Ed25519',true,['sign','verify']);
  const signer=await crypto.subtle.generateKey('Ed25519',false,['sign','verify']);
  const cipher=await crypto.subtle.generateKey({name:'AES-GCM',length:256},false,['encrypt','decrypt']);
  let t=1720000000;
  const q=createOutboundReadQueue({db,jobKey:signer.privateKey,resultKey:cipher,now:()=>t});
  const run=(s,...a)=>db.prepare(s).bind(...a).run();
  const get=(s,...a)=>db.prepare(s).bind(...a).first();
  const pk=(await crypto.subtle.exportKey('jwk',keys.publicKey)).x;
  const actor={verified:true,tenantId:'tenant-one',subject:'12345',scopes:['sites:read']};
  const site='site-fixture', origin='https://fixture.example.org', grant='a'.repeat(32);
  await run("INSERT INTO central_sites(id,tenant_id,canonical_origin,status,origin_verified) VALUES(?,?,?,'active',1)",site,actor.tenantId,origin);
  await run("INSERT INTO central_site_grants(site_id,tenant_id,subject,read_granted) VALUES(?,?,?,1)",site,actor.tenantId,actor.subject);
  await run("INSERT INTO central_identity_links(provider,provider_subject,tenant_id,subject,status,approved_at) VALUES('github',?,?,?,'active',CURRENT_TIMESTAMP)",actor.subject,actor.tenantId,actor.subject);
  const bind=(g)=>run('INSERT INTO outbound_read_bindings VALUES(?,?,?,?,?,?,1)',g,actor.tenantId,site,actor.subject,origin,pk);
  const scope={aud:OUTBOUND_AUDIENCE,site:origin,grant};
  const sign=async(kind,payload,g=grant)=>{
    const text=JSON.stringify({...scope,grant:g,...payload,ts:t});
    const sig=await crypto.subtle.sign('Ed25519',keys.privateKey,new TextEncoder().encode('webactueel/wordpress-outbound-read/v1\n'+kind+'\n'+text));
    return [text,Buffer.from(sig).toString('base64url')];
  };
  const draft={fields:{blogname:'bounded test identity',blogdescription:'',WPLANG:'nl_NL',timezone_string:'Europe/Amsterdam'},fingerprint:'f'.repeat(64)};
  let next=0;
  const nonce=()=> (++next).toString(16).padStart(32,'0');
  await assert.rejects(q.enqueue(actor,site,OUTBOUND_ACTION)); // Registry grant alone is not enrollment.
  await bind(grant);
  await assert.rejects(q.enqueue(actor,site,'update_site'));
  await assert.rejects(q.enqueue({...actor,subject:'67890'},site,OUTBOUND_ACTION));
  const first=await q.enqueue(actor,site,OUTBOUND_ACTION);
  await assert.rejects(q.enqueue(actor,site,OUTBOUND_ACTION)); // one pending job
  const p1=await sign('poll',{nonce:nonce()});
  const candidates=await Promise.all(Array.from({length:5},()=>q.poll(grant,...p1)));
  assert.equal(candidates.filter(Boolean).length,1);
  const j1=JSON.parse(candidates.find(Boolean).body);
  assert.equal(j1.job,first);
  await assert.rejects(q.submit(grant,...await sign('result',{job:first,lease:j1.lease,nonce:nonce(),identity:{...draft,body:'forbidden'}})));
  assert.equal(await q.submit(grant,...await sign('result',{job:first,lease:'0'.repeat(32),nonce:nonce(),identity:draft})),false);
  const reply=await sign('result',{job:first,lease:j1.lease,nonce:nonce(),identity:draft});
  assert.equal(await q.submit(grant,...reply),true);
  assert.equal(await q.submit(grant,...reply),false);
  assert(!JSON.stringify(await get('SELECT ciphertext FROM outbound_read_jobs WHERE id=?',first)).includes('bounded test identity'));
  const reads=await Promise.all(Array.from({length:5},()=>q.take(actor,site,first)));
  assert.deepEqual(reads.filter(Boolean),[draft]);

  const second=await q.enqueue(actor,site,OUTBOUND_ACTION);
  const p2=JSON.parse((await q.poll(grant,...await sign('poll',{nonce:nonce()}))).body);
  await run('UPDATE central_site_grants SET read_granted=0 WHERE site_id=?',site);
  await run('UPDATE central_site_grants SET read_granted=1 WHERE site_id=?',site);
  await assert.rejects(q.submit(grant,...await sign('result',{job:second,lease:p2.lease,nonce:nonce(),identity:draft})));
  assert.equal(await q.take(actor,site,second),null);
  await assert.rejects(run('UPDATE outbound_read_bindings SET active=1 WHERE id=?',grant));
  const newGrant='b'.repeat(32);
  await bind(newGrant);
  const third=await q.enqueue(actor,site,OUTBOUND_ACTION);
  const job3=JSON.parse((await q.poll(newGrant,...await sign('poll',{nonce:nonce()},newGrant))).body);
  assert.equal(await q.submit(newGrant,...await sign('result',{job:third,lease:job3.lease,nonce:nonce(),identity:draft},newGrant)),true);
  await run("UPDATE central_identity_links SET status='pending' WHERE subject=?",actor.subject);
  assert.equal(await get('SELECT count(*) AS n FROM outbound_read_jobs').then(x=>x.n),0);
  await assert.rejects(q.take(actor,site,third));
  await run("UPDATE central_identity_links SET status='active' WHERE subject=?",actor.subject);
  await assert.rejects(q.enqueue(actor,site,OUTBOUND_ACTION));
  const g4='c'.repeat(32);await bind(g4);
  const expiring=await q.enqueue(actor,site,OUTBOUND_ACTION);
  const e=JSON.parse((await q.poll(g4,...await sign('poll',{nonce:nonce()},g4))).body);
  t+=26;
  assert.equal(await q.submit(g4,...await sign('result',{job:expiring,lease:e.lease,nonce:nonce(),identity:draft},g4)),false);
  const renewed=JSON.parse((await q.poll(g4,...await sign('poll',{nonce:nonce()},g4))).body);
  assert.notEqual(renewed.lease,e.lease);
  t+=120;
  await q.purgeExpired();
  assert.equal((await get('SELECT count(*) AS n FROM outbound_read_jobs')).n,0);
  assert.equal((await get('SELECT count(*) AS n FROM outbound_read_receipts')).n,0);
  await run("UPDATE central_sites SET status='suspended' WHERE id=?",site);
  await assert.rejects(q.poll(g4,...await sign('poll',{nonce:nonce()},g4)));
  console.log('PASS: D1 queue, encrypted result, concurrent one-use claim/disclosure, stale lease, independent real registry revocation paths.');
} finally {
  await mf.dispose();
}
