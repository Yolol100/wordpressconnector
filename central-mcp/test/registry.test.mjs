import test from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {DatabaseSync} from 'node:sqlite';
import {loadAuthorizedSites} from '../src/registry.mjs';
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
