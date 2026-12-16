import test from 'node:test';
import assert from 'node:assert/strict';
import {makeWakeEnvelope,sendWake} from '../src/outbound-wake.mjs';
import {outboundWake} from '../outbound-pilot-config.mjs';
import {canonicalSiteOrigin} from '../src/site-policy.mjs';
import {OUTBOUND_AUDIENCE,verifySiteMessage} from '../src/outbound-read-protocol.mjs';

const site='https://test.vroomrijscholen.nl',binding='1'.repeat(32),job='2'.repeat(32),t=1720000000;
const frame=(kind,body)=>new TextEncoder().encode('webactueel/wordpress-outbound-read/v1\n'+kind+'\n'+body);
const b64=b=>Buffer.from(b).toString('base64url');
test('immediate wake is opt-in and staging-only',()=>{
  assert.equal(outboundWake({},true,{}),false);
  assert.equal(outboundWake({CENTRAL_OUTBOUND_WAKE_ENABLED:'true'},true,{}),true);
  assert.throws(()=>outboundWake({CENTRAL_OUTBOUND_WAKE_ENABLED:'true'},false,{}));
  assert.throws(()=>outboundWake({CENTRAL_OUTBOUND_WAKE_ENABLED:'true'},true,null));
});
test('only exact signed staging wake with bounded target, fixed path and no native credentials',async()=>{
  const key=await crypto.subtle.generateKey('Ed25519',false,['sign','verify']);
  const envelope=await makeWakeEnvelope(key.privateKey,site,binding,'management',job,t);
  assert.deepEqual(JSON.parse(envelope.body),{aud:OUTBOUND_AUDIENCE,site,grant:binding,channel:'management',job,exp:t+15});
  assert.equal(await crypto.subtle.verify('Ed25519',key.publicKey,Buffer.from(envelope.signature,'base64url'),frame('wake',envelope.body)),true);
  const other='https://another-approved-site.example.org';
  const generic=await makeWakeEnvelope(key.privateKey,other,binding,'identity',job,t);
  assert.equal(JSON.parse(generic.body).site,other);
  for(const bad of ['http://example.org','https://localhost','https://127.0.0.1','https://example.org:8443','https://example.org/path'])
    await assert.rejects(makeWakeEnvelope(key.privateKey,bad,binding,'identity',job,t));
  assert.equal(canonicalSiteOrigin(other),other);
  await assert.rejects(makeWakeEnvelope(key.privateKey,site,binding,'management',null,t));
  await assert.rejects(makeWakeEnvelope(key.privateKey,site,binding,'refresh',job,t));
  let calls=0;
  const result=await sendWake(key.privateKey,site,binding,'identity',job,{time:()=>t,fetcher:async(url,init)=>{
    calls++;assert.equal(url,site+'/wp-json/webactueel-wordpress-connector/v1/execute');
    assert.equal(init.method,'POST');assert.equal(init.redirect,'manual');
    assert.equal(init.headers.authorization,undefined);assert.equal(init.headers.cookie,undefined);
    assert.equal(JSON.parse(init.body).job,job);
    return new Response(null,{status:204});
  }});
  assert.equal(result,true);assert.equal(calls,1);
  assert.equal(await sendWake(key.privateKey,site,binding,'identity',job,{time:()=>t,fetcher:async()=>new Response(null,{status:302,headers:{location:'https://other.example.org'}})}),false);
});
test('poll target is signed, optional only on poll, and malformed targets fail closed',async()=>{
  const key=await crypto.subtle.generateKey('Ed25519',false,['sign','verify']);
  const scope={aud:OUTBOUND_AUDIENCE,site,grant:binding};
  const packet={...scope,nonce:'3'.repeat(32),ts:t,target:job};
  const body=JSON.stringify(packet);
  const proof=b64(await crypto.subtle.sign('Ed25519',key.privateKey,frame('poll',body)));
  assert.deepEqual(await verifySiteMessage(key.publicKey,'poll',body,proof,scope,t),packet);
  await assert.rejects(verifySiteMessage(key.publicKey,'poll',body.replace(job,'4'.repeat(32)),proof,scope,t));
  const bad=JSON.stringify({...packet,target:null});
  const badProof=b64(await crypto.subtle.sign('Ed25519',key.privateKey,frame('poll',bad)));
  await assert.rejects(verifySiteMessage(key.publicKey,'poll',bad,badProof,scope,t));
});
