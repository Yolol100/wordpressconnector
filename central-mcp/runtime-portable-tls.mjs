// Local TLS fixture only; no external endpoints, real client secrets or issuer.
// Requires Node 24 and openssl in PATH. Never use the generated cert in deployment.
import test from 'node:test';
import assert from 'node:assert/strict';
import {execFileSync} from 'node:child_process';
import {mkdtempSync,readFileSync,rmSync} from 'node:fs';
import {tmpdir} from 'node:os';
import {join} from 'node:path';
import {createServer,request as httpsRequest} from 'node:https';
import {once} from 'node:events';
import {createIntrospectionValidator} from './src/portable-introspection.mjs';
import {createPortableHttpsServer} from './src/portable-https.mjs';
const issuer='https://issuer.example.com',origin='https://hub.example.com',resource=origin+'/mcp',endpoint=issuer+'/oauth/introspect';
const token='fixture-central-access-token-123456789',clientId='fixture-mcp-client',tenantId='fixture-tenant',NOW=1800000000;
const good={active:true,iss:issuer,aud:resource,tenant_id:tenantId,provider:'github',sub:'123456789',client_id:clientId,token_use:'access',token_type:'Bearer',exp:NOW+900,scope:'sites:read'};
const dir=mkdtempSync(join(tmpdir(),'wpconnector-tls-'));
try{execFileSync('openssl',['req','-x509','-newkey','rsa:2048','-nodes','-days','1','-subj','/CN=fixture.example.com','-addext','subjectAltName=DNS:issuer.example.com,DNS:hub.example.com','-keyout',join(dir,'key.pem'),'-out',join(dir,'cert.pem')],{stdio:'ignore'});}catch(e){rmSync(dir,{recursive:true,force:true});throw e;}
const key=readFileSync(join(dir,'key.pem')),cert=readFileSync(join(dir,'cert.pem'));
const lookup=(_host,opts,cb)=>opts.all?cb(null,[{address:'127.0.0.1',family:4}]):cb(null,'127.0.0.1',4);
const listen=async server=>{server.listen(0,'127.0.0.1');await once(server,'listening');return server.address().port;};
const close=server=>new Promise(resolve=>{server.close(resolve);server.closeAllConnections?.();});
let response=good,status=200,contentType='application/json',calls=0,last;
const auth=createServer({key,cert,minVersion:'TLSv1.2'},async(req,res)=>{
  const chunks=[];for await(const chunk of req)chunks.push(chunk);++calls;
  last={method:req.method,path:req.url,auth:req.headers.authorization,body:new URLSearchParams(Buffer.concat(chunks).toString())};
  res.writeHead(status,{'content-type':contentType,location:'https://other.example.com/'});res.end(JSON.stringify(response));
});
const authPort=await listen(auth);
const trustedRequest=(url,opts,cb)=>httpsRequest(url,{...opts,port:authPort,lookup,ca:cert},cb);
const options={issuer,endpoint,resource,tenantId,clientId,introspectionId:'fixture-client',introspectionSecret:'fixture-secret:with+reserved',request:trustedRequest,now:()=>NOW};
const validator=createIntrospectionValidator(options);
const input={token,resource,issuer,signal:new AbortController().signal};
test('actual HTTPS introspection validates exact authenticated access-token claims and keeps tokens out of URL',async()=>{
  assert.deepEqual(await validator(input),{active:true,iss:issuer,aud:resource,tenant_id:tenantId,provider:'github',sub:'123456789',exp:NOW+900,scopes:['sites:read'],client_id:clientId});
  assert.equal(last.method,'POST');assert.equal(last.path,'/oauth/introspect');assert.equal(last.body.get('token'),token);assert.equal(last.body.get('token_type_hint'),'access_token');
  assert.equal(Buffer.from(last.auth.slice(6),'base64').toString(),'fixture-client:fixture-secret%3Awith%2Breserved');
  const before=calls;await assert.rejects(validator({...input,resource:'https://other.example.com/mcp'}));assert.equal(calls,before);
  assert.throws(()=>createIntrospectionValidator({...options,endpoint:'https://other.example.com/oauth/introspect'}));
  assert.throws(()=>createIntrospectionValidator({...options,endpoint:endpoint+'?token=bad'}));
});
test('real issuer responses fail closed for foreign, inactive, future, expired, wrong-token-type and wrong-client claims',async()=>{
  for(const patch of [{active:false},{iss:origin},{aud:[resource]},{aud:issuer},{sub:'non-numeric'},{tenant_id:'foreign'},{provider:'unknown'},{client_id:'other'},{token_use:'refresh'},{token_type:'Basic'},{exp:NOW},{nbf:NOW+1},{scope:'sites:write'},{scope:['sites:read']}]){
    response={...good,...patch};await assert.rejects(validator(input),{message:'OAuth token unavailable'});
  }
  response={...good,extra:'a'.repeat(17000)};await assert.rejects(validator(input));
  response=good;status=302;const before=calls;await assert.rejects(validator(input));assert.equal(calls,before+1);status=200;
  contentType='text/html';await assert.rejects(validator(input));contentType='application/json';
  const untrusted=createIntrospectionValidator({...options,request:(url,opts,cb)=>httpsRequest(url,{...opts,port:authPort,lookup},cb)});
  await assert.rejects(untrusted(input));
  const cancelled=new AbortController();cancelled.abort();await assert.rejects(validator({...input,signal:cancelled.signal}));
});
let resourceCalls=0;
const handler={async fetch(req){++resourceCalls;assert.equal(new URL(req.url).origin,origin);if(new URL(req.url).pathname!=='/mcp')return Response.json({resource});try{const claims=await validator({...input,token:(req.headers.get('authorization')||'').slice(7),signal:req.signal});return Response.json({site_ids:['alpha-site','bravo-site'],sub:claims.sub},{headers:{'cache-control':'public'}});}catch{return Response.json({error:'invalid_token'},{status:401,headers:{'www-authenticate':'Bearer'}});}}};
const hub=createPortableHttpsServer({origin,resource:handler,key,cert});const port=await listen(hub);
function send({path='/mcp',method='POST',headers={},body='{}',trusted=true}={}){return new Promise((resolve,reject)=>{const req=httpsRequest({hostname:'hub.example.com',servername:'hub.example.com',port,path,method,lookup,ca:trusted?cert:undefined,rejectUnauthorized:true,agent:false,headers:{host:'hub.example.com','content-type':'application/json',authorization:'Bearer '+token,...headers}},res=>{const chunks=[];res.on('data',c=>chunks.push(c));res.on('end',()=>resolve({status:res.statusCode,headers:res.headers,data:JSON.parse(Buffer.concat(chunks).toString())}));res.on('error',reject);});req.on('error',reject);req.end(method==='GET'?undefined:body);});}
test('actual HTTPS listener exposes one resource, denies foreign host/cookies/paths and never trusts proxy headers',async()=>{
  let r=await send();assert.equal(r.status,200);assert.deepEqual(r.data.site_ids,['alpha-site','bravo-site']);assert.equal(r.headers['cache-control'],'no-store');
  r=await send({method:'GET',path:'/.well-known/oauth-protected-resource/mcp'});assert.equal(r.data.resource,resource);
  const before=resourceCalls;
  for(const o of [{headers:{host:'other.example.com','x-forwarded-host':'hub.example.com'}},{headers:{cookie:'session=fixture'}},{path:'/internal/v1/read'},{path:'/mcp?site=other'},{method:'DELETE'}])assert.ok([400,404,405].includes((await send(o)).status));
  assert.equal((await send({body:'a'.repeat(17000)})).status,413);
  assert.equal(resourceCalls,before);
  await assert.rejects(send({trusted:false}));
  r=await send({headers:{authorization:'Bearer wrong'}});assert.equal(r.status,401);assert.equal(r.headers['www-authenticate'],'Bearer');
  r=await send({headers:{'x-forwarded-host':'other.example.com'}});assert.equal(r.status,200);
});
test.after(async()=>{await close(hub);await close(auth);rmSync(dir,{recursive:true,force:true});});
