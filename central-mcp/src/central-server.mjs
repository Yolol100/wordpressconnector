// The same tool surface for both resource transports; all policy remains in the registry/broker.
import { McpServer } from '@modelcontextprotocol/server';
import { z } from 'zod';
import { AccessDenied, READ_ACTIONS, isIdentifier } from './site-policy.mjs';
import { loadAuthorizedSitesPage, loadAuthorizedSitesByOrigin, loadAuthorizedSiteRead } from './registry.mjs';
import { executeDelegatedRead } from './read-delegation.mjs';

function toolResponse(payload) {
  return { content: [{type: 'text', text: JSON.stringify(payload)}] };
}

function toolFailure() {
  // Do not disclose WordPress identifiers or other tenants on failures.
  return { isError: true, content: [{type: 'text', text: 'This site is unavailable or access was denied.'}] };
}

export function createCentralServer({registry, broker, requestActor, profile}) {
  if (typeof requestActor !== 'function') throw new AccessDenied('Missing actor resolver');
  const server = new McpServer({name: 'Webactueel Central WordPress', version: '0.1.0'}, {
    instructions: 'A site may grant both reading and changes through a revocable site-specific owner grant. The sites:read scope and the site list alone do not establish whether writing is permitted. Use the available management preview before an authorized change; previews use the signed management queue and do not modify WordPress. The separate control-plane route uses GitHub PR/OIDC. OAuth scopes, the current site grant and WordPress policy are enforced for every operation.',
  });

  server.registerTool('wordpress_sites_list', {
    description: 'Find the exact approved WordPress website by its HTTPS root site_url when the user names a website. Without site_url, list up to 100 approved sites; pass next_cursor as cursor for the next page. Use only one of site_url or cursor. Installation alone grants no access. Returned access: read describes only site-identity read enrollment; it does not indicate whether separate central management or write grants are active. Verify those with the site-specific owner management screen and the appropriate management preview; never infer permission or denial from this listing.',
    annotations: {readOnlyHint: true, destructiveHint: false, idempotentHint: true, openWorldHint: false},
    _meta: {securitySchemes: [{type: 'oauth2', scopes: ['sites:read']}]},
    inputSchema: {
      cursor: z.string().refine(isIdentifier).optional().describe('Next cursor from the preceding page; omit for the first page.'),
      site_url: z.string().max(253).optional().describe('Exact HTTPS website root, without paths, query or credentials. Omit cursor.'),
    },
  }, async ({cursor, site_url}, context) => {
    try {
      if (cursor !== undefined && site_url !== undefined) throw new AccessDenied('Choose one site selection mode');
      const actor = requestActor(context);
      const page = site_url === undefined
        ? await loadAuthorizedSitesPage(registry, actor, cursor)
        : await loadAuthorizedSitesByOrigin(registry, actor, site_url);
      return toolResponse(page);
    } catch {
      return toolFailure();
    }
  });

  server.registerTool('wordpress_site_read_plan', {
    description: 'Prepare a read-only inspection plan for a site already in your approved list. This does not contact or modify WordPress.',
    annotations: {readOnlyHint: true, destructiveHint: false, idempotentHint: true, openWorldHint: false},
    _meta: {securitySchemes: [{type: 'oauth2', scopes: ['sites:read']}]},
    inputSchema: {
      site_id: z.string().min(3).max(80),
      action: z.enum(READ_ACTIONS),
    },
  }, async ({site_id, action}, context) => {
    try {
      const actor = requestActor(context);
      const {plan} = await loadAuthorizedSiteRead(registry, actor, site_id, action);
      return toolResponse({plan, executed: false});
    } catch {
      return toolFailure();
    }
  });

  // Only expose execution when the private broker is configured. Individual
  // site pairing and current grants remain required on every call.
  if (typeof broker?.fetch === 'function') {
    server.registerTool('wordpress_site_read_execute', {
      description: 'Execute one approved, empty-payload WordPress read through the private site delegation service. Never modifies WordPress.',
      annotations: {readOnlyHint: true, destructiveHint: false, idempotentHint: true, openWorldHint: false},
      _meta: {securitySchemes: [{type: 'oauth2', scopes: ['sites:read']}]},
      inputSchema: {
        site_id: z.string().min(3).max(80),
        action: z.enum(READ_ACTIONS),
      },
    }, async ({site_id, action}, context) => {
      try {
        const result = await executeDelegatedRead(registry,
          broker, requestActor(context), site_id, action, profile);
        return toolResponse(result);
      } catch {
        return toolFailure();
      }
    });
  }

  return server;
}
