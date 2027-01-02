import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { Miniflare,convertV4MiniflareOptions } from 'miniflare';
import { createOutboundReadQueue,OUTBOUND_JOB_TTL } from './src/outbound-read-queue.mjs';
import { OUTBOUND_ACTION,OUTBOUND_AUDIENCE } from './src/outbound-read-protocol.mjs';
import {handleManagementReadHttp} from './src/outbound-management-read.mjs';
import { handleOutboundReadHttp,queueTool,outboundConfigurationUrl } from './src/outbound-read-http.mjs';
import { STAGING } from './staging-config.mjs';
import { createOutboundEnrollment } from './src/outbound-read-enrollment.mjs';
import { createOutboundFirstApproval,createPrivateOutboundFirstSetup } from './src/outbound-first-approval.mjs';
import { createOutboundFirstBrowser,firstBrowserPaths,outboundConsentOrigin } from './auth/src/outbound-first-browser.mjs';
import { loadAuthorizedSites } from './src/registry.mjs';
import {outboundSiteKey} from './src/outbound-sites.mjs';

const mf=new Miniflare(await convertV4MiniflareOptions({host:'127.0.0.1',port:0,workers:[{
  name:'outbound-queue-test',modules:true,script:'export default {fetch(){return new Response(null,{status:404})}}',
  d1Databases:{DB:'outbound-queue-fixture',FIRST:'outbound-first-fixture',BROWSER:'outbound-browser-fixture'},
}]}));
try {
  const db=await mf.getD1Database('DB','outbound-queue-test');
  const base=(await readFile(new URL('./schema.sql',import.meta.url),'utf8')).split(/\r?\n/).filter(x=>!x.trimStart().startsWith('--')).join('\n').split(';').map(x=>x.trim()).filter(x=>x&&!x.startsWith('PRAGMA'));
  const migration=(await readFile(new URL('./schema-outbound-read.sql',import.meta.url),'utf8')).split('-- @statement');
  const pinMigration=(await readFile(new URL('./schema-outbound-read-pins.sql',import.meta.url),'utf8')).split('-- @statement');
  const originMigration=(await readFile(new URL('./schema-outbound-origin-approvals.sql',import.meta.url),'utf8')).split('-- @statement');
  const pin=(db,tenant,origin,key)=>db.prepare('INSERT INTO outbound_site_pins(id,tenant_id,origin,public_key,active) VALUES(?,?,?,?,1)').bind(crypto.randomUUID().replaceAll('-',''),tenant,origin,key).run();
  for(const sql of [...base,...migration,...pinMigration])await db.prepare(sql.trim()).run();
  const keys=await crypto.subtle.generateKey('Ed25519',true,['sign','verify']);
  const signer=await crypto.subtle.generateKey('Ed25519',false,['sign','verify']);
  const cipher=await crypto.subtle.generateKey({name:'AES-GCM',length:256},false,['encrypt','decrypt']);
  let t=1720000000;
  const run=(s,...a)=>db.prepare(s).bind(...a).run();
  const get=(s,...a)=>db.prepare(s).bind(...a).first();
  const pk=(await crypto.subtle.exportKey('jwk',keys.publicKey)).x;
  const q=createOutboundReadQueue({db,jobKey:signer.privateKey,resultKey:cipher,now:()=>t,serverPublicKey:(await crypto.subtle.exportKey('jwk',signer.publicKey)).x});
  const actor={verified:true,tenantId:'tenant-one',subject:'12345',scopes:['sites:read']};
  const site='site-fixture', origin='https://fixture.example.org', grant='a'.repeat(32);
  await pin(db,actor.tenantId,origin,pk);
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
  const qWake=createOutboundReadQueue({db,jobKey:signer.privateKey,resultKey:cipher,now:()=>t,
    serverPublicKey:(await crypto.subtle.exportKey('jwk',signer.publicKey)).x,wakeOrigin:origin});
  await assert.rejects(q.poll(grant,...await sign('poll',{nonce:nonce(),wake_job:first}))); // opt-in only
  assert.equal(await qWake.poll(grant,...await sign('poll',{nonce:nonce(),wake_job:'0'.repeat(32)})),null);
  assert.equal((await get('SELECT state FROM outbound_read_jobs WHERE id=?',first)).state,'queued');
  t+=1;
  const p1=await sign('poll',{nonce:nonce(),wake_job:first});
  const candidates=await Promise.all(Array.from({length:5},()=>qWake.poll(grant,...p1)));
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

  t+=1;
  const idle=await sign('poll',{nonce:nonce()});
  assert.equal(await q.poll(grant,...idle),null);
  assert.equal((await get('SELECT count(*) AS n FROM outbound_poll_clock')).n,1);
  const receiptCount=(await get('SELECT count(*) AS n FROM outbound_read_receipts')).n;
  const second=await q.enqueue(actor,site,OUTBOUND_ACTION);
  assert.equal(await q.poll(grant,...idle),null); // An idle replay cannot claim newly queued work.
  assert.equal((await get('SELECT count(*) AS n FROM outbound_read_receipts')).n,receiptCount);
  t+=1;
  const p2=JSON.parse((await q.poll(grant,...await sign('poll',{nonce:nonce()}))).body);
  await run('UPDATE central_site_grants SET read_granted=0 WHERE site_id=?',site);
  await run('UPDATE central_site_grants SET read_granted=1 WHERE site_id=?',site);
  await assert.rejects(q.submit(grant,...await sign('result',{job:second,lease:p2.lease,nonce:nonce(),identity:draft})));
  assert.equal(await q.take(actor,site,second),null);
  assert.equal((await get('SELECT count(*) AS n FROM outbound_poll_clock')).n,0);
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
  t+=OUTBOUND_JOB_TTL;
  await q.purgeExpired();
  assert.equal((await get('SELECT count(*) AS n FROM outbound_read_jobs')).n,0);
  assert.equal((await get('SELECT count(*) AS n FROM outbound_read_receipts')).n,0);
  await run("UPDATE central_sites SET status='suspended' WHERE id=?",site);
  await assert.rejects(q.poll(g4,...await sign('poll',{nonce:nonce()},g4)));

  const pilot='site-pilot', pilotOrigin='https://first.example.org', pg='d'.repeat(32);
  const pilotKeys=await crypto.subtle.generateKey('Ed25519',true,['sign','verify']);
  const pilotPk=(await crypto.subtle.exportKey('jwk',pilotKeys.publicKey)).x;
  await pin(db,actor.tenantId,pilotOrigin,pilotPk);
  await run("INSERT INTO central_sites(id,tenant_id,canonical_origin,status,origin_verified) VALUES(?,?,?,'active',1)",pilot,actor.tenantId,pilotOrigin);
  await run("INSERT INTO central_site_grants(site_id,tenant_id,subject,read_granted) VALUES(?,?,?,1)",pilot,actor.tenantId,actor.subject);
  await run('INSERT INTO outbound_read_bindings VALUES(?,?,?,?,?,?,1)',pg,actor.tenantId,pilot,actor.subject,pilotOrigin,pilotPk);
  const httpKey=await crypto.subtle.generateKey('Ed25519',true,['sign','verify']);
  const {kty,crv,x,d}=await crypto.subtle.exportKey('jwk',httpKey.privateKey);
  const secondOrigin='https://test.vroomrijscholen.nl';
  const keys2=await crypto.subtle.generateKey('Ed25519',true,['sign','verify']);
  const pk2=(await crypto.subtle.exportKey('jwk',keys2.publicKey)).x;
  const env={REGISTRY:db,MCP_SERVER_URL:STAGING.resource,AUTH_SERVER_URL:STAGING.issuer,
    OUTBOUND_READ_ENABLED:'1',OUTBOUND_FIRST_SERVER_PUBLIC_KEY:x,
    OUTBOUND_READ_LIMIT:{limit:async({key})=>({success:key==='wordpress-outbound-read'})},
    OUTBOUND_READ_JOB_SIGNER:{get:async()=>JSON.stringify({kty,crv,x,d})},
    OUTBOUND_READ_RESULT_KEY:{get:async()=>Buffer.from(crypto.getRandomValues(new Uint8Array(32))).toString('base64url')},
  };
  const storage=await env.OUTBOUND_READ_RESULT_KEY.get();
  env.OUTBOUND_READ_RESULT_KEY.get=async()=>storage;
  const msg=async(kind,v)=>{
    const body=JSON.stringify({aud:OUTBOUND_AUDIENCE,site:pilotOrigin,grant:pg,nonce:nonce(),ts:Math.floor(Date.now()/1000),...v});
    const sig=await crypto.subtle.sign('Ed25519',pilotKeys.privateKey,new TextEncoder().encode('webactueel/wordpress-outbound-read/v1\n'+kind+'\n'+body));
    return {body,headers:{'content-type':'application/json','x-wp-read-binding':pg,'x-wp-read-signature':Buffer.from(sig).toString('base64url')}};
  };
  const url=kind=>OUTBOUND_AUDIENCE+'/wordpress/outbound/read/'+kind;
  const req=(kind,args)=>new Request(url(kind),{method:'POST',...args});
  await assert.rejects(queueTool({...env,OUTBOUND_READ_ENABLED:'0'},actor,pilot));
  const pollRequest=await msg('poll',{});
  assert.equal((await handleOutboundReadHttp(req('poll',pollRequest),{...env,OUTBOUND_READ_ENABLED:'0'})).status,404);
  assert.equal((await handleOutboundReadHttp(req('poll',pollRequest),{...env,OUTBOUND_READ_LIMIT:{limit:async()=>({success:false})}})).status,429);
  assert.equal((await handleOutboundReadHttp(req('poll',{...pollRequest,headers:{...pollRequest.headers,authorization:'Bearer not-valid-here'}}),env)).status,403);
  await assert.rejects(queueTool(env,actor,site)); // pilot must not act on any other site
  await assert.rejects(queueTool(env,actor,undefined));
  await assert.rejects(queueTool(env,actor,pilot,undefined,pilotOrigin));
  await assert.rejects(queueTool(env,actor,undefined,undefined,origin)); // suspended site
  await assert.rejects(queueTool(env,actor,undefined,undefined,'https://unknown.example.org'));
  await assert.rejects(queueTool(env,actor,undefined,undefined,pilotOrigin+'/invalid'));
  await assert.rejects(queueTool(env,{...actor,subject:'67890'},undefined,undefined,pilotOrigin));
  await assert.rejects(queueTool(env,{...actor,tenantId:'tenant-two'},undefined,undefined,pilotOrigin));
  await assert.rejects(queueTool(env,{...actor,scopes:[]},undefined,undefined,pilotOrigin));
  const pending=await queueTool(env,actor,undefined,undefined,pilotOrigin+'/');
  assert.equal(pending.site_id,pilot);
  assert.equal(pending.executed,false);
  assert.equal(pending.expires_in_seconds,OUTBOUND_JOB_TTL);
  assert.equal((await queueTool(env,actor,pilot,pending.job_id)).status,'pending_or_unavailable');
  const httpPoll=await handleOutboundReadHttp(req('poll',pollRequest),env);
  assert.equal(httpPoll.status,200);
  const httpJob=await httpPoll.json();
  assert.equal(httpJob.job,pending.job_id);
  const httpResult=await msg('result',{job:httpJob.job,lease:httpJob.lease,identity:draft});
  assert.equal((await handleOutboundReadHttp(req('result',httpResult),env)).status,204);
  assert.equal((await handleOutboundReadHttp(req('result',httpResult),env)).status,403);
  const collect=await queueTool(env,actor,undefined,pending.job_id,pilotOrigin);
  assert.equal(collect.executed,true);
  assert.deepEqual(collect.result,draft);
  assert.equal((await queueTool(env,actor,pilot,pending.job_id)).executed,false);
  const pair=createOutboundEnrollment({db,serverPublicKey:x,now:()=>t});
  await assert.rejects(pair.prepare(actor,site,pk)); // not the approved pilot
  await assert.rejects(pair.prepare(actor,pilot,pilotPk)); // cannot overwrite an active binding
  assert.equal(await pair.retire(actor,pilot,pg),true);
  const c1=await pair.prepare(actor,pilot,pilotPk);
  const dbChallenge=await get('SELECT challenge_hash FROM outbound_read_enrollment WHERE id=?',c1.id);
  assert.notEqual(dbChallenge.challenge_hash,c1.challenge);
  const makeProof=async(c,key=pilotKeys.privateKey)=>{
    const payload=['webactueel/wordpress-outbound-enrollment/v1',c.audience,c.origin,c.id,c.challenge,c.server_public_key,c.expires_at].join('\n');
    const sig=await crypto.subtle.sign('Ed25519',key,new TextEncoder().encode(payload));
    return {id:c.id,challenge:c.challenge,signature:Buffer.from(sig).toString('base64url')};
  };
  const invalid=await makeProof(c1,httpKey.privateKey);
  await assert.rejects(pair.complete(actor,pilot,invalid));
  const proof1=await makeProof(c1);
  await assert.rejects(pair.complete({...actor,subject:'67890'},pilot,proof1));
  const outcomes=await Promise.allSettled(Array.from({length:5},()=>pair.complete(actor,pilot,proof1)));
  assert.equal(outcomes.filter(v=>v.status==='fulfilled').length,1);
  const fresh=outcomes.find(v=>v.status==='fulfilled').value.binding_id;
  assert.notEqual(fresh,pg);
  await assert.rejects(pair.complete(actor,pilot,proof1));
  assert.equal(await pair.retire(actor,pilot,fresh),true);
  const c2=await pair.prepare(actor,pilot,pilotPk);
  t+=301;
  await assert.rejects(pair.complete(actor,pilot,await makeProof(c2)));
  const c3=await pair.prepare(actor,pilot,pilotPk);
  await run('UPDATE central_site_grants SET read_granted=0 WHERE site_id=?',pilot);
  await run('UPDATE central_site_grants SET read_granted=1 WHERE site_id=?',pilot);
  await assert.rejects(pair.complete(actor,pilot,await makeProof(c3)));
  assert.equal((await get('SELECT count(*) AS n FROM outbound_read_enrollment')).n,0);
  console.log('PASS: one-time outbound enrollment, key proof, scope, expiry, rotation and revocation.');
  const firstDb=await mf.getD1Database('FIRST','outbound-queue-test');
  for(const sql of [...base,...migration,...pinMigration])await firstDb.prepare(sql.trim()).run();
  await pin(firstDb,actor.tenantId,pilotOrigin,pilotPk);
  assert.deepEqual(await loadAuthorizedSites(firstDb,actor),[]);
  const initial=createOutboundFirstApproval({db:firstDb,tenant:actor.tenantId,ownerSubject:actor.subject,origin:pilotOrigin,sitePublicKey:pilotPk,serverPublicKey:x,now:()=>t});
  await assert.rejects(initial.prepare({...actor,subject:'67890'}));
  await assert.rejects(initial.prepare({...actor,verified:false}));
  assert.throws(()=>createPrivateOutboundFirstSetup({}));
  const badEnv={REGISTRY:firstDb,OUTBOUND_FIRST_SETUP_ENABLED:'1',MCP_SERVER_URL:OUTBOUND_AUDIENCE+'/mcp',AUTH_SERVER_URL:STAGING.issuer,
    OUTBOUND_FIRST_TENANT:actor.tenantId,OUTBOUND_FIRST_OWNER:actor.subject,
    OUTBOUND_FIRST_BROWSER_CLIENT_ID:'fixture-browser-client',OUTBOUND_FIRST_SERVER_PUBLIC_KEY:x,
    AUTH_SERVER:{validateToken:async(a)=>({audience:a,userId:'67890',scope:['sites:read'],props:{tenantId:actor.tenantId,userId:'67890'}})},
  };
  await assert.rejects(createPrivateOutboundFirstSetup(badEnv).prepare('invalid-fixture-token-1234',pilotOrigin));
  const initialChallenge=await initial.prepare(actor);
  assert.deepEqual(await loadAuthorizedSites(firstDb,actor),[]);
  await assert.rejects(initial.complete(actor,await makeProof(initialChallenge,httpKey.privateKey)));
  assert.deepEqual(await loadAuthorizedSites(firstDb,actor),[]);
  const initialProof=await makeProof(initialChallenge);
  const ready=await Promise.allSettled(Array.from({length:5},()=>initial.complete(actor,initialProof)));
  assert.equal(ready.filter(q=>q.status==='fulfilled').length,1);
  const enrolled=ready.find(q=>q.status==='fulfilled').value;
  assert.equal(enrolled.access,'read');
  const listed=await loadAuthorizedSites(firstDb,actor);
  assert.equal(listed.length,1);
  assert.equal(listed[0].site_url,pilotOrigin);
  const rights=await firstDb.prepare('SELECT read_granted,write_granted FROM central_site_grants WHERE site_id=?').bind(enrolled.site_id).first();
  assert.deepEqual(rights,{read_granted:1,write_granted:0});
  await assert.rejects(initial.complete(actor,initialProof));
  await firstDb.prepare("UPDATE central_site_grants SET read_granted=0 WHERE site_id=?").bind(enrolled.site_id).run();
  assert.deepEqual(await loadAuthorizedSites(firstDb,actor),[]);
  await assert.rejects(initial.prepare(actor)); // never use initial registration to restore revoked rights
  console.log('PASS: first approval on empty registry, only pinned owner and site key, atomic read-only enrollment, replay and restoration denied.');
  const bd=await mf.getD1Database('BROWSER','outbound-queue-test');
  const sessions=(await readFile(new URL('./schema-enrollment.sql',import.meta.url),'utf8')).split(/\r?\n/).filter(x=>!x.trimStart().startsWith('--')).join('\n').split(';').map(x=>x.trim()).filter(Boolean);
  const managementMigration=[];
  for(const name of ['schema-outbound-management-read.sql','schema-outbound-management-write.sql','schema-outbound-management-execution.sql'])
    managementMigration.push(...(await readFile(new URL('./'+name,import.meta.url),'utf8')).split('-- @statement')
      .map(sql=>sql.split(/\r?\n/).filter(line=>!line.trimStart().startsWith('--')).join('\n').trim()).filter(Boolean));
  for(const sql of [...base,...migration,...pinMigration,...originMigration,...sessions,...managementMigration])await bd.prepare(sql.trim()).run();
  await pin(bd,STAGING.tenant,pilotOrigin,pilotPk);
  await bd.prepare('INSERT INTO outbound_origin_approvals(origin,tenant_id,active) VALUES(?,?,1)').bind(secondOrigin,STAGING.tenant).run();
  const browserId='fixture-browser-client', temporary='fixture-short-lived-token-012345';
  let verified=true, receivedClaim;
  const claims=()=>({clientId:browserId,audience:STAGING.resource,userId:verified?actor.subject:'67890',
    props:{tenantId:STAGING.tenant,userId:verified?actor.subject:'67890'},scope:['sites:read']});
  const privateEnv={...env,...badEnv,REGISTRY:bd,OUTBOUND_FIRST_TENANT:STAGING.tenant,DEPLOYMENT_MODE:'staging',
    OUTBOUND_MANAGEMENT_READ_ENABLED:'1',OUTBOUND_MANAGEMENT_EXECUTION_ENABLED:'1',
    OUTBOUND_MANAGEMENT_WRITE_ENABLED:'1',OUTBOUND_MANAGEMENT_EXECUTION_WRITE_ENABLED:'1',
    OUTBOUND_MANAGEMENT_EXECUTION_ORIGIN:secondOrigin,AUTH_SERVER:{
    validateToken:async(_a,credential)=>credential===temporary?claims():null,
  }};
  const setup=createPrivateOutboundFirstSetup(privateEnv);
  const envBrowser={...privateEnv,OUTBOUND_FIRST_BROWSER_ENABLED:'1',DEPLOYMENT_MODE:'staging',ISSUER:STAGING.issuer,
    TENANT_ID:STAGING.tenant,GITHUB_ALLOWED_USER_ID:actor.subject,OUTBOUND_FIRST_BROWSER_CLIENT_ID:browserId,
    OUTBOUND_FIRST_BROWSER_SESSIONS:bd,OUTBOUND_FIRST_BROWSER_KEY:{get:async()=> 'a'.repeat(64)},
    OUTBOUND_FIRST_BROWSER_LIMIT:{limit:async({key})=>({success:key==='wordpress-outbound-setup'})},
    OUTBOUND_FIRST_SETUP:{prepare:async(...args)=>receivedClaim=await setup.prepare(...args),complete:(...args)=>setup.complete(...args),
      managementGrantPreview:(...args)=>setup.managementGrantPreview(...args),managementGrantConfirm:(...args)=>setup.managementGrantConfirm(...args)}};
  const ctrl=createOutboundFirstBrowser({env:envBrowser,exchangeCentral:async i=>{
    assert.equal(i.client_id,browserId);assert.equal(i.redirect_uri,STAGING.issuer+firstBrowserPaths.callback);
    assert.match(i.code_verifier,/^[a-f0-9]{64}$/);
    return {access_token:temporary,token_type:'Bearer',expires_in:300};
  },validateCentral:async token=>token===temporary?claims():null});
  const web=(path,options)=>new Request(STAGING.issuer+path,options);
  const post=(path,args,headers={})=>web(path,{method:'POST',headers:{'content-type':'application/json',...headers},body:JSON.stringify(args)});
  const h=async s=>Buffer.from(await crypto.subtle.digest('SHA-256',new TextEncoder().encode(s))).toString('hex');
  const begin=async(origin=pilotOrigin,siteKey=pilotPk)=>{
    const verifier=crypto.randomUUID().replaceAll('-','')+crypto.randomUUID().replaceAll('-',''),siteState='b'.repeat(64);
    const rr=await ctrl.fetch(web(firstBrowserPaths.setup+'?'+new URLSearchParams({site:origin,site_key:siteKey,state:siteState,code_challenge:await h(verifier)})));
    assert.equal(rr.status,303);
    const redirect=new URL(rr.headers.get('location'));
    const oauthState=redirect.searchParams.get('state');
    const url=firstBrowserPaths.callback+'?'+new URLSearchParams({state:oauthState,code:'fixture-code-1234'});
    return {url,oauthState,session:rr.headers.get('set-cookie').split(';')[0],verifier,siteState,origin};
  };
  const browserActor={...actor,tenantId:STAGING.tenant};
  const appSetup={...envBrowser,OUTBOUND_READ_ENABLED:'1',OUTBOUND_READ_LIMIT:env.OUTBOUND_READ_LIMIT,OUTBOUND_READ_JOB_SIGNER:env.OUTBOUND_READ_JOB_SIGNER,OUTBOUND_READ_RESULT_KEY:env.OUTBOUND_READ_RESULT_KEY};
  assert.equal(outboundConfigurationUrl(appSetup,browserActor),STAGING.issuer+firstBrowserPaths.setup);
  assert.throws(()=>outboundConfigurationUrl(appSetup,{...browserActor,subject:'67890'}));
  const landing=await ctrl.fetch(web(firstBrowserPaths.setup));
  assert.equal(landing.status,200);assert.doesNotMatch(await landing.text(),/<textarea|<input/);
  const sessionCount=async()=>Number((await bd.prepare('SELECT COUNT(*) AS n FROM central_enrollment_sessions').first()).n);
  const beforeAttribution=await sessionCount();
  const attributed=await ctrl.fetch(web(firstBrowserPaths.setup+'?utm_source=chatgpt.com'));
  assert.equal(attributed.status,200);
  assert.equal(attributed.headers.get('set-cookie'),null);
  assert.equal(attributed.headers.get('location'),null);
  assert.doesNotMatch(await attributed.text(),/<textarea|<input/);
  for(const suffix of ['?utm_source=other.example.org','?utm_source=chatgpt.com&utm_source=chatgpt.com','?utm_source=chatgpt.com&site='+encodeURIComponent(pilotOrigin)]){
    assert.equal((await ctrl.fetch(web(firstBrowserPaths.setup+suffix))).status,403);
  }
  assert.equal((await ctrl.fetch(web(firstBrowserPaths.callback+'?utm_source=chatgpt.com'))).status,403);
  assert.equal(await sessionCount(),beforeAttribution);
  console.log('PASS: exact public ChatGPT attribution is read-only, all enrollment and callback parameters remain strict.');
  assert.equal((await ctrl.fetch(post(firstBrowserPaths.setup,{intent:'begin',site:pilotOrigin}))).status,403);
  const unknown=await begin('https://unknown.example.org');
  assert.equal((await ctrl.fetch(web(unknown.url,{headers:{cookie:unknown.session}}))).status,403);
  assert.equal((await bd.prepare('SELECT count(*) AS n FROM outbound_site_pins').first()).n,1);
  const wrong=await begin();verified=false;
  assert.equal((await ctrl.fetch(web(wrong.url,{headers:{cookie:wrong.session}}))).status,403);
  verified=true;
  const login=await begin();
  assert.equal(await outboundConsentOrigin(envBrowser,web('/authorize',{headers:{cookie:login.session}}),login.oauthState),pilotOrigin);
  await assert.rejects(outboundConsentOrigin(envBrowser,web('/authorize'),login.oauthState));
  assert.equal((await ctrl.fetch(web(login.url))).status,403);
  const connected=await ctrl.fetch(web(login.url,{headers:{cookie:login.session}}));
  assert.equal(connected.status,303);assert.equal(connected.headers.get('cache-control'),'no-store');
  const callback=new URL(connected.headers.get('location'));
  assert.equal(callback.origin,pilotOrigin);assert.equal(callback.pathname,'/wp-admin/admin-post.php');
  assert.equal(callback.searchParams.get('action'),'wpconnector_outbound_return');
  assert.equal(callback.searchParams.get('state'),login.siteState);
  assert(!callback.href.includes(temporary));assert(!callback.href.includes(receivedClaim.challenge));
  const code=callback.searchParams.get('code');
  const payload={code,verifier:login.verifier,site:pilotOrigin};
  assert.deepEqual(await loadAuthorizedSites(bd,browserActor),[]);
  assert.equal((await ctrl.fetch(post(firstBrowserPaths.exchange,{...payload,verifier:'a'.repeat(64)}))).status,403);
  assert.equal((await ctrl.fetch(post(firstBrowserPaths.exchange,payload,{origin:pilotOrigin}))).status,403);
  const exchanged=await ctrl.fetch(post(firstBrowserPaths.exchange,payload));assert.equal(exchanged.status,200);
  const firstExchange=await exchanged.json();
  assert.deepEqual(firstExchange.claim,receivedClaim);assert(!JSON.stringify(firstExchange).includes(temporary));
  assert.equal((await ctrl.fetch(post(firstBrowserPaths.exchange,payload))).status,403);
  const proof=await makeProof(firstExchange.claim);
  const finish={code:firstExchange.code,verifier:login.verifier,site:pilotOrigin,proof};
  const complete=await ctrl.fetch(post(firstBrowserPaths.finish,finish));assert.equal(complete.status,200);
  const receipt=await complete.json();assert.equal(receipt.origin,pilotOrigin);assert.equal(receipt.access,'read');
  assert.equal((await ctrl.fetch(post(firstBrowserPaths.finish,finish))).status,403);
  assert.equal((await loadAuthorizedSites(bd,browserActor))[0].site_url,pilotOrigin);
  // Fresh session may recover the exact current binding, without new rights.
  const recovery=await begin(),recoveryReturn=await ctrl.fetch(web(recovery.url,{headers:{cookie:recovery.session}}));
  assert.equal(recoveryReturn.status,303);
  const recoveredCode=new URL(recoveryReturn.headers.get('location')).searchParams.get('code');
  const recoveredExchange=await (await ctrl.fetch(post(firstBrowserPaths.exchange,{code:recoveredCode,verifier:recovery.verifier,site:pilotOrigin}))).json();
  assert(!Object.hasOwn(recoveredExchange.claim,'recovery_binding'));
  const recovered=await ctrl.fetch(post(firstBrowserPaths.finish,{code:recoveredExchange.code,verifier:recovery.verifier,site:pilotOrigin,proof:await makeProof(recoveredExchange.claim)}));
  assert.equal(recovered.status,200);assert.equal((await recovered.json()).binding_id,receipt.binding_id);
  console.log('PASS: exact owner consent, fixed HTTPS browser return, one-use PKCE server exchange, no manual challenge and exact-binding recovery.');
  // A second independently approved origin automatically pins its new key,
  // but only after the same owner login, local site proof and atomic grant.
  const secondLogin=await begin(secondOrigin,pk2);
  const secondConnected=await ctrl.fetch(web(secondLogin.url,{headers:{cookie:secondLogin.session}}));assert.equal(secondConnected.status,303);
  const secondCode=new URL(secondConnected.headers.get('location')).searchParams.get('code');
  assert.equal((await bd.prepare('SELECT count(*) AS n FROM outbound_site_pins WHERE origin=?').bind(secondOrigin).first()).n,0);
  const secondExchange=await (await ctrl.fetch(post(firstBrowserPaths.exchange,{code:secondCode,verifier:secondLogin.verifier,site:secondOrigin}))).json();
  assert.equal(secondExchange.claim.origin,secondOrigin);
  const secondProof=await makeProof(secondExchange.claim,keys2.privateKey);
  await assert.rejects(setup.complete(temporary,pilotOrigin,secondProof,pilotPk));
  await assert.rejects(setup.complete(temporary,secondOrigin,await makeProof(secondExchange.claim,pilotKeys.privateKey),pk2));
  const secondComplete=await ctrl.fetch(post(firstBrowserPaths.finish,{code:secondExchange.code,verifier:secondLogin.verifier,site:secondOrigin,proof:secondProof}));
  assert.equal(secondComplete.status,200);
  assert.equal(await outboundSiteKey(bd,STAGING.tenant,secondOrigin,x),pk2);
  const enrolledSites=await loadAuthorizedSites(bd,browserActor);
  assert.deepEqual(enrolledSites.map(s=>s.site_url).sort(),[pilotOrigin,secondOrigin].sort());
  const brSite=enrolledSites.find(s=>s.site_url===pilotOrigin).site_id;
  const secondSite=enrolledSites.find(s=>s.site_url===secondOrigin).site_id;
  const brBinding=await bd.prepare('SELECT id FROM outbound_current_bindings WHERE site_id=?').bind(brSite).first();
  const cloud={...env,REGISTRY:bd};
  await queueTool(cloud,browserActor,brSite);
  const secondPending=await queueTool(cloud,browserActor,secondSite);
  const secondBinding=await bd.prepare('SELECT id FROM outbound_current_bindings WHERE site_id=?').bind(secondSite).first();
  const centralWrite=async site=>(await bd.prepare('SELECT write_granted FROM central_site_grants WHERE site_id=?').bind(site).first()).write_granted;
  const managementLogin=async()=>{
    const start=await ctrl.fetch(web(firstBrowserPaths.management));assert.equal(start.status,303);
    const state=new URL(start.headers.get('location')).searchParams.get('state');
    const cookie=start.headers.get('set-cookie').split(';')[0];
    assert.equal(await outboundConsentOrigin(envBrowser,web('/authorize',{headers:{cookie}}),state),secondOrigin);
    const page=await ctrl.fetch(web(firstBrowserPaths.callback+'?'+new URLSearchParams({state,code:'fixture-code-1234'}),{headers:{cookie}}));
    assert.equal(page.status,200);const content=await page.text();assert(!content.includes(temporary));
    return {content,referrerPolicy:page.headers.get('referrer-policy'),cookie:page.headers.get('set-cookie').split(';')[0],handle:content.match(/name="handle" value="([a-f0-9]{64})"/)?.[1]};
  };
  assert.equal((await ctrl.fetch(web(firstBrowserPaths.management+'?site='+encodeURIComponent(pilotOrigin)))).status,403);
  assert.equal((await ctrl.fetch(web(firstBrowserPaths.management+'?site='+encodeURIComponent(secondOrigin)+'&site='+encodeURIComponent(pilotOrigin)))).status,403);
  assert.equal((await ctrl.fetch(web(firstBrowserPaths.management+'?site='+encodeURIComponent(secondOrigin)))).status,303);
  const unavailable=await managementLogin();
  assert.equal(unavailable.handle,undefined);
  assert.equal(unavailable.referrerPolicy,'no-referrer');
  assert.equal(await centralWrite(secondSite),0);
  await assert.rejects(setup.managementGrantPreview(temporary,pilotOrigin));
  let epoch='e'.repeat(64),expiry=Math.floor(Date.now()/1000)+3600;
  const localPoll=async (actions,kind='poll',ts=Math.floor(Date.now()/1000),expected=204)=>{
    const data=JSON.stringify({aud:OUTBOUND_AUDIENCE,site:secondOrigin,grant:secondBinding.id,nonce:nonce(),ts,epoch,consent_exp:expiry,actions});
    const sig=await crypto.subtle.sign('Ed25519',keys2.privateKey,new TextEncoder().encode('webactueel/wordpress-outbound-management-read/v1\n'+kind+'\n'+data));
    const response=await handleManagementReadHttp(new Request(OUTBOUND_AUDIENCE+'/wordpress/outbound/management-read/'+kind,{method:'POST',headers:{'content-type':'application/json','x-wp-read-binding':secondBinding.id,'x-wp-read-signature':Buffer.from(sig).toString('base64url')},body:data}),privateEnv);
    assert.equal(response.status,expected);
  };
  const localRevoke=async()=>{
    const data=JSON.stringify({aud:OUTBOUND_AUDIENCE,site:secondOrigin,grant:secondBinding.id,nonce:nonce(),ts:Math.floor(Date.now()/1000),epoch});
    const sig=await crypto.subtle.sign('Ed25519',keys2.privateKey,new TextEncoder().encode('webactueel/wordpress-outbound-management-read/v1\nrevoke\n'+data));
    const response=await handleManagementReadHttp(new Request(OUTBOUND_AUDIENCE+'/wordpress/outbound/management-read/revoke',{method:'POST',headers:{'content-type':'application/json','x-wp-read-binding':secondBinding.id,'x-wp-read-signature':Buffer.from(sig).toString('base64url')},body:data}),privateEnv);
    assert.equal(response.status,204);
  };
  const profile=['connector.batch','site.identity.update','acf.field_groups'],announcedAt=Math.floor(Date.now()/1000);
  await localPoll(profile,'announce',announcedAt);
  assert.equal(await centralWrite(secondSite),0); // Local inventory alone must not promote to central write consent.
  const stagingApproval=await managementLogin();
  assert.match(stagingApproval.content,/Centrale staging-schrijfrechten/);
  assert.equal(stagingApproval.referrerPolicy,'strict-origin');
  assert.match(stagingApproval.content,/Centrale schrijftoegang toestaan/);
  assert.match(stagingApproval.handle,/^[a-f0-9]{64}$/);
  const confirmed=await ctrl.fetch(web(firstBrowserPaths.managementConfirm,{method:'POST',
    headers:{cookie:stagingApproval.cookie,origin:STAGING.issuer,'content-type':'application/x-www-form-urlencoded'},
    body:new URLSearchParams({handle:stagingApproval.handle,decision:'approve'})}));
  assert.equal(confirmed.status,200);
  assert.match(await confirmed.text(),/opgeslagen/);
  assert.equal(await centralWrite(secondSite),1);
  assert.equal(await centralWrite(brSite),0);
  const pendingManagement=nonce();
  await bd.prepare("INSERT INTO outbound_management_read_jobs(id,binding_id,epoch,action,expires_at,state) VALUES(?,?,?,'acf.field_groups',?,'queued')").bind(pendingManagement,secondBinding.id,epoch,expiry).run();
  await localPoll(profile,'announce',announcedAt+1);
  assert.deepEqual(await bd.prepare('SELECT state,lease,lease_until FROM outbound_management_read_jobs WHERE id=?').bind(pendingManagement).first(),{state:'queued',lease:null,lease_until:null});
  assert.equal(await centralWrite(secondSite),1);
  await localPoll(['connector.batch','acf.field_groups'],'announce',announcedAt+2);
  assert.equal(await centralWrite(secondSite),0); // No known write action remains in this legacy signed payload.
  await localPoll(profile,'announce',announcedAt+3);
  assert.equal(await centralWrite(secondSite),0); // A renewed action grant cannot restore revoked permission.
  await localPoll(profile,'announce',announcedAt+3,403);
  assert.equal(await centralWrite(secondSite),0);
  const renewedApproval=await managementLogin();
  const renewedConfirmed=await ctrl.fetch(web(firstBrowserPaths.managementConfirm,{method:'POST',
    headers:{cookie:renewedApproval.cookie,origin:STAGING.issuer,'content-type':'application/x-www-form-urlencoded'},
    body:new URLSearchParams({handle:renewedApproval.handle,decision:'approve'})}));
  assert.equal(renewedConfirmed.status,200);
  assert.equal(await centralWrite(secondSite),1);
  const status=await managementLogin();assert.match(status.content,/Centrale schrijfrechten: actief/);
  assert.match(status.content,/automatisch/);assert.match(status.content,/Centrale schrijftoegang intrekken/);
  await localRevoke();
  assert.equal(await centralWrite(secondSite),0);
  // A local revoke retires its epoch permanently. Re-authorize with a fresh
  // owner epoch before testing central approval; central approval must never
  // revive the revoked epoch or bypass the local owner signature.
  epoch='f'.repeat(64);
  await localPoll(profile,'announce',announcedAt+4);
  assert.equal(await centralWrite(secondSite),0);
  const metadataApproval=await managementLogin();
  const metadataConfirmed=await ctrl.fetch(web(firstBrowserPaths.managementConfirm,{method:'POST',
    headers:{cookie:metadataApproval.cookie,'sec-fetch-site':'same-origin','sec-fetch-mode':'navigate','content-type':'application/x-www-form-urlencoded'},
    body:new URLSearchParams({handle:metadataApproval.handle,decision:'approve'})}));
  assert.equal(metadataConfirmed.status,200);
  assert.match(await metadataConfirmed.text(),/opgeslagen/);
  assert.equal(await centralWrite(secondSite),1);
  await localRevoke();
  assert.equal(await centralWrite(secondSite),0);
  await bd.prepare('DELETE FROM outbound_management_read_jobs WHERE id=?').bind(pendingManagement).run();
  assert.equal(await centralWrite(brSite),0);
  console.log('PASS: signed local profile announcement never promotes a central write grant; explicit owner approval remains independent, revocation retires writes, and announce never leases jobs.');
  const message2=async(kind,payload,key=keys2.privateKey,origin=secondOrigin)=>{
    const body=JSON.stringify({aud:OUTBOUND_AUDIENCE,site:origin,grant:secondBinding.id,nonce:nonce(),ts:Math.floor(Date.now()/1000),...payload});
    const sig=await crypto.subtle.sign('Ed25519',key,new TextEncoder().encode('webactueel/wordpress-outbound-read/v1\n'+kind+'\n'+body));
    return req(kind,{body,headers:{'content-type':'application/json','x-wp-read-binding':secondBinding.id,'x-wp-read-signature':Buffer.from(sig).toString('base64url')}});
  };
  assert.equal((await handleOutboundReadHttp(await message2('poll',{},pilotKeys.privateKey),cloud)).status,403);
  assert.equal((await handleOutboundReadHttp(await message2('poll',{},keys2.privateKey,pilotOrigin),cloud)).status,403);
  const secondPoll=await handleOutboundReadHttp(await message2('poll',{}),cloud);
  assert.equal(secondPoll.status,200);
  const secondJob=await secondPoll.json();
  assert.equal(secondJob.job,secondPending.job_id);
  assert.equal((await handleOutboundReadHttp(await message2('result',{job:secondJob.job,lease:secondJob.lease,identity:draft}),cloud)).status,204);
  assert.equal((await queueTool(cloud,browserActor,brSite,secondPending.job_id)).executed,false);
  const revokeBody=JSON.stringify({aud:OUTBOUND_AUDIENCE,site:pilotOrigin,grant:brBinding.id,nonce:nonce(),ts:Math.floor(Date.now()/1000)});
  const revBytes=await crypto.subtle.sign('Ed25519',pilotKeys.privateKey,new TextEncoder().encode('webactueel/wordpress-outbound-read/v1\nrevoke\n'+revokeBody));
  const revCase=req('revoke',{body:revokeBody,headers:{'content-type':'application/json','x-wp-read-binding':brBinding.id,'x-wp-read-signature':Buffer.from(revBytes).toString('base64url')}});
  assert.equal((await handleOutboundReadHttp(revCase.clone(),cloud)).status,204);
  assert.equal((await handleOutboundReadHttp(revCase,cloud)).status,403);
  assert.equal((await bd.prepare('SELECT count(*) AS n FROM outbound_read_jobs').first()).n,1);
  await assert.rejects(queueTool(cloud,browserActor,brSite));
  await assert.rejects(queueTool(cloud,browserActor,undefined,undefined,pilotOrigin));
  assert.deepEqual((await queueTool(cloud,browserActor,undefined,secondPending.job_id,secondOrigin)).result,draft);
  assert.equal((await bd.prepare('SELECT count(*) AS n FROM outbound_read_jobs').first()).n,0);
  console.log('PASS: two independently enrolled sites, isolated signatures, jobs, results, allowlist and revocation.');
  // Renewal uses the same authenticated controller; it never restores
  // central rights or accepts a proof for an active/foreign enrollment.
  const renewedClaim=await setup.prepare(temporary,pilotOrigin);
  const renewedResult=await setup.complete(temporary,pilotOrigin,await makeProof(renewedClaim));
  assert.equal(renewedResult.site_id,brSite);
  assert.notEqual(renewedResult.binding_id,brBinding.id);
  await assert.rejects(setup.prepare(temporary,pilotOrigin));
  const retiredJob=await queueTool(cloud,browserActor,secondSite);
  await bd.prepare('UPDATE outbound_site_pins SET active=0 WHERE origin=? AND tenant_id=?').bind(secondOrigin,STAGING.tenant).run();
  assert.equal((await handleOutboundReadHttp(await message2('poll',{}),cloud)).status,403);
  await assert.rejects(queueTool(cloud,browserActor,secondSite,retiredJob.job_id));
  assert.equal((await bd.prepare('SELECT count(*) AS n FROM outbound_read_jobs WHERE binding_id=?').bind(secondBinding.id).first()).n,0);
  await assert.rejects(bd.prepare('UPDATE outbound_site_pins SET active=1 WHERE origin=?').bind(secondOrigin).run());
  await assert.rejects(bd.prepare('DELETE FROM outbound_site_pins WHERE origin=?').bind(secondOrigin).run());
  await assert.rejects(pin(bd,STAGING.tenant,'https://other.example.org',pk2));
  const thirdKeys=await crypto.subtle.generateKey('Ed25519',true,['sign','verify']);
  const pk3=(await crypto.subtle.exportKey('jwk',thirdKeys.publicKey)).x;
  await pin(bd,STAGING.tenant,secondOrigin,pk3);
  const rotation=await setup.prepare(temporary,secondOrigin);
  await assert.rejects(setup.complete(temporary,secondOrigin,await makeProof(rotation,keys2.privateKey)));
  const rotated=await setup.complete(temporary,secondOrigin,await makeProof(rotation,thirdKeys.privateKey));
  assert.equal(rotated.site_id,secondSite);
  assert.notEqual(rotated.binding_id,secondBinding.id);
  const unaffected=await queueTool(cloud,browserActor,brSite);
  assert.equal(unaffected.executed,false);
  await bd.prepare('UPDATE central_site_grants SET read_granted=0 WHERE site_id=?').bind(brSite).run();
  await assert.rejects(setup.prepare(temporary,pilotOrigin));
  assert.deepEqual((await loadAuthorizedSites(bd,browserActor)).map(s=>s.site_url),[secondOrigin]);
  console.log('PASS: signed WordPress revocation and same-controller renewal; revoked central rights cannot be restored.');
  // 220 operator pins fit in the same registry, no per-site Worker bindings.
  // The additional synthetic pins are not enrolled and must not grant access.
  const fleet=Array.from({length:218},(_,i)=>{
    const bytes=Buffer.alloc(32,0x5a);bytes.writeUInt32BE(i,0);
    return bd.prepare('INSERT INTO outbound_site_pins(id,tenant_id,origin,public_key,active) VALUES(?,?,?,?,1)')
      .bind(crypto.randomUUID().replaceAll('-',''),STAGING.tenant,'https://fleet-'+i+'.example.org',bytes.toString('base64url'));
  });
  for(let i=0;i<fleet.length;i+=50)await bd.batch(fleet.slice(i,i+50));
  assert.equal((await bd.prepare('SELECT count(*) AS n FROM outbound_site_pins WHERE active=1').first()).n,220);
  assert.equal(await outboundSiteKey(bd,STAGING.tenant,'https://fleet-217.example.org',x),Buffer.concat([Buffer.from([0,0,0,217]),Buffer.alloc(28,0x5a)]).toString('base64url'));
  await assert.rejects(outboundSiteKey(bd,'different-tenant','https://fleet-217.example.org',x));
  assert.deepEqual((await loadAuthorizedSites(bd,browserActor)).map(s=>s.site_url),[secondOrigin]);
  // A separate synthetic fleet needs only approved origins before connecting.
  const approved=Array.from({length:220},(_,i)=>bd.prepare('INSERT INTO outbound_origin_approvals(origin,tenant_id,active) VALUES(?,?,1)')
    .bind('https://approved-site-'+i+'.example.net',STAGING.tenant));
  for(let i=0;i<approved.length;i+=50)await bd.batch(approved.slice(i,i+50));
  const newOrigin='https://approved-site-219.example.net';
  const newKeys=await crypto.subtle.generateKey('Ed25519',true,['sign','verify']);
  const newKey=(await crypto.subtle.exportKey('jwk',newKeys.publicKey)).x;
  const newClaim=await setup.prepare(temporary,newOrigin,newKey);
  assert.equal((await bd.prepare('SELECT COUNT(*) AS n FROM outbound_site_pins WHERE origin=?').bind(newOrigin).first()).n,0);
  await assert.rejects(setup.complete(temporary,newOrigin,await makeProof(newClaim,keys2.privateKey),newKey));
  const newSite=await setup.complete(temporary,newOrigin,await makeProof(newClaim,newKeys.privateKey),newKey);
  assert.equal(await outboundSiteKey(bd,STAGING.tenant,newOrigin,x),newKey);
  assert.equal((await bd.prepare('SELECT COUNT(*) AS n FROM outbound_origin_approvals WHERE origin LIKE ? AND active=1').bind('https://approved-site-%').first()).n,220);
  assert.equal((await bd.prepare('SELECT COUNT(*) AS n FROM outbound_current_bindings WHERE site_id=?').bind(newSite.site_id).first()).n,1);
  await bd.prepare('UPDATE outbound_origin_approvals SET active=0 WHERE origin=?').bind(newOrigin).run();
  await assert.rejects(setup.prepare(temporary,newOrigin,newKey));
  assert.equal((await bd.prepare('SELECT COUNT(*) AS n FROM outbound_current_bindings WHERE site_id=?').bind(newSite.site_id).first()).n,0);
  await assert.rejects(queueTool(cloud,browserActor,newSite.site_id));
  console.log('PASS: 220 independent operator pins and 220 origin-only approvals; no implicit bindings, no per-site environment variables.');
  console.log('PASS: D1 queue, encrypted result, concurrent one-use claim/disclosure, stale lease, independent real registry revocation paths.');
} finally {
  await mf.dispose();
}
