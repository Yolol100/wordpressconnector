import {test} from 'node:test';
import assert from 'node:assert/strict';
import {wakeEnabled,wakePacket,wakeQueued,WAKE_ORIGIN,refreshForRequest} from '../src/outbound-wake.mjs';
import {STAGING} from '../staging-config.mjs';
import {OUTBOUND_AUDIENCE} from '../src/outbound-read-protocol.mjs';

const binding='a'.repeat(32),site='site-fixture',actor={verified:true,tenantId:STAGING.tenant,subject:'123',scopes:['sites:read','sites:management-read']};
const env={DEPLOYMENT_MODE:'staging',OUTBOUND_WAKE_ENABLED:'1',MCP_SERVER_URL:STAGING.resource,AUTH_SERVER_URL:STAGING.issuer,OUTBOUND_MANAGEMENT_EXECUTION_ORIGIN:WAKE_ORIGIN};
const job={site_id:site,job_id:'b'.repeat(32),status:'queued',executed:false};
const keys=await crypto.subtle.generateKey('Ed25519',true,['sign','verify']);

test('wake is off by default and restricted to exact staging, never production',()=>{
 assert.equal(wakeEnabled(env),true);
 for(const overrides of [{OUTBOUND_WAKE_ENABLED:undefined},{DEPLOYMENT_MODE:'production'},{OUTBOUND_MANAGEMENT_EXECUTION_ORIGIN:'https://elsewhere.example.org'},{OUTBOUND_MANAGEMENT_PRODUCTION_ORIGIN:WAKE_ORIGIN},{MCP_SERVER_URL:'https://other.example.org/mcp'}]){
  assert.equal(wakeEnabled({...env,...overrides}),false);
 }
});
test('wake frame is purpose separated, exact and contains no native action',async()=>{
 const packet=await wakePacket(keys.privateKey,binding,'management',job.job_id,1000);
 const m=JSON.parse(packet.body);
 assert.deepEqual({...m,nonce:'N'},{aud:OUTBOUND_AUDIENCE,site:WAKE_ORIGIN,grant:binding,nonce:'N',purpose:'management',job:job.job_id,ts:1000});
 assert.match(m.nonce,/^[a-f0-9]{32}$/);
 const valid=body=>crypto.subtle.verify('Ed25519',keys.publicKey,Buffer.from(packet.signature,'base64url'),new TextEncoder().encode('webactueel/wordpress-outbound-wake/v1\n'+body));
 assert.equal(await valid(packet.body),true);
 assert.equal(await valid(packet.body.replace('management','identity')),false);
 await assert.rejects(wakePacket(keys.privateKey,binding,'site.identity.update'));
});
test('only committed exact-site jobs signal once; acknowledgement is not execution',async()=>{
 const oldFetch=globalThis.fetch;
 const calls=[];
 const d={prepare(sql){return {bind(...args){return {first:async()=>sql.startsWith('SELECT id FROM')?(args.includes(job.job_id)&&args.includes(binding)?{id:job.job_id}:null):args.includes(site)&&args.includes(actor.subject)?{id:binding,site_id:site}:null}}}}};
 const config={...env,REGISTRY:d};
 const key=async()=>({jobKey:keys.privateKey});
 try{
  globalThis.fetch=async(url,arg)=>{calls.push({url,arg});return new Response(null,{status:204});};
  assert.deepEqual(await wakeQueued(config,actor,{...job,status:'preview_already_pending'},'management',key),{...job,status:'preview_already_pending'});
  assert.deepEqual(await wakeQueued(config,actor,{...job,site_id:'other'},'management',key),{...job,site_id:'other'});
  assert.deepEqual(await wakeQueued({...config,OUTBOUND_WAKE_ENABLED:'0'},actor,job,'management',key),job);
  assert.equal(calls.length,0);
  const result=await wakeQueued(config,actor,job,'management',key);
  assert.equal(result.wake_signal,'acknowledged');assert.equal(result.executed,false);assert.equal(result.status,'queued');
  assert.equal(calls.length,1);assert.equal(calls[0].url,WAKE_ORIGIN+'/wp-json/webactueel-wordpress-connector/v1/outbound-wake');
  assert.equal(calls[0].arg.redirect,'error');
  assert.equal(calls[0].arg.headers.authorization,undefined);
  assert.equal(JSON.parse(calls[0].arg.body).job,job.job_id);
  globalThis.fetch=async()=>{calls.push('failed');throw new Error('timeout');};
  const failed=await wakeQueued(config,actor,job,'management',key);
  assert.equal(failed.wake_signal,'unverified');assert.equal(failed.job_id,job.job_id);assert.equal(failed.executed,false);
  assert.equal(calls.length,2);
 }finally{globalThis.fetch=oldFetch;}
});
test('stale grant refresh is scoped, short and never dispatches a native action',async()=>{
 const oldFetch=globalThis.fetch;const calls=[];
 const config={...env,REGISTRY:{prepare(sql){return {bind(){return {first:async()=>sql.includes('last_ts')?{eligible:1}:{id:binding,site_id:site}}}}}}};
 try{
  globalThis.fetch=async(url,arg)=>{calls.push(JSON.parse(arg.body));return new Response(null,{status:204});};
  await refreshForRequest(config,{...actor,scopes:['sites:read']},WAKE_ORIGIN,async()=>({jobKey:keys.privateKey}));
  await refreshForRequest(config,actor,'https://other.example.org',async()=>({jobKey:keys.privateKey}));
  assert.equal(calls.length,0);
  await refreshForRequest(config,actor,WAKE_ORIGIN,async()=>({jobKey:keys.privateKey}));
  assert.equal(calls.length,1);assert.equal(calls[0].purpose,'refresh');assert.equal(calls[0].job,null);assert.equal('action' in calls[0],false);
 }finally{globalThis.fetch=oldFetch;}
});
