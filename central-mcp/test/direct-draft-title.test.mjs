import test from 'node:test';
import assert from 'node:assert/strict';
import {DatabaseSync} from 'node:sqlite';
import {readFileSync} from 'node:fs';
import {createHash} from 'node:crypto';
import {createDirectDraftTitleBroker,DIRECT_DRAFT_TITLE_SCOPE} from '../src/direct-draft-title-broker.mjs';
import {delegateDirectDraftTitle,directDraftTitleAvailable} from '../src/direct-draft-title-delegation.mjs';
import {STAGING} from '../staging-config.mjs';
import {directTitleOAuthPolicy} from '../auth/src/direct-title-oauth-policy.mjs';
import {hostingResourcePolicy,HOSTING_STAGING_RESOURCE} from '../auth/src/hosting-resource-policy.mjs';

const NOW=1800000000,TENANT=STAGING.tenant,SUB='123456789';
const makeId=(site='alpha-site',post=23,request='request-direct001')=>({
  tenant_id:TENANT,subject:SUB,site_id:site,origin:'https://'+site+'.example.org',post_id:post,request_id:request
});
const actor=Object.freeze({verified:true,tenantId:TENANT,subject:SUB,scopes:['sites:read',DIRECT_DRAFT_TITLE_SCOPE]});
async function fixture(t){
  const db=new DatabaseSync(':memory:');t.after(()=>db.close());
  for(const f of ['schema.sql','schema-direct-draft-title.sql'])db.exec(readFileSync(new URL('../'+f,import.meta.url),'utf8'));
  const insertSite=db.prepare("INSERT INTO central_sites(id,tenant_id,canonical_origin,status,origin_verified) VALUES (?,?,?,'active',1)");
  const insertMember=db.prepare("INSERT INTO central_identity_links(provider,provider_subject,tenant_id,subject,status,approved_at) VALUES ('github',?,?,?,'active','fixture')");
  const insertGrant=db.prepare('INSERT INTO central_site_grants(site_id,tenant_id,subject,read_granted,write_granted) VALUES (?,?,?,1,1)');
  const standing=db.prepare('INSERT INTO central_direct_draft_title_grants(grant_id,tenant_id,subject,site_id,origin,post_id,approved_at,expires_at) VALUES (?,?,?,?,?,?,?,?)');
  insertMember.run(SUB,TENANT,SUB);insertMember.run('987654321',TENANT,'987654321');
  insertMember.run(SUB,'foreign-tenant',SUB);
  for(const [id,tenant] of [['alpha-site',TENANT],['bravo-site',TENANT],['foreign-site','foreign-tenant']]){
    insertSite.run(id,tenant,'https://'+id+'.example.org');insertGrant.run(id,tenant,SUB);
  }
  insertGrant.run('alpha-site',TENANT,'987654321');
  for(const s of ['alpha-site','bravo-site'])standing.run('grant-'+s,TENANT,SUB,s,'https://'+s+'.example.org',23,NOW-60,NOW+3600);
  const registry={prepare(sql){const stmt=db.prepare(sql);return {bind(...args){return {
    async first(){return stmt.get(...args);},
    async all(){return {success:true,results:stmt.all(...args)};},
    async run(){return {success:true,meta:stmt.run(...args)};},
  };}};}};
  const calls=[],backups=new Map(),posts=new Map();
  for(const s of ['alpha-site','bravo-site'])posts.set(s,{title:'Original '+s,status:'draft',content:'unchanged',type:'post'});
  let time=NOW*1000,beforePrepare=async()=>{},beforeApply=async()=>{},afterApply=async()=>{},beforeRead=async()=>{};
  const snapshot=p=>createHash('sha256').update(JSON.stringify(p)).digest('hex');
  const titleKey=await crypto.subtle.generateKey({name:'HMAC',hash:'SHA-256',length:256},false,['sign']);
  const resolveSite=async (identity,grantId,signal)=>{
    signal.throwIfAborted();calls.push(['resolve',identity.site_id]);assert.equal(grantId,'grant-'+identity.site_id);
    const p=posts.get(identity.site_id);
    const assertId=i=>{for(const [key,value] of Object.entries(identity))assert.equal(i[key],value);};
    const echo=()=>({...identity,type:p.type,status:p.status});
    return {
      async prepareDraftTitle(i,s){
        assertId(i);s.throwIfAborted();calls.push(['prepare',identity.site_id]);await beforePrepare(i);
        if(p.status!=='draft'||p.type!=='post')throw Error('not a draft');
        const recovery='backup-'+identity.request_id;
        backups.set(recovery,structuredClone(p));
        return {...echo(),snapshot:snapshot(p),recovery_id:recovery};
      },
      async applyDraftTitle(i,s){
        assertId(i);s.throwIfAborted();calls.push(['apply',identity.site_id]);await beforeApply(i);
        if(p.status!=='draft'||p.type!=='post'||i.snapshot!==snapshot(p)||
           snapshot(backups.get(i.recovery_id))!==i.snapshot)throw Error('stale or missing backup');
        p.title=i.title;await afterApply(i);return echo();
      },
      async readDraftTitle(i,s){assertId(i);s.throwIfAborted();calls.push(['read',identity.site_id]);await beforeRead(i);return {...echo(),title:p.title};},
    };
  };
  const cfg={registry,titleKey,resolveSite,now:()=>time};
  const broker=createDirectDraftTitleBroker(cfg);
  const env={AUTH_SERVER_URL:STAGING.issuer,MCP_SERVER_URL:STAGING.resource,SITE_DIRECT_DRAFT_TITLE_ENABLED:'1',
    SITE_DIRECT_DRAFT_TITLE_BROKER:broker,REGISTRY:registry};
  const direct=(i=makeId(),title='Changed draft')=>broker.directDraftTitle({...i,title});
  const through=(i=makeId(),title='Changed draft',a=actor,e=env)=>delegateDirectDraftTitle(e,a,{site_id:i.site_id,post_id:i.post_id,request_id:i.request_id,title});
  return {db,posts,backups,calls,env,cfg,broker,direct,through,tick:(n)=>time+=n,
    row:r=>db.prepare('SELECT * FROM central_direct_draft_title_requests WHERE request_id=?').get(r),
    onPrepare:fn=>beforePrepare=fn,onApply:fn=>beforeApply=fn,onAfter:fn=>afterApply=fn,onRead:fn=>beforeRead=fn};
}
test('one call per change; two sites; persistent grant permits subsequent restoration without new consent',async t=>{
  const f=await fixture(t);
  for(const s of ['alpha-site','bravo-site']){
    const id=makeId(s,23,'request-'+s);
    assert.deepEqual(await f.through(id,'Edited '+s),{state:'verified',post_id:23,request_id:id.request_id});
    assert.equal(f.posts.get(s).title,'Edited '+s);
    const restore={...id,request_id:'restore-'+s};
    assert.equal((await f.through(restore,'Original '+s)).state,'verified');
    assert.equal(f.posts.get(s).title,'Original '+s);assert.equal(f.posts.get(s).status,'draft');
    assert.equal(f.posts.get(s).content,'unchanged');assert.equal(f.row(restore.request_id).state,'verified');
    assert.equal(f.row(id.request_id).grant_id,f.row(restore.request_id).grant_id);
    assert.equal(f.backups.get(f.row(id.request_id).recovery_id).title,'Original '+s);
  }
  assert.deepEqual(f.calls.map(c=>c[0]),Array(4).fill(['resolve','prepare','apply','read']).flat());
  assert.equal(f.db.prepare('SELECT count(*) n FROM central_direct_draft_title_grants').get().n,2);
  const serialized=JSON.stringify(f.db.prepare('SELECT * FROM central_direct_draft_title_requests').all());
  assert.ok(!serialized.includes('Original ')&&!serialized.includes('Edited '));
});
test('feature disabled, read-only token, missing exact target grant, cross-tenant and arbitrary inputs deny before I/O',async t=>{
  const f=await fixture(t);const id=makeId();
  assert.equal(directDraftTitleAvailable({}),false);
  assert.equal(directDraftTitleAvailable({...f.env,AUTH_SERVER_URL:'https://foreign.example.org'}),false);
  await assert.rejects(f.through(id,'Changed',{...actor,scopes:['sites:read']}));
  await assert.rejects(f.through(id,'Changed',{...actor,scopes:[DIRECT_DRAFT_TITLE_SCOPE]}));
  await assert.rejects(f.through(id,'Changed',actor,{...f.env,SITE_DIRECT_DRAFT_TITLE_ENABLED:'0'}));
  await assert.rejects(f.through(id,'Changed',{...actor,tenantId:'foreign-tenant'}));
  await assert.rejects(f.through(id,'Changed',{...actor,subject:'987654321'}));
  await assert.rejects(f.through({...id,post_id:24}));
  await assert.rejects(f.direct({...id,origin:'https://bravo-site.example.org'}));
  await assert.rejects(f.direct({...id,confirm:true}));
  await assert.rejects(f.direct(id,'<script>no</script>'));
  await assert.rejects(f.direct(id,' leading'));
  await assert.rejects(f.direct(id,'x'.repeat(161)));
  assert.deepEqual(f.calls,[]);
});
test('both ordinary write grant and unexpired standing grant must remain active',async t=>{
  const f=await fixture(t);const id=makeId();
  f.db.exec('UPDATE central_site_grants SET write_granted=0');await assert.rejects(f.direct(id));assert.deepEqual(f.calls,[]);
  f.db.exec('UPDATE central_site_grants SET write_granted=1');
  f.onPrepare(async()=>{f.db.exec("UPDATE central_direct_draft_title_grants SET revoked_at=1800000000 WHERE grant_id='grant-alpha-site'");});
  await assert.rejects(f.direct(id));assert.equal(f.row(id.request_id).state,'denied');
  assert.deepEqual(f.calls.map(c=>c[0]),['resolve','prepare']);assert.equal(f.posts.get('alpha-site').title,'Original alpha-site');
  f.tick(3600000);await assert.rejects(f.direct(makeId('bravo-site',23,'request-expired01')));
});
test('same request or concurrent distinct request to the same post is claimed at most once',async t=>{
  const f=await fixture(t);
  let release,entered;const waiting=new Promise(r=>release=r),started=new Promise(r=>entered=r);
  f.onPrepare(async()=>{entered();await waiting;});
  const one=f.direct();await started;
  try{
    await assert.rejects(f.direct());
    await assert.rejects(f.direct(makeId('alpha-site',23,'request-concurrent')));
    assert.equal(f.calls.filter(c=>c[0]==='prepare').length,1);
  }finally{release();}
  assert.equal((await one).state,'verified');
  await assert.rejects(f.direct(makeId(),'Different title'));
  assert.equal(f.calls.filter(c=>c[0]==='apply').length,1);
});
test('bad backup, non-draft and stale native state cannot become success',async t=>{
  const f=await fixture(t);const id=makeId();
  f.posts.get('alpha-site').status='publish';await assert.rejects(f.direct());
  assert.equal(f.row(id.request_id).state,'denied');assert.equal(f.calls.filter(c=>c[0]==='apply').length,0);
  f.posts.get('alpha-site').status='draft';f.onApply(async i=>{f.backups.delete(i.recovery_id);});
  const second=makeId('alpha-site',23,'request-missingbak');
  await assert.rejects(f.direct(second),/outcome unverified/);
  assert.equal(f.row(second.request_id).state,'unverified');
  await assert.rejects(f.direct(makeId('alpha-site',23,'request-blocked01')));
  assert.equal(f.posts.get('alpha-site').title,'Original alpha-site');
});
test('wrong readback, lost reply or mid-write revocation preserves recovery and blocks subsequent writes',async t=>{
  const f=await fixture(t);f.onRead(async()=>{f.posts.get('alpha-site').title='Independent concurrent edit';});
  await assert.rejects(f.direct(),/unverified/);
  const row=f.row(makeId().request_id);assert.equal(row.state,'unverified');assert.ok(f.backups.has(row.recovery_id));
  await assert.rejects(f.direct(makeId('alpha-site',23,'request-new00001')));
  assert.equal(f.posts.get('alpha-site').title,'Independent concurrent edit');
  f.onRead(async()=>{});f.onAfter(async()=>{f.db.exec("UPDATE central_direct_draft_title_grants SET revoked_at=1800000000 WHERE grant_id='grant-bravo-site'");});
  const id=makeId('bravo-site',23,'request-bravorev');
  await assert.rejects(f.direct(id),/unverified/);assert.equal(f.row(id.request_id).state,'unverified');
});
test('site port without backup capability is refused before any write',async t=>{
  const f=await fixture(t);
  const broker=createDirectDraftTitleBroker({...f.cfg,resolveSite:async()=>({previewDraftTitle(){},applyDraftTitle(){throw Error('must not run');},readDraftTitle(){}})});
  await assert.rejects(broker.directDraftTitle({...makeId(),title:'new title'}));
  assert.equal(f.row(makeId().request_id).state,'denied');
});
test('native operation deadline aborts an uncertain write and retains its exclusion record',async t=>{
  const f=await fixture(t);f.onApply(async()=>new Promise(()=>{}));
  const start=performance.now();
  await assert.rejects(f.direct(),/unverified/);
  assert.ok(performance.now()-start>=4400&&performance.now()-start<6500);
  assert.equal(f.row(makeId().request_id).state,'unverified');
  await assert.rejects(f.direct(makeId('alpha-site',23,'request-blocked02')));
});
const base={DEPLOYMENT_MODE:'staging',ISSUER:STAGING.issuer,MCP_SERVER_URL:STAGING.resource,TENANT_ID:TENANT};
const client='fixture-direct-mcp-client';
const enabled={...base,SITE_DIRECT_DRAFT_TITLE_ENABLED:'1',SITE_DIRECT_DRAFT_TITLE_CLIENT_ID:client};
const scopes=['sites:read',DIRECT_DRAFT_TITLE_SCOPE,'offline_access'];
const policy=env=>directTitleOAuthPolicy(env,hostingResourcePolicy(env));
test('new scope is opt-in, pinned to a specific staging app, never grants another resource',()=>{
  const off=policy(base),on=policy(enabled);
  assert.equal(off.enabled,false);assert.ok(!off.options.scopesSupported.includes(DIRECT_DRAFT_TITLE_SCOPE));
  assert.equal(off.accept({resource:STAGING.resource,clientId:client,scope:scopes}),false);
  assert.ok(on.options.scopesSupported.includes(DIRECT_DRAFT_TITLE_SCOPE));
  assert.equal(on.accept({resource:STAGING.resource,clientId:client,scope:scopes}),true);
  for(const patch of [{clientId:'other-client'},{resource:'https://foreign.example.org/mcp'},
    {scope:[DIRECT_DRAFT_TITLE_SCOPE]},{scope:[...scopes,'sites:admin']},{scope:[...scopes,DIRECT_DRAFT_TITLE_SCOPE]}])
    assert.equal(on.accept({resource:STAGING.resource,clientId:client,scope:scopes,...patch}),false);
  for(const patch of [{DEPLOYMENT_MODE:'production',ISSUER:'https://other.example.org',MCP_SERVER_URL:'https://webactueel-central-mcp.andrew-baeten.workers.dev/mcp',TENANT_ID:'team-webactueel'},
    {ISSUER:'https://other.example.org'},{TENANT_ID:'foreign-tenant'},
    {SITE_DIRECT_DRAFT_TITLE_CLIENT_ID:''},{SITE_ENROLLMENT_CLIENT_ID:client},{SITE_RETIRED_ENROLLMENT_CLIENT_ID:client},{OUTBOUND_FIRST_BROWSER_CLIENT_ID:client},{SITE_ENROLLMENT_PROFILE:'production-read'},{SITE_DIRECT_DRAFT_TITLE_ENABLED:'true'}])
    assert.throws(()=>policy({...enabled,...patch}));
  const production=policy({...enabled,DEPLOYMENT_MODE:'production',ISSUER:'https://webactueel-central-auth.andrew-baeten.workers.dev',
    MCP_SERVER_URL:'https://webactueel-central-mcp.andrew-baeten.workers.dev/mcp',TENANT_ID:'team-webactueel'});
  assert.equal(production.accept({resource:'https://webactueel-central-mcp.andrew-baeten.workers.dev/mcp',clientId:client,scope:scopes}),true);
  const hosting=policy({...enabled,HMP_ENABLE_HOSTING_RESOURCE:'true',HMP_HOSTING_RESOURCE:HOSTING_STAGING_RESOURCE});
  assert.equal(hosting.accept({resource:HOSTING_STAGING_RESOURCE,clientId:client,scope:scopes}),false);
  assert.equal(hosting.accept({resource:HOSTING_STAGING_RESOURCE,clientId:client,scope:['hosting:read']}),true);
});
test('direct token exchange only for exact pinned client, consented scope and code/refresh flow',()=>{
  const on=policy(enabled),off=policy(base);
  const req={clientId:client,subjectClientId:client,grantType:'authorization_code',resource:STAGING.resource,scope:scopes,requestedScope:scopes};
  assert.equal(on.exchange(req),true);assert.equal(on.exchange({...req,grantType:'refresh_token'}),true);
  assert.equal(off.exchange(req),false);
  for(const patch of [{clientId:'wrong-client'},{subjectClientId:'wrong-client'},{resource:HOSTING_STAGING_RESOURCE},
    {grantType:'urn:ietf:params:oauth:grant-type:token-exchange'},{scope:['sites:read']},{requestedScope:['sites:read']}])
    assert.equal(on.exchange({...req,...patch}),false);
  assert.equal(off.exchange({...req,scope:['sites:read'],requestedScope:['sites:read']}),true);
});
