import test from 'node:test';
import assert from 'node:assert/strict';
import {STAGING} from '../staging-config.mjs';
import {hostingResourcePolicy,HOSTING_STAGING_RESOURCE} from '../auth/src/hosting-resource-policy.mjs';
const base={DEPLOYMENT_MODE:'staging',ISSUER:STAGING.issuer,MCP_SERVER_URL:STAGING.resource,TENANT_ID:STAGING.tenant};
const enabled={...base,HMP_ENABLE_HOSTING_RESOURCE:'true',HMP_HOSTING_RESOURCE:HOSTING_STAGING_RESOURCE};
test('hosting disabled preserves WordPress-only configuration and default behavior',()=>{
  const p=hostingResourcePolicy(base);
  assert.deepEqual(p.options,{resources:[STAGING.resource],scopesSupported:['sites:read','offline_access']});
  assert.equal(p.enabled,false);
  assert.equal(p.accept({resource:STAGING.resource,scope:['sites:read']}),true);
  assert.equal(p.accept({resource:HOSTING_STAGING_RESOURCE,scope:['hosting:read']}),false);
});
test('enabled staging has distinct resource and preserves default and legacy WordPress audience',()=>{
  const p=hostingResourcePolicy(enabled);
  assert.equal(HOSTING_STAGING_RESOURCE,STAGING.issuer.replace('webactueel-central-auth-staging.','webactueel-hostinger-mcp-staging.')+'/mcp');
  assert.deepEqual(p.options.resources,[STAGING.resource,HOSTING_STAGING_RESOURCE]);
  assert.equal(p.options.defaultResource,STAGING.resource);
  assert.equal(p.options.legacyGrantResource,STAGING.resource);
  assert.equal(p.accept({resource:STAGING.resource,scope:['sites:read','offline_access']}),true);
  assert.equal(p.accept({resource:HOSTING_STAGING_RESOURCE,scope:['hosting:read','offline_access']}),true);
  assert.equal(p.accept({resource:HOSTING_STAGING_RESOURCE,scope:['hosting:read']}),true);
});
test('rejects cross-audience, mixed scope, downscope without hosting read, and arbitrary destinations',()=>{
  const p=hostingResourcePolicy(enabled);
  for(const request of [
    {resource:STAGING.resource,scope:['hosting:read']},
    {resource:HOSTING_STAGING_RESOURCE,scope:['sites:read']},
    {resource:HOSTING_STAGING_RESOURCE,scope:['hosting:read','sites:read']},
    {resource:HOSTING_STAGING_RESOURCE,scope:['hosting:read','hosting:write']},
    {resource:HOSTING_STAGING_RESOURCE,scope:['offline_access']},
    {resource:HOSTING_STAGING_RESOURCE,scope:[]},
    {resource:HOSTING_STAGING_RESOURCE,scope:'hosting:read'},
    {resource:'https://other.example.test/mcp',scope:['hosting:read']},
  ])assert.equal(p.accept(request),false);
});
test('cannot enable hosting in production, another tenant, or a different staging resource',()=>{
  for(const patch of [{DEPLOYMENT_MODE:'production'},{ISSUER:'https://other.example.test'},{TENANT_ID:'other-tenant'},{MCP_SERVER_URL:'https://other.example.test/mcp'},{HMP_HOSTING_RESOURCE:'https://other.example.test/mcp'},{HMP_ENABLE_HOSTING_RESOURCE:'1'}])assert.throws(()=>hostingResourcePolicy({...enabled,...patch}));
});
