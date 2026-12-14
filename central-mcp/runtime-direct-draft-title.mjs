// Disposable Miniflare runtime: actual OAuth, MCP and private Worker RPC/D1.
// Only the site owner consent and the native WordPress port are synthetic.
// Run after both pinned cf builds. No real network, account or deployment.
import assert from 'node:assert/strict';
import {readFile} from 'node:fs/promises';
import {resolve} from 'node:path';
import {Miniflare,Response,convertV4MiniflareOptions} from 'miniflare';
import {createHash,randomBytes} from 'node:crypto';
import {STAGING} from './staging-config.mjs';
import {DIRECT_DRAFT_TITLE_SCOPE as SCOPE} from './src/direct-draft-title-broker.mjs';

const AUTH=STAGING.issuer,MCP=STAGING.resource,TENANT=STAGING.tenant,SUB='123456789';
const callback='https://client.example/callback',FAKE='fixture-secret-not-real-0123456789',UPSTREAM='fixture-upstream-token-not-real-0123456789';
const root=process.cwd(),nonce=()=>randomBytes(32).toString('base64url'),digest=x=>createHash('sha256').update(x).digest('base64url');
const common={modules:true,compatibilityDate:'2026-11-22',compatibilityFlags:['nodejs_compat','global_fetch_strictly_public']};
const deny=async req=>{throw Error('Unexpected outbound '+new URL(req.url).origin);};
const pass=x=>console.log('PASS '+x);
let challenge,upstreamCalls=0,mf;
const fixtureCode=`import {WorkerEntrypoint} from 'cloudflare:workers';
import {createDirectDraftTitleBroker} from './src/direct-draft-title-broker.mjs';
export default class Broker extends WorkerEntrypoint{
 fetch(){return new Response(null,{status:404});}
 async directDraftTitle(input){
  const db=this.env.REGISTRY;
  const titleKey=await crypto.subtle.importKey('raw',new Uint8Array(32).fill(7),{name:'HMAC',hash:'SHA-256'},false,['sign']);
  const keyOf=i=>i.site_id+'-'+i.post_id;
  const get=i=>db.prepare('SELECT title,status,content FROM fixture_native_posts WHERE id=?').bind(keyOf(i)).first();
  const hash=async p=>Array.from(new Uint8Array(await crypto.subtle.digest('SHA-256',new TextEncoder().encode(JSON.stringify([p.title,p.status,p.content])))),b=>b.toString(16).padStart(2,'0')).join('');
  const make=(i,p,extra={})=>({...i,type:'post',status:p.status,...extra});
  const broker=createDirectDraftTitleBroker({registry:db,titleKey,resolveSite:async id=>{
   const echo=async extra=>make(id,await get(id),extra);
   return {
    async prepareDraftTitle(i,signal){
     signal.throwIfAborted();const p=await get(id);if(!p||p.status!=='draft')throw Error('draft required');
     const snapshot=await hash(p),recovery_id='backup-'+i.request_id;
     const r=await db.prepare('INSERT INTO fixture_native_recovery(id,object_id,title,status,content,snapshot) VALUES (?,?,?,?,?,?)')
      .bind(recovery_id,keyOf(id),p.title,p.status,p.content,snapshot).run();
     if(r.meta.changes!==1)throw Error('backup failed');
     return echo({snapshot,recovery_id});
    },
    async applyDraftTitle(i,signal){
     signal.throwIfAborted();const p=await get(id);
     const b=await db.prepare('SELECT * FROM fixture_native_recovery WHERE id=? AND object_id=?').bind(i.recovery_id,keyOf(id)).first();
     if(!p||!b||p.status!=='draft'||await hash(p)!==i.snapshot||await hash(b)!==i.snapshot)throw Error('stale');
     const result=await db.prepare("UPDATE fixture_native_posts SET title=? WHERE id=? AND status='draft' AND title=? AND content=?")
      .bind(i.title,keyOf(id),p.title,p.content).run();
     if(result.meta.changes!==1)throw Error('write rejected');
     return echo({});
    },
    async readDraftTitle(i,signal){signal.throwIfAborted();const p=await get(id);return echo({title:p.title});}
   };
  }});
  return broker.directDraftTitle(input);
 }
}`;
const makeOptions=async(client)=>{
 const direct=!!client;
 return convertV4MiniflareOptions({host:'127.0.0.1',port:0,workers:[
  {...common,name:'driver',script:`export default {async fetch(req,env){const u=${JSON.stringify(MCP)};const h=new Headers(req.headers);h.set('host',new URL(u).host);return env.RESOURCE.fetch(new Request(u,{method:req.method,headers:h,body:req.body}));}}`,
    routes:['fixture-driver.example/*'],serviceBindings:{RESOURCE:'resource'},outboundService:deny},
  {...common,name:'resource',scriptPath:'.cloudflare/output/v1/workers/default/bundle/worker.js',routes:[new URL(MCP).hostname+'/*'],
    bindings:{AUTH_SERVER_URL:AUTH,MCP_SERVER_URL:MCP,DEPLOYMENT_MODE:'staging',...(direct?{SITE_DIRECT_DRAFT_TITLE_ENABLED:'1'}:{})},
    serviceBindings:{AUTH_SERVER:'auth',...(direct?{SITE_DIRECT_DRAFT_TITLE_BROKER:'broker'}:{})},d1Databases:{REGISTRY:'fixture-db'},outboundService:deny},
  {...common,name:'auth',scriptPath:'auth/.cloudflare/output/v1/workers/default/bundle/worker.js',routes:[new URL(AUTH).hostname+'/*'],
    bindings:{ISSUER:AUTH,MCP_SERVER_URL:MCP,DEPLOYMENT_MODE:'staging',TENANT_ID:TENANT,GITHUB_ALLOWED_USER_ID:SUB,GITHUB_CLIENT_ID:'FixtureOAuthClient01',
      ...(direct?{SITE_DIRECT_DRAFT_TITLE_ENABLED:'1',SITE_DIRECT_DRAFT_TITLE_CLIENT_ID:client}:{})},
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
    {type:'ESModule',path:resolve(root,'src/direct-draft-title-broker.mjs'),contents:await readFile('src/direct-draft-title-broker.mjs','utf8')},
    {type:'ESModule',path:resolve(root,'src/site-policy.mjs'),contents:await readFile('src/site-policy.mjs','utf8')},
    {type:'ESModule',path:resolve(root,'src/draft-title-lock.mjs'),contents:await readFile('src/draft-title-lock.mjs','utf8')},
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
 const html=await r.text();if(scope.includes(SCOPE))assert.match(html,/separate, revocable website-owner grant/);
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
const action=(t,site,req,title)=>rpc(t,'tools/call',{name:'wordpress_draft_title_direct',arguments:{site_id:site,post_id:23,request_id:req,title}});
try{
 await setup();
 const app=await register('Fixture existing app'),other=await register('Fixture other app');
 let r=await local(AUTH+'/.well-known/oauth-authorization-server');assert.ok(!(await r.json()).scopes_supported.includes(SCOPE));
 const kv=await mf.getKVNamespace('OAUTH_KV','auth'),registrations=[];
 for(const client of [app,other]){
  const k='client:'+client,raw=await kv.get(k);assert.ok(raw);assert.equal(JSON.parse(raw).clientId,client);registrations.push([k,raw]);
 }
 const old=await token(app,'sites:read offline_access');
 assert.deepEqual((await rpc(old.access_token,'tools/list')).tools.map(t=>t.name).sort(),['wordpress_site_read_plan','wordpress_sites_list']);
 const denied=await browser(authURL(app,'sites:read '+SCOPE,nonce(),nonce()));assert.notEqual(denied.status,200);
 pass('default catalog stays read-only and direct scope is unavailable');
 await mf.dispose();mf=null;
 await setup(app);
 const next=await mf.getKVNamespace('OAUTH_KV','auth');for(const [k,raw] of registrations)await next.put(k,raw);
 const db=await mf.getD1Database('REGISTRY','resource');
 for(const filename of ['schema.sql','schema-direct-draft-title.sql']){
  const sql=await readFile(filename,'utf8');await db.batch(sql.replace(/^--.*$/gm,'').split(';').map(s=>s.trim()).filter(Boolean).map(s=>db.prepare(s)));
 }
 await db.batch([
  db.prepare('CREATE TABLE fixture_native_posts(id TEXT PRIMARY KEY,title TEXT,status TEXT,content TEXT)'),
  db.prepare('CREATE TABLE fixture_native_recovery(id TEXT PRIMARY KEY,object_id TEXT,title TEXT,status TEXT,content TEXT,snapshot TEXT)'),
  db.prepare("INSERT INTO central_identity_links(provider,provider_subject,tenant_id,subject,status,approved_at) VALUES ('github',?,?,?,'active',CURRENT_TIMESTAMP)").bind(SUB,TENANT,SUB),
 ]);
 const now=Math.floor(Date.now()/1000);
 for(const s of ['alpha-site','bravo-site']){
  const origin='https://'+s+'.example.org';
  await db.batch([
   db.prepare("INSERT INTO central_sites(id,tenant_id,canonical_origin,status,origin_verified) VALUES (?,?,?,'active',1)").bind(s,TENANT,origin),
   db.prepare('INSERT INTO central_site_grants(site_id,tenant_id,subject,read_granted,write_granted) VALUES (?,?,?,1,1)').bind(s,TENANT,SUB),
   db.prepare('INSERT INTO central_direct_draft_title_grants(grant_id,tenant_id,subject,site_id,origin,post_id,approved_at,expires_at) VALUES (?,?,?,?,?,23,?,?)').bind('grant-'+s,TENANT,SUB,s,origin,now-1,now+3600),
   db.prepare("INSERT INTO fixture_native_posts(id,title,status,content) VALUES (?,?,'draft','unchanged')").bind(s+'-23','Original '+s),
  ]);
 }
 r=await local(AUTH+'/.well-known/oauth-authorization-server');assert.ok((await r.json()).scopes_supported.includes(SCOPE));
 const before=upstreamCalls;
 r=await browser(authURL(other,'sites:read '+SCOPE,nonce(),nonce()));assert.notEqual(r.status,200);assert.equal(upstreamCalls,before);
 pass('direct scope cannot be requested by a different registered client');
 const read=await token(app,'sites:read offline_access');
 assert.equal((await action(read.access_token,'alpha-site','read-only-req01','Blocked')).isError,true);
 assert.equal((await db.prepare('SELECT count(*) n FROM fixture_native_recovery').first()).n,0);
 pass('actual MCP direct tool denies old read-only OAuth scope before native I/O');
 const direct=await token(app,'sites:read '+SCOPE+' offline_access');
 assert.ok(direct.scope.split(' ').includes(SCOPE));
 const tools=(await rpc(direct.access_token,'tools/list')).tools;
 assert.deepEqual(tools.map(t=>t.name).sort(),['wordpress_draft_title_direct','wordpress_site_read_plan','wordpress_sites_list']);
 assert.equal(tools.find(t=>t.name==='wordpress_draft_title_direct').annotations.readOnlyHint,false);
 assert.equal(tools.find(t=>t.name==='wordpress_draft_title_direct').annotations.destructiveHint,true);
 assert.deepEqual(tools.find(t=>t.name==='wordpress_draft_title_direct')._meta?.securitySchemes,[{type:'oauth2',scopes:['sites:read',SCOPE]}]);
 const timings=[];
 for(const s of ['alpha-site','bravo-site']){
  for(const [request,title] of [['direct-'+s,'Edited '+s],['restore-'+s,'Original '+s]]){
   const start=performance.now(),result=await action(direct.access_token,s,request,title);timings.push(performance.now()-start);
   assert.notEqual(result.isError,true,JSON.stringify(result));assert.deepEqual(JSON.parse(result.content[0].text),{state:'verified',post_id:23,request_id:request});
   const p=await db.prepare('SELECT title,status,content FROM fixture_native_posts WHERE id=?').bind(s+'-23').first();
   assert.deepEqual(p,{title,status:'draft',content:'unchanged'});
   assert.equal((await db.prepare('SELECT state FROM central_direct_draft_title_requests WHERE request_id=?').bind(request).first()).state,'verified');
  }
 }
 pass('one actual OAuth grant and MCP request per edit or restore across two synthetic native sites');
 assert.equal((await action(direct.access_token,'alpha-site','direct-alpha-site','Replay')).isError,true);
 await db.prepare("UPDATE central_direct_draft_title_grants SET revoked_at=? WHERE grant_id='grant-alpha-site'").bind(now).run();
 assert.equal((await action(direct.access_token,'alpha-site','request-afterrev','Blocked')).isError,true);
 assert.equal((await db.prepare('SELECT count(*) n FROM fixture_native_recovery').first()).n,4);
 r=await local(AUTH+'/oauth/token',form({grant_type:'refresh_token',refresh_token:direct.refresh_token,client_id:app,resource:MCP}));
 if(r.status!==200)throw Error('refresh '+r.status+' '+JSON.stringify(await r.json()));
 const refreshed=await r.json();assert.ok(refreshed.scope.split(' ').includes(SCOPE));
 assert.equal((await action(refreshed.access_token,'alpha-site','request-refreshed','Blocked')).isError,true);
 pass('one-use request claims and standing grant revocation survive actual OAuth refresh');
 console.log('FIXTURE_MCP_TIMINGS_MS '+JSON.stringify(timings.map(x=>Math.round(x))));
 console.log('DIRECT_RUNTIME_PASS');
}finally{await mf?.dispose();}
