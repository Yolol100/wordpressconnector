import test from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {DatabaseSync} from 'node:sqlite';
import {loadAuthorizedSites,loadAuthorizedSite,loadAuthorizedSiteRead,loadAuthorizedSitesPage} from '../src/registry.mjs';
import {executeDelegatedRead} from '../src/read-delegation.mjs';
import {AccessDenied} from '../src/site-policy.mjs';

const actor = {verified: true, tenantId: 'team-webactueel', subject: '12345678', scopes: ['sites:read']};
const row = {
  id: 'site-acdrive', tenant_id: actor.tenantId,
  canonical_origin: 'https://acdrive.concept-webactueel-7.com', label: 'ACDrive',
  status: 'active', origin_verified: 1, revoked_at: null,
  subject: actor.subject, read_granted: 1, write_granted: 0, grant_revoked_at: null,
};

test('queries only the exact tenant and subject in D1 using bind parameters', async () => {
  const calls = [];
  const db = {
    prepare(sql) {
      assert.match(sql, /s\.tenant_id = \? AND g\.subject = \?/);
      return {bind(...params) {calls.push(params); return {async all(){ return {results:[row]}; }}; }};
    },
  };
  const result = await loadAuthorizedSites(db, actor);
  assert.deepEqual(calls, [[actor.tenantId, actor.subject]]);
  assert.deepEqual(result, [{site_id: row.id, site_url:row.canonical_origin, label:row.label,access:'read'}]);
});

test('does not query the database without a verified OAuth principal', async () => {
  let queried = false;
  const db = {prepare() { queried = true; throw new Error('not allowed'); }};
  await assert.rejects(loadAuthorizedSites(db, {...actor, verified: false}), AccessDenied);
  await assert.rejects(loadAuthorizedSites(db, {...actor, scopes: []}), AccessDenied);
  assert.equal(queried, false);
});

test('fails closed when D1 is missing or returns invalid rows', async () => {
  await assert.rejects(loadAuthorizedSites(null, actor), AccessDenied);
  const db = {prepare(){return{bind(){return{async all(){return {results:{}};}};}};}};
  await assert.rejects(loadAuthorizedSites(db, actor), AccessDenied);
});

test('omits unapproved, revoked, other-tenant, and other-user site rows', async () => {
  const db = {prepare(){return{bind(){return{async all(){return {results:[
    row,
    {...row,id:'other',tenant_id:'other-tenant'},
    {...row,id:'other-user',subject:'user-other'},
    {...row,id:'revoked',grant_revoked_at:'now'},
    {...row,id:'unverified',origin_verified:0},
  ]};}};}};}};
  const visible = await loadAuthorizedSites(db, actor);
  assert.deepEqual(visible.map(x=>x.site_id),['site-acdrive']);
});


test('filters ineligible site grants before the registry limit', async () => {
  const sqlite = new DatabaseSync(':memory:');
  try {
    sqlite.exec(readFileSync(new URL('../schema.sql', import.meta.url), 'utf8'));
    sqlite.prepare(
      `INSERT INTO central_identity_links (provider, provider_subject, tenant_id, subject, status, approved_at)
       VALUES ('github', ?, ?, ?, 'active', CURRENT_TIMESTAMP)`
    ).run(actor.subject, actor.tenantId, actor.subject);
    const insertSite = sqlite.prepare(
      'INSERT INTO central_sites (id, tenant_id, canonical_origin, status, origin_verified) VALUES (?, ?, ?, ?, ?)');
    const insertGrant = sqlite.prepare(
      'INSERT INTO central_site_grants (site_id, tenant_id, subject, read_granted) VALUES (?, ?, ?, ?)');
    // 102 earlier records are deliberately ineligible for different reasons.
    // They must not consume the LIMIT and hide a later approved website.
    for (let i = 0; i < 102; i++) {
      const id = 'a-site-' + String(i).padStart(3, '0');
      const category = i % 3;
      insertSite.run(
        id,
        actor.tenantId,
        'https://' + id + '.example.com',
        category === 0 ? 'pending' : 'active',
        category === 1 ? 0 : 1
      );
      insertGrant.run(id, actor.tenantId, actor.subject, category === 2 ? 0 : 1);
    }
    insertSite.run('z-approved', actor.tenantId, 'https://approved.example.com', 'active', 1);
    insertGrant.run('z-approved', actor.tenantId, actor.subject, 1);

    const db = {
      prepare(sql) {
        return {
          bind(...params) {
            return {
              async all() {
                return {results: sqlite.prepare(sql).all(...params)};
              },
            };
          },
        };
      },
    };

    assert.deepEqual(
      (await loadAuthorizedSites(db, actor)).map(site => site.site_id),
      ['z-approved']
    );

    sqlite.prepare('UPDATE central_site_grants SET revoked_at = ? WHERE site_id = ?')
      .run('2026-12-01T00:00:00Z', 'z-approved');
    assert.deepEqual(await loadAuthorizedSites(db, actor), []);
  } finally {
    sqlite.close();
  }
});


test('requires live administrator-enrolled GitHub membership for each registry read', async () => {
  const sqlite = new DatabaseSync(':memory:');
  try {
    const schema = readFileSync(new URL('../schema.sql', import.meta.url), 'utf8');
    sqlite.exec(schema);
    sqlite.exec(schema); // The schema must be safely repeatable.
    sqlite.prepare(
      `INSERT INTO central_sites (id, tenant_id, canonical_origin, status, origin_verified)
       VALUES ('site-approved', ?, 'https://approved.example.com', 'active', 1)`
    ).run(actor.tenantId);
    sqlite.prepare(
      `INSERT INTO central_site_grants (site_id, tenant_id, subject, read_granted)
       VALUES ('site-approved', ?, ?, 1)`
    ).run(actor.tenantId, actor.subject);
    const db = {prepare(sql) {
      return {bind(...params) {
        return {async all() { return {results: sqlite.prepare(sql).all(...params)}; }};
      }};
    }};
    const addIdentity = sqlite.prepare(
      `INSERT INTO central_identity_links (provider, provider_subject, tenant_id, subject, status, approved_at)
       VALUES ('github', ?, ?, ?, ?, ?)`
    );
    const visibleIds = async () => (await loadAuthorizedSites(db, actor)).map(site => site.site_id);

    // A still-valid OAuth identity and existing site grant are insufficient.
    assert.deepEqual(await visibleIds(), []);
    addIdentity.run(actor.subject, 'other-tenant', actor.subject, 'active', '2026-12-01');
    assert.deepEqual(await visibleIds(), []);
    addIdentity.run('87654321', actor.tenantId, actor.subject, 'active', '2026-12-01');
    assert.deepEqual(await visibleIds(), []);
    sqlite.prepare('DELETE FROM central_identity_links WHERE tenant_id = ?').run(actor.tenantId);
    addIdentity.run(actor.subject, actor.tenantId, actor.subject, 'pending', null);
    assert.deepEqual(await visibleIds(), []);
    sqlite.prepare("UPDATE central_identity_links SET status = 'active' WHERE tenant_id = ?").run(actor.tenantId);
    assert.deepEqual(await visibleIds(), []);
    sqlite.prepare('UPDATE central_identity_links SET approved_at = ? WHERE tenant_id = ?')
      .run('2026-12-01', actor.tenantId);
    assert.deepEqual(await visibleIds(), ['site-approved']);
    sqlite.prepare('UPDATE central_identity_links SET revoked_at = ? WHERE tenant_id = ?')
      .run('2026-12-01', actor.tenantId);
    assert.deepEqual(await visibleIds(), []);
    assert.deepEqual(await sqlite.prepare('PRAGMA foreign_key_check').all(), []);
  } finally {
    sqlite.close();
  }
});

test('registry rejects ambiguous, failed, oversized and non-scalar rows before listing or planning', async () => {
  const cases = [
    {success:false, results:[row]},
    {results:[row, {...row, canonical_origin:'https://other.example.com'}]},
    {results:[row, {...row, tenant_id:'other-tenant'}]},
    {results:[{...row, id:['site-acdrive']}]},
    {results:[{...row, subject:Number(actor.subject)}]},
    {results:[{...row, tenant_id:[actor.tenantId]}]},
    {results:[null]},
    {results:Array.from({length:101}, (_, i) => ({...row, id:'site-'+i}))},
  ];
  for (const response of cases) {
    const db = {prepare(){return{bind(){return{async all(){return response;}};}};}};
    await assert.rejects(loadAuthorizedSites(db, actor), AccessDenied);
  }
});

test('rejects invalid string identities before database access', async () => {
  let queries = 0;
  const db = {prepare(){queries++; throw new Error('must not query');}};
  for (const identity of [
    {...actor, subject:'../wrong'}, {...actor, tenantId:''},
    {...actor, subject:[actor.subject]}, {...actor, tenantId:[actor.tenantId]},
    {...actor, subject:actor.subject+' '.repeat(100)},
  ]) await assert.rejects(loadAuthorizedSites(db, identity), AccessDenied);
  assert.equal(queries, 0);
});

test('specific granted site remains readable beyond the bounded listing',async t=>{
  const sqlite=new DatabaseSync(':memory:');t.after(()=>sqlite.close());
  sqlite.exec(readFileSync(new URL('../schema.sql',import.meta.url),'utf8'));
  sqlite.prepare("INSERT INTO central_identity_links(provider,provider_subject,tenant_id,subject,status,approved_at) VALUES('github',?,?,?,'active',CURRENT_TIMESTAMP)").run(actor.subject,actor.tenantId,actor.subject);
  const insert=sqlite.prepare("INSERT INTO central_sites(id,tenant_id,canonical_origin,status,origin_verified) VALUES(?,?,?,'active',1)");
  const grant=sqlite.prepare('INSERT INTO central_site_grants(site_id,tenant_id,subject,read_granted) VALUES(?,?,?,1)');
  for(let i=0;i<105;i++){
    const id='site-'+String(i).padStart(3,'0');
    insert.run(id,actor.tenantId,'https://'+id+'.example.com');grant.run(id,actor.tenantId,actor.subject);
  }
  const calls=[];
  const db={prepare(query){return {bind(...args){return {async all(){
    const results=sqlite.prepare(query).all(...args);calls.push({args,rows:results.length});return {success:true,results};
  }};}};}};
  assert.equal((await loadAuthorizedSites(db,actor)).length,100);
  const siteId='site-104',origin='https://site-104.example.com';
  const {plan,origin:actualOrigin}=await loadAuthorizedSiteRead(db,actor,siteId,'site.identity.inspect');
  assert.equal(actualOrigin,origin);assert.equal(plan.site_id,siteId);assert.equal(plan.dry_run,true);assert.equal(plan.confirm,false);
  const broker={async fetch(req){
    const input=await req.json();assert.equal(input.site_id,siteId);assert.equal(input.origin,origin);
    return Response.json({ok:true,site_id:siteId,tenant_id:actor.tenantId,subject:actor.subject,origin,action:input.action,
      result:{fields:{WPLANG:'',blogname:'Fixture',blogdescription:'Synthetic',timezone_string:'UTC'},fingerprint:'a'.repeat(64)}});
  }};
  assert.equal((await executeDelegatedRead(db,broker,actor,siteId,'site.identity.inspect')).executed,true);
  assert.ok(calls.slice(1).every(c=>c.rows===1&&c.args.length===3&&c.args[2]===siteId));
  sqlite.prepare('UPDATE central_site_grants SET revoked_at=CURRENT_TIMESTAMP WHERE site_id=?').run(siteId);
  await assert.rejects(executeDelegatedRead(db,broker,actor,siteId,'site.identity.inspect'),AccessDenied);
});

test('exact site lookup rejects malformed, wrong-target and duplicate responses',async()=>{
  for(const response of [
    {success:false,results:[row]},
    {results:[{...row,id:'wrong-site'}]},
    {results:[row,row]},
    {results:[row,{...row,id:'other-site'}]},
    {results:[{...row,id:[row.id]}]},
  ]){
    const db={prepare(query){assert.match(query,/AND s\.id = \?/);assert.match(query,/LIMIT 2/);return {bind(...params){
      assert.deepEqual(params,[actor.tenantId,actor.subject,row.id]);
      return {async all(){return response;}};
    }};}};
    await assert.rejects(loadAuthorizedSite(db,actor,row.id),AccessDenied);
  }
  const db={prepare(){assert.fail('invalid site or action queried registry');}};
  for(const id of [null,undefined,[],{},'https://example.com','../wrong','x'.repeat(81)])
    await assert.rejects(loadAuthorizedSite(db,actor,id),AccessDenied);
  await assert.rejects(loadAuthorizedSiteRead(db,actor,row.id,'post.update'),AccessDenied);
});

test('site pagination is bounded, ordered and reauthorizes each page against real SQLite',async t=>{
  const sqlite=new DatabaseSync(':memory:');t.after(()=>sqlite.close());
  sqlite.exec(readFileSync(new URL('../schema.sql',import.meta.url),'utf8'));
  sqlite.prepare("INSERT INTO central_identity_links(provider,provider_subject,tenant_id,subject,status,approved_at) VALUES('github',?,?,?,'active',CURRENT_TIMESTAMP)").run(actor.subject,actor.tenantId,actor.subject);
  const insert=sqlite.prepare('INSERT INTO central_sites(id,tenant_id,canonical_origin,status,origin_verified) VALUES(?,?,?,?,?)');
  const grant=sqlite.prepare('INSERT INTO central_site_grants(site_id,tenant_id,subject,read_granted) VALUES(?,?,?,?)');
  const ids=Array.from({length:205},(_,i)=>'site-'+String(i).padStart(3,'0'));
  // Reverse insertion verifies query ordering, not insertion order.
  for(const id of [...ids].reverse()){
    insert.run(id,actor.tenantId,'https://'+id+'.example.com','active',1);grant.run(id,actor.tenantId,actor.subject,1);
  }
  for(const [id,tenant,subject,status,verified,read] of [
    ['site-099-other','other-tenant',actor.subject,'active',1,1],
    ['site-100-user',actor.tenantId,'other-user','active',1,1],
    ['site-150-pending',actor.tenantId,actor.subject,'pending',0,1],
    ['site-150-denied',actor.tenantId,actor.subject,'active',1,0],
    ['site-199-revoked',actor.tenantId,actor.subject,'active',1,1]
  ]){
    insert.run(id,tenant,'https://'+id+'.example.com',status,verified);grant.run(id,tenant,subject,read);
  }
  sqlite.prepare('UPDATE central_site_grants SET revoked_at=CURRENT_TIMESTAMP WHERE site_id=?').run('site-199-revoked');
  const calls=[];
  const db={prepare(query){
    assert.match(query,/AND s\.id COLLATE BINARY > \?/);
    assert.match(query,/ORDER BY s\.id COLLATE BINARY/);
    assert.match(query,/LIMIT 101/);
    return {bind(...args){return {async all(){
      const results=sqlite.prepare(query).all(...args);calls.push({args,count:results.length});return {success:true,results};
    }};}};
  }};
  const first=await loadAuthorizedSitesPage(db,actor);
  assert.deepEqual(first.sites.map(s=>s.site_id),ids.slice(0,100));
  assert.equal(first.next_cursor,ids[99]);
  // Cursor is a position, not authorization or a required existing record.
  sqlite.prepare('UPDATE central_site_grants SET revoked_at=CURRENT_TIMESTAMP WHERE site_id IN (?,?)').run(ids[99],ids[100]);
  const second=await loadAuthorizedSitesPage(db,actor,first.next_cursor);
  assert.deepEqual(second.sites.map(s=>s.site_id),ids.slice(101,201));
  assert.equal(second.next_cursor,ids[200]);
  const third=await loadAuthorizedSitesPage(db,actor,second.next_cursor);
  assert.deepEqual(third.sites.map(s=>s.site_id),ids.slice(201));
  assert.equal(Object.hasOwn(third,'next_cursor'),false);
  assert.deepEqual(await loadAuthorizedSitesPage(db,actor,ids[204]),{sites:[]});
  // Revocation between pages must take effect even with a formerly valid cursor.
  sqlite.prepare('UPDATE central_identity_links SET revoked_at=CURRENT_TIMESTAMP WHERE tenant_id=?').run(actor.tenantId);
  assert.deepEqual(await loadAuthorizedSitesPage(db,actor,first.next_cursor),{sites:[]});
  assert.deepEqual(calls.map(c=>c.count),[101,101,4,0,0]);
  assert.ok(calls.every(c=>c.args[0]===actor.tenantId&&c.args[1]===actor.subject));
  assert.deepEqual(calls.map(c=>c.args[2]),['',ids[99],ids[200],ids[204],ids[99]]);
});

test('page boundaries preserve the existing no-cursor response for 0 and exactly 100 rows',async()=>{
  for(const count of [0,1,99,100,101]){
    const rows=Array.from({length:count},(_,i)=>({...row,id:'site-'+String(i).padStart(3,'0')}));
    const db={prepare(){return{bind(){return{async all(){return {results:rows};}};}};}};
    const page=await loadAuthorizedSitesPage(db,actor);
    assert.equal(page.sites.length,Math.min(count,100));
    assert.equal(Object.hasOwn(page,'next_cursor'),count>100);
    if(count>100)assert.equal(page.next_cursor,'site-099');
  }
});

test('site pagination refuses invalid cursors, duplicate or untrusted rows before disclosure',async()=>{
  const unreachable={prepare(){assert.fail('invalid cursor or principal queried registry');}};
  for(const cursor of [null,'','a','../bad','https://fixture.example.com',[],{},'x'.repeat(81),'abc\n','abc\u0000'])
    await assert.rejects(loadAuthorizedSitesPage(unreachable,actor,cursor),AccessDenied);
  await assert.rejects(loadAuthorizedSitesPage(unreachable,{...actor,verified:false}),AccessDenied);
  for(const response of [
    {success:false,results:[row]},
    {results:[row,row]},
    {results:[{...row,id:'z-site'},{...row,id:'a-site'}]},
    {results:[{...row,id:'invalid cursor'}]},
    {results:[{...row,tenant_id:'other-tenant'}]},
    {results:[{...row,subject:'other-user'}]},
    {results:[{...row,grant_revoked_at:'now'}]},
    {results:[{...row,canonical_origin:'https://127.0.0.1'}]},
    {results:[{...row,origin_verified:0}]},
    {results:Array.from({length:102},(_,i)=>({...row,id:'site-'+i}))}
  ]){
    const db={prepare(){return{bind(){return{async all(){return response;}};}};}};
    await assert.rejects(loadAuthorizedSitesPage(db,actor),AccessDenied);
  }
  const db={prepare(){return{bind(){return{async all(){return {results:[row]};}};}};}};
  await assert.rejects(loadAuthorizedSitesPage(db,actor,row.id),AccessDenied);
});
