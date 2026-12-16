import test from 'node:test';
import assert from 'node:assert/strict';
import {MANAGED_READ,readProfile,matchesReadEnvironment} from '../src/native-read-profile.mjs';
import {createPrivateEnrollment} from '../src/pairing-challenge.mjs';
import {normalizeEgressCall} from '../src/private-vpc-wordpress.mjs';
import {nativeReadBody} from '../src/site-read-broker.mjs';
import {STAGING} from '../staging-config.mjs';

test('managed registration is an independent read-only profile with actual environment reporting',()=>{
  const p=readProfile(MANAGED_READ);
  for(const legacy of [readProfile(),readProfile('production-read')]){
    assert.notEqual(p.client,legacy.client);
    assert.notEqual(p.wpRedirect,legacy.wpRedirect);
    assert.notEqual(p.centralRedirect,legacy.centralRedirect);
  }
  for(const actual of ['local','development','staging','production'])assert.ok(matchesReadEnvironment(p.environment,actual));
  for(const actual of [null,undefined,'managed-read','unknown',1,{}])assert.equal(matchesReadEnvironment(p.environment,actual),false);
  assert.equal(matchesReadEnvironment('staging','production'),false);
  assert.equal(matchesReadEnvironment('production','staging'),false);
});

test('managed private enrollment rejects app tokens, unknown origins and profile substitution before any registry read',async()=>{
  const origin='https://approved.example.com';
  let client='ordinary-app-client',touches=0;
  const env={SITE_ENROLLMENT_ENABLED:'1',DEPLOYMENT_MODE:'staging',TENANT_ID:STAGING.tenant,SITE_ENROLLMENT_PROFILE:MANAGED_READ,
    SITE_ENROLLMENT_ORIGIN:origin,SITE_ENROLLMENT_CLIENT_ID:'managed-browser-client',
    MCP_SERVER_URL:STAGING.resource,AUTH_SERVER_URL:STAGING.issuer,
    AUTH_SERVER:{validateToken:async()=>({audience:STAGING.resource,clientId:client,userId:'123456',props:{tenantId:STAGING.tenant,userId:'123456'},scope:['sites:read']})},
    REGISTRY:{prepare(){touches++;throw Error('Unexpected registry access');},batch(){touches++;throw Error('Unexpected registry access');}},
    SITE_READ_BROKER:{fetch(){touches++;throw Error('Unexpected private broker access');}}};
  const e=createPrivateEnrollment(env);
  const token='fixture-token-not-real-123456789';
  await assert.rejects(e.reserve(token,{origin,profile:MANAGED_READ}));
  client='managed-browser-client';
  await assert.rejects(e.reserve(token,{origin:'https://other.example.com',profile:MANAGED_READ}));
  await assert.rejects(e.reserve(token,{origin,profile:'staging'}));
  await assert.rejects(e.reserve(token,{origin}));
  assert.equal(touches,0);
  assert.throws(()=>createPrivateEnrollment({...env,SITE_ENROLLMENT_CLIENT_ID:undefined}));
});

test('managed egress envelope requires its own profile and accepts only the existing read actions',()=>{
  const origin='https://approved.example.com';
  const payload={op:'read',body:nativeReadBody('connector.discover','12345678-1234-4123-8123-123456789abc'),bearer:'A'.repeat(43),profile:MANAGED_READ};
  assert.equal(normalizeEgressCall(payload,origin,MANAGED_READ).target.origin,origin);
  assert.throws(()=>normalizeEgressCall({...payload,profile:'staging'},origin,MANAGED_READ));
  assert.throws(()=>normalizeEgressCall(payload,origin,'staging'));
  assert.throws(()=>normalizeEgressCall({...payload,body:nativeReadBody('post.update','12345678-1234-4123-8123-123456789abc')},origin,MANAGED_READ));
});
