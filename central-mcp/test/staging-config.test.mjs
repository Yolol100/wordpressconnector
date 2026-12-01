import test from 'node:test';
import assert from 'node:assert/strict';
import {isStagingMode, stagingRegistry, stagingAuth, STAGING} from '../staging-config.mjs';
const productionD1 = '10000000-1111-4222-8333-444444444444';
const productionKv = 'a'.repeat(32);
const productionClient = 'FixtureProductionClient';
const env = {
  CENTRAL_STAGING_D1_ID:'20000000-1111-4222-8333-444444444444',
  CENTRAL_STAGING_KV_ID:'b'.repeat(32),
  CENTRAL_STAGING_GITHUB_CLIENT_ID:'FixtureStagingClient',
  CENTRAL_STAGING_GITHUB_USER_ID:'123456789',
};
test('only known modes resolve; typo never selects production', () => {
  assert.equal(isStagingMode('staging'),true);
  assert.throws(()=>isStagingMode(undefined,true), /previews/);
  assert.throws(()=>isStagingMode('staging',true), /previews/);
  for(const mode of [undefined,'production','development']) assert.equal(isStagingMode(mode),false);
  for(const mode of ['',null,'stagng','preview']) assert.throws(()=>isStagingMode(mode), /Unsupported/);
});
test('staging D1 must exist explicitly and must not reference production', () => {
  assert.equal(stagingRegistry(env,productionD1),env.CENTRAL_STAGING_D1_ID);
  for(const id of [undefined,'',productionD1,'registry-name','x'.repeat(36)]) {
    assert.throws(()=>stagingRegistry({...env,CENTRAL_STAGING_D1_ID:id},productionD1), /unsafe staging reference/);
  }
});
test('staging OAuth requires distinct KV and OAuth client, exact user ID and stage secret name', () => {
  assert.deepEqual(stagingAuth(env,productionKv,productionClient),{
    kvId:env.CENTRAL_STAGING_KV_ID,clientId:env.CENTRAL_STAGING_GITHUB_CLIENT_ID,userId:env.CENTRAL_STAGING_GITHUB_USER_ID});
  for(const override of [
    {CENTRAL_STAGING_KV_ID:productionKv.toUpperCase()},
    {CENTRAL_STAGING_KV_ID:undefined},
    {CENTRAL_STAGING_GITHUB_CLIENT_ID:productionClient},
    {CENTRAL_STAGING_GITHUB_CLIENT_ID:''},
    {CENTRAL_STAGING_GITHUB_USER_ID:'0'},
    {CENTRAL_STAGING_GITHUB_USER_ID:undefined},
  ]) assert.throws(()=>stagingAuth({...env,...override},productionKv,productionClient),/unsafe staging reference/);
  assert.equal(STAGING.secretName,'central-auth-staging-github-oauth-secret');
  assert.ok(STAGING.authName.endsWith('-staging'));
  assert.ok(STAGING.resourceName.endsWith('-staging'));
});
