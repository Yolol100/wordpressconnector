import test from 'node:test';
import assert from 'node:assert/strict';
import { DatabaseSync } from 'node:sqlite';
import { readFileSync } from 'node:fs';
import { createServer as createHttpServer } from 'node:http';
import { once } from 'node:events';
import { createPortableResource } from '../src/portable-resource.mjs';
import { createSqliteReadRegistry } from '../src/sqlite-read-registry.mjs';
import { createSiteReadBroker, READ_INGRESS } from '../src/site-read-broker.mjs';

const ORIGIN = 'https://hub.example.com';
const ISSUER = 'https://auth.example.com';
const RESOURCE = ORIGIN + '/mcp';
const META = ORIGIN + '/.well-known/oauth-protected-resource/mcp';
const TENANT = 'tenant-one';
const SUBJECT = '123456789';
const OTHER = '987654321';
const TOKEN = 'synthetic-fixture-token-one-123456789';
const TOKEN2 = 'synthetic-fixture-token-two-987654321';
const NOW = 1800000000;
const schema = readFileSync(new URL('../schema.sql', import.meta.url), 'utf8');

function fixture({withBroker = false} = {}) {
  const db = new DatabaseSync(':memory:');
  db.exec(schema);
  const addIdentity = db.prepare("INSERT INTO central_identity_links(provider,provider_subject,tenant_id,subject,status,approved_at) VALUES ('github',?,?,?,'active','fixture')");
  const addSite = db.prepare("INSERT INTO central_sites(id,tenant_id,canonical_origin,label,status,origin_verified) VALUES (?,?,?,?,'active',1)");
  const grant = db.prepare("INSERT INTO central_site_grants(site_id,tenant_id,subject,read_granted) VALUES (?,?,?,1)");
  addIdentity.run(SUBJECT,TENANT,SUBJECT);
  addIdentity.run(OTHER,TENANT,OTHER);
  addIdentity.run(SUBJECT,'tenant-two',SUBJECT);
  for (const [id,tenant,origin,label,subject] of [
    ['alpha-site',TENANT,'https://alpha.example.com','Alpha',SUBJECT],
    ['bravo-site',TENANT,'https://bravo.example.com','Bravo',SUBJECT],
    ['other-user',TENANT,'https://other.example.com','Other user',OTHER],
    ['foreign-site','tenant-two','https://foreign.example.com','Foreign tenant',SUBJECT],
  ]) {
    addSite.run(id,tenant,origin,label);
    grant.run(id,tenant,subject);
  }
  const registry = createSqliteReadRegistry(db);
  let validatorCalls = 0;
  const dispatched = [];
  const native = [];
  let transformClaims = claims => claims;
  let revokeOnNative = false;
  const configs = {
    origin:ORIGIN,issuer:ISSUER,tenantId:TENANT,registry,now:()=>NOW,
    validateToken:async ({token,resource,issuer,signal})=>{
      ++validatorCalls;
      assert.equal(resource,RESOURCE);assert.equal(issuer,ISSUER);
      signal.throwIfAborted();
      if (![TOKEN,TOKEN2].includes(token)) return null;
      return transformClaims({active:true,iss:ISSUER,aud:RESOURCE,tenant_id:TENANT,provider:'github',
        sub:token===TOKEN?SUBJECT:OTHER,exp:NOW+900,scopes:['sites:read'],client_id:'fixture-client'});
    },
  };
  if (withBroker) {
    configs.broker = {async fetch(request) {
      assert.equal(request.url,READ_INGRESS);
      assert.equal(request.headers.has('authorization'),false);
      assert.equal(request.headers.has('cookie'),false);
      const p = await request.clone().json();
      dispatched.push(p.site_id);
      // Synthetic independently approved upstream transport. Neither an
      // arbitrary URL nor an incoming central bearer is ever forwarded.
      const transport = {async fetch(req) {
        const rpc=await req.json(),args=rpc.params.arguments;
        native.push([p.site_id,args.action]);
        assert.equal(req.url,p.origin+'/wp-json/webactueel-wordpress-connector/v1/mcp');
        assert.equal(req.headers.has('authorization'),false);
        assert.equal(args.dry_run,true);assert.equal(args.confirm,false);assert.deepEqual(args.payload,{});
        const builders=Object.fromEntries(['gutenberg','elementor','elementor_pro','woocommerce','acf','yoast','wordpress_abilities'].map(k=>[k,true]));
        const data=args.action==='connector.discover'
          ? {wordpress:{environment_type:'staging',site_url:p.origin},builders,plugins:{secret:'redact'}}
          : {fields:{WPLANG:'nl_NL',blogname:p.site_id,blogdescription:'Synthetic',timezone_string:'UTC'},fingerprint:'a'.repeat(64)};
        if (revokeOnNative) db.prepare("UPDATE central_site_grants SET revoked_at='fixture' WHERE site_id=?").run(p.site_id);
        return Response.json({jsonrpc:'2.0',id:rpc.id,result:{isError:false,structuredContent:{result:{version:1,ok:true,action:args.action,request_id:args.request_id,dry_run:true,data}}}});
      }};
      return createSiteReadBroker({db:registry,approval:{tenant_id:p.tenant_id,subject:p.subject,site_id:p.site_id,
        origin:p.origin,expires_at:NOW*1000+60000},transport,now:()=>NOW*1000}).fetch(request);
    }};
  }
  const hub=createPortableResource(configs);
  return {db,registry,hub,dispatched,native,configs,calls:()=>validatorCalls,
    claims:fn=>{transformClaims=fn;}, revokeDuringRead:()=>{revokeOnNative=true;}};
}
let counter=0;
function rpcRequest(method,params={},opts={}) {
  const id=++counter;
  const meta={'io.modelcontextprotocol/protocolVersion':'2026-07-28','io.modelcontextprotocol/clientInfo':{name:'fixture',version:'1.0'},'io.modelcontextprotocol/clientCapabilities':{}};
  const headers={'content-type':'application/json',accept:'application/json, text/event-stream',
    'mcp-protocol-version':'2026-07-28','mcp-method':method,...(params.name?{'mcp-name':params.name}:{}),
    ...(opts.token===null?{}:{authorization:'Bearer '+(opts.token??TOKEN)}),...opts.headers};
  return new Request(opts.url??RESOURCE,{method:'POST',headers,body:JSON.stringify({jsonrpc:'2.0',id,method,params:{...params,_meta:meta}})});
}
async function rpc(hub,method,params={},opts={}) {
  const response=await hub.fetch(rpcRequest(method,params,opts));
  const data=await response.json();
  return {response,data};
}
function result(r) {assert.equal(r.response.status,200,JSON.stringify(r.data));assert.ok(r.data.result,JSON.stringify(r.data));return r.data.result;}
function payload(r) {const data=result(r);assert.notEqual(data.isError,true,JSON.stringify(data));return JSON.parse(data.content[0].text);}
function call(hub,name,args={},opts={}) {return rpc(hub,'tools/call',{name,arguments:args},opts);}
function denied(r) {assert.equal(result(r).isError,true);}
const list=(hub,opts={})=>call(hub,'wordpress_sites_list',{},opts);
const read=(hub,id,action='site.identity.inspect',opts={})=>call(hub,'wordpress_site_read_execute',{site_id:id,action},opts);
const plan=(hub,id)=>call(hub,'wordpress_site_read_plan',{site_id:id,action:'site.identity.inspect'});

test('portable metadata, required authentication and exact transport address',async t=>{
  const f=fixture();t.after(()=>f.db.close());
  let r=await f.hub.fetch(new Request(META));
  assert.equal(r.status,200);
  assert.deepEqual(await r.json(),{resource:RESOURCE,authorization_servers:[ISSUER],scopes_supported:['sites:read'],bearer_methods_supported:['header']});
  assert.equal(r.headers.get('cache-control'),'no-store');
  r=(await rpc(f.hub,'server/discover',{}, {token:null})).response;
  assert.equal(r.status,401);assert.match(r.headers.get('www-authenticate'),/resource_metadata=/);
  assert.equal(f.calls(),0);
  for (const opts of [{url:RESOURCE+'?token=x'},{url:'https://other.example.com/mcp'},
    {headers:{host:'other.example.com'}},{headers:{origin:'https://other.example.com'}},
    {headers:{cookie:'x=y'}},{headers:{origin:'null'}}]) {
    assert.equal((await rpc(f.hub,'server/discover',{},opts)).response.status,400);
  }
  assert.equal(f.calls(),0);
  assert.equal((await f.hub.fetch(new Request(ORIGIN+'/internal/v1/read'))).status,404);
  assert.equal((await f.hub.fetch(new Request(RESOURCE))).status,405);
  assert.equal((await rpc(f.hub,'server/discover',{}, {headers:{'content-type':'text/plain'}})).response.status,415);
  assert.equal(f.calls(),0);
  assert.throws(()=>createPortableResource({...f.configs,validateToken:undefined}));
  assert.throws(()=>createPortableResource({...f.configs,origin:'http://hub.example.com'}));
  assert.throws(()=>f.registry.prepare('DELETE FROM central_sites'));
});

test('one real SDK endpoint: two authorized sites, explicit selection and tenant/user isolation',async t=>{
  const f=fixture();t.after(()=>f.db.close());
  const discovered=result(await rpc(f.hub,'server/discover'));
  assert.ok(discovered.supportedVersions.includes('2026-07-28'));
  const tools=result(await rpc(f.hub,'tools/list')).tools;
  assert.deepEqual(tools.map(x=>x.name).sort(),['wordpress_site_read_plan','wordpress_sites_list']);
  assert.ok(tools.every(x=>x.annotations.readOnlyHint===true && x.annotations.destructiveHint===false));
  const siteList=tools.find(x=>x.name==='wordpress_sites_list');
  assert.match(siteList.description,/access: read describes only site-identity read enrollment/);
  assert.match(siteList.description,/does not indicate whether separate central management or write grants are active/);
  assert.deepEqual(payload(await list(f.hub)).sites.map(x=>x.site_id),['alpha-site','bravo-site']);
  assert.deepEqual(payload(await list(f.hub,{token:TOKEN2})).sites.map(x=>x.site_id),['other-user']);
  for(const id of ['alpha-site','bravo-site']){
    const p=payload(await plan(f.hub,id));
    assert.deepEqual(p,{executed:false,plan:{site_id:id,action:'site.identity.inspect',payload:{},dry_run:true,confirm:false}});
  }
  for(const id of ['other-user','foreign-site','missing-site'])denied(await plan(f.hub,id));
  f.db.prepare("UPDATE central_site_grants SET revoked_at='fixture' WHERE site_id='alpha-site'").run();
  denied(await plan(f.hub,'alpha-site'));
  assert.deepEqual(payload(await list(f.hub)).sites.map(x=>x.site_id),['bravo-site']);
  f.db.prepare("UPDATE central_identity_links SET revoked_at='fixture' WHERE subject=? AND tenant_id=?").run(SUBJECT,TENANT);
  assert.deepEqual(payload(await list(f.hub)).sites,[]);
  denied(await plan(f.hub,'bravo-site'));
});

test('audience, issuer, active consent identity, expiry and scope are independently enforced',async t=>{
  const f=fixture();t.after(()=>f.db.close());
  for (const patch of [{active:false},{iss:'https://wrong.example.com'},{aud:'https://alpha.example.com/mcp'},
    {aud:[RESOURCE]},{tenant_id:'tenant-two'},{provider:'unknown'},{sub:'invalid-subject'},
    {exp:NOW},{exp:'1800000900'},{scopes:['sites:write']},{scopes:'sites:read'},{client_id:''}]) {
    f.claims(c=>({...c,...patch}));
    assert.equal((await rpc(f.hub,'server/discover')).response.status,401,JSON.stringify(patch));
  }
  f.claims(()=>{throw new Error('fixture secret error');});
  const failure=await list(f.hub);
  assert.equal(failure.response.status,401);
  assert.deepEqual(failure.data,{error:'invalid_token'});
  f.claims(c=>c);
  assert.equal((await list(f.hub,{token:'synthetic-not-authorized-token-0000'})).response.status,401);
});

test('private broker executes two distinct sites; no central bearer or unapproved write can reach native transport',async t=>{
  const f=fixture({withBroker:true});t.after(()=>f.db.close());
  const names=result(await rpc(f.hub,'tools/list')).tools.map(x=>x.name);
  assert.ok(names.includes('wordpress_site_read_execute'));
  for(const id of ['alpha-site','bravo-site']){
    const r=payload(await read(f.hub,id));
    assert.equal(r.site_id,id);assert.equal(r.executed,true);assert.equal(r.result.fields.blogname,id);
  }
  const b=payload(await read(f.hub,'bravo-site','connector.discover'));
  assert.deepEqual(Object.keys(b.result).sort(),['builders','environment']);
  assert.equal(b.result.environment,'staging');
  assert.equal(b.result.builders.woocommerce,true);
  assert.deepEqual(f.dispatched,['alpha-site','bravo-site','bravo-site']);
  assert.equal(f.native.length,5);
  denied(await read(f.hub,'foreign-site'));denied(await read(f.hub,'other-user'));
  assert.equal(f.dispatched.length,3);
  const invalid=await read(f.hub,'alpha-site','post.update');
  assert.ok(invalid.data.error||invalid.data.result?.isError);
  assert.equal(f.dispatched.length,3);
  f.revokeDuringRead();
  denied(await read(f.hub,'alpha-site'));
  assert.equal(f.native.length,6); // discovery only; revoked before identity read
  denied(await read(f.hub,'alpha-site'));
  assert.equal(f.dispatched.length,4);
});

test('bounded request and unavailable or cancelled verifier fail closed',async t=>{
  const f=fixture();t.after(()=>f.db.close());
  const big=rpcRequest('tools/call',{name:'wordpress_sites_list',arguments:{extra:'a'.repeat(17000)}});
  assert.equal((await f.hub.fetch(big)).status,413);
  const ctl=new AbortController();
  const hub=createPortableResource({...f.configs,validateToken:({signal})=>new Promise((resolve,reject)=>signal.addEventListener('abort',()=>reject(new Error('aborted')),{once:true}))});
  const req=new Request(rpcRequest('server/discover'),{signal:ctl.signal});
  const pending=hub.fetch(req);ctl.abort();
  assert.equal((await pending).status,401);
  const stalled=createPortableResource({...f.configs,validateToken:()=>new Promise(()=>{})});
  const started=Date.now();
  assert.equal((await stalled.fetch(rpcRequest('server/discover'))).status,401);
  assert.ok(Date.now()-started<4200);
});

test('actual loopback HTTP transport over native Node and SQLite; no Worker runtime',async t=>{
  const f=fixture();t.after(()=>f.db.close());
  // Test-only bridge: canonical HTTPS resource is simulated. The actual
  // listener is loopback-only and never used as a deployment TLS proxy.
  const server=createHttpServer(async (req,res)=>{
    try {
      const chunks=[];for await(const chunk of req)chunks.push(chunk);
      const headers=new Headers(req.headers);headers.set('host',new URL(ORIGIN).host);
      const response=await f.hub.fetch(new Request(ORIGIN+req.url,{method:req.method,headers,body:Buffer.concat(chunks)}));
      res.writeHead(response.status,Object.fromEntries(response.headers));res.end(Buffer.from(await response.arrayBuffer()));
    } catch {res.writeHead(500);res.end();}
  });
  server.listen(0,'127.0.0.1');await once(server,'listening');
  t.after(()=>new Promise(resolve=>server.close(resolve)));
  const req=rpcRequest('tools/call',{name:'wordpress_sites_list',arguments:{}});
  const response=await fetch('http://127.0.0.1:'+server.address().port+'/mcp',{method:'POST',headers:req.headers,body:await req.text()});
  assert.equal(response.status,200);
  const json=await response.json();
  assert.deepEqual(JSON.parse(json.result.content[0].text).sites.map(x=>x.site_id),['alpha-site','bravo-site']);
});

test('token expiry during delegated read suppresses its result',async t=>{
  const f=fixture({withBroker:true});t.after(()=>f.db.close());
  let clock=NOW;
  const broker={async fetch(req) {
    const response=await f.configs.broker.fetch(req);
    clock=NOW+900;
    return response;
  }};
  const hub=createPortableResource({...f.configs,broker,now:()=>clock});
  const r=await read(hub,'alpha-site');
  assert.equal(r.response.status,401);
  assert.deepEqual(r.data,{error:'invalid_token'});
  assert.equal(f.native.length,2);
});
