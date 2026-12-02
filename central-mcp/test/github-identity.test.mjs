import test from 'node:test';
import assert from 'node:assert/strict';
import {webcrypto} from 'node:crypto';
import {
  loginConfig, loadLoginConfig, newPkceVerifier, githubAuthorizeUrl, verifiedGithubPrincipal,
} from '../auth/src/github-identity.mjs';

const env = {
  ISSUER: 'https://webactueel-central-auth.andrew-baeten.workers.dev',
  MCP_SERVER_URL: 'https://webactueel-central-mcp.andrew-baeten.workers.dev/mcp',
  GITHUB_CLIENT_ID: 'Ov23liExampleClient01',
  GITHUB_CLIENT_SECRET: 'this-is-a-test-secret-not-real',
  GITHUB_ALLOWED_USER_ID: '22932777',
  TENANT_ID: 'team-webactueel',
  OAUTH_KV: {get(){}, put(){}},
};
const config = loginConfig(env);
const verifier = '0'.repeat(64);

function jsonResponse(data, init = {}) {
  return new Response(JSON.stringify(data), {headers:{'content-type':'application/json'}, ...init});
}

function mockFetch(id=22932777, token='gho_test_user_token_1234567890') {
  const calls=[];
  async function fetchFn(url, options) {
    calls.push({url, options});
    if (url.endsWith('/access_token')) {
      return jsonResponse({access_token:token,token_type:'bearer'});
    }
    if (url === 'https://api.github.com/user') {
      return jsonResponse({id});
    }
    throw Error('Unexpected destination');
  }
  return {fetchFn,calls};
}

test('OAuth configuration fails closed when missing credentials, KV, tenant, URL, identity', () => {
  const invalid = [
    {...env, GITHUB_CLIENT_SECRET:''},
    {...env, GITHUB_ALLOWED_USER_ID:'someone-else'},
    {...env, TENANT_ID:'../wrong'},
    {...env, OAUTH_KV:null},
    {...env, ISSUER:'https://attacker.example'},
    {...env, MCP_SERVER_URL:'http://localhost/mcp'},
    {...env, GITHUB_CLIENT_ID:'?'},
  ];
  for(const candidate of invalid) assert.throws(() => loginConfig(candidate), /unavailable/);
  assert.equal(config.callback, env.ISSUER + '/callback');
});

test('GitHub authorization URL is exact, PKCE-S256, and has minimal scope', async () => {
  const state='very-long-nonce-for-browser-bound-state-123';
  const url = new URL(await githubAuthorizeUrl(config, state, verifier, webcrypto));
  assert.equal(url.origin,'https://github.com');
  assert.equal(url.pathname,'/login/oauth/authorize');
  assert.equal(url.searchParams.get('client_id'),env.GITHUB_CLIENT_ID);
  assert.equal(url.searchParams.get('redirect_uri'),config.callback);
  assert.equal(url.searchParams.get('code_challenge_method'),'S256');
  assert.equal(url.searchParams.get('code_challenge').length,43);
  assert.equal(url.searchParams.get('state'),state);
  assert.equal(url.searchParams.get('scope'),'read:user');
});

test('PKCE verifier uses cryptographically random 32 bytes', async () => {
  const a=newPkceVerifier(webcrypto), b=newPkceVerifier(webcrypto);
  assert.match(a,/^[a-f0-9]{64}$/);
  assert.notEqual(a,b);
  await assert.rejects(githubAuthorizeUrl(config,'invalid',verifier,webcrypto),/unavailable/);
});

test('GitHub user comes from token-protected API and never leaves user token in props', async () => {
  const {fetchFn,calls} = mockFetch();
  const principal=await verifiedGithubPrincipal(config,'authcode-abcdefgh',verifier,fetchFn);
  assert.deepEqual(principal,{userId:'22932777',tenantId:'team-webactueel'});
  assert.equal(calls.length,2);
  assert.equal(calls[0].options.redirect,'manual');
  assert.equal(calls[1].options.redirect,'manual');
  assert.equal(calls[0].url,'https://github.com/login/oauth/access_token');
  assert.equal(calls[0].options.body.get('code_verifier'),verifier);
  assert.equal(calls[1].url,'https://api.github.com/user');
  assert.match(calls[1].options.headers.Authorization,/^Bearer gho_/);
  assert.ok(!JSON.stringify(principal).includes('gho_'));
});

test('Wrong GitHub identity and missing codes are rejected', async () => {
  await assert.rejects(verifiedGithubPrincipal(config,'authcode-abcdefgh',verifier,mockFetch(222333444).fetchFn),/unavailable/);
  await assert.rejects(verifiedGithubPrincipal(config,'../../etc',verifier,mockFetch().fetchFn),/unavailable/);
  await assert.rejects(verifiedGithubPrincipal(config,'authcode-abcdefgh','x',mockFetch().fetchFn),/unavailable/);
});

test('Malformed API responses and missing bearer token fail closed', async () => {
  await assert.rejects(verifiedGithubPrincipal(config,'authcode-abcdefgh',verifier,mockFetch(22932777,'short').fetchFn),/unavailable/);
  const fetchFn=async()=>new Response('Unauthorized', {status:401});
  await assert.rejects(verifiedGithubPrincipal(config,'authcode-abcdefgh',verifier,fetchFn),/unavailable/);
  const huge=async()=>new Response('x'.repeat(20000), {headers:{'content-type':'application/json'}});
  await assert.rejects(verifiedGithubPrincipal(config,'authcode-abcdefgh',verifier,huge),/unavailable/);
});


test('Cloudflare Secrets Store binding loads only inside Worker and fails closed', async () => {
  const storedSecret = 'test-only-value-that-must-not-leak';
  const valid = {...env, GITHUB_CLIENT_SECRET: {async get() { return storedSecret; }}};
  const config = await loadLoginConfig(valid);
  assert.equal(config.clientSecret, storedSecret);
  await assert.rejects(loadLoginConfig(env), /unavailable/);
  await assert.rejects(loadLoginConfig({...env, GITHUB_CLIENT_SECRET: null}), /unavailable/);
  await assert.rejects(loadLoginConfig({...env, GITHUB_CLIENT_SECRET: {async get() { throw new Error('internal secret details'); }}}), /unavailable/);
  await assert.rejects(loadLoginConfig({...env, GITHUB_CLIENT_SECRET: {async get() { return 'short'; }}}), /unavailable/);
});


test('provider responses are limited by bytes, not decoded character count', async () => {
  let calls = 0;
  const fetchFn = async () => {
    calls++;
    return calls === 1
      ? jsonResponse({access_token:'gho_test_user_token_1234567890', token_type:'bearer', padding:'\u20ac'.repeat(8000)})
      : jsonResponse({id:22932777});
  };
  await assert.rejects(verifiedGithubPrincipal(config,'authcode-abcdefgh',verifier,fetchFn), /unavailable/);
  assert.equal(calls, 1);
});

test('stops and cancels a response that exceeds the streaming byte limit', async () => {
  let chunks = 0;
  let cancelled = false;
  const stream = new ReadableStream({
    pull(controller) {
      if (chunks === 8) { controller.close(); return; }
      chunks++;
      controller.enqueue(new Uint8Array(8192).fill(32));
    },
    cancel() { cancelled = true; },
  });
  const fetchFn = async () => new Response(stream, {headers:{'content-type':'application/json'}});
  await assert.rejects(verifiedGithubPrincipal(config,'authcode-abcdefgh',verifier,fetchFn), /unavailable/);
  assert.equal(cancelled, true);
  assert.ok(chunks < 8);
});

test('rejects invalid status, redirects, declared size, MIME and response shape', async () => {
  const valid = {access_token:'gho_test_user_token_1234567890',token_type:'bearer'};
  const redirected = jsonResponse(valid);
  Object.defineProperty(redirected, 'redirected', {value:true});
  const candidates = [
    jsonResponse(valid, {status:201}),
    redirected,
    new Response(null, {status:302, headers:{location:'https://example.com/redirect'}}),
    jsonResponse(valid, {headers:{'content-type':'application/json','content-length':'20000'}}),
    jsonResponse(valid, {headers:{'content-type':'application/json','content-length':'unknown'}}),
    jsonResponse(valid, {headers:{'content-type':'text/html'}}),
    jsonResponse(null),
    jsonResponse([]),
    jsonResponse({...valid,token_type:42}),
    new Response(new Uint8Array([0xff, 0xfe]), {headers:{'content-type':'application/json'}}),
  ];
  for (const response of candidates) {
    let calls = 0;
    await assert.rejects(verifiedGithubPrincipal(config,'authcode-abcdefgh',verifier,async () => {
      calls++;
      return response;
    }), /unavailable/);
    assert.equal(calls, 1);
  }
});

test('accepts valid JSON at the exact byte limit with a JSON media type', async () => {
  const token = 'gho_test_user_token_1234567890';
  const json = JSON.stringify({access_token:token, token_type:'bearer'});
  let calls = 0;
  const principal = await verifiedGithubPrincipal(config,'authcode-abcdefgh',verifier,async () => {
    calls++;
    if (calls === 1) {
      return new Response(json.padEnd(16384, ' '), {
        headers:{'content-type':'application/json; charset=utf-8','content-length':'16384'},
      });
    }
    return jsonResponse({id:22932777}, {headers:{'content-type':'application/vnd.github+json'}});
  });
  assert.equal(principal.userId, '22932777');
  assert.equal(calls, 2);
});

test('staging OAuth requires exact staging mode, origin pair and tenant', () => {
  const stage = {...env, DEPLOYMENT_MODE:'staging',
    ISSUER:'https://webactueel-central-auth-staging.andrew-baeten.workers.dev',
    MCP_SERVER_URL:'https://webactueel-central-mcp-staging.andrew-baeten.workers.dev/mcp',
    TENANT_ID:'team-webactueel-staging'};
  assert.equal(loginConfig(stage).callback, stage.ISSUER + '/callback');
  for (const candidate of [
    {...stage, DEPLOYMENT_MODE:'production'},
    {...stage, DEPLOYMENT_MODE:undefined},
    {...stage, ISSUER:env.ISSUER},
    {...stage, MCP_SERVER_URL:env.MCP_SERVER_URL},
    {...stage, TENANT_ID:env.TENANT_ID},
    {...stage, ISSUER:stage.ISSUER+'/'},
    {...env, DEPLOYMENT_MODE:'stagng'},
    {...env, TENANT_ID:stage.TENANT_ID},
  ]) assert.throws(() => loginConfig(candidate), /unavailable/);
});

test('provider deadline rejects a stalled fetch and cancels a late token response', {timeout: 2000}, async t => {
  const abort = new AbortController();
  t.mock.method(AbortSignal, 'timeout', ms => {
    assert.equal(ms, 8000);
    return abort.signal;
  });
  let calls = 0;
  let deliver;
  let cancelled = false;
  const fetchFn = async (_url, options) => {
    calls++;
    assert.equal(options.signal, abort.signal);
    return new Promise(resolve => {
      deliver = resolve;
      setImmediate(() => abort.abort());
    });
  };
  await assert.rejects(verifiedGithubPrincipal(config,'authcode-abcdefgh',verifier,fetchFn), /unavailable/);
  const late = new ReadableStream({cancel() { cancelled = true; }});
  deliver(new Response(late, {headers:{'content-type':'application/json'}}));
  await new Promise(resolve => setImmediate(resolve));
  assert.equal(cancelled, true);
  assert.equal(calls, 1, 'no late user lookup');
});

test('provider deadline bounds a stalled token body even when cancellation never settles', {timeout: 2000}, async t => {
  const abort = new AbortController();
  t.mock.method(AbortSignal, 'timeout', () => abort.signal);
  let calls = 0;
  let cancelled = false;
  const stream = new ReadableStream({
    pull() {
      setImmediate(() => abort.abort());
      return new Promise(() => {});
    },
    cancel() {
      cancelled = true;
      return new Promise(() => {});
    },
  });
  await assert.rejects(verifiedGithubPrincipal(config,'authcode-abcdefgh',verifier,async () => {
    calls++;
    return new Response(stream, {headers:{'content-type':'application/json'}});
  }), /unavailable/);
  assert.equal(cancelled, true);
  assert.equal(calls, 1, 'no user lookup after aborted token exchange');
  assert.equal(stream.locked, false);
});

test('provider deadline rejects a stalled user body without producing a principal', {timeout: 2000}, async t => {
  const tokenAbort = new AbortController();
  const userAbort = new AbortController();
  const signals = [tokenAbort.signal, userAbort.signal];
  t.mock.method(AbortSignal, 'timeout', () => signals.shift());
  let calls = 0;
  let cancelled = false;
  const stream = new ReadableStream({
    pull() {
      setImmediate(() => userAbort.abort());
      return new Promise(() => {});
    },
    cancel() { cancelled = true; },
  });
  await assert.rejects(verifiedGithubPrincipal(config,'authcode-abcdefgh',verifier,async (_url, options) => {
    calls++;
    if (calls === 1) {
      assert.equal(options.signal, tokenAbort.signal);
      return jsonResponse({access_token:'gho_test_user_token_1234567890', token_type:'bearer'});
    }
    assert.equal(options.signal, userAbort.signal);
    return new Response(stream, {headers:{'content-type':'application/json'}});
  }), /unavailable/);
  assert.equal(calls, 2);
  assert.equal(cancelled, true);
  assert.equal(stream.locked, false);
});
