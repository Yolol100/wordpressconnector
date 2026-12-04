import { OAuthResourceServer, insufficientScope } from '@cloudflare/workers-oauth-provider';
import { McpServer } from '@modelcontextprotocol/server';
import { createMcpHandler, getMcpAuthContext } from 'agents/mcp/server';
import { env as bindings, WorkerEntrypoint } from 'cloudflare:workers';
import { z } from 'zod';
import { AccessDenied, READ_ACTIONS, isIdentifier } from './site-policy.mjs';
import { loadAuthorizedSitesPage, loadAuthorizedSiteRead } from './registry.mjs';
import { executeDelegatedRead } from './read-delegation.mjs';
import { createPrivateEnrollment } from './pairing-challenge.mjs';
import {STAGING,CONFIGURATION_PATH} from '../staging-config.mjs';
import { delegateDraftTitle, draftTitleAvailable } from './draft-title-delegation.mjs';
import { delegateDirectDraftTitle, directDraftTitleAvailable } from './direct-draft-title-delegation.mjs';

import { delegateManagement, managementAvailable, delegateDirectManagement, directManagementAvailable } from './management-delegation.mjs';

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
      description:'Open the existing Webactueel WordPress Connector browser setup for an already approved staging site. Returns a fixed URL; the user must sign in and independently grant WordPress read access in the browser. Does not enroll, approve or modify a site.',
      annotations:{readOnlyHint:true,destructiveHint:false,idempotentHint:true,openWorldHint:false},
      inputSchema:{},
    },async (_input,context)=>{
      try{
        const actor=requestActor(context);
        if(actor.tenantId!==STAGING.tenant||!/^[1-9][0-9]{2,19}$/.test(actor.subject))return toolFailure();
        return toolResponse({configuration_url:STAGING.issuer+CONFIGURATION_PATH,access:'read-only',status:'requires-browser-admin-consent'});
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

  if (draftTitleAvailable(bindings)) {
    server.registerTool('wordpress_draft_title_preview', {
      description: 'Prepare a title change for one already approved unpublished WordPress post. Reserves an expiring intent; does not modify WordPress.',
      annotations: {readOnlyHint: false, destructiveHint: false, idempotentHint: false, openWorldHint: false},
      inputSchema: { site_id: z.string().min(3).max(80), post_id: z.number().int().positive(),
        request_id: z.string().min(12).max(80), title: z.string().min(1).max(160) },
    }, async (input, context) => {
      try {
        return toolResponse(await delegateDraftTitle(bindings, requestActor(context), {...input, mode:'preview'}));
      } catch {
        return toolFailure();
      }
    });
    server.registerTool('wordpress_draft_title_apply', {
      description: 'Apply one independently approved unpublished WordPress post title change. Use the same request ID as the preview. Never publishes. Never retry an unverified result automatically.',
      annotations: {readOnlyHint: false, destructiveHint: false, idempotentHint: false, openWorldHint: false},
      inputSchema: { site_id: z.string().min(3).max(80), post_id: z.number().int().positive(),
        request_id: z.string().min(12).max(80), title: z.string().min(1).max(160) },
    }, async (input, context) => {
      try {
        return toolResponse(await delegateDraftTitle(bindings, requestActor(context), {...input, mode:'apply'}));
      } catch {
        return {isError:true, content:[{type:'text', text:'Draft update not verified. Do not retry automatically.'}]};
      }
    });
  }

  // Disabled in every checked-in deployment. These tools do not issue
  // scopes, create grants or approve edits; the private broker does not
  // accept arbitrary WordPress actions.
  if (managementAvailable(bindings)) {
    const inputSchema = {
      site_id: z.string().min(3).max(80),
      request_id: z.string().min(12).max(80),
      capability: z.enum(['file_text','elementor_heading','woocommerce_draft_name']),
      target: z.union([
        z.strictObject({path:z.string().min(1).max(220)}),
        z.strictObject({post_id:z.number().int().positive(),element_id:z.string().min(3).max(80)}),
        z.strictObject({product_id:z.number().int().positive()}),
      ]),
      value: z.string().max(16384),
    };
    server.registerTool('wordpress_management_preview', {
      description: 'Prepare an independently authorized staging-only change: one existing CSS/TXT/Markdown file, one existing draft Elementor heading, or one draft simple WooCommerce product name. Returns exact original and proposed values. Does not change WordPress; approval must occur outside MCP.',
      annotations: {readOnlyHint:false,destructiveHint:false,idempotentHint:false,openWorldHint:false},
      inputSchema,
    }, async (input,context)=>{
      try{return toolResponse(await delegateManagement(bindings,requestActor(context),{...input,mode:'preview'}));}
      catch{return toolFailure();}
    });
    server.registerTool('wordpress_management_apply', {
      description: 'Apply exactly one separately owner-approved staging change using the identical preview request ID, capability, target and value. Verify via independent readback. Never publishes, runs code, changes payments or retries an uncertain outcome. Restoration requires a fresh preview and owner approval.',
      annotations: {readOnlyHint:false,destructiveHint:false,idempotentHint:false,openWorldHint:false},
      inputSchema,
    },async (input,context)=>{
      try{return toolResponse(await delegateManagement(bindings,requestActor(context),{...input,mode:'apply'}));}
      catch{return {isError:true,content:[{type:'text',text:'Management write not verified. Do not retry automatically.'}]};}
    });
  }

  if (directDraftTitleAvailable(bindings)) {
    server.registerTool('wordpress_draft_title_direct', {
      description: 'Change the title of one existing unpublished post covered by a current standing administrator grant. Performs automatic backup, state check, write and independent readback through the private native port. Never publishes. Generate a stable unique request ID; do not retry an unverified outcome.',
      annotations: {readOnlyHint: false, destructiveHint: true, idempotentHint: false, openWorldHint: false},
      inputSchema: {site_id: z.string().min(3).max(80),post_id:z.number().int().positive(),
        request_id:z.string().min(12).max(80),title:z.string().min(1).max(160)},
    }, async (input, context) => {
      try {
        return toolResponse(await delegateDirectDraftTitle(bindings, requestActor(context), input));
      } catch {
        return {isError:true,content:[{type:'text',text:'Direct draft update unavailable or unverified. Do not retry automatically.'}]};
      }
    });
  }

  if (directManagementAvailable(bindings)) {
    server.registerTool('wordpress_management_direct', {
      description: 'Make one routine change under an existing exact, revocable standing website-owner grant: an approved existing CSS/TXT/Markdown file, a draft Elementor heading, or a simple draft WooCommerce product name. Automatically verifies recovery preparation, current state, native write and readback. Never publishes, executes arbitrary code or changes payments. Do not retry an unverified outcome.',
      annotations: {readOnlyHint:false,destructiveHint:true,idempotentHint:false,openWorldHint:false},
      inputSchema: {
        site_id:z.string().min(3).max(80),request_id:z.string().min(12).max(80),
        capability:z.enum(['file_text','elementor_heading','woocommerce_draft_name']),
        target:z.union([
          z.strictObject({path:z.string().min(1).max(220)}),
          z.strictObject({post_id:z.number().int().positive(),element_id:z.string().min(3).max(80)}),
          z.strictObject({product_id:z.number().int().positive()}),
        ]),
        value:z.string().max(16384),
      },
    },async(input,context)=>{
      try{return toolResponse(await delegateDirectManagement(bindings,requestActor(context),input));}
      catch{return {isError:true,content:[{type:'text',text:'Direct management unavailable or unverified. Do not retry automatically.'}]};}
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

export {ManagedSiteRead,PrivateSiteReadVault} from "./managed-private-vpc-worker.mjs";
