import test from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import {DatabaseSync} from 'node:sqlite';
import {loadAuthorizedSitesByOrigin,loadAuthorizedSitesPage} from '../src/registry.mjs';
import {AccessDenied} from '../src/site-policy.mjs';

const actor={verified:true,tenantId:'fixture-tenant',subject:'fixture-user',scopes:['sites:read']};
const siteUrl='https://site-219.example.com';
const expected={site_id:'site-219',site_url:siteUrl,label:'',access:'read'};
const row={id:expected.site_id,tenant_id:actor.tenantId,canonical_origin:siteUrl,label:'',
  status:'active',origin_verified:1,revoked_at:null,subject:actor.subject,read_granted:1,grant_revoked_at:null};
function fixture(t){
  const db=new DatabaseSync(':memory:');t.after(()=>db.close());
  db.exec(readFileSync(new URL('../schema.sql',import.meta.url),'utf8'));
  const link=db.prepare("INSERT INTO central_identity_links(provider,provider_subject,tenant_id,subject,status,approved_at) VALUES('github',?,?,?,'active',CURRENT_TIMESTAMP)");
  const insert=db.prepare("INSERT INTO central_sites(id,tenant_id,canonical_origin,status,origin_verified) VALUES(?,?,?,?,?)");
  const grant=db.prepare('INSERT INTO central_site_grants(site_id,tenant_id,subject,read_granted) VALUES(?,?,?,?)');
  link.run(actor.subject,actor.tenantId,actor.subject);
  link.run(actor.subject,'other-tenant',actor.subject);
  for(let i=0;i<220;i++){
    const id='site-'+String(i).padStart(3,'0');
    insert.run(id,actor.tenantId,'https://'+id+'.example.com','active',1);
    grant.run(id,actor.tenantId,actor.subject,1);
  }
  insert.run('other-site','other-tenant',siteUrl,'active',1);
  grant.run('other-site','other-tenant',actor.subject,1);
  insert.run('hidden-site',actor.tenantId,'https://hidden.example.com','active',1);
  grant.run('hidden-site',actor.tenantId,'other-user',1);
  const calls=[];
  const registry={prepare(sql){return {bind(...args){return {async all(){
    const results=db.prepare(sql).all(...args);
    calls.push({sql,args,count:results.length});
    return {success:true,results};
  }};}};}};
  return {db,registry,calls};
}

test('exact website lookup returns one approved record from a fleet of 220 in one registry call',async t=>{
  const {registry,calls}=fixture(t);
  assert.deepEqual(await loadAuthorizedSitesByOrigin(registry,actor,siteUrl),{sites:[expected]});
  assert.equal(calls.length,1);
  assert.deepEqual(calls[0].args,[actor.tenantId,actor.subject,siteUrl]);
  assert.equal(calls[0].count,1);
  assert.match(calls[0].sql,/AND s\.canonical_origin = \?/);
  assert.match(calls[0].sql,/LIMIT 2/);
  // The user can paste an ordinary HTTPS root copied from a browser.
  assert.deepEqual(await loadAuthorizedSitesByOrigin(registry,actor,'https://SITE-219.example.com/'),{sites:[expected]});
  assert.deepEqual(await loadAuthorizedSitesByOrigin(registry,actor,'https://hidden.example.com'),{sites:[]});
  assert.deepEqual(await loadAuthorizedSitesByOrigin(registry,actor,'https://unknown.example.com'),{sites:[]});
  const p1=await loadAuthorizedSitesPage(registry,actor);
  const p2=await loadAuthorizedSitesPage(registry,actor,p1.next_cursor);
  const p3=await loadAuthorizedSitesPage(registry,actor,p2.next_cursor);
  assert.deepEqual([p1.sites.length,p2.sites.length,p3.sites.length],[100,100,20]);
  assert.equal(p3.sites.at(-1).site_id,expected.site_id);
});
test('identity-read listing is identical with an inactive or active central write grant',async t=>{
  const {db,registry}=fixture(t);
  assert.deepEqual(await loadAuthorizedSitesByOrigin(registry,actor,siteUrl),{sites:[expected]});
  db.prepare('UPDATE central_site_grants SET write_granted=1 WHERE site_id=?').run(expected.site_id);
  assert.deepEqual(await loadAuthorizedSitesByOrigin(registry,actor,siteUrl),{sites:[expected]});
  const writeScoped={...actor,scopes:['sites:read','sites:management-write']};
  assert.deepEqual(await loadAuthorizedSitesByOrigin(registry,writeScoped,siteUrl),{sites:[expected]});
  db.prepare('UPDATE central_site_grants SET write_granted=0 WHERE site_id=?').run(expected.site_id);
  assert.deepEqual(await loadAuthorizedSitesByOrigin(registry,writeScoped,siteUrl),{sites:[expected]});
});
test('exact website lookup rechecks grant, site and identity revocation',async t=>{
  const {db,registry}=fixture(t);
  assert.deepEqual(await loadAuthorizedSitesByOrigin(registry,actor,siteUrl),{sites:[expected]});
  db.prepare('UPDATE central_site_grants SET revoked_at=CURRENT_TIMESTAMP WHERE site_id=?').run(expected.site_id);
  assert.deepEqual(await loadAuthorizedSitesByOrigin(registry,actor,siteUrl),{sites:[]});
  db.prepare('UPDATE central_site_grants SET revoked_at=NULL WHERE site_id=?').run(expected.site_id);
  db.prepare("UPDATE central_sites SET status='suspended' WHERE id=?").run(expected.site_id);
  assert.deepEqual(await loadAuthorizedSitesByOrigin(registry,actor,siteUrl),{sites:[]});
  db.prepare("UPDATE central_sites SET status='active' WHERE id=?").run(expected.site_id);
  db.prepare('UPDATE central_identity_links SET revoked_at=CURRENT_TIMESTAMP WHERE tenant_id=?').run(actor.tenantId);
  assert.deepEqual(await loadAuthorizedSitesByOrigin(registry,actor,siteUrl),{sites:[]});
});
test('invalid origin and unverified identity never query the registry',async()=>{
  const unreachable={prepare(){assert.fail('invalid request queried registry');}};
  for(const input of [undefined,null,{},[], '', 'http://example.com','https://127.0.0.1','https://x.internal','https://example.com:443','https://example.com/a','https://example.com?','https://example.com#','https://u:p@example.com',' https://example.com','https://example.com\\','https://example.com/.','https://example.com//','https://'+ 'x'.repeat(254)])
    await assert.rejects(loadAuthorizedSitesByOrigin(unreachable,actor,input),AccessDenied);
  await assert.rejects(loadAuthorizedSitesByOrigin(unreachable,{...actor,verified:false},siteUrl),AccessDenied);
  await assert.rejects(loadAuthorizedSitesByOrigin(unreachable,{...actor,scopes:[]},siteUrl),AccessDenied);
});
test('invalid adapter responses cannot substitute a site or disclose an unapproved record',async()=>{
  for(const response of [
    {success:false,results:[row]}, {results:[row,row]},
    {results:[{...row,canonical_origin:'https://wrong.example.com'}]},
    {results:[{...row,tenant_id:'other-tenant'}]}, {results:[{...row,subject:'other-user'}]},
    {results:[{...row,read_granted:0}]}, {results:[{...row,origin_verified:0}]},
    {results:[{...row,grant_revoked_at:'now'}]}, {results:[{...row,id:'invalid id'}]},
  ]){
    const db={prepare(){return{bind(){return{async all(){return response;}};}};}};
    await assert.rejects(loadAuthorizedSitesByOrigin(db,actor,siteUrl),AccessDenied);
  }
});
