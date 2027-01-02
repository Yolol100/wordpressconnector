import {test} from 'node:test';
import assert from 'node:assert/strict';
import {outboundPilot,outboundFileCanary,outboundManagement} from '../outbound-pilot-config.mjs';
import {STAGING} from '../staging-config.mjs';
import {isRetiredEnrollmentClient,parseRetiredEnrollmentClients} from '../auth/src/enrollment-client-retirement.mjs';

const primary='aaaaaaaa-aaaa-4aaa-aaaa-aaaaaaaaaaaa';
const env={
  CENTRAL_OUTBOUND_PILOT_ENABLED:'true',
  CENTRAL_STAGING_D1_ID:'bbbbbbbb-bbbb-4bbb-bbbb-bbbbbbbbbbbb',
  CENTRAL_OUTBOUND_D1_ID:'cccccccc-cccc-4ccc-cccc-cccccccccccc',
  CENTRAL_OUTBOUND_SECRET_STORE_ID:'d'.repeat(32),
  CENTRAL_OUTBOUND_SIGNER_SECRET_NAME:'central-wp-outbound-signer-r1',
  CENTRAL_OUTBOUND_RESULT_SECRET_NAME:'central-wp-outbound-result-r1',
  CENTRAL_OUTBOUND_BROWSER_SECRET_NAME:'central-wp-outbound-browser-r1',
  CENTRAL_OUTBOUND_BROWSER_CLIENT_ID:'PilotBrowserClient01',
  CENTRAL_STAGING_GITHUB_USER_ID:'123456789',
  CENTRAL_OUTBOUND_SERVER_PUBLIC_KEY:STAGING.outboundPublicKey,
  CENTRAL_OUTBOUND_RATE_NAMESPACE:'87234123',
};

test('outbound pilot disabled by default with no live bindings',()=>{
  assert.equal(outboundPilot({},false,primary,null),null);
  assert.equal(outboundPilot({...env,CENTRAL_OUTBOUND_PILOT_ENABLED:'false'},true,primary,null),null);
});
test('outbound pilot uses an independent exact same-app profile',()=>{
  assert.equal(outboundPilot(env,true,primary,null).registry,env.CENTRAL_OUTBOUND_D1_ID);
  assert(!Object.hasOwn(outboundPilot(env,true,primary,null),'site'));
  const withoutDuplicatePin={...env};delete withoutDuplicatePin.CENTRAL_OUTBOUND_SERVER_PUBLIC_KEY;
  assert.equal(outboundPilot(withoutDuplicatePin,true,primary,null).serverKey,STAGING.outboundPublicKey);
  assert.throws(()=>outboundPilot(env,false,primary,null));
  assert.throws(()=>outboundPilot(env,true,primary,{service:'legacy'}));
  for(const patch of [
    {CENTRAL_OUTBOUND_SITE:'https://other.example'},{CENTRAL_OUTBOUND_SITE_PUBLIC_KEY:'A'.repeat(43)},{CENTRAL_STAGING_HOSTING_RESOURCE_ENABLED:'true'},
    {CENTRAL_OUTBOUND_D1_ID:primary.toUpperCase()},{CENTRAL_OUTBOUND_D1_ID:env.CENTRAL_STAGING_D1_ID},
    {CENTRAL_OUTBOUND_RESULT_SECRET_NAME:'central-auth-staging-github-oauth-secret'},
    {CENTRAL_STAGING_PRIVATE_VAULT_SECRET_NAME:env.CENTRAL_OUTBOUND_SIGNER_SECRET_NAME},
    {CENTRAL_LIVE_WORDPRESS_ENROLLMENT_CLIENT_ID:env.CENTRAL_OUTBOUND_BROWSER_CLIENT_ID},
    {CENTRAL_OUTBOUND_SERVER_PUBLIC_KEY:'A'.repeat(42)+'B'},
    {CENTRAL_OUTBOUND_SERVER_PUBLIC_KEY:'A'.repeat(43)},
  ]) assert.throws(()=>outboundPilot({...env,...patch},true,primary,null));
});

test('switching profiles retains every previously dedicated enrollment client exclusion',()=>{
  const active='PreviousBrowserClient1',retired='PreviousBrowserClient2',historical='OlderBrowserClient03';
  const old={CENTRAL_STAGING_ENROLLMENT_CLIENT_ID:active,CENTRAL_STAGING_MANAGED_READ_RETIRED_CLIENT_ID:retired,
    CENTRAL_OUTBOUND_RETIRED_CLIENT_IDS:JSON.stringify([historical,retired])};
  const selected=outboundPilot({...env,...old},true,primary,null);
  assert.deepEqual(selected.retiredClients,[active,retired,historical]);
  const bindings={SITE_RETIRED_ENROLLMENT_CLIENT_IDS:JSON.stringify(selected.retiredClients)};
  for(const id of selected.retiredClients)assert.equal(isRetiredEnrollmentClient(bindings,id),true);
  assert.equal(isRetiredEnrollmentClient(bindings,env.CENTRAL_OUTBOUND_BROWSER_CLIENT_ID),false);
  assert.equal(isRetiredEnrollmentClient(bindings,'NormalMcpClient123'),false);
  assert.equal(isRetiredEnrollmentClient({SITE_RETIRED_ENROLLMENT_CLIENT_ID:retired},retired),true);
  assert.equal(isRetiredEnrollmentClient({SITE_ENROLLMENT_CLIENT_ID:active},active),true);
  assert.equal(isRetiredEnrollmentClient({SITE_ENROLLMENT_CLIENT_ID:active,SITE_ENROLLMENT_ENABLED:'1'},active),false);
  for(const value of ['not-json','{}','[null]','["short"]',JSON.stringify([retired,retired])])
    assert.throws(()=>parseRetiredEnrollmentClients(value));
  assert.throws(()=>outboundPilot({...env,...old,CENTRAL_OUTBOUND_BROWSER_CLIENT_ID:retired},true,primary,null));
  assert.throws(()=>outboundPilot({...env,...old,CENTRAL_STAGING_GITHUB_CLIENT_ID:retired},true,primary,null));
});


test('outbound management is default-off and staging-only',()=>{
  assert.deepEqual(outboundManagement({},true,null),{read:false,write:false,executionRead:false,executionWrite:false,executionOrigin:null,client:null});
  assert.deepEqual(outboundManagement({},false,null),{read:false,write:false,executionRead:false,executionWrite:false,executionOrigin:null,client:null});
  const pilot=outboundPilot(env,true,primary,null);
  const readEnv={...env,CENTRAL_OUTBOUND_MANAGEMENT_READ_ENABLED:'true',CENTRAL_OUTBOUND_CHATGPT_CLIENT_ID:'https://chatgpt.com/oauth/client.json'};
  assert.deepEqual(outboundManagement(readEnv,true,pilot),{read:true,write:false,executionRead:false,executionWrite:false,executionOrigin:null,client:'https://chatgpt.com/oauth/client.json'});
  assert.throws(()=>outboundManagement(readEnv,false,pilot),/staging/);
  assert.throws(()=>outboundManagement(readEnv,true,null),/staging pilot/);
});

test('management write needs the read gate and the exact existing ChatGPT client',()=>{
  const pilot=outboundPilot(env,true,primary,null);
  const base={...env,CENTRAL_OUTBOUND_MANAGEMENT_READ_ENABLED:'true',CENTRAL_OUTBOUND_CHATGPT_CLIENT_ID:'https://chatgpt.com/oauth/client.json'};
  assert.deepEqual(outboundManagement({...base,CENTRAL_OUTBOUND_MANAGEMENT_WRITE_ENABLED:'true'},true,pilot),
    {read:true,write:true,executionRead:false,executionWrite:false,executionOrigin:null,client:'https://chatgpt.com/oauth/client.json'});
  for(const patch of [
    {CENTRAL_OUTBOUND_MANAGEMENT_READ_ENABLED:'false',CENTRAL_OUTBOUND_MANAGEMENT_WRITE_ENABLED:'true'},
    {CENTRAL_OUTBOUND_MANAGEMENT_READ_ENABLED:'enabled'},
    {CENTRAL_OUTBOUND_MANAGEMENT_WRITE_ENABLED:'1'},
    {CENTRAL_OUTBOUND_CHATGPT_CLIENT_ID:'OtherMcpClient123'},
    {CENTRAL_OUTBOUND_CHATGPT_CLIENT_ID:env.CENTRAL_OUTBOUND_BROWSER_CLIENT_ID},
    {CENTRAL_OUTBOUND_CHATGPT_CLIENT_ID:env.CENTRAL_STAGING_GITHUB_CLIENT_ID},
  ]) assert.throws(()=>outboundManagement({...base,...patch},true,pilot));
});


test('file canary configuration is default-off and retains only exact staging origins',()=>{
  assert.deepEqual(outboundFileCanary({},true,null),{enabled:false,successor:false,origins:null,client:null});
  const pilot=outboundPilot(env,true,primary,null);
  const canary={...env,CENTRAL_OUTBOUND_FILE_CANARY_ENABLED:'true',
    CENTRAL_OUTBOUND_FILE_CANARY_ORIGINS:'https://test.example.com,https://staging.example.com',
    CENTRAL_OUTBOUND_CHATGPT_CLIENT_ID:'https://chatgpt.com/oauth/client.json'};
  assert.deepEqual(outboundFileCanary(canary,true,pilot),{enabled:true,successor:false,
    origins:'https://test.example.com,https://staging.example.com',client:'https://chatgpt.com/oauth/client.json'});
  assert.throws(()=>outboundFileCanary(canary,false,pilot),/staging/);
  assert.throws(()=>outboundFileCanary(canary,true,null),/staging pilot/);
  for(const patch of [
    {CENTRAL_OUTBOUND_FILE_CANARY_ORIGINS:'http://test.example.com'},
    {CENTRAL_OUTBOUND_FILE_CANARY_ORIGINS:'https://test.example.com/'},
    {CENTRAL_OUTBOUND_FILE_CANARY_ORIGINS:'https://test.example.com, https://staging.example.com'},
    {CENTRAL_OUTBOUND_CHATGPT_CLIENT_ID:'OtherMcpClient123'},
    {CENTRAL_OUTBOUND_FILE_CANARY_SUCCESSOR_ENABLED:'true',CENTRAL_OUTBOUND_FILE_CANARY_ENABLED:'false'},
  ]) assert.throws(()=>outboundFileCanary({...canary,...patch},true,pilot));
});

test('general management execution is default-off and pinned to one disposable staging origin',()=>{
  const pilot=outboundPilot(env,true,primary,null);
  const chatgpt='https://chatgpt.com/oauth/client.json';
  assert.deepEqual(outboundManagement({},true,null),{
    read:false,write:false,executionRead:false,executionWrite:false,executionOrigin:null,client:null,
  });
  const base={...env,CENTRAL_OUTBOUND_CHATGPT_CLIENT_ID:chatgpt,
    CENTRAL_OUTBOUND_MANAGEMENT_READ_ENABLED:'true',
    CENTRAL_OUTBOUND_MANAGEMENT_EXECUTION_ENABLED:'true',
    CENTRAL_OUTBOUND_MANAGEMENT_EXECUTION_ORIGIN:'https://test.vroomrijscholen.nl'};
  assert.deepEqual(outboundManagement(base,true,pilot),{
    read:true,write:false,executionRead:true,executionWrite:false,
    executionOrigin:'https://test.vroomrijscholen.nl',client:chatgpt,
  });
  assert.throws(()=>outboundManagement({...base,CENTRAL_OUTBOUND_MANAGEMENT_EXECUTION_ORIGIN:'https://andrewbaeten.nl'},true,pilot),/staging WordPress origin/);
  assert.throws(()=>outboundManagement({...base,CENTRAL_OUTBOUND_MANAGEMENT_READ_ENABLED:'false'},true,pilot),/requires the signed management-read transport/);
  assert.throws(()=>outboundManagement(base,false,pilot),/staging pilot/);
  const write={...base,CENTRAL_OUTBOUND_MANAGEMENT_WRITE_ENABLED:'true',
    CENTRAL_OUTBOUND_MANAGEMENT_EXECUTION_WRITE_ENABLED:'true'};
  assert.deepEqual(outboundManagement(write,true,pilot),{
    read:true,write:true,executionRead:true,executionWrite:true,
    executionOrigin:'https://test.vroomrijscholen.nl',client:chatgpt,
  });
  assert.throws(()=>outboundManagement({...write,CENTRAL_OUTBOUND_MANAGEMENT_EXECUTION_ENABLED:'false'},true,pilot),/requires the existing read and write transports/);
  assert.throws(()=>outboundManagement({...write,CENTRAL_OUTBOUND_MANAGEMENT_WRITE_ENABLED:'false'},true,pilot),/requires the existing read and write transports/);
  const retained={...write,CENTRAL_OUTBOUND_MANAGEMENT_ADDITIONAL_ORIGINS:'https://andrewbaeten.nl'};
  assert.equal(outboundManagement(retained,true,pilot).additionalOrigins,'https://andrewbaeten.nl');
  for(const patch of [
    {CENTRAL_OUTBOUND_MANAGEMENT_ADDITIONAL_ORIGINS:'https://other.example.org'},
    {CENTRAL_OUTBOUND_MANAGEMENT_ADDITIONAL_ORIGINS:'https://andrewbaeten.nl,https://other.example.org'},
    {CENTRAL_OUTBOUND_MANAGEMENT_PRODUCTION_ORIGIN:'https://andrewbaeten.nl'},
    {CENTRAL_OUTBOUND_MANAGEMENT_PROFILE:'unknown'},
    {CENTRAL_OUTBOUND_MANAGEMENT_EXECUTION_ENABLED:'false'}
  ])assert.throws(()=>outboundManagement({...retained,...patch},true,pilot),/already approved exact/);
  assert.throws(()=>outboundManagement(retained,false,pilot),/already approved exact/);
  // Owner-v1 is an explicit opt-in without mixed legacy switches, and the
  // single pre-existing shared origin must survive configuration generation.
  const owner={...env,CENTRAL_OUTBOUND_CHATGPT_CLIENT_ID:chatgpt,
    CENTRAL_OUTBOUND_MANAGEMENT_PROFILE:'owner-v1',CENTRAL_OUTBOUND_MANAGEMENT_EXECUTION_ORIGIN:'https://test.vroomrijscholen.nl',
    CENTRAL_OUTBOUND_MANAGEMENT_ADDITIONAL_ORIGINS:'https://andrewbaeten.nl'};
  assert.deepEqual(outboundManagement(owner,true,pilot),{profile:'owner-v1',read:true,write:true,executionRead:true,executionWrite:true,
    executionOrigin:'https://test.vroomrijscholen.nl',client:chatgpt,additionalOrigins:'https://andrewbaeten.nl'});
  assert.throws(()=>outboundManagement({...retained,CENTRAL_OUTBOUND_MANAGEMENT_PROFILE:'owner-v1'},true,pilot),/Choose only/);
  assert.throws(()=>outboundManagement(owner,false,pilot),/already approved exact/);
  for(const patch of [{CENTRAL_OUTBOUND_MANAGEMENT_ADDITIONAL_ORIGINS:'https://unapproved.example.org'},
    {CENTRAL_OUTBOUND_MANAGEMENT_EXECUTION_ORIGIN:'https://andrewbaeten.nl'},
    {CENTRAL_OUTBOUND_MANAGEMENT_PRODUCTION_ORIGIN:'https://andrewbaeten.nl'}])
    assert.throws(()=>outboundManagement({...owner,...patch},true,pilot),/already approved exact/);

});

test('production management requires a separate exact origin pin and preserves default denial',()=>{
  const pilot=outboundPilot(env,true,primary,null);
  const origin='https://owner-production.example.org';
  const base={...env,CENTRAL_OUTBOUND_CHATGPT_CLIENT_ID:'https://chatgpt.com/oauth/client.json',
    CENTRAL_OUTBOUND_MANAGEMENT_READ_ENABLED:'true',CENTRAL_OUTBOUND_MANAGEMENT_EXECUTION_ENABLED:'true',
    CENTRAL_OUTBOUND_MANAGEMENT_EXECUTION_ORIGIN:origin};
  assert.throws(()=>outboundManagement(base,true,pilot));
  const opted={...base,CENTRAL_OUTBOUND_MANAGEMENT_PRODUCTION_ORIGIN:origin};
  assert.equal(outboundManagement(opted,true,pilot).productionOrigin,origin);
  assert.equal(outboundManagement(opted,true,pilot).executionWrite,false);
  for(const value of ['https://other.example.org',origin+'/', 'https://*.example.org','https://test.vroomrijscholen.nl'])
    assert.throws(()=>outboundManagement({...opted,CENTRAL_OUTBOUND_MANAGEMENT_PRODUCTION_ORIGIN:value},true,pilot));
  assert.throws(()=>outboundManagement({...opted,CENTRAL_OUTBOUND_MANAGEMENT_EXECUTION_ENABLED:'false'},true,pilot));
  assert.throws(()=>outboundManagement(opted,false,pilot));
});
