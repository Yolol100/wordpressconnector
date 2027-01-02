// Local-only runtime regression. Run from central-mcp after both cf builds.
// Miniflare is pinned by the cf dependency lockfile. No deployed resources or real credentials are used.
import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { Miniflare, Response, convertV4MiniflareOptions } from 'miniflare';
import { createHash, randomBytes } from 'node:crypto';
import {STAGING, PRODUCTION } from './staging-config.mjs';
import {FILE_CANARY_SCOPE} from './src/outbound-file-canary-policy.mjs';
import {HOSTING_STAGING_RESOURCE} from './auth/src/hosting-resource-policy.mjs';
import { createSiteReadBroker, createPrivateOwnerProofHandler, OWNER_PROOF_INGRESS } from './src/site-read-broker.mjs';
import { createSiteOwnerVerifier } from './src/pinned-site-transport.mjs';
import { EventEmitter } from 'node:events';
const staging = process.argv.includes('--staging');
const withHosting=process.argv.includes('--hosting');
if(withHosting&&!staging)throw new Error('Hosting fixture requires staging');
// This flag only injects a synthetic private binding into local Miniflare.
const withBroker = process.argv.includes('--broker');
const withOutbound = process.argv.includes('--outbound');
if(withOutbound&&(!staging||withBroker))throw new Error('Outbound fixture requires isolated staging without broker');
const AUTH=staging ? STAGING.issuer : PRODUCTION.issuer;
const MCP=staging ? STAGING.resource : PRODUCTION.resource;
const SUBJECT='123456789';
const TENANT=staging ? STAGING.tenant : 'fixture-tenant';
const FAKE='fixture-secret-not-real-0123456789';
const UPSTREAM_TOKEN='fixture-upstream-token-not-real-0123456789';
const cb='https://client.example/callback';
// Ephemeral synthetic signer and encryption key, never live credentials.
const fixtureSigner=withOutbound?await crypto.subtle.generateKey('Ed25519',true,['sign','verify']):null;
const fixtureJwk=fixtureSigner?await crypto.subtle.exportKey('jwk',fixtureSigner.privateKey):null;
const outboundKey=withOutbound?randomBytes(32).toString('base64url'):null;
const common={modules:true,compatibilityDate:'2026-11-22',compatibilityFlags:['nodejs_compat','global_fetch_strictly_public']};
const denied=[];
let outboundCalls=0;
let githubId=Number(SUBJECT);
let upstreamChallenge=null;
let localDb;
let brokerCalls=0;
let nativeCalls=0;
let nativeAllowed=true;
let pairingProofHandler=null,pairingProofCalls=0;
const fixtureOrigin='https://example.com';
const fixtureBuilders=Object.fromEntries(['gutenberg','elementor','elementor_pro','woocommerce','acf','yoast','wordpress_abilities'].map(k=>[k,true]));
const fixtureTransport={async fetch(request){
  nativeCalls++;
  assert.equal(request.url,fixtureOrigin+'/wp-json/webactueel-wordpress-connector/v1/mcp');
  assert.equal(request.redirect,'manual');
  assert.equal(request.headers.has('authorization'),false);
  const rpc=await request.json(), args=rpc.params.arguments;
  assert.equal(rpc.method,'tools/call');
  assert.equal(rpc.params.name,'wordpress_connector_execute');
  assert.equal(args.dry_run,true);
  assert.equal(args.confirm,false);
  assert.deepEqual(args.payload,{});
  if(!nativeAllowed)return new globalThis.Response(null,{status:401});
  const data=args.action==='connector.discover'
    ? {wordpress:{environment_type:'staging',site_url:fixtureOrigin},builders:fixtureBuilders,plugins:{private:'not returned'}}
    : {fields:{WPLANG:'nl_NL',blogname:'Fixture',blogdescription:'Synthetic',timezone_string:'UTC'},fingerprint:'a'.repeat(64)};
  return globalThis.Response.json({jsonrpc:'2.0',id:rpc.id,result:{isError:false,structuredContent:{result:{version:1,ok:true,action:args.action,request_id:args.request_id,dry_run:true,data}}}});
}};
async function fixtureBroker(request){
  if(request.url===OWNER_PROOF_INGRESS){
    pairingProofCalls++;
    assert.ok(pairingProofHandler,'Private proof handler not initialized');
    assert.equal(request.headers.has('authorization'),false);assert.equal(request.headers.has('cookie'),false);
    const local=new globalThis.Request(request.url,{method:request.method,headers:new globalThis.Headers(request.headers),body:await request.text()});
    const reply=await pairingProofHandler.fetch(local);
    return new Response(await reply.text(),{status:reply.status,headers:new Headers(reply.headers)});
  }
  brokerCalls++;
  assert.ok(localDb,'Local D1 not initialized');
  assert.equal(request.url,'https://site-read-broker.internal/v1/read');
  assert.equal(request.headers.has('authorization'),false);
  assert.equal(request.headers.has('cookie'),false);
  const handler=createSiteReadBroker({db:localDb,approval:{tenant_id:TENANT,subject:SUBJECT,site_id:'fixture-site',origin:fixtureOrigin,expires_at:Date.now()+60000},transport:fixtureTransport});
  // Miniflare's fetch classes can differ from Node's native classes.
  const localRequest=new globalThis.Request(request.url,{method:request.method,headers:new globalThis.Headers(request.headers),body:await request.text()});
  const response=await handler.fetch(localRequest);
  return new Response(await response.text(),{status:response.status,headers:new Headers(response.headers)});
}
const mf=new Miniflare(await convertV4MiniflareOptions({host:'127.0.0.1',port:0,workers:[
{...common,name:'driver',script:`export default { async fetch(req,env){if(new URL(req.url).pathname==='/__fixture_enrollment'){if(req.method!=='POST')return new Response(null,{status:405});try{const auth=req.headers.get('authorization')||'';const body=await req.json();if(!auth.startsWith('Bearer ')||!['reserve','complete'].includes(body.operation))return new Response(null,{status:400});const token=auth.slice(7);const result=body.operation==='reserve'?await env.ENROLLMENT.reserve(token,body.input):await env.ENROLLMENT.complete(token,body.input);return Response.json(result);}catch{return new Response(null,{status:403});}}const url=${JSON.stringify(MCP)}; const headers=new Headers(req.headers); headers.set('host',new URL(url).host); return env.RESOURCE.fetch(new Request(url,{method:req.method,headers,body:req.body}));}}`,routes:['fixture-driver.example/*'],serviceBindings:{RESOURCE:'resource',ENROLLMENT:{name:'resource',entrypoint:'SiteEnrollment'}},outboundService:async req=>{denied.push(new URL(req.url).hostname);return new Response('blocked',{status:403});}},
{...common,name:'resource',scriptPath:'.cloudflare/output/v1/workers/default/bundle/worker.js',routes:[new URL(MCP).hostname+'/*'],bindings:{MCP_SERVER_URL:MCP,AUTH_SERVER_URL:AUTH,...(staging&&withBroker?{SITE_ENROLLMENT_ENABLED:'1'}:{}),...(withOutbound?{OUTBOUND_READ_ENABLED:'1',OUTBOUND_FIRST_SERVER_PUBLIC_KEY:fixtureJwk.x,OUTBOUND_FIRST_SETUP_ENABLED:'1',OUTBOUND_FIRST_TENANT:TENANT,OUTBOUND_FIRST_OWNER:SUBJECT,OUTBOUND_FIRST_BROWSER_CLIENT_ID:'FixtureOutboundClient01',DEPLOYMENT_MODE:'staging',OUTBOUND_FILE_CANARY_ENABLED:'1',OUTBOUND_FILE_CANARY_ORIGIN:fixtureOrigin}:{})},...(withOutbound?{ratelimits:{OUTBOUND_READ_LIMIT:{namespace_id:'1001',simple:{limit:20,period:60}}},secretsStoreSecrets:{OUTBOUND_READ_JOB_SIGNER:{store_id:'fixture-outbound-store',secret_name:'fixture-outbound-signer'},OUTBOUND_READ_RESULT_KEY:{store_id:'fixture-outbound-store',secret_name:'fixture-outbound-result'}}}:{}),serviceBindings:{AUTH_SERVER:'auth',...(withBroker?{SITE_READ_BROKER:fixtureBroker}:{})},d1Databases:{REGISTRY:'fixture-db'},outboundService:async req=>{denied.push(new URL(req.url).hostname);return new Response('Outbound blocked',{status:403});}},
{...common,name:'auth',scriptPath:'auth/.cloudflare/output/v1/workers/default/bundle/worker.js',routes:[new URL(AUTH).hostname+'/*'],bindings:{ISSUER:AUTH,MCP_SERVER_URL:MCP,DEPLOYMENT_MODE:staging?'staging':'production',TENANT_ID:TENANT,GITHUB_ALLOWED_USER_ID:SUBJECT,GITHUB_CLIENT_ID:'FixtureOAuthClient01',...(withHosting?{HMP_ENABLE_HOSTING_RESOURCE:'true',HMP_HOSTING_RESOURCE:HOSTING_STAGING_RESOURCE}:{})},kvNamespaces:{OAUTH_KV:'fixture-kv'},secretsStoreSecrets:{GITHUB_CLIENT_SECRET:{store_id:'fixture-store',secret_name:'fixture-oauth'}},outboundService:async req=>{
  outboundCalls++;
  if(req.url==='https://github.com/login/oauth/access_token'&&req.method==='POST'){
    const body=new URLSearchParams(await req.text());
    assert.equal(body.get('client_secret'),FAKE);
    assert.equal(body.get('redirect_uri'),AUTH+'/callback');
    assert.equal(createHash('sha256').update(body.get('code_verifier')).digest('base64url'),upstreamChallenge);
    return Response.json({access_token:UPSTREAM_TOKEN,token_type:'bearer'});
  }
  if(req.url==='https://api.github.com/user'&&req.method==='GET'){
    assert.equal(req.headers.get('authorization'),'Bearer '+UPSTREAM_TOKEN);
    return Response.json({id:githubId});
  }
  denied.push(new URL(req.url).hostname);
  return new Response('Outbound blocked',{status:403});
}}
]}));
const pass=x=>console.log('PASS '+x);
const localOrigins = new Set([AUTH, new URL(MCP).origin, 'https://fixture-driver.example']);
const fetchLocal=(url,init={})=>{
  assert.ok(localOrigins.has(new URL(url).origin),'Unexpected test destination');
  return mf.dispatchFetch(url,{...init,redirect:'manual'});
};
const form=(data)=>({method:'POST',headers:{'content-type':'application/x-www-form-urlencoded'},body:new URLSearchParams(data).toString()});
const cookies=new Map();
function storeCookies(response){for(const cookie of response.headers.getSetCookie()){const [pair]=cookie.split(';');const sep=pair.indexOf('=');const key=pair.slice(0,sep),value=pair.slice(sep+1);if(value)cookies.set(key,value);else cookies.delete(key);}}
async function browser(url,init={}){const headers=new Headers(init.headers);if(cookies.size)headers.set('cookie',[...cookies].map(([k,v])=>k+'='+v).join('; '));const r=await fetchLocal(url,{...init,headers});storeCookies(r);return r;}
const digest=x=>createHash('sha256').update(x).digest('base64url');
const nonce=()=>randomBytes(32).toString('base64url');
let clientId,verifier,authCode,accessToken,refreshToken;
async function authorize(decision='approve',checkInvalid=false,resource=MCP,scope='sites:read offline_access'){
  cookies.clear();verifier=nonce();const state=nonce();
  const params=new URLSearchParams({client_id:clientId,redirect_uri:cb,response_type:'code',scope,state,code_challenge:digest(verifier),code_challenge_method:'S256',resource});
  const page=await browser(AUTH+'/authorize?'+params);
  assert.equal(page.status,200,'consent page');
  const html=await page.text();const handle=html.match(/name="handle" value="([^"]+)"/)?.[1];assert.ok(handle,'consent handle');
  if(checkInvalid){
    const headers={'content-type':'application/x-www-form-urlencoded',origin:AUTH,referer:AUTH+'/authorize'};
    const before=outboundCalls;
    const duplicate=new URLSearchParams([['handle',handle],['decision','approve'],['decision','deny']]).toString();
    const ambiguous=await browser(AUTH+'/authorize',{method:'POST',headers,body:duplicate});
    assert.equal(ambiguous.status,400,'ambiguous consent must be rejected');
    const oversized=await browser(AUTH+'/authorize',{method:'POST',headers,body:'handle='+encodeURIComponent(handle)+'&decision=deny&padding='+'x'.repeat(4096)});
    assert.equal(oversized.status,413,'oversized consent must be rejected');
    assert.equal(outboundCalls,before,'invalid consent cannot start upstream authentication');
    pass('ambiguous and oversized consent denied without consuming valid handle');
  }
  const submit=await browser(AUTH+'/authorize',{...form({handle,decision}),headers:{'content-type':'application/x-www-form-urlencoded',origin:AUTH,referer:AUTH+'/authorize'}});
  assert.equal(submit.status,302,'consent redirect');
  const redirect=new URL(submit.headers.get('location'));
  if(decision==='deny'){assert.equal(redirect.origin,new URL(cb).origin);assert.equal(redirect.searchParams.get('error'),'access_denied');return;}
  assert.equal(redirect.origin,'https://github.com');assert.equal(redirect.searchParams.get('code_challenge_method'),'S256');upstreamChallenge=redirect.searchParams.get('code_challenge');const githubState=redirect.searchParams.get('state');assert.ok(githubState);
  const finish=await browser(AUTH+'/callback?'+new URLSearchParams({code:'fixture-code-12345',state:githubState}));
  assert.equal(finish.status,302,'callback');
  const target=new URL(finish.headers.get('location'));assert.equal(target.origin,new URL(cb).origin);assert.equal(target.searchParams.get('state'),state);
  return {code:target.searchParams.get('code'),error:target.searchParams.get('error'),githubState};
}
async function rpc(token,method,params={},id=1){
  const response=await fetchLocal('https://fixture-driver.example/mcp',{method:'POST',headers:{host:new URL(MCP).host,authorization:'Bearer '+token,'content-type':'application/json',accept:'application/json, text/event-stream','mcp-protocol-version':'2026-07-28','mcp-method':method,...(params.name?{'mcp-name':params.name}:{})},body:JSON.stringify({jsonrpc:'2.0',id,method,params:{...params,_meta:{'io.modelcontextprotocol/protocolVersion':'2026-07-28','io.modelcontextprotocol/clientInfo':{name:'fixture',version:'1.0'},'io.modelcontextprotocol/clientCapabilities':{}}}})});
  const raw=await response.text();
  let payload;try{payload=JSON.parse(raw)}catch{const s=raw.split('\n').find(x=>x.startsWith('data:'));if(s)payload=JSON.parse(s.slice(5));}
  return {status:response.status,payload};
}
async function legacyRpc(token,protocol,method,params={},id=1){
  const response=await fetchLocal('https://fixture-driver.example/mcp',{method:'POST',headers:{host:new URL(MCP).host,...(token?{authorization:'Bearer '+token}:{}),'content-type':'application/json',accept:'application/json, text/event-stream','mcp-protocol-version':protocol},body:JSON.stringify({jsonrpc:'2.0',id,method,params})});
  const raw=await response.text();let payload;try{payload=JSON.parse(raw)}catch{const s=raw.split('\n').find(x=>x.startsWith('data:'));if(s)payload=JSON.parse(s.slice(5));}
  return {status:response.status,payload};
}
function result(r){assert.equal(r.status,200,'MCP HTTP');assert.ok(r.payload?.result,JSON.stringify(r.payload?.error??'Missing MCP result'));return r.payload.result;}
function toolData(r){const x=result(r);assert.notEqual(x.isError,true,'MCP tool denied unexpectedly');return JSON.parse(x.content[0].text);}
try{
  let r=await fetchLocal(AUTH+'/.well-known/oauth-authorization-server');assert.equal(r.status,503);pass('missing local secret fails closed');
  const adminFactory=await mf.getSecretsStoreSecretAPI('GITHUB_CLIENT_SECRET','auth');
  await adminFactory().create(FAKE);
  r=await fetchLocal(MCP);assert.equal(r.status,401);assert.match(r.headers.get('www-authenticate'),/sites:read/);pass('unauthenticated MCP challenge');
  r=await fetchLocal(new URL(MCP).origin+'/.well-known/oauth-protected-resource/mcp');assert.equal(r.status,200);const resourceMetadata=await r.json();assert.equal(resourceMetadata.resource,MCP);assert.ok(resourceMetadata.scopes_supported.includes('sites:read'));assert.equal(resourceMetadata.scopes_supported.includes(FILE_CANARY_SCOPE),withOutbound);pass('protected resource metadata advertises only enabled optional scope');
  r=await fetchLocal(AUTH+'/.well-known/oauth-authorization-server');assert.equal(r.status,200);const meta=await r.json();assert.equal(meta.issuer,AUTH);assert.ok(meta.code_challenge_methods_supported.includes('S256'));pass('authorization metadata with synthetic secret');
  r=await fetchLocal(meta.registration_endpoint,{method:'POST',headers:{'content-type':'application/json'},body:JSON.stringify({client_name:'Local fixture',redirect_uris:[cb],token_endpoint_auth_method:'none',grant_types:['authorization_code','refresh_token'],response_types:['code']})});assert.equal(r.status,201);clientId=(await r.json()).client_id;assert.ok(clientId);pass('DCR public test client');
  await authorize('deny',true);assert.equal(outboundCalls,0);pass('consent denial never calls upstream');
  githubId=123456788;let auth=await authorize();assert.equal(auth.error,'access_denied');assert.equal(auth.code,null);assert.equal(outboundCalls,2);pass('wrong GitHub subject denied after upstream verification');
  githubId=Number(SUBJECT);auth=await authorize();assert.equal(auth.error,null);assert.equal(outboundCalls,4);assert.ok(auth.code,'valid authorization code');authCode=auth.code;pass('consent, mock GitHub callback and PKCE');
  r=await fetchLocal(meta.token_endpoint,form({grant_type:'authorization_code',code:authCode,client_id:clientId,redirect_uri:cb,code_verifier:nonce(),resource:MCP}));assert.equal(r.status,400);pass('wrong PKCE verifier rejected');
  r=await fetchLocal(meta.token_endpoint,form({grant_type:'authorization_code',code:authCode,client_id:clientId,redirect_uri:cb,code_verifier:verifier,resource:MCP}));if(r.status!==200)throw new Error('Code exchange failed '+r.status+' '+(await r.json()).error);const tokens=await r.json();accessToken=tokens.access_token;refreshToken=tokens.refresh_token;assert.ok(accessToken&&refreshToken);assert.notEqual(accessToken,UPSTREAM_TOKEN);pass('code exchange; distinct downstream tokens');
  const db=await mf.getD1Database('REGISTRY','resource');localDb=db;
  const sql=await readFile('schema.sql','utf8');await db.batch(sql.replace(/^--.*$/gm,'').split(';').map(s=>s.trim()).filter(Boolean).map(s=>db.prepare(s)));
  if(withOutbound){
    for(const name of ['schema-outbound-read.sql','schema-outbound-read-pins.sql']){
      for(const statement of (await readFile(name,'utf8')).split('-- @statement'))await db.prepare(statement.trim()).run();
    }
    await db.prepare((await readFile('schema-outbound-file-canary.sql','utf8')).replace(/^--.*$/gm,'').trim()).run();
    const {kty,crv,x,d}=fixtureJwk;
    await (await mf.getSecretsStoreSecretAPI('OUTBOUND_READ_JOB_SIGNER','resource'))().create(JSON.stringify({kty,crv,x,d}));
    await (await mf.getSecretsStoreSecretAPI('OUTBOUND_READ_RESULT_KEY','resource'))().create(outboundKey);
  }
  const discovery=result(await rpc(accessToken,'server/discover',{}));assert.ok(discovery.supportedVersions.includes('2026-07-28'));pass('actual auth-to-resource RPC and modern MCP discovery');
  const listed=result(await rpc(accessToken,'tools/list'));
  const expected=['wordpress_site_read_plan','wordpress_sites_list'];
  if(withBroker)expected.push('wordpress_site_read_execute');
  if(staging&&withBroker||withOutbound)expected.push('wordpress_site_configuration');
  if(withOutbound)expected.push('wordpress_site_identity_read_queued','wordpress_file_canary_queued');
  assert.deepEqual(listed.tools.map(t=>t.name).sort(),expected.sort());pass('exact MCP tools for current binding');
  if(staging&&withBroker){
    assert.deepEqual(toolData(await rpc(accessToken,'tools/call',{name:'wordpress_site_configuration',arguments:{}})),
      {configuration_url:AUTH+'/wordpress/configure',access:'read-only',status:'requires-browser-admin-consent'});
    pass('same app exposes only the fixed staging configuration link');
  }
  for(const tool of listed.tools){
    const canary=tool.name==='wordpress_file_canary_queued';
    const queues=canary||tool.name==='wordpress_site_identity_read_queued';
    assert.equal(tool.annotations?.readOnlyHint,!queues,tool.name);
    assert.equal(tool.annotations?.destructiveHint,canary,tool.name);
    assert.equal(tool.annotations?.idempotentHint,!queues,tool.name);
    assert.equal(tool.annotations?.openWorldHint,false,tool.name);
    assert.deepEqual(tool._meta?.securitySchemes,[{type:'oauth2',scopes:canary?['sites:read',FILE_CANARY_SCOPE]:['sites:read']}],tool.name);
  }
  pass('wire metadata: read-only versus temporary queue state, explicit existing OAuth scope');
  const legacyInit={capabilities:{},clientInfo:{name:'isolated-compatibility-test',version:'1.0'}};
  const legacyProtocols=['2025-03-26','2025-06-18','2025-11-25'];
  const legacyLookup=(token,protocol,site_url)=>legacyRpc(token,protocol,'tools/call',{name:'wordpress_sites_list',arguments:{site_url}});
  for(const protocol of legacyProtocols){
    const params={...legacyInit,protocolVersion:protocol};
    assert.equal((await legacyRpc(null,protocol,'initialize',params)).status,401);
    const init=await legacyRpc(accessToken,protocol,'initialize',params);
    if(!staging){
      assert.equal(init.status,400);
      assert.equal(init.payload?.error?.code,-32022);
      assert.equal(init.payload?.result,undefined);
      continue;
    }
    assert.equal(result(init).protocolVersion,protocol);
    assert.match(result(init).instructions,/site-specific owner grant/);
    assert.match(result(init).instructions,/signed management queue/);
    const tools=result(await legacyRpc(accessToken,protocol,'tools/list')).tools;
    assert.deepEqual(tools.map(t=>t.name).sort(),expected.sort());
    for(const tool of tools){
      const modern=listed.tools.find(t=>t.name===tool.name);
      assert.deepEqual(tool.annotations,modern.annotations,tool.name);
      assert.deepEqual(tool._meta?.securitySchemes,modern._meta?.securitySchemes,tool.name);
    }
    assert.deepEqual(toolData(await legacyLookup(accessToken,protocol,'https://example.com')),{sites:[]});
    assert.equal((await legacyLookup(null,protocol,'https://example.com')).status,401);
    pass('legacy '+protocol+' authenticated tool discovery; no implicit site access');
  }
  if(!staging)pass('production continues to reject legacy MCP');
  const list=(cursor)=>rpc(accessToken,'tools/call',{name:'wordpress_sites_list',arguments:cursor===undefined?{}:{cursor}});
  assert.deepEqual(toolData(await list()),{sites:[]});pass('no membership yields empty site list');
  await db.batch([
    db.prepare("INSERT INTO central_sites(id,tenant_id,canonical_origin,label,status,origin_verified) VALUES (?,?,?,?,?,1)").bind('fixture-site',TENANT,'https://example.com','Fixture','active'),
    db.prepare("INSERT INTO central_site_grants(site_id,tenant_id,subject,read_granted) VALUES (?,?,?,1)").bind('fixture-site',TENANT,SUBJECT),
    db.prepare("INSERT INTO central_sites(id,tenant_id,canonical_origin,label,status,origin_verified) VALUES (?,?,?,?,?,1)").bind('other-site','other-tenant','https://example.org','Other','active'),
    db.prepare("INSERT INTO central_site_grants(site_id,tenant_id,subject,read_granted) VALUES (?,?,?,1)").bind('other-site','other-tenant',SUBJECT),
  ]);
  assert.deepEqual(toolData(await list()),{sites:[]});pass('site grant without enrolled identity is denied');
  await db.prepare("INSERT INTO central_identity_links(provider,provider_subject,tenant_id,subject,status,approved_at) VALUES ('github',?,?,?,'active',CURRENT_TIMESTAMP)").bind(SUBJECT,TENANT,SUBJECT).run();
  assert.deepEqual(toolData(await list()).sites.map(s=>s.site_id),['fixture-site']);pass('real local D1 membership and tenant isolation');
  const findSite=(site_url,extra={})=>rpc(accessToken,'tools/call',{name:'wordpress_sites_list',arguments:{site_url,...extra}});
  assert.deepEqual(toolData(await findSite('https://EXAMPLE.com/')).sites.map(s=>s.site_id),['fixture-site']);
  assert.deepEqual(toolData(await findSite('https://example.org')),{sites:[]});
  assert.deepEqual(toolData(await findSite('https://unknown.example.com')),{sites:[]});
  assert.equal(result(await findSite('https://example.com',{cursor:'fixture-site'})).isError,true);
  assert.equal(result(await findSite('https://example.com/path')).isError,true);
  pass('exact HTTPS website lookup is tenant scoped, read only and mutually exclusive with cursor');
  if(staging){
    for(const protocol of legacyProtocols){
      assert.deepEqual(toolData(await legacyLookup(accessToken,protocol,fixtureOrigin)).sites.map(s=>s.site_id),['fixture-site']);
      assert.deepEqual(toolData(await legacyLookup(accessToken,protocol,'https://example.org')),{sites:[]});
      assert.equal(result(await legacyRpc(accessToken,protocol,'tools/call',{name:'wordpress_site_read_plan',arguments:{site_id:'other-site',action:'site.identity.inspect'}})).isError,true);
      assert.equal((await legacyRpc(accessToken,protocol,'tools/call',{name:'wordpress_management_direct',arguments:{}})).payload?.result?.isError??true,true);
      pass('legacy '+protocol+' same authorized site and cross-tenant denial');
    }
  }
  if(withOutbound){
    const queued=arguments_=>rpc(accessToken,'tools/call',{name:'wordpress_site_identity_read_queued',arguments:arguments_});
    const canary=site_url=>rpc(accessToken,'tools/call',{name:'wordpress_file_canary_queued',arguments:{site_url}});
    const unbound=result(await canary(fixtureOrigin));assert.equal(unbound.isError,true);assert.equal(unbound._meta?.['mcp/www_authenticate'],undefined);
    assert.equal(result(await queued({site_url:fixtureOrigin})).isError,true); // No signed binding.
    assert.equal(result(await queued({site_url:'https://example.org'})).isError,true);
    const keys=await crypto.subtle.generateKey('Ed25519',true,['sign','verify']);
    const publicKey=(await crypto.subtle.exportKey('jwk',keys.publicKey)).x;
    const binding='a'.repeat(32);
    await db.batch([
      db.prepare('INSERT INTO outbound_site_pins(id,tenant_id,origin,public_key,active) VALUES(?,?,?,?,1)').bind('b'.repeat(32),TENANT,fixtureOrigin,publicKey),
      db.prepare('INSERT INTO outbound_read_bindings VALUES(?,?,?,?,?,?,1)').bind(binding,TENANT,'fixture-site',SUBJECT,fixtureOrigin,publicKey),
    ]);
    function verifyChallenge(r){
      const answer=result(r);
      assert.equal(answer.isError,true);
      const challenge=answer._meta?.['mcp/www_authenticate'];
      assert.deepEqual(challenge,['Bearer resource_metadata="'+new URL('/.well-known/oauth-protected-resource/mcp',MCP).href+'", error="insufficient_scope", error_description="Consent is required for the staging file canary", scope="sites:read '+FILE_CANARY_SCOPE+'"']);
    }
    verifyChallenge(await canary(fixtureOrigin));
    const foreign=result(await canary('https://example.org'));assert.equal(foreign.isError,true);assert.equal(foreign._meta?.['mcp/www_authenticate'],undefined);
    for(const protocol of legacyProtocols)verifyChallenge(await legacyRpc(accessToken,protocol,'tools/call',{name:'wordpress_file_canary_queued',arguments:{site_url:fixtureOrigin}}));
    assert.equal((await db.prepare('SELECT COUNT(*) AS n FROM outbound_file_canary_jobs').first()).n,0);
    assert.equal((await db.prepare('SELECT write_granted FROM central_site_grants WHERE site_id=?').bind('fixture-site').first()).write_granted,0);
    pass('actual modern and legacy MCP insufficient-scope challenge; zero jobs, no widened grants');
    assert.equal(result(await queued({site_url:fixtureOrigin,site_id:'fixture-site'})).isError,true);
    const job=toolData(await queued({site_url:fixtureOrigin}));
    assert.equal(job.site_id,'fixture-site');assert.equal(job.status,'queued');assert.equal(job.executed,false);
    assert.equal((await db.prepare('SELECT COUNT(*) AS n FROM outbound_read_jobs WHERE id=? AND binding_id=?').bind(job.job_id,binding).first()).n,1);
    assert.equal((await db.prepare('SELECT write_granted FROM central_site_grants WHERE site_id=?').bind('fixture-site').first()).write_granted,0);
    assert.equal(toolData(await queued({site_url:fixtureOrigin,job_id:job.job_id})).executed,false);
    for(const protocol of legacyProtocols){
      const call=args=>legacyRpc(accessToken,protocol,'tools/call',{name:'wordpress_site_identity_read_queued',arguments:args});
      assert.equal(result(await call({site_url:'https://example.org'})).isError,true);
      assert.equal(toolData(await call({site_url:fixtureOrigin,job_id:job.job_id})).executed,false);
    }
    pass('authenticated queue via exact URL and existing read grant; no WordPress write permission');
  }

  // The synthetic driver dispatches asynchronously, allowing the Node-hosted
  // broker callback to run before the Worker deadline. Never deploy this route.
  async function fixtureEnrollment(operation,token,input){
    const response=await fetchLocal('https://fixture-driver.example/__fixture_enrollment',{method:'POST',headers:{authorization:'Bearer '+token,'content-type':'application/json'},body:JSON.stringify({operation,input})});
    if(response.status!==200)throw new Error('Fixture enrollment denied: '+response.status);
    return response.json();
  }
  const enrollment={reserve:(token,input)=>fixtureEnrollment('reserve',token,input),complete:(token,input)=>fixtureEnrollment('complete',token,input)};
  const inaccessible=await fetchLocal(new URL(MCP).origin+'/enrollment',{method:'POST',headers:{authorization:'Bearer '+accessToken,'content-type':'application/json'},body:'{}'});
  assert.ok(inaccessible.status===404||inaccessible.status===400||inaccessible.status===405);pass('no public enrollment HTTP route');
  if(staging&&withBroker){
    // Actual named RPC -> OAuth Auth Worker -> D1 -> same private broker.
    // Only the independent site-owner consent, DNS and native HTTPS are synthetic.
    const pairingOrigin='https://pairing.example.com',pairingPath=pairingOrigin+'/wp-json/webactueel-wordpress-connector/v1/mcp';
    const fixturePairingToken='synthetic-pairing-token-not-real';
    let pairingConsent=null;const pairingCalls=[];
    const verifyOwner=createSiteOwnerVerifier({now:Date.now,
      loadConsent:async()=>pairingConsent,resolve4:async()=>['93.184.216.34'],
      loadCredential:async(_binding,consentId)=>{
        assert.equal(consentId,'fixture-owner-consent');
        return {audience:pairingPath,scope:'wpconnector:read',expires_at:Date.now()+60000,token:fixturePairingToken};
      },
      request:(url,options,callback)=>{
        assert.equal(url.href,pairingPath);assert.equal(options.rejectUnauthorized,true);
        assert.equal(options.servername,'pairing.example.com');assert.equal(options.headers.authorization,'Bearer '+fixturePairingToken);
        options.lookup(url.hostname,{},(error,address,family)=>{assert.ifError(error);assert.equal(address,'93.184.216.34');assert.equal(family,4);});
        const req=new EventEmitter();req.destroy=()=>{};req.end=body=>{
          const rpc=JSON.parse(body),args=rpc.params.arguments;pairingCalls.push(args.action);
          assert.equal(args.dry_run,true);assert.equal(args.confirm,false);assert.deepEqual(args.payload,{});
          const data=args.action==='connector.discover'
            ?{wordpress:{environment_type:'staging',site_url:pairingOrigin},builders:fixtureBuilders}
            :{fields:{WPLANG:'nl_NL',blogname:'Fixture',blogdescription:'Synthetic',timezone_string:'UTC'},fingerprint:'a'.repeat(64)};
          const res=new EventEmitter();res.statusCode=200;res.headers={'content-type':'application/json'};res.destroy=()=>{};
          queueMicrotask(()=>{callback(res);res.emit('data',Buffer.from(JSON.stringify({jsonrpc:'2.0',id:rpc.id,result:{isError:false,structuredContent:{result:{version:1,ok:true,action:args.action,request_id:args.request_id,dry_run:true,data}}}})));res.emit('end');});
        };return req;
      }});
    pairingProofHandler=createPrivateOwnerProofHandler({verifyOwner});
    await assert.rejects(async()=>await enrollment.reserve('invalid-local-token-not-real',{origin:pairingOrigin}));
    assert.equal((await db.prepare('SELECT COUNT(*) AS n FROM central_pairing_challenges').first()).n,0);
    pass('invalid central token denied before private enrollment');
    const pendingSite=await enrollment.reserve(accessToken,{origin:pairingOrigin});
    assert.deepEqual(toolData(await list()).sites.map(s=>s.site_id),['fixture-site']);
    const storedChallenge=await db.prepare('SELECT secret_hash,consumed_at FROM central_pairing_challenges WHERE site_id=?').bind(pendingSite.site_id).first();
    assert.equal(storedChallenge.secret_hash,createHash('sha256').update(pendingSite.secret).digest('hex'));
    assert.equal(storedChallenge.consumed_at,null);pass('real D1 pending pairing invisible; digest only');
    const pairInput={site_id:pendingSite.site_id,origin:pendingSite.origin,secret:pendingSite.secret};
    await assert.rejects(async()=>await enrollment.complete(accessToken,{...pairInput,secret:'0'.repeat(64)}));
    await assert.rejects(async()=>await enrollment.complete(accessToken,pairInput));assert.deepEqual(pairingCalls,[]);
    pairingConsent={site_id:pendingSite.site_id,tenant_id:TENANT,subject:SUBJECT,origin:pairingOrigin,
      challenge_sha256:storedChallenge.secret_hash,expires_at:pendingSite.expires_at,consent_id:'fixture-owner-consent',
      administrator_approved:true,approved_at:Date.now(),revoked_at:null,scope:'wpconnector:read'};
    const pairedSite=await enrollment.complete(accessToken,pairInput);
    assert.deepEqual(pairingCalls,['connector.discover','site.identity.inspect']);assert.equal(pairingProofCalls,2);pass('actual private Worker RPC requires consent and two native reads');
    assert.deepEqual(pairedSite,{site_id:pendingSite.site_id,site_url:pendingSite.origin,access:'read'});
    assert.deepEqual(toolData(await list()).sites.map(s=>s.site_id).sort(),['fixture-site',pendingSite.site_id].sort());
    const pairedGrant=await db.prepare('SELECT read_granted,write_granted FROM central_site_grants WHERE site_id=?').bind(pendingSite.site_id).first();
    assert.deepEqual(pairedGrant,{read_granted:1,write_granted:0});
    await assert.rejects(async()=>await enrollment.complete(accessToken,pairInput));pass('real D1 atomic read-only pairing and replay denial');
    await db.prepare('UPDATE central_site_grants SET revoked_at=CURRENT_TIMESTAMP WHERE site_id=?').bind(pendingSite.site_id).run();
    assert.deepEqual(toolData(await list()).sites.map(s=>s.site_id),['fixture-site']);pass('paired grant revocation hides site');

  }else{
    await assert.rejects(async()=>await enrollment.reserve(accessToken,{origin:'https://pairing.example.com'}));
    assert.equal((await db.prepare('SELECT COUNT(*) AS n FROM central_pairing_challenges').first()).n,0);
    assert.equal(pairingProofCalls,0);pass('private enrollment disabled outside approved staging broker fixture');
  }
  const plan=await rpc(accessToken,'tools/call',{name:'wordpress_site_read_plan',arguments:{site_id:'fixture-site',action:'site.identity.inspect'}});
  assert.equal(toolData(plan).executed,false);assert.equal(toolData(plan).plan.dry_run,true);pass('read plan does not dispatch');
  const other=await rpc(accessToken,'tools/call',{name:'wordpress_site_read_plan',arguments:{site_id:'other-site',action:'site.identity.inspect'}});
  assert.equal(result(other).isError,true);pass('other tenant denied');
  if(withBroker){
    const execute=(site_id,action='site.identity.inspect')=>rpc(accessToken,'tools/call',{name:'wordpress_site_read_execute',arguments:{site_id,action}});
    assert.equal(brokerCalls,0);assert.equal(nativeCalls,0);
    const found=toolData(await execute('fixture-site','connector.discover'));
    assert.deepEqual(found,{site_id:'fixture-site',action:'connector.discover',executed:true,result:{environment:'staging',builders:fixtureBuilders}});
    assert.equal(brokerCalls,1);assert.equal(nativeCalls,1);pass('authenticated Worker to private broker discovery');
    const identity=toolData(await execute('fixture-site'));
    assert.equal(identity.executed,true);assert.equal(identity.result.fields.blogname,'Fixture');
    assert.equal(brokerCalls,2);assert.equal(nativeCalls,3);pass('broker verifies staging before identity read');
    assert.equal(result(await execute('other-site')).isError,true);
    assert.equal(brokerCalls,2);assert.equal(nativeCalls,3);pass('ungranted site cannot reach broker');
    nativeAllowed=false;
    assert.equal(result(await execute('fixture-site')).isError,true);
    assert.equal(brokerCalls,3);assert.equal(nativeCalls,4);nativeAllowed=true;pass('native credential rejection fails closed');
    const badAction=await execute('fixture-site','post.update');
    assert.ok(badAction.payload?.error||badAction.payload?.result?.isError===true);
    assert.equal(brokerCalls,3);assert.equal(nativeCalls,4);pass('mutations do not reach broker');
  }
  // Real D1 keyset pages through the existing authenticated tool.
  const pageIds=Array.from({length:105},(_,i)=>'page-site-'+String(i).padStart(3,'0'));
  for(let offset=0;offset<pageIds.length;offset+=25){
    await db.batch(pageIds.slice(offset,offset+25).flatMap(id=>[
      db.prepare("INSERT INTO central_sites(id,tenant_id,canonical_origin,label,status,origin_verified) VALUES (?,?,?,?,?,1)").bind(id,TENANT,'https://'+id+'.example.com','Fixture','active'),
      db.prepare("INSERT INTO central_site_grants(site_id,tenant_id,subject,read_granted) VALUES (?,?,?,1)").bind(id,TENANT,SUBJECT),
    ]));
  }
  const page1=toolData(await list());
  assert.deepEqual(page1.sites.map(s=>s.site_id),['fixture-site',...pageIds.slice(0,99)]);
  assert.equal(page1.next_cursor,pageIds[98]);
  await db.prepare('UPDATE central_site_grants SET revoked_at=CURRENT_TIMESTAMP WHERE site_id=?').bind(pageIds[99]).run();
  const page2=toolData(await list(page1.next_cursor));
  assert.deepEqual(page2.sites.map(s=>s.site_id),pageIds.slice(100));assert.equal(Object.hasOwn(page2,'next_cursor'),false);
  assert.deepEqual(toolData(await list(pageIds[104])),{sites:[]});
  pass('authenticated D1 pagination over 100 sites with live grant revocation');
  await db.prepare("UPDATE central_identity_links SET revoked_at=CURRENT_TIMESTAMP WHERE tenant_id=?").bind(TENANT).run();
  assert.deepEqual(toolData(await list(page1.next_cursor)),{sites:[]});pass('old page cursor cannot restore revoked membership');
  assert.deepEqual(toolData(await list()),{sites:[]});pass('membership revocation effective immediately');
  if(staging)for(const protocol of legacyProtocols)assert.deepEqual(toolData(await legacyLookup(accessToken,protocol,fixtureOrigin)),{sites:[]});
  await assert.rejects(async()=>await enrollment.reserve(accessToken,{origin:'https://another-pairing.example.com'}));
  pass('private enrollment cannot reserve with revoked membership');
  if(withBroker){assert.equal(result(await rpc(accessToken,'tools/call',{name:'wordpress_site_read_execute',arguments:{site_id:'fixture-site',action:'site.identity.inspect'}})).isError,true);assert.equal(brokerCalls,3);assert.equal(nativeCalls,4);pass('revoked membership prevents private dispatch');}
  r=await fetchLocal(meta.token_endpoint,form({grant_type:'refresh_token',refresh_token:refreshToken,client_id:clientId,resource:MCP}));assert.equal(r.status,200);const refreshed=await r.json();assert.ok(refreshed.access_token);accessToken=refreshed.access_token;pass('refresh token');
  assert.deepEqual(toolData(await list()),{sites:[]});pass('refreshed token cannot restore revoked membership');
  r=await fetchLocal(meta.revocation_endpoint,form({token:accessToken,token_type_hint:'access_token',client_id:clientId}));assert.equal(r.status,200);r=await fetchLocal(MCP,{headers:{authorization:'Bearer '+accessToken}});assert.equal(r.status,401);pass('revoked access token denied');
  if(withHosting){
    const before=outboundCalls;
    const wrong=new URLSearchParams({client_id:clientId,redirect_uri:cb,response_type:'code',scope:'sites:read hosting:read',state:nonce(),code_challenge:digest(nonce()),code_challenge_method:'S256',resource:HOSTING_STAGING_RESOURCE});
    assert.equal((await browser(AUTH+'/authorize?'+wrong)).status,400);
    assert.equal(outboundCalls,before);
    const login=await authorize('approve',false,HOSTING_STAGING_RESOURCE,'hosting:read offline_access');
    assert.equal(login.error,null);assert.ok(login.code);
    r=await fetchLocal(meta.token_endpoint,form({grant_type:'authorization_code',code:login.code,client_id:clientId,redirect_uri:cb,code_verifier:verifier,resource:HOSTING_STAGING_RESOURCE}));
    assert.equal(r.status,200);const hosting=await r.json();assert.equal(hosting.scope,'hosting:read offline_access');assert.equal(hosting.resource,HOSTING_STAGING_RESOURCE);
    const crossed=await fetchLocal(MCP,{headers:{authorization:'Bearer '+hosting.access_token}});
    assert.equal(crossed.status,401);
    r=await fetchLocal(meta.token_endpoint,form({grant_type:'refresh_token',refresh_token:hosting.refresh_token,client_id:clientId,resource:MCP}));assert.equal(r.status,400);
    r=await fetchLocal(meta.token_endpoint,form({grant_type:'refresh_token',refresh_token:hosting.refresh_token,client_id:clientId,resource:HOSTING_STAGING_RESOURCE}));
    assert.equal(r.status,200);const renewed=await r.json();assert.equal(renewed.resource,HOSTING_STAGING_RESOURCE);assert.equal(renewed.scope,'hosting:read offline_access');
    r=await fetchLocal(meta.revocation_endpoint,form({token:renewed.refresh_token,token_type_hint:'refresh_token',client_id:clientId}));assert.equal(r.status,200);
    r=await fetchLocal(meta.token_endpoint,form({grant_type:'refresh_token',refresh_token:renewed.refresh_token,client_id:clientId,resource:HOSTING_STAGING_RESOURCE}));assert.equal(r.status,400);
    pass('real central auth GitHub consent, separate hosting audience, refresh and revocation');
  }
  assert.deepEqual(denied,[]);pass('no unexpected outbound requests');console.log('INTEGRATION PASS');
}catch(e){console.error('INTEGRATION FAIL',e.message);process.exitCode=1;}finally{await mf.dispose();}
