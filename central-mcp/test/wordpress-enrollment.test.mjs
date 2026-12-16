import test from 'node:test';
import assert from 'node:assert/strict';
import {DatabaseSync} from 'node:sqlite';
import {readFileSync} from 'node:fs';
import {createHash} from 'node:crypto';
import {EventEmitter} from 'node:events';
import {STAGING,CONFIGURATION_PATH} from '../staging-config.mjs';
import {createPrivateEnrollment} from '../src/pairing-challenge.mjs';
import {createManagedSiteBroker} from '../src/managed-site-broker.mjs';
import {createPinnedSiteOAuth} from '../src/pinned-site-transport.mjs';
import {createWordPressVault} from '../src/wordpress-vault.mjs';
import {createEnrollmentController} from '../auth/src/wordpress-enrollment.mjs';
import {createEnrollmentSessionStore} from '../auth/src/enrollment-session.mjs';
import {WP_CLIENT,WP_CALLBACK,CENTRAL_CALLBACK,WP_NAMESPACE,PREPARE_INGRESS,ABORT_INGRESS,challenge} from '../src/wordpress-oauth-contract.mjs';
import {loadAuthorizedSites} from '../src/registry.mjs';
import {executeDelegatedRead} from '../src/read-delegation.mjs';
import {READ_INGRESS} from '../src/site-read-broker.mjs';

const origin='https://fixture.example.com', subject='123456789';
const clientId='fixture-central-browser-client';
const centralToken='synthetic-central-browser-token-not-real';
const refreshCentral='synthetic-central-refresh-token-not-real';
const fixtureKey='ab'.repeat(32);
const nativeCode='C'.repeat(43), access='A'.repeat(43), refresh='R'.repeat(43);
const nextAccess='B'.repeat(43), nextRefresh='S'.repeat(43);
const actor={verified:true,tenantId:STAGING.tenant,subject,scopes:['sites:read']};
const schema=readFileSync(new URL('../schema.sql',import.meta.url),'utf8');
const sessionSchema=readFileSync(new URL('../schema-enrollment.sql',import.meta.url),'utf8');
const hash=v=>createHash('sha256').update(v).digest('hex');
const signal=()=>new AbortController().signal;
const binding={site_id:'site-'+'d'.repeat(32),tenant_id:STAGING.tenant,subject,origin,challenge_sha256:'c'.repeat(64),expires_at:1300};
const tokenPair=(a=access,r=refresh)=>({access_token:a,refresh_token:r,token_type:'Bearer',scope:'wpconnector:read',expires_in:900});
const resultPair=(time,a=access,r=refresh)=>({access_token:a,refresh_token:r,expires_at:time+900000});
function sqlAdapter(sql){
  return {prepare(query){return {bind(...args){return {
    query,args,async first(){return sql.prepare(query).get(...args)??null;},
    async run(){const v=sql.prepare(query).run(...args);return {success:true,meta:{changes:v.changes}};},
    async all(){return {success:true,results:sql.prepare(query).all(...args)};}};}};},
    async batch(stmts){sql.exec('BEGIN IMMEDIATE');try{
      const result=stmts.map(({query,args})=>({success:true,results:sql.prepare(query).all(...args)}));sql.exec('COMMIT');return result;
    }catch(e){sql.exec('ROLLBACK');throw e;}}};
}
function dbFixture(t,extra=''){
  const sql=new DatabaseSync(':memory:');t.after(()=>sql.close());if(extra)sql.exec(extra);return sql;
}
function nativeFixture({mutate=x=>x,after=()=>{},status=()=>200}={}){
  const calls=[];let revoked=false,validAccess=access,validRefresh=refresh,expectedVerifier;
  const builders=Object.fromEntries(['gutenberg','elementor','elementor_pro','woocommerce','acf','yoast','wordpress_abilities'].map(k=>[k,true]));
  const request=(url,options,cb)=>{
    assert.equal(url.origin,origin);assert.equal(options.rejectUnauthorized,true);assert.equal(options.servername,'fixture.example.com');assert.equal(options.agent,false);assert.equal(options.method,'POST');
    options.lookup(url.hostname,{},(e,ip,family)=>{assert.ifError(e);assert.equal(ip,'93.184.216.34');assert.equal(family,4);});
    const req=new EventEmitter();req.destroy=()=>{};req.end=raw=>{
      const endpoint=url.pathname.slice(WP_NAMESPACE.length);let value,http=status(endpoint);calls.push(endpoint);
      if(endpoint==='/oauth/token'){
        assert.equal(options.headers.authorization,undefined);assert.equal(options.headers.cookie,undefined);
        const b=new URLSearchParams(raw);
        assert.equal(b.get('client_id'),WP_CLIENT);assert.equal(b.get('resource'),origin+WP_NAMESPACE+'/mcp');
        if(b.get('grant_type')==='authorization_code'){
          assert.equal(b.get('redirect_uri'),WP_CALLBACK);assert.equal(b.get('code'),nativeCode);
          if(expectedVerifier)assert.equal(b.get('code_verifier'),expectedVerifier);
          assert.match(b.get('code_verifier'),/^[A-Za-z0-9._~-]{43,128}$/);
          value=tokenPair();
        }else{assert.equal(b.get('grant_type'),'refresh_token');assert.equal(b.get('refresh_token'),validRefresh);validAccess=nextAccess;validRefresh=nextRefresh;value=tokenPair(nextAccess,nextRefresh);}
      }else if(endpoint==='/oauth/revoke'){
        const b=new URLSearchParams(raw);assert.equal(b.get('client_id'),WP_CLIENT);assert.equal(b.get('resource'),origin+WP_NAMESPACE+'/mcp');
        assert.equal(b.get('token'),validRefresh);assert.equal(options.headers.authorization,undefined);revoked=true;value=[];
      }else{
        assert.equal(endpoint,'/mcp');assert.equal(options.headers.authorization,'Bearer '+validAccess);
        if(revoked)http=401;
        const rpc=JSON.parse(raw),args=rpc.params.arguments;assert.equal(args.dry_run,true);assert.equal(args.confirm,false);assert.deepEqual(args.payload,{});
        const data=args.action==='connector.discover'?{wordpress:{environment_type:'staging',site_url:origin},builders}:
          {fields:{WPLANG:'nl_NL',blogname:'Fixture',blogdescription:'Synthetic',timezone_string:'UTC'},fingerprint:'a'.repeat(64)};
        value={jsonrpc:'2.0',id:rpc.id,result:{isError:false,structuredContent:{result:{version:1,ok:true,action:args.action,request_id:args.request_id,dry_run:true,data}}}};
      }
      const res=new EventEmitter();res.statusCode=http;res.headers={'content-type':'application/json'};res.destroy=()=>{};
      queueMicrotask(()=>{cb(res);after(endpoint);res.emit('data',Buffer.from(JSON.stringify(mutate(value,endpoint))));res.emit('end');});
    };return req;
  };
  return {request,calls,expectedVerifier:v=>expectedVerifier=v,revoked:()=>revoked};
}
function fixture(t,{member=true,mock=nativeFixture(),centralClaims={},completeFailure=false}={}){
  const sql=dbFixture(t,schema+sessionSchema),vaultSql=dbFixture(t),db=sqlAdapter(sql);
  if(member)sql.prepare("INSERT INTO central_identity_links(provider,provider_subject,tenant_id,subject,status,approved_at) VALUES ('github',?,?,?,'active','fixture')").run(subject,STAGING.tenant,subject);
  let authValid=true,centralCalls=0,reserveCalls=0,completeCalls=0;
  const revocations=[],claims={audience:STAGING.resource,userId:subject,props:{userId:subject,tenantId:STAGING.tenant},scope:['sites:read'],clientId,...centralClaims};
  const validate=async token=>authValid&&token===centralToken?claims:null;
  const broker=createManagedSiteBroker({registry:db,vaultDb:vaultSql,key:Buffer.from(fixtureKey,'hex'),origin,
    resolve4:async()=>['93.184.216.34'],request:mock.request});
  const privateEnv={SITE_ENROLLMENT_ENABLED:'1',DEPLOYMENT_MODE:'staging',TENANT_ID:STAGING.tenant,MCP_SERVER_URL:STAGING.resource,AUTH_SERVER_URL:STAGING.issuer,REGISTRY:db,SITE_READ_BROKER:broker,
    AUTH_SERVER:{validateToken:async(resource,token)=>resource===STAGING.resource?validate(token):null}};
  const enrollment=createPrivateEnrollment(privateEnv);
  const env={...privateEnv,DEPLOYMENT_MODE:'staging',ISSUER:STAGING.issuer,TENANT_ID:STAGING.tenant,
    GITHUB_ALLOWED_USER_ID:subject,SITE_ENROLLMENT_ORIGIN:origin,SITE_ENROLLMENT_CLIENT_ID:clientId,
    SITE_ENROLLMENT_KEY:{get:async()=>fixtureKey},SITE_ENROLLMENT_SESSIONS:db,
    SITE_ENROLLMENT:{reserve:async(...a)=>{reserveCalls++;return enrollment.reserve(...a);},
      complete:async(...a)=>{completeCalls++;if(completeFailure)throw new Error('fixture failure');return enrollment.complete(...a);}}};
  let centralVerifierHash;
  const create=()=>createEnrollmentController({env,exchangeCentral:async fields=>{
    centralCalls++;assert.equal(fields.client_id,clientId);assert.equal(fields.redirect_uri,CENTRAL_CALLBACK);
    assert.equal(fields.resource,STAGING.resource);assert.equal(fields.grant_type,'authorization_code');
    assert.equal(await challenge(fields.code_verifier),centralVerifierHash);
    return {access_token:centralToken,refresh_token:refreshCentral,token_type:'bearer',expires_in:3600};
  },validateCentral:validate,revokeCentral:async(t,hint)=>{revocations.push([t,hint]);}});
  let cookie='';
  const browser=async(controller,url,{overrideCookie,method='GET'}={})=>{
    const h={};if(overrideCookie!==undefined)h.cookie=overrideCookie;else if(cookie)h.cookie=cookie;
    const response=await controller.fetch(new Request(url,{method,headers:h}));
    const c=response.headers.get('set-cookie');if(c)cookie=c.split(';',1)[0];return response;
  };
  async function start(controller,viaConfiguration=false){
    let res;
    if(viaConfiguration){
      const page=await browser(controller,STAGING.issuer+CONFIGURATION_PATH);
      assert.equal(page.status,200);
      assert.match(await page.text(),/name="origin"/);
      res=await controller.fetch(new Request(STAGING.issuer+CONFIGURATION_PATH,{
        method:'POST',headers:{origin:STAGING.issuer,'content-type':'application/x-www-form-urlencoded','sec-fetch-site':'same-origin'},
        body:new URLSearchParams({origin})}));
      const c=res.headers.get('set-cookie');if(c)cookie=c.split(';',1)[0];
    }else res=await browser(controller,STAGING.issuer+'/wordpress/connect?'+new URLSearchParams({origin}));
    assert.equal(res.status,302);assert.match(res.headers.get('set-cookie'),/Secure; HttpOnly; SameSite=Lax/);
    const target=new URL(res.headers.get('location'));assert.equal(target.origin,STAGING.issuer);assert.equal(target.pathname,'/authorize');
    assert.equal(target.searchParams.get('client_id'),clientId);assert.equal(target.searchParams.get('redirect_uri'),CENTRAL_CALLBACK);
    assert.equal(target.searchParams.get('scope'),'sites:read');assert.equal(target.searchParams.get('code_challenge_method'),'S256');
    centralVerifierHash=target.searchParams.get('code_challenge');
    return {url:CENTRAL_CALLBACK+'?'+new URLSearchParams({state:target.searchParams.get('state'),code:'123456789:fixtureGrantId:syntheticCentralCode'}),cookie};
  }
  async function central(controller,viaConfiguration=false){
    const first=await start(controller,viaConfiguration);
    const res=await browser(controller,first.url);
    assert.equal(res.status,302);
    const target=new URL(res.headers.get('location'));assert.equal(target.origin,origin);assert.equal(target.pathname,'/wp-admin/admin-post.php');
    assert.equal(target.searchParams.get('client_id'),WP_CLIENT);assert.equal(target.searchParams.get('redirect_uri'),WP_CALLBACK);
    assert.equal(target.searchParams.get('scope'),'wpconnector:read');assert.equal(target.searchParams.get('resource'),origin+WP_NAMESPACE+'/mcp');
    const state=target.searchParams.get('state');
    return {url:WP_CALLBACK+'?'+new URLSearchParams({state,code:nativeCode,iss:origin}),state,cookie,first,wordpressTarget:target};
  }
  const visible=()=>loadAuthorizedSites(db,actor);
  return {sql,vaultSql,db,broker,mock,env,create,browser,start,central,visible,revocations,
    denyCentral:()=>authValid=false,counts:()=>({centralCalls,reserveCalls,completeCalls})};
}
test('configuration page to browser flow, encrypted real SQLite state, actual registry and private broker composition',async t=>{
  const f=fixture(t),c=await f.create(),pending=await f.central(c,true);
  assert.deepEqual(await f.visible(),[]);
  const raw=f.sql.prepare('SELECT * FROM central_enrollment_sessions').get();
  assert.equal(raw.state_hash,hash(pending.state));assert.ok(!JSON.stringify(raw).includes(centralToken));assert.ok(!JSON.stringify(raw).includes(refreshCentral));
  assert.ok(!JSON.stringify(raw).includes(pending.cookie.split('=')[1]));
  assert.deepEqual(f.mock.calls,[]);
  const result=await f.browser(c,pending.url);assert.equal(result.status,200);
  const body=await result.text();assert.match(body,/read-only access/);assert.ok(!body.includes(access));assert.ok(!body.includes(centralToken));
  const sites=await f.visible();assert.equal(sites.length,1);assert.equal(sites[0].site_url,origin);
  assert.deepEqual(f.mock.calls,['/oauth/token','/mcp','/mcp']);
  assert.equal(f.sql.prepare('SELECT COUNT(*) AS n FROM central_enrollment_sessions').get().n,0);
  assert.equal(f.sql.prepare('SELECT write_granted AS w FROM central_site_grants').get().w,0);
  const encrypted=f.vaultSql.prepare('SELECT * FROM wpconnector_vault').get();
  assert.equal(encrypted.status,'ready');assert.ok(!Buffer.from(encrypted.encrypted).includes(Buffer.from(access)));
  assert.deepEqual(f.revocations,[[refreshCentral,'refresh_token'],[centralToken,'access_token']]);
  const read=await executeDelegatedRead(f.db,f.broker,actor,sites[0].site_id,'site.identity.inspect');
  assert.equal(read.executed,true);assert.equal(read.result.fields.blogname,'Fixture');
  assert.ok(!JSON.stringify(read).includes(access));
  const before=f.mock.calls.length;
  const again=await f.browser(c,pending.url,{overrideCookie:pending.cookie});assert.equal(again.status,403);assert.equal(f.mock.calls.length,before);
  f.sql.exec("UPDATE central_site_grants SET revoked_at=CURRENT_TIMESTAMP");
  await assert.rejects(executeDelegatedRead(f.db,f.broker,actor,sites[0].site_id,'site.identity.inspect'));assert.equal(f.mock.calls.length,before);
});
for(const [name,url] of [['prepare',PREPARE_INGRESS],['abort',ABORT_INGRESS]]){
  for(const stop of ['deadline','caller cancellation']){
    test('managed pairing '+name+' '+stop+' bounds stalled ingress',{timeout:2000},async t=>{
      const f=fixture(t),ctl=new AbortController();
      let cancelled=false;
      const stream=new ReadableStream({pull(){return new Promise(()=>{});},cancel(){cancelled=true;}});
      const req=new Request(url,{method:'POST',headers:{'content-type':'application/json'},body:stream,duplex:'half',signal:ctl.signal});
      t.mock.timers.enable({apis:['setTimeout']});
      const pending=f.broker.fetch(req);
      try{
        await new Promise(r=>setImmediate(r));
        if(stop==='deadline')t.mock.timers.tick(4000);else ctl.abort();
        const result=await Promise.race([pending,new Promise(r=>setImmediate(()=>r(null)))]);
        assert.equal(result?.status,403);
        assert.equal(cancelled,true);
        assert.deepEqual(await result.json(),{ok:false,error:'Site connection unavailable'});
        assert.deepEqual(f.mock.calls,[]);
        assert.equal(f.vaultSql.prepare('SELECT COUNT(*) AS n FROM wpconnector_vault').get().n,0);
      }finally{ctl.abort();await pending;}
    });
  }
}

test('managed read deadline bounds the initial stalled request stream',{timeout:2000},async t=>{
  const f=fixture(t),ctl=new AbortController();
  let cancelled=false;
  const stream=new ReadableStream({pull(){return new Promise(()=>{});},cancel(){cancelled=true;}});
  const req=new Request(READ_INGRESS,{method:'POST',headers:{'content-type':'application/json'},body:stream,duplex:'half',signal:ctl.signal});
  t.mock.timers.enable({apis:['setTimeout']});
  const pending=f.broker.fetch(req);
  try{
    await new Promise(r=>setImmediate(r));
    t.mock.timers.tick(4000);
    const result=await Promise.race([pending,new Promise(r=>setImmediate(()=>r(null)))]);
    assert.equal(result?.status,403);
    assert.equal(cancelled,true);
    assert.deepEqual(f.mock.calls,[]);
  }finally{ctl.abort();await pending;}
});

for(const stop of ['deadline','caller cancellation']){
  test('managed read '+stop+' bounds the stalled final grant lookup',{timeout:2000},async t=>{
    const f=fixture(t),c=await f.create(),p=await f.central(c);
    assert.equal((await f.browser(c,p.url)).status,200);
    const [site]=await f.visible();
    let reads=0,release;
    const prepare=f.db.prepare.bind(f.db);
    f.db.prepare=query=>{
      const stmt=prepare(query);
      return {bind(...args){
        const bound=stmt.bind(...args);
        return {...bound,async all(){
          const result=await bound.all();
          if(++reads===5)await new Promise(r=>release=r);
          return result;
        }};
      }};
    };
    const ctl=new AbortController();
    t.mock.timers.enable({apis:['setTimeout']});
    const req=new Request(READ_INGRESS,{method:'POST',headers:{'content-type':'application/json'},signal:ctl.signal,
      body:JSON.stringify({site_id:site.site_id,tenant_id:actor.tenantId,subject,origin,action:'connector.discover',payload:{},dry_run:true,confirm:false})});
    const pending=f.broker.fetch(req);
    try{
      for(let i=0;i<50&&!release;i++)await new Promise(r=>setImmediate(r));
      assert.equal(typeof release,'function','final grant lookup reached after native response');
      assert.deepEqual(f.mock.calls,['/oauth/token','/mcp','/mcp','/mcp']);
      if(stop==='deadline')t.mock.timers.tick(4000);else ctl.abort();
      const result=await Promise.race([pending,new Promise(r=>setImmediate(()=>r(null)))]);
      assert.equal(result?.status,403);
      release();
      await new Promise(r=>setImmediate(r));
      assert.deepEqual(await result.json(),{ok:false,error:'Site connection unavailable'});
      assert.equal(reads,5);
      assert.deepEqual(f.mock.calls,['/oauth/token','/mcp','/mcp','/mcp']);
    }finally{ctl.abort();release?.();await pending;}
  });
}

test('managed broker verifies an approved site outside the first hundred registry rows',async t=>{
  const f=fixture(t),c=await f.create(),pending=await f.central(c);
  assert.equal((await f.browser(c,pending.url)).status,200);
  const [site]=await f.visible();
  const insert=f.sql.prepare("INSERT INTO central_sites(id,tenant_id,canonical_origin,status,origin_verified) VALUES(?,?,?,'active',1)");
  const grant=f.sql.prepare("INSERT INTO central_site_grants(site_id,tenant_id,subject,read_granted) VALUES(?,?,?,1)");
  for(let i=0;i<105;i++){
    const id='a-site-'+String(i).padStart(3,'0');
    insert.run(id,STAGING.tenant,'https://'+id+'.example.com');grant.run(id,STAGING.tenant,subject);
  }
  const listed=await f.visible();
  assert.equal(listed.length,100);assert.ok(!listed.some(x=>x.site_id===site.site_id));
  const read=await executeDelegatedRead(f.db,f.broker,actor,site.site_id,'site.identity.inspect');
  assert.equal(read.executed,true);assert.equal(read.result.fields.blogname,'Fixture');
  const before=f.mock.calls.length;
  f.sql.prepare('UPDATE central_site_grants SET revoked_at=CURRENT_TIMESTAMP WHERE site_id=?').run(site.site_id);
  await assert.rejects(executeDelegatedRead(f.db,f.broker,actor,site.site_id,'site.identity.inspect'));
  assert.equal(f.mock.calls.length,before);
  assert.equal((await f.visible()).length,100);
});
test('start refuses arbitrary origins, duplicate query and missing configuration',async t=>{
  const f=fixture(t),c=await f.create();
  for(const u of [STAGING.issuer+'/wordpress/connect?origin=https://evil.example.com',STAGING.issuer+'/wordpress/connect?origin='+origin+'&origin='+origin,
    'https://other.example.com/wordpress/connect?origin='+origin])assert.equal((await f.browser(c,u)).status,403);
  assert.equal(f.sql.prepare('SELECT COUNT(*) AS n FROM central_enrollment_sessions').get().n,0);
  for(const patch of [{SITE_ENROLLMENT_ENABLED:'0'},{DEPLOYMENT_MODE:'production'},{SITE_READ_BROKER:null},{SITE_ENROLLMENT_KEY:null}]){
    const env={...f.env,...patch};await assert.rejects(createEnrollmentController({env,exchangeCentral:async()=>{},validateCentral:async()=>{},revokeCentral:async()=>{}}));
  }
});
test('ChatGPT link attribution is accepted only on the public enrollment entry GET',async t=>{
  const f=fixture(t),c=await f.create();
  const config=STAGING.issuer+CONFIGURATION_PATH;
  const marker='utm_source=chatgpt.com';
  const page=await f.browser(c,config+'?'+marker);
  assert.equal(page.status,200);
  assert.match(await page.text(),/name="origin"/);
  assert.equal(page.headers.get('set-cookie'),null);
  assert.equal(f.sql.prepare('SELECT COUNT(*) n FROM central_enrollment_sessions').get().n,0);
  const start=STAGING.issuer+'/wordpress/connect?'+new URLSearchParams({origin});
  for(const u of [config+'?utm_source=other',config+'?'+marker+'&'+marker,config+'?'+marker+'&origin='+origin,
    start+'&utm_source=other',start+'&'+marker+'&'+marker,start+'&'+marker+'&redirect_uri=https://evil.example',
    start+'&'+marker+'&origin='+origin,STAGING.issuer+'/wordpress/connect?'+marker,
    STAGING.issuer+'/wordpress/connect?origin=https://evil.example.com&'+marker]){
    assert.equal((await f.browser(c,u)).status,403);
  }
  assert.equal(f.sql.prepare('SELECT COUNT(*) n FROM central_enrollment_sessions').get().n,0);
  const post=await c.fetch(new Request(config+'?'+marker,{method:'POST',
    headers:{origin:STAGING.issuer,'content-type':'application/x-www-form-urlencoded','sec-fetch-site':'same-origin'},
    body:new URLSearchParams({origin})}));
  assert.equal(post.status,403);
  assert.equal(f.sql.prepare('SELECT COUNT(*) n FROM central_enrollment_sessions').get().n,0);
  const res=await f.browser(c,start+'&'+marker);
  assert.equal(res.status,302);
  const target=new URL(res.headers.get('location'));
  assert.equal(target.origin,STAGING.issuer);
  assert.equal(target.pathname,'/authorize');
  assert.equal(target.searchParams.get('scope'),'sites:read');
  assert.equal(target.searchParams.has('utm_source'),false);
  assert.equal(f.sql.prepare('SELECT COUNT(*) n FROM central_enrollment_sessions').get().n,1);
  assert.deepEqual(f.counts(),{centralCalls:0,reserveCalls:0,completeCalls:0});
});

test('wrong or duplicate browser cookie and state cannot consume a valid callback',async t=>{
  const f=fixture(t),c=await f.create(),p=await f.start(c);
  assert.equal((await f.browser(c,p.url,{overrideCookie:'wrong=1'})).status,403);
  assert.equal((await f.browser(c,p.url,{overrideCookie:p.cookie+'; '+p.cookie})).status,403);
  assert.equal((await f.browser(c,p.url+'&state='+'0'.repeat(64),{overrideCookie:p.cookie})).status,403);
  assert.equal((await f.browser(c,p.url+'&utm_source=chatgpt.com',{overrideCookie:p.cookie})).status,403);
  assert.equal(f.counts().centralCalls,0);
  assert.equal((await f.browser(c,p.url,{overrideCookie:p.cookie})).status,302);
  assert.equal((await f.browser(c,p.url,{overrideCookie:p.cookie})).status,403);
  assert.equal(f.counts().centralCalls,1);
});
test('missing membership blocks native redirect and tokens are disposed',async t=>{
  const f=fixture(t,{member:false}),c=await f.create(),p=await f.start(c);
  assert.equal((await f.browser(c,p.url)).status,403);assert.deepEqual(f.mock.calls,[]);
  assert.deepEqual(await f.visible(),[]);assert.equal(f.revocations.length,2);
});
test('wrong central OAuth client or scope fails before reservation',async t=>{
  for(const centralClaims of [{clientId:'other-client'},{scope:['sites:read','sites:write']},{userId:'987654321'}]){
    const f=fixture(t,{centralClaims}),c=await f.create(),p=await f.start(c);
    assert.equal((await f.browser(c,p.url)).status,403);assert.equal(f.counts().reserveCalls,0);assert.equal(f.revocations.length,2);
  }
});
test('WordPress denial, wrong issuer, central revocation and replay cannot activate a site',async t=>{
  const f=fixture(t),c=await f.create(),p=await f.central(c);
  assert.equal((await f.browser(c,p.url.replace(encodeURIComponent(origin),encodeURIComponent('https://wrong.example.com')),{overrideCookie:p.cookie})).status,403);
  const denied=WP_CALLBACK+'?'+new URLSearchParams({state:p.state,error:'access_denied',iss:origin});
  assert.equal((await f.browser(c,denied,{overrideCookie:p.cookie})).status,403);
  assert.equal((await f.browser(c,p.url,{overrideCookie:p.cookie})).status,403);
  assert.deepEqual(f.mock.calls,[]);assert.deepEqual(await f.visible(),[]);assert.equal(f.revocations.length,2);
  const g=fixture(t),gc=await g.create(),gp=await g.central(gc);g.denyCentral();
  assert.equal((await g.browser(gc,gp.url)).status,403);assert.deepEqual(g.mock.calls,[]);assert.deepEqual(await g.visible(),[]);
});
test('failed final registry completion revokes the native credential and keeps site invisible',async t=>{
  const f=fixture(t,{completeFailure:true}),c=await f.create(),p=await f.central(c);
  assert.equal((await f.browser(c,p.url)).status,403);assert.deepEqual(await f.visible(),[]);
  assert.deepEqual(f.mock.calls,['/oauth/token','/oauth/revoke']);assert.equal(f.mock.revoked(),true);
  assert.equal(f.vaultSql.prepare('SELECT status FROM wpconnector_vault').get().status,'revoked');
});
test('actual one-use encrypted session claims reject concurrent replay, wrong key and tampering',async t=>{
  const sql=dbFixture(t,sessionSchema),db=sqlAdapter(sql);let now=1000000;
  const store=await createEnrollmentSessionStore({db,keyHex:fixtureKey,now:()=>now});
  const state='1'.repeat(64),browser='2'.repeat(64);
  await store.put(state,browser,'central',now+1000,{secret:centralToken});
  await assert.rejects(store.take(state,'3'.repeat(64),'central'));
  const results=await Promise.allSettled([store.take(state,browser,'central'),store.take(state,browser,'central')]);
  assert.equal(results.filter(x=>x.status==='fulfilled').length,1);
  await store.put(state,browser,'central',now+1000,{secret:centralToken});
  const wrong=await createEnrollmentSessionStore({db,keyHex:'cd'.repeat(32),now:()=>now});
  await assert.rejects(wrong.take(state,browser,'central'));assert.equal(sql.prepare('SELECT COUNT(*) AS n FROM central_enrollment_sessions').get().n,0);
  await store.put(state,browser,'central',now+1000,{secret:centralToken});
  sql.exec("UPDATE central_enrollment_sessions SET encrypted='AAAA'");
  await assert.rejects(store.take(state,browser,'central'));
  await store.put(state,browser,'central',now+1000,{secret:centralToken});now+=1001;
  await assert.rejects(store.take(state,browser,'central'));
});
test('session limit and expired cleanup bound database size',async t=>{
  const sql=dbFixture(t,sessionSchema),db=sqlAdapter(sql);let now=1000000;
  const store=await createEnrollmentSessionStore({db,keyHex:fixtureKey,now:()=>now});
  for(let i=0;i<16;i++)await store.put(i.toString(16).padStart(64,'0'),'2'.repeat(64),'central',now+1000,{});
  await assert.rejects(store.put('e'.repeat(64),'2'.repeat(64),'central',now+1000,{}));
  now+=1001;await store.put('e'.repeat(64),'2'.repeat(64),'central',now+1000,{});
  assert.equal(sql.prepare('SELECT COUNT(*) AS n FROM central_enrollment_sessions').get().n,1);
});
function vaultFixture(t,{exchange,refreshFn,revoke,assertPending=async()=>{},db}={}){
  const sql=db??dbFixture(t);let time=1000000,refreshes=0,revokes=0;
  const oauth={exchange:exchange??(async()=>resultPair(time)),refresh:async(...a)=>{refreshes++;return refreshFn?refreshFn(...a):resultPair(time,nextAccess,nextRefresh);},
    revoke:async(...a)=>{revokes++;return revoke?revoke(...a):true;}};
  const create=(key=fixtureKey)=>createWordPressVault({db:sql,key:Buffer.from(key,'hex'),origin,oauth,assertPending,now:()=>time});
  const vault=create();const grant=async()=>{};
  const approval=()=>vault.approval(binding);
  return {sql,vault,create,oauth,grant,approval,time:()=>time,setTime:v=>time=v,counts:()=>({refreshes,revokes})};
}
test('vault encrypts, survives process reconstruction and refreshes only with current registry grant',async t=>{
  const f=vaultFixture(t);await f.vault.prepare(binding,nativeCode,'v'.repeat(64),signal());
  const consent=await f.vault.loadConsent(binding,signal());
  assert.equal(consent.administrator_approved,true);assert.equal((await f.vault.loadCredential(binding,consent.consent_id,signal())).token,access);
  assert.ok(!JSON.stringify(f.sql.prepare('SELECT * FROM wpconnector_vault').get()).includes(refresh));
  const restored=f.create();assert.equal((await restored.activeCredential(restored.approval(binding),signal(),f.grant)).token,access);
  f.setTime(1896000);
  await assert.rejects(restored.activeCredential(restored.approval(binding),signal(),async()=>{throw new Error('revoked registry');}));
  assert.equal(f.counts().refreshes,0);
  const result=await restored.activeCredential(restored.approval(binding),signal(),f.grant);
  assert.equal(result.token,nextAccess);assert.equal(f.counts().refreshes,1);
  assert.equal(await restored.revoke(binding),true);assert.throws(()=>restored.approval(binding));
  assert.equal(await restored.revoke(binding),true);assert.equal(f.counts().revokes,1);
});
test('vault tamper and wrong key never expose credentials',async t=>{
  const f=vaultFixture(t);await f.vault.prepare(binding,nativeCode,'v'.repeat(64),signal());
  const wrong=f.create('cd'.repeat(32));assert.throws(()=>wrong.approval(binding));
  f.sql.exec("UPDATE wpconnector_vault SET status='refreshing'");
  assert.throws(()=>f.vault.approval(binding));
});
test('concurrent code exchange is claimed before contacting WordPress',async t=>{
  let release,exchanges=0;
  const f=vaultFixture(t,{exchange:async()=>{exchanges++;await new Promise(r=>release=r);return resultPair(1000000);}});
  const first=f.vault.prepare(binding,nativeCode,'v'.repeat(64),signal());
  while(!release)await new Promise(r=>setImmediate(r));
  await assert.rejects(f.vault.prepare(binding,nativeCode,'v'.repeat(64),signal()));
  release();await first;assert.equal(exchanges,1);
});
test('refresh compare-and-swap refuses a concurrent rotation and uncertain failure blocks access',async t=>{
  let release;
  const f=vaultFixture(t,{refreshFn:async()=>{await new Promise(r=>release=r);throw new Error('uncertain timeout');},revoke:async()=>false});
  await f.vault.prepare(binding,nativeCode,'v'.repeat(64),signal());f.setTime(1896000);
  const approval=f.approval(),first=f.vault.activeCredential(approval,signal(),f.grant);
  while(!release)await new Promise(r=>setImmediate(r));
  await assert.rejects(f.vault.activeCredential(approval,signal(),f.grant));
  release();await assert.rejects(first);assert.equal(f.counts().refreshes,1);
  assert.throws(()=>f.vault.approval(binding));assert.equal(await f.vault.revoke(binding),false);
  assert.throws(()=>f.vault.approval(binding));
});
test('unknown in-flight exchange cannot falsely report confirmed remote revocation',async t=>{
  let release;
  const f=vaultFixture(t,{exchange:async()=>{await new Promise(r=>release=r);throw new Error('uncertain exchange');}});
  const first=f.vault.prepare(binding,nativeCode,'v'.repeat(64),signal());while(!release)await new Promise(r=>setImmediate(r));
  assert.equal(await f.vault.revoke(binding),false);assert.equal(await f.vault.revoke(binding),false);
  release();await assert.rejects(first);assert.throws(()=>f.vault.approval(binding));
});
test('late known token pair after local revoke is reconciled without reactivating the old grant',async t=>{
  let release,exchanges=0;
  const revoked=[];
  const f=vaultFixture(t,{exchange:async()=>{
    if(++exchanges===1){await new Promise(r=>release=r);return resultPair(1000000);}
    return resultPair(1000000,nextAccess,nextRefresh);
  },revoke:async token=>{revoked.push(token);return true;}});
  const rejected=assert.rejects(f.vault.prepare(binding,nativeCode,'v'.repeat(64),signal()));
  while(!release)await new Promise(r=>setImmediate(r));
  assert.equal(await f.vault.revoke(binding),false);
  assert.throws(()=>f.vault.approval(binding));
  release();await rejected;
  assert.deepEqual(revoked,[refresh]);
  // Reconstruct the vault to ensure acknowledgement is durable.
  const restored=f.create();
  assert.equal(await restored.revoke(binding),true);
  assert.deepEqual(revoked,[refresh]);
  assert.throws(()=>restored.approval(binding));
  await assert.rejects(restored.prepare(binding,nativeCode,'v'.repeat(64),signal()));
  assert.equal(exchanges,1);
  const fresh={...binding,challenge_sha256:'e'.repeat(64)};
  await restored.prepare(fresh,nativeCode,'v'.repeat(64),signal());
  assert.equal(exchanges,2);
  const consent=await restored.loadConsent(fresh,signal());
  assert.equal((await restored.loadCredential(fresh,consent.consent_id,signal())).token,nextAccess);
  await assert.rejects(restored.loadConsent(binding,signal()));
});
test('failed revocation of a late pair stays denied and preserves encrypted retry evidence',async t=>{
  let release,allowRevoke=false,exchanges=0;
  const revoked=[];
  const f=vaultFixture(t,{exchange:async()=>{
    exchanges++;await new Promise(r=>release=r);return resultPair(1000000);
  },revoke:async token=>{revoked.push(token);return allowRevoke;}});
  const rejected=assert.rejects(f.vault.prepare(binding,nativeCode,'v'.repeat(64),signal()));
  while(!release)await new Promise(r=>setImmediate(r));
  assert.equal(await f.vault.revoke(binding),false);
  release();await rejected;
  assert.deepEqual(revoked,[refresh]);
  const restored=f.create();
  assert.throws(()=>restored.approval(binding));
  await assert.rejects(restored.loadConsent(binding,signal()));
  await assert.rejects(restored.prepare({...binding,challenge_sha256:'e'.repeat(64)},nativeCode,'v'.repeat(64),signal()));
  assert.equal(exchanges,1);
  assert.equal(f.sql.prepare('SELECT status FROM wpconnector_vault').get().status,'revoked');
  assert.ok(!JSON.stringify(f.sql.prepare('SELECT * FROM wpconnector_vault').get()).includes(refresh));
  allowRevoke=true;
  assert.equal(await restored.revoke(binding),true);
  assert.deepEqual(revoked,[refresh,refresh]);
  assert.equal(await restored.revoke(binding),true);
  assert.deepEqual(revoked,[refresh,refresh]);
  assert.throws(()=>restored.approval(binding));
});
test('pinned native OAuth refuses mixed DNS, redirects, malformed responses and scope escalation',async()=>{
  const mock=nativeFixture();const opts={origin,now:()=>1000000,resolve4:async()=>['93.184.216.34'],request:mock.request};
  for(const resolve4 of [async()=>['93.184.216.34','127.0.0.1'],async()=>['10.0.0.2'],async()=>[]]){
    await assert.rejects(createPinnedSiteOAuth({...opts,resolve4}).exchange(nativeCode,'v'.repeat(64),signal()));
  }
  assert.deepEqual(mock.calls,[]);
  for(const change of [nativeFixture({status:()=>302}),nativeFixture({mutate:v=>({...v,scope:'wpconnector:write'})}),
    nativeFixture({mutate:v=>({...v,expires_in:3600})}),nativeFixture({mutate:v=>({...v,extra:'secret'})})]){
    await assert.rejects(createPinnedSiteOAuth({...opts,request:change.request}).exchange(nativeCode,'v'.repeat(64),signal()));
  }
  assert.deepEqual(await createPinnedSiteOAuth(opts).exchange(nativeCode,'v'.repeat(64),signal()),resultPair(1000000));
});

test('configuration landing page is side-effect-free and never exposes a target or secret',async t=>{
  const f=fixture(t),c=await f.create();
  const url=STAGING.issuer+CONFIGURATION_PATH;
  const r=await c.fetch(new Request(url));
  assert.equal(r.status,200);
  assert.equal(r.headers.get('cache-control'),'no-store');
  assert.equal(r.headers.get('referrer-policy'),'same-origin');
  assert.equal(r.headers.get('x-frame-options'),'DENY');
  const csp=r.headers.get('content-security-policy');
  assert.match(csp,/default-src 'none'/);
  assert.match(csp,/form-action 'self'/);
  assert.match(csp,/frame-ancestors 'none'/);
  const body=await r.text();
  const css=body.match(/<style>([^<]+)<\/style>/)?.[1];
  assert.ok(css);
  assert.ok(csp.includes("'sha256-"+createHash('sha256').update(css).digest('base64')+"'"));
  assert.match(body,/lang="nl"/);assert.match(body,/for="origin"/);
  assert.match(body,/uitsluitend leesrechten/);
  assert.match(body,/website-identiteit/);assert.match(body,/geen berichten, bestellingen of bestanden uitlezen of wijzigen/);
  assert.match(body,/eenmaal per website/);
  assert.doesNotMatch(body,/<script|https:\/\/fixture\.example\.com|synthetic-central|fixture-central-browser-client/);
  assert.equal(r.headers.get('set-cookie'),null);
  assert.equal(f.sql.prepare('SELECT COUNT(*) n FROM central_enrollment_sessions').get().n,0);
  assert.deepEqual(f.counts(),{centralCalls:0,reserveCalls:0,completeCalls:0});
});
test('configuration form rejects cross-site, arbitrary targets, duplicate fields, credentials, and oversized body before state creation',async t=>{
  const f=fixture(t),c=await f.create(),url=STAGING.issuer+CONFIGURATION_PATH;
  const headers={origin:STAGING.issuer,'content-type':'application/x-www-form-urlencoded','sec-fetch-site':'same-origin'};
  const correct=new URLSearchParams({origin}).toString();
  const variants=[
    [url,{method:'POST',headers:{...headers,origin:'https://evil.example.org'},body:correct}],
    [url,{method:'POST',headers:{...headers,origin:'null'},body:correct}],
    [url,{method:'POST',headers:{...headers,'sec-fetch-site':'cross-site'},body:correct}],
    [url,{method:'POST',headers:{...headers,authorization:'Bearer fixture'},body:correct}],
    [url,{method:'POST',headers:{...headers,'content-type':'application/json'},body:correct}],
    [url,{method:'POST',headers,body:correct+'&origin='+encodeURIComponent(origin)}],
    [url,{method:'POST',headers,body:correct+'&redirect_uri=https%3A%2F%2Fevil.example.org'}],
    [url,{method:'POST',headers,body:'origin=https%3A%2F%2Fevil.example.org'}],
    [url,{method:'POST',headers,body:'origin='+encodeURIComponent(origin+'/')}],
    [url,{method:'POST',headers,body:'origin='+encodeURIComponent(origin+'/path')}],
    [url,{method:'POST',headers,body:'origin='+encodeURIComponent('http://fixture.example.com')}],
    [url,{method:'POST',headers,body:'origin='+encodeURIComponent('https://user:password@fixture.example.com')}],
    [url,{method:'POST',headers,body:'origin='+encodeURIComponent('https://127.0.0.1')}],
    [url,{method:'POST',headers,body:'origin='+('a'.repeat(1025))}],
    [url,{method:'POST',headers:{...headers,'content-length':'999'},body:correct}],
    [url+'?origin='+encodeURIComponent(origin),{method:'GET'}],
    ['https://evil.example.org'+CONFIGURATION_PATH,{method:'GET'}],
    [url,{method:'PUT'}]
  ];
  for(const [target,init] of variants){
    const r=await c.fetch(new Request(target,init));
    assert.ok([403,405].includes(r.status));
    assert.equal(r.headers.get('location'),null);
    assert.equal(r.headers.get('referrer-policy'),'no-referrer');
    const errorPage=await r.text();
    assert.doesNotMatch(errorPage,/<form/);
    assert.match(errorPage,/role="alert"/);
    assert.ok(errorPage.includes('href="'+CONFIGURATION_PATH+'"'));
    assert.doesNotMatch(errorPage,/https:\/\/evil\.example\.org|user:password/);
  }
  const noOrigin=new Request(url,{method:'POST',headers:{'content-type':'application/x-www-form-urlencoded'},body:correct});
  assert.equal((await c.fetch(noOrigin)).status,403);
  assert.equal(f.sql.prepare('SELECT COUNT(*) n FROM central_enrollment_sessions').get().n,0);
  assert.deepEqual(f.mock.calls,[]);assert.deepEqual(f.counts(),{centralCalls:0,reserveCalls:0,completeCalls:0});
});
test('configuration form cancellation stops stalled request without creating a session',async t=>{
  const f=fixture(t),c=await f.create(),url=STAGING.issuer+CONFIGURATION_PATH,ctl=new AbortController();
  let cancelled=false;
  const body=new ReadableStream({pull(){return new Promise(()=>{});},cancel(){cancelled=true;}});
  const r=new Request(url,{method:'POST',headers:{origin:STAGING.issuer,'content-type':'application/x-www-form-urlencoded'},body,duplex:'half',signal:ctl.signal});
  const pending=c.fetch(r);
  await new Promise(r=>setImmediate(r));ctl.abort();
  assert.equal((await pending).status,403);assert.equal(cancelled,true);
  assert.equal(f.sql.prepare('SELECT COUNT(*) n FROM central_enrollment_sessions').get().n,0);
});
