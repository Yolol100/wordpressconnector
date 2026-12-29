// Local built auth/resource Workers, D1, actual OAuth provider and private
// encrypted SQLite broker. GitHub, WordPress DNS and HTTPS are fixtures only.
import assert from 'node:assert/strict';
import {readFile,mkdtemp,rm} from 'node:fs/promises';
import {tmpdir} from 'node:os';
import {join} from 'node:path';
import {DatabaseSync} from 'node:sqlite';
import {createHash,randomBytes,createDecipheriv} from 'node:crypto';
import {EventEmitter} from 'node:events';
import {Miniflare,Response,convertV4MiniflareOptions} from 'miniflare';
import {finishEnrollmentFixture} from './enrollment-result.mjs';
import {STAGING,CONFIGURATION_PATH as STAGING_CONFIGURATION_PATH} from './staging-config.mjs';
import {createManagedSiteBroker} from './src/managed-site-broker.mjs';
import {createVPCWordPressPost} from './src/private-vpc-wordpress.mjs';
import {createPrivateVPCWordPressEndpoint} from './src/private-vpc-wordpress-node.mjs';
import {WP_NAMESPACE} from './src/wordpress-oauth-contract.mjs';

import {readProfile,PRODUCTION_READ,MANAGED_READ} from './src/native-read-profile.mjs';
const production=process.argv.includes('--production-read');
const managed=process.argv.includes('--managed-read');
assert.ok(!production||!managed);
const multi=process.argv.includes('--multi-site');
assert.ok(!multi||!production,'multi-site profile is staging only');
const profile=readProfile(production?PRODUCTION_READ:managed?MANAGED_READ:undefined);
const {client:WP_CLIENT,wpRedirect:WP_CALLBACK,centralRedirect:CENTRAL_CALLBACK,configure:CONFIGURATION_PATH}=profile;
let reportedEnvironment=managed?'production':profile.environment;
const AUTH=STAGING.issuer,MCP=STAGING.resource,TENANT=STAGING.tenant,SUBJECT='123456789';
const origin='https://pairing.example.com',secondOrigin='https://second-pairing.example.com',appCallback='https://client.example/callback';
const originConfig=multi?{SITE_ENROLLMENT_ORIGINS:JSON.stringify([origin,secondOrigin])}:{SITE_ENROLLMENT_ORIGIN:origin};
const loginSecret='fixture-secret-not-real-0123456789',upstreamToken='fixture-github-token-not-real-0123456789';
const key='ab'.repeat(32),wpCode='C'.repeat(43),wpAccess='A'.repeat(43),wpRefresh='R'.repeat(43);
const vpcMode=process.argv.includes('--vpc-egress');
const durableMode=multi||production||managed||process.argv.includes('--durable-broker');
const relayKey='12'.repeat(32);
const secondCode='D'.repeat(43),secondAccess='E'.repeat(43),secondRefresh='F'.repeat(43);
const root=await mkdtemp(join(tmpdir(),'central-enrollment-runtime-'));
const vaultDb=new DatabaseSync(':memory:');
let mf,broker,expectedGithub,expectedWp;
let verified=false;
const calls=[],unexpected=[],nativeTargets=[];
const common={modules:true,compatibilityDate:'2026-11-22',compatibilityFlags:['nodejs_compat','global_fetch_strictly_public']};
const pass=s=>console.log('PASS '+s);
const digest=x=>createHash('sha256').update(x).digest('base64url');
const nonce=()=>randomBytes(32).toString('hex');
const deny=async req=>{unexpected.push(new URL(req.url).hostname);return new Response(null,{status:403});};
async function fixtureBroker(req){
  assert.ok(broker,'broker configured');
  assert.equal(req.headers.has('authorization'),false);assert.equal(req.headers.has('cookie'),false);
  const input=new globalThis.Request(req.url,{method:req.method,headers:new globalThis.Headers(req.headers),body:await req.text()});
  const result=await broker.fetch(input);
  return new Response(await result.text(),{status:result.status,headers:new Headers(result.headers)});
}
const nativeRequest=(url,options,callback)=>{
  const siteOrigin=url.origin,isSecond=multi&&siteOrigin===secondOrigin;
  assert.ok(siteOrigin===origin||isSecond);assert.equal(options.servername,new URL(siteOrigin).hostname);
  nativeTargets.push(siteOrigin);
  assert.equal(options.rejectUnauthorized,true);assert.equal(options.agent,false);
  options.lookup(url.hostname,{},(err,ip,family)=>{assert.ifError(err);assert.equal(ip,'93.184.216.34');assert.equal(family,4);});
  const req=new EventEmitter();req.destroy=()=>{};
  req.end=body=>{
    const endpoint=url.pathname.slice(WP_NAMESPACE.length);let result;
    if(endpoint==='/oauth/token'){
      calls.push('token');const form=new URLSearchParams(body);
      assert.equal(form.get('grant_type'),'authorization_code');assert.equal(form.get('client_id'),WP_CLIENT);
      assert.equal(form.get('redirect_uri'),WP_CALLBACK);assert.equal(form.get('resource'),siteOrigin+WP_NAMESPACE+'/mcp');
      assert.equal(form.get('code'),isSecond?secondCode:wpCode);assert.equal(digest(form.get('code_verifier')),expectedWp);
      assert.equal(options.headers.authorization,undefined);
      result={access_token:isSecond?secondAccess:wpAccess,refresh_token:isSecond?secondRefresh:wpRefresh,token_type:'Bearer',expires_in:900,scope:'wpconnector:read'};
    }else if(endpoint==='/oauth/revoke'){
      calls.push('revoke');result=[];
    }else{
      assert.equal(endpoint,'/mcp');assert.equal(options.headers.authorization,'Bearer '+(isSecond?secondAccess:wpAccess));
      const rpc=JSON.parse(body),args=rpc.params.arguments;calls.push(args.action);
      assert.equal(args.dry_run,true);assert.equal(args.confirm,false);assert.deepEqual(args.payload,{});
      const data=args.action==='connector.discover'?{wordpress:{site_url:siteOrigin,environment_type:managed&&isSecond?'staging':reportedEnvironment},builders:Object.fromEntries(['gutenberg','elementor','elementor_pro','woocommerce','acf','yoast','wordpress_abilities'].map(k=>[k,true]))}:
        {fields:{WPLANG:'nl_NL',blogname:isSecond?'Second fixture':'Fixture',blogdescription:'Synthetic',timezone_string:'UTC'},fingerprint:'a'.repeat(64)};
      result={jsonrpc:'2.0',id:rpc.id,result:{isError:false,structuredContent:{result:{version:1,ok:true,action:args.action,request_id:args.request_id,dry_run:true,data}}}};
    }
    const res=new EventEmitter();res.statusCode=200;res.headers={'content-type':'application/json'};res.destroy=()=>{};
    queueMicrotask(()=>{callback(res);res.emit('data',Buffer.from(JSON.stringify(result)));res.emit('end');});
  };return req;
};
const relayBinding=createPrivateVPCWordPressEndpoint({...(multi?{originsJson:originConfig.SITE_ENROLLMENT_ORIGINS}:{origin}),key:relayKey,profile:profile.id,resolve4:async()=>['93.184.216.34'],request:nativeRequest});
async function fixtureVPC(req){
  const result=await relayBinding.fetch(new globalThis.Request(req.url,{method:req.method,
    headers:new globalThis.Headers(req.headers),body:await req.text(),redirect:'manual'}));
  return new Response(await result.text(),{status:result.status,headers:new Headers(result.headers)});
}
async function options(browserClient,retired){
  const enabled=Boolean(browserClient);
  const durable=enabled&&durableMode;
  const profileBindings=enabled&&(production||managed)?{SITE_ENROLLMENT_PROFILE:profile.id,SITE_ENROLLMENT_CLIENT_ID:browserClient}:{};
  const brokerService=durable?{name:'resource',entrypoint:'ManagedSiteRead'}:fixtureBroker;
  return convertV4MiniflareOptions({host:'127.0.0.1',port:0,kvPersist:join(root,'kv'),d1Persist:join(root,'d1'),workers:[
    {...common,name:'driver',script:`export default {async fetch(req,env){const url=${JSON.stringify(MCP)};const headers=new Headers(req.headers);headers.set('host',new URL(url).host);return env.RESOURCE.fetch(new Request(url,{method:req.method,headers,body:req.body}));}}`,routes:['fixture-driver.example/*'],serviceBindings:{RESOURCE:'resource'},outboundService:deny},
    {...common,name:'resource',scriptPath:'.cloudflare/output/v1/workers/default/bundle/worker.js',routes:[new URL(MCP).hostname+'/*'],
      bindings:{MCP_SERVER_URL:MCP,AUTH_SERVER_URL:AUTH,...profileBindings,...(enabled?{SITE_ENROLLMENT_ENABLED:'1'}:{}),
        ...(durable?{SITE_PRIVATE_VPC_ENABLED:'1',...originConfig,SITE_PRIVATE_VAULT_KEY:key,SITE_PRIVATE_EGRESS_KEY:relayKey}:{})},
      serviceBindings:{AUTH_SERVER:'auth',...(enabled?{SITE_READ_BROKER:brokerService}:{}),...(durable?{SITE_PRIVATE_EGRESS:fixtureVPC}:{})},
      ...(durable?{durableObjects:{SITE_PRIVATE_VAULT:{className:'PrivateSiteReadVault',useSQLite:true}}}:{}),d1Databases:{REGISTRY:'enrollment-db'},outboundService:deny},
    {...common,name:'auth',scriptPath:'auth/.cloudflare/output/v1/workers/default/bundle/worker.js',routes:[new URL(AUTH).hostname+'/*'],
      bindings:{ISSUER:AUTH,MCP_SERVER_URL:MCP,...profileBindings,...(retired?(managed?{SITE_RETIRED_ENROLLMENT_CLIENT_IDS:JSON.stringify([retired])}:{SITE_RETIRED_ENROLLMENT_CLIENT_ID:retired}):{}),DEPLOYMENT_MODE:'staging',TENANT_ID:TENANT,GITHUB_ALLOWED_USER_ID:SUBJECT,GITHUB_CLIENT_ID:'FixtureOAuthClient01',
        ...(enabled?{SITE_ENROLLMENT_ENABLED:'1',...originConfig,SITE_ENROLLMENT_CLIENT_ID:browserClient}:{})},
      kvNamespaces:{OAUTH_KV:'enrollment-kv'},d1Databases:{SITE_ENROLLMENT_SESSIONS:'enrollment-db'},
      secretsStoreSecrets:{GITHUB_CLIENT_SECRET:{store_id:'enrollment-store',secret_name:'fixture-login'},
        ...(enabled?{SITE_ENROLLMENT_KEY:{store_id:'enrollment-store',secret_name:'fixture-session-key'}}:{})},
      ...(enabled?{serviceBindings:{SITE_ENROLLMENT:{name:'resource',entrypoint:'SiteEnrollment'},SITE_READ_BROKER:brokerService}}:{}),
      outboundService:async req=>{
        if(req.url==='https://github.com/login/oauth/access_token'&&req.method==='POST'){
          const body=new URLSearchParams(await req.text());assert.equal(body.get('client_secret'),loginSecret);
          assert.equal(body.get('redirect_uri'),AUTH+'/callback');assert.equal(digest(body.get('code_verifier')),expectedGithub);
          return Response.json({access_token:upstreamToken,token_type:'bearer'});
        }
        if(req.url==='https://api.github.com/user'&&req.method==='GET'){
          assert.equal(req.headers.get('authorization'),'Bearer '+upstreamToken);return Response.json({id:Number(SUBJECT)});
        }
        return deny(req);
      }}
  ]});
}
const fetchLocal=(url,init={})=>{
  assert.ok([AUTH,new URL(MCP).origin,'https://fixture-driver.example'].includes(new URL(url).origin));
  return mf.dispatchFetch(url,{...init,redirect:'manual'});
};
async function secret(binding,value){
  const factory=await mf.getSecretsStoreSecretAPI(binding,'auth');await factory().create(value);
}
const form=value=>({method:'POST',headers:{'content-type':'application/x-www-form-urlencoded'},body:new URLSearchParams(value).toString()});
const cookies=new Map();
async function browser(url,init={}){
  const headers=new Headers(init.headers);
  if(cookies.size)headers.set('cookie',[...cookies].map(([k,v])=>k+'='+v).join('; '));
  const r=await fetchLocal(url,{...init,headers});
  for(const value of r.headers.getSetCookie()){
    const [pair]=value.split(';'),i=pair.indexOf('=');
    if(pair.slice(i+1))cookies.set(pair.slice(0,i),pair.slice(i+1));else cookies.delete(pair.slice(0,i));
  }
  return r;
}
async function register(callback,name,grantTypes){
  const response=await fetchLocal(AUTH+'/oauth/register',{method:'POST',headers:{'content-type':'application/json'},
    body:JSON.stringify({client_name:name,redirect_uris:[callback],token_endpoint_auth_method:'none',grant_types:grantTypes,response_types:['code']})});
  assert.equal(response.status,201);const {client_id:id}=await response.json();assert.ok(id);return id;
}
async function authenticate(url){
  const page=await browser(url);assert.equal(page.status,200,'central provider consent page');
  const handle=(await page.text()).match(/name="handle" value="([^"]+)"/)?.[1];assert.ok(handle);
  const submit=await browser(AUTH+'/authorize',{...form({handle,decision:'approve'}),
    headers:{'content-type':'application/x-www-form-urlencoded',origin:AUTH,referer:AUTH+'/authorize'}});
  assert.equal(submit.status,302);const gh=new URL(submit.headers.get('location'));assert.equal(gh.origin,'https://github.com');
  expectedGithub=gh.searchParams.get('code_challenge');
  const r=await browser(AUTH+'/callback?'+new URLSearchParams({code:'fixture-code-12345',state:gh.searchParams.get('state')}));
  assert.equal(r.status,302);return new URL(r.headers.get('location'));
}
async function rpc(token,name,args){
  const id=nonce();
  const method=name==='tools/list'?name:'tools/call';
  const _meta={'io.modelcontextprotocol/protocolVersion':'2026-07-28','io.modelcontextprotocol/clientInfo':{name:'enrollment-runtime',version:'1'},'io.modelcontextprotocol/clientCapabilities':{}};
  const payload={jsonrpc:'2.0',id,method,params:method==='tools/list'?{_meta}:{name,arguments:args,_meta}};
  const res=await fetchLocal('https://fixture-driver.example/mcp',{method:'POST',headers:{host:new URL(MCP).host,authorization:'Bearer '+token,'content-type':'application/json',accept:'application/json, text/event-stream','mcp-protocol-version':'2026-07-28','mcp-method':method,...(method==='tools/call'?{'mcp-name':name}:{})},body:JSON.stringify(payload)});
  assert.equal(res.status,200,'MCP HTTP for '+name);
  const raw=await res.text();let parsed;
  try{parsed=JSON.parse(raw);}catch{const line=raw.split('\n').find(x=>x.startsWith('data:'));if(line)parsed=JSON.parse(line.slice(5));}
  assert.ok(parsed?.result,'MCP result for '+name);return parsed.result;
}
const toolData=x=>{assert.notEqual(x.isError,true);return JSON.parse(x.content[0].text);};
try{
  // Register the two clients with the real provider before enabling enrollment.
  // KV is persisted only under this disposable fixture directory.
  mf=new Miniflare(await options());await secret('GITHUB_CLIENT_SECRET',loginSecret);
  assert.equal((await fetchLocal(AUTH+'/wordpress/connect?origin='+origin)).status,404);
  const blocked=await fetchLocal(AUTH+STAGING_CONFIGURATION_PATH);
  if(production||managed)assert.equal((await fetchLocal(AUTH+CONFIGURATION_PATH)).status,404);
  assert.equal(blocked.status,503);assert.doesNotMatch(await blocked.text(),/<form/);
  pass('default auth Worker exposes only an unavailable configuration notice, no enrollment');
  const browserClient=await register(CENTRAL_CALLBACK,'Fixture browser enrollment',['authorization_code']);
  const retired=(production||managed)?await register(readProfile().centralRedirect,'Fixture inactive staging browser',['authorization_code']):null;
  const appClient=await register(appCallback,'Fixture existing MCP client',['authorization_code','refresh_token']);
  // Issue one genuine synthetic authorization code before retirement, so the
  // new profile must reject even an otherwise valid in-flight exchange.
  const retiredVerifier=retired?nonce():null,retiredCallback=readProfile().centralRedirect;
  const retiredLogin=retired?AUTH+'/authorize?'+new URLSearchParams({client_id:retired,redirect_uri:retiredCallback,
    response_type:'code',scope:'sites:read',state:nonce(),code_challenge:digest(retiredVerifier),code_challenge_method:'S256',resource:MCP}):null;
  const retiredCode=retired? (await authenticate(retiredLogin)).searchParams.get('code'):null;
  cookies.clear();
  // Preserve the fixture's exact DCR records and that one synthetic pending
  // authorization across Miniflare restarts. No real account data is involved.
  const initialKv=await mf.getKVNamespace('OAUTH_KV','auth');
  const registrations=await Promise.all([[browserClient,CENTRAL_CALLBACK],[appClient,appCallback],...(retired?[[retired,readProfile().centralRedirect]]:[])].map(async([id,callback])=>{
    const name='client:'+id,raw=await initialKv.get(name);
    assert.ok(raw);const client=JSON.parse(raw);
    assert.equal(client.clientId,id);assert.deepEqual(client.redirectUris,[callback]);assert.equal(client.tokenEndpointAuthMethod,'none');
    return [name,raw];
  }));
  if(retired){
    assert.ok(retiredCode);
    const [user,grant]=retiredCode.split(':');
    assert.equal(user,SUBJECT);assert.ok(grant);
    const name='grant:'+user+':'+grant,raw=await initialKv.get(name);
    assert.ok(raw);const pending=JSON.parse(raw);
    assert.equal(pending.clientId,retired);assert.equal(pending.codeChallenge,digest(retiredVerifier));
    assert.ok(pending.authCodeId&&pending.authCodeWrappedKey);
    registrations.push([name,raw]);
  }
  await mf.dispose();mf=null;
  mf=new Miniflare(await options(browserClient,retired));await secret('GITHUB_CLIENT_SECRET',loginSecret);await secret('SITE_ENROLLMENT_KEY',key);
  const nextKv=await mf.getKVNamespace('OAUTH_KV','auth');
  for(const [name,raw] of registrations){
    const present=await nextKv.get(name);
    if(present===null)await nextKv.put(name,raw);
    else assert.equal(present,raw);
    assert.equal(await nextKv.get(name),raw);
  }
  pass('actual provider-registered fixture client metadata verified after reconfiguration');
  const db=await mf.getD1Database('REGISTRY','resource');
  for(const filename of ['schema.sql','schema-enrollment.sql']){
    const sql=await readFile(filename,'utf8');
    await db.batch(sql.replace(/^--.*$/gm,'').split(';').map(s=>s.trim()).filter(Boolean).map(s=>db.prepare(s)));
  }
  await db.prepare("INSERT INTO central_identity_links(provider,provider_subject,tenant_id,subject,status,approved_at) VALUES ('github',?,?,?,'active',CURRENT_TIMESTAMP)").bind(SUBJECT,TENANT,SUBJECT).run();
  const resolve4=async()=>['93.184.216.34'];
  const nativePost=vpcMode?createVPCWordPressPost({origin,key:relayKey,binding:relayBinding}):undefined;
  if(!durableMode)broker=createManagedSiteBroker({registry:db,vaultDb,key:Buffer.from(key,'hex'),origin,
    resolve4:vpcMode?async()=>assert.fail('Node DNS used on the Worker side'):resolve4,
    request:vpcMode?()=>assert.fail('Node HTTPS used on the Worker side'):nativeRequest,nativePost});
  if(vpcMode||durableMode)pass('private VPC transport fixture enabled; no public fallback');
  // Probe the same dedicated browser client directly against the real provider.
  // An abandoned enrollment must not leave a normal long-lived app grant.
  const probeVerifier=nonce();
  const probeLogin=AUTH+'/authorize?'+new URLSearchParams({client_id:browserClient,redirect_uri:CENTRAL_CALLBACK,response_type:'code',scope:'sites:read',state:nonce(),code_challenge:digest(probeVerifier),code_challenge_method:'S256',resource:MCP});
  const probe=await authenticate(probeLogin);
  const probeExchange=await fetchLocal(AUTH+'/oauth/token',form({grant_type:'authorization_code',code:probe.searchParams.get('code'),code_verifier:probeVerifier,client_id:browserClient,redirect_uri:CENTRAL_CALLBACK,resource:MCP}));
  assert.equal(probeExchange.status,200);
  const temporary=await probeExchange.json();
  assert.equal(temporary.expires_in,300,'dedicated enrollment access must expire in five minutes');
  assert.equal(Object.hasOwn(temporary,'refresh_token'),false,'dedicated enrollment must not issue refresh tokens');
  const meta=await (await fetchLocal(AUTH+'/.well-known/oauth-authorization-server')).json();
  assert.equal((await fetchLocal(meta.revocation_endpoint,form({token:temporary.access_token,token_type_hint:'access_token',client_id:browserClient}))).status,200);
  assert.equal((await fetchLocal(MCP,{headers:{authorization:'Bearer '+temporary.access_token}})).status,401);
  cookies.clear();pass('dedicated browser client has five-minute non-refreshable access');
  const broadVerifier=nonce();
  const broadLogin=AUTH+'/authorize?'+new URLSearchParams({client_id:browserClient,redirect_uri:CENTRAL_CALLBACK,response_type:'code',scope:'sites:read offline_access',state:nonce(),code_challenge:digest(broadVerifier),code_challenge_method:'S256',resource:MCP});
  const broad=await authenticate(broadLogin);
  const broadExchange=await fetchLocal(AUTH+'/oauth/token',form({grant_type:'authorization_code',code:broad.searchParams.get('code'),code_verifier:broadVerifier,client_id:browserClient,redirect_uri:CENTRAL_CALLBACK,resource:MCP}));
  assert.equal(broadExchange.status,400);
  assert.equal((await broadExchange.json()).error,'invalid_grant');
  cookies.clear();pass('dedicated browser client rejects expanded scopes');
  if(production||managed){
    assert.equal((await fetchLocal(AUTH+STAGING_CONFIGURATION_PATH)).status,404);
    assert.equal((await fetchLocal(AUTH+readProfile().start+'?'+new URLSearchParams({origin}))).status,404);
    const retiredPage=await fetchLocal(retiredLogin);
    assert.equal(retiredPage.status,400);assert.doesNotMatch(await retiredPage.text(),/<form/);
    const blockedToken=await fetchLocal(AUTH+'/oauth/token',form({grant_type:'authorization_code',code:retiredCode,code_verifier:retiredVerifier,client_id:retired,redirect_uri:retiredCallback,resource:MCP}));
    assert.equal(blockedToken.status,400);
    const blockedGrant=await blockedToken.json();
    assert.equal(blockedGrant.error,'invalid_grant');
    assert.equal(blockedGrant.error_description,'Enrollment grant unavailable');
    cookies.clear();pass('separate profile refuses inactive routes, consent and valid pre-retirement authorization code');
  }
  const page=await browser(AUTH+CONFIGURATION_PATH);
  assert.equal(page.status,200);assert.match(await page.text(),/name="origin"/);
  assert.match(page.headers.get('content-security-policy'),/frame-ancestors 'none'/);
  const start=await browser(AUTH+CONFIGURATION_PATH,{...form({origin}),
    headers:{'content-type':'application/x-www-form-urlencoded',origin:AUTH,'sec-fetch-site':'same-origin'}});
  assert.equal(start.status,302);assert.match(start.headers.get('set-cookie'),/Secure; HttpOnly; SameSite=Lax/);
  const centralURL=new URL(start.headers.get('location'));assert.equal(centralURL.searchParams.get('redirect_uri'),CENTRAL_CALLBACK);
  assert.equal(centralURL.searchParams.get('client_id'),browserClient);pass('plugin link starts encrypted one-use session on existing auth Worker');
  const central=await authenticate(centralURL.href);assert.equal(central.origin,AUTH);assert.equal(central.pathname,profile.central);
  assert.ok(central.searchParams.get('code'));pass('real existing provider consent, GitHub fixture and browser PKCE');
  const wp=await browser(central.href);
  if(wp.status!==302)throw new Error('Actual central callback failed with '+wp.status);
  const target=new URL(wp.headers.get('location'));assert.equal(target.origin,origin);assert.equal(target.pathname,'/wp-admin/admin-post.php');
  assert.equal(target.searchParams.get('client_id'),WP_CLIENT);assert.equal(target.searchParams.get('redirect_uri'),WP_CALLBACK);
  assert.equal(target.searchParams.get('scope'),'wpconnector:read');expectedWp=target.searchParams.get('code_challenge');
  assert.equal((await db.prepare("SELECT COUNT(*) AS n FROM central_sites WHERE status='pending'").first()).n,1);
  assert.equal((await db.prepare("SELECT COUNT(*) AS n FROM central_site_grants").first()).n,0);
  assert.equal(calls.length,0);pass('actual central token exchange and private named RPC reservation');
  const sessionRow=await db.prepare('SELECT * FROM central_enrollment_sessions').first();
  assert.equal(sessionRow.phase,'wordpress');assert.ok(!JSON.stringify(sessionRow).includes(central.searchParams.get('code')));
  // Independently decrypt only the disposable fixture's browser session.
  // Verify the actual central provider rejects its temporary access token
  // after enrollment, rather than treating a best-effort revoke call as proof.
  const encrypted=Buffer.from(sessionRow.encrypted,'base64');
  const decipher=createDecipheriv('aes-256-gcm',Buffer.from(key,'hex'),Buffer.from(sessionRow.iv,'hex'));
  decipher.setAAD(Buffer.from(JSON.stringify([production?'webactueel-production-enrollment-v1':managed?'webactueel-managed-enrollment-v1':'webactueel-enrollment-v1',sessionRow.state_hash,sessionRow.browser_hash,sessionRow.phase,sessionRow.expires_at])));
  decipher.setAuthTag(encrypted.subarray(-16));
  const plain=Buffer.concat([decipher.update(encrypted.subarray(0,-16)),decipher.final()]);
  const {tokens:{access:enrollmentToken}}=JSON.parse(plain.toString('utf8'));plain.fill(0);
  assert.deepEqual(toolData(await rpc(enrollmentToken,'wordpress_sites_list',{})),{sites:[]});
  const beforeCookie=new Map(cookies);
  const callback=WP_CALLBACK+'?'+new URLSearchParams({state:target.searchParams.get('state'),iss:origin,code:wpCode});
  if(production||managed){
    const stale=await browser(callback.replace(profile.callback,readProfile().callback));
    assert.equal(stale.status,404);
    assert.equal(stale.headers.has('set-cookie'),false);
    assert.equal(calls.length,0);
    pass('staging callback cannot consume distinct profile browser state');
  }
  const done=await browser(callback);
  if(done.status!==200)throw new Error('Actual WordPress enrollment callback failed with '+done.status);
  assert.match(await done.text(),/read-only access/);
  assert.deepEqual(calls,['token','connector.discover','site.identity.inspect']);
  assert.equal((await db.prepare('SELECT COUNT(*) AS n FROM central_enrollment_sessions').first()).n,0);
  assert.equal((await db.prepare('SELECT write_granted AS w FROM central_site_grants').first()).w,0);
  if(!durableMode){const row=vaultDb.prepare('SELECT * FROM wpconnector_vault').get();assert.equal(row.status,'ready');assert.ok(!Buffer.from(row.encrypted).includes(Buffer.from(wpRefresh)));}
  pass('actual Worker callback -> native token fixture -> encrypted vault -> proof -> D1 activation');
  const revokedBrowser=await fetchLocal(MCP,{headers:{authorization:'Bearer '+enrollmentToken}});
  assert.equal(revokedBrowser.status,401,'temporary enrollment access token must be revoked by the actual provider');
  pass('temporary browser access token revoked by actual central provider');
  cookies.clear();for(const [k,v] of beforeCookie)cookies.set(k,v);
  assert.equal((await browser(callback)).status,403);assert.equal(calls.length,3);pass('callback replay does not issue another token or grant');
  cookies.clear();const verifier=nonce(),state=nonce();
  const login=AUTH+'/authorize?'+new URLSearchParams({client_id:appClient,redirect_uri:appCallback,response_type:'code',scope:'sites:read offline_access',state,code_challenge:digest(verifier),code_challenge_method:'S256',resource:MCP});
  const app=await authenticate(login);assert.equal(app.origin,new URL(appCallback).origin);
  const tokens=await fetchLocal(AUTH+'/oauth/token',form({grant_type:'authorization_code',code:app.searchParams.get('code'),code_verifier:verifier,client_id:appClient,redirect_uri:appCallback,resource:MCP}));
  assert.equal(tokens.status,200,'existing app token exchange');const appPair=await tokens.json();
  const appToken=appPair.access_token;assert.ok(appToken);assert.ok(appPair.refresh_token);
  assert.equal(appPair.expires_in,3600,'existing app lifetime unchanged');
  pass('independent existing app OAuth grant and refresh capability unchanged');
  const available=await rpc(appToken,'tools/list');
  assert.deepEqual(available.tools.map(tool=>tool.name).sort(),[
    'wordpress_site_configuration','wordpress_site_read_execute','wordpress_site_read_plan','wordpress_sites_list',
  ]);
  assert.ok(available.tools.every(tool=>tool.annotations?.readOnlyHint===true));
  assert.deepEqual(toolData(await rpc(appToken,'wordpress_site_configuration',{})),
    {configuration_url:AUTH+CONFIGURATION_PATH,access:'read-only',status:'requires-browser-admin-consent'});
  const sites=toolData(await rpc(appToken,'wordpress_sites_list',{})).sites;assert.equal(sites.length,1);assert.equal(sites[0].site_url,origin);assert.equal(sites[0].access,'read');
  const data=toolData(await rpc(appToken,'wordpress_site_read_execute',{site_id:sites[0].site_id,action:'site.identity.inspect'}));
  assert.equal(data.executed,true);assert.equal(data.result.fields.blogname,'Fixture');
  assert.ok(!JSON.stringify(data).includes(wpAccess));pass('existing MCP app identity discovers paired site and executes only scoped read');
  if(managed){
    const discovered=toolData(await rpc(appToken,'wordpress_site_read_execute',{site_id:sites[0].site_id,action:'connector.discover'}));
    assert.equal(discovered.result.environment,'production');
    reportedEnvironment='invalid';const before=calls.length;
    assert.equal((await rpc(appToken,'wordpress_site_read_execute',{site_id:sites[0].site_id,action:'site.identity.inspect'})).isError,true);
    assert.deepEqual(calls.slice(before),['connector.discover']);
    reportedEnvironment='production';
    pass('managed read returns actual Core environment and rejects malformed environment');
  }
  let secondSite;
  if(multi){
    cookies.clear();
    const before=calls.length;
    const foreign=await browser(AUTH+CONFIGURATION_PATH,{...form({origin:'https://not-approved.example.com'}),headers:{'content-type':'application/x-www-form-urlencoded',origin:AUTH,'sec-fetch-site':'same-origin'}});
    assert.equal(foreign.status,403);assert.equal(calls.length,before);
    const secondStart=await browser(AUTH+CONFIGURATION_PATH,{...form({origin:secondOrigin}),headers:{'content-type':'application/x-www-form-urlencoded',origin:AUTH,'sec-fetch-site':'same-origin'}});
    assert.equal(secondStart.status,302);
    const secondCentral=await authenticate(secondStart.headers.get('location'));
    const secondWp=await browser(secondCentral.href);assert.equal(secondWp.status,302);
    const secondTarget=new URL(secondWp.headers.get('location'));assert.equal(secondTarget.origin,secondOrigin);
    assert.equal(secondTarget.searchParams.get('scope'),'wpconnector:read');expectedWp=secondTarget.searchParams.get('code_challenge');
    const secondDone=await browser(WP_CALLBACK+'?'+new URLSearchParams({state:secondTarget.searchParams.get('state'),iss:secondOrigin,code:secondCode}));
    assert.equal(secondDone.status,200);assert.match(await secondDone.text(),/read-only access/);
    assert.deepEqual(calls.slice(before),['token','connector.discover','site.identity.inspect']);
    assert.deepEqual(nativeTargets.slice(before),[secondOrigin,secondOrigin,secondOrigin]);
    const both=toolData(await rpc(appToken,'wordpress_sites_list',{})).sites;
    assert.equal(both.length,2);secondSite=both.find(s=>s.site_url===secondOrigin);assert.ok(secondSite);assert.equal(secondSite.access,'read');
    assert.notEqual(secondSite.site_id,sites[0].site_id);
    if(managed){
      const secondDiscovery=toolData(await rpc(appToken,'wordpress_site_read_execute',{site_id:secondSite.site_id,action:'connector.discover'}));
      assert.equal(secondDiscovery.result.environment,'staging');
    }
    for(const [site,name] of [[sites[0],'Fixture'],[secondSite,'Second fixture']]){
      const read=toolData(await rpc(appToken,'wordpress_site_read_execute',{site_id:site.site_id,action:'site.identity.inspect'}));
      assert.equal(read.result.fields.blogname,name);
    }
    assert.equal((await db.prepare('SELECT COUNT(*) AS n FROM central_site_grants WHERE write_granted<>0').first()).n,0);
    const noDispatch=calls.length;
    assert.equal((await rpc(appToken,'wordpress_site_read_execute',{site_id:secondSite.site_id,action:'post.update'})).isError,true);
    assert.equal(calls.length,noDispatch);
    pass('same real MCP app pairs and reads two sites independently with distinct native credentials; unapproved origin and write denied');
  }
  if(production){
    reportedEnvironment='staging';const last=calls.length;
    const wrongSite=await rpc(appToken,'wordpress_site_read_execute',{site_id:sites[0].site_id,action:'site.identity.inspect'});
    assert.equal(wrongSite.isError,true);
    assert.deepEqual(calls.slice(last),['connector.discover']);
    reportedEnvironment='production';
    pass('production reader rejects staging at native discovery before identity data');
    const discovered=toolData(await rpc(appToken,'wordpress_site_read_execute',{site_id:sites[0].site_id,action:'connector.discover'}));
    assert.equal(discovered.result.environment,'production');
    pass('production reader executes discover for a production-environment site');
  }
  await db.prepare('UPDATE central_site_grants SET revoked_at=CURRENT_TIMESTAMP WHERE site_id=?').bind(sites[0].site_id).run();
  assert.deepEqual(toolData(await rpc(appToken,'wordpress_sites_list',{})),{sites:multi?[secondSite]:[]});
  const previous=calls.length;
  assert.equal((await rpc(appToken,'wordpress_site_read_execute',{site_id:sites[0].site_id,action:'site.identity.inspect'})).isError,true);
  assert.equal(calls.length,previous);pass('registry revocation prevents subsequent native access');
  if(multi){
    const read=toolData(await rpc(appToken,'wordpress_site_read_execute',{site_id:secondSite.site_id,action:'site.identity.inspect'}));
    assert.equal(read.result.fields.blogname,'Second fixture');
    pass('revoking first site does not revoke second site');
  }
  assert.deepEqual(unexpected,[]);pass('no unexpected external requests');
  verified=true;
}catch(e){console.error('ENROLLMENT_RUNTIME_FAIL',e.name,e.message,e.stack?.split('\n').slice(1,4).join('\n'));}

process.exitCode=await finishEnrollmentFixture({
  verified,
  steps:[
    ['miniflare',async()=>{if(mf)await mf.dispose();}],
    ['vault',()=>vaultDb.close()],
    ['directory',()=>rm(root,{recursive:true,force:true,maxRetries:3})],
  ],
  incomingExit:()=>process.exitCode,
  info:console.log,
  error:console.error,
});
