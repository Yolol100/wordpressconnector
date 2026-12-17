import test from 'node:test';
import assert from 'node:assert/strict';
import {STAGING} from '../staging-config.mjs';
import {hostingResourcePolicy} from '../auth/src/hosting-resource-policy.mjs';
import {directTitleOAuthPolicy} from '../auth/src/direct-title-oauth-policy.mjs';
import {leadscannerReviewOAuthPolicy,LEADSCANNER_REVIEW_SCOPE} from '../auth/src/leadscanner-review-oauth-policy.mjs';

const CLIENT='https://webactueel-commercial-review-staging.andrew-baeten.workers.dev/oauth/client.json';
const baseEnv={
  DEPLOYMENT_MODE:'staging',
  ISSUER:STAGING.issuer,
  MCP_SERVER_URL:STAGING.resource,
  TENANT_ID:STAGING.tenant,
  SITE_ENROLLMENT_CLIENT_ID:"site-enrollment-client-12345",
};
const scopes=['sites:read',LEADSCANNER_REVIEW_SCOPE];
function policy(patch={}) {
  const env={...baseEnv,...patch};
  return leadscannerReviewOAuthPolicy(env,directTitleOAuthPolicy(env,hostingResourcePolicy(env)));
}

test('review capability is disabled by default and does not expand supported scopes',()=>{
  const p=policy();
  assert.equal(p.enabled,false);
  assert.ok(!p.options.scopesSupported.includes(LEADSCANNER_REVIEW_SCOPE));
  assert.equal(p.accept({resource:STAGING.resource,clientId:CLIENT,scope:scopes}),false);
});

test('enabled staging accepts only the dedicated client, exact audience and exact review scope',()=>{
  const p=policy({LEADSCANNER_REVIEW_ENABLED:'1',LEADSCANNER_REVIEW_CLIENT_ID:CLIENT});
  assert.ok(p.options.scopesSupported.includes(LEADSCANNER_REVIEW_SCOPE));
  assert.equal(p.accept({resource:STAGING.resource,clientId:CLIENT,scope:scopes}),true);
  for(const request of [
    {resource:STAGING.resource,clientId:'another-client',scope:scopes},
    {resource:'https://other.example.test/mcp',clientId:CLIENT,scope:scopes},
    {resource:STAGING.resource,clientId:CLIENT,scope:['sites:read']},
    {resource:STAGING.resource,clientId:CLIENT,scope:[LEADSCANNER_REVIEW_SCOPE]},
    {resource:STAGING.resource,clientId:CLIENT,scope:[...scopes,'offline_access']},
    {resource:STAGING.resource,clientId:CLIENT,scope:[...scopes,'sites:management-write']},
    {resource:STAGING.resource,clientId:CLIENT,scope:'sites:read leads:commercial-review'},
    {resource:STAGING.resource,clientId:'another-client',scope:'sites:read leads:commercial-review'},
  ]) assert.equal(p.accept(request),false);
});

test('only same-client authorization-code exchange is allowed; no refresh tokens',()=>{
  const p=policy({LEADSCANNER_REVIEW_ENABLED:'1',LEADSCANNER_REVIEW_CLIENT_ID:CLIENT});
  const args={clientId:CLIENT,subjectClientId:CLIENT,grantType:'authorization_code',
    scope:scopes,requestedScope:scopes,resource:STAGING.resource};
  assert.equal(p.exchange(args),true);
  for(const patch of [
    {grantType:'refresh_token'},
    {clientId:'other-client'},
    {subjectClientId:'other-client'},
    {resource:'https://other.example.test/mcp'},
    {requestedScope:['sites:read']},
    {scope:['sites:read','leads:commercial-review','offline_access']},
  ]) assert.equal(p.exchange({...args,...patch}),false);
});

test('review capability cannot be enabled outside the exact staging tenant',()=>{
  for(const patch of [
    {DEPLOYMENT_MODE:'production'},
    {ISSUER:'https://attacker.example'},
    {MCP_SERVER_URL:'https://attacker.example/mcp'},
    {TENANT_ID:'other-tenant'},
    {LEADSCANNER_REVIEW_ENABLED:'true',LEADSCANNER_REVIEW_CLIENT_ID:CLIENT},
    {LEADSCANNER_REVIEW_ENABLED:'1',LEADSCANNER_REVIEW_CLIENT_ID:'not-a-url'},
    {LEADSCANNER_REVIEW_ENABLED:'1',LEADSCANNER_REVIEW_CLIENT_ID:'https://review.example.test/client.json?next=evil'},
    {LEADSCANNER_REVIEW_ENABLED:'1',LEADSCANNER_REVIEW_CLIENT_ID:baseEnv.SITE_ENROLLMENT_CLIENT_ID},
  ]) assert.throws(()=>policy({LEADSCANNER_REVIEW_ENABLED:'1',LEADSCANNER_REVIEW_CLIENT_ID:CLIENT,...patch}));
  assert.throws(()=>policy({LEADSCANNER_REVIEW_CLIENT_ID:CLIENT}));
});

test('existing WordPress read policy remains unchanged when review is disabled',()=>{
  const p=policy();
  assert.equal(p.accept({resource:STAGING.resource,scope:['sites:read'],clientId:'wordpress-client'}),true);
  assert.equal(p.accept({resource:STAGING.resource,scope:['sites:read','offline_access'],clientId:'wordpress-client'}),true);
  assert.equal(p.accept({resource:STAGING.resource,scope:['sites:management-write'],clientId:'wordpress-client'}),false);
});
