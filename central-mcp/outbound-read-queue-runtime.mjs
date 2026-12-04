import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { Miniflare,convertV4MiniflareOptions } from 'miniflare';
import { createOutboundReadQueue } from './src/outbound-read-queue.mjs';
import { OUTBOUND_ACTION,OUTBOUND_AUDIENCE } from './src/outbound-read-protocol.mjs';
import { handleOutboundReadHttp,queueTool } from './src/outbound-read-http.mjs';
import { STAGING } from './staging-config.mjs';
import { createOutboundEnrollment } from './src/outbound-read-enrollment.mjs';
import { createOutboundFirstApproval,createPrivateOutboundFirstSetup } from './src/outbound-first-approval.mjs';
import { createOutboundFirstBrowser,firstBrowserPaths } from './auth/src/outbound-first-browser.mjs';
import { loadAuthorizedSites } from './src/registry.mjs';

const mf=new Miniflare(await convertV4MiniflareOptions({host:'127.0.0.1',port:0,workers:[{
  name:'outbound-queue-test',modules:true,script:'export default {fetch(){return new Response(null,{status:404})}}',
  d1Databases:{DB:'outbound-queue-fixture',FIRST:'outbound-first-fixture',BROWSER:'outbound-browser-fixture'},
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
  const q=createOutboundReadQueue({db,jobKey:signer.privateKey,resultKey:cipher,now:()=>t,allowedOrigin:'https://fixture.example.org'});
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

  const pilot='site-pilot', pilotOrigin='https://andrewbaeten.nl', pg='d'.repeat(32);
  await run("INSERT INTO central_sites(id,tenant_id,canonical_origin,status,origin_verified) VALUES(?,?,?,'active',1)",pilot,actor.tenantId,pilotOrigin);
  await run("INSERT INTO central_site_grants(site_id,tenant_id,subject,read_granted) VALUES(?,?,?,1)",pilot,actor.tenantId,actor.subject);
  await run('INSERT INTO outbound_read_bindings VALUES(?,?,?,?,?,?,1)',pg,actor.tenantId,pilot,actor.subject,pilotOrigin,pk);
  const httpKey=await crypto.subtle.generateKey('Ed25519',true,['sign','verify']);
  const {kty,crv,x,d}=await crypto.subtle.exportKey('jwk',httpKey.privateKey);
  const env={REGISTRY:db,MCP_SERVER_URL:STAGING.resource,AUTH_SERVER_URL:STAGING.issuer,
    OUTBOUND_READ_ENABLED:'1',OUTBOUND_READ_SITE:pilotOrigin,OUTBOUND_FIRST_SERVER_PUBLIC_KEY:x,
    OUTBOUND_READ_LIMIT:{limit:async({key})=>({success:key==='wordpress-outbound-read-pilot'})},
    OUTBOUND_READ_JOB_SIGNER:{get:async()=>JSON.stringify({kty,crv,x,d})},
    OUTBOUND_READ_RESULT_KEY:{get:async()=>Buffer.from(crypto.getRandomValues(new Uint8Array(32))).toString('base64url')},
  };
  const storage=await env.OUTBOUND_READ_RESULT_KEY.get();
  env.OUTBOUND_READ_RESULT_KEY.get=async()=>storage;
  const msg=async(kind,v)=>{
    const body=JSON.stringify({aud:OUTBOUND_AUDIENCE,site:pilotOrigin,grant:pg,nonce:nonce(),ts:Math.floor(Date.now()/1000),...v});
    const sig=await crypto.subtle.sign('Ed25519',keys.privateKey,new TextEncoder().encode('webactueel/wordpress-outbound-read/v1\n'+kind+'\n'+body));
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
  const pending=await queueTool(env,actor,pilot);
  assert.equal(pending.executed,false);
  assert.equal((await queueTool(env,actor,pilot,pending.job_id)).status,'pending_or_unavailable');
  const httpPoll=await handleOutboundReadHttp(req('poll',pollRequest),env);
  assert.equal(httpPoll.status,200);
  const httpJob=await httpPoll.json();
  assert.equal(httpJob.job,pending.job_id);
  const httpResult=await msg('result',{job:httpJob.job,lease:httpJob.lease,identity:draft});
  assert.equal((await handleOutboundReadHttp(req('result',httpResult),env)).status,204);
  assert.equal((await handleOutboundReadHttp(req('result',httpResult),env)).status,403);
  const collect=await queueTool(env,actor,pilot,pending.job_id);
  assert.equal(collect.executed,true);
  assert.deepEqual(collect.result,draft);
  assert.equal((await queueTool(env,actor,pilot,pending.job_id)).executed,false);
  const pair=createOutboundEnrollment({db,serverPublicKey:x,now:()=>t});
  await assert.rejects(pair.prepare(actor,site,pk)); // not the approved pilot
  await assert.rejects(pair.prepare(actor,pilot,pk)); // cannot overwrite an active binding
  assert.equal(await pair.retire(actor,pilot,pg),true);
  const c1=await pair.prepare(actor,pilot,pk);
  const dbChallenge=await get('SELECT challenge_hash FROM outbound_read_enrollment WHERE id=?',c1.id);
  assert.notEqual(dbChallenge.challenge_hash,c1.challenge);
  const makeProof=async(c,key=keys.privateKey)=>{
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
  const c2=await pair.prepare(actor,pilot,pk);
  t+=301;
  await assert.rejects(pair.complete(actor,pilot,await makeProof(c2)));
  const c3=await pair.prepare(actor,pilot,pk);
  await run('UPDATE central_site_grants SET read_granted=0 WHERE site_id=?',pilot);
  await run('UPDATE central_site_grants SET read_granted=1 WHERE site_id=?',pilot);
  await assert.rejects(pair.complete(actor,pilot,await makeProof(c3)));
  assert.equal((await get('SELECT count(*) AS n FROM outbound_read_enrollment')).n,0);
  console.log('PASS: one-time outbound enrollment, key proof, scope, expiry, rotation and revocation.');
  const firstDb=await mf.getD1Database('FIRST','outbound-queue-test');
  for(const sql of [...base,...migration])await firstDb.prepare(sql.trim()).run();
  assert.deepEqual(await loadAuthorizedSites(firstDb,actor),[]);
  const initial=createOutboundFirstApproval({db:firstDb,tenant:actor.tenantId,ownerSubject:actor.subject,sitePublicKey:pk,serverPublicKey:x,now:()=>t});
  await assert.rejects(initial.prepare({...actor,subject:'67890'}));
  await assert.rejects(initial.prepare({...actor,verified:false}));
  assert.throws(()=>createPrivateOutboundFirstSetup({}));
  const badEnv={REGISTRY:firstDb,OUTBOUND_FIRST_SETUP_ENABLED:'1',MCP_SERVER_URL:OUTBOUND_AUDIENCE+'/mcp',AUTH_SERVER_URL:STAGING.issuer,
    OUTBOUND_READ_SITE:pilotOrigin,OUTBOUND_FIRST_TENANT:actor.tenantId,OUTBOUND_FIRST_OWNER:actor.subject,
    OUTBOUND_FIRST_SITE_PUBLIC_KEY:pk,OUTBOUND_FIRST_SERVER_PUBLIC_KEY:x,
    AUTH_SERVER:{validateToken:async(a)=>({audience:a,userId:'67890',scope:['sites:read'],props:{tenantId:actor.tenantId,userId:'67890'}})},
  };
  await assert.rejects(createPrivateOutboundFirstSetup(badEnv).prepare('invalid-fixture-token-1234'));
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
  for(const sql of [...base,...migration,...sessions])await bd.prepare(sql.trim()).run();
  const browserId='fixture-browser-client', temporary='fixture-short-lived-token-012345';
  let verified=true, receivedClaim;
  const claims=()=>({clientId:browserId,audience:STAGING.resource,userId:verified?actor.subject:'67890',
    props:{tenantId:STAGING.tenant,userId:verified?actor.subject:'67890'},scope:['sites:read']});
  const privateEnv={...badEnv,REGISTRY:bd,OUTBOUND_FIRST_TENANT:STAGING.tenant,AUTH_SERVER:{
    validateToken:async(_a,credential)=>credential===temporary?claims():null,
  }};
  const setup=createPrivateOutboundFirstSetup(privateEnv);
  const envBrowser={...privateEnv,OUTBOUND_FIRST_BROWSER_ENABLED:'1',DEPLOYMENT_MODE:'staging',ISSUER:STAGING.issuer,
    TENANT_ID:STAGING.tenant,GITHUB_ALLOWED_USER_ID:actor.subject,OUTBOUND_FIRST_BROWSER_CLIENT_ID:browserId,
    OUTBOUND_FIRST_BROWSER_SESSIONS:bd,OUTBOUND_FIRST_BROWSER_KEY:{get:async()=> 'a'.repeat(64)},
    OUTBOUND_FIRST_SETUP:{prepare:async token=>receivedClaim=await setup.prepare(token),complete:(token,proof)=>setup.complete(token,proof)}};
  const ctrl=createOutboundFirstBrowser({env:envBrowser,exchangeCentral:async i=>{
    assert.equal(i.client_id,browserId);assert.equal(i.redirect_uri,STAGING.issuer+firstBrowserPaths.callback);
    assert.match(i.code_verifier,/^[a-f0-9]{64}$/);
    return {access_token:temporary,token_type:'Bearer',expires_in:300};
  },validateCentral:async token=>token===temporary?claims():null});
  const web=(path,options)=>new Request(STAGING.issuer+path,options);
  const post=(path,args,session,origin=STAGING.issuer)=>web(path,{method:'POST',headers:{
    'content-type':'application/x-www-form-urlencoded',origin,...(session?{cookie:session}:{}),
  },body:new URLSearchParams(args)});
  const begin=async()=>{
    const rr=await ctrl.fetch(post(firstBrowserPaths.setup,{intent:'begin'}));
    assert.equal(rr.status,303);
    const redirect=new URL(rr.headers.get('location'));
    const url=firstBrowserPaths.callback+'?'+new URLSearchParams({state:redirect.searchParams.get('state'),code:'fixture-code-1234'});
    return {url,session:rr.headers.get('set-cookie').split(';')[0]};
  };
  const browserActor={...actor,tenantId:STAGING.tenant};
  assert.equal((await ctrl.fetch(web(firstBrowserPaths.setup))).status,200);
  assert.equal((await ctrl.fetch(post(firstBrowserPaths.setup,{intent:'begin'},null,'https://foreign.example'))).status,403);
  const wrong=await begin();verified=false;
  assert.equal((await ctrl.fetch(web(wrong.url,{headers:{cookie:wrong.session}}))).status,403);
  verified=true;
  const login=await begin();
  assert.equal((await ctrl.fetch(web(login.url))).status,403);
  const connected=await ctrl.fetch(web(login.url,{headers:{cookie:login.session}}));
  assert.equal(connected.status,200);
  assert.equal(connected.headers.get('cache-control'),'no-store');
  assert.match(connected.headers.get('content-security-policy'),/frame-ancestors 'none'/);
  const body=await connected.text();
  assert(!body.includes(temporary));
  assert.deepEqual(await loadAuthorizedSites(bd,browserActor),[]);
  const session=connected.headers.get('set-cookie').split(';')[0];
  const state=body.match(/name="state" value="([a-f0-9]{64})"/)[1];
  const proof=await makeProof(receivedClaim);
  const params={state,proof:JSON.stringify(proof)};
  assert.equal((await ctrl.fetch(post(firstBrowserPaths.finish,params,session,'https://foreign.example'))).status,403);
  const complete=await ctrl.fetch(post(firstBrowserPaths.finish,params,session));
  assert.equal(complete.status,200);
  assert(!((await complete.text()).includes(receivedClaim.challenge)));
  assert.equal((await loadAuthorizedSites(bd,browserActor))[0].site_url,pilotOrigin);
  assert.equal((await ctrl.fetch(post(firstBrowserPaths.finish,params,session))).status,403);
  console.log('PASS: private browser login, PKCE/session controls, separate signed site proof, and replay rejection.');
  const brSite=(await loadAuthorizedSites(bd,browserActor))[0].site_id;
  const brBinding=await bd.prepare('SELECT id FROM outbound_current_bindings WHERE site_id=?').bind(brSite).first();
  const cloud={...env,REGISTRY:bd};
  await queueTool(cloud,browserActor,brSite);
  const revokeBody=JSON.stringify({aud:OUTBOUND_AUDIENCE,site:pilotOrigin,grant:brBinding.id,nonce:nonce(),ts:Math.floor(Date.now()/1000)});
  const revBytes=await crypto.subtle.sign('Ed25519',keys.privateKey,new TextEncoder().encode('webactueel/wordpress-outbound-read/v1\nrevoke\n'+revokeBody));
  const revCase=req('revoke',{body:revokeBody,headers:{'content-type':'application/json','x-wp-read-binding':brBinding.id,'x-wp-read-signature':Buffer.from(revBytes).toString('base64url')}});
  assert.equal((await handleOutboundReadHttp(revCase.clone(),cloud)).status,204);
  assert.equal((await handleOutboundReadHttp(revCase,cloud)).status,403);
  assert.equal((await bd.prepare('SELECT count(*) AS n FROM outbound_read_jobs').first()).n,0);
  await assert.rejects(queueTool(cloud,browserActor,brSite));
  console.log('PASS: signed WordPress revocation retires the exact Cloudflare binding and removes queued work.');
  console.log('PASS: D1 queue, encrypted result, concurrent one-use claim/disclosure, stale lease, independent real registry revocation paths.');
} finally {
  await mf.dispose();
}
