import test from 'node:test';
import assert from 'node:assert/strict';
import { DatabaseSync } from 'node:sqlite';
import { readFileSync } from 'node:fs';
import { createHash } from 'node:crypto';
import { createPortablePairing } from '../src/portable-pairing.mjs';
import { createSqliteReadRegistry } from '../src/sqlite-read-registry.mjs';
import { loadAuthorizedSitesPage } from '../src/registry.mjs';

const schema = readFileSync(new URL('../schema.sql',import.meta.url),'utf8');
const ACTOR = Object.freeze({verified:true,tenantId:'tenant-one',subject:'123456789',scopes:['sites:read']});
const OTHER = Object.freeze({...ACTOR,subject:'987654321'});
const NOW = 1800000000;
function fixture() {
  const db=new DatabaseSync(':memory:');db.exec(schema);
  db.prepare("INSERT INTO central_identity_links(provider,provider_subject,tenant_id,subject,status,approved_at) VALUES ('github',?,?,?,'active','fixture')").run(ACTOR.subject,ACTOR.tenantId,ACTOR.subject);
  let transform=proof=>proof;
  let calls=0;
  const pairing=createPortablePairing({db,now:()=>NOW,verifyOwner:async(binding,signal)=>{
    ++calls;signal.throwIfAborted();
    return transform({...binding,administrator_approved:true,origin_verified:true,read_verified:true,
      environment:'staging',scope:'wpconnector:read',verified_at:NOW});
  }});
  const registry=createSqliteReadRegistry(db);
  return {db,pairing,registry,calls:()=>calls,transform:fn=>{transform=fn;},
    sites:async()=> (await loadAuthorizedSitesPage(registry,ACTOR)).sites};
}
const completion=({site_id,origin,secret})=>({site_id,origin,secret});
test('one private enrollment authority registers distinct sites; installation alone is not permission',async t=>{
  const f=fixture();t.after(()=>f.db.close());
  for(const origin of ['https://alpha.example.com','https://bravo.example.com']){
    const reserved=await f.pairing.reserve(ACTOR,{origin});
    const stored=f.db.prepare('SELECT secret_hash,expires_at FROM central_pairing_challenges WHERE site_id=?').get(reserved.site_id);
    assert.equal(stored.secret_hash,createHash('sha256').update(reserved.secret).digest('hex'));
    assert.notEqual(stored.secret_hash,reserved.secret);
    assert.equal(stored.expires_at,NOW+300);
    assert.ok(!(await f.sites()).some(s=>s.site_id===reserved.site_id));
    await assert.rejects(f.pairing.reserve(ACTOR,{origin}));
    await assert.rejects(f.pairing.complete(OTHER,completion(reserved)));
    const actual=await f.pairing.complete(ACTOR,completion(reserved));
    assert.deepEqual(actual,{site_id:reserved.site_id,site_url:origin,access:'read'});
    const grant=f.db.prepare('SELECT read_granted,write_granted FROM central_site_grants WHERE site_id=?').get(reserved.site_id);
    assert.equal(grant.read_granted,1);assert.equal(grant.write_granted,0);
    assert.equal(f.db.prepare('SELECT consumed_at FROM central_pairing_challenges WHERE site_id=?').get(reserved.site_id).consumed_at,NOW);
    await assert.rejects(f.pairing.complete(ACTOR,completion(reserved)));
  }
  assert.deepEqual((await f.sites()).map(x=>x.site_url).sort(),['https://alpha.example.com','https://bravo.example.com']);
  assert.equal(f.calls(),2);
  await assert.rejects(f.pairing.reserve(OTHER,{origin:'https://other.example.com'}));
  assert.equal(f.db.prepare('SELECT count(*) AS n FROM central_sites').get().n,2);
});

test('failed ownership, wrong origin, production proof and stale membership never activate',async t=>{
  const f=fixture();t.after(()=>f.db.close());
  const p=await f.pairing.reserve(ACTOR,{origin:'https://alpha.example.com'});
  await assert.rejects(f.pairing.complete(ACTOR,{...completion(p),origin:'https://other.example.com'}));
  assert.equal(f.calls(),0);
  for(const patch of [{administrator_approved:false},{origin_verified:false},{read_verified:false},{environment:'production'},{scope:'wpconnector:write'},{verified_at:NOW-1},{subject:OTHER.subject}]){
    f.transform(proof=>({...proof,...patch}));
    await assert.rejects(f.pairing.complete(ACTOR,completion(p)));
    assert.equal((await f.sites()).length,0);
    assert.equal(f.db.prepare('SELECT count(*) AS n FROM central_site_grants').get().n,0);
  }
  f.transform(proof=>{
    f.db.prepare("UPDATE central_identity_links SET revoked_at='fixture'").run();
    return proof;
  });
  await assert.rejects(f.pairing.complete(ACTOR,completion(p)));
  assert.equal(f.db.prepare('SELECT count(*) AS n FROM central_site_grants').get().n,0);
  assert.equal(f.db.prepare('SELECT consumed_at FROM central_pairing_challenges').get().consumed_at,null);
});

test('real SQLite failure between grant and activation rolls back all three writes',async t=>{
  const f=fixture();t.after(()=>f.db.close());
  const p=await f.pairing.reserve(ACTOR,{origin:'https://alpha.example.com'});
  f.db.exec("CREATE TRIGGER fixture_stop BEFORE UPDATE ON central_sites BEGIN SELECT RAISE(ABORT,'synthetic write failure'); END;");
  await assert.rejects(f.pairing.complete(ACTOR,completion(p)));
  assert.equal(f.db.prepare('SELECT count(*) AS n FROM central_site_grants').get().n,0);
  assert.equal(f.db.prepare('SELECT status FROM central_sites').get().status,'pending');
  assert.equal(f.db.prepare('SELECT consumed_at FROM central_pairing_challenges').get().consumed_at,null);
  f.db.exec('DROP TRIGGER fixture_stop');
  const outcomes=await Promise.allSettled([f.pairing.complete(ACTOR,completion(p)),f.pairing.complete(ACTOR,completion(p))]);
  assert.equal(outcomes.filter(x=>x.status==='fulfilled').length,1);
  assert.equal(outcomes.filter(x=>x.status==='rejected').length,1);
  assert.equal(f.db.prepare('SELECT count(*) AS n FROM central_site_grants').get().n,1);
  assert.equal((await f.sites()).length,1);
});

test('zero-row completion also rolls back instead of leaving a grant',async t=>{
  const f=fixture();t.after(()=>f.db.close());
  const p=await f.pairing.reserve(ACTOR,{origin:'https://alpha.example.com'});
  f.db.exec("CREATE TRIGGER fixture_skip BEFORE UPDATE ON central_pairing_challenges BEGIN SELECT RAISE(IGNORE); END;");
  await assert.rejects(f.pairing.complete(ACTOR,completion(p)));
  assert.equal(f.db.prepare('SELECT count(*) AS n FROM central_site_grants').get().n,0);
  assert.equal(f.db.prepare('SELECT status FROM central_sites').get().status,'pending');
  assert.equal(f.db.prepare('SELECT consumed_at FROM central_pairing_challenges').get().consumed_at,null);
  f.db.exec('DROP TRIGGER fixture_skip');
  assert.equal((await f.pairing.complete(ACTOR,completion(p))).access,'read');
});
