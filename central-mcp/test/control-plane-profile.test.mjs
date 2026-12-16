import test from 'node:test';
import assert from 'node:assert/strict';
import {STAGING,PRODUCTION} from '../staging-config.mjs';
import {controlPlaneProfile,controlPlaneAudience,PRODUCTION_TENANT} from '../control-plane-profile.mjs';

test('staging and production resolve only their own immutable issuer, resource, tenant and enrollment profile',()=>{
  const staging={DEPLOYMENT_MODE:'staging',AUTH_SERVER_URL:STAGING.issuer,MCP_SERVER_URL:STAGING.resource,TENANT_ID:STAGING.tenant};
  const production={DEPLOYMENT_MODE:'production',ISSUER:PRODUCTION.issuer,MCP_SERVER_URL:PRODUCTION.resource,TENANT_ID:PRODUCTION_TENANT,SITE_ENROLLMENT_PROFILE:'production-read'};
  assert.deepEqual(controlPlaneProfile(staging),{mode:'staging',tenant:STAGING.tenant,issuer:STAGING.issuer,resource:STAGING.resource});
  assert.deepEqual(controlPlaneProfile(production),{mode:'production',tenant:PRODUCTION_TENANT,issuer:PRODUCTION.issuer,resource:PRODUCTION.resource});
  assert.equal(controlPlaneAudience(staging),new URL(STAGING.resource).origin);
  assert.equal(controlPlaneAudience(production),new URL(PRODUCTION.resource).origin);
  for(const invalid of [
    {...production,DEPLOYMENT_MODE:'staging'},
    {...production,ISSUER:STAGING.issuer},
    {...production,TENANT_ID:STAGING.tenant},
    {...production,SITE_ENROLLMENT_PROFILE:'managed-read'},
    {...staging,SITE_ENROLLMENT_PROFILE:'production-read'},
    {...staging,MCP_SERVER_URL:PRODUCTION.resource},
    {...staging,AUTH_SERVER_URL:PRODUCTION.issuer},
    {...staging,TENANT_ID:PRODUCTION_TENANT},
  ]) assert.equal(controlPlaneProfile(invalid),null);
  assert.equal(controlPlaneProfile({DEPLOYMENT_MODE:'production',MCP_SERVER_URL:PRODUCTION.resource}),null);
});
