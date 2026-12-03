import test from 'node:test';
import assert from 'node:assert/strict';
import {EventEmitter} from 'node:events';
import {createSiteReadBroker,boundedJson} from '../src/site-read-broker.mjs';
import {createPinnedSiteTransport,isPublicIPv4,createSiteOwnerVerifier} from '../src/pinned-site-transport.mjs';
import {executeDelegatedRead} from '../src/read-delegation.mjs';
const origin='https://fixture.example.com';
const target=origin+'/wp-json/webactueel-wordpress-connector/v1/mcp';
const actor={verified:true,tenantId:'test-tenant',subject:'test-user',scopes:['sites:read']};
const time=1800000000000;
const approval={tenant_id:actor.tenantId,subject:actor.subject,site_id:'fixture-site',origin,expires_at:time+60000};
const row={id:approval.site_id,tenant_id:actor.tenantId,canonical_origin:origin,label:'Fixture',status:'active',origin_verified:1,revoked_at:null,subject:actor.subject,read_granted:1,grant_revoked_at:null};
const builders=Object.fromEntries(['gutenberg','elementor','elementor_pro','woocommerce','acf','yoast','wordpress_abilities'].map(k=>[k,true]));
const fields={WPLANG:'nl_NL',blogdescription:'Fixture',blogname:'Staging',timezone_string:'Europe/Amsterdam'};
const identity={fields,fingerprint:'a'.repeat(64)};
const discovery={wordpress:{environment_type:'staging',site_url:origin},builders,plugins:{secret:'must-not-return'},actions:['do-not-expose']};
const credential={audience:target,scope:'wpconnector:read',expires_at:time+60000,token:'synthetic-test-token-not-a-real-secret'};
const makeRegistry=()=>{const rows=[row];return {rows,prepare(sql){assert.match(sql,/central_identity_links/);return {bind(tenant,subject){assert.equal(tenant,actor.tenantId);assert.equal(subject,actor.subject);return {async all(){return {results:rows.slice()};}};}};}};};
const inbound=(action='site.identity.inspect',overrides={},headers={})=>new Request('https://site-read-broker.internal/v1/read',{method:'POST',headers:{'content-type':'application/json',...headers},body:JSON.stringify({tenant_id:approval.tenant_id,subject:approval.subject,site_id:approval.site_id,origin,action,payload:{},dry_run:true,confirm:false,...overrides})});
function nativeMock({change=x=>x,status=200,after=()=>{}}={}){
  const calls=[];
  const request=(url,options,callback)=>{
    assert.equal(url.href,target); assert.equal(options.servername,'fixture.example.com');assert.equal(options.rejectUnauthorized,true);assert.equal(options.agent,false);
    assert.equal(options.headers.authorization,'Bearer '+credential.token);assert.equal(options.headers.cookie,undefined);
    assert.equal(options.headers['content-type'],'application/json');assert.equal(options.headers.accept,'application/json');
    assert.equal(options.headers['mcp-protocol-version'],'2026-07-28');assert.equal(options.headers['mcp-method'],'tools/call');assert.equal(options.headers['mcp-name'],'wordpress_connector_execute');
    options.lookup(url.hostname,{},(e,ip,family)=>{assert.ifError(e);assert.equal(ip,'93.184.216.34');assert.equal(family,4);});
    const req=new EventEmitter();req.destroy=()=>{};req.end=body=>{
      const rpc=JSON.parse(body);const args=rpc.params.arguments;calls.push(args.action);
      assert.equal(args.dry_run,true);assert.equal(args.confirm,false);assert.deepEqual(args.payload,{});assert.equal(args.request_id,rpc.id);
      const value={jsonrpc:'2.0',id:rpc.id,result:{isError:false,structuredContent:{result:{version:1,ok:true,action:args.action,request_id:rpc.id,dry_run:true,data:args.action==='connector.discover'?discovery:identity}}}};
      const res=new EventEmitter();res.statusCode=status;res.headers={'content-type':'application/json'};res.destroy=()=>{};
      queueMicrotask(()=>{callback(res);after(args.action);res.emit('data',Buffer.from(JSON.stringify(change(structuredClone(value)))));res.emit('end');});
    };return req;
  };return {request,calls};
}
const setup=({db=makeRegistry(),approved=approval,mock=nativeMock(),getCredential=async()=>credential,resolve4=async()=>['93.184.216.34'],now=()=>time}={})=>({db,mock,broker:createSiteReadBroker({db,approval:approved,now,transport:createPinnedSiteTransport({origin,getCredential,resolve4,request:mock.request,now})})});
test('gateway to broker to native MCP: only redacted discovery capabilities returned',async()=>{
  const {db,broker,mock}=setup();const result=await executeDelegatedRead(db,broker,actor,row.id,'connector.discover');
  assert.deepEqual(result,{site_id:row.id,action:'connector.discover',executed:true,result:{environment:'staging',builders}});assert.deepEqual(mock.calls,['connector.discover']);
});
test('identity verifies staging first and returns only four fields and fingerprint',async()=>{
  const {db,broker,mock}=setup();assert.deepEqual((await executeDelegatedRead(db,broker,actor,row.id,'site.identity.inspect')).result,identity);assert.deepEqual(mock.calls,['connector.discover','site.identity.inspect']);
});
test('rejects unapproved caller identity, URL, payload, mutation, or forwarded bearer',async()=>{
  const {broker,mock}=setup();for(const req of [inbound('post.update'),inbound('site.identity.inspect',{confirm:true}),inbound('site.identity.inspect',{dry_run:false}),inbound('site.identity.inspect',{origin:'https://evil.example.com'}),inbound('site.identity.inspect',{subject:'other-user'}),inbound('site.identity.inspect',{payload:{url:'https://evil.example.com'}}),inbound('site.identity.inspect',{}, {authorization:'Bearer should-not-forward'}),new Request('https://public.example.com/v1/read',{method:'POST'})])assert.equal((await broker.fetch(req)).status,403);assert.deepEqual(mock.calls,[]);
});
test('expired approval and revoked grant block before transport',async()=>{
  const expired=setup({approved:{...approval,expires_at:time}});assert.equal((await expired.broker.fetch(inbound())).status,403);assert.deepEqual(expired.mock.calls,[]);
  const revoked=setup();revoked.db.rows.length=0;assert.equal((await revoked.broker.fetch(inbound())).status,403);assert.deepEqual(revoked.mock.calls,[]);
});
test('rejects production, wrong site, mismatched request, native failure and redirect',async()=>{
  const changes=[x=>{x.result.structuredContent.result.data.wordpress.environment_type='production';return x;},x=>{x.result.structuredContent.result.data.wordpress.site_url='https://wrong.example.com';return x;},x=>{x.id='wrong';return x;},x=>{x.result.structuredContent.result.request_id='wrong';return x;},x=>{x.result.isError=true;return x;},x=>{x.result.structuredContent.result.dry_run=false;return x;}];
  for(const change of changes){const {broker,mock}=setup({mock:nativeMock({change})});assert.equal((await broker.fetch(inbound())).status,403);assert.deepEqual(mock.calls,['connector.discover']);}
  for(const status of [302,401,403,503]){const {broker}=setup({mock:nativeMock({status})});assert.equal((await broker.fetch(inbound())).status,403);}
});
test('revocation during discovery stops second native call',async()=>{const db=makeRegistry();const {broker,mock}=setup({db,mock:nativeMock({after:()=>db.rows.length=0})});assert.equal((await broker.fetch(inbound())).status,403);assert.deepEqual(mock.calls,['connector.discover']);});
test('private, loopback, reserved, IPv6 and mixed DNS are denied before credential lookup',async()=>{
  for(const ip of ['0.0.0.0','10.0.0.1','127.0.0.1','169.254.169.254','172.16.0.1','192.168.1.1','100.64.0.1','192.0.0.1','198.18.0.1','192.0.2.1','198.51.100.1','203.0.113.1','224.0.0.1','::1','::ffff:127.0.0.1'])assert.equal(isPublicIPv4(ip),false,ip);
  for(const ips of [[],['127.0.0.1'],['93.184.216.34','10.0.0.1']]){const {broker,mock}=setup({resolve4:async()=>ips,getCredential:async()=>assert.fail('credential lookup before valid DNS')});assert.equal((await broker.fetch(inbound())).status,403);assert.deepEqual(mock.calls,[]);}
});
test('wrong audience, excess scope, expired token and missing credential fail before HTTPS',async()=>{
  for(const cred of [null,{...credential,audience:'https://wrong.example.com'},{...credential,scope:'wpconnector:read wpconnector:update'},{...credential,expires_at:time},{...credential,expires_at:time+7200000}]){const {broker,mock}=setup({getCredential:async()=>cred});assert.equal((await broker.fetch(inbound())).status,403);assert.deepEqual(mock.calls,[]);}
});
test('oversized native reply is blocked without returning payload',async()=>{const {broker}=setup({mock:nativeMock({change:x=>{x.extra='x'.repeat(70000);return x;}})});const r=await broker.fetch(inbound());assert.equal(r.status,403);assert.deepEqual(await r.json(),{ok:false,error:'Site read unavailable'});});
test('stalled DNS hits the hard transport deadline without fetching a credential',async()=>{
  let release;let called=0;const {broker,mock}=setup({resolve4:()=>new Promise(r=>{release=r;}),getCredential:async()=>{called++;return credential;}});
  const result=await broker.fetch(inbound());assert.equal(result.status,403);release(['93.184.216.34']);await new Promise(r=>setImmediate(r));assert.equal(called,0);assert.deepEqual(mock.calls,[]);
});
test('rejects oversized or malformed broker requests and mismatched site IDs',async()=>{
  const {broker,mock}=setup();for(const req of [inbound('site.identity.inspect',{site_id:'wrong-site'}),inbound('site.identity.inspect',{untrusted:'x'.repeat(3000)}),new Request('https://site-read-broker.internal/v1/read',{method:'POST',headers:{'content-type':'application/json'},body:'invalid'}),new Request('https://site-read-broker.internal/v1/read',{method:'POST',headers:{'content-type':'text/plain'},body:'{}'})])assert.equal((await broker.fetch(req)).status,403);assert.deepEqual(mock.calls,[]);
});

test('bounded JSON reader cancels an unfinished stream on abort',{timeout:1000},async()=>{
  let cancelled=false;
  const ctl=new AbortController();
  const stream=new ReadableStream({pull(){return new Promise(()=>{});},cancel(){cancelled=true;}});
  const response=new Response(stream,{headers:{'content-type':'application/json'}});
  const pending=boundedJson(response,2048,ctl.signal);
  await new Promise(r=>setImmediate(r));ctl.abort();
  await assert.rejects(pending);
  assert.equal(cancelled,true);
});
test('caller cancellation returns promptly during stalled registry lookup',{timeout:1500},async()=>{
  let release;const ctl=new AbortController();
  const db={prepare(){return {bind(){return {all(){return new Promise(r=>{release=r;});}};}};}};
  const {broker,mock}=setup({db});
  const pending=broker.fetch(new Request(inbound(),{signal:ctl.signal}));
  while(!release)await new Promise(r=>setImmediate(r));
  ctl.abort();assert.equal((await pending).status,403);
  release({results:[row]});await new Promise(r=>setImmediate(r));assert.deepEqual(mock.calls,[]);
});
test('caller cancellation during DNS lookup prevents late credential access',{timeout:1500},async()=>{
  let release;let credentialCalls=0;const ctl=new AbortController();
  const {broker,mock}=setup({resolve4:()=>new Promise(r=>{release=r;}),getCredential:async()=>{credentialCalls++;return credential;}});
  const pending=broker.fetch(new Request(inbound(),{signal:ctl.signal}));
  while(!release)await new Promise(r=>setImmediate(r));
  ctl.abort();assert.equal((await pending).status,403);
  release(['93.184.216.34']);await new Promise(r=>setImmediate(r));
  assert.equal(credentialCalls,0);assert.deepEqual(mock.calls,[]);
});

test('empty-name payload key is not an empty payload',async()=>{
  const {broker,mock}=setup();
  assert.equal((await broker.fetch(inbound('site.identity.inspect',{payload:{'':'not-empty'}}))).status,403);
  assert.deepEqual(mock.calls,[]);
});
test('native fingerprint must be a scalar hexadecimal string',async()=>{
  for(const fingerprint of [[identity.fingerprint],{value:identity.fingerprint},true,1]){
    const {broker,mock}=setup({mock:nativeMock({change:x=>{
      if(x.result.structuredContent.result.action==='site.identity.inspect')x.result.structuredContent.result.data.fingerprint=fingerprint;
      return x;
    }})});
    assert.equal((await broker.fetch(inbound())).status,403);
    assert.deepEqual(mock.calls,['connector.discover','site.identity.inspect']);
  }
});
test('expiry during either registry query blocks next native call',async()=>{
  for(const expireOn of [1,2,3]){
    let now=time,reads=0;const db=makeRegistry();
    const original=db.prepare.bind(db);
    db.prepare=sql=>{const stmt=original(sql);return {bind(...args){const bound=stmt.bind(...args);return {async all(){
      const rows=await bound.all();if(++reads===expireOn)now=approval.expires_at;return rows;
    }};}};};
    const {broker,mock}=setup({db,now:()=>now});
    assert.equal((await broker.fetch(inbound())).status,403);
    assert.deepEqual(mock.calls,[[],['connector.discover'],['connector.discover','site.identity.inspect']][expireOn-1]);
  }
});
test('expiry during DNS or credential lookup blocks HTTPS and late credentials',async()=>{
  for(const stage of ['dns','credential']){
    let now=time,credentials=0;
    const {broker,mock}=setup({now:()=>now,
      resolve4:async()=>{if(stage==='dns')now=approval.expires_at;return ['93.184.216.34'];},
      getCredential:async()=>{credentials++;if(stage==='credential')now=approval.expires_at;return {...credential,expires_at:time+120000};}
    });
    assert.equal((await broker.fetch(inbound())).status,403);
    assert.deepEqual(mock.calls,[]);
    assert.equal(credentials,stage==='dns'?0:1);
  }
});
test('approval deadline cancels stalled native transport before late credential use',{timeout:1000},async()=>{
  let release,credentials=0;
  const {broker,mock}=setup({approved:{...approval,expires_at:time+60},resolve4:()=>new Promise(r=>{release=r;}),getCredential:async()=>{credentials++;return credential;}});
  const pending=broker.fetch(inbound());
  while(!release)await new Promise(r=>setImmediate(r));
  assert.equal((await pending).status,403);
  release(['93.184.216.34']);await new Promise(r=>setImmediate(r));
  assert.equal(credentials,0);assert.deepEqual(mock.calls,[]);
});

const pairingBinding={site_id:approval.site_id,tenant_id:approval.tenant_id,subject:approval.subject,
  origin,challenge_sha256:'b'.repeat(64),expires_at:Math.floor(approval.expires_at/1000)};
const pairingConsent={...pairingBinding,consent_id:'fixture-consent-1',administrator_approved:true,
  approved_at:time,revoked_at:null,scope:'wpconnector:read'};
function ownerFixture({consent=pairingConsent,mock=nativeMock(),loadCredential=async()=>credential,
  resolve4=async()=>['93.184.216.34'],now=()=>time,loadConsent}={}) {
  let loads=0,credentials=0;
  const verify=createSiteOwnerVerifier({now,resolve4,request:mock.request,
    loadConsent:async(b,signal)=>{loads++;assert.deepEqual(b,pairingBinding);assert.equal(signal.aborted,false);return loadConsent?loadConsent(b,signal):consent;},
    loadCredential:async(b,id,signal)=>{credentials++;assert.deepEqual(b,pairingBinding);assert.equal(id,pairingConsent.consent_id);assert.equal(signal.aborted,false);return loadCredential(b,id,signal);}});
  return {mock,verify,counts:()=>({loads,credentials})};
}
const proofSignal=()=>new AbortController().signal;
test('owner verifier proves exact staging origin and authenticated identity through existing pinned HTTPS adapter',async()=>{
  const f=ownerFixture();const proof=await f.verify(pairingBinding,proofSignal());
  assert.deepEqual(proof,{...pairingBinding,administrator_approved:true,origin_verified:true,
    read_verified:true,environment:'staging',scope:'wpconnector:read',verified_at:Math.floor(time/1000)});
  assert.deepEqual(f.mock.calls,['connector.discover','site.identity.inspect']);
  assert.equal(f.counts().credentials,2);assert.ok(f.counts().loads>=7);
  assert.ok(!JSON.stringify(proof).includes(credential.token));
  assert.equal('consent_id' in proof,false);assert.equal('fields' in proof,false);
});
test('owner verifier requires independent private consent and credential providers',()=>{
  assert.throws(()=>createSiteOwnerVerifier({loadCredential:async()=>credential}));
  assert.throws(()=>createSiteOwnerVerifier({loadConsent:async()=>pairingConsent}));
});
for(const [name,consent] of [
  ['absent consent',null],
  ['wrong challenge',{...pairingConsent,challenge_sha256:'c'.repeat(64)}],
  ['wrong owner',{...pairingConsent,subject:'other-user'}],
  ['wrong origin',{...pairingConsent,origin:'https://other.example.com'}],
  ['revoked consent',{...pairingConsent,revoked_at:time}],
  ['no administrator approval',{...pairingConsent,administrator_approved:false}],
  ['write consent rejected',{...pairingConsent,scope:'wpconnector:write'}],
  ['stale consent',{...pairingConsent,approved_at:approval.expires_at-300001}],
  ['future consent',{...pairingConsent,approved_at:time+1}],
  ['credential embedded in consent',{...pairingConsent,token:credential.token}],
])test('owner verifier rejects '+name+' before credential lookup',async()=>{
  const f=ownerFixture({consent});await assert.rejects(f.verify(pairingBinding,proofSignal()));
  assert.equal(f.counts().credentials,0);assert.deepEqual(f.mock.calls,[]);
});
test('owner verifier refuses wrong token scope or audience before HTTPS',async()=>{
  for(const c of [{...credential,scope:'wpconnector:write'},{...credential,audience:'https://other.example.com'},{...credential,expires_at:time}]) {
    const f=ownerFixture({loadCredential:async()=>c});
    await assert.rejects(f.verify(pairingBinding,proofSignal()));assert.deepEqual(f.mock.calls,[]);
  }
});
test('owner verifier never grants on a public presence or failed native read',async()=>{
  for(const mock of [nativeMock({status:401}),nativeMock({change:v=>{v.result.structuredContent.result.data={ok:true,connector:'webactueel-wordpress-connector'};return v;}})]) {
    const f=ownerFixture({mock});await assert.rejects(f.verify(pairingBinding,proofSignal()));assert.deepEqual(mock.calls,['connector.discover']);
  }
});
test('owner verifier refuses wrong native site or production environment',async()=>{
  for(const change of [v=>{v.result.structuredContent.result.data.wordpress.site_url='https://other.example.com';return v;},
    v=>{v.result.structuredContent.result.data.wordpress.environment_type='production';return v;}]) {
    const f=ownerFixture({mock:nativeMock({change})});await assert.rejects(f.verify(pairingBinding,proofSignal()));assert.deepEqual(f.mock.calls,['connector.discover']);
  }
});
test('owner verifier rejects a failed or malformed second native identity',async()=>{
  const f=ownerFixture({mock:nativeMock({change:v=>{if(v.result.structuredContent.result.action==='site.identity.inspect')v.result.structuredContent.result.data.fingerprint='bad';return v;}})});
  await assert.rejects(f.verify(pairingBinding,proofSignal()));assert.deepEqual(f.mock.calls,['connector.discover','site.identity.inspect']);
});
test('owner verifier stops before next native request if consent revoked during discovery',async()=>{
  let revoked=false;const mock=nativeMock({after:()=>{revoked=true;}});
  const f=ownerFixture({mock,loadConsent:async()=>({...pairingConsent,revoked_at:revoked?time:null})});
  await assert.rejects(f.verify(pairingBinding,proofSignal()));assert.deepEqual(mock.calls,['connector.discover']);
});
test('owner verifier never sends credential after vault-side consent revocation',async()=>{
  let revoked=false;const f=ownerFixture({loadConsent:async()=>({...pairingConsent,revoked_at:revoked?time:null}),
    loadCredential:async()=>{revoked=true;return credential;}});
  await assert.rejects(f.verify(pairingBinding,proofSignal()));assert.deepEqual(f.mock.calls,[]);
});
test('owner verifier rejects changed consent id or approval time during verification',async()=>{
  for(const patch of [{consent_id:'fixture-consent-2'},{approved_at:time-1}]){
    let changed=false;const f=ownerFixture({loadConsent:async()=>({...pairingConsent,...(changed?patch:{})}),
      loadCredential:async()=>{changed=true;return credential;}});
    await assert.rejects(f.verify(pairingBinding,proofSignal()));assert.deepEqual(f.mock.calls,[]);
  }
});
test('owner verifier cancellation prevents late vault token use',async()=>{
  const controller=new AbortController();
  const f=ownerFixture({loadCredential:async()=>{controller.abort();return credential;}});
  await assert.rejects(f.verify(pairingBinding,controller.signal));assert.deepEqual(f.mock.calls,[]);
});
