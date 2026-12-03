import { OAuthResourceServer, insufficientScope } from '@cloudflare/workers-oauth-provider';
import { McpServer } from '@modelcontextprotocol/server';
import { createMcpHandler, getMcpAuthContext } from 'agents/mcp/server';
import { env as bindings, WorkerEntrypoint } from 'cloudflare:workers';
import { z } from 'zod';
import { AccessDenied, authorizeSiteRead, READ_ACTIONS } from './site-policy.mjs';
import { loadAuthorizedSites } from './registry.mjs';
import { executeDelegatedRead } from './read-delegation.mjs';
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

function toolResponse(payload) {
  return { content: [{type: 'text', text: JSON.stringify(payload)}] };
}

function toolFailure() {
  // Do not disclose WordPress identifiers or other tenants on failures.
  return { isError: true, content: [{type: 'text', text: 'This site is unavailable or access was denied.'}] };
}

function createServer() {
  const server = new McpServer({name: 'Webactueel Central WordPress', version: '0.1.0'});

  server.registerTool('wordpress_sites_list', {
    description: 'List the WordPress websites explicitly approved for the signed-in user. No access is granted by installation alone.',
    annotations: {readOnlyHint: true, destructiveHint: false, idempotentHint: true, openWorldHint: false},
    inputSchema: {},
  }, async (_args, context) => {
    try {
      const sites = await loadAuthorizedSites(bindings.REGISTRY, requestActor(context));
      return toolResponse({sites});
    } catch {
      return toolFailure();
    }
  });

  server.registerTool('wordpress_site_read_plan', {
    description: 'Prepare a read-only inspection plan for a site already in your approved list. This does not contact or modify WordPress.',
    annotations: {readOnlyHint: true, destructiveHint: false, idempotentHint: true, openWorldHint: false},
    inputSchema: {
      site_id: z.string().min(3).max(80),
      action: z.enum(READ_ACTIONS),
    },
  }, async ({site_id, action}, context) => {
    try {
      const actor = requestActor(context);
      const sites = await loadAuthorizedSites(bindings.REGISTRY, actor);
      const chosen = sites.find(site => site.site_id === site_id);
      if (!chosen) throw new AccessDenied();
      // Re-check the site on every call. Future dispatch must perform
      // the same check again with the current registry and WordPress rights.
      const selected = [{
        id: chosen.site_id,
        tenantId: actor.tenantId,
        origin: chosen.site_url,
        label: chosen.label,
        status: 'active',
        originVerified: true,
        grants: {[actor.subject]: {read: true}},
      }];
      const plan = authorizeSiteRead(actor, selected, site_id, action);
      return toolResponse({plan, executed: false});
    } catch {
      return toolFailure();
    }
  });

  // No deployment config binds this service yet. A verified broker and site
  // pairing must be accepted separately before this tool becomes available.
  if (typeof bindings.SITE_READ_BROKER?.fetch === 'function') {
    server.registerTool('wordpress_site_read_execute', {
      description: 'Execute one approved, empty-payload WordPress read through the private site delegation service. Never modifies WordPress.',
      annotations: {readOnlyHint: true, destructiveHint: false, idempotentHint: true, openWorldHint: false},
      inputSchema: {
        site_id: z.string().min(3).max(80),
        action: z.enum(READ_ACTIONS),
      },
    }, async ({site_id, action}, context) => {
      try {
        const result = await executeDelegatedRead(bindings.REGISTRY,
          bindings.SITE_READ_BROKER, requestActor(context), site_id, action);
        return toolResponse(result);
      } catch {
        return toolFailure();
      }
    });
  }

  return server;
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
