// Portable resource server: no Worker bindings, D1 service, cloud account or provider SDK.
// The caller MUST supply an independently accepted OAuth token validator. This
// module cannot issue tokens or infer an identity from MCP arguments/headers.
import { createMcpHandler } from '@modelcontextprotocol/server';
import { createCentralServer } from './central-server.mjs';
import { assertReadPrincipal, canonicalSiteOrigin, isIdentifier } from './site-policy.mjs';

const SCOPE = 'sites:read';
const MAX_BODY = 16384;
const TOKEN = /^[A-Za-z0-9._~+\/-]{20,4096}={0,2}$/;

function configOrigin(value) {
  const origin = canonicalSiteOrigin(value);
  if (value !== origin) throw new Error('Canonical HTTPS origin required');
  return origin;
}
function noStore(body, status = 200, headers = {}) {
  return Response.json(body, {status, headers: {'cache-control': 'no-store', ...headers}});
}
function tokenPrincipal(claims, {issuer, resource, tenantId}, now) {
  // The validator authenticates signature/introspection, issuer, client and
  // revocation. Independently enforce exact, resource-specific claims here.
  if (!claims || claims.active !== true || claims.iss !== issuer ||
      claims.aud !== resource || claims.tenant_id !== tenantId ||
      claims.provider !== 'github' || !isIdentifier(claims.sub) ||
      !/^[1-9][0-9]{2,19}$/.test(claims.sub) ||
      !Number.isSafeInteger(now) || now <= 0 || !Number.isSafeInteger(claims.exp) || claims.exp <= now ||
      !Array.isArray(claims.scopes) || !claims.scopes.includes(SCOPE) ||
      typeof claims.client_id !== 'string' || !claims.client_id || claims.client_id.length > 2048) {
    throw new Error('Access denied');
  }
  return Object.freeze(assertReadPrincipal({
    verified: true, tenantId, subject: claims.sub, scopes: Object.freeze([SCOPE]),
  }));
}

export function createPortableResource({origin, issuer, tenantId, registry, validateToken, broker, now = () => Math.floor(Date.now() / 1000)} = {}) {
  origin = configOrigin(origin);
  issuer = configOrigin(issuer);
  if (!isIdentifier(tenantId) || !registry || typeof registry.prepare !== 'function' ||
      typeof validateToken !== 'function' || typeof now !== 'function' ||
      (broker !== undefined && typeof broker?.fetch !== 'function')) {
    throw new Error('Missing trusted portable resource dependencies');
  }
  const resource = origin + '/mcp';
  const metadata = origin + '/.well-known/oauth-protected-resource/mcp';
  const expectedHost = new URL(origin).host;
  const challenge = 'Bearer resource_metadata="' + metadata + '", scope="' + SCOPE + '"';
  return Object.freeze({
    async fetch(request) {
      if (!(request instanceof Request)) return noStore({error: 'invalid_request'}, 400);
      // Never trust forwarded headers, a user-selected origin, or browser cookies.
      const url = new URL(request.url);
      const host = request.headers.get('host');
      const browserOrigin = request.headers.get('origin');
      if (url.origin !== origin || url.search || url.hash ||
          (host !== null && host !== expectedHost) ||
          (browserOrigin !== null && browserOrigin !== origin) ||
          request.headers.has('cookie')) return noStore({error: 'invalid_request'}, 400);
      if (request.url === metadata && request.method === 'GET') {
        return noStore({resource, authorization_servers: [issuer], scopes_supported: [SCOPE], bearer_methods_supported: ['header']});
      }
      if (request.url !== resource) return noStore({error: 'not_found'}, 404);
      if (request.method !== 'POST') return noStore({error: 'method_not_allowed'}, 405, {allow: 'POST'});
      const auth = request.headers.get('authorization') || '';
      const token = auth.startsWith('Bearer ') ? auth.slice(7) : '';
      if (!TOKEN.test(token)) return noStore({error: 'invalid_token'}, 401, {'www-authenticate': challenge});
      if (!/^application\/json(?:\s*;|$)/i.test(request.headers.get('content-type') || '')) {
        return noStore({error: 'unsupported_media_type'}, 415);
      }
      let actor;
      let expiry;
      const ctl = new AbortController();
      let timer;
      let rejectCancelled;
      const cancelled = new Promise((_, reject) => { rejectCancelled = reject; });
      const stop = () => { ctl.abort(); rejectCancelled(new Error('Cancelled')); };
      request.signal.addEventListener('abort', stop, {once: true});
      try {
        if (request.signal.aborted) throw new Error('Cancelled');
        const deadline = new Promise((_, reject) => {
          timer = setTimeout(() => { ctl.abort(); reject(new Error('Timeout')); }, 3000);
        });
        const claims = await Promise.race([Promise.resolve().then(() => {
          ctl.signal.throwIfAborted();
          return validateToken({token, resource, issuer, signal: ctl.signal});
        }), deadline, cancelled]);
        ctl.signal.throwIfAborted();
        actor = tokenPrincipal(claims, {resource, issuer, tenantId}, now());
        expiry = claims.exp;
      } catch {
        return noStore({error: 'invalid_token'}, 401, {'www-authenticate': challenge});
      } finally {
        clearTimeout(timer);
        request.signal.removeEventListener('abort', stop);
        ctl.abort();
      }
      // Fresh per-request server: verified actor is captured privately, never
      // accepted as a tool argument. The bearer is not passed to the broker.
      const handler = createMcpHandler(() => createCentralServer({
        registry, broker, requestActor: () => actor,
      }), {legacy: 'reject', responseMode: 'auto', maxRequestBodySize: MAX_BODY, maxSubscriptions: 0});
      try {
        const response = await handler.fetch(request);
        const currentTime = now();
        if (request.signal.aborted || !Number.isSafeInteger(currentTime) || currentTime >= expiry) {
          if (response.body) await response.body.cancel();
          return noStore({error: 'invalid_token'}, 401, {'www-authenticate': challenge});
        }
        // No subscription capability is registered. This stateless endpoint
        // serves discovery and bounded JSON tool results only.
        if (/text\/event-stream/i.test(response.headers.get('content-type') || '')) {
          if (response.body) await response.body.cancel();
          return noStore({error: 'unsupported_response'}, 400);
        }
        const headers = new Headers(response.headers);
        headers.set('cache-control', 'no-store');
        return new Response(response.body, {status: response.status, statusText: response.statusText, headers});
      } catch {
        return noStore({error: 'request_failed'}, 500);
      } finally {
        await handler.close();
      }
    },
  });
}
