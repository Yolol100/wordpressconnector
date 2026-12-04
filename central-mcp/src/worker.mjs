import { OAuthResourceServer, insufficientScope } from '@cloudflare/workers-oauth-provider';
import { createMcpHandler, getMcpAuthContext } from 'agents/mcp/server';
import { env as bindings, WorkerEntrypoint } from 'cloudflare:workers';
import { AccessDenied } from './site-policy.mjs';
import { createCentralServer } from './central-server.mjs';
import { createPrivateEnrollment } from './pairing-challenge.mjs';

const READ_SCOPE = 'sites:read';

function requestActor(context) {
  // These fields are populated only by a validated OAuth resource-server token.
  const scopes = context?.http?.authInfo?.scopes;
  const props = getMcpAuthContext()?.props;
  if (!Array.isArray(scopes) || !scopes.includes(READ_SCOPE) ||
      !props || typeof props !== 'object') {
    throw new AccessDenied('Missing authenticated site-read identity');
  }
  return {
    verified: true,
    tenantId: props.tenantId,
    subject: props.userId,
    scopes,
  };
}

function createServer() {
  return createCentralServer({registry: bindings.REGISTRY, broker: bindings.SITE_READ_BROKER, requestActor});
}


/**
 * Named private service entrypoint on this same Worker, not an HTTP route
 * or MCP tool. Bind ONLY from the accepted owner-consent controller.
 * Both methods independently validate the central token; the broker sees
 * only the exact challenge digest and never sees that token.
 */
export class SiteEnrollment extends WorkerEntrypoint {
  fetch() { return new Response(null,{status:404,headers:{'cache-control':'no-store'}}); }

  async reserve(accessToken,input) {
    return createPrivateEnrollment(this.env).reserve(accessToken,input);
  }

  async complete(accessToken,input) {
    return createPrivateEnrollment(this.env).complete(accessToken,input);
  }
}

const handler = createMcpHandler(createServer, {
  route: '/mcp',
  corsOptions: false,
  legacy: 'reject',
});

export default new OAuthResourceServer({
  resourceMetadata: {
    resource: bindings.MCP_SERVER_URL,
    authorization_servers: [bindings.AUTH_SERVER_URL],
  },
  requiredScopes: [READ_SCOPE],
  validateToken: (env) => env.AUTH_SERVER.validateToken,
  handler: {
    fetch(request, env, context) {
      if (!context.auth?.scope?.includes(READ_SCOPE)) {
        return insufficientScope(context.auth, [READ_SCOPE]);
      }
      return handler(request, env, context);
    },
  },
});
