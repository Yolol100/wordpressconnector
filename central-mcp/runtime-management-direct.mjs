// Disposable Miniflare runtime: actual OAuth, MCP and private Worker RPC/D1.
// Only the site owner consent and the native WordPress port are synthetic.
// Run after both pinned cf builds. No real network, account or deployment.
import assert from 'node:assert/strict';
import {readFile} from 'node:fs/promises';
import {resolve} from 'node:path';
import {Miniflare,Response,convertV4MiniflareOptions} from 'miniflare';
import {createHash,randomBytes} from 'node:crypto';
import {STAGING} from './staging-config.mjs';
import {CAPABILITIES,DIRECT_MANAGEMENT_SCOPES,operation} from './src/management-policy.mjs';
import {MANAGEMENT_EXECUTION_DOMAINS,MANAGEMENT_EXECUTION_ALL_SCOPES,MANAGEMENT_EXECUTION_SENSITIVE_SCOPE,MANAGEMENT_EXECUTION_SYSTEM_SCOPE} from './src/management-execution-policy.mjs';
const SCOPES=Object.values(DIRECT_MANAGEMENT_SCOPES),SCOPE=SCOPES.join(' ');
// Only synthetic keys and sites. This combines the live reader contract with the
// disabled-by-default management candidate, not an approved deployment profile.
const signer=await crypto.subtle.generateKey('Ed25519',true,['sign','verify']);
const {kty,crv,x,d}=await crypto.subtle.exportKey('jwk',signer.privateKey);
const resultKey=randomBytes(32).toString('base64url');
const readTools=['wordpress_site_configuration','wordpress_site_identity_read_queued','wordpress_site_read_plan','wordpress_sites_list'];
const outboundManagementFlags={OUTBOUND_MANAGEMENT_READ_ENABLED:'1',OUTBOUND_MANAGEMENT_WRITE_ENABLED:'1',OUTBOUND_MANAGEMENT_EXECUTION_ENABLED:'1',OUTBOUND_MANAGEMENT_EXECUTION_WRITE_ENABLED:'1',OUTBOUND_MANAGEMENT_EXECUTION_ORIGIN:'https://test.vroomrijscholen.nl'};
const domainTools=MANAGEMENT_EXECUTION_DOMAINS.flatMap(d=>['wordpress_management_'+d.key+'_preview','wordpress_management_'+d.key+'_apply']);
const rollbackTools=['settings','seo','settings_fields','woocommerce_coupon','theme_mod_remove','file_create','file_write','file_delete','role_create','role_update','role_delete','cron_schedule','cron_delete'].map(s=>'wordpress_management_'+s+'_rollback');
const outboundTools=[...domainTools,...rollbackTools,'wordpress_management_read_queued','wordpress_management_write_queued','wordpress_management_core_preview','wordpress_management_core_apply','wordpress_management_recovery_preview','wordpress_management_recovery_apply'];

const AUTH=STAGING.issuer,MCP=STAGING.resource,TENANT=STAGING.tenant,SUB='123456789';
const callback='https://client.example/callback',FAKE='fixture-secret-not-real-0123456789',UPSTREAM='fixture-upstream-token-not-real-0123456789';
const root=process.cwd(),nonce=()=>randomBytes(32).toString('base64url'),digest=x=>createHash('sha256').update(x).digest('base64url');
const common={modules:true,compatibilityDate:'2026-11-22',compatibilityFlags:['nodejs_compat','global_fetch_strictly_public']};
const deny=async req=>{throw Error('Unexpected outbound '+new URL(req.url).origin);};
const pass=x=>console.log('PASS '+x);
let challenge,upstreamCalls=0,mf;
const fixtureCode=`import {WorkerEntrypoint} from 'cloudflare:workers';
import {createDirectManagementBroker} from './src/management-broker.mjs';
import {CAPABILITIES,operation,nativePlan} from './src/management-policy.mjs';
export default class Broker extends WorkerEntrypoint{
 fetch(){return new Response(null,{status:404});}
 async manageDirect(input){
  const db=this.env.REGISTRY;
  const key=await crypto.subtle.importKey('raw',new Uint8Array(32).fill(7),{name:'HMAC',hash:'SHA-256'},false,['sign']);
  const keyOf=i=>i.site_id+':'+i.capability+':'+i.target_key;
  const get=i=>db.prepare('SELECT value,revision,status FROM fixture_native_objects WHERE id=?').bind(keyOf(i)).first();
  const hash=async x=>Array.from(new Uint8Array(await crypto.subtle.digest('SHA-256',new TextEncoder().encode(x))),b=>b.toString(16).padStart(2,'0')).join('');
  const snap=p=>hash(JSON.stringify([p.value,p.revision,p.status]));
  const echo=(i,extra)=>({...Object.fromEntries(['tenant_id','subject','site_id','origin','request_id','capability','target_key'].map(k=>[k,i[k]])),environment:'staging',native_scope:CAPABILITIES[i.capability].nativeScope,...extra});
  const broker=createDirectManagementBroker({registry:db,key,resolveSite:async id=>{
   return {
    async prepare(i,signal){
     signal.throwIfAborted();const p=await get(id);if(!p||p.status!=='draft')throw Error('invalid state');
     const snapshot=await snap(p),recovery_id='backup-'+i.request_id;
     const r=await db.prepare('INSERT INTO fixture_native_recovery(id,object_id,value,revision,status) VALUES (?,?,?,?,?)').bind(recovery_id,keyOf(id),p.value,p.revision,p.status).run();
     if(r.meta.changes!==1)throw Error('backup failed');
     return echo(i,{snapshot,value:p.value,recovery_id});
    },
    async apply(i,signal){
     signal.throwIfAborted();const p=await get(id),b=await db.prepare('SELECT value,revision,status FROM fixture_native_recovery WHERE id=? AND object_id=?').bind(i.recovery_id,keyOf(id)).first();
     if(!p||!b||p.status!=='draft'||await snap(p)!==i.snapshot||await snap(b)!==i.snapshot)throw Error('stale');
     const op=operation(Object.fromEntries(['tenant_id','subject','site_id','origin','request_id','capability','target','value'].map(k=>[k,i[k]])),i.origin);
     const plan=nativePlan(op,{snapshot:i.snapshot,before_sha256:i.capability==='file_text'?await hash(p.value):undefined});
     if(JSON.stringify(plan.apply)!==JSON.stringify(i.native_request))throw Error('native plan mismatch');
     const result=await db.prepare("UPDATE fixture_native_objects SET value=?,revision=revision+1 WHERE id=? AND status='draft' AND revision=? AND value=?").bind(i.value,keyOf(id),p.revision,p.value).run();
     if(result.meta.changes!==1)throw Error('write rejected');
     return echo(i,{state:'applied'});
    },
    async read(i,signal){signal.throwIfAborted();const p=await get(id);return echo(i,{snapshot:await snap(p),value:p.value});}
   };
  }});
  return broker.manageDirect(input);
 }
}`;
const makeOptions=async(client)=>{
 const direct=!!client;
 return convertV4MiniflareOptions({host:'127.0.0.1',port:0,workers:[
  {...common,name:'driver',script:`export default {async fetch(req,env){const u=${JSON.stringify(MCP)};const h=new Headers(req.headers);h.set('host',new URL(u).host);return env.RESOURCE.fetch(new Request(u,{method:req.method,headers:h,body:req.body}));}}`,
    routes:['fixture-driver.example/*'],serviceBindings:{RESOURCE:'resource'},outboundService:deny},
  {...common,name:'resource',scriptPath:'.cloudflare/output/v1/workers/default/bundle/worker.js',routes:[new URL(MCP).hostname+'/*'],
    bindings:{AUTH_SERVER_URL:AUTH,MCP_SERVER_URL:MCP,DEPLOYMENT_MODE:'staging',OUTBOUND_READ_ENABLED:'1',OUTBOUND_FIRST_SERVER_PUBLIC_KEY:x,OUTBOUND_FIRST_SETUP_ENABLED:'1',OUTBOUND_FIRST_TENANT:TENANT,OUTBOUND_FIRST_OWNER:SUB,OUTBOUND_FIRST_BROWSER_CLIENT_ID:'FixtureOutboundClient01',...(direct?{SITE_DIRECT_MANAGEMENT_ENABLED:'1',...outboundManagementFlags}:{})},
    ratelimits:{OUTBOUND_READ_LIMIT:{namespace_id:'1001',simple:{limit:20,period:60}}},
    secretsStoreSecrets:{OUTBOUND_READ_JOB_SIGNER:{store_id:'fixture-outbound-store',secret_name:'fixture-outbound-signer'},OUTBOUND_READ_RESULT_KEY:{store_id:'fixture-outbound-store',secret_name:'fixture-outbound-result'}},
    serviceBindings:{AUTH_SERVER:'auth',...(direct?{SITE_DIRECT_MANAGEMENT_BROKER:'broker'}:{})},d1Databases:{REGISTRY:'fixture-db'},outboundService:deny},
  {...common,name:'auth',scriptPath:'auth/.cloudflare/output/v1/workers/default/bundle/worker.js',routes:[new URL(AUTH).hostname+'/*'],
    bindings:{ISSUER:AUTH,MCP_SERVER_URL:MCP,DEPLOYMENT_MODE:'staging',TENANT_ID:TENANT,GITHUB_ALLOWED_USER_ID:SUB,GITHUB_CLIENT_ID:'FixtureOAuthClient01',
      ...(direct?{SITE_DIRECT_MANAGEMENT_ENABLED:'1',SITE_DIRECT_MANAGEMENT_CLIENT_ID:client,...outboundManagementFlags,OUTBOUND_MANAGEMENT_READ_CLIENT_ID:client,OUTBOUND_MANAGEMENT_WRITE_CLIENT_ID:client,OUTBOUND_MANAGEMENT_EXECUTION_CLIENT_ID:client}:{})},
    kvNamespaces:{OAUTH_KV:'fixture-kv'},secretsStoreSecrets:{GITHUB_CLIENT_SECRET:{store_id:'fixture-store',secret_name:'fixture-oauth'}},
    outboundService:async req=>{
     ++upstreamCalls;
     if(req.url==='https://github.com/login/oauth/access_token'&&req.method==='POST'){
      const body=new URLSearchParams(await req.text());assert.equal(body.get('client_secret'),FAKE);
      assert.equal(body.get('redirect_uri'),AUTH+'/callback');assert.equal(digest(body.get('code_verifier')),challenge);
      return Response.json({access_token:UPSTREAM,token_type:'bearer'});
     }
     if(req.url==='https://api.github.com/user'&&req.method==='GET'){
      assert.equal(req.headers.get('authorization'),'Bearer '+UPSTREAM);return Response.json({id:Number(SUB)});
     }
     return deny(req);
    }},
  ...(direct?[{...common,name:'broker',modulesRoot:root,modules:[
    {type:'ESModule',path:resolve(root,'fixture-direct-broker.mjs'),contents:fixtureCode},
    {type:'ESModule',path:resolve(root,'src/management-broker.mjs'),contents:await readFile('src/management-broker.mjs','utf8')},
    {type:'ESModule',path:resolve(root,'src/management-policy.mjs'),contents:await readFile('src/management-policy.mjs','utf8')},
    {type:'ESModule',path:resolve(root,'src/site-policy.mjs'),contents:await readFile('src/site-policy.mjs','utf8')},
   ],d1Databases:{REGISTRY:'fixture-db'},outboundService:deny}]:[])
 ]});
};
const origins=new Set([AUTH,new URL(MCP).origin,'https://fixture-driver.example']);
const local=(url,init={})=>{assert.ok(origins.has(new URL(url).origin));return mf.dispatchFetch(url,{...init,redirect:'manual'});};
const form=fields=>({method:'POST',headers:{'content-type':'application/x-www-form-urlencoded'},body:new URLSearchParams(fields)});
const cookies=new Map();
async function browser(url,init={}){
 const headers=new Headers(init.headers);if(cookies.size)headers.set('cookie',[...cookies].map(([k,v])=>k+'='+v).join('; '));
 const r=await local(url,{...init,headers});for(const c of r.headers.getSetCookie()){const p=c.split(';')[0],i=p.indexOf('=');if(p.slice(i+1))cookies.set(p.slice(0,i),p.slice(i+1));else cookies.delete(p.slice(0,i));}return r;
}
async function setup(client){
 mf=new Miniflare(await makeOptions(client));
 const factory=await mf.getSecretsStoreSecretAPI('GITHUB_CLIENT_SECRET','auth');await factory().create(FAKE);
 await (await mf.getSecretsStoreSecretAPI('OUTBOUND_READ_JOB_SIGNER','resource'))().create(JSON.stringify({kty,crv,x,d}));
 await (await mf.getSecretsStoreSecretAPI('OUTBOUND_READ_RESULT_KEY','resource'))().create(resultKey);
}
async function register(name){
 const r=await local(AUTH+'/oauth/register',{method:'POST',headers:{'content-type':'application/json'},
  body:JSON.stringify({client_name:name,redirect_uris:[callback],token_endpoint_auth_method:'none',grant_types:['authorization_code','refresh_token'],response_types:['code']})});
 assert.equal(r.status,201);return (await r.json()).client_id;
}
function authURL(client,scope,verifier,state){return AUTH+'/authorize?'+new URLSearchParams({client_id:client,redirect_uri:callback,response_type:'code',scope,state,code_challenge:digest(verifier),code_challenge_method:'S256',resource:MCP});}
async function token(client,scope){
 cookies.clear();const verifier=nonce(),state=nonce();
 let r=await browser(authURL(client,scope,verifier,state));assert.equal(r.status,200,'consent page');
 const html=await r.text();if(scope.includes(SCOPE))assert.match(html,/separate revocable standing website-owner grants/);
 const handle=html.match(/name="handle" value="([^"]+)"/)?.[1];assert.ok(handle);
 r=await browser(AUTH+'/authorize',{...form({handle,decision:'approve'}),headers:{'content-type':'application/x-www-form-urlencoded',origin:AUTH,referer:AUTH+'/authorize'}});
 assert.equal(r.status,302);const github=new URL(r.headers.get('location'));assert.equal(github.origin,'https://github.com');challenge=github.searchParams.get('code_challenge');
 r=await browser(AUTH+'/callback?'+new URLSearchParams({code:'fixture-code-12345',state:github.searchParams.get('state')}));
 assert.equal(r.status,302);const target=new URL(r.headers.get('location'));assert.equal(target.origin,new URL(callback).origin);assert.equal(target.searchParams.get('state'),state);
 const code=target.searchParams.get('code');assert.ok(code);
 r=await local(AUTH+'/oauth/token',form({grant_type:'authorization_code',code,client_id:client,redirect_uri:callback,code_verifier:verifier,resource:MCP}));
 if(r.status!==200)throw Error('token exchange '+r.status+' '+JSON.stringify(await r.json()));
 const t=await r.json();assert.ok(t.access_token);return t;
}
let rpcId=0;
async function rpc(token,method,params={}){
 const r=await local('https://fixture-driver.example/mcp',{method:'POST',headers:{host:new URL(MCP).host,authorization:'Bearer '+token,'content-type':'application/json',accept:'application/json, text/event-stream','mcp-protocol-version':'2026-07-28','mcp-method':method,...(params.name?{'mcp-name':params.name}:{})},
  body:JSON.stringify({jsonrpc:'2.0',id:++rpcId,method,params:{...params,_meta:{'io.modelcontextprotocol/protocolVersion':'2026-07-28','io.modelcontextprotocol/clientInfo':{name:'fixture',version:'1.0'},'io.modelcontextprotocol/clientCapabilities':{}}}})});
 assert.equal(r.status,200);const raw=await r.text();let data;try{data=JSON.parse(raw);}catch{data=JSON.parse(raw.split('\n').find(x=>x.startsWith('data:')).slice(5));}
 assert.ok(data.result,JSON.stringify(data.error));return data.result;
}
const fixtures={
 file_text:{target:{path:'wp-content/themes/fixture/style.css'},before:'/* original */',after:'/* edited */'},
 elementor_heading:{target:{post_id:71,element_id:'heading01'},before:'Original heading',after:'Edited heading'},
 woocommerce_draft_name:{target:{product_id:82},before:'Original product',after:'Edited product'},
};
const action=(token,site,c,request,value)=>rpc(token,'tools/call',{name:'wordpress_management_direct',arguments:{site_id:site,capability:c,target:fixtures[c].target,request_id:request,value}});
const raw=(s,c,request,value)=>({tenant_id:TENANT,subject:SUB,site_id:s,origin:'https://'+s+'.example.org',request_id:request,capability:c,target:fixtures[c].target,value});
const hash=x=>createHash('sha256').update(x).digest('hex');
try{
 await setup();
 const app=await register('Fixture existing app'),other=await register('Fixture other app');
 let r=await local(AUTH+'/.well-known/oauth-authorization-server');const metadata=await r.json();assert.ok([...SCOPES,...MANAGEMENT_EXECUTION_ALL_SCOPES].every(s=>!metadata.scopes_supported.includes(s)));
 r=await local(MCP);assert.equal(r.status,401);assert.ok(!r.headers.get('www-authenticate').includes('sites:management'));
 const kv=await mf.getKVNamespace('OAUTH_KV','auth'),registrations=[];
 for(const client of [app,other]){const k='client:'+client,v=await kv.get(k);assert.ok(v);registrations.push([k,v]);}
 const old=await token(app,'sites:read offline_access');
 assert.deepEqual((await rpc(old.access_token,'tools/list')).tools.map(t=>t.name).sort(),readTools);
 assert.notEqual((await browser(authURL(app,'sites:read '+SCOPE,nonce(),nonce()))).status,200);
 pass('default catalog stays read-only and direct scopes are unavailable');
 await mf.dispose();mf=null;await setup(app);
 const next=await mf.getKVNamespace('OAUTH_KV','auth');for(const [k,v] of registrations)await next.put(k,v);
 const db=await mf.getD1Database('REGISTRY','resource');
 for(const filename of ['schema.sql','schema-management.sql','schema-management-direct.sql']){
  const sql=await readFile(filename,'utf8');await db.batch(sql.replace(/^--.*$/gm,'').split(';').map(s=>s.trim()).filter(Boolean).map(s=>db.prepare(s)));
 }
 for(const filename of ['schema-outbound-read.sql','schema-outbound-read-pins.sql'])for(const statement of (await readFile(filename,'utf8')).split('-- @statement'))await db.prepare(statement.trim()).run();
 const signedSites=new Map();
 await db.batch([
  db.prepare('CREATE TABLE fixture_native_objects(id TEXT PRIMARY KEY,value TEXT,revision INTEGER,status TEXT)'),
  db.prepare('CREATE TABLE fixture_native_recovery(id TEXT PRIMARY KEY,object_id TEXT,value TEXT,revision INTEGER,status TEXT)'),
  db.prepare("INSERT INTO central_identity_links(provider,provider_subject,tenant_id,subject,status,approved_at) VALUES ('github',?,?,?,'active',CURRENT_TIMESTAMP)").bind(SUB,TENANT,SUB),
 ]);
 const now=Math.floor(Date.now()/1000);
 for(const s of ['alpha-site','bravo-site']){
  const origin='https://'+s+'.example.org';
  await db.batch([
   db.prepare("INSERT INTO central_sites(id,tenant_id,canonical_origin,status,origin_verified) VALUES (?,?,?,'active',1)").bind(s,TENANT,origin),
   db.prepare('INSERT INTO central_site_grants(site_id,tenant_id,subject,read_granted,write_granted) VALUES (?,?,?,1,1)').bind(s,TENANT,SUB),
  ]);
  const keys=await crypto.subtle.generateKey('Ed25519',true,['sign','verify']);
  const publicKey=(await crypto.subtle.exportKey('jwk',keys.publicKey)).x;
  const binding=randomBytes(16).toString('hex');
  await db.batch([
   db.prepare('INSERT INTO outbound_site_pins(id,tenant_id,origin,public_key,active) VALUES(?,?,?,?,1)').bind(randomBytes(16).toString('hex'),TENANT,origin,publicKey),
   db.prepare('INSERT INTO outbound_read_bindings VALUES(?,?,?,?,?,?,1)').bind(binding,TENANT,s,SUB,origin,publicKey),
  ]);
  signedSites.set(s,{origin,binding,keys});
  for(const c of Object.keys(fixtures)){
   const op=operation(raw(s,c,'fixture-setup-'+s+'-'+c,fixtures[c].after),origin),epoch=hash(s+c);
   await db.batch([
    db.prepare('INSERT INTO central_management_grants(tenant_id,subject,site_id,capability,target_key,grant_epoch,approved_at) VALUES (?,?,?,?,?,?,?)').bind(TENANT,SUB,s,c,op.target_key,epoch,now-1),
    db.prepare('INSERT INTO central_management_direct_grants(direct_grant_id,tenant_id,subject,site_id,origin,capability,target_key,grant_epoch,approved_at,expires_at) VALUES (?,?,?,?,?,?,?,?,?,?)').bind(hash('grant'+s+c),TENANT,SUB,s,origin,c,op.target_key,epoch,now-1,now+3600),
    db.prepare("INSERT INTO fixture_native_objects(id,value,revision,status) VALUES (?,?,1,'draft')").bind(s+':'+c+':'+op.target_key,fixtures[c].before),
   ]);
  }
 }
 r=await local(AUTH+'/.well-known/oauth-authorization-server');const enabled=await r.json();assert.ok([...SCOPES,...MANAGEMENT_EXECUTION_ALL_SCOPES].every(s=>enabled.scopes_supported.includes(s)));
 r=await local(new URL(MCP).origin+'/.well-known/oauth-protected-resource/mcp');assert.equal(r.status,200);
 const resourceMetadata=await r.json();assert.ok(MANAGEMENT_EXECUTION_ALL_SCOPES.every(s=>resourceMetadata.scopes_supported.includes(s)));
 r=await local(MCP,{method:'POST',headers:{'content-type':'application/json'},body:'{}'});assert.equal(r.status,401);
 const advertised=r.headers.get('www-authenticate').match(/scope="([^"]+)"/)[1].split(' ');
 assert.deepEqual(new Set(advertised),new Set(['sites:read',...MANAGEMENT_EXECUTION_ALL_SCOPES.filter(s=>![MANAGEMENT_EXECUTION_SENSITIVE_SCOPE,MANAGEMENT_EXECUTION_SYSTEM_SCOPE].includes(s))]));
 assert.notEqual((await browser(authURL(other,'sites:read sites:management-execution sites:management-read',nonce(),nonce()))).status,200);
 pass('real management authorization and resource discovery align; initial challenge offers ordinary scopes, elevated scopes require step-up');
 const before=upstreamCalls;assert.notEqual((await browser(authURL(other,'sites:read '+SCOPE,nonce(),nonce()))).status,200);assert.equal(upstreamCalls,before);
 pass('direct scopes denied to another registered client');
 const managementConsent='sites:read sites:management-execution sites:management-read sites:management:settings:read';
 const managementToken=await token(app,managementConsent);
 assert.deepEqual(new Set(managementToken.scope.split(' ')),new Set(managementConsent.split(' ')));
 const read=await token(app,'sites:read offline_access');
 assert.deepEqual(new Set(read.scope.split(' ')),new Set(['sites:read','offline_access']));
 pass('pinned client obtains explicitly requested management scopes; fresh read-only token is not elevated');
 assert.equal((await action(read.access_token,'alpha-site','file_text','read-only-req01','Blocked')).isError,true);
 assert.equal((await db.prepare('SELECT count(*) n FROM fixture_native_recovery').first()).n,0);
 // The same OAuth client and resource still execute the proven outbound read
 // contract without any management scope. Native WordPress results are synthetic.
 const readQueue=(t,args)=>rpc(t,'tools/call',{name:'wordpress_site_identity_read_queued',arguments:args});
 const unpack=r=>{assert.notEqual(r.isError,true,JSON.stringify(r));return JSON.parse(r.content[0].text);};
 const send=async(s,kind,fields)=>{
  const {origin,binding,keys}=signedSites.get(s);
  const body=JSON.stringify({aud:new URL(MCP).origin,site:origin,grant:binding,nonce:randomBytes(16).toString('hex'),ts:Math.floor(Date.now()/1000),...fields});
  const signature=Buffer.from(await crypto.subtle.sign('Ed25519',keys.privateKey,new TextEncoder().encode('webactueel/wordpress-outbound-read/v1\n'+kind+'\n'+body))).toString('base64url');
  return local(new URL(MCP).origin+'/wordpress/outbound/read/'+kind,{method:'POST',headers:{'content-type':'application/json','x-wp-read-binding':binding,'x-wp-read-signature':signature},body});
 };
 for(const site of signedSites.keys()){
  const queued=unpack(await readQueue(read.access_token,{site_url:signedSites.get(site).origin}));
  assert.equal(queued.status,'queued');assert.equal(queued.executed,false);
  const p=await send(site,'poll',{});
  assert.equal(p.status,200);
  const body=await p.text();
  const sig=Buffer.from(p.headers.get('x-wp-read-signature'),'base64url');
  assert.equal(await crypto.subtle.verify('Ed25519',signer.publicKey,sig,new TextEncoder().encode('webactueel/wordpress-outbound-read/v1\njob\n'+body)),true);
  const j=JSON.parse(body);assert.equal(j.job,queued.job_id);assert.equal(j.action,'site.identity.inspect');
  const identity={fields:{blogname:site,blogdescription:'Synthetic',WPLANG:'nl_NL',timezone_string:'UTC'},fingerprint:'a'.repeat(64)};
  assert.equal((await send(site,'result',{job:j.job,lease:j.lease,identity})).status,204);
  const otherSite=[...signedSites.keys()].find(s=>s!==site);
  assert.equal(unpack(await readQueue(read.access_token,{site_id:otherSite,job_id:j.job})).executed,false);
  assert.deepEqual(unpack(await readQueue(read.access_token,{site_id:site,job_id:j.job})),{site_id:site,job_id:j.job,status:'complete',executed:true,result:identity});
  assert.equal(unpack(await readQueue(read.access_token,{site_id:site,job_id:j.job})).executed,false);
 }
 assert.equal((await db.prepare('SELECT count(*) n FROM fixture_native_recovery').first()).n,0);
 pass('same existing app: signed outbound read completion, cross-site result denial, one-use collection; no native write');
 const narrow=await token(app,'sites:read '+DIRECT_MANAGEMENT_SCOPES.file_text+' offline_access');
 assert.equal((await action(narrow.access_token,'alpha-site','elementor_heading','wrong-scope-req01','Blocked')).isError,true);
 assert.equal((await db.prepare('SELECT count(*) n FROM fixture_native_recovery').first()).n,0);
 pass('actual OAuth read-only and another capability scope do not reach native I/O');
 const direct=await token(app,'sites:read '+SCOPE+' offline_access');assert.ok(SCOPES.every(s=>direct.scope.split(' ').includes(s)));
 const tools=(await rpc(direct.access_token,'tools/list')).tools;
 assert.deepEqual(tools.map(t=>t.name).sort(),['wordpress_management_direct',...readTools,...outboundTools].sort());
 assert.equal(new Set(tools.map(t=>t.name)).size,tools.length);
 for(const d of MANAGEMENT_EXECUTION_DOMAINS){
  const preview=tools.find(t=>t.name==='wordpress_management_'+d.key+'_preview'),apply=tools.find(t=>t.name==='wordpress_management_'+d.key+'_apply');
  assert.deepEqual(preview._meta?.securitySchemes,[{type:'oauth2',scopes:['sites:read','sites:management-execution','sites:management-read',d.readScope]}]);
  assert.deepEqual(apply._meta?.securitySchemes,[{type:'oauth2',scopes:['sites:read','sites:management-execution','sites:management-write',d.writeScope]}]);
  assert.equal(preview.annotations.destructiveHint,false);assert.equal(apply.annotations.destructiveHint,true);
 }
 pass('complete enabled SDK catalog: '+tools.length+' unique MCP tools; exact domain scopes and destructive annotations');
 assert.deepEqual(tools.find(t=>t.name==='wordpress_management_direct')._meta?.securitySchemes,SCOPES.map(scope=>({type:'oauth2',scopes:['sites:read',scope]})));
 assert.deepEqual(tools.find(t=>t.name==='wordpress_site_identity_read_queued')._meta?.securitySchemes,[{type:'oauth2',scopes:['sites:read']}]);
 assert.equal(tools.find(t=>t.name==='wordpress_management_direct').annotations.readOnlyHint,false);
 assert.equal(tools.find(t=>t.name==='wordpress_management_direct').annotations.destructiveHint,true);
 // Even a correctly scoped management token and target grant do not override
 // the distinct central write grant. The existing read stays available.
 await db.prepare("UPDATE central_site_grants SET write_granted=0 WHERE site_id='bravo-site'").run();
 assert.equal((await action(direct.access_token,'bravo-site','file_text','no-site-write01','Blocked')).isError,true);
 assert.equal((await db.prepare('SELECT count(*) n FROM fixture_native_recovery').first()).n,0);
 assert.equal((await db.prepare("SELECT count(*) n FROM outbound_current_bindings WHERE site_id='bravo-site'").first()).n,1);
 await db.prepare("UPDATE central_site_grants SET write_granted=1 WHERE site_id='bravo-site'").run(); // Synthetic owner-approved fixture only.
 pass('independent central write grant required; outbound read remains enrolled');
 const timings=[];
 for(const s of ['alpha-site','bravo-site'])for(const c of Object.keys(fixtures)){
  for(const [suffix,value] of [['change',fixtures[c].after],['restore',fixtures[c].before]]){
   const request='runtime-'+s+'-'+c+'-'+suffix;
   const start=performance.now(),res=await action(direct.access_token,s,c,request,value);timings.push(performance.now()-start);
   assert.notEqual(res.isError,true,JSON.stringify(res));
   assert.deepEqual(JSON.parse(res.content[0].text),{state:'verified',capability:c,target:fixtures[c].target,request_id:request,value});
   const op=operation(raw(s,c,request,value),'https://'+s+'.example.org');
   const p=await db.prepare('SELECT value,status FROM fixture_native_objects WHERE id=?').bind(s+':'+c+':'+op.target_key).first();
   assert.deepEqual(p,{value,status:'draft'});
   const row=await db.prepare('SELECT approved_at,verified_at FROM central_management_intents WHERE request_id=?').bind(request).first();
   assert.equal(row.approved_at,null);assert.ok(row.verified_at!==null);
  }
  pass(c+' '+s+' direct change and restore through actual MCP/OAuth/Worker RPC/D1');
 }
 assert.equal((await action(direct.access_token,'alpha-site','file_text','runtime-alpha-site-file_text-change','Replay')).isError,true);
 await db.prepare("UPDATE central_management_direct_grants SET revoked_at=? WHERE site_id='alpha-site' AND capability='file_text'").bind(now).run();
 assert.equal((await action(direct.access_token,'alpha-site','file_text','request-afterrev','Blocked')).isError,true);
 assert.equal((await db.prepare('SELECT count(*) n FROM fixture_native_recovery').first()).n,12);
 r=await local(AUTH+'/oauth/token',form({grant_type:'refresh_token',refresh_token:direct.refresh_token,client_id:app,resource:MCP}));
 assert.equal(r.status,200);const refreshed=await r.json();assert.ok(SCOPES.every(s=>refreshed.scope.split(' ').includes(s)));
 assert.equal((await action(refreshed.access_token,'alpha-site','file_text','request-refreshed','Blocked')).isError,true);
 pass('shared standing grant revocation survives real OAuth refresh and replay never re-dispatches');
 console.log('FIXTURE_MCP_TIMINGS_MS '+JSON.stringify(timings.map(x=>Math.round(x))));
 console.log('DIRECT_MANAGEMENT_RUNTIME_PASS');
}finally{await mf?.dispose();}
