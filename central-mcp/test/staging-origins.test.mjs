import test from 'node:test';
import assert from 'node:assert/strict';
import {approvedOrigins,approvedOrigin} from '../src/staging-origins.mjs';
import {privateVpcStaging} from '../staging-config.mjs';
const a='https://first.example.com',b='https://second.example.com';
const list=JSON.stringify([a,b]);
test('staging origin policy admits only exact privately configured addresses',()=>{
  const origins=approvedOrigins(undefined,list);
  assert.deepEqual(origins,[a,b]);assert.ok(Object.isFrozen(origins));
  assert.equal(approvedOrigin(a,origins),a);
  assert.equal(approvedOrigin(b,origins),b);
  for(const other of ['https://live.example.com',a+'/',a+':443',null,undefined])
    assert.throws(()=>approvedOrigin(other,origins));
  assert.deepEqual(approvedOrigins(a,undefined,true),[a]);
});
test('multi-origin mode is explicit, staging-only and rejects ambiguous/noncanonical config',()=>{
  for(const value of ['null','{}','[]',JSON.stringify([a]),JSON.stringify([a,a]),JSON.stringify([a,b+'/']),JSON.stringify([a,'http://second.example.com']),JSON.stringify([a,'https://127.0.0.1'])])
    assert.throws(()=>approvedOrigins(undefined,value));
  assert.throws(()=>approvedOrigins(a,list));
  assert.throws(()=>approvedOrigins(undefined,list,true));
  const env={
    CENTRAL_STAGING_PRIVATE_VPC_ENABLED:'true',
    CENTRAL_STAGING_WORDPRESS_ORIGINS:list,
    CENTRAL_STAGING_PRIVATE_SECRET_STORE_ID:'a'.repeat(32),
    CENTRAL_STAGING_PRIVATE_VAULT_SECRET_NAME:'fixture-vault',
    CENTRAL_STAGING_PRIVATE_EGRESS_SECRET_NAME:'fixture-egress',
    CENTRAL_STAGING_ENROLLMENT_SECRET_NAME:'fixture-enrollment',
    CENTRAL_STAGING_PRIVATE_VPC_SERVICE_ID:'12345678-1234-4123-8123-123456789abc',
    CENTRAL_STAGING_ENROLLMENT_CLIENT_ID:'fixture-client-id',
  };
  assert.deepEqual(privateVpcStaging(env,true).origins,[a,b]);
  assert.throws(()=>privateVpcStaging(env,false));
  const managed={...env,CENTRAL_STAGING_MANAGED_READ_ENABLED:'true',CENTRAL_STAGING_MANAGED_READ_RETIRED_CLIENT_ID:'fixture-retired-client'};
  assert.equal(privateVpcStaging(managed,true).profile,'managed-read');
  assert.equal(privateVpcStaging(managed,true).retired,'fixture-retired-client');
  assert.deepEqual(privateVpcStaging(managed,true).origins,[a,b]);
  assert.throws(()=>privateVpcStaging(managed,false));
  assert.throws(()=>privateVpcStaging({...managed,CENTRAL_STAGING_PRIVATE_VPC_ENABLED:'false'},true));
  assert.throws(()=>privateVpcStaging({...managed,CENTRAL_STAGING_MANAGED_READ_RETIRED_CLIENT_ID:env.CENTRAL_STAGING_ENROLLMENT_CLIENT_ID},true));
  assert.throws(()=>privateVpcStaging({...managed,CENTRAL_STAGING_MANAGED_READ_ENABLED:'false'},true));
});
