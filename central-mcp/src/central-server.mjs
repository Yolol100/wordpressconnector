// The same tool surface for both resource transports; all policy remains in the registry/broker.
import { McpServer } from '@modelcontextprotocol/server';
import { z } from 'zod';
import { AccessDenied, READ_ACTIONS, isIdentifier } from './site-policy.mjs';
import { loadAuthorizedSitesPage, loadAuthorizedSiteRead } from './registry.mjs';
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
  const server = new McpServer({name: 'Webactueel Central WordPress', version: '0.1.0'});

  server.registerTool('wordpress_sites_list', {
    description: 'List up to 100 WordPress websites explicitly approved for the signed-in user. If next_cursor is returned, pass it as cursor to get the next page. No access is granted by installation alone.',
    annotations: {readOnlyHint: true, destructiveHint: false, idempotentHint: true, openWorldHint: false},
    inputSchema: {
      cursor: z.string().refine(isIdentifier).optional().describe('Next cursor from the preceding page; omit for the first page.'),
    },
  }, async ({cursor}, context) => {
    try {
      const page = await loadAuthorizedSitesPage(registry, requestActor(context), cursor);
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
      const {plan} = await loadAuthorizedSiteRead(registry, actor, site_id, action);
      return toolResponse({plan, executed: false});
    } catch {
      return toolFailure();
    }
  });

  // No deployment config binds this service yet. A verified broker and site
  // pairing must be accepted separately before this tool becomes available.
  if (typeof broker?.fetch === 'function') {
    server.registerTool('wordpress_site_read_execute', {
      description: 'Execute one approved, empty-payload WordPress read through the private site delegation service. Never modifies WordPress.',
      annotations: {readOnlyHint: true, destructiveHint: false, idempotentHint: true, openWorldHint: false},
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
