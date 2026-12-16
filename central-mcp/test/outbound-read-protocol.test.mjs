import { test } from 'node:test';
import assert from 'node:assert/strict';
import { makeReadJob, verifySiteMessage, OUTBOUND_ACTION, OUTBOUND_AUDIENCE } from '../src/outbound-read-protocol.mjs';

const scope={aud:OUTBOUND_AUDIENCE,site:'https://first.example.org',grant:'1'.repeat(32)};
const now=1720000000;
const nonce='2'.repeat(32),job='3'.repeat(32),lease='4'.repeat(32);
const sign=async(key,kind,data)=>{
  const body=JSON.stringify(data);
  const bytes=await crypto.subtle.sign('Ed25519',key,new TextEncoder().encode('webactueel/wordpress-outbound-read/v1\n'+kind+'\n'+body));
  return [body,Buffer.from(bytes).toString('base64url')];
};
test('only signs the fixed existing site-identity read',async()=>{
  const {privateKey,publicKey}=await crypto.subtle.generateKey('Ed25519',false,['sign','verify']);
  const x=await makeReadJob(privateKey,scope,{nonce,job,lease,exp:now+30},now);
  assert.equal(JSON.parse(x.body).action,OUTBOUND_ACTION);
  assert.equal(await crypto.subtle.verify('Ed25519',publicKey,Buffer.from(x.signature,'base64url'),new TextEncoder().encode('webactueel/wordpress-outbound-read/v1\njob\n'+x.body)),true);
  await assert.rejects(makeReadJob(privateKey,scope,{nonce,job,lease,exp:now+30,action:'site.update'},now));
  await assert.rejects(makeReadJob(privateKey,{...scope,aud:'https://other.example'}, {nonce,job,lease,exp:now+30},now));
  await assert.rejects(makeReadJob(privateKey,{...scope,aud:'http://webactueel-central-mcp.andrew-baeten.workers.dev'}, {nonce,job,lease,exp:now+30},now));
  await assert.rejects(makeReadJob(privateKey,scope,{nonce,job,lease,exp:now+31},now));
});
test('requires correct key, site, audience, grant, time, envelope shape and purpose',async()=>{
  const {privateKey,publicKey}=await crypto.subtle.generateKey('Ed25519',false,['sign','verify']);
  const alt=await crypto.subtle.generateKey('Ed25519',false,['sign','verify']);
  const poll={...scope,nonce,ts:now};
  const [body,sig]=await sign(privateKey,'poll',poll);
  assert.deepEqual(await verifySiteMessage(publicKey,'poll',body,sig,scope,now),poll);
  await assert.rejects(verifySiteMessage(alt.publicKey,'poll',body,sig,scope,now));
  await assert.rejects(verifySiteMessage(publicKey,'result',body,sig,scope,now));
  await assert.rejects(verifySiteMessage(publicKey,'poll',body,sig,scope,now+31));
  await assert.rejects(verifySiteMessage(publicKey,'poll',body,sig,{...scope,grant:'a'.repeat(32)},now));
  await assert.rejects(verifySiteMessage(publicKey,'poll',body.replace(nonce,'9'.repeat(32)),sig,scope,now));
  for(const patch of [{site:'https://other.example'},{aud:'https://other.example'},{url:'https://other.example'},{ts:now+6}]){
    const [b,s]=await sign(privateKey,'poll',{...poll,...patch});
    await assert.rejects(verifySiteMessage(publicKey,'poll',b,s,scope,now));
  }
});
test('restricts site results to the existing identity projection',async()=>{
  const {privateKey,publicKey}=await crypto.subtle.generateKey('Ed25519',false,['sign','verify']);
  const result={...scope,nonce,ts:now,job,lease,identity:{fields:{WPLANG:'nl_NL',blogdescription:'Test',blogname:'Fixture',timezone_string:'Europe/Amsterdam'},fingerprint:'0'.repeat(64)}};
  const [b,s]=await sign(privateKey,'result',result);
  assert.deepEqual(await verifySiteMessage(publicKey,'result',b,s,scope,now),result);
  for(const fields of [{...result.identity.fields,option:'secret'},{...result.identity.fields,blogname:'⭐'.repeat(1024)}]){
    const [x,y]=await sign(privateKey,'result',{...result,identity:{...result.identity,fields}});
    await assert.rejects(verifySiteMessage(publicKey,'result',x,y,scope,now));
  }
});
