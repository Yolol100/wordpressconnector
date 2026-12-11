import {readProfile} from './native-read-profile.mjs';
import { OAuthResourceServer, insufficientScope } from '@cloudflare/workers-oauth-provider';
import { McpServer } from '@modelcontextprotocol/server';
import { createMcpHandler, getMcpAuthContext } from 'agents/mcp/server';
import { env as bindings, WorkerEntrypoint } from 'cloudflare:workers';
import { z } from 'zod';
import { AccessDenied, READ_ACTIONS, isIdentifier } from './site-policy.mjs';
import { loadAuthorizedSitesPage, loadAuthorizedSiteRead } from './registry.mjs';
import { executeDelegatedRead } from './read-delegation.mjs';
import { createPrivateEnrollment } from './pairing-challenge.mjs';
import { outboundReady, isOutboundReadRoute, handleOutboundReadHttp, queueTool } from './outbound-read-http.mjs';
import { createPrivateOutboundFirstSetup } from './outbound-first-approval.mjs';
import {STAGING} from '../staging-config.mjs';

const READ_SCOPE = 'sites:read';
const selected=readProfile(bindings.SITE_ENROLLMENT_PROFILE);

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
    description: 'List up to 100 WordPress websites explicitly approved for the signed-in user. If next_cursor is returned, pass it as cursor to get the next page. No access is granted by installation alone.',
    annotations: {readOnlyHint: true, destructiveHint: false, idempotentHint: true, openWorldHint: false},
    inputSchema: {
      cursor: z.string().refine(isIdentifier).optional().describe('Next cursor from the preceding page; omit for the first page.'),
    },
  }, async ({cursor}, context) => {
    try {
      const page = await loadAuthorizedSitesPage(bindings.REGISTRY, requestActor(context), cursor);
      return toolResponse(page);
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
      const {plan} = await loadAuthorizedSiteRead(bindings.REGISTRY, actor, site_id, action);
      return toolResponse({plan, executed: false});
    } catch {
      return toolFailure();
    }
  });

  // Fixed first-party browser entry, offered by the SAME app. This is not
  // an OAuth token, automatic enrollment or an app reconfiguration API.
  if(bindings.SITE_ENROLLMENT_ENABLED==='1'&&bindings.MCP_SERVER_URL===STAGING.resource&&
      bindings.AUTH_SERVER_URL===STAGING.issuer&&typeof bindings.SITE_READ_BROKER?.fetch==='function'&&
      typeof bindings.AUTH_SERVER?.validateToken==='function'){
    server.registerTool('wordpress_site_configuration',{
      description:'Open the existing Webactueel WordPress Connector browser setup for an already approved WordPress site. Returns a fixed URL; the user must sign in and independently grant WordPress read access in the browser. Does not enroll, approve or modify a site.',
      annotations:{readOnlyHint:true,destructiveHint:false,idempotentHint:true,openWorldHint:false},
      inputSchema:{},
    },async (_input,context)=>{
      try{
        const actor=requestActor(context);
        if(actor.tenantId!==STAGING.tenant||!/^[1-9][0-9]{2,19}$/.test(actor.subject))return toolFailure();
        return toolResponse({configuration_url:STAGING.issuer+selected.configure,access:'read-only',status:'requires-browser-admin-consent'});
      }catch{return toolFailure();}
    });
  }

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

  if (outboundReady(bindings)) {
    server.registerTool('wordpress_site_identity_read_queued', {
      description: 'Queue an approved read of the WordPress site identity. Poll using the returned job_id. It never changes WordPress, and cannot read posts, files or plugins.',
      annotations: {readOnlyHint:true,destructiveHint:false,idempotentHint:false,openWorldHint:false},
      inputSchema: {site_id:z.string().min(3).max(80),job_id:z.string().regex(/^[a-f0-9]{32}$/).optional()},
    },async ({site_id,job_id},context)=>{
      try{return toolResponse(await queueTool(bindings,requestActor(context),site_id,job_id));}
      catch{return toolFailure();}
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

// Bind separately from a reviewed, private browser controller only.
export class OutboundFirstSetup extends WorkerEntrypoint {
  fetch() { return new Response(null,{status:404,headers:{'cache-control':'no-store'}}); }
  async prepare(accessToken) { return createPrivateOutboundFirstSetup(this.env).prepare(accessToken); }
  async complete(accessToken,proof) { return createPrivateOutboundFirstSetup(this.env).complete(accessToken,proof); }
}

const handler = createMcpHandler(createServer, {
  route: '/mcp',
  corsOptions: false,
  legacy: 'reject',
});

const oauthResource = new OAuthResourceServer({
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

export default {
  fetch(request,env,context) {
    if(isOutboundReadRoute(request))return handleOutboundReadHttp(request,env);
    return oauthResource.fetch(request,env,context);
  },
};

export {ManagedSiteRead,PrivateSiteReadVault} from "./managed-private-vpc-worker.mjs";
