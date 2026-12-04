import test from 'node:test';
import assert from 'node:assert/strict';
import {EventEmitter,once} from 'node:events';
import {request as httpRequest} from 'node:http';
import {createVPCWordPressPost,VPC_URL,VPC_AUTH} from '../src/private-vpc-wordpress.mjs';
import {createPrivateVPCWordPressEndpoint,createLocalVPCWordPressListener} from '../src/private-vpc-wordpress-node.mjs';
import {nativeReadBody} from '../src/site-read-broker.mjs';
import {NATIVE_MCP_PATH,WP_CLIENT,WP_NAMESPACE} from '../src/wordpress-oauth-contract.mjs';

const origin='https://owner.example.com',key='ab'.repeat(32),bearer='b'.repeat(43);
const request_id='ecb7e5df-eef0-43fc-9e03-29be1b9d1c04';
const body=nativeReadBody('site.identity.inspect',request_id);
const payload={op:'read',body,bearer};
const input=(p=payload,k=key)=>new Request(VPC_URL,{method:'POST',
  headers:{'content-type':'application/json',[VPC_AUTH]:k},body:JSON.stringify(p)});
const readUrl=new URL(origin+NATIVE_MCP_PATH);
const signal=new AbortController().signal;
const headers={authorization:'Bearer '+bearer};
function fixture({addresses=['93.184.216.34'],status=200}={}){
  const calls=[];
  const data={result:'fixture'};
  const config={origin,key,resolve4:async(host)=>{assert.equal(host,'owner.example.com');return addresses;},
    request(url,opts,reply){
      assert.equal(opts.rejectUnauthorized,true);assert.equal(opts.servername,'owner.example.com');assert.equal(opts.agent,false);
      assert.equal(opts.headers[VPC_AUTH],undefined);
      opts.lookup('owner.example.com',{},(e,ip,f)=>{assert.ifError(e);assert.equal(ip,'93.184.216.34');assert.equal(f,4);});
      const req=new EventEmitter();
      req.destroy=()=>{};
      req.end=(body)=>{
        calls.push({url:url.href,body,headers:opts.headers});
        const resp=new EventEmitter();
        resp.statusCode=status;resp.headers={'content-type':'application/json','set-cookie':'untrusted'};
        resp.destroy=()=>{};
        queueMicrotask(()=>{reply(resp);resp.emit('data',Buffer.from(JSON.stringify(data)));resp.emit('end');});
      };
      return req;
    }};
  return {config,calls,data,relay:createPrivateVPCWordPressEndpoint(config)};
}

test('private Worker binding carries exactly one read to the Node DNS/TLS boundary',async()=>{
  const f=fixture();
  const post=createVPCWordPressPost({binding:f.relay,origin,key});
  const result=await post(readUrl,{body,headers,signal});
  assert.deepEqual(await result.json(),f.data);
  assert.equal(result.headers.has('set-cookie'),false);
  assert.equal(f.calls.length,1);
  assert.equal(f.calls[0].headers.authorization,headers.authorization);
});

test('same broker supports bounded OAuth lifecycle but not foreign clients or duplicate fields',async()=>{
  const f=fixture();
  const post=createVPCWordPressPost({binding:f.relay,origin,key});
  const target=new URL(origin+WP_NAMESPACE+'/oauth/token');
  const fields={client_id:WP_CLIENT,resource:readUrl.href,grant_type:'refresh_token',refresh_token:bearer};
  const form=new URLSearchParams(fields).toString();
  await post(target,{body:form,headers:{},signal,limit:8192});
  assert.equal(f.calls[0].headers.authorization,undefined);
  await assert.rejects(post(target,{body:form+'&client_id=bad',headers:{},signal,limit:8192}));
  await assert.rejects(post(target,{body:form.replace(WP_CLIENT,'custom-client'),headers:{},signal,limit:8192}));
  assert.equal(f.calls.length,1);
});

test('unknown paths, key, credential, action and target fail before DNS or HTTPS',async()=>{
  const f=fixture();
  const post=createVPCWordPressPost({binding:f.relay,origin,key});
  assert.equal((await f.relay.fetch(input(payload,'12'.repeat(32)))).status,403);
  for(const p of [{...payload,origin},{...payload,op:'publish'},{...payload,bearer:null},
    {...payload,body:body.replace('site.identity.inspect','post.update')},
    {...payload,body:body.replace('"dry_run":true','"dry_run":false')}]){
    assert.equal((await f.relay.fetch(input(p))).status,403);
  }
  await assert.rejects(post(new URL('https://other.example.com'+NATIVE_MCP_PATH),{body,headers,signal}));
  await assert.rejects(post(new URL(readUrl+'?override=1'),{body,headers,signal}));
  assert.deepEqual(f.calls,[]);
});

test('private/mixed DNS, HTTP redirects and cancellation never become success',async()=>{
  for(const config of [{addresses:['93.184.216.34','127.0.0.1']},{status:302}]){
    const f=fixture(config);
    const post=createVPCWordPressPost({binding:f.relay,origin,key});
    await assert.rejects(post(readUrl,{body,headers,signal}));
    if(config.addresses)assert.deepEqual(f.calls,[]);
  }
  const f=fixture();
  const post=createVPCWordPressPost({binding:f.relay,origin,key});
  await assert.rejects(post(readUrl,{body,headers,signal:AbortSignal.abort()}));
  assert.deepEqual(f.calls,[]);
});

test('actual loopback listener checks the private host and accepts no public requests',async t=>{
  const f=fixture();
  const server=await createLocalVPCWordPressListener(f.config);
  t.after(()=>server.close());
  server.listen(0,'127.0.0.1');
  await once(server,'listening');
  const send=host=>new Promise((resolve,reject)=>{
    const req=httpRequest({hostname:'127.0.0.1',port:server.address().port,path:'/v1/native',method:'POST',
      headers:{host,'content-type':'application/json',[VPC_AUTH]:key}},res=>{res.resume();resolve(res.statusCode);});
    req.on('error',reject);req.end(JSON.stringify(payload));
  });
  assert.equal(await send('foreign.example.com'),403);
  assert.equal(await send(new URL(VPC_URL).host),200);
  assert.equal(f.calls.length,1);
});

test('private VPC deployment references are explicit, staging-only and independently named',async()=>{
  const {privateVpcStaging}=await import('../staging-config.mjs');
  assert.equal(privateVpcStaging({},false),null);
  const env={CENTRAL_STAGING_PRIVATE_VPC_ENABLED:'true',CENTRAL_STAGING_WORDPRESS_ORIGIN:origin,
    CENTRAL_STAGING_PRIVATE_SECRET_STORE_ID:'a'.repeat(32),
    CENTRAL_STAGING_PRIVATE_VPC_SERVICE_ID:'22222222-2222-4222-8222-222222222222',
    CENTRAL_STAGING_PRIVATE_VAULT_SECRET_NAME:'fixture-vault',
    CENTRAL_STAGING_PRIVATE_EGRESS_SECRET_NAME:'fixture-egress',
    CENTRAL_STAGING_ENROLLMENT_SECRET_NAME:'fixture-enrollment',
    CENTRAL_STAGING_ENROLLMENT_CLIENT_ID:'fixture-pkce-client'};
  assert.throws(()=>privateVpcStaging(env,false));
  assert.equal(privateVpcStaging(env,true).origin,origin);
  assert.throws(()=>privateVpcStaging({...env,CENTRAL_STAGING_WORDPRESS_ORIGIN:origin+'/'},true));
  assert.throws(()=>privateVpcStaging({...env,CENTRAL_STAGING_ENROLLMENT_SECRET_NAME:'fixture-vault'},true));
});
