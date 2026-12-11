import test from 'node:test';
import assert from 'node:assert/strict';
import {privateVpcForExistingApp,privateVpcStaging,STAGING} from '../staging-config.mjs';
import {readProfile,PRODUCTION_READ,profilePaths} from '../src/native-read-profile.mjs';
import {normalizeEgressCall} from '../src/private-vpc-wordpress.mjs';
import {NATIVE_MCP_PATH,wordpressAuthorizeUrl} from '../src/wordpress-oauth-contract.mjs';

const stageDb='11111111-2222-4333-8444-555555555555';
const publicDb='22222222-3333-4444-8555-666666666666';
const liveDb='33333333-4444-4555-8666-777777777777';
const origin='https://live.example.com';
const config={
  CENTRAL_LIVE_WORDPRESS_READ_ENABLED:'true',CENTRAL_STAGING_D1_ID:stageDb,
  CENTRAL_LIVE_WORDPRESS_D1_ID:liveDb,CENTRAL_LIVE_WORDPRESS_ORIGIN:origin,
  CENTRAL_LIVE_WORDPRESS_SECRET_STORE_ID:'7a6cddd59ea6486380347454d35f98f4',
  CENTRAL_LIVE_WORDPRESS_VAULT_SECRET_NAME:'central-wp-live-read-vault-fixture',CENTRAL_LIVE_WORDPRESS_EGRESS_SECRET_NAME:'central-wp-live-read-egress-fixture',
  CENTRAL_LIVE_WORDPRESS_ENROLLMENT_SECRET_NAME:'central-wp-live-read-enrollment-fixture',
  CENTRAL_LIVE_WORDPRESS_VPC_SERVICE_ID:'aaaabbbb-cccc-4ddd-8eee-ffff00001111',
  CENTRAL_LIVE_WORDPRESS_ENROLLMENT_CLIENT_ID:'FixtureLiveClient123',
  CENTRAL_STAGING_ENROLLMENT_CLIENT_ID:'FixtureOldClient123',
};
test('existing app production opt-in selects a dedicated registry and credential configuration without changing defaults',()=>{
  assert.equal(privateVpcForExistingApp({},true,publicDb),null);
  assert.equal(privateVpcForExistingApp({},false,publicDb),null);
  assert.equal(privateVpcForExistingApp(config,true,publicDb).profile,PRODUCTION_READ);
  assert.equal(privateVpcForExistingApp(config,true,publicDb).registryId,liveDb);
  const shared={...config,CENTRAL_STAGING_PRIVATE_SECRET_STORE_ID:config.CENTRAL_LIVE_WORDPRESS_SECRET_STORE_ID};
  const live=privateVpcForExistingApp(shared,true,publicDb);
  assert.equal(live.storeId,shared.CENTRAL_STAGING_PRIVATE_SECRET_STORE_ID);
  assert.equal(live.vault,config.CENTRAL_LIVE_WORDPRESS_VAULT_SECRET_NAME);
  assert.equal(live.egress,config.CENTRAL_LIVE_WORDPRESS_EGRESS_SECRET_NAME);
  assert.equal(live.enrollment,config.CENTRAL_LIVE_WORDPRESS_ENROLLMENT_SECRET_NAME);
  assert.equal(privateVpcForExistingApp(config,true,publicDb).retired,config.CENTRAL_STAGING_ENROLLMENT_CLIENT_ID);
  assert.throws(()=>privateVpcForExistingApp(config,false,publicDb));
  for(const [key,value] of [
    ['CENTRAL_LIVE_WORDPRESS_READ_ENABLED','1'],
    ['CENTRAL_LIVE_WORDPRESS_D1_ID',stageDb],['CENTRAL_LIVE_WORDPRESS_D1_ID',publicDb],
    ['CENTRAL_LIVE_WORDPRESS_ORIGIN',STAGING.issuer],['CENTRAL_LIVE_WORDPRESS_ORIGIN',origin+'/'],
    ['CENTRAL_STAGING_WORDPRESS_ORIGIN',origin],['CENTRAL_STAGING_PRIVATE_VPC_ENABLED','true'],
    ['CENTRAL_STAGING_HOSTING_RESOURCE_ENABLED','true'],
    ['CENTRAL_LIVE_WORDPRESS_SECRET_STORE_ID','invalid-store'],
    ['CENTRAL_STAGING_PRIVATE_VAULT_SECRET_NAME',config.CENTRAL_LIVE_WORDPRESS_VAULT_SECRET_NAME.toUpperCase()],
    ['CENTRAL_STAGING_ENROLLMENT_SECRET_NAME',config.CENTRAL_LIVE_WORDPRESS_EGRESS_SECRET_NAME],
    ['CENTRAL_LIVE_WORDPRESS_VAULT_SECRET_NAME',STAGING.secretName],
    ['CENTRAL_LIVE_WORDPRESS_VAULT_SECRET_NAME','central-wp-live-read-vault-'],
    ['CENTRAL_STAGING_PRIVATE_VPC_SERVICE_ID',config.CENTRAL_LIVE_WORDPRESS_VPC_SERVICE_ID],
    ['CENTRAL_LIVE_WORDPRESS_EGRESS_SECRET_NAME',config.CENTRAL_LIVE_WORDPRESS_VAULT_SECRET_NAME.toUpperCase()],
    ['CENTRAL_LIVE_WORDPRESS_ENROLLMENT_CLIENT_ID',config.CENTRAL_STAGING_ENROLLMENT_CLIENT_ID],
  ]) assert.throws(()=>privateVpcForExistingApp({...config,[key]:value},true,publicDb),key);
});
test('staging cannot bind production names or either GitHub login secret',()=>{
  const stage={
    CENTRAL_STAGING_PRIVATE_VPC_ENABLED:'true',
    CENTRAL_STAGING_WORDPRESS_ORIGIN:'https://staging.example.com',
    CENTRAL_STAGING_PRIVATE_SECRET_STORE_ID:config.CENTRAL_LIVE_WORDPRESS_SECRET_STORE_ID,
    CENTRAL_STAGING_PRIVATE_VAULT_SECRET_NAME:'fixture-staging-vault',
    CENTRAL_STAGING_PRIVATE_EGRESS_SECRET_NAME:'fixture-staging-egress',
    CENTRAL_STAGING_ENROLLMENT_SECRET_NAME:'fixture-staging-enrollment',
    CENTRAL_STAGING_PRIVATE_VPC_SERVICE_ID:'aaaabbbb-cccc-4ddd-8eee-ffff00002222',
    CENTRAL_STAGING_ENROLLMENT_CLIENT_ID:'FixtureOldClient123',
  };
  assert.equal(privateVpcStaging(stage,true).vault,stage.CENTRAL_STAGING_PRIVATE_VAULT_SECRET_NAME);
  for(const bad of [config.CENTRAL_LIVE_WORDPRESS_VAULT_SECRET_NAME.toUpperCase(),
    STAGING.secretName.toUpperCase(),'central-auth-github-oauth-secret',stage.CENTRAL_STAGING_PRIVATE_EGRESS_SECRET_NAME.toUpperCase()]){
    assert.throws(()=>privateVpcStaging({...stage,CENTRAL_STAGING_PRIVATE_VAULT_SECRET_NAME:bad},true));
  }
});
test('existing issuer pins distinct production callbacks, OAuth client and egress envelope',async()=>{
  const stage=readProfile(),live=readProfile(PRODUCTION_READ);
  assert.throws(()=>readProfile('production'));
  assert.equal(profilePaths(stage).some(path=>profilePaths(live).includes(path)),false);
  const target=new URL(await wordpressAuthorizeUrl(origin,'1'.repeat(64),'v'.repeat(43),PRODUCTION_READ));
  assert.equal(target.origin,origin);
  assert.equal(target.searchParams.get('redirect_uri'),STAGING.issuer+'/wordpress/production-callback');
  assert.equal(target.searchParams.get('client_id'),live.client);
  assert.equal(target.searchParams.get('scope'),'wpconnector:read');
  const op='token',bearer=null;
  const envelope=(client,redirect_uri,marker)=>({
    op,bearer,body:new URLSearchParams({client_id:client,redirect_uri,resource:origin+NATIVE_MCP_PATH,
      grant_type:'authorization_code',code:'x'.repeat(43),code_verifier:'v'.repeat(43)}).toString(),
    ...(marker?{profile:marker}:{}),
  });
  const body=envelope(live.client,live.wpRedirect,live.id);
  assert.match(normalizeEgressCall(body,origin,PRODUCTION_READ).target.href,/\/oauth\/token$/);
  for(const bad of [
    envelope(live.client,live.wpRedirect),envelope(stage.client,stage.wpRedirect,live.id),envelope(live.client,stage.wpRedirect,live.id),
  ])assert.throws(()=>normalizeEgressCall(bad,origin,PRODUCTION_READ));
  assert.throws(()=>normalizeEgressCall(body,origin,stage.id));
});
