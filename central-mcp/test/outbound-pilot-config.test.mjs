import {test} from 'node:test';
import assert from 'node:assert/strict';
import {outboundPilot} from '../outbound-pilot-config.mjs';

const primary='aaaaaaaa-aaaa-4aaa-aaaa-aaaaaaaaaaaa';
const env={
  CENTRAL_OUTBOUND_PILOT_ENABLED:'true', CENTRAL_OUTBOUND_SITE:'https://andrewbaeten.nl',
  CENTRAL_STAGING_D1_ID:'bbbbbbbb-bbbb-4bbb-bbbb-bbbbbbbbbbbb',
  CENTRAL_OUTBOUND_D1_ID:'cccccccc-cccc-4ccc-cccc-cccccccccccc',
  CENTRAL_OUTBOUND_SECRET_STORE_ID:'d'.repeat(32),
  CENTRAL_OUTBOUND_SIGNER_SECRET_NAME:'central-wp-outbound-signer-r1',
  CENTRAL_OUTBOUND_RESULT_SECRET_NAME:'central-wp-outbound-result-r1',
  CENTRAL_OUTBOUND_BROWSER_SECRET_NAME:'central-wp-outbound-browser-r1',
  CENTRAL_OUTBOUND_BROWSER_CLIENT_ID:'PilotBrowserClient01',
  CENTRAL_STAGING_GITHUB_USER_ID:'22932777',
  CENTRAL_OUTBOUND_SITE_PUBLIC_KEY:'A'.repeat(43),
  CENTRAL_OUTBOUND_SERVER_PUBLIC_KEY:'B'.repeat(42)+'A',
  CENTRAL_OUTBOUND_RATE_NAMESPACE:'87234123',
};

test('outbound pilot disabled by default with no live bindings',()=>{
  assert.equal(outboundPilot({},false,primary,null),null);
  assert.equal(outboundPilot({...env,CENTRAL_OUTBOUND_PILOT_ENABLED:'false'},true,primary,null),null);
});
test('outbound pilot uses an independent exact same-app profile',()=>{
  assert.equal(outboundPilot(env,true,primary,null).registry,env.CENTRAL_OUTBOUND_D1_ID);
  assert.throws(()=>outboundPilot(env,false,primary,null));
  assert.throws(()=>outboundPilot(env,true,primary,{service:'legacy'}));
  for(const patch of [
    {CENTRAL_OUTBOUND_SITE:'https://other.example'},{CENTRAL_STAGING_HOSTING_RESOURCE_ENABLED:'true'},
    {CENTRAL_OUTBOUND_D1_ID:primary.toUpperCase()},{CENTRAL_OUTBOUND_D1_ID:env.CENTRAL_STAGING_D1_ID},
    {CENTRAL_OUTBOUND_RESULT_SECRET_NAME:'central-auth-staging-github-oauth-secret'},
    {CENTRAL_STAGING_PRIVATE_VAULT_SECRET_NAME:env.CENTRAL_OUTBOUND_SIGNER_SECRET_NAME},
    {CENTRAL_LIVE_WORDPRESS_ENROLLMENT_CLIENT_ID:env.CENTRAL_OUTBOUND_BROWSER_CLIENT_ID},
    {CENTRAL_OUTBOUND_SERVER_PUBLIC_KEY:env.CENTRAL_OUTBOUND_SITE_PUBLIC_KEY},
    {CENTRAL_OUTBOUND_SITE_PUBLIC_KEY:'A'.repeat(42)+'B'},
  ]) assert.throws(()=>outboundPilot({...env,...patch},true,primary,null));
});
