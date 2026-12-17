import {
  AuthorizationError,
  OAuthError,
  OAuthAuthorizationServer,
  authorizationErrorRedirect,
} from '@cloudflare/workers-oauth-provider';
import {env as workerBindings, WorkerEntrypoint} from 'cloudflare:workers';
import {
  loadLoginConfig, newPkceVerifier, githubAuthorizeUrl, verifiedGithubPrincipal,
  READ_SCOPE,
} from './github-identity.mjs';
import {readConsentForm} from './consent-form.mjs';
import {createOutboundFirstBrowser,firstBrowserPaths,firstBrowserReady,outboundConsentOrigin,outboundConsentContext} from './outbound-first-browser.mjs';
import {createEnrollmentController,enrollmentPaths} from './wordpress-enrollment.mjs';
import {CONFIGURATION_PATH,configurationRequest,configurationPage} from './site-configuration.mjs';
import {boundedJson} from '../../src/site-read-broker.mjs';
import {STAGING} from '../../staging-config.mjs';
import {hostingResourcePolicy} from './hosting-resource-policy.mjs';
import {directTitleOAuthPolicy} from './direct-title-oauth-policy.mjs';
import {leadscannerReviewOAuthPolicy,LEADSCANNER_REVIEW_SCOPE} from './leadscanner-review-oauth-policy.mjs';
import {isRetiredEnrollmentClient} from './enrollment-client-retirement.mjs';

const hostingPolicy=hostingResourcePolicy(workerBindings);
const resourcePolicy=leadscannerReviewOAuthPolicy(workerBindings,directTitleOAuthPolicy(workerBindings,hostingPolicy));

const provider = new OAuthAuthorizationServer({
  issuer: workerBindings.ISSUER,
  ...resourcePolicy.options,
  clientIdMetadataDocumentEnabled: true,
  clientRegistrationEndpoint: '/oauth/register',
  // Browser enrollment is temporary, not another persistent MCP client.
  // Limit only the exact separately registered staging client, including
  // direct token exchanges; all existing app grants retain their defaults.
  tokenExchangeCallback({env,clientId,subjectClientId,grantType,scope,requestedScope,resource}){
    if(!resourcePolicy.exchange({clientId,subjectClientId,grantType,scope,requestedScope,resource}) ||
        (hostingPolicy.enabled&&(!resourcePolicy.accept({resource,scope,clientId})||!resourcePolicy.accept({resource,scope:requestedScope,clientId})))){
      throw new OAuthError('invalid_scope',{description:'Resource scope unavailable'});
    }
    if(isRetiredEnrollmentClient(env,clientId)||isRetiredEnrollmentClient(env,subjectClientId)){
      throw new OAuthError('invalid_grant',{description:'Enrollment grant unavailable'});
    }
    const first=env?.OUTBOUND_FIRST_BROWSER_CLIENT_ID;
    if(typeof first==='string'&&first&&(clientId===first||subjectClientId===first)){
      if(!firstBrowserReady(env)||grantType!=='authorization_code'||clientId!==first||subjectClientId!==first||
        resource!==STAGING.resource||!Array.isArray(scope)||scope.length!==1||scope[0]!==READ_SCOPE||
        !Array.isArray(requestedScope)||requestedScope.length!==1||requestedScope[0]!==READ_SCOPE){
        throw new OAuthError('invalid_grant',{description:'Enrollment grant unavailable'});
      }
      return {accessTokenTTL:300,refreshTokenTTL:0};
    }
    const reviewClient=env?.LEADSCANNER_REVIEW_CLIENT_ID;
    if(typeof reviewClient==='string'&&reviewClient&&
      (clientId===reviewClient||subjectClientId===reviewClient)){
      if(env.LEADSCANNER_REVIEW_ENABLED!=='1'||grantType!=='authorization_code'||
        clientId!==reviewClient||subjectClientId!==reviewClient||resource!==STAGING.resource||
        !Array.isArray(scope)||scope.length!==2||!scope.includes(READ_SCOPE)||!scope.includes(LEADSCANNER_REVIEW_SCOPE)||
        !Array.isArray(requestedScope)||requestedScope.length!==2||!requestedScope.includes(READ_SCOPE)||!requestedScope.includes(LEADSCANNER_REVIEW_SCOPE)){
        throw new OAuthError('invalid_grant',{description:'Commercial review grant unavailable'});
      }
      return {accessTokenTTL:300,refreshTokenTTL:0};
    }
    const dedicated=env?.SITE_ENROLLMENT_CLIENT_ID;
    if(typeof dedicated!=='string'||!dedicated||(clientId!==dedicated&&subjectClientId!==dedicated))return;
    if(env.SITE_ENROLLMENT_ENABLED!=='1'||env.DEPLOYMENT_MODE!=='staging'||
        env.ISSUER!==STAGING.issuer||env.MCP_SERVER_URL!==STAGING.resource||env.TENANT_ID!==STAGING.tenant||
        grantType!=='authorization_code'||clientId!==dedicated||subjectClientId!==dedicated||resource!==STAGING.resource||
        !Array.isArray(scope)||scope.length!==1||scope[0]!==READ_SCOPE||
        !Array.isArray(requestedScope)||requestedScope.length!==1||requestedScope[0]!==READ_SCOPE){
      throw new OAuthError('invalid_grant',{description:'Enrollment grant unavailable'});
    }
    return {accessTokenTTL:300,refreshTokenTTL:0};
  },
});

function escapeHtml(value) {
  return String(value ?? '').replace(/[&<>"']/g, c => ({
    '&':'&amp;', '<':'&lt;', '>':'&gt;', '"':'&quot;', "'":'&#39;',
  })[c]);
}

function consentPage(details, authRequest, handle,site,purpose) {
  const name = escapeHtml(details.clientName || details.clientId || 'MCP client');
  const host = escapeHtml(details.redirectHost || 'unknown');
  const scopes = authRequest.scope.map(escapeHtml).join(', ');
  return [
    '<!doctype html><html lang="en"><head><meta charset="utf-8">',
    '<meta name="viewport" content="width=device-width,initial-scale=1">',
    '<title>Authorize Webactueel MCP</title></head><body>',
    '<main><h1>Approve access to Webactueel</h1>',
    '<p>Client: <strong>', name, '</strong></p>',
    '<p>Access is returned to: <strong>', host, '</strong></p>',
    '<p>Requested permissions: <strong>', scopes, '</strong></p>',
    ...(site?(purpose==='management'?['<p>Sign in as the owner of the exact site: <strong>',escapeHtml(site),'</strong></p>','<p>This read-only identity token does not grant writes. A separate site-specific confirmation follows after login.</p>']:['<p>Connect this exact WordPress site (read only): <strong>',escapeHtml(site),'</strong></p>','<p>The independent WordPress administrator authorization and signed site proof are still required. No content or write access.</p>']):['<p>This signs you in with GitHub. It does not approve any website or hosting order.</p>']),
    ...(authRequest.scope.some(scope=>['sites:files-text:direct','sites:elementor-heading:direct','sites:woocommerce-draft-name:direct'].includes(scope))?['<p>Direct management requires separate revocable standing website-owner grants for the specific approved files, draft headings or draft product names. No arbitrary code or publication access.</p>']:[]),
    ...(authRequest.scope.includes('sites:draft-title:direct')?['<p>Direct draft-title editing requires a separate, revocable website-owner grant for each approved post. It never publishes or grants other write access.</p>']:[]),
    ...(authRequest.scope.includes('sites:file-canary')?['<p>Allows requesting a single disposable staging text-file test only. The independently signed WordPress owner approval is required before dispatch. Does not grant any general file editing permission.</p>']:[]),
    ...(authRequest.scope.includes('sites:management-read')?['<p>Allows bounded native inventory reads only after separate website-owner authorization. No general content, file or write permission.</p>']:[]),
    ...(authRequest.scope.includes('sites:management-write')?['<p>Allows confirmed title/tagline updates only with separate active site and owner write permission. No general filesystem or option access.</p>']:[]),
    ...(authRequest.scope.includes('sites:management-execution')?['<p>Allows domain-scoped previews and signed native connector.batch jobs only after the exact WordPress administrator has separately approved each action. Every mutation must pass the native Runner policy, fingerprint check and recovery contract. General execution remains disabled unless the staging feature flags are enabled.</p>']:[]),
    ...(authRequest.scope.includes('sites:management-sensitive')?['<p>Allows access to sensitive action classes only where the local WordPress owner grant and the site-side sensitive-data policy also permit them. User, customer, order and other sensitive records are not enabled by this OAuth scope alone.</p>']:[]),
    ...(authRequest.scope.includes('sites:management-system-updates')?['<p>Allows system-update action classes only with separate site-side update policy, explicit owner selection and per-action confirmation. It does not enable production deployment or bypass WordPress capabilities.</p>']:[]),
    ...(authRequest.scope.includes(LEADSCANNER_REVIEW_SCOPE)?['<p>Allows the Webactueel owner to review an evidence-backed potential service fit for a verified business. It does not grant WordPress access, CRM write permission, or permission to contact a business.</p>']:[]),
    '<form method="post" action="/authorize">',
    '<input type="hidden" name="handle" value="', escapeHtml(handle), '">',
    '<button type="submit" name="decision" value="approve">Approve and sign in with GitHub</button>',
    '<button type="submit" name="decision" value="deny">Deny</button>',
    '</form></main></body></html>',
  ].join('');
}

function firstBrowserAuthorization(r,env) {
  if(isRetiredEnrollmentClient(env,r.clientId))return false;
  const redirect=STAGING.issuer+firstBrowserPaths.callback;
  const browser=r.clientId===env.OUTBOUND_FIRST_BROWSER_CLIENT_ID;
  if(!browser&&r.redirectUri!==redirect)return true;
  return browser&&r.redirectUri===redirect&&firstBrowserReady(env)&&r.resource===STAGING.resource&&
    Array.isArray(r.scope)&&r.scope.length===1&&r.scope[0]===READ_SCOPE;
}

async function consent(request, env) {
  const oauth = provider.getOAuthApi(env);
  if (request.method === 'GET') {
    const authRequest = await oauth.parseAuthRequest(request);
    if(!firstBrowserAuthorization(authRequest,env)||!resourcePolicy.accept(authRequest))return new Response('Resource scope unavailable',{status:400});
    const context=authRequest.clientId===env.OUTBOUND_FIRST_BROWSER_CLIENT_ID?await outboundConsentContext(env,request,authRequest.state):undefined;
    const details = await oauth.describeConsent(authRequest);
    const begun = await oauth.beginConsent(authRequest);
    const headers = new Headers(begun.headers);
    headers.set('Content-Type', 'text/html; charset=utf-8');
    headers.set('Referrer-Policy', 'no-referrer');
    return new Response(consentPage(details, authRequest, begun.handle,context?.origin,context?.purpose), {
      status: 200, headers,
    });
  }
  const form = await readConsentForm(request);
  if (form.status !== 200) return new Response('Invalid consent request', {status: form.status});
  const {handle, decision} = form;
  if (decision === 'deny') {
    const denied = await oauth.denyConsent(request, handle);
    return new Response(null, {status: 302, headers: denied.headers});
  }
  const approved = await oauth.approveConsent(request, handle);
  if(!firstBrowserAuthorization(approved.request,env)||!resourcePolicy.accept(approved.request))return new Response('Resource scope unavailable',{status:400});
  if(approved.request.clientId===env.OUTBOUND_FIRST_BROWSER_CLIENT_ID)await outboundConsentOrigin(env,request,approved.request.state);
  const verifier = newPkceVerifier();
  const pending = await oauth.beginUpstream(approved.request, {
    data: {verifier},
    headers: approved.headers,
  });
  const authUrl = await githubAuthorizeUrl(await loadLoginConfig(env), pending.state, verifier);
  pending.headers.set('Location', authUrl);
  return new Response(null, {status: 302, headers: pending.headers});
}

async function finishGithub(request, env) {
  if (request.method !== 'GET') return new Response('Method not allowed', {status: 405});
  const oauth = provider.getOAuthApi(env);
  const pending = await oauth.finishUpstream(request);
  const original = pending.request;
  if(original.clientId===env.OUTBOUND_FIRST_BROWSER_CLIENT_ID)await outboundConsentOrigin(env,request,original.state);
  if(!firstBrowserAuthorization(original,env))return new Response(null,{status:400});
  if(!resourcePolicy.accept(original)){
    pending.headers.set('Location', authorizationErrorRedirect(original, 'access_denied'));
    return new Response(null, {status:302,headers:pending.headers});
  }
  const url = new URL(request.url);
  const code = url.searchParams.get('code');
  if (url.searchParams.has('error') || !code) {
    pending.headers.set('Location', authorizationErrorRedirect(original, 'access_denied'));
    return new Response(null, {status: 302, headers: pending.headers});
  }
  let principal;
  try {
    principal = await verifiedGithubPrincipal(await loadLoginConfig(env), code, pending.data?.verifier);
  } catch {
    pending.headers.set('Location', authorizationErrorRedirect(original, 'access_denied'));
    return new Response(null, {status: 302, headers: pending.headers});
  }
  const {redirectTo} = await oauth.completeAuthorization({
    request: original,
    userId: principal.userId,
    metadata: {},
    scope: original.scope,
    props: {userId: principal.userId, tenantId: principal.tenantId},
  });
  pending.headers.set('Location', redirectTo);
  return new Response(null, {status: 302, headers: pending.headers});
}

export default class AuthServer extends WorkerEntrypoint {
  async fetch(request) {
    try {
      // Fail-closed even for discovery when the operator has not installed
      // the encrypted GitHub OAuth credentials, or if the KV binding is absent.
      await loadLoginConfig(this.env);
      const path = new URL(request.url).pathname;
      if (path === '/authorize') return await consent(request, this.env);
      if (path === '/callback') return await finishGithub(request, this.env);
      if (Object.values(firstBrowserPaths).includes(path)) {
        const env=this.env;
        return createOutboundFirstBrowser({env, exchangeCentral:async fields=>{
          const tokenRequest=new Request(env.ISSUER+'/oauth/token',{method:'POST',
            headers:{'content-type':'application/x-www-form-urlencoded','cache-control':'no-store'},body:new URLSearchParams(fields)});
          const response=await provider.fetch(tokenRequest,env,this.ctx);
          if(response.status!==200||response.redirected)throw new Error('Temporary setup token unavailable');
          return boundedJson(response,8192);
        },validateCentral:token=>provider.validateToken(env.MCP_SERVER_URL,token,env)}).fetch(request);
      }
      if (enrollmentPaths.includes(path)) {
        // Do not make a generic HTTP bridge to the private enrollment RPC.
        // Only this same-issuer browser flow can invoke the named binding.
        if(this.env.SITE_ENROLLMENT_ENABLED!=='1'){
          if(path===CONFIGURATION_PATH&&this.env.DEPLOYMENT_MODE==='staging'&&this.env.ISSUER===STAGING.issuer&&configurationRequest(request))
            return configurationPage(['GET','POST'].includes(request.method)?503:405);
          return new Response(null,{status:404,headers:{'cache-control':'no-store'}});
        }
        const env=this.env;
        const tokenForm=fields=>new Request(env.ISSUER+'/oauth/token',{method:'POST',
          headers:{'content-type':'application/x-www-form-urlencoded','cache-control':'no-store'},body:new URLSearchParams(fields)});
        const controller=await createEnrollmentController({env,
          exchangeCentral:async fields=>{
            const result=await provider.fetch(tokenForm(fields),env,this.ctx);
            if(result.status!==200||result.redirected)throw new Error('Central token exchange failed');
            return boundedJson(result,16384);
          },
          validateCentral:token=>provider.validateToken(env.MCP_SERVER_URL,token,env),
          revokeCentral:async(token,hint)=>{
            const result=await provider.fetch(tokenForm({token,token_type_hint:hint,client_id:env.SITE_ENROLLMENT_CLIENT_ID}),env,this.ctx);
            if(result.status!==200)throw new Error('Central temporary token revocation failed');
          }});
        return await controller.fetch(request);
      }
      return await provider.fetch(request, this.env, this.ctx);
    } catch (error) {
      if (error instanceof AuthorizationError) {
        if (error.redirectTo) return Response.redirect(error.redirectTo, 302);
        return new Response('Authorization request invalid', {status: 400});
      }
      // No sensitive error messages, tokens or personally identifying data.
      return new Response('Authorization unavailable', {status: 503});
    }
  }

  async validateToken(resource, token) {
    await loadLoginConfig(this.env);
    if(!resourcePolicy.options.resources.includes(resource))return null;
    const claims=await provider.validateToken(resource, token, this.env);
    if(claims?.clientId&&claims.clientId===this.env.OUTBOUND_FIRST_BROWSER_CLIENT_ID&&!firstBrowserReady(this.env))return null;
    if(!claims||claims.audience!==resource||
      isRetiredEnrollmentClient(this.env,claims.clientId)||!resourcePolicy.accept({resource,scope:claims.scope,clientId:claims.clientId}))return null;
    return claims;
  }
}
